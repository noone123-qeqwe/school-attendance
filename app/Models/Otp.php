<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Carbon\Carbon;

class Otp extends Model
{
    public const COOLDOWN_SECONDS = 30;
    public const MAX_VERIFY_ATTEMPTS = 5;
    public const HASH_PREFIX = 'h:';

    protected $fillable = ['user_id', 'email', 'code', 'purpose', 'expires_at'];

    protected $hidden = ['code'];

    protected $casts = ['expires_at' => 'datetime', 'used' => 'boolean'];

    /**
     * In-memory plaintext code populated ONLY on the newly created model instance
     * so delivery services can send it once without ever persisting plaintext in DB.
     */
    protected ?string $plainCode = null;

    protected static function booted(): void
    {
        static::saving(function (Otp $otp): void {
            $raw = $otp->attributes['code'] ?? null;
            if (is_string($raw) && $raw !== '' && !self::isHashed($raw)) {
                $trimmed = trim($raw);
                $otp->plainCode = $trimmed;
                $otp->attributes['code'] = self::hashCode(
                    $trimmed,
                    $otp->attributes['purpose'] ?? null,
                    $otp->canonicalSubjectKey()
                );
            }
        });
    }

    public static function isHashed(?string $value): bool
    {
        return is_string($value) && str_starts_with($value, self::HASH_PREFIX) && strlen($value) === 66;
    }

    public static function normalizeSubjectKey(?int $userId = null, ?string $email = null, ?string $purpose = null): ?string
    {
        $cleanPurpose = strtolower(trim((string) $purpose));
        $cleanEmail = strtolower(trim((string) $email));
        if ($cleanPurpose === 'change_email' && $userId !== null && $userId > 0 && $cleanEmail !== '') {
            return 'ue:' . $userId . ':' . $cleanEmail;
        }
        if ($userId !== null && $userId > 0) {
            return 'u:' . $userId;
        }
        if ($cleanEmail !== '') {
            return 'e:' . $cleanEmail;
        }

        return null;
    }

    public function canonicalSubjectKey(): ?string
    {
        $rawUserId = $this->attributes['user_id'] ?? null;
        $userId = is_numeric($rawUserId) && (int) $rawUserId > 0 ? (int) $rawUserId : null;
        $email = isset($this->attributes['email']) ? (string) $this->attributes['email'] : null;
        $purpose = isset($this->attributes['purpose']) ? (string) $this->attributes['purpose'] : null;

        return self::normalizeSubjectKey($userId, $email, $purpose);
    }

    private static function deriveHmacKey(): string
    {
        $configured = trim((string) config('app.key', ''));
        if ($configured === '') {
            throw new \RuntimeException('Application key (APP_KEY) is required to hash OTP codes.');
        }

        $rawKey = str_starts_with($configured, 'base64:')
            ? base64_decode(substr($configured, 7), true)
            : $configured;

        if (!is_string($rawKey) || strlen($rawKey) < 16) {
            throw new \RuntimeException('Application key (APP_KEY) is invalid or too short for OTP hashing.');
        }

        return hash_hkdf('sha256', $rawKey, 32, 'osmena-otp-hmac-v2');
    }

    public static function hashCode(string $plainCode, ?string $purpose = null, ?string $subjectKey = null): string
    {
        $key = self::deriveHmacKey();
        $cleanPurpose = strtolower(trim((string) $purpose));
        $cleanSubject = strtolower(trim((string) $subjectKey));
        $payload = ($cleanPurpose !== '' || $cleanSubject !== '')
            ? "v2|{$cleanPurpose}|{$cleanSubject}|" . trim($plainCode)
            : trim($plainCode);

        return self::HASH_PREFIX . hash_hmac('sha256', $payload, $key);
    }

    public function plainCode(): ?string
    {
        return $this->plainCode;
    }

    /**
     * On the freshly generated in-memory instance, reading $otp->code yields the
     * transient plaintext code so mailers/callers work seamlessly. Any instance loaded
     * from the database returns only the stored HMAC digest.
     */
    public function getCodeAttribute(?string $value): ?string
    {
        return $this->plainCode ?? $value;
    }

