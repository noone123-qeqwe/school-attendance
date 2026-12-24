<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use App\Models\AcademicYear;
use App\Models\ClassSchedule;
use App\Models\Event;
use App\Models\User;
use App\Models\Subject;
use App\Models\Attendance;
use App\Models\Warning;
use App\Models\Notification;
use App\Models\Holiday;
use App\Events\NotificationSent;
use App\View\Composers\SidebarComposer;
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
        $candidateDates = [];

        if ($rawDateArg) {
            $targetDate = Carbon::parse($rawDateArg, 'Asia/Manila')->timezone('Asia/Manila');
            $hasExplicitTime = str_contains((string) $rawDateArg, ':');
            $evalMoment = $hasExplicitTime ? $targetDate->copy() : $nowManila->copy();
            $candidateDates[] = [$targetDate->copy()->startOfDay(), $evalMoment, false];
        } else {
            $evalMoment = $nowManila->copy();
            // Live sweep checks today AND yesterday's overnight / late-night slots ending recently
            $candidateDates[] = [$nowManila->copy()->subDay()->startOfDay(), $evalMoment, true];
            $candidateDates[] = [$nowManila->copy()->startOfDay(), $evalMoment, false];
        }

        $autoHolidayEnabled = (bool) \App\Models\Setting::get('auto_holiday', 1);
        $academicYearId = AcademicYear::currentId();
        $hasEnrollmentsTable = \Illuminate\Support\Facades\Schema::hasTable('enrollments');
        $subjectDistinctSectionCounts = ClassSchedule::query()
            ->selectRaw('subject_id, COUNT(DISTINCT section_id) as cnt')
            ->whereNotNull('section_id')
            ->groupBy('subject_id')
            ->pluck('cnt', 'subject_id')
            ->map(static fn ($cnt): int => (int) $cnt);

        $absentCount = 0;
        $osasWarningsCount = 0;
        $notificationsSentCount = 0;

        foreach ($candidateDates as [$slotDate, $evalMoment, $overnightOrLateOnly]) {
            $slotDateStr = $slotDate->toDateString();
            $dayName = $slotDate->format('l');

            // Skip holidays (both Holidays table and non-cancelled holiday Events)
            if ($autoHolidayEnabled && $this->isHolidayDate($slotDateStr)) {
                if (!$overnightOrLateOnly) {
                    $holiday = Holiday::getHoliday($slotDateStr);
                    $holidayName = $holiday?->name ?? 'School Holiday';
                    $this->info("Today is a holiday: {$holidayName}");
                    $this->info("No students will be marked absent due to auto holiday exemption.");
                }
                continue;
            }

            $slots = $this->resolveEndedSlotsForDate($slotDate, $dayName, $evalMoment, $overnightOrLateOnly);

            foreach ($slots as $slot) {
                /** @var Subject $subject */
                $subject = $slot['subject'];
                /** @var Carbon $scheduleStart */
                $scheduleStart = $slot['start'];
                /** @var ClassSchedule|null $classSchedule */
                $classSchedule = $slot['class_schedule'];

                $students = $subject->getAllStudents();
                $enrollmentsByUserId = ($hasEnrollmentsTable && $students->isNotEmpty())
                    ? DB::table('enrollments')
                        ->where('subject_id', $subject->id)
                        ->whereIn('user_id', $students->modelKeys())
                        ->pluck('created_at', 'user_id')
                    : collect();

                if ($classSchedule !== null) {
                    $subjectDistinctSectionCount = $subjectDistinctSectionCounts->get((int) $subject->id, 0);
                    $students = $students->filter(function (User $student) use ($classSchedule, $enrollmentsByUserId, $subjectDistinctSectionCount): bool {
                        if ($this->belongsToSlotSection($classSchedule, $student)) {
                            return true;
                        }

                        // Include explicitly enrolled irregular/cross-section students when the subject has a single section schedule
                        return $subjectDistinctSectionCount === 1 && $enrollmentsByUserId->has($student->id);
                    })->values();
                }

                $sectionLabel = $classSchedule?->section?->name ?: ($subject->section ?: null);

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
                    $enrolledAtRaw = $enrollmentsByUserId->get($student->id);
                    if (!empty($enrolledAtRaw)) {
                        $enrolledAt = Carbon::parse($enrolledAtRaw)->timezone('Asia/Manila');
                        if ($enrolledAt->greaterThan($scheduleStart)) {
                            continue;
                        }
                    }

                    $result = Attendance::createAbsentIfMissing([
                        'user_id' => $student->id,
                        'subject_id' => $subject->id,
                        'subject_code' => $subject->code,
                        'date' => $slotDateStr,
                    ], [
                        'academic_year_id' => $academicYearId,
                        'subject_name' => $subject->name,
                        'class' => $sectionLabel ?? $student->section ?? 'Regular',
                    ]);

                    if (!$result['created']) {
                        continue;
                    }

                    $absentCount++;

                    // Send individual absence notification
                    $this->sendAbsenceNotification($student, $subject, $slotDate);
                    $notificationsSentCount++;

                    // Check for 3 consecutive absences and send OSAS warning
                    if ($this->checkConsecutiveAbsences($student->id, $subject->code)) {
                        $osasWarningsCount++;
                        $this->info("OSAS warning sent to {$student->name} for {$subject->code}");
                    }
                }
            }
        }

        $displayDate = $rawDateArg
            ? Carbon::parse($rawDateArg, 'Asia/Manila')->timezone('Asia/Manila')->toDateString()
            : $nowManila->toDateString();

        $this->info("Absent marking completed for {$displayDate}");
        $this->info("Total absences marked: {$absentCount}");
        $this->info("Absence notifications sent: {$notificationsSentCount}");
        $this->info("OSAS warnings sent: {$osasWarningsCount}");
    }

    private function isHolidayDate(string $dateStr): bool
    {
        if (Holiday::isHoliday($dateStr)) {
            return true;
        }

        return Event::where('type', 'holiday')
            ->where(fn ($q) => $q->whereNull('status')->orWhere('status', '!=', 'cancelled'))
            ->whereDate('date', $dateStr)
            ->exists();
    }

    /**
     * Resolve schedule slots for a given calendar date whose real end timestamp has passed.
     * Prefers section-aware ClassSchedule rows for any subject that defines them, falling back
     * to legacy Schedule rows otherwise. Correctly handles overnight slots where end_time <= start_time.
     *
     * @return array<int, array{subject: Subject, start: Carbon, end: Carbon, class_schedule: ?ClassSchedule}>
     */
    private function resolveEndedSlotsForDate(Carbon $slotDate, string $dayName, Carbon $evalMoment, bool $overnightOrLateOnly): array
    {
        $slotDateStr = $slotDate->toDateString();
        $lateNightCutoff = $slotDate->copy()->setTime(23, 29, 0);
        $slots = [];

        $subjectsWithClassSchedules = ClassSchedule::query()
            ->select('subject_id')
            ->distinct()
            ->pluck('subject_id')
            ->map(fn ($id) => (int) $id)
            ->flip();

        $classSchedules = ClassSchedule::with(['subject.academicYear', 'section.course'])
            ->where('day_of_week', $dayName)
            ->get();

        foreach ($classSchedules as $cs) {
            if (!$cs->subject?->runsOn($slotDate) || empty($cs->start_time) || empty($cs->end_time)) {
                continue;
            }
            $start = Carbon::parse($slotDateStr . ' ' . $cs->start_time, 'Asia/Manila');
            $end = Carbon::parse($slotDateStr . ' ' . $cs->end_time, 'Asia/Manila');
            $isOvernight = $end->lte($start);
            if ($isOvernight) {
                $end->addDay();
            }
            if ($overnightOrLateOnly && !$isOvernight && $end->lt($lateNightCutoff)) {
                continue;
            }
            if ($end->lt($evalMoment)) {
                $slots[] = [
                    'subject' => $cs->subject,
                    'start' => $start,
                    'end' => $end,
                    'class_schedule' => $cs,
                ];
            }
        }

        $legacySchedules = \App\Models\Schedule::with('subject.academicYear')
            ->where('day', $dayName)
            ->get();

        foreach ($legacySchedules as $schedule) {
            $subject = $schedule->subject;
            if (!$subject?->runsOn($slotDate) || $subjectsWithClassSchedules->has((int) $subject->id)) {
                continue;
            }
            if (empty($schedule->start_time) || empty($schedule->end_time)) {
                continue;
            }
            $start = Carbon::parse($slotDateStr . ' ' . $schedule->start_time, 'Asia/Manila');
            $end = Carbon::parse($slotDateStr . ' ' . $schedule->end_time, 'Asia/Manila');
            $isOvernight = $end->lte($start);
            if ($isOvernight) {
                $end->addDay();
            }
            if ($overnightOrLateOnly && !$isOvernight && $end->lt($lateNightCutoff)) {
                continue;
            }
            if ($end->lt($evalMoment)) {
                $slots[] = [
                    'subject' => $subject,
                    'start' => $start,
                    'end' => $end,
                    'class_schedule' => null,
                ];
            }
        }

        return $slots;
    }

    private function belongsToSlotSection(ClassSchedule $slot, User $student): bool
    {
        $section = $slot->section;
        $studentSection = trim((string) $student->section);
        $sectionCourse = trim((string) $section?->course?->code);
        $studentCourse = trim((string) ($student->course ?: 'BSCS'));

        return $studentSection !== ''
            && $section !== null
            && strcasecmp(trim((string) $section->name), $studentSection) === 0
            && (string) $section->year_level === (string) $student->year_level
            && $sectionCourse !== ''
            && strcasecmp($sectionCourse, $studentCourse) === 0;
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

        // Save warning record atomically (sent by system - use admin ID or null)
        $adminUser = User::where('role', 'admin')->first();

        $created = DB::transaction(function () use ($studentId, $subjectCode, $message, $adminUser): bool {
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
                'sent_by' => $adminUser ? $adminUser->id : null,
            ]);

            return true;
        }, 3);

        if (!$created) {
            return false;
        }

        // Create notification for student
        Notification::create([
            'user_id' => $studentId,
            'sent_by' => $adminUser ? $adminUser->id : null,
            'type' => 'warning_consecutive_3',
            'subject_code' => $subjectCode,
            'message' => $message,
            'is_read' => false,
        ]);
        SidebarComposer::forgetStudentCache((int) $studentId);

        // Notify active linked parents honoring in-app preferences
        foreach ($student->parents()->get() as $parent) {
            if (!$parent->isActive() || !\App\Support\ParentNavigation::allowsInAppNotifications($parent)) {
                continue;
            }
            Notification::create([
                'user_id' => $parent->id,
                'related_user_id' => $studentId,
                'sent_by' => $adminUser ? $adminUser->id : null,
                'type' => 'warning_consecutive_3',
                'subject_code' => $subjectCode,
                'message' => "OSAS Warning for {$student->name} ({$subjectName}): {$message}",
                'is_read' => false,
            ]);
            SidebarComposer::forgetParentCache((int) $parent->id);
        }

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
