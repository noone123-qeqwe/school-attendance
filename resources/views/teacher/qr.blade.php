@extends('layouts.app')
@section('page-title', 'Live QR Attendance - ' . $subject->name)

@push('styles')
<link rel="stylesheet" href="{{ asset('css/live-attendance-monitor.css') }}?v={{ filemtime(public_path('css/live-attendance-monitor.css')) }}">
<style>
:root {
    --tch-primary: var(--tf-rose);
    --tch-dark: var(--tf-surface);
    --tch-light: var(--tf-rose-bright);
    --tch-accent: var(--tf-amber);
}

.main-card {
    background: var(--tf-surface);
    border: 1px solid var(--tf-border);
    border-radius: 18px;
    box-shadow: var(--tf-shadow-card);
    overflow: hidden;
}

.main-card-header {
    background: var(--tf-surface-2);
    color: var(--tf-text);
    padding: 18px 22px;
    border-bottom: 1px solid var(--tf-border);
}

.qr-container {
    min-height: 340px;
    background: var(--tf-surface-2);
    border: 2px dashed var(--tf-brand-pill-border);
    border-radius: 20px;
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
    padding: 10px 20px !important;
    border-radius: 11px !important;
    font-weight: 650 !important;
    font-size: 0.86rem !important;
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

.modern-btn.danger {
    background: var(--tf-brand) !important;
    color: #F3F0EC !important;
    border: 1px solid rgba(216, 190, 196, 0.35) !important;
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

.qr-timeline-card {
    background: var(--tf-surface-2);
    border: 1px solid var(--tf-border);
    border-radius: 14px;
    overflow: hidden;
    margin-top: 16px;
}

.qr-timeline-summary {
    display: flex;
    align-items: center;
    justify-content: space-between;
    padding: 12px 16px;
    cursor: pointer;
    color: var(--tf-text);
    font-size: 0.88rem;
    font-weight: 700;
    list-style: none;
}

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
    font-size: 0.72rem;
    border: 1px solid var(--tf-brand-pill-border);
    flex-shrink: 0;
}

.status-badge {
    padding: 3px 9px;
    border-radius: 999px;
    font-size: 0.68rem;
    font-weight: 700;
    text-transform: uppercase;
    display: inline-block;
}
.status-present { background: var(--tf-emerald-bg); color: var(--tf-emerald); border: 1px solid var(--tf-emerald-border); }
.status-late { background: var(--tf-amber-bg); color: var(--tf-amber-text); border: 1px solid var(--tf-amber-border); }
.status-absent, .status-escaped { background: var(--tf-danger-bg); color: var(--tf-danger); border: 1px solid var(--tf-danger-border); }

.projector-ticker-container {
    background: rgba(24, 12, 16, 0.88);
    border: 1px solid rgba(216, 190, 196, 0.25);
    border-radius: 18px;
    padding: 12px 18px;
    backdrop-filter: blur(16px);
}

.projector-ticker-header {
    display: flex;
    align-items: center;
    gap: 8px;
    margin-bottom: 8px;
    font-size: 0.8rem;
    font-weight: 700;
}

.projector-ticker-scroll {
    display: flex;
    gap: 10px;
    overflow-x: auto;
    padding-bottom: 4px;
}

.projector-chip {
    display: inline-flex;
    align-items: center;
    gap: 8px;
    background: rgba(14, 7, 9, 0.78);
    border: 1px solid rgba(216, 190, 196, 0.28);
    border-radius: 999px;
    padding: 5px 12px;
    white-space: nowrap;
}
.projector-chip .chip-name { font-weight: 700; color: #F3F0EC; font-size: 0.86rem; }
.projector-chip .chip-time { font-size: 0.72rem; color: #D8BEC4; font-family: var(--tf-font-mono); }

#idleQrStage[hidden],
#sessionTimelineWrap[hidden] {
    display: none !important;
}

@media (max-width: 768px) {
    #qrCodeContainer {
        min-height: 270px !important;
        padding: 16px !important;
    }
    #qrMainCardBody {
        min-height: 0 !important;
        padding: 1rem 0.75rem !important;
    }
}
</style>
@endpush

@section('content')
@php
    $hasActiveSession = !empty($activeSessionPayload);
@endphp

<div class="container-fluid ent-fade-up px-0 px-sm-2">
    <div id="mainSection" class="main-card">
        <div class="main-card-header">
            <div class="d-flex flex-wrap align-items-center justify-content-between gap-3">
                <div>
                    <h1 class="mb-1" style="display: flex; align-items: center; gap: 8px; font-size: 1.25rem; font-weight: 700; color: var(--tf-text); margin: 0;">
                        <i class="bi bi-qr-code-scan" style="color: var(--tf-rose);" aria-hidden="true"></i> {{ $subject->name }} ({{ $subject->code }})
                    </h1>
                    <small style="color: var(--tf-text-secondary);">
                        Year {{ $subject->year_level }} &bull; Semester {{ $subject->semester }} &bull;
                        <span id="headerGeofenceBadge" class="badge" style="background: var(--tf-brand-pill-bg); color: var(--tf-rose); border: 1px solid var(--tf-brand-pill-border); font-weight: 600;">
                            Geofence: Auto
                        </span>
                    </small>
                    <div style="color: var(--tf-text-secondary); font-size: .82rem; margin-top: 6px;">
                        Student Assistants:
                        {{ $studentAssistants->pluck('student.name')->filter()->join(', ') ?: 'None assigned' }}
                        <span id="teacherQrGenerator" class="ms-2">{{ !empty($activeSessionPayload['generated_by']) ? 'QR generated by ' . $activeSessionPayload['generated_by'] : '' }}</span>
                    </div>
                </div>
                <div class="d-flex flex-wrap align-items-center gap-2">
                    @if (auth()->user()->isTeacher() && (int) $subject->instructor_id === (int) auth()->id())
                        <a href="{{ route('teacher.classroom.assistant-attendance.index', $subject->code) }}" class="btn modern-btn secondary">
                            <i class="bi bi-clipboard-check me-1" aria-hidden="true"></i> Assistant submissions
                        </a>
                    @endif
                    <button type="button" id="soundToggleBtn" class="btn modern-btn secondary" title="Toggle clock-in audio chimes" style="padding: 10px 14px !important;">
                        <i class="bi bi-volume-up-fill me-1" id="soundIcon" aria-hidden="true"></i>
                        <span class="d-none d-sm-inline" id="soundText">Chime On</span>
                    </button>
                    <a href="{{ route('teacher.subjects') }}" class="btn modern-btn secondary" style="padding: 10px 16px !important;">
                        <i class="bi bi-arrow-left me-1" aria-hidden="true"></i> Subjects
                    </a>
                </div>
            </div>
        </div>

        <div class="card-body" id="qrMainCardBody" style="min-height: 360px; padding: 1.5rem 1.35rem;">
            {{-- STATE A: No Active Session (Idle QR Placeholder + Start Session) --}}
            <div id="idleQrStage" class="text-center" @if($hasActiveSession) hidden @endif>
                <div id="qrCodeContainer" class="qr-container" style="margin: 0.75rem auto; max-width: 600px; min-height: 320px; padding: 24px;">
                    <div style="color: var(--tf-text-secondary);">
                        <i class="bi bi-qr-code" style="font-size: 4.25rem; opacity: 0.45; margin-bottom: 1rem; color: var(--tf-rose); display: block;" aria-hidden="true"></i>
                        <h2 style="color: var(--tf-text); font-weight: 700; margin-bottom: 6px; font-size: 1.2rem;">Click "Start Session" to generate QR code</h2>
                        <p style="color: var(--tf-text-secondary); margin: 0; font-size: 0.92rem;">Students will scan this code to mark attendance and appear live on your monitor</p>
                    </div>
                </div>

                <div class="mt-4 d-flex flex-wrap justify-content-center gap-3">
                    <button type="button" id="startBtn" class="btn modern-btn btn-lg">
                        <i class="bi bi-play-fill me-2" aria-hidden="true"></i> Start Session
                    </button>
                </div>

                <div id="statusMessages" class="mt-3" style="max-width: 600px; margin-left: auto; margin-right: auto;"></div>
            </div>

            {{-- STATE B: Active Attendance Session — Real-Time Live Attendance Monitor --}}
            @include('partials.live-attendance-monitor', [
                'role' => 'teacher',
                'subject' => $subject,
                'session' => null,
                'clockinsUrl' => route('teacher.qr.clockins'),
                'canControlSession' => true,
                'canOverrideStatus' => true,
                'initiallyVisible' => $hasActiveSession,
                'initialStartedAt' => $activeSessionPayload['session_started_at'] ?? null,
            ])

            {{-- Collapsible Session Activity Timeline (Visible when session is active) --}}
            <div id="sessionTimelineWrap" class="qr-timeline-card" @if(!$hasActiveSession) hidden @endif>
                <details id="sessionTimelineDetails">
                    <summary class="qr-timeline-summary">
                        <span><i class="bi bi-clock-history me-2" style="color: var(--tf-rose);" aria-hidden="true"></i>Session Activity Log</span>
                        <small style="color: var(--tf-text-muted); font-weight: 500;">Expand</small>
                    </summary>
                    <div style="padding: 0 16px 14px;">
                        <small id="sessionTimelineUpdated" style="color: var(--tf-text-muted);">Open to load recent session events.</small>
                        <ul id="sessionTimelineList" class="list-unstyled mt-2 mb-0" style="max-height: 260px; overflow-y: auto; color: var(--tf-text); font-size: 0.84rem;"></ul>
                    </div>
                </details>
            </div>
        </div>
    </div>
