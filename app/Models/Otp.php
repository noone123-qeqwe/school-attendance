<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Carbon\Carbon;

class Otp extends Model
{
    public const COOLDOWN_SECONDS = 30;
    public const MAX_VERIFY_ATTEMPTS = 5;

    protected $fillable = ['user_id', 'email', 'code', 'purpose', 'used', 'expires_at'];

    protected $casts = ['expires_at' => 'datetime', 'used' => 'boolean'];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function isValid(): bool
    {
        return !$this->used && $this->expires_at->isFuture();
    }

    /**
     * Check if a cooldown is currently active for this user or email + purpose.
     * Returns remaining seconds (0 if allowed).
     */
    public static function getCooldownRemaining(int|string|null $userOrEmail, string $purpose, int $cooldown = self::COOLDOWN_SECONDS): int
    {
        $clean = strtolower(trim((string) $userOrEmail));
        if ($clean === '') {
            return 0;
        }
        $cacheKey = 'otp_cooldown:' . sha1($clean . ':' . $purpose);
        $expiresAt = (int) Cache::get($cacheKey, 0);

        $now = now()->timestamp;
        return max(0, $expiresAt - $now);
    }

    /**
     * Set the cooldown timer for this user or email + purpose.
     */
    public static function setCooldown(int|string|null $userOrEmail, string $purpose, int $cooldown = self::COOLDOWN_SECONDS): void
    {
        $clean = strtolower(trim((string) $userOrEmail));
        if ($clean === '') {
            return;
        }
        $cacheKey = 'otp_cooldown:' . sha1($clean . ':' . $purpose);
        Cache::put($cacheKey, now()->addSeconds($cooldown)->timestamp, $cooldown);
    }

    /**
     * Record a failed OTP verification attempt.
     */
    public static function recordFailedVerify(int|string $userOrEmail, string $purpose): int
    {
        $key = 'otp_verify_fails:' . sha1(strtolower(trim((string) $userOrEmail)) . ':' . $purpose);
        if (Cache::add($key, 1, 600)) {
            return 1;
        }

        $incremented = Cache::increment($key);
        if ($incremented === false) {
            $attempts = (int) Cache::get($key, 0) + 1;
            Cache::put($key, $attempts, 600);
            return $attempts;
        }

        return (int) $incremented;
    }

    /**
     * Determine whether failed verification attempts for this user/email + purpose
     * have already reached the lock threshold.
     */
    public static function hasExceededVerifyAttempts(int|string $userOrEmail, string $purpose): bool
    {
        $key = 'otp_verify_fails:' . sha1(strtolower(trim((string) $userOrEmail)) . ':' . $purpose);

        return (int) Cache::get($key, 0) >= self::MAX_VERIFY_ATTEMPTS;
    }

    /**
     * Clear failed OTP verification attempts on success.
     */
    public static function clearFailedVerify(int|string $userOrEmail, string $purpose): void
    {
        $key = 'otp_verify_fails:' . sha1(strtolower(trim((string) $userOrEmail)) . ':' . $purpose);
        Cache::forget($key);
    }

    /**
     * Invalidate any active, unused OTPs for the specified user or email + purpose.
     */
    public static function invalidatePrevious(string|int|null $identifier, string $purpose): void
    {
        $clean = strtolower(trim((string) $identifier));
        if ($clean === '') {
            return;
        }

        static::query()
            ->where('purpose', $purpose)
            ->where('used', false)
            ->where(function ($query) use ($clean, $identifier) {
                $query->where('email', $clean);
                if (is_numeric($identifier)) {
                    $query->orWhere('user_id', (int) $identifier);
                }
            })
            ->update(['used' => true]);
    }

    /**
     * Generate a fresh 6-digit OTP for a user ID, invalidating any previous ones.
     */
    public static function generate(int $userId, string $purpose): self
    {
        self::invalidatePrevious($userId, $purpose);
        static::clearFailedVerify($userId, $purpose);
        static::setCooldown($userId, $purpose);

        return static::create([
            'user_id'    => $userId,
            'code'       => str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT),
            'purpose'    => $purpose,
            'expires_at' => Carbon::now()->addMinutes(10),
        ]);
    }

    /**
     * Generate a fresh 6-digit OTP for an email address, invalidating any previous ones.
     */
    public static function generateForEmail(string $email, string $purpose, ?int $userId = null): self
    {
        $cleanEmail = strtolower(trim($email));

        self::invalidatePrevious($cleanEmail, $purpose);
        static::clearFailedVerify($cleanEmail, $purpose);
        if ($userId) {
            self::invalidatePrevious($userId, $purpose);
            static::clearFailedVerify($userId, $purpose);
            static::setCooldown($userId, $purpose);
        }
        static::setCooldown($cleanEmail, $purpose);

        return static::create([
            'user_id'    => $userId,
            'email'      => $cleanEmail,
            'code'       => str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT),
            'purpose'    => $purpose,
            'expires_at' => Carbon::now()->addMinutes(10),
        ]);
    }
}
