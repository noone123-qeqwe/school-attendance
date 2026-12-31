@extends('layouts.app')
@section('page-title', 'Live QR Attendance')

@push('styles')
<link rel="stylesheet" href="{{ asset('css/live-attendance-monitor.css') }}?v={{ filemtime(public_path('css/live-attendance-monitor.css')) }}">
<style>
:root {
    --tch-primary: var(--tf-rose);
    --tch-dark: var(--tf-surface);
    --tch-light: var(--tf-rose-bright);
    --tch-accent: var(--tf-amber);
}

.idle-session-card {
    background: linear-gradient(180deg, rgba(27, 13, 18, 0.96) 0%, rgba(18, 8, 11, 0.99) 100%);
    border: 1px solid rgba(216, 190, 196, 0.14);
    border-radius: 20px;
    box-shadow: var(--tf-shadow-card);
    padding: 28px 24px 32px;
    text-align: center;
}

.idle-session-card[hidden] {
    display: none !important;
}

.idle-subject-title {
    margin: 0 0 6px;
    font-size: 1.375rem;
    font-weight: 760;
    color: var(--tf-text);
    letter-spacing: -0.025em;
}

.idle-subject-meta {
    margin: 0 0 22px;
    font-size: 0.8125rem;
    color: var(--tf-text-secondary);
}

.qr-container {
    min-height: 300px;
    background: rgba(13, 6, 9, 0.62);
    border: 1.5px dashed rgba(216, 190, 196, 0.24);
    border-radius: 18px;
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    position: relative;
    overflow: hidden;
    padding: 24px;
    transition: border-color 200ms ease, box-shadow 200ms ease;
}

.modern-btn {
    background: var(--tf-cta-bg) !important;
    border: 1px solid transparent !important;
    color: var(--tf-cta-text) !important;
    padding: 10px 22px !important;
    border-radius: 11px !important;
    font-weight: 680 !important;
    font-size: 0.88rem !important;
    box-shadow: 0 2px 10px rgba(0, 0, 0, 0.18) !important;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    cursor: pointer;
    transition: background-color 160ms ease, border-color 160ms ease, opacity 160ms ease !important;
}

.modern-btn:hover { opacity: 0.92; }
.modern-btn:disabled { opacity: 0.5 !important; cursor: not-allowed !important; }

.modern-btn.warning {
    background: var(--tf-amber-bg) !important;
    color: var(--tf-amber-text) !important;
    border: 1px solid var(--tf-amber-border) !important;
    box-shadow: none !important;
}

.modern-btn.secondary {
    background: var(--tf-surface-2) !important;
    color: var(--tf-text) !important;
    border: 1px solid var(--tf-border) !important;
    box-shadow: none !important;
}

.modern-btn.secondary:hover {
    background: var(--tf-hover) !important;
    border-color: var(--tf-border-strong) !important;
}

.qr-alert {
    padding: 14px 18px;
    border-radius: 14px;
    display: flex;
    flex-direction: column;
    align-items: center;
    text-align: center;
    width: 100%;
}
.qr-alert-success { background: var(--tf-emerald-bg); border: 1px solid var(--tf-emerald-border); color: var(--tf-emerald); }
.qr-alert-warning { background: var(--tf-amber-bg); border: 1px solid var(--tf-amber-border); color: var(--tf-amber-text); }
.qr-alert-danger { background: var(--tf-danger-bg); border: 1px solid var(--tf-danger-border); color: var(--tf-danger); }
.qr-alert-info { background: var(--tf-sky-bg); border: 1px solid var(--tf-sky-border); color: var(--tf-sky); }

.live-dot {
    width: 7px;
    height: 7px;
    background: var(--tf-emerald);
    border-radius: 50%;
    animation: pulseDot 2s infinite;
}

@keyframes pulseDot {
    0% { box-shadow: 0 0 0 0 rgba(52, 211, 153, 0.7); }
    70% { box-shadow: 0 0 0 7px rgba(52, 211, 153, 0); }
    100% { box-shadow: 0 0 0 0 rgba(52, 211, 153, 0); }
}

.avatar-circle {
    width: 28px;
    height: 28px;
    background: var(--tf-brand-pill-bg);
    color: var(--tf-rose);
    border-radius: 8px;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    font-weight: 700;
    font-size: 0.75rem;
    border: 1px solid var(--tf-brand-pill-border);
    flex-shrink: 0;
}

.status-badge {
    padding: 3px 9px;
    border-radius: 999px;
    font-size: 0.75rem;
    font-weight: 700;
    text-transform: uppercase;
    display: inline-block;
}
.status-present { background: var(--tf-emerald-bg); color: var(--tf-emerald); border: 1px solid var(--tf-emerald-border); }
.status-late { background: var(--tf-amber-bg); color: var(--tf-amber-text); border: 1px solid var(--tf-amber-border); }
.status-absent, .status-escaped { background: var(--tf-danger-bg); color: var(--tf-danger); border: 1px solid var(--tf-danger-border); }