</div>

{{-- Active QR Code Modal (Accessible on demand while Live Attendance Monitor is main screen) --}}
<div id="activeQrModal" class="lam-modal-backdrop" role="dialog" aria-modal="true" aria-labelledby="activeQrModalTitle" hidden>
    <div class="lam-modal-card">
        <div class="lam-modal-head">
            <div class="d-flex align-items-center gap-2 flex-wrap">
                <h3 id="activeQrModalTitle" class="lam-modal-title">Active Attendance QR</h3>
                <span id="activeQrCheckedInPill" class="lam-live-pill">
                    <span class="lam-live-dot" aria-hidden="true"></span>
                    <span id="activeQrCheckedInText">0 Present</span>
                </span>
            </div>
            <button type="button" id="closeActiveQrModalBtn" class="lam-modal-close" aria-label="Close QR code modal">
                <i class="bi bi-x-lg" aria-hidden="true"></i>
            </button>
        </div>

        <div class="lam-qr-modal-body">
            <div class="lam-qr-modal-frame">
                <div id="activeQrCanvas" style="display: flex; align-items: center; justify-content: center; min-width: 240px; min-height: 240px;"></div>
            </div>
            <p class="mb-0" style="color: var(--tf-text); font-size: 0.9rem; font-weight: 600;">
                <i class="bi bi-phone me-1" style="color: var(--tf-rose);" aria-hidden="true"></i>
                Students scan this QR code to appear on your Live Monitor
            </p>

            {{-- 6-Digit Attendance Code Box --}}
            <div id="attendanceCodeSection" class="lam-qr-modal-pin" style="display: none;">
                <div class="lam-qr-modal-pin-label">
                    <i class="bi bi-key-fill me-1" aria-hidden="true"></i> Class Attendance Code
                </div>
                <div class="lam-qr-modal-pin-row">
                    <div id="displaySessionCode" class="lam-qr-modal-pin-code lam-mono">------</div>
                    <button type="button" id="copyCodeBtn" class="lam-btn" style="min-height: 34px; padding: 5px 11px;" title="Copy 6-digit attendance code">
                        <i class="bi bi-copy" aria-hidden="true"></i>
                        <span>Copy</span>
                    </button>
                </div>
                <small style="color: var(--tf-text-muted); font-size: 0.76rem;">
                    Scan QR <strong>or</strong> enter this 6-digit code on the Student Dashboard
                </small>
            </div>

            {{-- 15s Rotating Refresh Countdown --}}
            <div id="qrRefreshCountdown" class="lam-qr-modal-countdown" style="display: none;">
                <div class="lam-qr-modal-countdown-val lam-mono" id="refreshCountdownText">15s</div>
                <div class="lam-qr-modal-bar-track">
                    <div id="qrProgressIndicator" class="lam-qr-modal-bar-fill"></div>
                </div>
                <small style="color: var(--tf-text-muted); font-size: 0.72rem; letter-spacing: 0.06em; text-transform: uppercase;">Regenerating QR &amp; Code</small>
            </div>

            {{-- QR Actions --}}
            <div class="lam-qr-modal-actions">
                <button type="button" id="copyLinkBtn" class="lam-btn">
                    <i class="bi bi-link-45deg" aria-hidden="true"></i> Copy Link
                </button>
                <button type="button" id="refreshBtn" class="lam-btn">
                    <i class="bi bi-arrow-clockwise" aria-hidden="true"></i> Refresh QR
                </button>
                <button type="button" id="emergencyQrBtn" class="lam-btn">
                    <i class="bi bi-shield-check" aria-hidden="true"></i> Emergency QR
                </button>
                <button type="button" id="openProjectorFromQrBtn" class="lam-btn lam-btn-primary">
                    <i class="bi bi-display" aria-hidden="true"></i> Projector
                </button>
            </div>
        </div>
    </div>
</div>

