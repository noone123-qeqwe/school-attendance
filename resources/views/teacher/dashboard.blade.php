@extends('layouts.app')
@section('page-title', 'Dashboard')

@section('content')
@php
    $teacherUser = Auth::user();
    $shell = $teacherShellData ?? [
        'initials' => 'FC',
        'department' => $teacherUser?->department ?: 'Faculty',
        'employeeId' => $teacherUser?->employee_id ?: '',
    ];
    $todayCollection = collect($todayClasses ?? []);
    $subjectsCollection = collect($teacherSubjects ?? []);
    $pendingExcusesCountVal = (int) ($pendingExcuses ?? 0);
    $pendingItems = collect($pendingExcuseItems ?? []);

    $greetHour = now()->hour;
    $greeting = $greetHour < 12 ? 'Good Morning' : ($greetHour < 17 ? 'Good Afternoon' : 'Good Evening');
    $hasCustomAvatar = !empty($teacherUser?->profile_image);
    $avatarUrl = $hasCustomAvatar ? $teacherUser->profile_photo_url_with_version : null;

    $targetCarbon = $targetDate ?? now();
    $dayName = $targetCarbon->format('l');
    $isViewingToday = $targetCarbon->isToday();
    $nowTime = now();
    $recordedTodayCount = $todayCollection->where('has_attendance_today', true)->count();

    $dayShortMap = [
        'Monday' => 'Mon',
        'Tuesday' => 'Tue',
        'Wednesday' => 'Wed',
        'Thursday' => 'Thu',
        'Friday' => 'Fri',
        'Saturday' => 'Sat',
        'Sunday' => 'Sun',
    ];

    $todayLookup = $todayCollection->keyBy('code');

    // Prioritize today's scheduled classes first, then remaining assigned classes
    $orderedSubjects = $subjectsCollection->sortByDesc(fn ($s) => $todayLookup->has($s->code) ? 1 : 0)->values();

    $scheduleRows = $orderedSubjects->map(function ($cls) use ($todayLookup, $dayName, $isViewingToday, $nowTime, $dayShortMap) {
        $todayEntry = $todayLookup->get($cls->code);
        $isTodayClass = $todayEntry !== null;
        $daySched = $cls->schedules->firstWhere('day', $dayName) ?? $cls->schedules->first();
        $roomName = trim((string) ($daySched?->room ?? $cls->room ?? ''));
        $roomDisplay = ($roomName !== '' && strtoupper($roomName) !== 'TBA') ? $roomName : 'Room TBA';

        $daysList = $cls->schedules->pluck('day')->unique()->map(fn ($d) => $dayShortMap[$d] ?? $d)->values()->all();
        $daysLabel = !empty($daysList) ? implode('/', $daysList) : 'Schedule TBA';

        $hasTimes = !empty($daySched?->start_time) && !empty($daySched?->end_time);
        $startAt = $hasTimes ? \Carbon\Carbon::parse($daySched->start_time) : null;
        $endAt = $hasTimes ? \Carbon\Carbon::parse($daySched->end_time) : null;
        $timeWindow = ($startAt && $endAt)
            ? $startAt->format('g:i A') . ' – ' . $endAt->format('g:i A')
            : 'Flexible';

        $isLive = $isTodayClass && $hasTimes && $isViewingToday && $nowTime->between($startAt, $endAt);
        $hasAttendanceToday = (bool) ($todayEntry->has_attendance_today ?? false);
        $attendanceTodayCount = (int) ($todayEntry->attendance_count_today ?? 0);
        $classHealth = $hasAttendanceToday
            ? (int) ($todayEntry->class_health ?? 0)
            : ($cls->overall_rate ?? null);

        $firstDayShort = $daysList[0] ?? 'Next';
        $opensLabel = $startAt ? ('Opens ' . $firstDayShort . ' ' . $startAt->format('g:i A')) : 'Scheduled';

        return (object) [
            'subject' => $cls,
            'isToday' => $isTodayClass,
            'isLive' => $isLive,
            'hasAttendanceToday' => $hasAttendanceToday,
            'attendanceTodayCount' => $attendanceTodayCount,
            'room' => $roomDisplay,
            'daysLabel' => $daysLabel,
            'timeWindow' => $timeWindow,
            'opensLabel' => $opensLabel,
            'avgRate' => $classHealth,
        ];
    });

    $hasLiveSession = $scheduleRows->contains(fn ($r) => $r->isLive);
    $deptShort = trim((string) ($teacherUser?->department ?: 'Faculty'));
    $semNumber = (int) ($subjectsCollection->first()?->semester ?? (now()->month >= 1 && now()->month <= 5 ? 2 : 1));
    $avgRateDisplay = isset($overallAttendanceRate) && $overallAttendanceRate !== null
        ? $overallAttendanceRate . '%'
        : '—';
