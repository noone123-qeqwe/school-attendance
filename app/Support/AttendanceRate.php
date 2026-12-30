<?php

namespace App\Support;

/**
 * One rule for the colour of an attendance rate, so the same number looks the same everywhere.
 * Below 80% is when the system starts asking people to look at a student; 75% is the school limit.
 */
final class AttendanceRate
{
    public const GOOD = 80;
    public const LIMIT = 75;

    /** Present, late and excused all count as attended. No records means no rate, not 0%. */
    public static function of(int $attended, int $total): ?int
    {
        return $total > 0 ? (int) round(($attended / $total) * 100) : null;
    }

    public static function pick(int|float|null $rate, string $good, string $warn, string $bad, string $none = ''): string
    {
        return match (true) {
            $rate === null => $none,
            $rate >= self::GOOD => $good,
            $rate >= self::LIMIT => $warn,
            default => $bad,
        };
    }
}
