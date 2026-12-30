<?php

namespace App\Services;

use App\Models\Attendance;
use App\Models\AttendanceSession;
use App\Models\Notification;
use App\View\Composers\SidebarComposer;
use Carbon\Carbon;

/** Tells the students of a class that their teacher opened attendance. */
class AttendanceOpenAlert
{
    public const TYPE = 'attendance_open';

    /** A teacher who restarts a session right away does not alert everyone again. */
    private const REPEAT_AFTER_MINUTES = 2;

    /** @return int Students alerted. */
    public function send(AttendanceSession $session): int
    {
        $subject = $session->subject;
        if (!$subject) {
            return 0;
        }

        $students = $subject->getAllStudents()->modelKeys();
        $done = Attendance::whereIn('user_id', $students)
            ->where('subject_id', $subject->id)
            ->where('date', now('Asia/Manila')->toDateString())
            ->where(fn ($query) => $query->where('status', '!=', 'Absent')->orWhere('excused', true))
            ->pluck('user_id');
        $told = Notification::where('type', self::TYPE)
            ->where('subject_code', $subject->code)
            ->where('created_at', '>=', now()->subMinutes(self::REPEAT_AFTER_MINUTES))
            ->pluck('user_id');
        $students = array_values(array_diff($students, $done->all(), $told->all()));

        // The code stays out of the alert: it proves the student is in the room.
        $until = Carbon::parse($session->session_ends_at)->timezone('Asia/Manila')->format('g:i A');
        $where = $session->other_room ? ' The class is in another room this time.' : '';
        $now = now();
        foreach (array_chunk($students, 500) as $ids) {
            Notification::insert(array_map(fn (int $id): array => [
                'user_id' => $id,
                'sent_by' => $session->created_by,
                'type' => self::TYPE,
                'subject_code' => $subject->code,
                'message' => "Attendance is open for {$subject->name}. Check in before {$until}.{$where}",
                'is_read' => false,
                'created_at' => $now,
                'updated_at' => $now,
            ], $ids));
        }
        foreach ($students as $id) {
            SidebarComposer::forgetStudentCache($id);
        }

        return count($students);
    }
}
