<?php

/**
 * Synchronize native Android APK and Windows Desktop metadata inside version.json
 * without mutating the web/PWA release version.
 *
 * Usage:
 *   php scripts/sync-native-release.php --android [--apk=public/downloads/SmartAttendance.apk] [--priority=minor|major|critical] [--min-version-code=20940] [--notes="..."]
 *   php scripts/sync-native-release.php --desktop [--download-url=https://...] [--package-file=...] [--sha256=...] [--size-bytes=...] [--priority=minor|major|critical] [--min-version=2.3.0] [--notes="..."]
 */

$rootDir = dirname(__DIR__);
$versionJsonPath = $rootDir . DIRECTORY_SEPARATOR . 'version.json';

$options = getopt('', [
    'android',
    'desktop',
    'apk:',
    'cert-sha256:',
    'download-url:',
    'sha256:',
    'size-bytes:',
    'package-file:',
    'package-type:',
    'priority:',
    'min-version:',
    'min-version-code:',
    'notes:',
    'dry-run',
    'help',
]);

if (isset($options['help']) || (!isset($options['android']) && !isset($options['desktop']))) {
    echo "Smart Attendance - Native Release Metadata Sync\n";
    echo "Usage:\n";
    echo "  php scripts/sync-native-release.php [--android] [--desktop] [options]\n";
    exit(isset($options['help']) ? 0 : 1);
}

$rawJson = @file_get_contents($versionJsonPath);
$versionData = is_string($rawJson) ? json_decode($rawJson, true) : null;
if (!is_array($versionData)) {
    fwrite(STDERR, "Missing or invalid version.json\n");
    exit(1);
}

$platforms = is_array($versionData['platforms'] ?? null) ? $versionData['platforms'] : [];
$isDryRun = isset($options['dry-run']);

$priority = isset($options['priority']) ? strtolower(trim((string) $options['priority'])) : null;
if ($priority !== null && !in_array($priority, ['minor', 'major', 'critical'], true)) {
    fwrite(STDERR, "Invalid --priority '{$priority}'. Allowed: minor, major, critical.\n");
    exit(1);
}

$parseNotes = static function (?string $raw): ?array {
    if ($raw === null || trim($raw) === '') {
        return null;
    }
    $decoded = @json_decode($raw, true);
    $items = is_array($decoded) ? $decoded : (preg_split('/\r?\n|\|/', $raw) ?: []);
    $clean = [];
    foreach ($items as $item) {
        if (is_string($item) && trim($item) !== '') {
            $clean[] = trim($item);
        }
    }
    return array_values(array_slice(array_unique($clean), 0, 10));
};

$cliNotes = $parseNotes(isset($options['notes']) ? (string) $options['notes'] : null);

if (isset($options['android'])) {
    $gradlePath = $rootDir . DIRECTORY_SEPARATOR . 'apps' . DIRECTORY_SEPARATOR . 'android_app' . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'build.gradle';
    if (!is_file($gradlePath)) {
        fwrite(STDERR, "Missing Android build.gradle at {$gradlePath}\n");
        exit(1);
    }
    $gradle = (string) file_get_contents($gradlePath);
    if (!preg_match('/\bversionCode\s+(\d+)/', $gradle, $codeMatch)
        || !preg_match('/\bversionName\s+["\']([^"\']+)["\']/', $gradle, $nameMatch)) {
        fwrite(STDERR, "Unable to parse versionCode and versionName from build.gradle\n");
        exit(1);
    }

    $apkRel = isset($options['apk']) ? (string) $options['apk'] : 'public/downloads/SmartAttendance.apk';
    $apkPath = str_starts_with($apkRel, DIRECTORY_SEPARATOR) || preg_match('/^[A-Za-z]:[\\\\\/]/', $apkRel)
        ? $apkRel
        : $rootDir . DIRECTORY_SEPARATOR . str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $apkRel);

    $existingAndroid = is_array($platforms['android'] ?? null) ? $platforms['android'] : [];
    $sha256 = is_file($apkPath) ? (@hash_file('sha256', $apkPath) ?: null) : ($existingAndroid['sha256'] ?? null);
    $sizeBytes = is_file($apkPath) ? @filesize($apkPath) : ($existingAndroid['size_bytes'] ?? null);

    $certSha256 = isset($options['cert-sha256']) ? strtoupper(trim((string) $options['cert-sha256'])) : ($existingAndroid['signing_cert_sha256'] ?? null);
    if (empty($certSha256)) {
        $assetLinksPath = $rootDir . DIRECTORY_SEPARATOR . 'public' . DIRECTORY_SEPARATOR . '.well-known' . DIRECTORY_SEPARATOR . 'assetlinks.json';
        if (is_file($assetLinksPath)) {
            $links = json_decode((string) file_get_contents($assetLinksPath), true);
            if (is_array($links) && !empty($links[0]['target']['sha256_cert_fingerprints'][0])) {
                $certSha256 = strtoupper((string) $links[0]['target']['sha256_cert_fingerprints'][0]);
            }
        }
    }

    $downloadUrl = isset($options['download-url']) ? trim((string) $options['download-url']) : ($existingAndroid['download_url'] ?? '/download/apk');
    $minVersionCode = isset($options['min-version-code']) && is_numeric($options['min-version-code'])
        ? (int) $options['min-version-code']
        : ($existingAndroid['min_version_code'] ?? null);
    $minVersion = isset($options['min-version']) && trim((string) $options['min-version']) !== ''
        ? ltrim(trim((string) $options['min-version']), 'vV ')
        : ($existingAndroid['min_supported_version'] ?? null);

    $platforms['android'] = [
        'version' => $nameMatch[1],
        'version_code' => (int) $codeMatch[1],
        'min_version_code' => $minVersionCode,
        'min_supported_version' => $minVersion,
        'priority' => $priority ?? ($existingAndroid['priority'] ?? 'minor'),
        'download_url' => $downloadUrl,
        'sha256' => $sha256,
        'size_bytes' => is_numeric($sizeBytes) ? (int) $sizeBytes : null,
        'signing_cert_sha256' => $certSha256,
        'distribution' => $existingAndroid['distribution'] ?? 'direct',
        'release_notes' => $cliNotes ?? ($existingAndroid['release_notes'] ?? []),
    ];

    echo "Android synced: v{$platforms['android']['version']} (versionCode {$platforms['android']['version_code']})\n";
}

