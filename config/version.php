<?php

$versionFile = base_path('version.json');
$versionData = [];

if (file_exists($versionFile)) {
    $raw = @file_get_contents($versionFile);
    if (!empty($raw)) {
        $decoded = @json_decode($raw, true);
        if (is_array($decoded)) {
            $versionData = $decoded;
        }
    }
}

return [
    /*
    |--------------------------------------------------------------------------
    | Application Release Version & Build Configuration
    |--------------------------------------------------------------------------
    |
    | Single centralized source of truth for the application version.
    | Reads from root version.json with optional environment overrides.
    |
    */
    'version_override' => env('APP_VERSION', env('APP_LATEST_VERSION')),
    'installed_version_override' => env('APP_INSTALLED_VERSION'),
    'version' => env('APP_VERSION', env('APP_LATEST_VERSION', $versionData['version'] ?? '1.0.0')),
    'installed_version' => env('APP_INSTALLED_VERSION', $versionData['installed_version'] ?? ($versionData['version'] ?? '1.0.0')),
    'release_id' => env('APP_RELEASE_ID', $versionData['release_id'] ?? ($versionData['build'] ?? date('Ymd') . '.001')),
    'build' => env('APP_BUILD', $versionData['build'] ?? date('Ymd') . '.001'),
    'commit' => env('RENDER_GIT_COMMIT')
        ? substr(env('RENDER_GIT_COMMIT'), 0, 7)
        : (env('RAILWAY_GIT_COMMIT_SHA')
            ? substr(env('RAILWAY_GIT_COMMIT_SHA'), 0, 7)
            : env('APP_COMMIT', $versionData['commit'] ?? null)),
    'release_date' => env('APP_RELEASE_DATE', $versionData['release_date'] ?? date('Y-m-d')),
    'channel' => env('APP_CHANNEL', $versionData['channel'] ?? 'stable'),
    'name' => env('APP_DISPLAY_NAME', $versionData['name'] ?? 'Smart Classroom Attendance System'),
    'desktop' => [
        'version' => env('DESKTOP_UPDATE_VERSION'),
        'download_url' => env('DESKTOP_UPDATE_DOWNLOAD_URL'),
        'sha256' => env('DESKTOP_UPDATE_SHA256'),
        'size_bytes' => env('DESKTOP_UPDATE_SIZE_BYTES') !== null ? (int) env('DESKTOP_UPDATE_SIZE_BYTES') : null,
        'min_supported_version' => env('DESKTOP_MIN_SUPPORTED_VERSION'),
        'priority' => env('DESKTOP_UPDATE_PRIORITY'),
    ],
];
