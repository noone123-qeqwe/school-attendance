<?php

namespace App\Policies;

use App\Models\Subject;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class StudentPolicy
{
    /**
     * Determine whether the user can view the student.
     */
    public function view(User $user, User $student): bool
    {
        if (!$user->isActive()) {
            return false;
        }

        if ($user->role === 'admin') {
            return true;
        }

        if ($user->role === 'teacher') {
            if ($student->role !== 'student' || $student->student_registration_pending) {
                return false;
            }

            $teacherSubjects = Subject::where('instructor_id', $user->id)->get();
            if ($teacherSubjects->isEmpty()) {
                return false;
            }

            if ($teacherSubjects->contains(fn (Subject $subject) => $subject->matchesStudentProfile($student))) {
                return true;
            }

            return DB::table('enrollments')
                ->where('user_id', $student->id)
                ->whereIn('subject_id', $teacherSubjects->pluck('id')->all())
                ->exists();
        }

        return (int) $user->id === (int) $student->id;
    }

    /**
     * Determine whether the user can update the student.
     */
    public function update(User $user, User $student): bool
    {
        return $user->canMutateAsAdmin()
            || ($user->isActive() && (int) $user->id === (int) $student->id);
    }

    /**
     * Determine whether the user can delete the student.
     */
    public function delete(User $user, User $student): bool
    {
        return $user->canMutateAsAdmin();
    }
}