/* Full-screen QR: the code on the left, who has checked in on the right. */
#projectorModal { display: none; position: fixed; inset: 0; z-index: 99999; flex-direction: column; gap: 20px; padding: 24px; background: #0c0a09; color: white; text-align: center; overflow-y: auto; }
/* The page behind must not scroll or show its scrollbar. */
html.projector-open, html.projector-open body { overflow: hidden; }
/* End class asks for a yes on top of the full-screen QR. */
#tfConfirmModal { z-index: 100000; }
.projector-head { display: flex; align-items: center; justify-content: space-between; gap: 12px 24px; }
.projector-title { min-width: 0; text-align: left; }
.projector-title h3 { margin: 6px 0 0; font-size: 1.8rem; font-weight: 800; color: #f3e7cd; overflow-wrap: anywhere; }
.projector-title .is-class { color: #b39b82; font-size: 0.95rem; }
.projector-actions { display: flex; flex-shrink: 0; gap: 8px; }
.projector-actions .btn { min-height: 44px; }
.projector-main { flex: 1 0 auto; display: grid; grid-template-columns: minmax(0, 1fr) minmax(0, 1fr); gap: 32px; }
.projector-code { display: flex; flex-direction: column; align-items: center; justify-content: center; min-width: 0; }
.projector-side { display: flex; flex-direction: column; gap: 16px; min-width: 0; }
.projector-stats { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 12px; }
.projector-stats:has(> [hidden]) { grid-template-columns: repeat(2, minmax(0, 1fr)); }
@media (max-width: 359.98px) { #closeProjectorBtn, #dismissClassBtn { padding-inline: 10px !important; font-size: 0.875rem; white-space: nowrap; } }
.projector-stats > div { padding: 12px 8px; border: 1px solid rgba(255, 255, 255, 0.1); border-radius: 16px; background: rgba(255, 255, 255, 0.06); }
.projector-stats .is-label { font-size: clamp(0.8rem, 1vw, 1rem); font-weight: 700; color: #b39b82; }
.projector-stats .is-value { font-size: clamp(1.5rem, 2.2vw, 2.4rem); font-weight: 800; line-height: 1.25; font-variant-numeric: tabular-nums; white-space: nowrap; }
/* The list takes the height that is left and scrolls inside, so a big class never makes the page longer. */
.projector-live {
    flex: 1 1 0; min-height: 240px; display: flex; flex-direction: column; text-align: left;
    background: rgba(24, 12, 16, 0.88);
    border: 1px solid rgba(216, 190, 196, 0.25);
    border-radius: 18px;
    padding: 18px 20px;
}
.projector-live h4 { display: flex; align-items: center; gap: 8px; margin: 0 0 12px; }
.projector-live h4, .projector-toggle { font-size: 1rem; font-weight: 700; color: #cfa46f; }
.projector-toggle { display: none; }
.projector-body { flex: 1; min-height: 0; display: flex; flex-direction: column; }
.projector-list { flex: 1; min-height: 0; margin: 0; padding: 0; list-style: none; overflow-y: auto; }
.projector-list li { display: flex; align-items: center; gap: 12px; padding: 10px 4px; border-top: 1px solid rgba(216, 190, 196, 0.14); }
.projector-list li:first-child { border-top: 0; }
.projector-list li.is-new { animation: projectorNew 2.4s ease-out; }
.projector-list .is-name { flex: 1; min-width: 0; font-weight: 700; color: #F3F0EC; font-size: clamp(1.1rem, 1.4vw, 1.5rem); overflow-wrap: anywhere; }
.projector-list .is-time { font-size: 0.9rem; color: #D8BEC4; font-family: var(--tf-font-mono); white-space: nowrap; }
.projector-list .status-badge { min-width: 88px; text-align: center; }
.projector-remove { display: inline-flex; flex-shrink: 0; align-items: center; justify-content: center; gap: 6px; min-width: 44px; min-height: 44px; padding: 0 12px; border: 1px solid rgba(216, 190, 196, 0.4); border-radius: 12px; background: none; color: #F3F0EC; font-size: 0.9rem; font-weight: 700; }
.projector-remove:hover { background: rgba(255, 255, 255, 0.1); }
.projector-remove:disabled { opacity: 0.5; }
.projector-empty { margin: auto; color: #b39b82; text-align: center; }
@keyframes projectorNew { from { background: var(--tf-emerald-bg); } to { background: transparent; } }
@media (prefers-reduced-motion: reduce) { .projector-list li.is-new { animation: none; } }
@media (max-width: 900px) {
    #projectorModal { padding: 16px; }
    #projectorModal { gap: 14px; }
    .projector-main { flex-grow: 0; grid-template-columns: minmax(0, 1fr); gap: 16px; }
    .projector-stats { gap: 8px; }
    .projector-stats > div { padding: 8px 4px; border-radius: 12px; }
    .projector-stats .is-value { font-size: clamp(1rem, 5vw, 1.2rem); }
    /* On a phone the list is a dropdown above the code, so the code stays in view. */
    .projector-side { order: -1; gap: 10px; }
    .projector-live { flex: none; min-height: 0; padding: 0 14px; }
    .projector-live h4 { display: none; }
    .projector-toggle { display: flex; align-items: center; gap: 8px; width: 100%; min-height: 48px; padding: 0; border: 0; background: none; text-align: left; }
    .projector-toggle .bi { margin-left: auto; transition: transform 160ms ease; }
    .projector-toggle[aria-expanded="true"] .bi { transform: rotate(180deg); }
    .projector-toggle[aria-expanded="false"] + .projector-body { display: none; }
    .projector-body { padding-bottom: 12px; }
    .projector-list { max-height: 45vh; }
    .projector-list .is-name { font-size: 1rem; }
}
@media (max-width: 600px) {
    .projector-head { flex-direction: column-reverse; align-items: stretch; }
    .projector-actions { justify-content: space-between; }
    .projector-title .badge { display: none; }
    .projector-title h3 { margin: 0; font-size: 1.4rem; }
    #projectorCodeSection { padding: 12px 14px !important; }
    /* The time goes under the name, so a long name has room. */
    .projector-list li { display: grid; grid-template-columns: auto minmax(0, 1fr) auto auto; gap: 0 10px; }
    .projector-list .avatar-circle, .projector-list .status-badge, .projector-remove { grid-row: 1 / 3; align-self: center; }
    .projector-list .is-time { grid-area: 2 / 2; font-size: 0.8rem; }
    .projector-list .status-badge { grid-column: 3; min-width: 0; }
    .projector-remove { grid-column: 4; padding: 0; }
    .projector-remove span { display: none; }
}

.room-place { display: flex; flex-wrap: wrap; align-items: center; gap: 12px; max-width: 580px; margin: 16px auto 0; padding: 14px 16px; border: 1px solid var(--tf-border); border-radius: 14px; text-align: left; }
.room-place.is-missing { border-color: var(--tf-amber-border); }
.room-place > .bi { font-size: 1.25rem; color: var(--tf-text-secondary); }
.room-place.is-missing > .bi { color: var(--tf-amber-text); }
.room-place-text { flex: 1 1 200px; min-width: 0; }
.room-place-text strong { display: block; font-size: 0.9375rem; color: var(--tf-text); overflow-wrap: anywhere; }
.room-place-text span { display: block; font-size: 0.8125rem; line-height: 1.45; color: var(--tf-text-secondary); }
.room-place-pick { flex: 1 1 100%; min-height: 44px; }
.room-place-actions { display: flex; flex-wrap: wrap; gap: 8px; }
.room-place-actions .lam-btn { min-height: 44px; }
.room-place-actions [hidden] { display: none; }
@media (max-width: 575.98px) {
    .room-place-text { flex-basis: 0; }
    .room-place-actions, .room-place-actions .lam-btn { flex: 1 1 100%; justify-content: center; }
}
.room-map-dialog { width: min(640px, calc(100vw - 24px)); max-height: calc(100dvh - 24px); margin: auto; padding: 0; border: 1px solid var(--oc-border-strong); border-radius: 16px; background: var(--tf-surface); color: var(--tf-text-soft); }
.room-map-dialog::backdrop { background: rgba(5, 2, 3, .72); }
.room-map-body { display: grid; gap: 12px; padding: 20px; }
.room-map-body h2 { margin: 0; font-size: 1rem; font-weight: 700; color: var(--tf-text); }
.room-map-body p { margin: 0; font-size: 0.875rem; }
.room-map-actions { display: flex; justify-content: flex-end; flex-wrap: wrap; gap: 10px; }
#roomMap { height: min(380px, 48dvh); border-radius: 12px; z-index: 0; }
#roomMap .leaflet-control-layers label { display: flex; align-items: center; min-height: 32px; margin: 0; color: #1c1c1c; font-size: 0.8125rem; cursor: pointer; }
#roomMap .leaflet-control-layers label > span { display: flex; align-items: center; gap: 6px; }
#roomMap .leaflet-control-layers input { flex: none; margin: 0; }
.room-map-pin { display: grid; place-items: end center; color: #b3202c; font-size: 2.125rem; line-height: 1; text-shadow: 0 1px 3px rgba(0, 0, 0, .45); }

@media (max-width: 768px) {
    .idle-session-card {
        padding: 18px 14px 22px;
        border-radius: 16px;
    }
    #qrCodeContainer {
        min-height: 240px !important;
        padding: 16px !important;
    }
}
</style>
@endpush

@section('content')
@php
    $hasActiveSession = !empty($activeSessionPayload);
    $assistantNames = $studentAssistants->pluck('student.name')->filter()->join(', ');
@endphp

<div class="container-fluid px-0 px-md-3">
    <div id="mainSection" class="lam-page-wrap">
        {{-- 1. Compact Top Utility Strip (Breadcrumb + Submissions) --}}
        <nav class="lam-utility-bar" aria-label="Attendance session utilities">
            <div class="lam-utility-left">
                <div class="lam-breadcrumb" aria-label="Breadcrumb">
                    <a href="{{ route('teacher.classroom.index') }}" class="lam-breadcrumb-link">My Classes</a>
                    <span class="lam-breadcrumb-sep" aria-hidden="true">/</span>
                    <a href="{{ route('teacher.classroom.show', $subject->code) }}" class="lam-breadcrumb-link">{{ $subject->code }}</a>
                    <span class="lam-breadcrumb-sep" aria-hidden="true">/</span>
                    <span class="lam-breadcrumb-current" aria-current="page">Live QR</span>
                </div>
                @if($assistantNames !== '')
                    <span class="lam-context-chip is-muted" title="Assigned Student Assistants">
                        <i class="bi bi-person-badge" aria-hidden="true"></i>
                        <span>Assistants: {{ $assistantNames }}</span>
                    </span>
                @endif
                <span id="teacherQrGenerator" class="lam-context-chip is-muted" @if(empty($activeSessionPayload['generated_by'])) hidden @endif>
                    {{ !empty($activeSessionPayload['generated_by']) ? 'QR by ' . $activeSessionPayload['generated_by'] : '' }}
                </span>
            </div>

            <div class="lam-utility-right">
                {{-- Stays visible for the whole session, so nobody checks in from anywhere without the teacher knowing. --}}
                <button type="button" id="locationCheckOn" class="lam-util-btn" title="Use the place where this device is now" hidden>
                    <i class="bi bi-geo-alt" aria-hidden="true"></i>
                    <span id="locationCheckOnText">Location check on</span>
                </button>
                <span id="locationCheckSource" class="lam-context-chip is-muted" hidden></span>
                <button type="button" id="locationCheckOff" class="lam-util-btn is-alert" hidden>
                    <i class="bi bi-geo-alt" aria-hidden="true"></i>
                    <span id="locationCheckOffText">Location check off. Turn on</span>
                </button>
                @if (auth()->user()->isTeacher() && (int) $subject->instructor_id === (int) auth()->id())
                    <a href="{{ route('teacher.classroom.assistant-attendance.index', $subject->code) }}" class="lam-util-btn">
                        <i class="bi bi-file-earmark-text" aria-hidden="true"></i>
                        <span>Assistant Submissions</span>
                    </a>
                @endif
            </div>
        </nav>

        {{-- STATE A: No Active Session (Idle QR Placeholder + Start Session) --}}
        <div id="idleQrStage" class="idle-session-card" @if($hasActiveSession) hidden @endif>
            <h1 class="idle-subject-title">
                <i class="bi bi-qr-code-scan me-1" style="color: var(--tf-rose);" aria-hidden="true"></i>
                {{ $subject->name }} ({{ $subject->code }})
            </h1>
            <p class="idle-subject-meta">
                @if($subject->course){{ $subject->course }} &bull; @endif Year {{ $subject->year_level }} &bull; Semester {{ $subject->semester }}@if($subject->section) &bull; Sec {{ $subject->section }}@endif
            </p>

            <div id="qrCodeContainer" class="qr-container" style="margin: 0 auto; max-width: 580px;">
                <div style="color: var(--tf-text-secondary);">
                    <i class="bi bi-qr-code" style="font-size: 4rem; opacity: 0.45; margin-bottom: 1rem; color: var(--tf-rose); display: block;" aria-hidden="true"></i>
                    <h2 style="color: var(--tf-text); font-weight: 700; margin-bottom: 6px; font-size: 1.15rem;">No session running</h2>
                    <p id="idleQrHint" style="color: var(--tf-text-secondary); margin: 0; font-size: 0.9rem;" @unless($attendancePeriod->isOpen()) hidden @endunless>Start the session to show the QR code students scan.</p>
                    <p id="scheduleStatus" class="aw-reason @if($attendancePeriod->isOpen()) is-open @endif" style="margin-top: 6px; font-size: 0.9rem;" role="status">{{ $attendancePeriod->fullMessage() }}</p>
                </div>
            </div>

            @if (!empty($roomPlaces))
                <section id="roomPlace" class="room-place" aria-label="Room location" hidden>
                    @if (count($roomPlaces) > 1)
                        <select id="roomPlacePick" class="tf-select room-place-pick" aria-label="Room"></select>
                    @endif
                    <i class="bi bi-geo-alt" aria-hidden="true"></i>
                    <div class="room-place-text">
                        <strong id="roomPlaceName"></strong>
                        <span id="roomPlaceStatus" role="status"></span>
                    </div>
                    <div class="room-place-actions">
                        <button type="button" class="lam-btn" id="roomPlaceOther">Another room today</button>
                        <button type="button" class="lam-btn" id="roomPlaceUsual">Use the usual room</button>
                        <button type="button" class="lam-btn" id="roomPlaceChange">Change location</button>
                        <button type="button" class="lam-btn" id="roomPlaceHere">I'm in the room now</button>
                        <button type="button" class="lam-btn" id="roomPlaceMap">Mark on the map</button>
                    </div>
                </section>
            @endif

            <div class="mt-4 d-flex flex-wrap justify-content-center gap-3">
                <button type="button" id="startBtn" class="btn modern-btn btn-lg" aria-describedby="scheduleStatus" @disabled(!$attendancePeriod->isOpen())>
                    <i class="bi bi-play-fill me-2" aria-hidden="true"></i> Start Session
                </button>
            </div>

            <div id="statusMessages" class="mt-3" style="max-width: 580px; margin-left: auto; margin-right: auto;"></div>
        </div>

        {{-- STATE B: Unified Real-Time Live Attendance Monitor --}}
        @include('partials.live-attendance-monitor', [
            'role' => 'teacher',
            'subject' => $subject,
            'session' => null,
            'clockinsUrl' => route('teacher.qr.clockins'),
            'canControlSession' => true,
            'canOverrideStatus' => true,
            'initiallyVisible' => $hasActiveSession,
            'initialStartedAt' => $activeSessionPayload['session_started_at'] ?? null,
            'qrDockPartial' => null,
            // Tried in the test classes first.
            'headCount' => \App\Services\TestDataService::isTestClass($subject),
        ])
    </div>
</div>

{{-- Fullscreen Live QR Code Modal --}}
<div id="projectorModal" role="dialog" aria-modal="true" aria-labelledby="projectorTitle">
    <div class="projector-head">
        <div class="projector-title">
            <span class="badge" style="background: linear-gradient(135deg, var(--gold), #b88a44); color: #1a1a2e; font-size: 0.85rem; padding: 6px 16px; border-radius: 99px; font-weight: 800;">
                <i class="bi bi-broadcast me-1" aria-hidden="true"></i> Live Attendance
            </span>
            <h3 id="projectorTitle">{{ $subject->name }}</h3>
            <div class="is-class">{{ $subject->code }} &bull; Year {{ $subject->year_level }} &bull; Section {{ $subject->section ?? 'Regular' }}</div>
        </div>
        <div class="projector-actions">
            <button type="button" id="closeProjectorBtn" class="btn btn-outline-light rounded-pill px-3">
                <i class="bi bi-x-lg me-1" aria-hidden="true"></i> Close this view
            </button>
            <button type="button" id="dismissClassBtn" class="btn btn-outline-warning rounded-pill px-3">
                <i class="bi bi-door-open me-1" aria-hidden="true"></i> End class
            </button>
        </div>
    </div>

    <div class="projector-main">
    <div class="projector-code">
        <div id="projectorQrWrapper" style="background: white; border-radius: 28px; padding: 22px; display: inline-block; box-shadow: 0 24px 64px rgba(0,0,0,0.8); margin-bottom: 16px;">
            <div id="projectorQrCode"></div>
        </div>

        <div id="projectorCodeSection" style="background: rgba(255,255,255,0.06); border: 1.5px solid rgba(207,164,111,0.4); border-radius: 22px; padding: 14px 28px; max-width: 480px; margin: 0 auto;">
            <div style="display: flex; align-items: center; justify-content: center; gap: 10px; font-size: 0.82rem; text-transform: uppercase; font-weight: 800; color: #b39b82; letter-spacing: 1.5px; margin-bottom: 2px;">
                <span><i class="bi bi-key-fill text-warning me-1" aria-hidden="true"></i> Check-in code</span>
                <button type="button" id="copyCodeBtn" class="btn btn-sm btn-outline-light rounded-pill px-2 py-0" style="font-size: 0.75rem; letter-spacing: 0.02em; text-transform: none;" title="Copy the check-in code">
                    <i class="bi bi-copy me-1" aria-hidden="true"></i>Copy
                </button>
            </div>
            <div id="projectorSessionCode" style="font-size: 3.4rem; font-weight: 900; letter-spacing: 8px; color: #ffd700; font-family: monospace; text-shadow: 0 0 24px rgba(255,215,0,0.5); line-height: 1.1;">
                ------
            </div>
            <div style="font-size: 0.8rem; color: #b39b82; margin-top: 4px;">
                Scan the QR code, or type this code in the app
            </div>
        </div>
    </div>

    <div class="projector-side">
        <div class="projector-stats">
            <div><div class="is-label">Checked in</div><div class="is-value" id="projectorCount" style="color: #4ade80;">0 / 0</div></div>
            <div id="projectorCountdownBox"><div class="is-label">New code in</div><div class="is-value" id="projectorCountdown" style="color: #fbbf24;">15s</div></div>
            <div><div class="is-label">Time left</div><div class="is-value" id="projectorSessionRemaining" style="color: #60a5fa;">--:--</div></div>
        </div>
        <section class="projector-live" aria-label="Live student check-ins">
            <h4><span class="live-dot" aria-hidden="true"></span> Live student check-ins</h4>
            <button type="button" id="projectorLiveToggle" class="projector-toggle" aria-expanded="false" aria-controls="projectorLiveBody">
                <span class="live-dot" aria-hidden="true"></span>
                <span>Live student check-ins (<span id="projectorLiveCount">0</span>)</span>
                <i class="bi bi-chevron-down" aria-hidden="true"></i>
            </button>
            <div id="projectorLiveBody" class="projector-body">
                <ul id="projectorCheckIns" class="projector-list" hidden></ul>
                <p id="projectorEmpty" class="projector-empty">Waiting for students to scan or enter the code...</p>
            </div>
        </section>
    </div>
    </div>
</div>

{{-- For laptops, which cannot find the room by themselves. --}}
<dialog id="roomMapDialog" class="room-map-dialog" aria-labelledby="roomMapTitle">
    <div class="room-map-body">
        <h2 id="roomMapTitle">Where is this class?</h2>
        <p id="roomMapHint"></p>
        <div id="roomMap"></div>
        <p id="roomMapStatus" role="status"></p>
        <div class="room-map-actions">
            <button type="button" class="lam-btn" id="roomMapCancel">Cancel</button>
            <button type="button" class="lam-btn lam-btn-primary" id="roomMapSave" disabled>Use this place</button>
        </div>
    </div>
</dialog>

<script @cspNonce src="{{ asset('js/qrcode.min.js') }}"></script>
<script @cspNonce src="{{ asset('js/live-attendance-monitor.js') }}?v={{ filemtime(public_path('js/live-attendance-monitor.js')) }}"></script>
<script @cspNonce src="{{ asset('js/school-map.js') }}?v={{ filemtime(public_path('js/school-map.js')) }}"></script>
@if(\App\Services\TestDataService::isTestClass($subject))
<script @cspNonce src="{{ asset('js/head-count.js') }}?v={{ filemtime(public_path('js/head-count.js')) }}"></script>
@endif
@php
    $campusLatValue = \App\Models\Setting::get('gps_lat');
    $campusLngValue = \App\Models\Setting::get('gps_lng');
    $campusGpsAnchor = is_numeric($campusLatValue) && is_numeric($campusLngValue)
        && abs((float) $campusLatValue) <= 90 && abs((float) $campusLngValue) <= 180
        && !\App\Services\LocationIntegrityService::isNullIsland((float) $campusLatValue, (float) $campusLngValue)
        ? ['latitude' => (float) $campusLatValue, 'longitude' => (float) $campusLngValue]
        : null;
    $defaultCampusRadius = \App\Services\LocationIntegrityService::defaultCampusRadius() ?: \App\Services\LocationIntegrityService::DEFAULT_SESSION_RADIUS_METERS;
    $gpsVerificationEnabled = $gpsVerificationEnabled ?? app(\App\Services\FeatureFlagService::class)->enabled('feature.gps_verification');
@endphp
<script nonce="{{ csp_nonce() }}">
function getQrCsrfToken() {
    return document.querySelector('meta[name="csrf-token"]')?.content || '{{ csrf_token() }}';
}

function escapeHtml(value) {
    return String(value ?? '').replace(/[&<>"']/g, character => ({
        '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#039;'
    })[character]);
}

let sharedAudioCtx = null;
let currentSession = @json($activeSessionPayload ?? null);
const CAMPUS_GPS_ANCHOR = @json($campusGpsAnchor);
const CLASS_RECORDS_URL = @json(route('teacher.classroom.show', $subject->code));

function isCampusAnchorLocation(latitude, longitude) {
    if (!CAMPUS_GPS_ANCHOR || !Number.isFinite(Number(latitude)) || !Number.isFinite(Number(longitude))) return false;
    const latMeters = (Number(latitude) - CAMPUS_GPS_ANCHOR.latitude) * 111195;
    const lngMeters = (Number(longitude) - CAMPUS_GPS_ANCHOR.longitude) * 111195 * Math.cos(CAMPUS_GPS_ANCHOR.latitude * Math.PI / 180);
    return Math.hypot(latMeters, lngMeters) <= 2;
}

let placeChanges = 0;
let selectedLocationSource = currentSession && (currentSession.location_source === 'campus_anchor' ||
    isCampusAnchorLocation(currentSession.classroom_lat, currentSession.classroom_lng)) ? 'campus_anchor' : 'device';

window.attendanceUpdateGuard = () => {
    if (!currentSession || currentSession.active === false) return null;
    const end = Date.parse(currentSession.session_end || '');
    return !Number.isFinite(end) || end > serverNow()
        ? 'End the active attendance session before updating.'
        : null;
};

// Times come from the server. The clock of this device may be wrong, so it only counts the seconds since.
let serverClock = { at: {{ now()->timestamp }} * 1000, since: performance.now() };
function serverNow() {
    return serverClock.at + (performance.now() - serverClock.since);
}
function setServerClock(seconds) {
    if (seconds) serverClock = { at: seconds * 1000, since: performance.now() };
}

let schedulePeriod = @json($attendancePeriod->toArray());
let timerInterval = null;
let scheduleCheckInterval = null;
let refreshCountdownInterval = null;
let teacherLocation = null;
let teacherLocationIssue = '';
let locationRequestSerial = 0;
let refreshCountdownSeconds = 15;
let isRefreshingQr = false;
let isEndingSession = false;
let isStartingSession = false;
let isReleasingStudents = false;

const GPS_VERIFICATION_ENABLED = @json((bool) $gpsVerificationEnabled);
const DEFAULT_GPS_RADIUS = @json($defaultCampusRadius);
let selectedRadius = !GPS_VERIFICATION_ENABLED
    ? 0
    : (currentSession && currentSession.radius_meters !== null && currentSession.radius_meters !== undefined
        ? Number(currentSession.radius_meters)
        : DEFAULT_GPS_RADIUS);

const idleQrStage = document.getElementById('idleQrStage');
const startBtn = document.getElementById('startBtn');
const copyCodeBtn = document.getElementById('copyCodeBtn');
const openProjectorFromQrBtn = document.getElementById('openProjectorFromQrBtn');
const monitorRoot = document.getElementById('liveAttendanceMonitor');

const liveMonitor = monitorRoot && window.LiveAttendanceMonitor
    ? new window.LiveAttendanceMonitor(monitorRoot, {
        pollIntervalMs: 4000,
        autoOpenQrOnDesktop: false,
        onShowQr: () => openProjectorMode(),
        onProjector: () => openProjectorMode(),
        onRelease: (student) => releaseStudent(student),
        onClassLeaving: (count) => showTeacherToast(`${count} students are outside the room. If you dismissed the class, tap End Session.`, 'warning'),
        onEndSession: () => stopCurrentSession({ skipConfirm: false }),
        onOverrideStatus: (studentId, newStatus, event) => overrideStatus(studentId, newStatus, event),
        onNewCheckIn: (student) => {
            playClockInChime();
            const channelNote = student.verification_channel === 'peer_biometric'
                ? ' via Peer Biometric'
                : (student.has_captured_selfie ? ' with selfie' : '');
            showTeacherToast(`${student.name} checked in (${student.status})${channelNote}`, 'success');
        },
        onSessionEnded: () => {
            if (currentSession && currentSession.active !== false) {
                returnToInactiveState({
                    title: 'Session Ended',
                    message: 'Attendance session has closed. All student check-ins have been preserved.',
                });
            }
        },
        onDataLoaded: (payload, students) => {
            if (!payload || !payload.stats) return;
            renderProjectorCheckIns(students || []);
            headCount?.update(students || [], currentSession?.session_id || currentSession?.id || null);
            const total = Number(payload.stats.total_students || 0);
            const clockedIn = payload.stats.clocked_in !== undefined
                ? Number(payload.stats.clocked_in)
                : Number(payload.stats.present || 0) + Number(payload.stats.late || 0);
            const projCount = document.getElementById('projectorCount');
            if (projCount) projCount.textContent = `${clockedIn} / ${total}`;
        },
    })
    : null;

const headCountBox = document.getElementById('headCount');
const headCount = headCountBox && window.HeadCount
    ? new window.HeadCount(headCountBox, {
        mark: (studentId, status) => overrideStatus(studentId, status),
        storage: window.sessionStorage,
    })
    : null;

openProjectorFromQrBtn?.addEventListener('click', openProjectorMode);
document.getElementById('closeProjectorBtn')?.addEventListener('click', closeProjectorMode);
document.getElementById('projectorLiveToggle')?.addEventListener('click', ({ currentTarget }) => {
    currentTarget.setAttribute('aria-expanded', String(currentTarget.getAttribute('aria-expanded') !== 'true'));
});
document.getElementById('dismissClassBtn')?.addEventListener('click', () => stopCurrentSession({ dismiss: true }));
copyCodeBtn?.addEventListener('click', copySessionCode);
document.getElementById('headerCodePill')?.addEventListener('click', copySessionCode);

function updateGeneratorChip(name) {
    const label = document.getElementById('teacherQrGenerator');
    if (!label) return;
    if (name) {
        label.textContent = 'QR by ' + name;
        label.hidden = false;
    } else {
        label.textContent = '';
        label.hidden = true;
    }
}

document.addEventListener('DOMContentLoaded', () => {
    if (currentSession) {
        if (currentSession.radius_meters !== undefined && currentSession.radius_meters !== null) {
            selectedRadius = Number(currentSession.radius_meters);
        }
        enterActiveMonitorState(currentSession);
    } else {
        watchSchedule();
    }

    if (!currentSession && GPS_VERIFICATION_ENABLED && DEFAULT_GPS_RADIUS > 0) {
        captureTeacherLocation();
    }
    subscribeToTeacherAttendanceUpdates();
});

function cleanupTimers() {
    if (timerInterval) { clearInterval(timerInterval); timerInterval = null; }
    if (refreshCountdownInterval) { clearInterval(refreshCountdownInterval); refreshCountdownInterval = null; }
    if (scheduleCheckInterval) { clearTimeout(scheduleCheckInterval); scheduleCheckInterval = null; }
}

window.addEventListener('beforeunload', () => {
    cleanupTimers();
    liveMonitor?.stop();
    if (typeof abortTeacherLocationCapture === 'function') abortTeacherLocationCapture();
});
window.addEventListener('pagehide', () => {
    cleanupTimers();
    liveMonitor?.stop();
    if (typeof abortTeacherLocationCapture === 'function') abortTeacherLocationCapture();
    if (sharedAudioCtx && sharedAudioCtx.state !== 'closed') {
        sharedAudioCtx.close().catch(() => {});
    }
});

async function checkScheduleStatus() {
    try {
        const response = await fetch('{{ route("teacher.qr.schedule") }}?' + new URLSearchParams({
            subject_code: '{{ $subject->code }}'
        }), { headers: { Accept: 'application/json' }, cache: 'no-store' });
        const answer = await response.json();
        if (!response.ok) throw new Error(answer.error || answer.message || 'Unable to check the class schedule.');
        schedulePeriod = answer;
        updateScheduleUI();
    } catch (error) {
        console.error('Error checking schedule:', error);
        showScheduleState(false, 'The class schedule could not be checked. Attendance can start once you are connected.');
    }
}

// Ask again the moment the class begins or ends, and every 30 seconds in case the schedule was changed.
function watchSchedule() {
    clearTimeout(scheduleCheckInterval);
    const wait = Math.min(30, Math.max(1, schedulePeriod?.changes_in ?? 30));
    scheduleCheckInterval = setTimeout(async () => {
        if (!document.hidden && !currentSession) await checkScheduleStatus();
        if (!currentSession) watchSchedule();
    }, wait * 1000 + 300);
}
document.addEventListener('visibilitychange', () => {
    if (!document.hidden && !currentSession) checkScheduleStatus().then(watchSchedule);
});

function renderStatusAlert(variantClass, iconClass, iconColor, titleIconClass, titleText, bodyLines, actionLink = null) {
    const statusMessages = document.getElementById('statusMessages');
    if (!statusMessages) return;

    const alertBox = document.createElement('div');
    alertBox.className = `qr-alert ${variantClass}`;
    if (variantClass === 'qr-alert-success' || variantClass === 'qr-alert-info') {
        alertBox.setAttribute('data-alert-banner', '');
        alertBox.setAttribute('role', 'status');
        if (!actionLink) {
            alertBox.setAttribute('data-alert-transient', '');
        }
    }

    const leadIcon = document.createElement('i');
    leadIcon.className = `bi ${iconClass} mb-2`;
    leadIcon.style.cssText = `font-size: 1.5rem; color: ${iconColor};`;

    const contentWrap = document.createElement('div');
    const titleEl = document.createElement('h6');
    titleEl.className = 'qr-alert-title mb-1';
    const titleIcon = document.createElement('i');
    titleIcon.className = `bi ${titleIconClass} me-1`;
    titleEl.append(titleIcon, document.createTextNode(String(titleText ?? '')));

    const bodyEl = document.createElement('p');
    bodyEl.className = 'qr-alert-body mb-0';
    bodyEl.style.whiteSpace = 'pre-line';

    bodyLines.forEach((entry, idx) => {
        if (idx > 0) bodyEl.appendChild(document.createElement('br'));
        if (entry && typeof entry === 'object' && 'label' in entry) {
            const strong = document.createElement('strong');
            strong.textContent = `${entry.label}: `;
            bodyEl.append(strong, document.createTextNode(String(entry.value ?? '')));
        } else {
            bodyEl.appendChild(document.createTextNode(String(entry ?? '')));
        }
    });

    contentWrap.append(titleEl, bodyEl);
    if (actionLink && actionLink.href && actionLink.label) {
        const linkEl = document.createElement('a');
        linkEl.href = actionLink.href;
        linkEl.className = 'btn modern-btn secondary mt-3';
        linkEl.style.padding = '7px 14px';
        linkEl.textContent = actionLink.label;
        contentWrap.append(linkEl);
    }

    alertBox.append(leadIcon, contentWrap);
    statusMessages.replaceChildren(alertBox);
}

function updateScheduleUI() {
    showScheduleState(schedulePeriod.open, schedulePeriod.message);
}

function showScheduleState(open, message) {
    const status = document.getElementById('scheduleStatus');
    if (status.textContent !== message) status.textContent = message;
    status.classList.toggle('is-open', open);
    document.getElementById('idleQrHint').hidden = !open;
    if (isStartingSession) return;
    startBtn.disabled = !open;
    startBtn.innerHTML = '<i class="bi bi-play-fill me-2" aria-hidden="true"></i> Start Session';
}

function enterActiveMonitorState(sessionData) {
    if (!sessionData) return;
    if (idleQrStage) idleQrStage.hidden = true;

    updateQrDockControls();
    updateLocationCheckStatus();
    showQRCode(sessionData.scan_url);
    if (document.getElementById('qrRefreshCountdown')) {
        document.getElementById('qrRefreshCountdown').style.display = 'flex';
    }
    resetRefreshTimers();
    startSessionTimer(sessionData.session_end);

    liveMonitor?.start({
        sessionId: sessionData.session_id || sessionData.id,
        startedAt: sessionData.session_started_at || 'Just now',
    });
}

function updateHeaderCodeRing(remainingSecs, totalTtl) {
    const ttlEl = monitorRoot?.querySelector('[data-lam-header-code-ttl]');
    const ringFg = monitorRoot?.querySelector('[data-lam-code-ring-fg]');
    const formatted = formatTtlCountdown(remainingSecs);
    if (ttlEl) ttlEl.textContent = remainingSecs > 300 ? '' : `(${formatted})`;
    if (ringFg) {
        const circumference = 2 * Math.PI * 7.5;
        const ratio = Math.max(0, Math.min(1, remainingSecs / Math.max(1, totalTtl)));
        ringFg.style.strokeDasharray = `${circumference}`;
        ringFg.style.strokeDashoffset = `${circumference * (1 - ratio)}`;
        ringFg.classList.toggle('is-expiring', remainingSecs <= 3);
    }
}

function updateQrDockControls() {
    const codeSection = document.getElementById('attendanceCodeSection');
    const projectorCodeSection = document.getElementById('projectorCodeSection');
    const codeBox = document.getElementById('displaySessionCode');
    const pCode = document.getElementById('projectorSessionCode');
    const headerCodePill = document.getElementById('headerCodePill');
    const headerCodeVal = monitorRoot?.querySelector('[data-lam-header-code]');
    if (currentSession && (currentSession.formatted_code || currentSession.session_code)) {
        const rawCode = String(currentSession.formatted_code || currentSession.session_code);
        const spacedCode = /^\d{6}$/.test(rawCode.replace(/\s+/g, ''))
            ? rawCode.replace(/\s+/g, '').replace(/(\d{3})(\d{3})/, '$1 $2')
            : rawCode;
        if (codeBox) codeBox.textContent = spacedCode;
        if (pCode) pCode.textContent = spacedCode;
        if (headerCodeVal) headerCodeVal.textContent = spacedCode;
        if (headerCodePill) headerCodePill.hidden = false;
        if (codeSection) codeSection.style.display = 'flex';
        if (projectorCodeSection) projectorCodeSection.style.display = 'block';
    } else {
        if (headerCodePill) headerCodePill.hidden = true;
        if (codeSection) codeSection.style.display = 'none';
        if (projectorCodeSection) projectorCodeSection.style.display = 'none';
    }
}

// Start session (silent automatic geofence resolution)
startBtn.addEventListener('click', async () => {
    if (isStartingSession) return;
    try {
        isStartingSession = true;
        startBtn.disabled = true;
        startBtn.innerHTML = '<span class="spinner-border spinner-border-sm me-2" role="status"></span> Starting session...';

        const anotherRoom = otherRoomToday === 'new' && GPS_VERIFICATION_ENABLED && DEFAULT_GPS_RADIUS > 0;
        const sendStartRequest = async (geoPlan) => {
            const bodyPayload = {
                subject_code: '{{ $subject->code }}',
                classroom_lat: geoPlan.lat,
                classroom_lng: geoPlan.lng,
                teacher_accuracy: geoPlan.accuracy,
                teacher_location_timestamp_ms: geoPlan.timestamp,
                teacher_location_age_ms: roomFixAge(geoPlan),
                location_source: geoPlan.source,
                radius_meters: geoPlan.radius,
                other_room: anotherRoom,
                usual_room: usualRoomChosen
            };

            const response = await fetch('{{ route("teacher.qr.start") }}', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': getQrCsrfToken(),
                    'Accept': 'application/json'
                },
                body: JSON.stringify(bodyPayload)
            });

            const data = await response.json().catch(() => ({}));
            if (!response.ok && !data.message) {
                data.message = response.status === 419
                    ? 'Your session expired. Refresh the page and try again.'
                    : (response.status === 429
                        ? 'Too many requests. Please wait a moment and try again.'
                        : 'Server error (' + response.status + '). Please try again.');
            }
            return { response, data };
        };

        // The room comes first, so a class started from the hallway or the office is still checked against its room.
        const choosePlace = () => {
            if (anotherRoom) return otherRoomGeofence();
            return GPS_VERIFICATION_ENABLED && DEFAULT_GPS_RADIUS > 0 ? savedRoomGeofence() : resolveSessionGeofence();
        };
        let geoPlan = await choosePlace();
        if (!geoPlan) {
            showTeacherToast('The session did not start. Mark the room on the map, or choose the usual room.', 'info');
            return;
        }
        let { response, data } = await sendStartRequest(geoPlan);

        if (!data.success && data.error_type === 'no_saved_location') {
            geoPlan = await resolveSessionGeofence();
            ({ response, data } = await sendStartRequest(geoPlan));
        }

        if (!data.success && response.status === 422 && geoPlan.radius > 0 && geoPlan.source === 'device' && /expired|stale|fresh/i.test(String(data.message || ''))) {
            startBtn.innerHTML = '<span class="spinner-border spinner-border-sm me-2" role="status"></span> Refreshing location...';
            geoPlan = anotherRoom ? await otherRoomGeofence() : await resolveSessionGeofence({ forceFresh: true });
            if (!geoPlan) return;
            ({ response, data } = await sendStartRequest(geoPlan));
        }

        if (data.success) {
            currentSession = data;
            selectedLocationSource = data.location_source || geoPlan.source || 'device';
            selectedRadius = (data.radius_meters !== undefined && data.radius_meters !== null)
                ? Number(data.radius_meters)
                : geoPlan.radius;

            otherRoomToday = '';
            usualRoomChosen = false;
            renderProjectorCheckIns([]);

            if (scheduleCheckInterval) {
                clearInterval(scheduleCheckInterval);
                scheduleCheckInterval = null;
            }
            const statusEl = document.getElementById('statusMessages');
            if (statusEl) statusEl.innerHTML = '';

            enterActiveMonitorState(data);

            const startToastMsg = !GPS_VERIFICATION_ENABLED || DEFAULT_GPS_RADIUS <= 0
                ? 'Attendance is open.'
                : (selectedRadius <= 0
                    ? 'No room location is saved. Students can check in from anywhere until you turn it on. Tap "Turn on" to mark the room, or open this class on your phone in the room.'
                    : (data.center?.other_room
                        ? `Students must be within ${selectedRadius} m of the other room. The usual room keeps its saved location.`
                    : selectedLocationSource === 'saved'
                        ? `Students must be within ${selectedRadius} m of the place saved for this class. In another room? Tap Location check.`
                        : `Students must be within ${selectedRadius} m of where you are now. This place is saved as the room. Not in the room yet? Tap Location check when you get there.`));
            showTeacherToast(startToastMsg, GPS_VERIFICATION_ENABLED && DEFAULT_GPS_RADIUS > 0 && selectedRadius <= 0 ? 'warning' : 'success');
        } else {
            renderStatusAlert('qr-alert-warning', 'bi-exclamation-triangle-fill', '#f59e0b', 'bi-exclamation-triangle', 'Cannot Start Session', [data.message || 'Unable to start session.']);
        }
    } catch (error) {
        console.error('Error:', error);
        renderStatusAlert('qr-alert-danger', 'bi-wifi-off', '#ef4444', 'bi-exclamation-octagon', 'Network Error', [error.message || 'Request failed.']);
    } finally {
        isStartingSession = false;
        updateScheduleUI();
        if (!currentSession) {
            renderRoomPlace();
            checkScheduleStatus();
        }
    }
});

/** A short sound when a student checks in. */
function playClockInChime() {
    try {
        const AudioCtx = window.AudioContext || window.webkitAudioContext;
        if (!AudioCtx) return;
        if (!sharedAudioCtx || sharedAudioCtx.state === 'closed') {
            sharedAudioCtx = new AudioCtx();
        }
        if (sharedAudioCtx.state === 'suspended') {
            sharedAudioCtx.resume().catch(() => {});
        }
        const ctx = sharedAudioCtx;
        const osc = ctx.createOscillator();
        const gain = ctx.createGain();
        osc.connect(gain);
        gain.connect(ctx.destination);
        osc.type = 'triangle';
        osc.frequency.setValueAtTime(587.33, ctx.currentTime);
        osc.frequency.setValueAtTime(880, ctx.currentTime + 0.08);
        gain.gain.setValueAtTime(0.14, ctx.currentTime);
        gain.gain.exponentialRampToValueAtTime(0.001, ctx.currentTime + 0.35);
        osc.start();
        osc.stop(ctx.currentTime + 0.35);
    } catch (_) {}
}

function copySessionCode(event) {
    if (!currentSession || !currentSession.session_code) {
        showTeacherToast('There is no check-in code to copy', 'error');
        return;
    }
    const cleanCode = currentSession.session_code;
    window.Motion.copy(cleanCode, event?.currentTarget, { done: `Check-in code ${cleanCode} copied.`, failed: `Check-in code: ${cleanCode}` });
}

function openProjectorMode() {
    const modal = document.getElementById('projectorModal');
    if (!modal || !currentSession) return;
    modal.style.display = 'flex';
    document.documentElement.classList.add('projector-open');
    if (currentSession.scan_url) {
        renderProjectorQrCanvas(currentSession.scan_url);
    }
    document.getElementById('closeProjectorBtn').focus({ preventScroll: true });
    if (document.documentElement.requestFullscreen) {
        document.documentElement.requestFullscreen().catch(() => {});
    }
}

// Going full screen changes the size after the code was drawn.
window.addEventListener('resize', () => {
    if (document.getElementById('projectorModal').style.display === 'flex' && currentSession?.scan_url) {
        renderProjectorQrCanvas(currentSession.scan_url);
    }
});

function closeProjectorMode() {
    const modal = document.getElementById('projectorModal');
    if (!modal) return;
    modal.style.display = 'none';
    document.documentElement.classList.remove('projector-open');
    if (document.fullscreenElement && document.exitFullscreen) {
        document.exitFullscreen().catch(() => {});
    }
}

function formatTtlCountdown(totalSecs) {
    if (totalSecs < 0) totalSecs = 0;
    const s = Math.floor(totalSecs);
    return `${s < 10 ? '0' : ''}${s}s`;
}

function resetRefreshTimers(initialSecs = null) {
    const ttl = Number(currentSession?.ttl) || 15;
    if (initialSecs !== null && initialSecs !== undefined) {
        refreshCountdownSeconds = initialSecs;
    } else if (currentSession && currentSession.remaining_ttl) {
        refreshCountdownSeconds = Number(currentSession.remaining_ttl);
        currentSession.remaining_ttl = null;
    } else {
        refreshCountdownSeconds = ttl;
    }

    const formatted = formatTtlCountdown(refreshCountdownSeconds);
    // Test classes keep one code until the session ends, so there is nothing to count down.
    document.getElementById('projectorCountdownBox').hidden = refreshCountdownSeconds > 300;
    const cdText = document.getElementById('refreshCountdownText');
    if (cdText) cdText.textContent = formatted;
    const projCountdown = document.getElementById('projectorCountdown');
    if (projCountdown) projCountdown.textContent = formatted;
    updateHeaderCodeRing(refreshCountdownSeconds, ttl);

    const progressIndicator = document.getElementById('qrProgressIndicator');
    if (progressIndicator) {
        progressIndicator.style.transition = 'none';
        progressIndicator.style.width = Math.max(0, Math.min(100, (refreshCountdownSeconds / ttl) * 100)) + '%';
        progressIndicator.style.background = 'linear-gradient(90deg, #E2A846, #F2C46D)';
        void progressIndicator.offsetWidth;
        progressIndicator.style.transition = 'width 1s linear';
    }

    if (refreshCountdownInterval) clearInterval(refreshCountdownInterval);
    refreshCountdownInterval = setInterval(() => {
        refreshCountdownSeconds--;
        if (refreshCountdownSeconds < 0) refreshCountdownSeconds = 0;

        const formattedTick = formatTtlCountdown(refreshCountdownSeconds);
        const pCd = document.getElementById('projectorCountdown');
        if (pCd) pCd.textContent = formattedTick;
        const cdEl = document.getElementById('refreshCountdownText');
        if (cdEl) cdEl.textContent = formattedTick;
        updateHeaderCodeRing(refreshCountdownSeconds, ttl);

        if (progressIndicator) {
            const percentage = Math.max(0, Math.min(100, (refreshCountdownSeconds / ttl) * 100));
            progressIndicator.style.width = percentage + '%';
            progressIndicator.style.background = refreshCountdownSeconds <= 3
                ? 'linear-gradient(90deg, #ef4444, #f59e0b)'
                : 'linear-gradient(90deg, #E2A846, #F2C46D)';
        }

        if (refreshCountdownSeconds <= 0) {
            performAutoRefresh();
        }
    }, 1000);
}

async function performAutoRefresh() {
    if (isRefreshingQr) return;
    const sessionId = currentSession?.session_id || currentSession?.id;
    if (!sessionId || !currentSession || currentSession.active === false) {
        if (refreshCountdownInterval) {
            clearInterval(refreshCountdownInterval);
            refreshCountdownInterval = null;
        }
        return;
    }

    isRefreshingQr = true;
    const placeBefore = placeChanges;
    try {
        const response = await fetch('{{ route("teacher.qr.refresh") }}', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'Accept': 'application/json',
                'X-CSRF-TOKEN': getQrCsrfToken()
            },
            body: JSON.stringify({
                session_id: sessionId,
                subject_code: '{{ $subject->code }}'
            })
        });

        const data = await response.json().catch(() => ({}));
        if (!currentSession || currentSession.active === false) return;

        if (response.ok && data.success) {
            currentSession.token = data.token;
            currentSession.scan_url = data.scan_url;
            currentSession.ttl = data.ttl || 15;
            setServerClock(data.server_time);
            if (data.session_end && data.session_end !== currentSession.session_end) {
                currentSession.session_end = data.session_end;
                startSessionTimer(data.session_end);
            }
            // An answer from before the teacher changed the place here must not bring the old one back.
            const placeIsCurrent = placeBefore === placeChanges && !document.getElementById('locationCheckOn').disabled && !document.getElementById('locationCheckOff').disabled;
            if (placeIsCurrent && data.radius_meters !== undefined && Number(data.radius_meters) !== selectedRadius) {
                // Changed on another device, such as the teacher's phone.
                selectedRadius = Number(data.radius_meters);
                currentSession.radius_meters = selectedRadius;
                updateLocationCheckStatus();
            }
            if (placeIsCurrent) applyCenter(data.center);
            currentSession.signed_qr = !!data.signed_qr;
            currentSession.generated_by = data.generated_by || null;
            updateGeneratorChip(data.generated_by || '');
            if (data.signed_qr) {
                currentSession.session_code = null;
                currentSession.formatted_code = null;
            } else if (data.session_code) {
                currentSession.session_code = data.session_code;
                currentSession.formatted_code = data.formatted_code;
            }
            updateQrDockControls();
            showQRCode(data.scan_url);
            resetRefreshTimers(data.ttl || 15);
        } else {
            const errorMsg = data.message || 'Unable to refresh QR code.';
            if (data.session_expired || response.status === 404) {
                returnToInactiveState({
                    title: 'Session Ended',
                    message: data.error_type === 'outside_schedule'
                        ? 'The class schedule was changed. ' + errorMsg
                        : 'This attendance session expired and all recorded check-ins were saved.',
                });
            } else {
                resetRefreshTimers(3);
            }
        }
    } catch (error) {
        console.error('Error refreshing QR:', error);
        if (!currentSession || currentSession.active === false) {
            if (refreshCountdownInterval) {
                clearInterval(refreshCountdownInterval);
                refreshCountdownInterval = null;
            }
            return;
        }
        resetRefreshTimers(3);
    } finally {
        isRefreshingQr = false;
    }
}

async function releaseStudent(student) {
    const sessionId = currentSession?.session_id || currentSession?.id;
    if (!sessionId || isEndingSession || isReleasingStudents) return;

    const message = `Allow ${student.name} to leave now? Location checks will stop for this student. Their ${student.raw_status} mark will be kept.`;
    isReleasingStudents = true;
    try {
        const confirmed = typeof window.tfConfirm === 'function'
            ? (await window.tfConfirm({
                title: 'Allow this student to leave?',
                message,
                confirmText: 'Allow to Leave',
                tone: 'approve',
            })).confirmed
            : window.confirm(message);
        if (!confirmed || isEndingSession || sessionId !== (currentSession?.session_id || currentSession?.id)) return;

        const template = @json(route('teacher.qr.release', ['session' => '__SESSION__']));
        const response = await fetch(template.replace('__SESSION__', encodeURIComponent(sessionId)), {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'X-CSRF-TOKEN': getQrCsrfToken(), 'Accept': 'application/json', 'Content-Type': 'application/json' },
            body: JSON.stringify({ scope: 'student', attendance_id: student.attendance_id }),
        });
        const data = await response.json().catch(() => ({}));
        if (sessionId !== (currentSession?.session_id || currentSession?.id)) return;
        if (!response.ok || !data.success) {
            showTeacherToast(data.message || 'Unable to release this student. Refresh the student list and try again.', 'error');
        } else {
            showTeacherToast(`${student.name} may leave. Attendance saved.`, 'success');
        }
        await liveMonitor.fetchNow();
    } catch (_) {
        showTeacherToast('Could not confirm the release. Check the student list before the student leaves.', 'warning');
    } finally {
        isReleasingStudents = false;
    }
}

async function stopCurrentSession(options = {}) {
    if (isEndingSession) return;
    const sessionId = currentSession?.session_id || currentSession?.id;
    if (!sessionId && !currentSession) {
        returnToInactiveState();
        return;
    }

    if (!options.skipConfirm && typeof window.tfConfirm === 'function') {
        const res = await window.tfConfirm({
            title: options.dismiss ? 'End the class?' : 'End attendance?',
            message: (options.dismiss ? 'This ends attendance and stops the location checks, so students can leave. ' : '') + 'Students can no longer check in. Attendance so far is saved.',
            confirmText: options.dismiss ? 'End class' : 'End Session',
            tone: 'danger',
        });
        if (!res.confirmed || !currentSession) return;
    }

    isEndingSession = true;
    const endBtn = monitorRoot?.querySelector('[data-lam-action="end-session"]');
    const originalEndHtml = endBtn ? endBtn.innerHTML : '';
    if (endBtn) {
        endBtn.disabled = true;
        endBtn.innerHTML = '<span class="spinner-border spinner-border-sm me-1" role="status" aria-hidden="true"></span> Ending…';
    }

    const summary = liveMonitor ? liveMonitor.getSummaryStats() : { checkedIn: 0, total: 0 };

    try {
        const response = await fetch('{{ route("teacher.qr.stop") }}', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'Accept': 'application/json',
                'X-CSRF-TOKEN': getQrCsrfToken()
            },
            body: JSON.stringify({
                session_id: sessionId,
                subject_code: '{{ $subject->code }}'
            })
        });

        const data = await response.json().catch(() => ({}));
        if (response.ok && data.success) {
            showTeacherToast('Attendance session ended. All records preserved.', 'info');
        } else {
            showTeacherToast(data.message || 'Session closed.', 'info');
        }
        returnToInactiveState({
            title: 'Session Ended — Attendance Saved',
            message: `${summary.checkedIn} of ${summary.total} enrolled students were recorded and preserved in class records.`,
        });
    } catch (error) {
        console.error('Error stopping session:', error);
        closeProjectorMode();
        showTeacherToast('Network error while closing session. Please verify status.', 'warning');
    } finally {
        isEndingSession = false;
        if (endBtn) {
            endBtn.disabled = false;
            endBtn.innerHTML = originalEndHtml;
        }
    }
}

function returnToInactiveState(summaryNotice = null) {
    cleanupTimers();
    liveMonitor?.stop();
    closeProjectorMode();
    if (typeof abortTeacherLocationCapture === 'function') abortTeacherLocationCapture();

    currentSession = null;
    updateLocationCheckStatus();
    if (idleQrStage) idleQrStage.hidden = false;

    updateGeneratorChip('');

    if (summaryNotice) {
        renderStatusAlert(
            'qr-alert-info',
            'bi-check-circle-fill',
            '#45C997',
            'bi-clipboard-check',
            summaryNotice.title || 'Session Ended — Attendance Saved',
            [summaryNotice.message || 'All recorded student check-ins have been preserved.'],
            { href: CLASS_RECORDS_URL, label: 'View Class Attendance Records' }
        );
    }

    if (GPS_VERIFICATION_ENABLED && DEFAULT_GPS_RADIUS > 0) {
        captureTeacherLocation();
    }
    checkScheduleStatus().then(watchSchedule);
    reloadRoomPlaces();
}

function renderActiveQrCanvas(url) {
    const qrTarget = document.getElementById('activeQrCanvas');
    if (!qrTarget || typeof QRCode === 'undefined') return;
    qrTarget.replaceChildren();
    const isDesktopDock = window.innerWidth >= 1024;
    const qrSize = isDesktopDock ? 196 : Math.max(196, Math.min(250, Math.floor(window.innerWidth * 0.58)));
    qrTarget.style.minWidth = qrSize + 'px';
    qrTarget.style.minHeight = qrSize + 'px';
    new QRCode(qrTarget, {
        text: url,
        width: qrSize,
        height: qrSize,
        colorDark: '#000000',
        colorLight: '#ffffff',
        correctLevel: QRCode.CorrectLevel.M
    });
}

function renderProjectorQrCanvas(url) {
    const projContainer = document.getElementById('projectorQrCode');
    if (!projContainer || typeof QRCode === 'undefined') return;
    // Leaves room for the title and the code, so a laptop shows everything without scrolling.
    const width = window.innerWidth > 900 ? window.innerWidth * 0.4 : window.innerWidth * 0.68;
    const projSize = Math.floor(Math.max(220, Math.min(680, width, window.innerHeight - 370)));
    projContainer.replaceChildren();
    new QRCode(projContainer, {
        text: url,
        width: projSize,
        height: projSize,
        colorDark: '#000000',
        colorLight: '#ffffff',
        correctLevel: QRCode.CorrectLevel.M
    });
}

function showQRCode(url) {
    if (!url) return;
    renderActiveQrCanvas(url);
    renderProjectorQrCanvas(url);
}

function startSessionTimer(endTimeStr) {
    const projSessionRemaining = document.getElementById('projectorSessionRemaining');
    if (timerInterval) clearInterval(timerInterval);

    let targetTime;
    if (typeof endTimeStr === 'number' || (!isNaN(Number(endTimeStr)) && String(endTimeStr).trim() !== '')) {
        const num = Number(endTimeStr);
        targetTime = num < 1e11 ? num * 1000 : num;
    } else {
        targetTime = new Date(endTimeStr).getTime();
    }

    const tick = () => {
        const distance = targetTime - serverNow();
        if (distance < 0) {
            clearInterval(timerInterval);
            timerInterval = null;
            liveMonitor?.updateRemainingText('00:00');
            if (projSessionRemaining) projSessionRemaining.textContent = '00:00';
            stopCurrentSession({ skipConfirm: true });
            return;
        }
        const totalSeconds = Math.floor(distance / 1000);
        const hours = Math.floor(totalSeconds / 3600);
        const minutes = Math.floor((totalSeconds % 3600) / 60);
        const seconds = totalSeconds % 60;
        const mm = (minutes < 10 ? '0' : '') + minutes;
        const ss = (seconds < 10 ? '0' : '') + seconds;
        const formatted = hours > 0 ? ((hours < 10 ? '0' : '') + hours + ':' + mm + ':' + ss) : (mm + ':' + ss);

        liveMonitor?.updateRemainingText(formatted);
        if (projSessionRemaining) projSessionRemaining.textContent = formatted;
    };

    tick();
    timerInterval = setInterval(tick, 1000);
}

let projectorCheckInsShown = null;
function renderProjectorCheckIns(students) {
    const list = document.getElementById('projectorCheckIns');
    const rows = students
        .filter((student) => student.is_checked_in)
        .sort((a, b) => b.checked_in_at - a.checked_in_at || a.name.localeCompare(b.name));
    // The answer comes every few seconds. Without a change the list stays, and so does the scroll place.
    const shown = JSON.stringify(rows.map((student) => [student.id, student.name, student.raw_status, student.time]));
    if (shown === projectorCheckInsShown) return;
    const before = new Set(projectorCheckInsShown ? JSON.parse(projectorCheckInsShown).map(([id]) => id) : rows.map((student) => student.id));
    projectorCheckInsShown = shown;

    document.getElementById('projectorLiveCount').textContent = rows.length;
    list.hidden = rows.length === 0;
    document.getElementById('projectorEmpty').hidden = rows.length > 0;
    list.innerHTML = rows.map((student) => {
        const status = ['Present', 'Late', 'Escaped'].includes(student.raw_status) ? student.raw_status : 'Present';
        return `<li${before.has(student.id) ? '' : ' class="is-new"'}>`
            + `<span class="avatar-circle" aria-hidden="true">${escapeHtml(student.name.substring(0, 2).toUpperCase())}</span>`
            + `<span class="is-name">${escapeHtml(student.name)}</span>`
            + `<span class="is-time">${escapeHtml(student.time)}</span>`
            + `<span class="status-badge status-${status.toLowerCase()}">${status}</span>`
            + `<button type="button" class="projector-remove" data-remove-check-in="${Number(student.id)}" aria-label="Remove ${escapeHtml(student.name)}"><i class="bi bi-x-lg" aria-hidden="true"></i><span>Remove</span></button></li>`;
    }).join('');
}

// Removing is "Mark Absent": the student may check in again, and is not left without a record when the class ends.
document.getElementById('projectorCheckIns')?.addEventListener('click', async (event) => {
    const button = event.target.closest('[data-remove-check-in]');
    if (!button || button.disabled) return;
    const sessionId = currentSession?.session_id || currentSession?.id;
    const name = button.closest('li').querySelector('.is-name').textContent;
    const message = `${name} will be marked Absent. They can check in again while the class is open.`;
    button.disabled = true;
    try {
        const confirmed = typeof window.tfConfirm === 'function'
            ? (await window.tfConfirm({ title: 'Remove this check-in?', message, confirmText: 'Remove' })).confirmed
            : window.confirm(message);
        if (!confirmed || isEndingSession || !sessionId || sessionId !== (currentSession?.session_id || currentSession?.id)) return;
        await overrideStatus(Number(button.dataset.removeCheckIn), 'Absent');
    } finally {
        button.disabled = false;
    }
});

let echoSubscribeAttempts = 0;
function subscribeToTeacherAttendanceUpdates() {
    const hasReverbKey = Boolean(document.querySelector('meta[name="reverb-app-key"]')?.content?.trim());
    if (!hasReverbKey) return;

    const echoInstance = window.teacherEcho || window.adminEcho || window.Echo;
    if (!echoInstance) {
        if (++echoSubscribeAttempts < 20) {
            setTimeout(subscribeToTeacherAttendanceUpdates, 300);
        }
        return;
    }

    if (window.teacherAttendanceSubscribed) return;
    window.teacherAttendanceSubscribed = true;

    try {
        echoInstance.private('teacher-dashboard.{{ Auth::id() }}')
            .listen('.attendance.updated', (payload) => {
                if (!currentSession || !payload || payload.subject_code !== '{{ $subject->code }}') return;
                if (payload.type === 'clock_in') {
                    liveMonitor?.scheduleRefresh();
                }
            })
            .listen('.attendance.peer.verified', (payload) => {
                if (!currentSession || !payload || payload.session_id !== (currentSession.session_id || currentSession.id)) return;
                liveMonitor?.scheduleRefresh();
            })
            .listen('.attendance.qr.changed', (payload) => {
                if (!currentSession || currentSession.active === false || payload.session_id !== (currentSession.session_id || currentSession.id)) return;
                performAutoRefresh();
                liveMonitor?.scheduleRefresh();
            })
            .listen('.attendance.session.changed', (payload) => {
                // A student assistant started the class. Show that session, so Start here cannot replace it.
                if (payload.change_type === 'started' && payload.subject_code === '{{ $subject->code }}' && !currentSession && !isStartingSession) {
                    window.location.reload();
                    return;
                }
                if (!currentSession || payload.session_id !== (currentSession.session_id || currentSession.id)) return;
                if (payload.change_type === 'closed') {
                    returnToInactiveState({
                        title: 'Session Ended — Attendance Saved',
                        message: 'This attendance session was closed. All recorded check-ins are preserved.',
                    });
                }
                if (payload.change_type === 'extended') {
                    currentSession.session_end = payload.session_ends_at;
                    startSessionTimer(payload.session_ends_at);
                }
            })
            .listen('.attendance.scan.alert', (payload) => {
                if (!currentSession || payload.session_id !== (currentSession.session_id || currentSession.id)) return;
                showTeacherToast('Attendance scan alert: ' + String(payload.reason || '').replaceAll('_', ' '), 'warning');
            });

        const connection = echoInstance.connector?.pusher?.connection;
        let reconnectDelay = 1000;
        let reconnectTimer = null;
        const scheduleReconnect = () => {
            if (!connection || reconnectTimer) return;
            reconnectTimer = setTimeout(() => {
                reconnectTimer = null;
                if (connection.state === 'connected') return;
                try { connection.connect(); } catch (_) {}
                if (currentSession && currentSession.active !== false) {
                    liveMonitor?.fetchNow();
                }
                reconnectDelay = Math.min(reconnectDelay * 2, 8000);
                scheduleReconnect();
            }, reconnectDelay);
        };
        connection?.bind('connected', () => {
            if (reconnectTimer) clearTimeout(reconnectTimer);
            reconnectTimer = null;
            reconnectDelay = 1000;
            liveMonitor?.setConnectionState('live');
            if (currentSession && currentSession.active !== false) {
                performAutoRefresh();
                liveMonitor?.fetchNow();
            }
        });
        connection?.bind('disconnected', () => {
            liveMonitor?.setConnectionState('reconnecting', 'Reconnecting…');
            scheduleReconnect();
        });
        connection?.bind('unavailable', () => {
            liveMonitor?.setConnectionState('live');
            scheduleReconnect();
        });
        liveMonitor?.setConnectionState('live');
    } catch (e) {
        console.warn('[Realtime] WebSocket subscribe error:', e);
    }
}

async function overrideStatus(studentId, newStatus, event) {
    if (event) event.preventDefault();
    if (!currentSession) return;

    try {
        const response = await fetch('{{ route("teacher.qr.override") }}', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'Accept': 'application/json',
                'X-CSRF-TOKEN': getQrCsrfToken()
            },
            body: JSON.stringify({
                session_id: currentSession.session_id || currentSession.id,
                student_id: studentId,
                status: newStatus
            })
        });

        const data = await response.json().catch(() => ({}));
        if (response.ok && data.success) {
            liveMonitor?.fetchNow();
            showTeacherToast(`Student marked as ${newStatus}`, 'success');
            return true;
        } else {
            showTeacherToast(data.message || 'Failed to update status', 'error');
            return false;
        }
    } catch (_) {
        showTeacherToast('Network error while updating status', 'error');
        return false;
    }
}