{{-- Projector Mode Fullscreen Overlay Modal --}}
<div id="projectorModal" style="display: none; position: fixed; inset: 0; background: #0c0a09; z-index: 99999; flex-direction: column; align-items: center; justify-content: space-between; padding: 24px; text-align: center; color: white; overflow-y: auto;">
    <div style="width: 100%; display: flex; justify-content: space-between; align-items: center; max-width: 1100px;">
        <div class="text-start">
            <span class="badge" style="background: linear-gradient(135deg, var(--gold), #b88a44); color: #1a1a2e; font-size: 0.85rem; padding: 6px 16px; border-radius: 99px; font-weight: 800;">
                <i class="bi bi-broadcast me-1" aria-hidden="true"></i> Live Attendance
            </span>
            <h3 style="font-size: 1.8rem; font-weight: 800; margin: 6px 0 0; color: #f3e7cd;">{{ $subject->name }}</h3>
            <div style="color: #b39b82; font-size: 0.95rem;">{{ $subject->code }} &bull; Year {{ $subject->year_level }} &bull; Section {{ $subject->section ?? 'Regular' }}</div>
        </div>
        <div style="display: flex; gap: 10px;">
            <button type="button" id="projectorSoundBtn" class="btn btn-outline-light rounded-pill px-3" title="Toggle Audio Chime">
                <i class="bi bi-volume-up-fill me-1" id="projectorSoundIcon" aria-hidden="true"></i> Sound
            </button>
            <button type="button" id="closeProjectorBtn" class="btn btn-outline-light rounded-pill px-3">
                <i class="bi bi-x-lg me-1" aria-hidden="true"></i> Exit Fullscreen
            </button>
        </div>
    </div>

    <div style="max-width: 700px; width: 100%; margin: auto; padding: 12px 0;">
        <div id="projectorQrWrapper" style="background: white; border-radius: 28px; padding: 22px; display: inline-block; box-shadow: 0 24px 64px rgba(0,0,0,0.8); margin-bottom: 16px;">
            <div id="projectorQrCode"></div>
        </div>

        <div id="projectorCodeSection" style="background: rgba(255,255,255,0.06); border: 1.5px solid rgba(207,164,111,0.4); border-radius: 22px; padding: 14px 28px; max-width: 480px; margin: 0 auto 16px;">
            <div style="font-size: 0.82rem; text-transform: uppercase; font-weight: 800; color: #b39b82; letter-spacing: 1.5px; margin-bottom: 2px;">
                <i class="bi bi-key-fill text-warning me-1" aria-hidden="true"></i> Attendance Code / PIN
            </div>
            <div id="projectorSessionCode" style="font-size: 3.4rem; font-weight: 900; letter-spacing: 8px; color: #ffd700; font-family: monospace; text-shadow: 0 0 24px rgba(255,215,0,0.5); line-height: 1.1;">
                ------
            </div>
            <div style="font-size: 0.8rem; color: #b39b82; margin-top: 4px;">
                Point mobile camera at QR or enter 6-digit code on your dashboard
            </div>
        </div>

        <div class="d-flex justify-content-center align-items-center gap-3 mt-2 flex-wrap">
            <div style="background: rgba(255,255,255,0.06); padding: 10px 20px; border-radius: 16px; border: 1px solid rgba(255,255,255,0.1);">
                <div style="font-size: 0.72rem; color: #b39b82; text-transform: uppercase; font-weight: 700;">Present</div>
                <div style="font-size: 1.5rem; font-weight: 800; color: #4ade80;" id="projectorCount">0 Present</div>
            </div>
            <div style="background: rgba(255,255,255,0.06); padding: 10px 20px; border-radius: 16px; border: 1px solid rgba(255,255,255,0.1);">
                <div style="font-size: 0.72rem; color: #b39b82; text-transform: uppercase; font-weight: 700;">Regenerating In</div>
                <div style="font-size: 1.5rem; font-weight: 800; color: #fbbf24; font-family: monospace;" id="projectorCountdown">15s</div>
            </div>
            <div style="background: rgba(255,255,255,0.06); padding: 10px 20px; border-radius: 16px; border: 1px solid rgba(255,255,255,0.1);">
                <div style="font-size: 0.72rem; color: #b39b82; text-transform: uppercase; font-weight: 700;">Session Timer</div>
                <div style="font-size: 1.5rem; font-weight: 800; color: #60a5fa; font-family: monospace;" id="projectorSessionRemaining">--:--</div>
            </div>
        </div>
    </div>

    <div id="projectorTickerWrapper" class="projector-ticker-container" style="max-width: 1000px; width: 100%; margin: 10px auto 0;">
        <div class="projector-ticker-header">
            <span class="live-dot" style="width: 7px; height: 7px;"></span>
            <span style="color: #cfa46f; letter-spacing: 0.5px;">RECENT CLASSROOM CHECK-INS</span>
        </div>
        <div id="projectorRecentChips" class="projector-ticker-scroll">
            <div class="text-muted small py-1" id="projectorEmptyTickerText">Waiting for students to scan or enter code...</div>
        </div>
    </div>
</div>

<script @cspNonce src="{{ asset('js/qrcode.min.js') }}"></script>
<script @cspNonce src="{{ asset('js/live-attendance-monitor.js') }}?v={{ filemtime(public_path('js/live-attendance-monitor.js')) }}"></script>
@php
    $campusLatValue = \App\Models\Setting::get('gps_lat');
    $campusLngValue = \App\Models\Setting::get('gps_lng');
    $campusGpsAnchor = is_numeric($campusLatValue) && is_numeric($campusLngValue)
        && abs((float) $campusLatValue) <= 90 && abs((float) $campusLngValue) <= 180
        && !\App\Services\LocationIntegrityService::isNullIsland((float) $campusLatValue, (float) $campusLngValue)
        ? ['latitude' => (float) $campusLatValue, 'longitude' => (float) $campusLngValue]
        : null;
    $defaultCampusRadius = \App\Services\LocationIntegrityService::defaultCampusRadius() ?: 50;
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
let clockInSoundEnabled = true;
let currentSession = @json($activeSessionPayload ?? null);
const CAMPUS_GPS_ANCHOR = @json($campusGpsAnchor);
const CLASS_RECORDS_URL = @json(route('teacher.classroom.show', $subject->code));

function isCampusAnchorLocation(latitude, longitude) {
    if (!CAMPUS_GPS_ANCHOR || !Number.isFinite(Number(latitude)) || !Number.isFinite(Number(longitude))) return false;
    const latMeters = (Number(latitude) - CAMPUS_GPS_ANCHOR.latitude) * 111195;
    const lngMeters = (Number(longitude) - CAMPUS_GPS_ANCHOR.longitude) * 111195 * Math.cos(CAMPUS_GPS_ANCHOR.latitude * Math.PI / 180);
    return Math.hypot(latMeters, lngMeters) <= 2;
}

let selectedLocationSource = currentSession && (currentSession.location_source === 'campus_anchor' ||
    isCampusAnchorLocation(currentSession.classroom_lat, currentSession.classroom_lng)) ? 'campus_anchor' : 'device';

window.attendanceUpdateGuard = () => {
    if (!currentSession || currentSession.active === false) return null;
    const end = Date.parse(currentSession.session_end || '');
    return !Number.isFinite(end) || end > Date.now()
        ? 'End the active attendance session before updating.'
        : null;
};

let timerInterval = null;
let scheduleCheckInterval = null;
let refreshCountdownInterval = null;
let teacherLocation = null;
let teacherLocationIssue = '';
let locationRequestSerial = 0;
let refreshCountdownSeconds = 15;
let isRefreshingQr = false;
let isEndingSession = false;

const GPS_VERIFICATION_ENABLED = @json((bool) $gpsVerificationEnabled);
const DEFAULT_GPS_RADIUS = @json($defaultCampusRadius);
let selectedRadius = !GPS_VERIFICATION_ENABLED
    ? 0
    : (currentSession && currentSession.radius_meters !== null && currentSession.radius_meters !== undefined
        ? Number(currentSession.radius_meters)
        : DEFAULT_GPS_RADIUS);

