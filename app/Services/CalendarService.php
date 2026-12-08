<?php

namespace App\Services;

use App\Models\Event;
use App\Models\Holiday;
use App\Models\Attendance;
use App\Models\Subject;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

class CalendarService
{
    /**
     * Get formatted calendar events for a specific user and date range.
     */
    public function getEventsForUser(User $user, ?string $start = null, ?string $end = null, ?int $childId = null): Collection
    {
        $events = collect();
        $startDate = $this->safeDateString($start);
        $endDate = $this->safeDateString($end);

        // Authorize parent child selection early before querying events/holidays
        $selectedChildren = collect();
        $subjectsByChildAndCode = [];
        $selectedChildSubjectIds = null;
        if ($user->isParent()) {
            $childrenCollection = $user->relationLoaded('children')
                ? $user->children
                : $user->children()->get();
            $allChildIds = $childrenCollection->pluck('id');
            abort_if($childId !== null && !$allChildIds->contains($childId), 403);
            $selectedChildren = $childId === null
                ? $childrenCollection
                : $childrenCollection->where('id', $childId)->values();

            if ($selectedChildren->isNotEmpty()) {
                $scheduleService = app(StudentScheduleService::class);
                $subjectIds = [];
                foreach ($selectedChildren as $child) {
                    $childSubjects = $scheduleService->subjectsFor($child);
                    $subjectsByChildAndCode[(int) $child->id] = $childSubjects->keyBy('code');
                    foreach ($childSubjects as $subj) {
                        $subjectIds[] = (int) $subj->id;
                    }
                }
                if ($childId !== null) {
                    $selectedChildSubjectIds = array_flip(array_values(array_unique(array_filter($subjectIds))));
                }
            } elseif ($childId !== null) {
                $selectedChildSubjectIds = [];
            }
        }

        $eventQuery = Event::visibleTo($user)->where('status', '!=', 'cancelled');

        if ($startDate !== null) {
            $eventQuery->where('date', '>=', $startDate);
        }
        if ($endDate !== null) {
            $eventQuery->where('date', '<=', $endDate);
        }

        $fetchedEvents = $eventQuery->get();

        // When a parent filters by a specific child, restrict class/exam events to that child's subjects
        if ($user->isParent() && $selectedChildSubjectIds !== null) {
            $fetchedEvents = $fetchedEvents->filter(function (Event $event) use ($selectedChildSubjectIds): bool {
                if (!in_array($event->type, ['class', 'exam'], true)) {
                    return true;
                }
                return $event->class_id !== null && isset($selectedChildSubjectIds[(int) $event->class_id]);
            })->values();
        }

        $ownedSubjectIds = null;
        if ($user->isTeacher() && $fetchedEvents->isNotEmpty()) {
            $ownedSubjectIds = ($user->relationLoaded('subjects')
                ? $user->subjects->pluck('id')
                : $user->subjects()->pluck('id'))->flip();
        }

        $events = $fetchedEvents->map(function ($event) use ($user, $ownedSubjectIds) {
            return $this->formatEvent($event, $user, $ownedSubjectIds);
        });

        // Merge auto-populated holidays from the dedicated holidays table
        $startKey = $startDate ?? 'all';
        $endKey = $endDate ?? 'all';
        $holidayResolver = static function () use ($startDate, $endDate) {
            $holidayQuery = Holiday::active();
            if ($startDate !== null) {
                $holidayQuery->where('date', '>=', $startDate);
            }
            if ($endDate !== null) {
                $holidayQuery->where('date', '<=', $endDate);
            }
            return $holidayQuery->get();
        };
        $calVer = (int) Cache::get('cache_ver:calendar', 1);
        $fetchedHolidays = app()->runningUnitTests()
            ? $holidayResolver()
            : Cache::remember("calendar:holidays:v{$calVer}:{$startKey}:{$endKey}", now()->addSeconds(60), $holidayResolver);

        $holidayEvents = $fetchedHolidays->map(function ($holiday) {
            return $this->formatHoliday($holiday);
        });

        $events = $events->concat($holidayEvents);

        // If the user is a parent, also fetch and format attendance records for their children
        if ($user->isParent()) {
            $childIds = $selectedChildren->pluck('id');

            if ($childIds->isNotEmpty()) {
                $childrenById = $selectedChildren->keyBy('id');

                $attendanceQuery = Attendance::whereIn('user_id', $childIds);

                if ($startDate !== null) {
                    $attendanceQuery->where('date', '>=', $startDate);
                }
                if ($endDate !== null) {
                    $attendanceQuery->where('date', '<=', $endDate);
                }

                $attendanceRows = $attendanceQuery->get();

                $missingCodes = $attendanceRows
                    ->filter(function (Attendance $att) use ($subjectsByChildAndCode): bool {
                        $code = $att->subject_code;
                        return filled($code) && !($subjectsByChildAndCode[(int) $att->user_id]?->has($code) ?? false);
                    })
                    ->pluck('subject_code')
                    ->unique()
                    ->values();

                $fallbackSubjectsByCode = $missingCodes->isNotEmpty()
                    ? Subject::with(['schedules', 'instructorUser'])
                        ->whereIn('code', $missingCodes->all())
                        ->get()
                        ->keyBy('code')
                    : collect();

                $attendances = $attendanceRows->map(function (Attendance $attendance) use ($user, $subjectsByChildAndCode, $fallbackSubjectsByCode, $childrenById) {
                    $childSubjects = $subjectsByChildAndCode[(int) $attendance->user_id] ?? null;
                    $subject = $childSubjects?->get($attendance->subject_code)
                        ?? $fallbackSubjectsByCode->get($attendance->subject_code);
                    $attendance->setRelation('subject', $subject);
                    if ($childrenById->has($attendance->user_id)) {
                        $attendance->setRelation('user', $childrenById->get($attendance->user_id));
                    }
                    return $this->formatAttendanceAsEvent($attendance, $user);
                });

                $events = $events->concat($attendances);
            }
        }

        // If the user is a student, reuse cached/memoized StudentScheduleService subjects
        // instead of re-querying subjects, schedules, and instructors on every calendar load.
        if ($user->isStudent()) {
            $subjectsByCode = app(StudentScheduleService::class)->subjectsFor($user)->keyBy('code');

            $attendanceQuery = Attendance::where('user_id', $user->id);

            if ($startDate !== null) {
                $attendanceQuery->where('date', '>=', $startDate);
            }
            if ($endDate !== null) {
                $attendanceQuery->where('date', '<=', $endDate);
            }

            $attendanceRows = $attendanceQuery->get();
            $missingCodes = $attendanceRows
                ->pluck('subject_code')
                ->filter(fn ($code) => filled($code) && !$subjectsByCode->has($code))
                ->unique()
                ->values();

            if ($missingCodes->isNotEmpty()) {
                $subjectsByCode = $subjectsByCode->merge(
                    Subject::with(['schedules', 'instructorUser'])
                        ->whereIn('code', $missingCodes->all())
                        ->get()
                        ->keyBy('code')
                );
            }

            $attendances = $attendanceRows->map(function ($attendance) use ($user, $subjectsByCode) {
                $attendance->setRelation('subject', $subjectsByCode->get($attendance->subject_code));
                return $this->formatAttendanceAsEvent($attendance, $user);
            });

            $events = $events->concat($attendances);
        }

        return $events->unique(function ($item) {
            if (($item['type'] ?? '') === 'attendance') {
                return $item['id'];
            }
            $datePart = isset($item['start']) ? substr((string)$item['start'], 0, 10) : '';
            $titlePart = strtolower(trim($item['title'] ?? ''));
            $typePart = $item['type'] ?? '';
            return "{$datePart}_{$titlePart}_{$typePart}";
        })->values();
    }

