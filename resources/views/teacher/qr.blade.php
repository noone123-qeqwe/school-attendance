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
    font-size: 22px;
    font-weight: 760;
    color: var(--tf-text);
    letter-spacing: -0.025em;
}

.idle-subject-meta {
    margin: 0 0 22px;
    font-size: 13px;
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

<div class="container-fluid ent-fade-up px-2 px-sm-3">
    <div id="mainSection" class="lam-page-wrap">
        {{-- 1. Compact Top Utility Strip (Breadcrumb + Submissions + Chime) --}}
        <nav class="lam-utility-bar" aria-label="Attendance session utilities">
            <div class="lam-utility-left">
                <div class="lam-breadcrumb" aria-label="Breadcrumb">
                    <a href="{{ route('teacher.subjects') }}" class="lam-breadcrumb-link">Subjects</a>
                    <span class="lam-breadcrumb-sep" aria-hidden="true">/</span>
                    <span class="lam-breadcrumb-current">{{ $subject->code }}</span>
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
                @if (auth()->user()->isTeacher() && (int) $subject->instructor_id === (int) auth()->id())
                    <a href="{{ route('teacher.classroom.assistant-attendance.index', $subject->code) }}" class="lam-util-btn">
                        <i class="bi bi-file-earmark-text" aria-hidden="true"></i>
                        <span>Assistant Submissions</span>
                    </a>
                @endif
                <button type="button" id="soundToggleBtn" class="lam-util-btn lam-chime-btn is-on" title="Toggle clock-in audio chimes" aria-pressed="true">
                    <i class="bi bi-volume-up-fill" id="soundIcon" aria-hidden="true"></i>
                    <span class="d-none d-sm-inline" id="soundText">Chime On</span>
                    <span class="lam-chime-dot" id="soundDot" aria-hidden="true"></span>
                </button>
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
                    <h2 style="color: var(--tf-text); font-weight: 700; margin-bottom: 6px; font-size: 1.15rem;">Click "Start Session" to generate QR code</h2>
                    <p style="color: var(--tf-text-secondary); margin: 0; font-size: 0.9rem;">Students will scan this code to mark attendance and appear live on your monitor</p>
                </div>
            </div>

            <div class="mt-4 d-flex flex-wrap justify-content-center gap-3">
                <button type="button" id="startBtn" class="btn modern-btn btn-lg">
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
            'footerPartial' => 'partials.live-monitor-teacher-footer',
        ])

        {{-- Restored Manual Geofence Control HUD (Idle + Active Session) --}}
        <div id="locationStatus" class="lam-geo-hud" aria-live="polite"></div>
    </div>
</div>

