<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use App\Models\User;
use App\Models\Subject;
use App\Models\Attendance;
use App\Models\Warning;
use App\Models\Notification;
use App\Models\Holiday;
use App\Events\NotificationSent;
use Carbon\Carbon;

class MarkAbsentStudents extends Command
{
    protected $signature = 'attendance:mark-absent {date?}';
    protected $description = 'Mark students as absent if they have no attendance record for today';

    public function handle()
    {
        // For testing/backfill, allow date parameter; date-only past dates evaluate the full day (23:59:59)
        $rawDateArg = $this->argument('date');
        $nowManila = now('Asia/Manila');
        if ($rawDateArg) {
            $today = Carbon::parse($rawDateArg, 'Asia/Manila')->timezone('Asia/Manila');
            $hasExplicitTime = str_contains((string) $rawDateArg, ':');
            if (!$hasExplicitTime) {
                $currentTime = $today->toDateString() < $nowManila->toDateString()
                    ? '23:59:59'
                    : $nowManila->format('H:i:s');
            } else {
                $currentTime = $today->format('H:i:s');
            }
        } else {
            $today = $nowManila;
            $currentTime = $today->format('H:i:s');
        }
        $dayName = $today->format('l'); // e.g. "Monday"

        // Check if today is a holiday (if auto holiday is enabled)
        if (\App\Models\Setting::get('auto_holiday', 1) && Holiday::isHoliday($today->toDateString())) {
            $holiday = Holiday::getHoliday($today->toDateString());
            $this->info("Today is a holiday: {$holiday->name}");
            $this->info("No students will be marked absent due to auto holiday exemption.");
            return;
        }

        // Get subjects scheduled for today whose end_time has passed
        $schedules = \App\Models\Schedule::with('subject')
            ->where('day', $dayName)
            ->where('end_time', '<', $currentTime)
            ->get();

        $absentCount = 0;
        $osasWarningsCount = 0;
        $notificationsSentCount = 0;

        foreach ($schedules as $schedule) {
            $subject = $schedule->subject;
            if (!$subject) continue;

            $scheduleStart = Carbon::parse($today->toDateString() . ' ' . $schedule->start_time, 'Asia/Manila');
            $students = $subject->getAllStudents();

            foreach ($students as $student) {
                if (!$student->isActive() || $student->student_registration_pending) {
                    continue;
                }

                // If student account was created after this class session started, skip marking absent
                if ($student->created_at) {
                    $studentCreated = Carbon::parse($student->created_at)->timezone('Asia/Manila');
                    if ($studentCreated->greaterThan($scheduleStart)) {
                        continue;
                    }
                }

                // If explicitly enrolled via enrollments table, ensure enrolled before session started
                if (\Illuminate\Support\Facades\Schema::hasTable('enrollments')) {
                    $enrollment = \Illuminate\Support\Facades\DB::table('enrollments')
                        ->where('user_id', $student->id)
                        ->where('subject_id', $subject->id)
                        ->first();
                    if ($enrollment && !empty($enrollment->created_at)) {
                        $enrolledAt = Carbon::parse($enrollment->created_at)->timezone('Asia/Manila');
                        if ($enrolledAt->greaterThan($scheduleStart)) {
                            continue;
                        }
                    }
                }

                $result = Attendance::createAbsentIfMissing([
                    'user_id' => $student->id,
                    'subject_id' => $subject->id,
                    'subject_code' => $subject->code,
                    'date' => $today->toDateString(),
                ]);

                if (!$result['created']) {
                    continue;
                }

                $absentCount++;

                // Send individual absence notification
                $this->sendAbsenceNotification($student, $subject, $today);
                $notificationsSentCount++;

                // Check for 3 consecutive absences and send OSAS warning
                if ($this->checkConsecutiveAbsences($student->id, $subject->code)) {
                    $osasWarningsCount++;
                    $this->info("OSAS warning sent to {$student->name} for {$subject->code}");
                }
            }
        }

        $this->info("Absent marking completed for {$today->toDateString()}");
        $this->info("Total absences marked: {$absentCount}");
        $this->info("Absence notifications sent: {$notificationsSentCount}");
        $this->info("OSAS warnings sent: {$osasWarningsCount}");
    }

    private function sendAbsenceNotification($student, $subject, $date)
    {
        $dateFormatted = $date->format('M j, Y');
        
        $message = "📋 You were marked absent in {$subject->name} ({$subject->code}) on {$dateFormatted}. If you attended this class, please contact your instructor immediately.";

        try {
            broadcast(new NotificationSent(
                userId: $student->id,
                message: $message,
                type: 'absence'
            ));
        } catch (\Exception $e) {
            // Broadcasting failed, continue silently
        }
    }

    private function checkConsecutiveAbsences($studentId, $subjectCode)
    {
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
                return $date instanceof \Carbon\Carbon ? $date : \Carbon\Carbon::parse($date);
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
                    return $this->sendAutomaticOsasWarning($studentId, $subjectCode);
                }
            }
        }

        return false;
    }

    private function sendAutomaticOsasWarning($studentId, $subjectCode): bool
    {
        $student = User::find($studentId);
        if (!$student || !$student->isActive()) {
            return false;
        }
        $subject = Subject::where('code', $subjectCode)->first();
        $subjectName = $subject ? $subject->name : $subjectCode;

        $message = "🚨 URGENT: You have been absent for 3 CONSECUTIVE sessions in {$subjectName}. YOU HAVE TO GO TO THE OSAS TO GET THE READMISSION TO ENTER MY CLASS.";

        // Save warning record (sent by system - use admin ID or null)
        $adminUser = User::where('role', 'admin')->first();

        try {
            Warning::create([
                'user_id' => $studentId,
                'subject_code' => $subjectCode,
                'type' => 'warning_consecutive_3',
                'message' => $message,
                'sent_by' => $adminUser ? $adminUser->id : null,
            ]);
        } catch (\Illuminate\Database\QueryException) {
            return false;
        }

        // Create notification
        Notification::create([
            'user_id' => $studentId,
            'sent_by' => $adminUser ? $adminUser->id : null,
            'type' => 'warning_consecutive_3',
            'subject_code' => $subjectCode,
            'message' => $message,
            'is_read' => false,
        ]);

        try {
            broadcast(new NotificationSent(
                userId: $studentId,
                message: $message,
                type: 'warning_consecutive_3'
            ));
        } catch (\Exception $e) {
            // Broadcasting failed, continue silently
        }

        return true;
    }
}
