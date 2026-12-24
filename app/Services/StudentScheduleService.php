<?php

namespace App\Services;

use App\Models\ClassSchedule;
use App\Models\Subject;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Facades\Cache;

final class StudentScheduleService
{
    /**
     * Return the student's subjects with section-specific schedule slots applied.
     * Legacy subject schedules remain available for subjects that have not been
     * moved to the section-aware class schedule table.
     *
     * @return EloquentCollection<int, Subject>
     */
    public function subjectsFor(User $student): EloquentCollection
    {
        if (!$student->isStudent() || $student->student_registration_pending) {
            /** @var EloquentCollection<int, Subject> $empty */
            $empty = new EloquentCollection();
            return $empty;
        }

        $fingerprint = self::fingerprint($student);
        $req = app()->bound('request') ? request() : null;
        $reqKey = 'student_schedule_subjects_' . $fingerprint;

        if (!app()->runningUnitTests() && $req && $req->attributes->has($reqKey)) {
            /** @var EloquentCollection<int, Subject> $memoized */
            $memoized = $req->attributes->get($reqKey);
            return $memoized;
        }

        $resolver = function () use ($student): EloquentCollection {
            $subjects = $student->getAllSubjects();
            if ($subjects->isEmpty()) {
                /** @var EloquentCollection<int, Subject> $emptySubjects */
                $emptySubjects = new EloquentCollection($subjects->all());
                return $emptySubjects;
            }

            $subjects->load(['schedules', 'instructorUser']);
            $sectionSchedules = ClassSchedule::query()
                ->whereIn('subject_id', $subjects->modelKeys())
                ->with(['section.course'])
                ->orderBy('day_of_week')
                ->orderBy('start_time')
                ->get()
                ->groupBy('subject_id');

            $explicitSubjectIds = \Illuminate\Support\Facades\Schema::hasTable('enrollments')
                ? \Illuminate\Support\Facades\DB::table('enrollments')
                    ->where('user_id', $student->id)
                    ->whereIn('subject_id', $subjects->modelKeys())
                    ->pluck('subject_id')
                    ->map(static fn ($id): int => (int) $id)
                    ->flip()
                : collect();

            $resolved = $subjects->map(function (Subject $subject) use ($student, $sectionSchedules, $explicitSubjectIds) {
                $configuredSlots = $sectionSchedules->get($subject->id, collect());
                $isExplicitlyEnrolled = $explicitSubjectIds->has((int) $subject->id);

                if ($configuredSlots->isNotEmpty()) {
                    // Never expose a section's timetable when the student's section
                    // is missing or does not match the section assigned to the slot,
                    // except for irregular/cross-section students explicitly enrolled in a single-section subject.
                    $matchedSlots = $configuredSlots
                        ->filter(fn (ClassSchedule $slot) => $this->belongsToStudentSection($slot, $student));

                    if ($matchedSlots->isEmpty() && $isExplicitlyEnrolled) {
                        $distinctSectionIds = $configuredSlots->pluck('section_id')->filter()->unique();
                        if ($distinctSectionIds->count() === 1) {
                            $matchedSlots = $configuredSlots;
                        }
                    }

                    $schedules = $matchedSlots
                        ->map(fn (ClassSchedule $slot) => (object) [
                            'id' => $slot->id,
                            'subject_id' => $slot->subject_id,
                            'day' => $slot->day_of_week,
                            'start_time' => $slot->start_time,
                            'end_time' => $slot->end_time,
                            'room' => $slot->room,
                        ])
                        ->values();
                } else {
                    $subjectSection = trim((string) $subject->section);
                    $studentSection = trim((string) $student->section);
                    $matchesSubjectSection = $isExplicitlyEnrolled
                        || $subjectSection === ''
                        || ($studentSection !== '' && strcasecmp($subjectSection, $studentSection) === 0);
                    $schedules = $matchesSubjectSection ? $subject->schedules->values() : collect();
                }

                $studentSubject = clone $subject;
                $studentSubject->setRelation('schedules', $schedules);

                return $studentSubject;
            })->values();

            /** @var EloquentCollection<int, Subject> $result */
            $result = new EloquentCollection($resolved->all());
            return $result;
        };

        if (app()->runningUnitTests()) {
            return $resolver();
        }

        $result = Cache::remember(
            self::cacheKey($fingerprint),
            now()->addSeconds(90),
            $resolver
        );

        if ($req) {
            $req->attributes->set($reqKey, $result);
        }

        return $result;
    }

    /** The next page the student opens shows a class that was just added or taken away. */
    public static function forget(User $student): void
    {
        Cache::forget(self::cacheKey(self::fingerprint($student)));
    }

    private static function cacheKey(string $fingerprint): string
    {
        return 'student_schedule:subjects:' . md5($fingerprint);
    }

    private static function fingerprint(User $student): string
    {
        return sprintf(
            '%d:%s:%s:%s:%s',
            (int) $student->id,
            (string) $student->year_level,
            (string) $student->semester,
            (string) $student->course,
            mb_strtolower(trim((string) $student->section))
        );
    }

    /**
     * Build the per-subject attendance summary map used across student classes/schedule pages.
     *
     * @return array<string, array{count: int, total: int, recent: array<int, array{date: string, time: string, status: string, method: string}>}>
     */
    public function attendanceMapFor(User $student): array
    {
        return \App\Models\Attendance::where('user_id', $student->id)
            ->select(['subject_code', 'date', 'time_in', 'status', 'excused', 'method'])
            ->orderByDesc('date')
            ->orderByDesc('time_in')
            ->get()
            ->groupBy('subject_code')
            ->map(function ($rows) {
                return [
                    'count' => $rows->whereIn('status', ['Present', 'Late'])->count()
                        + $rows->where('excused', true)->whereNotIn('status', ['Present', 'Late'])->count(),
                    'total' => $rows->count(),
                    'recent' => $rows->take(6)->map(fn ($r) => [
                        'date' => \Carbon\Carbon::parse($r->date)->format('D, M j, Y'),
                        'time' => $r->time_in ? \Carbon\Carbon::parse($r->time_in)->format('g:i A') : '—',
                        'status' => ($r->excused || strcasecmp((string) $r->status, 'Excused') === 0) ? 'Excused' : (string) $r->status,
                        'method' => (string) ($r->method ?: 'Verified'),
                    ])->values()->all(),
                ];
            })
            ->all();
    }

    private function belongsToStudentSection(ClassSchedule $slot, User $student): bool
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
}
