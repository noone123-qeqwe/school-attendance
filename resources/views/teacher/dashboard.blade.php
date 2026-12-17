@extends('layouts.app')
@section('page-title', 'Dashboard')

@push('styles')
<link rel="stylesheet" href="{{ asset('css/teacher-overview.css') }}">
@endpush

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
    $overallRateDisplay = $hasOverallRate ? number_format($overallRateVal, 1) . '%' : '&mdash;';
    $overallTone = !$hasOverallRate
        ? 'muted'
        : ($overallRateVal >= 80 ? 'emerald' : ($overallRateVal >= 65 ? 'amber' : 'danger'));
    $overallBadgeLabel = !$hasOverallRate
        ? 'No data'
        : ($overallRateVal >= 80 ? 'Healthy' : ($overallRateVal >= 65 ? 'Caution' : 'Low'));
    $trendDelta = $attendanceTrendDelta ?? null;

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

    $announcementsList = collect($announcements ?? []);
    $upcomingEventsList = collect($upcomingEvents ?? []);

    $pendingRoute = ($pendingExcusesVal === 0 && $pendingCorrectionsVal > 0)
        ? route('teacher.corrections')
        : route('teacher.excuse.reviews');

    // 7-day micro-sparkline geometry for Attendance Rate KPI
    $weeklyTrendList = collect($weeklyTrend ?? []);
    $recordedTrendDays = $weeklyTrendList->filter(fn ($d) => (int) ($d['recorded'] ?? 0) > 0 && ($d['rate'] ?? null) !== null)->values();
    $recordedTrendCount = $recordedTrendDays->count();
    $sparkPolyline = '';
    $sparkAreaPath = '';
    $sparkLastX = null;
    $sparkLastY = null;
    if ($recordedTrendCount >= 2) {
        $pts = [];
        $nPts = $recordedTrendCount;
        foreach ($recordedTrendDays as $idx => $dayPt) {
            $px = round(4 + ($idx / ($nPts - 1)) * 70, 1);
            $rateClamped = max(0, min(100, (int) $dayPt['rate']));
            $py = round(22 - ($rateClamped / 100) * 18, 1);
            $pts[] = ['x' => $px, 'y' => $py];
        }
        $sparkPolyline = implode(' ', array_map(fn ($p) => $p['x'] . ',' . $p['y'], $pts));
        $firstPt = $pts[0];
        $lastPt = $pts[$nPts - 1];
        $sparkLastX = $lastPt['x'];
        $sparkLastY = $lastPt['y'];
        $sparkAreaPath = 'M ' . $firstPt['x'] . ',24 ' . implode(' ', array_map(fn ($p) => 'L ' . $p['x'] . ',' . $p['y'], $pts)) . ' L ' . $lastPt['x'] . ',24 Z';
    }

    // Hero status dot tone
    $heroDotTone = $activeSessionsList->isNotEmpty()
        ? 'live'
        : (($needsAttendanceTodayVal > 0 || $criticalConcernsVal > 0)
            ? 'amber'
            : (!empty($todayHoliday) ? 'teal' : 'calm'));

    // Focus / Up Next spotlight resolution (zero extra SQL queries)
    $firstLiveSession = $activeSessionsList->first();
    $firstLiveRow = $firstLiveSession
        ? $orderedAllRowsList->first(fn ($r) => $r->subject->code === $firstLiveSession->subject_code)
        : null;
    $firstNowRow = $todayRowsList->first(fn ($r) => $r->stateKey === 'needs_attendance_now');
    $firstUpcomingTodayRow = $todayRowsList->first(fn ($r) => $r->stateKey === 'upcoming_today');
    $firstMissedRow = $todayRowsList->first(fn ($r) => $r->stateKey === 'missed_roll');
    $firstScheduledTodayRow = $todayRowsList->first(fn ($r) => $r->stateKey === 'scheduled_today');
    $firstUpcomingWeekRow = $upcomingRowsList->first();
    $firstAnyRow = $orderedAllRowsList->first();

    $focusMode = null;
    $focusTone = 'brand';
    $focusRow = null;
    $focusSession = null;
    $nextUpcomingRow = null;

    if ($totalClassesCountVal > 0) {
        if ($firstLiveSession !== null) {
            $focusMode = 'live';
            $focusTone = 'live';
            $focusSession = $firstLiveSession;
            $focusRow = $firstLiveRow;
        } elseif (!empty($todayHoliday)) {
            $focusMode = 'holiday';
            $focusTone = 'teal';
            $focusRow = $firstUpcomingWeekRow ?? $todayRowsList->first() ?? $firstAnyRow;
        } elseif ($firstNowRow !== null) {
            $focusMode = 'now';
            $focusTone = 'amber';
            $focusRow = $firstNowRow;
        } elseif ($firstUpcomingTodayRow !== null) {
            $focusMode = 'next_today';
            $focusTone = 'brand';
            $focusRow = $firstUpcomingTodayRow;
        } elseif ($firstMissedRow !== null) {
            $focusMode = 'missed';
            $focusTone = 'danger';
            $focusRow = $firstMissedRow;
        } elseif ($todayCountVal > 0 && $recordedTodayCountVal >= $todayCountVal) {
            $focusMode = 'done_today';
            $focusTone = 'emerald';
            $focusRow = $todayRowsList->first();
            $nextUpcomingRow = $firstUpcomingWeekRow;
        } elseif ($firstScheduledTodayRow !== null) {
            $focusMode = 'next_today';
            $focusTone = 'brand';
            $focusRow = $firstScheduledTodayRow;
        } elseif ($firstUpcomingWeekRow !== null) {
            $focusMode = 'next_week';
            $focusTone = 'brand';
            $focusRow = $firstUpcomingWeekRow;
        } elseif ($firstAnyRow !== null) {
            $focusMode = 'assigned';
            $focusTone = 'brand';
            $focusRow = $firstAnyRow;
        }
    }

    $extraLiveSessions = $activeSessionsList->slice(1)->values();
    $scheduleCap = 8;
    $defaultVisibleRowCount = $defaultScheduleTab === 'today' ? $todayCountVal : $totalClassesCountVal;
    $hasInitialScheduleOverflow = $defaultVisibleRowCount > $scheduleCap;
    $initialScheduleOverflowCount = max(0, $defaultVisibleRowCount - $scheduleCap);
    $showBothReviewTabs = $pendingExcuseList->isNotEmpty() && $pendingCorrectionList->isNotEmpty();
    $hasAnnouncements = $announcementsList->isNotEmpty();
    $defaultUpdatesTab = ($upcomingEventsList->isEmpty() && $hasAnnouncements) ? 'announcements' : 'events';