const idleQrStage = document.getElementById('idleQrStage');
const startBtn = document.getElementById('startBtn');
const refreshBtn = document.getElementById('refreshBtn');
const emergencyQrBtn = document.getElementById('emergencyQrBtn');
const copyLinkBtn = document.getElementById('copyLinkBtn');
const copyCodeBtn = document.getElementById('copyCodeBtn');
const activeQrModal = document.getElementById('activeQrModal');
const closeActiveQrModalBtn = document.getElementById('closeActiveQrModalBtn');
const openProjectorFromQrBtn = document.getElementById('openProjectorFromQrBtn');
const sessionTimelineWrap = document.getElementById('sessionTimelineWrap');
const timelineDetails = document.getElementById('sessionTimelineDetails');
const timelineList = document.getElementById('sessionTimelineList');
const monitorRoot = document.getElementById('liveAttendanceMonitor');

const liveMonitor = monitorRoot && window.LiveAttendanceMonitor
    ? new window.LiveAttendanceMonitor(monitorRoot, {
        pollIntervalMs: 4000,
        onShowQr: () => openActiveQrModal(),
        onProjector: () => openProjectorMode(),
        onExtend: () => extendCurrentSession(),
        onEndSession: () => stopCurrentSession({ skipConfirm: false }),
        onOverrideStatus: (studentId, newStatus, event) => overrideStatus(studentId, newStatus, event),
        onNewCheckIn: (student) => {
            playClockInChime();
            addProjectorTickerItem({
                student_name: student.name,
                status: student.status,
                time: student.time,
            });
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
        onDataLoaded: (payload) => {
            if (!payload || !payload.stats) return;
            const total = Number(payload.stats.total_students || 0);
            const clockedIn = payload.stats.clocked_in !== undefined
                ? Number(payload.stats.clocked_in)
                : Number(payload.stats.present || 0) + Number(payload.stats.late || 0);
            const projCount = document.getElementById('projectorCount');
            if (projCount) projCount.textContent = `${clockedIn} / ${total} Present`;
            const modalCount = document.getElementById('activeQrCheckedInText');
            if (modalCount) modalCount.textContent = `${clockedIn} / ${total} Present`;
        },
    })
    : null;

function openActiveQrModal() {
    if (!activeQrModal || !currentSession) return;
    activeQrModal.hidden = false;
    if (currentSession.scan_url) {
        renderActiveQrCanvas(currentSession.scan_url);
    }
    if (closeActiveQrModalBtn) closeActiveQrModalBtn.focus();
}

function closeActiveQrModal() {
    if (!activeQrModal) return;
    activeQrModal.hidden = true;
}

closeActiveQrModalBtn?.addEventListener('click', closeActiveQrModal);
activeQrModal?.addEventListener('click', (e) => {
    if (e.target === activeQrModal) closeActiveQrModal();
});
openProjectorFromQrBtn?.addEventListener('click', () => {
    closeActiveQrModal();
    openProjectorMode();
});
document.getElementById('soundToggleBtn')?.addEventListener('click', toggleClockInSound);
document.getElementById('projectorSoundBtn')?.addEventListener('click', toggleClockInSound);
document.getElementById('closeProjectorBtn')?.addEventListener('click', closeProjectorMode);
copyLinkBtn?.addEventListener('click', copyScanLink);
copyCodeBtn?.addEventListener('click', copySessionCode);

async function updateSessionTimeline() {
    if (!timelineDetails?.open || !currentSession) return;
    const sessionId = currentSession.session_id || currentSession.id;
    const template = @json(route('teacher.qr.timeline', ['session' => '__SESSION__']));
    try {
        const response = await fetch(template.replace('__SESSION__', encodeURIComponent(sessionId)), {
            credentials: 'same-origin', headers: { 'Accept': 'application/json' }
        });
        if (!response.ok) throw new Error('Activity unavailable');
        const data = await response.json().catch(() => ({ events: [] }));
        timelineList.replaceChildren();
        if (!data.events.length) {
            const item = document.createElement('li');
            item.textContent = 'No activity recorded yet.';
            timelineList.append(item);
        }
        data.events.forEach((event) => {
            const item = document.createElement('li');
            item.className = 'border-bottom py-2';
            item.style.borderColor = 'rgba(216,190,196,.12)';
            const label = event.action.replaceAll('_', ' ');
            item.textContent = `${new Date(event.at).toLocaleTimeString()} · ${label}`
                + (event.actor ? ` · ${event.actor}` : '')
                + (event.reason ? ` · ${event.reason}` : '');
            timelineList.append(item);
        });
        document.getElementById('sessionTimelineUpdated').textContent =
            'Last updated ' + new Date(data.updated_at).toLocaleTimeString();
    } catch (_) {
        document.getElementById('sessionTimelineUpdated').textContent = 'Activity unavailable. Reopen to retry.';
    }
}
timelineDetails?.addEventListener('toggle', updateSessionTimeline);

document.addEventListener('DOMContentLoaded', () => {
    if (currentSession) {
        if (currentSession.radius_meters !== undefined && currentSession.radius_meters !== null) {
            selectedRadius = Number(currentSession.radius_meters);
        }
        enterActiveMonitorState(currentSession);
    } else {
        checkScheduleStatus();
        scheduleCheckInterval = setInterval(() => {
            if (!document.hidden && !currentSession) checkScheduleStatus();
        }, 30000);
    }

    updateHeaderGeofenceBadge();
    if (!currentSession && GPS_VERIFICATION_ENABLED && DEFAULT_GPS_RADIUS > 0) {
        captureTeacherLocation();
    }
    subscribeToTeacherAttendanceUpdates();
});

function cleanupTimers() {
    if (timerInterval) { clearInterval(timerInterval); timerInterval = null; }
    if (refreshCountdownInterval) { clearInterval(refreshCountdownInterval); refreshCountdownInterval = null; }
    if (scheduleCheckInterval) { clearInterval(scheduleCheckInterval); scheduleCheckInterval = null; }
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
        }));
        const scheduleData = await response.json();
        if (scheduleData.error) {
            showScheduleMessage('error', scheduleData.error);
            return;
        }
        updateScheduleUI(scheduleData);
    } catch (error) {
        console.error('Error checking schedule:', error);
    }
}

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

function updateScheduleUI(scheduleData) {
    switch (scheduleData.status) {
        case 'too_early':
            startBtn.disabled = true;
            startBtn.className = 'btn modern-btn warning btn-lg';
            startBtn.innerHTML = '<i class="bi bi-clock me-2" aria-hidden="true"></i> Too Early';
            renderStatusAlert(
                'qr-alert-warning',
                'bi-clock-fill',
                '#f59e0b',
                'bi-clock',
                `Session Opens in ${scheduleData.schedule.session_opens}`,
                [
                    { label: 'Class Time', value: `${scheduleData.schedule.class_start} - ${scheduleData.schedule.class_end}` },
                    { label: 'Current Time', value: scheduleData.schedule.current_time },
                    { label: 'Wait Time', value: scheduleData.message },
                ]
            );
            break;

        case 'ad_hoc':
        case 'ready':
        default:
            startBtn.disabled = false;
            startBtn.className = 'btn modern-btn btn-lg';
            startBtn.innerHTML = '<i class="bi bi-play-fill me-2" aria-hidden="true"></i> Start Session';
            renderStatusAlert(
                'qr-alert-success',
                'bi-check-circle-fill',
                '#10b981',
                'bi-check2-circle',
                'Ready to Start Session',
                [scheduleData.message || 'Ready to launch the Live Attendance Monitor and QR code for this subject.']
            );
            break;
    }
}

