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
    public function index(Request $request): JsonResponse|\Illuminate\Http\Response
    {
        $sanctumUser = $request->user('sanctum');
        $webUser = $request->user();
        $isFullAdmin = false;

        if ($sanctumUser && $sanctumUser->canMutateAsAdmin() && \App\Http\Middleware\EnsureAdminIpWhitelisted::allowsAdminRequest($request, $sanctumUser)) {
            $token = $sanctumUser->currentAccessToken();
            $abilities = $token instanceof \Laravel\Sanctum\PersonalAccessToken ? ($token->abilities ?? []) : [];
            $isFullAdmin = in_array('admin-2fa-verified', $abilities, true)
                || ($token instanceof \Laravel\Sanctum\TransientToken && \App\Http\Middleware\AdminTwoFactor::isVerifiedFor($request, $sanctumUser));
        } elseif ($webUser && $webUser->canMutateAsAdmin() && \App\Http\Middleware\EnsureAdminIpWhitelisted::allowsAdminRequest($request, $webUser)) {
            $isFullAdmin = \App\Http\Middleware\AdminTwoFactor::isVerifiedFor($request, $webUser);
        }

        $platformParam = is_string($request->query('platform')) ? strtolower(trim((string) $request->query('platform'))) : null;
        $clientVersionParam = is_string($request->query('cv'))
            ? (string) $request->query('cv')
            : (is_string($request->query('client_version')) ? (string) $request->query('client_version') : null);
        $rawClientCode = $request->query('v_code') ?? $request->query('client_version_code');
        $clientCodeParam = is_numeric($rawClientCode) ? (int) $rawClientCode : null;

        $payload = $this->versionService->getReleaseManifest([
            'base_url' => $request->getSchemeAndHttpHost(),
            'platform' => $platformParam,
            'client_version' => $clientVersionParam,
            'client_version_code' => $clientCodeParam,
            'include_legacy_apk_keys' => false,
            'include_internals' => $isFullAdmin,
            'include_commit' => $isFullAdmin,
            'include_installed_state' => $isFullAdmin,
            'include_changelog' => false,
            'version_prefix_v' => false,
        ]);

        $etag = $this->versionService->computeManifestEtag($payload);
        $headers = [
            'Cache-Control' => 'no-cache, no-store, must-revalidate, max-age=0',
            'Pragma' => 'no-cache',
            'Expires' => '0',
            'ETag' => $etag,
        ];

        $ifNoneMatch = (string) $request->header('If-None-Match', '');
        if ($ifNoneMatch !== '') {
            $stripWeak = static fn (string $tag): string => preg_replace('/^W\//i', '', trim($tag)) ?? trim($tag);
            $targetTag = $stripWeak($etag);
            foreach (explode(',', $ifNoneMatch) as $candidateTag) {
                if (trim($candidateTag) === '*' || $stripWeak($candidateTag) === $targetTag) {
                    return response('', 304, $headers);
                }
            }
        }

        return response()->json($payload, 200, $headers);
    }

    /**
     * Apply/install update to the specified or latest version.
     */
    public function update(Request $request): JsonResponse
    {
        abort_if(!$request->user()?->canMutateAsAdmin(), 403, 'Unauthorized. Administrator access required.');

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
        abort_if(!$request->user()?->canMutateAsAdmin(), 403, 'Unauthorized. Administrator access required.');

        $validated = $request->validate([
            'version'                   => ['nullable', 'string', 'max:32', 'regex:/^v?\d+(?:\.\d+){0,3}$/i'],
            'type'                      => ['sometimes', 'string', 'in:patch,minor,major'],
            'install'                   => ['sometimes', 'boolean'],
            'update_mode'               => ['sometimes', 'in:silent,announcement,critical'],
            'priority'                  => ['sometimes', 'in:minor,major,critical'],
            'minimum_supported_version' => ['nullable', 'string', 'max:32', 'regex:/^v?\d+(?:\.\d+){0,3}$/i'],
            'reason'                    => ['nullable', 'string', 'max:280'],
            'notes'                     => ['nullable', 'array', 'max:10'],
            'notes.*'                   => ['string', 'max:240'],
        ]);

        $release = $this->versionService->createRelease(
            $validated['type'] ?? 'patch',
            $validated['version'] ?? null,
            (bool) ($validated['install'] ?? false),
            $validated['update_mode'] ?? 'silent',
            $validated['priority'] ?? null,
            $validated['minimum_supported_version'] ?? null,
            $validated['reason'] ?? null,
            $validated['notes'] ?? []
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