function showTeacherToast(message, type = 'info') {
    if (typeof window.showToast === 'function') {
        window.showToast(String(message ?? ''), type);
    }
}

// ── Silent Automatic Classroom Geofencing ───────────────────────────────────
// The center must be at least as exact as the area around it.
const TEACHER_PRECISE_ACCURACY_METERS = {{ \App\Services\LocationIntegrityService::maxAcceptableTeacherAccuracyForRadius(\App\Services\LocationIntegrityService::defaultCampusRadius()) }};
const TEACHER_MAX_INDOOR_ACCURACY_METERS = 250;
const TEACHER_FRESH_REUSE_WINDOW_MS = 10000;

// Computers guess their place from Wi-Fi and can be hundreds of meters off while claiming to be exact.
const TEACHER_DEVICE_HAS_GPS = Boolean(window.AndroidBridge || window.AndroidDeviceBridge)
    || /Android|iPhone|iPad|iPod/.test(navigator.userAgent)
    || (/Macintosh/.test(navigator.userAgent) && navigator.maxTouchPoints > 1);

// Every session uses the same radius, so only an exact enough location can be its center.
function isPreciseTeacherFix(fix) {
    return TEACHER_DEVICE_HAS_GPS && Boolean(fix) && Number.isFinite(fix.accuracy) && fix.accuracy <= TEACHER_PRECISE_ACCURACY_METERS;
}

