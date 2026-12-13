<?php

namespace App\Policies;

use App\Models\AttendanceSession;
use App\Models\ClassStudentAssistant;
use App\Models\User;
use Carbon\Carbon;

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
        if (!$session->isSessionActive()) {
            return false;
        }

        $now = now('Asia/Manila');
        if (!$session->created_at) {
            return false;
        }
        $sessionStart = $session->created_at->copy()->timezone('Asia/Manila');
        $hoursElapsed = $sessionStart->diffInHours($now, false);
        $isSameOrOvernightSession = $sessionStart->isSameDay($now) || ($hoursElapsed >= 0 && $hoursElapsed <= 18);
        if (!$isSameOrOvernightSession) {
            return false;
        }

        $anchor = $sessionStart->isSameDay($now) ? $now : $sessionStart;
        $anchorDate = $anchor->toDateString();
        $anchorDay = $anchor->format('l');

        $subject = $session->subject;
        // The teacher may explicitly start an ad-hoc class. When a schedule
        // exists on the session's anchored day, assistants must wait until its window opens.
        $todaySchedules = $subject->schedules->filter(
            fn ($schedule) => strcasecmp(trim((string) ($schedule->day ?? '')), $anchorDay) === 0
        );
        if ($todaySchedules->isEmpty()) {
            return true;
        }

        $grace = max(0, (int) config('student_assistants.attendance_start_grace_minutes', 10));
        return $todaySchedules->contains(function ($schedule) use ($now, $anchorDate, $grace) {
            $startsAt = Carbon::parse($anchorDate . ' ' . $schedule->start_time, 'Asia/Manila');
            $endsAt = Carbon::parse($anchorDate . ' ' . $schedule->end_time, 'Asia/Manila');
            if ($endsAt->lte($startsAt)) {
                $endsAt->addDay();
            }

            return $now->betweenIncluded($startsAt->copy()->subMinutes($grace), $endsAt);
        });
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
