<?php

namespace App\Services;

use App\Models\Setting;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Cache;

class FeatureFlagService
{
    public const DEFAULTS = [
        'feature.face_verification' => true,
        'feature.student_assistant_qr' => true,
        'feature.gps_verification' => true,
        'feature.device_binding' => true,
        'feature.sms_notifications' => false,
        'feature.offline_attendance' => true,
        'feature.mis_import' => false,
    ];

    private const CACHE_KEY = 'application_feature_flags';

    /** @var array<string, bool>|null */
    private static ?array $runtimeFlags = null;
    private static ?int $runtimeAppId = null;
    private static ?int $runtimeRequestId = null;

    /**
     * Clear the per-request in-memory feature flag cache.
     */
    public static function flushRuntimeCache(): void
    {
        self::$runtimeFlags = null;
        self::$runtimeAppId = null;
        self::$runtimeRequestId = null;
    }

    /** @return array<string, bool> */
    public function all(): array
    {
        $appId = spl_object_id(app());
        $reqId = app()->bound('request') ? spl_object_id(app('request')) : 0;

        if (
            !app()->runningUnitTests()
            && self::$runtimeFlags !== null
            && self::$runtimeAppId === $appId
            && self::$runtimeRequestId === $reqId
        ) {
            return self::$runtimeFlags;
        }

        $flags = Cache::remember(self::CACHE_KEY, now()->addMinutes(5), function (): array {
            $flags = self::DEFAULTS;

            try {
                $stored = Setting::query()
                    ->whereIn('key', array_keys(self::DEFAULTS))
                    ->pluck('value', 'key');

                foreach ($stored as $key => $value) {
                    $flags[$key] = filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE)
                        ?? self::DEFAULTS[$key];
                }
            } catch (\Throwable) {
                // Settings may not exist during an early migration or local bootstrap.
            }

            return $flags;
        });

        if (!app()->runningUnitTests()) {
            self::$runtimeFlags = $flags;
            self::$runtimeAppId = $appId;
            self::$runtimeRequestId = $reqId;
        }

        return $flags;
    }

    public function enabled(string $key): bool
    {
        // The deployment switch enables the workflow without a separate admin toggle.
        // PeerBiometricAttendanceService still fails closed until verifier settings are ready.
        if ($key === 'feature.peer_biometric') {
            return (bool) config('peer_snap.enabled');
        }

        return $this->all()[$key] ?? false;
    }

    public function set(string $key, bool $enabled, ?User $actor): void
    {
        if (!array_key_exists($key, self::DEFAULTS)) {
            throw new \InvalidArgumentException('Unknown feature flag.');
        }

        if (!$actor || !$actor->isSuperAdmin()) {
            throw new AuthorizationException('Only super administrators can change feature flags.');
        }

        $value = $enabled ? '1' : '0';
        $setting = Setting::firstOrNew(['key' => $key]);
        $changed = !$setting->exists || (string) $setting->value !== $value;
        $setting->value = $value;
        $setting->save();

        Cache::forget(self::CACHE_KEY);
        self::flushRuntimeCache();
        if ($changed) {
            activity()
                ->performedOn($setting)
                ->causedBy($actor)
                ->withProperties(['feature_flag' => $key, 'enabled' => $enabled])
                ->log('Feature flag changed');
        }
    }

    public function defaults(): array
    {
        return self::DEFAULTS;
    }
}