// Shows whether students must be in the room, and lets the teacher switch the check on mid-session.
function updateLocationCheckStatus() {
    const on = document.getElementById('locationCheckOn');
    const off = document.getElementById('locationCheckOff');
    if (!on || !off) return;
    const applies = Boolean(currentSession) && GPS_VERIFICATION_ENABLED && DEFAULT_GPS_RADIUS > 0;
    on.hidden = !applies || selectedRadius <= 0;
    off.hidden = !applies || selectedRadius > 0;
    const { saved, campus, alert } = currentSession?.center || {};
    const doubtful = Boolean(alert || campus);
    on.classList.toggle('is-alert', doubtful);
    document.getElementById('locationCheckOnText').textContent = doubtful
        ? 'Room location may be wrong. Set it again'
        : `Location check on, within ${selectedRadius} m`;
    on.title = (campus ? 'Measured from the campus point, not this room.'
        : saved ? `Room location set ${saved.set_at || 'earlier'}, exact to about ${saved.accuracy} m.`
        : 'Measured from where the teacher\'s phone was.') + ' Tap to set it again.';
    const source = document.getElementById('locationCheckSource');
    const otherRoom = Boolean(currentSession?.center?.other_room);
    source.hidden = on.hidden || doubtful || !(saved || otherRoom);
    source.textContent = otherRoom ? 'In another room, for this class only' : saved ? `Room set ${saved.set_at || 'earlier'} (±${saved.accuracy} m)` : '';
}

