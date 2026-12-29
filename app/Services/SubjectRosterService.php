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
            if ($subject->isFromMis()) {
                continue;
            }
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
     * Resolve exact deduplicated roster counts across multiple subjects in at most 2 queries,
     * returning both the unique student total across all subjects and each subject's individual count.
     *
     * @param Collection<int, Subject> $subjects
     * @return array{unique_total: int, by_subject_id: array<int, int>, unique_student_ids: array<int, int>, student_ids_by_subject_id: array<int, list<int>>}
     */
    public static function rosterSummary(Collection $subjects): array
    {
        if ($subjects->isEmpty()) {
            return [
                'unique_total' => 0,
                'by_subject_id' => [],
                'unique_student_ids' => [],
                'student_ids_by_subject_id' => [],
            ];
        }

        $subjectIds = $subjects->pluck('id')
            ->filter()
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();

        $setsBySubject = [];
        foreach ($subjectIds as $sid) {
            $setsBySubject[$sid] = [];
        }
        $allUniqueIds = [];

        // Query 1: Explicit enrollments (active, approved students only)
        if ($subjectIds !== []) {
            $explicitRows = DB::table('enrollments')
                ->join('users', 'users.id', '=', 'enrollments.user_id')
                ->whereIn('enrollments.subject_id', $subjectIds)
                ->where('users.role', 'student')
                ->where('users.student_registration_pending', false)
                ->where(fn ($q) => $q->where('users.is_active', true)->orWhereNull('users.is_active'))
                ->whereNull('users.deleted_at')
                ->select(['enrollments.subject_id', 'users.id as user_id'])
                ->distinct()
                ->get();

            foreach ($explicitRows as $row) {
                $sid = (int) $row->subject_id;
                $uid = (int) $row->user_id;
                $setsBySubject[$sid][$uid] = true;
                $allUniqueIds[$uid] = true;
            }
        }

        // Deduplicate implicit cohort matching criteria across all subjects
        $cohorts = [];
        foreach ($subjects as $subject) {
            if ($subject->isFromMis()) {
                continue;
            }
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

        // Query 2: Implicit cohort matches mapped onto every matching subject
        if ($cohorts !== []) {
            $implicitStudents = User::query()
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
                ->get(['id', 'year_level', 'semester', 'course', 'section', 'student_registration_pending']);

            foreach ($implicitStudents as $student) {
                $uid = (int) $student->id;
                foreach ($subjects as $subject) {
                    if ($subject->matchesStudentProfile($student)) {
                        $setsBySubject[(int) $subject->id][$uid] = true;
                        $allUniqueIds[$uid] = true;
                    }
                }
            }
        }

        $bySubjectId = [];
        foreach ($setsBySubject as $sid => $idSet) {
            $bySubjectId[$sid] = count($idSet);
        }

        $uniqueStudentIds = array_map('intval', array_keys($allUniqueIds));

        return [
            'unique_total' => count($uniqueStudentIds),
            'by_subject_id' => $bySubjectId,
            'unique_student_ids' => $uniqueStudentIds,
            'student_ids_by_subject_id' => array_map(static fn (array $idSet): array => array_keys($idSet), $setsBySubject),
        ];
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
