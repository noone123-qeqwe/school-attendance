@extends('layouts.app')
@section('page-title', 'Dashboard')

@section('content')
@php
    $teacherUser = Auth::user();
    $todayCollection = collect($todayClasses ?? []);
    $subjectsCollection = collect($teacherSubjects ?? []);
    $pendingExcusesCountVal = (int) ($pendingExcuses ?? 0);
    $pendingItems = collect($pendingExcuseItems ?? []);
    $recentAttendanceCollection = collect($recentAttendance ?? []);
    $upcomingCalendarItems = collect($hcalUpcoming ?? [])->take(3)->values();
    $liveMonitorData = $liveMonitor ?? null;
    $liveSubjectCode = $liveMonitorData['subject_code'] ?? null;

    $nowManila = now('Asia/Manila');
    $greetHour = $nowManila->hour;
    $greeting = $greetHour < 12 ? 'Good morning' : ($greetHour < 17 ? 'Good afternoon' : 'Good evening');

    // Extract clean first name (ignoring honorifics like Prof. / Dr. / Mr. / Ms.)
    $rawNameParts = preg_split('/\s+/', trim((string) ($teacherUser?->name ?? 'Faculty')));
    $honorifics = ['prof.', 'prof', 'dr.', 'dr', 'mr.', 'mr', 'ms.', 'ms', 'mrs.', 'mrs', 'engr.', 'engr'];
    $firstName = $rawNameParts[0] ?? 'Faculty';
    if (in_array(strtolower($firstName), $honorifics, true) && isset($rawNameParts[1])) {
        $firstName = $rawNameParts[1];
    }

    $targetCarbon = isset($targetDate) ? $targetDate->copy()->timezone('Asia/Manila') : $nowManila;
    $dayName = $targetCarbon->format('l');
    $isViewingToday = $targetCarbon->isToday();

    $dayShortMap = [
        'Monday' => 'Mon',
        'Tuesday' => 'Tue',
        'Wednesday' => 'Wed',
        'Thursday' => 'Thu',
        'Friday' => 'Fri',
        'Saturday' => 'Sat',
        'Sunday' => 'Sun',
    ];
    $dayOrderMap = [
        'Monday' => 1,
        'Tuesday' => 2,
        'Wednesday' => 3,
        'Thursday' => 4,
        'Friday' => 5,
        'Saturday' => 6,
        'Sunday' => 7,
    ];
    $todayIsoDow = (int) $nowManila->isoWeekday();

    $todayLookup = $todayCollection->keyBy('code');

    // Build enriched schedule row models across all assigned classes
    $allScheduleRows = $subjectsCollection->map(function ($cls) use ($todayLookup, $dayName, $isViewingToday, $nowManila, $dayShortMap, $dayOrderMap, $todayIsoDow, $liveSubjectCode) {
        $todayEntry = $todayLookup->get($cls->code);
        $isTodayClass = $todayEntry !== null;
        $daySched = $cls->schedules->firstWhere('day', $dayName) ?? $cls->schedules->first();
        $roomName = trim((string) ($daySched?->room ?? $cls->room ?? ''));
        $roomDisplay = ($roomName !== '' && strtoupper($roomName) !== 'TBA') ? $roomName : 'Room TBA';

        $daysList = $cls->schedules->pluck('day')->unique()->map(fn ($d) => $dayShortMap[$d] ?? $d)->values()->all();
        $daysLabel = !empty($daysList) ? implode('/', $daysList) : 'Schedule TBA';

        $hasTimes = !empty($daySched?->start_time) && !empty($daySched?->end_time);
        $startAt = $hasTimes ? \Carbon\Carbon::parse($nowManila->toDateString() . ' ' . $daySched->start_time, 'Asia/Manila') : null;
        $endAt = $hasTimes ? \Carbon\Carbon::parse($nowManila->toDateString() . ' ' . $daySched->end_time, 'Asia/Manila') : null;
        $timeWindow = ($startAt && $endAt)
            ? $startAt->format('g:i A') . ' – ' . $endAt->format('g:i A')
            : 'Flexible';

        $isQrLive = $liveSubjectCode !== null && $liveSubjectCode === $cls->code;
        $isScheduledNow = $isTodayClass && $hasTimes && $isViewingToday && $nowManila->between($startAt, $endAt);
        $isLive = $isQrLive || $isScheduledNow;
        $isEndedToday = $isTodayClass && !$isLive && $hasTimes && $isViewingToday && $nowManila->gt($endAt);
        $isUpcomingToday = $isTodayClass && !$isLive && $hasTimes && $isViewingToday && $nowManila->lt($startAt);

        $hasAttendanceToday = (bool) ($todayEntry->has_attendance_today ?? false);
        $attendanceTodayCount = (int) ($todayEntry->attendance_count_today ?? 0);
        $rosterCount = (int) ($cls->roster_count ?? 0);
        $avgRate = $cls->overall_rate !== null
            ? (int) $cls->overall_rate
            : ($hasAttendanceToday ? (int) ($todayEntry->class_health ?? 0) : null);

        // Compute days until next meeting for upcoming sort
        $minDaysAhead = 8;
        $nextDayLabel = $daysList[0] ?? 'Scheduled';
        foreach ($cls->schedules as $sc) {
            $dIdx = $dayOrderMap[$sc->day] ?? null;
            if ($dIdx === null) continue;
            $diff = ($dIdx - $todayIsoDow + 7) % 7;
            if ($diff === 0 && !$isUpcomingToday && !$isLive) {
                $diff = 7;
            }
            if ($diff < $minDaysAhead) {
                $minDaysAhead = $diff;
                $nextDayLabel = $diff === 0 ? 'Today' : ($dayShortMap[$sc->day] ?? $sc->day);
            }
        }

        $nextTimeLabel = $startAt ? ($nextDayLabel . ' ' . $startAt->format('g:i A')) : $nextDayLabel;
        $startSortMinutes = $startAt ? ((int) $startAt->format('H') * 60 + (int) $startAt->format('i')) : 1440;

        return (object) [
            'subject' => $cls,
            'isToday' => $isTodayClass,
            'isQrLive' => $isQrLive,
            'isLive' => $isLive,
            'isEndedToday' => $isEndedToday,
            'isUpcomingToday' => $isUpcomingToday,
            'hasAttendanceToday' => $hasAttendanceToday,
            'attendanceTodayCount' => $attendanceTodayCount,
            'rosterCount' => $rosterCount,
            'room' => $roomDisplay,
            'daysLabel' => $daysLabel,
            'timeWindow' => $timeWindow,
            'startFormatted' => $startAt ? $startAt->format('g:i A') : null,
            'nextTimeLabel' => $nextTimeLabel,
            'minDaysAhead' => $minDaysAhead,
            'startSortMinutes' => $startSortMinutes,
            'avgRate' => $avgRate,
        ];
    });

    // Identify the "Next Up" class (next upcoming class today, else nearest upcoming day)
    $nextUpRow = $allScheduleRows
        ->filter(fn ($r) => $r->isToday && $r->isUpcomingToday && !$r->isLive)
        ->sortBy('startSortMinutes')
        ->first()
        ?? $allScheduleRows
            ->filter(fn ($r) => !$r->isLive)
            ->sortBy(fn ($r) => ($r->minDaysAhead * 2000) + $r->startSortMinutes)
            ->first()
        ?? $allScheduleRows->first();

    $nextUpCode = $nextUpRow?->subject?->code;

    // Sort Today rows chronologically (with live / recorded / upcoming clearly ordered), then Upcoming rows
    $todayRows = $allScheduleRows
        ->filter(fn ($r) => $r->isToday)
        ->sortBy('startSortMinutes')
        ->values();
    $upcomingRows = $allScheduleRows
        ->filter(fn ($r) => !$r->isToday)
        ->sortBy(fn ($r) => ($r->minDaysAhead * 2000) + $r->startSortMinutes)
        ->values();
    $orderedAllRows = $todayRows->concat($upcomingRows)->values();

    $todayCount = $todayRows->count();
    $upcomingCount = $upcomingRows->count();
    $totalClassesCount = $orderedAllRows->count();
    $defaultScheduleTab = $todayCount > 0 ? 'today' : 'all';

    // KPI 1: Today's Sessions
    $liveNowCount = $allScheduleRows->where('isLive', true)->count();
    $activeOrCompletedTodayCount = $todayRows->filter(fn ($r) => $r->hasAttendanceToday || $r->isLive)->count();
    $remainingTodayCount = max(0, $todayCount - $activeOrCompletedTodayCount);
    $todayProgressPct = $todayCount > 0 ? min(100, (int) round(($activeOrCompletedTodayCount / $todayCount) * 100)) : 0;

    // KPI 2: Overall Attendance + status badge + trend delta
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

    // KPI 3 & Right Rail: Needs Attention classes (<= 65% in watchlist; strictly < 65% for Below 65% KPI)
    $below65Classes = $subjectsCollection
        ->filter(fn ($s) => $s->overall_rate !== null && $s->overall_rate < 65)
        ->sortBy('overall_rate')
        ->values();
    $watchlistClasses = $subjectsCollection
        ->filter(fn ($s) => $s->overall_rate !== null && $s->overall_rate <= 65)
        ->sortBy('overall_rate')
        ->take(4)
        ->values();
    $below65Count = $below65Classes->count();
    $worstAttentionClass = $below65Classes->first() ?? $watchlistClasses->first();

    // Greeting status summary line (exact tone of the reference)
    $liveRow = $allScheduleRows->first(fn ($r) => $r->isLive);
    $statusSegments = [];
    if ($liveRow) {
        $statusSegments[] = $liveRow->subject->code . ' is currently live';
    } elseif ($todayCount > 0) {
        $statusSegments[] = $todayCount . ' ' . \Illuminate\Support\Str::plural('class', $todayCount) . ' scheduled today';
    } else {
        $statusSegments[] = $totalClassesCount . ' assigned ' . \Illuminate\Support\Str::plural('class', $totalClassesCount);
    }
    if ($below65Count > 0 && $worstAttentionClass) {
        $statusSegments[] = $below65Count . ' ' . \Illuminate\Support\Str::plural('class', $below65Count) . ' (' . $worstAttentionClass->code . ') is below 65% attendance.';
    } elseif ($pendingExcusesCountVal > 0) {
        $statusSegments[] = $pendingExcusesCountVal . ' pending ' . \Illuminate\Support\Str::plural('excuse', $pendingExcusesCountVal) . ' awaiting review.';
    } else {
        $statusSegments[] = 'All active classes are on track.';
    }
    $heroStatusLine = implode(' · ', $statusSegments);

    // Standby Monitor target class when no live QR session is currently open
    $standbyRow = $liveRow ?? $nextUpRow ?? $orderedAllRows->first();
    $standbyRecentCheckins = $recentAttendanceCollection
        ->whereIn('status', ['Present', 'Late'])
        ->take(3)
        ->map(function ($att) {
            $tStr = !empty($att->time_in)
                ? \Carbon\Carbon::parse($att->time_in)->format('g:i A')
                : ($att->created_at?->timezone('Asia/Manila')->format('g:i A') ?? 'Recent');
            return [
                'name' => $att->user?->name ?? 'Student',
                'time' => $tStr,
                'status' => $att->status,
                'code' => $att->subject_code,
            ];
        })
        ->values();

    $takeAttendanceUrl = $liveMonitorData
        ? route('teacher.qr', $liveMonitorData['subject_code'])
        : ($standbyRow ? route('teacher.qr', $standbyRow->subject->code) : route('teacher.classroom.index', ['task' => 'attendance']));
