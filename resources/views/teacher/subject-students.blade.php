@extends('layouts.app')
@section('page-title', $subject->name . ' students')

@section('content')
<x-back-link :href="route('teacher.subjects')" label="Back to Classes" variant="teacher-ghost" class="mb-3" />
<div class="tf-page-head">
    <div>
        <div class="d-flex align-items-center gap-2 mb-1">
            <span class="tf-code-pill">{{ $subject->code }}</span>
            <span class="tf-pill tf-pill-muted tf-mono">Year {{ $subject->year_level }} &middot; Sem {{ $subject->semester }}</span>
            @if($subject->room)<span class="tf-pill tf-pill-muted">{{ $subject->room }}</span>@endif
        </div>
        <h1 data-same-title>{{ $subject->name }}</h1>
        {{ app(\App\Services\AttendanceWindow::class)->reason($subject->code) }}
    </div>
    <div class="d-flex flex-wrap gap-2">
        <a {{ app(\App\Services\AttendanceWindow::class)->link($subject->code, route('teacher.qr', $subject->code)) }} class="tf-btn tf-btn-primary">
            <i class="bi bi-qr-code" aria-hidden="true"></i> Take Attendance
        </a>
    </div>
</div>

@if($students->count() > 0)
    @php
        $totalStudents = $students->count();
        // Students with no records yet have no rate, so they are left out of the average and both counts.
        $rates = $students->map(function ($student) use ($subject) {
            $records = $student->attendances->where('subject_code', $subject->code);
            return \App\Support\AttendanceRate::of(
                $records->where('excused', true)->count()
                    + $records->where('excused', false)->whereIn('status', ['Present', 'Late'])->count(),
                $records->count()
            );
        })->filter(fn ($rate) => $rate !== null);
        $studentsWithGoodAttendance = $rates->filter(fn ($rate) => $rate >= \App\Support\AttendanceRate::LIMIT)->count();
        $studentsWithoutRecords = $totalStudents - $rates->count();
    @endphp
    <div class="tc-stats-strip">
        <div class="tc-stat-chip">
            <span class="tc-stat-label">Total Students</span>
            <span class="tc-stat-value tf-mono">{{ $totalStudents }}</span>
        </div>
        <div class="tc-stat-chip is-present">
            <span class="tc-stat-label">75% and up</span>
            <span class="tc-stat-value tf-mono">{{ $studentsWithGoodAttendance }}</span>
        </div>
        <div class="tc-stat-chip is-absent">
            <span class="tc-stat-label">Below 75%</span>
            <span class="tc-stat-value tf-mono">{{ $rates->count() - $studentsWithGoodAttendance }}</span>
        </div>
        <div class="tc-stat-chip">
            <span class="tc-stat-label">Average rate</span>
            <span class="tc-stat-value tf-mono" style="color:var(--tf-rose);">{{ $rates->isEmpty() ? '—' : round($rates->avg()) . '%' }}</span>
        </div>
    </div>
    @if($studentsWithoutRecords > 0)
        <p class="tf-rate-note">{{ $studentsWithoutRecords }} {{ \Illuminate\Support\Str::plural('student', $studentsWithoutRecords) }} {{ $studentsWithoutRecords === 1 ? 'has' : 'have' }} no records yet, so they are not counted in the rate.</p>
    @endif
@endif

