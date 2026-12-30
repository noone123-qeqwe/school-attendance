<?php

namespace App\Support;

use Illuminate\Support\Carbon;

/** The filters of a report as one line, such as "Date: Dec 30, 2026 · Status: Absent". */
final class ReportFilterText
{
    /** @param array<string, string|null> $filters */
    public static function line(array $filters): string
    {
        $day = static fn (?string $date): ?string => $date ? rescue(fn () => Carbon::parse($date)->format('M j, Y'), $date, false) : null;
        $semester = trim((string) ($filters['semester'] ?? ''));
        $session = $filters['session_id'] ?? null;

        return collect([
            'Search' => $filters['search'] ?? null,
            'Date' => $day($filters['date'] ?? null),
            'From' => $day($filters['date_from'] ?? null),
            'To' => $day($filters['date_to'] ?? null),
            'Status' => $filters['status'] ?? null,
            'Course' => $filters['course'] ?? null,
            'Year' => $filters['year_level'] ?? null,
            'Semester' => match (strtolower($semester)) {
                '1', '1st', '1st semester' => '1st',
                '2', '2nd', '2nd semester' => '2nd',
                '3', 'summer', 'midyear', 'summer term' => 'Summer',
                default => $semester,
            },
            'Class' => $filters['subject'] ?? $filters['subject_code'] ?? null,
            'Student' => $filters['student_name'] ?? null,
            'Session' => $session === 'manual' ? 'Added by hand' : ($session ? "#{$session}" : null),
        ])->filter(static fn (?string $value): bool => filled($value))
            ->map(static fn (string $value, string $name): string => "{$name}: {$value}")
            ->implode(' · ');
    }
}
