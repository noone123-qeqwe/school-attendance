@php
    // The chosen filters as one line, for the PDF and its preview.
    $day = fn (?string $date): ?string => $date ? \Carbon\Carbon::parse($date)->format('M j, Y') : null;
    $chosen = array_filter([
        'Date' => $day($filters['date'] ?? null),
        'From' => $day($filters['date_from'] ?? null),
        'To' => $day($filters['date_to'] ?? null),
        'Status' => $filters['status'] ?? null,
        'Course' => $filters['course'] ?? null,
        'Year' => $filters['year_level'] ?? null,
        'Semester' => filled($filters['semester'] ?? null) ? match (strtolower(trim((string) $filters['semester']))) {
            '1', '1st', '1st semester' => '1st', '2', '2nd', '2nd semester' => '2nd', '3', 'summer', 'midyear', 'summer term' => 'Summer', default => (string) $filters['semester'],
        } : null,
        'Class' => $filters['subject'] ?? null,
        'Student' => $filters['student_name'] ?? null,
    ], 'filled');
@endphp
{{ collect($chosen)->map(fn ($value, $name) => $name . ': ' . $value)->implode(' · ') }}