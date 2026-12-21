<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class FaceBiometricEnrollment extends Model
{
    protected $table = 'face_biometric_enrollments';

    protected $primaryKey = 'user_id';

    public $incrementing = false;

    protected $keyType = 'int';

    protected $fillable = [
        'user_id',
        'status',
        'provider',
        'external_ref_id',
        'reference_format',
        'template_ciphertext',
        'reference_sha256',
        'sample_count',
        'consent_version',
        'consented_at',
        'liveness_verified_at',
        'retention_expires_at',
        'revoked_at',
        'revoked_reason',
    ];

    protected $hidden = [
        'template_ciphertext',
    ];

    protected $casts = [
        'sample_count' => 'integer',
        'consented_at' => 'datetime',
        'liveness_verified_at' => 'datetime',
        'retention_expires_at' => 'datetime',
        'revoked_at' => 'datetime',
    ];

    public function isEnrolled(): bool
    {
        return $this->status === 'enrolled' && $this->revoked_at === null;
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
