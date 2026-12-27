<?php

namespace App\Actions\Attendance;

use App\Models\AcademicYear;
use App\Models\Attendance;
use App\Models\Holiday;
use App\Models\Subject;
use App\Models\User;
use App\Services\StudentScheduleService;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class CalculateMissedAttendanceAction
{
    /**
     * Calculate unrecorded missed class sessions for a student per subject.
     *
     * @return array<string, int> Associative array of [subject_code => missed_count]
     */
    public function executePerSubject(User $student, ?Collection $subjects = null): array
    {
        if (!$student->year_level || !$student->semester) {
            return [];
        }

        $now = now('Asia/Manila');
        $todayDate = $now->toDateString();
        $currentTime = $now->format('H:i:s');
        $bypassCache = app()->runningUnitTests() || app()->environment('testing');

        $cacheKey = $this->studentCacheKey($student->id, $todayDate, $now);
        if (!$bypassCache) {
            $cachedMisses = Cache::get($cacheKey);
            if (is_array($cachedMisses)) {
                return $cachedMisses;
            }
        }

        // 1. Fetch relevant subjects with preloaded schedules
        $subjects = $this->resolveStudentSubjects($student, $subjects);

        if ($subjects->isEmpty()) {
            return [];
        }

        // 2. Resolve tracking start date (bounded by student registration and enrollment)
        $earliestRecord = Attendance::where('user_id', $student->id)->min('date');
        $semesterStart = $this->resolveSemesterStart($bypassCache);

        [$studentRegisteredAt, $startDate] = $this->resolveStudentStartWindow(
            $student,
            $earliestRecord,
            $semesterStart,
            $now
        );

        // Pre-fetch explicit pivot enrollments directly (no information_schema check)
        $pivotEnrollments = DB::table('enrollments')
            ->where('user_id', $student->id)
            ->pluck('created_at', 'subject_id');

        // 3. Pre-fetch active holidays in a single lookup list (cached outside tests)
        $startDateStr = $startDate->toDateString();
        $holidaySet = $this->loadActiveHolidaySet($startDateStr, $todayDate, $bypassCache);

        // 4. Pre-fetch all actual attendance counts grouped by subject in 1 query
        $actualCounts = Attendance::where('user_id', $student->id)
            ->whereIn('subject_code', $subjects->pluck('code'))
            ->whereBetween('date', [$startDateStr, $todayDate])
            ->selectRaw('subject_code, count(*) as count')
            ->groupBy('subject_code')
            ->pluck('count', 'subject_code');

        $missesPerSubject = $this->computeMissesForStudent(
            $student,
            $subjects,
            $startDate,
            $studentRegisteredAt,
            $pivotEnrollments,
            $holidaySet,
            $actualCounts,
            $now,
            $todayDate,
            $currentTime
        );

        if (!$bypassCache) {
            Cache::put($cacheKey, $missesPerSubject, 300);
        }

        return $missesPerSubject;
    }

    /**
     * Calculate total unrecorded missed class sessions for multiple students in 4 batched queries.
     *
     * @param Collection<int, User> $students
     * @param array<int, Collection<int, Subject>> $subjectsByStudentId
     * @return array<int, int> Associative array of [student_id => total_missed_count]
     */
    public function executeBatchForStudents(Collection $students, array $subjectsByStudentId = []): array
    {
        $results = [];
        foreach ($students as $student) {
            $results[(int) $student->id] = 0;
        }

        if ($students->isEmpty()) {
            return $results;
        }

        $now = now('Asia/Manila');
        $todayDate = $now->toDateString();
        $currentTime = $now->format('H:i:s');
        $bypassCache = app()->runningUnitTests() || app()->environment('testing');

        $uncachedStudents = [];
        $resolvedSubjectsById = [];
        $allSubjectCodes = [];

        foreach ($students as $student) {
            $sid = (int) $student->id;
            if (!$student->year_level || !$student->semester) {
                continue;
            }

            if (!$bypassCache) {
                $cachedMisses = Cache::get($this->studentCacheKey($sid, $todayDate, $now));
                if (is_array($cachedMisses)) {
                    $results[$sid] = array_sum($cachedMisses);
                    continue;
                }
            }

            $subjects = $this->resolveStudentSubjects($student, $subjectsByStudentId[$sid] ?? null);
            if ($subjects->isEmpty()) {
                continue;
            }

            $uncachedStudents[$sid] = $student;
            $resolvedSubjectsById[$sid] = $subjects;
            foreach ($subjects as $subj) {
                if (!empty($subj->code)) {
                    $allSubjectCodes[$subj->code] = true;
                }
            }
        }

        if ($uncachedStudents === []) {
            return $results;
        }

        $studentIds = array_keys($uncachedStudents);
        $semesterStart = $this->resolveSemesterStart($bypassCache);

        // Batched Query 1: Earliest attendance date per student
        $earliestByStudent = Attendance::whereIn('user_id', $studentIds)
            ->selectRaw('user_id, MIN(date) as min_date')
            ->groupBy('user_id')
            ->pluck('min_date', 'user_id');

        $studentWindows = [];
        $globalMinStart = null;
        foreach ($uncachedStudents as $sid => $student) {
            [$studentRegisteredAt, $startDate] = $this->resolveStudentStartWindow(
                $student,
                $earliestByStudent->get($sid),
                $semesterStart,
                $now
            );
            $studentWindows[$sid] = [$studentRegisteredAt, $startDate];
            if ($globalMinStart === null || $startDate->lt($globalMinStart)) {
                $globalMinStart = $startDate->copy();
            }
        }

        $globalStartStr = $globalMinStart->toDateString();

        // Batched Query 2: Explicit enrollments for all students
        $enrollmentsByStudent = DB::table('enrollments')
            ->whereIn('user_id', $studentIds)
            ->get(['user_id', 'subject_id', 'created_at'])
            ->groupBy('user_id')
            ->map(fn ($rows) => $rows->pluck('created_at', 'subject_id'));

        // Batched Query 3: Active holidays across the combined window (cached outside tests)
        $holidaySet = $this->loadActiveHolidaySet($globalStartStr, $todayDate, $bypassCache);

        // Batched Query 4: Actual attendance counts per (user_id, subject_code)
        $subjectCodesList = array_keys($allSubjectCodes);
        $actualCountsByStudent = $subjectCodesList !== []
            ? Attendance::whereIn('user_id', $studentIds)
                ->whereIn('subject_code', $subjectCodesList)
                ->whereBetween('date', [$globalStartStr, $todayDate])
                ->selectRaw('user_id, subject_code, COUNT(*) as count')
                ->groupBy('user_id', 'subject_code')
                ->toBase()
                ->get()
                ->groupBy('user_id')
                ->map(fn ($rows) => $rows->pluck('count', 'subject_code'))
            : collect();

        foreach ($uncachedStudents as $sid => $student) {
            [$studentRegisteredAt, $startDate] = $studentWindows[$sid];
            $missesPerSubject = $this->computeMissesForStudent(
                $student,
                $resolvedSubjectsById[$sid],
                $startDate,
                $studentRegisteredAt,
                $enrollmentsByStudent->get($sid, collect()),
                $holidaySet,
                $actualCountsByStudent->get($sid, collect()),
                $now,
                $todayDate,
                $currentTime
            );

            if (!$bypassCache) {
                Cache::put($this->studentCacheKey($sid, $todayDate, $now), $missesPerSubject, 300);
            }

            $results[$sid] = array_sum($missesPerSubject);
        }

        return $results;
    }

    /**
     * Calculate unrecorded missed class sessions for a student across all subjects.
     */
    public function execute(User $student, ?Collection $subjects = null): int
    {
        return array_sum($this->executePerSubject($student, $subjects));
    }

    private function studentCacheKey(int $studentId, string $todayDate, Carbon $now): string
    {
        return "student_missed_att_{$studentId}_{$todayDate}_" . floor($now->minute / 5);
    }

    private function resolveStudentSubjects(User $student, ?Collection $subjects): Collection
    {
        if ($subjects === null) {
            $subjects = $student->isStudent()
                ? app(StudentScheduleService::class)->subjectsFor($student)
                : Subject::where('year_level', $student->year_level)
                    ->where('semester', $student->semester)
                    ->where(function ($q) use ($student) {
                        $q->whereNull('course')->orWhere('course', '')->orWhere('course', $student->course);
                    })
                    ->where(function ($q) use ($student) {
                        $q->whereNull('section')->orWhere('section', '')->orWhere('section', $student->section);
                    })
                    ->get();
        }

        if ($subjects instanceof EloquentCollection && $subjects->isNotEmpty()) {
            $subjects->loadMissing(['schedules', 'academicYear']);
        }

        return $subjects;
    }

    private function resolveSemesterStart(bool $bypassCache): mixed
    {
        return $bypassCache
            ? AcademicYear::where('is_current', true)->value('start_date')
            : Cache::remember('current_academic_year_start', 600, static function () {
                return AcademicYear::where('is_current', true)->value('start_date');
            });
    }

    /**
     * @return array{0: Carbon, 1: Carbon}
     */
    private function resolveStudentStartWindow(User $student, mixed $earliestRecord, mixed $semesterStart, Carbon $now): array
    {
        $studentRegisteredAt = $student->created_at
            ? Carbon::parse($student->created_at)->timezone('Asia/Manila')
            : $now->copy();
        $studentRegDate = $studentRegisteredAt->copy()->startOfDay();

        if ($earliestRecord) {
            $earliest = Carbon::parse($earliestRecord)->timezone('Asia/Manila')->startOfDay();
            if ($earliest->lt($studentRegDate)) {
                $studentRegDate = $earliest;
            }
        }

        if ($semesterStart && Carbon::parse($semesterStart)->lt($now)) {
            $semStart = Carbon::parse($semesterStart)->timezone('Asia/Manila')->startOfDay();
            $startDate = $studentRegDate->gt($semStart) ? $studentRegDate : $semStart;
        } else {
            $startDate = $studentRegDate;
        }

        return [$studentRegisteredAt, $startDate];
    }

    /**
     * @return array<string, int>
     */
    private function loadActiveHolidaySet(string $start, string $today, bool $bypassCache): array
    {
        $resolver = static function () use ($start, $today): array {
            $holidays = Holiday::active()
                ->whereBetween('date', [$start, $today])
                ->pluck('date')
                ->map(fn ($d) => $d instanceof \DateTimeInterface ? $d->format('Y-m-d') : Carbon::parse($d)->format('Y-m-d'))
                ->all();

            $eventHolidays = \App\Models\Event::where('type', 'holiday')
                ->where(fn ($q) => $q->whereNull('status')->orWhere('status', '!=', 'cancelled'))
                ->whereBetween('date', [$start, $today])
                ->pluck('date')
                ->map(fn ($d) => $d instanceof \DateTimeInterface ? $d->format('Y-m-d') : Carbon::parse($d)->format('Y-m-d'))
                ->all();

            return array_values(array_unique(array_merge($holidays, $eventHolidays)));
        };

        $holidays = $bypassCache
            ? $resolver()
            : Cache::remember("active_holidays_v2:{$start}:{$today}", 300, $resolver);

        return array_flip($holidays);
    }

    /**
     * @param array<string, int> $holidaySet
     * @return array<string, int>
     */
    private function computeMissesForStudent(
        User $student,
        Collection $subjects,
        Carbon $startDate,
        Carbon $studentRegisteredAt,
        Collection $pivotEnrollments,
        array $holidaySet,
        Collection $actualCounts,
        Carbon $now,
        string $todayDate,
        string $currentTime
    ): array {
        $missesPerSubject = [];
        $studentRegDateStr = $studentRegisteredAt->toDateString();
        $studentRegTime = $studentRegisteredAt->format('H:i:s');

        foreach ($subjects as $subj) {
            // Pre-group schedules by day name outside the date loop
            $schedulesByDay = [];
            foreach ($subj->schedules as $sched) {
                $day = (string) ($sched->day ?? '');
                if ($day !== '') {
                    $schedulesByDay[$day][] = $sched;
                }
            }

            if ($schedulesByDay === []) {
                $missesPerSubject[$subj->code] = 0;
                continue;
            }

            // Explicit-only subjects begin at enrollment; profile-matched subjects
            // were already available to the student before an optional pivot was added.
            $subjStartDate = $startDate->copy();
            $enrolledDateStr = null;
            $enrolledTime = null;
            if (!$subj->matchesStudentProfile($student) && $pivotEnrollments->get($subj->id)) {
                $enrolledAt = Carbon::parse($pivotEnrollments->get($subj->id))->timezone('Asia/Manila');
                $enrolledDateStr = $enrolledAt->toDateString();
                $enrolledTime = $enrolledAt->format('H:i:s');
                $enrolledDayStart = $enrolledAt->copy()->startOfDay();
                if ($enrolledDayStart->gt($subjStartDate)) {
                    $subjStartDate = $enrolledDayStart;
                }
            }

            // A class cannot have been missed before it was added.
            $classAddedAt = $subj->created_at ? Carbon::parse($subj->created_at)->timezone('Asia/Manila') : null;
            if ($classAddedAt !== null && $classAddedAt->gt($subjStartDate)) {
                $subjStartDate = $classAddedAt->copy()->startOfDay();
            }

            $expectedSessions = 0;
            $cursor = $subjStartDate->copy();

            while ($cursor->lte($now)) {
                $cursorDayName = $cursor->format('l');
                $cursorDateStr = $cursor->toDateString();

                if (!isset($holidaySet[$cursorDateStr]) && isset($schedulesByDay[$cursorDayName]) && $subj->runsOn($cursor)) {
                    foreach ($schedulesByDay[$cursorDayName] as $sched) {
                        if (empty($sched->start_time) || empty($sched->end_time)) {
                            continue;
                        }
                        $slotStart = Carbon::parse($cursorDateStr . ' ' . $sched->start_time, 'Asia/Manila');
                        $slotEnd = Carbon::parse($cursorDateStr . ' ' . $sched->end_time, 'Asia/Manila');
                        if ($slotEnd->lte($slotStart)) {
                            $slotEnd->addDay();
                        }

                        // Only count sessions whose real end timestamp has already concluded
                        if ($slotEnd->gte($now)) {
                            continue;
                        }
                        if ($classAddedAt !== null && $slotStart->lt($classAddedAt)) {
                            continue;
                        }
                        // If the date is the student's registration date, skip sessions that started before registration!
                        if ($cursorDateStr === $studentRegDateStr && $sched->start_time <= $studentRegTime) {
                            continue;
                        }
                        // Joining after a session began cannot create a retroactive absence.
                        if ($enrolledDateStr !== null && $cursorDateStr === $enrolledDateStr && $sched->start_time <= $enrolledTime) {
                            continue;
                        }
                        $expectedSessions++;
                    }
                }
                $cursor->addDay();
            }

            $actualRecords = (int) $actualCounts->get($subj->code, 0);
            $missesPerSubject[$subj->code] = max(0, $expectedSessions - $actualRecords);
        }

        return $missesPerSubject;
    }
}
