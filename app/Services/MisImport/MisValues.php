<?php

namespace App\Services\MisImport;

use App\Support\ScheduleDays;
use Illuminate\Support\Str;

/** Turns MIS text into values. Returns null when the text does not clearly say what is meant. */
final class MisValues
{
    /** Longer than this is more likely a misprint than a class. */
    private const LONGEST_CLASS_MINUTES = 600;

    /** A label without case, accents, spaces or punctuation: "Year \nLevel" becomes "yearlevel". */
    public static function key(string $text): string
    {
        return (string) preg_replace('/[^a-z0-9]/', '', strtolower(Str::ascii($text)));
    }

    /** @return array{semester: int, school_year: string}|null */
    public static function term(string $text): ?array
    {
        // "First Semester 2026 - 2027", "1st Sem 2026-27", "Midyear 2026-2027" and "S.Y. 2026-2027, First Semester".
        $name = '\b(?<name>first|1st|second|2nd|summer|mid-?year)\b';
        $years = '\b(?<from>\d{4})\s*[-–]\s*(?<to>\d{4}|\d{2})\b';
        if (!preg_match("/{$name}[^\d]*?{$years}/iu", $text, $m) && !preg_match("/{$years}[^\d]*?{$name}/iu", $text, $m)) {
            return null;
        }
        $next = (string) ((int) $m['from'] + 1);
        if ($m['to'] !== $next && $m['to'] !== substr($next, -2)) {
            return null;
        }

        $semester = match (strtolower($m['name'])) {
            'first', '1st' => 1,
            'second', '2nd' => 2,
            default => 3,
        };

        return ['semester' => $semester, 'school_year' => "{$m['from']}-{$next}"];
    }

    /**
     * MIS prints AM or PM once, after the end time. The start is then the closest time before the end,
     * so "10:00 - 01:00 pm" starts at 10:00 in the morning. Without AM or PM only a 24-hour time is clear.
     *
     * @return array{string, string}|null 24-hour start and end
     */
    public static function time(string $text): ?array
    {
        // "12:00 nn" and "12:00 noon" mean 12:00 PM.
        $text = (string) preg_replace('/\b(12(?::00)?)\s*(?:nn|noon)\b\.?/iu', '$1 pm', $text);
        $clock = '(\d{1,2})(?::(\d{2}))?';
        if (preg_match('/^\s*(\d{1,2}):(\d{2})\s*(?:-|–|to)\s*(\d{1,2}):(\d{2})\s*$/iu', $text, $m)) {
            return self::fullDayTime((int) $m[1], (int) $m[2], (int) $m[3], (int) $m[4]);
        }
        if (!preg_match("/^\s*{$clock}\s*([ap]\.?m\.?)?\s*(?:-|–|to)\s*{$clock}\s*([ap]\.?m\.?)\s*\$/iu", $text, $m)) {
            return null;
        }

        $end = self::minutes((int) $m[4], (int) $m[5], $m[6]);
        if ($end === null) {
            return null;
        }

        $lengths = [];
        foreach ($m[3] !== '' ? [$m[3]] : ['am', 'pm'] as $suffix) {
            $start = self::minutes((int) $m[1], (int) $m[2], $suffix);
            if ($start !== null && $start < $end) {
                $lengths[$start] = $end - $start;
            }
        }
        if ($lengths === [] || min($lengths) > self::LONGEST_CLASS_MINUTES) {
            return null;
        }

        return [self::clock((int) array_search(min($lengths), $lengths, true)), self::clock($end)];
    }

    /** @return array{string, string}|null */
    private static function fullDayTime(int $hour, int $minute, int $endHour, int $endMinute): ?array
    {
        $start = $hour * 60 + $minute;
        $end = $endHour * 60 + $endMinute;
        // "10:00 - 11:00" can be morning or evening, so one part must be 13:00 or later.
        $isClear = $endHour >= 13 && $endHour <= 23 && $minute <= 59 && $endMinute <= 59;

        return $isClear && $start < $end && $end - $start <= self::LONGEST_CLASS_MINUTES ? [self::clock($start), self::clock($end)] : null;
    }

    /** @return list<string>|null */
    public static function days(string $text): ?array
    {
        return ScheduleDays::parseExact($text);
    }

    public static function yearLevel(string $text): ?int
    {
        $key = preg_replace('/(year|yr)$/', '', self::key($text));

        return match ($key) {
            '1', '1st', 'first' => 1,
            '2', '2nd', 'second' => 2,
            '3', '3rd', 'third' => 3,
            '4', '4th', 'fourth' => 4,
            '5', '5th', 'fifth' => 5,
            default => null,
        };
    }

    private static function minutes(int $hour, int $minute, string $suffix): ?int
    {
        if ($hour < 1 || $hour > 12 || $minute > 59) {
            return null;
        }

        return ($hour % 12 + (strtolower($suffix[0]) === 'p' ? 12 : 0)) * 60 + $minute;
    }

    private static function clock(int $minutes): string
    {
        return sprintf('%02d:%02d', intdiv($minutes, 60), $minutes % 60);
    }
}
