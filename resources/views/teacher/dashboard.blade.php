@extends('layouts.app')
@section('page-title', 'Dashboard')

@section('content')
@php
    $teacherUser = Auth::user();
    $subjectsCollection = collect($teacherSubjects ?? []);
    $activeSessionsList = collect($activeSessions ?? []);
    $todayRowsList = collect($todayRows ?? []);
    $upcomingRowsList = collect($upcomingRows ?? []);
    $orderedAllRowsList = collect($orderedAllRows ?? []);

    $todayCountVal = (int) ($todayCount ?? $todayRowsList->count());
    $upcomingCountVal = (int) ($upcomingCount ?? $upcomingRowsList->count());
    $totalClassesCountVal = (int) ($totalClassesCount ?? $orderedAllRowsList->count());
    $totalStudentsVal = (int) ($totalStudents ?? 0);

    $recordedTodayCountVal = (int) ($recordedTodayCount ?? 0);
    $needsAttendanceTodayVal = (int) ($needsAttendanceTodayCount ?? 0);
    $remainingTodayCountVal = (int) ($remainingTodayCount ?? 0);
    $todayProgressPctVal = (int) ($todayProgressPct ?? 0);
    $defaultScheduleTab = $todayCountVal > 0 ? 'today' : 'all';

    $targetCarbon = isset($targetDate) ? $targetDate->copy()->timezone('Asia/Manila') : now('Asia/Manila');
    $targetDateStr = $targetCarbon->toDateString();

    $hasOverallRate = isset($overallAttendanceRate) && $overallAttendanceRate !== null;
    $overallRateVal = $hasOverallRate ? (float) $overallAttendanceRate : null;
    $overallRateDisplay = $hasOverallRate ? number_format($overallRateVal, 1) . '%' : '—';
    $overallTone = !$hasOverallRate
        ? 'muted'
        : ($overallRateVal >= 80 ? 'emerald' : ($overallRateVal >= 65 ? 'amber' : 'danger'));
    $overallBadgeLabel = !$hasOverallRate
        ? 'No data'
        : ($overallRateVal >= 80 ? 'Healthy' : ($overallRateVal >= 65 ? 'Caution' : 'Low'));
    $trendDelta = $attendanceTrendDelta ?? null;

    $todaySummary = $todayAttendanceSummary ?? [
        'present' => 0,
        'late' => 0,
        'excused' => 0,
        'absent' => 0,
        'recorded' => 0,
        'attended' => 0,
        'rate' => null,
    ];
    $weeklyTrendList = collect($weeklyTrend ?? []);
    $weeklyMaxVal = max(1, (int) ($weeklyMaxRecorded ?? 0));
    $hasWeeklyData = (int) ($weeklyMaxRecorded ?? 0) > 0;
    $classComparisonList = collect($classComparison ?? []);
    $lowClassesList = collect($lowAttendanceClasses ?? []);

    $pendingExcusesVal = (int) ($pendingExcuses ?? 0);
    $pendingExcuseList = collect($pendingExcuseItems ?? []);
    $pendingCorrectionsVal = (int) ($pendingCorrectionsCount ?? 0);
    $pendingCorrectionList = collect($pendingCorrectionItems ?? []);
    $pendingAssistantVal = (int) ($pendingAssistantReportsCount ?? 0);
    $pendingAssistantCode = $pendingAssistantReportSubjectCode ?? null;
    $totalPendingVal = (int) ($totalPendingReviews ?? ($pendingExcusesVal + $pendingCorrectionsVal + $pendingAssistantVal));

    $concernsList = collect($studentConcerns ?? []);
    $concernsCountVal = (int) ($studentConcernsCount ?? 0);
    $criticalConcernsVal = (int) ($criticalConcernsCount ?? 0);

    $recentAttendanceList = collect($recentAttendance ?? []);
    $announcementsList = collect($announcements ?? []);
    $upcomingEventsList = collect($upcomingEvents ?? []);

    $pendingRoute = ($pendingExcusesVal === 0 && $pendingCorrectionsVal > 0)
        ? route('teacher.corrections')
        : route('teacher.excuse.reviews');

    // Pick initial selected day for 7-day trend inspector (latest day with data, else target day)
    $selectedTrendIndex = $weeklyTrendList->count() - 1;
    for ($ti = $weeklyTrendList->count() - 1; $ti >= 0; $ti--) {
        if ((int) ($weeklyTrendList[$ti]['recorded'] ?? 0) > 0) {
            $selectedTrendIndex = $ti;
            break;
        }
    }
    $initialTrendDay = $weeklyTrendList->get($selectedTrendIndex);
@endphp