let warnedAboutCenter = '';
function applyCenter(center) {
    if (!center || !currentSession) return;
    Object.assign(currentSession, { center, classroom_lat: center.latitude, classroom_lng: center.longitude });
    updateLocationCheckStatus();
    const place = `${center.latitude},${center.longitude}`;
    if (center.alert && warnedAboutCenter !== place) {
        warnedAboutCenter = place;
        showTeacherToast(`${center.alert.students} students were refused from about ${center.alert.distance} m away. If they are in the room, tap "Set it again" there, best on your phone.`, 'warning');
    }
}

// Turns the check on, or moves it to where this device is. Works on the teacher's phone while a laptop shows the QR code.
['locationCheckOff', 'locationCheckOn'].forEach((id) => document.getElementById(id)?.addEventListener('click', async () => {
    const button = document.getElementById(id);
    const text = document.getElementById(id + 'Text');
    const wasOn = id === 'locationCheckOn';
    const sessionId = currentSession?.session_id || currentSession?.id;
    if (!sessionId || button.disabled) return;
    button.disabled = true;
    text.textContent = 'Getting your location...';
    try {
        const fix = await captureTeacherLocation({ patient: true });
        const precise = isPreciseTeacherFix(fix);
        let usedAccuracy = null;
        const send = async (source, place = fix, moveClass = false) => {
            usedAccuracy = source === 'device' ? place.accuracy : null;
            const response = await fetch('{{ route("teacher.qr.update-location") }}', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': getQrCsrfToken(), 'Accept': 'application/json' },
                body: JSON.stringify({
                    session_id: sessionId,
                    location_source: source,
                    move_class: moveClass,
                    radius_meters: DEFAULT_GPS_RADIUS,
                    ...(place ? {
                        classroom_lat: place.latitude,
                        classroom_lng: place.longitude,
                        teacher_accuracy: place.accuracy,
                        teacher_location_timestamp_ms: place.timestamp,
                        teacher_location_age_ms: roomFixAge(place),
                    } : {}),
                })
            });
            return { response, data: await response.json().catch(() => ({})) };
        };
        let result = null;
        if (precise) {
            result = await send('device');
            if (result.data.error_type === 'away_from_room') {
                const answer = await window.tfConfirm({
                    title: 'Are you in the classroom now?',
                    message: `You are about ${result.data.distance} m from the room saved for this class. If you left the room, keep it: students are still checked there. If you are with your class now, use this place instead.`,
                    confirmText: 'Use this place',
                    cancelText: 'Keep the room',
                    tone: 'primary',
                });
                const move = Boolean(answer?.confirmed);
                if (!move && wasOn) return;
                text.textContent = 'Getting your location...';
                const here = move && Date.now() - fix.timestamp > 10000 ? await captureTeacherLocation({ patient: true }) : fix;
                if (move && !isPreciseTeacherFix(here)) {
                    showTeacherToast('Your phone could not find its exact place. Please try again.', 'error');
                    return;
                }
                result = move ? await send('device', here, true) : await send('saved');
            }
        } else if (!wasOn) {
            result = await send('saved');
            if (result.data.error_type === 'no_saved_location') result = null;
        }
        if (!result) {
            // A laptop has no GPS, so the teacher marks the room on the map instead.
            text.textContent = 'Mark the room on the map';
            let place;
            try {
                place = await markRoomOnMap(fix);
            } catch (_) {
                showTeacherToast('The map could not load. Check your connection and try again, or open this class on your phone in the room and tap Location check there.', 'error');
                return;
            }
            if (!place) return;
            if ((currentSession?.session_id || currentSession?.id) !== sessionId) return;
            text.textContent = 'Saving the place...';
            result = await send('map', place);
        }
        const { response, data } = result;
        if (!response.ok || !data.success) {
            showTeacherToast(data.message || 'The location check could not be turned on. Please try again.', 'error');
            return;
        }
        placeChanges++;
        selectedLocationSource = data.location_source;
        selectedRadius = Number(data.radius_meters);
        if (currentSession) Object.assign(currentSession, { radius_meters: selectedRadius, classroom_lat: data.classroom_lat, classroom_lng: data.classroom_lng, center: data.center });
        showTeacherToast(data.session_only
            ? `Location check is on. Students must be within ${selectedRadius} m of the new place.`
            : ['saved', 'map'].includes(data.location_source)
            ? `Location check is on. Students must be within ${selectedRadius} m of the place saved for this class.`
            : `Location check is on. Students must be within ${selectedRadius} m of here.`, 'success');
        if (data.ask_to_replace) askToReplaceRoomPlace(sessionId, usedAccuracy);
    } catch (_) {
        showTeacherToast('The location check could not be turned on. Check your connection and try again.', 'error');
    } finally {
        button.disabled = false;
        document.getElementById('locationCheckOffText').textContent = 'Location check off. Turn on';
        updateLocationCheckStatus();
    }
}));

