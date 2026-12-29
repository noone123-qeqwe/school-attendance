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
        $osasWarnings = fn (): int => Warning::where('type', \App\Services\ConsecutiveAbsences::TYPE)->count();
        $osasWarningsBefore = $osasWarnings();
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
                        if ($classSchedule->isForSectionOf($student)) {
                            return true;
                        }

                        // Include explicitly enrolled irregular/cross-section students when the subject has a single section schedule
                        return $subjectDistinctSectionCount === 1 && $enrollmentsByUserId->has($student->id);
                    })->values();
                }

                // This runs every half hour over all classes of the day: most students are already done.
                $recorded = $students->isEmpty() ? collect() : Attendance::withTrashed()
                    ->whereIn('user_id', $students->modelKeys())
                    ->where('date', $slotDateStr)
                    ->where(fn ($query) => $query->where('subject_id', $subject->id)->orWhere('subject_code', $subject->code))
                    ->pluck('user_id')->flip();

                $sectionLabel = $classSchedule?->section?->name ?: ($subject->section ?: null);

                foreach ($students as $student) {
                    if ($recorded->has($student->id) || !$student->isActive() || $student->student_registration_pending) {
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
                }
            }
        }

        $displayDate = $rawDateArg
            ? Carbon::parse($rawDateArg, 'Asia/Manila')->timezone('Asia/Manila')->toDateString()
            : $nowManila->toDateString();

        $this->info("Absent marking completed for {$displayDate}");
        $this->info("Total absences marked: {$absentCount}");
        $this->info("Absence notifications sent: {$notificationsSentCount}");
        $this->info("OSAS warnings sent: " . ($osasWarnings() - $osasWarningsBefore));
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
            if ($this->wasAddedAfter($cs, $start)) {
                continue;
            }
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
            if ($this->wasAddedAfter($schedule, $start)) {
                continue;
            }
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

    /** A class time added in the afternoon was not on anyone's schedule that morning. */
    private function wasAddedAfter(\Illuminate\Database\Eloquent\Model $slot, Carbon $start): bool
    {
        $addedAt = $slot->getAttribute('created_at');

        return $addedAt !== null && Carbon::parse($addedAt)->greaterThan($start);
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
}
