<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class FaceBiometricSession extends Model
{
    protected $table = 'face_biometric_sessions';

    protected $primaryKey = 'id';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'id',
        'user_id',
        'purpose',
        'provider',
        'provider_session_id',
        'go_session_id',
        'device_fingerprint_hash',
        'session_binding_hash',
        'status',
        'consent_accepted',
        'replace_existing',
        'sample_hashes',
        'liveness_passed',
        'match_passed',
        'error_code',
        'expires_at',
        'completed_at',
    ];

    protected $casts = [
        'consent_accepted' => 'boolean',
        'replace_existing' => 'boolean',
        'sample_hashes' => 'array',
        'liveness_passed' => 'boolean',
        'match_passed' => 'boolean',
        'expires_at' => 'datetime',
        'completed_at' => 'datetime',
    ];

    public function isExpired(): bool
    {
        return $this->status === 'expired' || ($this->expires_at !== null && now()->greaterThanOrEqualTo($this->expires_at));
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
