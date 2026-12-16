@extends('layouts.app')

@section('page-title', 'Dashboard')

@section('content')
@php
    $user = Auth::user();
    $shell = $studentShellData ?? ['initials' => 'ST', 'shortName' => $user->name];
    $hasCustomAvatar = !empty($user->profile_image);
    $avatarUrl = $hasCustomAvatar ? $user->profile_photo_url_with_version : null;

    $hourNow = now()->hour;
    $greetingText = $hourNow < 12 ? 'Good Morning' : ($hourNow < 18 ? 'Good Afternoon' : 'Good Evening');
    $courseMeta = collect([
        $user->course,
        $user->year_level ? 'Year ' . $user->year_level : null,
        $user->semester ? 'Sem ' . $user->semester : null,
    ])->filter()->implode(' · ');

    $mobileCourseMeta = collect([
        $user->student_number ? 'ID ' . $user->student_number : null,
        trim(($user->course ?? '') . ' ' . ($user->year_level ?? '') . ($user->section ? '-' . $user->section : '')),
    ])->filter()->implode(' · ');

    $atRiskSubjects = $attendanceStanding['at_risk_subjects'] ?? [];
    $attentionCount = ($deviceLocked ? 1 : 0) + $activeWarnings->count() + $unresolvedAbsencesCount + count($atRiskSubjects);
@endphp

