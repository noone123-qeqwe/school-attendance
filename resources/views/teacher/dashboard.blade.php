@extends('layouts.app')
@section('page-title', 'Dashboard')

@push('styles')
<link rel="stylesheet" href="{{ asset('css/dashboard-content.css') }}?v={{ filemtime(public_path('css/dashboard-content.css')) }}">
<link rel="stylesheet" href="{{ asset('css/teacher-overview.css') }}?v={{ filemtime(public_path('css/teacher-overview.css')) }}">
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
    $totalClassesCountVal = (int) ($totalClassesCount ?? $orderedAllRowsList->count());
    $totalStudentsVal = (int) ($totalStudents ?? 0);

    $recordedTodayCountVal = (int) ($recordedTodayCount ?? 0);
    $needsAttendanceTodayVal = (int) ($needsAttendanceTodayCount ?? 0);

    $targetCarbon = isset($targetDate) ? $targetDate->copy()->timezone('Asia/Manila') : now('Asia/Manila');
    $targetDateStr = $targetCarbon->toDateString();

    $lowClassesList = collect($lowAttendanceClasses ?? []);

    $pendingExcusesVal = (int) ($pendingExcuses ?? 0);
    $pendingExcuseList = collect($pendingExcuseItems ?? [])->take(3);
    $pendingCorrectionsVal = (int) ($pendingCorrectionsCount ?? 0);
    $pendingCorrectionList = collect($pendingCorrectionItems ?? [])->take(2);
    $pendingAssistantVal = (int) ($pendingAssistantReportsCount ?? 0);
    $pendingAssistantCode = $pendingAssistantReportSubjectCode ?? null;
    $totalPendingVal = (int) ($totalPendingReviews ?? ($pendingExcusesVal + $pendingCorrectionsVal + $pendingAssistantVal));

    $concernsList = collect($studentConcerns ?? [])->take(3);
    $concernsCountVal = (int) ($studentConcernsCount ?? 0);
    $criticalConcernsVal = (int) ($criticalConcernsCount ?? 0);

    $announcementsList = collect($announcements ?? []);
    $upcomingEventsList = collect($upcomingEvents ?? []);

    $pendingRoute = match (true) {
        $pendingExcusesVal > 0 => route('teacher.excuse.reviews', ['status' => 'pending']),
        $pendingCorrectionsVal > 0 => route('teacher.corrections', ['status' => 'pending']),
        $pendingAssistantVal > 0 && $pendingAssistantCode => route('teacher.classroom.assistant-attendance.index', $pendingAssistantCode),
        default => route('teacher.excuse.reviews'),
    };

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
        } elseif (!empty($todayHoliday) && $firstNowRow === null) {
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

    // Classes shown above the list are not repeated in it.
    $shownAbove = $activeSessionsList->pluck('subject_code')->push(in_array($focusMode, ['now', 'missed'], true) ? $focusRow?->subject?->code : null)->filter()->all();
    $listRows = $orderedAllRowsList->reject(fn ($row) => in_array($row->subject->code, $shownAbove, true))->values();
    $listTodayCount = $listRows->where('isToday', true)->count();
    $defaultScheduleTab = $listTodayCount > 0 ? 'today' : 'all';
    $extraLiveSessions = $activeSessionsList->slice(1)->values();
    $scheduleCap = 8;
    $defaultVisibleRowCount = $defaultScheduleTab === 'today' ? $listTodayCount : $listRows->count();
    $hasInitialScheduleOverflow = $defaultVisibleRowCount > $scheduleCap;
    $initialScheduleOverflowCount = max(0, $defaultVisibleRowCount - $scheduleCap);
    $hasAnnouncements = $announcementsList->isNotEmpty();
    $defaultUpdatesTab = ($upcomingEventsList->isEmpty() && $hasAnnouncements) ? 'announcements' : 'events';
@endphp

<div class="tf-dash-stack dashboard-content" data-teacher-name="{{ $teacherUser->name }}">
    {{-- ── 1. Greeting ─────────────────────────────── --}}
    <header class="tf-hero tf-dash-greeting" aria-label="Welcome">
        <div class="tf-dash-greeting-copy">
            @if(!($isViewingToday ?? true))
                <div class="tf-dash-greeting-eyebrow">
                    <span class="tf-mini-badge is-amber">Viewing {{ $targetCarbon->format('M j, Y') }}</span>
                    <a href="{{ route('teacher.dashboard') }}" class="tf-link-accent tf-dash-reset-date">Back to today</a>
                </div>
            @endif
            <h1 class="tf-dash-greeting-title">{{ $greeting ?? 'Welcome' }}, {{ $firstName ?? 'Teacher' }}</h1>
            <p class="tf-dash-greeting-sub">
                <span class="tf-status-dot is-{{ $heroDotTone }}" aria-hidden="true"></span>
                <span>{{ $heroStatusLine ?? '' }}</span>
            </p>
        </div>

        @if($totalClassesCountVal === 0)
            <div class="tf-hero-actions tf-dash-quick-actions">
                <a href="{{ route('teacher.subjects.create') }}" class="tf-btn tf-btn-primary tf-take-att-btn">
                    <i class="bi bi-plus-lg" aria-hidden="true"></i>
                    <span>Add your first class</span>
                </a>
            </div>
        @endif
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
        <section class="tf-dash-banner is-holiday" aria-label="Holiday notice"
                 data-alert-banner data-alert-key="teacher-holiday" data-alert-version="{{ today()->toDateString() }}:{{ $todayHoliday->name }}" data-alert-label="Dismiss holiday notice">
            <div class="tf-dash-banner-icon" aria-hidden="true">
                <i class="bi bi-calendar-heart"></i>
            </div>
            <div class="tf-dash-banner-copy">
                <div class="tf-dash-banner-title">{{ $todayHoliday->name }} <span class="tf-mini-badge is-teal">{{ $todayHoliday->type_label }}</span></div>
                <p class="tf-dash-banner-sub">
                    {{ !empty($todayHoliday->description) ? $todayHoliday->description : 'No regular classes today.' }}
                </p>
            </div>
            <a href="{{ route('teacher.calendar') }}" class="tf-btn tf-btn-ghost tf-btn-sm">Open calendar</a>
        </section>
    @endif

    {{-- Extra Concurrent Active Live QR Sessions Strip (beyond #1 spotlight) --}}
    @if($extraLiveSessions->isNotEmpty())
        <section class="tf-dash-live-strip" aria-label="Other open QR codes">
            @foreach($extraLiveSessions as $liveSess)
                @php
                    $liveDenom = max($liveSess->checked_in_count, $liveSess->roster_count);
                @endphp
                <div class="tf-dash-live-item">
                    <div class="tf-dash-live-left">
                        <span class="tf-mini-badge is-live">
                            <span class="tf-pulse-dot" aria-hidden="true"></span>
                            QR code is open
                        </span>
                        <div class="tf-dash-live-copy">
                            <div class="tf-dash-live-title">
                                <span class="tf-mono">{{ $liveSess->subject_code }}</span>
                                <span aria-hidden="true">&middot;</span>
                                <span>{{ $liveSess->subject_name }}</span>
                                @if(!empty($liveSess->section))
                                    <span class="tf-dash-live-sec">Section {{ $liveSess->section }}</span>
                                @endif
                            </div>
                            <div class="tf-dash-live-meta">
                                <span class="tf-mono"><strong>{{ $liveSess->checked_in_count }}</strong>@if($liveDenom > 0) / {{ $liveDenom }}@endif checked in</span>
                                @if($liveSess->ends_at_ms)
                                    <span aria-hidden="true">&middot;</span>
                                    <span class="tf-dash-live-timer" data-qr-countdown-ms="{{ $liveSess->ends_at_ms }}" data-ends-label="{{ $liveSess->ends_at_formatted }}">Open until {{ $liveSess->ends_at_formatted }}</span>
                                @endif
                            </div>
                        </div>
                    </div>
                    <div class="tf-dash-live-actions">
                        <a {{ app(\App\Services\AttendanceWindow::class)->link($liveSess->subject_code, route('teacher.qr', $liveSess->subject_code)) }} class="tf-btn tf-btn-emerald tf-btn-sm">Open QR code</a>
                    </div>
                </div>
            @endforeach
        </section>
    @endif

    {{-- Teaching schedule and review queue --}}
    <div class="tf-dash-grid tf-dash-exec-grid">
        <div class="tf-dash-main">
        @if($focusMode !== null)
            @php
                $focusCode = $focusSession?->subject_code ?? $focusRow?->subject?->code;
                $focusName = $focusSession?->subject_name ?? $focusRow?->subject?->name ?? 'Your classes';
                $focusSec = $focusSession?->section ?? trim((string) ($focusRow?->subject?->section ?? ''));
                $focusRoster = $focusSession?->roster_count ?? ($focusRow?->rosterCount ?? 0);
                $focusLiveDenom = $focusSession ? max($focusSession->checked_in_count, $focusSession->roster_count) : 0;
                $focusLivePct = ($focusSession && $focusLiveDenom > 0)
                    ? min(100, (int) round(($focusSession->checked_in_count / $focusLiveDenom) * 100))
                    : 0;
                $focusKicker = match ($focusMode) {
                    'live' => 'QR code is open',
                    'holiday' => 'Holiday',
                    'now' => 'Now',
                    'missed' => 'No attendance yet',
                    'done_today' => 'Done for today',
                    'next_today' => 'Next class',
                    'next_week' => 'Next class',
                    default => 'Class',
                };

                $focusHint = match ($focusMode) {
                    'holiday' => $focusRow?->nextTimeLabel ? ('Next: ' . e($focusRow->nextTimeLabel)) : 'No regular classes today',
                    'now' => $targetCarbon->format('D, M j'),
                    'missed' => 'Ended today',
                    'done_today' => '',
                    'next_today' => $targetCarbon->format('D, M j'),
                    'next_week' => $focusRow?->nextTimeLabel ? e($focusRow->nextTimeLabel) : 'Upcoming',
                    'assigned' => $focusRow?->daysLabel ? e($focusRow->daysLabel) : '',
                    default => '',
                };
            @endphp
            <section class="tf-card tf-focus-tile is-{{ $focusTone }}" aria-label="Current class">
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
                            Open until {{ $focusSession->ends_at_formatted }}
                        </span>
                    @elseif($focusHint !== '')
                        <span class="tf-focus-hint tf-mono">{!! $focusHint !!}</span>
                    @endif
                </div>

                <div class="tf-focus-body">
                    @if($focusMode === 'done_today')
                        <h2 class="tf-focus-title">Attendance is recorded for all of today's classes</h2>
                        <div class="tf-focus-meta">
                            @if($nextUpcomingRow)
                                <span>Next: {{ $nextUpcomingRow->subject->name }}, {{ $nextUpcomingRow->nextTimeLabel }}, {{ $nextUpcomingRow->room }}</span>
                            @endif
                        </div>
                    @else
                        <div class="tf-focus-tags">
                            @if($focusCode)
                                <span class="tf-code-pill">{{ $focusCode }}</span>
                            @endif
                            @if($focusSec !== '')
                                <span class="tf-focus-sec">Section {{ $focusSec }}</span>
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
                                <span><i class="bi bi-geo-alt" aria-hidden="true"></i> {{ $focusRow->room }}</span>
                                <span aria-hidden="true">&middot;</span>
                            @endif
                            <span><i class="bi bi-people" aria-hidden="true"></i> {{ $focusRoster }} {{ \Illuminate\Support\Str::plural('student', $focusRoster) }}</span>
                            @if($focusRow && !empty($focusRow->timeWindow))
                                <span aria-hidden="true">&middot;</span>
                                <span><i class="bi bi-clock" aria-hidden="true"></i> {{ $focusRow->timeWindow }}</span>
                            @endif
                        </div>

                        @if($focusCode && in_array($focusMode, ['live', 'now', 'next_today'], true))
                            {{ app(\App\Services\AttendanceWindow::class)->reason($focusCode) }}
                        @endif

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
                        <a {{ app(\App\Services\AttendanceWindow::class)->link($focusSession->subject_code, route('teacher.qr', $focusSession->subject_code)) }} aria-label="Open QR code ({{ $focusSession->subject_code }})" class="tf-btn tf-btn-emerald tf-btn-sm"><i class="bi bi-qr-code" aria-hidden="true"></i>Open QR code</a>
                    @elseif($focusMode === 'holiday')
                        <a href="{{ route('teacher.calendar') }}" class="tf-btn tf-btn-ghost tf-btn-sm">Open calendar</a>
                        @if($focusCode)
                            <a href="{{ route('teacher.classroom.show', $focusCode) }}" class="tf-link-accent tf-focus-text-link">Open next class</a>
                        @endif
                    @elseif($focusMode === 'done_today')
                        @if($nextUpcomingRow)
                            <a href="{{ route('teacher.classroom.show', $nextUpcomingRow->subject->code) }}" class="tf-btn tf-btn-ghost tf-btn-sm">Open next class</a>
                        @endif
                    @elseif($focusMode === 'missed' && $focusCode)
                        <a href="{{ route('teacher.classroom.show', ['subjectCode' => $focusCode, 'tab' => 'records', 'date' => $targetDateStr]) }}"
                           class="tf-btn tf-btn-primary tf-btn-sm">Enter attendance</a>
                    @elseif($focusCode)
                        @if(in_array($focusMode, ['now', 'next_today'], true))
                            <a {{ app(\App\Services\AttendanceWindow::class)->link($focusCode, route('teacher.qr', $focusCode)) }} class="tf-btn tf-btn-primary tf-btn-sm">Take attendance</a>
                        @else
                            <a href="{{ route('teacher.classroom.show', $focusCode) }}" class="tf-btn tf-btn-ghost tf-btn-sm">Open class</a>
                        @endif
                    @endif
                </div>
            </section>
        @endif

            {{-- 5A. Teaching Schedule with Timeline Anchor, Search & Cap --}}
            @if($listRows->isNotEmpty() || $totalClassesCountVal === 0)
            <section class="tf-card tf-schedule-card" aria-labelledby="teacherTodayHeading">
                <div class="tf-sched-header">
                    <div class="tf-sched-header-top">
                        <div class="tf-sched-title-wrap">
                            <h2 id="teacherTodayHeading" tabindex="-1" class="tf-card-title">{{ $shownAbove ? 'Other classes' : 'Classes' }}</h2>
                        </div>
                        <a href="{{ route('teacher.classroom.index') }}" class="tf-link-accent">Manage classes</a>
                    </div>

                    @if($totalClassesCountVal > 0)
                        <div class="tf-sched-controls">
                            <div class="tf-sched-tabs" role="tablist" aria-label="Schedule filter">
                                <button type="button"
                                        class="tf-sched-tab {{ $defaultScheduleTab === 'today' ? 'is-active' : '' }}"
                                        role="tab"
                                        aria-selected="{{ $defaultScheduleTab === 'today' ? 'true' : 'false' }}"
                                        data-sched-tab="today">
                                    Today ({{ $listTodayCount }})
                                </button>
                                <button type="button"
                                        class="tf-sched-tab {{ $defaultScheduleTab === 'all' ? 'is-active' : '' }}"
                                        role="tab"
                                        aria-selected="{{ $defaultScheduleTab === 'all' ? 'true' : 'false' }}"
                                        data-sched-tab="all">
                                    All ({{ $listRows->count() }})
                                </button>
                            </div>

                            @if($listRows->count() > 6)
                                <div class="tf-sched-search-wrap">
                                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="11" cy="11" r="8"/><path d="m21 21-4.3-4.3"/></svg>
                                    <input type="search"
                                           id="dashScheduleSearch"
                                           class="tf-sched-search-input"
                                           placeholder="Find a class"
                                           aria-label="Find a class by code, name or room"
                                           autocomplete="off">
                                </div>
                            @endif
                        </div>
                    @endif
                </div>

                @if($listRows->isNotEmpty())
                    @php $initialShownIndex = 0; @endphp
                    <div class="tf-schedule-list" id="dashScheduleRows">
                        @foreach($listRows as $row)
                            @php
                                $cls = $row->subject;
                                $rowGroup = $row->isToday ? 'today' : 'upcoming';
                                $matchesInitialTab = ($defaultScheduleTab === 'all') || ($rowGroup === $defaultScheduleTab);
                                $hideInitially = !$matchesInitialTab;
                                $isOverflowInitially = $matchesInitialTab && ($initialShownIndex >= $scheduleCap);
                                if ($matchesInitialTab) {
                                    $initialShownIndex++;
                                }

                                $rowModifier = match ($row->stateKey) {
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

                                // One button, and only when there is something to do in this class.
                                $rowAction = match ($row->stateKey) {
                                    'needs_attendance_now' => 'Take attendance',
                                    'missed_roll' => 'records',
                                    default => null,
                                };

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
                                        @if($row->stateKey === 'holiday')
                                            <span class="tf-mini-badge is-teal">Holiday</span>
                                        @elseif($row->stateKey === 'completed')
                                            <span class="tf-mini-badge is-emerald tf-mono">
                                                Recorded &middot; {{ $row->todayAttended }}/{{ max($row->todayTotal, $row->rosterCount) }}
                                            </span>
                                        @elseif($row->stateKey === 'needs_attendance_now')
                                            <span class="tf-mini-badge is-amber">Now &middot; no attendance yet</span>
                                        @elseif($row->stateKey === 'missed_roll')
                                            <span class="tf-mini-badge is-danger">Ended &middot; no attendance yet</span>
                                        @elseif($row->stateKey === 'no_students')
                                            <span class="tf-mini-badge">No students yet</span>
                                        @endif
                                    </div>

                                    <a href="{{ route('teacher.classroom.show', $cls->code) }}" class="tf-schedule-name tf-schedule-name-link">{{ $cls->name }}</a>
                                    <div class="tf-schedule-meta">
                                        {{ implode(' · ', array_filter([
                                            $row->room,
                                            $cls->section ? 'Section ' . $cls->section : null,
                                            $row->rosterCount . ' ' . \Illuminate\Support\Str::plural('student', $row->rosterCount),
                                            $row->stateKey === 'completed' && $row->todayAbsent > 0 ? $row->todayAbsent . ' absent' : null,
                                            $row->extraTodaySlots > 0 ? $row->extraTodaySlots . ' more today' : null,
                                        ])) }}
                                    </div>
                                    @if($rowAction !== null && $rowAction !== 'records')
                                        {{ app(\App\Services\AttendanceWindow::class)->reason($cls->code) }}
                                    @endif
                                </div>

                                @if($rowAction !== null)
                                    <div class="tf-schedule-actions">
                                        @if($rowAction === 'records')
                                            <a href="{{ route('teacher.classroom.show', ['subjectCode' => $cls->code, 'tab' => 'records', 'date' => $targetDateStr]) }}" class="tf-btn tf-btn-ghost tf-btn-sm">Enter attendance<span class="visually-hidden"> for {{ $cls->code }}</span></a>
                                        @else
                                            <a {{ app(\App\Services\AttendanceWindow::class)->link($cls->code, route('teacher.qr', $cls->code)) }} class="tf-btn tf-btn-ghost tf-btn-sm">{{ $rowAction }}<span class="visually-hidden"> for {{ $cls->code }}</span></a>
                                        @endif
                                    </div>
                                @endif
                            </div>
                        @endforeach

                        <div class="tf-sched-tab-empty" id="dashScheduleEmpty" hidden>
                            <p id="dashScheduleEmptyMsg" role="status">No classes here.</p>
                            <button type="button" class="tf-link-accent tf-btn-link" id="dashScheduleEmptyAction" data-sched-tab="all">Show all {{ $listRows->count() }} classes</button>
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
                        <h3>No classes yet</h3>
                        <p class="tf-empty-copy">Add a class to take attendance and see its students.</p>
                    </div>
                @endif

            </section>
            @endif

            {{-- 5B. Conditional Classes Below 80% Watchlist --}}
            @if($lowClassesList->isNotEmpty())
                <section class="tf-card tf-health-card" id="classesBelowThresholdCard" tabindex="-1" aria-labelledby="classesBelowThresholdHeading">
                    <div class="tf-rail-head">
                        <h2 id="classesBelowThresholdHeading" class="tf-rail-title">Classes under {{ \App\Support\AttendanceRate::GOOD }}% attendance</h2>
                        <a href="{{ route('teacher.reports') }}" class="tf-link-accent">Reports</a>
                    </div>
                    <div class="tf-health-grid">
                        @foreach($lowClassesList->take(4) as $lowCls)
                            @php
                                $lowRate = max(0, min(100, (int) $lowCls['overall_rate']));
                                $lowTone = $lowRate < \App\Support\AttendanceRate::LIMIT ? 'danger' : 'amber';
                                $lowAbsences = (int) ($lowCls['unexcused_absent'] ?? 0);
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
                                </div>
                            </a>
                        @endforeach
                    </div>
                </section>
            @endif
        </div>

        {{-- Teaching priorities and updates --}}
        <aside class="tf-dash-rail {{ $totalPendingVal ? 'has-reviews' : '' }}" aria-label="Things to check">
            {{-- 5C. Student Follow-Up --}}
            <section class="tf-card tf-rail-card" id="studentConcernsCard" tabindex="-1" aria-labelledby="studentConcernsHeading">
                @if($concernsList->isEmpty())
                    <div class="tf-excuse-compact-row">
                        <div class="tf-excuse-compact-left">
                            <span class="tf-caughtup-icon" aria-hidden="true">
                                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><path d="m9 12 2 2 4-4"/></svg>
                            </span>
                            <div>
                                <h2 id="studentConcernsHeading" class="tf-caughtup-title">Students to follow up</h2>
                                <div class="tf-caughtup-sub">No student needs a follow-up</div>
                            </div>
                        </div>
                        <a href="{{ route('teacher.students') }}" class="tf-link-accent">All students</a>
                    </div>
                @else
                    <div class="tf-rail-head">
                        <div class="d-flex align-items-center gap-2">
                            <h2 id="studentConcernsHeading" class="tf-rail-title">Students to follow up</h2>
                            <span class="tf-oc-badge {{ $criticalConcernsVal > 0 ? 'is-danger' : 'is-amber' }}">{{ $concernsCountVal }}</span>
                        </div>
                        <a href="{{ route('teacher.students') }}" class="tf-link-accent">All students</a>
                    </div>
                    <p class="tf-concern-why">They missed 2 or more classes, are under 80%, or were late 3 or more times.@if($concernsCountVal > $concernsList->count()) These {{ $concernsList->count() }} come first.@endif</p>
                    <div class="tf-concern-list">
                        @foreach($concernsList as $concern)
                            @php
                                $cSevTone = match ($concern->severity) {
                                    'critical' => 'danger',
                                    'warning' => 'amber',
                                    default => 'muted',
                                };
                                $cParts = preg_split('/\s+/', trim((string) ($concern->student_name ?? 'ST'))) ?: ['S'];
                                $cInitials = mb_strtoupper(mb_substr($cParts[0], 0, 1) . (count($cParts) > 1 ? mb_substr(end($cParts), 0, 1) : ''));
                            @endphp
                            <a href="{{ $concern->detail_url }}" class="tf-concern-row {{ $concern->severity === 'critical' ? 'is-critical' : '' }}">
                                <span class="tf-concern-avatar is-{{ $cSevTone }}" aria-hidden="true">{{ $cInitials }}</span>
                                <div class="tf-concern-info">
                                    <div class="tf-concern-top">
                                        <span class="tf-concern-name">{{ $concern->student_name }}</span>
                                        <span class="tf-code-pill">{{ $concern->subject_code }}</span>
                                    </div>
                                    <div class="tf-concern-reason">
                                        {{ implode(' · ', array_filter([
                                            $concern->reason_label,
                                            $concern->is_consecutive_3 || $concern->severity === 'caution' ? $concern->rate . '% attendance' : null,
                                            $concern->has_warning ? 'Warning sent' : null,
                                        ])) }}
                                    </div>
                                </div>
                            </a>
                        @endforeach
                    </div>
                @endif
            </section>

            {{-- 5D. Pending Reviews (Excuses, Attendance Corrections & Assistant Reports) --}}
            <section class="tf-card tf-rail-card" id="pendingReviewsCard" tabindex="-1" aria-labelledby="teacherExcuseQueueHeading">
                @if($totalPendingVal === 0)
                    <div class="tf-excuse-compact-row">
                        <div class="tf-excuse-compact-left">
                            <span class="tf-caughtup-icon" aria-hidden="true">
                                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><path d="m9 12 2 2 4-4"/></svg>
                            </span>
                            <div>
                                <h2 id="teacherExcuseQueueHeading" class="tf-caughtup-title">Requests to review</h2>
                                <div class="tf-caughtup-sub">Nothing to review</div>
                            </div>
                        </div>
                        <a href="{{ route('teacher.excuse.reviews') }}" class="tf-link-accent">Open requests</a>
                    </div>
                @else
                    <div class="tf-rail-head">
                        <div class="d-flex align-items-center gap-2">
                            <h2 id="teacherExcuseQueueHeading" class="tf-rail-title">Requests to review</h2>
                            <span class="tf-oc-badge is-amber">{{ $totalPendingVal }}</span>
                        </div>
                        <a href="{{ $pendingRoute }}" class="tf-link-accent">See all</a>
                    </div>

                    @if($pendingExcuseList->isNotEmpty())
                        <div class="tf-excuse-queue" id="dashExcuseQueue">
                            @foreach($pendingExcuseList as $ex)
                                @php
                                    $exCode = $ex->attendance?->subject_code ?? 'CLASS';
                                    $exSubjectName = $ex->attendance?->subject_name ?? ($subjectsCollection->firstWhere('code', $exCode)?->name ?? $exCode);
                                    $exDate = $ex->attendance?->date ? \Carbon\Carbon::parse($ex->attendance->date)->format('M j, Y') : $ex->created_at?->format('M j, Y');
                                @endphp
                                <div class="tf-excuse-item" role="group" aria-label="{{ $ex->user?->name }} · {{ $exCode }}">
                                    <div class="tf-excuse-item-top">
                                        <span class="tf-excuse-student">{{ $ex->user?->name ?? 'Student' }}</span>
                                        <span class="tf-code-pill">{{ $exCode }}</span>
                                    </div>
                                    <div class="tf-excuse-meta">
                                        {{ $exSubjectName }} &middot; {{ $exDate }}
                                        <span class="tf-review-reason">{{ $ex->reason }}</span>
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
                                        <a href="{{ route('teacher.excuse.reviews', ['status' => 'pending', 'student_id' => $ex->user_id, 'subject' => $exCode]) }}" class="tf-link-accent tf-excuse-detail-link" aria-label="Details for {{ $ex->user?->name }} in {{ $exCode }}">Details</a>
                                    </div>
                                </div>
                            @endforeach
                        </div>
                    @endif

                    @if($pendingCorrectionList->isNotEmpty())
                        <div class="tf-corrections-sublist">
                            <div class="tf-sublist-label">
                                <span>Correction requests ({{ $pendingCorrectionsVal }})</span>
                                <a href="{{ route('teacher.corrections', ['status' => 'pending']) }}" class="tf-link-accent">See all</a>
                            </div>
                            @foreach($pendingCorrectionList as $corr)
                                @php
                                    $corrCode = $corr->attendance?->subject_code ?? 'CLASS';
                                    $corrDate = $corr->attendance?->date ? \Carbon\Carbon::parse($corr->attendance->date)->format('M j') : '';
                                    $corrStatus = $corr->attendance?->status ?? 'Record';
                                    $corrReason = trim((string) ($corr->reason ?? ''));
                                @endphp
                                <a href="{{ route('teacher.corrections', ['status' => 'pending']) }}" class="tf-correction-row">
                                    <div class="tf-correction-copy">
                                        <div class="tf-correction-top">
                                            <span class="tf-correction-name">{{ $corr->student?->name ?? 'Student' }}</span>
                                            <span class="tf-code-pill">{{ $corrCode }}</span>
                                        </div>
                                        <div class="tf-correction-meta">
                                            {{ implode(' · ', array_filter([$corrStatus, $corrReason, $corrDate])) }}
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
                                <div class="tf-assistant-alert-title">{{ $pendingAssistantVal }} {{ \Illuminate\Support\Str::plural('list', $pendingAssistantVal) }} from your student assistant</div>
                                <div class="tf-assistant-alert-sub">Waiting for your check in {{ $pendingAssistantCode }}</div>
                            </div>
                            <span class="tf-link-accent">Open</span>
                        </a>
                    @endif
                @endif
            </section>

            {{-- 5E. Upcoming Events & Announcements (Unified Tabbed Updates Card when notices exist) --}}
            @if(!$hasAnnouncements)
                <section class="tf-card tf-rail-card is-quiet" aria-labelledby="upcomingCalendarHeading">
                    <div class="tf-rail-head">
                        <h2 id="upcomingCalendarHeading" class="tf-rail-title">Coming up</h2>
                        <a href="{{ route('teacher.calendar') }}" class="tf-link-accent">Calendar</a>
                    </div>
                    @include('teacher.dashboard-events')
                </section>
            @else
                <section class="tf-card tf-rail-card is-quiet" aria-labelledby="updatesCardHeading">
                    <h2 id="updatesCardHeading" class="visually-hidden">Coming up and announcements</h2>
                    <div class="tf-rail-head">
                        <div class="tf-seg-inline" role="tablist" aria-label="Coming up and announcements">
                            <button type="button"
                                    class="tf-seg-tab {{ $defaultUpdatesTab === 'events' ? 'is-active' : '' }}"
                                    role="tab"
                                    id="updatesTabEvents"
                                    aria-selected="{{ $defaultUpdatesTab === 'events' ? 'true' : 'false' }}"
                                    aria-controls="updatesEventsPanel"
                                    data-updates-tab="events">
                                Coming up ({{ $upcomingEventsList->count() }})
                            </button>
                            <button type="button"
                                    class="tf-seg-tab {{ $defaultUpdatesTab === 'announcements' ? 'is-active' : '' }}"
                                    role="tab"
                                    id="updatesTabNotices"
                                    aria-selected="{{ $defaultUpdatesTab === 'announcements' ? 'true' : 'false' }}"
                                    aria-controls="updatesNoticesPanel"
                                    data-updates-tab="announcements">
                                Announcements ({{ $announcementsList->count() }})
                            </button>
                        </div>
                        <a href="{{ route('teacher.calendar') }}"
                           class="tf-link-accent"
                           data-updates-link="events"
                           @if($defaultUpdatesTab !== 'events') hidden @endif>Calendar</a>
                        <a href="{{ route('teacher.notifications') }}"
                           class="tf-link-accent"
                           data-updates-link="announcements"
                           @if($defaultUpdatesTab !== 'announcements') hidden @endif>All alerts</a>
                    </div>

                    <div id="updatesEventsPanel"
                         role="tabpanel"
                         aria-labelledby="updatesTabEvents"
                         data-updates-panel="events"
                         @if($defaultUpdatesTab !== 'events') hidden @endif>
                        @include('teacher.dashboard-events')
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
                                        'Teacher' => 'Teachers',
                                        'Department' => 'Department',
                                        'Subject' => $subjectsCollection->firstWhere('id', (int) ($ann->target_id ?? 0))?->code ?? 'Class',
                                        default => 'Everyone',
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
                el.textContent = endsLabel ? `Closed at ${endsLabel}` : 'Closed';
                return;
            }
            const h = Math.floor(diffSec / 3600);
            const m = Math.floor((diffSec % 3600) / 60);
            const s = diffSec % 60;
            const remain = h > 0 ? `${h}h ${m}m` : `${m}:${s < 10 ? '0' : ''}${s}`;
            el.textContent = endsLabel
                ? `Closes in ${remain}`
                : `Closes in ${remain}`;
        });
    }
    renderCountdowns();
    setInterval(renderCountdowns, 1000);
    document.addEventListener('visibilitychange', () => { if (!document.hidden) renderCountdowns(); });
})();

