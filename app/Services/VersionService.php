<?php

namespace App\Services;

use App\Models\Setting;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class VersionService
{
    protected ?array $fileData = null;
    protected ?string $latestVersionCache = null;
    protected ?string $installedVersionCache = null;
    protected ?string $swVersionCache = null;
    protected ?string $commitCache = null;

    /**
     * Invalidate any in-memory cached file/version data so the next read is fresh from disk.
     */
    public function refresh(): void
    {
        $this->fileData = null;
        $this->latestVersionCache = null;
        $this->installedVersionCache = null;
        $this->swVersionCache = null;
        $this->commitCache = null;
        $this->migrationsCountCache = null;
        clearstatcache(true, base_path('version.json'));
        clearstatcache(true, public_path('sw.js'));
        Setting::flushCache();

        $file = $this->getFileData();
        if (!empty($file['version'])) {
            config([
                'version.version'           => (string)$file['version'],
                'changelog.default_version' => (string)$file['version'],
            ]);
        }
        if (!empty($file['installed_version'])) {
            config([
                'version.installed_version'   => (string)$file['installed_version'],
                'changelog.installed_version' => (string)$file['installed_version'],
            ]);
        }
    }

    /**
     * Get the root version.json file contents if available.
     * Memoized per-request and cached across requests keyed by file mtime so
     * deployments bust the cache automatically without repeated disk I/O.
     */
    protected function getFileData(): array
    {
        if (!app()->runningUnitTests() && $this->fileData !== null) {
            return $this->fileData;
        }

        $versionFile = base_path('version.json');
        $mtime = @filemtime($versionFile);
        $size = @filesize($versionFile);
        if ($mtime === false) {
            return $this->fileData = [];
        }

        if (!app()->runningUnitTests()) {
            try {
                $cacheKey = 'version_file_data_v2:' . $mtime . ':' . ($size === false ? 0 : $size);
                $cached = Cache::remember($cacheKey, 3600, static function () use ($versionFile): array {
                    $raw = @file_get_contents($versionFile);
                    if (!empty($raw)) {
                        $json = @json_decode($raw, true);
                        if (is_array($json)) {
                            return $json;
                        }
                    }
                    return [];
                });
                if (is_array($cached)) {
                    return $this->fileData = $cached;
                }
            } catch (\Throwable) {
                // Fall back to direct read if cache store is unavailable.
            }
        }

        $raw = @file_get_contents($versionFile);
        if (!empty($raw)) {
            $json = @json_decode($raw, true);
            if (is_array($json)) {
                return $this->fileData = $json;
            }
        }

        return $this->fileData = [];
    }

    /**
     * Primary source of truth for LATEST application version.
     * Guarantees that git deployments update the version immediately,
     * runtime updates are respected, and the system never resets to an older value.
     */
    public function getLatestVersion(): string
    {
        if (!app()->runningUnitTests() && $this->latestVersionCache !== null) {
            return $this->latestVersionCache;
        }

        // 0. Check explicit test overrides when running under test suites
        if (app()->runningUnitTests()) {
            $configVer = config('version.version_override');
            if (!empty($configVer)) {
                return ltrim(trim((string)$configVer), 'vV ');
            }

            if (!empty(config('changelog.installed_version')) && !empty(config('changelog.default_version'))) {
                return ltrim(trim((string)config('changelog.default_version')), 'vV ');
            }
        }

        // 1. Environment metadata is a fallback only: it cannot prove that a
        // web release was actually deployed to this installation.
        $envVer = config('version.version_override');
        $cleanEnv = null;
        if (!empty($envVer)) {
            $candidate = ltrim(trim((string)$envVer), 'vV ');
            if (preg_match('/^\d+(\.\d+)*$/', $candidate)) $cleanEnv = $candidate;
        }

        // 2. Discover build version from disk files (version.json)
        $diskVer = null;
        $file = $this->getFileData();
        if (!empty($file['version'])) {
            $cleanFile = ltrim(trim((string)$file['version']), 'vV ');
            if (preg_match('/^\d+(\.\d+)*$/', $cleanFile)) {
                $diskVer = $cleanFile;
            }
        }

        if ($diskVer === null && $cleanEnv !== null) {
            $diskVer = $cleanEnv;
        }

        // Application configuration metadata fallback if version.json is absent
        if ($diskVer === null) {
            $configVer = config('version.version');
            if (!empty($configVer)) {
                $cleanConfig = ltrim(trim((string)$configVer), 'vV ');
                if (preg_match('/^\d+(\.\d+)*$/', $cleanConfig)) {
                    $diskVer = $cleanConfig;
                }
            }
        }

        // The deployed build is authoritative. Avoid querying/mutating DB settings
        // on every request when version.json/config already defines a valid version.
        if ($diskVer !== null) {
            return $this->latestVersionCache = $diskVer;
        }

        // Database settings fallback ONLY when build metadata is absent
        try {
            $dbSetting = Setting::get('latest_version') ?: Setting::get('system_version');
            if (!empty($dbSetting)) {
                $cleanDb = ltrim(trim((string)$dbSetting), 'vV ');
                if (preg_match('/^\d+(\.\d+)*$/', $cleanDb)) {
                    return $this->latestVersionCache = $cleanDb;
                }
            }
        } catch (\Throwable $e) {}

        $fallback = ltrim(trim((string) config('version.version', '1.0.0')), 'vV ');
        return $this->latestVersionCache = preg_match('/^\d+(?:\.\d+){0,3}$/', $fallback) ? $fallback : '1.0.0';
    }

    /**
     * Validate and normalize a numeric semantic version string (e.g. '9.1.174').
     */
    public function assertValidVersion(string $version): string
    {
        $clean = ltrim(trim($version), 'vV ');
        if (!preg_match('/^\d+(?:\.\d+){0,3}$/', $clean) || strlen($clean) > 32) {
            throw new \InvalidArgumentException('Version must be a valid numeric semantic version (e.g. 9.1.174).');
        }

        return $clean;
    }

    /**
     * Backwards-compatible alias for getLatestVersion().
     */
    public function getVersion(): string
    {
        return $this->getLatestVersion();
    }

    /**
     * Get the version formatted with a 'v' prefix (e.g. 'v1' or 'v2.4.0').
     */
    public function getVersionTag(): string
    {
        return 'v' . ltrim($this->getLatestVersion(), 'vV ');
    }

    /**
     * Get the display label (e.g. 'Version 1' or 'Version 2.4.0').
     */
    public function getVersionDisplay(): string
    {
        return 'Version ' . ltrim($this->getLatestVersion(), 'vV ');
    }

    /**
     * Get the build identifier (e.g. '20260916.001').
     */
    public function getBuild(): string
    {
        // The file may advance while Laravel still holds old cached config.
        $file = $this->getFileData();
        if (!empty($file['build'])) {
            return (string)$file['build'];
        }

        $configBuild = config('version.build');
        if (!empty($configBuild)) {
            return (string)$configBuild;
        }

        return date('Ymd') . '.001';
    }

    /**
     * Return the deployed revision for diagnostics and asset freshness.
     * User-facing announcements are controlled separately by getUpdatePolicy().
     */
    public function getCommit(): string
    {
        if (!app()->runningUnitTests() && $this->commitCache !== null) {
            return $this->commitCache;
        }

        // 1. Cloud deployment environment variables take highest priority because they reflect
        // the exact git revision built and deployed by the host platform (Render, Railway, Vercel, etc.).
        foreach (['RENDER_GIT_COMMIT', 'RAILWAY_GIT_COMMIT_SHA', 'VERCEL_GIT_COMMIT_SHA', 'GITHUB_SHA'] as $variable) {
            $revision = getenv($variable);
            if ($revision === false) {
                $revision = $_SERVER[$variable] ?? $_ENV[$variable] ?? null;
            }
            if (is_string($revision) && preg_match('/^[a-f0-9]{7,40}$/i', trim($revision))) {
                return $this->commitCache = substr(trim($revision), 0, 7);
            }
        }

        // 2. Explicit configuration override if set (e.g. APP_COMMIT)
        $configCommit = config('version.commit');
        if (!empty($configCommit) && $configCommit !== 'prod' && is_string($configCommit)) {
            $candidate = trim($configCommit);
            if (preg_match('/^[a-f0-9]{7,40}$/i', $candidate)) {
                return $this->commitCache = substr($candidate, 0, 7);
            }
        }

        // 3. Fallback to release manifest file (version.json)
        $file = $this->getFileData();
        if (!empty($file['commit'])) {
            return $this->commitCache = (string)$file['commit'];
        }

        // 4. Local git repository checkout if available
        try {
            $gitHead = base_path('.git/HEAD');
            if (File::exists($gitHead)) {
                $headContent = trim(File::get($gitHead));
                if (str_starts_with($headContent, 'ref:')) {
                    $refPath = base_path('.git/' . trim(substr($headContent, 4)));
                    if (File::exists($refPath)) {
                        return $this->commitCache = substr(trim(File::get($refPath)), 0, 7);
                    }
                } elseif (strlen($headContent) >= 7) {
                    return $this->commitCache = substr($headContent, 0, 7);
                }
            }
        } catch (\Throwable $e) {}

        return $this->commitCache = ($configCommit ?: 'prod');
    }

    /**
     * Get the application release date (Y-m-d).
     */
    public function getReleaseDate(): string
    {
        $file = $this->getFileData();
        return config('version.release_date') ?: ($file['release_date'] ?? date('Y-m-d'));
    }

    /**
     * A deployment is quiet unless its exact release explicitly announces an update.
     *
     * @return array{version: string, mode: 'silent'|'announcement'|'critical', minimum_supported_version: ?string}
     */
    public function getUpdatePolicy(): array
    {
        $version = $this->getLatestVersion();
        $policy = $this->getFileData()['update'] ?? [];
        $mode = is_array($policy) && ($policy['version'] ?? null) === $version
            ? ($policy['mode'] ?? 'silent')
            : 'silent';
        $minimum = is_array($policy) ? ($policy['minimum_supported_version'] ?? null) : null;
        if (!is_string($minimum) || !preg_match('/^\d+(\.\d+)*$/', $minimum) || version_compare($minimum, $version, '>')) {
            $minimum = null;
        }

        return [
            'version' => $version,
            'mode' => in_array($mode, ['silent', 'announcement', 'critical'], true) ? $mode : 'silent',
            'minimum_supported_version' => $minimum,
        ];
    }

    /**
     * Get human-readable release date (e.g. 'September 16, 2026').
     */
    public function getFormattedReleaseDate(): string
    {
        try {
            return \Carbon\Carbon::parse($this->getReleaseDate())->format('F d, Y');
        } catch (\Throwable $e) {
            return $this->getReleaseDate();
        }
    }

    /**
     * Get the environment string (Production / Local / Staging).
     */
    public function getEnvironment(): string
    {
        return ucfirst(app()->environment());
    }

    /**
     * Primary source of truth for CURRENT INSTALLED application version.
     * Always retrieves the current installed app version directly from the
     * app's build/configuration metadata without static caching.
     */
    public function getInstalledVersion(): string
    {
        if (!app()->runningUnitTests() && $this->installedVersionCache !== null) {
            return $this->installedVersionCache;
        }

        // 0. Check explicit test overrides if specifically configured
        if (app()->runningUnitTests()) {
            $configOverride = config('version.installed_version_override') ?: config('changelog.installed_version');
            if (!empty($configOverride)) {
                return ltrim(trim((string)$configOverride), 'vV ');
            }
        }

        // 1. Check config overrides if set in environment
        $configInstalled = config('version.installed_version_override');
        if (!empty($configInstalled)) {
            return $this->installedVersionCache = ltrim(trim((string)$configInstalled), 'vV ');
        }

        // 2. Discover build version from disk files (version.json)
        $file = $this->getFileData();
        $diskVer = null;
        if (!empty($file['installed_version'])) {
            $cleanFile = ltrim(trim((string)$file['installed_version']), 'vV ');
            if (preg_match('/^\d+(\.\d+)*$/', $cleanFile)) {
                $diskVer = $cleanFile;
            }
        }
        if ($diskVer === null && !empty($file['version'])) {
            $cleanFile = ltrim(trim((string)$file['version']), 'vV ');
            if (preg_match('/^\d+(\.\d+)*$/', $cleanFile)) {
                $diskVer = $cleanFile;
            }
        }

        // 3. Fallback to application configuration metadata if version.json is absent or has no version
        if ($diskVer === null) {
            $configVer = config('version.installed_version') ?: config('version.version');
            if (!empty($configVer)) {
                $cleanConfig = ltrim(trim((string)$configVer), 'vV ');
                if (preg_match('/^\d+(\.\d+)*$/', $cleanConfig)) {
                    $diskVer = $cleanConfig;
                }
            }
        }

        // When build metadata defines the version, it is the authoritative installed version.
        // Avoid querying/mutating DB settings on every request when version.json/config provides it.
        if ($diskVer !== null) {
            return $this->installedVersionCache = $diskVer;
        }

        // 4. Fallback to database setting ONLY if no build metadata exists on disk or config
        try {
            $installed = Setting::get('installed_version');
            if (!empty($installed)) {
                $clean = ltrim(trim((string)$installed), 'vV ');
                if (preg_match('/^\d+(\.\d+)*$/', $clean)) {
                    return $this->installedVersionCache = $clean;
                }
            }
        } catch (\Throwable $e) {}

        // Fallback: If not explicitly set, default to the latest available version
        return $this->installedVersionCache = $this->getLatestVersion();
    }

    /**
     * Get the current installed version formatted with a 'v' prefix.
     */
    public function getInstalledVersionTag(): string
    {
        return 'v' . ltrim($this->getInstalledVersion(), 'vV ');
    }

    /**
     * Explicitly set the current installed version in the database and build metadata.
     */
    public function setInstalledVersion(string $version): string
    {
        $clean = $this->assertValidVersion($version);
        try {
            Setting::set('installed_version', $clean);
        } catch (\Throwable $e) {
            Log::warning('VersionService: setInstalledVersion warning: ' . $e->getMessage());
        }

        config([
            'version.installed_version'   => $clean,
            'changelog.installed_version' => $clean,
        ]);

        try {
            $versionFile = base_path('version.json');
            if (File::exists($versionFile)) {
                $oldMtime = @filemtime($versionFile);
                $oldSize = @filesize($versionFile);
                $raw = @file_get_contents($versionFile);
                $data = !empty($raw) ? @json_decode($raw, true) : [];
                if (!is_array($data)) {
                    $data = [];
                }
                $data['installed_version'] = $clean;
                if (empty($data['version']) || version_compare($clean, (string)$data['version'], '>=')) {
                    $data['version'] = $clean;
                }
                File::put($versionFile, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), true);
                clearstatcache(true, $versionFile);
                if ($oldMtime !== false) {
                    Cache::forget('version_file_data_v2:' . $oldMtime . ':' . ($oldSize === false ? 0 : $oldSize));
                }
                $newMtime = @filemtime($versionFile);
                $newSize = @filesize($versionFile);
                if ($newMtime !== false) {
                    Cache::forget('version_file_data_v2:' . $newMtime . ':' . ($newSize === false ? 0 : $newSize));
                }
            }
        } catch (\Throwable $e) {}

        try {
            \Illuminate\Support\Facades\Artisan::call('view:clear');
        } catch (\Throwable $e) {}

        $this->refresh();
        return $clean;
    }

    /**
     * Explicitly set the latest available version across DB, disk files, and manifests.
     */
    public function setLatestVersion(string $version): string
    {
        $clean = $this->assertValidVersion($version);
        try {
            Setting::set('latest_version', $clean);
            Setting::set('system_version', $clean);
        } catch (\Throwable $e) {
            Log::warning('VersionService: setLatestVersion warning: ' . $e->getMessage());
        }

        $this->syncVersionToDiskFiles($clean);

        config([
            'version.version'           => $clean,
            'changelog.default_version' => $clean,
        ]);

        $this->refresh();
        return $clean;
    }

    /**
     * Apply an update: advance installed version to target version (or latest version).
     */
    public function installUpdate(?string $targetVersion = null): string
    {
        $target = ($targetVersion !== null && trim($targetVersion) !== '')
            ? $this->assertValidVersion($targetVersion)
            : $this->getLatestVersion();
        return $this->setInstalledVersion($target);
    }

    /**
     * Determine if installed version matches or is newer than latest available release.
     */
    public function isUpToDate(): bool
    {
        $installed = $this->getInstalledVersion();
        $latest = $this->getLatestVersion();
        return version_compare($installed, $latest, '>=');
    }

    protected ?int $migrationsCountCache = null;

    /**
     * Get total count of applied database migrations.
     */
    public function getMigrationsCount(): int
    {
        if ($this->migrationsCountCache !== null) {
            return $this->migrationsCountCache;
        }

        try {
            return $this->migrationsCountCache = DB::table('migrations')->count();
        } catch (\Throwable $e) {
            return 0;
        }
    }

    /**
     * Return comprehensive system version and build telemetry.
     */
    public function getFullMetadata(): array
    {
        return [
            'name'                     => config('version.name', 'Smart Classroom Attendance System'),
            'version'                  => $this->getLatestVersion(),
            'version_tag'              => $this->getVersionTag(),
            'version_display'          => $this->getVersionDisplay(),
            'build'                    => $this->getBuild(),
            'commit'                   => $this->getCommit(),
            'release_date'             => $this->getReleaseDate(),
            'release_date_formatted'   => $this->getFormattedReleaseDate(),
            'environment'              => $this->getEnvironment(),
            'channel'                  => config('version.channel', 'stable'),
            'installed_version'        => $this->getInstalledVersion(),
            'current_version'          => $this->getInstalledVersion(),
            'latest_version'           => $this->getLatestVersion(),
            'is_up_to_date'            => $this->isUpToDate(),
            'update'                   => $this->getUpdatePolicy(),
            'database_migrations_count'=> $this->getMigrationsCount(),
        ];
    }

    /**
     * Increment version supporting both sequential integers (1 -> 2 -> 3) and semver (1.0.0 -> 1.0.1).
     */
    public function incrementVersion(string $version, string $type = 'patch'): string
    {
        $clean = ltrim(trim($version), 'vV ');

        // If it's a simple integer (e.g. 1, 2, 3), advance by 1
        if (is_numeric($clean) && !str_contains($clean, '.')) {
            return (string)((int)$clean + 1);
        }

        return $this->incrementSemver($clean, $type);
    }

    /**
     * Increment semantic version (patch, minor, major).
     *
     * @param string $version Current version string (e.g. '2.4.0' or '1')
     * @param string $type 'patch' | 'minor' | 'major'
     * @return string
     */
    public function incrementSemver(string $version, string $type = 'patch'): string
    {
        $clean = ltrim(trim($version), 'vV ');

        // Support plain integer incrementing
        if (is_numeric($clean) && !str_contains($clean, '.')) {
            return (string)((int)$clean + 1);
        }

        $parts = explode('.', $clean);
        while (count($parts) < 3) {
            $parts[] = '0';
        }

        $major = (int)$parts[0];
        $minor = (int)$parts[1];
        $patch = (int)$parts[2];

        switch (strtolower(trim($type))) {
            case 'major':
                $major++;
                $minor = 0;
                $patch = 0;
                break;
            case 'minor':
                $minor++;
                $patch = 0;
                break;
            case 'patch':
            default:
                $patch++;
                break;
        }

        return "{$major}.{$minor}.{$patch}";
    }

    /**
     * Create a new application release end-to-end:
     * - Advances latest version in DB Setting and disk files
     * - Increments build identifier
     * - Synchronizes package.json and manifest.json
     * - Bumps Service Worker cache version in sw.js
     * - Optionally installs immediately if specified
     * - Clears application view/config/pwa caches
     *
     * @param string $type 'patch' | 'minor' | 'major' | 'custom'
     * @param string|null $explicitVersion Optional custom version (e.g. '2', '3.0.0')
     * @param bool $installImmediately Whether to mark as installed on this machine
     * @param string $updateMode 'silent' | 'announcement' | 'critical'
     * @return array Resulting release telemetry
     */
    public function createRelease(string $type = 'patch', ?string $explicitVersion = null, bool $installImmediately = true, string $updateMode = 'silent'): array
    {
        if (!in_array($updateMode, ['silent', 'announcement', 'critical'], true)) {
            throw new \InvalidArgumentException('Invalid update notification mode.');
        }
        if (!in_array($type, ['patch', 'minor', 'major', 'custom'], true)) {
            throw new \InvalidArgumentException('Invalid version bump type.');
        }
        $this->refresh();
        $currentLatest = $this->getLatestVersion();
        $previousPolicy = $this->getUpdatePolicy();

        if ($explicitVersion !== null && trim($explicitVersion) !== '') {
            $targetVer = $this->assertValidVersion($explicitVersion);
        } else {
            $targetVer = $this->incrementVersion($currentLatest, $type);
            // Guarantee that targetVer strictly advances past currentLatest if they are equal or less
            if (version_compare($targetVer, $currentLatest, '<=')) {
                $targetVer = $this->incrementVersion($currentLatest, 'patch');
            }
            $targetVer = $this->assertValidVersion($targetVer);
        }

        // Generate next build number (e.g. 20260916.002)
        $todayPrefix = date('Ymd');
        $currentBuild = $this->getBuild();
        $buildSeq = 1;
        if (str_starts_with($currentBuild, $todayPrefix . '.')) {
            $buildSeq = ((int)substr($currentBuild, strlen($todayPrefix) + 1)) + 1;
        }
        $targetBuild = sprintf('%s.%03d', $todayPrefix, $buildSeq);
        $targetDate = date('Y-m-d');
        $commit = $this->getCommit();

        // 1. Update Database Setting for LATEST version
        try {
            Setting::set('latest_version', $targetVer);
            Setting::set('system_version', $targetVer);
            if ($installImmediately) {
                Setting::set('installed_version', $targetVer);
            }
        } catch (\Throwable $e) {
            Log::warning('VersionService: Database version setting update warning: ' . $e->getMessage());
        }

        $currentInstalled = $this->getInstalledVersion();
        $targetInstalled = $installImmediately ? $targetVer : $currentInstalled;

        // 2. Prepare payload
        $versionPayload = [
            'version'           => $targetVer,
            'installed_version' => $targetInstalled,
            'build'             => $targetBuild,
            'commit'            => $commit,
            'release_date'      => $targetDate,
            'channel'           => 'stable',
            'name'              => config('version.name', 'Smart Classroom Attendance System'),
            'update'            => [
                'version' => $targetVer,
                'mode' => $updateMode,
                'minimum_supported_version' => $updateMode === 'critical' ? $targetVer : $previousPolicy['minimum_supported_version'],
            ],
        ];

        if (!app()->runningUnitTests()) {
            config([
                'version.version'           => $targetVer,
                'version.build'             => $targetBuild,
                'version.commit'            => $commit,
                'version.release_date'      => $targetDate,
                'changelog.default_version' => $targetVer,
            ]);
            if ($installImmediately) {
                config([
                    'version.installed_version'   => $targetVer,
                    'changelog.installed_version' => $targetVer,
                ]);
            }
        }

        // 3. Synchronize disk files
        $this->syncVersionToDiskFiles($targetVer, $versionPayload);

        // 4. Bump sw.js Service Worker Cache Version using explicit target metadata
        $newSwVersion = $this->bumpSwJs($targetVer, $targetBuild);

        // 5. The PWA version response cache key includes the service worker,
        // version manifest, and cached SW version fingerprints. The new values
        // naturally start a fresh entry without clearing unrelated cache data.
        Cache::forever('pwa_sw_version', $newSwVersion);
        try {
            \Illuminate\Support\Facades\Artisan::call('view:clear');
        } catch (\Throwable $e) {}

        $this->refresh();

        return [
            'previous_version'  => $currentLatest,
            'version'           => $targetVer,
            'version_tag'       => 'v' . $targetVer,
            'version_display'   => 'Version ' . $targetVer,
            'build'             => $targetBuild,
            'commit'            => $commit,
            'sw_version'        => $newSwVersion,
            'release_date'      => $targetDate,
            'installed_version' => $this->getInstalledVersion(),
            'current_version'   => $this->getInstalledVersion(),
            'latest_version'    => $targetVer,
            'is_up_to_date'     => $this->isUpToDate(),
            'update'            => $this->getUpdatePolicy(),
        ];
    }

    /**
     * Advance only the build identifier for a manual PWA cache refresh.
     * The service worker cache remains derived from version.json's build value.
     */
    public function bumpBuild(): string
    {
        $this->refresh();
        $payload = $this->getFileData();
        $todayPrefix = date('Ymd');
        $currentBuild = $this->getBuild();
        $buildSeq = str_starts_with($currentBuild, $todayPrefix . '.')
            ? ((int) substr($currentBuild, strlen($todayPrefix) + 1)) + 1
            : 1;
        $targetBuild = sprintf('%s.%03d', $todayPrefix, $buildSeq);
        $payload['build'] = $targetBuild;
        $payload['commit'] = $this->getCommit();

        $versionFile = base_path('version.json');
        $oldMtime = @filemtime($versionFile);
        $oldSize = @filesize($versionFile);
        try {
            File::put($versionFile, json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), true);
            clearstatcache(true, $versionFile);
            if ($oldMtime !== false) {
                Cache::forget('version_file_data_v2:' . $oldMtime . ':' . ($oldSize === false ? 0 : $oldSize));
            }
            $newMtime = @filemtime($versionFile);
            $newSize = @filesize($versionFile);
            if ($newMtime !== false) {
                Cache::forget('version_file_data_v2:' . $newMtime . ':' . ($newSize === false ? 0 : $newSize));
            }
        } catch (\Throwable $e) {
            throw new \RuntimeException('Unable to update the release build metadata.', 0, $e);
        }

        config(['version.build' => $targetBuild]);
        $newSwVersion = $this->bumpSwJs($this->getVersion(), $targetBuild);
        Cache::forever('pwa_sw_version', $newSwVersion);
        $this->refresh();

        try { \Illuminate\Support\Facades\Artisan::call('view:clear'); } catch (\Throwable $e) {}

        return $newSwVersion;
    }

    /**
     * Publish a new release without immediately installing it on this device.
     */
    public function publishRelease(?string $targetVersion = null, string $type = 'patch'): array
    {
        return $this->createRelease($type, $targetVersion, false);
    }

    /**
     * Synchronize version to version.json, package.json, and manifest.json.
     */
    protected function syncVersionToDiskFiles(string $version, ?array $payload = null): void
    {
        $version = $this->assertValidVersion($version);

        // 1. version.json
        try {
            $versionFile = base_path('version.json');
            $oldMtime = @filemtime($versionFile);
            $oldSize = @filesize($versionFile);
            $data = $payload ?: array_merge($this->getFileData(), ['version' => $version]);
            File::put($versionFile, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), true);
            clearstatcache(true, $versionFile);
            if ($oldMtime !== false) {
                Cache::forget('version_file_data_v2:' . $oldMtime . ':' . ($oldSize === false ? 0 : $oldSize));
            }
            $newMtime = @filemtime($versionFile);
            $newSize = @filesize($versionFile);
            if ($newMtime !== false) {
                Cache::forget('version_file_data_v2:' . $newMtime . ':' . ($newSize === false ? 0 : $newSize));
            }
        } catch (\Throwable $e) {
            Log::warning('VersionService: version.json write notice: ' . $e->getMessage());
        }

        // 2. package.json
        try {
            $packagePath = base_path('package.json');
            if (File::exists($packagePath)) {
                $pkg = File::get($packagePath);
                $pkg = preg_replace_callback('/"version"\s*:\s*"[^"]+"/', static fn () => '"version": "' . $version . '"', $pkg);
                if (is_string($pkg)) {
                    File::put($packagePath, $pkg, true);
                }
            }
        } catch (\Throwable $e) {
            Log::warning('VersionService: package.json write notice: ' . $e->getMessage());
        }

        // 3. manifest.json
        try {
            $manifestPath = public_path('manifest.json');
            if (File::exists($manifestPath)) {
                $mf = File::get($manifestPath);
                $mf = preg_replace_callback('/"version"\s*:\s*"[^"]+"/', static fn () => '"version": "' . $version . '"', $mf);
                if (is_string($mf)) {
                    File::put($manifestPath, $mf, true);
                }
            }
        } catch (\Throwable $e) {
            Log::warning('VersionService: manifest.json write notice: ' . $e->getMessage());
        }

        // 4. Android build.gradle strictly inside workspace base_path()
        $cleanDigits = (int) preg_replace('/[^\d]/', '', $version);
        $vCode = $cleanDigits ? (20000 + $cleanDigits) : 20502;
        $agPath = base_path('apps/android_app/app/build.gradle');
        try {
            if (File::exists($agPath)) {
                $content = File::get($agPath);
                $content = preg_replace_callback('/versionName\s+"[^"]+"/', static fn () => 'versionName "' . $version . '"', $content);
                if (is_string($content)) {
                    $content = preg_replace_callback('/versionCode\s+\d+/', static fn () => 'versionCode ' . $vCode, $content);
                }
                if (is_string($content)) {
                    File::put($agPath, $content, true);
                }
            }
        } catch (\Throwable $e) {
        }
    }

    /**
     * Bump Service Worker version in sw.js.
     */
    protected function bumpSwJs(?string $targetVersion = null, ?string $targetBuild = null): string
    {
        $resolvedBuild = $targetBuild ?? $this->getBuild();
        $buildDigits = preg_replace('/\D/', '', $resolvedBuild);
        $newSwVersion = 'v' . ($buildDigits ?: '1');
        try {
            if (File::exists(public_path('sw.js'))) {
                $swPath = public_path('sw.js');
                $oldMtime = @filemtime($swPath);
                $oldSize = @filesize($swPath);
                $swContent = File::get($swPath);
                $appVersion = $this->assertValidVersion($targetVersion ?? $this->getVersion());
                $swContent = preg_replace_callback(
                    '/const\s+APP_VERSION\s*=\s*[\'"][^\'"]+[\'"];/',
                    static fn () => "const APP_VERSION = '{$appVersion}';",
                    $swContent
                );
                if (is_string($swContent)) {
                    $swContent = preg_replace_callback(
                        '/const\s+CACHE_VERSION\s*=\s*[\'"][^\'"]+[\'"];/',
                        static fn () => "const CACHE_VERSION = '{$newSwVersion}';",
                        $swContent
                    );
                }
                if (is_string($swContent)) {
                    $swContent = preg_replace('/\/\*\s*BUMP_TIMESTAMP:.*?\*\/\s*/s', '', $swContent);
                }
                if (is_string($swContent)) {
                    File::put($swPath, $swContent, true);
                    clearstatcache(true, $swPath);
                    if ($oldMtime !== false) {
                        Cache::forget('version_sw_ver_v2:' . $oldMtime . ':' . ($oldSize === false ? 0 : $oldSize));
                    }
                    $newMtime = @filemtime($swPath);
                    $newSize = @filesize($swPath);
                    if ($newMtime !== false) {
                        Cache::forget('version_sw_ver_v2:' . $newMtime . ':' . ($newSize === false ? 0 : $newSize));
                    }
                }
            }
        } catch (\Throwable $e) {
            Log::warning('VersionService: sw.js bump notice: ' . $e->getMessage());
        }

        return $newSwVersion;
    }

    /**
     * Read the deployed service worker before any persisted cache entry.
     * Memoized per-request and cached across requests keyed by sw.js mtime and size.
     */
    public function getSwVersion(): string
    {
        if (!app()->runningUnitTests() && $this->swVersionCache !== null) {
            return $this->swVersionCache;
        }

        $swPath = public_path('sw.js');
        $mtime = @filemtime($swPath);
        $size = @filesize($swPath);
        if ($mtime !== false) {
            $parseSw = static function () use ($swPath): ?string {
                $content = @file_get_contents($swPath);
                if ($content && preg_match('/CACHE_VERSION\s*=\s*[\'"](v?\d+)[\'"]/', $content, $matches)) {
                    return str_starts_with($matches[1], 'v') ? $matches[1] : 'v' . $matches[1];
                }
                return null;
            };

            if (!app()->runningUnitTests()) {
                try {
                    $cacheKey = 'version_sw_ver_v2:' . $mtime . ':' . ($size === false ? 0 : $size);
                    $cached = Cache::remember($cacheKey, 3600, static fn (): string => $parseSw() ?? '');
                    if (is_string($cached) && $cached !== '') {
                        return $this->swVersionCache = $cached;
                    }
                } catch (\Throwable) {
                    // Fall back to direct read if cache store is unavailable.
                }
            }

            $parsed = $parseSw();
            if ($parsed !== null) {
                return $this->swVersionCache = $parsed;
            }
        }

        return $this->swVersionCache = (string)(Cache::get('pwa_sw_version') ?: 'v1');
    }
}
