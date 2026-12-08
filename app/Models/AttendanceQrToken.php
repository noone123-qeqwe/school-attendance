<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AttendanceQrToken extends Model
{
    protected $fillable = [
        'attendance_session_id', 'active_session_id', 'nonce', 'generated_by',
        'generator_type', 'rotation_type', 'issued_at', 'expires_at', 'invalidated_at',
    ];

    protected $hidden = [
        'nonce',
    ];

    protected $casts = [
        'issued_at' => 'datetime',
        'expires_at' => 'datetime',
        'invalidated_at' => 'datetime',
    ];

    /** @return BelongsTo<AttendanceSession, $this> */
    public function session(): BelongsTo
    {
        return $this->belongsTo(AttendanceSession::class, 'attendance_session_id');
    }

    /** @return BelongsTo<User, $this> */
    public function generator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'generated_by');
    }
}
