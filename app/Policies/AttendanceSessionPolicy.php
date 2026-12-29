<?php

namespace App\Policies;

use App\Models\AttendanceSession;
use App\Models\ClassStudentAssistant;
use App\Models\User;
use App\Services\AttendanceWindow;

class AttendanceSessionPolicy
{
    public function before(User $user, string $ability): ?bool
    {
        // Admin access to teacher management must not imply student-assistant
        // QR authority, which is intentionally student-only.
        if (in_array($ability, ['viewAssistantClass', 'viewAssistantQr', 'generateAssistantQr', 'submitAssistantAttendance'], true)) {
            return null;
        }

        if ($ability === 'view') {
            return $user->isAdmin() && $user->isActive() ? true : null;
        }

        return $user->canMutateAsAdmin() ? true : null;
    }

    public function view(User $user, AttendanceSession $session): bool
    {
        return (int) $user->id === (int) $session->subject?->instructor_id;
    }

    public function update(User $user, AttendanceSession $session): bool
    {
        return $this->view($user, $session);
    }

    public function manage(User $user, AttendanceSession $session): bool
    {
        return $this->view($user, $session);
    }

    public function viewAssistantQr(User $user, AttendanceSession $session): bool
    {
        return $this->viewAssistantClass($user, $session) && $this->withinAssistantSessionWindow($session);
    }

    private function withinAssistantSessionWindow(AttendanceSession $session): bool
    {
        return $session->isSessionActive()
            && $session->subject !== null
            && app(AttendanceWindow::class)->forSubject($session->subject)->isOpen();
    }

    public function viewAssistantClass(User $user, AttendanceSession $session): bool
    {
        return $this->activeAssistantAssignment($user, $session) !== null;
    }

    private function activeAssistantAssignment(User $user, AttendanceSession $session): ?ClassStudentAssistant
    {
        if (!$user->isStudent() || !$user->isActive()) {
            return null;
        }

        $subject = $session->subject;
        if (!$subject || !$subject->hasStudent($user)) {
            return null;
        }

        $now = now('Asia/Manila');
        return ClassStudentAssistant::where('subject_id', $subject->id)
            ->where('student_id', $user->id)
            ->whereNotNull('active_slot')
            ->whereNull('revoked_at')
            ->where('starts_at', '<=', $now)
            ->where('expires_at', '>=', $now)
            ->first();
    }

    public function submitAssistantAttendance(User $user, AttendanceSession $session): bool
    {
        return (bool) $this->activeAssistantAssignment($user, $session)?->can_submit_attendance
            && $this->withinAssistantSessionWindow($session);
    }

    public function generateAssistantQr(User $user, AttendanceSession $session): bool
    {
        return $this->viewAssistantQr($user, $session);
    }
}