<div class="tf-dash-stack" data-teacher-name="{{ $teacherUser->name }}">
    {{-- ── 1. Faculty Greeting & Contextual Quick Actions ─────────────────── --}}
    <header class="tf-hero tf-dash-greeting" aria-label="Faculty overview">
        <div class="tf-dash-greeting-copy">
            <div class="tf-dash-greeting-eyebrow">
                <span>{{ $targetCarbon->format('l, M j, Y') }}</span>
                @if(!($isViewingToday ?? true))
                    <span class="tf-mini-badge is-amber">Viewing {{ $targetCarbon->format('M j') }}</span>
                @endif
            </div>
            <h1 class="tf-dash-greeting-title">{{ $greeting ?? 'Welcome' }}, {{ $firstName ?? 'Faculty' }}</h1>
            <p class="tf-dash-greeting-sub">{{ $heroStatusLine ?? '' }}</p>
        </div>

        <div class="tf-hero-actions tf-dash-quick-actions">
            @if($totalClassesCountVal > 0)
                @if($activeSessionsList->isNotEmpty())
                    <a href="{{ route('teacher.qr', $activeSessionsList->first()->subject_code) }}" class="tf-btn tf-btn-emerald tf-take-att-btn">
                        <span class="tf-pulse-dot" aria-hidden="true"></span>
                        <span>Open Live QR ({{ $activeSessionsList->first()->subject_code }})</span>
                    </a>
                @else
                    <a href="{{ route('teacher.classroom.index', ['task' => 'attendance']) }}" class="tf-btn tf-btn-primary tf-take-att-btn">
                        <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.1" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect width="5" height="5" x="3" y="3" rx="1"/><rect width="5" height="5" x="16" y="3" rx="1"/><rect width="5" height="5" x="3" y="16" rx="1"/><path d="M21 16h-3a2 2 0 0 0-2 2v3"/><path d="M12 7v3a2 2 0 0 1-2 2H7"/></svg>
                        <span>Take Attendance</span>
                    </a>
                @endif
                <a href="{{ route('teacher.reports') }}" class="tf-btn tf-btn-ghost tf-dash-sec-btn">
                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 3v18h18"/><path d="m19 9-5 5-4-4-3 3"/></svg>
                    <span>Reports</span>
                </a>
            @else
                <a href="{{ route('teacher.subjects.create') }}" class="tf-btn tf-btn-primary tf-take-att-btn">
                    <i class="bi bi-plus-lg" aria-hidden="true"></i>
                    <span>Add First Class</span>
                </a>
            @endif
        </div>
    </header>

    {{-- ── 2. Contextual Live Echo Alert Rail ──────────────────────────────── --}}
    <div class="portal-alert-rail" data-alert-group>
        <x-alert-banner id="peerLiveNotice" class="portal-banner is-live" role="status" alert-key="peer-live-attendance"
                        dismiss-label="Dismiss live attendance notification" hidden>
            <span class="portal-banner-message" data-banner-message></span>
        </x-alert-banner>
        <x-alert-banner id="peerLiveConnection" class="portal-banner is-info" role="status" alert-key="peer-live-connection"
                        version="disconnected" dismiss-label="Dismiss live updates notice" hidden>
            <span class="portal-banner-message" data-banner-message></span>
        </x-alert-banner>
        <span id="peerLiveConnectionResolved" hidden></span>
        @if($pendingExcusesVal <= 0)
            <span hidden data-alert-resolved="teacher-pending-excuses"></span>
        @endif
    </div>

    {{-- ── 3. Conditional Holiday Banner (Today) ──────────────────────────── --}}
    @if(!empty($todayHoliday))
        <section class="tf-dash-banner is-holiday" aria-label="Holiday notice">
            <div class="tf-dash-banner-icon" aria-hidden="true">
                <i class="bi bi-calendar-heart"></i>
            </div>
            <div class="tf-dash-banner-copy">
                <div class="tf-dash-banner-title">{{ $todayHoliday->name }} <span class="tf-mini-badge is-teal">{{ $todayHoliday->type_label }}</span></div>
                <p class="tf-dash-banner-sub">
                    {{ !empty($todayHoliday->description) ? $todayHoliday->description : 'No regular classes scheduled today. Attendance alerts are paused for this date.' }}
                </p>
            </div>
            <a href="{{ route('teacher.calendar') }}" class="tf-btn tf-btn-ghost tf-btn-sm">View Calendar</a>
        </section>
    @endif

    {{-- ── 4. Conditional Active Live QR Session Strip ────────────────────── --}}
    @if($activeSessionsList->isNotEmpty())
        <section class="tf-dash-live-strip" aria-label="Active QR attendance sessions">
            @foreach($activeSessionsList as $liveSess)
                @php
                    $liveDenom = max($liveSess->checked_in_count, $liveSess->roster_count);
                @endphp
                <div class="tf-dash-live-item">
                    <div class="tf-dash-live-left">
                        <span class="tf-mini-badge is-live">
                            <span class="tf-pulse-dot" aria-hidden="true"></span>
                            LIVE QR
                        </span>
                        <div class="tf-dash-live-copy">
                            <div class="tf-dash-live-title">
                                <span class="tf-mono">{{ $liveSess->subject_code }}</span>
                                <span aria-hidden="true">&middot;</span>
                                <span>{{ $liveSess->subject_name }}</span>
                                @if(!empty($liveSess->section))
                                    <span class="tf-dash-live-sec">Sec {{ $liveSess->section }}</span>
                                @endif
                            </div>
                            <div class="tf-dash-live-meta">
                                <span class="tf-mono"><strong>{{ $liveSess->checked_in_count }}</strong>@if($liveDenom > 0) / {{ $liveDenom }}@endif checked in</span>
                                @if($liveSess->ends_at_ms)
                                    <span aria-hidden="true">&middot;</span>
                                    <span class="tf-dash-live-timer" data-qr-countdown-ms="{{ $liveSess->ends_at_ms }}" data-ends-label="{{ $liveSess->ends_at_formatted }}">Active until {{ $liveSess->ends_at_formatted }}</span>
                                @endif
                            </div>
                        </div>
                    </div>
                    <div class="tf-dash-live-actions">
                        <a href="{{ route('teacher.classroom.show', ['subjectCode' => $liveSess->subject_code, 'tab' => 'records', 'date' => $targetDateStr]) }}" class="tf-btn tf-btn-ghost tf-btn-sm">Records</a>
                        <a href="{{ route('teacher.qr', $liveSess->subject_code) }}" class="tf-btn tf-btn-emerald tf-btn-sm">Manage QR &rarr;</a>
                    </div>
                </div>
            @endforeach
        </section>
    @endif

    {{-- ── 5. Four-Card Executive KPI Strip (4-col Desktop / 2x2 Mobile) ──── --}}
    <section class="tf-kpi-strip" aria-label="Faculty summary metrics">
        {{-- KPI 1: Today's Sessions (accurate recorded/live vs scheduled) --}}
        <a href="{{ route('teacher.classroom.index') }}" class="tf-kpi-card">
            <div class="tf-kpi-card-top">
                <span class="tf-kpi-card-label">Today's Sessions</span>
                @if(!empty($todayHoliday))
                    <span class="tf-kpi-badge is-teal">Holiday</span>
                @elseif($activeSessionsList->isNotEmpty())
                    <span class="tf-kpi-badge is-emerald">{{ $activeSessionsList->count() }} Live QR</span>
                @elseif($needsAttendanceTodayVal > 0)
                    <span class="tf-kpi-badge is-amber">{{ $needsAttendanceTodayVal }} awaiting</span>
                @elseif($todayCountVal > 0 && $recordedTodayCountVal >= $todayCountVal)
                    <span class="tf-kpi-badge is-emerald">Complete</span>
                @endif
            </div>
            <div class="tf-kpi-card-value tf-mono">
                <span id="kpiClasses">{{ $recordedTodayCountVal }}</span><span class="tf-kpi-slash"> / </span><span>{{ $todayCountVal }}</span>
            </div>
            <div class="tf-kpi-progress-track" aria-hidden="true">
                <div class="tf-kpi-progress-fill" style="width: {{ $todayProgressPctVal }}%;"></div>
            </div>
            <div class="tf-kpi-card-foot">
                @if(!empty($todayHoliday))
                    <span>{{ $totalClassesCountVal }} {{ \Illuminate\Support\Str::plural('class', $totalClassesCountVal) }} assigned</span>
                @elseif($todayCountVal > 0)
                    @if($needsAttendanceTodayVal > 0)
                        <span>{{ $needsAttendanceTodayVal }} needs roll</span>
                        <span aria-hidden="true">&middot;</span>
                        <span>{{ $remainingTodayCountVal }} left</span>
                    @elseif($remainingTodayCountVal > 0)
                        <span>{{ $recordedTodayCountVal }} recorded</span>
                        <span aria-hidden="true">&middot;</span>
                        <span>{{ $remainingTodayCountVal }} upcoming</span>
                    @else
                        <span>All {{ $todayCountVal }} {{ \Illuminate\Support\Str::plural('session', $todayCountVal) }} recorded</span>
                    @endif
                @else
                    <span>{{ $totalClassesCountVal }} {{ \Illuminate\Support\Str::plural('class', $totalClassesCountVal) }}</span>
                    <span aria-hidden="true">&middot;</span>
                    <span>{{ $totalStudentsVal }} {{ \Illuminate\Support\Str::plural('student', $totalStudentsVal) }}</span>
                @endif
            </div>
        </a>

        {{-- KPI 2: Attendance Rate + Week-over-Week Trend --}}
        <a href="{{ route('teacher.reports') }}" class="tf-kpi-card">
            <div class="tf-kpi-card-top">
                <span class="tf-kpi-card-label">Attendance Rate</span>
                <span class="tf-kpi-badge is-{{ $overallTone }}">{{ $overallBadgeLabel }}</span>
            </div>
            <div class="tf-kpi-card-value tf-mono is-{{ $overallTone }}">{{ $overallRateDisplay }}</div>
            <div class="tf-kpi-card-foot">
                @if($trendDelta !== null)
                    <span class="tf-kpi-trend {{ $trendDelta < 0 ? 'is-down' : ($trendDelta > 0 ? 'is-up' : '') }}">
                        {{ $trendDelta < 0 ? '↓' : ($trendDelta > 0 ? '↑' : '→') }} {{ number_format(abs($trendDelta), 1) }}% vs prior 7d
                    </span>
                @else
                    <span>{{ $totalStudentsVal }} {{ \Illuminate\Support\Str::plural('student', $totalStudentsVal) }} &middot; {{ $totalClassesCountVal }} {{ \Illuminate\Support\Str::plural('class', $totalClassesCountVal) }}</span>
                @endif
            </div>
        </a>

        {{-- KPI 3: Needs Attention (Students flagged under school attendance rules + classes < 80%) --}}
        <a href="{{ $concernsCountVal > 0 ? '#studentConcernsCard' : route('teacher.reports') }}" class="tf-kpi-card">
            <div class="tf-kpi-card-top">
                <span class="tf-kpi-card-label">Needs Attention</span>
                @if($criticalConcernsVal > 0)
                    <span class="tf-kpi-badge is-danger">{{ $criticalConcernsVal }} critical</span>
                @elseif($concernsCountVal > 0)
                    <span class="tf-kpi-badge is-amber">Follow-up</span>
                @elseif($lowClassesList->isNotEmpty())
                    <span class="tf-kpi-badge is-amber">&lt; 80% class</span>
                @else
                    <span class="tf-kpi-badge is-emerald">On track</span>
                @endif
            </div>
            <div class="tf-kpi-card-value {{ $criticalConcernsVal > 0 ? 'is-danger' : ($concernsCountVal > 0 ? 'is-amber' : '') }}">
                {{ $concernsCountVal }} {{ \Illuminate\Support\Str::plural('Student', $concernsCountVal) }}
            </div>
            <div class="tf-kpi-card-foot">
                @if($lowClassesList->isNotEmpty())
                    <span>{{ $lowClassesList->count() }} {{ \Illuminate\Support\Str::plural('class', $lowClassesList->count()) }} &lt; 80%</span>
                    <span aria-hidden="true">&middot;</span>
                    <span class="tf-mono">{{ $lowClassesList->first()['code'] }} ({{ $lowClassesList->first()['overall_rate'] }}%)</span>
                @elseif($hasOverallRate)
                    <span>All classes ≥ 80% avg</span>
                @else
                    <span>No attendance logs yet</span>
                @endif
            </div>
        </a>

        {{-- KPI 4: Pending Reviews (Unified: Excuses + Corrections + Student Assistant Reports) --}}
        <a href="{{ $pendingRoute }}" id="kpiExcusesBtn" class="tf-kpi-card">
            <div class="tf-kpi-card-top">
                <span class="tf-kpi-card-label">Pending Reviews</span>
                @if($totalPendingVal > 0)
                    <span class="tf-kpi-badge is-amber">{{ $totalPendingVal }} awaiting</span>
                @else
                    <span class="tf-kpi-badge is-emerald">All caught up</span>
                @endif
            </div>
            <div class="tf-kpi-card-value tf-mono {{ $totalPendingVal > 0 ? 'is-amber' : '' }}">{{ $totalPendingVal }}</div>
            <div class="tf-kpi-card-foot">
                @if($totalPendingVal > 0)
                    <span>{{ $pendingExcusesVal }} {{ \Illuminate\Support\Str::plural('excuse', $pendingExcusesVal) }}</span>
                    <span aria-hidden="true">&middot;</span>
                    <span>{{ $pendingCorrectionsVal }} {{ \Illuminate\Support\Str::plural('correction', $pendingCorrectionsVal) }}</span>
                    @if($pendingAssistantVal > 0)
                        <span aria-hidden="true">&middot;</span>
                        <span>{{ $pendingAssistantVal }} assistant</span>
                    @endif
                @else
                    <span>{{ $totalStudentsVal }} enrolled {{ \Illuminate\Support\Str::plural('student', $totalStudentsVal) }}</span>
                @endif
            </div>
        </a>
    </section>

    {{-- ── 6. Asymmetric Two-Column Workspace (Left Main + Right Priority Rail) --}}
    <div class="tf-dash-grid tf-dash-exec-grid">
        {{-- LEFT MAIN COLUMN: Teaching Schedule, Attendance Overview & Trends, Recent Activity --}}
        <div class="tf-dash-main">
            {{-- 6A. Teaching Schedule with Interactive Today / Upcoming / All Tabs --}}
            <section class="tf-card tf-schedule-card" aria-labelledby="teacherTodayHeading">
                <div class="tf-sched-header">
                    <div class="tf-sched-header-top">
                        <h2 id="teacherTodayHeading" class="tf-card-title">Teaching Schedule</h2>
                        <a href="{{ route('teacher.classroom.index') }}" class="tf-link-accent">All classes &rarr;</a>
                    </div>

                    <div class="tf-sched-tabs" role="tablist" aria-label="Schedule filter">
                        <button type="button"
                                class="tf-sched-tab {{ $defaultScheduleTab === 'today' ? 'is-active' : '' }}"
                                role="tab"
                                aria-selected="{{ $defaultScheduleTab === 'today' ? 'true' : 'false' }}"
                                data-sched-tab="today">
                            Today ({{ $todayCountVal }})
                        </button>
                        <button type="button"
                                class="tf-sched-tab"
                                role="tab"
                                aria-selected="false"
                                data-sched-tab="upcoming">
                            Upcoming ({{ $upcomingCountVal }})
                        </button>
                        <button type="button"
                                class="tf-sched-tab {{ $defaultScheduleTab === 'all' ? 'is-active' : '' }}"
                                role="tab"
                                aria-selected="{{ $defaultScheduleTab === 'all' ? 'true' : 'false' }}"
                                data-sched-tab="all">
                            All ({{ $totalClassesCountVal }})
                        </button>
                    </div>
                </div>

                @if($orderedAllRowsList->isNotEmpty())
                    <div class="tf-schedule-list" id="dashScheduleRows">
                        @foreach($orderedAllRowsList as $row)
                            @php
                                $cls = $row->subject;
                                $rowGroup = $row->isToday ? 'today' : 'upcoming';
                                $hideInitially = ($defaultScheduleTab === 'today' && !$row->isToday);

                                $avgTone = $row->avgRate === null
                                    ? 'muted'
                                    : ($row->avgRate >= 80 ? 'emerald' : ($row->avgRate >= 65 ? 'amber' : 'danger'));

                                $rowModifier = match ($row->stateKey) {
                                    'qr_live' => 'is-live-row',
                                    'needs_attendance_now' => 'is-needs-roll-row',
                                    default => '',
                                };
                            @endphp
                            <div class="tf-schedule-row {{ $rowModifier }}"
                                 data-sched-group="{{ $rowGroup }}"
                                 @if($hideInitially) hidden @endif>
                                <div class="tf-schedule-info">
                                    <div class="tf-schedule-top">
                                        <span class="tf-code-pill">{{ $cls->code }}</span>
                                        <a href="{{ route('teacher.classroom.show', $cls->code) }}" class="tf-schedule-name tf-schedule-name-link">{{ $cls->name }}</a>

                                        @if($row->avgRate !== null)
                                            <span class="tf-mini-badge is-{{ $avgTone }} tf-mono">{{ $row->avgRate }}% avg</span>
                                        @else
                                            <span class="tf-mini-badge is-muted">No logs</span>
                                        @endif

                                        @if($row->stateKey === 'qr_live')
                                            @php
                                                $liveDenom = max($row->liveSession->checked_in_count, $row->rosterCount);
                                            @endphp
                                            <span class="tf-mini-badge is-live tf-mono">
                                                <span class="tf-pulse-dot" aria-hidden="true"></span>
                                                Live QR &middot; {{ $row->liveSession->checked_in_count }}@if($liveDenom > 0)/{{ $liveDenom }}@endif
                                            </span>
                                        @elseif($row->stateKey === 'holiday')
                                            <span class="tf-mini-badge is-teal">Holiday</span>
                                        @elseif($row->stateKey === 'completed')
                                            <span class="tf-mini-badge is-emerald tf-mono">
                                                Recorded &middot; {{ $row->todayAttended }}/{{ max($row->todayTotal, $row->rosterCount) }}
                                            </span>
                                            @if($row->todayAbsent > 0)
                                                <span class="tf-mini-badge is-danger tf-mono">{{ $row->todayAbsent }} absent</span>
                                            @endif
                                        @elseif($row->stateKey === 'needs_attendance_now')
                                            <span class="tf-mini-badge is-amber">In Progress &middot; Record Now</span>
                                        @elseif($row->stateKey === 'missed_roll')
                                            <span class="tf-mini-badge is-danger">Ended &middot; Missing Roll</span>
                                        @elseif($row->stateKey === 'upcoming_today' && $row->startFormatted)
                                            <span class="tf-mini-badge is-muted">Today &middot; {{ $row->startFormatted }}</span>
                                        @elseif($row->stateKey === 'scheduled_today')
                                            <span class="tf-mini-badge is-muted">Scheduled Today</span>
                                        @else
                                            <span class="tf-mini-badge is-muted tf-mono">{{ $row->nextTimeLabel }}</span>
                                        @endif
                                    </div>

                                    <div class="tf-schedule-meta">
                                        <span>{{ $row->room }}</span>
                                        @if(!empty($cls->section))
                                            <span class="sep" aria-hidden="true">&middot;</span>
                                            <span>Sec {{ $cls->section }}</span>
                                        @endif
                                        <span class="sep" aria-hidden="true">&middot;</span>
                                        <span>{{ $row->rosterCount }} {{ \Illuminate\Support\Str::plural('student', $row->rosterCount) }}</span>
                                        <span class="sep" aria-hidden="true">&middot;</span>
                                        <span class="tf-mono">{{ $row->daysLabel }} &middot; {{ $row->timeWindow }}</span>
                                        @if($row->extraTodaySlots > 0)
                                            <span class="sep" aria-hidden="true">&middot;</span>
                                            <span class="tf-sched-extra-slots">+{{ $row->extraTodaySlots }} more today</span>
                                        @endif
                                    </div>
                                </div>

                                <div class="tf-schedule-actions">
                                    <a href="{{ route('teacher.classroom.show', ['subjectCode' => $cls->code, 'tab' => 'records', 'date' => $targetDateStr]) }}"
                                       class="tf-btn tf-btn-ghost tf-btn-sm">
                                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect width="8" height="4" x="8" y="2" rx="1" ry="1"/><path d="M16 4h2a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2h2"/></svg>
                                        <span>Records</span>
                                    </a>
                                    <a href="{{ route('teacher.qr', $cls->code) }}"
                                       class="tf-btn {{ $row->stateKey === 'qr_live' ? 'tf-btn-emerald' : ($row->stateKey === 'needs_attendance_now' ? 'tf-btn-primary' : 'tf-btn-ghost') }} tf-btn-sm">
                                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect width="5" height="5" x="3" y="3" rx="1"/><rect width="5" height="5" x="16" y="3" rx="1"/><rect width="5" height="5" x="3" y="16" rx="1"/><path d="M21 16h-3a2 2 0 0 0-2 2v3"/><path d="M12 7v3a2 2 0 0 1-2 2H7"/></svg>
                                        <span>{{ $row->stateKey === 'qr_live' ? 'Open Live QR' : ($row->stateKey === 'needs_attendance_now' ? 'Start QR' : 'Launch QR') }}</span>
                                    </a>
                                </div>
                            </div>
                        @endforeach

                        <div class="tf-sched-tab-empty" id="dashScheduleEmpty" hidden>
                            <p>No classes scheduled in this view.</p>
                            <button type="button" class="tf-link-accent tf-btn-link" data-sched-tab="all">Show all {{ $totalClassesCountVal }} classes</button>
                        </div>
                    </div>
                @else
                    <div class="empty-state">
                        <i class="bi bi-journal-bookmark" aria-hidden="true"></i>
                        <h3>No classes assigned yet</h3>
                        <p class="tf-empty-copy">Create your first assigned class to unlock live QR attendance sessions, student rosters, and attendance analytics.</p>
                        <a href="{{ route('teacher.subjects.create') }}" class="tf-btn tf-btn-primary">
                            <span>+ Add Subject</span>
                        </a>
                    </div>
                @endif

                <div class="tf-stage-foot">
                    <div class="tf-stage-links">
                        <a href="{{ route('teacher.subjects.create') }}" class="tf-stage-link">
                            <i class="bi bi-plus-circle" aria-hidden="true"></i> Add Class
                        </a>
                        <a href="{{ route('teacher.classroom.index', ['task' => 'records']) }}" class="tf-stage-link">
                            <i class="bi bi-clipboard-check" aria-hidden="true"></i> Class Records
                        </a>
                        <a href="{{ route('teacher.students') }}" class="tf-stage-link">
                            <i class="bi bi-people" aria-hidden="true"></i> Student Record
                        </a>
                    </div>
                    <span class="tf-mono tf-stage-total">
                        {{ $totalClassesCountVal }} {{ \Illuminate\Support\Str::plural('class', $totalClassesCountVal) }} &middot; {{ $totalStudentsVal }} {{ \Illuminate\Support\Str::plural('student', $totalStudentsVal) }}
                    </span>
                </div>
            </section>

            {{-- 6B. Attendance Overview (Today's Breakdown + Tabbed 7-Day Trend / By Class) --}}
            <section class="tf-card tf-analytics-card" aria-labelledby="attendanceOverviewHeading">
                <div class="tf-sched-header">
                    <div class="tf-sched-header-top">
                        <h2 id="attendanceOverviewHeading" class="tf-card-title">Attendance Overview</h2>
                        <a href="{{ route('teacher.reports') }}" class="tf-link-accent">Full reports &rarr;</a>
                    </div>

                    <div class="tf-sched-tabs" role="tablist" aria-label="Attendance analytics view">
                        <button type="button"
                                class="tf-sched-tab is-active"
                                role="tab"
                                aria-selected="true"
                                data-analytics-tab="trend">
                            7-Day Trend
                        </button>
                        <button type="button"
                                class="tf-sched-tab"
                                role="tab"
                                aria-selected="false"
                                data-analytics-tab="classes">
                            By Class ({{ $totalClassesCountVal }})
                        </button>
                    </div>
                </div>

                {{-- Today's Attendance Breakdown Tiles --}}
                <div class="tf-today-breakdown" aria-label="Today's attendance breakdown">
                    <a href="{{ route('teacher.reports', ['date' => $targetDateStr, 'status' => 'present']) }}" class="tf-stat-pill is-emerald">
                        <span class="tf-stat-pill-label">Present</span>
                        <span class="tf-stat-pill-val tf-mono">{{ $todaySummary['present'] }}</span>
                    </a>
                    <a href="{{ route('teacher.reports', ['date' => $targetDateStr, 'status' => 'late']) }}" class="tf-stat-pill is-amber">
                        <span class="tf-stat-pill-label">Late</span>
                        <span class="tf-stat-pill-val tf-mono">{{ $todaySummary['late'] }}</span>
                    </a>
                    <a href="{{ route('teacher.reports', ['date' => $targetDateStr, 'status' => 'excused']) }}" class="tf-stat-pill is-sky">
                        <span class="tf-stat-pill-label">Excused</span>
                        <span class="tf-stat-pill-val tf-mono">{{ $todaySummary['excused'] }}</span>
                    </a>
                    <a href="{{ route('teacher.reports', ['date' => $targetDateStr, 'status' => 'absent']) }}" class="tf-stat-pill is-danger">
                        <span class="tf-stat-pill-label">Absent</span>
                        <span class="tf-stat-pill-val tf-mono">{{ $todaySummary['absent'] }}</span>
                    </a>
                    <a href="{{ route('teacher.reports', ['date' => $targetDateStr]) }}" class="tf-stat-pill is-rate">
                        <span class="tf-stat-pill-label">{{ ($isViewingToday ?? true) ? "Today's Rate" : $targetCarbon->format('M j') . ' Rate' }}</span>
                        <span class="tf-stat-pill-val tf-mono">{{ $todaySummary['rate'] !== null ? number_format($todaySummary['rate'], 1) . '%' : '—' }}</span>
                    </a>
                </div>

                {{-- Panel 1: 7-Day Daily Attendance Trend --}}
                <div class="tf-analytics-panel" data-analytics-panel="trend">
                    @if($hasWeeklyData)
                        <div class="tf-trend-chart" role="group" aria-label="Last 7 days attendance counts">
                            @foreach($weeklyTrendList as $idx => $day)
                                @php
                                    $rec = (int) $day['recorded'];
                                    $barPct = $rec > 0 ? max(10, (int) round(($rec / $weeklyMaxVal) * 100)) : 0;
                                    $pPct = $rec > 0 ? ($day['present'] / $rec) * 100 : 0;
                                    $lPct = $rec > 0 ? ($day['late'] / $rec) * 100 : 0;
                                    $ePct = $rec > 0 ? ($day['excused'] / $rec) * 100 : 0;
                                    $aPct = $rec > 0 ? ($day['absent'] / $rec) * 100 : 0;
                                    $isSelectedDay = ($idx === $selectedTrendIndex);
                                @endphp
                                <button type="button"
                                        class="tf-trend-col {{ $day['is_today'] ? 'is-today' : '' }} {{ $isSelectedDay ? 'is-selected' : '' }}"
                                        data-trend-day
                                        data-date-label="{{ $day['day_short'] }}, {{ $day['date_short'] }}"
                                        data-rate="{{ $day['rate'] !== null ? $day['rate'] . '%' : 'No logs' }}"
                                        data-present="{{ $day['present'] }}"
                                        data-late="{{ $day['late'] }}"
                                        data-excused="{{ $day['excused'] }}"
                                        data-absent="{{ $day['absent'] }}"
                                        data-recorded="{{ $rec }}"
                                        aria-pressed="{{ $isSelectedDay ? 'true' : 'false' }}">
                                    <span class="tf-trend-rate tf-mono">{{ $day['rate'] !== null ? $day['rate'] . '%' : '—' }}</span>
                                    <span class="tf-trend-bar-track" aria-hidden="true">
                                        @if($rec > 0)
                                            <span class="tf-trend-bar-stack" style="height: {{ $barPct }}%;">
                                                @if($day['absent'] > 0)
                                                    <span class="tf-trend-seg is-absent" style="height: {{ number_format($aPct, 2) }}%;"></span>
                                                @endif
                                                @if($day['excused'] > 0)
                                                    <span class="tf-trend-seg is-excused" style="height: {{ number_format($ePct, 2) }}%;"></span>
                                                @endif
                                                @if($day['late'] > 0)
                                                    <span class="tf-trend-seg is-late" style="height: {{ number_format($lPct, 2) }}%;"></span>
                                                @endif
                                                @if($day['present'] > 0)
                                                    <span class="tf-trend-seg is-present" style="height: {{ number_format($pPct, 2) }}%;"></span>
                                                @endif
                                            </span>
                                        @else
                                            <span class="tf-trend-bar-empty"></span>
                                        @endif
                                    </span>
                                    <span class="tf-trend-day">{{ $day['day_short'] }}</span>
                                    <span class="tf-trend-date tf-mono">{{ $day['date_short'] }}</span>
                                </button>
                            @endforeach
                        </div>

                        <div class="tf-trend-footer">
                            <div class="tf-trend-inspector" id="trendDayInspector" aria-live="polite">
                                @if($initialTrendDay)
                                    <strong>{{ $initialTrendDay['day_short'] }}, {{ $initialTrendDay['date_short'] }}</strong>
                                    <span aria-hidden="true">&middot;</span>
                                    <span class="tf-mono">{{ $initialTrendDay['rate'] !== null ? $initialTrendDay['rate'] . '%' : 'No logs' }}</span>
                                    <span aria-hidden="true">&middot;</span>
                                    <span>{{ $initialTrendDay['present'] }} present, {{ $initialTrendDay['late'] }} late, {{ $initialTrendDay['excused'] }} excused, {{ $initialTrendDay['absent'] }} absent</span>
                                @endif
                            </div>
                            <div class="tf-trend-legend" aria-hidden="true">
                                <span><i class="tf-dot is-present"></i>Present</span>
                                <span><i class="tf-dot is-late"></i>Late</span>
                                <span><i class="tf-dot is-excused"></i>Excused</span>
                                <span><i class="tf-dot is-absent"></i>Absent</span>
                            </div>
                        </div>
                    @else
                        <div class="tf-analytics-empty">
                            No student attendance records logged in the last 7 days. Start a QR session or log class attendance to see daily trends.
                        </div>
                    @endif
                </div>

                {{-- Panel 2: Per-Class Attendance Comparison --}}
                <div class="tf-analytics-panel" data-analytics-panel="classes" hidden>
                    @if($classComparisonList->isNotEmpty())
                        <div class="tf-class-compare-list">
                            @foreach($classComparisonList as $clsComp)
                                @php
                                    $cRate = $clsComp['overall_rate'];
                                    $cTone = $cRate === null
                                        ? 'muted'
                                        : ($cRate >= 80 ? 'emerald' : ($cRate >= 65 ? 'amber' : 'danger'));
                                @endphp
                                <a href="{{ route('teacher.classroom.show', ['subjectCode' => $clsComp['code'], 'tab' => 'records']) }}" class="tf-compare-row">
                                    <div class="tf-compare-top">
                                        <div class="tf-compare-title">
                                            <span class="tf-code-pill">{{ $clsComp['code'] }}</span>
                                            <span class="tf-compare-name">{{ $clsComp['name'] }}</span>
                                            @if(!empty($clsComp['section']))
                                                <span class="tf-compare-sec">Sec {{ $clsComp['section'] }}</span>
                                            @endif
                                        </div>
                                        <div class="tf-compare-metrics">
                                            <span class="tf-compare-rate tf-mono is-{{ $cTone }}">
                                                {{ $cRate !== null ? $cRate . '%' : '—' }}
                                            </span>
                                        </div>
                                    </div>
                                    <div class="tf-compare-bar-track" aria-hidden="true">
                                        <div class="tf-compare-bar-fill is-{{ $cTone }}" style="width: {{ $cRate !== null ? $cRate : 0 }}%;"></div>
                                    </div>
                                    <div class="tf-compare-meta">
                                        <span>{{ $clsComp['roster_count'] }} {{ \Illuminate\Support\Str::plural('student', $clsComp['roster_count']) }}</span>
                                        <span aria-hidden="true">&middot;</span>
                                        <span>{{ $clsComp['session_days'] }} {{ \Illuminate\Support\Str::plural('session day', $clsComp['session_days']) }}</span>
                                        @if($clsComp['unexcused_absent'] > 0)
                                            <span aria-hidden="true">&middot;</span>
                                            <span class="is-danger-text">{{ $clsComp['unexcused_absent'] }} unexcused {{ \Illuminate\Support\Str::plural('absence', $clsComp['unexcused_absent']) }}</span>
                                        @endif
                                    </div>
                                </a>
                            @endforeach
                        </div>
                    @else
                        <div class="tf-analytics-empty">
                            No classes assigned yet. Add a class to compare attendance performance across subjects.
                        </div>
                    @endif
                </div>
            </section>

            {{-- 6C. Recent Attendance Activity --}}
            <section class="tf-card tf-activity-card" aria-labelledby="recentActivityHeading">
                <div class="tf-rail-head">
                    <h2 id="recentActivityHeading" class="tf-rail-title">Recent Attendance Activity</h2>
                    <a href="{{ route('teacher.classroom.index', ['task' => 'records']) }}" class="tf-link-accent">View records &rarr;</a>
                </div>
                @if($recentAttendanceList->isNotEmpty())
                    <div class="tf-activity-list">
                        @foreach($recentAttendanceList as $rec)
                            @php
                                $recStatusRaw = ucfirst(strtolower(trim((string) $rec->status)));
                                $recEffective = ($rec->excused || $recStatusRaw === 'Excused') ? 'Excused' : $recStatusRaw;
                                $recTone = match ($recEffective) {
                                    'Present' => 'emerald',
                                    'Late' => 'amber',
                                    'Excused' => 'teal',
                                    default => 'danger',
                                };
                                $recDateCarbon = $rec->date instanceof \DateTimeInterface
                                    ? \Carbon\Carbon::instance($rec->date)->timezone('Asia/Manila')
                                    : \Carbon\Carbon::parse($rec->date, 'Asia/Manila');
                                $recTimeLabel = $rec->time_in
                                    ? \Carbon\Carbon::parse($rec->time_in)->format('g:i A')
                                    : $rec->created_at?->timezone('Asia/Manila')->format('g:i A');
                            @endphp
                            <a href="{{ route('teacher.classroom.show', ['subjectCode' => $rec->subject_code, 'tab' => 'records', 'date' => $recDateCarbon->toDateString()]) }}" class="tf-activity-row">
                                <div class="tf-activity-main">
                                    <div class="tf-activity-top">
                                        <span class="tf-activity-student">{{ $rec->user?->name ?? 'Student' }}</span>
                                        <span class="tf-code-pill">{{ $rec->subject_code }}</span>
                                    </div>
                                    <div class="tf-activity-meta">
                                        <span class="tf-mono">{{ $recDateCarbon->format('M j') }}@if($recTimeLabel) &middot; {{ $recTimeLabel }}@endif</span>
                                        @if(!empty($rec->subject?->name))
                                            <span aria-hidden="true">&middot;</span>
                                            <span>{{ \Illuminate\Support\Str::limit($rec->subject->name, 34) }}</span>
                                        @endif
                                    </div>
                                </div>
                                <span class="tf-mini-badge is-{{ $recTone }}">{{ $recEffective }}</span>
                            </a>
                        @endforeach
                    </div>
                @else
                    <div class="tf-cal-empty">No recent student attendance entries recorded yet.</div>
                @endif
            </section>
        </div>

        {{-- RIGHT PRIORITY RAIL: Student Concerns, Pending Reviews, Upcoming Events, Announcements --}}
        <aside class="tf-dash-rail" aria-label="Teaching priorities">
            {{-- 6D. Students Requiring Follow-Up --}}
            <section class="tf-card tf-rail-card" id="studentConcernsCard" aria-labelledby="studentConcernsHeading">
                @if($concernsList->isEmpty())
                    <div class="tf-excuse-compact-row">
                        <div class="tf-excuse-compact-left">
                            <span class="tf-caughtup-icon" aria-hidden="true">
                                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><path d="m9 12 2 2 4-4"/></svg>
                            </span>
                            <div>
                                <h2 id="studentConcernsHeading" class="tf-caughtup-title">Student Attendance Concerns</h2>
                                <div class="tf-caughtup-sub">All enrolled students are within attendance thresholds</div>
                            </div>
                        </div>
                        <a href="{{ route('teacher.students') }}" class="tf-link-accent">Roster &rarr;</a>
                    </div>
                @else
                    <div class="tf-rail-head">
                        <div class="d-flex align-items-center gap-2">
                            <h2 id="studentConcernsHeading" class="tf-rail-title">Student Follow-Up</h2>
                            <span class="tf-oc-badge">{{ $concernsCountVal }}</span>
                        </div>
                        <a href="{{ route('teacher.students') }}" class="tf-link-accent">Directory &rarr;</a>
                    </div>
                    <div class="tf-concern-list">
                        @foreach($concernsList as $concern)
                            @php
                                $cSevTone = match ($concern->severity) {
                                    'critical' => 'danger',
                                    'warning' => 'amber',
                                    default => 'muted',
                                };
                                $cSevTag = $concern->is_consecutive_3
                                    ? 'OSAS'
                                    : ($concern->severity === 'critical' ? 'Critical' : ($concern->severity === 'warning' ? 'Watch' : 'Late'));
                            @endphp
                            <a href="{{ $concern->detail_url }}" class="tf-concern-row">
                                <div class="tf-concern-info">
                                    <div class="tf-concern-top">
                                        <span class="tf-concern-name">{{ $concern->student_name }}</span>
                                        <span class="tf-code-pill">{{ $concern->subject_code }}</span>
                                    </div>
                                    <div class="tf-concern-reason">
                                        <span>{{ $concern->reason_label }}</span>
                                        @if($concern->has_warning)
                                            <span aria-hidden="true">&middot;</span>
                                            <span class="tf-concern-warned">Warned</span>
                                        @endif
                                    </div>
                                </div>
                                <span class="tf-mini-badge is-{{ $cSevTone }}">{{ $cSevTag }}</span>
                            </a>
                        @endforeach
                    </div>
                @endif
            </section>

            {{-- 6E. Pending Reviews (Excuses, Attendance Corrections & Assistant Reports) --}}
            <section class="tf-card tf-rail-card" aria-labelledby="teacherExcuseQueueHeading">
                @if($totalPendingVal === 0)
                    <div class="tf-excuse-compact-row">
                        <div class="tf-excuse-compact-left">
                            <span class="tf-caughtup-icon" aria-hidden="true">
                                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><path d="m9 12 2 2 4-4"/></svg>
                            </span>
                            <div>
                                <h2 id="teacherExcuseQueueHeading" class="tf-caughtup-title">Pending Reviews</h2>
                                <div class="tf-caughtup-sub">All caught up &middot; <span id="kpiPendingReq">0</span> pending</div>
                            </div>
                        </div>
                        <a href="{{ route('teacher.excuse.reviews') }}" class="tf-link-accent">View all &rarr;</a>
                    </div>
                @else
                    <div class="tf-rail-head">
                        <div class="d-flex align-items-center gap-2">
                            <h2 id="teacherExcuseQueueHeading" class="tf-rail-title">Pending Reviews</h2>
                            <span id="kpiPendingReq" class="tf-oc-badge">{{ $totalPendingVal }}</span>
                        </div>
                        <a href="{{ $pendingRoute }}" class="tf-link-accent">Review all &rarr;</a>
                    </div>

                    @if($pendingExcuseList->isNotEmpty())
                        <div class="tf-excuse-queue" id="dashExcuseQueue">
                            @foreach($pendingExcuseList as $ex)
                                @php
                                    $exCode = $ex->attendance?->subject_code ?? 'CLASS';
                                    $exSubjectName = $ex->attendance?->subject_name ?? ($subjectsCollection->firstWhere('code', $exCode)?->name ?? $exCode);
                                    $exDate = $ex->attendance?->date ? \Carbon\Carbon::parse($ex->attendance->date)->format('M j, Y') : $ex->created_at?->format('M j, Y');
                                @endphp
                                <div class="tf-excuse-item">
                                    <div class="tf-excuse-item-top">
                                        <span class="tf-excuse-student">{{ $ex->user?->name ?? 'Student' }}</span>
                                        <span class="tf-code-pill">{{ $exCode }}</span>
                                    </div>
                                    <div class="tf-excuse-meta">
                                        {{ $exSubjectName }} &middot; {{ $ex->reason }} &middot; {{ $exDate }}
                                    </div>
                                    <div class="tf-excuse-actions">
                                        <form method="POST" action="{{ route('teacher.excuse.approve', $ex) }}" data-dash-excuse-form="approve" data-student-name="{{ $ex->user?->name ?? 'Student' }}" data-subject-code="{{ $exCode }}">
                                            @csrf
                                            <button type="submit" class="tf-btn tf-btn-approve tf-btn-sm">Approve</button>
                                        </form>
                                        <form method="POST" action="{{ route('teacher.excuse.reject', $ex) }}" data-dash-excuse-form="decline" data-student-name="{{ $ex->user?->name ?? 'Student' }}" data-subject-code="{{ $exCode }}">
                                            @csrf
                                            <input type="hidden" name="admin_notes" value="">
                                            <button type="submit" class="tf-btn tf-btn-ghost tf-btn-sm">Decline</button>
                                        </form>
                                        <a href="{{ route('teacher.excuse.reviews') }}" class="tf-link-accent tf-excuse-detail-link">Details</a>
                                    </div>
                                </div>
                            @endforeach
                        </div>
                    @endif

                    @if($pendingCorrectionList->isNotEmpty())
                        <div class="tf-corrections-sublist">
                            <div class="tf-sublist-label">
                                <span>Attendance Corrections ({{ $pendingCorrectionsVal }})</span>
                                <a href="{{ route('teacher.corrections') }}" class="tf-link-accent">Review &rarr;</a>
                            </div>
                            @foreach($pendingCorrectionList as $corr)
                                @php
                                    $corrCode = $corr->attendance?->subject_code ?? 'CLASS';
                                    $corrDate = $corr->attendance?->date ? \Carbon\Carbon::parse($corr->attendance->date)->format('M j') : '';
                                    $corrStatus = $corr->attendance?->status ?? 'Record';
                                    $corrReason = trim((string) ($corr->reason ?? ''));
                                @endphp
                                <a href="{{ route('teacher.corrections') }}" class="tf-correction-row">
                                    <div class="tf-correction-copy">
                                        <div class="tf-correction-top">
                                            <span class="tf-correction-name">{{ $corr->student?->name ?? 'Student' }}</span>
                                            <span class="tf-code-pill">{{ $corrCode }}</span>
                                        </div>
                                        <div class="tf-correction-meta">
                                            <span>{{ $corrStatus }}</span>
                                            @if($corrReason !== '')
                                                <span aria-hidden="true">&middot;</span>
                                                <span>{{ \Illuminate\Support\Str::limit($corrReason, 38) }}</span>
                                            @endif
                                            @if($corrDate !== '')
                                                <span aria-hidden="true">&middot;</span>
                                                <span class="tf-mono">{{ $corrDate }}</span>
                                            @endif
                                        </div>
                                    </div>
                                    <i class="bi bi-chevron-right tf-row-chevron" aria-hidden="true"></i>
                                </a>
                            @endforeach
                        </div>
                    @endif

                    @if($pendingAssistantVal > 0 && $pendingAssistantCode)
                        <a href="{{ route('teacher.classroom.assistant-attendance.index', $pendingAssistantCode) }}" class="tf-assistant-alert-row">
                            <div>
                                <div class="tf-assistant-alert-title">{{ $pendingAssistantVal }} Student Assistant {{ \Illuminate\Support\Str::plural('Report', $pendingAssistantVal) }}</div>
                                <div class="tf-assistant-alert-sub">Pending your confirmation in {{ $pendingAssistantCode }}</div>
                            </div>
                            <span class="tf-link-accent">Open &rarr;</span>
                        </a>
                    @endif
                @endif
            </section>

            {{-- 6F. Upcoming Events, Meetings & Holidays --}}
            <section class="tf-card tf-rail-card" aria-labelledby="upcomingCalendarHeading">
                <div class="tf-rail-head">
                    <h2 id="upcomingCalendarHeading" class="tf-rail-title">Upcoming Events &amp; Meetings</h2>
                    <a href="{{ route('teacher.calendar') }}" class="tf-link-accent">Calendar &rarr;</a>
                </div>
                <div class="tf-cal-list">
                    @forelse($upcomingEventsList as $calEvt)
                        @php
                            $evtCarbon = $calEvt->date instanceof \DateTimeInterface
                                ? \Carbon\Carbon::instance($calEvt->date)->timezone('Asia/Manila')
                                : \Carbon\Carbon::parse($calEvt->date, 'Asia/Manila');
                            $evtMetaParts = array_filter([
                                $calEvt->type_label ?? null,
                                $calEvt->start_time ?? null,
                                $calEvt->subject_code ?? null,
                                !empty($calEvt->location) ? $calEvt->location : null,
                            ]);
                            $evtSub = !empty($evtMetaParts)
                                ? implode(' · ', $evtMetaParts)
                                : ($calEvt->description ?: 'Campus Event');
                            $evtTypeTone = match ((string) ($calEvt->type ?? '')) {
                                'holiday' => 'teal',
                                'exam' => 'danger',
                                'meeting' => 'amber',
                                default => 'muted',
                            };
                        @endphp
                        <a href="{{ route('teacher.calendar') }}" class="tf-cal-row">
                            <div class="tf-cal-date-box" aria-hidden="true">
                                <span class="tf-cal-month">{{ strtoupper($evtCarbon->format('M')) }}</span>
                                <span class="tf-cal-day tf-mono">{{ $evtCarbon->format('j') }}</span>
                            </div>
                            <div class="tf-cal-copy">
                                <div class="tf-cal-name-row">
                                    <span class="tf-cal-name">{{ $calEvt->name }}</span>
                                    <span class="tf-mini-badge is-{{ $evtTypeTone }}">{{ $calEvt->type_label }}</span>
                                </div>
                                <div class="tf-cal-sub">{{ \Illuminate\Support\Str::limit($evtSub, 56) }}</div>
                            </div>
                        </a>
                    @empty
                        <div class="tf-cal-empty">No upcoming meetings, exams, or school holidays in the next 30 days.</div>
                    @endforelse
                </div>
            </section>

            {{-- 6G. Campus & Faculty Announcements --}}
            @if($announcementsList->isNotEmpty())
                <section class="tf-card tf-rail-card" aria-labelledby="announcementsHeading">
                    <div class="tf-rail-head">
                        <h2 id="announcementsHeading" class="tf-rail-title">Announcements</h2>
                        <a href="{{ route('teacher.notifications') }}" class="tf-link-accent">Updates &rarr;</a>
                    </div>
                    <div class="tf-announce-list">
                        @foreach($announcementsList as $ann)
                            @php
                                $audLabel = match ((string) ($ann->target_audience ?? 'All')) {
                                    'Teacher' => 'Faculty',
                                    'Department' => 'Dept',
                                    'Subject' => $subjectsCollection->firstWhere('id', (int) ($ann->target_id ?? 0))?->code ?? 'Class',
                                    default => 'Campus',
                                };
                            @endphp
                            <article class="tf-announce-item">
                                <div class="tf-announce-top">
                                    <span class="tf-announce-title">{{ $ann->title }}</span>
                                    <span class="tf-mini-badge is-muted">{{ $audLabel }}</span>
                                </div>
                                @if(!empty($ann->content))
                                    <p class="tf-announce-body">{{ \Illuminate\Support\Str::limit(strip_tags((string) $ann->content), 115) }}</p>
                                @endif
                                <div class="tf-announce-meta">
                                    <span>{{ $ann->author?->name ?? 'Administration' }}</span>
                                    <span aria-hidden="true">&middot;</span>
                                    <span>{{ $ann->created_at?->diffForHumans() }}</span>
                                </div>
                            </article>
                        @endforeach
                    </div>
                </section>
            @endif
        </aside>
    </div>
</div>
@endsection

@section('scripts')
<script @cspNonce>
// Real-time campus clock (paused when tab is backgrounded)
(function () {
    const clockEl = document.getElementById('teacherClock');
    if (!clockEl) return;
    function tick() {
        if (document.hidden) return;
        const now = new Date();
        let h = now.getHours(), m = now.getMinutes();
        const ampm = h >= 12 ? 'PM' : 'AM';
        h = h % 12 || 12;
        clockEl.textContent = h + ':' + (m < 10 ? '0' : '') + m + ' ' + ampm;
    }
    setInterval(tick, 1000);
    document.addEventListener('visibilitychange', () => { if (!document.hidden) tick(); });
    tick();
})();

// Live QR session countdown timers
(function () {
    const nodes = document.querySelectorAll('[data-qr-countdown-ms]');
    if (!nodes.length) return;
    function renderCountdowns() {
        if (document.hidden) return;
        const nowMs = Date.now();
        nodes.forEach((el) => {
            const endsMs = Number(el.dataset.qrCountdownMs || 0);
            const endsLabel = (el.dataset.endsLabel || '').trim();
            const diffSec = Math.max(0, Math.floor((endsMs - nowMs) / 1000));
            if (diffSec <= 0) {
                el.textContent = endsLabel ? `Closing soon (ended ${endsLabel})` : 'Closing soon';
                return;
            }
            const h = Math.floor(diffSec / 3600);
            const m = Math.floor((diffSec % 3600) / 60);
            const s = diffSec % 60;
            const remain = h > 0 ? `${h}h ${m}m` : `${m}:${s < 10 ? '0' : ''}${s}`;
            el.textContent = endsLabel
                ? `Closes in ${remain} (ends ${endsLabel})`
                : `Closes in ${remain}`;
        });
    }
    renderCountdowns();
    setInterval(renderCountdowns, 1000);
    document.addEventListener('visibilitychange', () => { if (!document.hidden) renderCountdowns(); });
})();

// Teaching Schedule filter tabs (Today / Upcoming / All) with keyboard arrow navigation
(function () {
    const tabs = Array.from(document.querySelectorAll('[data-sched-tab]'));
    const tabButtons = tabs.filter((el) => el.getAttribute('role') === 'tab');
    const rows = document.querySelectorAll('#dashScheduleRows [data-sched-group]');
    const emptyEl = document.getElementById('dashScheduleEmpty');
    if (!tabs.length || !rows.length) return;

    function applyTab(target) {
        tabButtons.forEach((btn) => {
            const active = btn.dataset.schedTab === target;
            btn.classList.toggle('is-active', active);
            btn.setAttribute('aria-selected', active ? 'true' : 'false');
        });
        let visibleCount = 0;
        rows.forEach((row) => {
            const match = target === 'all' || row.dataset.schedGroup === target;
            row.hidden = !match;
            if (match) visibleCount++;
        });
        if (emptyEl) emptyEl.hidden = visibleCount > 0;
    }

    tabs.forEach((btn) => {
        btn.addEventListener('click', () => applyTab(btn.dataset.schedTab));
    });

    tabButtons.forEach((btn, idx) => {
        btn.addEventListener('keydown', (e) => {
            if (e.key !== 'ArrowRight' && e.key !== 'ArrowLeft') return;
            e.preventDefault();
            const nextIdx = (idx + (e.key === 'ArrowRight' ? 1 : -1) + tabButtons.length) % tabButtons.length;
            tabButtons[nextIdx].focus();
            applyTab(tabButtons[nextIdx].dataset.schedTab);
        });
    });
})();

// Attendance Overview tabs (7-Day Trend / By Class) + interactive day breakdown inspector
(function () {
    const tabBtns = Array.from(document.querySelectorAll('[data-analytics-tab]'));
    const panels = Array.from(document.querySelectorAll('[data-analytics-panel]'));
    if (tabBtns.length && panels.length) {
        function selectPanel(target) {
            tabBtns.forEach((btn) => {
                const active = btn.dataset.analyticsTab === target;
                btn.classList.toggle('is-active', active);
                btn.setAttribute('aria-selected', active ? 'true' : 'false');
            });
            panels.forEach((panel) => {
                panel.hidden = panel.dataset.analyticsPanel !== target;
            });
        }
        tabBtns.forEach((btn, idx) => {
            btn.addEventListener('click', () => selectPanel(btn.dataset.analyticsTab));
            btn.addEventListener('keydown', (e) => {
                if (e.key !== 'ArrowRight' && e.key !== 'ArrowLeft') return;
                e.preventDefault();
                const nextIdx = (idx + (e.key === 'ArrowRight' ? 1 : -1) + tabBtns.length) % tabBtns.length;
                tabBtns[nextIdx].focus();
                selectPanel(tabBtns[nextIdx].dataset.analyticsTab);
            });
        });
    }

    const dayBtns = Array.from(document.querySelectorAll('[data-trend-day]'));
    const inspector = document.getElementById('trendDayInspector');
    if (dayBtns.length && inspector) {
        function showDay(btn) {
            dayBtns.forEach((b) => {
                const active = b === btn;
                b.classList.toggle('is-selected', active);
                b.setAttribute('aria-pressed', active ? 'true' : 'false');
            });
            const label = btn.dataset.dateLabel || '';
            const rate = btn.dataset.rate || 'No logs';
            const p = btn.dataset.present || '0';
            const l = btn.dataset.late || '0';
            const ex = btn.dataset.excused || '0';
            const a = btn.dataset.absent || '0';
            inspector.textContent = '';
            const strong = document.createElement('strong');
            strong.textContent = label;
            const sep1 = document.createElement('span');
            sep1.setAttribute('aria-hidden', 'true');
            sep1.textContent = ' · ';
            const rateSpan = document.createElement('span');
            rateSpan.className = 'tf-mono';
            rateSpan.textContent = rate;
            const sep2 = document.createElement('span');
            sep2.setAttribute('aria-hidden', 'true');
            sep2.textContent = ' · ';
            const detail = document.createElement('span');
            detail.textContent = `${p} present, ${l} late, ${ex} excused, ${a} absent`;
            inspector.append(strong, sep1, rateSpan, sep2, detail);
        }
        dayBtns.forEach((btn) => btn.addEventListener('click', () => showDay(btn)));
    }
})();

// Guard inline Dashboard excuse Approve / Decline forms via AJAX (endpoints return JSON)
(function () {
    const csrfToken = document.querySelector('meta[name="csrf-token"]')?.content || '';

    document.querySelectorAll('[data-dash-excuse-form]').forEach((form) => {
        form.addEventListener('submit', async (e) => {
            e.preventDefault();
            if (form.dataset.submitting === 'true') return;

            const mode = form.getAttribute('data-dash-excuse-form');
            const student = form.getAttribute('data-student-name') || 'this student';
            const subject = form.getAttribute('data-subject-code') || 'this class';
            const btn = form.querySelector('button[type="submit"]');
            const isDecline = mode === 'decline';

            if (typeof window.tfConfirm === 'function') {
                const res = await window.tfConfirm({
                    title: isDecline ? 'Decline Excuse Submission' : 'Approve Excuse Submission',
                    subtitle: `${student} · ${subject}`,
                    message: isDecline
                        ? 'Declining will keep this absence unexcused. Provide a brief reason so the student knows why.'
                        : 'Approving will mark this student’s absence as excused.',
                    confirmText: isDecline ? 'Decline Excuse' : 'Approve Excuse',
                    tone: isDecline ? 'danger' : 'approve',
                    showNote: isDecline,
                    requireNote: isDecline,
                    noteLabel: 'Reason for Declining *',
                    notePlaceholder: 'Explain why this excuse cannot be approved...',
                });
                if (!res.confirmed) return;
                const noteField = form.querySelector('input[name="admin_notes"]');
                if (noteField) noteField.value = res.note;
            } else if (isDecline) {
                const noteField = form.querySelector('input[name="admin_notes"]');
                if (noteField && !noteField.value.trim()) {
                    window.location.href = '{{ route('teacher.excuse.reviews') }}';
                    return;
                }
            }

            form.dataset.submitting = 'true';
            if (btn) btn.disabled = true;

            try {
                const response = await fetch(form.action, {
                    method: 'POST',
                    headers: {
                        'Accept': 'application/json',
                        'X-Requested-With': 'XMLHttpRequest',
                        ...(csrfToken ? { 'X-CSRF-TOKEN': csrfToken } : {}),
                    },
                    body: new FormData(form),
                    credentials: 'same-origin',
                });
                const data = await response.json().catch(() => ({}));
                if (response.ok && data.success !== false) {
                    if (typeof window.showToast === 'function') {
                        window.showToast(data.message || (isDecline ? 'Excuse declined.' : 'Excuse approved.'), 'success', 2600);
                    }
                    const card = form.closest('.tf-excuse-item');
                    if (card) card.style.opacity = '0.45';
                    setTimeout(() => window.location.reload(), 450);
                } else {
                    if (typeof window.showToast === 'function') {
                        window.showToast(data.message || 'Unable to process excuse right now. Please try again.', 'error', 4000);
                    }
                    form.dataset.submitting = 'false';
                    if (btn) btn.disabled = false;
                }
            } catch {
                if (typeof window.showToast === 'function') {
                    window.showToast('Network error while updating excuse. Please retry.', 'error', 4000);
                }
                form.dataset.submitting = 'false';
                if (btn) btn.disabled = false;
            }
        });
    });
})();

// Peer verification events update this dashboard without a page reload.
(function subscribeToPeerAttendance() {
    const hasReverbKey = Boolean(document.querySelector('meta[name="reverb-app-key"]')?.content?.trim());
    if (!hasReverbKey) return;

    let attempts = 0;
    const status = document.getElementById('peerLiveConnection');
    const connectionResolved = document.getElementById('peerLiveConnectionResolved');
    const seen = new Set();
    function setBannerMessage(bannerEl, message) {
        if (!bannerEl) return;
        const messageEl = bannerEl.querySelector('[data-banner-message]') || bannerEl;
        messageEl.textContent = message || '';
    }
    function setConnectionMessage(message) {
        if (!status) return;
        setBannerMessage(status, message);
        status.hidden = !message;
        if (message) connectionResolved?.removeAttribute('data-alert-resolved');
        else connectionResolved?.setAttribute('data-alert-resolved', status.dataset.alertKey);
    }
    function connectionMessageFor(state) {
        if (state === 'connected') return '';
        if (state === 'initialized' || state === 'connecting') return 'Connecting to live attendance updates…';
        if (state === 'unavailable' || state === 'failed') {
            return 'Live updates are unavailable. Attendance data is saved; refresh after the live service reconnects.';
        }
        return 'Live updates are disconnected. Attendance data is saved while the connection recovers.';
    }
    function connect() {
        const echo = window.teacherEcho || window.Echo;
        if (!echo) {
            setConnectionMessage(connectionMessageFor('connecting'));
            if (++attempts < 20) setTimeout(connect, 500);
            else setConnectionMessage(connectionMessageFor('unavailable'));
            return;
        }
        try {
            echo.private('teacher-dashboard.{{ Auth::id() }}').listen('.attendance.peer.verified', payload => {
                if (!payload || !Number.isSafeInteger(Number(payload.attendance_id)) || seen.has(payload.attendance_id)) return;
                seen.add(payload.attendance_id);
                const notice = document.getElementById('peerLiveNotice');
                if (notice) {
                    notice.dataset.alertVersion = payload.attendance_id;
                    setBannerMessage(notice, `${payload.student_name} checked in by Peer Biometric for ${payload.subject_code}. Vouched by ${payload.voucher_student_name}.`);
                    notice.hidden = false;
                }
            });
            const connection = echo.connector?.pusher?.connection;
            connection?.bind('state_change', state => setConnectionMessage(connectionMessageFor(state.current)));
            setConnectionMessage(connectionMessageFor(connection?.state || 'unavailable'));
        } catch {
            setConnectionMessage(connectionMessageFor('unavailable'));
        }
    }
    connect();
})();
</script>
@endsection
