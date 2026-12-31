<?php

namespace App\Services;

use App\Models\Setting;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class VersionService
{
    public const PRIORITY_MINOR = 'minor';
    public const PRIORITY_MAJOR = 'major';
    public const PRIORITY_CRITICAL = 'critical';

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

    public function normalizePriority(?string $priority, ?string $mode = null): string
    {
        $cleanPriority = $priority !== null ? strtolower(trim($priority)) : '';
        if (in_array($cleanPriority, [self::PRIORITY_MINOR, self::PRIORITY_MAJOR, self::PRIORITY_CRITICAL], true)) {
            return $cleanPriority;
        }

        return $this->modeToPriority((string) $mode);
    }

    public function priorityToMode(string $priority): string
    {
        return match (strtolower(trim($priority))) {
            self::PRIORITY_CRITICAL => 'critical',
            self::PRIORITY_MAJOR => 'announcement',
            default => 'silent',
        };
    }

    public function modeToPriority(string $mode): string
    {
        return match (strtolower(trim($mode))) {
            'critical' => self::PRIORITY_CRITICAL,
            'announcement' => self::PRIORITY_MAJOR,
            default => self::PRIORITY_MINOR,
        };
    }

    /**
     * Get the shared release identifier across platforms.
     */
    public function getReleaseId(): string
    {
        $file = $this->getFileData();
        if (!empty($file['release_id']) && is_string($file['release_id'])) {
            return $file['release_id'];
        }

        return $this->getBuild();
    }

    /**
     * A deployment is quiet unless its exact release explicitly announces an update.
     *
     * @return array{
     *   version: string,
     *   priority: 'minor'|'major'|'critical',
     *   mode: 'silent'|'announcement'|'critical',
     *   minimum_supported_version: ?string,
     *   reason: ?string,
     *   title: ?string,
     *   notes: list<string>
     * }
     */
    public function getUpdatePolicy(): array
    {
        $version = $this->getLatestVersion();
        $policy = $this->getFileData()['update'] ?? [];
        $isExactRelease = is_array($policy) && ($policy['version'] ?? null) === $version;
        $rawMode = $isExactRelease ? ($policy['mode'] ?? null) : null;
        $rawPriority = $isExactRelease ? ($policy['priority'] ?? null) : null;
        $priority = $this->normalizePriority(
            is_string($rawPriority) ? $rawPriority : null,
            is_string($rawMode) ? $rawMode : null
        );
        $mode = $this->priorityToMode($priority);

        $minimum = is_array($policy) ? ($policy['minimum_supported_version'] ?? null) : null;
        if (!is_string($minimum) || !preg_match('/^\d+(\.\d+)*$/', $minimum) || version_compare($minimum, $version, '>')) {
            $minimum = null;
        }

        $reason = ($isExactRelease && is_string($policy['reason'] ?? null) && trim($policy['reason']) !== '')
            ? trim((string) $policy['reason'])
            : null;
        $title = ($isExactRelease && is_string($policy['title'] ?? null) && trim($policy['title']) !== '')
            ? trim((string) $policy['title'])
            : null;

        $notes = [];
        if ($isExactRelease && is_array($policy['notes'] ?? null)) {
            foreach ($policy['notes'] as $note) {
                if (is_string($note) && trim($note) !== '') {
                    $notes[] = trim($note);
                }
            }
        }

        return [
            'version' => $version,
            'priority' => $priority,
            'mode' => $mode,
            'minimum_supported_version' => $minimum,
            'reason' => $reason,
            'title' => $title,
            'notes' => array_slice($notes, 0, 10),
        ];
    }

    /**
     * Resolve relative download paths against an explicit base URL when provided.
     */
    protected function resolveDownloadUrl(?string $url, ?string $baseUrl): ?string
    {
        if (!is_string($url)) {
            return null;
        }
        $trimmed = trim($url);
        if ($trimmed === '') {
            return null;
        }
        if (str_starts_with($trimmed, 'https://') || str_starts_with($trimmed, 'http://')) {
            return $trimmed;
        }
        if (str_starts_with($trimmed, '/') && is_string($baseUrl) && trim($baseUrl) !== '') {
            return rtrim(trim($baseUrl), '/') . $trimmed;
        }

        return $trimmed;
    }

    /**
     * Compute and cache an APK file's SHA-256 checksum and byte size keyed by path, mtime, and size.
     *
     * @return array{sha256: ?string, size_bytes: int}|null
     */
    public function getApkArtifactMeta(string $apkPath): ?array
    {
        if (!is_file($apkPath)) {
            return null;
        }
        $mtime = @filemtime($apkPath);
        $size = @filesize($apkPath);
        if ($mtime === false || $size === false) {
            return null;
        }

        $cacheKey = 'apk_artifact_meta_v1:' . md5($apkPath) . ':' . $mtime . ':' . $size;
        try {
            return Cache::remember($cacheKey, 3600, static function () use ($apkPath, $size): array {
                return [
                    'sha256' => @hash_file('sha256', $apkPath) ?: null,
                    'size_bytes' => (int) $size,
                ];
            });
        } catch (\Throwable) {
            return [
                'sha256' => @hash_file('sha256', $apkPath) ?: null,
                'size_bytes' => (int) $size,
            ];
        }
    }

    /**
     * Return per-platform version, compatibility, and delivery metadata.
     */
    public function getPlatformMetadata(?string $baseUrl = null, ?string $apkFilePathOverride = null): array
    {
        $file = $this->getFileData();
        $platforms = is_array($file['platforms'] ?? null) ? $file['platforms'] : [];
        $policy = $this->getUpdatePolicy();
        $latestVersion = $this->getLatestVersion();
        $latestBuild = $this->getBuild();
        $swVersion = $this->getSwVersion();

        $webCfg = is_array($platforms['web'] ?? null) ? $platforms['web'] : [];
        $pwaCfg = is_array($platforms['pwa'] ?? null) ? $platforms['pwa'] : [];
        $androidCfg = is_array($platforms['android'] ?? null) ? $platforms['android'] : [];
        $desktopCfg = is_array($platforms['desktop'] ?? null) ? $platforms['desktop'] : [];

        // Web & PWA
        $web = [
            'version' => $latestVersion,
            'build' => $latestBuild,
            'min_supported_version' => $webCfg['min_supported_version'] ?? $policy['minimum_supported_version'],
        ];
        $pwa = [
            'version' => $latestVersion,
            'build' => $latestBuild,
            'sw_version' => $swVersion,
            'min_supported_version' => $pwaCfg['min_supported_version'] ?? $policy['minimum_supported_version'],
        ];

        // Android APK
        $defaultApkPath = public_path('downloads/SmartAttendance.apk');
        $apkPath = $apkFilePathOverride ?: $defaultApkPath;
        $apkExists = is_file($apkPath);
        $apkMeta = $apkExists ? $this->getApkArtifactMeta($apkPath) : null;

        $androidVersionCode = isset($androidCfg['version_code']) && is_numeric($androidCfg['version_code'])
            ? (int) $androidCfg['version_code']
            : null;
        $androidVersion = is_string($androidCfg['version'] ?? null) && $androidCfg['version'] !== ''
            ? $androidCfg['version']
            : null;

        if (($androidVersionCode === null || $androidVersion === null) && $apkExists) {
            $apkGradlePath = base_path('apps/android_app/app/build.gradle');
            if (is_file($apkGradlePath)) {
                $gradle = @file_get_contents($apkGradlePath) ?: '';
                if ($androidVersionCode === null && preg_match('/\bversionCode\s+(\d+)/', $gradle, $m)) {
                    $androidVersionCode = (int) $m[1];
                }
                if ($androidVersion === null && preg_match('/\bversionName\s+["\']([^"\']+)["\']/', $gradle, $m)) {
                    $androidVersion = $m[1];
                }
            }
        }

        $signingCert = is_string($androidCfg['signing_cert_sha256'] ?? null) && $androidCfg['signing_cert_sha256'] !== ''
            ? $androidCfg['signing_cert_sha256']
            : null;
        if ($signingCert === null) {
            $assetLinksPath = public_path('.well-known/assetlinks.json');
            if (is_file($assetLinksPath)) {
                $links = @json_decode((string) @file_get_contents($assetLinksPath), true);
                if (is_array($links) && !empty($links[0]['target']['sha256_cert_fingerprints'][0])) {
                    $signingCert = (string) $links[0]['target']['sha256_cert_fingerprints'][0];
                }
            }
        }

        $rawAndroidDownload = is_string($androidCfg['download_url'] ?? null) && trim($androidCfg['download_url']) !== ''
            ? trim($androidCfg['download_url'])
            : '/download/apk';
        $androidDownloadUrl = $apkExists ? $this->resolveDownloadUrl($rawAndroidDownload, $baseUrl) : null;

        $androidNotes = [];
        if (is_array($androidCfg['release_notes'] ?? null)) {
            foreach ($androidCfg['release_notes'] as $note) {
                if (is_string($note) && trim($note) !== '') {
                    $androidNotes[] = trim($note);
                }
            }
        }

        $android = [
            'version' => $androidVersion,
            'version_code' => $androidVersionCode,
            'min_version_code' => isset($androidCfg['min_version_code']) && is_numeric($androidCfg['min_version_code'])
                ? (int) $androidCfg['min_version_code']
                : null,
            'min_supported_version' => is_string($androidCfg['min_supported_version'] ?? null)
                ? $androidCfg['min_supported_version']
                : null,
            'priority' => $this->normalizePriority(
                is_string($androidCfg['priority'] ?? null) ? $androidCfg['priority'] : null,
                null
            ),
            'download_url' => $androidDownloadUrl,
            'sha256' => $apkMeta['sha256'] ?? (is_string($androidCfg['sha256'] ?? null) ? $androidCfg['sha256'] : null),
            'size_bytes' => $apkMeta['size_bytes'] ?? (isset($androidCfg['size_bytes']) && is_numeric($androidCfg['size_bytes']) ? (int) $androidCfg['size_bytes'] : null),
            'signing_cert_sha256' => $signingCert,
            'distribution' => is_string($androidCfg['distribution'] ?? null) ? $androidCfg['distribution'] : 'direct',
            'release_notes' => array_slice($androidNotes, 0, 10),
        ];

        // Windows Desktop
        $desktopEnv = config('version.desktop', []);
        $desktopVersion = !empty($desktopEnv['version'])
            ? (string) $desktopEnv['version']
            : (is_string($desktopCfg['version'] ?? null) && $desktopCfg['version'] !== '' ? $desktopCfg['version'] : null);
        if ($desktopVersion === null) {
            $csprojPath = base_path('apps/desktop_app/SmartAttendance.csproj');
            if (is_file($csprojPath)) {
                $csproj = @file_get_contents($csprojPath) ?: '';
                if (preg_match('/<Version>([^<]+)<\/Version>/i', $csproj, $m)) {
                    $desktopVersion = trim($m[1]);
                }
            }
        }

        $rawDesktopUrl = !empty($desktopEnv['download_url'])
            ? (string) $desktopEnv['download_url']
            : (is_string($desktopCfg['download_url'] ?? null) ? $desktopCfg['download_url'] : null);
        $desktopDownloadUrl = $this->resolveDownloadUrl($rawDesktopUrl, $baseUrl);
        $desktopSha256 = !empty($desktopEnv['sha256'])
            ? strtolower(trim((string) $desktopEnv['sha256']))
            : (is_string($desktopCfg['sha256'] ?? null) && trim($desktopCfg['sha256']) !== '' ? strtolower(trim($desktopCfg['sha256'])) : null);
        $desktopSize = isset($desktopEnv['size_bytes']) && is_numeric($desktopEnv['size_bytes'])
            ? (int) $desktopEnv['size_bytes']
            : (isset($desktopCfg['size_bytes']) && is_numeric($desktopCfg['size_bytes']) ? (int) $desktopCfg['size_bytes'] : null);
        $desktopMinVer = !empty($desktopEnv['min_supported_version'])
            ? (string) $desktopEnv['min_supported_version']
            : (is_string($desktopCfg['min_supported_version'] ?? null) ? $desktopCfg['min_supported_version'] : null);
        $desktopPriority = $this->normalizePriority(
            !empty($desktopEnv['priority'])
                ? (string) $desktopEnv['priority']
                : (is_string($desktopCfg['priority'] ?? null) ? $desktopCfg['priority'] : null),
            null
        );
        $desktopNotes = [];
        if (is_array($desktopCfg['release_notes'] ?? null)) {
            foreach ($desktopCfg['release_notes'] as $note) {
                if (is_string($note) && trim($note) !== '') {
                    $desktopNotes[] = trim($note);
                }
            }
        }

        $desktop = [
            'version' => $desktopVersion,
            'min_supported_version' => $desktopMinVer,
            'priority' => $desktopPriority,
            'download_url' => $desktopDownloadUrl,
            'sha256' => $desktopSha256,
            'size_bytes' => $desktopSize,
            'package_type' => is_string($desktopCfg['package_type'] ?? null) ? $desktopCfg['package_type'] : 'zip',
            'distribution' => is_string($desktopCfg['distribution'] ?? null) ? $desktopCfg['distribution'] : 'github-releases',
            'release_notes' => array_slice($desktopNotes, 0, 10),
        ];

        return [
            'web' => $web,
            'pwa' => $pwa,
            'android' => $android,
            'desktop' => $desktop,
        ];
    }

    /**
     * Evaluate client compatibility and update requirements for the given platform.
     */
    public function checkClientCompatibility(
        ?string $platform,
        ?string $clientVersion,
        ?int $clientVersionCode,
        array $platforms,
        array $policy
    ): array {
        $normalizedPlatform = in_array($platform, ['web', 'pwa', 'android', 'desktop'], true)
            ? $platform
            : 'web';

        $cleanClientVer = null;
        if (is_string($clientVersion)) {
            $candidate = ltrim(trim($clientVersion), 'vV ');
            if (preg_match('/^\d+(?:\.\d+){0,3}$/', $candidate)) {
                $cleanClientVer = $candidate;
            }
        }

        $webVersion = $platforms['web']['version'] ?? $policy['version'];
        $webMin = $platforms['web']['min_supported_version'] ?? $policy['minimum_supported_version'];
        $webUpdateAvailable = $cleanClientVer !== null && in_array($normalizedPlatform, ['web', 'pwa'], true)
            ? version_compare($cleanClientVer, $webVersion, '<')
            : false;

        $nativeUpdateAvailable = false;
        $belowMinimum = false;
        $effectivePriority = $policy['priority'] ?? self::PRIORITY_MINOR;

        if ($normalizedPlatform === 'android') {
            $android = $platforms['android'] ?? [];
            $remoteCode = $android['version_code'] ?? null;
            $minCode = $android['min_version_code'] ?? null;
            $minAndroidVer = $android['min_supported_version'] ?? null;
            if ($clientVersionCode !== null && $remoteCode !== null) {
                $nativeUpdateAvailable = $clientVersionCode < (int) $remoteCode;
                if ($minCode !== null && $clientVersionCode < (int) $minCode) {
                    $belowMinimum = true;
                }
            }
            if ($cleanClientVer !== null && is_string($minAndroidVer) && preg_match('/^\d+(?:\.\d+)*$/', $minAndroidVer)) {
                if (version_compare($cleanClientVer, $minAndroidVer, '<')) {
                    $belowMinimum = true;
                }
            }
            if ($nativeUpdateAvailable && !empty($android['priority'])) {
                $effectivePriority = $this->normalizePriority((string) $android['priority']);
            }
        } elseif ($normalizedPlatform === 'desktop') {
            $desktop = $platforms['desktop'] ?? [];
            $remoteDesktopVer = $desktop['version'] ?? null;
            $minDesktopVer = $desktop['min_supported_version'] ?? null;
            if ($cleanClientVer !== null && is_string($remoteDesktopVer) && preg_match('/^\d+(?:\.\d+)*$/', $remoteDesktopVer)) {
                $nativeUpdateAvailable = version_compare($cleanClientVer, $remoteDesktopVer, '<');
            }
            if ($cleanClientVer !== null && is_string($minDesktopVer) && preg_match('/^\d+(?:\.\d+)*$/', $minDesktopVer)) {
                if (version_compare($cleanClientVer, $minDesktopVer, '<')) {
                    $belowMinimum = true;
                }
            }
            if ($nativeUpdateAvailable && !empty($desktop['priority'])) {
                $effectivePriority = $this->normalizePriority((string) $desktop['priority']);
            }
        } else {
            if ($cleanClientVer !== null && is_string($webMin) && preg_match('/^\d+(?:\.\d+)*$/', $webMin)) {
                if (version_compare($cleanClientVer, $webMin, '<')) {
                    $belowMinimum = true;
                }
            }
        }

        if ($belowMinimum) {
            $effectivePriority = self::PRIORITY_CRITICAL;
        }

        return [
            'platform' => $normalizedPlatform,
            'compatible' => !$belowMinimum,
            'update_available' => $webUpdateAvailable || $nativeUpdateAvailable,
            'web_update_available' => $webUpdateAvailable,
            'native_update_available' => $nativeUpdateAvailable,
            'required' => $belowMinimum || $effectivePriority === self::PRIORITY_CRITICAL,
            'priority' => $effectivePriority,
        ];
    }

    /**
     * Build the centralized release manifest consumed by /pwa/version and /api/version.
     */
    public function getReleaseManifest(array $options = []): array
    {
        $baseUrl = isset($options['base_url']) && is_string($options['base_url']) ? $options['base_url'] : null;
        $platform = isset($options['platform']) && is_string($options['platform']) ? strtolower(trim($options['platform'])) : null;
        $clientVersion = isset($options['client_version']) && is_string($options['client_version']) ? $options['client_version'] : null;
        $clientVersionCode = isset($options['client_version_code']) && is_numeric($options['client_version_code']) ? (int) $options['client_version_code'] : null;
        $requestedChangelogVer = isset($options['requested_changelog_version']) && is_string($options['requested_changelog_version']) ? $options['requested_changelog_version'] : null;
        $apkFilePath = isset($options['apk_file_path']) && is_string($options['apk_file_path']) ? $options['apk_file_path'] : null;
        $includeLegacyApk = (bool) ($options['include_legacy_apk_keys'] ?? false);
        $includeInternals = (bool) ($options['include_internals'] ?? false);
        $includeCommit = array_key_exists('include_commit', $options) ? (bool) $options['include_commit'] : $includeInternals;
        $includeInstalledState = array_key_exists('include_installed_state', $options) ? (bool) $options['include_installed_state'] : true;
        $includeChangelog = (bool) ($options['include_changelog'] ?? false);
        $versionPrefixV = (bool) ($options['version_prefix_v'] ?? false);

        $latestVersion = $this->getLatestVersion();
        $installedVersion = $this->getInstalledVersion();
        $releaseId = $this->getReleaseId();
        $build = $this->getBuild();
        $swVersion = $this->getSwVersion();
        $releaseDate = $this->getReleaseDate();
        $policy = $this->getUpdatePolicy();
        $platforms = $this->getPlatformMetadata($baseUrl, $apkFilePath);
        $compatibility = $this->checkClientCompatibility($platform, $clientVersion, $clientVersionCode, $platforms, $policy);

        $swPath = public_path('sw.js');
        $swMtime = file_exists($swPath) ? (int) filemtime($swPath) : time();

        $changelogService = app(ChangelogService::class);
        $changelog = $includeChangelog ? $changelogService->getRelease($requestedChangelogVer ?: $latestVersion) : null;

        $releaseNotes = $policy['notes'];
        if (empty($releaseNotes)) {
            $knownReleases = config('changelog.releases', []);
            if (is_array($knownReleases) && array_key_exists($latestVersion, $knownReleases)) {
                $relEntry = $changelog ?? $changelogService->getRelease($latestVersion);
                $combined = array_merge(
                    (array) ($relEntry['security'] ?? []),
                    (array) ($relEntry['features'] ?? []),
                    (array) ($relEntry['improvements'] ?? []),
                    (array) ($relEntry['bugFixes'] ?? [])
                );
                $releaseNotes = array_values(array_slice(array_filter(array_unique($combined), static fn ($v) => is_string($v) && trim($v) !== ''), 0, 5));
            }
        }

        $versionTag = 'v' . ltrim($latestVersion, 'vV ');
        $payload = [
            'success'                   => true,
            'name'                      => config('version.name', 'Smart Classroom Attendance System'),
            'release_id'                => $releaseId,
            'version'                   => $versionPrefixV ? $versionTag : $latestVersion,
            'version_tag'               => $versionTag,
            'version_display'           => 'Version ' . $latestVersion,
            'build'                     => $build,
            'sw_version'                => $swVersion,
            'release_date'              => $releaseDate,
            'releaseDate'               => $releaseDate,
            'channel'                   => config('version.channel', 'stable'),
            'priority'                  => $policy['priority'],
            'minimum_supported_version' => $policy['minimum_supported_version'],
            'release_notes'             => $releaseNotes,
            'update'                    => $policy,
            'platforms'                 => $platforms,
            'compatibility'             => $compatibility,
        ];

        if ($includeInstalledState) {
            $payload['installed_version_tag'] = 'v' . ltrim($installedVersion, 'vV ');
            $payload['latest_version'] = $latestVersion;
            $payload['installed_version'] = $installedVersion;
            $payload['current_version'] = $installedVersion;
            $payload['is_up_to_date'] = $this->isUpToDate();
        }

        if ($includeCommit) {
            $payload['commit'] = $this->getCommit();
        }

        if ($includeChangelog) {
            $payload['timestamp'] = $swMtime;
            $payload['changelog'] = $changelog;
        }

        if ($includeLegacyApk) {
            $android = $platforms['android'];
            $payload['apk_version_code'] = $android['version_code'];
            $payload['apk_version_name'] = $android['version'];
            $payload['apk_download_url'] = $android['download_url'];
            $payload['apk_sha256'] = $android['sha256'];
            $payload['apk_size_bytes'] = $android['size_bytes'];
            $payload['apk_signing_cert_sha256'] = $android['signing_cert_sha256'];
        }

        if ($includeInternals) {
            $payload['environment'] = $this->getEnvironment();
            $payload['database_version'] = $this->getMigrationsCount();
        }

        return $payload;
    }

    /**
     * Compute a stable weak ETag for a release manifest payload.
     */
    public function computeManifestEtag(array $payload): string
    {
        $encoded = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '';
        return 'W/"' . substr(hash('sha256', $encoded), 0, 24) . '"';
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
                File::put($versionFile, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n", true);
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
        $policy = $this->getUpdatePolicy();

        return [
            'name'                     => config('version.name', 'Smart Classroom Attendance System'),
            'release_id'               => $this->getReleaseId(),
            'version'                  => $this->getLatestVersion(),
            'version_tag'              => $this->getVersionTag(),
            'version_display'          => $this->getVersionDisplay(),
            'build'                    => $this->getBuild(),
            'commit'                   => $this->getCommit(),
            'release_date'             => $this->getReleaseDate(),
            'release_date_formatted'   => $this->getFormattedReleaseDate(),
            'environment'              => $this->getEnvironment(),
            'channel'                  => config('version.channel', 'stable'),
            'priority'                 => $policy['priority'],
            'installed_version'        => $this->getInstalledVersion(),
            'current_version'          => $this->getInstalledVersion(),
            'latest_version'           => $this->getLatestVersion(),
            'is_up_to_date'            => $this->isUpToDate(),
            'update'                   => $policy,
            'platforms'                => $this->getPlatformMetadata(),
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

        // Keep the number short: after 9.1.99 comes 9.2.0. The same rule is in scripts/version-bump.php.
        if ($patch > 99) {
            $minor++;
            $patch = 0;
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
    public function createRelease(
        string $type = 'patch',
        ?string $explicitVersion = null,
        bool $installImmediately = true,
        string $updateMode = 'silent',
        ?string $priority = null,
        ?string $minimumSupportedVersion = null,
        ?string $reason = null,
        array $notes = []
    ): array {
        if (!in_array($updateMode, ['silent', 'announcement', 'critical'], true)) {
            throw new \InvalidArgumentException('Invalid update notification mode.');
        }
        if ($priority !== null && !in_array(strtolower(trim($priority)), [self::PRIORITY_MINOR, self::PRIORITY_MAJOR, self::PRIORITY_CRITICAL], true)) {
            throw new \InvalidArgumentException('Invalid update priority.');
        }
        if (!in_array($type, ['patch', 'minor', 'major', 'custom'], true)) {
            throw new \InvalidArgumentException('Invalid version bump type.');
        }

        $resolvedPriority = $priority !== null
            ? $this->normalizePriority($priority)
            : $this->modeToPriority($updateMode);
        $resolvedMode = $this->priorityToMode($resolvedPriority);

        $this->refresh();
        $existingFileData = $this->getFileData();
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
        $resolvedMin = $previousPolicy['minimum_supported_version'];
        if (is_string($minimumSupportedVersion) && trim($minimumSupportedVersion) !== '') {
            $cleanMin = $this->assertValidVersion($minimumSupportedVersion);
            if (version_compare($cleanMin, $targetVer, '<=')) {
                $resolvedMin = $cleanMin;
            }
        } elseif ($resolvedPriority === self::PRIORITY_CRITICAL) {
            $resolvedMin = $targetVer;
        }

        $cleanNotes = array_values(array_slice(array_filter(array_map(
            static fn ($n) => is_string($n) ? trim($n) : '',
            $notes
        ), static fn ($n) => $n !== ''), 0, 10));

        $existingPlatforms = is_array($existingFileData['platforms'] ?? null) ? $existingFileData['platforms'] : [];
        $buildDigits = preg_replace('/\D/', '', $targetBuild) ?: '1';
        $expectedSwVer = 'v' . $buildDigits;

        $platformsPayload = [
            'web' => [
                'version' => $targetVer,
                'build' => $targetBuild,
                'min_supported_version' => $resolvedMin,
            ],
            'pwa' => [
                'version' => $targetVer,
                'build' => $targetBuild,
                'sw_version' => $expectedSwVer,
                'min_supported_version' => $resolvedMin,
            ],
        ];
        if (isset($existingPlatforms['android']) && is_array($existingPlatforms['android'])) {
            $platformsPayload['android'] = $existingPlatforms['android'];
        }
        if (isset($existingPlatforms['desktop']) && is_array($existingPlatforms['desktop'])) {
            $platformsPayload['desktop'] = $existingPlatforms['desktop'];
        }

        // 2. Prepare payload (never place nested "commit" keys so start.sh sed only touches top-level commit)
        $versionPayload = [
            'version'           => $targetVer,
            'installed_version' => $targetInstalled,
            'release_id'        => $targetBuild,
            'build'             => $targetBuild,
            'commit'            => $commit,
            'release_date'      => $targetDate,
            'channel'           => $existingFileData['channel'] ?? 'stable',
            'name'              => config('version.name', 'Smart Classroom Attendance System'),
            'update'            => [
                'version' => $targetVer,
                'priority' => $resolvedPriority,
                'mode' => $resolvedMode,
                'minimum_supported_version' => $resolvedMin,
                'reason' => is_string($reason) && trim($reason) !== '' ? trim($reason) : null,
                'title' => null,
                'notes' => $cleanNotes,
            ],
            'platforms'         => $platformsPayload,
        ];

        if (!app()->runningUnitTests()) {
            config([
                'version.version'           => $targetVer,
                'version.release_id'        => $targetBuild,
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

        try {
            app(ReleaseNotificationService::class)->announce($targetBuild, $targetVer, $cleanNotes);
        } catch (\Throwable $e) {
            // The scheduled release watcher retries delivery if the notification
            // storage or realtime broadcaster is temporarily unavailable.
            Log::warning('Could not create notifications for the new app release.', [
                'release_id' => $targetBuild,
                'exception' => $e->getMessage(),
            ]);
        }

        return [
            'previous_version'  => $currentLatest,
            'version'           => $targetVer,
            'version_tag'       => 'v' . $targetVer,
            'version_display'   => 'Version ' . $targetVer,
            'release_id'        => $targetBuild,
            'build'             => $targetBuild,
            'commit'            => $commit,
            'sw_version'        => $newSwVersion,
            'release_date'      => $targetDate,
            'installed_version' => $this->getInstalledVersion(),
            'current_version'   => $this->getInstalledVersion(),
            'latest_version'    => $targetVer,
            'is_up_to_date'     => $this->isUpToDate(),
            'update'            => $this->getUpdatePolicy(),
            'platforms'         => $this->getPlatformMetadata(),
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
        $expectedSwVer = 'v' . (preg_replace('/\D/', '', $targetBuild) ?: '1');
        $payload['build'] = $targetBuild;
        $payload['release_id'] = $targetBuild;
        $payload['commit'] = $this->getCommit();
        if (isset($payload['platforms']['web']) && is_array($payload['platforms']['web'])) {
            $payload['platforms']['web']['build'] = $targetBuild;
        }
        if (isset($payload['platforms']['pwa']) && is_array($payload['platforms']['pwa'])) {
            $payload['platforms']['pwa']['build'] = $targetBuild;
            $payload['platforms']['pwa']['sw_version'] = $expectedSwVer;
        }

        $versionFile = base_path('version.json');
        $oldMtime = @filemtime($versionFile);
        $oldSize = @filesize($versionFile);
        try {
            File::put($versionFile, json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n", true);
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
     * Synchronize the web release only. Android version codes belong to built APKs.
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
            File::put($versionFile, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n", true);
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
