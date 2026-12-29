@extends('layouts.app')

@section('page-title', 'Dashboard')

@push('styles')
<link rel="stylesheet" href="{{ asset('css/dashboard-content.css') }}?v={{ filemtime(public_path('css/dashboard-content.css')) }}">
<link rel="stylesheet" href="{{ asset('css/student-overview.css') }}?v={{ filemtime(public_path('css/student-overview.css')) }}">
@endpush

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
        $user->section ? 'Sec ' . $user->section : null,
        $user->semester ? 'Sem ' . $user->semester : null,
    ])->filter()->implode(' · ');

    $atRiskSubjects = $attendanceStanding['at_risk_subjects'] ?? [];
    $attentionCount = ($deviceLocked ? 1 : 0) + $activeWarnings->count() + $unresolvedAbsencesCount + count($atRiskSubjects);
@endphp

<div class="sf-dash-stack dashboard-content">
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
                Open Live QR
            </a>
        </div>
    @elseif(!empty($shell['hasActiveAssistantAssignment']))
        <div class="sf-assistant-strip" role="region" aria-label="Student assistant">
            <div>
                <strong style="color:var(--sf-text);">Student Assistant</strong>
                <div style="color:var(--sf-text-secondary);">You help take attendance in your assigned classes.</div>
            </div>
            <a href="{{ route('student-assistant.classes') }}" class="sf-btn sf-btn-secondary sf-btn-sm">
                My assigned classes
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

    <header class="sf-identity-strip">
        <div class="sf-identity-left">
            <span class="sf-avatar is-square is-lg" aria-hidden="true">
                @if($hasCustomAvatar)
                    <img src="{{ $avatarUrl }}" class="user-avatar-img" alt="">
                @else
                    {{ $shell['initials'] }}
                @endif
            </span>
            <div>
                <h1 class="sf-identity-name">{{ $greetingText }}, {{ $user->name }}</h1>
                <div class="sf-identity-meta">
                    @if($user->student_number)
                        <span>ID {{ $user->student_number }}</span>
                    @endif
                    @if($courseMeta !== '')
                        <span>{{ $courseMeta }}</span>
                    @endif
                </div>
            </div>
        </div>
        <div class="sf-local-time">
            <time id="studentDate">{{ now()->format('D, M j, Y') }}</time>
            <span id="studentClock">{{ now()->format('g:i:s A') }}</span>
        </div>
    </header>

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
                            <span>{{ $heroSlot->code ? $heroSlot->kicker : 'Today' }}</span>
                        </span>

                        @if($heroSlot->code)
                            <span class="sf-code-chip is-rose">{{ $heroSlot->code }}</span>
                        @endif

                        @if($heroSlot->status_label && $heroSlot->status_label !== $heroSlot->kicker)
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
                                    <span>{{ $heroSlot->date_time_label }}@if($heroSlot->duration_min) · {{ $heroSlot->duration_min }} min @endif</span>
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
                    @elseif($heroSlot->helper_text && !$todayHoliday)
                        <p class="sf-hero-helper">{{ $heroSlot->helper_text }}</p>
                    @endif
                </div>

                <div class="sf-hero-checkin">
                    <div class="sf-hero-checkin-head">
                        <strong>{{ $heroSlot->is_checked_in ? 'Other check-ins' : 'Record attendance' }}</strong>
                    </div>
                    <div class="sf-hero-cta-row">
                        <a {{ app(\App\Services\AttendanceWindow::class)->link('*', route('mobile.scan', ['open_scanner' => 1])) }} class="sf-btn sf-btn-primary">
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect width="5" height="5" x="3" y="3" rx="1"/><rect width="5" height="5" x="16" y="3" rx="1"/><rect width="5" height="5" x="3" y="16" rx="1"/><path d="M21 16h-3a2 2 0 0 0-2 2v3"/><path d="M12 7v3a2 2 0 0 1-2 2H7"/></svg>
                            <span>Scan QR</span>
                        </a>
                        <a {{ app(\App\Services\AttendanceWindow::class)->link('*', route('mobile.scan', ['open_code' => 1])) }} class="sf-btn sf-btn-secondary">
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><line x1="4" x2="20" y1="9" y2="9"/><line x1="4" x2="20" y1="15" y2="15"/><line x1="10" x2="8" y1="3" y2="21"/><line x1="16" x2="14" y1="3" y2="21"/></svg>
                            <span>Enter PIN</span>
                        </a>
                    </div>
                    {{ app(\App\Services\AttendanceWindow::class)->reason('*') }}
                    @if($peerAvailable)
                        <a href="{{ route('peer-snap.index') }}" class="sf-btn sf-btn-ghost sf-btn-sm" style="margin-top:9px;width:100%;">
                            Need phone backup? Use Peer Snap →
                        </a>
                    @endif
                </div>
            </section>

            @if($heroSlot->additional_open_count > 0)
                <div class="sf-other-sessions">
                    <strong>Also open for attendance</strong>
                    @foreach($openUncheckedSessions->skip(1) as $session)
                        <a {{ app(\App\Services\AttendanceWindow::class)->link($session->subject_code, route('mobile.scan', ['open_scanner' => 1])) }}>
                            {{ $session->subject_code }} · {{ $session->subject_name }}
                            <span>Until {{ $session->ends_at->format('g:i A') }} →</span>
                        </a>
                    @endforeach
                </div>
            @endif

            @if($attentionCount)
                <a href="#studentTasks" class="sf-alert-jump">
                    <i class="bi bi-exclamation-circle" aria-hidden="true"></i>
                    {{ $deviceLocked ? 'Attendance device locked' : 'Needs your attention (' . $attentionCount . ')' }}
                    <i class="bi bi-arrow-down" aria-hidden="true"></i>
                </a>
            @endif

            {{-- Today's schedule and recent records --}}
            <div class="sf-dash-subgrid">
                <section class="sf-card" id="today-schedule" tabindex="-1" aria-label="Today’s class schedule">
                    <div class="sf-card-head">
                        <h2 class="sf-card-title">Class schedule · Today</h2>
                        <a href="{{ route('student.classes') }}" class="sf-link">Full timetable →</a>
                    </div>
                    @if($todaySchedule->isNotEmpty())
                        <ul class="sf-schedule-list" id="sfTodaySlots">
                            @foreach($todaySchedule as $slot)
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
                                <li @class(['sf-schedule-row', 'is-current' => $slot->schedule_status === 'ongoing'])
                                    @if($loop->iteration > 4 && $slot->schedule_status !== 'ongoing' && !$slot->active_session) data-extra-slot @endif>
                                    <div class="sf-schedule-time"><strong>{{ $slot->start_time->format('g:i A') }}</strong> <span>to {{ $slot->end_time->format('g:i A') }}</span></div>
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
                                    @if($slot->active_session && !$slot->active_session->checked_in && !$slotAttendance && $slot->active_session->slot === $slot)
                                        <a {{ app(\App\Services\AttendanceWindow::class)->link($slot->subject->code, route('mobile.scan', ['open_scanner' => 1])) }} class="sf-btn sf-btn-primary sf-btn-sm">Check in</a>
                                    @else
                                        <span class="sf-pill {{ $slotStatusClass }}">{{ $slotStatus }}{{ $slotAttendance && $slot->has_multiple_slots ? ' · day record' : '' }}</span>
                                    @endif
                                </li>
                            @endforeach
                        </ul>
                        @if($todaySchedule->count() > 4)
                            <button type="button" class="sf-schedule-more" aria-controls="sfTodaySlots" aria-expanded="true" hidden>Show fewer classes</button>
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

                <section class="sf-card sf-recent-card" aria-label="Recent attendance">
                    <div class="sf-card-head">
                        <h2 class="sf-card-title">Recent attendance</h2>
                        <a href="{{ route('student.calendar') }}" class="sf-link">All records →</a>
                    </div>

                    @if($recentAttendance->isNotEmpty())
                        <ul class="sf-recent-list" data-show-first="3">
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
                            <a {{ app(\App\Services\AttendanceWindow::class)->link('*', route('mobile.scan')) }} class="sf-btn sf-btn-secondary sf-btn-sm sf-desktop-only">Try check-in</a>
                        </div>
                    @endif
                </section>
            </div>
        </div>

        {{-- Right Rail --}}
        <aside class="sf-dash-rail" aria-label="Attendance and campus updates">
            @include('partials.student-dashboard-stats')

            {{-- Needs Your Attention --}}
            <section id="studentTasks" tabindex="-1" class="sf-card {{ $attentionCount ? 'has-alerts' : '' }}" aria-label="Needs your attention">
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

                        @if($activeWarnings->isNotEmpty())
                            <div class="sf-attention-item" @include('partials.student-warning-alert-attributes')>
                                <div style="font-weight:600;color:var(--sf-amber-text);margin-bottom:4px;">
                                    {{ $activeWarnings->count() }} Attendance {{ \Illuminate\Support\Str::plural('Warning', $activeWarnings->count()) }}
                                </div>
                                @foreach($activeWarnings->take(2) as $warn)
                                    <div style="color:var(--sf-text-soft);font-size:0.75rem;margin-bottom:3px;">
                                        @if($warn->subject_code && $warn->subject_code !== 'General')
                                            <strong>{{ $warn->subject?->name ?? $warn->subject_code }}</strong><br>
                                        @endif
                                        {{ $warn->message }}
                                    </div>
                                @endforeach
                            </div>
                        @endif

                        @if($unresolvedAbsencesCount)
                            <div class="sf-task-group">
                                <h3>{{ $unresolvedAbsencesCount }} {{ Str::plural('absence', $unresolvedAbsencesCount) }} without an excuse</h3>
                                @foreach($unresolvedAbsences as $absence)
                                    <a href="{{ route('excuses.create', $absence->id) }}" class="sf-absence-action">
                                        <span>
                                            <strong>{{ $absence->subject?->name ?? $absence->subject_name ?? $absence->subject_code }}</strong>
                                            <small>{{ $absence->subject_code }} · {{ $absence->date->format('M j, Y') }}</small>
                                        </span>
                                        <span>Submit excuse <i class="bi bi-chevron-right" aria-hidden="true"></i></span>
                                    </a>
                                @endforeach
                                @if($unresolvedAbsencesCount > $unresolvedAbsences->count())
                                    <a class="sf-link" href="{{ route('excuses') }}">All absences without excuses →</a>
                                @endif
                            </div>
                        @endif

                        @if($atRiskSubjects)
                            <div class="sf-task-group">
                                <h3>Attendance below 80%</h3>
                                @foreach($atRiskSubjects as $riskSubject)
                                    <a class="sf-risk-action" href="{{ route('student.calendar', ['q' => $riskSubject['code']]) }}#attendance-records">
                                        <strong>{{ $riskSubject['code'] }}</strong>
                                        <span>{{ $riskSubject['attended'] }}/{{ $riskSubject['total'] }} attended</span>
                                        <b>{{ $riskSubject['rate'] }}%</b>
                                        <i class="bi bi-chevron-right" aria-hidden="true"></i>
                                    </a>
                                @endforeach
                            </div>
                        @endif
                    @endif
                </div>
            </section>

            {{-- Announcements --}}
            @if($announcements->isNotEmpty())
                <section class="sf-card" aria-label="School announcements">
                    <div class="sf-card-head">
                        <h2 class="sf-card-title">Announcements</h2>
                        <span class="sf-pill sf-mono">{{ $announcements->count() }}</span>
                    </div>
                    <div class="sf-card-body" style="display:flex;flex-direction:column;gap:10px;">
                        @foreach($announcements as $ann)
                            <details class="sf-bulletin">
                                <summary>{{ $ann->title }}<small>{{ ($ann->scheduled_for ?? $ann->created_at)?->diffForHumans() }}</small></summary>
                                <p>{{ strip_tags((string) $ann->content) }}</p>
                            </details>
                        @endforeach
                    </div>
                </section>
            @endif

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

        </aside>
    </div>
</div>
@endsection

@section('scripts')
<script @cspNonce>
(function () {
    'use strict';

    const toggle = document.querySelector('#today-schedule .sf-schedule-more');
    const extraSlots = document.querySelectorAll('#sfTodaySlots [data-extra-slot]');
    if (toggle && extraSlots.length) {
        function setExpanded(expanded) {
            extraSlots.forEach(slot => { slot.hidden = !expanded; });
            toggle.setAttribute('aria-expanded', String(expanded));
            toggle.textContent = expanded ? 'Show fewer classes' : `Show ${extraSlots.length} more ${extraSlots.length === 1 ? 'class' : 'classes'}`;
        }
        setExpanded(false);
        toggle.hidden = false;
        toggle.addEventListener('click', () => setExpanded(toggle.getAttribute('aria-expanded') !== 'true'));
    }

    const date = new Intl.DateTimeFormat('en-US', { timeZone: 'Asia/Manila', weekday: 'short', month: 'short', day: 'numeric', year: 'numeric' });
    const clock = new Intl.DateTimeFormat('en-US', { timeZone: 'Asia/Manila', hour: 'numeric', minute: '2-digit', second: '2-digit' });
    function tickLiveTimers() {
        if (document.hidden) return;
        const now = new Date();
        document.getElementById('studentDate').textContent = date.format(now);
        document.getElementById('studentClock').textContent = clock.format(now);

        const el = document.getElementById('sfHeroCountdown');
        if (!el) return;
        const targetMs = Number(el.dataset.targetMs || 0);
        if (!targetMs) return;
        const prefix = el.dataset.prefix || 'Starts in';
        const diffSec = Math.max(0, Math.floor((targetMs - Date.now()) / 1000));
        if (diffSec <= 0) {
            el.textContent = prefix === 'Starts in' ? 'Scheduled start reached' : 'End time reached';
            return;
        }
        const days = Math.floor(diffSec / 86400);
        const hours = Math.floor((diffSec % 86400) / 3600);
        const mins = Math.floor((diffSec % 3600) / 60);
        const secs = diffSec % 60;
        const parts = [];
        if (days > 0) parts.push(days + 'd');
        if (hours > 0 || days > 0) parts.push(hours + 'h');
        // Seconds only matter in the last hour, and minutes on the same day.
        if (days === 0) parts.push(mins + 'm');
        if (days === 0 && hours === 0) parts.push(String(secs).padStart(2, '0') + 's');
        el.textContent = prefix + ' ' + parts.join(' ');
    }

    tickLiveTimers();
    document.addEventListener('visibilitychange', tickLiveTimers);
    setInterval(tickLiveTimers, 1000);

})();
</script>
@endsection
