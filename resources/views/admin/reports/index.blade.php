@extends('layouts.app')

@section('portal-title', 'Attendance Reports')
@section('page-title', 'Reports')
@section('page-sub', 'Attendance summaries and downloads')

@section('content')
@php
    $reportTypes = [
        'daily' => 'Daily', 'weekly' => 'Weekly', 'monthly' => 'Monthly', 'range' => 'Date range',
        'late' => 'Late', 'absent' => 'Absent',
        'class_summary' => 'By section', 'subject_summary' => 'By subject', 'percentage' => 'By student',
    ];
    $text = fn (string $key) => is_string(request($key)) ? trim(request($key)) : '';
    $datesFor = fn (string $for) => match ($for) { 'daily', 'weekly' => ['date'], 'monthly' => ['month'], default => ['start_date', 'end_date'] };
    $course = $text('course');
    $subject = $text('subject');
    // Changing the report type keeps the course, the subject and the dates that still apply.
    $urlFor = fn (string $for, array $dates = []) => route('admin.reports', array_filter(
        ['type' => $for, 'course' => $course, 'subject' => $subject] + $dates + collect($datesFor($for))->mapWithKeys(fn ($key) => [$key => $text($key)])->all(),
        fn ($value) => $value !== ''
    ));
    $step = match ($type) {
        'daily' => ['date', \Carbon\Carbon::parse($date), 'Day', 'Y-m-d'],
        'weekly' => ['date', \Carbon\Carbon::parse($date), 'Week', 'Y-m-d'],
        'monthly' => ['month', \Carbon\Carbon::parse($month . '-01'), 'Month', 'Y-m'],
        default => null,
    };
    // Without dates the report by student counts every record, so no dates are shown either.
    $allTime = $type === 'percentage' && !($text('start_date') !== '' && $text('end_date') !== '');
    $isRecords = in_array($type, ['daily', 'weekly', 'monthly', 'range', 'late', 'absent'], true);
    $rateTone = fn ($rate) => \App\Support\AttendanceRate::pick($rate, 'is-good', 'is-warn', 'is-bad');
@endphp
<div class="d-flex justify-content-between align-items-center mb-4 flex-wrap gap-3 directory-page-header">
    <div>
        <h1 data-same-title class="saas-heading saas-heading-lg mb-1">Reports &amp; analytics</h1>
        <p class="saas-text-muted m-0">Pick a report, then narrow it down. Downloads contain what you see here.</p>
    </div>
    <div class="d-flex gap-2 flex-wrap directory-page-actions">
        <details class="admin-action-menu">
            <summary><i class="bi bi-download" aria-hidden="true"></i> Download <i class="bi bi-chevron-down" aria-hidden="true"></i></summary>
            <div class="admin-action-menu-items">
                <a href="{{ route('admin.reports.xlsx', request()->query()) }}" download class="btn"><i class="bi bi-file-earmark-excel" aria-hidden="true"></i> Excel</a>
                <a href="{{ route('admin.reports.csv', request()->query()) }}" download class="btn"><i class="bi bi-file-earmark-spreadsheet" aria-hidden="true"></i> CSV</a>
                <a href="{{ route('admin.reports.pdf', request()->query()) }}" class="btn"><i class="bi bi-file-earmark-pdf" aria-hidden="true"></i> PDF</a>
            </div>
        </details>
    </div>
</div>

{{-- The three everyday reports stay in view, with the chosen one. The others wait behind "More reports". --}}
@php
    $moreReports = collect($reportTypes)->slice(3)->except($type);
@endphp
<div class="report-types">
    <nav class="admin-view-tabs directory-status-tabs" aria-label="Report type">
        @foreach(collect($reportTypes)->except($moreReports->keys()) as $key => $label)
            <a href="{{ $urlFor($key) }}" @if($type === $key) aria-current="page" @endif>{{ $label }}</a>
        @endforeach
    </nav>
    <x-action-menu text="More reports">
        @foreach($moreReports as $key => $label)
            <a href="{{ $urlFor($key) }}">{{ $label }}</a>
        @endforeach
    </x-action-menu>
</div>

