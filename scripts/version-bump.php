<?php

/**
 * Automated Application Versioning Script
 *
 * Increments the web release version after the release workflow has passed its checks.
 * Single source of truth: version.json
 * Synchronizes:
 *   - version.json (preserving native platforms.android / platforms.desktop entries)
 *   - package.json
 *   - package-lock.json
 *   - public/manifest.json
 *   - public/sw.js (Service Worker cache version)
 *
 * Usage:
 *   php scripts/version-bump.php [--type=patch|minor|major] [--set=2.4.7] [--priority=minor|major|critical] [--min-version=<ver>] [--reason=<text>] [--notes=<text>] [--ci --release] [--dry-run]
 */

// The release server runs on UTC, which is still the day before until 8 AM at the school.
date_default_timezone_set('Asia/Manila');

$rootDir = dirname(__DIR__);
$versionJsonPath = $rootDir . DIRECTORY_SEPARATOR . 'version.json';
$packageJsonPath = $rootDir . DIRECTORY_SEPARATOR . 'package.json';
$packageLockPath = $rootDir . DIRECTORY_SEPARATOR . 'package-lock.json';
$manifestJsonPath = $rootDir . DIRECTORY_SEPARATOR . 'public' . DIRECTORY_SEPARATOR . 'manifest.json';
$swJsPath = $rootDir . DIRECTORY_SEPARATOR . 'public' . DIRECTORY_SEPARATOR . 'sw.js';

// Parse CLI arguments
$options = getopt('', ['type:', 'set:', 'priority:', 'mode:', 'min-version:', 'reason:', 'notes:', 'ci', 'release', 'dry-run', 'help']);

if (isset($options['help'])) {
    echo "Smart Attendance - Automated Application Versioning\n";
    echo "Usage:\n";
    echo "  php scripts/version-bump.php [options]\n\n";
    echo "Options:\n";
    echo "  --type=patch|minor|major     Increment type (default: patch)\n";
    echo "  --set=<version>              Explicitly set semantic version (e.g. 2.4.7)\n";
    echo "  --priority=minor|major|critical  Update priority (default: minor, or major when --type=major)\n";
    echo "  --mode=silent|announcement|critical  Legacy alias for priority\n";
    echo "  --min-version=<version>      Minimum supported client version\n";
    echo "  --reason=<text>              Explanation for major/critical update\n";
    echo "  --notes=<text>               Release notes separated by '|' or newlines\n";
    echo "  --ci                         Populate GitHub Actions \$GITHUB_OUTPUT\n";
    echo "  --release                    Authorize a version bump from a release workflow\n";
    echo "  --dry-run                    Compute version changes without writing to disk\n";
    echo "  --help                       Show this help message\n";
    exit(0);
}

$type = isset($options['type']) ? strtolower(trim((string) $options['type'])) : 'patch';
$explicitVersion = isset($options['set']) ? trim((string) $options['set']) : null;
$rawPriority = isset($options['priority']) ? strtolower(trim((string) $options['priority'])) : null;
$rawMode = isset($options['mode']) ? strtolower(trim((string) $options['mode'])) : null;
$minVersion = isset($options['min-version']) ? ltrim(trim((string) $options['min-version']), 'vV ') : null;
$reason = isset($options['reason']) ? trim((string) $options['reason']) : null;
$rawNotes = isset($options['notes']) ? trim((string) $options['notes']) : null;
$isCi = isset($options['ci']);
$isRelease = isset($options['release']);
$isDryRun = isset($options['dry-run']);

$modeToPriority = ['silent' => 'minor', 'announcement' => 'major', 'critical' => 'critical'];
$priorityToMode = ['minor' => 'silent', 'major' => 'announcement', 'critical' => 'critical'];

if ($rawPriority !== null && $rawPriority !== '') {
    if (!isset($priorityToMode[$rawPriority])) {
        fwrite(STDERR, "Invalid --priority '{$rawPriority}'. Expected minor, major, or critical.\n");
        exit(1);
    }
    $priority = $rawPriority;
} elseif ($rawMode !== null && $rawMode !== '') {
    if (!isset($modeToPriority[$rawMode])) {
        fwrite(STDERR, "Invalid --mode '{$rawMode}'. Expected silent, announcement, or critical.\n");
        exit(1);
    }
    $priority = $modeToPriority[$rawMode];
} else {
    $priority = $type === 'major' ? 'major' : 'minor';
}
$updateMode = $priorityToMode[$priority];

// GitHub Actions may publish a version only after verification succeeds and
// the release workflow explicitly supplies --release. Local CLI usage is
// unaffected.
if ($isCi && getenv('GITHUB_ACTIONS') === 'true' && !$isRelease) {
    echo "Skipping version bump: an explicit --release flag is required in GitHub Actions.\n";
    $githubOutput = getenv('GITHUB_OUTPUT');
    if ($githubOutput) {
        file_put_contents($githubOutput, "bumped=false\n", FILE_APPEND);
    }
    exit(0);
}

