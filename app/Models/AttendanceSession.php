<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Spatie\Activitylog\Traits\LogsActivity;
use Spatie\Activitylog\LogOptions;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * @property int|string|null $checked_in_count
 * @property string|null $qr_status
 * @property bool|null $other_room The class met in another room than the one on its schedule.
 */
class AttendanceSession extends Model
{
    use HasFactory, LogsActivity;

    protected $fillable = [
        'subject_code', 'created_by', 'token', 'previous_token', 'session_code', 'previous_session_code', 'expires_at', 'session_ends_at', 'active',
        'classroom_lat', 'classroom_lng', 'radius_meters', 'other_room', 'grace_period_minutes', 'webauthn_challenge',
    ];

    protected $hidden = [
        'token',
        'previous_token',
        'session_code',
        'previous_session_code',
        'webauthn_challenge',
    ];

    protected $casts = [
        'expires_at'           => 'datetime',
        'session_ends_at'      => 'datetime',
        'active'               => 'boolean',
        'radius_meters'        => 'integer',
        'other_room'           => 'boolean',
        'grace_period_minutes' => 'integer',
    ];

    public function getAllowedRadius(): int
    {
        // An explicit session radius must not change when an administrator edits defaults.
        if ($this->radius_meters !== null) {
            return max(0, (int) $this->radius_meters);
        }
        return \App\Services\LocationIntegrityService::defaultCampusRadius();
    }

    public function getGracePeriodMinutes(): int
    {
        return (int) ($this->grace_period_minutes ?: \App\Models\Setting::get('presence_grace_minutes', 5));
    }

    /** @return BelongsTo<Subject, $this> */
    public function subject(): BelongsTo
    {
        return $this->belongsTo(Subject::class, 'subject_code', 'code');
    }

    /** In a test class the code stays until the session ends, so there is time to try things. Real classes keep the short code. */
    public function codeHasNoTimeLimit(): bool
    {
        return \App\Services\TestDataService::isTestClass($this->subject);
    }

    /** When a code shown now stops working. */
    public function codeExpiry(int $seconds): Carbon
    {
        $end = Carbon::instance($this->session_ends_at);

        return $this->codeHasNoTimeLimit() ? $end : Carbon::now('Asia/Manila')->addSeconds($seconds)->min($end);
    }