<div class="sf-dash-stack">
    @include('partials.missing-section-notice')

    @if($assistantLiveSessions->isNotEmpty())
        @php $firstAssistSession = $assistantLiveSessions->first(); @endphp
        <div class="sf-assistant-strip" role="region" aria-label="Student assistant live duty">
            <div style="display:flex;align-items:center;gap:10px;min-width:0;">
                <span class="sf-live-dot" aria-hidden="true"></span>
                <div>
                    <strong style="color:var(--sf-text);">Student Assistant Live Session</strong>
                    <span style="color:var(--sf-text-secondary);margin-left:6px;">
                        {{ $firstAssistSession->subject_code }} · Ends {{ $firstAssistSession->session_ends_at->format('g:i A') }}
                        @if($assistantLiveSessions->count() > 1)
                            (+{{ $assistantLiveSessions->count() - 1 }} more)
                        @endif
                    </span>
                </div>
            </div>
            <a href="{{ route('student-assistant.classes') }}" class="sf-btn sf-btn-primary sf-btn-sm">
                Open Assistant QR
            </a>
        </div>
    @endif

    @if($todayHoliday)
        <div class="sf-flash" style="background:var(--sf-teal-bg);border:1px solid var(--sf-teal-border);color:var(--sf-teal);margin-bottom:0;">
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 2v4"/><path d="m6.8 14-3.5 2"/><path d="m20.7 16-3.5-2"/><path d="M6.8 10 3.3 8"/><path d="m20.7 8-3.5 2"/><path d="m9 22 3-8 3 8"/><path d="M8 22h8"/><circle cx="12" cy="12" r="4"/></svg>
            <div>
                <strong>{{ $todayHoliday->name }}</strong>
                <span style="margin-left:6px;opacity:0.9;">No regular classes scheduled today.</span>
            </div>
        </div>
    @endif

    {{-- Desktop Identity & KPI Strip --}}
    <section class="sf-card sf-identity-strip" aria-label="Student overview">
        <div class="sf-identity-left">
            <span class="sf-avatar is-square is-lg">
                @if($hasCustomAvatar)
                    <img src="{{ $avatarUrl }}" class="user-avatar-img" alt="{{ $user->name }}">
                @else
                    {{ $shell['initials'] }}
                @endif
            </span>
            <div style="min-width:0;">
                <div class="sf-identity-greeting">
                    <span class="sf-spark">✦ {{ $greetingText }}</span>
                    <span>·</span>
                    <span id="studentDateDesktop">{{ now()->format('l, M j, Y') }}</span>
                    <span class="sf-mono" id="studentClockDesktop">{{ now()->format('g:i:s A') }}</span>
                </div>
                <div class="sf-identity-name-row">
                    <h1 class="sf-identity-name">{{ $user->name }}</h1>
                    @if($user->student_number)
                        <span class="sf-code-chip">ID {{ $user->student_number }}</span>
                    @endif
                    @if($courseMeta !== '')
                        <span class="sf-identity-meta">{{ $courseMeta }}</span>
                    @endif
                </div>
            </div>
        </div>

        <div class="sf-kpi-row">
            @include('partials.student-dashboard-stats')
        </div>
    </section>

    {{-- Mobile Compact Greeting & 2x2 KPI Grid --}}
    <div class="sf-mobile-greeting">
        <div class="sf-mobile-greeting-left">
            <div class="sf-identity-greeting" style="margin-bottom:0;">
                <span class="sf-spark">✦ {{ $greetingText }}</span>
            </div>
            <div class="sf-mobile-greeting-name">{{ $shell['shortName'] }}</div>
            @if($mobileCourseMeta !== '')
                <div class="sf-identity-meta">{{ $mobileCourseMeta }}</div>
            @endif
        </div>
        <div class="sf-mobile-greeting-date">
            <strong id="studentDateMobile">{{ now()->format('D, M j') }}</strong>
            <time id="studentClockMobile">{{ now()->format('g:i A') }}</time>
        </div>
    </div>

    <div class="sf-mobile-kpi-grid" aria-label="Student overview">
        @include('partials.student-dashboard-stats')
    </div>

    {{-- Asymmetric Desktop Grid (Main + Right Rail) --}}
    <div class="sf-dash-grid">
        <div class="sf-dash-main">
            {{-- Hero Spotlight Card --}}
            @php
                $heroIsLive = in_array($heroSlot->mode, ['open_session', 'ongoing_pending', 'ongoing_checked_in'], true);
                $heroPillClass = match (true) {
                    $heroSlot->is_checked_in => 'is-emerald',
                    $heroSlot->mode === 'open_session' => 'is-emerald',
                    $heroSlot->mode === 'ongoing_pending' => 'is-rose',
                    $todayHoliday !== null && !$heroSlot->code => 'is-teal',
                    default => '',
                };
            @endphp
            <section class="sf-hero-card {{ $heroIsLive ? 'is-live' : '' }}" id="sdHeroSpotlight" aria-label="Next class and check-in">
                <div style="min-width:0;">
                    <div class="sf-hero-badges">
                        <span class="sf-hero-kicker" style="{{ $heroIsLive ? 'color:var(--sf-emerald);' : '' }}">
                            <span class="sf-hero-kicker-dot" aria-hidden="true"></span>
                            <span>{{ $heroSlot->kicker }}</span>
                        </span>

                        @if($heroSlot->code)
                            <span class="sf-code-chip is-rose">{{ $heroSlot->code }}</span>
                        @endif

                        @if($heroSlot->status_label)
                            <span class="sf-pill {{ $heroPillClass }}">
                                @if($heroSlot->is_checked_in)
                                    <svg width="11" height="11" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><polyline points="20 6 9 17 4 12"/></svg>
                                @endif
                                {{ $heroSlot->status_label }}
                            </span>
                        @endif

                        @if($heroSlot->countdown_target_ms)
                            <span class="sf-pill sf-mono" id="sfHeroCountdown"
                                  data-target-ms="{{ $heroSlot->countdown_target_ms }}"
                                  data-prefix="{{ $heroSlot->countdown_prefix }}">
                                {{ $heroSlot->countdown_prefix }} --
                            </span>
                        @endif
                    </div>

                    <h2 class="sf-hero-title">{{ $heroSlot->title }}</h2>

                    @if($heroSlot->date_time_label || $heroSlot->room || $heroSlot->instructor)
                        <div class="sf-hero-meta">
                            @if($heroSlot->date_time_label)
                                <span class="sf-hero-meta-item">
                                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg>
                                    <span>{{ $heroSlot->date_time_label }}</span>
                                </span>
                            @endif
                            @if($heroSlot->room)
                                <span class="sf-hero-meta-item">
                                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M20 10c0 6-8 12-8 12s-8-6-8-12a8 8 0 0 1 16 0Z"/><circle cx="12" cy="10" r="3"/></svg>
                                    <span>{{ $heroSlot->room }}</span>
                                </span>
                            @endif
                            @if($heroSlot->instructor)
                                <span class="sf-hero-meta-item">
                                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M19 21v-2a4 4 0 0 0-4-4H9a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/></svg>
                                    <span>{{ $heroSlot->instructor }}</span>
                                </span>
                            @endif
                        </div>
                    @endif

                    @if($heroSlot->confirmation_text)
                        <p class="sf-hero-confirm">
                            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="10"/><path d="m9 12 2 2 4-4"/></svg>
                            <span>{{ $heroSlot->confirmation_text }}</span>
                            @if($heroSlot->confirmation_meta)
                                <span class="sf-pill is-emerald" style="margin-left:4px;">{{ $heroSlot->confirmation_meta }}</span>
                            @endif
                        </p>
                    @elseif($heroSlot->helper_text)
                        <p class="sf-hero-helper">{{ $heroSlot->helper_text }}</p>
                    @endif
                </div>

                <div @class(['sf-hero-checkin', 'sf-desktop-only' => !$peerAvailable])>
                    <div class="sf-hero-checkin-head">
                        <strong>Record attendance</strong>
                        @if($heroSlot->duration_min)
                            <span>{{ $heroSlot->duration_min }} min</span>
                        @endif
                    </div>
                    <p>Scan your instructor's rotating QR or enter the 6-digit session PIN.</p>
                    <div class="sf-hero-cta-row sf-desktop-only">
                        <a href="{{ route('mobile.scan', ['open_scanner' => 1]) }}" class="sf-btn sf-btn-primary">
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect width="5" height="5" x="3" y="3" rx="1"/><rect width="5" height="5" x="16" y="3" rx="1"/><rect width="5" height="5" x="3" y="16" rx="1"/><path d="M21 16h-3a2 2 0 0 0-2 2v3"/><path d="M12 7v3a2 2 0 0 1-2 2H7"/></svg>
                            <span>Scan QR</span>
                        </a>
                        <a href="{{ route('mobile.scan', ['open_code' => 1]) }}" class="sf-btn sf-btn-secondary">
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><line x1="4" x2="20" y1="9" y2="9"/><line x1="4" x2="20" y1="15" y2="15"/><line x1="10" x2="8" y1="3" y2="21"/><line x1="16" x2="14" y1="3" y2="21"/></svg>
                            <span>Enter PIN</span>
                        </a>
                    </div>
                    @if($peerAvailable)
                        <a href="{{ route('peer-snap.index') }}" class="sf-btn sf-btn-ghost sf-btn-sm" style="margin-top:9px;width:100%;">
                            Need phone backup? Use Peer Snap →
                        </a>
                    @endif
                </div>
            </section>

            {{-- Bottom 2-Column Sub-grid: Recent Attendance + Today’s Schedule --}}
            <div class="sf-dash-subgrid">
                <section class="sf-card" aria-label="Recent attendance">
                    <div class="sf-card-head">
                        <h2 class="sf-card-title">Recent attendance</h2>
                        <a href="{{ route('student.calendar') }}" class="sf-link">All records →</a>
                    </div>

                    @if($recentAttendance->isNotEmpty())
                        <ul class="sf-recent-list">
                            @foreach($recentAttendance as $rec)
                                @php
                                    $recStatus = $rec->excused ? 'Excused' : ucfirst(strtolower((string) $rec->status));
                                    $recDotClass = match ($recStatus) {
                                        'Present' => 'is-present',
                                        'Late' => 'is-late',
                                        'Excused' => 'is-excused',
                                        default => 'is-absent',
                                    };
                                    $recPillClass = match ($recStatus) {
                                        'Present' => 'is-emerald',
                                        'Late' => 'is-amber',
                                        'Excused' => 'is-sky',
                                        default => 'is-danger',
                                    };
                                    $recDateObj = \Carbon\Carbon::parse($rec->date);
                                    $recUrl = route('student.calendar', [
                                        'q' => $rec->subject_code,
                                        'record_date' => $recDateObj->toDateString(),
                                    ]) . '#attendance-records';
                                    $recName = $rec->subject?->name ?? $rec->subject_name ?? $rec->subject_code;
                                @endphp
                                <li>
                                    <a href="{{ $recUrl }}" class="sf-recent-row">
                                        <div class="sf-recent-left">
                                            <span class="sf-status-dot {{ $recDotClass }}" aria-hidden="true"></span>
                                            <div class="sf-recent-copy">
                                                <div class="sf-recent-title">
                                                    <span class="sf-mono">{{ $rec->subject_code }}</span>
                                                    <span>{{ $recName }}</span>
                                                </div>
                                                <div class="sf-recent-sub">
                                                    {{ $recDateObj->format('M j, Y') }}
                                                    @if($rec->time_in)
                                                        · {{ \Carbon\Carbon::parse($rec->time_in)->format('g:i A') }}
                                                    @endif
                                                </div>
                                            </div>
                                        </div>
                                        <span class="sf-pill {{ $recPillClass }}">{{ $recStatus }}</span>
                                    </a>
                                </li>
                            @endforeach
                        </ul>
                    @else
                        <div class="sf-empty-inline">
                            <div class="sf-empty-inline-left">
                                <span class="sf-empty-icon-box">
                                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect width="5" height="5" x="3" y="3" rx="1"/><rect width="5" height="5" x="16" y="3" rx="1"/><rect width="5" height="5" x="3" y="16" rx="1"/><path d="M21 16h-3a2 2 0 0 0-2 2v3"/></svg>
                                </span>
                                <div>
                                    <strong>No check-ins logged yet</strong>
                                    <p>Your first class check-in will appear here.</p>
                                </div>
                            </div>
                            <a href="{{ route('mobile.scan') }}" class="sf-btn sf-btn-secondary sf-btn-sm sf-desktop-only">Try check-in</a>
                        </div>
                    @endif
                </section>

                <section class="sf-card" id="today-schedule" aria-label="Today’s class schedule">
                    <div class="sf-card-head">
                        <h2 class="sf-card-title">Class schedule · Today</h2>
                        <a href="{{ route('student.classes') }}" class="sf-link">Full timetable →</a>
                    </div>
                    @if($todaySchedule->isNotEmpty())
                        <ul class="sf-schedule-list">
                            @foreach($todaySchedule->take(4) as $slot)
                                @php
                                    $slotAttendance = $slot->attendance;
                                    $slotStatus = $slotAttendance
                                        ? ($slotAttendance->excused ? 'Excused' : ucfirst(strtolower((string) $slotAttendance->status)))
                                        : match ($slot->schedule_status) {
                                            'ended' => 'No record',
                                            'ongoing' => 'In progress',
                                            default => 'Upcoming',
                                        };
                                    $slotStatusClass = match ($slotStatus) {
                                        'Present' => 'is-emerald',
                                        'Late' => 'is-amber',
                                        'Excused' => 'is-sky',
                                        'Absent', 'No record' => 'is-danger',
                                        default => '',
                                    };
                                    $slotRoom = trim((string) ($slot->schedule->room ?? ''));
                                @endphp
                                <li class="sf-schedule-row">
                                    <div class="sf-schedule-time">{{ $slot->start_time->format('g:i A') }}–{{ $slot->end_time->format('g:i A') }}</div>
                                    <div class="sf-schedule-copy">
                                        <div class="sf-schedule-title">
                                            <span class="sf-mono">{{ $slot->subject->code }}</span>
                                            <span>{{ $slot->subject->name }}</span>
                                        </div>
                                        <div class="sf-schedule-meta">
                                            {{ $slotRoom !== '' ? $slotRoom : 'Room TBA' }}
                                            @if($slot->subject->instructorUser?->name || $slot->subject->instructor)
                                                · {{ $slot->subject->instructorUser?->name ?: $slot->subject->instructor }}
                                            @endif
                                        </div>
                                    </div>
                                    @if($slot->active_session && !$slotAttendance)
                                        <a href="{{ route('mobile.scan', ['open_scanner' => 1]) }}" class="sf-btn sf-btn-primary sf-btn-sm">Check in</a>
                                    @else
                                        <span class="sf-pill {{ $slotStatusClass }}">{{ $slotStatus }}</span>
                                    @endif
                                </li>
                            @endforeach
                        </ul>
                        @if($todaySchedule->count() > 4)
                            <a href="{{ route('student.classes') }}" class="sf-schedule-more">+{{ $todaySchedule->count() - 4 }} more {{ \Illuminate\Support\Str::plural('class', $todaySchedule->count() - 4) }}</a>
                        @endif
                    @else
                        <div class="sf-empty-inline">
                            <div class="sf-empty-inline-left">
                                <span class="sf-empty-icon-box" aria-hidden="true">
                                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="4" width="18" height="17" rx="2"/><path d="M16 2v4M8 2v4M3 10h18"/></svg>
                                </span>
                                <div>
                                    <strong>No classes scheduled today</strong>
                                    <p>Your timetable will show the next class day.</p>
                                </div>
                            </div>
                        </div>
                    @endif
                </section>
            </div>
        </div>

        {{-- Right Rail --}}
        <div class="sf-dash-rail" aria-label="Attendance alerts, announcements, and upcoming activities">
            {{-- Needs Your Attention --}}
            <section class="sf-card" aria-label="Needs your attention">
                <div class="sf-card-head">
                    <h2 class="sf-card-title">Needs your attention</h2>
                    <span class="sf-pill sf-mono {{ $attentionCount === 0 ? 'is-emerald' : 'is-danger' }}">{{ $attentionCount }}</span>
                </div>
                <div class="sf-card-body" id="needs-attention">
                    @if($attentionCount === 0)
                        <div class="sf-clear-box">
                            <span class="sf-clear-icon" aria-hidden="true">
                                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><path d="m9 12 2 2 4-4"/></svg>
                            </span>
                            <div>
                                <strong>All clear</strong>
                                <p>No attendance concerns or device alerts.</p>
                            </div>
                        </div>
                    @else
                        @if($deviceLocked)
                            <div class="sf-attention-item">
                                <div style="font-weight:600;color:var(--sf-danger);margin-bottom:2px;">Attendance device locked</div>
                                <div style="color:var(--sf-text-soft);margin-bottom:6px;">{{ $deviceLockReason ?: 'Your registered check-in device is currently locked.' }}</div>
                                <a href="{{ route('settings') }}#tab-device" class="sf-link">Review device →</a>
                            </div>
                        @endif

                        @foreach($atRiskSubjects as $riskSubject)
                            <div class="sf-attention-item" style="border-color:var(--sf-amber-border);background:var(--sf-amber-bg);">
                                <div style="font-weight:600;color:var(--sf-amber-text);margin-bottom:3px;">
                                    Attendance below 80%
                                </div>
                                <div style="color:var(--sf-text-soft);font-size:11.5px;">
                                    <span class="sf-mono">{{ $riskSubject['code'] }}</span>
                                    · {{ $riskSubject['rate'] }}% ({{ $riskSubject['attended'] }}/{{ $riskSubject['total'] }} recorded)
                                </div>
                                <a href="{{ route('student.calendar', ['q' => $riskSubject['code']]) }}" class="sf-link">Review records →</a>
                            </div>
                        @endforeach

                        @if($activeWarnings->isNotEmpty())
                            <div class="sf-attention-item" @include('partials.student-warning-alert-attributes')>
                                <div style="font-weight:600;color:var(--sf-amber-text);margin-bottom:4px;">
                                    {{ $activeWarnings->count() }} Attendance {{ \Illuminate\Support\Str::plural('Warning', $activeWarnings->count()) }}
                                </div>
                                @foreach($activeWarnings->take(2) as $warn)
                                    <div style="color:var(--sf-text-soft);font-size:11.5px;margin-bottom:3px;">{{ $warn->message }}</div>
                                @endforeach
                            </div>
                        @endif

                        @foreach($unresolvedAbsences as $absence)
                            @php
                                $absName = $absence->subject?->name ?? $absence->subject_name ?? $absence->subject_code;
                            @endphp
                            <div class="sf-attention-item" style="display:flex;align-items:center;justify-content:space-between;gap:10px;">
                                <div style="min-width:0;">
                                    <div style="font-weight:600;color:var(--sf-text);white-space:nowrap;overflow:hidden;text-overflow:ellipsis;">
                                        <span class="sf-mono" style="color:var(--sf-danger);margin-right:4px;">{{ $absence->subject_code }}</span>
                                        {{ $absName }}
                                    </div>
                                    <div class="sf-mono" style="font-size:11px;color:var(--sf-text-muted);">
                                        Absent · {{ \Carbon\Carbon::parse($absence->date)->format('M j, Y') }}
                                    </div>
                                </div>
                                <a href="{{ route('excuses.create', $absence->id) }}" class="sf-btn sf-btn-secondary sf-btn-sm">
                                    Submit excuse
                                </a>
                            </div>
                        @endforeach
                    @endif
                </div>
            </section>

            <section class="sf-card" aria-label="Upcoming exams and school events">
                <div class="sf-card-head">
                    <h2 class="sf-card-title">Upcoming</h2>
                    <a href="{{ route('student.calendar') }}" class="sf-link">Academic calendar →</a>
                </div>
                @if($upcomingActivities->isNotEmpty())
                    <ul class="sf-recent-list">
                        @foreach($upcomingActivities as $activity)
                            @php
                                $activityDateLabel = $activity->date?->isToday()
                                    ? 'Today'
                                    : ($activity->date?->isTomorrow() ? 'Tomorrow' : $activity->date?->format('D, M j'));
                                $activityTime = $activity->start_time?->format('g:i A');
                            @endphp
                            <li class="sf-upcoming-item">
                                <div class="sf-upcoming-date">
                                    <span>{{ $activityDateLabel }}</span>
                                    @if($activityTime)
                                        <span>{{ $activityTime }}</span>
                                    @endif
                                </div>
                                <div class="sf-upcoming-copy">
                                    <strong>{{ $activity->name }}</strong>
                                    <span>
                                        {{ $activity->type === 'exam' ? 'Exam' : 'School event' }}
                                        @if($activity->subject)
                                            · {{ $activity->subject->code }}
                                        @endif
                                        @if($activity->location)
                                            · {{ $activity->location }}
                                        @endif
                                    </span>
                                </div>
                            </li>
                        @endforeach
                    </ul>
                @else
                    <div class="sf-empty-inline">
                        <div class="sf-empty-inline-left">
                            <span class="sf-empty-icon-box" aria-hidden="true">
                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="4" width="18" height="17" rx="2"/><path d="M16 2v4M8 2v4M3 10h18"/></svg>
                            </span>
                            <div>
                                <strong>No exams or school events soon</strong>
                                <p>Nothing is scheduled in the next 30 days.</p>
                            </div>
                        </div>
                    </div>
                @endif
            </section>

            {{-- Announcements (shown when active announcements exist) --}}
            @if($announcements->isNotEmpty())
                <section class="sf-card" aria-label="School announcements">
                    <div class="sf-card-head">
                        <h2 class="sf-card-title">Announcements</h2>
                        <span class="sf-pill sf-mono">{{ $announcements->count() }}</span>
                    </div>
                    <div class="sf-card-body" style="display:flex;flex-direction:column;gap:10px;">
                        @foreach($announcements->take(3) as $ann)
                            <div style="padding:10px 12px;border-radius:10px;background:var(--sf-surface-2);border:1px solid var(--sf-border);">
                                <div style="font-size:12.5px;font-weight:600;color:var(--sf-text);margin-bottom:3px;">{{ $ann->title }}</div>
                                <div style="font-size:11.5px;color:var(--sf-text-secondary);line-height:1.45;">{{ \Illuminate\Support\Str::limit(strip_tags((string) $ann->content), 120) }}</div>
                                <div class="sf-mono" style="font-size:10.5px;color:var(--sf-text-muted);margin-top:5px;">{{ $ann->created_at?->diffForHumans() }}</div>
                            </div>
                        @endforeach
                    </div>
                </section>
            @endif

        </div>
    </div>
