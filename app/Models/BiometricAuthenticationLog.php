<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BiometricAuthenticationLog extends Model
{
    protected $table = 'authentication_logs';

    public $timestamps = false;

    protected $fillable = [
        'user_id',
        'credential_id',
        'event_type',
        'authentication_status',
        'authentication_method',
        'timestamp',
        'failure_reason',
    ];

    protected $casts = [
        'timestamp' => 'datetime',
    ];

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