// The class is in another place than its saved room. By default that counts for this class session only.
async function askToReplaceRoomPlace(sessionId, accuracy) {
    const label = (roomPlaces.find((room) => room.now) || roomPlaces[0])?.label || 'the room';
    const answer = await window.tfConfirm({
        title: 'In another room today?',
        message: `This place is used for this class only. ${label} keeps its saved location for next time. Replace it only if the saved location was wrong.`,
        confirmText: 'Only this class',
        cancelText: 'Replace it',
        tone: 'primary',
    });
    // Closing the question changes nothing.
    if (!answer?.cancelled) return;
    try {
        const response = await fetch('{{ route('teacher.qr.room-location.store', $subject->code) }}', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': getQrCsrfToken(), 'Accept': 'application/json' },
            body: JSON.stringify({ location_source: 'session', session_id: sessionId, accuracy }),
        });
        const data = await response.json().catch(() => ({}));
        if (!response.ok || !data.success) throw new Error(data.message);
        roomPlaces = data.rooms;
        if (currentSession?.center) currentSession.center.other_room = false;
        updateLocationCheckStatus();
        showTeacherToast(`The saved location of ${label} was replaced.`, 'success');
    } catch (error) {
        showTeacherToast(error?.message || 'The saved location could not be replaced. Please try again.', 'error');
    }
}