function showScheduleMessage(type, message) {
    if (type === 'no-schedule') {
        renderStatusAlert('qr-alert-warning', 'bi-exclamation-triangle-fill', '#f59e0b', 'bi-info-circle', 'Cannot Start Session', [message]);
    } else if (type === 'error') {
        renderStatusAlert('qr-alert-danger', 'bi-exclamation-triangle-fill', '#ef4444', 'bi-x-circle', 'Schedule Error', [message]);
    }
}

function enterActiveMonitorState(sessionData) {
    if (!sessionData) return;
    if (idleQrStage) idleQrStage.hidden = true;
    if (sessionTimelineWrap) sessionTimelineWrap.hidden = false;

    updateQrModalControls();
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

function updateQrModalControls() {
    if (refreshBtn) {
        refreshBtn.style.display = currentSession?.signed_qr ? 'none' : 'inline-flex';
    }
    const codeSection = document.getElementById('attendanceCodeSection');
    const codeBox = document.getElementById('displaySessionCode');
    const pCode = document.getElementById('projectorSessionCode');
    if (currentSession && (currentSession.formatted_code || currentSession.session_code)) {
        const codeText = currentSession.formatted_code || currentSession.session_code;
        if (codeBox) codeBox.textContent = codeText;
        if (pCode) pCode.textContent = codeText;
        if (codeSection) codeSection.style.display = 'flex';
    } else {
        if (codeSection) codeSection.style.display = 'none';
    }
}

// Start session (100% automatic geofence resolution)
startBtn.addEventListener('click', async () => {
    try {
        startBtn.disabled = true;
        startBtn.innerHTML = '<span class="spinner-border spinner-border-sm me-2" role="status"></span> Starting session...';

        const sendStartRequest = async (geoPlan) => {
            const bodyPayload = {
                subject_code: '{{ $subject->code }}',
                classroom_lat: geoPlan.lat,
                classroom_lng: geoPlan.lng,
                teacher_accuracy: geoPlan.accuracy,
                teacher_location_timestamp_ms: geoPlan.timestamp,
                location_source: geoPlan.source,
                radius_meters: geoPlan.radius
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

        let geoPlan = await resolveAutomaticGeofence({ forceFresh: false });
        let { response, data } = await sendStartRequest(geoPlan);

        if (!data.success && response.status === 422 && geoPlan.radius > 0 && geoPlan.source === 'device' && /expired|stale|fresh/i.test(String(data.message || ''))) {
            startBtn.innerHTML = '<span class="spinner-border spinner-border-sm me-2" role="status"></span> Refreshing location...';
            geoPlan = await resolveAutomaticGeofence({ forceFresh: true });
            ({ response, data } = await sendStartRequest(geoPlan));
        }

        if (data.success) {
            currentSession = data;
            selectedLocationSource = data.location_source || geoPlan.source || 'device';
            selectedRadius = (data.radius_meters !== undefined && data.radius_meters !== null)
                ? Number(data.radius_meters)
                : geoPlan.radius;
            updateHeaderGeofenceBadge();

            // Clear stale projector ticker items from previous session
            const ticker = document.getElementById('projectorRecentChips');
            if (ticker) {
                ticker.innerHTML = '<div class="text-muted small py-1" id="projectorEmptyTickerText">Waiting for students to scan or enter code...</div>';
            }

            if (scheduleCheckInterval) {
                clearInterval(scheduleCheckInterval);
                scheduleCheckInterval = null;
            }
            const statusEl = document.getElementById('statusMessages');
            if (statusEl) statusEl.innerHTML = '';

            enterActiveMonitorState(data);

            const startToastMsg = !GPS_VERIFICATION_ENABLED
                ? 'Live Attendance Monitor is active.'
                : (selectedRadius <= 0
                    ? 'Live Monitor started (device GPS unavailable — geofence auto-paused).'
                    : (selectedLocationSource === 'campus_anchor'
                        ? `Live Monitor active with automatic ${selectedRadius}m campus geofence.`
                        : `Live Monitor active with automatic ${selectedRadius}m device geofence.`));
            showTeacherToast(startToastMsg, 'success');
        } else {
            renderStatusAlert('qr-alert-warning', 'bi-exclamation-triangle-fill', '#f59e0b', 'bi-exclamation-triangle', 'Cannot Start Session', [data.message || 'Unable to start session.']);
        }
    } catch (error) {
        console.error('Error:', error);
        renderStatusAlert('qr-alert-danger', 'bi-wifi-off', '#ef4444', 'bi-exclamation-octagon', 'Network Error', [error.message || 'Request failed.']);
    } finally {
        startBtn.disabled = false;
        startBtn.innerHTML = '<i class="bi bi-play-fill me-2" aria-hidden="true"></i> Start Session';
    }
});

// Audio chime handling
function toggleClockInSound() {
    clockInSoundEnabled = !clockInSoundEnabled;
    const icon = document.getElementById('soundIcon');
    const text = document.getElementById('soundText');
    const pIcon = document.getElementById('projectorSoundIcon');

    if (clockInSoundEnabled) {
        if (icon) icon.className = 'bi bi-volume-up-fill me-1';
        if (text) text.textContent = 'Chime On';
        if (pIcon) pIcon.className = 'bi bi-volume-up-fill me-1';
        showTeacherToast('Attendance audio chimes enabled', 'info');
        playClockInChime();
    } else {
        if (icon) icon.className = 'bi bi-volume-mute-fill me-1';
        if (text) text.textContent = 'Muted';
        if (pIcon) pIcon.className = 'bi bi-volume-mute-fill me-1';
        showTeacherToast('Attendance audio chimes muted', 'info');
    }
}

function playClockInChime() {
    if (!clockInSoundEnabled) return;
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

function copyTextWithFallback(value, successMsg, failTitle) {
    const legacyCopy = () => {
        try {
            const ta = document.createElement('textarea');
            ta.value = value;
            ta.setAttribute('readonly', '');
            ta.style.cssText = 'position:fixed;opacity:0;left:-9999px;';
            document.body.appendChild(ta);
            ta.select();
            const ok = document.execCommand('copy');
            document.body.removeChild(ta);
            if (ok) {
                showTeacherToast(successMsg, 'success');
                return;
            }
        } catch (_) {}
        showTeacherToast(`${failTitle}: ${value}`, 'info');
    };

    if (navigator.clipboard && typeof navigator.clipboard.writeText === 'function') {
        navigator.clipboard.writeText(value).then(() => {
            showTeacherToast(successMsg, 'success');
        }).catch(legacyCopy);
    } else {
        legacyCopy();
    }
}

function copyScanLink() {
    if (!currentSession || !currentSession.scan_url) {
        showTeacherToast('No active session URL to copy', 'error');
        return;
    }
    copyTextWithFallback(currentSession.scan_url, 'Attendance scan URL copied to clipboard!', 'Copy Attendance URL');
}

function copySessionCode() {
    if (!currentSession || !currentSession.session_code) {
        showTeacherToast('No active attendance code to copy', 'error');
        return;
    }
    const cleanCode = currentSession.session_code;
    copyTextWithFallback(cleanCode, `Attendance code (${cleanCode}) copied to clipboard!`, 'Copy Attendance Code');
}

function openProjectorMode() {
    const modal = document.getElementById('projectorModal');
    if (!modal || !currentSession) return;
    modal.style.display = 'flex';
    if (currentSession.scan_url) {
        renderProjectorQrCanvas(currentSession.scan_url);
    }
    if (document.documentElement.requestFullscreen) {
        document.documentElement.requestFullscreen().catch(() => {});
    }
}

function closeProjectorMode() {
    const modal = document.getElementById('projectorModal');
    if (!modal) return;
    modal.style.display = 'none';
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
    const cdText = document.getElementById('refreshCountdownText');
    if (cdText) cdText.textContent = formatted;
    const projCountdown = document.getElementById('projectorCountdown');
    if (projCountdown) projCountdown.textContent = formatted;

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

        if (progressIndicator) {
            const percentage = Math.max(0, Math.min(100, (refreshCountdownSeconds / ttl) * 100));
            progressIndicator.style.width = percentage + '%';
            progressIndicator.style.background = refreshCountdownSeconds <= 3
                ? 'linear-gradient(90deg, #ef4444, #f59e0b)'
                : 'linear-gradient(90deg, #E2A846, #F2C46D)';
        }

        if (refreshCountdownSeconds <= 0) {
            performAutoRefresh(false);
        }
    }, 1000);
}

async function performAutoRefresh(isManual = false) {
    if (isRefreshingQr) return;
    const sessionId = currentSession?.session_id || currentSession?.id;
    if (!sessionId || !currentSession || currentSession.active === false) {
        if (refreshCountdownInterval) {
            clearInterval(refreshCountdownInterval);
            refreshCountdownInterval = null;
        }
        if (isManual) showTeacherToast('No active attendance session to refresh', 'warning');
        return;
    }

    isRefreshingQr = true;
    const originalHtml = refreshBtn ? refreshBtn.innerHTML : '';
    if (isManual && refreshBtn) {
        refreshBtn.disabled = true;
        refreshBtn.innerHTML = '<span class="spinner-border spinner-border-sm me-1" role="status" aria-hidden="true"></span> Refreshing…';
    }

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
                subject_code: '{{ $subject->code }}',
                manual: isManual
            })
        });

        const data = await response.json().catch(() => ({}));
        if (!currentSession || currentSession.active === false) return;

        if (response.ok && data.success) {
            currentSession.token = data.token;
            currentSession.scan_url = data.scan_url;
            currentSession.ttl = data.ttl || 15;
            if (data.session_end && data.session_end !== currentSession.session_end) {
                currentSession.session_end = data.session_end;
                startSessionTimer(data.session_end);
            }
            currentSession.signed_qr = !!data.signed_qr;
            currentSession.generated_by = data.generated_by || null;
            const generatorLabel = document.getElementById('teacherQrGenerator');
            if (generatorLabel) generatorLabel.textContent = data.generated_by ? 'QR generated by ' + data.generated_by : '';
            if (data.signed_qr) {
                currentSession.session_code = null;
                currentSession.formatted_code = null;
            } else if (data.session_code) {
                currentSession.session_code = data.session_code;
                currentSession.formatted_code = data.formatted_code;
            }
            updateQrModalControls();
            showQRCode(data.scan_url);
            resetRefreshTimers(data.ttl || 15);
            if (isManual) {
                showTeacherToast('Attendance QR & Code refreshed successfully', 'success');
            }
        } else {
            const errorMsg = data.message || 'Unable to refresh QR code.';
            if (isManual) showTeacherToast(errorMsg, 'warning');
            if (data.session_expired || response.status === 404) {
                returnToInactiveState({
                    title: 'Session Ended',
                    message: 'This attendance session expired and all recorded check-ins were saved.',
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
        if (isManual) showTeacherToast('Network error while refreshing QR code', 'error');
        resetRefreshTimers(3);
    } finally {
        isRefreshingQr = false;
        if (isManual && refreshBtn) {
            refreshBtn.disabled = false;
            refreshBtn.innerHTML = originalHtml;
        }
    }
}

refreshBtn?.addEventListener('click', () => performAutoRefresh(true));

emergencyQrBtn?.addEventListener('click', async () => {
    const sessionId = currentSession?.session_id || currentSession?.id;
    if (!sessionId) return;
    if (typeof window.tfConfirm === 'function') {
        const res = await window.tfConfirm({
            title: 'Switch to Emergency Teacher QR',
            message: 'Replace the current session QR with a teacher-operated emergency QR? The 6-digit PIN will be disabled while emergency QR is active.',
            confirmText: 'Activate Emergency QR',
            tone: 'danger',
        });
        if (!res.confirmed) return;
    }
    emergencyQrBtn.disabled = true;
    try {
        const template = @json(route('teacher.qr.emergency', ['session' => '__SESSION__']));
        const response = await fetch(template.replace('__SESSION__', encodeURIComponent(sessionId)), {
            method: 'POST', credentials: 'same-origin',
            headers: { 'X-CSRF-TOKEN': getQrCsrfToken(), 'Accept': 'application/json' }
        });
        const data = await response.json().catch(() => ({}));
        if (!response.ok && !data.message) {
            data.message = response.status === 419
                ? 'Your session expired. Refresh the page and try again.'
                : (response.status === 429
                    ? 'Too many requests. Please wait a moment and try again.'
                    : 'Server error (' + response.status + '). Please try again.');
        }
        if (!response.ok || !data.success) throw new Error(data.message || 'Unable to generate emergency QR.');
        currentSession.token = data.token;
        currentSession.scan_url = data.scan_url;
        currentSession.ttl = Math.max(1, data.expires_at - Math.floor(Date.now() / 1000));
        currentSession.signed_qr = true;
        currentSession.session_code = null;
        currentSession.formatted_code = null;
        currentSession.generated_by = data.generated_by;
        updateQrModalControls();
        showQRCode(data.scan_url);
        resetRefreshTimers(currentSession.ttl);
        const label = document.getElementById('teacherQrGenerator');
        if (label) label.textContent = 'QR generated by ' + (data.generated_by || 'Teacher');
        showTeacherToast('Emergency teacher QR is active.', 'success');
    } catch (error) {
        showTeacherToast(error.message || 'Unable to generate emergency QR.', 'error');
    } finally {
        emergencyQrBtn.disabled = false;
    }
});

async function extendCurrentSession() {
    const sessionId = currentSession?.session_id || currentSession?.id;
    if (!sessionId) return;
    const extendBtn = monitorRoot?.querySelector('[data-lam-action="extend"]');
    if (extendBtn) extendBtn.disabled = true;
    try {
        const template = @json(route('teacher.qr.extend', ['session' => '__SESSION__']));
        const response = await fetch(template.replace('__SESSION__', encodeURIComponent(sessionId)), {
            method: 'POST', credentials: 'same-origin',
            headers: { 'X-CSRF-TOKEN': getQrCsrfToken(), 'Accept': 'application/json', 'Content-Type': 'application/json' },
            body: JSON.stringify({ minutes: 10 })
        });
        const data = await response.json().catch(() => ({}));
        if (!response.ok && !data.message) {
            data.message = response.status === 419
                ? 'Your session expired. Refresh the page and try again.'
                : (response.status === 429
                    ? 'Too many requests. Please wait a moment and try again.'
                    : 'Server error (' + response.status + '). Please try again.');
        }
        if (!response.ok || !data.success) throw new Error(data.message || 'Unable to extend attendance.');
        currentSession.session_end = data.session_end;
        startSessionTimer(data.session_end);
        showTeacherToast('Attendance session extended by 10 minutes.', 'success');
    } catch (error) {
        showTeacherToast(error.message || 'Unable to extend attendance.', 'error');
    } finally {
        if (extendBtn) extendBtn.disabled = false;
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
            title: 'End Live Attendance Session',
            message: 'Students will no longer be able to scan the QR code or enter the code. All recorded attendance and selfies will be preserved.',
            confirmText: 'End Session',
            tone: 'danger',
        });
        if (!res.confirmed) return;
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
    closeActiveQrModal();
    closeProjectorMode();
    if (typeof abortTeacherLocationCapture === 'function') abortTeacherLocationCapture();

    currentSession = null;
    if (idleQrStage) idleQrStage.hidden = false;
    if (sessionTimelineWrap) sessionTimelineWrap.hidden = true;
    if (timelineDetails) timelineDetails.open = false;

    const generatorLabel = document.getElementById('teacherQrGenerator');
    if (generatorLabel) generatorLabel.textContent = '';

    updateHeaderGeofenceBadge();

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
    } else {
        checkScheduleStatus();
    }

    if (GPS_VERIFICATION_ENABLED && DEFAULT_GPS_RADIUS > 0) {
        captureTeacherLocation();
    }
    scheduleCheckInterval = setInterval(() => {
        if (!document.hidden && !currentSession) checkScheduleStatus();
    }, 30000);
}

