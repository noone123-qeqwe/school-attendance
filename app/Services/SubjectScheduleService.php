<?php

namespace App\Services;

use App\Models\Subject;
use App\Support\ScheduleDays;

final class SubjectScheduleService
{
    /**
     * Replace a class's weekly meeting times with one time range on each day.
     * The class is left without meeting times when the days or times are blank.
     */
    public static function replace(Subject $subject, ?string $days, ?string $startTime, ?string $endTime): void
    {
        $subject->schedules()->delete();

        if (blank($days) || blank($startTime) || blank($endTime)) {
            return;
        }

        foreach (ScheduleDays::parse($days) as $day) {
            $subject->schedules()->create([
                'day' => $day,
                'start_time' => $startTime,
                'end_time' => $endTime,
            ]);
        }
    }
}
