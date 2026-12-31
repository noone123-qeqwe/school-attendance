@php
    $courses = $subjects->countBy(fn ($subject) => $subject->course ?: 'no course')->sortDesc()->map(fn (int $count, string $course) => "{$count} {$course}")->implode(', ');
@endphp
@include('partials.list-report', [
    'title' => 'Classes Directory Report',
    'totals' => number_format($subjects->count()) . ' ' . Str::plural('class', $subjects->count()) . ": {$courses} · " . number_format($subjects->sum('units')) . ' units',
    'headings' => ['Class', 'Code', 'Course', 'Year', 'Semester', 'Units', 'Teacher'],
    'rows' => $subjects->map(fn ($subject) => [
        $subject->name,
        $subject->code,
        $subject->course ?? '—',
        'Year ' . $subject->year_level,
        \App\Models\AcademicYear::semesterName($subject->semester) ?? 'None yet',
        $subject->units ?? '—',
        $subject->instructorUser->name ?? 'No teacher yet',
    ])->all(),
    'empty' => 'No classes match these filters.',
])
