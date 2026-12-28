<?php

namespace App\Services;

use App\Models\AttendanceSession;
use App\Models\Attendance;
use App\Models\Subject;
use App\Models\User;
use App\Models\Warning;
use App\Models\Notification;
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

        // Find all sessions that have ended but are still marked active (eager-load subject)
        $expiredSessions = AttendanceSession::with('subject')
            ->where('active', true)
            ->where('session_ends_at', '<', $now)
            ->get();

        if ($expiredSessions->isEmpty()) {
            return 0;
        }

        // Fetch system admin ID once outside all loops
        $adminUserId = User::where('role', 'admin')->value('id');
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
            $this->markAbsentStudentsForSession($session, $adminUserId);
            $closedCount++;
        }

        return $closedCount;
    }

    /**
     * Mark students as absent if they didn't clock in during the session
     */
    private function markAbsentStudentsForSession(AttendanceSession $session, ?int $adminUserId = null)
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

                // Check for consecutive absences and send OSAS warning if needed
                $this->checkConsecutiveAbsences($student, $subject, $adminUserId);
            }
        }

        Log::info('Auto-absent marking completed', [
            'session_id' => $session->id,
            'subject_code' => $session->subject_code,
            'total_enrolled' => $enrolledStudents->count(),
            'marked_absent' => $absentCount,
        ]);
    }

    /**
     * Check if a student has 3 consecutive absences and send OSAS warning
     */
    private function checkConsecutiveAbsences(User $student, Subject $subject, ?int $adminUserId = null)
    {
        $studentId = $student->id;
        $subjectCode = $subject->code;

        // Get the last 3 attendance records for this student in this subject
        $recentAttendance = Attendance::where('user_id', $studentId)
            ->where('subject_code', $subjectCode)
            ->orderBy('date', 'desc')
            ->take(3)
            ->get();

        // Check if all 3 are unexcused absences/escapes and consecutive
        if ($recentAttendance->count() >= 3 &&
            $recentAttendance->every(fn ($record) => in_array($record->status, ['Absent', 'Escaped'], true) && !$record->excused)) {

            // Check if dates are consecutive (allowing for weekends/holidays)
            $dates = $recentAttendance->pluck('date')->map(function ($date) {
                return $date instanceof Carbon ? $date : Carbon::parse($date);
            })->sort()->values();

            $isConsecutive = true;
            for ($i = 1; $i < $dates->count(); $i++) {
                // Carbon 3 diffInDays is signed; always take absolute day delta
                $daysDiff = abs($dates[$i]->diffInDays($dates[$i - 1]));
                // Allow up to 7 days difference (accounting for weekends)
                if ($daysDiff > 7) {
                    $isConsecutive = false;
                    break;
                }
            }

            if ($isConsecutive) {
                // Check if OSAS warning already sent
                $osasWarningExists = Warning::where('user_id', $studentId)
                    ->where('subject_code', $subjectCode)
                    ->where('type', 'warning_consecutive_3')
                    ->exists();

                if (!$osasWarningExists) {
                    $this->sendAutomaticOsasWarning($student, $subject, $adminUserId);
                }
            }
        }
    }

    /**
     * Send automatic OSAS warning for 3 consecutive absences
     */
    private function sendAutomaticOsasWarning(User $student, Subject $subject, ?int $adminUserId = null)
    {
        $studentId = $student->id;
        $subjectCode = $subject->code;
        $subjectName = $subject->name ?: $subjectCode;

        $message = "🚨 URGENT: You have been absent for 3 CONSECUTIVE sessions in {$subjectName}. YOU HAVE TO GO TO THE OSAS TO GET THE READMISSION TO ENTER MY CLASS.";

        $created = DB::transaction(function () use ($studentId, $subjectCode, $message, $adminUserId): bool {
            User::whereKey($studentId)->lockForUpdate()->first();

            $exists = Warning::where('user_id', $studentId)
                ->where('subject_code', $subjectCode)
                ->where('type', 'warning_consecutive_3')
                ->lockForUpdate()
                ->exists();

            if ($exists) {
                return false;
            }

            Warning::create([
                'user_id' => $studentId,
                'subject_code' => $subjectCode,
                'type' => 'warning_consecutive_3',
                'message' => $message,
                'sent_by' => $adminUserId,
            ]);

            return true;
        }, 3);

        if (!$created) {
            return;
        }

        // Create notification for student
        Notification::create([
            'user_id' => $studentId,
            'sent_by' => $adminUserId,
            'type' => 'warning_consecutive_3',
            'subject_code' => $subjectCode,
            'message' => $message,
            'is_read' => false,
        ]);
        \App\View\Composers\SidebarComposer::forgetStudentCache((int) $studentId);

        // Notify active linked parents honoring in-app notification preferences
        foreach ($student->parents()->get() as $parent) {
            if (!$parent->isActive() || !\App\Support\ParentNavigation::allowsInAppNotifications($parent)) {
                continue;
            }
            Notification::create([
                'user_id' => $parent->id,
                'related_user_id' => $studentId,
                'sent_by' => $adminUserId,
                'type' => 'warning_consecutive_3',
                'subject_code' => $subjectCode,
                'message' => "OSAS Warning for {$student->name} ({$subjectName}): {$message}",
                'is_read' => false,
            ]);
            \App\View\Composers\SidebarComposer::forgetParentCache((int) $parent->id);
        }

        try {
            broadcast(new \App\Events\NotificationSent(
                userId: $studentId,
                message: $message,
                type: 'warning_consecutive_3'
            ));
        } catch (\Exception $e) {
            // Broadcasting failed, continue silently
            Log::warning('Failed to broadcast OSAS warning notification', [
                'error' => $e->getMessage(),
                'student_id' => $studentId,
                'subject_code' => $subjectCode,
            ]);
        }

        Log::info('Auto-sent OSAS warning', [
            'student_id' => $studentId,
            'student_name' => $student->name,
            'subject_code' => $subjectCode,
            'subject_name' => $subjectName,
        ]);
    }
}