// Teaching Schedule filter tabs + inline search + progressive 8-row cap
(function () {
    const CAP = {{ $scheduleCap }};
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
                    emptyMsg.textContent = 'No class matches.';
                    emptyAction.textContent = 'Clear search';
                    emptyAction.dataset.emptyAction = 'clear';
                } else {
                    emptyMsg.textContent = 'No classes here.';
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
                    title: isDecline ? 'Decline this excuse?' : 'Approve this excuse?',
                    subtitle: `${student} · ${subject}`,
                    message: isDecline
                        ? 'The absence stays unexcused. Write a short reason so the student knows why.'
                        : 'The absence will count as excused.',
                    confirmText: isDecline ? 'Decline' : 'Approve',
                    tone: isDecline ? 'danger' : 'approve',
                    showNote: isDecline,
                    requireNote: isDecline,
                    noteLabel: 'Reason *',
                    notePlaceholder: 'Why can it not be approved?',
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
            window.Motion.busy(btn, isDecline ? 'Declining…' : 'Approving…');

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
                if (response.ok && data.success === true) {
                    form.closest('.tf-excuse-item')?.querySelectorAll('button').forEach(button => { button.disabled = true; });
                    window.Motion.reload(data.message || (isDecline ? 'Excuse declined.' : 'Excuse approved.'));
                } else {
                    if (typeof window.showToast === 'function') {
                        window.showToast(data.message || 'This did not work. Please try again.', 'error', 4000);
                    }
                    form.dataset.submitting = 'false';
                    window.Motion.idle(btn);
                }
            } catch {
                if (typeof window.showToast === 'function') {
                    window.showToast('No connection. Please try again.', 'error', 4000);
                }
                form.dataset.submitting = 'false';
                window.Motion.idle(btn);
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
