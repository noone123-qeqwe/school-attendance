@extends('layouts.app')

@section('page-title', 'Dashboard')

@push('styles')
<link rel="stylesheet" href="{{ asset('css/dashboard-content.css') }}?v={{ filemtime(public_path('css/dashboard-content.css')) }}">
<link rel="stylesheet" href="{{ asset('css/admin-overview.css') }}?v={{ filemtime(public_path('css/admin-overview.css')) }}">
@endpush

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
    $auditWords = new \App\Support\ActivityLabel($auditFeed);
    $isAuditor = !(auth()->user()?->canMutateAsAdmin() ?? false);
    $canViewAudit = auth()->user()?->canViewAdminAuditLogs() ?? false;
    $dailyRows = collect($dailyAttendance ?? []);
    $todaySummary = $dailyRows->last() ?? ['rate' => null, 'recorded' => 0, 'present' => 0, 'late' => 0, 'absent' => 0, 'excused' => 0];
    $totalRecorded7d = $dailyRows->sum('recorded');
    $attendedRecorded7d = $dailyRows->sum('present') + $dailyRows->sum('late') + $dailyRows->sum('excused');
    $statuses = ['present' => 'Present', 'late' => 'Late', 'excused' => 'Excused', 'absent' => 'Absent'];
    $pendingReviewCount = $kpi['pendingStudents'] + $kpi['pendingExcuses'];
@endphp

