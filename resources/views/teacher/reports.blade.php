@extends('layouts.app')
@section('portal-title', 'Attendance Reports')
@section('page-title', 'Attendance Reports')

@push('styles')
<link rel="stylesheet" href="{{ asset('css/attendance-calendar.css') }}?v={{ filemtime(public_path('css/attendance-calendar.css')) }}">
@endpush

@section('content')
<div class="tf-page-head">
    <div>
        <h1 data-same-title>Class Attendance Reports</h1>
        <p>Weekly and daily attendance logs, absence lists, and student attendance rankings.</p>
    </div>
    @if($teacherSubjects->isNotEmpty())
    <div class="d-flex flex-wrap gap-2">
        <x-action-menu label="Export this report" text="Export">
        <a href="{{ route('teacher.reports.xlsx', request()->query()) }}" download>
            <i class="bi bi-file-earmark-excel" aria-hidden="true"></i> Export Excel
        </a>
        <a href="{{ route('teacher.reports.csv', request()->all()) }}" download>
            <i class="bi bi-file-earmark-spreadsheet" aria-hidden="true"></i> Export CSV
        </a>
        <a href="{{ route('teacher.reports.pdf', request()->all()) }}">
            <i class="bi bi-file-earmark-pdf" aria-hidden="true"></i> Export PDF
        </a>
        </x-action-menu>
    </div>
    @endif
</div>

@if($teacherSubjects->isEmpty())
<x-no-classes text="Reports show here after you add a class and take attendance." />
@else
@php
    $teacherReportTabs = [
        'daily' => ['label' => 'Daily', 'icon' => 'calendar-day'],
        'weekly' => ['label' => 'Weekly', 'icon' => 'calendar2-week'],
        'monthly' => ['label' => 'Monthly', 'icon' => 'calendar-month'],
        'range' => ['label' => 'Date Range', 'icon' => 'calendar-range'],
        'late' => ['label' => 'Late Students', 'icon' => 'clock-history'],
        'absent' => ['label' => 'Absent Students', 'icon' => 'person-x'],
        'percentage' => ['label' => 'Student Ranking %', 'icon' => 'pie-chart'],
    ];
@endphp

{{-- The three everyday reports stay in view, with the chosen one. The others wait behind "More reports". --}}
@php
    $moreReports = collect($teacherReportTabs)->slice(3)->except($type);
@endphp
<nav class="teacher-report-navigation" aria-label="Attendance report type">
    @foreach(collect($teacherReportTabs)->except($moreReports->keys()) as $key => $meta)
        <a href="{{ route('teacher.reports', array_merge(request()->except(['page']), ['type' => $key])) }}"
           class="tf-btn {{ $type === $key ? 'tf-btn-maroon' : 'tf-btn-ghost' }} tf-btn-sm"
           @if($type === $key) aria-current="page" @endif>
            <i class="bi bi-{{ $meta['icon'] }}" aria-hidden="true"></i>
            <span>{{ $meta['label'] }}</span>
        </a>
    @endforeach
    <x-action-menu text="More reports">
        @foreach($moreReports as $key => $meta)
            <a href="{{ route('teacher.reports', array_merge(request()->except(['page']), ['type' => $key])) }}"><i class="bi bi-{{ $meta['icon'] }}" aria-hidden="true"></i> {{ $meta['label'] }}</a>
        @endforeach
    </x-action-menu>
</nav>