</div>
@endsection

@section('scripts')
<script @cspNonce>
(function () {
    'use strict';

    // 1. Unified Live Clock & Hero Countdown (skips hidden viewport nodes)
    const mqMobile = window.matchMedia('(max-width: 767.98px)');
    function tickLiveTimers() {
        if (document.hidden) return;
        const now = new Date();
        if (mqMobile.matches) {
            const dMob = document.getElementById('studentDateMobile');
            const tMob = document.getElementById('studentClockMobile');
            if (dMob) dMob.textContent = now.toLocaleDateString('en-US', { weekday: 'short', month: 'short', day: 'numeric' });
            if (tMob) tMob.textContent = now.toLocaleTimeString('en-US', { hour: 'numeric', minute: '2-digit', hour12: true });
        } else {
            const dDesk = document.getElementById('studentDateDesktop');
            const tDesk = document.getElementById('studentClockDesktop');
            if (dDesk) dDesk.textContent = now.toLocaleDateString('en-US', { weekday: 'long', month: 'short', day: 'numeric', year: 'numeric' });
            if (tDesk) tDesk.textContent = now.toLocaleTimeString('en-US', { hour: 'numeric', minute: '2-digit', second: '2-digit', hour12: true });
        }

        const el = document.getElementById('sfHeroCountdown');
        if (!el) return;
        const targetMs = Number(el.dataset.targetMs || 0);
        if (!targetMs) return;
        const prefix = el.dataset.prefix || 'Starts in';
        const diffSec = Math.max(0, Math.floor((targetMs - Date.now()) / 1000));
        if (diffSec <= 0) {
            el.textContent = 'Now active';
            return;
        }
        const days = Math.floor(diffSec / 86400);
        const hours = Math.floor((diffSec % 86400) / 3600);
        const mins = Math.floor((diffSec % 3600) / 60);
        const secs = diffSec % 60;
        const parts = [];
        if (days > 0) parts.push(days + 'd');
        if (hours > 0 || days > 0) parts.push(hours + 'h');
        parts.push(mins + 'm');
        parts.push(String(secs).padStart(2, '0') + 's');
        el.textContent = prefix + ' ' + parts.join(' ');
    }

    tickLiveTimers();
    setInterval(tickLiveTimers, 1000);

})();
</script>
@endsection