    /** How long a new code lasts, for the countdown on the screen. */
    public function codeSeconds(int $seconds): int
    {
        return $this->codeHasNoTimeLimit() ? max(1, (int) now()->diffInSeconds($this->session_ends_at, false)) : $seconds;
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly(['subject_code', 'active', 'session_ends_at'])
            ->logOnlyDirty()
            ->dontSubmitEmptyLogs();
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** @return HasMany<Attendance, $this> */
    public function attendances(): HasMany
    {
        return $this->hasMany(Attendance::class, 'session_id');
    }

    /** @return HasMany<AttendanceQrToken, $this> */
    public function qrTokens(): HasMany
    {
        return $this->hasMany(AttendanceQrToken::class);
    }

    /** @return HasOne<AttendanceQrToken, $this> */
    public function activeQrToken(): HasOne
    {
        return $this->hasOne(AttendanceQrToken::class, 'active_session_id');
    }

    public function isTokenValid(): bool
    {
        $expiresAt = $this->dateTimeAttribute('expires_at');

        return $this->active && $expiresAt !== null && $expiresAt->isFuture();
    }

    /**
     * Check if a given token or attendance code is valid for this session under the 15-second rotation window.
     * Accommodates network latency and clock sync via grace period.
     *
     * @param string|null $token
     * @param string|null $code
     * @param int $ttlSeconds (Default 15s)
     * @param int $graceSeconds (Default 5s)
     * @return array ['valid' => bool, 'is_expired' => bool, 'reason' => string]
     */
    public function validateCodeOrToken(?string $token, ?string $code, int $ttlSeconds = 15, int $graceSeconds = 5, ?int $cachedRotatedAt = null): array
    {
        if (!$this->isSessionActive()) {
            return [
                'valid' => false,
                'is_expired' => true,
                'reason' => 'session_ended'
            ];
        }

        $cleanCode = !empty($code) ? strtoupper(preg_replace('/[^0-9A-Za-z]/', '', (string) $code)) : null;
        $cleanToken = !empty($token) ? trim((string) $token) : null;

        $matchesCurrentToken = $cleanToken !== null && is_string($this->token) && $this->token !== '' && hash_equals($this->token, $cleanToken);
        $matchesCurrentCode = $cleanCode !== null && is_string($this->session_code) && $this->session_code !== '' && hash_equals($this->session_code, $cleanCode);
        $matchesPrevToken = $cleanToken !== null && is_string($this->previous_token) && $this->previous_token !== '' && hash_equals($this->previous_token, $cleanToken);
        $matchesPrevCode = $cleanCode !== null && is_string($this->previous_session_code) && $this->previous_session_code !== '' && hash_equals($this->previous_session_code, $cleanCode);

        $now = now('Asia/Manila');

        if (!$matchesCurrentToken && !$matchesCurrentCode && !$matchesPrevToken && !$matchesPrevCode) {
            // Support exact grace validation for a recently rotated token/code found via cache
            if ($cachedRotatedAt !== null && ($now->timestamp - $cachedRotatedAt) <= $graceSeconds) {
                return ['valid' => true, 'is_expired' => false, 'reason' => 'previous_cached_in_grace'];
            }
            return [
                'valid' => false,
                'is_expired' => false,
                'reason' => 'not_found'
            ];
        }

        $expiresAt = $this->dateTimeAttribute('expires_at')?->setTimezone('Asia/Manila') ?? $now;

        // Current token or current code:
        if ($matchesCurrentToken || $matchesCurrentCode) {
            // Valid if current time is before or at expires_at + graceSeconds
            if ($now->lte($expiresAt->copy()->addSeconds($graceSeconds))) {
                return ['valid' => true, 'is_expired' => false, 'reason' => 'current_valid'];
            }
            return [
                'valid' => false,
                'is_expired' => true,
                'reason' => 'current_expired'
            ];
        }

        // Previous token or previous code:
        if ($matchesPrevToken || $matchesPrevCode) {
            // Prefer exact cached rotation timestamp (handles session-end clamped expires_at);
            // fall back to ($expiresAt - $ttlSeconds) when cache metadata is unavailable.
            $rotationTs = $cachedRotatedAt ?? $expiresAt->copy()->subSeconds($ttlSeconds)->timestamp;
            $elapsedSeconds = $now->timestamp - $rotationTs;
            // A code without a time limit does not tell when it replaced the last one, so without the cache that one is old.
            $replacedLongAgo = $cachedRotatedAt === null && $this->codeHasNoTimeLimit();

            if (!$replacedLongAgo && $elapsedSeconds <= $graceSeconds) {
                return ['valid' => true, 'is_expired' => false, 'reason' => 'previous_valid_in_grace'];
            }
            return [
                'valid' => false,
                'is_expired' => true,
                'reason' => 'previous_expired'
            ];
        }

        return ['valid' => false, 'is_expired' => true, 'reason' => 'expired'];
    }

    public function isSessionActive(): bool
    {
        $endsAt = $this->dateTimeAttribute('session_ends_at');

        return $this->active && $endsAt !== null && $endsAt->isFuture();
    }

    public function markInactiveIfExpired(): void
    {
        $endsAt = $this->dateTimeAttribute('session_ends_at');
        if ($this->active && $endsAt !== null && $endsAt->isPast()) {
            $this->forceFill(['active' => false, 'webauthn_challenge' => null])->save();
        }
    }

    /**
     * Clean up expired WebAuthn challenges to prevent confusion
     */
    public function cleanupExpiredChallenge(): void
    {
        $challengeExpiryTime = now()->subMinutes(5);
        
        if ($this->webauthn_challenge && $this->updated_at && $this->updated_at->lt($challengeExpiryTime)) {
            Log::debug('Cleaning up expired WebAuthn challenge', [
                'session_id' => $this->id,
                'challenge_updated_at' => $this->updated_at,
                'expiry_time' => $challengeExpiryTime,
                'challenge_exists' => !empty($this->webauthn_challenge),
            ]);
            $this->forceFill(['webauthn_challenge' => null])->save();
        }
    }

    /**
     * Clear the WebAuthn challenge (called after successful verification)
     */
    public function clearWebauthnChallenge(): void
    {
        if ($this->webauthn_challenge) {
            $this->forceFill(['webauthn_challenge' => null])->save();
        }
    }

    /**
     * Generate an unpredictable QR nonce.
     */
    public static function generateToken(string $subjectCode): string
    {
        return hash_hmac('sha256', $subjectCode . '|' . now()->timestamp . '|' . bin2hex(random_bytes(32)), config('app.key'));
    }

    /**
     * Generate an easy-to-read 6-digit numeric attendance session code (padded with leading zeros if needed).
     */
    public static function generateSessionCode(): string
    {
        return str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    }

    /**
     * Get formatted code (e.g. "849 201" or "012 345").
     */
    public function getFormattedCode(): string
    {
        if ($this->session_code === null || $this->session_code === '') return '';
        $clean = preg_replace('/[^0-9A-Za-z]/', '', (string) $this->session_code);
        if (strlen($clean) === 6) {
            return substr($clean, 0, 3) . ' ' . substr($clean, 3, 3);
        }
        return (string) $this->session_code;
    }

    private function dateTimeAttribute(string $key): ?Carbon
    {
        $value = $this->getAttribute($key);

        if ($value instanceof Carbon) {
            return $value;
        }

        return is_string($value) && $value !== '' ? Carbon::parse($value) : null;
    }
}
