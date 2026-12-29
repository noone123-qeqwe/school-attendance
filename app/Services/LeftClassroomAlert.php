<?php

namespace App\Services;

use App\Models\Attendance;
use App\Models\Notification;
use App\View\Composers\SidebarComposer;
use Illuminate\Support\Facades\Log;

/** Tells a student, also on their phone, that the location check found them outside the classroom area. */
class LeftClassroomAlert
{
    public const LEFT = 'geofence_left';
    public const UNCONFIRMED = 'geofence_unconfirmed';
    public const ESCAPED = 'geofence_escaped';

    /** Walking along the edge of the area must not alert at every reading. */
    private const REPEAT_AFTER_MINUTES = 2;

    public function afterUpdate(Attendance $attendance): void
    {
        // A teacher who sets the mark by hand is not a location reading.
        if (!$attendance->wasChanged('monitoring_status') || $attendance->method === 'manual') {
            return;
        }

        try {
            $class = $attendance->subject_name ?: ($attendance->subject?->name ?? $attendance->subject_code);
            if ($attendance->monitoring_status === 'escaped') {
                $this->send($attendance, self::ESCAPED, "You were marked Escaped in {$class} because you did not return to the classroom area in time.");
            } elseif ($attendance->monitoring_status === 'warning') {
                $minutes = $attendance->session?->getGracePeriodMinutes() ?? 5;
                $limit = $minutes.' '.($minutes === 1 ? 'minute' : 'minutes');
                // Only a real reading moves the time of the last check. Blocked location does not.
                $attendance->wasChanged('last_location_check_at')
                    ? $this->send($attendance, self::LEFT, "You left the classroom area of {$class}. Go back within {$limit} or you will be marked Escaped.")
                    : $this->send($attendance, self::UNCONFIRMED, "The app cannot confirm that you are in {$class}. Turn on location and open the app in class within {$limit} or you will be marked Escaped.");
            }
        } catch (\Throwable $exception) {
            Log::warning('Left classroom alert failed', ['attendance_id' => $attendance->id, 'error' => $exception->getMessage()]);
        }
    }

    private function send(Attendance $attendance, string $type, string $message): void
    {
        $repeated = Notification::where('user_id', $attendance->user_id)
            ->where('type', $type)
            ->where('subject_code', $attendance->subject_code)
            ->where('created_at', '>=', now()->subMinutes(self::REPEAT_AFTER_MINUTES))
            ->exists();
        if ($repeated) {
            return;
        }

        Notification::create([
            'user_id' => $attendance->user_id,
            'type' => $type,
            'subject_code' => $attendance->subject_code,
            'message' => $message,
            'is_read' => false,
        ]);
        SidebarComposer::forgetStudentCache((int) $attendance->user_id);
    }
}