let leafletLoading = null;
function loadLeaflet() {
    if (window.L) return Promise.resolve();
    leafletLoading ??= Promise.all([
        ['link', { rel: 'stylesheet', integrity: 'sha384-sHL9NAb7lN7rfvG5lfHpm643Xkcjzp4jFvuavGOndn6pjVqS6ny56CAt3nsEVT4H' }, 'href', 'css'],
        ['script', { integrity: 'sha384-cxOPjt7s7Iz04uaHJceBmS+qpjv2JkIHNVcuOrM+YHwZOmJGBXI00mdUXEq65HTH' }, 'src', 'js'],
    ].map(([tag, attributes, url, type]) => new Promise((resolve, reject) => {
        const element = Object.assign(document.createElement(tag), attributes, { crossOrigin: 'anonymous', onload: resolve, onerror: reject });
        element[url] = `https://cdn.jsdelivr.net/npm/leaflet@1.9.4/dist/leaflet.${type}`;
        document.head.append(element);
    }))).catch((error) => { leafletLoading = null; throw error; });
    return leafletLoading;
}

/** Lets the teacher mark the room. Resolves with the place, or null when the teacher cancels. */
// Only a drawing, about one classroom, to help put the pin on the room. The check-in limit is DEFAULT_GPS_RADIUS.
const ROOM_CIRCLE_METERS = 4;

async function markRoomOnMap(rough, saved = null, measured = null) {
    await loadLeaflet();
    const dialog = document.getElementById('roomMapDialog');
    const save = document.getElementById('roomMapSave');
    const cancel = document.getElementById('roomMapCancel');
    const status = document.getElementById('roomMapStatus');
    const current = measured || saved ? measured || saved : selectedRadius > 0 && currentSession?.classroom_lat != null && currentSession?.classroom_lng != null
        ? { latitude: Number(currentSession.classroom_lat), longitude: Number(currentSession.classroom_lng) }
        : null;
    // A laptop or a weak signal can be hundreds of meters off, so the map then opens at the school.
    const near = current || (rough?.accuracy <= 50 ? rough : null) || CAMPUS_GPS_ANCHOR || rough;
    document.getElementById('roomMapHint').textContent = (measured
        ? `Your phone can be about ${Math.round(measured.accuracy)} m off here. Drag the pin onto your classroom, then save.`
        : 'Put the pin on your classroom.') + ` The circle is about the size of one classroom. Students can check in up to ${DEFAULT_GPS_RADIUS} m from the pin.`;
    status.textContent = 'Tap or click the map to place the pin.';
    save.disabled = true;
    dialog.showModal();

    const map = L.map('roomMap').setView(near ? [near.latitude, near.longitude] : [12.8797, 121.774], near ? 18 : 6);
    try {
        window.addSchoolMapLayers(map).forEach((layer) => layer.once('tileerror', () => { status.textContent = 'Parts of the map could not load. Check your connection.'; }));
    } catch (error) {
        // Never leave an empty map open. The caller says what to do instead.
        map.remove();
        dialog.close();
        throw error;
    }

    let pin = null;
    let area = null;
    const place = (point) => {
        if (!pin) {
            // Closer than this the satellite picture is too blurry to tell the buildings apart.
            map.setView(point, 19);
            pin = L.marker(point, {
                draggable: true,
                title: 'The room. Drag to move.',
                icon: L.divIcon({ className: 'room-map-pin', html: '<i class="bi bi-geo-alt-fill" aria-hidden="true"></i>', iconSize: [36, 36], iconAnchor: [18, 34] }),
            }).addTo(map).on('drag', () => area.setLatLng(pin.getLatLng()));
            area = L.circle(point, { radius: ROOM_CIRCLE_METERS, color: '#b3202c', fillOpacity: 0.15, interactive: false }).addTo(map);
        }
        pin.setLatLng(point);
        area.setLatLng(point);
        save.disabled = false;
        status.textContent = 'Drag the pin to adjust it.';
    };
    map.on('click', ({ latlng }) => {
        // From far out one click can be hundreds of meters off, so it only moves closer.
        if (map.getZoom() < 17) map.setView(latlng, Math.min(map.getZoom() + 4, 18));
        else place(latlng);
    });
    if (current) place([current.latitude, current.longitude]);

    return new Promise((resolve) => {
        let chosen = null;
        save.onclick = () => {
            const point = pin.getLatLng().wrap();
            chosen = { latitude: point.lat, longitude: point.lng };
            dialog.close();
        };
        cancel.onclick = () => dialog.close();
        dialog.addEventListener('close', () => { map.remove(); resolve(chosen); }, { once: true });
    });
}

// Every student is measured from this one place, so a phone reading that can be further off is checked on the map.
const ROOM_EXACT_METERS = 10;

/** The phone's own place when it is exact, or the pin the teacher corrected. Null when the teacher cancels. */
async function checkRoomOnMap(fix) {
    if (fix.accuracy <= ROOM_EXACT_METERS) return fix;
    try {
        return await markRoomOnMap(fix, null, fix);
    } catch (_) {
        // Without the map the reading is still good enough to use.
        return fix;
    }
}

// ── Room location, set before the class starts ──────────────────────────────
let roomPlaces = @json($roomPlaces ?? []);
let roomPlaceShown = Math.max(0, roomPlaces.findIndex((room) => room.now));
let roomPlaceBusy = false;
// Phones that are this unsure in the room can also put a student outside the area.
const WEAK_ROOM_ACCURACY_METERS = 15;
let roomPlaceChanging = false;
// '' for the usual room, 'new' for another room that is set at the start, 'moved' for the other room the class was just in.
let otherRoomToday = roomPlaces.some((room) => room.moved) ? 'moved' : '';
let usualRoomChosen = false;

function renderRoomPlace(message = '') {
    const box = document.getElementById('roomPlace');
    const room = roomPlaces[roomPlaceShown];
    if (!box || !room) return;
    const saved = room.saved;
    const other = room.now && otherRoomToday && !roomPlaceChanging;
    const open = !other && (!saved || roomPlaceChanging);
    box.hidden = false;
    box.classList.toggle('is-missing', !saved && !other);
    const pick = document.getElementById('roomPlacePick');
    if (pick) {
        pick.replaceChildren(...roomPlaces.map((item, index) => new Option(item.label + (item.saved ? '' : ' (not set)'), index, false, index === roomPlaceShown)));
        pick.disabled = roomPlaceBusy;
    }
    document.getElementById('roomPlaceName').textContent = other ? 'Another room today' : room.label;
    document.getElementById('roomPlaceStatus').textContent = message || (other
        ? (otherRoomToday === 'moved'
            ? 'This class was moved to another room. Starting it again uses that room.'
            : TEACHER_DEVICE_HAS_GPS ? 'Start the session when you are in that room. This phone sets its location.' : 'You mark that room on the map when you start the session.')
            + (saved ? ` ${room.label} keeps its saved location.` : '')
        : saved
        ? saved.checked
            ? `Location set ${saved.set_at || 'earlier'}${saved.shared ? ' by another class in this room' : ''}. Students must be within ${DEFAULT_GPS_RADIUS} m.`
                + (saved.accuracy >= WEAK_ROOM_ACCURACY_METERS ? ' The signal here is weak, so students may need to check in near a window or the door.' : '')
            : `Saved by itself when a class started, ${saved.set_at || 'earlier'}. Not in the room that time? Tap Change location.`
        : 'Location not set yet. Set it once so students are checked in the right place.');
    const show = (id, visible) => {
        const button = document.getElementById(id);
        button.hidden = !visible;
        button.disabled = roomPlaceBusy || isStartingSession;
    };
    show('roomPlaceOther', room.now && !other && !roomPlaceChanging);
    show('roomPlaceUsual', Boolean(other));
    show('roomPlaceChange', !open && !other);
    show('roomPlaceHere', open && TEACHER_DEVICE_HAS_GPS);
    show('roomPlaceMap', open);
}

// Tells the teacher how the measuring goes, and what helps in a room with a weak signal.
function showRoomProgress({ estimate, latest }) {
    const accuracy = Math.round(estimate?.acc ?? latest.acc);
    renderRoomPlace(accuracy <= TEACHER_PRECISE_ACCURACY_METERS
        ? `Exact to about ${accuracy} m. Keep still...`
        : `Weak signal here, about ${accuracy} m. Turn on Wi-Fi and move toward a window or the door, but stay in the room...`);
}

/** How long ago the phone measured the room, by the phone's own clock. Null for a pin on the map. */
function roomFixAge(place) {
    return Number.isFinite(place?.timestamp) ? Math.max(0, Date.now() - place.timestamp) : null;
}

function measureRoom() {
    renderRoomPlace('Finding this room. Stand near the middle and keep still...');
    return captureTeacherLocation({ patient: true, survey: showRoomProgress });
}

async function setRoomPlace(source) {
    const room = roomPlaces[roomPlaceShown];
    if (!room || roomPlaceBusy) return;
    roomPlaceBusy = true;
    try {
        let place;
        if (source === 'device') {
            place = await measureRoom();
            if (currentSession || isStartingSession) return;
            if (!place && teacherLocationIssue === 'permission_denied') {
                showTeacherToast('Location is blocked on this phone. Allow it in your phone settings, or mark the room on the map.', 'error');
                return;
            }
            if (!isPreciseTeacherFix(place)) {
                // Some rooms never get a good signal. The map works in all of them.
                const rough = place;
                renderRoomPlace('The signal in this room is too weak.');
                const answer = await window.tfConfirm({
                    title: 'The signal here is too weak',
                    message: (rough ? `Your phone only knows its place to about ${Math.round(rough.accuracy)} m, and ${TEACHER_PRECISE_ACCURACY_METERS} m is needed.` : 'Your phone could not find its place.')
                        + (window.GpsSampler?.locationAdvice(rough?.accuracy ?? null) ? ` ${window.GpsSampler.locationAdvice(rough.accuracy)}` : '')
                        + ' You can mark the room on the map instead.',
                    confirmText: 'Mark on the map',
                    cancelText: 'Not now',
                    tone: 'primary',
                });
                if (!answer?.confirmed || currentSession || isStartingSession) return;
                source = 'map';
            } else {
                const measured = place;
                place = await checkRoomOnMap(measured);
                if (!place || currentSession || isStartingSession) return;
                if (place !== measured) return await saveRoomPlace(room, 'map', place);
            }
        }
        if (source === 'map') {
            renderRoomPlace('Opening the map...');
            try {
                place = await markRoomOnMap(teacherLocation, room.saved);
            } catch (_) {
                showTeacherToast('The map could not load. Check your connection and try again.', 'error');
                return;
            }
            if (!place) return;
        }
        await saveRoomPlace(room, source, place);
    } catch (_) {
        showTeacherToast('The room location could not be saved. Check your connection and try again.', 'error');
    } finally {
        roomPlaceBusy = false;
        renderRoomPlace();
    }
}