@endphp

<div class="tf-dash-stack" data-teacher-name="{{ $teacherUser->name }}">
    {{-- ── 1. Clean Greeting & Primary Action Bar ──────────────────────────── --}}
    <header class="tf-hero tf-dash-greeting" aria-label="Faculty overview">
        <div class="tf-dash-greeting-copy">
            <h1 class="tf-dash-greeting-title">{{ $greeting }}, {{ $firstName }}</h1>
            <p class="tf-dash-greeting-sub">{{ $heroStatusLine }}</p>
        </div>

        <div class="tf-hero-actions">
            <a href="{{ route('teacher.classroom.index', ['task' => 'attendance']) }}" id="dashLaunchQrBtn" class="tf-btn tf-btn-primary tf-take-att-btn">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect width="5" height="5" x="3" y="3" rx="1"/><rect width="5" height="5" x="16" y="3" rx="1"/><rect width="5" height="5" x="3" y="16" rx="1"/><path d="M21 16h-3a2 2 0 0 0-2 2v3"/><path d="M21 21v.01"/><path d="M12 7v3a2 2 0 0 1-2 2H7"/><path d="M3 12h.01"/><path d="M12 3h.01"/><path d="M12 16v.01"/><path d="M16 12h1"/><path d="M21 12v.01"/><path d="M12 21v-1"/></svg>
                <span>Take Attendance</span>
            </a>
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
        @if($pendingExcusesCountVal <= 0)
            <span hidden data-alert-resolved="teacher-pending-excuses"></span>
        @endif
    </div>

    {{-- ── 3. Four-Card Executive KPI Strip (4-col Desktop / 2x2 Mobile) ──── --}}
    <section class="tf-kpi-strip" aria-label="Faculty summary metrics">
        {{-- KPI 1: Today's Sessions --}}
        <a href="{{ route('teacher.classroom.index') }}" class="tf-kpi-card">
            <div class="tf-kpi-card-top">
                <span class="tf-kpi-card-label">Today's Sessions</span>
            </div>
            <div class="tf-kpi-card-value tf-mono">
                <span id="kpiClasses">{{ $activeOrCompletedTodayCount }}</span><span class="tf-kpi-slash"> / </span><span>{{ $todayCount }}</span>
            </div>
            <div class="tf-kpi-progress-track" aria-hidden="true">
                <div class="tf-kpi-progress-fill" style="width: {{ $todayProgressPct }}%;"></div>
            </div>
            <div class="tf-kpi-card-foot">
                @if($todayCount > 0)
                    <span>{{ $liveNowCount }} live now</span>
                    <span aria-hidden="true">&middot;</span>
                    <span>{{ $remainingTodayCount }} remaining</span>
                @else
                    <span>{{ $totalClassesCount }} {{ \Illuminate\Support\Str::plural('class', $totalClassesCount) }} assigned</span>
                @endif
            </div>
        </a>

        {{-- KPI 2: Overall Attendance --}}
        <a href="{{ route('teacher.reports') }}" class="tf-kpi-card">
            <div class="tf-kpi-card-top">
                <span class="tf-kpi-card-label">Overall Attendance</span>
                <span class="tf-kpi-badge is-{{ $overallTone }}">{{ $overallBadgeLabel }}</span>
            </div>
            <div class="tf-kpi-card-value tf-mono is-{{ $overallTone }}">{{ $overallRateDisplay }}</div>
            <div class="tf-kpi-card-foot">
                @if($trendDelta !== null)
                    <span class="tf-kpi-trend {{ $trendDelta < 0 ? 'is-down' : ($trendDelta > 0 ? 'is-up' : '') }}">
                        {{ $trendDelta < 0 ? '↓' : ($trendDelta > 0 ? '↑' : '→') }} {{ number_format(abs($trendDelta), 1) }}% vs last week
                    </span>
                @else
                    <span>Across {{ $totalClassesCount }} {{ \Illuminate\Support\Str::plural('class', $totalClassesCount) }}</span>
                @endif
            </div>
        </a>

        {{-- KPI 3: Needs Attention --}}
        <a href="{{ route('teacher.reports') }}" class="tf-kpi-card">
            <div class="tf-kpi-card-top">
                <span class="tf-kpi-card-label">Needs Attention</span>
                @if($below65Count > 0)
                    <span class="tf-kpi-badge is-danger">
                        <svg width="11" height="11" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="10"/><line x1="12" x2="12" y1="8" y2="12"/><line x1="12" x2="12.01" y1="16" y2="16"/></svg>
                        Below 65%
                    </span>
                @else
                    <span class="tf-kpi-badge is-emerald">On track</span>
                @endif
            </div>
            <div class="tf-kpi-card-value {{ $below65Count > 0 ? 'is-danger' : '' }}">
                {{ $below65Count }} {{ \Illuminate\Support\Str::plural('Class', $below65Count) }}
            </div>
            <div class="tf-kpi-card-foot">
                @if($worstAttentionClass)
                    <span class="tf-mono">{{ $worstAttentionClass->code }}</span>
                    <span aria-hidden="true">&middot;</span>
                    <span>{{ $worstAttentionClass->overall_rate }}% avg</span>
                @else
                    <span>All classes ≥ 65% avg</span>
                @endif
            </div>
        </a>

        {{-- KPI 4: Pending Excuses --}}
        <a href="{{ route('teacher.excuse.reviews') }}" id="kpiExcusesBtn" class="tf-kpi-card">
            <div class="tf-kpi-card-top">
                <span class="tf-kpi-card-label">Pending Excuses</span>
                @if($pendingExcusesCountVal > 0)
                    <span class="tf-kpi-badge is-amber">{{ $pendingExcusesCountVal }} awaiting</span>
                @else
                    <span class="tf-kpi-badge is-emerald">All caught up</span>
                @endif
            </div>
            <div class="tf-kpi-card-value tf-mono">{{ $pendingExcusesCountVal }}</div>
            <div class="tf-kpi-card-foot">
                <span>{{ (int) ($totalStudents ?? 0) }} active {{ \Illuminate\Support\Str::plural('student', (int) ($totalStudents ?? 0)) }}</span>
            </div>
        </a>
    </section>

    {{-- ── 4. Asymmetric Two-Column Workspace (Left Main + Right Utility Rail) ── --}}
    <div class="tf-dash-grid tf-dash-exec-grid">
        {{-- LEFT MAIN COLUMN: Live Session Monitor + Teaching Schedule --}}
        <div class="tf-dash-main">
            {{-- 4A. Live Session Monitor --}}
            <section class="tf-card tf-live-monitor {{ $liveMonitorData ? 'is-active-session' : 'is-standby-session' }}" aria-labelledby="liveMonitorHeading">
                @if($liveMonitorData)
                    @php
                        $lmPresent = (int) $liveMonitorData['present_count'];
                        $lmLate = (int) $liveMonitorData['late_count'];
                        $lmUnmarked = (int) $liveMonitorData['unmarked_count'];
                        $lmRoster = max(1, (int) $liveMonitorData['roster_count']);
                        $lmPresentPct = min(100, (int) round(($lmPresent / $lmRoster) * 100));
                        $lmLatePct = min(100 - $lmPresentPct, (int) round(($lmLate / $lmRoster) * 100));
                        $lmRem = (int) $liveMonitorData['remaining_seconds'];
                        $lmTimerStr = sprintf('%02d:%02d', intdiv($lmRem, 60), $lmRem % 60);
                    @endphp
                    <div class="tf-lm-head">
                        <div class="tf-lm-title-group">
                            <div class="tf-lm-title-row">
                                <span class="tf-pulse-dot" aria-hidden="true"></span>
                                <h2 id="liveMonitorHeading" class="tf-lm-title">Live Session Monitor</h2>
                                <span class="tf-code-pill">{{ $liveMonitorData['subject_code'] }}</span>
                            </div>
                            <p class="tf-lm-sub">{{ $liveMonitorData['subject_name'] }} &middot; {{ $liveMonitorData['room'] }}</p>
                        </div>

                        <div class="tf-lm-head-actions">
                            <span class="tf-pill tf-pill-live tf-mono" id="lmTimerPill" data-ends-at="{{ $liveMonitorData['session_ends_at'] }}">
                                <span class="tf-pulse-dot" aria-hidden="true"></span>
                                QR Active &middot; <span id="lmTimerClock">{{ $lmTimerStr }}</span>
                            </span>
                            <a href="{{ route('teacher.qr', $liveMonitorData['subject_code']) }}" class="tf-btn tf-btn-ghost tf-btn-sm">
                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M8 3H5a2 2 0 0 0-2 2v3"/><path d="M21 8V5a2 2 0 0 0-2-2h-3"/><path d="M3 16v3a2 2 0 0 0 2 2h3"/><path d="M16 21h3a2 2 0 0 0 2-2v-3"/></svg>
                                <span>Fullscreen QR</span>
                            </a>
                            <button type="button"
                                    id="lmEndSessionBtn"
                                    class="tf-btn tf-btn-danger-outline tf-btn-sm"
                                    data-session-id="{{ $liveMonitorData['session_id'] }}"
                                    data-subject-code="{{ $liveMonitorData['subject_code'] }}">
                                End Session
                            </button>
                        </div>
                    </div>

                    <div class="tf-lm-body">
                        <a href="{{ route('teacher.qr', $liveMonitorData['subject_code']) }}"
                           class="tf-lm-qr-frame"
                           aria-label="Open fullscreen QR for {{ $liveMonitorData['subject_code'] }}"
                           title="Click to open QR Studio">
                            <div id="dashLiveQrCanvas"
                                 class="tf-lm-qr-canvas"
                                 data-scan-url="{{ $liveMonitorData['scan_url'] ?? '' }}"></div>
                        </a>

                        <div class="tf-lm-metrics">
                            <div class="tf-lm-counters">
                                <div class="tf-lm-stat-box is-emerald">
                                    <span class="tf-lm-stat-num is-emerald tf-mono" id="lmPresentCount">{{ $lmPresent }}</span>
                                    <span class="tf-lm-stat-lbl is-emerald"><span class="tf-lm-dot is-emerald" aria-hidden="true"></span>Present</span>
                                </div>
                                <div class="tf-lm-stat-box is-amber">
                                    <span class="tf-lm-stat-num is-amber tf-mono" id="lmLateCount">{{ $lmLate }}</span>
                                    <span class="tf-lm-stat-lbl is-amber"><span class="tf-lm-dot is-amber" aria-hidden="true"></span>Late</span>
                                </div>
                                <div class="tf-lm-stat-box is-neutral">
                                    <span class="tf-lm-stat-num tf-mono" id="lmUnmarkedCount">{{ $lmUnmarked }}</span>
                                    <span class="tf-lm-stat-lbl"><span class="tf-lm-dot is-neutral" aria-hidden="true"></span>Unmarked</span>
                                </div>
                            </div>

                            <div class="tf-lm-progress-block">
                                <div class="tf-lm-progress-head">
                                    <span class="tf-lm-progress-meta" id="lmCheckedInMeta">
                                        Checked in ({{ $liveMonitorData['checked_in_count'] }}/{{ $liveMonitorData['roster_count'] }} students)
                                    </span>
                                    <span class="tf-lm-progress-pct tf-mono is-emerald" id="lmCheckedInPct">{{ $liveMonitorData['checked_in_pct'] }}%</span>
                                </div>
                                <div class="tf-lm-progress-bar" aria-hidden="true">
                                    <span class="tf-lm-seg-present" id="lmBarPresent" style="width: {{ $lmPresentPct }}%;"></span>
                                    <span class="tf-lm-seg-late" id="lmBarLate" style="width: {{ $lmLatePct }}%;"></span>
                                </div>
                            </div>
                        </div>

                        <div class="tf-lm-feed">
                            <div class="tf-lm-feed-head">
                                <span class="tf-lm-feed-title">Recent Check-Ins</span>
                                @if($liveMonitorData['gps_verified'])
                                    <span class="tf-lm-gps-pill">
                                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M20 10c0 6-8 12-8 12s-8-6-8-12a8 8 0 0 1 16 0Z"/><circle cx="12" cy="10" r="3"/></svg>
                                        <span>GPS Verified</span>
                                    </span>
                                @endif
                            </div>
                            <div class="tf-lm-feed-list" id="lmRecentFeed">
                                @forelse($liveMonitorData['recent_checkins'] as $ci)
                                    @php
                                        $ciInitials = collect(preg_split('/\s+/', trim((string) ($ci['name'] ?? 'S'))))
                                            ->filter()->take(2)->map(fn ($p) => strtoupper(mb_substr($p, 0, 1)))->implode('') ?: 'ST';
                                    @endphp
                                    <div class="tf-lm-feed-row">
                                        <div class="tf-lm-feed-user">
                                            <span class="tf-lm-feed-avatar" aria-hidden="true">{{ $ciInitials }}</span>
                                            <span class="tf-lm-feed-name">{{ $ci['name'] }}</span>
                                            <span class="tf-lm-feed-time tf-mono">&middot; {{ $ci['time'] }}</span>
                                        </div>
                                        <span class="tf-status-tag {{ $ci['status'] === 'Late' ? 'is-amber' : 'is-emerald' }}">{{ $ci['status'] }}</span>
                                    </div>
                                @empty
                                    <div class="tf-lm-feed-ready">
                                        <div class="tf-lm-ready-icon is-emerald" aria-hidden="true">
                                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M4.9 19.1C1 15.2 1 8.8 4.9 4.9"/><path d="M7.8 16.2c-2.3-2.3-2.3-6.1 0-8.5"/><circle cx="12" cy="12" r="2"/><path d="M16.2 7.8c2.3 2.3 2.3 6.1 0 8.5"/><path d="M19.1 4.9C23 8.8 23 15.1 19.1 19"/></svg>
                                        </div>
                                        <div class="tf-lm-ready-copy">
                                            <div class="tf-lm-ready-title">Listening for student scans&hellip;</div>
                                            <div class="tf-lm-ready-sub">Verified check-ins stream here live.</div>
                                        </div>
                                    </div>
                                @endforelse
                            </div>
                        </div>
                    </div>
                @else
                    @php
                        $todayOnTimeCount = max(0, (int) ($totalPresent ?? 0) - (int) ($totalLate ?? 0));
                        $todayLateCount = (int) ($totalLate ?? 0);
                        $todayAbsentCount = (int) ($totalAbsent ?? 0);
                        $todayLoggedTotal = $todayOnTimeCount + $todayLateCount + $todayAbsentCount;
                        $todayOnTimePct = $todayLoggedTotal > 0 ? (int) round(($todayOnTimeCount / $todayLoggedTotal) * 100) : 0;
                        $todayLatePct = $todayLoggedTotal > 0 ? (int) round(($todayLateCount / $todayLoggedTotal) * 100) : 0;
                        $todayAttendedPct = $todayLoggedTotal > 0 ? min(100, $todayOnTimePct + $todayLatePct) : 0;
                    @endphp
                    {{-- Standby Live Monitor when no active QR session is currently open --}}
                    <div class="tf-lm-head">
                        <div class="tf-lm-title-group">
                            <div class="tf-lm-title-row">
                                <span class="tf-standby-dot" aria-hidden="true"></span>
                                <h2 id="liveMonitorHeading" class="tf-lm-title">Live Session Monitor</h2>
                                @if($standbyRow)
                                    <span class="tf-code-pill">{{ $standbyRow->subject->code }}</span>
                                @endif
                            </div>
                            <p class="tf-lm-sub">
                                @if($standbyRow)
                                    {{ $standbyRow->subject->name }} &middot; {{ $standbyRow->room }}@if(!empty($standbyRow->subject->section)) &middot; Sec {{ $standbyRow->subject->section }}@endif
                                @else
                                    No live QR attendance session active right now
                                @endif
                            </p>
                        </div>

                        <div class="tf-lm-head-actions">
                            <span class="tf-lm-status-pill">
                                <span class="tf-lm-status-dot" aria-hidden="true"></span>
                                Standby
                            </span>
                            @if($standbyRow)
                                <a href="{{ route('teacher.classroom.show', $standbyRow->subject->code) }}" class="tf-btn tf-btn-ghost tf-btn-sm tf-lm-workspace-btn">
                                    <span>Open Class</span>
                                </a>
                            @endif
                            <a href="{{ $takeAttendanceUrl }}" class="tf-btn tf-btn-emerald tf-btn-sm">
                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect width="5" height="5" x="3" y="3" rx="1"/><rect width="5" height="5" x="16" y="3" rx="1"/><rect width="5" height="5" x="3" y="16" rx="1"/><path d="M21 16h-3a2 2 0 0 0-2 2v3"/><path d="M12 7v3a2 2 0 0 1-2 2H7"/></svg>
                                <span>Launch Live QR</span>
                            </a>
                        </div>
                    </div>

                    <div class="tf-lm-body is-standby">
                        <a href="{{ $takeAttendanceUrl }}" class="tf-lm-qr-standby" aria-label="Launch Live QR attendance session">
                            <span class="tf-lm-vf-corner is-tl" aria-hidden="true"></span>
                            <span class="tf-lm-vf-corner is-tr" aria-hidden="true"></span>
                            <span class="tf-lm-vf-corner is-bl" aria-hidden="true"></span>
                            <span class="tf-lm-vf-corner is-br" aria-hidden="true"></span>
                            <span class="tf-lm-qr-medallion" aria-hidden="true">
                                <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round"><rect width="5" height="5" x="3" y="3" rx="1"/><rect width="5" height="5" x="16" y="3" rx="1"/><rect width="5" height="5" x="3" y="16" rx="1"/><path d="M21 16h-3a2 2 0 0 0-2 2v3"/><path d="M21 21v.01"/><path d="M12 7v3a2 2 0 0 1-2 2H7"/><path d="M3 12h.01"/><path d="M12 3h.01"/><path d="M12 16v.01"/><path d="M16 12h1"/><path d="M21 12v.01"/><path d="M12 21v-1"/></svg>
                            </span>
                            <span class="tf-lm-qr-label">Start QR</span>
                            <span class="tf-lm-qr-hint">Open Studio</span>
                        </a>

                        <div class="tf-lm-metrics">
                            <div class="tf-lm-counters">
                                <div class="tf-lm-stat-box is-emerald">
                                    <span class="tf-lm-stat-num is-emerald tf-mono">{{ $todayOnTimeCount }}</span>
                                    <span class="tf-lm-stat-lbl is-emerald"><span class="tf-lm-dot is-emerald" aria-hidden="true"></span>Present</span>
                                </div>
                                <div class="tf-lm-stat-box is-amber">
                                    <span class="tf-lm-stat-num is-amber tf-mono">{{ $todayLateCount }}</span>
                                    <span class="tf-lm-stat-lbl is-amber"><span class="tf-lm-dot is-amber" aria-hidden="true"></span>Late</span>
                                </div>
                                <div class="tf-lm-stat-box is-neutral">
                                    <span class="tf-lm-stat-num tf-mono">{{ $todayAbsentCount }}</span>
                                    <span class="tf-lm-stat-lbl"><span class="tf-lm-dot is-neutral" aria-hidden="true"></span>Absent</span>
                                </div>
                            </div>

                            <div class="tf-lm-progress-block">
                                <div class="tf-lm-progress-head">
                                    <span class="tf-lm-progress-meta">
                                        Today's activity &middot; {{ $todayCount }} scheduled {{ \Illuminate\Support\Str::plural('session', $todayCount) }}
                                    </span>
                                    <span class="tf-lm-progress-pct tf-mono">{{ $todayAttendedPct }}%</span>
                                </div>
                                <div class="tf-lm-progress-bar" aria-hidden="true">
                                    <span class="tf-lm-seg-present" style="width: {{ $todayOnTimePct }}%;"></span>
                                    <span class="tf-lm-seg-late" style="width: {{ $todayLatePct }}%;"></span>
                                </div>
                            </div>
                        </div>

                        <div class="tf-lm-feed">
                            <div class="tf-lm-feed-head">
                                <span class="tf-lm-feed-title">Recent Check-Ins</span>
                                <span class="tf-lm-gps-pill">
                                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M20 10c0 6-8 12-8 12s-8-6-8-12a8 8 0 0 1 16 0Z"/><circle cx="12" cy="10" r="3"/></svg>
                                    <span>GPS Verified</span>
                                </span>
                            </div>
                            <div class="tf-lm-feed-list">
                                @forelse($standbyRecentCheckins as $ci)
                                    @php
                                        $ciInitials = collect(preg_split('/\s+/', trim((string) ($ci['name'] ?? 'S'))))
                                            ->filter()->take(2)->map(fn ($p) => strtoupper(mb_substr($p, 0, 1)))->implode('') ?: 'ST';
                                    @endphp
                                    <div class="tf-lm-feed-row">
                                        <div class="tf-lm-feed-user">
                                            <span class="tf-lm-feed-avatar" aria-hidden="true">{{ $ciInitials }}</span>
                                            <span class="tf-lm-feed-name">{{ $ci['name'] }}</span>
                                            <span class="tf-lm-feed-time tf-mono">&middot; {{ $ci['time'] }}</span>
                                        </div>
                                        <span class="tf-status-tag {{ $ci['status'] === 'Late' ? 'is-amber' : 'is-emerald' }}">{{ $ci['status'] }}</span>
                                    </div>
                                @empty
                                    <div class="tf-lm-feed-ready">
                                        <div class="tf-lm-ready-icon" aria-hidden="true">
                                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M4.9 19.1C1 15.2 1 8.8 4.9 4.9"/><path d="M7.8 16.2c-2.3-2.3-2.3-6.1 0-8.5"/><circle cx="12" cy="12" r="2"/><path d="M16.2 7.8c2.3 2.3 2.3 6.1 0 8.5"/><path d="M19.1 4.9C23 8.8 23 15.1 19.1 19"/></svg>
                                        </div>
                                        <div class="tf-lm-ready-copy">
                                            <div class="tf-lm-ready-title">Ready for live check-ins</div>
                                            <div class="tf-lm-ready-sub">Launch a QR session to stream verified scans.</div>
                                        </div>
                                    </div>
                                    <div class="tf-lm-ready-chips" aria-label="Session verification features">
                                        <span class="tf-lm-chip">
                                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10Z"/></svg>
                                            Campus Geofence
                                        </span>
                                        <span class="tf-lm-chip">
                                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M21 12a9 9 0 0 0-9-9 9.75 9.75 0 0 0-6.74 2.74L3 8"/><path d="M3 3v5h5"/><path d="M3 12a9 9 0 0 0 9 9 9.75 9.75 0 0 0 6.74-2.74L21 16"/><path d="M16 16h5v5"/></svg>
                                            Rotating QR
                                        </span>
                                    </div>
                                @endforelse
                            </div>
                        </div>
                    </div>
                @endif
            </section>

            {{-- 4B. Teaching Schedule with Interactive Today / Upcoming / All Tabs --}}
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
                            Today ({{ $todayCount }})
                        </button>
                        <button type="button"
                                class="tf-sched-tab"
                                role="tab"
                                aria-selected="false"
                                data-sched-tab="upcoming">
                            Upcoming ({{ $upcomingCount }})
                        </button>
                        <button type="button"
                                class="tf-sched-tab {{ $defaultScheduleTab === 'all' ? 'is-active' : '' }}"
                                role="tab"
                                aria-selected="{{ $defaultScheduleTab === 'all' ? 'true' : 'false' }}"
                                data-sched-tab="all">
                            All ({{ $totalClassesCount }})
                        </button>
                    </div>
                </div>

                @if($orderedAllRows->isNotEmpty())
                    <div class="tf-schedule-list" id="dashScheduleRows">
                        @foreach($orderedAllRows as $row)
                            @php
                                $cls = $row->subject;
                                $rowGroup = $row->isToday ? 'today' : 'upcoming';
                                $hideInitially = ($defaultScheduleTab === 'today' && !$row->isToday);
                                $isNextUpItem = ($nextUpCode === $cls->code) && $row->isToday && !$row->isLive;

                                $avgTone = $row->avgRate === null
                                    ? 'muted'
                                    : ($row->avgRate >= 80 ? 'emerald' : ($row->avgRate >= 65 ? 'amber' : 'danger'));
                            @endphp
                            <div class="tf-schedule-row {{ $row->isLive ? 'is-live-row' : '' }}"
                                 data-sched-group="{{ $rowGroup }}"
                                 @if($hideInitially) hidden @endif>
                                <div class="tf-schedule-info">
                                    <div class="tf-schedule-top">
                                        <span class="tf-code-pill">{{ $cls->code }}</span>
                                        <span class="tf-schedule-name">{{ $cls->name }}</span>

                                        @if($row->avgRate !== null)
                                            <span class="tf-mini-badge is-{{ $avgTone }} tf-mono">{{ $row->avgRate }}% avg</span>
                                        @else
                                            <span class="tf-mini-badge is-muted">No data</span>
                                        @endif

                                        @if($row->isLive)
                                            <span class="tf-mini-badge is-live">
                                                <span class="tf-pulse-dot" aria-hidden="true"></span>
                                                Live Now
                                            </span>
                                        @elseif($row->hasAttendanceToday)
                                            <span class="tf-mini-badge is-muted tf-mono">
                                                Completed &middot; {{ $row->attendanceTodayCount }}/{{ max($row->attendanceTodayCount, $row->rosterCount) }}
                                            </span>
                                        @elseif($isNextUpItem && $row->startFormatted)
                                            <span class="tf-mini-badge is-muted">Up Next &middot; {{ $row->startFormatted }}</span>
                                        @elseif($row->isEndedToday)
                                            <span class="tf-mini-badge is-muted">Ended &middot; No Session</span>
                                        @elseif($row->isToday && $row->startFormatted)
                                            <span class="tf-mini-badge is-muted">Today &middot; {{ $row->startFormatted }}</span>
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
                                        <span class="tf-mono">{{ $row->daysLabel }} &middot; {{ $row->timeWindow }}</span>
                                    </div>
                                </div>

                                <div class="tf-schedule-actions">
                                    <a href="{{ route('teacher.classroom.show', ['subjectCode' => $cls->code, 'tab' => 'records', 'date' => $targetCarbon->toDateString()]) }}"
                                       class="tf-btn tf-btn-ghost tf-btn-sm">
                                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect width="8" height="4" x="8" y="2" rx="1" ry="1"/><path d="M16 4h2a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2h2"/></svg>
                                        <span>Records</span>
                                    </a>
                                    <a href="{{ route('teacher.qr', $cls->code) }}"
                                       class="tf-btn {{ $row->isLive ? 'tf-btn-emerald' : 'tf-btn-ghost' }} tf-btn-sm">
                                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect width="5" height="5" x="3" y="3" rx="1"/><rect width="5" height="5" x="16" y="3" rx="1"/><rect width="5" height="5" x="3" y="16" rx="1"/><path d="M21 16h-3a2 2 0 0 0-2 2v3"/><path d="M12 7v3a2 2 0 0 1-2 2H7"/></svg>
                                        <span>{{ $row->isLive ? 'View Live QR' : 'Launch QR' }}</span>
                                    </a>
                                </div>
                            </div>
                        @endforeach

                        <div class="tf-sched-tab-empty" id="dashScheduleEmpty" hidden>
                            <p>No classes scheduled in this view.</p>
                            <button type="button" class="tf-link-accent tf-btn-link" data-sched-tab="all">Show all {{ $totalClassesCount }} classes</button>
                        </div>
                    </div>
                @else
                    <div class="empty-state">
                        <i class="bi bi-journal-bookmark" aria-hidden="true"></i>
                        <h3>No classes assigned yet</h3>
                        <p style="font-size:12.5px;max-width:420px;margin:0 auto 14px;">Create your first assigned class to unlock live QR attendance sessions, class rosters, and attendance analytics.</p>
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
                    <span class="tf-mono" style="color:var(--tf-text-muted);">
                        {{ $totalClassesCount }} {{ \Illuminate\Support\Str::plural('class', $totalClassesCount) }} total
                    </span>
                </div>
            </section>
        </div>

        {{-- RIGHT UTILITY RAIL: Next Up Spotlight, Needs Attention, Excuse Submissions, Upcoming on Calendar --}}
        <aside class="tf-dash-rail" aria-label="Teaching priorities">
            {{-- 4C. Next Up Spotlight --}}
            <section class="tf-card tf-rail-card" aria-labelledby="nextUpHeading">
                <div class="tf-rail-head">
                    <h2 id="nextUpHeading" class="tf-rail-title">Next Up Spotlight</h2>
                    @if($nextUpRow)
                        <span class="tf-rail-pill">Next Up &middot; {{ $nextUpRow->nextTimeLabel }}</span>
                    @endif
                </div>
                <div class="tf-rail-body">
                    @if($nextUpRow)
                        <div class="tf-spotlight-title">{{ $nextUpRow->subject->code }} &middot; {{ $nextUpRow->subject->name }}</div>
                        <div class="tf-spotlight-meta">
                            {{ $nextUpRow->room }}@if(!empty($nextUpRow->subject->section)) &middot; Sec {{ $nextUpRow->subject->section }}@endif &middot; {{ $nextUpRow->daysLabel }} &middot; {{ $nextUpRow->timeWindow }}
                        </div>
                        <div class="tf-spotlight-actions">
                            <a href="{{ route('teacher.qr', $nextUpRow->subject->code) }}" class="tf-btn tf-btn-ghost tf-btn-sm">
                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect width="5" height="5" x="3" y="3" rx="1"/><rect width="5" height="5" x="16" y="3" rx="1"/><rect width="5" height="5" x="3" y="16" rx="1"/><path d="M21 16h-3a2 2 0 0 0-2 2v3"/></svg>
                                <span>Pre-generate QR</span>
                            </a>
                            <a href="{{ route('teacher.classroom.show', ['subjectCode' => $nextUpRow->subject->code, 'tab' => 'roster']) }}" class="tf-btn tf-btn-ghost tf-btn-sm">
                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M22 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/></svg>
                                <span>Roster</span>
                            </a>
                        </div>
                    @else
                        <div class="tf-spotlight-meta">No upcoming classes scheduled yet.</div>
                        <div class="tf-spotlight-actions">
                            <a href="{{ route('teacher.subjects.create') }}" class="tf-btn tf-btn-ghost tf-btn-sm">+ Add Subject</a>
                        </div>
                    @endif
                </div>
            </section>

            {{-- 4D. Needs Attention --}}
            <section class="tf-card tf-rail-card" aria-labelledby="needsAttentionHeading">
                <div class="tf-rail-head">
                    <h2 id="needsAttentionHeading" class="tf-rail-title">Needs Attention</h2>
                </div>
                <div class="tf-attention-list">
                    @forelse($watchlistClasses as $attSub)
                        @php $isCritical = $attSub->overall_rate < 65; @endphp
                        <div class="tf-attention-row">
                            <div class="tf-attention-info">
                                <div class="tf-attention-badges">
                                    <span class="tf-code-pill">{{ $attSub->code }}</span>
                                    <span class="tf-mini-badge {{ $isCritical ? 'is-danger' : 'is-amber' }} tf-mono">{{ $attSub->overall_rate }}% avg</span>
                                </div>
                                <div class="tf-attention-name">
                                    {{ $attSub->name }}@if(!empty($attSub->section)) &middot; Sec {{ $attSub->section }}@endif
                                </div>
                            </div>
                            <a href="{{ route('teacher.classroom.show', ['subjectCode' => $attSub->code, 'tab' => 'records']) }}" class="tf-link-accent tf-review-link">
                                Review &rarr;
                            </a>
                        </div>
                    @empty
                        <div class="tf-rail-caughtup">
                            <span class="tf-caughtup-icon" aria-hidden="true">
                                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><path d="m9 12 2 2 4-4"/></svg>
                            </span>
                            <div>
                                <div class="tf-caughtup-title">All classes on track</div>
                                <div class="tf-caughtup-sub">No classes below 65% attendance.</div>
                            </div>
                        </div>
                    @endforelse
                </div>
            </section>

            {{-- 4E. Excuse Submissions (Compact Caught-Up Row OR Inline Approve/Decline Queue) --}}
            <section class="tf-card tf-rail-card" aria-labelledby="teacherExcuseQueueHeading">
                @if($pendingItems->isEmpty())
                    <div class="tf-excuse-compact-row">
                        <div class="tf-excuse-compact-left">
                            <span class="tf-caughtup-icon" aria-hidden="true">
                                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><path d="m9 12 2 2 4-4"/></svg>
                            </span>
                            <div>
                                <h2 id="teacherExcuseQueueHeading" class="tf-caughtup-title">Excuse Submissions</h2>
                                <div class="tf-caughtup-sub">All caught up &middot; <span id="kpiPendingReq">{{ $pendingExcusesCountVal }}</span> pending</div>
                            </div>
                        </div>
                        <a href="{{ route('teacher.excuse.reviews') }}" class="tf-link-accent">View all &rarr;</a>
                    </div>
                @else
                    <div class="tf-rail-head">
                        <div class="d-flex align-items-center gap-2">
                            <h2 id="teacherExcuseQueueHeading" class="tf-rail-title">Excuse Submissions</h2>
                            <span id="kpiPendingReq" class="tf-oc-badge">{{ $pendingExcusesCountVal }}</span>
                        </div>
                        <a href="{{ route('teacher.excuse.reviews') }}" class="tf-link-accent">View all &rarr;</a>
                    </div>

                    <div class="tf-excuse-queue" id="dashExcuseQueue">
                        @foreach($pendingItems as $ex)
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
                                </div>
                            </div>
                        @endforeach
                    </div>
                @endif
            </section>

            {{-- 4F. Upcoming on Calendar --}}
            <section class="tf-card tf-rail-card" aria-labelledby="upcomingCalendarHeading">
                <div class="tf-rail-head">
                    <h2 id="upcomingCalendarHeading" class="tf-rail-title">Upcoming on Calendar</h2>
                    <a href="{{ route('teacher.calendar') }}" class="tf-link-accent">Calendar &rarr;</a>
                </div>
                <div class="tf-cal-list">
                    @forelse($upcomingCalendarItems as $calEvt)
                        @php
                            $evtCarbon = $calEvt->date instanceof \DateTimeInterface
                                ? \Carbon\Carbon::instance($calEvt->date)
                                : \Carbon\Carbon::parse($calEvt->date);
                            $evtSub = trim((string) ($calEvt->description ?: $calEvt->type_label ?: 'Campus Event'));
                        @endphp
                        <a href="{{ route('teacher.calendar') }}" class="tf-cal-row">
                            <div class="tf-cal-date-box" aria-hidden="true">
                                <span class="tf-cal-month">{{ strtoupper($evtCarbon->format('M')) }}</span>
                                <span class="tf-cal-day tf-mono">{{ $evtCarbon->format('j') }}</span>
                            </div>
                            <div class="tf-cal-copy">
                                <div class="tf-cal-name">{{ $calEvt->name }}</div>
                                <div class="tf-cal-sub">{{ \Illuminate\Support\Str::limit($evtSub, 52) }}</div>
                            </div>
                        </a>
                    @empty
                        <div class="tf-cal-empty">No upcoming holidays or academic events.</div>
                    @endforelse
                </div>
            </section>
        </aside>
    </div>
</div>
@endsection

@section('scripts')
@if($liveMonitorData)
<script @cspNonce src="{{ asset('js/qrcode.min.js') }}"></script>
@endif
<script @cspNonce>
// Real-time campus clock (paused when tab is backgrounded)
(function() {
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

// Teaching Schedule filter tabs (Today / Upcoming / All)
(function () {
    const tabs = document.querySelectorAll('[data-sched-tab]');
    const rows = document.querySelectorAll('#dashScheduleRows [data-sched-group]');
    const emptyEl = document.getElementById('dashScheduleEmpty');
    if (!tabs.length || !rows.length) return;

    function applyTab(target) {
        tabs.forEach((btn) => {
            if (btn.getAttribute('role') !== 'tab') return;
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
})();

// Live Session Monitor: QR code rendering, countdown timer, live clock-in polling, and End Session
(function () {
    const qrHost = document.getElementById('dashLiveQrCanvas');
    if (qrHost && qrHost.dataset.scanUrl && typeof window.QRCode === 'function') {
        try {
            qrHost.replaceChildren();
            new window.QRCode(qrHost, {
                text: qrHost.dataset.scanUrl,
                width: 92,
                height: 92,
                colorDark: '#180C10',
                colorLight: '#FFFFFF',
                correctLevel: window.QRCode.CorrectLevel ? window.QRCode.CorrectLevel.M : 0,
            });
        } catch (e) {}
    }

    const timerPill = document.getElementById('lmTimerPill');
    const timerClock = document.getElementById('lmTimerClock');
    if (timerPill && timerClock && timerPill.dataset.endsAt) {
        const endsAtSec = Number(timerPill.dataset.endsAt);
        const updateTimer = () => {
            if (document.hidden) return;
            const diff = Math.max(0, Math.floor(endsAtSec - (Date.now() / 1000)));
            const m = Math.floor(diff / 60);
            const s = diff % 60;
            timerClock.textContent = String(m).padStart(2, '0') + ':' + String(s).padStart(2, '0');
            if (diff <= 0) clearInterval(timerId);
        };
        const timerId = setInterval(updateTimer, 1000);
        updateTimer();
    }

    const endBtn = document.getElementById('lmEndSessionBtn');
    if (endBtn) {
        const sessionId = endBtn.dataset.sessionId;
        const subjectCode = endBtn.dataset.subjectCode || '';

        // Poll live clock-ins every 12s while visible
        if (sessionId) {
            const pollClockins = async () => {
                if (document.hidden) return;
                try {
                    const res = await fetch(`{{ route('teacher.qr.clockins') }}?session_id=${encodeURIComponent(sessionId)}`, {
                        headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                    });
                    if (!res.ok) return;
                    const payload = await res.json();
                    const list = Array.isArray(payload.clockins) ? payload.clockins : [];
                    const stats = payload.stats || {};
                    const presentCount = list.filter((c) => c.status === 'Present').length;
                    const lateCount = list.filter((c) => c.status === 'Late').length;
                    const totalStudents = Number(stats.total_students || 0);
                    const checkedIn = presentCount + lateCount;
                    const unmarked = Math.max(0, totalStudents - checkedIn);
                    const pct = totalStudents > 0 ? Math.round((checkedIn / totalStudents) * 100) : 0;

                    const elP = document.getElementById('lmPresentCount');
                    const elL = document.getElementById('lmLateCount');
                    const elU = document.getElementById('lmUnmarkedCount');
                    const elMeta = document.getElementById('lmCheckedInMeta');
                    const elPct = document.getElementById('lmCheckedInPct');
                    const elBarP = document.getElementById('lmBarPresent');
                    const elBarL = document.getElementById('lmBarLate');
                    if (elP) elP.textContent = String(presentCount);
                    if (elL) elL.textContent = String(lateCount);
                    if (elU) elU.textContent = String(unmarked);
                    if (elMeta) elMeta.textContent = `Checked in (${checkedIn}/${totalStudents} students)`;
                    if (elPct) elPct.textContent = `${pct}%`;
                    if (elBarP && totalStudents > 0) elBarP.style.width = `${Math.min(100, Math.round((presentCount / totalStudents) * 100))}%`;
                    if (elBarL && totalStudents > 0) elBarL.style.width = `${Math.min(100, Math.round((lateCount / totalStudents) * 100))}%`;

                    const feed = document.getElementById('lmRecentFeed');
                    if (feed && list.length > 0) {
                        feed.replaceChildren();
                        list.slice(0, 3).forEach((item) => {
                            const row = document.createElement('div');
                            row.className = 'tf-lm-feed-row';
                            const userWrap = document.createElement('div');
                            userWrap.className = 'tf-lm-feed-user';
                            const rawName = String(item.student_name || item.name || 'Student').trim();
                            const initials = rawName.split(/\s+/).filter(Boolean).slice(0, 2).map((p) => p.charAt(0).toUpperCase()).join('') || 'ST';
                            const av = document.createElement('span');
                            av.className = 'tf-lm-feed-avatar';
                            av.setAttribute('aria-hidden', 'true');
                            av.textContent = initials;
                            const nameSpan = document.createElement('span');
                            nameSpan.className = 'tf-lm-feed-name';
                            nameSpan.textContent = rawName;
                            const timeSpan = document.createElement('span');
                            timeSpan.className = 'tf-lm-feed-time tf-mono';
                            timeSpan.textContent = ' · ' + (item.time_in || item.time || '');
                            userWrap.append(av, nameSpan, timeSpan);
                            const badge = document.createElement('span');
                            badge.className = 'tf-status-tag ' + (item.status === 'Late' ? 'is-amber' : 'is-emerald');
                            badge.textContent = item.status || 'Present';
                            row.append(userWrap, badge);
                            feed.appendChild(row);
                        });
                    }
                } catch (e) {}
            };
            setInterval(pollClockins, 12000);
        }

        endBtn.addEventListener('click', async () => {
            if (endBtn.disabled) return;
            if (typeof window.tfConfirm === 'function') {
                const res = await window.tfConfirm({
                    title: 'End Live QR Session?',
                    subtitle: subjectCode,
                    message: 'Students will no longer be able to scan or enter this session code once ended.',
                    confirmText: 'End Session',
                    tone: 'danger',
                });
                if (!res.confirmed) return;
            }
            endBtn.disabled = true;
            endBtn.textContent = 'Ending…';
            try {
                const csrf = document.querySelector('meta[name="csrf-token"]')?.content || '';
                const res = await fetch('{{ route('teacher.qr.stop') }}', {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'Accept': 'application/json',
                        'X-CSRF-TOKEN': csrf,
                        'X-Requested-With': 'XMLHttpRequest',
                    },
                    body: JSON.stringify({ session_id: Number(sessionId), subject_code: subjectCode }),
                });
                if (res.ok) {
                    window.location.reload();
                    return;
                }
            } catch (e) {}
            endBtn.disabled = false;
            endBtn.textContent = 'End Session';
        });
    }
})();

// Guard inline Dashboard excuse Approve / Decline forms against accidental taps & double-submits
(function () {
    document.querySelectorAll('[data-dash-excuse-form]').forEach((form) => {
        form.addEventListener('submit', async (e) => {
            if (form.dataset.confirmed === 'true') return;
            e.preventDefault();
            if (form.dataset.submitting === 'true') return;

            const mode = form.getAttribute('data-dash-excuse-form');
            const student = form.getAttribute('data-student-name') || 'this student';
            const subject = form.getAttribute('data-subject-code') || 'this class';
            const btn = form.querySelector('button[type="submit"]');

            if (typeof window.tfConfirm === 'function') {
                const isDecline = mode === 'decline';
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
            }

            form.dataset.submitting = 'true';
            form.dataset.confirmed = 'true';
            if (btn) btn.disabled = true;
            form.submit();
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
