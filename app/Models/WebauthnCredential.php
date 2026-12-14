<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WebauthnCredential extends Model
{
    protected $table = 'biometric_credentials';

    protected $fillable = [
        'user_id',
        'credential_id',
        'device_identifier',
        'public_key',
        'sign_count',
        'device_name',
        'biometric_type',
        'status',
        'transports',
        'aaguid',
        'authenticator_attachment',
        'backed_up',
        'user_agent_summary',
        'consent_given_at',
        'registered_at',
        'last_used_at',
        'revoked_at',
        'revoked_reason',
    ];

    protected $hidden = [
        'public_key',
    ];

    protected $casts = [
        'transports' => 'array',
        'backed_up' => 'boolean',
        'consent_given_at' => 'datetime',
        'registered_at' => 'datetime',
        'last_used_at' => 'datetime',
        'revoked_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::creating(function (self $credential): void {
            if (empty($credential->device_identifier) && is_string($credential->credential_id)) {
                $normalizedId = rtrim(strtr(trim($credential->credential_id), '+/', '-_'), '=');
                $credential->device_identifier = hash('sha256', $normalizedId);
            }

            $credential->status ??= 'active';
            $credential->registered_at ??= now();
        });

        static::updating(function (self $credential): void {
            if ($credential->revoked_at !== null) {
                $credential->status = 'revoked';
            }
        });
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Scope to active (non-revoked) credentials with a valid PEM public key.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query
            ->where('status', 'active')
            ->whereNull('revoked_at')
            ->where('public_key', 'like', '%BEGIN PUBLIC KEY%');
    }

    public function isActive(): bool
    {
        return $this->status === 'active'
            && $this->revoked_at === null
            && str_contains((string) $this->public_key, 'BEGIN PUBLIC KEY');
    }

    public function revoke(string $reason = 'user_revoked'): bool
    {
        return $this->forceFill([
            'status' => 'revoked',
            'revoked_at' => now(),
            'revoked_reason' => mb_substr(trim($reason), 0, 120) ?: 'user_revoked',
        ])->save();
    }

    public function normalizedCredentialId(): string
    {
        return rtrim(strtr(trim((string) $this->credential_id), '+/', '-_'), '=');
    }
}
