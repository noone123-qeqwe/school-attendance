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

    {{-- Shared Unified Real-Time Live Attendance Monitor + Non-Blocking QR Side-Dock --}}
    @include('partials.live-attendance-monitor', [
        'role' => 'assistant',
        'session' => $session,
        'subject' => $session->subject,
        'clockinsUrl' => route('student-assistant.sessions.clockins', $session),
        'canControlSession' => false,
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
