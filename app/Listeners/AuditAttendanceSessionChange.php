<?php

namespace App\Listeners;

use App\Events\AttendanceSessionChanged;
use App\Jobs\SendTeacherSessionNotification;
use App\Models\AttendanceSession;
use App\Models\Notification;
use App\Models\User;
use App\View\Composers\SidebarComposer;

class AuditAttendanceSessionChange
{
    public function handle(AttendanceSessionChanged $event): void
    {
        $session = AttendanceSession::find($event->sessionId);
        if (!$session) return;

        $activity = activity('attendance-session')->performedOn($session)
            ->withProperties([
                'attendance_session_id' => $session->id,
                'subject_code' => $event->subjectCode,
                'session_ends_at' => $event->sessionEndsAt,
            ]);
        $actor = User::find($event->actorId ?? $event->teacherId);
        if ($actor) $activity->causedBy($actor);
        $activity->log('attendance_session_' . $event->changeType);

        // The teacher was not there, so the notice names the student assistant who did it.
        if ($actor?->isStudent()) {
            Notification::create([
                'user_id' => $event->teacherId,
                'related_user_id' => $actor->id,
                'sent_by' => $actor->id,
                'type' => 'attendance_session_' . $event->changeType,
                'subject_code' => $event->subjectCode,
                'message' => "Student assistant {$actor->name} " . ($event->changeType === 'started' ? 'started' : 'ended') . " attendance for {$event->subjectCode} at " . now('Asia/Manila')->format('g:i A') . '.',
                'is_read' => false,
            ]);
            SidebarComposer::forgetTeacherCache($event->teacherId);

            return;
        }

        if (in_array($event->changeType, ['extended', 'closed'], true)) {
            SendTeacherSessionNotification::dispatch(
                $event->teacherId, $event->sessionId, $event->subjectCode, $event->changeType
            );
        }
    }
}
