<?php

namespace App\Services;

use App\Models\Attendance;
use App\Models\Holiday;
use App\Models\Schedule;
use App\Models\Subject;
use App\Models\User;
use App\Support\AttendancePeriod;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\HtmlString;

/**
 * The one place that decides whether attendance is open for a class.
 *
 * It reads the class schedule, the school term and the school calendar, always by the server's
 * clock in the school's timezone. A class is open from its start time up to, but not including,
 * its end time.
 */
final class AttendanceWindow
{
    /** Far enough to look past a long break for the next class. */
    private const LOOK_AHEAD_DAYS = 45;

    /** @var array<string, Holiday>|null Days without classes, read once for each answer. */
    private ?array $closedDays = null;

    public function __construct(private readonly StudentScheduleService $studentSchedules) {}

    /** For the teacher: any time slot of the class counts. */
    public function forSubject(Subject $subject, ?CarbonInterface $at = null): AttendancePeriod
    {
        $this->closedDays = null;
        $schedules = ($subject->relationLoaded('schedules') && !app()->runningUnitTests())
            ? $subject->schedules
            : $subject->schedules()->get();

        return $this->resolve($subject, $schedules, $this->moment($at));
    }

    /** For a student: only the time slots of the student's own section count. */
    public function forStudent(Subject $subject, User $student, ?CarbonInterface $at = null): AttendancePeriod
    {
        $this->closedDays = null;

        return $this->resolve($subject, $this->studentSchedules->attendanceSlots($subject, $student), $this->moment($at));
    }

    /**
     * Every class of a teacher or student, by class code.
     *
     * @return Collection<string, AttendancePeriod>
     */
    public function forUser(User $user): Collection
    {
        $request = app()->bound('request') ? request() : null;
        $key = 'attendance_window_' . $user->id;
        if ($request?->attributes->has($key) && !app()->runningUnitTests()) {
            return $request->attributes->get($key);
        }

        $this->closedDays = null;
        $now = $this->moment(null);

        if ($user->isStudent()) {
            $periods = $this->studentSchedules->attendanceSlotsForAll($user)
                ->mapWithKeys(fn (array $row): array => [
                    $row['subject']->code => $this->resolve($row['subject'], $row['slots'], $now),
                ]);
        } elseif ($user->isTeacher()) {
            $periods = Subject::with(['schedules', 'academicYear'])
                ->where('instructor_id', $user->id)->get()
                ->mapWithKeys(fn (Subject $subject): array => [
                    $subject->code => $this->resolve($subject, $subject->schedules, $now),
                ]);
        } else {
            $periods = collect();
        }

        $request?->attributes->set($key, $periods);

        return $periods;
    }

    /**
     * What the pages need to switch their buttons on and off.
     *
     * @return array{open: bool, message: string, changes_in: int|null, subjects: array<string, array<string, mixed>>}
     */
    public function payload(User $user): array
    {
        // Classes of another term cannot open, so their buttons never need an update.
        $periods = $this->forUser($user)
            ->reject(fn (AttendancePeriod $period) => $period->status === AttendancePeriod::NOT_IN_TERM && $period->nextStart === null);
        $open = $periods->filter(fn (AttendancePeriod $period) => $period->isOpen())->sortBy('end');
        $next = $periods->filter(fn (AttendancePeriod $period) => $period->nextStart !== null)->sortBy('nextStart')->first();

        $message = match (true) {
            $open->count() > 1 => $open->keys()->join(', ', ' and ') . ' are open for attendance.',
            $open->count() === 1 => $open->keys()->first() . ' is open until ' . $open->first()->end->format('g:i A') . '.',
            $next !== null => 'No class is open for attendance right now. Next: ' . $next->code . ', ' . str_replace(['Today', 'Tomorrow'], ['today', 'tomorrow'], $next->nextLabel()) . '.',
            default => 'No class is open for attendance right now.',
        };

        return [
            'open' => $open->isNotEmpty(),
            'message' => $message,
            'changes_in' => $periods->map(fn (AttendancePeriod $period) => $period->changesIn())->filter()->min(),
            'subjects' => $periods->map(fn (AttendancePeriod $period) => $period->toArray())->all(),
        ];
    }

    /** Attributes for a button that takes attendance: no address while the class is closed. "*" is any class. */
    public function link(string $code, string $href): HtmlString
    {
        $answer = $this->answer($code);

        return $answer ? AttendancePeriod::gate($code, $href, $answer['open'], $answer['message']) : new HtmlString('href="' . e($href) . '"');
    }

    /** The line that says until when attendance is open, or why it is closed. */
    public function reason(string $code): HtmlString
    {
        $answer = $this->answer($code);

        return new HtmlString($answer
            ? '<p class="aw-reason' . ($answer['open'] ? ' is-open' : '') . '" data-aw-reason="' . e($code) . '">' . e($answer['message']) . '</p>'
            : '');
    }

    /** @return array{open: bool, message: string}|null null for people without classes of their own */
    private function answer(string $code): ?array
    {
        $user = Auth::user();
        if (!$user instanceof User) {
            return null;
        }
        if ($code === '*') {
            return $this->payload($user);
        }
        $period = $this->forUser($user)->get($code);

        return $period ? ['open' => $period->isOpen(), 'message' => $period->fullMessage()] : null;
    }

