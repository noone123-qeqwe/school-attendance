@extends('layouts.app')

@section('page-title', 'School Operations')

@section('content')
@php
    $kpi = $kpi ?? [
        'students' => 0,
        'activeStudents' => 0,
        'pendingStudents' => 0,
        'teachers' => 0,
        'activeTeachers' => 0,
        'campusRate' => null,
        'pendingExcuses' => 0,
        'studentsWithRecentAbsenceWarnings' => 0,
        'backupLabel' => 'No backups yet',
        'backupTone' => 'amber',
    ];
    $yearLevels = $yearLevelAttendance ?? [];
    $teacherFeed = $teacherAbsenceFeed ?? collect();
    $teacherFeedCounts = $teacherFeed->countBy('status');
    $auditFeed = $recentAuditLogs ?? collect();
    $isAuditor = !(auth()->user()?->canMutateAsAdmin() ?? false);
    $canViewAudit = auth()->user()?->canViewAdminAuditLogs() ?? false;
    $dailyRows = collect($dailyAttendance ?? []);
    $todaySummary = $dailyRows->last() ?? ['rate' => null, 'recorded' => 0, 'present' => 0, 'late' => 0, 'absent' => 0, 'excused' => 0];
    $totalRecorded7d = $dailyRows->sum('recorded');
    $attendedRecorded7d = $dailyRows->sum('present') + $dailyRows->sum('late') + $dailyRows->sum('excused');
    $pendingReviewCount = $kpi['pendingStudents'] + $kpi['pendingExcuses'];
@endphp

