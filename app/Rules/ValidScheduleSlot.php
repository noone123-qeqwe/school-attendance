<?php

namespace App\Rules;

use App\Models\AcademicYear;
use App\Models\ClassSchedule;
use App\Models\Schedule;
use App\Models\Subject;
use Closure;
use DateTimeImmutable;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Facades\Schema;

/**
 * Validate a class slot against class_schedules, and against classes of the same term
 * whose times are stored only in schedules, such as classes from MIS.
 */
class ValidScheduleSlot implements ValidationRule
{
    public function __construct(
        private readonly string $day,
        private readonly string $startTime,
        private readonly string $endTime,
        private readonly ?int $teacherId = null,
        private readonly ?string $room = null,
        private readonly ?int $excludeScheduleId = null,
        private readonly ?int $sectionId = null,
        private readonly ?Subject $subject = null,
    ) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $validDays = ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'];
        $start = self::normalizeTime($this->startTime);
        $end = self::normalizeTime($this->endTime);

        if (!in_array($this->day, $validDays, true) || $start === null || $end === null || $start >= $end) {
            $fail('The schedule day and time range must be valid, with the end time after the start time.');

            return;
        }

        if (!Schema::hasTable('class_schedules')) {
            return;
        }

        $room = trim((string) $this->room);
        $roomLower = mb_strtolower($room);

        if ($this->sectionId === null && $this->teacherId === null && $room === '') {
            return;
        }

        $candidates = ClassSchedule::query()
            ->where('day_of_week', $this->day)
            ->whereHas('subject')
            ->whereHas('section')
            ->when($this->excludeScheduleId !== null, fn ($q) => $q->whereKeyNot($this->excludeScheduleId))
            ->where(function ($q) use ($roomLower, $room) {
                $hasClause = false;
                if ($this->sectionId !== null) {
                    $q->where('section_id', $this->sectionId);
                    $hasClause = true;
                }
                if ($this->teacherId !== null) {
                    $hasClause ? $q->orWhere('teacher_id', $this->teacherId) : $q->where('teacher_id', $this->teacherId);
                    $hasClause = true;
                }
                if ($room !== '') {
                    $hasClause
                        ? $q->orWhereRaw('LOWER(TRIM(room)) = ?', [$roomLower])
                        : $q->whereRaw('LOWER(TRIM(room)) = ?', [$roomLower]);
                }
            })
            ->get(['id', 'section_id', 'teacher_id', 'room', 'start_time', 'end_time']);

        $overlapping = $candidates->filter(function (ClassSchedule $existing) use ($start, $end) {
            $existingStart = self::normalizeTime((string) $existing->start_time);
            $existingEnd = self::normalizeTime((string) $existing->end_time);
            if ($existingStart === null || $existingEnd === null) {
                return false;
            }

            return $existingStart < $end && $existingEnd > $start;
        });

        if ($this->sectionId !== null && $overlapping->contains(fn (ClassSchedule $s) => (int) $s->section_id === $this->sectionId)) {
            $fail('This section already has a class scheduled during this time slot on ' . $this->day . '.');

            return;
        }

        if ($this->teacherId !== null && $overlapping->contains(fn (ClassSchedule $s) => (int) $s->teacher_id === $this->teacherId)) {
            $fail('This teacher already has a class scheduled during this time slot on ' . $this->day . '.');

            return;
        }

        if ($room !== '' && $overlapping->contains(fn (ClassSchedule $s) => mb_strtolower(trim((string) $s->room)) === $roomLower)) {
            $fail('This room is already booked during this time slot on ' . $this->day . '.');

            return;
        }

        $this->checkClassesWithoutBlock($start, $end, $roomLower, $fail);
    }

    private function checkClassesWithoutBlock(string $start, string $end, string $roomLower, Closure $fail): void
    {
        $termId = $this->subject->academic_year_id ?? AcademicYear::currentId();
        if ($termId === null) {
            return;
        }

        $overlapping = Schedule::query()
            ->with('subject:id,instructor_id')
            ->where('day', $this->day)
            ->whereHas('subject', fn ($q) => $q
                ->where('academic_year_id', $termId)
                ->when($this->subject !== null, fn ($own) => $own->whereKeyNot($this->subject->id))
                ->whereNotIn('subjects.id', ClassSchedule::query()->select('subject_id')))
            ->get()
            ->filter(fn (Schedule $slot) => self::normalizeTime((string) $slot->start_time) < $end
                && self::normalizeTime((string) $slot->end_time) > $start);

        if ($this->teacherId !== null && $overlapping->contains(fn (Schedule $s) => (int) $s->subject?->instructor_id === $this->teacherId)) {
            $fail('This teacher already has a class scheduled during this time slot on ' . $this->day . '.');

            return;
        }

        if ($roomLower !== '' && $overlapping->contains(fn (Schedule $s) => mb_strtolower(trim((string) $s->room)) === $roomLower)) {
            $fail('This room is already booked during this time slot on ' . $this->day . '.');
        }
    }

    private static function normalizeTime(string $time): ?string
    {
        foreach (['!H:i', '!H:i:s'] as $format) {
            $parsed = DateTimeImmutable::createFromFormat($format, trim($time));
            $errors = DateTimeImmutable::getLastErrors();
            if ($parsed !== false && ($errors === false || ($errors['warning_count'] === 0 && $errors['error_count'] === 0))) {
                return $parsed->format('H:i:s');
            }
        }

        return null;
    }
}