// 1. Read current version from version.json (Single Source of Truth)
$versionData = [];
$currentVersion = '1.0.0'; // Default baseline
if (file_exists($versionJsonPath)) {
    $raw = @file_get_contents($versionJsonPath);
    if (!empty($raw)) {
        $decoded = @json_decode($raw, true);
        if (is_array($decoded)) {
            $versionData = $decoded;
            if (!empty($decoded['version'])) {
                $currentVersion = ltrim(trim((string) $decoded['version']), 'vV ');
            }
        }
    }
}

// 2. Compute New Version using Semantic Versioning (MAJOR.MINOR.PATCH)
if (!empty($explicitVersion)) {
    $newVersion = ltrim(trim($explicitVersion), 'vV ');
} else {
    if (is_numeric($currentVersion) && !str_contains($currentVersion, '.')) {
        $newVersion = (string) ((int) $currentVersion + 1);
    } else {
        $parts = explode('.', $currentVersion);
        while (count($parts) < 3) {
            $parts[] = '0';
        }

        $major = (int) $parts[0];
        $minor = (int) $parts[1];
        $patch = (int) $parts[2];

        switch ($type) {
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

        // Keep the number short: after 9.1.99 comes 9.2.0. The same rule is in VersionService::incrementSemver.
        if ($patch > 99) {
            $minor++;
            $patch = 0;
        }

        $newVersion = "{$major}.{$minor}.{$patch}";
    }
}

// Guarantee strictly ascending progression (never reset to an older value)
if (version_compare($newVersion, $currentVersion, '<=')) {
    $parts = explode('.', $currentVersion);
    while (count($parts) < 3) {
        $parts[] = '0';
    }
    $parts[2] = ((int) $parts[2]) + 1;
    $newVersion = implode('.', $parts);
}

// 3. Compute Build Identifier and Git Commit
$todayPrefix = date('Ymd');
$currentBuild = $versionData['build'] ?? '';
$buildSeq = 1;
if (str_starts_with($currentBuild, $todayPrefix . '.')) {
    $buildSeq = ((int) substr($currentBuild, strlen($todayPrefix) + 1)) + 1;
}
$newBuild = sprintf('%s.%03d', $todayPrefix, $buildSeq);
$releaseDate = date('Y-m-d');

$gitCommit = $versionData['commit'] ?? 'prod';
$headFile = $rootDir . DIRECTORY_SEPARATOR . '.git' . DIRECTORY_SEPARATOR . 'HEAD';
if (file_exists($headFile)) {
    $headContent = trim((string) @file_get_contents($headFile));
    if (str_starts_with($headContent, 'ref:')) {
        $refPath = $rootDir . DIRECTORY_SEPARATOR . '.git' . DIRECTORY_SEPARATOR . trim(substr($headContent, 4));
        if (file_exists($refPath)) {
            $gitCommit = substr(trim((string) @file_get_contents($refPath)), 0, 7);
        }
    } elseif (strlen($headContent) >= 7) {
        $gitCommit = substr($headContent, 0, 7);
    }
}

// 4. Service Worker cache version derives from the release build identifier.
$newSwVersion = 'v' . preg_replace('/\D/', '', $newBuild);
if (file_exists($swJsPath)) {
    $swContent = (string) @file_get_contents($swJsPath);
    if (!$isDryRun) {
        $swContent = preg_replace(
            '/const\s+APP_VERSION\s*=\s*[\'"][^\'"]+[\'"];/',
            "const APP_VERSION = '{$newVersion}';",
            $swContent
        );
        $swContent = preg_replace(
            '/const\s+CACHE_VERSION\s*=\s*[\'"][^\'"]+[\'"];/',
            "const CACHE_VERSION = '{$newSwVersion}';",
            $swContent
        );
        $swContent = preg_replace('/\/\*\s*BUMP_TIMESTAMP:.*?\*\/\s*/s', '', $swContent);
        @file_put_contents($swJsPath, $swContent);
    }
}

// 5. Parse notes & minimum supported version
$notes = [];
if ($rawNotes !== null && $rawNotes !== '') {
    $decodedNotes = @json_decode($rawNotes, true);
    if (is_array($decodedNotes)) {
        $candidates = $decodedNotes;
    } else {
        $candidates = preg_split('/\r?\n|\|/', $rawNotes) ?: [];
    }
    foreach ($candidates as $item) {
        if (is_string($item) && trim($item) !== '') {
            $notes[] = trim($item);
        }
    }
    $notes = array_values(array_slice(array_unique($notes), 0, 10));
}

$existingMin = $versionData['update']['minimum_supported_version'] ?? null;
$resolvedMin = null;
if ($minVersion !== null && $minVersion !== '' && preg_match('/^\d+(\.\d+){0,3}$/', $minVersion) && version_compare($minVersion, $newVersion, '<=')) {
    $resolvedMin = $minVersion;
} elseif ($priority === 'critical') {
    $resolvedMin = $newVersion;
} elseif (is_string($existingMin) && preg_match('/^\d+(\.\d+){0,3}$/', $existingMin) && version_compare($existingMin, $newVersion, '<=')) {
    $resolvedMin = $existingMin;
}

// Preserve native platforms while updating web and pwa
$existingPlatforms = is_array($versionData['platforms'] ?? null) ? $versionData['platforms'] : [];
$platformsPayload = [
    'web' => [
        'version' => $newVersion,
        'build' => $newBuild,
        'min_supported_version' => $resolvedMin,
    ],
    'pwa' => [
        'version' => $newVersion,
        'build' => $newBuild,
        'sw_version' => $newSwVersion,
        'min_supported_version' => $resolvedMin,
    ],
];
if (isset($existingPlatforms['android']) && is_array($existingPlatforms['android'])) {
    $platformsPayload['android'] = $existingPlatforms['android'];
}
if (isset($existingPlatforms['desktop']) && is_array($existingPlatforms['desktop'])) {
    $platformsPayload['desktop'] = $existingPlatforms['desktop'];
}

$newVersionData = [
    'version' => $newVersion,
    'installed_version' => $newVersion,
    'release_id' => $newBuild,
    'build' => $newBuild,
    'commit' => $gitCommit,
    'release_date' => $releaseDate,
    'channel' => $versionData['channel'] ?? 'stable',
    'name' => $versionData['name'] ?? 'Smart Classroom Attendance System',
    'update' => [
        'version' => $newVersion,
        'priority' => $priority,
        'mode' => $updateMode,
        'minimum_supported_version' => $resolvedMin,
        'reason' => $reason !== '' ? $reason : null,
        'title' => null,
        'notes' => $notes,
    ],
    'platforms' => $platformsPayload,
];

if (!$isDryRun) {
    file_put_contents(
        $versionJsonPath,
        json_encode($newVersionData, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n"
    );
}

// 6. Update package.json
if (file_exists($packageJsonPath) && !$isDryRun) {
    $pkg = (string) file_get_contents($packageJsonPath);
    $pkg = preg_replace('/"version"\s*:\s*"[^"]+"/', "\"version\": \"{$newVersion}\"", $pkg);
    file_put_contents($packageJsonPath, $pkg);
}

// 7. Update package-lock.json
if (file_exists($packageLockPath) && !$isDryRun) {
    $lockContents = (string) file_get_contents($packageLockPath);
    $lock = json_decode($lockContents, true);
    if (!is_array($lock) || !isset($lock['packages'][''])) {
        fwrite(STDERR, "Cannot update invalid package-lock.json\n");
        exit(1);
    }
    $updatedLock = preg_replace_callback(
        '/"version"\s*:\s*"[^"]+"/',
        static fn () => '"version": "' . $newVersion . '"',
        $lockContents,
        2,
        $replacements
    );
    $updatedData = json_decode((string) $updatedLock, true);
    if ($replacements !== 2 || ($updatedData['version'] ?? null) !== $newVersion
        || ($updatedData['packages']['']['version'] ?? null) !== $newVersion) {
        fwrite(STDERR, "Cannot update package-lock.json root versions\n");
        exit(1);
    }
    file_put_contents($packageLockPath, $updatedLock);
}

// 8. Update manifest.json
if (file_exists($manifestJsonPath) && !$isDryRun) {
    $manifest = (string) file_get_contents($manifestJsonPath);
    $manifest = preg_replace('/"version"\s*:\s*"[^"]+"/', "\"version\": \"{$newVersion}\"", $manifest);
    file_put_contents($manifestJsonPath, $manifest);
}

// 9. Output Summary & Results
echo "\n==================================================\n";
echo "   AUTOMATIC APPLICATION VERSION BUMP APPLIED    \n";
echo "==================================================\n";
echo "  Previous Version : v{$currentVersion}\n";
echo "  New Version      : v{$newVersion}\n";
echo "  Priority / Mode  : {$priority} ({$updateMode})\n";
echo "  Build / Release  : {$newBuild}\n";
echo "  Git Commit       : {$gitCommit}\n";
echo "  SW Cache Version : {$newSwVersion}\n";
echo "  Release Date     : {$releaseDate}\n";
echo "  Dry Run          : " . ($isDryRun ? "YES (files untouched)" : "NO (files updated)") . "\n";
echo "==================================================\n";
echo "Synchronized files:\n";
echo "  [✓] " . basename($versionJsonPath) . "\n";
echo "  [✓] " . basename($packageJsonPath) . "\n";
echo "  [✓] " . basename($packageLockPath) . "\n";
echo "  [✓] public/" . basename($manifestJsonPath) . "\n";
echo "  [✓] public/" . basename($swJsPath) . "\n\n";

// 10. If in GitHub Actions CI mode, output to GITHUB_OUTPUT environment file
if ($isCi || getenv('GITHUB_ACTIONS') === 'true') {
    $githubOutput = getenv('GITHUB_OUTPUT');
    if ($githubOutput && file_exists($githubOutput)) {
        $lines = [
            "new_version={$newVersion}",
            "previous_version={$currentVersion}",
            "new_version_tag=v{$newVersion}",
            "new_build={$newBuild}",
            "new_sw_version={$newSwVersion}",
            "priority={$priority}",
            "bumped=true",
        ];
        @file_put_contents($githubOutput, implode("\n", $lines) . "\n", FILE_APPEND);
        echo "GitHub Actions \$GITHUB_OUTPUT populated successfully.\n";
    }
}

exit(0);
