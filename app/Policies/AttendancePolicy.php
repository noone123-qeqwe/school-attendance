<?php

namespace App\Policies;

use App\Models\Subject;
use App\Models\User;
use App\Models\Attendance;

class AttendancePolicy
{
    private function teacherOwnsAttendance(User $teacher, Attendance $attendance): bool
    {
        if ($attendance->subject_id) {
            return Subject::whereKey($attendance->subject_id)
                ->where('instructor_id', $teacher->id)
                ->exists();
        }

        return Subject::where('code', $attendance->subject_code)
            ->where('instructor_id', $teacher->id)
            ->exists();
    }

    /**
     * Determine whether the user can view the attendance record.
     */
    public function view(User $user, Attendance $attendance): bool
    {
        if (!$user->isActive()) {
            return false;
        }

        if ($user->role === 'admin') {
            return true;
        }

        if ($user->role === 'teacher') {
            return $this->teacherOwnsAttendance($user, $attendance);
        }

        return (int) $user->id === (int) $attendance->user_id;
    }

    /**
     * Determine whether the user can create an attendance record.
     */
    public function create(User $user): bool
    {
        return $user->isActive() && ($user->role === 'teacher' || $user->role === 'student');
    }

    /**
     * Determine whether the user can update the attendance record.
     */
    public function update(User $user, Attendance $attendance): bool
    {
        if ($user->canMutateAsAdmin()) {
            return true;
        }

        if ($user->isActive() && $user->role === 'teacher') {
            return $this->teacherOwnsAttendance($user, $attendance);
        }

        return false;
    }
}