function renderActiveQrCanvas(url) {
    const qrTarget = document.getElementById('activeQrCanvas');
    if (!qrTarget || typeof QRCode === 'undefined') return;
    qrTarget.replaceChildren();
    const qrSize = Math.max(210, Math.min(280, Math.floor(window.innerWidth * 0.62)));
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
    const projSize = Math.max(220, Math.min(440, Math.floor(window.innerWidth * 0.68)));
    projContainer.innerHTML =
        `<div style="background: #ffffff; padding: 16px; border-radius: 24px; box-shadow: 0 20px 60px rgba(0,0,0,0.7); display: inline-block;">`
        + `<div id="projQrCanvas" style="display: flex; justify-content: center; align-items: center; min-width: ${projSize}px; min-height: ${projSize}px;"></div>`
        + `</div>`;
    const projTarget = document.getElementById('projQrCanvas');
    if (projTarget) {
        new QRCode(projTarget, {
            text: url,
            width: projSize,
            height: projSize,
            colorDark: '#000000',
            colorLight: '#ffffff',
            correctLevel: QRCode.CorrectLevel.M
        });
    }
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
        const distance = targetTime - Date.now();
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

function addProjectorTickerItem(item) {
    const ticker = document.getElementById('projectorRecentChips');
    const emptyText = document.getElementById('projectorEmptyTickerText');
    if (!ticker) return;
    if (emptyText) emptyText.style.display = 'none';

    const chip = document.createElement('div');
    chip.className = 'projector-chip';
    const rawName = String(item.student_name || 'Student');
    const safeInitials = escapeHtml(rawName.substring(0, 2).toUpperCase());
    const safeName = escapeHtml(rawName);
    const safeTime = escapeHtml(item.time || '');
    const safeStatus = ['Present', 'Late', 'Absent', 'Escaped'].includes(item.status) ? item.status : 'Present';
    chip.innerHTML =
        `<span class="avatar-circle">${safeInitials}</span>`
        + `<span class="chip-name">${safeName}</span>`
        + `<span class="chip-time">${safeTime}</span>`
        + `<span class="status-badge status-${safeStatus.toLowerCase()}">${safeStatus}</span>`;

    ticker.insertBefore(chip, ticker.firstChild);
    while (ticker.children.length > 12) {
        ticker.removeChild(ticker.lastChild);
    }
}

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
                    updateSessionTimeline();
                }
            })
            .listen('.attendance.peer.verified', (payload) => {
                if (!currentSession || !payload || payload.session_id !== (currentSession.session_id || currentSession.id)) return;
                liveMonitor?.scheduleRefresh();
                updateSessionTimeline();
            })
            .listen('.attendance.qr.changed', (payload) => {
                if (!currentSession || currentSession.active === false || payload.session_id !== (currentSession.session_id || currentSession.id)) return;
                performAutoRefresh(false);
                liveMonitor?.scheduleRefresh();
                updateSessionTimeline();
            })
            .listen('.attendance.session.changed', (payload) => {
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
                updateSessionTimeline();
            })
            .listen('.attendance.scan.alert', (payload) => {
                if (!currentSession || payload.session_id !== (currentSession.session_id || currentSession.id)) return;
                showTeacherToast('Attendance scan alert: ' + String(payload.reason || '').replaceAll('_', ' '), 'warning');
                updateSessionTimeline();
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
                    updateSessionTimeline();
                }
                reconnectDelay = Math.min(reconnectDelay * 2, 8000);
                scheduleReconnect();
            }, reconnectDelay);
        };
        connection?.bind('connected', () => {
            if (reconnectTimer) clearTimeout(reconnectTimer);
            reconnectTimer = null;
            reconnectDelay = 1000;
            liveMonitor?.setConnectionState('live', 'Live Stream');
            if (currentSession && currentSession.active !== false) {
                performAutoRefresh(false);
                liveMonitor?.fetchNow();
                updateSessionTimeline();
            }
        });
        connection?.bind('disconnected', () => {
            liveMonitor?.setConnectionState('reconnecting', 'Reconnecting…');
            scheduleReconnect();
        });
        connection?.bind('unavailable', () => {
            liveMonitor?.setConnectionState('reconnecting', 'Polling Fallback');
            scheduleReconnect();
        });
        liveMonitor?.setConnectionState('live', 'Live Stream');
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
        } else {
            showTeacherToast(data.message || 'Failed to update status', 'error');
        }
    } catch (_) {
        showTeacherToast('Network error while updating status', 'error');
    }
}