if (isset($options['desktop'])) {
    $csprojPath = $rootDir . DIRECTORY_SEPARATOR . 'apps' . DIRECTORY_SEPARATOR . 'desktop_app' . DIRECTORY_SEPARATOR . 'SmartAttendance.csproj';
    if (!is_file($csprojPath)) {
        fwrite(STDERR, "Missing SmartAttendance.csproj at {$csprojPath}\n");
        exit(1);
    }
    $csproj = (string) file_get_contents($csprojPath);
    if (!preg_match('/<Version>([^<]+)<\/Version>/i', $csproj, $verMatch)) {
        fwrite(STDERR, "Unable to parse <Version> from SmartAttendance.csproj\n");
        exit(1);
    }

    $existingDesktop = is_array($platforms['desktop'] ?? null) ? $platforms['desktop'] : [];
    $pkgFile = isset($options['package-file']) ? (string) $options['package-file'] : null;
    $sha256 = isset($options['sha256']) ? strtolower(trim((string) $options['sha256'])) : ($existingDesktop['sha256'] ?? null);
    $sizeBytes = isset($options['size-bytes']) && is_numeric($options['size-bytes'])
        ? (int) $options['size-bytes']
        : ($existingDesktop['size_bytes'] ?? null);

    if ($pkgFile !== null && is_file($pkgFile)) {
        $sha256 = @hash_file('sha256', $pkgFile) ?: $sha256;
        $sizeBytes = @filesize($pkgFile) ?: $sizeBytes;
    }

    $downloadUrl = isset($options['download-url'])
        ? (trim((string) $options['download-url']) !== '' ? trim((string) $options['download-url']) : null)
        : ($existingDesktop['download_url'] ?? null);
    $minVersion = isset($options['min-version']) && trim((string) $options['min-version']) !== ''
        ? ltrim(trim((string) $options['min-version']), 'vV ')
        : ($existingDesktop['min_supported_version'] ?? null);
    $packageType = isset($options['package-type']) ? strtolower(trim((string) $options['package-type'])) : ($existingDesktop['package_type'] ?? 'zip');

    $platforms['desktop'] = [
        'version' => trim($verMatch[1]),
        'min_supported_version' => $minVersion,
        'priority' => $priority ?? ($existingDesktop['priority'] ?? 'minor'),
        'download_url' => $downloadUrl,
        'sha256' => $sha256,
        'size_bytes' => is_numeric($sizeBytes) ? (int) $sizeBytes : null,
        'package_type' => in_array($packageType, ['zip', 'exe'], true) ? $packageType : 'zip',
        'distribution' => $existingDesktop['distribution'] ?? 'github-releases',
        'release_notes' => $cliNotes ?? ($existingDesktop['release_notes'] ?? []),
    ];

    echo "Desktop synced: v{$platforms['desktop']['version']}\n";
}

$versionData['platforms'] = $platforms;

if (!$isDryRun) {
    file_put_contents(
        $versionJsonPath,
        json_encode($versionData, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n"
    );
    echo "Updated version.json.\n";
} else {
    echo "Dry run complete (version.json untouched).\n";
}

exit(0);
