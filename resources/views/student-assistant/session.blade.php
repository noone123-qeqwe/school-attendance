@extends('student-assistant.layout')

@push('styles')
<link rel="stylesheet" href="{{ asset('css/live-attendance-monitor.css') }}?v={{ filemtime(public_path('css/live-attendance-monitor.css')) }}">
@endpush

@section('assistant-content')
@php $showReports = $canSubmitAttendance || $attendanceReports->isNotEmpty(); @endphp

<div class="lam-page-wrap">
    {{-- Compact Top Utility Strip (Breadcrumb + Session End + Submissions) --}}
    <nav class="lam-utility-bar" aria-label="Student assistant session utilities">
        <div class="lam-utility-left">
            <div class="lam-breadcrumb" aria-label="Breadcrumb">
                <a href="{{ route('student-assistant.classes') }}" class="lam-breadcrumb-link">Assigned classes</a>
                <span class="lam-breadcrumb-sep" aria-hidden="true">/</span>
                <span class="lam-breadcrumb-current">{{ $session->subject?->code ?? $session->subject_code }}</span>
            </div>
            <span class="lam-context-chip is-muted">
                <i class="bi bi-clock" aria-hidden="true"></i>
                <span>Ends <time data-assistant-session-end datetime="{{ $session->session_ends_at->toAtomString() }}">{{ $session->session_ends_at->copy()->timezone('Asia/Manila')->format('g:i A') }}</time></span>
            </span>
        </div>

        @if($showReports)
            <div class="lam-utility-right">
                <a class="lam-util-btn" href="#attendance-reports">
                    <i class="bi bi-file-earmark-text" aria-hidden="true"></i>
                    <span>{{ $canSubmitAttendance ? 'Help a classmate' : 'Your submissions' }}</span>
                </a>
            </div>
        @endif
    </nav>

    <section class="assistant-panel" data-assistant-end data-url="{{ route('student-assistant.sessions.end', $session) }}" aria-labelledby="assistant-end-title" hidden>
        <h2 class="assistant-panel-title" id="assistant-end-title" tabindex="-1">End this class?</h2>
        <p>Everyone who has not checked in will be marked Absent, and nobody can check in after this. Your teacher will be told that you ended it.</p>
        <p class="assistant-report-feedback" data-end-error role="alert" hidden></p>
        <div class="assistant-qr-actions">
            <button class="assistant-button assistant-button--secondary" type="button" data-end-cancel>Cancel</button>
            <button class="assistant-button assistant-button--primary" type="button" data-end-confirm>End Session</button>
        </div>
    </section>

    <section class="assistant-panel" data-assistant-check-in data-student-id="{{ auth()->id() }}" hidden>
        <p>You are not checked in yet. Check in before your classmates start scanning, then come back here to show the QR.</p>
        <form method="POST" action="{{ route('student-assistant.sessions.check-in', $session) }}" class="assistant-qr-actions">
            @csrf
            <button class="assistant-button assistant-button--primary" type="submit">Check in on this phone</button>
        </form>
    </section>

    @if($canAskToLeave)
        <section class="assistant-panel" data-assistant-leave data-student-id="{{ auth()->id() }}" data-requested="{{ $leaveRequested ? '1' : '0' }}" data-url="{{ route('student-assistant.sessions.leave', $session) }}" hidden>
            <p data-leave-text role="status"></p>
            <div class="assistant-qr-actions">
                <button class="assistant-button assistant-button--secondary" type="button" data-leave-ask>Ask to leave early</button>
            </div>
        </section>
    @endif

    {{-- Shared Unified Real-Time Live Attendance Monitor + Non-Blocking QR Side-Dock --}}
    @include('partials.live-attendance-monitor', [
        'role' => 'assistant',
        'session' => $session,
        'subject' => $session->subject,
        'clockinsUrl' => route('student-assistant.sessions.clockins', $session),
        'canControlSession' => false,
        'canEndSession' => true,
        'canOverrideStatus' => false,
        'initiallyVisible' => true,
        'qrDockPartial' => 'partials.live-monitor-assistant-qr',
    ])

    @if($showReports)
        @include('student-assistant.attendance-reports')
    @endif
</div>
@endsection

@push('scripts')
<script @cspNonce src="{{ asset('js/qrcode.min.js') }}" defer></script>
<script @cspNonce src="{{ asset('js/live-attendance-monitor.js') }}?v={{ filemtime(public_path('js/live-attendance-monitor.js')) }}" defer></script>
<script @cspNonce src="{{ asset('js/student-assistant.js') }}?v={{ filemtime(public_path('js/student-assistant.js')) }}" defer></script>
@endpush
