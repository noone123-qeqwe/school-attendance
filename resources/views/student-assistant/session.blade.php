@extends('student-assistant.layout')

@push('styles')
<link rel="stylesheet" href="{{ asset('css/live-attendance-monitor.css') }}?v={{ filemtime(public_path('css/live-attendance-monitor.css')) }}">
@endpush

@section('assistant-content')
@php $showReports = $canSubmitAttendance || $attendanceReports->isNotEmpty(); @endphp

<div @class(['lam-page-wrap assistant-live', 'is-before-check-in' => $mustCheckIn]) data-assistant-live>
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
    </nav>

    <section class="assistant-panel assistant-done" data-assistant-done aria-labelledby="assistant-done-title" hidden>
        <div>
            <h2 class="assistant-panel-title" id="assistant-done-title" tabindex="-1">Class ended</h2>
            <p class="assistant-muted"><span data-done-count></span> All attendance is saved.</p>
        </div>
        <a class="assistant-button assistant-button--primary" href="{{ route('student-assistant.classes') }}">Back to assigned classes</a>
    </section>

    {{-- The assistant is a student too. This is their own attendance, in one place. --}}
    <section class="assistant-panel assistant-me" data-assistant-me data-student-id="{{ auth()->id() }}" data-can-ask="{{ $canAskToLeave ? '1' : '0' }}" data-requested="{{ $leaveRequested ? '1' : '0' }}" data-leave-url="{{ route('student-assistant.sessions.leave', $session) }}" aria-labelledby="assistant-me-title">
        <div role="status">
            <p class="assistant-me-class">{{ $session->subject?->name ?? $session->subject_code }}</p>
            <h2 class="assistant-panel-title" id="assistant-me-title" data-me-title>{{ $mustCheckIn ? 'Check in first' : 'Your attendance' }}</h2>
            <p class="assistant-muted" data-me-text>{{ $mustCheckIn ? 'Do this before your classmates start scanning. You will come back here to show the QR.' : 'Checking your attendance…' }}</p>
        </div>
        <form method="POST" action="{{ route('student-assistant.sessions.check-in', $session) }}" data-me-check-in @if(!$mustCheckIn) hidden @endif>
            @csrf
            <button class="assistant-button assistant-button--primary" type="submit">Check in on this phone</button>
        </form>
        <button class="assistant-button assistant-button--secondary" type="button" data-leave-ask hidden>Ask to leave early</button>
        <button class="assistant-button assistant-button--secondary assistant-see-class" type="button" data-see-class>Show the class now</button>
    </section>

    <dialog class="assistant-dialog" data-assistant-end data-url="{{ route('student-assistant.sessions.end', $session) }}" aria-labelledby="assistant-end-title">
        <h2 class="assistant-panel-title" id="assistant-end-title">End this class?</h2>
        <p class="assistant-muted">Everyone who has not checked in will be marked Absent, and nobody can check in after this. Your teacher will be told that you ended it.</p>
        <p class="assistant-report-feedback" data-end-error role="alert" hidden></p>
        <div class="assistant-dialog-actions">
            <button class="assistant-button assistant-button--secondary" type="button" data-end-cancel autofocus>Cancel</button>
            <button class="assistant-button assistant-button--primary" type="button" data-end-confirm>End Session</button>
        </div>
    </dialog>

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
        'afterHeaderPartial' => $showReports ? 'student-assistant.attendance-reports' : null,
    ])

</div>
@endsection

@push('scripts')
<script @cspNonce src="{{ asset('js/qrcode.min.js') }}" defer></script>
<script @cspNonce src="{{ asset('js/live-attendance-monitor.js') }}?v={{ filemtime(public_path('js/live-attendance-monitor.js')) }}" defer></script>
<script @cspNonce src="{{ asset('js/student-assistant.js') }}?v={{ filemtime(public_path('js/student-assistant.js')) }}" defer></script>
@endpush
