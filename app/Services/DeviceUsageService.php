<?php

namespace App\Services;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;

class DeviceUsageService
{
    public const PERSONAL_COOKIE = 'attendance_personal_device';

    public function startTemporary(Request $request): void
    {
        $request->session()->forget(['webauthn', 'device_bound_session', 'bound_device_hash']);
        $request->session()->put('device_usage', [
            'mode' => 'temporary',
            'authenticated_at' => now()->timestamp,
            'last_activity' => now()->timestamp,
            'prompt' => true,
            'remember' => false,
        ]);
        Cookie::queue(Cookie::forget(self::PERSONAL_COOKIE));
    }

    public function restorePersonal(Request $request): void
    {
        $request->session()->put('device_usage', [
            'mode' => 'personal',
            'authenticated_at' => 0,
            'last_activity' => now()->timestamp,
            'prompt' => false,
            'remember' => true,
        ]);
    }

    public function expired(Request $request): bool
    {
        $temporary = $request->session()->get('device_usage.mode') !== 'personal';
        $idleMinutes = max(1, (int) config('device_usage.'.($temporary ? 'temporary' : 'personal').'_idle_minutes'));
        $last = (int) $request->session()->get('device_usage.last_activity', now()->timestamp);
        $started = (int) $request->session()->get('device_usage.authenticated_at', now()->timestamp);

        return now()->timestamp - $last >= $idleMinutes * 60
            || ($temporary && now()->timestamp - $started >= max(1, (int) config('device_usage.temporary_max_hours')) * 3600);
    }

    public function touch(Request $request): void
    {
        $request->session()->put('device_usage.last_activity', now()->timestamp);
    }

    public function recentlyAuthenticated(Request $request): bool
    {
        $at = (int) $request->session()->get('device_usage.authenticated_at', 0);
        return $at > 0 && now()->timestamp - $at < max(1, (int) config('device_usage.confirmation_minutes')) * 60;
    }

    public function remainingSeconds(Request $request): int
    {
        $temporary = $request->session()->get('device_usage.mode') !== 'personal';
        $minutes = max(1, (int) config('device_usage.'.($temporary ? 'temporary' : 'personal').'_idle_minutes'));
        $now = now()->timestamp;
        $idle = (int) $request->session()->get('device_usage.last_activity', $now) + $minutes * 60 - $now;
        if (!$temporary) {
            return max(0, $idle);
        }
        $absolute = (int) $request->session()->get('device_usage.authenticated_at', $now)
            + max(1, (int) config('device_usage.temporary_max_hours')) * 3600 - $now;
        return max(0, min($idle, $absolute));
    }
}
