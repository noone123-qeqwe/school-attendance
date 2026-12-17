<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Announcement extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'title',
        'content',
        'target_audience',
        'target_id',
        'author_id',
        'scheduled_for',
        'notification_sent_at',
    ];

    protected $casts = [
        'scheduled_for' => 'datetime',
        'notification_sent_at' => 'datetime',
    ];

    /** @return BelongsTo<User, $this> */
    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'author_id');
    }

    /** @return HasMany<Notification, $this> */
    public function notifications(): HasMany
    {
        return $this->hasMany(Notification::class);
    }

    /**
     * Scope: only announcements that are published (scheduled_for is null or in the past).
     */
    public function scopePublished($query)
    {
        return $query->where(function ($q) {
            $q->whereNull('scheduled_for')
              ->orWhere('scheduled_for', '<=', now());
        });
    }

    /**
     * Scope: announcements visible to a given user across roles and enrollments.
     */
    public function scopeVisibleTo($query, $user)
    {
        if (!$user instanceof User) {
            return $query->where('target_audience', 'All');
        }

        if ($user->isAdmin()) {
            return $query;
        }

        $courseNames = [];
        $sectionContexts = [];
        $departmentNames = [];
        $subjectIds = [];
        $roleAudiences = ['All'];

        if ($user->isStudent()) {
            $roleAudiences[] = 'Student';
            if (!empty($user->course)) $courseNames[] = (string) $user->course;
            if (!empty($user->section)) {
                $sectionContexts[] = [
                    'section' => (string) $user->section,
                    'course' => (string) ($user->course ?? ''),
                    'year_level' => (string) ($user->year_level ?? ''),
                ];
            }
            if (!empty($user->department)) $departmentNames[] = (string) $user->department;
            $subjectIds = $user->getAllSubjects()->pluck('id')->map(fn ($id) => (int) $id)->all();
        } elseif ($user->isParent()) {
            $roleAudiences[] = 'Parent';
            $children = $user->relationLoaded('children') ? $user->children : $user->children()->get();
            $scheduleService = app(\App\Services\StudentScheduleService::class);
            foreach ($children as $child) {
                if (!empty($child->course)) $courseNames[] = (string) $child->course;
                if (!empty($child->section)) {
                    $sectionContexts[] = [
                        'section' => (string) $child->section,
                        'course' => (string) ($child->course ?? ''),
                        'year_level' => (string) ($child->year_level ?? ''),
                    ];
                }
                if (!empty($child->department)) $departmentNames[] = (string) $child->department;
                foreach ($scheduleService->subjectsFor($child) as $subj) {
                    $subjectIds[] = (int) $subj->id;
                }
            }
        } elseif ($user->isTeacher()) {
            $roleAudiences[] = 'Teacher';
            if (!empty($user->department)) $departmentNames[] = (string) $user->department;
            $subjectIds = $user->teachingSubjects()->pluck('id')->map(fn ($id) => (int) $id)->all();
        }

        $courseIds = $this->resolveCourseTargetIds($courseNames);
        $sectionIds = $this->resolveSectionTargetIds($sectionContexts);
        $departmentIds = $this->resolveDepartmentTargetIds($departmentNames);
        $subjectIds = array_values(array_unique(array_filter($subjectIds)));

        return $query->where(function ($q) use ($roleAudiences, $courseIds, $sectionIds, $departmentIds, $subjectIds) {
            $q->whereIn('target_audience', $roleAudiences);

            if ($courseIds !== []) {
                $q->orWhere(function ($q2) use ($courseIds) {
                    $q2->where('target_audience', 'Course')->whereIn('target_id', $courseIds);
                });
            }
            if ($sectionIds !== []) {
                $q->orWhere(function ($q2) use ($sectionIds) {
                    $q2->where('target_audience', 'Section')->whereIn('target_id', $sectionIds);
                });
            }
            if ($departmentIds !== []) {
                $q->orWhere(function ($q2) use ($departmentIds) {
                    $q2->where('target_audience', 'Department')->whereIn('target_id', $departmentIds);
                });
            }
            if ($subjectIds !== []) {
                $q->orWhere(function ($q2) use ($subjectIds) {
                    $q2->where('target_audience', 'Subject')->whereIn('target_id', $subjectIds);
                });
            }
        });
    }

    /** @param string[] $names @return int[] */
    private function resolveCourseTargetIds(array $names): array
    {
        $clean = array_values(array_unique(array_filter(array_map('trim', $names))));
        if ($clean === []) {
            return [];
        }

        $resolver = static fn (): array => Course::whereIn('code', $clean)
            ->orWhereIn('name', $clean)
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();

        return app()->runningUnitTests()
            ? $resolver()
            : \Illuminate\Support\Facades\Cache::remember('announce_course_ids:' . md5(implode('|', $clean)), now()->addMinutes(5), $resolver);
    }

    /**
     * Resolve Section IDs scoped to each student/child's (course, year_level, section) cohort
     * so identically named sections across different courses/years never cross-leak announcements.
     *
     * @param array<int, array{section: string, course: string, year_level: string}> $contexts
     * @return int[]
     */
    private function resolveSectionTargetIds(array $contexts): array
    {
        $normalized = [];
        foreach ($contexts as $ctx) {
            $section = mb_strtolower(trim((string) ($ctx['section'] ?? '')));
            if ($section === '') {
                continue;
            }
            $course = mb_strtolower(trim((string) ($ctx['course'] ?? '')));
            $year = trim((string) ($ctx['year_level'] ?? ''));
            $normalized["{$course}|{$year}|{$section}"] = [
                'section' => $section,
                'course' => $course,
                'year_level' => $year,
            ];
        }

        if ($normalized === []) {
            return [];
        }

        $resolver = static function () use ($normalized): array {
            $ids = [];
            foreach ($normalized as $ctx) {
                $query = Section::query()
                    ->whereRaw('LOWER(TRIM(name)) = ?', [$ctx['section']]);

                if ($ctx['year_level'] !== '') {
                    if (!ctype_digit($ctx['year_level'])) {
                        continue;
                    }
                    $query->where('year_level', (int) $ctx['year_level']);
                }
                if ($ctx['course'] !== '') {
                    $query->whereHas('course', function ($q) use ($ctx) {
                        $q->whereRaw('LOWER(TRIM(code)) = ?', [$ctx['course']])
                          ->orWhereRaw('LOWER(TRIM(name)) = ?', [$ctx['course']]);
                    });
                }

                foreach ($query->pluck('id') as $id) {
                    $ids[] = (int) $id;
                }
            }

            return array_values(array_unique($ids));
        };

        return app()->runningUnitTests()
            ? $resolver()
            : \Illuminate\Support\Facades\Cache::remember('announce_section_ids_v2:' . md5(implode(';', array_keys($normalized))), now()->addMinutes(5), $resolver);
    }

    /** @param string[] $names @return int[] */
    private function resolveDepartmentTargetIds(array $names): array
    {
        $clean = array_values(array_unique(array_filter(array_map('trim', $names))));
        if ($clean === []) {
            return [];
        }

        $resolver = static fn (): array => Department::whereIn('code', $clean)
            ->orWhereIn('name', $clean)
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();

        return app()->runningUnitTests()
            ? $resolver()
            : \Illuminate\Support\Facades\Cache::remember('announce_dept_ids:' . md5(implode('|', $clean)), now()->addMinutes(5), $resolver);
    }
}
