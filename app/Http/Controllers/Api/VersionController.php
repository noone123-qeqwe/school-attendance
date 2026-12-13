<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\VersionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class VersionController extends Controller
{
    protected VersionService $versionService;

    public function __construct(VersionService $versionService)
    {
        $this->versionService = $versionService;
    }

    /**
     * Get centralized application version, build, and compatibility metadata.
     */
    public function index(Request $request): JsonResponse
    {
        $sanctumUser = $request->user('sanctum');
        $webUser = $request->user();
        $isSuperAdmin = false;

        if ($sanctumUser && $sanctumUser->isSuperAdmin() && \App\Http\Middleware\EnsureAdminIpWhitelisted::allowsAdminRequest($request, $sanctumUser)) {
            $token = $sanctumUser->currentAccessToken();
            $abilities = $token instanceof \Laravel\Sanctum\PersonalAccessToken ? ($token->abilities ?? []) : [];
            $isSuperAdmin = in_array('admin-2fa-verified', $abilities, true)
                || ($token instanceof \Laravel\Sanctum\TransientToken && \App\Http\Middleware\AdminTwoFactor::isVerifiedFor($request, $sanctumUser));
        } elseif ($webUser && $webUser->isSuperAdmin() && \App\Http\Middleware\EnsureAdminIpWhitelisted::allowsAdminRequest($request, $webUser)) {
            $isSuperAdmin = \App\Http\Middleware\AdminTwoFactor::isVerifiedFor($request, $webUser);
        }

        $latest = $this->versionService->getLatestVersion();

        $payload = [
            'success'         => true,
            'name'            => config('version.name', 'Smart Classroom Attendance System'),
            'version'         => $latest,
            'version_tag'     => 'v' . $latest,
            'version_display' => 'Version ' . $latest,
            'build'           => $this->versionService->getBuild(),
            'release_date'    => $this->versionService->getReleaseDate(),
            'releaseDate'     => $this->versionService->getReleaseDate(),
            'update'          => $this->versionService->getUpdatePolicy(),
        ];

        // Restrict internal environment, git commit, and migration counts to authenticated Super Admins
        if ($isSuperAdmin) {
            $metadata = $this->versionService->getFullMetadata();
            $payload = array_merge($payload, [
                'commit'            => $metadata['commit'],
                'environment'       => $metadata['environment'],
                'database_version'  => $metadata['database_migrations_count'],
                'current_version'   => $metadata['installed_version'],
                'installed_version' => $metadata['installed_version'],
                'latest_version'    => $metadata['latest_version'],
                'is_up_to_date'     => $metadata['is_up_to_date'],
            ]);
        }

        return response()->json($payload, 200, [
            'Cache-Control' => 'no-cache, no-store, must-revalidate, max-age=0',
        ]);
    }

    /**
     * Apply/install update to the specified or latest version.
     */
    public function update(Request $request): JsonResponse
    {
        abort_if(!$request->user()?->isSuperAdmin(), 403, 'Unauthorized. Super Admin privileges required.');

        $validated = $request->validate([
            'version' => ['nullable', 'string', 'max:32', 'regex:/^v?\d+(?:\.\d+){0,3}$/i'],
        ]);

        $currentLatest = $this->versionService->getLatestVersion();
        $targetVersion = $currentLatest;
        if (!empty($validated['version'])) {
            $cleanRequested = $this->versionService->assertValidVersion((string) $validated['version']);
            if (version_compare($cleanRequested, $currentLatest, '>')) {
                return response()->json([
                    'success' => false,
                    'message' => 'Requested version exceeds the latest deployed release.',
                ], 422, ['Cache-Control' => 'private, no-store']);
            }
            $targetVersion = version_compare($cleanRequested, $currentLatest, '<') ? $currentLatest : $cleanRequested;
        }

        $newInstalled = $this->versionService->installUpdate($targetVersion);
        \App\Models\Setting::flushCache();

        activity('system')
            ->causedBy($request->user())
            ->withProperties(['installed_version' => $newInstalled, 'ip' => $request->ip()])
            ->log('Applied application version update via API');

        return response()->json([
            'success'           => true,
            'current_version'   => $newInstalled,
            'installed_version' => $newInstalled,
            'latest_version'    => $this->versionService->getLatestVersion(),
            'is_up_to_date'     => $this->versionService->isUpToDate(),
            'message'           => "Application successfully updated to Version {$newInstalled}.",
        ], 200, ['Cache-Control' => 'private, no-store']);
    }

    /**
     * Publish a new release version (e.g. Version 2 -> Version 3).
     */
    public function release(Request $request): JsonResponse
    {
        abort_if(!$request->user()?->isSuperAdmin(), 403, 'Unauthorized. Super Admin privileges required.');

        $validated = $request->validate([
            'version'     => ['nullable', 'string', 'max:32', 'regex:/^v?\d+(?:\.\d+){0,3}$/i'],
            'type'        => ['sometimes', 'string', 'in:patch,minor,major'],
            'install'     => ['sometimes', 'boolean'],
            'update_mode' => ['sometimes', 'in:silent,announcement,critical'],
        ]);

        $release = $this->versionService->createRelease(
            $validated['type'] ?? 'patch',
            $validated['version'] ?? null,
            (bool) ($validated['install'] ?? false),
            $validated['update_mode'] ?? 'silent'
        );

        activity('system')
            ->causedBy($request->user())
            ->withProperties(['version' => $release['version'], 'type' => $validated['type'] ?? 'patch', 'ip' => $request->ip()])
            ->log('Published application release via API');

        return response()->json([
            'success'           => true,
            'latest_version'    => $release['version'],
            'current_version'   => $this->versionService->getInstalledVersion(),
            'installed_version' => $this->versionService->getInstalledVersion(),
            'is_up_to_date'     => $this->versionService->isUpToDate(),
            'release'           => $release,
            'message'           => "Release Version {$release['version']} published successfully.",
        ], 200, ['Cache-Control' => 'private, no-store']);
    }
}
