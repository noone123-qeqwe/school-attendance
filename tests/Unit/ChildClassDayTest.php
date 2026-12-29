<?php

namespace Tests\Unit;

use App\Models\Attendance;
use App\Models\Holiday;
use App\Models\Subject;
use App\Support\ChildClassDay;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ChildClassDayTest extends TestCase
{
    /** Tuesday; the class runs 7:30 to 9:00 on Tuesday and Thursday. */
    private const DAY = '2026-12-01';

    /** @return array<string, array{string, ?array<string, mixed>, string, string, string}> */
    public static function moments(): array
    {
        return [
            'before class' => ['07:00', null, 'later', 'Starts 7:30 AM', 'Next class at 7:30 AM'],
            'in class, no check-in' => ['08:00', null, 'now', 'Not checked in yet', 'In class now, not checked in yet'],
            'ended without a record is not an absence' => ['10:00', null, 'none', 'No record', 'No attendance recorded today'],
            'present' => ['08:00', ['status' => 'Present', 'time_in' => '07:34:00'], 'present', 'Checked in 7:34 AM', 'Attended 1 of 1 class today'],
            'late' => ['10:00', ['status' => 'Late', 'time_in' => '07:55:00'], 'late', 'Late, 7:55 AM', 'Attended 1 of 1 class today'],
            'absent' => ['10:00', ['status' => 'Absent'], 'absent', 'Absent', 'Absent from 1 of 1 class today'],
            'excused absence' => ['10:00', ['status' => 'Absent', 'excused' => true], 'excused', 'Excused', 'Excused today'],
        ];
    }

    /** @param array<string, mixed>|null $record */
    #[DataProvider('moments')]
    public function test_it_says_where_the_child_stands_today(string $time, ?array $record, string $state, string $label, string $summary): void
    {
        $day = $this->build($time, $record);

        $this->assertSame([$state, $label], [$day->today->first()->state, $day->today->first()->label]);
        $this->assertSame($summary, $day->summary);
    }

    public function test_a_holiday_has_no_classes_and_the_next_class_day_skips_it(): void
    {
        $closed = [
            self::DAY => new Holiday(['name' => 'Foundation Day']),
            '2026-12-03' => new Holiday(['name' => 'Second Holiday']),
        ];
        $day = $this->build('08:00', null, $closed);

        $this->assertCount(0, $day->today);
        $this->assertSame('No classes today: Foundation Day', $day->summary);
        $this->assertSame('Tuesday, Dec 8', $day->upcoming->first()->label);
    }

    public function test_a_check_in_outside_the_timetable_is_still_shown(): void
    {
        $record = (new Attendance)->forceFill(['subject_code' => 'MOVED', 'status' => 'Present', 'time_in' => '13:05:00']);
        $day = ChildClassDay::build(collect(), collect([$record]), CarbonImmutable::parse(self::DAY . ' 14:00', 'Asia/Manila'), []);

        $this->assertSame(['MOVED', 'Checked in 1:05 PM'], [$day->today->first()->code, $day->today->first()->label]);
    }

    /**
     * @param array<string, mixed>|null $record
     * @param array<string, Holiday> $closed
     */
    private function build(string $time, ?array $record, array $closed = []): ChildClassDay
    {
        $slot = fn (string $day): object => (object) ['day' => $day, 'start_time' => '07:30:00', 'end_time' => '09:00:00', 'room' => 'Room 1'];
        $subject = (new Subject)->forceFill(['code' => 'IT111', 'name' => 'Introduction to Computing']);
        $subject->setRelation('schedules', collect([$slot('Tuesday'), $slot('Thursday')]))->setRelation('instructorUser', null);
        $records = $record === null ? collect() : collect([(new Attendance)->forceFill(['subject_code' => 'IT111', 'excused' => false, ...$record])]);

        return ChildClassDay::build(collect([$subject]), $records, CarbonImmutable::parse(self::DAY . " {$time}", 'Asia/Manila'), $closed);
    }
}
