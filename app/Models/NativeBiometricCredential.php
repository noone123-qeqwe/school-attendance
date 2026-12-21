<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class NativeBiometricCredential extends Model
{
    use HasUuids;

    public const MODALITY_FINGERPRINT_ONLY = 'fingerprint_only';
    public const MODALITY_DEVICE_BIOMETRIC = 'device_biometric';

    public const EVIDENCE_ANDROID_DEDICATED_FINGERPRINT = 'android_dedicated_fingerprint_hardware';
    public const EVIDENCE_ANDROID_VENDOR_FINGERPRINT = 'android_vendor_fingerprint_only';
    public const EVIDENCE_IOS_TOUCH_ID = 'ios_touch_id_secure_enclave';
    public const EVIDENCE_ANDROID_BIOMETRIC_STRONG = 'android_biometric_strong';
    public const EVIDENCE_IOS_FACE_ID = 'ios_face_id';

    protected $fillable = [
        'user_id',
        'device_id',
        'device_name',
        'platform',
        'auth_modality',
        'modality_evidence',
        'key_algorithm',
        'public_key_pem',
        'public_key_fingerprint',
        'hardware_backed',
        'sign_count',
        'last_used_at',
        'revoked_at',
        'revoked_reason',
    ];

    protected $hidden = [
        'public_key_pem',
    ];

    protected $casts = [
        'hardware_backed' => 'boolean',
        'sign_count' => 'integer',
        'last_used_at' => 'datetime',
        'revoked_at' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->whereNull('revoked_at');
    }

    public function isFingerprintOnly(): bool
    {
        return $this->auth_modality === self::MODALITY_FINGERPRINT_ONLY;
    }

    public function revoke(string $reason = 'user_revoked'): bool
    {
        if ($this->revoked_at !== null) {
            return false;
        }

        return $this->forceFill([
            'revoked_at' => now(),
            'revoked_reason' => mb_substr(trim($reason) ?: 'user_revoked', 0, 120),
        ])->save();
    }

    /**
     * Safe metadata projection — never leaks raw public key material.
     *
     * @return array<string, mixed>
     */
    public function toSafeArray(): array
    {
        return [
            'id' => $this->id,
            'device_id' => $this->device_id,
            'device_name' => $this->device_name,
            'platform' => $this->platform,
            'auth_modality' => $this->auth_modality,
            'modality_label' => $this->isFingerprintOnly()
                ? 'Fingerprint Verification'
                : 'Device Biometric Verification',
            'modality_evidence' => $this->modality_evidence,
            'hardware_backed' => (bool) $this->hardware_backed,
            'sign_count' => (int) $this->sign_count,
            'registered_at' => $this->created_at?->toIso8601String(),
            'last_used_at' => $this->last_used_at?->toIso8601String(),
            'status' => $this->revoked_at === null ? 'active' : 'revoked',
        ];
    }
}
