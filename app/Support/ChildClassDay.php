<?php

namespace App\Support;

use App\Models\Attendance;
use App\Models\Holiday;
use App\Models\Subject;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * A child's classes today and on the next class days, in words a parent understands.
 *
 * Holidays, breaks and days outside the school term have no classes. A class that ended without
 * a record is never called an absence: only the school's own records say that.
 */
final readonly class ChildClassDay
{
    /** Far enough to look past a long break for the next class. */
    public const LOOK_AHEAD_DAYS = 45;

    /**
     * @param Collection<int, object> $today    classes and check-ins of today
     * @param Collection<int, object> $upcoming the next class days, each with its classes
     */
    private function __construct(
        public CarbonImmutable $date,
        public ?string $closedFor,
        public Collection $today,
        public Collection $upcoming,
        public string $summary,
    ) {}

    /**
     * @param Collection<int, Subject> $subjects the child's subjects with only the child's own time slots
     * @param Collection<int, Attendance> $records the child's attendance records of today
     * @param array<string, Holiday> $closedDays days without classes, by date
     */
    public static function build(Collection $subjects, Collection $records, CarbonImmutable $now, array $closedDays): self
    {
        $date = $now->startOfDay();
        $closedFor = ($closedDays[$date->toDateString()] ?? null)?->name;
        $recordsByCode = $records->groupBy(fn (Attendance $record): string => (string) $record->subject_code);

        $today = self::classesOn($subjects, $date, $closedDays)
            ->map(fn (object $class): object => self::withState($class, $recordsByCode->get($class->code), $now));

        // A check-in for a class that is not on today's timetable still belongs to today.
        $names = $subjects->pluck('name', 'code');
        $records->reject(fn (Attendance $record): bool => $today->contains('code', (string) $record->subject_code))
            ->each(fn (Attendance $record) => $today->push(self::withState((object) [
                'code' => (string) $record->subject_code,
                'name' => (string) ($names->get($record->subject_code) ?? $record->subject_code),
                'start' => null, 'end' => null, 'room' => null, 'instructor' => null,
            ], collect([$record]), $now)));

        $upcoming = collect();
        for ($ahead = 1; $ahead <= self::LOOK_AHEAD_DAYS && $upcoming->sum(fn (object $day): int => $day->classes->count()) < 4 && $upcoming->count() < 3; $ahead++) {
            $day = $date->addDays($ahead);
            $classes = self::classesOn($subjects, $day, $closedDays);
            if ($classes->isNotEmpty()) {
                $upcoming->push((object) [
                    'label' => ($ahead === 1 ? 'Tomorrow, ' : $day->format('l, ')) . $day->format('M j'),
                    'classes' => $classes,
                ]);
            }
        }

        return new self($date, $closedFor, $today, $upcoming, self::summarize($today, $closedFor));
    }

    /**
     * @param Collection<int, Subject> $subjects
     * @param array<string, Holiday> $closedDays
     * @return Collection<int, object>
     */
    private static function classesOn(Collection $subjects, CarbonImmutable $date, array $closedDays): Collection
    {
        if (isset($closedDays[$date->toDateString()])) {
            return collect();
        }

        return collect($subjects->all())
            ->flatMap(fn (Subject $subject) => collect($subject->schedules ?? [])
                ->filter(fn ($slot): bool => strcasecmp(trim((string) $slot->day), $date->format('l')) === 0)
                ->map(function ($slot) use ($subject, $date): object {
                    $start = filled($slot->start_time) ? $date->setTimeFromTimeString((string) $slot->start_time) : null;
                    $end = $start && filled($slot->end_time) ? $date->setTimeFromTimeString((string) $slot->end_time) : null;

                    return (object) [
                        'code' => (string) $subject->code,
                        'name' => (string) $subject->name,
                        'start' => $start,
                        'end' => $end && $end->lt($start) ? $end->addDay() : $end,
                        'room' => trim((string) ($slot->room ?? $subject->room ?? '')) ?: 'Room TBA',
                        'instructor' => (string) ($subject->instructorUser?->name ?? $subject->instructor ?? 'Teacher TBA'),
                        'in_term' => $subject->runsOn($date),
                    ];
                }))
            ->filter(fn (object $class): bool => $class->in_term)
            ->sortBy(fn (object $class): int => $class->start?->getTimestamp() ?? PHP_INT_MAX)
            ->values();
    }

    /** @param Collection<int, Attendance>|null $records */
    private static function withState(object $class, ?Collection $records, CarbonImmutable $now): object
    {
        $started = $class->start === null || $now->gte($class->start);
        $record = $started ? $records?->first() : null;
        $time = $record?->time_in ? CarbonImmutable::parse($record->time_in)->format('g:i A') : null;
        $status = $record ? strtolower((string) $record->status) : null;

        [$state, $label] = match (true) {
            $record !== null && ($record->excused || $status === 'excused') => ['excused', 'Excused'],
            $status === 'present' => ['present', $time ? "Checked in {$time}" : 'Present'],
            $status === 'late' => ['late', $time ? "Late, {$time}" : 'Late'],
            $record !== null => ['absent', Str::ucfirst($status)],
            $class->start === null => ['none', 'Time not set'],
            !$started => ['later', 'Starts ' . $class->start->format('g:i A')],
            $class->end !== null && $now->lt($class->end) => ['now', 'Not checked in yet'],
            default => ['none', 'No record'],
        };
        $class->state = $state;
        $class->label = $label;

        return $class;
    }

    /** @param Collection<int, object> $today */
    private static function summarize(Collection $today, ?string $closedFor): string
    {
        $total = $today->count();
        $absent = $today->where('state', 'absent')->count();
        $attended = $today->whereIn('state', ['present', 'late'])->count();
        $next = $today->firstWhere('state', 'later');

        return match (true) {
            $total === 0 => $closedFor ? "No classes today: {$closedFor}" : 'No classes today',
            $absent > 0 => "Absent from {$absent} of {$total} " . Str::plural('class', $total) . ' today',
            $today->contains('state', 'now') => 'In class now, not checked in yet',
            $attended > 0 => "Attended {$attended} of {$total} " . Str::plural('class', $total) . ' today',
            $today->contains('state', 'excused') => 'Excused today',
            $next !== null => 'Next class at ' . $next->start->format('g:i A'),
            default => 'No attendance recorded today',
        };
    }
}