function showTeacherToast(message, type = 'info') {
    if (typeof window.showToast === 'function') {
        window.showToast(String(message ?? ''), type);
    }
}

// ── Automatic 4-Tier Teacher Device Geofencing ──────────────────────────────
const TEACHER_PRECISE_ACCURACY_METERS = 50;
const TEACHER_MAX_AUTO_ACCURACY_METERS = 250;
const TEACHER_FRESH_REUSE_WINDOW_MS = 8000;

function computeAutoRadiusForAccuracy(accuracyMeters) {
    const acc = Number(accuracyMeters);
    if (!Number.isFinite(acc) || acc <= TEACHER_PRECISE_ACCURACY_METERS) {
        return DEFAULT_GPS_RADIUS;
    }
    const neededForTeacher = Math.ceil((acc / 0.75) / 50) * 50;
    const neededForMargin = Math.ceil((acc + 50) / 50) * 50;
    return Math.min(350, Math.max(DEFAULT_GPS_RADIUS, neededForTeacher, neededForMargin));
}

function updateHeaderGeofenceBadge(state) {
    const headerGeofenceBadge = document.getElementById('headerGeofenceBadge');
    if (!headerGeofenceBadge) return;

    if (!GPS_VERIFICATION_ENABLED) {
        headerGeofenceBadge.textContent = 'Geofence: Disabled by Admin';
        return;
    }
    if (state === 'acquiring') {
        headerGeofenceBadge.textContent = 'Geofence: Auto-detecting...';
        return;
    }
    if (currentSession) {
        if (selectedRadius <= 0) {
            headerGeofenceBadge.textContent = 'Geofence: Auto (Off · No GPS)';
        } else if (selectedLocationSource === 'campus_anchor') {
            headerGeofenceBadge.textContent = `Geofence: ${selectedRadius}m Auto (Campus)`;
        } else {
            headerGeofenceBadge.textContent = `Geofence: ${selectedRadius}m Auto (Device)`;
        }
        return;
    }

    if (teacherLocation && Number.isFinite(teacherLocation.accuracy) && teacherLocation.accuracy <= TEACHER_PRECISE_ACCURACY_METERS) {
        headerGeofenceBadge.textContent = `Geofence: Auto (${DEFAULT_GPS_RADIUS}m · Device GPS)`;
    } else if (CAMPUS_GPS_ANCHOR) {
        headerGeofenceBadge.textContent = `Geofence: Auto (${DEFAULT_GPS_RADIUS}m · Campus)`;
    } else if (teacherLocation && Number.isFinite(teacherLocation.accuracy) && teacherLocation.accuracy <= TEACHER_MAX_AUTO_ACCURACY_METERS) {
        const autoR = computeAutoRadiusForAccuracy(teacherLocation.accuracy);
        headerGeofenceBadge.textContent = `Geofence: Auto (${autoR}m · Wi-Fi)`;
    } else {
        headerGeofenceBadge.textContent = 'Geofence: Auto';
    }
}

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
                    if (!sample || sample.acc > TEACHER_MAX_AUTO_ACCURACY_METERS) {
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
                { enableHighAccuracy: false, timeout: 3500, maximumAge: 5000 }
            );
        } catch (_) {
            done(null);
        }
    });
}