async function saveRoomPlace(room, source, place) {
    const save = async (confirmed) => {
        renderRoomPlace('Saving the place...');
        const response = await fetch('{{ route('teacher.qr.room-location.store', $subject->code) }}', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': getQrCsrfToken(), 'Accept': 'application/json' },
            body: JSON.stringify({ room: room.room, location_source: source, latitude: place.latitude, longitude: place.longitude, accuracy: place.accuracy ?? null, timestamp_ms: place.timestamp ?? null, age_ms: roomFixAge(place), confirmed }),
        });
        return { response, data: await response.json().catch(() => ({})) };
    };
    let { response, data } = await save(false);
    if (data.error_type === 'place_far_away') {
        renderRoomPlace('Not saved yet. Please check the place first.');
        const far = data.distance >= 1000 ? `${(data.distance / 1000).toFixed(1)} km` : `${data.distance} m`;
        const answer = await window.tfConfirm({
            title: `Is this really ${room.label}?`,
            message: data.from === 'campus'
                ? `This place is about ${far} from the school. Students in the room would be refused.`
                : `This place is about ${far} from where ${room.label} was saved before. Students are checked at the place you save now.`,
            confirmText: 'Yes, save it',
            cancelText: 'No, go back',
            tone: 'primary',
        });
        if (!answer?.confirmed) return;
        // A phone's reading may be too old after the question.
        if (source === 'device' && roomFixAge(place) > 45000) {
            place = await measureRoom();
            if (!isPreciseTeacherFix(place)) {
                showTeacherToast('Your phone could not find its place. Please try again.', 'error');
                return;
            }
        }
        ({ response, data } = await save(true));
    }
    if (!response.ok || !data.success) {
        showTeacherToast(data.message || 'The room location could not be saved. Please try again.', 'error');
        return;
    }
    useRoomPlaces(data.rooms, room.room);
    roomPlaceChanging = false;
    showTeacherToast(`Location of ${room.label} saved.`, 'success');
}

function useRoomPlaces(rooms, shown) {
    roomPlaces = rooms;
    roomPlaceShown = Math.max(0, rooms.findIndex((item) => item.room === shown));
    if (otherRoomToday !== 'new' && !usualRoomChosen) otherRoomToday = rooms.some((item) => item.moved) ? 'moved' : '';
}

/** A session can save or move the place, so it is read again when the session ends. */
async function reloadRoomPlaces() {
    if (!document.getElementById('roomPlace')) return;
    try {
        const response = await fetch('{{ route('teacher.qr.room-location', $subject->code) }}', { headers: { 'Accept': 'application/json' } });
        const data = await response.json();
        if (response.ok && data.rooms && !roomPlaceBusy) {
            useRoomPlaces(data.rooms, roomPlaces[roomPlaceShown]?.room);
            renderRoomPlace();
        }
    } catch (_) { /* The last known places stay on the page. */ }
}

document.getElementById('roomPlaceChange')?.addEventListener('click', () => {
    // A laptop has one way to change it, so it goes straight to the map.
    if (!TEACHER_DEVICE_HAS_GPS) return setRoomPlace('map');
    roomPlaceChanging = true;
    renderRoomPlace();
});
document.getElementById('roomPlaceOther')?.addEventListener('click', () => {
    otherRoomToday = 'new';
    renderRoomPlace();
});
document.getElementById('roomPlaceUsual')?.addEventListener('click', () => {
    // The server remembers the other room of this class period, so it is told not to use it.
    usualRoomChosen = true;
    otherRoomToday = '';
    renderRoomPlace();
});
document.getElementById('roomPlaceHere')?.addEventListener('click', () => setRoomPlace('device'));
document.getElementById('roomPlaceMap')?.addEventListener('click', () => setRoomPlace('map'));
document.getElementById('roomPlacePick')?.addEventListener('change', (event) => {
    roomPlaceShown = Number(event.target.value);
    roomPlaceChanging = false;
    renderRoomPlace();
});
renderRoomPlace();
if (location.hash === '#roomPlace') document.getElementById('roomPlace')?.scrollIntoView({ block: 'center' });

let teacherGeoAbortController = null;
function abortTeacherLocationCapture() {
    locationRequestSerial++;
    if (teacherGeoAbortController) {
        try { teacherGeoAbortController.abort(); } catch (_) {}
        teacherGeoAbortController = null;
    }
}

function captureStandardWifiFallback(signal) {
    if (!navigator.geolocation || typeof navigator.geolocation.getCurrentPosition !== 'function') {
        return Promise.resolve(null);
    }
    return new Promise((resolve) => {
        let settled = false;
        const done = (val) => {
            if (settled) return;
            settled = true;
            if (signal && onAbort) {
                try { signal.removeEventListener('abort', onAbort); } catch (_) {}
            }
            resolve(val);
        };
        const onAbort = () => done(null);
        if (signal) {
            if (signal.aborted) { done(null); return; }
            signal.addEventListener('abort', onAbort, { once: true });
        }
        try {
            navigator.geolocation.getCurrentPosition(
                (pos) => {
                    const sample = window.GpsSampler && typeof window.GpsSampler.normalizeSample === 'function'
                        ? window.GpsSampler.normalizeSample(pos)
                        : null;
                    if (!sample || sample.acc > TEACHER_MAX_INDOOR_ACCURACY_METERS) {
                        done(null);
                        return;
                    }
                    const ageMs = Date.now() - sample.timestamp;
                    if (ageMs < -10000 || ageMs > 12000) {
                        done(null);
                        return;
                    }
                    done({
                        latitude: sample.lat,
                        longitude: sample.lng,
                        accuracy: sample.acc,
                        timestamp: sample.timestamp,
                    });
                },
                () => done(null),
                { enableHighAccuracy: false, timeout: 3000, maximumAge: 5000 }
            );
        } catch (_) {
            done(null);
        }
    });
}

/**
 * Phones often claim to be more exact than they are, so the center is an average of several readings,
 * never the first one. A phone that stays silent after one reading still finishes.
 * Patient waits longer for satellites. It is used when the teacher asks for it, not while a session starts.
 */
function captureTeacherLocation({ patient = false, survey = null } = {}) {
    if (!navigator.geolocation || !window.GpsSampler) {
        teacherLocation = null;
        teacherLocationIssue = 'unavailable';
        return Promise.resolve(null);
    }

    abortTeacherLocationCapture();
    const controller = typeof AbortController === 'function' ? new AbortController() : null;
    teacherGeoAbortController = controller;
    const requestSerial = locationRequestSerial;
    teacherLocation = null;
    teacherLocationIssue = '';

    return window.GpsSampler.capturePosition({
        signal: controller ? controller.signal : undefined,
        timeoutMs: patient ? 15000 : 8000,
        settleMs: patient ? 8000 : 3000,
        targetAccuracy: 10,
        maxAcceptableAccuracy: TEACHER_MAX_INDOOR_ACCURACY_METERS,
        minClusterSamples: patient ? 8 : 3,
        allowSingleFallback: true,
        requireClusterIfDisagreeing: false,
        maxSamples: patient ? 10 : 5,
        ...(survey ? { ...window.GpsSampler.roomSurveyOptions(TEACHER_PRECISE_ACCURACY_METERS), onSample: survey } : {}),
    }).then(async (result) => {
        if (requestSerial !== locationRequestSerial || result.reason === 'aborted') return null;

        if (result.ok && result.fix && Number.isFinite(result.fix.acc) && result.fix.acc <= TEACHER_MAX_INDOOR_ACCURACY_METERS) {
            teacherLocation = {
                latitude: result.fix.lat,
                longitude: result.fix.lng,
                accuracy: result.fix.acc,
                timestamp: result.fix.timestamp,
            };
        } else if (result.reason !== 'permission_denied') {
            const wifiFix = await captureStandardWifiFallback(controller ? controller.signal : undefined);
            if (requestSerial !== locationRequestSerial) return null;
            if (wifiFix) {
                teacherLocation = wifiFix;
            } else {
                teacherLocation = null;
                teacherLocationIssue = result.reason || 'unavailable';
            }
        } else {
            teacherLocation = null;
            teacherLocationIssue = 'permission_denied';
        }

        if (teacherGeoAbortController === controller) teacherGeoAbortController = null;
        return teacherLocation;
    });
}

/** The exact place saved for this class. The server refuses it when there is none. */
function savedRoomGeofence() {
    return { source: 'saved', radius: DEFAULT_GPS_RADIUS, lat: null, lng: null, accuracy: null, timestamp: null };
}

/** The other room this class is in today: measured by the phone in it, or marked on the map. Null when the teacher stops. */
async function otherRoomGeofence() {
    renderRoomPlace('Finding this room. Stand near the middle and keep still...');
    const fix = await captureTeacherLocation({ patient: true, survey: TEACHER_DEVICE_HAS_GPS ? showRoomProgress : null });
    const precise = isPreciseTeacherFix(fix);
    if (!precise || fix.accuracy > ROOM_EXACT_METERS) renderRoomPlace('Mark the room on the map.');
    const place = precise ? await checkRoomOnMap(fix) : await markRoomOnMap(fix);
    if (precise && place === fix) {
        return { source: 'device', radius: DEFAULT_GPS_RADIUS, lat: fix.latitude, lng: fix.longitude, accuracy: fix.accuracy, timestamp: fix.timestamp };
    }
    return place ? { source: 'map', radius: DEFAULT_GPS_RADIUS, lat: place.latitude, lng: place.longitude, accuracy: null, timestamp: null } : null;
}

/** For a class without a saved room: where this phone is, or no location check. */
async function resolveSessionGeofence({ forceFresh = false } = {}) {
    if (!GPS_VERIFICATION_ENABLED || DEFAULT_GPS_RADIUS <= 0) {
        return { source: 'device', radius: 0, lat: null, lng: null, accuracy: null, timestamp: null };
    }

    const canReusePrefetched = !forceFresh
        && teacherLocation
        && Number.isFinite(teacherLocation.latitude)
        && Number.isFinite(teacherLocation.longitude)
        && Number.isFinite(teacherLocation.accuracy)
        && teacherLocation.accuracy <= TEACHER_MAX_INDOOR_ACCURACY_METERS
        && Number.isFinite(teacherLocation.timestamp)
        && (Date.now() - teacherLocation.timestamp) >= -5000
        && (Date.now() - teacherLocation.timestamp) <= TEACHER_FRESH_REUSE_WINDOW_MS;

    let fix = canReusePrefetched ? teacherLocation : null;
    if (!fix) {
        startBtn.innerHTML = '<span class="spinner-border spinner-border-sm me-2" role="status"></span> Acquiring location...';
        fix = await captureTeacherLocation();
    }

    if (isPreciseTeacherFix(fix)) {
        selectedLocationSource = 'device';
        selectedRadius = DEFAULT_GPS_RADIUS;
        return {
            source: 'device',
            radius: DEFAULT_GPS_RADIUS,
            lat: fix.latitude,
            lng: fix.longitude,
            accuracy: fix.accuracy,
            timestamp: fix.timestamp,
        };
    }

    // No exact place. The session starts with the check off, and the page says so. A wider area or
    // the campus point is never used in its place: the point can be hundreds of meters from the room.
    selectedLocationSource = 'device';
    selectedRadius = 0;
    return { source: 'device', radius: 0, lat: null, lng: null, accuracy: null, timestamp: null };
}

// Keyboard shortcuts: 'Q', 'F', or 'P' to show QR code fullscreen, 'Escape' to close
document.addEventListener('keydown', (e) => {
    if (e.key === 'Escape') {
        if (!isEndingSession && !document.getElementById('tfConfirmModal')?.classList.contains('open')) closeProjectorMode();
        return;
    }
    const tag = document.activeElement?.tagName;
    if (document.getElementById('roomMapDialog').open) return;
    if (tag === 'INPUT' || tag === 'TEXTAREA' || tag === 'SELECT' || e.ctrlKey || e.metaKey || e.altKey) return;
    if ((e.key === 'q' || e.key === 'Q' || e.key === 'f' || e.key === 'F' || e.key === 'p' || e.key === 'P') && currentSession) {
        e.preventDefault();
        openProjectorMode();
    }
}, true); // Before the confirm box closes itself, so Escape closes one thing at a time.
</script>
@endsection