{{-- Fullscreen Live QR Code Modal --}}
<div id="projectorModal" style="display: none; position: fixed; inset: 0; background: #0c0a09; z-index: 99999; flex-direction: column; align-items: center; justify-content: space-between; padding: 24px; text-align: center; color: white; overflow-y: auto;">
    <div style="width: 100%; display: flex; flex-wrap: wrap; justify-content: space-between; align-items: center; gap: 12px; max-width: 1100px;">
        <div class="text-start">
            <span class="badge" style="background: linear-gradient(135deg, var(--gold), #b88a44); color: #1a1a2e; font-size: 0.85rem; padding: 6px 16px; border-radius: 99px; font-weight: 800;">
                <i class="bi bi-broadcast me-1" aria-hidden="true"></i> Live Attendance
            </span>
            <h3 style="font-size: 1.8rem; font-weight: 800; margin: 6px 0 0; color: #f3e7cd;">{{ $subject->name }}</h3>
            <div style="color: #b39b82; font-size: 0.95rem;">{{ $subject->code }} &bull; Year {{ $subject->year_level }} &bull; Section {{ $subject->section ?? 'Regular' }}</div>
        </div>
        <div style="display: flex; flex-wrap: wrap; gap: 8px; justify-content: flex-end;">
            <button type="button" id="copyLinkBtn" class="btn btn-outline-light rounded-pill px-3" title="Copy attendance scan URL">
                <i class="bi bi-link-45deg me-1" aria-hidden="true"></i> Copy Link
            </button>
            <button type="button" id="refreshBtn" class="btn btn-outline-light rounded-pill px-3" title="Refresh QR and code now">
                <i class="bi bi-arrow-clockwise me-1" aria-hidden="true"></i> Refresh
            </button>
            <button type="button" id="emergencyQrBtn" class="btn btn-outline-warning rounded-pill px-3" title="Switch to emergency teacher-operated QR">
                <i class="bi bi-shield-check me-1" aria-hidden="true"></i> Emergency
            </button>
            <button type="button" id="projectorSoundBtn" class="btn btn-outline-light rounded-pill px-3" title="Toggle Audio Chime">
                <i class="bi bi-volume-up-fill me-1" id="projectorSoundIcon" aria-hidden="true"></i> Sound
            </button>
            <button type="button" id="closeProjectorBtn" class="btn btn-outline-light rounded-pill px-3">
                <i class="bi bi-x-lg me-1" aria-hidden="true"></i> Close
            </button>
        </div>
    </div>

    <div style="max-width: 700px; width: 100%; margin: auto; padding: 12px 0;">
        <div id="projectorQrWrapper" style="background: white; border-radius: 28px; padding: 22px; display: inline-block; box-shadow: 0 24px 64px rgba(0,0,0,0.8); margin-bottom: 16px;">
            <div id="projectorQrCode"></div>
        </div>

        <div id="projectorCodeSection" style="background: rgba(255,255,255,0.06); border: 1.5px solid rgba(207,164,111,0.4); border-radius: 22px; padding: 14px 28px; max-width: 480px; margin: 0 auto 16px;">
            <div style="display: flex; align-items: center; justify-content: center; gap: 10px; font-size: 0.82rem; text-transform: uppercase; font-weight: 800; color: #b39b82; letter-spacing: 1.5px; margin-bottom: 2px;">
                <span><i class="bi bi-key-fill text-warning me-1" aria-hidden="true"></i> Attendance Code / PIN</span>
                <button type="button" id="copyCodeBtn" class="btn btn-sm btn-outline-light rounded-pill px-2 py-0" style="font-size: 0.72rem; letter-spacing: 0.02em; text-transform: none;" title="Copy 6-digit attendance code">
                    <i class="bi bi-copy me-1" aria-hidden="true"></i>Copy
                </button>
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
const openProjectorFromQrBtn = document.getElementById('openProjectorFromQrBtn');
const timelineDetails = document.getElementById('sessionTimelineDetails');
const timelineList = document.getElementById('sessionTimelineList');
const monitorRoot = document.getElementById('liveAttendanceMonitor');
const locationStatus = document.getElementById('locationStatus');

const liveMonitor = monitorRoot && window.LiveAttendanceMonitor
    ? new window.LiveAttendanceMonitor(monitorRoot, {
        pollIntervalMs: 4000,
        autoOpenQrOnDesktop: false,
        onShowQr: () => openProjectorMode(),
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
            const previewEl = document.getElementById('sessionTimelinePreview');
            if (previewEl) {
                const distNote = student.distance ? ` · ${student.distance} GPS verified` : '';
                const viaNote = student.verification_channel === 'peer_biometric'
                    ? 'via Peer Biometric'
                    : (student.has_captured_selfie ? 'via QR & Selfie' : 'via QR scan');
                previewEl.textContent = `${student.time || 'Just now'} · ${student.name} marked ${student.status} ${viaNote}${distNote}`;
            }
            updateSessionTimeline({ forcePreview: true });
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
        },
    })
    : null;

openProjectorFromQrBtn?.addEventListener('click', openProjectorMode);
document.getElementById('soundToggleBtn')?.addEventListener('click', toggleClockInSound);
document.getElementById('projectorSoundBtn')?.addEventListener('click', toggleClockInSound);
document.getElementById('closeProjectorBtn')?.addEventListener('click', closeProjectorMode);
copyLinkBtn?.addEventListener('click', copyScanLink);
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

function formatTimelineLine(event) {
    const label = String(event.action || 'event').replaceAll('_', ' ');
    const timeStr = event.at
        ? new Date(event.at).toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' })
        : '';
    return `${timeStr} · ${label}`
        + (event.actor ? ` · ${event.actor}` : '')
        + (event.reason ? ` · ${event.reason}` : '');
}

