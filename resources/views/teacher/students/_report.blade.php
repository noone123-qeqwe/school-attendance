@php
    $rate = fn ($student) => \App\Support\AttendanceRate::of(
        $student->attendances->where('excused', true)->count() + $student->attendances->where('excused', false)->whereIn('status', ['Present', 'Late'])->count(),
        $student->attendances->count()
    );
@endphp
@include('partials.list-report', [
    'title' => 'My Students List Report',
    'about' => 'Teacher: ' . $teacher->name,
    'totals' => number_format($students->count()) . ' ' . Str::plural('student', $students->count()) . ' in ' . $teacherSubjects->count() . ' ' . Str::plural('class', $teacherSubjects->count()),
    'headings' => ['Student', 'Student ID', 'Course', 'Year', 'Attendance Rate'],
    'rows' => $students->map(fn ($student) => [
        $student->name,
        $student->student_number,
        $student->course,
        $student->year_level,
        [($value = $rate($student)) === null ? 'No records yet' : $value . '%', null, \App\Support\AttendanceRate::pick($value, '#16a34a', '#d97706', '#dc2626', '#6b7280')],
    ])->all(),
    'empty' => 'No students match these filters.',
])