    public function matchesCode(string $candidate): bool
    {
        $clean = trim($candidate);
        $stored = (string) ($this->attributes['code'] ?? '');
        if ($clean === '' || !self::isHashed($stored)) {
            return false;
        }

        $expected = self::hashCode(
            $clean,
            $this->attributes['purpose'] ?? null,
            $this->canonicalSubjectKey()
        );

        return hash_equals($stored, $expected);
    }

    public function scopeWhereCode($query, string $plainCode, ?string $purpose = null, ?int $userId = null, ?string $email = null, ?string $secondaryEmail = null)
    {
        $clean = trim($plainCode);
        $candidates = [];

        if ($purpose !== null && trim($purpose) !== '') {
            $cleanPurpose = strtolower(trim($purpose));
            $cleanEmail = strtolower(trim((string) $email));
            if ($cleanPurpose === 'change_email') {
                if ($userId !== null && $userId > 0 && $cleanEmail !== '') {
                    $candidates[] = self::hashCode($clean, $purpose, 'ue:' . $userId . ':' . $cleanEmail);
                } elseif ($cleanEmail !== '') {
                    $candidates[] = self::hashCode($clean, $purpose, 'e:' . $cleanEmail);
                }
            } else {
                if ($userId !== null && $userId > 0) {
                    $candidates[] = self::hashCode($clean, $purpose, 'u:' . $userId);
                }
                if ($cleanEmail !== '') {
                    $candidates[] = self::hashCode($clean, $purpose, 'e:' . $cleanEmail);
                }
                $cleanSecondary = strtolower(trim((string) $secondaryEmail));
                if ($cleanSecondary !== '' && $cleanSecondary !== $cleanEmail) {
                    $candidates[] = self::hashCode($clean, $purpose, 'e:' . $cleanSecondary);
                }
            }
            if ($candidates === []) {
                $candidates[] = self::hashCode($clean, $purpose, null);
            }
        } else {
            $candidates[] = self::hashCode($clean);
        }

        return $query->whereIn('code', array_values(array_unique($candidates)));
    }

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
                if (is_int($identifier)) {
                    $query->where('user_id', $identifier);
                } else {
                    $query->where('email', $clean);
                }
            })
            ->update(['used' => true]);
    }

    /**
     * Generate a fresh 6-digit OTP for a user ID with a configurable expiration period.
     */
    public static function generateWithExpiry(
        int $userId,
        string $purpose,
        int $expireMinutes = 5,
        ?string $email = null,
        int $cooldownSeconds = self::COOLDOWN_SECONDS
    ): self {
        self::invalidatePrevious($userId, $purpose);
        static::clearFailedVerify($userId, $purpose);
        static::setCooldown($userId, $purpose, $cooldownSeconds);

        $attributes = [
            'user_id'    => $userId,
            'code'       => str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT),
            'purpose'    => $purpose,
            'expires_at' => Carbon::now()->addMinutes(max(1, $expireMinutes)),
        ];

        if ($email !== null && trim($email) !== '') {
            $attributes['email'] = strtolower(trim($email));
        }

        return static::create($attributes);
    }

    /**
     * Generate a fresh 6-digit OTP for a user ID, invalidating any previous ones.
     */
    public static function generate(int $userId, string $purpose): self
    {
        self::invalidatePrevious($userId, $purpose);
        static::clearFailedVerify($userId, $purpose);
        static::setCooldown($userId, $purpose);

        $attributes = [
            'user_id'    => $userId,
            'code'       => str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT),
            'purpose'    => $purpose,
            'expires_at' => Carbon::now()->addMinutes(10),
        ];

        if (strtolower(trim($purpose)) === 'change_email') {
            $userEmail = strtolower(trim((string) User::whereKey($userId)->value('email')));
            if ($userEmail !== '') {
                $attributes['email'] = $userEmail;
            }
        }

        return static::create($attributes);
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