<div class="tf-card">
    <div class="tf-card-head">
        <div class="tf-card-title">
            <i class="bi bi-people-fill" style="color:var(--tf-rose);" aria-hidden="true"></i>
            <span>Enrolled Students</span>
        </div>
        <span class="tf-pill tf-pill-muted tf-mono">{{ $students->count() }} {{ \Illuminate\Support\Str::plural('student', $students->count()) }}</span>
    </div>

    <div class="tf-table-wrap">
        <table class="tf-table">
            <thead>
                <tr>
                    <th style="width:44px;">#</th>
                    <th>Student</th>
                    <th>Course</th>
                    <th>Year</th>
                    <th>Total</th>
                    <th>Present</th>
                    <th>Absent</th>
                    <th>Attendance Rate</th>
                </tr>
            </thead>
            <tbody>
                @forelse($students as $i => $student)
                    @php
                        $totalRecords = $student->attendances->where('subject_code', $subject->code)->count();
                        $presentRecords = $student->attendances->where('subject_code', $subject->code)->where('excused', false)->whereIn('status', ['Present', 'Late'])->count();
                        $creditable = $student->attendances->where('subject_code', $subject->code)->where('excused', true)->count()
                            + $student->attendances->where('subject_code', $subject->code)->where('excused', false)->whereIn('status', ['Present', 'Late'])->count();
                        $absentRecords = $student->attendances->where('subject_code', $subject->code)->where('excused', false)->where('status', 'Absent')->count();
                        $attendanceRate = \App\Support\AttendanceRate::of($creditable, $totalRecords);
                        $rateColor = \App\Support\AttendanceRate::pick($attendanceRate, 'var(--tf-emerald)', 'var(--tf-amber-text)', 'var(--tf-danger)', 'var(--tf-text-muted)');
                    @endphp
                    <tr class="row-compact">
                        <td data-label="No." class="tf-mono row-skip" style="color:var(--tf-text-muted);">{{ $i + 1 }}</td>
                        <td data-label="Student">
                            <div class="d-flex align-items-center gap-2 w-100">
                                <span class="tf-avatar">{{ mb_strtoupper(mb_substr($student->name, 0, 2)) }}</span>
                                <div>
                                    <div style="font-weight:650;">{{ $student->name }}</div>
                                    <div class="tf-mono" style="font-size:0.75rem;color:var(--tf-text-muted);">{{ $student->student_number }}</div>
                                </div>
                                <span class="row-brief tf-mono" style="font-size:0.8125rem;font-weight:700;color:{{ $rateColor }};">@if($attendanceRate === null)No records yet@else<span class="visually-hidden">Attendance rate </span>{{ $attendanceRate }}%@endif</span>
                                <button type="button" class="row-toggle" data-row-toggle aria-expanded="false" aria-label="Details for {{ $student->name }}"><i class="bi bi-chevron-down" aria-hidden="true"></i></button>
                            </div>
                        </td>
                        <td data-label="Course"><span class="tf-code-pill">{{ $student->course }}</span></td>
                        <td data-label="Year"><span class="tf-pill tf-pill-muted">Year {{ $student->year_level }}</span></td>
                        <td data-label="Total" class="tf-mono" style="font-weight:650;">{{ $totalRecords }}</td>
                        <td data-label="Present" class="tf-mono" style="color:var(--tf-emerald);font-weight:650;">{{ $presentRecords }}</td>
                        <td data-label="Absent" class="tf-mono" style="color:var(--tf-danger);font-weight:650;">{{ $absentRecords }}</td>
                        <td data-label="Attendance Rate" style="min-width:130px;">
                            @if($attendanceRate === null)
                            <span style="font-size:0.75rem;color:var(--tf-text-muted);">No records yet</span>
                            @else
                            <div class="d-flex align-items-center gap-2">
                                <div style="flex:1;height:6px;background:var(--tf-surface-2);border-radius:999px;overflow:hidden;max-width:78px;">
                                    <div style="height:100%;width:{{ $attendanceRate }}%;background:{{ $rateColor }};border-radius:999px;"></div>
                                </div>
                                <span class="tf-mono" style="font-size:0.75rem;font-weight:700;color:{{ $rateColor }};">{{ $attendanceRate }}%</span>
                            </div>
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="8" class="empty-state">
                            <i class="bi bi-people" aria-hidden="true"></i>
                            <h3>No Students Found</h3>
                            <p style="font-size:0.78125rem;margin:0;">No students are currently enrolled in this class.</p>
                        </td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>
@endsection