@endphp

<div class="tf-dash-stack">
    {{-- ── 1. Hero Identity Command Bar (Desktop) + Compact Masthead (Mobile) ── --}}
    <header class="tf-hero" aria-label="Faculty overview">
        {{-- Mobile-only compact header matching FftdjXG1qY0Y --}}
        <div class="tf-hero-mobile-head">
            <div style="min-width:0;">
                <p class="tf-mobile-fac-meta">
                    {{ $teacherUser->employee_id ? $teacherUser->employee_id . ' · ' : '' }}{{ $deptShort }}
                </p>
                <h2 class="tf-mobile-fac-name">{{ $teacherUser->name }}</h2>
            </div>
            <span class="tf-mobile-sem-pill">Sem {{ $semNumber }}</span>
        </div>

        {{-- Desktop full faculty identity bar matching ZDWMnDAY80or --}}
        <div class="tf-hero-left">
            <div class="tf-hero-avatar-wrap">
                <div class="tf-hero-avatar" id="dashAvatar">
                    @if($hasCustomAvatar)
                        <img src="{{ $avatarUrl }}" alt="{{ $teacherUser->name }}">
                    @else
                        {{ $shell['initials'] }}
                    @endif
                </div>
                <span class="tf-hero-live-dot" title="Active Faculty" aria-hidden="true"></span>
            </div>

            <div class="tf-hero-copy">
                <div class="tf-hero-kicker">
                    <span class="d-inline-flex align-items-center gap-1">
                        <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="4"/><path d="M12 2v2"/><path d="M12 20v2"/><path d="m4.93 4.93 1.41 1.41"/><path d="m17.66 17.66 1.41 1.41"/><path d="M2 12h2"/><path d="M20 12h2"/><path d="m6.34 17.66-1.41 1.41"/><path d="m19.07 4.93-1.41 1.41"/></svg>
                        <span>{{ $greeting }}</span>
                    </span>
                    <span class="sep" aria-hidden="true">&middot;</span>
                    <span id="teacherDate" class="tf-hero-date">{{ $targetCarbon->format('D, M j, Y') }}</span>
                    <span id="teacherClock" class="tf-hero-clock tf-mono" title="Campus Local Time">{{ now()->format('g:i A') }}</span>
                </div>

                <div class="tf-hero-title-row">
                    <h1 class="tf-hero-name">{{ $teacherUser->name }}</h1>
                    @if(!empty($teacherUser->employee_id))
                        <span class="tf-hero-id-pill">{{ $teacherUser->employee_id }}</span>
                    @endif
                    <span class="tf-hero-meta">
                        {{ $deptShort }}
                        &middot; <span id="kpiClasses">{{ $subjectsCollection->count() }}</span> {{ \Illuminate\Support\Str::plural('Class', $subjectsCollection->count()) }}
                        &middot; {{ (int) ($totalStudents ?? 0) }} {{ \Illuminate\Support\Str::plural('Student', (int) ($totalStudents ?? 0)) }}
                        @if($avgRateDisplay !== '—')
                            &middot; <span class="is-good">{{ $avgRateDisplay }} Avg</span>
                        @endif
                    </span>
                </div>
            </div>
        </div>

        <div class="tf-hero-actions">
            <a href="{{ route('teacher.classroom.index', ['task' => 'attendance']) }}" id="dashLaunchQrBtn" class="tf-btn tf-btn-primary">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect width="5" height="5" x="3" y="3" rx="1"/><rect width="5" height="5" x="16" y="3" rx="1"/><rect width="5" height="5" x="3" y="16" rx="1"/><path d="M21 16h-3a2 2 0 0 0-2 2v3"/><path d="M21 21v.01"/><path d="M12 7v3a2 2 0 0 1-2 2H7"/><path d="M3 12h.01"/><path d="M12 3h.01"/><path d="M12 16v.01"/><path d="M16 12h1"/><path d="M21 12v.01"/><path d="M12 21v-1"/></svg>
                <span>Take Attendance</span>
            </a>
            <a href="{{ route('teacher.reports.pdf') }}" target="_blank" rel="noopener" id="dashExportReportBtn" class="tf-btn tf-btn-ghost">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" x2="12" y1="15" y2="3"/></svg>
                <span>Download Report</span>
            </a>
        </div>
    </header>

    {{-- ── 2. Mobile 2x2 Compact KPI Bento Grid (Matches Mobile Reference) ── --}}
    <div class="tf-mobile-kpi-grid" aria-label="Faculty summary metrics">
        <a href="{{ route('teacher.classroom.index') }}" class="tf-kpi-tile">
            <span class="tf-kpi-lbl">My Classes</span>
            <span class="tf-kpi-val">{{ $subjectsCollection->count() }}</span>
            <span class="tf-kpi-sub is-emerald">{{ $todayCollection->count() > 0 ? $todayCollection->count() . ' scheduled today' : 'All sections active' }}</span>
        </a>
        <a href="{{ route('teacher.students') }}" class="tf-kpi-tile">
            <span class="tf-kpi-lbl">Enrolled Students</span>
            <span class="tf-kpi-val">{{ (int) ($totalStudents ?? 0) }}</span>
            <span class="tf-kpi-sub">Across {{ $subjectsCollection->count() }} {{ \Illuminate\Support\Str::plural('subject', $subjectsCollection->count()) }}</span>
        </a>
        <a href="{{ route('teacher.reports') }}" class="tf-kpi-tile">
            <span class="tf-kpi-lbl">Avg Attendance</span>
            <span class="tf-kpi-val">{{ $avgRateDisplay }}</span>
            <span class="tf-kpi-sub is-emerald">{{ $recordedTodayCount }}/{{ $todayCollection->count() }} recorded today</span>
        </a>
        <a href="{{ route('teacher.excuse.reviews') }}" id="kpiExcusesBtn" class="tf-kpi-tile">
            <div class="tf-kpi-tile-top">
                <span class="tf-kpi-lbl">Pending Excuses</span>
                @if($pendingExcusesCountVal > 0)
                    <span class="tf-oc-badge">{{ $pendingExcusesCountVal }}</span>
                @endif
            </div>
            <span class="tf-kpi-val">{{ $pendingExcusesCountVal }}</span>
            <span class="tf-kpi-sub is-rose">Tap to review</span>
        </a>
    </div>

    {{-- ── 3. Contextual Alert Rail (Live Echo Hooks) ────────────────────── --}}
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

    {{-- ── 4. Focused Two-Column Faculty Workspace (8 cols / 4 cols) ─────── --}}
    <div class="tf-dash-grid">
        {{-- Left Column: Teaching Schedule & Live Sessions --}}
        <section class="tf-card" aria-labelledby="teacherTodayHeading">
            <div class="tf-card-head">
                <div class="d-flex flex-wrap align-items-center gap-2">
                    <span class="tf-pulse-dot" aria-hidden="true"></span>
                    <h2 id="teacherTodayHeading" class="tf-card-title">
                        {{ $hasLiveSession ? 'Class in Progress · Teaching Schedule' : 'Teaching Schedule & Live Sessions' }}
                    </h2>
                    @if($todayCollection->isNotEmpty())
                        <span class="tf-pill tf-pill-muted tf-mono">{{ $recordedTodayCount }}/{{ $todayCollection->count() }} today</span>
                    @endif
                </div>
                <div class="d-flex align-items-center gap-3">
                    <a href="{{ route('teacher.subjects.create') }}" class="tf-link-accent">+ Add Class</a>
                    <a href="{{ route('teacher.classroom.index') }}" class="tf-link-muted">All classes &rarr;</a>
                </div>
            </div>

            @if($scheduleRows->isNotEmpty())
                <div class="tf-schedule-list" id="dashScheduleRows">
                    @foreach($scheduleRows as $idx => $row)
                        @php $cls = $row->subject; @endphp
                        <div class="tf-schedule-row">
                            <div class="tf-schedule-info">
                                <div class="tf-schedule-top">
                                    <span class="tf-code-pill">{{ $cls->code }}</span>
                                    <span class="tf-schedule-name">{{ $cls->name }}</span>
                                    @if($row->isLive)
                                        <span class="tf-pill tf-pill-live">
                                            <span class="tf-pulse-dot" aria-hidden="true"></span>
                                            In Session
                                        </span>
                                    @elseif($row->hasAttendanceToday)
                                        <span class="tf-pill tf-pill-live">
                                            Recorded &middot; {{ $row->attendanceTodayCount }} in
                                        </span>
                                    @elseif($row->isToday)
                                        <span class="tf-pill tf-pill-amber">Today &middot; {{ $row->timeWindow }}</span>
                                    @else
                                        <span class="tf-pill tf-pill-muted tf-mono">{{ $row->opensLabel }}</span>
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
                                    @if($row->avgRate !== null)
                                        <span class="avg">{{ $row->avgRate }}% avg</span>
                                    @endif
                                </div>
                            </div>

                            <div class="tf-schedule-actions">
                                <a href="{{ route('teacher.classroom.show', ['subjectCode' => $cls->code, 'tab' => 'records', 'date' => $targetCarbon->toDateString()]) }}"
                                   class="tf-btn tf-btn-ghost tf-btn-sm">
                                    Records
                                </a>
                                <a href="{{ route('teacher.qr', $cls->code) }}"
                                   class="tf-btn {{ ($row->isLive || $row->isToday) ? 'tf-btn-primary' : 'tf-btn-maroon' }} tf-btn-sm">
                                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect width="5" height="5" x="3" y="3" rx="1"/><rect width="5" height="5" x="16" y="3" rx="1"/><rect width="5" height="5" x="3" y="16" rx="1"/><path d="M21 16h-3a2 2 0 0 0-2 2v3"/><path d="M21 21v.01"/><path d="M12 7v3a2 2 0 0 1-2 2H7"/></svg>
                                    <span>Launch QR</span>
                                </a>
                            </div>
                        </div>
                    @endforeach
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
                    <a href="{{ route('teacher.classroom.index', ['task' => 'records']) }}" class="tf-stage-link">
                        <i class="bi bi-clipboard-check" aria-hidden="true"></i> Class Records
                    </a>
                    <a href="{{ route('teacher.students') }}" class="tf-stage-link">
                        <i class="bi bi-people" aria-hidden="true"></i> Student Record
                    </a>
                    <a href="{{ route('teacher.reports') }}" class="tf-stage-link">
                        <i class="bi bi-bar-chart-line" aria-hidden="true"></i> Reports
                    </a>
                </div>
                <span class="tf-mono" style="color:var(--tf-text-muted);">
                    {{ $subjectsCollection->count() }} {{ \Illuminate\Support\Str::plural('class', $subjectsCollection->count()) }} total
                </span>
            </div>
        </section>

        {{-- Right Column: Pending Excuse Submissions (Inline Approve/Decline) --}}
        <section class="tf-card" aria-labelledby="teacherExcuseQueueHeading">
            <div class="tf-card-head">
                <div class="d-flex align-items-center gap-2">
                    <h2 id="teacherExcuseQueueHeading" class="tf-card-title">Excuse Submissions</h2>
                    <span id="kpiPendingReq" class="tf-oc-badge">{{ $pendingExcusesCountVal }}</span>
                </div>
                <a href="{{ route('teacher.excuse.reviews') }}" class="tf-link-accent">View all &rarr;</a>
            </div>

            @if($pendingItems->isNotEmpty())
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
                            <div class="tf-excuse-subject">
                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M2 3h6a4 4 0 0 1 4 4v14a3 3 0 0 0-3-3H2z"/><path d="M22 3h-6a4 4 0 0 0-4 4v14a3 3 0 0 1 3-3h7z"/></svg>
                                <span style="overflow:hidden;text-overflow:ellipsis;white-space:nowrap;">{{ $exSubjectName }}</span>
                            </div>
                            <div class="tf-excuse-meta">
                                {{ $ex->reason }} &middot; {{ $exDate }}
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
            @else
                <div class="empty-state" style="padding:36px 18px;">
                    <i class="bi bi-check2-circle" style="color:var(--tf-emerald);" aria-hidden="true"></i>
                    <h3>All caught up</h3>
                    <p style="font-size:12px;margin:0;">No pending student excuse submissions awaiting review.</p>
                </div>
            @endif
        </section>
    </div>
</div>
@endsection

@section('scripts')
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
