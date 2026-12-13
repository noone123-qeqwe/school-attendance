<?php

namespace App\Services;

use App\Models\Subject;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

final class SubjectRosterService
{
    /**
     * Resolve the same explicit and profile-based roster used by Subject::hasStudent()
     * in at most 2 ID-only queries regardless of how many subjects are passed.
     *
     * @param Collection<int, Subject> $subjects
     * @return array<int, int>
     */
    public static function studentIds(Collection $subjects): array
    {
        if ($subjects->isEmpty()) {
            return [];
        }

        $subjectIds = $subjects->pluck('id')
            ->filter()
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();

        // Query 1: Explicit enrollments (ID-only, active approved students only)
        $explicitIds = $subjectIds !== []
            ? DB::table('enrollments')
                ->join('users', 'users.id', '=', 'enrollments.user_id')
                ->whereIn('enrollments.subject_id', $subjectIds)
                ->where('users.role', 'student')
                ->where('users.student_registration_pending', false)
                ->where(fn ($q) => $q->where('users.is_active', true)->orWhereNull('users.is_active'))
                ->whereNull('users.deleted_at')
                ->distinct()
                ->pluck('users.id')
                ->map(fn ($id) => (int) $id)
                ->all()
            : [];

        // Deduplicate implicit cohort matching criteria across all subjects
        $cohorts = [];
        foreach ($subjects as $subject) {
            $yearLevel = $subject->year_level;
            $semester = $subject->semester;
            $course = !empty($subject->course) ? (string) $subject->course : null;
            $section = !empty($subject->section) ? mb_strtolower(trim((string) $subject->section)) : null;
            $key = json_encode([$yearLevel, $semester, $course, $section]);
            $cohorts[$key] = [
                'year_level' => $yearLevel,
                'semester' => $semester,
                'course' => $course,
                'section' => $section,
            ];
        }

        // Query 2: Implicit cohort matches (ID-only, active approved students only; cast year_level to string for PostgreSQL VARCHAR)
        $implicitIds = $cohorts !== []
            ? User::query()
                ->where('role', 'student')
                ->where('student_registration_pending', false)
                ->where(fn ($q) => $q->where('is_active', true)->orWhereNull('is_active'))
                ->where(function ($outer) use ($cohorts) {
                    foreach ($cohorts as $cohort) {
                        $outer->orWhere(function ($q) use ($cohort) {
                            $q->where('year_level', (string) $cohort['year_level'])
                                ->whereIn('semester', Subject::semesterUserValues($cohort['semester']));

                            if ($cohort['course'] !== null) {
                                $q->where('course', $cohort['course']);
                            }

                            if ($cohort['section'] !== null) {
                                $q->whereRaw('LOWER(TRIM(section)) = ?', [$cohort['section']]);
                            }
                        });
                    }
                })
                ->pluck('id')
                ->map(fn ($id) => (int) $id)
                ->all()
            : [];

        return array_values(array_unique(array_merge($explicitIds, $implicitIds)));
    }

    /**
     * Fast roster count for a single subject (cached 60s outside unit tests).
     */
    public static function countForSubject(Subject $subject): int
    {
        $resolver = static fn (): int => count(self::studentIds(collect([$subject])));

        if (app()->runningUnitTests()) {
            return $resolver();
        }

        return Cache::remember("subject_roster_count:{$subject->id}", 60, $resolver);
    }
}
