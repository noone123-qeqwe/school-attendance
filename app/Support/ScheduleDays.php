<?php

namespace App\Support;

use Illuminate\Support\Carbon;

/** Reads the day text used in schedule forms and MIS documents, such as "MWF" or "Tue/Thu". */
final class ScheduleDays
{
    /** Longer names come first so that "TH" is not read as "T". */
    private const TOKENS = [
        'WEDNESDAY' => 'Wednesday',
        'THURSDAY' => 'Thursday',
        'SATURDAY' => 'Saturday',
        'TUESDAY' => 'Tuesday',
        'MONDAY' => 'Monday',
        'FRIDAY' => 'Friday',
        'SUNDAY' => 'Sunday',
        'THURS' => 'Thursday',
        'THUR' => 'Thursday',
        'TUES' => 'Tuesday',
        'MON' => 'Monday',
        'TUE' => 'Tuesday',
        'WED' => 'Wednesday',
        'THU' => 'Thursday',
        'FRI' => 'Friday',
        'SAT' => 'Saturday',
        'SUN' => 'Sunday',
        'TH' => 'Thursday',
        'TU' => 'Tuesday',
        'M' => 'Monday',
        'T' => 'Tuesday',
        'W' => 'Wednesday',
        'F' => 'Friday',
        'S' => 'Saturday',
        'U' => 'Sunday',
    ];

    /** @return list<string> Full day names in the order written, without repeats. */
    public static function parse(string $text): array
    {
        preg_match_all('/' . implode('|', array_keys(self::TOKENS)) . '/', strtoupper($text), $matches);

        return array_values(array_unique(array_map(
            static fn (string $token): string => self::TOKENS[$token],
            $matches[0],
        )));
    }

    /**
     * A class schedule in words, such as "Tue, Thu 1:00–2:00 PM". Days with other hours follow after a semicolon.
     *
     * @param iterable<object{day: ?string, start_time: ?string, end_time: ?string}> $slots
     */
    public static function label(iterable $slots): string
    {
        $order = array_flip(['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday']);

        return collect($slots)
            ->filter(fn (object $slot): bool => isset($order[$slot->day]))
            ->sortBy(fn (object $slot): int => $order[$slot->day])
            ->groupBy(fn (object $slot): string => self::hours($slot->start_time, $slot->end_time))
            ->map(fn ($group, string $hours): string => trim(
                $group->pluck('day')->unique()->map(fn (string $day): string => substr($day, 0, 3))->implode(', ') . ' ' . $hours
            ))
            ->implode('; ');
    }

    private static function hours(?string $start, ?string $end): string
    {
        if (blank($start) || blank($end)) {
            return '';
        }
        $from = Carbon::parse($start);
        $to = Carbon::parse($end);

        return $from->format($from->format('A') === $to->format('A') ? 'g:i' : 'g:i A') . '–' . $to->format('g:i A');
    }

    /** @return list<string>|null The days, or null when any part of the text is not a day. */
    public static function parseExact(string $text): ?array
    {
        $rest = preg_replace('/' . implode('|', array_keys(self::TOKENS)) . '/', '', strtoupper($text));
        $rest = preg_replace('/AND|[^A-Z0-9]/', '', (string) $rest);
        $days = self::parse($text);

        return $rest === '' && $days !== [] ? $days : null;
    }
}
