<?php

namespace App\Services;

use App\Models\Setting;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\RateLimiter;

class FaceVerificationAttemptLimiter
{
    public const MAX_ATTEMPTS = 5;

    public function isLocked(User $user, int $sessionId): bool
    {
        if ($sessionId === 0 && $this->testingSignIn($user)) {
            return false;
        }

        return RateLimiter::tooManyAttempts($this->key($user, $sessionId), self::MAX_ATTEMPTS);
    }

    /** Listed test accounts have no face sign-in limit for a short time. Any unclear setting keeps the normal limit. */
    public function testingSignIn(User $user): bool
    {
        return $this->testingSignInId((string) $user->getKey());
    }

    public function testingSignInId(string $userId): bool
    {
        $ids = array_map('trim', explode(',', (string) config('face_match.limit_test_user_ids')));
        $until = (string) config('face_match.limit_test_until');
        if ($until === '' || $userId === '' || !in_array($userId, $ids, true)) {
            return false;
        }

        try {
            return now()->lte(Carbon::parse($until, config('app.timezone')));
        } catch (\Throwable) {
            return false;
        }
    }

    /** A slow or unavailable server is not a failed try by the person. */
    public static function countsAsAttempt(string $code): bool
    {
        return !in_array($code, ['MATCHER_UNAVAILABLE', 'MATCHER_TIMEOUT'], true);
    }

    public function recordFailure(User $user, int $sessionId): int
    {
        $key = $this->key($user, $sessionId);
        RateLimiter::hit($key, $this->decaySeconds());

        return RateLimiter::attempts($key);
    }

    public function secondsUntilRetry(User $user, int $sessionId): int
    {
        return RateLimiter::availableIn($this->key($user, $sessionId));
    }

    public function clear(User $user, int $sessionId): void
    {
        RateLimiter::clear($this->key($user, $sessionId));
    }

    private function key(User $user, int $sessionId): string
    {
        $appKey = (string) config('app.key');
        if ($appKey === '') {
            $appKey = 'attendance-face-verification';
        }

        $identity = $user->getKey() . ':' . $sessionId;

        return 'face_verification:' . hash_hmac('sha256', $identity, $appKey);
    }

    private function decaySeconds(): int
    {
        $minutes = (int) Setting::get('face_lockout_minutes', 15);

        return max(1, min(60, $minutes)) * 60;
    }
}