<div class="af-stack af-operations dashboard-content">
    <h1 class="visually-hidden">Dashboard</h1>
    @if($expiredSessions > 0)
        <div role="status">
            <x-alert-banner class="alert-card critical" alert-key="admin-expired-sessions"
                            :version="today()->toDateString() . ':' . $expiredSessions" dismiss-label="Dismiss expired session notice">
                <i class="bi bi-exclamation-octagon-fill" aria-hidden="true"></i>
                <span>{{ $expiredSessions }} QR session(s) have expired but are still marked active.</span>
            </x-alert-banner>
        </div>
    @endif

    <section class="af-card af-snapshot" aria-label="School-wide overview">
        <a href="{{ route('admin.reports') }}" class="af-today">
            <div class="af-snapshot-head">
                <h2>Today's attendance</h2>
                <time datetime="{{ now()->toDateString() }}">{{ now()->format('D, M j') }}</time>
            </div>
            <div @class(['af-rate', 'is-none' => $todaySummary['rate'] === null])>
                <strong id="afTodayAttendanceRate">{{ $todaySummary['rate'] !== null ? $todaySummary['rate'] . '%' : 'No records yet' }}</strong>
                <span id="afTodayAttendanceTotal">{{ $todaySummary['recorded'] ? number_format($todaySummary['recorded']) . ' ' . Str::plural('record', $todaySummary['recorded']) . ' · excused included' : 'Numbers appear once a class takes attendance.' }}</span>
            </div>
            <x-attendance-distribution :counts="$todaySummary" />
        </a>

        <div class="af-review" role="group" aria-label="Pending administrative reviews">
            <div class="af-snapshot-head">
                <h2>Pending reviews</h2>
                <span class="af-pill {{ $pendingReviewCount ? 'af-pill-amber' : 'af-pill-emerald' }}">{{ $pendingReviewCount ? number_format($pendingReviewCount) : 'All caught up' }}</span>
            </div>
            <a href="{{ route('admin.students', ['status' => 'pending']) }}">
                <i class="bi bi-person-plus" aria-hidden="true"></i> Student registrations
                <b>{{ number_format($kpi['pendingStudents']) }}</b><i class="bi bi-chevron-right" aria-hidden="true"></i>
            </a>
            <a href="{{ route('admin.excuses', ['status' => 'pending']) }}">
                <i class="bi bi-file-earmark-text" aria-hidden="true"></i> Excuse requests
                <b>{{ number_format($kpi['pendingExcuses']) }}</b><i class="bi bi-chevron-right" aria-hidden="true"></i>
            </a>
        </div>

        <div class="af-directory">
            @foreach([['students', 'Active students', 'people', 'activeStudents'], ['teachers', 'Active teachers', 'person-workspace', 'activeTeachers']] as [$key, $label, $icon, $active])
                <a href="{{ route('admin.' . $key) }}">
                    <i class="bi bi-{{ $icon }}" aria-hidden="true"></i>
                    <span>{{ $label }}<strong>{{ number_format($kpi[$active]) }} <small>of {{ number_format($kpi[$key]) }}</small></strong></span>
                    <i class="bi bi-chevron-right" aria-hidden="true"></i>
                </a>
            @endforeach
        </div>
    </section>

    @if(($kpi['studentsWithRecentAbsenceWarnings'] ?? 0) > 0)
        <div class="af-dashboard-alert" role="status" data-alert-banner data-alert-key="admin-absence-warnings"
             data-alert-version="{{ today()->toDateString() }}:{{ $kpi['studentsWithRecentAbsenceWarnings'] }}" data-alert-label="Dismiss absence warnings">
            <span class="af-dashboard-alert-icon" aria-hidden="true"><i class="bi bi-exclamation-triangle-fill"></i></span>
            <span><strong>{{ number_format($kpi['studentsWithRecentAbsenceWarnings']) }} {{ Str::plural('student', $kpi['studentsWithRecentAbsenceWarnings']) }} flagged</strong> for 3+ unexcused absences or late arrivals in one subject in the last 30 days.</span>
            <a href="{{ route('admin.early-warnings') }}" class="af-link">Review warnings &rarr;</a>
        </div>
    @endif

    <nav class="af-shortcuts" aria-label="Quick admin actions">
        @unless($isAuditor)
            {{-- Wider screens have this button in the top bar. --}}
            <a href="{{ route('admin.announcements.index') }}" class="d-md-none"><i class="bi bi-megaphone" aria-hidden="true"></i>Announce</a>
        @endunless
        <a href="{{ route('admin.class-schedules.index') }}"><i class="bi bi-clock" aria-hidden="true"></i>Class schedules</a>
        <a href="{{ route('admin.subjects') }}"><i class="bi bi-journal-bookmark" aria-hidden="true"></i>Subjects</a>
        <a href="{{ route('admin.sections.index') }}"><i class="bi bi-grid" aria-hidden="true"></i>Sections</a>
        @if(app(\App\Services\FeatureFlagService::class)->enabled('feature.mis_import'))
            <a href="{{ route('admin.mis-imports.index') }}"><i class="bi bi-file-earmark-spreadsheet" aria-hidden="true"></i>MIS imports</a>
        @endif
        @if(auth()->user()?->canMutateAsAdmin())
            <a href="{{ route('admin.system-health.index') }}"><i class="bi bi-activity" aria-hidden="true"></i>System health</a>
        @endif
    </nav>

    <div class="af-workspace">
        <div class="af-stack af-work-main">
            <section class="af-card" id="afAttendanceTrendCard" aria-labelledby="attendanceTrendTitle" data-stats-url="{{ route('admin.dashboard.stats') }}" data-today="{{ now('Asia/Manila')->toDateString() }}">
                <div class="af-card-head">
                    <div>
                        <h2 class="af-card-title" id="attendanceTrendTitle">Attendance trend</h2>
                        <p class="af-card-sub" id="afAttendanceTrendPeriod">{{ now()->subDays(6)->format('M j') }} – {{ now()->format('M j, Y') }} · {{ number_format($attendedRecorded7d) }} of {{ number_format($totalRecorded7d) }} attended</p>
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
                        <button type="submit" class="af-btn af-btn-ghost is-sm">Filter</button>
                    </div>
                </form>

                <div class="af-trend-summary" aria-label="Attendance counts for the selected period" aria-live="polite">
                    @foreach($statuses as $key => $label)
                        <span class="af-trend-count is-{{ $key }}"><b id="afTrend{{ $label }}">{{ number_format($dailyRows->sum($key)) }}</b> {{ $label }}</span>
                    @endforeach
                    <span class="af-trend-total"><b id="afTrendRecorded">{{ number_format($totalRecorded7d) }}</b> records</span>
                </div>
                <div class="af-trend-feedback" id="afAttendanceTrendFeedback" role="status" aria-live="polite" hidden></div>
                <div class="af-empty-box af-trend-empty" id="afAttendanceTrendEmpty" @if($totalRecorded7d > 0) hidden @endif>No attendance records were found in this date range.</div>
                <div class="af-trend-scroll" id="afAttendanceTrendScroll" @if($totalRecorded7d === 0) hidden @endif>
                    <ol class="af-trend-bars" id="afAttendanceTrendBars" aria-label="Daily attendance rates">
                        @foreach($dailyRows as $day)
                            <li @class(['is-today' => $loop->last])>
                                <button type="button" class="af-day" aria-pressed="false"
                                        data-counts="{{ implode(',', [$day['present'], $day['late'], $day['excused'], $day['absent']]) }}"
                                        aria-label="{{ $day['date']->format('l, F j') }}, {{ $day['rate'] === null ? 'no records' : $day['rate'] . '% attended' }}">
                                    <span class="af-trend-val" @if($day['rate'] === null) aria-label="No records" @endif>{{ $day['rate'] === null ? '—' : $day['rate'] . '%' }}</span>
                                    <span class="af-trend-track" aria-hidden="true">
                                        <span class="af-trend-fill {{ ($day['rate'] ?? 0) <= 0 ? 'is-empty' : '' }}" style="height:{{ $day['rate'] ?? 0 }}%"></span>
                                    </span>
                                    <time class="af-trend-day" datetime="{{ $day['date']->toDateString() }}" aria-label="{{ $day['date']->format('l, F j') }}">{{ $day['date']->format('D') }}</time>
                                </button>
                            </li>
                        @endforeach
                    </ol>
                </div>
                <p id="afDayDetail" class="af-card-sub" aria-live="polite" @if(!$totalRecorded7d) hidden @endif>Select a day for the breakdown. Excused records count as attended.</p>
            </section>

            <section class="af-card" aria-label="Recent teacher excuse requests">
                <div class="af-card-head">
                    <div>
                        <h2 class="af-card-title">Recent teacher excuse requests</h2>
                    </div>
                    <a href="{{ route('admin.excuses') }}" class="af-link">Full queue &rarr;</a>
                    @if($teacherFeed->isNotEmpty())
                    <div class="af-filter-pills" role="group" aria-label="Filter the six most recent teacher requests, pending first">
                        @foreach(['all' => 'Recent', 'pending' => 'Pending', 'approved' => 'Approved', 'rejected' => 'Declined'] as $filter => $label)
                            <button type="button" aria-pressed="{{ $loop->first ? 'true' : 'false' }}"
                                    @class(['af-filter-pill', 'active' => $loop->first]) data-af-ta-filter="{{ $filter }}">
                                {{ $label }} <span>{{ $loop->first ? $teacherFeed->count() : $teacherFeedCounts->get($filter, 0) }}</span>
                            </button>
                        @endforeach
                    </div>
                    @endif
                </div>

                @if($teacherFeed->isEmpty())
                    <div class="af-empty-box">No teacher requests to review.</div>
                @else
                    <div class="af-feed-list" id="afTeacherAbsenceList">
                        @foreach($teacherFeed as $item)
                            @php
                                $st = strtolower((string) $item->status);
                                $pillCls = $st === 'approved' ? 'af-pill-sky' : ($st === 'rejected' ? 'af-pill-rose' : 'af-pill-amber');
                                $label = $st === 'approved' ? 'Approved' : ($st === 'rejected' ? 'Declined' : 'Pending');
                            @endphp
                            <div class="af-feed-row" data-af-ta-status="{{ $st }}">
                                <div class="af-feed-main">
                                    <div class="af-feed-title">
                                        {{ $item->user?->name ?? 'Teacher' }}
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
                                              data-af-confirm="Approve this teacher excuse notice for {{ $item->user?->name ?? 'this teacher' }}?"
                                              data-af-confirm-title="Approve teacher excuse"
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
                    <div class="af-empty-box" id="afTeacherAbsenceFilterEmpty" role="status" hidden>No recent teacher requests match this filter.</div>
                @endif
            </section>

        </div>
        <div class="af-stack af-work-side">
            <section class="af-card" aria-labelledby="adminLiveSessionsTitle">
                <div class="af-card-head">
                    <div>
                        <h2 class="af-card-title" id="adminLiveSessionsTitle">
                            <span>Live QR sessions</span>
                            @if($activeSessionCount > 0)
                                <span class="af-pill af-pill-emerald">{{ $activeSessionCount }} live</span>
                            @endif
                        </h2>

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

            @if($canViewAudit)
            <section class="af-card" aria-label="Audit log and backup status">
                <div class="af-card-head">
                    <h2 class="af-card-title">
                        <span>Audit log</span>
                    </h2>
                    <a href="{{ route('admin.activity.log') }}" class="af-link">See all &rarr;</a>
                </div>

                @if(auth()->user()?->canMutateAsAdmin() && !empty($kpi['backupLabel']))
                    <a class="af-backup {{ ($kpi['backupTone'] ?? 'amber') === 'emerald' ? 'is-good' : '' }}" href="{{ route('admin.system-update.index', ['tab' => 'backups']) }}">
                        <i class="bi bi-hdd" aria-hidden="true"></i><span>Database backup</span><b>{{ $kpi['backupLabel'] }}</b><i class="bi bi-chevron-right" aria-hidden="true"></i>
                    </a>
                @endif
                @if($auditFeed->isEmpty())
                    <div class="af-empty-box">Nothing yet.</div>
                @else
                    <div class="af-feed-list" data-show-first="3">
                        @foreach($auditFeed as $log)
                            <div class="af-feed-row">
                                <div class="af-feed-main">
                                    <div class="af-feed-title">{{ $auditWords->for($log) }}</div>
                                    <div class="af-feed-meta">
                                        {{ $log->causer?->name ?? 'System' }}
                                        @if($log->log_name && $log->log_name !== 'default')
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
            @endif
        </div>
    </div>
    <section class="af-card" aria-label="Attendance by Year Level">
        <div class="af-card-head">
            <div>
                <h2 class="af-card-title">Attendance by Year Level</h2>
                <p class="af-card-sub">Last 7 days · {{ $kpi['campusRate'] !== null ? $kpi['campusRate'] . '% attended' : 'no records' }}, excused included</p>
            </div>
            <a href="{{ route('admin.reports') }}" class="af-link">Full reports &rarr;</a>
        </div>
        <div class="af-year-grid">
            @foreach($yearLevels as $yl)
                @php
                    $rate = $yl['rate'];
                    $tone = \App\Support\AttendanceRate::pick($rate, 'is-good', 'is-warn', 'is-warn');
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
                        {{ $yl['recorded'] > 0 ? number_format($yl['attended']) . ' of ' . number_format($yl['recorded']) . ' attended' : 'No attendance records' }}
                    </div>
                    <div class="af-year-foot">
                        <span>{{ number_format($yl['students']) }} {{ \Illuminate\Support\Str::plural('student', (int) $yl['students']) }}</span>
                        <span>{{ $yl['sections'] }} {{ $yl['sections'] === 1 ? 'section' : 'sections' }}</span>
                    </div>
                </div>
            @endforeach
        </div>
    </section>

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
        const dayDetail = document.getElementById('afDayDetail');
        const dayHint = dayDetail.textContent;
        trendBars.addEventListener('click', (event) => {
            const day = event.target.closest('.af-day');
            if (!day) return;

            const active = trendBars.querySelector('[aria-pressed="true"]');
            active?.setAttribute('aria-pressed', 'false');
            if (day === active) {
                dayDetail.textContent = dayHint;
                return;
            }

            day.setAttribute('aria-pressed', 'true');
            const [present, late, excused, absent] = day.dataset.counts.split(',').map(Number);
            const date = formatDate(day.querySelector('time').dateTime, { month: 'short', day: 'numeric' });
            dayDetail.textContent = `${date} · ${present} present · ${late} late · ${excused} excused · ${absent} absent`;
        });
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
                const button = document.createElement('button');
                button.type = 'button';
                button.className = 'af-day';
                button.setAttribute('aria-pressed', 'false');
                button.dataset.counts = [presentCount, lateCount, excusedCount, absentCount].join(',');
                button.setAttribute('aria-label', `${fullDate}: ${rate === null ? 'no attendance records' : rate + '% attended'}, ${numberFormat.format(presentCount)} present, ${numberFormat.format(lateCount)} late, ${numberFormat.format(excusedCount)} excused, ${numberFormat.format(absentCount)} absent`);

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

                button.append(value, track, time);
                row.appendChild(button);
                trendBars.appendChild(row);
            });

            trendBars.setAttribute('aria-label', `Daily attendance rate across ${dates.length} days`);
            trendBars.style.setProperty('--days', dates.length);
            trendBars.classList.toggle('is-extended', dates.length > 7);
            dayDetail.hidden = !data.total;
            dayDetail.textContent = dayHint;
            trendScroll.scrollLeft = 0;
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
            startDateInput.disabled = endDateInput.disabled = true;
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
                    ? `${rangeLabel} · ${numberFormat.format((Number(data.present) || 0) + (Number(data.late) || 0) + (Number(data.excused) || 0))} of ${numberFormat.format(total)} attended`
                    : `${rangeLabel}`;

                renderTrendBars(data);
                trendEmpty.hidden = total > 0;
                trendScroll.hidden = total === 0;
                showFeedback('', false);
            } catch (error) {
                showFeedback(error.message || 'Unable to refresh attendance data. Please try again.', true);
            } finally {
                trendCard.removeAttribute('aria-busy');
                rangeSelect.disabled = false;
                startDateInput.disabled = endDateInput.disabled = false;
                if (applyButton) applyButton.disabled = false;
            }
        };

        rangeSelect.addEventListener('change', () => {
            const isCustom = rangeSelect.value === 'custom';
            customDates.hidden = !isCustom;
            showFeedback('', false);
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
                p.setAttribute('aria-pressed', active ? 'true' : 'false');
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
        form.addEventListener('submit', (event) => {
            if (event.defaultPrevented) return;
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
