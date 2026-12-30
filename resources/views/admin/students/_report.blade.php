@php
    $absences = fn ($student): int => (int) ($student->absent_count ?? 0);
    $courses = $students->countBy(fn ($student) => $student->course ?: 'no course')->sortDesc()->map(fn (int $count, string $course) => "{$count} {$course}")->implode(', ');
@endphp
@include('partials.list-report', [
    'title' => 'Students Directory Report',
    'totals' => number_format($students->count()) . ' ' . Str::plural('student', $students->count()) . ": {$courses} · " . number_format($students->sum($absences)) . ' ' . Str::plural('absence', $students->sum($absences)),
    'headings' => ['Student', 'Student ID', 'Course', 'Year', 'Semester', 'Absences'],
    'rows' => $students->map(fn ($student) => [
        [$student->name, $student->email],
        $student->student_number,
        $student->course,
        'Year ' . $student->year_level,
        \App\Models\AcademicYear::semesterName($student->semester) ?? 'None yet',
        $absences($student) ?: '—',
    ])->all(),
    'empty' => 'No students match these filters.',
])