    /**
     * Roll call for today can be written once a class of today has begun, and still afterwards.
     * Earlier dates are corrections. So is a day that already has records.
     */
    public function canRecordFor(Subject $subject, string $date): bool
    {
        $this->closedDays = null;
        $now = $this->moment(null);
        if ($date !== $now->toDateString()) {
            return $date < $now->toDateString();
        }

        return $this->slotsOn($subject, $subject->schedules()->get(), $now->startOfDay())
                ->contains(fn (array $slot) => $slot[0]->lte($now))
            || Attendance::where('subject_id', $subject->id)->where('date', $date)->exists();
    }

    private function moment(?CarbonInterface $at): CarbonImmutable
    {
        return CarbonImmutable::instance($at ?? now())->setTimezone(config('app.timezone'));
    }

    /** @param Collection<int, covariant Schedule|object> $schedules */
    private function resolve(Subject $subject, Collection $schedules, CarbonImmutable $now): AttendancePeriod
    {
        $today = $now->startOfDay();
        $todaySlots = $this->slotsOn($subject, $schedules, $today);

        // A class that began last night may still be running.
        $current = $this->slotsOn($subject, $schedules, $today->subDay())->concat($todaySlots)
            ->filter(fn (array $slot) => $now->gte($slot[0]) && $now->lt($slot[1]))
            ->sortByDesc(fn (array $slot) => $slot[1]->getTimestamp())
            ->first();
        $next = $this->nextSlot($subject, $schedules, $now);
        $make = fn (string $status, string $message): AttendancePeriod => new AttendancePeriod(
            $subject->code, $status, $message, $now, $current[0] ?? null, $current[1] ?? null, $next[0] ?? null, $next[1] ?? null,
        );

        if ($current) {
            return $make(AttendancePeriod::OPEN, 'Attendance is open until ' . $current[1]->format('g:i A') . '.');
        }
        if (!$subject->isInCurrentTerm()) {
            return $make(AttendancePeriod::NOT_IN_TERM, 'This class belongs to a term that is not current.');
        }
        if ($closed = $this->closedOn($today)) {
            return $make(AttendancePeriod::NO_CLASSES, "No classes today: {$closed->name}.");
        }
        if (!$subject->runsOn($today)) {
            return $make(AttendancePeriod::NOT_IN_TERM, 'Today is outside the dates of this class\'s term.');
        }
        if (!$schedules->contains(fn ($schedule) => $this->times($schedule, $today) !== null)) {
            return $make(AttendancePeriod::NO_SCHEDULE, 'This class has no schedule yet.');
        }
        if ($todaySlots->isEmpty()) {
            return $make(AttendancePeriod::NOT_TODAY, 'This class is not scheduled today.');
        }
        if ($todaySlots->contains(fn (array $slot) => $slot[0]->gt($now))) {
            return $make(AttendancePeriod::NOT_YET,
                'This class is not scheduled right now. Attendance opens at ' . $next[0]->format('g:i A') . '.');
        }

        return $make(AttendancePeriod::ENDED, 'The attendance period has ended.');
    }

    /** @return array{CarbonImmutable, CarbonImmutable}|null */
    private function nextSlot(Subject $subject, Collection $schedules, CarbonImmutable $now): ?array
    {
        if (!$subject->isInCurrentTerm() || ($schedules->isEmpty() && !TestDataService::openingOn($subject, $now->startOfDay()))) {
            return null;
        }

        for ($ahead = 0; $ahead <= self::LOOK_AHEAD_DAYS; $ahead++) {
            $slot = $this->slotsOn($subject, $schedules, $now->startOfDay()->addDays($ahead))
                ->first(fn (array $slot) => $slot[0]->gt($now));
            if ($slot) {
                return $slot;
            }
        }

        return null;
    }

    /**
     * The start and end of each class on one date. Empty on holidays and outside the term.
     *
     * @return Collection<int, array{CarbonImmutable, CarbonImmutable}>
     */
    private function slotsOn(Subject $subject, Collection $schedules, CarbonImmutable $date): Collection
    {
        // A test class that was opened by hand is open all day until its last date, also on holidays.
        if ($opening = TestDataService::openingOn($subject, $date)) {
            return collect([$opening]);
        }

        $slots = $schedules
            ->filter(fn ($schedule) => strcasecmp(trim((string) $schedule->day), $date->format('l')) === 0)
            ->map(fn ($schedule) => $this->times($schedule, $date))
            ->filter()
            ->sortBy(fn (array $slot) => $slot[0]->getTimestamp())
            ->values();

        return $slots->isEmpty() || !$subject->runsOn($date) || $this->closedOn($date) ? collect() : $slots;
    }

    /** @return array{CarbonImmutable, CarbonImmutable}|null */
    private function times(object $schedule, CarbonImmutable $date): ?array
    {
        if (blank($schedule->start_time) || blank($schedule->end_time)) {
            return null;
        }

        $start = $date->setTimeFromTimeString((string) $schedule->start_time);
        $end = $date->setTimeFromTimeString((string) $schedule->end_time);
        if ($end->eq($start)) {
            return null;
        }

        return [$start, $end->lt($start) ? $end->addDay() : $end];
    }

    private function closedOn(CarbonImmutable $date): ?Holiday
    {
        $this->closedDays ??= Holiday::closedBetween($date->subDays(2), $date->addDays(self::LOOK_AHEAD_DAYS + 2));

        return $this->closedDays[$date->toDateString()] ?? null;
    }
}
