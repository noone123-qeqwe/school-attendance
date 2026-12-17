<?php

/** Verify that every web and native release manifest entry describes the current repo artifacts consistently. */
$root = dirname(__DIR__);
$readJson = static function (string $relative) use ($root): array {
    $data = json_decode((string) @file_get_contents($root . '/' . $relative), true);
    if (!is_array($data)) {
        fwrite(STDERR, "Invalid or missing {$relative}\n");
        exit(1);
    }
    return $data;
};

$release = $readJson('version.json');
$package = $readJson('package.json');
$lock = $readJson('package-lock.json');
$manifest = $readJson('public/manifest.json');
$version = $release['version'] ?? null;
$errors = [];

if (!is_string($version) || !preg_match('/^\d+\.\d+\.\d+$/', $version)) {
    $errors[] = 'version.json must contain a semantic web version';
}
foreach ([
    'version.json installed_version' => $release['installed_version'] ?? null,
    'package.json version' => $package['version'] ?? null,
    'package-lock.json version' => $lock['version'] ?? null,
    'package-lock.json root package version' => $lock['packages']['']['version'] ?? null,
    'public/manifest.json version' => $manifest['version'] ?? null,
] as $label => $actual) {
    if ($actual !== $version) {
        $errors[] = "{$label} does not match web version {$version}";
    }
}

if (empty($release['build'])) {
    $errors[] = 'version.json build is missing';
}

$updatePolicy = $release['update'] ?? null;
if (!is_array($updatePolicy)) {
    $errors[] = 'version.json update policy is missing';
} else {
    $expectedModeMap = ['minor' => 'silent', 'major' => 'announcement', 'critical' => 'critical'];
    $priority = $updatePolicy['priority'] ?? null;
    $mode = $updatePolicy['mode'] ?? null;
    if (!is_string($priority) || !isset($expectedModeMap[$priority])) {
        $errors[] = 'version.json update.priority must be minor, major, or critical';
    } elseif ($mode !== $expectedModeMap[$priority]) {
        $errors[] = "version.json update.mode ({$mode}) does not match priority ({$priority})";
    }
}

$worker = (string) @file_get_contents($root . '/public/sw.js');
$expectedCacheVersion = 'v' . preg_replace('/\D/', '', (string) ($release['build'] ?? ''));
if (!preg_match('/const CACHE_VERSION = [\x27\x22](v\d+)[\x27\x22];?/', $worker, $matches)) {
    $errors[] = 'Service worker cache version is missing';
} else {
    $cacheVersion = $matches[1];
    if (!preg_match('/const APP_VERSION = [\x27\x22]' . preg_quote((string) $version, '/') . '[\x27\x22];/', $worker)) {
        $errors[] = 'Service worker APP_VERSION does not match version.json';
    }
    if ($cacheVersion !== $expectedCacheVersion) {
        $errors[] = 'Service worker cache version does not match version.json build';
    }
    $backtick = chr(96);
    if (!str_contains($worker, 'const CACHE_NAME = ' . $backtick . 'attendance-' . '$' . '{CACHE_VERSION}' . $backtick . ';')
        || !str_contains($worker, 'const RUNTIME_CACHE_NAME = ' . $backtick . 'attendance-runtime-' . '$' . '{CACHE_VERSION}' . $backtick . ';')) {
        $errors[] = 'Service worker cache names do not derive from its cache version';
    }
}

$platforms = $release['platforms'] ?? null;
if (!is_array($platforms)) {
    $errors[] = 'version.json platforms map is missing';
} else {
    if (($platforms['web']['version'] ?? null) !== $version || ($platforms['web']['build'] ?? null) !== ($release['build'] ?? null)) {
        $errors[] = 'version.json platforms.web does not match release version/build';
    }
    if (($platforms['pwa']['version'] ?? null) !== $version
        || ($platforms['pwa']['build'] ?? null) !== ($release['build'] ?? null)
        || ($platforms['pwa']['sw_version'] ?? null) !== $expectedCacheVersion) {
        $errors[] = 'version.json platforms.pwa does not match release version/build/sw_version';
    }

    // Android manifest validation against build.gradle and APK
    $gradlePath = $root . '/apps/android_app/app/build.gradle';
    if (is_file($gradlePath)) {
        $gradle = (string) file_get_contents($gradlePath);
        if (preg_match('/\bversionCode\s+(\d+)/', $gradle, $cm) && preg_match('/\bversionName\s+["\']([^"\']+)["\']/', $gradle, $nm)) {
            $android = $platforms['android'] ?? [];
            if ((int) ($android['version_code'] ?? -1) !== (int) $cm[1]) {
                $errors[] = "platforms.android.version_code does not match build.gradle versionCode {$cm[1]}";
            }
            if (($android['version'] ?? null) !== $nm[1]) {
                $errors[] = "platforms.android.version does not match build.gradle versionName {$nm[1]}";
            }
        }
    }

    $apkPath = $root . '/public/downloads/SmartAttendance.apk';
    if (is_file($apkPath)) {
        $android = $platforms['android'] ?? [];
        $apkUrl = (string) ($android['download_url'] ?? '');
        if ($apkUrl === '/download/apk' || str_ends_with($apkUrl, '/download/apk')) {
            $actualHash = hash_file('sha256', $apkPath);
            $actualSize = filesize($apkPath);
            if (($android['sha256'] ?? null) !== $actualHash) {
                $errors[] = 'platforms.android.sha256 does not match public/downloads/SmartAttendance.apk';
            }
            if ((int) ($android['size_bytes'] ?? -1) !== (int) $actualSize) {
                $errors[] = 'platforms.android.size_bytes does not match public/downloads/SmartAttendance.apk';
            }
        }
    }

    // Desktop manifest validation against SmartAttendance.csproj
    $csprojPath = $root . '/apps/desktop_app/SmartAttendance.csproj';
    if (is_file($csprojPath)) {
        $csproj = (string) file_get_contents($csprojPath);
        if (preg_match('/<Version>([^<]+)<\/Version>/i', $csproj, $dm)) {
            $desktop = $platforms['desktop'] ?? [];
            if (($desktop['version'] ?? null) !== trim($dm[1])) {
                $errors[] = "platforms.desktop.version does not match SmartAttendance.csproj version {$dm[1]}";
            }
            if (!empty($desktop['download_url'])) {
                $dUrl = (string) $desktop['download_url'];
                if (!str_starts_with($dUrl, 'https://') && !str_starts_with($dUrl, '/download/')) {
                    $errors[] = 'platforms.desktop.download_url must use https:// or /download/';
                }
                if (empty($desktop['sha256']) || !preg_match('/^[a-f0-9]{64}$/i', (string) $desktop['sha256'])) {
                    $errors[] = 'platforms.desktop.sha256 must be a valid 64-char hex digest when download_url is set';
                }
            }
        }
    }
}

if ($errors) {
    foreach ($errors as $error) {
        fwrite(STDERR, "Release manifest error: {$error}\n");
    }
    exit(1);
}

echo "Release {$version} ({$release['build']}) is consistent across web, PWA, Android, and desktop manifests.\n";