<div class="af-stack">
    <h1 class="visually-hidden">School Operations</h1>
    @if($expiredSessions > 0)
        <div role="status">
            <x-alert-banner class="alert-card critical" :required="true">
                <i class="bi bi-exclamation-octagon-fill" aria-hidden="true"></i>
                <span>{{ $expiredSessions }} QR session(s) have expired but are still marked active.</span>
            </x-alert-banner>
        </div>
    @endif

    {{-- ── 5-Tile KPI Strip (5 cols Desktop / 2x2 + 1 Mobile) ── --}}
    <section class="af-kpi-grid" aria-label="School-wide overview">
        <a href="{{ route('admin.students') }}" class="af-kpi-card">
            <div class="af-kpi-top">
                <span class="af-kpi-label">Active students</span>
                <span class="af-kpi-icon" aria-hidden="true">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M22 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/></svg>
                </span>
            </div>
            <div class="af-kpi-bottom">
                <span class="af-kpi-val">{{ number_format($kpi['activeStudents']) }}<small>/{{ number_format($kpi['students']) }}</small></span>
                <span class="af-kpi-meta">active / total</span>
            </div>
        </a>

        <a href="{{ route('admin.teachers') }}" class="af-kpi-card">
            <div class="af-kpi-top">
                <span class="af-kpi-label">Active faculty</span>
                <span class="af-kpi-icon" aria-hidden="true">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><polyline points="16 11 18 13 22 9"/></svg>
                </span>
            </div>
            <div class="af-kpi-bottom">
                <span class="af-kpi-val">{{ number_format($kpi['activeTeachers']) }}<small>/{{ number_format($kpi['teachers']) }}</small></span>
                <span class="af-kpi-meta">active / total</span>
            </div>
        </a>

        <a href="{{ route('admin.reports') }}" class="af-kpi-card af-kpi-daily-attendance">
            <div class="af-kpi-top">
                <span class="af-kpi-label">Today's attendance</span>
                <span class="af-kpi-icon is-emerald" aria-hidden="true">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M22 12h-2.48a2 2 0 0 0-1.93 1.46l-2.35 8.36a.25.25 0 0 1-.48 0L9.24 2.18a.25.25 0 0 0-.48 0l-2.35 8.36A2 2 0 0 1 4.49 12H2"/></svg>
                </span>
            </div>
            <div class="af-kpi-bottom">
                <span class="af-kpi-val is-emerald" id="afTodayAttendanceRate">{{ $todaySummary['rate'] !== null ? $todaySummary['rate'] . '%' : '—' }}</span>
                <span class="af-kpi-meta" id="afTodayAttendanceTotal" title="Excused records count as attended">{{ number_format($todaySummary['recorded']) }} records · excused included</span>
            </div>
            <div class="af-kpi-attendance-summary" aria-label="Today's attendance status counts">
                <span><b>{{ number_format($todaySummary['present']) }}</b><small>Present</small></span>
                <span><b>{{ number_format($todaySummary['late']) }}</b><small>Late</small></span>
                <span><b>{{ number_format($todaySummary['absent']) }}</b><small>Absent</small></span>
                <span><b>{{ number_format($todaySummary['excused']) }}</b><small>Excused</small></span>
            </div>
        </a>

        <a href="{{ route('admin.reports') }}" class="af-kpi-card">
            <div class="af-kpi-top">
                <span class="af-kpi-label">7-day recorded attendance</span>
                <span class="af-kpi-icon is-emerald" aria-hidden="true">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 3v18h18"/><path d="m19 9-5 5-4-4-5 5"/></svg>
                </span>
            </div>
            <div class="af-kpi-bottom">
                <span class="af-kpi-val is-emerald">{{ $kpi['campusRate'] !== null ? $kpi['campusRate'] . '%' : '—' }}</span>
                <span class="af-kpi-meta">{{ number_format($attendedRecorded7d) }} / {{ number_format($totalRecorded7d) }} attended</span>
            </div>
        </a>

        <div class="af-kpi-card af-kpi-span-mobile af-kpi-pending-review" role="group" aria-label="Pending administrative reviews">
            <div class="af-kpi-top">
                <span class="af-kpi-label">Pending reviews</span>
                <span class="af-kpi-icon is-amber" aria-hidden="true">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><path d="M12 8v4l3 2"/></svg>
                </span>
            </div>
            <div class="af-kpi-bottom">
                <span class="af-kpi-val is-amber">{{ number_format($pendingReviewCount) }}</span>
                <span class="af-kpi-meta">need attention</span>
            </div>
            <div class="af-kpi-review-links">
                <a href="{{ route('admin.students', ['status' => 'pending']) }}">{{ number_format($kpi['pendingStudents']) }} student {{ \Illuminate\Support\Str::plural('registration', $kpi['pendingStudents']) }}</a>
                <a href="{{ route('admin.excuses', ['status' => 'pending']) }}">{{ number_format($kpi['pendingExcuses']) }} excuse {{ \Illuminate\Support\Str::plural('request', $kpi['pendingExcuses']) }}</a>
            </div>
        </div>
    </section>

    <nav class="af-dashboard-actions" aria-label="Quick admin actions">
        <span class="af-dashboard-actions-label">Quick access</span>
        <a href="{{ route('admin.sections.index') }}">Sections</a>
        <a href="{{ route('admin.class-schedules.index') }}">Class schedules</a>
        <a href="{{ route('admin.announcements.index') }}">Announcements</a>
        <a href="{{ route('admin.calendar') }}">School calendar</a>
        @if(auth()->user()?->isSuperAdmin())
            <a href="{{ route('admin.system-health.index') }}">System health</a>
        @endif
    </nav>

    @if(($kpi['studentsWithRecentAbsenceWarnings'] ?? 0) > 0)
        <div class="af-dashboard-alert" role="status">
            <span class="af-dashboard-alert-icon" aria-hidden="true"><i class="bi bi-exclamation-triangle-fill"></i></span>
            <span><strong>{{ number_format($kpi['studentsWithRecentAbsenceWarnings']) }}</strong> active students were flagged for 3+ unexcused absences or late arrivals in one subject during the past 30 days.</span>
            <a href="{{ route('admin.early-warnings') }}" class="af-link">Review warnings &rarr;</a>
        </div>
    @endif

    {{-- ── Attendance by Year Level (Full-Width 4-Col Strip) ── --}}
    <section class="af-card" aria-label="Attendance by Year Level">
        <div class="af-card-head">
            <div>
                <h2 class="af-card-title">Attendance by Year Level</h2>
                <p class="af-card-sub">Past 7 days · Rate of recorded check-ins; excused records count as attended.</p>
            </div>
            <a href="{{ route('admin.reports') }}" class="af-link">Full reports &rarr;</a>
        </div>
        <div class="af-year-grid">
            @foreach($yearLevels as $yl)
                @php
                    $rate = $yl['rate'];
                    $tone = $rate !== null && $rate >= 94 ? 'is-good' : ($rate !== null && $rate < 80 ? 'is-warn' : '');
                @endphp
                <div class="af-year-tile">
                    <div class="af-year-head">
                        <span class="af-year-name">{{ $yl['label'] }}</span>
                        <span class="af-year-rate {{ $tone }}">{{ $rate !== null ? $rate . '%' : '—' }}</span>
                    </div>
                    <div class="af-year-track" aria-hidden="true">
                        <div class="af-year-fill {{ $tone }}" style="width:{{ $rate ?? 0 }}%"></div>
                    </div>
                    <div class="af-year-records">
                        {{ $yl['recorded'] > 0 ? number_format($yl['attended']) . ' / ' . number_format($yl['recorded']) . ' recorded' : 'No attendance records' }}
                    </div>
                    <div class="af-year-foot">
                        <span>{{ number_format($yl['students']) }} {{ \Illuminate\Support\Str::plural('student', (int) $yl['students']) }}</span>
                        <span>{{ $yl['sections'] }} {{ $yl['sections'] === 1 ? 'section' : 'sections' }}</span>
                    </div>
                </div>
            @endforeach
        </div>
    </section>

    {{-- ── Primary Operations Bento Grid: Filtered Attendance Trend + Live QR Sessions ── --}}
    <div class="af-bento-grid">
        <section class="af-card af-col-6" id="afAttendanceTrendCard" aria-labelledby="attendanceTrendTitle" data-stats-url="{{ route('admin.dashboard.stats') }}" data-today="{{ now('Asia/Manila')->toDateString() }}">
            <div class="af-card-head">
                <div>
                    <h2 class="af-card-title" id="attendanceTrendTitle">Attendance trend</h2>
                    <p class="af-card-sub" id="afAttendanceTrendPeriod">Last 7 days · {{ number_format($attendedRecorded7d) }} of {{ number_format($totalRecorded7d) }} recorded check-ins attended, including excused.</p>
                </div>
                <a href="{{ route('admin.reports') }}" class="af-link">Reports &rarr;</a>
            </div>

            <form class="af-trend-controls" id="afAttendanceRangeForm">
                <label for="afAttendanceRange">Date range</label>
                <select id="afAttendanceRange" name="range">
                    <option value="last_7_days" selected>Last 7 days</option>
                    <option value="today">Today</option>
                    <option value="yesterday">Yesterday</option>
                    <option value="this_week">This week</option>
                    <option value="this_month">This month</option>
                    <option value="custom">Custom dates</option>
                </select>
                <div class="af-trend-custom-dates" id="afAttendanceCustomDates" hidden>
                    <label for="afAttendanceStartDate">From</label>
                    <input id="afAttendanceStartDate" name="start_date" type="date" value="{{ now('Asia/Manila')->subDays(6)->toDateString() }}" max="{{ now('Asia/Manila')->toDateString() }}">
                    <label for="afAttendanceEndDate">To</label>
                    <input id="afAttendanceEndDate" name="end_date" type="date" value="{{ now('Asia/Manila')->toDateString() }}" max="{{ now('Asia/Manila')->toDateString() }}">
                    <button type="submit" class="af-btn af-btn-ghost is-sm">Apply</button>
                </div>
            </form>

            <div class="af-trend-summary" aria-label="Attendance counts for the selected period" aria-live="polite">
                <span class="af-trend-count is-present"><b id="afTrendPresent">{{ number_format($dailyRows->sum('present')) }}</b> Present</span>
                <span class="af-trend-count is-late"><b id="afTrendLate">{{ number_format($dailyRows->sum('late')) }}</b> Late</span>
                <span class="af-trend-count is-excused"><b id="afTrendExcused">{{ number_format($dailyRows->sum('excused')) }}</b> Excused</span>
                <span class="af-trend-count is-absent"><b id="afTrendAbsent">{{ number_format($dailyRows->sum('absent')) }}</b> Absent</span>
                <span class="af-trend-total"><b id="afTrendRecorded">{{ number_format($totalRecorded7d) }}</b> records</span>
            </div>

            <div class="af-trend-feedback" id="afAttendanceTrendFeedback" role="status" aria-live="polite" hidden></div>
            <div class="af-empty-box af-trend-empty" id="afAttendanceTrendEmpty" @if($totalRecorded7d > 0) hidden @endif>No attendance records were found in this date range.</div>
            <div class="af-trend-scroll" id="afAttendanceTrendScroll" @if($totalRecorded7d === 0) hidden @endif>
                <ol class="af-trend-bars" id="afAttendanceTrendBars" aria-label="Daily attendance rates">
                    @foreach($dailyRows as $day)
                        <li @class(['is-today' => $loop->last])>
                            <span class="af-trend-val" @if($day['rate'] === null) aria-label="No records" @endif>{{ $day['rate'] === null ? '—' : $day['rate'] . '%' }}</span>
                            <span class="af-trend-track" aria-hidden="true">
                                <span class="af-trend-fill {{ ($day['rate'] ?? 0) <= 0 ? 'is-empty' : '' }}" style="height:{{ $day['rate'] ?? 0 }}%"></span>
                            </span>
                            <time class="af-trend-day" datetime="{{ $day['date']->toDateString() }}" aria-label="{{ $day['date']->format('l, F j') }}">{{ $day['date']->format('D') }}</time>
                        </li>
                    @endforeach
                </ol>
            </div>
        </section>

        <section class="af-card af-col-6" aria-labelledby="adminLiveSessionsTitle">
            <div class="af-card-head">
                <div>
                    <h2 class="af-card-title" id="adminLiveSessionsTitle">
                        <span>Live QR sessions</span>
                        @if($activeSessionCount > 0)
                            <span class="af-pill af-pill-emerald">{{ $activeSessionCount }} live</span>
                        @endif
                    </h2>
            <p class="af-card-sub">Open check-in sessions with student scans counted per session.</p>
                </div>
                <a href="{{ route('admin.attendance') }}" class="af-link">Attendance &rarr;</a>
            </div>
            @if($activeSessions->isEmpty())
                <div class="af-empty-box">No QR sessions are open right now.</div>
            @else
                @if($activeSessionCount > 5)
                    <p class="af-card-sub" style="margin-bottom:8px;">Showing the five most recent of {{ $activeSessionCount }} active sessions.</p>
                @endif
                <div class="af-feed-list">
                    @foreach($activeSessions->take(5) as $session)
                        <div class="af-feed-row">
                            <div class="af-feed-main">
                                <div class="af-feed-title">
                                    {{ $session->subject?->name ?? $session->subject_code }}
                                    <span class="af-feed-code">{{ $session->subject_code }}</span>
                                </div>
                                <div class="af-feed-sub">{{ $session->creator?->name ?? 'Unknown teacher' }}</div>
                            </div>
                            <div class="af-feed-right">
                                <span class="af-pill {{ $session->qr_status === 'Active' ? 'af-pill-emerald' : 'af-pill-amber' }}">
                                    {{ $session->checked_in_count }} checked in · {{ $session->qr_status }}
                                </span>
                            </div>
                        </div>
                    @endforeach
                </div>
            @endif
        </section>
    </div>

    {{-- ── Secondary Operations Row: Faculty Excuse Queue + Audit Activity ── --}}
    <div class="af-bento-grid">
        <section class="af-card af-col-6" aria-label="Recent faculty excuse requests">
            <div class="af-card-head">
                <div>
                    <h2 class="af-card-title">Recent faculty excuse requests</h2>
                    <p class="af-card-sub">Latest six requests, with pending items first. <a href="{{ route('admin.excuses') }}" class="af-link">Open full queue &rarr;</a></p>
                </div>
                <div class="af-filter-pills" role="tablist" aria-label="Filter faculty absences">
                    <button type="button" role="tab" aria-selected="true" class="af-filter-pill active" data-af-ta-filter="all">Recent ({{ $teacherFeed->count() }})</button>
                    <button type="button" role="tab" aria-selected="false" class="af-filter-pill" data-af-ta-filter="pending">Pending ({{ $teacherFeedCounts->get('pending', 0) }})</button>
                    <button type="button" role="tab" aria-selected="false" class="af-filter-pill" data-af-ta-filter="approved">Approved ({{ $teacherFeedCounts->get('approved', 0) }})</button>
                    <button type="button" role="tab" aria-selected="false" class="af-filter-pill" data-af-ta-filter="rejected">Rejected ({{ $teacherFeedCounts->get('rejected', 0) }})</button>
                </div>
            </div>

            @if($teacherFeed->isEmpty())
                <div class="af-empty-box">All scheduled faculty members are clear with no active absence or excuse notices.</div>
            @else
                <div class="af-feed-list" id="afTeacherAbsenceList">
                    @foreach($teacherFeed as $item)
                        @php
                            $st = strtolower((string) $item->status);
                            $pillCls = $st === 'approved' ? 'af-pill-sky' : ($st === 'rejected' ? 'af-pill-rose' : 'af-pill-amber');
                            $label = $st === 'approved' ? 'Approved' : ($st === 'rejected' ? 'Rejected' : 'Pending');
                        @endphp
                        <div class="af-feed-row" data-af-ta-status="{{ $st }}">
                            <div class="af-feed-main">
                                <div class="af-feed-title">
                                    {{ $item->user?->name ?? 'Faculty Member' }}
                                    @if($item->user?->course)
                                        <span class="af-feed-code">{{ $item->user->course }}</span>
                                    @endif
                                </div>
                                <div class="af-feed-sub">
                                    {{ $item->attendance?->subject_code ?? 'Campus' }}
                                    @if($item->attendance?->subject?->name)
                                        · {{ $item->attendance->subject->name }}
                                    @endif
                                </div>
                                <div class="af-feed-meta">{{ \Illuminate\Support\Str::limit($item->reason ?? $item->description ?? 'Submitted notice', 72) }} · Submitted {{ $item->created_at?->format('M j') }}</div>
                            </div>
                            <div class="af-feed-right">
                                @if($st === 'pending' && !$isAuditor)
                                    <a href="{{ route('admin.excuses') }}" class="af-btn af-btn-ghost is-sm">Review</a>
                                    <form method="POST"
                                          action="{{ route('admin.excuse.approve', $item) }}"
                                          style="margin:0;"
                                          data-af-confirm="Approve this faculty excuse notice for {{ $item->user?->name ?? 'this faculty member' }}?"
                                          data-af-confirm-title="Approve faculty excuse"
                                          data-af-confirm-label="Approve"
                                          data-af-confirm-tone="emerald"
                                          data-af-single-submit>
                                        @csrf
                                        <button type="submit" class="af-btn af-btn-emerald is-sm">Approve</button>
                                    </form>
                                @else
                                    <span class="af-pill {{ $pillCls }}">{{ $label }}</span>
                                @endif
                            </div>
                        </div>
                    @endforeach
                </div>
                <div class="af-empty-box" id="afTeacherAbsenceFilterEmpty" hidden>No recent faculty requests match this filter.</div>
            @endif
        </section>

        <section class="af-card af-col-6" aria-label="Recent audit activity and backup status">
            <div class="af-card-head">
                <h2 class="af-card-title">
                    <span>Recent audit activity</span>
                    @if(auth()->user()?->isSuperAdmin() && !empty($kpi['backupLabel']))
                        @php($backupPillClass = ($kpi['backupTone'] ?? 'amber') === 'emerald' ? 'af-pill-emerald' : 'af-pill-amber')
                        <span class="af-pill {{ $backupPillClass }}">{{ $kpi['backupLabel'] }}</span>
                    @endif
                </h2>
                @if($canViewAudit)
                    <a href="{{ route('admin.activity.log') }}" class="af-link">Full logs &rarr;</a>
                @endif
            </div>

            @if(!$canViewAudit)
                <div class="af-empty-box">Audit activity is restricted to Super Admins and Auditors.</div>
            @elseif($auditFeed->isEmpty())
                <div class="af-empty-box">No recent system or audit activity logged yet.</div>
            @else
                <div class="af-feed-list">
                    @foreach($auditFeed as $log)
                        <div class="af-feed-row">
                            <div class="af-feed-main">
                                <div class="af-feed-title">{{ $log->description ?: 'System activity recorded' }}</div>
                                <div class="af-feed-meta">
                                    {{ $log->causer?->name ?? 'System' }}
                                    @if($log->log_name)
                                        · {{ ucfirst($log->log_name) }}
                                    @endif
                                </div>
                            </div>
                            <div class="af-feed-right">
                                <span class="af-feed-meta af-tabular">{{ $log->created_at?->diffForHumans(short: true) ?? '' }}</span>
                            </div>
                        </div>
                    @endforeach
                </div>
            @endif
        </section>
    </div>
