<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;

class Setting extends Model
{
    private const CACHE_KEY = 'app_settings_map_v1';
    private const CACHE_TTL_SECONDS = 300;
    private const LARGE_KEYS = [
        'privacy_policy_content',
        'terms_content',
    ];

    protected $fillable = ['key', 'value'];

    /**
     * In-memory cache for settings within the request lifecycle.
     */
    protected static array $runtimeCache = [];
    protected static bool $allLoaded = false;

    private static function largeCacheKey(string $key): string
    {
        return 'app_setting_large_v1:' . $key;
    }

    private static function forgetPersistentCacheForKey(string $key): void
    {
        try {
            if (in_array($key, self::LARGE_KEYS, true)) {
                Cache::forget(self::largeCacheKey($key));
            } else {
                Cache::forget(self::CACHE_KEY);
            }
        } catch (\Throwable) {
            // Cache store might not be ready during early bootstrap/migrations
        }
    }

    protected static function booted(): void
    {
        static::saved(function ($setting) {
            $key = (string) $setting->key;
            self::$runtimeCache[$key] = $setting->value;
            self::forgetPersistentCacheForKey($key);
            if (str_starts_with($key, 'feature.')) {
                try {
                    Cache::forget('application_feature_flags');
                } catch (\Throwable) {
                }
                \App\Services\FeatureFlagService::flushRuntimeCache();
            }
        });

        static::deleted(function ($setting) {
            $key = (string) $setting->key;
            unset(self::$runtimeCache[$key]);
            self::forgetPersistentCacheForKey($key);
            if (str_starts_with($key, 'feature.')) {
                try {
                    Cache::forget('application_feature_flags');
                } catch (\Throwable) {
                }
                \App\Services\FeatureFlagService::flushRuntimeCache();
            }
        });
    }

    /**
     * Helper method to get a setting value with an optional default.
     */
    public static function get(string $key, $default = null)
    {
        if (app()->runningUnitTests()) {
            try {
                $item = self::where('key', $key)->first(['value']);
                return $item ? $item->value : $default;
            } catch (\Throwable $e) {
                return $default;
            }
        }

        if (array_key_exists($key, self::$runtimeCache)) {
            return self::$runtimeCache[$key];
        }

        // Fetch and cache large legal HTML payloads individually on demand so
        // everyday pages never deserialize tens of kilobytes of unused policy HTML.
        if (in_array($key, self::LARGE_KEYS, true)) {
            try {
                $entry = Cache::remember(self::largeCacheKey($key), self::CACHE_TTL_SECONDS, static function () use ($key): array {
                    $item = self::where('key', $key)->first(['value']);
                    return [
                        'found' => $item !== null,
                        'value' => $item?->value,
                    ];
                });

                if (is_array($entry) && ($entry['found'] ?? false) === true) {
                    self::$runtimeCache[$key] = $entry['value'];
                    return $entry['value'];
                }
            } catch (\Throwable $e) {
                // Table or cache store might not exist yet during migrations
            }

            return $default;
        }

        if (!self::$allLoaded) {
            try {
                $map = Cache::remember(self::CACHE_KEY, self::CACHE_TTL_SECONDS, static function (): array {
                    return self::query()
                        ->whereNotIn('key', self::LARGE_KEYS)
                        ->pluck('value', 'key')
                        ->all();
                });

                if (is_array($map)) {
                    self::$runtimeCache = self::$runtimeCache + $map;
                    self::$allLoaded = true;
                }
            } catch (\Throwable $e) {
                // Table might not exist yet during migrations
            }
        }

        if (array_key_exists($key, self::$runtimeCache)) {
            return self::$runtimeCache[$key];
        }

        return $default;
    }

    public static function set(string $key, $value, bool $syncVersionFile = true)
    {
        self::$runtimeCache[$key] = $value;
        self::forgetPersistentCacheForKey($key);
        if (str_starts_with($key, 'feature.')) {
            try {
                Cache::forget('application_feature_flags');
            } catch (\Throwable) {
            }
            \App\Services\FeatureFlagService::flushRuntimeCache();
        }

        // Only the version settings: writing the file for every setting breaks it when tests run side by side.
        if ($syncVersionFile && in_array($key, ['installed_version', 'latest_version', 'system_version'], true) && app()->runningUnitTests()) {
            try {
                $versionFile = base_path('version.json');
                if (\Illuminate\Support\Facades\File::exists($versionFile)) {
                    $raw = @file_get_contents($versionFile);
                    $data = !empty($raw) ? @json_decode($raw, true) : [];
                    if (!is_array($data)) {
                        $data = [];
                    }
                    if ($key === 'installed_version') {
                        $data['installed_version'] = $value;
                    } else {
                        $data['version'] = $value;
                    }
                    \Illuminate\Support\Facades\File::put($versionFile, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
                }
            } catch (\Throwable $e) {}
        }

        return self::updateOrCreate(['key' => $key], ['value' => $value]);
    }

    /**
     * Flush both in-memory runtime cache and persistent application cache entries.
     */
    public static function flushCache(): void
    {
        self::$runtimeCache = [];
        self::$allLoaded = false;

        try {
            Cache::forget(self::CACHE_KEY);
            foreach (self::LARGE_KEYS as $largeKey) {
                Cache::forget(self::largeCacheKey($largeKey));
            }
        } catch (\Throwable) {
            // Cache store might not be ready during early bootstrap/migrations
        }

        \App\Services\FeatureFlagService::flushRuntimeCache();
    }
}