async function updateSessionTimeline(options = {}) {
    const forcePreview = Boolean(options && options.forcePreview);
    if (!currentSession || (!timelineDetails?.open && !forcePreview)) return;
    const sessionId = currentSession.session_id || currentSession.id;
    const template = @json(route('teacher.qr.timeline', ['session' => '__SESSION__']));
    const previewEl = document.getElementById('sessionTimelinePreview');
    try {
        const response = await fetch(template.replace('__SESSION__', encodeURIComponent(sessionId)), {
            credentials: 'same-origin', headers: { 'Accept': 'application/json' }
        });
        if (!response.ok) throw new Error('Activity unavailable');
        const data = await response.json().catch(() => ({ events: [] }));
        const events = Array.isArray(data.events) ? data.events : [];
        if (previewEl) {
            previewEl.textContent = events.length > 0
                ? formatTimelineLine(events[0])
                : 'Session active · Waiting for check-in activity…';
        }
        if (timelineList) {
            timelineList.replaceChildren();
            if (!events.length) {
                const item = document.createElement('li');
                item.className = 'lam-activity-empty';
                item.textContent = 'No activity recorded yet.';
                timelineList.append(item);
            }
            events.forEach((event) => {
                const item = document.createElement('li');
                item.className = 'lam-activity-item';
                item.textContent = formatTimelineLine(event);
                timelineList.append(item);
            });
        }
        const updatedEl = document.getElementById('sessionTimelineUpdated');
        if (updatedEl && data.updated_at) {
            updatedEl.textContent = 'Last updated ' + new Date(data.updated_at).toLocaleTimeString();
        }
    } catch (_) {
        const updatedEl = document.getElementById('sessionTimelineUpdated');
        if (updatedEl && timelineDetails?.open) {
            updatedEl.textContent = 'Activity unavailable. Reopen to retry.';
        }
    }
}
timelineDetails?.addEventListener('toggle', () => {
    if (timelineDetails.open) updateSessionTimeline({ forcePreview: true });
});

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

    renderLocationHUD();
    if (!currentSession && GPS_VERIFICATION_ENABLED && selectedRadius > 0 && selectedLocationSource === 'device') {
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

    updateQrDockControls();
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
    renderLocationHUD();
    updateSessionTimeline({ forcePreview: true });
}

function updateHeaderCodeRing(remainingSecs, totalTtl) {
    const ttlEl = monitorRoot?.querySelector('[data-lam-header-code-ttl]');
    const ringFg = monitorRoot?.querySelector('[data-lam-code-ring-fg]');
    const formatted = formatTtlCountdown(remainingSecs);
    if (ttlEl) ttlEl.textContent = `(${formatted})`;
    if (ringFg) {
        const circumference = 2 * Math.PI * 7.5;
        const ratio = Math.max(0, Math.min(1, remainingSecs / Math.max(1, totalTtl)));
        ringFg.style.strokeDasharray = `${circumference}`;
        ringFg.style.strokeDashoffset = `${circumference * (1 - ratio)}`;
        ringFg.classList.toggle('is-expiring', remainingSecs <= 3);
    }
}