function captureTeacherLocation() {
    if (!navigator.geolocation || !window.GpsSampler) {
        teacherLocation = null;
        teacherLocationIssue = 'unavailable';
        updateHeaderGeofenceBadge();
        return Promise.resolve(null);
    }

    abortTeacherLocationCapture();
    const controller = typeof AbortController === 'function' ? new AbortController() : null;
    teacherGeoAbortController = controller;
    const requestSerial = locationRequestSerial;
    teacherLocation = null;
    teacherLocationIssue = '';
    updateHeaderGeofenceBadge('acquiring');

    return window.GpsSampler.capturePosition({
        signal: controller ? controller.signal : undefined,
        timeoutMs: 6000,
        settleMs: 1800,
        targetAccuracy: 25,
        singleImmediateAccuracy: 25,
        maxAcceptableAccuracy: TEACHER_MAX_AUTO_ACCURACY_METERS,
        minClusterSamples: 2,
        allowSingleFallback: true,
        requireClusterIfDisagreeing: false,
        maxSamples: 5,
    }).then(async (result) => {
        if (requestSerial !== locationRequestSerial || result.reason === 'aborted') return null;

        if (result.ok && result.fix && Number.isFinite(result.fix.acc) && result.fix.acc <= TEACHER_MAX_AUTO_ACCURACY_METERS) {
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
        updateHeaderGeofenceBadge();
        return teacherLocation;
    });
}

async function resolveAutomaticGeofence({ forceFresh = false } = {}) {
    if (!GPS_VERIFICATION_ENABLED || DEFAULT_GPS_RADIUS <= 0) {
        return { source: 'device', radius: 0, lat: null, lng: null, accuracy: null, timestamp: null };
    }

    const canReusePrefetched = !forceFresh
        && teacherLocation
        && Number.isFinite(teacherLocation.latitude)
        && Number.isFinite(teacherLocation.longitude)
        && Number.isFinite(teacherLocation.accuracy)
        && teacherLocation.accuracy <= TEACHER_MAX_AUTO_ACCURACY_METERS
        && Number.isFinite(teacherLocation.timestamp)
        && (Date.now() - teacherLocation.timestamp) >= -5000
        && (Date.now() - teacherLocation.timestamp) <= TEACHER_FRESH_REUSE_WINDOW_MS;

    let fix = canReusePrefetched ? teacherLocation : null;
    if (!fix) {
        startBtn.innerHTML = '<span class="spinner-border spinner-border-sm me-2" role="status"></span> Calibrating geofence...';
        fix = await captureTeacherLocation();
    }

    if (fix && fix.accuracy <= TEACHER_PRECISE_ACCURACY_METERS) {
        selectedLocationSource = 'device';
        selectedRadius = DEFAULT_GPS_RADIUS;
        return { source: 'device', radius: DEFAULT_GPS_RADIUS, lat: fix.latitude, lng: fix.longitude, accuracy: fix.accuracy, timestamp: fix.timestamp };
    }

    if (CAMPUS_GPS_ANCHOR) {
        selectedLocationSource = 'campus_anchor';
        selectedRadius = DEFAULT_GPS_RADIUS;
        return { source: 'campus_anchor', radius: DEFAULT_GPS_RADIUS, lat: null, lng: null, accuracy: null, timestamp: null };
    }

    if (fix && fix.accuracy <= TEACHER_MAX_AUTO_ACCURACY_METERS) {
        const autoRadius = computeAutoRadiusForAccuracy(fix.accuracy);
        selectedLocationSource = 'device';
        selectedRadius = autoRadius;
        return { source: 'device', radius: autoRadius, lat: fix.latitude, lng: fix.longitude, accuracy: fix.accuracy, timestamp: fix.timestamp };
    }

    selectedLocationSource = 'device';
    selectedRadius = 0;
    return { source: 'device', radius: 0, lat: null, lng: null, accuracy: null, timestamp: null };
}

// Keyboard shortcuts: 'F' or 'P' for projector mode, 'Q' for QR modal, 'Escape' to close overlays
document.addEventListener('keydown', (e) => {
    if (e.key === 'Escape') {
        closeActiveQrModal();
        closeProjectorMode();
        return;
    }
    const tag = document.activeElement?.tagName;
    if (tag === 'INPUT' || tag === 'TEXTAREA' || tag === 'SELECT' || e.ctrlKey || e.metaKey || e.altKey) return;
    if ((e.key === 'f' || e.key === 'F' || e.key === 'p' || e.key === 'P') && currentSession) {
        e.preventDefault();
        openProjectorMode();
    } else if ((e.key === 'q' || e.key === 'Q') && currentSession) {
        e.preventDefault();
        if (activeQrModal && activeQrModal.hidden) openActiveQrModal();
        else closeActiveQrModal();
    }
});
</script>
@endsection