    private function safeDateString(?string $value): ?string
    {
        if ($value === null || trim($value) === '') {
            return null;
        }

        try {
            return Carbon::parse($value)->toDateString();
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Map an Event to the FullCalendar format
     */
    private function formatEvent(Event $event, User $user, ?Collection $ownedSubjectIds = null): array
    {
        $color = match($event->type) {
            'class' => '#3b82f6', // blue
            'exam' => '#ec4899', // pink
            'meeting' => '#f59e0b', // amber
            'school_event' => '#8b5cf6', // purple
            default => '#10b981', // green (holiday and others)
        };

        $editable = false;
        if ($user->canMutateAsAdmin()) {
            $editable = true;
        } elseif ($user->isTeacher()) {
            $editable = ($event->type === 'meeting' && (int) $event->organizer_id === (int) $user->id)
                || (in_array($event->type, ['class', 'exam'], true) && $event->class_id && ($ownedSubjectIds?->has($event->class_id) ?? false));
        } elseif ($user->isStudent()) {
            $editable = $event->type === 'meeting' && (int) $event->organizer_id === (int) $user->id;
        }

        return [
            'id' => 'event_' . $event->id,
            'title' => $event->name,
            'start' => $event->date->format('Y-m-d') . 'T' . ($event->start_time?->format('H:i:s') ?? '00:00:00'),
            'end' => $event->date->format('Y-m-d') . 'T' . ($event->end_time?->format('H:i:s') ?? '23:59:59'),
            'type' => $event->type,
            'location' => $event->location,
            'description' => $event->description,
            'status' => $event->status,
            'reschedule_reason' => $event->reschedule_reason,
            'editable' => $editable,
            'color' => $color,
        ];
    }

    /**
     * Map a Holiday record to the FullCalendar format
     */
    private function formatHoliday(Holiday $holiday): array
    {
        // Use type-specific colors; default to green for all holiday types
        $color = match($holiday->type) {
            'national' => '#10b981', // emerald green
            'local'    => '#34d399', // lighter green
            'school'   => '#6ee7b7', // very light green
            default    => '#a7f3d0', // mint green (no_class and others)
        };

        return [
            'id'          => 'hol_' . $holiday->id,
            'title'       => $holiday->name,
            'start'       => $holiday->date->format('Y-m-d'),
            'end'         => $holiday->date->format('Y-m-d'),
            'allDay'      => true,
            'type'        => 'holiday',
            'location'    => null,
            'description' => $holiday->description,
            'status'      => 'scheduled',
            'editable'    => false,
            'color'       => $color,
        ];
    }
    
    /**
     * Map an Attendance record to the FullCalendar format
     */
    private function formatAttendanceAsEvent(Attendance $attendance, User $currentUser): array
    {
        $isExcused = (bool) $attendance->excused || strcasecmp((string) $attendance->status, 'Excused') === 0;
        $color = $isExcused
            ? '#64748b'
            : match ($attendance->status) {
                'Present' => '#3b82f6', // blue
                'Late' => '#f97316',    // orange
                'Absent', 'Escaped' => '#ef4444', // red
                default => '#6b7280',
            };
        
        $subjectCode = $attendance->subject_code;
        $subject = $attendance->subject;
        $subjectName = $subject ? ($subject->name ?? $subjectCode) : $subjectCode;
        $instructorName = $subject && $subject->instructorUser ? $subject->instructorUser->name : ($subject->instructor ?? 'Unknown Instructor');
        
        $dayName = $attendance->date->format('l'); // e.g., 'Monday'
        $schedule = $subject ? $subject->schedules->where('day', $dayName)->first() : null;
        
        $timeString = '';
        if ($schedule) {
            $start = \Carbon\Carbon::parse($schedule->start_time)->format('g:i A');
            $end = \Carbon\Carbon::parse($schedule->end_time)->format('g:i A');
            $timeString = "{$start} - {$end}";
        }
        
        $studentName = $currentUser->isStudent() ? $currentUser->name : $attendance->user?->name;

        if ($currentUser->isParent()) {
            $childName = $studentName ?? 'Child';
            $title = "{$childName} - {$subjectCode}";
        } else {
            $title = "{$subjectCode}";
        }

        return [
            'id' => 'att_' . $attendance->id,
            'title' => $title,
            'start' => $attendance->date->format('Y-m-d') . 'T00:00:00',
            'end' => $attendance->date->format('Y-m-d') . 'T23:59:59',
            'type' => 'attendance',
            'status' => $attendance->status,
            'editable' => false,
            'color' => $color,
            'allDay' => true,
            'subject_name' => $subjectName,
            'instructor_name' => $instructorName,
            'time_string' => $timeString,
            'student_name' => $studentName,
            'excused' => (bool) $attendance->excused,
        ];
    }
}