function updateQrDockControls() {
    if (refreshBtn) {
        refreshBtn.style.display = currentSession?.signed_qr ? 'none' : 'inline-flex';
    }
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

// Start session (manual geofence center & radius: 50m / 100m / 200m / Off)
startBtn.addEventListener('click', async () => {
    try {
        startBtn.disabled = true;
        startBtn.innerHTML = '<span class="spinner-border spinner-border-sm me-2" role="status"></span> Starting...';

        const effectiveStartRadius = GPS_VERIFICATION_ENABLED ? selectedRadius : 0;

        // A device center needs a fresh accurate fix. The configured campus anchor is an explicit alternative.
        if (effectiveStartRadius > 0 && selectedLocationSource === 'device') {
            startBtn.innerHTML = '<span class="spinner-border spinner-border-sm me-2" role="status"></span> Getting accurate location...';
            teacherLocation = await captureTeacherLocation(effectiveStartRadius);
        }

        if (effectiveStartRadius > 0 && selectedLocationSource === 'campus_anchor' && !CAMPUS_GPS_ANCHOR) {
            showTeacherToast('A campus GPS anchor is not configured. Ask an administrator to set and verify it first.', 'warning');
            return;
        }

        // When using the device as center, require a fresh accurate location.
        if (effectiveStartRadius > 0 && selectedLocationSource === 'device' && !teacherLocation) {
            showTeacherToast('A fresh, stable device location is required. Check location services, retry, or choose the campus anchor.', 'warning');
            renderStatusAlert(
                'qr-alert-warning',
                'bi-geo-alt-fill',
                '#f59e0b',
                'bi-exclamation-triangle',
                'Device Location Unavailable',
                ['Geofencing uses your device as the central reference location. Allow browser location permissions and retry, choose the configured campus anchor, or disable geofencing if your school permits it.']
            );
            renderLocationHUD();
            return;
        }

        const usingCampusAnchor = effectiveStartRadius > 0 && selectedLocationSource === 'campus_anchor';
        const lat = effectiveStartRadius > 0 && !usingCampusAnchor ? teacherLocation.latitude : null;
        const lng = effectiveStartRadius > 0 && !usingCampusAnchor ? teacherLocation.longitude : null;

        const bodyPayload = {
            subject_code: '{{ $subject->code }}',
            classroom_lat: lat,
            classroom_lng: lng,
            teacher_accuracy: effectiveStartRadius > 0 && !usingCampusAnchor ? teacherLocation.accuracy : null,
            teacher_location_timestamp_ms: effectiveStartRadius > 0 && !usingCampusAnchor ? teacherLocation.timestamp : null,
            location_source: usingCampusAnchor ? 'campus_anchor' : 'device',
            radius_meters: effectiveStartRadius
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

        if (data.success) {
            currentSession = data;
            selectedLocationSource = data.location_source || (usingCampusAnchor ? 'campus_anchor' : 'device');
            if (data.radius_meters !== undefined && data.radius_meters !== null) {
                selectedRadius = Number(data.radius_meters);
            } else {
                selectedRadius = effectiveStartRadius;
            }
            renderLocationHUD();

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
                    ? 'Live Attendance Monitor started with geofencing disabled.'
                    : 'Live Attendance Monitor started using the ' + (selectedLocationSource === 'campus_anchor' ? 'campus anchor' : 'device location') + ' (' + selectedRadius + 'm).');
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
    const btn = document.getElementById('soundToggleBtn');
    const icon = document.getElementById('soundIcon');
    const text = document.getElementById('soundText');
    const pIcon = document.getElementById('projectorSoundIcon');

    if (btn) {
        btn.classList.toggle('is-on', clockInSoundEnabled);
        btn.setAttribute('aria-pressed', clockInSoundEnabled ? 'true' : 'false');
    }

    if (clockInSoundEnabled) {
        if (icon) icon.className = 'bi bi-volume-up-fill';
        if (text) text.textContent = 'Chime On';
        if (pIcon) pIcon.className = 'bi bi-volume-up-fill me-1';
        showTeacherToast('Attendance audio chimes enabled', 'info');
        playClockInChime();
    } else {
        if (icon) icon.className = 'bi bi-volume-mute-fill';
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
        updateQrDockControls();
        showQRCode(data.scan_url);
        resetRefreshTimers(currentSession.ttl);
        updateGeneratorChip(data.generated_by || 'Teacher');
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
    closeProjectorMode();
    if (typeof abortTeacherLocationCapture === 'function') abortTeacherLocationCapture();

    currentSession = null;
    if (idleQrStage) idleQrStage.hidden = false;
    if (timelineDetails) timelineDetails.open = false;

    updateGeneratorChip('');
    renderLocationHUD();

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

    if (GPS_VERIFICATION_ENABLED && selectedRadius > 0 && selectedLocationSource === 'device') {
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
            const st = liveMonitor?.studentsById?.get(Number(studentId));
            const previewEl = document.getElementById('sessionTimelinePreview');
            if (previewEl && st) {
                const nowTime = new Date().toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' });
                previewEl.textContent = `${nowTime} · ${st.name} marked ${newStatus} · Manual override`;
            }
            liveMonitor?.fetchNow();
            updateSessionTimeline({ forcePreview: true });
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

// ── Restored Manual Teacher Geofence Controls (50m / 100m / 200m / Off) ─────
const TEACHER_PRECISE_ACCURACY_METERS = 50;
const TEACHER_MAX_LARGE_RADIUS_ACCURACY_METERS = 250;

function getMaxTeacherAccuracyForRadius(radius) {
    const r = Number(radius);
    if (!Number.isFinite(r) || r <= 50) {
        return TEACHER_PRECISE_ACCURACY_METERS;
    }
    return Math.min(TEACHER_MAX_LARGE_RADIUS_ACCURACY_METERS, Math.max(TEACHER_PRECISE_ACCURACY_METERS, Math.round(r * 0.75 * 10) / 10));
}

async function syncSessionClassroomLocation(sessionId, changes) {
    try {
        const payload = { session_id: sessionId, ...changes };

        const res = await fetch('{{ route("teacher.qr.update-location") }}', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'X-CSRF-TOKEN': getQrCsrfToken(),
                'Accept': 'application/json'
            },
            body: JSON.stringify(payload)
        });
        const data = await res.json().catch(() => ({}));
        if (!res.ok && !data.message) {
            data.message = res.status === 419
                ? 'Your session expired. Refresh the page and try again.'
                : (res.status === 429
                    ? 'Too many location updates. Please wait a moment and try again.'
                    : 'Unable to update the session location (' + res.status + ').');
        }
        if (data.success) {
            if (currentSession) {
                currentSession.classroom_lat = data.classroom_lat;
                currentSession.classroom_lng = data.classroom_lng;
                currentSession.location_source = data.location_source || 'device';
                currentSession.radius_meters = data.radius_meters;
            }
            selectedLocationSource = data.location_source || 'device';
            if (data.radius_meters !== undefined && data.radius_meters !== null) {
                selectedRadius = Number(data.radius_meters);
            }
            renderLocationHUD();
            return true;
        }
        showTeacherToast(data.message || 'Unable to update the session location.', 'warning');
    } catch (e) {
        console.warn('Failed to sync session location:', e);
        showTeacherToast('Unable to update the session location. Please retry.', 'warning');
    }
    return false;
}

function renderLocationHUD(state) {
    if (!locationStatus) return;

    const isAcquiring = state === 'acquiring';
    const usingCampusAnchor = selectedLocationSource === 'campus_anchor';
    const savedCenter = currentSession && currentSession.classroom_lat !== null && currentSession.classroom_lng !== null
        ? { latitude: Number(currentSession.classroom_lat), longitude: Number(currentSession.classroom_lng) }
        : null;
    const center = usingCampusAnchor ? CAMPUS_GPS_ANCHOR : (savedCenter || teacherLocation);
    const hasCoords = Boolean(center && Number.isFinite(center.latitude) && Number.isFinite(center.longitude));
    const radiusLabel = selectedRadius <= 0 ? 'Disabled' : selectedRadius + 'm';

    if (!GPS_VERIFICATION_ENABLED) {
        locationStatus.innerHTML = `
            <div class="lam-geo-card is-disabled">
                <div class="lam-geo-head">
                    <div class="lam-geo-title-wrap">
                        <span class="lam-geo-icon is-info"><i class="bi bi-geo-alt-fill" aria-hidden="true"></i></span>
                        <span class="lam-geo-title">Geofence: Disabled by Administrator</span>
                    </div>
                </div>
                <div class="lam-geo-foot">
                    <div class="lam-geo-meta">
                        GPS geofencing is turned off in school settings. You can start and run this attendance session without device location capture.
                    </div>
                </div>
            </div>
        `;
        return;
    }

    const iconClass = isAcquiring
        ? 'is-acquiring'
        : (selectedRadius <= 0 ? 'is-off' : (hasCoords ? 'is-active' : 'is-warn'));

    const statusTitle = isAcquiring
        ? 'Getting accurate device location...'
        : (selectedRadius <= 0
            ? 'Geofence: Disabled'
            : (hasCoords
                ? (usingCampusAnchor ? 'Campus Anchor Geofence: Active (' : 'Teacher Device Geofence: Active (') + radiusLabel + ')'
                : (CAMPUS_GPS_ANCHOR ? 'Choose a location center' : 'Teacher Device Geofence: Location Needed')));

    const metaCopy = isAcquiring
        ? '<span>Detecting device coordinates... You can also switch to the configured campus anchor or adjust radius now.</span>'
        : (hasCoords
            ? `<span><strong>${usingCampusAnchor ? 'Configured campus anchor' : (savedCenter ? 'Saved session center' : 'Device preview')}:</strong> <span class="lam-mono">${center.latitude.toFixed(6)}, ${center.longitude.toFixed(6)}</span>${!usingCampusAnchor && !savedCenter && teacherLocation ? ' <span class="lam-mono">(±' + Math.round(teacherLocation.accuracy) + 'm)</span>' : ''} &mdash; ${usingCampusAnchor ? 'Students are checked against the admin-configured campus point.' : (savedCenter ? 'This center stays fixed until you update it.' : 'A new reading is required when starting the session.')}</span>`
            : (selectedRadius <= 0
                ? '<span>Students anywhere (home/remote/labs) can record attendance without location restrictions.</span>'
                : `<span><i class="bi bi-exclamation-triangle-fill lam-geo-warn-ico" aria-hidden="true"></i> ${escapeHtml(teacherLocationIssue || 'Device location not detected. Allow browser location access or select the configured campus anchor.')}</span>`));

    const radiusPresets = [50, 100, 200];
    if (selectedRadius > 0 && !radiusPresets.includes(selectedRadius)) {
        radiusPresets.push(selectedRadius);
        radiusPresets.sort((a, b) => a - b);
    }

    const presetButtonsHtml = radiusPresets.map((r) => `
        <button type="button"
                class="lam-geo-seg-btn ${selectedRadius === r ? 'is-active' : ''}"
                data-geo-radius="${r}"
                aria-pressed="${selectedRadius === r ? 'true' : 'false'}">${r}m</button>
    `).join('');

    locationStatus.innerHTML = `
        <div class="lam-geo-card">
            <div class="lam-geo-head">
                <div class="lam-geo-title-wrap">
                    ${isAcquiring
                        ? '<span class="lam-geo-icon is-acquiring"><span class="spinner-border spinner-border-sm" role="status" aria-hidden="true"></span></span>'
                        : `<span class="lam-geo-icon ${iconClass}"><i class="bi bi-geo-alt-fill" aria-hidden="true"></i></span>`}
                    <span class="lam-geo-title">${statusTitle}</span>
                </div>
                <div class="lam-geo-actions">
                    ${CAMPUS_GPS_ANCHOR ? `<button type="button" class="lam-geo-btn is-info" data-geo-action="toggle-source">
                        <i class="bi bi-geo-alt" aria-hidden="true"></i>
                        <span>${usingCampusAnchor ? 'Use Device GPS' : 'Use Campus Anchor'}</span>
                    </button>` : ''}
                    <button type="button" class="lam-geo-btn is-accent" data-geo-action="recalibrate" ${usingCampusAnchor ? 'disabled title="Campus anchor selected"' : ''}>
                        <i class="bi bi-arrow-repeat" aria-hidden="true"></i>
                        <span>${currentSession ? 'Refresh/Update Location' : 'Retry Device GPS'}</span>
                    </button>
                    <button type="button" class="lam-geo-btn ${selectedRadius <= 0 ? 'is-enable' : ''}" data-geo-action="toggle-disable">
                        <i class="bi bi-slash-circle" aria-hidden="true"></i>
                        <span>${selectedRadius <= 0 ? 'Enable Geofence' : 'Disable Geofence'}</span>
                    </button>
                </div>
            </div>

            <div class="lam-geo-foot">
                <div class="lam-geo-meta">${metaCopy}</div>
                <div class="lam-geo-radius-wrap">
                    <span class="lam-geo-radius-label">Radius:</span>
                    <div class="lam-geo-seg" role="group" aria-label="Geofence radius">
                        ${presetButtonsHtml}
                        <button type="button"
                                class="lam-geo-seg-btn is-off-btn ${selectedRadius <= 0 ? 'is-active-off' : ''}"
                                data-geo-radius="0"
                                aria-pressed="${selectedRadius <= 0 ? 'true' : 'false'}">Off</button>
                    </div>
                </div>
            </div>
        </div>
    `;
}

locationStatus?.addEventListener('click', (event) => {
    const actionBtn = event.target.closest('[data-geo-action]');
    if (actionBtn) {
        const action = actionBtn.getAttribute('data-geo-action');
        if (action === 'toggle-source') toggleLocationSource();
        else if (action === 'recalibrate') recalibrateLocation();
        else if (action === 'toggle-disable') toggleGeofenceDisable();
        return;
    }

    const radiusBtn = event.target.closest('[data-geo-radius]');
    if (radiusBtn) {
        const radius = Number(radiusBtn.getAttribute('data-geo-radius'));
        if (Number.isFinite(radius)) {
            setSessionRadius(radius);
        }
    }
});

async function recalibrateLocation() {
    if (selectedLocationSource === 'campus_anchor') {
        if (!CAMPUS_GPS_ANCHOR) {
            showTeacherToast('A campus GPS anchor is not configured. Ask an administrator to set it first.', 'warning');
            return false;
        }
        if (currentSession && currentSession.session_id) {
            const updated = await syncSessionClassroomLocation(currentSession.session_id, { location_source: 'campus_anchor' });
            if (updated) showTeacherToast('Session center updated to the configured campus anchor.', 'success');
            return updated;
        } else {
            renderLocationHUD();
            return true;
        }
    }
    const targetRadius = selectedRadius > 0 ? selectedRadius : DEFAULT_GPS_RADIUS;
    const freshLocation = await captureTeacherLocation(targetRadius);
    if (!freshLocation) {
        showTeacherToast(teacherLocationIssue || 'Unable to get an accurate device location. Please retry.', 'warning');
        return false;
    }
    if (currentSession && currentSession.session_id) {
        const updated = await syncSessionClassroomLocation(currentSession.session_id, {
            classroom_lat: freshLocation.latitude,
            classroom_lng: freshLocation.longitude,
            teacher_accuracy: freshLocation.accuracy,
            teacher_location_timestamp_ms: freshLocation.timestamp,
            location_source: 'device'
        });
        if (updated) showTeacherToast('Session center updated to this device’s current location.', 'success');
        return updated;
    } else {
        showTeacherToast('Device location ready. Starting a session will take another fresh reading.', 'success');
        return true;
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

async function toggleLocationSource() {
    if (!CAMPUS_GPS_ANCHOR) {
        showTeacherToast('A campus GPS anchor is not configured. Ask an administrator to set it first.', 'warning');
        return;
    }
    abortTeacherLocationCapture();
    const previousSource = selectedLocationSource;
    selectedLocationSource = selectedLocationSource === 'campus_anchor' ? 'device' : 'campus_anchor';
    renderLocationHUD();
    if (currentSession && currentSession.session_id) {
        const ok = await recalibrateLocation();
        if (!ok) {
            selectedLocationSource = previousSource;
            renderLocationHUD();
        }
    } else if (selectedLocationSource === 'device' && selectedRadius > 0) {
        captureTeacherLocation(selectedRadius);
    }
}

async function setSessionRadius(radius) {
    if (radius <= 0) abortTeacherLocationCapture();
    if (currentSession && currentSession.session_id) {
        const payload = { radius_meters: radius };
        if (radius > 0 && (currentSession.classroom_lat === null || currentSession.classroom_lng === null)) {
            if (selectedLocationSource === 'campus_anchor' && CAMPUS_GPS_ANCHOR) {
                payload.location_source = 'campus_anchor';
            } else {
                const freshLocation = await captureTeacherLocation(radius);
                if (!freshLocation) {
                    showTeacherToast('Update the device location or select the campus anchor before enabling the geofence.', 'warning');
                    renderLocationHUD();
                    return;
                }
                payload.classroom_lat = freshLocation.latitude;
                payload.classroom_lng = freshLocation.longitude;
                payload.teacher_accuracy = freshLocation.accuracy;
                payload.teacher_location_timestamp_ms = freshLocation.timestamp;
                payload.location_source = 'device';
            }
        }
        if (!await syncSessionClassroomLocation(currentSession.session_id, payload)) return;
        showTeacherToast('Geofence radius set to ' + (radius <= 0 ? 'Disabled' : radius + 'm'), 'success');
        return;
    }

    selectedRadius = radius;
    const maxAllowedAcc = getMaxTeacherAccuracyForRadius(radius);
    if (radius > 0 && selectedLocationSource === 'device') {
        if (teacherLocation && Number.isFinite(teacherLocation.accuracy) && teacherLocation.accuracy > maxAllowedAcc) {
            teacherLocation = null;
            captureTeacherLocation(radius);
            return;
        }
        if (!teacherLocation) {
            captureTeacherLocation(radius);
            return;
        }
    }
    renderLocationHUD();
}

function toggleGeofenceDisable() {
    if (selectedRadius <= 0) {
        setSessionRadius(DEFAULT_GPS_RADIUS);
    } else {
        setSessionRadius(0);
    }
}

window.recalibrateLocation = recalibrateLocation;
window.toggleLocationSource = toggleLocationSource;
window.setSessionRadius = setSessionRadius;
window.toggleGeofenceDisable = toggleGeofenceDisable;

function captureStandardWifiFallback(signal, maxAcceptableAccuracy) {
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
                    if (!sample || sample.acc > maxAcceptableAccuracy) {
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

function captureTeacherLocation(targetRadius = selectedRadius) {
    if (!navigator.geolocation || !window.GpsSampler) {
        teacherLocation = null;
        teacherLocationIssue = 'Location services are unavailable in this browser. Use HTTPS and enable device location.';
        renderLocationHUD();
        return Promise.resolve(null);
    }

    abortTeacherLocationCapture();
    const controller = typeof AbortController === 'function' ? new AbortController() : null;
    teacherGeoAbortController = controller;
    const requestSerial = locationRequestSerial;
    const effectiveRadius = Number(targetRadius) > 0 ? Number(targetRadius) : DEFAULT_GPS_RADIUS;
    const maxAcceptableAccuracy = getMaxTeacherAccuracyForRadius(effectiveRadius);

    teacherLocation = null;
    teacherLocationIssue = '';
    renderLocationHUD('acquiring');

    return window.GpsSampler.capturePosition({
        signal: controller ? controller.signal : undefined,
        timeoutMs: 12000,
        settleMs: 3000,
        targetAccuracy: 15,
        singleImmediateAccuracy: 20,
        maxAcceptableAccuracy,
        minClusterSamples: 2,
        allowSingleFallback: true,
        requireClusterIfDisagreeing: effectiveRadius <= 50,
        maxSamples: 5,
    }).then(async (result) => {
        if (requestSerial !== locationRequestSerial || result.reason === 'aborted') return null;

        if (result.ok && result.fix && Number.isFinite(result.fix.acc) && result.fix.acc <= maxAcceptableAccuracy) {
            teacherLocation = {
                latitude: result.fix.lat,
                longitude: result.fix.lng,
                accuracy: result.fix.acc,
                timestamp: result.fix.timestamp,
            };
        } else if (effectiveRadius > 50 && result.reason !== 'permission_denied') {
            const wifiFix = await captureStandardWifiFallback(controller ? controller.signal : undefined, maxAcceptableAccuracy);
            if (requestSerial !== locationRequestSerial) return null;
            if (wifiFix) {
                teacherLocation = wifiFix;
            }
        }

        if (!teacherLocation) {
            teacherLocationIssue = result.reason === 'permission_denied'
                ? 'Location permission denied. Allow location access in your browser and retry.'
                : (result.reason === 'unstable'
                    ? 'Device GPS readings did not agree closely enough. Hold steady near a window or use the campus anchor.'
                    : (Number.isFinite(result.bestRawAccuracy)
                        ? `Device location is weak or unstable (best accuracy ±${Math.round(result.bestRawAccuracy)}m; max ±${Math.round(maxAcceptableAccuracy)}m for ${effectiveRadius}m radius). Keep Wi-Fi enabled, move near a window, or adjust radius.`
                        : 'Could not get a fresh device location. Check browser permission and device location, then retry.'));
        }

        if (teacherGeoAbortController === controller) teacherGeoAbortController = null;
        renderLocationHUD();
        return teacherLocation;
    });
}

// Keyboard shortcuts: 'Q', 'F', or 'P' to show QR code fullscreen, 'Escape' to close
document.addEventListener('keydown', (e) => {
    if (e.key === 'Escape') {
        closeProjectorMode();
        return;
    }
    const tag = document.activeElement?.tagName;
    if (tag === 'INPUT' || tag === 'TEXTAREA' || tag === 'SELECT' || e.ctrlKey || e.metaKey || e.altKey) return;
    if ((e.key === 'q' || e.key === 'Q' || e.key === 'f' || e.key === 'F' || e.key === 'p' || e.key === 'P') && currentSession) {
        e.preventDefault();
        openProjectorMode();
    }
});
</script>
@endsection
