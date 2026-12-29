<?php

namespace App\Services;

use App\Models\AttendanceSession;
use App\Models\Attendance;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class AttendanceAutoCloseService
{
    /**
     * Close expired attendance sessions and mark absent students
     */
    public function closeExpiredSessions()
    {
        $now = now('Asia/Manila');

        // A class moved to another time ends its running session; nobody missed it.
        AttendanceSession::with('subject')->where('active', true)->where('session_ends_at', '>', $now)->get()
            ->each(fn (AttendanceSession $session) => app(QrSessionService::class)->followSchedule($session));

        // Find all sessions that have ended but are still marked active (eager-load subject)
        $expiredSessions = AttendanceSession::with('subject')
            ->where('active', true)
            ->where('session_ends_at', '<', $now)
            ->get();

        if ($expiredSessions->isEmpty()) {
            return 0;
        }

        $closedCount = 0;

        foreach ($expiredSessions as $session) {
            // Atomically claim session closure only while still active AND expired (guards against concurrent extend())
            $claimed = AttendanceSession::whereKey($session->id)
                ->where('active', true)
                ->where('session_ends_at', '<=', $now)
                ->update(['active' => false, 'webauthn_challenge' => null]);

            if ($claimed !== 1) {
                continue;
            }

            \App\Models\AttendanceQrToken::where('attendance_session_id', $session->id)
                ->whereNull('invalidated_at')
                ->update([
                    'active_session_id' => null,
                    'invalidated_at' => now(),
                ]);

            Log::info('Auto-closing expired session', [
                'session_id' => $session->id,
                'subject_code' => $session->subject_code,
                'session_ended_at' => $session->session_ends_at->toDateTimeString(),
            ]);

            // Mark absent students for this session
            $this->markAbsentStudentsForSession($session);
            $closedCount++;
        }

        return $closedCount;
    }

    /**
     * Mark students as absent if they didn't clock in during the session
     */
    private function markAbsentStudentsForSession(AttendanceSession $session)
    {
        $subject = $session->subject;
        if (!$subject) {
            Log::warning('Cannot mark absent - subject not found', ['subject_code' => $session->subject_code]);
            return;
        }

        $sessionEnd = Carbon::parse($session->session_ends_at ?? $session->expires_at ?? $session->created_at)->timezone('Asia/Manila');
        $sessionStart = $session->created_at
            ? Carbon::parse($session->created_at)->timezone('Asia/Manila')
            : $sessionEnd->copy();
        if ($sessionStart->greaterThan($sessionEnd)) {
            $sessionStart = $sessionEnd->copy();
        }
        $today = $sessionStart->toDateString();

        // A holiday or break added while the session was running: nobody missed a class.
        if (\App\Models\Holiday::closedOn($today)) {
            return;
        }

        // Only students who have this class on their own schedule can miss it
        $enrolledStudents = $subject->studentsExpectedOn($sessionStart);
        $studentIds = $enrolledStudents->modelKeys();

        // Pre-fetch explicit enrollments and already-recorded attendance user IDs in 2 batched queries
        $enrollmentsByUserId = !empty($studentIds)
            ? DB::table('enrollments')
                ->where('subject_id', $subject->id)
                ->whereIn('user_id', $studentIds)
                ->pluck('created_at', 'user_id')
            : collect();

        $existingAttendanceUserIds = !empty($studentIds)
            ? Attendance::withTrashed()
                ->whereIn('user_id', $studentIds)
                ->where('date', $today)
                ->where(function ($q) use ($subject, $session) {
                    $q->where('subject_id', $subject->id)
                        ->orWhere('subject_code', $session->subject_code);
                })
                ->pluck('user_id')
                ->flip()
            : collect();

        $academicYearId = \App\Models\AcademicYear::currentId();
        $absentCount = 0;

        foreach ($enrolledStudents as $student) {
            if (!$student->isActive() || $student->student_registration_pending) {
                continue;
            }

            // Skip students who already have an attendance record for this session date
            if ($existingAttendanceUserIds->has($student->id)) {
                continue;
            }

            // Students/accounts added after this session began were not expected to attend it.
            if ($student->created_at) {
                $studentCreated = Carbon::parse($student->created_at)->timezone('Asia/Manila');
                if ($studentCreated->greaterThan($sessionStart)) {
                    continue;
                }
            }

            // Explicit enrollment must also predate the session.
            $enrolledAtRaw = $enrollmentsByUserId->get($student->id);
            if (!empty($enrolledAtRaw)) {
                $enrolledAt = Carbon::parse($enrolledAtRaw)->timezone('Asia/Manila');
                if ($enrolledAt->greaterThan($sessionStart)) {
                    continue;
                }
            }

            $result = Attendance::createAbsentIfMissing([
                'user_id' => $student->id,
                'subject_id' => $subject->id,
                'subject_code' => $session->subject_code,
                'date' => $today,
            ], [
                'session_id' => $session->id,
                'academic_year_id' => $academicYearId,
                'subject_name' => $subject->name,
                'class' => $subject->section ?? $student->section ?? 'Regular',
                'time_in' => null,
                'latitude' => null,
                'longitude' => null,
            ]);

            if ($result['created']) {
                $absentCount++;

                Log::info('Auto-marked student absent', [
                    'student_id' => $student->id,
                    'student_name' => $student->name,
                    'subject_code' => $session->subject_code,
                    'date' => $today,
                ]);

            }
        }

        Log::info('Auto-absent marking completed', [
            'session_id' => $session->id,
            'subject_code' => $session->subject_code,
            'total_enrolled' => $enrolledStudents->count(),
            'marked_absent' => $absentCount,
        ]);
    }
}
