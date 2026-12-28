<?php

namespace App\Services;

use App\Models\AuthorizedLoginDevice;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class DeviceUsageService
{
    public const PERSONAL_COOKIE = 'attendance_personal_device';

    /** Call only after the account's normal password or biometric checks succeed. */
    public function login(Request $request, User $user, ?AuthorizedLoginDevice $resolvedDevice = null): void
    {
        // Consume the proof before Laravel regenerates the guest session ID.
        $device = $resolvedDevice ?? app(LoginDeviceProof::class)->forLogin($request, $user);
        Auth::guard('web')->login($user, false);
        $this->startTemporary($request);
        if (!$device || $user->student_registration_pending || $user->teacher_registration_pending
            || $user->must_change_password) {
            return;
        }
        $this->startPersonal($request, $device);
        if ($request->boolean('remember')) {
            $device->remember_until = now()->addDays(max(1, (int) config('device_usage.remember_days')));
            $device->signed_in_at = microtime(true);
            $this->remember($request, $user, $device);
        }
        app(DeviceSecurityAuditService::class)->record(
            $user,
            'login_personal',
            'success',
            'Signed in on recognized authorized device' . ($request->boolean('remember') ? ' (Remember me enabled).' : '.'),
            'personal_device',
            $device->label,
            $request
        );
    }

    public function startTemporary(Request $request, array $meta = []): void
    {
        $this->forgetRememberedLogin($request);
        $request->session()->forget(['webauthn', 'device_bound_session', 'bound_device_hash']);
        $request->session()->put('device_usage', array_merge([
            'mode' => 'temporary',
            'authenticated_at' => now()->timestamp,
            'last_activity' => now()->timestamp,
            'prompt' => false,
            'remember' => false,
            'authorized_borrowed' => false,
            'verification_method' => null,
        ], $meta));
    }

    public function startPersonal(Request $request, AuthorizedLoginDevice $device): void
    {
        $device->last_used_at = now();
        $device->clearRememberedLogin();
        $request->session()->put('device_usage', [
            'mode' => 'personal',
            'device_id' => $device->id,
            'authenticated_at' => now()->timestamp,
            'last_activity' => now()->timestamp,
            'prompt' => false,
            'remember' => false,
        ]);
    }

    private function validator(User $user, string $secret): string
    {
        // Account security changes also invalidate a remembered login, even after cache eviction.
        return hash_hmac('sha256', implode('|', [
            $user->id, $user->getAuthPassword(), $user->getRememberToken(), $user->role, $user->email,
        ]), $secret);
    }

    private function remember(Request $request, User $user, AuthorizedLoginDevice $device): void
    {
        $secret = bin2hex(random_bytes(32));
        $device->remember_hash = $this->validator($user, $secret);
        $device->save();
        $request->session()->put('device_usage.remember', true);
        $request->session()->put('device_usage.remember_hash', $device->remember_hash);
        $request->session()->put('device_usage.expires', $device->remember_until->timestamp);
        Cookie::queue(Cookie::make(self::PERSONAL_COOKIE, $device->id.'.'.$secret,
            max(1, (int) ceil(($device->remember_until->timestamp - now()->timestamp) / 60)),
            '/', null, $request->isSecure() || config('session.secure'), true, false, 'lax'));
    }

    private function cookieParts(Request $request): ?array
    {
        $cookie = $request->cookie(self::PERSONAL_COOKIE);
        if (!is_string($cookie)) {
            return null;
        }
        [$id, $secret] = array_pad(explode('.', $cookie, 2), 2, '');
        return Str::isUuid($id) && preg_match('/\A[a-f0-9]{64}\z/', $secret) ? [$id, $secret] : null;
    }

    /** A persistent cookie alone can never restore the account. Rotate it on each successful resume. */
    public function resume(Request $request, string $pem): ?User
    {
        $parts = $this->cookieParts($request);
        if (!$parts) {
            return null;
        }
        [$id, $secret] = $parts;
        return DB::transaction(function () use ($request, $pem, $id, $secret) {
            $device = AuthorizedLoginDevice::whereKey($id)->where('key_id', hash('sha256', $pem))
                ->where('remember_until', '>', now())->lockForUpdate()->first();
            $user = $device ? User::find($device->user_id) : null;
            if (!$user || !$user->isActive() || $user->student_registration_pending || $user->teacher_registration_pending
                || !$device->signed_in_at || !hash_equals((string) $device->remember_hash, $this->validator($user, $secret))
                || $device->signed_in_at <= max((float) Cache::get("user_session_invalidated_at:{$user->id}"),
                    (float) Cache::get('global_session_invalidated_at')) || $user->ensurePasswordChangeRequired()) {
                return null;
            }
            Auth::guard('web')->login($user, false);
            $request->session()->put('auth_session_established_at', $device->signed_in_at);
            $request->session()->put('user_role', $user->role);
            $request->session()->put('device_usage', [
                'mode' => 'personal', 'device_id' => $device->id, 'authenticated_at' => 0,
                'last_activity' => now()->timestamp, 'prompt' => false,
            ]);
            $device->last_used_at = now();
            $this->remember($request, $user, $device);
            return $user;
        });
    }

    public function forgetRememberedLogin(Request $request): void
    {
        $id = $request->session()->get('device_usage.device_id');
        $hash = $request->session()->get('device_usage.remember_hash');
        if ($id && $hash) {
            AuthorizedLoginDevice::whereKey($id)->where('remember_hash', $hash)
                ->update(['remember_hash' => null, 'remember_until' => null, 'signed_in_at' => null]);
        }
        Cookie::queue(Cookie::forget(self::PERSONAL_COOKIE));
        $legacy = Auth::guard('web')->getRecallerName();
        if ($request->hasCookie($legacy)) {
            Cookie::queue(Cookie::forget($legacy));
        }
    }

    public function logout(Request $request, string $reason = 'logout'): void
    {
        $user = Auth::guard('web')->user();
        $wasTemporary = $request->session()->get('device_usage.mode') === 'temporary';
        if ($user instanceof User && $wasTemporary) {
            app(DeviceSecurityAuditService::class)->record(
                $user,
                $reason === 'expired' ? 'temporary_session_expired' : 'logout_temporary',
                'info',
                $reason === 'expired'
                    ? 'Temporary session expired and access was automatically revoked.'
                    : 'Logged out and temporary device access was completely revoked.',
                'temporary',
                null,
                $request
            );
        }

        // A concurrent background request can finish saving the old session after invalidate().
        $key = $this->revocationKey($request);
        $this->forgetRememberedLogin($request);
        app(PhoneNotifications\PhoneNotificationService::class)->forget($request->session()->get('device_usage.device_id'));
        Auth::guard('web')->logoutCurrentDevice();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
        Cache::put($key, true, max(1, (int) config('session.lifetime')) * 60);
    }

    private function revocationKey(Request $request): string
    {
        return 'signed-out:'.hash('sha256', $request->session()->getId());
    }

    public function expired(Request $request): bool
    {
        if ($this->remainingSeconds($request) <= 0 || Cache::has($this->revocationKey($request))) {
            return true;
        }
        $id = $request->session()->get('device_usage.device_id');
        if (!$id) {
            // Reject old browser sessions promoted by preference alone.
            return $request->session()->get('device_usage.mode') === 'personal'
                && $request->session()->has(Auth::guard('web')->getName());
        }
        $devices = AuthorizedLoginDevice::forAccount($request->user())->whereKey($id);
        if ($request->session()->get('device_usage.remember')) {
            $devices->where('remember_hash', $request->session()->get('device_usage.remember_hash'))
                ->where('remember_until', '>', now());
        }
        return !$devices->exists();
    }

    public function touch(Request $request): void
    {
        $request->session()->put('device_usage.last_activity', now()->timestamp);
    }

    public function remainingSeconds(Request $request): int
    {
        $now = now()->timestamp;
        if ($request->session()->get('device_usage.remember')) {
            return max(0, (int) $request->session()->get('device_usage.expires') - $now);
        }
        $temporary = $request->session()->get('device_usage.mode') !== 'personal';
        $minutes = max(1, (int) config('device_usage.'.($temporary ? 'temporary' : 'personal').'_idle_minutes'));
        $idle = (int) $request->session()->get('device_usage.last_activity', $now) + $minutes * 60 - $now;
        if (!$temporary) {
            return max(0, $idle);
        }
        $absolute = (int) $request->session()->get('device_usage.authenticated_at', $now)
            + max(1, (int) config('device_usage.temporary_max_hours')) * 3600 - $now;
        return max(0, min($idle, $absolute));
    }
}