</div>

@push('scripts')
<script @cspNonce>
document.addEventListener('DOMContentLoaded', function () {
    const trendCard = document.getElementById('afAttendanceTrendCard');
    const trendForm = document.getElementById('afAttendanceRangeForm');
    const rangeSelect = document.getElementById('afAttendanceRange');
    const customDates = document.getElementById('afAttendanceCustomDates');
    const startDateInput = document.getElementById('afAttendanceStartDate');
    const endDateInput = document.getElementById('afAttendanceEndDate');
    const trendBars = document.getElementById('afAttendanceTrendBars');
    const trendScroll = document.getElementById('afAttendanceTrendScroll');
    const trendEmpty = document.getElementById('afAttendanceTrendEmpty');
    const trendFeedback = document.getElementById('afAttendanceTrendFeedback');
    const trendPeriod = document.getElementById('afAttendanceTrendPeriod');

    if (trendCard && trendForm && rangeSelect && trendBars) {
        const numberFormat = new Intl.NumberFormat();
        const countIds = {
            present: 'afTrendPresent',
            late: 'afTrendLate',
            excused: 'afTrendExcused',
            absent: 'afTrendAbsent',
            recorded: 'afTrendRecorded',
        };
        const showFeedback = (message, isError) => {
            trendFeedback.textContent = message;
            trendFeedback.classList.toggle('is-error', Boolean(isError));
            trendFeedback.setAttribute('role', isError ? 'alert' : 'status');
            trendFeedback.hidden = !message;
        };
        const formatDate = (dateValue, options) => {
            const date = new Date(dateValue + 'T12:00:00');
            return Number.isNaN(date.getTime()) ? dateValue : date.toLocaleDateString(undefined, options);
        };
        const setSummaryCount = (key, value) => {
            const node = document.getElementById(countIds[key]);
            if (node) node.textContent = numberFormat.format(Number(value) || 0);
        };
        const renderTrendBars = (data) => {
            const chart = data.chart || {};
            const dates = Array.isArray(chart.dates) ? chart.dates : [];
            const labels = Array.isArray(chart.labels) ? chart.labels : [];
            const present = Array.isArray(chart.present) ? chart.present : [];
            const late = Array.isArray(chart.late) ? chart.late : [];
            const excused = Array.isArray(chart.excused) ? chart.excused : [];
            const absent = Array.isArray(chart.absent) ? chart.absent : [];
            const recorded = Array.isArray(chart.recorded) ? chart.recorded : [];
            while (trendBars.firstChild) trendBars.removeChild(trendBars.firstChild);

            dates.forEach((dateValue, index) => {
                const presentCount = Number(present[index]) || 0;
                const lateCount = Number(late[index]) || 0;
                const excusedCount = Number(excused[index]) || 0;
                const absentCount = Number(absent[index]) || 0;
                const recordCount = Number(recorded[index]) || presentCount + lateCount + excusedCount + absentCount;
                const rate = recordCount > 0 ? Math.round(((presentCount + lateCount + excusedCount) / recordCount) * 100) : null;
                const label = labels[index] || formatDate(dateValue, { month: 'short', day: 'numeric' });
                const fullDate = formatDate(dateValue, { weekday: 'long', year: 'numeric', month: 'long', day: 'numeric' });
                const row = document.createElement('li');
                const isToday = dateValue === trendCard.dataset.today;
                if (isToday) row.classList.add('is-today');
                row.setAttribute('aria-label', `${fullDate}: ${rate === null ? 'no attendance records' : rate + '% attended'}, ${numberFormat.format(presentCount)} present, ${numberFormat.format(lateCount)} late, ${numberFormat.format(excusedCount)} excused, ${numberFormat.format(absentCount)} absent`);

                const value = document.createElement('span');
                value.className = 'af-trend-val';
                value.textContent = rate === null ? '—' : rate + '%';
                if (rate === null) value.setAttribute('aria-label', 'No records');

                const track = document.createElement('span');
                track.className = 'af-trend-track';
                track.setAttribute('aria-hidden', 'true');
                const fill = document.createElement('span');
                fill.className = 'af-trend-fill' + (rate === null || rate === 0 ? ' is-empty' : '');
                fill.style.height = (rate || 0) + '%';
                track.appendChild(fill);

                const time = document.createElement('time');
                time.className = 'af-trend-day';
                time.dateTime = dateValue;
                time.setAttribute('aria-label', fullDate);
                time.textContent = label;

                row.append(value, track, time);
                trendBars.appendChild(row);
            });

            trendBars.setAttribute('aria-label', `Daily attendance rate across ${dates.length} days`);
            if (dates.length > 14) {
                trendBars.classList.add('is-extended');
                trendBars.style.gridTemplateColumns = `repeat(${dates.length}, minmax(30px, 1fr))`;
                trendBars.style.minWidth = `${dates.length * 38}px`;
            } else {
                trendBars.classList.remove('is-extended');
                trendBars.style.removeProperty('grid-template-columns');
                trendBars.style.removeProperty('min-width');
            }
        };
        const updateAttendanceTrend = async (range, startDate, endDate) => {
            const params = new URLSearchParams({ range });
            if (range === 'custom') {
                params.set('start_date', startDate);
                params.set('end_date', endDate);
            }
            trendCard.setAttribute('aria-busy', 'true');
            rangeSelect.disabled = true;
            const applyButton = trendForm.querySelector('button[type="submit"]');
            if (applyButton) applyButton.disabled = true;
            showFeedback('Updating attendance data…', false);

            try {
                const response = await fetch(trendCard.dataset.statsUrl + '?' + params.toString(), {
                    method: 'GET',
                    credentials: 'same-origin',
                    headers: { Accept: 'application/json' },
                });
                const data = await response.json();
                if (!response.ok) throw new Error(data.message || 'Unable to load attendance data.');

                const total = Number(data.total) || 0;
                setSummaryCount('present', data.present);
                setSummaryCount('late', data.late);
                setSummaryCount('excused', data.excused);
                setSummaryCount('absent', data.absent);
                setSummaryCount('recorded', total);

                const period = data.period || {};
                const fromDate = period.start_date || startDate || trendCard.dataset.today;
                const toDate = period.end_date || endDate || trendCard.dataset.today;
                const rangeLabel = fromDate === toDate
                    ? formatDate(fromDate, { weekday: 'long', month: 'short', day: 'numeric' })
                    : formatDate(fromDate, { month: 'short', day: 'numeric' }) + ' – ' + formatDate(toDate, { month: 'short', day: 'numeric', year: 'numeric' });
                trendPeriod.textContent = total > 0
                    ? `${rangeLabel} · ${numberFormat.format((Number(data.present) || 0) + (Number(data.late) || 0) + (Number(data.excused) || 0))} of ${numberFormat.format(total)} recorded check-ins attended, including excused.`
                    : `No attendance records for ${rangeLabel}.`;

                renderTrendBars(data);
                trendEmpty.hidden = total > 0;
                trendScroll.hidden = total === 0;
                showFeedback('', false);
            } catch (error) {
                showFeedback(error.message || 'Unable to refresh attendance data. Please try again.', true);
            } finally {
                trendCard.removeAttribute('aria-busy');
                rangeSelect.disabled = false;
                if (applyButton) applyButton.disabled = false;
            }
        };

        rangeSelect.addEventListener('change', () => {
            const isCustom = rangeSelect.value === 'custom';
            customDates.hidden = !isCustom;
            startDateInput.required = isCustom;
            endDateInput.required = isCustom;
            if (!isCustom) updateAttendanceTrend(rangeSelect.value, '', '');
        });
        trendForm.addEventListener('submit', (event) => {
            event.preventDefault();
            if (rangeSelect.value !== 'custom') return;
            if (!startDateInput.value || !endDateInput.value || startDateInput.value > endDateInput.value) {
                showFeedback('Choose a valid start and end date for the custom range.', true);
                return;
            }
            updateAttendanceTrend('custom', startDateInput.value, endDateInput.value);
        });
    }

    const pills = document.querySelectorAll('[data-af-ta-filter]');
    const rows = document.querySelectorAll('#afTeacherAbsenceList [data-af-ta-status]');
    const emptyFilter = document.getElementById('afTeacherAbsenceFilterEmpty');
    pills.forEach((pill) => {
        pill.addEventListener('click', () => {
            const filter = pill.getAttribute('data-af-ta-filter') || 'all';
            pills.forEach((p) => {
                const active = p === pill;
                p.classList.toggle('active', active);
                p.setAttribute('aria-selected', active ? 'true' : 'false');
            });
            let visibleCount = 0;
            rows.forEach((row) => {
                const st = row.getAttribute('data-af-ta-status') || '';
                const show = filter === 'all' || st === filter;
                row.style.display = show ? '' : 'none';
                if (show) visibleCount++;
            });
            if (emptyFilter) emptyFilter.hidden = visibleCount > 0;
        });
    });

    document.querySelectorAll('form[data-af-single-submit]').forEach((form) => {
        form.addEventListener('submit', () => {
            const btn = form.querySelector('button[type="submit"]');
            if (btn) {
                btn.disabled = true;
                btn.textContent = 'Approving…';
            }
        });
    });
});
</script>
@endpush
@endsection
