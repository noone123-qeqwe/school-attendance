<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ClassStudentAssistant extends Model
{
    protected $fillable = [
        'subject_id', 'student_id', 'assigned_by_teacher_id', 'assigned_by_admin_id',
        'active_slot', 'starts_at', 'expires_at', 'revoked_at', 'can_submit_attendance', 'leave_early_on',
    ];

    protected $casts = [
        'active_slot' => 'integer',
        'starts_at' => 'datetime',
        'expires_at' => 'datetime',
        'revoked_at' => 'datetime',
        'can_submit_attendance' => 'boolean',
        'leave_early_on' => 'date:Y-m-d',
    ];

    /** @return BelongsTo<Subject, $this> */
    public function subject(): BelongsTo
    {
        return $this->belongsTo(Subject::class);
    }

    /** @return BelongsTo<User, $this> */
    public function student(): BelongsTo
    {
        return $this->belongsTo(User::class, 'student_id');
    }

    public function assigningTeacher(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_by_teacher_id');
    }

    /** @return BelongsTo<User, $this> */
    public function assigningAdmin(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_by_admin_id');
    }

    /** The running assignment of this student in this class, or null when they are not its assistant now. */
    public static function activeFor(?Subject $subject, User $user): ?self
    {
        if (!$subject || !$user->isStudent() || !$user->isActive() || !$subject->hasStudent($user)) {
            return null;
        }
        $now = now('Asia/Manila');

        return self::where('subject_id', $subject->id)
            ->where('student_id', $user->id)
            ->whereNotNull('active_slot')
            ->whereNull('revoked_at')
            ->where('starts_at', '<=', $now)
            ->where('expires_at', '>=', $now)
            ->first();
    }

    /** The teacher's permission counts for one day only, so nobody has to remember to turn it off. */
    public function mayLeaveToday(): bool
    {
        return $this->leave_early_on?->format('Y-m-d') === now('Asia/Manila')->toDateString();
    }

    public function isActive(): bool
    {
        $student = $this->student;

        return $this->active_slot !== null
            && $this->revoked_at === null
            && $this->starts_at <= now()
            && $this->expires_at >= now()
            && $student !== null
            && $student->isStudent()
            && $student->isActive();
    }

    public function getStatusAttribute(): string
    {
        if ($this->revoked_at !== null) {
            return 'Revoked';
        }

        if ($this->expires_at < now()) {
            return 'Expired';
        }

        return $this->starts_at > now() ? 'Scheduled' : 'Active';
    }
}