<div class="saas-card">
    <div class="saas-card-header">
        <form class="ac-filters" data-compact-filters method="GET" action="{{ route('admin.reports') }}">
            <input type="hidden" name="type" value="{{ $type }}">
            @if($type === 'daily' || $type === 'weekly')
            <div class="is-pick"><label class="saas-label" for="reportDate">{{ $type === 'daily' ? 'Date' : 'Any day of the week' }}</label><input type="date" id="reportDate" name="date" class="saas-input" value="{{ $date }}"></div>
            @elseif($type === 'monthly')
            <div class="is-pick"><label class="saas-label" for="reportMonth">Month</label><input type="month" id="reportMonth" name="month" class="saas-input" value="{{ $month }}"></div>
            @else
            <div class="is-pick"><label class="saas-label" for="reportStart">From</label><input type="date" id="reportStart" name="start_date" class="saas-input" value="{{ $allTime ? '' : $start_date }}"></div>
            <div class="is-pick"><label class="saas-label" for="reportEnd">To</label><input type="date" id="reportEnd" name="end_date" class="saas-input" value="{{ $allTime ? '' : $end_date }}"></div>
            @endif
            <div class="is-pick">
                <label class="saas-label" for="reportCourse">Course</label>
                <select id="reportCourse" name="course" class="saas-input saas-select">
                    <option value="">All courses</option>
                    @foreach($courses as $c)<option value="{{ $c->code }}" @selected($course === $c->code)>{{ $c->code }}</option>@endforeach
                </select>
            </div>
            <div class="is-pick">
                <label class="saas-label" for="reportSubject">Subject</label>
                <select id="reportSubject" name="subject" class="saas-input saas-select">
                    <option value="">All subjects</option>
                    @foreach($subjects as $sub)<option value="{{ $sub->code }}" @selected($subject === $sub->code)>{{ $sub->code }} · {{ $sub->name }}</option>@endforeach
                </select>
            </div>
            <button type="submit" class="saas-btn saas-btn-primary">Filter</button>
            @if(request()->hasAny(['course', 'subject', 'start_date', 'end_date', 'date', 'month']))<a href="{{ route('admin.reports', ['type' => $type]) }}" class="saas-btn saas-btn-secondary">Reset</a>@endif
        </form>
    </div>

    <div class="pg-report-head">
        <h2>{{ $title }}</h2>
        @if($allTime)<span class="ac-count">All records so far</span>@endif
        @if($step)
        @php
            [$param, $at, $unit, $format] = $step;
            $move = fn (int $by) => ($unit === 'Month' ? $at->copy()->addMonthsNoOverflow($by) : $at->copy()->addDays($unit === 'Week' ? 7 * $by : $by))->format($format);
        @endphp
        <div class="pg-step">
            <a class="ac-act" href="{{ $urlFor($type, [$param => $move(-1)]) }}"><i class="bi bi-chevron-left" aria-hidden="true"></i> Previous</a>
            @if($move(1) <= now('Asia/Manila')->format($format) || $unit === 'Week' && $at->copy()->endOfWeek()->lt(now('Asia/Manila')))
            <a class="ac-act" href="{{ $urlFor($type, [$param => $move(1)]) }}">Next <i class="bi bi-chevron-right" aria-hidden="true"></i></a>
            @endif
        </div>
        @endif
    </div>

    @if($isRecords && ($stats['total'] ?? 0) > 0)
    <dl class="pg-stats">
        <div class="is-rate"><dt>Attendance rate</dt><dd>{{ $stats['rate'] }}%</dd><small>present, late and excused</small></div>
        <div><dt>Records</dt><dd>{{ number_format($stats['total']) }}</dd></div>
        @foreach(['present' => 'Present', 'late' => 'Late', 'absent' => 'Absent', 'excused' => 'Excused'] as $key => $label)
        <div class="is-{{ $key }}"><dt>{{ $label }}</dt><dd>{{ number_format($stats[$key] ?? 0) }}</dd></div>
        @endforeach
    </dl>
    @endif

    @php $rows = $isRecords ? $records : ($type === 'percentage' ? $percentageData : $summaryData); @endphp
    @if($rows->isEmpty())
        <div class="ac-empty">
            <i class="bi bi-clipboard-data" aria-hidden="true"></i>
            <strong>{{ $type === 'late' ? 'No late students' : ($type === 'absent' ? 'No absent students' : 'No records') }}</strong>
            <p>Nothing was recorded for these dates and filters.</p>
            @if($type === 'daily')<a class="saas-btn saas-btn-secondary" href="{{ $urlFor('weekly') }}">See the whole week</a>@endif
        </div>
    @else
    <div class="saas-table-container ac-flush">
        <table class="saas-table ac-table pg-numbers">
        @if($type === 'percentage')
            <thead><tr><th>Student</th><th>Course and section</th><th>Records</th><th>Present</th><th>Late</th><th>Absent</th><th>Excused</th><th>Attendance</th></tr></thead>
            <tbody>
            @foreach($percentageData as $row)
            <tr>
                <td class="ac-lead"><div class="ac-title">{{ $row['student']->name }}</div><div class="ac-sub">{{ $row['student']->student_number ?? 'No student ID' }}</div></td>
                <td data-label="Course and section">{{ trim(($row['student']->course ?? '') . ' ' . ($row['student']->section ?? '')) ?: '—' }}</td>
                <td data-label="Records">{{ number_format($row['total']) }}</td>
                <td data-label="Present">{{ number_format($row['present']) }}</td>
                <td data-label="Late">{{ number_format($row['late']) }}</td>
                <td data-label="Absent">{{ number_format($row['absent']) }}</td>
                <td data-label="Excused">{{ number_format($row['excused']) }}</td>
                <td data-label="Attendance">
                    @if($row['total'] === 0)<span class="ac-none">No records yet</span>
                    @else<span class="pg-rate {{ $rateTone($row['rate']) }}"><b>{{ $row['rate'] }}%</b><small>{{ \App\Support\AttendanceRate::pick($row['rate'], 'Good', 'At risk', 'Critical') }}</small></span>@endif
                </td>
            </tr>
            @endforeach
            </tbody>
        @elseif(!$isRecords)
            @php $byClass = $type === 'class_summary'; @endphp
            <thead><tr><th>{{ $byClass ? 'Section' : 'Subject' }}</th><th>Records</th><th>Present</th><th>Late</th><th>Absent</th><th>Excused</th><th>Attendance</th></tr></thead>
            <tbody>
            @foreach($summaryData as $row)
            <tr>
                <td class="ac-lead">
                    @if($byClass)<div class="ac-title">{{ $row->course }} {{ $row->section }}</div><div class="ac-sub">{{ $row->year_level ? 'Year ' . $row->year_level : 'No year level' }}</div>
                    @else<div class="ac-title">{{ $row->subject_name }}</div><div class="ac-code">{{ $row->subject_code }}</div>@endif
                </td>
                <td data-label="Records">{{ number_format($row->total_records) }}</td>
                <td data-label="Present">{{ number_format($row->present_count) }}</td>
                <td data-label="Late">{{ number_format($row->late_count) }}</td>
                <td data-label="Absent">{{ number_format($row->absent_count) }}</td>
                <td data-label="Excused">{{ number_format($row->excused_count) }}</td>
                <td data-label="Attendance"><span class="pg-rate {{ $rateTone($row->rate) }}"><b>{{ $row->rate }}%</b></span></td>
            </tr>
            @endforeach
            </tbody>
        @else
            <thead><tr><th>Student</th><th>Subject</th><th>Date and time</th><th>Status</th><th>Taken by</th></tr></thead>
            <tbody>
            @foreach($records as $att)
            <tr>
                <td class="ac-lead"><div class="ac-title">{{ $att->user?->name ?? 'Unknown student' }}</div><div class="ac-sub">{{ collect([$att->user?->student_number, trim(($att->user?->course ?? '') . ' ' . ($att->user?->section ?? ''))])->filter()->join(' · ') }}</div></td>
                <td data-label="Subject"><div><span class="ac-code">{{ $att->subject_code }}</span><div class="ac-sub">{{ $att->subject?->name }}</div></div></td>
                <td data-label="Date and time"><div><div>{{ $att->date ? \Carbon\Carbon::parse($att->date)->format('D, M j, Y') : 'No date' }}</div><div class="ac-sub">{{ $att->time_in ? rescue(fn () => \Carbon\Carbon::parse($att->time_in)->format('g:i A'), $att->time_in, false) : 'No time' }}</div></div></td>
                <td data-label="Status">
                    @php $isExcused = $att->excused || $att->status === 'Excused'; @endphp
                    <span class="saas-badge {{ $isExcused ? 'saas-badge-info' : match($att->status) { 'Present' => 'saas-badge-success', 'Late' => 'saas-badge-warning', default => 'saas-badge-danger' } }}">{{ $isExcused ? 'Excused' : ($att->status ?: 'Absent') }}</span>
                </td>
                <td data-label="Taken by">{{ $att->method ? \Illuminate\Support\Str::of($att->method)->replace('_', ' ')->lower()->ucfirst()->replaceMatches('/\b(qr|gps|pin)\b/i', fn ($m) => strtoupper($m[0])) : 'QR' }}</td>
            </tr>
            @endforeach
            </tbody>
        @endif
        </table>
    </div>
    <div class="ac-foot"><span>{{ number_format($rows->count()) }} {{ \Illuminate\Support\Str::plural('row', $rows->count()) }}</span></div>
    @endif
</div>
@endsection