<div class="tf-card">
    <div class="tf-card-body" style="border-bottom:1px solid var(--tf-border);background:var(--tf-surface-2);">
        <form method="GET" action="{{ route('teacher.reports') }}" data-compact-filters class="ac-report-filter teacher-filter-bar d-flex flex-wrap gap-3 align-items-end">
            <input type="hidden" name="type" value="{{ $type }}">

            @if($type === 'daily' || $type === 'weekly')
                <div style="min-width:165px;">
                    <label class="tf-label" for="teacherReportDate">Select Date</label>
                    <input type="date" id="teacherReportDate" name="date" class="tf-input" value="{{ $date }}">
                </div>
            @elseif($type === 'monthly')
                <div style="min-width:165px;">
                    <label class="tf-label" for="teacherReportMonth">Select Month</label>
                    <input type="month" id="teacherReportMonth" name="month" class="tf-input" value="{{ $month }}">
                </div>
            @else
                <div style="min-width:155px;">
                    <label class="tf-label" for="teacherReportStart">Start Date</label>
                    <input type="date" id="teacherReportStart" name="start_date" class="tf-input" value="{{ $start_date }}">
                </div>
                <div style="min-width:155px;">
                    <label class="tf-label" for="teacherReportEnd">End Date</label>
                    <input type="date" id="teacherReportEnd" name="end_date" class="tf-input" value="{{ $end_date }}">
                </div>
            @endif

            <div style="min-width:210px;flex:1 1 200px;max-width:280px;">
                <label class="tf-label" for="teacherReportSubject">Class</label>
                <select name="subject" id="teacherReportSubject" class="tf-select">
                    <option value="">All My Classes</option>
                    @foreach($teacherSubjects as $ts)
                        <option value="{{ $ts->code }}" {{ request('subject') == $ts->code ? 'selected' : '' }}>{{ $ts->code }} — {{ $ts->name }}</option>
                    @endforeach
                </select>
            </div>

            <div class="d-flex gap-2">
                <button type="submit" class="tf-btn tf-btn-primary">
                    <i class="bi bi-funnel-fill" aria-hidden="true"></i> Filter
                </button>
                @if(request()->hasAny(['subject', 'date', 'month', 'start_date', 'end_date']))
                    <a href="{{ route('teacher.reports', ['type' => $type]) }}" class="tf-btn tf-btn-danger">Reset</a>
                @endif
            </div>
        </form>
    </div>

    @if(in_array($type, ['daily', 'weekly', 'monthly', 'range', 'late', 'absent']))
        <div class="teacher-report-stats" style="display:grid;grid-template-columns:repeat(auto-fit, minmax(125px, 1fr));gap:12px;padding:16px 20px;border-bottom:1px solid var(--tf-border);">
            <div>
                <div class="tf-label" style="margin-bottom:2px;">Total Logs</div>
                <div class="tf-mono" style="font-size:1.25rem;font-weight:700;color:var(--tf-text);">{{ number_format($stats['total'] ?? 0) }}</div>
            </div>
            <div>
                <div class="tf-label" style="margin-bottom:2px;color:var(--tf-emerald);">Present</div>
                <div class="tf-mono" style="font-size:1.25rem;font-weight:700;color:var(--tf-emerald);">{{ number_format($stats['present'] ?? 0) }}</div>
            </div>
            <div>
                <div class="tf-label" style="margin-bottom:2px;color:var(--tf-amber-text);">Late</div>
                <div class="tf-mono" style="font-size:1.25rem;font-weight:700;color:var(--tf-amber-text);">{{ number_format($stats['late'] ?? 0) }}</div>
            </div>
            <div>
                <div class="tf-label" style="margin-bottom:2px;color:var(--tf-danger);">Absent</div>
                <div class="tf-mono" style="font-size:1.25rem;font-weight:700;color:var(--tf-danger);">{{ number_format($stats['absent'] ?? 0) }}</div>
            </div>
            <div>
                <div class="tf-label" style="margin-bottom:2px;color:var(--tf-sky);">Excused</div>
                <div class="tf-mono" style="font-size:1.25rem;font-weight:700;color:var(--tf-sky);">{{ number_format($stats['excused'] ?? 0) }}</div>
            </div>
            <div>
                <div class="tf-label" style="margin-bottom:2px;color:var(--tf-rose);">Attendance Rate</div>
                <div class="tf-mono" style="font-size:1.25rem;font-weight:700;color:var(--tf-rose);">{{ ($stats['total'] ?? 0) > 0 ? ($stats['rate'] ?? 0) . '%' : '—' }}</div>
            </div>
        </div>
    @endif

    <div class="tf-table-wrap">
        @if($type === 'percentage')
            <table class="tf-table ac-log is-ranking">
                <thead>
                    <tr>
                        <th style="width:44px;">#</th>
                        <th>Student</th>
                        <th>Student ID</th>
                        <th>Course &amp; Section</th>
                        <th>Total</th>
                        <th>Present</th>
                        <th>Late</th>
                        <th>Absent</th>
                        <th>Attendance %</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($percentageData as $i => $row)
                        @php
                            $rateColor = \App\Support\AttendanceRate::pick($row['rate'], 'var(--tf-emerald)', 'var(--tf-amber-text)', 'var(--tf-danger)');
                        @endphp
                        <tr>
                            <td data-label="#" class="tf-mono" style="color:var(--tf-text-muted);">{{ $i + 1 }}</td>
                            <td data-label="Student" style="font-weight:650;">{{ $row['student']->name }}</td>
                            <td data-label="Student ID"><span class="tf-pill tf-pill-muted tf-mono">{{ $row['student']->student_number ?? 'N/A' }}</span></td>
                            <td data-label="Course & Section"><span class="tf-code-pill">{{ $row['student']->course ?? 'N/A' }}{{ $row['student']->section ? ' · ' . $row['student']->section : '' }}</span></td>
                            <td data-label="Total" class="tf-mono" style="font-weight:650;">{{ $row['total'] }}</td>
                            <td data-label="Present" class="tf-mono" style="color:var(--tf-emerald);font-weight:650;">{{ $row['present'] }}</td>
                            <td data-label="Late" class="tf-mono" style="color:var(--tf-amber-text);font-weight:650;">{{ $row['late'] }}</td>
                            <td data-label="Absent" class="tf-mono" style="color:var(--tf-danger);font-weight:650;">
                                {{ $row['absent'] }}
                                @if($row['excused'] > 0)<small style="color:var(--tf-sky);">({{ $row['excused'] }} exc)</small>@endif
                            </td>
                            <td data-label="Attendance %">
                                <div class="d-flex align-items-center gap-2">
                                    <div style="width:68px;height:6px;border-radius:999px;background:var(--tf-surface-2);overflow:hidden;">
                                        <div style="height:100%;width:{{ $row['rate'] }}%;background:{{ $rateColor }};border-radius:999px;"></div>
                                    </div>
                                    <span class="tf-mono" style="font-weight:700;color:{{ $rateColor }};">{{ $row['rate'] }}%</span>
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="9" class="empty-state">
                                <i class="bi bi-bar-chart" aria-hidden="true"></i>
                                <div>No student attendance records found for your classes.</div>
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        @else
            <table class="tf-table ac-log is-report">
                <thead>
                    <tr>
                        <th style="width:44px;">#</th>
                        <th>Date</th>
                        <th>Time In</th>
                        <th>Student Name</th>
                        <th>Student ID</th>
                        <th>Class</th>
                        <th>Status</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($records as $i => $att)
                        <tr>
                            <td data-label="#" class="tf-mono" style="color:var(--tf-text-muted);">{{ $i + 1 }}</td>
                            <td data-label="Date" style="font-weight:650;">{{ $att->date ? (is_string($att->date) ? \Carbon\Carbon::parse($att->date)->format('M d, Y') : $att->date->format('M d, Y')) : 'N/A' }}</td>
                            <td data-label="Time In" class="tf-mono" style="color:var(--tf-rose);">{{ $att->time_in ? \Carbon\Carbon::parse($att->time_in)->format('g:i A') : '—' }}</td>
                            <td data-label="Student Name" style="font-weight:650;">{{ $att->user->name ?? 'Unknown' }}</td>
                            <td data-label="Student ID"><span class="tf-pill tf-pill-muted tf-mono">{{ $att->user->student_number ?? 'N/A' }}</span></td>
                            <td data-label="Class"><span class="tf-code-pill">{{ $att->subject_code }}</span></td>
                            <td data-label="Status">
                                @if($att->excused)
                                    <span class="tf-pill tf-pill-sky">Excused</span>
                                @elseif($att->status === 'Present')
                                    <span class="tf-pill tf-pill-live">Present</span>
                                @elseif($att->status === 'Late')
                                    <span class="tf-pill tf-pill-amber">Late</span>
                                @else
                                    <span class="tf-pill tf-pill-danger">Absent</span>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="7" class="empty-state">
                                <i class="bi bi-file-earmark-bar-graph" aria-hidden="true"></i>
                                <div>No attendance records found for this report period.</div>
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        @endif
    </div>
</div>
@endif
@endsection