@endphp

<div class="tf-dash-stack" data-teacher-name="{{ $teacherUser->name }}">
    {{-- ── 1. Faculty Greeting & Command Bar ─────────────────────────────── --}}
    <header class="tf-hero tf-dash-greeting" aria-label="Faculty overview">
        <div class="tf-dash-greeting-copy">
            @if(!($isViewingToday ?? true))
                <div class="tf-dash-greeting-eyebrow">
                    <span class="tf-mini-badge is-amber">Viewing {{ $targetCarbon->format('M j, Y') }}</span>
                    <a href="{{ route('teacher.dashboard') }}" class="tf-link-accent tf-dash-reset-date">Back to today</a>
                </div>
            @endif
            <h1 class="tf-dash-greeting-title">{{ $greeting ?? 'Welcome' }}, {{ $firstName ?? 'Faculty' }}</h1>
            <p class="tf-dash-greeting-sub">
                <span class="tf-status-dot is-{{ $heroDotTone }}" aria-hidden="true"></span>
                <span>{{ $heroStatusLine ?? '' }}</span>
            </p>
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

    {{-- ── 3. Conditional Holiday Banner ──────────────────────────────────── --}}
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

    {{-- ── 4. Executive Bento Overview (Focus Tile + 2x2 KPI Grid) ────────── --}}
    <div class="tf-bento-top {{ $focusMode === null ? 'is-no-focus' : '' }}">
        @if($focusMode !== null)
            @php
                $focusCode = $focusSession?->subject_code ?? $focusRow?->subject?->code;
                $focusName = $focusSession?->subject_name ?? $focusRow?->subject?->name ?? 'Assigned Classes';
                $focusSec = $focusSession?->section ?? trim((string) ($focusRow?->subject?->section ?? ''));
                $focusRoster = $focusSession?->roster_count ?? ($focusRow?->rosterCount ?? 0);
                $focusLiveDenom = $focusSession ? max($focusSession->checked_in_count, $focusSession->roster_count) : 0;
                $focusLivePct = ($focusSession && $focusLiveDenom > 0)
                    ? min(100, (int) round(($focusSession->checked_in_count / $focusLiveDenom) * 100))
                    : 0;
                $focusAvgRate = $focusRow?->avgRate;
                $focusAvgTone = $focusAvgRate === null
                    ? 'muted'
                    : ($focusAvgRate >= 80 ? 'emerald' : ($focusAvgRate >= 65 ? 'amber' : 'danger'));

                $focusKicker = match ($focusMode) {
                    'live' => 'LIVE QR',
                    'holiday' => 'Holiday Schedule',
                    'now' => 'In Progress',
                    'missed' => 'Action Needed',
                    'done_today' => 'Today Complete',
                    'next_today' => 'Up Next Today',
                    'next_week' => 'Next Class',
                    default => 'Assigned Class',
                };

                $focusHint = match ($focusMode) {
                    'holiday' => $focusRow?->nextTimeLabel ? ('Next: ' . e($focusRow->nextTimeLabel)) : 'No regular classes today',
                    'now' => 'Happening now',
                    'missed' => 'Today &middot; Unrecorded',
                    'done_today' => $recordedTodayCountVal . '/' . $todayCountVal . ' recorded',
                    'next_today' => 'Today',
                    'next_week' => $focusRow?->nextTimeLabel ? e($focusRow->nextTimeLabel) : 'Upcoming',
                    'assigned' => $focusRow?->daysLabel ? e($focusRow->daysLabel) : 'Flexible',
                    default => '',
                };
            @endphp
            <section class="tf-card tf-focus-tile is-{{ $focusTone }}" aria-label="Right now teaching spotlight">
                <div class="tf-focus-head">
                    <span class="tf-mini-badge {{ $focusMode === 'live' ? 'is-live' : ($focusTone === 'amber' ? 'is-amber' : ($focusTone === 'danger' ? 'is-danger' : ($focusTone === 'emerald' ? 'is-emerald' : ($focusTone === 'teal' ? 'is-teal' : 'is-muted')))) }}">
                        @if($focusMode === 'live')
                            <span class="tf-pulse-dot" aria-hidden="true"></span>
                        @endif
                        {{ $focusKicker }}
                    </span>
                    @if($focusMode === 'live' && $focusSession?->ends_at_ms)
                        <span class="tf-focus-hint tf-mono"
                              data-qr-countdown-ms="{{ $focusSession->ends_at_ms }}"
                              data-ends-label="{{ $focusSession->ends_at_formatted }}">
                            Active until {{ $focusSession->ends_at_formatted }}
                        </span>
                    @elseif($focusHint !== '')
                        <span class="tf-focus-hint tf-mono">{!! $focusHint !!}</span>
                    @endif
                </div>

                <div class="tf-focus-body">
                    @if($focusMode === 'done_today')
                        <div class="tf-focus-tags">
                            <span class="tf-mini-badge is-emerald tf-mono">{{ $recordedTodayCountVal }}/{{ $todayCountVal }} done</span>
                            @if($nextUpcomingRow)
                                <span class="tf-focus-meta-chip tf-mono">Next: {{ $nextUpcomingRow->subject->code }} &middot; {{ $nextUpcomingRow->nextTimeLabel }}</span>
                            @endif
                        </div>
                        <h2 class="tf-focus-title">All classes recorded for today</h2>
                        <div class="tf-focus-meta">
                            @if($nextUpcomingRow)
                                <span>Up next: {{ $nextUpcomingRow->subject->name }}</span>
                                <span aria-hidden="true">&middot;</span>
                                <span>{{ $nextUpcomingRow->room }}</span>
                            @else
                                <span>All {{ $todayCountVal }} scheduled {{ \Illuminate\Support\Str::plural('session', $todayCountVal) }} completed</span>
                                <span aria-hidden="true">&middot;</span>
                                <span>{{ $totalStudentsVal }} {{ \Illuminate\Support\Str::plural('student', $totalStudentsVal) }}</span>
                            @endif
                        </div>
                    @else
                        <div class="tf-focus-tags">
                            @if($focusCode)
                                <span class="tf-code-pill">{{ $focusCode }}</span>
                            @endif
                            @if($focusSec !== '')
                                <span class="tf-focus-sec">Sec {{ $focusSec }}</span>
                            @endif
                            @if($focusAvgRate !== null)
                                <span class="tf-focus-rate is-{{ $focusAvgTone }} tf-mono">{{ $focusAvgRate }}% avg</span>
                            @endif
                        </div>
                        <h2 class="tf-focus-title">
                            @if($focusCode)
                                <a href="{{ route('teacher.classroom.show', $focusCode) }}" class="tf-focus-title-link">{{ $focusName }}</a>
                            @else
                                {{ $focusName }}
                            @endif
                        </h2>
                        <div class="tf-focus-meta">
                            @if($focusRow)
                                <span>{{ $focusRow->room }}</span>
                                <span aria-hidden="true">&middot;</span>
                            @endif
                            <span>{{ $focusRoster }} {{ \Illuminate\Support\Str::plural('student', $focusRoster) }}</span>
                            @if($focusRow && !empty($focusRow->timeWindow))
                                <span aria-hidden="true">&middot;</span>
                                <span class="tf-mono">{{ $focusRow->timeWindow }}</span>
                            @endif
                        </div>

                        @if($focusMode === 'live' && $focusSession)
                            <div class="tf-focus-live-meter">
                                <div class="tf-focus-live-bar">
                                    <div class="tf-focus-live-bar-fill" style="width: {{ $focusLivePct }}%;"></div>
                                </div>
                                <div class="tf-focus-live-stats tf-mono">
                                    <strong>{{ $focusSession->checked_in_count }}</strong>@if($focusLiveDenom > 0) / {{ $focusLiveDenom }}@endif checked in
                                </div>
                            </div>
                        @endif
                    @endif
                </div>

                <div class="tf-focus-foot">
                    @if($focusMode === 'live' && $focusSession)
                        <a href="{{ route('teacher.qr', $focusSession->subject_code) }}" class="tf-btn tf-btn-emerald tf-btn-sm">Manage QR &rarr;</a>
                        <a href="{{ route('teacher.classroom.show', ['subjectCode' => $focusSession->subject_code, 'tab' => 'records', 'date' => $targetDateStr]) }}" class="tf-btn tf-btn-ghost tf-btn-sm">Records</a>
                    @elseif($focusMode === 'holiday')
                        <a href="{{ route('teacher.calendar') }}" class="tf-btn tf-btn-ghost tf-btn-sm">View Calendar</a>
                        @if($focusCode)
                            <a href="{{ route('teacher.classroom.show', $focusCode) }}" class="tf-link-accent tf-focus-text-link">Next class &rarr;</a>
                        @endif
                    @elseif($focusMode === 'done_today')
                        <a href="{{ route('teacher.reports') }}" class="tf-btn tf-btn-ghost tf-btn-sm">View Reports &rarr;</a>
                        @if($nextUpcomingRow)
                            <a href="{{ route('teacher.classroom.show', $nextUpcomingRow->subject->code) }}" class="tf-link-accent tf-focus-text-link">Prepare {{ $nextUpcomingRow->subject->code }}</a>
                        @endif
                    @elseif($focusMode === 'missed' && $focusCode)
                        <a href="{{ route('teacher.classroom.show', ['subjectCode' => $focusCode, 'tab' => 'records', 'date' => $targetDateStr]) }}"
                           class="tf-btn tf-btn-danger-outline tf-btn-sm">Record Roll</a>
                        <a href="{{ route('teacher.qr', $focusCode) }}" class="tf-btn tf-btn-ghost tf-btn-sm">Launch QR</a>
                    @elseif($focusCode)
                        <a href="{{ route('teacher.qr', $focusCode) }}"
                           class="tf-btn {{ $focusMode === 'now' ? 'tf-btn-primary' : 'tf-btn-ghost' }} tf-btn-sm">
                            {{ $focusMode === 'now' ? 'Start QR Session' : 'Launch QR' }}
                        </a>
                        <a href="{{ route('teacher.classroom.show', ['subjectCode' => $focusCode, 'tab' => 'records', 'date' => $targetDateStr]) }}" class="tf-btn tf-btn-ghost tf-btn-sm">Records</a>
                    @endif
                </div>
            </section>
        @endif

        <section class="tf-kpi-strip" aria-label="Faculty summary metrics">
            {{-- KPI 1: Today's Sessions --}}
            <a href="{{ route('teacher.classroom.index') }}" class="tf-kpi-card {{ $activeSessionsList->isNotEmpty() ? 'is-accent-emerald' : ($needsAttendanceTodayVal > 0 ? 'is-accent-amber' : '') }}">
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
                    <div class="tf-kpi-progress-fill {{ ($todayCountVal > 0 && $recordedTodayCountVal >= $todayCountVal) || $activeSessionsList->isNotEmpty() ? 'is-emerald' : ($needsAttendanceTodayVal > 0 ? 'is-amber' : '') }}"
                         style="width: {{ $todayProgressPctVal }}%;"></div>
                </div>
                <div class="tf-kpi-card-foot">
                    @if(!empty($todayHoliday))
                        <span>{{ $totalClassesCountVal }} {{ \Illuminate\Support\Str::plural('class', $totalClassesCountVal) }} assigned</span>
                    @elseif($todayCountVal > 0)
                        @if($needsAttendanceTodayVal > 0)
                            <span>{{ $needsAttendanceTodayVal }} unrecorded</span>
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

            {{-- KPI 2: Attendance Rate + Inline 7-Day Sparkline --}}
            <a href="{{ route('teacher.reports') }}" class="tf-kpi-card">
                <div class="tf-kpi-card-top">
                    <span class="tf-kpi-card-label">Attendance Rate</span>
                    <span class="tf-kpi-badge is-{{ $overallTone }}">{{ $overallBadgeLabel }}</span>
                </div>
                <div class="tf-kpi-rate-row">
                    <div class="tf-kpi-card-value tf-mono is-{{ $overallTone }}">{!! $overallRateDisplay !!}</div>
                    @if($recordedTrendCount >= 2)
                        <svg class="tf-kpi-spark is-{{ $overallTone }}" viewBox="0 0 78 26" aria-hidden="true" focusable="false">
                            <defs>
                                <linearGradient id="tfSparkGrad" x1="0" y1="0" x2="0" y2="1">
                                    <stop offset="0%" stop-color="currentColor" stop-opacity="0.26"/>
                                    <stop offset="100%" stop-color="currentColor" stop-opacity="0"/>
                                </linearGradient>
                            </defs>
                            <line x1="2" y1="24" x2="76" y2="24" stroke="rgba(219, 207, 207, 0.12)" stroke-width="1"/>
                            <path d="{{ $sparkAreaPath }}" fill="url(#tfSparkGrad)"/>
                            <polyline points="{{ $sparkPolyline }}" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/>
                            <circle cx="{{ $sparkLastX }}" cy="{{ $sparkLastY }}" r="2.3" fill="currentColor"/>
                        </svg>
                    @elseif($recordedTrendCount === 1)
                        <svg class="tf-kpi-spark is-{{ $overallTone }}" viewBox="0 0 78 26" aria-hidden="true" focusable="false">
                            <line x1="2" y1="24" x2="76" y2="24" stroke="rgba(219, 207, 207, 0.12)" stroke-width="1"/>
                            @foreach($weeklyTrendList as $bIdx => $bDay)
                                @php
                                    $bx = 6 + ($bIdx * 10);
                                    $bRate = $bDay['rate'] ?? null;
                                    $bh = $bRate !== null ? max(5, (int) round(($bRate / 100) * 18)) : 3;
                                    $by = 24 - $bh;
                                @endphp
                                <rect x="{{ $bx }}" y="{{ $by }}" width="5" height="{{ $bh }}" rx="2"
                                      fill="{{ $bRate !== null ? 'currentColor' : 'rgba(219, 207, 207, 0.16)' }}"/>
                            @endforeach
                        </svg>
                    @endif
                </div>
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

            {{-- KPI 3: Needs Attention --}}
            <a href="{{ $concernsCountVal > 0 ? '#studentConcernsCard' : ($lowClassesList->isNotEmpty() ? '#classesBelowThresholdCard' : route('teacher.reports')) }}"
               class="tf-kpi-card {{ $criticalConcernsVal > 0 ? 'is-accent-danger' : ($concernsCountVal > 0 || $lowClassesList->isNotEmpty() ? 'is-accent-amber' : '') }}">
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
                <div class="tf-kpi-card-value tf-mono {{ $criticalConcernsVal > 0 ? 'is-danger' : ($concernsCountVal > 0 ? 'is-amber' : '') }}">
                    {{ $concernsCountVal }}<span class="tf-kpi-unit">{{ \Illuminate\Support\Str::plural('student', $concernsCountVal) }}</span>
                </div>
                <div class="tf-kpi-card-foot">
                    @if($lowClassesList->isNotEmpty())
                        <span>{{ $lowClassesList->count() }} {{ \Illuminate\Support\Str::plural('class', $lowClassesList->count()) }} &lt; 80%</span>
                        <span aria-hidden="true">&middot;</span>
                        <span class="tf-mono">{{ $lowClassesList->first()['code'] }} ({{ $lowClassesList->first()['overall_rate'] }}%)</span>
                    @elseif($hasOverallRate)
                        <span>All classes &ge; 80% avg</span>
                    @else
                        <span>No attendance logs yet</span>
                    @endif
                </div>
            </a>

            {{-- KPI 4: Pending Reviews --}}
            <a href="{{ $pendingRoute }}" id="kpiExcusesBtn" class="tf-kpi-card {{ $totalPendingVal > 0 ? 'is-accent-amber' : '' }}">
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
    </div>

    {{-- Extra Concurrent Active Live QR Sessions Strip (beyond #1 spotlight) --}}
    @if($extraLiveSessions->isNotEmpty())
        <section class="tf-dash-live-strip" aria-label="Additional active QR attendance sessions">
            @foreach($extraLiveSessions as $liveSess)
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

    {{-- ── 5. Asymmetric Main Workspace (Schedule + Low Health | Sticky Priority Rail) --}}
    <div class="tf-dash-grid tf-dash-exec-grid">
        <div class="tf-dash-main">
            {{-- 5A. Teaching Schedule with Timeline Anchor, Search & Cap --}}
            <section class="tf-card tf-schedule-card" aria-labelledby="teacherTodayHeading">
                <div class="tf-sched-header">
                    <div class="tf-sched-header-top">
                        <div class="tf-sched-title-wrap">
                            <h2 id="teacherTodayHeading" class="tf-card-title">Teaching Schedule</h2>
                            @if($totalClassesCountVal > 0)
                                <span class="tf-rail-pill tf-mono">{{ $todayCountVal > 0 ? $todayCountVal . ' today' : $totalClassesCountVal . ' assigned' }}</span>
                            @endif
                        </div>
                        <a href="{{ route('teacher.classroom.index') }}" class="tf-link-accent">All classes &rarr;</a>
                    </div>

                    <div class="tf-sched-controls">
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

                        @if($totalClassesCountVal > 6)
                            <div class="tf-sched-search-wrap">
                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="11" cy="11" r="8"/><path d="m21 21-4.3-4.3"/></svg>
                                <input type="search"
                                       id="dashScheduleSearch"
                                       class="tf-sched-search-input"
                                       placeholder="Filter classes..."
                                       aria-label="Filter classes by code, name, or room"
                                       autocomplete="off">
                            </div>
                        @endif
                    </div>
                </div>

                @if($orderedAllRowsList->isNotEmpty())
                    @php $initialShownIndex = 0; @endphp
                    <div class="tf-schedule-list" id="dashScheduleRows">
                        @foreach($orderedAllRowsList as $row)
                            @php
                                $cls = $row->subject;
                                $rowGroup = $row->isToday ? 'today' : 'upcoming';
                                $matchesInitialTab = ($defaultScheduleTab === 'all') || ($rowGroup === $defaultScheduleTab);
                                $hideInitially = !$matchesInitialTab;
                                $isOverflowInitially = $matchesInitialTab && ($initialShownIndex >= $scheduleCap);
                                if ($matchesInitialTab) {
                                    $initialShownIndex++;
                                }

                                $avgTone = $row->avgRate === null
                                    ? 'muted'
                                    : ($row->avgRate >= 80 ? 'emerald' : ($row->avgRate >= 65 ? 'amber' : 'danger'));

                                $rowModifier = match ($row->stateKey) {
                                    'qr_live' => 'is-live-row',
                                    'needs_attendance_now' => 'is-needs-roll-row',
                                    'missed_roll' => 'is-missed-row',
                                    default => '',
                                };

                                if ($row->isToday) {
                                    $timePrimary = $row->startFormatted ?: 'Today';
                                    $endPart = str_contains($row->timeWindow, '–')
                                        ? trim(\Illuminate\Support\Str::afterLast($row->timeWindow, '–'))
                                        : '';
                                    $timeSecondary = $endPart !== '' ? ('to ' . $endPart) : ($row->timeWindow !== 'Flexible' ? $row->timeWindow : $row->daysLabel);
                                } else {
                                    $timePrimary = $row->nextTimeLabel;
                                    $timeSecondary = $row->daysLabel !== $row->nextTimeLabel ? $row->daysLabel : '';
                                }

                                $searchIndex = strtolower(trim(implode(' ', array_filter([
                                    $cls->code,
                                    $cls->name,
                                    $row->room,
                                    $cls->section ? 'sec ' . $cls->section : '',
                                    $row->daysLabel,
                                ]))));
                            @endphp
                            <div class="tf-schedule-row {{ $rowModifier }}"
                                 data-sched-group="{{ $rowGroup }}"
                                 data-sched-search="{{ $searchIndex }}"
                                 @if($isOverflowInitially) data-sched-overflow="1" @endif
                                 @if($hideInitially || $isOverflowInitially) hidden @endif>
                                <div class="tf-sched-time-col">
                                    <span class="tf-sched-time-primary tf-mono">{{ $timePrimary }}</span>
                                    @if($timeSecondary !== '')
                                        <span class="tf-sched-time-sub">{{ $timeSecondary }}</span>
                                    @endif
                                </div>

                                <div class="tf-schedule-info">
                                    <div class="tf-schedule-top">
                                        <span class="tf-code-pill">{{ $cls->code }}</span>
                                        <a href="{{ route('teacher.classroom.show', $cls->code) }}" class="tf-schedule-name tf-schedule-name-link">{{ $cls->name }}</a>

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
                                        @elseif($row->stateKey === 'needs_attendance_now')
                                            <span class="tf-mini-badge is-amber">In Progress &middot; Record Now</span>
                                        @elseif($row->stateKey === 'missed_roll')
                                            <span class="tf-mini-badge is-danger">Ended &middot; Missing Roll</span>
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
                                        @if($row->avgRate !== null)
                                            <span class="tf-sched-rate is-{{ $avgTone }} tf-mono">{{ $row->avgRate }}% avg</span>
                                        @else
                                            <span class="tf-sched-rate is-muted">No logs</span>
                                        @endif
                                        @if($row->stateKey === 'completed' && $row->todayAbsent > 0)
                                            <span class="sep" aria-hidden="true">&middot;</span>
                                            <span class="tf-sched-absent tf-mono">{{ $row->todayAbsent }} absent</span>
                                        @endif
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
                            <p id="dashScheduleEmptyMsg">No classes scheduled in this view.</p>
                            <button type="button" class="tf-link-accent tf-btn-link" id="dashScheduleEmptyAction" data-sched-tab="all">Show all {{ $totalClassesCountVal }} classes</button>
                        </div>
                    </div>

                    <div class="tf-sched-overflow-bar" id="dashScheduleOverflow" @if(!$hasInitialScheduleOverflow) hidden @endif>
                        <button type="button"
                                class="tf-link-accent tf-btn-link tf-sched-toggle-btn"
                                id="dashScheduleToggleBtn"
                                aria-expanded="false">
                            Show {{ $initialScheduleOverflowCount }} more {{ \Illuminate\Support\Str::plural('class', $initialScheduleOverflowCount) }}
                        </button>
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

            {{-- 5B. Conditional Classes Below 80% Watchlist --}}
            @if($lowClassesList->isNotEmpty())
                <section class="tf-card tf-health-card" id="classesBelowThresholdCard" aria-labelledby="classesBelowThresholdHeading">
                    <div class="tf-rail-head">
                        <div class="d-flex align-items-center gap-2">
                            <h2 id="classesBelowThresholdHeading" class="tf-rail-title">Classes Below 80%</h2>
                            <span class="tf-oc-badge">{{ $lowClassesList->count() }}</span>
                            @if($lowClassesList->count() > 4)
                                <span class="tf-rail-pill">Lowest 4</span>
                            @endif
                        </div>
                        <a href="{{ route('teacher.reports') }}" class="tf-link-accent">Full reports &rarr;</a>
                    </div>
                    <div class="tf-health-grid">
                        @foreach($lowClassesList->take(4) as $lowCls)
                            @php
                                $lowRate = max(0, min(100, (int) $lowCls['overall_rate']));
                                $lowTone = $lowRate < 65 ? 'danger' : 'amber';
                                $lowAbsences = (int) ($lowCls['unexcused_absent'] ?? 0);
                                $lowRoster = (int) ($lowCls['roster_count'] ?? 0);
                                $lowLogs = (int) ($lowCls['recorded_logs'] ?? 0);
                            @endphp
                            <a href="{{ route('teacher.classroom.show', ['subjectCode' => $lowCls['code'], 'tab' => 'records']) }}" class="tf-health-tile is-{{ $lowTone }}">
                                <div class="tf-health-tile-top">
                                    <span class="tf-code-pill">{{ $lowCls['code'] }}</span>
                                    <span class="tf-health-rate is-{{ $lowTone }} tf-mono">{{ $lowRate }}%</span>
                                </div>
                                <div class="tf-health-name">{{ $lowCls['name'] }}</div>
                                <div class="tf-health-bar" aria-hidden="true">
                                    <div class="tf-health-bar-fill is-{{ $lowTone }}" style="width: {{ $lowRate }}%;"></div>
                                    <span class="tf-health-bar-threshold" title="80% target"></span>
                                </div>
                                <div class="tf-health-meta">
                                    <span>{{ $lowAbsences }} {{ \Illuminate\Support\Str::plural('absence', $lowAbsences) }}</span>
                                    <span aria-hidden="true">&middot;</span>
                                    @if($lowRoster === 0 && $lowLogs > 0)
                                        <span>{{ $lowLogs }} {{ \Illuminate\Support\Str::plural('log', $lowLogs) }}</span>
                                    @else
                                        <span>{{ $lowRoster }} {{ \Illuminate\Support\Str::plural('student', $lowRoster) }}</span>
                                    @endif
                                </div>
                            </a>
                        @endforeach
                    </div>
                </section>
            @endif
        </div>

        {{-- STICKY PRIORITY & UPDATES RAIL --}}
        <aside class="tf-dash-rail {{ $totalPendingVal ? 'has-reviews' : '' }}" aria-label="Teaching priorities and updates">
            {{-- 5C. Student Follow-Up --}}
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
                            <span class="tf-oc-badge {{ $criticalConcernsVal > 0 ? 'is-danger' : 'is-amber' }}">{{ $concernsCountVal }}</span>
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
                                $cParts = preg_split('/\s+/', trim((string) ($concern->student_name ?? 'ST'))) ?: ['S'];
                                $cInitials = strtoupper(substr($cParts[0] ?? 'S', 0, 1) . substr($cParts[count($cParts) - 1] ?? ($cParts[0] ?? 'T'), 0, 1));
                            @endphp
                            <a href="{{ $concern->detail_url }}" class="tf-concern-row {{ $concern->severity === 'critical' ? 'is-critical' : '' }}">
                                <span class="tf-concern-avatar is-{{ $cSevTone }}" aria-hidden="true">{{ $cInitials }}</span>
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

            {{-- 5D. Pending Reviews (Excuses, Attendance Corrections & Assistant Reports) --}}
            <section class="tf-card tf-rail-card" id="pendingReviewsCard" aria-labelledby="teacherExcuseQueueHeading">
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
                            <span id="kpiPendingReq" class="tf-oc-badge is-amber">{{ $totalPendingVal }}</span>
                        </div>
                        <a href="{{ $pendingRoute }}" class="tf-link-accent">Review all &rarr;</a>
                    </div>

                    @if($showBothReviewTabs)
                        <div class="tf-seg-bar" role="tablist" aria-label="Filter pending reviews">
                            <button type="button" class="tf-seg-btn is-active" role="tab" aria-selected="true" data-review-tab="all">All</button>
                            <button type="button" class="tf-seg-btn" role="tab" aria-selected="false" data-review-tab="excuses">Excuses ({{ $pendingExcusesVal }})</button>
                            <button type="button" class="tf-seg-btn" role="tab" aria-selected="false" data-review-tab="corrections">Corrections ({{ $pendingCorrectionsVal }})</button>
                        </div>
                    @endif

                    @if($pendingExcuseList->isNotEmpty())
                        <div class="tf-excuse-queue" id="dashExcuseQueue" data-review-panel="excuses">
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
                        <div class="tf-corrections-sublist" data-review-panel="corrections">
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

            {{-- 5E. Upcoming Events & Announcements (Unified Tabbed Updates Card when notices exist) --}}
            @if(!$hasAnnouncements)
                <section class="tf-card tf-rail-card is-quiet" aria-labelledby="upcomingCalendarHeading">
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
            @else
                <section class="tf-card tf-rail-card is-quiet" aria-labelledby="updatesCardHeading">
                    <h2 id="updatesCardHeading" class="visually-hidden">Upcoming Events and Announcements</h2>
                    <div class="tf-rail-head">
                        <div class="tf-seg-inline" role="tablist" aria-label="Upcoming events and notices">
                            <button type="button"
                                    class="tf-seg-tab {{ $defaultUpdatesTab === 'events' ? 'is-active' : '' }}"
                                    role="tab"
                                    id="updatesTabEvents"
                                    aria-selected="{{ $defaultUpdatesTab === 'events' ? 'true' : 'false' }}"
                                    aria-controls="updatesEventsPanel"
                                    data-updates-tab="events">
                                Upcoming ({{ $upcomingEventsList->count() }})
                            </button>
                            <button type="button"
                                    class="tf-seg-tab {{ $defaultUpdatesTab === 'announcements' ? 'is-active' : '' }}"
                                    role="tab"
                                    id="updatesTabNotices"
                                    aria-selected="{{ $defaultUpdatesTab === 'announcements' ? 'true' : 'false' }}"
                                    aria-controls="updatesNoticesPanel"
                                    data-updates-tab="announcements">
                                Notices ({{ $announcementsList->count() }})
                            </button>
                        </div>
                        <a href="{{ route('teacher.calendar') }}"
                           class="tf-link-accent"
                           data-updates-link="events"
                           @if($defaultUpdatesTab !== 'events') hidden @endif>Calendar &rarr;</a>
                        <a href="{{ route('teacher.notifications') }}"
                           class="tf-link-accent"
                           data-updates-link="announcements"
                           @if($defaultUpdatesTab !== 'announcements') hidden @endif>Updates &rarr;</a>
                    </div>

                    <div id="updatesEventsPanel"
                         role="tabpanel"
                         aria-labelledby="updatesTabEvents"
                         data-updates-panel="events"
                         @if($defaultUpdatesTab !== 'events') hidden @endif>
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
                    </div>

                    <div id="updatesNoticesPanel"
                         role="tabpanel"
                         aria-labelledby="updatesTabNotices"
                         data-updates-panel="announcements"
                         @if($defaultUpdatesTab !== 'announcements') hidden @endif>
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
                                        <p class="tf-announce-body">{{ strip_tags((string) $ann->content) }}</p>
                                    @endif
                                    <div class="tf-announce-meta">
                                        <span>{{ $ann->author?->name ?? 'Administration' }}</span>
                                        <span aria-hidden="true">&middot;</span>
                                        <span>{{ ($ann->scheduled_for ?? $ann->created_at)?->diffForHumans() }}</span>
                                    </div>
                                </article>
                            @endforeach
                        </div>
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

// Teaching Schedule filter tabs + inline search + progressive 8-row cap
(function () {
    const CAP = 8;
    const tabButtons = Array.from(document.querySelectorAll('[data-sched-tab][role="tab"]'));
    const rows = Array.from(document.querySelectorAll('#dashScheduleRows [data-sched-group]'));
    const searchInput = document.getElementById('dashScheduleSearch');
    const emptyEl = document.getElementById('dashScheduleEmpty');
    const emptyMsg = document.getElementById('dashScheduleEmptyMsg');
    const emptyAction = document.getElementById('dashScheduleEmptyAction');
    const overflowWrap = document.getElementById('dashScheduleOverflow');
    const toggleBtn = document.getElementById('dashScheduleToggleBtn');
    if (!tabButtons.length || !rows.length) return;

    const initialTabBtn = tabButtons.find((btn) => btn.getAttribute('aria-selected') === 'true') || tabButtons[0];
    let activeTab = initialTabBtn ? initialTabBtn.dataset.schedTab : 'today';
    let isExpanded = false;
    const totalCount = rows.length;

    function syncSchedule() {
        const query = (searchInput ? searchInput.value : '').trim().toLowerCase();
        const isSearching = query !== '';

        tabButtons.forEach((btn) => {
            const active = btn.dataset.schedTab === activeTab;
            btn.classList.toggle('is-active', active);
            btn.setAttribute('aria-selected', active ? 'true' : 'false');
        });

        const matching = rows.filter((row) => {
            const groupMatch = activeTab === 'all' || row.dataset.schedGroup === activeTab;
            if (!groupMatch) return false;
            if (!isSearching) return true;
            return (row.dataset.schedSearch || '').includes(query);
        });

        const matchingSet = new Set(matching);
        const capActive = !isSearching && !isExpanded && matching.length > CAP;
        let shownIdx = 0;

        rows.forEach((row) => {
            if (!matchingSet.has(row)) {
                row.hidden = true;
                row.removeAttribute('data-sched-overflow');
                return;
            }
            const overflowed = capActive && shownIdx >= CAP;
            row.hidden = overflowed;
            if (overflowed) row.setAttribute('data-sched-overflow', '1');
            else row.removeAttribute('data-sched-overflow');
            shownIdx++;
        });

        if (overflowWrap && toggleBtn) {
            const extraCount = Math.max(0, matching.length - CAP);
            if (!isSearching && extraCount > 0) {
                overflowWrap.hidden = false;
                toggleBtn.setAttribute('aria-expanded', isExpanded ? 'true' : 'false');
                toggleBtn.textContent = isExpanded
                    ? 'Show fewer classes'
                    : `Show ${extraCount} more ${extraCount === 1 ? 'class' : 'classes'}`;
            } else {
                overflowWrap.hidden = true;
            }
        }

        if (emptyEl) {
            emptyEl.hidden = matching.length > 0;
            if (matching.length === 0 && emptyMsg && emptyAction) {
                if (isSearching) {
                    emptyMsg.textContent = 'No classes match your filter.';
                    emptyAction.textContent = 'Clear filter';
                    emptyAction.dataset.emptyAction = 'clear';
                } else {
                    emptyMsg.textContent = 'No classes scheduled in this view.';
                    emptyAction.textContent = `Show all ${totalCount} ${totalCount === 1 ? 'class' : 'classes'}`;
                    emptyAction.dataset.emptyAction = 'all';
                }
            }
        }
    }

    tabButtons.forEach((btn) => {
        btn.addEventListener('click', () => {
            activeTab = btn.dataset.schedTab || 'today';
            isExpanded = false;
            syncSchedule();
        });
    });

    tabButtons.forEach((btn, idx) => {
        btn.addEventListener('keydown', (e) => {
            if (e.key !== 'ArrowRight' && e.key !== 'ArrowLeft') return;
            e.preventDefault();
            const nextIdx = (idx + (e.key === 'ArrowRight' ? 1 : -1) + tabButtons.length) % tabButtons.length;
            tabButtons[nextIdx].focus();
            activeTab = tabButtons[nextIdx].dataset.schedTab || 'today';
            isExpanded = false;
            syncSchedule();
        });
    });

    if (searchInput) {
        searchInput.addEventListener('input', syncSchedule);
    }

    if (toggleBtn) {
        toggleBtn.addEventListener('click', () => {
            isExpanded = !isExpanded;
            syncSchedule();
        });
    }

    if (emptyAction) {
        emptyAction.addEventListener('click', () => {
            if (emptyAction.dataset.emptyAction === 'clear' && searchInput) {
                searchInput.value = '';
                searchInput.focus();
            } else {
                activeTab = 'all';
                isExpanded = false;
            }
            syncSchedule();
        });
    }
})();

// Pending Reviews compact filter (All / Excuses / Corrections)
(function () {
    const btns = Array.from(document.querySelectorAll('[data-review-tab]'));
    const panels = Array.from(document.querySelectorAll('[data-review-panel]'));
    if (!btns.length || !panels.length) return;

    function applyReviewTab(target) {
        btns.forEach((btn) => {
            const active = btn.dataset.reviewTab === target;
            btn.classList.toggle('is-active', active);
            btn.setAttribute('aria-selected', active ? 'true' : 'false');
        });
        panels.forEach((panel) => {
            panel.hidden = !(target === 'all' || panel.dataset.reviewPanel === target);
        });
    }

    btns.forEach((btn, idx) => {
        btn.addEventListener('click', () => applyReviewTab(btn.dataset.reviewTab || 'all'));
        btn.addEventListener('keydown', (e) => {
            if (e.key !== 'ArrowRight' && e.key !== 'ArrowLeft') return;
            e.preventDefault();
            const nextIdx = (idx + (e.key === 'ArrowRight' ? 1 : -1) + btns.length) % btns.length;
            btns[nextIdx].focus();
            applyReviewTab(btns[nextIdx].dataset.reviewTab || 'all');
        });
    });
})();

// Unified Updates Card switcher (Upcoming Events / Notices)
(function () {
    const tabs = Array.from(document.querySelectorAll('[data-updates-tab]'));
    const panels = Array.from(document.querySelectorAll('[data-updates-panel]'));
    const links = Array.from(document.querySelectorAll('[data-updates-link]'));
    if (!tabs.length || !panels.length) return;

    function applyUpdatesTab(target) {
        tabs.forEach((btn) => {
            const active = btn.dataset.updatesTab === target;
            btn.classList.toggle('is-active', active);
            btn.setAttribute('aria-selected', active ? 'true' : 'false');
        });
        panels.forEach((panel) => {
            panel.hidden = panel.dataset.updatesPanel !== target;
        });
        links.forEach((link) => {
            link.hidden = link.dataset.updatesLink !== target;
        });
    }

    tabs.forEach((btn, idx) => {
        btn.addEventListener('click', () => applyUpdatesTab(btn.dataset.updatesTab || 'events'));
        btn.addEventListener('keydown', (e) => {
            if (e.key !== 'ArrowRight' && e.key !== 'ArrowLeft') return;
            e.preventDefault();
            const nextIdx = (idx + (e.key === 'ArrowRight' ? 1 : -1) + tabs.length) % tabs.length;
            tabs[nextIdx].focus();
            applyUpdatesTab(tabs[nextIdx].dataset.updatesTab || 'events');
        });
    });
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
