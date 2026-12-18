<?php

namespace App\Listeners;

use App\Events\AttendanceMarked;
use App\Models\Notification;
use App\Models\User;
use App\View\Composers\SidebarComposer;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\InteractsWithQueue;

class SendParentAttendanceAlert
{
    /**
     * Create the event listener.
     */
    public function __construct()
    {
        //
    }

    /**
     * Handle the event.
     */
    public function handle(AttendanceMarked $event): void
    {
        $attendance = $event->attendance;

        // QR/code attendance explicitly opts in to a parent check-in alert.
        // Keep existing absence/late alerts for all existing event sources.
        $isCheckIn = $attendance->status === 'Present' && $event->notifyParentOnPresent;
        if ($attendance->status === 'Present' && !$isCheckIn) {
            return;
        }

        if (!$isCheckIn && (!in_array($attendance->status, ['Absent', 'Late'], true) || $attendance->excused)) {
            return;
        }

        // We assume attendance has a related active student
        $student = User::with('parents')->find((int) $attendance->user_id);
        if (!$student || !$student->isStudent() || !$student->isActive() || $student->student_registration_pending) {
            return;
        }

        $authUser = auth()->user();
        $teacherId = $attendance->subject?->instructor_id
            ?? ($attendance->subject_code ? \App\Models\Subject::where('code', $attendance->subject_code)->value('instructor_id') : null)
            ?? ($authUser && ($authUser->isTeacher() || $authUser->isAdmin()) ? $authUser->id : null);
        $subjectName = $attendance->subject ? $attendance->subject->name : $attendance->subject_code;

        $type = match ($attendance->status) {
            'Absent' => 'absence_alert',
            'Late' => 'late_alert',
            default => 'checkin',
        };
        $formattedDate = \Carbon\Carbon::parse($attendance->date)->format('M d, Y');
        if ($isCheckIn) {
            $checkInTime = $attendance->time_in
                ? \Carbon\Carbon::parse($attendance->time_in)->format('g:i A')
                : 'the recorded class time';
            $parentMessage = "Your child, {$student->name}, checked in to {$subjectName} at {$checkInTime} on {$formattedDate}.";
            $studentMessage = "You checked in to {$subjectName} at {$checkInTime} on {$formattedDate}.";
        } else {
            $parentMessage = "Your child, {$student->name}, was marked {$attendance->status} in {$subjectName} on {$formattedDate}.";
            $studentMessage = "You were marked {$attendance->status} in {$subjectName} on {$formattedDate}.";
        }

        $dedupeWindowStart = now()->subMinutes(5);

        // Existing absence/late notices also go to the student. A successful
        // check-in confirmation is parent-facing; the student already sees the
        // success response in the QR/code flow.
        if (!$isCheckIn) {
            $studentAlreadyNotified = Notification::where('user_id', $student->id)
                ->where('type', $type)
                ->where('subject_code', $attendance->subject_code)
                ->whereLike('message', "%{$formattedDate}%", caseSensitive: false)
                ->where('created_at', '>=', $dedupeWindowStart)
                ->exists();

            if (!$studentAlreadyNotified) {
                Notification::create([
                    'user_id' => $student->id,
                    'sent_by' => $teacherId,
                    'type' => $type,
                    'subject_code' => $attendance->subject_code,
                    'message' => $studentMessage,
                    'is_read' => false,
                ]);
                SidebarComposer::forgetStudentCache((int) $student->id);
            }
        }

        // Create the notification for each active linked parent/guardian
        foreach ($student->parents as $parent) {
            if (!$parent->isActive()) {
                continue;
            }
            $prefs = is_array($parent->notification_preferences) ? $parent->notification_preferences : [];
            if (($prefs['push_notifications'] ?? $prefs['in_app'] ?? $prefs['push'] ?? true) === false) {
                continue;
            }

            $parentAlreadyNotified = Notification::where('user_id', $parent->id)
                ->where('related_user_id', $student->id)
                ->where('type', $type)
                ->where('subject_code', $attendance->subject_code)
                ->whereLike('message', "%{$formattedDate}%", caseSensitive: false)
                ->where('created_at', '>=', $dedupeWindowStart)
                ->exists();

            if ($parentAlreadyNotified) {
                continue;
            }

            Notification::create([
                'user_id' => $parent->id,
                'related_user_id' => $student->id,
                'sent_by' => $teacherId,
                'type' => $type,
                'subject_code' => $attendance->subject_code,
                'message' => $parentMessage,
                'is_read' => false,
            ]);
            SidebarComposer::forgetParentCache((int) $parent->id);
        }
    }
}
