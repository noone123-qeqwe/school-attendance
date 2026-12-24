<?php

namespace App\Support;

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
}
