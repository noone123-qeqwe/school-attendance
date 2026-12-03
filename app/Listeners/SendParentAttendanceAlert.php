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

        // Only alert for unexcused Absent or Late
        if (!in_array($attendance->status, ['Absent', 'Late'], true) || $attendance->excused) {
            return;
        }

        // We assume attendance has a related user
        $student = User::with('parents')->find((int) $attendance->user_id);
        if (!$student) {
            return;
        }

        $teacherId = auth()->id();
        $subjectName = $attendance->subject ? $attendance->subject->name : $attendance->subject_code;

        $type = $attendance->status === 'Absent' ? 'absence_alert' : 'late_alert';
        $formattedDate = \Carbon\Carbon::parse($attendance->date)->format('M d, Y');
        $parentMessage = "Your child, {$student->name}, was marked {$attendance->status} in {$subjectName} on {$formattedDate}.";
        $studentMessage = "You were marked {$attendance->status} in {$subjectName} on {$formattedDate}.";

        // Create the notification for the student
        Notification::create([
            'user_id' => $student->id,
            'sent_by' => $teacherId,
            'type' => $type,
            'subject_code' => $attendance->subject_code,
            'message' => $studentMessage,
            'is_read' => false,
        ]);
        SidebarComposer::forgetStudentCache((int) $student->id);

        // Create the notification for each active linked parent/guardian
        foreach ($student->parents as $parent) {
            if (!$parent->isActive()) {
                continue;
            }
            $prefs = is_array($parent->notification_preferences) ? $parent->notification_preferences : [];
            if (($prefs['push_notifications'] ?? $prefs['in_app'] ?? true) === false) {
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
