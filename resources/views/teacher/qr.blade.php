@extends('layouts.app')
@section('page-title', 'Live QR Attendance - ' . $subject->name)

@push('styles')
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

.main-card-header h4 {
    margin-bottom: 4px;
    font-weight: 750;
    color: var(--tf-text);
    letter-spacing: -0.02em;
}

.qr-container {
    min-height: 360px;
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

.qr-container.active {
    background: var(--tf-surface-2);
    border: 2px solid var(--tf-rose);
    box-shadow: 0 0 32px rgba(78, 28, 40, 0.28);
}

.qr-container img {
    border-radius: 16px;
    box-shadow: 0 14px 32px rgba(0, 0, 0, 0.42);
    border: 4px solid #ffffff;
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

.session-timer {
    background: var(--tf-surface-2) !important;
    color: var(--tf-text) !important;
    border: 1px solid var(--tf-border) !important;
    border-radius: 14px !important;
    padding: 12px 18px !important;
    font-weight: 700 !important;
}

.timer-display {
    font-family: var(--tf-font-mono) !important;
    font-size: 1.25rem !important;
    color: var(--tf-rose);
}

.stats-card {
    background: var(--tf-surface);
    border: 1px solid var(--tf-border);
    border-radius: 18px;
    box-shadow: var(--tf-shadow-card);
    overflow: hidden;
}

.stats-header {
    background: var(--tf-surface-2);
    color: var(--tf-text);
    padding: 14px 18px;
    display: flex;
    justify-content: space-between;
    align-items: center;
    border-bottom: 1px solid var(--tf-border);
}

.stats-header h5 {
    margin: 0;
    font-weight: 700;
    font-size: 0.95rem;
    color: var(--tf-text);
}

.live-indicator {
    display: inline-flex;
    align-items: center;
    gap: 7px;
    background: var(--tf-emerald-bg);
    border: 1px solid var(--tf-emerald-border);
    padding: 3px 10px;
    border-radius: 999px;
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

.stats-grid-4 {
    display: grid;
    grid-template-columns: repeat(4, 1fr);
    gap: 8px;
    padding: 14px;
}

@media (max-width: 991px) {
    .stats-grid-4 { grid-template-columns: repeat(2, 1fr); }
}

.stat-item {
    text-align: center;
    padding: 10px 8px;
    background: var(--tf-surface-2);
    border-radius: 12px;
    border: 1px solid var(--tf-border);
}

.stat-number {
    font-family: var(--tf-font-mono);
    font-size: 1.4rem;
    font-weight: 750;
    margin-bottom: 2px;
    color: var(--tf-text);
    line-height: 1.2;
}

.stat-label {
    font-size: 0.68rem;
    font-weight: 700;
    color: var(--tf-text-muted);
    text-transform: uppercase;
    letter-spacing: 0.05em;
}

.roster-filter-pills {
    display: flex;
    gap: 6px;
    padding: 10px 14px;
    border-bottom: 1px solid var(--tf-border);
    overflow-x: auto;
}

.roster-pill {
    background: var(--tf-surface-2);
    border: 1px solid var(--tf-border);
    color: var(--tf-text-secondary);
    padding: 5px 12px;
    border-radius: 999px;
    font-size: 0.74rem;
    font-weight: 600;
    cursor: pointer;
    white-space: nowrap;
}

.roster-pill:hover {
    color: var(--tf-text);
    border-color: var(--tf-border-strong);
}

.roster-pill.active {
    background: var(--tf-brand-pill-bg);
    color: var(--tf-text);
    border-color: var(--tf-brand-pill-border);
}

.clockin-item {
    display: flex;
    align-items: center;
    gap: 12px;
    padding: 10px 14px;
    background: var(--tf-surface-2);
    border: 1px solid var(--tf-border);
    border-radius: 12px;
    margin-bottom: 8px;
    transition: border-color 160ms ease, background-color 160ms ease;
}

.clockin-item:hover { border-color: var(--tf-brand-pill-border); }

.clockin-item.just-arrived {
    animation: highlightArrival 2.5s ease-out;
    border-color: var(--tf-emerald-border);
}

@keyframes highlightArrival {
    0% { background: var(--tf-emerald-bg); }
    100% { background: var(--tf-surface-2); }
}

.avatar-circle {
    width: 36px;
    height: 36px;
    background: var(--tf-brand-pill-bg);
    color: var(--tf-rose);
    border-radius: 10px;
    display: flex;
    align-items: center;
    justify-content: center;
    font-weight: 700;
    font-size: 0.78rem;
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
.status-absent { background: var(--tf-danger-bg); color: var(--tf-danger); border: 1px solid var(--tf-danger-border); }
.status-missing { background: var(--tf-surface); color: var(--tf-text-muted); border: 1px solid var(--tf-border); }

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
    #mainSection,
    #qrLiveSidebar {
        width: 100% !important;
        min-width: 0 !important;
        flex-shrink: 1 !important;
    }
    #qrCodeContainer {
        min-height: 290px !important;
        padding: 16px !important;
    }
    #qrMainCardBody {
        min-height: 0 !important;
        padding: 1.25rem 0.9rem !important;
    }
}
</style>
@endpush

@section('content')

<div class="container-fluid ent-fade-up px-0 px-sm-2">
    <div class="row mx-0" style="display: flex; gap: 20px; flex-wrap: wrap;">
        <!-- Main QR Section -->
        <div style="flex: 1; min-width: 0;" id="mainSection">
            <div class="main-card">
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
                            <!-- Sound Toggle Button -->
                            <button type="button" id="soundToggleBtn" class="btn modern-btn secondary" onclick="toggleClockInSound()" title="Toggle clock-in audio chimes" style="padding: 10px 14px !important;">
                                <i class="bi bi-volume-up-fill me-1" id="soundIcon"></i>
                                <span class="d-none d-sm-inline" id="soundText">Chime On</span>
                            </button>
                            <!-- Copy Link Button -->
                            <button type="button" id="copyLinkBtn" class="btn modern-btn secondary" style="display: none; padding: 10px 16px !important;" onclick="copyScanLink()">
                                <i class="bi bi-link-45deg me-1"></i> Copy Link
                            </button>
                            <!-- Projector Mode Fullscreen Button -->
                            <button type="button" id="projectorBtn" class="btn modern-btn" style="display: none; padding: 10px 18px !important; background: linear-gradient(135deg, #d97706, #b45309) !important; color: white !important;" onclick="openProjectorMode()">
                                <i class="bi bi-display me-1"></i> Projector Mode
                            </button>
                            <!-- Back to Subjects -->
                            <a href="{{ route('teacher.subjects') }}" class="btn modern-btn secondary" style="padding: 10px 16px !important;">
                                <i class="bi bi-arrow-left me-1"></i> Subjects
                            </a>
                        </div>
                    </div>
                </div>

                <div class="card-body text-center" id="qrMainCardBody" style="min-height: 360px; padding: 2rem 1.25rem;">
                    
                    <!-- QR Code Display Area -->
                    <div id="qrCodeContainer" class="qr-container" style="margin: 1rem auto; max-width: 600px; min-height: 340px; padding: 20px;">
                        <div style="color: var(--tf-text-secondary);">
                            <i class="bi bi-qr-code" style="font-size: 4.25rem; opacity: 0.45; margin-bottom: 1rem; color: var(--tf-rose); display: block;" aria-hidden="true"></i>
                            <h2 style="color: var(--tf-text); font-weight: 700; margin-bottom: 6px; font-size: 1.2rem;">Click "Start Session" to generate QR code</h2>
                            <p style="color: var(--tf-text-secondary); margin: 0; font-size: 0.92rem;">Students will scan this code to mark attendance</p>
                        </div>
                    </div>

                    <!-- Attendance Code Display Box (QR or Code) -->
                    <div id="attendanceCodeSection" style="display: none; background: rgba(0, 0, 0, 0.45); border: 1.5px solid rgba(207, 164, 111, 0.35); border-radius: 20px; padding: 18px 24px; max-width: 480px; margin: 1.5rem auto 0; box-shadow: 0 10px 30px rgba(0,0,0,0.5);">
                        <div style="font-size: 0.76rem; font-weight: 800; color: #b39b82; text-transform: uppercase; letter-spacing: 1.5px; margin-bottom: 6px;">
                            <i class="bi bi-key-fill text-warning me-1"></i> Class Attendance Code
                        </div>
                        <div class="d-flex align-items-center justify-content-center gap-3">
                            <div id="displaySessionCode" style="font-size: 2.6rem; font-weight: 900; letter-spacing: 6px; color: #ffd700; font-family: monospace; text-shadow: 0 2px 14px rgba(255,215,0,0.4);">
                                ------
                            </div>
                            <button type="button" class="btn btn-sm" onclick="copySessionCode()" style="background: rgba(207,164,111,0.15); color: #f3e7cd; border: 1px solid rgba(207,164,111,0.3); border-radius: 10px; padding: 6px 12px; font-weight: 700;" title="Copy Code">
                                <i class="bi bi-copy me-1"></i> Copy
                            </button>
                        </div>
                        <div style="font-size: 0.82rem; color: #b39b82; margin-top: 6px;">
                            Students can scan the QR code <strong>OR</strong> type this 6-digit code on their dashboard
                        </div>
                    </div>
                    
                    <!-- QR Refresh Countdown -->
                    <div id="qrRefreshCountdown" style="display: none; text-align: center; margin: 1.5rem auto;">
                        <div style="font-size: 3.2rem; font-weight: 800; font-family: monospace; color: #cfa46f; line-height: 1; text-shadow: 0 4px 12px rgba(0,0,0,0.4);">
                            <span id="refreshCountdownText">15s</span>
                        </div>
                        <div class="progress" style="height: 6px; border-radius: 3px; max-width: 220px; margin: 10px auto; background: rgba(255,255,255,0.08); overflow: hidden;">
                            <div id="qrProgressIndicator" class="progress-bar" style="width: 100%; background: linear-gradient(90deg, #cfa46f, #e5be8a); transition: width 1s linear;"></div>
                        </div>
                        <small style="color: #b39b82; text-transform: uppercase; letter-spacing: 1px; font-weight: 600; font-size: 0.75rem;">Regenerating Code & QR In</small>
                    </div>
                    
                    <!-- Session Timer -->
                    <div id="sessionTimer" class="session-timer" style="display: none; margin: 1.5rem auto; max-width: 350px;">
                        <div class="d-flex align-items-center justify-content-center gap-3">
                            <i class="bi bi-clock-fill" style="font-size: 1.2rem; color: #f59e0b;"></i>
                            <span>Session ends in: <span id="timeRemaining" class="timer-display">--:--</span></span>
                        </div>
                    </div>
                    
                    <!-- Action Buttons -->
                    <div class="mt-4 d-flex flex-wrap justify-content-center gap-3">
                        <button id="startBtn" class="btn modern-btn btn-lg">
                            <i class="bi bi-play-fill me-2"></i> Start Session
                        </button>
                        <button id="refreshBtn" class="btn modern-btn warning" style="display: none;">
                            <i class="bi bi-arrow-clockwise me-2"></i> Refresh QR
                        </button>
                        <button id="emergencyQrBtn" class="btn modern-btn secondary" style="display:none;">
                            <i class="bi bi-shield-check me-2"></i> Emergency Teacher QR
                        </button>
                        <button id="extendSessionBtn" class="btn modern-btn secondary" style="display:none;">
                            <i class="bi bi-clock-history me-2"></i> Extend 10 min
                        </button>
                        <button id="stopBtn" class="btn modern-btn danger" style="display: none;">
                            <i class="bi bi-stop-fill me-2"></i> Stop Session
                        </button>
                    </div>
                    
                    <div id="statusMessages" class="mt-3" style="max-width: 600px; margin-left: auto; margin-right: auto;"></div>
                </div>
            </div>
        </div>
        
        <!-- Live Statistics & Roster Sidebar -->
        <div id="qrLiveSidebar" style="display: none; width: 370px; flex-shrink: 0; min-width: 320px;">
            <!-- Real-time Stats Card -->
            <div class="stats-card mb-4">
                <div class="stats-header">
                    <h5><i class="bi bi-bar-chart-fill me-2" style="color: #cfa46f;"></i>Live Statistics</h5>
                    <div class="live-indicator" id="liveStatusBadge">
                        <span class="live-dot"></span>
                        <small style="color: #4ade80; font-weight: 700; font-size: 0.75rem;">LIVE</small>
                    </div>
                </div>
                <div class="stats-grid-4">
                    <div class="stat-item">
                        <div class="stat-number" id="totalStudents">0</div>
                        <div class="stat-label">Enrolled</div>
                    </div>
                    <div class="stat-item">
                        <div class="stat-number" style="color: #4ade80;" id="clockedIn">0</div>
                        <div class="stat-label">Present</div>
                    </div>
                    <div class="stat-item">
                        <div class="stat-number" style="color: #fbbf24;" id="lateCount">0</div>
                        <div class="stat-label">Late</div>
                    </div>
                    <div class="stat-item">
                        <div class="stat-number" style="color: #f87171;" id="absentCount">0</div>
                        <div class="stat-label">Unmarked</div>
                    </div>
                </div>
                <div class="px-4 pb-3">
                    <div class="d-flex justify-content-between align-items-center mb-1">
                        <span style="font-size: 0.72rem; color: #b39b82; font-weight: 700; text-transform: uppercase;">Attendance Rate</span>
                        <span id="progressPercent" style="font-size: 0.8rem; font-weight: 800; color: #cfa46f;">0%</span>
                    </div>
                    <div class="progress" style="height: 8px; border-radius: 10px; background: rgba(255,255,255,0.08);">
                        <div id="progressBar" class="progress-bar progress-bar-striped progress-bar-animated" 
                             style="width: 0%; background: linear-gradient(135deg, #cfa46f, #b88a44); border-radius: 10px; transition: width 0.4s ease;"></div>
                    </div>
                </div>
            </div>
            
            <!-- Live Clock-ins Feed -->
            <div class="stats-card">
                <div class="stats-header">
                    <h5><i class="bi bi-people-fill me-2" style="color: #cfa46f;"></i>Class Roster</h5>
                    <small id="rosterCountBadge" style="color: #cfa46f; font-weight: 700; font-size: 0.75rem;">0 Checked In</small>
                </div>

                <!-- Filter Pills: All, Present, Late, Outside, Escaped, Missing -->
                <div class="roster-filter-pills" style="display: flex; flex-wrap: wrap; gap: 5px; padding: 0.75rem 1.25rem 0;">
                    <button type="button" class="roster-pill active" onclick="setRosterFilter('all', this)">All</button>
                    <button type="button" class="roster-pill" onclick="setRosterFilter('present', this)">Present (<span id="countPillPresent">0</span>)</button>
                    <button type="button" class="roster-pill" onclick="setRosterFilter('late', this)">Late (<span id="countPillLate">0</span>)</button>
                    <button type="button" class="roster-pill" onclick="setRosterFilter('outside', this)" style="border-color: rgba(245,158,11,0.4);"><i class="bi bi-exclamation-triangle-fill text-warning me-1"></i>Outside (<span id="countPillOutside">0</span>)</button>
                    <button type="button" class="roster-pill" onclick="setRosterFilter('escaped', this)" style="border-color: rgba(239,68,68,0.4);"><i class="bi bi-person-x-fill text-danger me-1"></i>Escaped (<span id="countPillEscaped">0</span>)</button>
                    <button type="button" class="roster-pill" onclick="setRosterFilter('missing', this)">Unmarked (<span id="countPillMissing">0</span>)</button>
                </div>

                <div style="padding: 0.85rem 1.25rem 0.5rem;">
                    <div class="input-group input-group-sm">
                        <span class="input-group-text" style="background: rgba(0,0,0,0.3); border-color: rgba(212,175,55,0.2); color: #cfa46f;"><i class="bi bi-search"></i></span>
                        <input type="text" id="rosterSearch" class="form-control" placeholder="Search student name or ID..." style="background: rgba(0,0,0,0.3); border-color: rgba(212,175,55,0.2); color: #f3e7cd;" oninput="filterClockins()">
                    </div>
                </div>

                <div style="max-height: 440px; overflow-y: auto; padding: 0.5rem 1.25rem 1.25rem;">
                    <div id="clockinsList">
                        <div class="text-center text-muted py-5">
                            <i class="bi bi-clock-history" style="font-size: 3.2rem; opacity: 0.3; color: #cfa46f;"></i>
                            <h6 class="mt-3" style="color: #f3e7cd;">Waiting for students...</h6>
                            <p class="small mb-0" style="color: #b39b82;">Clock-ins will appear here in real-time</p>
                        </div>
                    </div>
                </div>
            </div>
            <div class="stats-card mt-4">
                <details id="sessionTimelineDetails">
                    <summary class="stats-header" style="cursor:pointer;color:#f3e7cd;">
                        <strong><i class="bi bi-clock-history me-2" style="color:#cfa46f;"></i>Session Activity</strong>
                    </summary>
                    <div style="padding:0 1.25rem 1rem;">
                        <small id="sessionTimelineUpdated" style="color:#b39b82;">Open to load recent events.</small>
                        <ul id="sessionTimelineList" class="list-unstyled mt-2 mb-0" style="max-height:280px;overflow-y:auto;color:#f3e7cd;"></ul>
                    </div>
                </details>
            </div>
        </div>
    </div>
</div>

<!-- Projector Mode Fullscreen Overlay Modal -->
<div id="projectorModal" style="display: none; position: fixed; inset: 0; background: #0c0a09; z-index: 99999; flex-direction: column; align-items: center; justify-content: space-between; padding: 24px; text-align: center; color: white; overflow-y: auto;">
    <div style="width: 100%; display: flex; justify-content: space-between; align-items: center; max-width: 1100px;">
        <div class="text-start">
            <span class="badge" style="background: linear-gradient(135deg, var(--gold), #b88a44); color: #1a1a2e; font-size: 0.85rem; padding: 6px 16px; border-radius: 99px; font-weight: 800;">
                <i class="bi bi-broadcast me-1"></i> Live Attendance
            </span>
            <h3 style="font-size: 1.8rem; font-weight: 800; margin: 6px 0 0; color: #f3e7cd;">{{ $subject->name }}</h3>
            <div style="color: #b39b82; font-size: 0.95rem;">{{ $subject->code }} • Year {{ $subject->year_level }} • Section {{ $subject->section ?? 'Regular' }}</div>
        </div>
        <div style="display: flex; gap: 10px;">
            <button type="button" class="btn btn-outline-light rounded-pill px-3" onclick="toggleClockInSound()" title="Toggle Audio Chime">
                <i class="bi bi-volume-up-fill me-1" id="projectorSoundIcon"></i> Sound
            </button>
            <button type="button" class="btn btn-outline-light rounded-pill px-3" onclick="closeProjectorMode()">
                <i class="bi bi-x-lg me-1"></i> Exit Fullscreen
            </button>
        </div>
    </div>

    <div style="max-width: 700px; width: 100%; margin: auto; padding: 12px 0;">
        <!-- Large QR Display -->
        <div id="projectorQrWrapper" style="background: white; border-radius: 28px; padding: 22px; display: inline-block; box-shadow: 0 24px 64px rgba(0,0,0,0.8); margin-bottom: 16px;">
            <div id="projectorQrCode"></div>
        </div>

        <!-- Projector Big Attendance Code -->
        <div id="projectorCodeSection" style="background: rgba(255,255,255,0.06); border: 1.5px solid rgba(207,164,111,0.4); border-radius: 22px; padding: 14px 28px; max-width: 480px; margin: 0 auto 16px;">
            <div style="font-size: 0.82rem; text-transform: uppercase; font-weight: 800; color: #b39b82; letter-spacing: 1.5px; margin-bottom: 2px;">
                <i class="bi bi-key-fill text-warning me-1"></i> Attendance Code / PIN
            </div>
            <div id="projectorSessionCode" style="font-size: 3.4rem; font-weight: 900; letter-spacing: 8px; color: #ffd700; font-family: monospace; text-shadow: 0 0 24px rgba(255,215,0,0.5); line-height: 1.1;">
                ------
            </div>
            <div style="font-size: 0.8rem; color: #b39b82; margin-top: 4px;">
                Point mobile camera at QR or enter 6-digit code on your dashboard
            </div>
        </div>

        <!-- Metric badges -->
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

    <!-- Projector Recent Check-In Ticker -->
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
const notifiedCheckInIds = new Set();
let sharedAudioCtx = null;

let currentSession = @json($activeSessionPayload ?? null);
const CAMPUS_GPS_ANCHOR = @json($campusGpsAnchor);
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
let refreshInterval = null;
let clockinInterval = null;
let timerInterval = null;
let scheduleCheckInterval = null;
let refreshCountdownInterval = null;
let teacherLocation = null;
let teacherLocationIssue = '';
let locationRequestSerial = 0;
let refreshCountdownSeconds = 15;
const GPS_VERIFICATION_ENABLED = @json((bool) $gpsVerificationEnabled);
const DEFAULT_GPS_RADIUS = @json($defaultCampusRadius);
let selectedRadius = !GPS_VERIFICATION_ENABLED
    ? 0
    : (currentSession && currentSession.radius_meters !== null && currentSession.radius_meters !== undefined
        ? Number(currentSession.radius_meters)
        : DEFAULT_GPS_RADIUS);

// Audio & Roster State
let clockInSoundEnabled = true;
let cachedClockins = [];
let activeRosterFilter = 'all';
let knownClockedInIds = new Set();
let recentCheckInsQueue = [];

function escapeHtml(value) {
    return String(value ?? '').replace(/[&<>"']/g, character => ({
        '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#039;'
    })[character]);
}

const startBtn = document.getElementById('startBtn');
const refreshBtn = document.getElementById('refreshBtn');
const emergencyQrBtn = document.getElementById('emergencyQrBtn');
const extendSessionBtn = document.getElementById('extendSessionBtn');
const timelineDetails = document.getElementById('sessionTimelineDetails');
const timelineList = document.getElementById('sessionTimelineList');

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
            item.style.borderColor = 'rgba(207,164,111,.15)';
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
const stopBtn = document.getElementById('stopBtn');
const qrContainer = document.getElementById('qrCodeContainer');
const sidebar = document.getElementById('qrLiveSidebar');
const mainSection = document.getElementById('mainSection');

// Check schedule on page load or restore active session
document.addEventListener('DOMContentLoaded', () => {
    if (currentSession) {
        if (currentSession.radius_meters !== undefined && currentSession.radius_meters !== null) {
            selectedRadius = Number(currentSession.radius_meters);
        }
        showQRCode(currentSession.scan_url);
        updateUIForActiveSession();
        startIntervals();
    } else {
        checkScheduleStatus();
        scheduleCheckInterval = setInterval(() => {
            if (!document.hidden) checkScheduleStatus();
        }, 30000);
    }
    document.addEventListener('visibilitychange', () => {
        if (!document.hidden && currentSession) {
            updateClockIns();
        }
    });
    updateHeaderGeofenceBadge();
    if (!currentSession && GPS_VERIFICATION_ENABLED && DEFAULT_GPS_RADIUS > 0) {
        captureTeacherLocation();
    }
    subscribeToTeacherAttendanceUpdates();
});

// Cleanup intervals and any in-flight GPS capture when page unloads
window.addEventListener('beforeunload', () => {
    if (refreshInterval) clearInterval(refreshInterval);
    if (clockinInterval) clearInterval(clockinInterval);
    if (timerInterval) clearInterval(timerInterval);
    if (scheduleCheckInterval) clearInterval(scheduleCheckInterval);
    if (refreshCountdownInterval) clearInterval(refreshCountdownInterval);
    if (typeof abortTeacherLocationCapture === 'function') abortTeacherLocationCapture();
});
window.addEventListener('pagehide', () => {
    if (typeof abortTeacherLocationCapture === 'function') abortTeacherLocationCapture();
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

function renderStatusAlert(variantClass, iconClass, iconColor, titleIconClass, titleText, bodyLines) {
    const statusMessages = document.getElementById('statusMessages');
    if (!statusMessages) return;

    const alertBox = document.createElement('div');
    alertBox.className = `qr-alert ${variantClass}`;
    // A blocked start needs to show the reason until the teacher can take action.
    if (variantClass === 'qr-alert-success' || variantClass === 'qr-alert-info') {
        alertBox.setAttribute('data-alert-banner', '');
        alertBox.setAttribute('data-alert-transient', '');
        alertBox.setAttribute('role', 'status');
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
    alertBox.append(leadIcon, contentWrap);
    statusMessages.replaceChildren(alertBox);
}

function updateScheduleUI(scheduleData) {
    switch (scheduleData.status) {
        case 'too_early':
            startBtn.disabled = true;
            startBtn.className = 'btn modern-btn warning btn-lg';
            startBtn.innerHTML = '<i class="bi bi-clock me-2"></i> Too Early';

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
            startBtn.innerHTML = '<i class="bi bi-play-fill me-2"></i> Start Session';

            renderStatusAlert(
                'qr-alert-success',
                'bi-check-circle-fill',
                '#10b981',
                'bi-check2-circle',
                'Ready to Start Session',
                [scheduleData.message || 'Ready to generate attendance QR code for this subject.']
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

        // If a prefetched GPS reading crossed the 20s freshness window during request transit, retry once automatically with a brand-new reading.
        if (!data.success && response.status === 422 && geoPlan.radius > 0 && geoPlan.source === 'device' && /expired|stale|fresh/i.test(String(data.message || ''))) {
            startBtn.innerHTML = '<span class="spinner-border spinner-border-sm me-2" role="status"></span> Refreshing location...';
            geoPlan = await resolveAutomaticGeofence({ forceFresh: true });
            ({ response, data } = await sendStartRequest(geoPlan));
        }

        if (data.success) {
            currentSession = data;
            selectedLocationSource = data.location_source || geoPlan.source || 'device';
            if (data.radius_meters !== undefined && data.radius_meters !== null) {
                selectedRadius = Number(data.radius_meters);
            } else {
                selectedRadius = geoPlan.radius;
            }
            updateHeaderGeofenceBadge();
            knownClockedInIds.clear();
            notifiedCheckInIds.clear();
            recentCheckInsQueue = [];

            showQRCode(data.scan_url);
            updateUIForActiveSession();
            startIntervals();
            
            if (scheduleCheckInterval) {
                clearInterval(scheduleCheckInterval);
                scheduleCheckInterval = null;
            }
            
            document.getElementById('statusMessages').innerHTML = '';
            const startToastMsg = !GPS_VERIFICATION_ENABLED
                ? 'Attendance session started.'
                : (selectedRadius <= 0
                    ? 'Attendance session started (device GPS unavailable — geofence auto-paused).'
                    : (selectedLocationSource === 'campus_anchor'
                        ? `Attendance session started with automatic ${selectedRadius}m campus geofence.`
                        : `Attendance session started with automatic ${selectedRadius}m device geofence.`));
            showTeacherToast(startToastMsg, 'success');
        } else {
            renderStatusAlert('qr-alert-warning', 'bi-exclamation-triangle-fill', '#f59e0b', 'bi-exclamation-triangle', 'Cannot Start Session', [data.message || 'Unable to start session.']);
        }
    } catch (error) {
        console.error('Error:', error);
        renderStatusAlert('qr-alert-danger', 'bi-wifi-off', '#ef4444', 'bi-exclamation-octagon', 'Network Error', [error.message || 'Request failed.']);
    } finally {
        startBtn.disabled = false;
        startBtn.innerHTML = '<i class="bi bi-play-fill me-2"></i> Start Session';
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
        osc.frequency.setValueAtTime(587.33, ctx.currentTime); // D5
        osc.frequency.setValueAtTime(880, ctx.currentTime + 0.08); // A5
        gain.gain.setValueAtTime(0.14, ctx.currentTime);
        gain.gain.exponentialRampToValueAtTime(0.001, ctx.currentTime + 0.35);
        osc.start();
        osc.stop(ctx.currentTime + 0.35);
    } catch (e) {}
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
        } catch (e) {}
        renderStatusAlert('qr-alert-info', 'bi-clipboard', '#cfa46f', 'bi-clipboard-check', failTitle, [value]);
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
    if (!modal) return;
    modal.style.display = 'flex';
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

function updateUIForActiveSession() {
    startBtn.style.display = 'none';
    refreshBtn.style.display = currentSession?.signed_qr ? 'none' : 'inline-block';
    emergencyQrBtn.style.display = 'inline-block';
    extendSessionBtn.style.display = 'inline-block';
    stopBtn.style.display = 'inline-block';
    sidebar.style.display = 'block';
    document.getElementById('sessionTimer').style.display = 'block';
    document.getElementById('projectorBtn').style.display = 'inline-block';
    document.getElementById('copyLinkBtn').style.display = 'inline-block';

    if (currentSession && (currentSession.formatted_code || currentSession.session_code)) {
        const codeText = currentSession.formatted_code || currentSession.session_code;
        const codeBox = document.getElementById('displaySessionCode');
        if (codeBox) codeBox.textContent = codeText;
        const pCode = document.getElementById('projectorSessionCode');
        if (pCode) pCode.textContent = codeText;
        const codeSection = document.getElementById('attendanceCodeSection');
        if (codeSection) codeSection.style.display = 'block';
    } else {
        const codeSection = document.getElementById('attendanceCodeSection');
        if (codeSection) codeSection.style.display = 'none';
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
        progressIndicator.style.background = 'linear-gradient(90deg, #cfa46f, #e5be8a)';
        void progressIndicator.offsetWidth;
        progressIndicator.style.transition = 'width 1s linear';
    }

    if (refreshCountdownInterval) clearInterval(refreshCountdownInterval);
    refreshCountdownInterval = setInterval(() => {
        refreshCountdownSeconds--;
        if (refreshCountdownSeconds < 0) refreshCountdownSeconds = 0;

        const formatted = formatTtlCountdown(refreshCountdownSeconds);
        const pCd = document.getElementById('projectorCountdown');
        if (pCd) pCd.textContent = formatted;
        const cdEl = document.getElementById('refreshCountdownText');
        if (cdEl) cdEl.textContent = formatted;

        if (progressIndicator) {
            const percentage = Math.max(0, Math.min(100, (refreshCountdownSeconds / ttl) * 100));
            progressIndicator.style.width = percentage + '%';
            if (refreshCountdownSeconds <= 3) {
                progressIndicator.style.background = 'linear-gradient(90deg, #ef4444, #f59e0b)';
            } else {
                progressIndicator.style.background = 'linear-gradient(90deg, #cfa46f, #e5be8a)';
            }
        }

        if (refreshCountdownSeconds <= 0) {
            // Automatically regenerate QR code and attendance code every 15 seconds without full page reload
            performAutoRefresh(false);
        }
    }, 1000);
}

let isRefreshingQr = false;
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
    const originalHtml = refreshBtn.innerHTML;
    if (isManual) {
        refreshBtn.disabled = true;
        refreshBtn.innerHTML = '<span class="spinner-border spinner-border-sm me-2" role="status" aria-hidden="true"></span> Refreshing...';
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
                updateUIForActiveSession();
            }
            if (data.session_code) {
                currentSession.session_code = data.session_code;
                currentSession.formatted_code = data.formatted_code;
                const codeBox = document.getElementById('displaySessionCode');
                if (codeBox) {
                    codeBox.textContent = data.formatted_code || data.session_code;
                    codeBox.style.transition = 'transform 0.25s ease, color 0.25s ease';
                    codeBox.style.transform = 'scale(1.08)';
                    codeBox.style.color = '#ffffff';
                    setTimeout(() => {
                        codeBox.style.transform = 'scale(1)';
                        codeBox.style.color = '#ffd700';
                    }, 350);
                }
                const pCode = document.getElementById('projectorSessionCode');
                if (pCode) {
                    pCode.textContent = data.formatted_code || data.session_code;
                    pCode.style.transition = 'transform 0.25s ease, color 0.25s ease';
                    pCode.style.transform = 'scale(1.08)';
                    pCode.style.color = '#ffffff';
                    setTimeout(() => {
                        pCode.style.transform = 'scale(1)';
                        pCode.style.color = '#ffd700';
                    }, 350);
                }
            }
            showQRCode(data.scan_url);
            resetRefreshTimers(data.ttl || 15);
            if (isManual) {
                showTeacherToast('Attendance QR & Code refreshed successfully', 'success');
            }
        } else {
            const errorMsg = data.message || 'Unable to refresh QR code.';
            if (isManual) {
                showTeacherToast(errorMsg, 'warning');
            }
            if (data.session_expired || response.status === 404) {
                enterGracePeriod();
            } else {
                // Retry in 3 seconds on transient network failure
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
        if (isManual) {
            showTeacherToast('Network error while refreshing QR code', 'error');
        }
        resetRefreshTimers(3);
    } finally {
        isRefreshingQr = false;
        if (isManual) {
            refreshBtn.disabled = false;
            refreshBtn.innerHTML = originalHtml;
        }
    }
}

function startIntervals() {
    document.getElementById('qrRefreshCountdown').style.display = 'block';
    resetRefreshTimers();
    startSessionTimer(currentSession.session_end);
    updateClockIns();
    if (clockinInterval) clearInterval(clockinInterval);
    clockinInterval = setInterval(() => {
        if (!document.hidden) {
            updateClockIns();
        }
    }, 3000); // 3-second live polling loop (paused when tab is hidden)
}

// Manual Refresh QR button
refreshBtn.addEventListener('click', () => performAutoRefresh(true));

emergencyQrBtn.addEventListener('click', async () => {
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
        showQRCode(data.scan_url);
        updateUIForActiveSession();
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

extendSessionBtn.addEventListener('click', async () => {
    const sessionId = currentSession?.session_id || currentSession?.id;
    if (!sessionId) return;
    extendSessionBtn.disabled = true;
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
        extendSessionBtn.disabled = false;
    }
});

// Stop session (confirmed for manual taps, immediate for timer auto-close)
async function stopCurrentSession(options = {}) {
    const sessionId = currentSession?.session_id || currentSession?.id;
    if (!sessionId && !currentSession) {
        enterGracePeriod();
        return;
    }

    if (!options.skipConfirm && typeof window.tfConfirm === 'function') {
        const res = await window.tfConfirm({
            title: 'Stop Live Attendance Session',
            message: 'Students will no longer be able to scan the QR code or enter the attendance code. You can still make manual overrides afterward.',
            confirmText: 'Stop Session',
            tone: 'danger',
        });
        if (!res.confirmed) return;
    }

    const originalStopHtml = stopBtn.innerHTML;
    stopBtn.disabled = true;
    refreshBtn.disabled = true;
    stopBtn.innerHTML = '<span class="spinner-border spinner-border-sm me-2" role="status" aria-hidden="true"></span> Stopping...';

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
            showTeacherToast('Attendance session ended successfully', 'info');
        } else {
            showTeacherToast(data.message || 'Session closed with notices', 'info');
        }
        enterGracePeriod();
    } catch (error) {
        console.error('Error stopping session:', error);
        showTeacherToast('Session stopped. Attendance review active.', 'info');
        enterGracePeriod();
    } finally {
        stopBtn.disabled = false;
        stopBtn.innerHTML = originalStopHtml;
    }
}

stopBtn.addEventListener('click', () => stopCurrentSession({ skipConfirm: false }));

function enterGracePeriod() {
    if (refreshInterval) clearInterval(refreshInterval);
    if (clockinInterval) clearInterval(clockinInterval);
    if (timerInterval) clearInterval(timerInterval);
    if (refreshCountdownInterval) clearInterval(refreshCountdownInterval);

    if (currentSession) {
        currentSession.active = false;
    }
    if (typeof abortTeacherLocationCapture === 'function') abortTeacherLocationCapture();

    startBtn.style.display = 'none';
    refreshBtn.style.display = 'none';
    emergencyQrBtn.style.display = 'none';
    extendSessionBtn.style.display = 'none';
    stopBtn.style.display = 'none';
    document.getElementById('sessionTimer').style.display = 'none';
    document.getElementById('qrRefreshCountdown').style.display = 'none';
    document.getElementById('projectorBtn').style.display = 'none';
    document.getElementById('copyLinkBtn').style.display = 'none';
    const codeSection = document.getElementById('attendanceCodeSection');
    if (codeSection) codeSection.style.display = 'none';
    closeProjectorMode();
    
    qrContainer.classList.remove('active');
    qrContainer.innerHTML = `
        <div style="color: #b39b82; text-align: center; padding: 20px;">
            <i class="bi bi-clock-history" style="font-size: 4.5rem; opacity: 0.4; margin-bottom: 1rem; color: #cfa46f; display: block;"></i>
            <h5 style="color: #f3e7cd; font-weight: 800; font-size: 1.35rem;">Session Closed — Review Active</h5>
            <p style="color: #b39b82; font-size: 0.95rem; max-width: 440px; margin: 0 auto 20px;">Student scanning has ended. You can review the final attendance roster on the right or make manual adjustments.</p>
            <div class="d-flex justify-content-center gap-2 flex-wrap">
                <a href="{{ route('teacher.subjects') }}" class="btn modern-btn">Finish & Back to Subjects</a>
                <a href="{{ route('teacher.qr', $subject->code) }}" class="btn modern-btn secondary"><i class="bi bi-arrow-repeat me-1"></i> New Session</a>
            </div>
        </div>
    `;
    
    renderStatusAlert(
        'qr-alert-info',
        'bi-info-circle-fill',
        '#3b82f6',
        'bi-clock-history',
        'Session Completed',
        ['Attendance has been recorded. Manual overrides can still be made using the roster menu on the right.']
    );
}

function showQRCode(url) {
    qrContainer.innerHTML = `
        <div class="text-center" style="width: 100%; display: flex; flex-direction: column; align-items: center; justify-content: center;">
            <div style="background: #ffffff; padding: 14px; border-radius: 22px; box-shadow: 0 16px 48px rgba(0,0,0,0.5); display: inline-block;">
                <div id="localQrCanvas" style="display: flex; justify-content: center; align-items: center; min-width: 260px; min-height: 260px;"></div>
            </div>
            <p class="mt-3 mb-0" style="color: #f3e7cd; font-size: 1.05rem; font-weight: 700;">
                <i class="bi bi-phone me-1" style="color: #cfa46f;"></i> Point mobile camera at QR code to check in
            </p>
        </div>
    `;
    qrContainer.classList.add('active');

    const qrTarget = document.getElementById('localQrCanvas');
    if (qrTarget && typeof QRCode !== 'undefined') {
        const qrSize = Math.max(200, Math.min(300, Math.floor(window.innerWidth * 0.68)));
        qrTarget.style.minWidth = qrSize + 'px';
        qrTarget.style.minHeight = qrSize + 'px';
        new QRCode(qrTarget, {
            text: url,
            width: qrSize,
            height: qrSize,
            colorDark: "#000000",
            colorLight: "#ffffff",
            correctLevel: QRCode.CorrectLevel.M
        });
    }

    const projContainer = document.getElementById('projectorQrCode');
    if (projContainer) {
        const projSize = Math.max(220, Math.min(440, Math.floor(window.innerWidth * 0.68)));
        projContainer.innerHTML = `
            <div style="background: #ffffff; padding: 16px; border-radius: 24px; box-shadow: 0 20px 60px rgba(0,0,0,0.7); display: inline-block;">
                <div id="projQrCanvas" style="display: flex; justify-content: center; align-items: center; min-width: ${projSize}px; min-height: ${projSize}px;"></div>
            </div>
        `;
        const projTarget = document.getElementById('projQrCanvas');
        if (projTarget && typeof QRCode !== 'undefined') {
            new QRCode(projTarget, {
                text: url,
                width: projSize,
                height: projSize,
                colorDark: "#000000",
                colorLight: "#ffffff",
                correctLevel: QRCode.CorrectLevel.M
            });
        }
    }
}

function startSessionTimer(endTimeStr) {
    const timerDisplay = document.getElementById('timeRemaining');
    const projSessionRemaining = document.getElementById('projectorSessionRemaining');
    if (!timerDisplay) return;

    if (timerInterval) clearInterval(timerInterval);

    let targetTime;
    if (typeof endTimeStr === 'number' || (!isNaN(Number(endTimeStr)) && String(endTimeStr).trim() !== '')) {
        const num = Number(endTimeStr);
        targetTime = num < 1e11 ? num * 1000 : num;
    } else {
        targetTime = new Date(endTimeStr).getTime();
    }

    timerInterval = setInterval(() => {
        const now = new Date().getTime();
        const distance = targetTime - now;

        if (distance < 0) {
            clearInterval(timerInterval);
            timerDisplay.textContent = '00:00';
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

        timerDisplay.textContent = formatted;
        if (projSessionRemaining) projSessionRemaining.textContent = formatted;
    }, 1000);
}

function setRosterFilter(filter, el) {
    activeRosterFilter = filter;
    document.querySelectorAll('.roster-pill').forEach(pill => pill.classList.remove('active'));
    if (el) el.classList.add('active');
    renderClockinsList();
}

function filterClockins() {
    renderClockinsList();
}

function renderClockinsList() {
    const clockinsList = document.getElementById('clockinsList');
    if (!clockinsList) return;

    const query = (document.getElementById('rosterSearch')?.value || '').toLowerCase().trim();

    let items = cachedClockins;

    // Filter by tab pill
    if (activeRosterFilter === 'present') {
        items = items.filter(c => c.status === 'Present');
    } else if (activeRosterFilter === 'late') {
        items = items.filter(c => c.status === 'Late');
    } else if (activeRosterFilter === 'outside') {
        items = items.filter(c => c.status === 'Outside Area');
    } else if (activeRosterFilter === 'escaped') {
        items = items.filter(c => c.status === 'Escaped');
    } else if (activeRosterFilter === 'missing') {
        items = items.filter(c => c.status === 'Missing' || c.status === 'Absent');
    }

    // Filter by search query
    if (query) {
        items = items.filter(c => 
            (c.name && c.name.toLowerCase().includes(query)) || 
            (c.student_number && c.student_number.toLowerCase().includes(query)) ||
            (c.status && c.status.toLowerCase().includes(query))
        );
    }

    if (items.length === 0) {
        clockinsList.innerHTML = `
            <div class="text-center text-muted py-4">
                <i class="bi bi-search" style="font-size: 2.5rem; opacity: 0.3; color: #cfa46f;"></i>
                <h6 class="mt-2" style="color: #f3e7cd;">${query ? 'No matching students' : 'No students in this view'}</h6>
                <p class="small mb-0" style="color: #b39b82;">${query ? 'Try searching for another name or ID' : 'Waiting for students...'}</p>
            </div>
        `;
        return;
    }

    clockinsList.innerHTML = items.map(clockin => {
        const safeId = Number.parseInt(clockin.id, 10);
        const idAttr = Number.isFinite(safeId) ? safeId : 0;
        const justArrivedClass = knownClockedInIds.has(clockin.id) ? 'just-arrived' : '';
        const rawName = String(clockin.name || 'Student');
        const safeName = escapeHtml(rawName);
        const safeInitials = escapeHtml((rawName || 'ST').substring(0, 2).toUpperCase());
        const safeStudentNumber = escapeHtml(clockin.student_number || '');
        const safeDistance = clockin.distance ? escapeHtml(clockin.distance) : '';
        const safeTime = escapeHtml(clockin.time || '');
        const safeVoucher = escapeHtml(clockin.voucher_student_name || 'classmate');
        const safeEscapedAt = escapeHtml(clockin.escaped_at || clockin.outside_since || 'Active');
        const safeOutsideSince = escapeHtml(clockin.outside_since || clockin.last_verified || 'Warning');
        const safeLastVerified = escapeHtml(clockin.last_verified || '');

        let badgeHtml = '';
        if (clockin.status === 'Escaped') {
            badgeHtml = `<span class="status-badge" style="background: rgba(239,68,68,0.22); color: #f87171; border: 1px solid rgba(239,68,68,0.45); font-weight: 700;"><i class="bi bi-person-x-fill me-1"></i>Escaped</span>`;
        } else if (clockin.status === 'Outside Area') {
            badgeHtml = `<span class="status-badge" style="background: rgba(245,158,11,0.22); color: #fbbf24; border: 1px solid rgba(245,158,11,0.45); font-weight: 700;"><i class="bi bi-exclamation-diamond-fill me-1"></i>Outside ${safeDistance ? '(' + safeDistance + ')' : ''}</span>`;
        } else if (clockin.status === 'Present') {
            badgeHtml = `<span class="status-badge status-present"><i class="bi bi-check-circle-fill me-1"></i>Present</span>`;
        } else if (clockin.status === 'Late') {
            badgeHtml = `<span class="status-badge status-late"><i class="bi bi-clock-fill me-1"></i>Late</span>`;
        } else {
            badgeHtml = `<span class="status-badge status-missing">Unmarked</span>`;
        }

        let metaHtml = `<div style="font-size: 0.7rem; color: #b39b82; margin-top: 2px;">In: ${safeTime}</div>`;
        if (clockin.verification_channel === 'peer_biometric') {
            metaHtml = `<div style="font-size: 0.68rem; color: #cfa46f; font-weight: 700; margin-top: 2px;">Peer Biometric · Vouched by ${safeVoucher}</div>`;
        } else if (clockin.status === 'Escaped') {
            metaHtml = `<div style="font-size: 0.68rem; color: #f87171; font-weight: 600; margin-top: 2px;">Left area: ${safeEscapedAt}</div>`;
        } else if (clockin.status === 'Outside Area') {
            metaHtml = `<div style="font-size: 0.68rem; color: #fbbf24; font-weight: 600; margin-top: 2px;">Outside: ${safeOutsideSince}</div>`;
        } else if (clockin.last_verified && ['Present', 'Late'].includes(clockin.status)) {
            metaHtml = `<div style="font-size: 0.68rem; color: #94a3b8; margin-top: 2px;" title="Last presence check">Verified: ${safeLastVerified} ${safeDistance ? '(' + safeDistance + ')' : ''}</div>`;
        }

        return `
            <div class="clockin-item ${clockin.status === 'Missing' ? 'status-missing' : ''} ${justArrivedClass}" id="clockin-row-${idAttr}" style="${clockin.status === 'Escaped' ? 'border-left: 3px solid #ef4444;' : (clockin.status === 'Outside Area' ? 'border-left: 3px solid #f59e0b;' : '')}">
                <div class="clockin-avatar">
                    <div class="avatar-circle">${safeInitials}</div>
                </div>
                <div class="clockin-info flex-grow-1" style="min-width: 0;">
                    <div class="fw-bold" style="font-size: 0.88rem; color: #f3e7cd; white-space: nowrap; overflow: hidden; text-overflow: ellipsis;">${safeName}</div>
                    <div style="font-size: 0.74rem; font-family: monospace; color: #b39b82;">${safeStudentNumber}</div>
                </div>
                <div class="clockin-status text-end d-flex align-items-center gap-2">
                    <div style="text-align: right; min-width: 80px;">
                        ${badgeHtml}
                        ${metaHtml}
                    </div>
                    <div class="dropdown">
                        <button class="btn btn-sm" style="background:transparent; border:none; padding:4px; color: #b39b82;" data-bs-toggle="dropdown" aria-label="Status actions">
                            <i class="bi bi-three-dots-vertical"></i>
                        </button>
                        <ul class="dropdown-menu dropdown-menu-end shadow-sm" style="background: #1a1512; border: 1px solid rgba(212,175,55,0.25); font-size: 0.85rem; padding: 6px; border-radius: 12px;">
                            <li><a class="dropdown-item fw-bold text-success" href="#" onclick="overrideStatus(${idAttr}, 'Present', event)" style="border-radius: 8px; padding: 6px 12px;"><i class="bi bi-check-circle me-2"></i>Mark Present</a></li>
                            <li><a class="dropdown-item fw-bold text-warning" href="#" onclick="overrideStatus(${idAttr}, 'Late', event)" style="border-radius: 8px; padding: 6px 12px;"><i class="bi bi-clock me-2"></i>Mark Late</a></li>
                            <li><a class="dropdown-item fw-bold" href="#" onclick="overrideStatus(${idAttr}, 'Escaped', event)" style="border-radius: 8px; padding: 6px 12px; color: #f87171;"><i class="bi bi-person-x me-2"></i>Mark Escaped</a></li>
                            <li><a class="dropdown-item fw-bold text-danger" href="#" onclick="overrideStatus(${idAttr}, 'Absent', event)" style="border-radius: 8px; padding: 6px 12px;"><i class="bi bi-x-circle me-2"></i>Mark Absent</a></li>
                        </ul>
                    </div>
                </div>
            </div>
        `;
    }).join('');
}

function updateStatsCounters(stats) {
    if (!stats) return;

    const total = stats.total_students || 0;
    const present = stats.present !== undefined ? stats.present : (stats.clocked_in || 0);
    const late = stats.late || 0;
    const outsideArea = stats.outside_area || 0;
    const escaped = stats.escaped || 0;
    const clockedIn = stats.clocked_in || (present + late + escaped);
    const absent = stats.absent !== undefined ? stats.absent : Math.max(0, total - clockedIn);
    const progress = stats.progress || (total > 0 ? Math.round((clockedIn / total) * 100) : 0);

    const totalEl = document.getElementById('totalStudents');
    const clockedInEl = document.getElementById('clockedIn');
    const lateEl = document.getElementById('lateCount');
    const absentEl = document.getElementById('absentCount');
    const progressEl = document.getElementById('progressPercent');
    const barEl = document.getElementById('progressBar');
    const badgeEl = document.getElementById('rosterCountBadge');

    if (totalEl) totalEl.textContent = total;
    if (clockedInEl) clockedInEl.textContent = present;
    if (lateEl) lateEl.textContent = late;
    if (absentEl) absentEl.textContent = absent;
    if (progressEl) progressEl.textContent = progress + '%';
    if (barEl) barEl.style.width = progress + '%';
    if (badgeEl) badgeEl.textContent = `${clockedIn} / ${total} Present`;

    // Filter pill counts
    const pillPres = document.getElementById('countPillPresent');
    const pillLate = document.getElementById('countPillLate');
    const pillOutside = document.getElementById('countPillOutside');
    const pillEscaped = document.getElementById('countPillEscaped');
    const pillMiss = document.getElementById('countPillMissing');
    if (pillPres) pillPres.textContent = present;
    if (pillLate) pillLate.textContent = late;
    if (pillOutside) pillOutside.textContent = outsideArea;
    if (pillEscaped) pillEscaped.textContent = escaped;
    if (pillMiss) pillMiss.textContent = absent;

    // Projector modal live count
    const projCount = document.getElementById('projectorCount');
    if (projCount) projCount.textContent = `${clockedIn} / ${total} Present`;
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
    chip.innerHTML = `
        <span class="avatar-circle" style="width:26px;height:26px;font-size:0.7rem;">${safeInitials}</span>
        <span class="chip-name">${safeName}</span>
        <span class="chip-time">${safeTime}</span>
        <span class="status-badge status-${safeStatus.toLowerCase()}">${safeStatus}</span>
    `;

    ticker.insertBefore(chip, ticker.firstChild);

    // Keep max 12 items in projector ticker
    while (ticker.children.length > 12) {
        ticker.removeChild(ticker.lastChild);
    }
}

async function updateClockIns() {
    if (!currentSession) return;

    try {
        const response = await fetch(`{{ route("teacher.qr.clockins") }}?session_id=${currentSession.session_id}`);
        if (!response.ok) return;

        const data = await response.json().catch(() => ({}));
        if (!data || !data.stats) return;

        const incomingClockins = data.clockins || [];

        // Detect newly arrived students via polling cycle (deduplicated against Reverb events)
        if (cachedClockins && cachedClockins.length > 0) {
            incomingClockins.forEach(fresh => {
                if (['Present', 'Late'].includes(fresh.status)) {
                    const old = cachedClockins.find(c => c.id === fresh.id);
                    const checkInKey = `${fresh.id}:${fresh.status}`;
                    if ((!old || !['Present', 'Late'].includes(old.status)) && !notifiedCheckInIds.has(checkInKey)) {
                        notifiedCheckInIds.add(checkInKey);
                        knownClockedInIds.add(fresh.id);
                        playClockInChime();
                        addProjectorTickerItem({
                            student_name: fresh.name,
                            status: fresh.status,
                            time: fresh.time
                        });
                        showTeacherToast(`${fresh.name} checked in (${fresh.status})`, 'success');
                    }
                }
            });
        } else {
            // First load: initialize known IDs without firing chimes
            incomingClockins.forEach(c => {
                if (['Present', 'Late'].includes(c.status)) {
                    knownClockedInIds.add(c.id);
                    notifiedCheckInIds.add(`${c.id}:${c.status}`);
                }
            });
        }

        cachedClockins = incomingClockins.map(clockin => ({
            ...clockin,
            id: Number.isSafeInteger(Number(clockin.id)) ? Number(clockin.id) : 0,
            name: escapeHtml(clockin.name || 'Student'),
            student_number: escapeHtml(clockin.student_number || ''),
            time: escapeHtml(clockin.time || ''),
            distance: escapeHtml(clockin.distance || ''),
            escaped_at: escapeHtml(clockin.escaped_at || ''),
            outside_since: escapeHtml(clockin.outside_since || ''),
            last_verified: escapeHtml(clockin.last_verified || ''),
            voucher_student_name: escapeHtml(clockin.voucher_student_name || ''),
        }));
        updateStatsCounters(data.stats);
        renderClockinsList();
    } catch (error) {
        console.warn('Clock-in update warning:', error);
    }
}

let clockInDebounceTimer = null;
function scheduleClockInRefresh() {
    if (clockInDebounceTimer) return;
    clockInDebounceTimer = setTimeout(() => {
        clockInDebounceTimer = null;
        if (currentSession && currentSession.active !== false) {
            updateClockIns();
        }
    }, 600);
}

function handleIncomingCheckIn(payload) {
    const key = payload.student_id ? `${payload.student_id}:${payload.status || 'Present'}` : null;
    if (key && notifiedCheckInIds.has(key)) {
        scheduleClockInRefresh();
        return;
    }
    if (key) notifiedCheckInIds.add(key);
    playClockInChime();
    addProjectorTickerItem({
        student_name: payload.student_name,
        status: payload.status,
        time: payload.time
    });
    showTeacherToast(`${payload.student_name} checked in (${payload.status})`, 'success');
    scheduleClockInRefresh();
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
                if (!currentSession || !payload || payload.subject_code !== '{{ $subject->code }}') {
                    return;
                }

                if (payload.type === 'clock_in') {
                    handleIncomingCheckIn(payload);
                    updateSessionTimeline();
                }
            })
            .listen('.attendance.peer.verified', (payload) => {
                if (!currentSession || !payload || payload.session_id !== (currentSession.session_id || currentSession.id)) return;
                playClockInChime();
                showTeacherToast(`${payload.student_name} checked in by Peer Biometric (vouched by ${payload.voucher_student_name})`, 'success');
                addProjectorTickerItem({student_name: payload.student_name, status: 'Present', time: new Date(payload.timestamp).toLocaleTimeString()});
                updateClockIns();
                updateSessionTimeline();
            })
            .listen('.attendance.qr.changed', (payload) => {
                if (!currentSession || currentSession.active === false || payload.session_id !== (currentSession.session_id || currentSession.id)) return;
                performAutoRefresh(false);
                scheduleClockInRefresh();
                updateSessionTimeline();
            })
            .listen('.attendance.session.changed', (payload) => {
                if (!currentSession || payload.session_id !== (currentSession.session_id || currentSession.id)) return;
                if (payload.change_type === 'closed') enterGracePeriod();
                if (payload.change_type === 'extended') {
                    currentSession.session_end = payload.session_ends_at;
                    startSessionTimer(payload.session_ends_at);
                }
                updateSessionTimeline();
            })
            .listen('.attendance.scan.alert', (payload) => {
                if (!currentSession || payload.session_id !== (currentSession.session_id || currentSession.id)) return;
                showTeacherToast('Attendance scan alert: ' + payload.reason.replaceAll('_', ' '), 'warning');
                updateSessionTimeline();
            });

        const connection = echoInstance.connector?.pusher?.connection;
        const liveBadge = document.getElementById('liveStatusBadge');
        let reconnectDelay = 1000;
        let reconnectTimer = null;
        const scheduleReconnect = () => {
            if (!connection || reconnectTimer) return;
            reconnectTimer = setTimeout(() => {
                reconnectTimer = null;
                if (connection.state === 'connected') return;
                try { connection.connect(); } catch (_) { /* Polling remains available. */ }
                if (currentSession && currentSession.active !== false) {
                    updateClockIns();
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
            if (currentSession && currentSession.active !== false) {
                performAutoRefresh(false);
                updateClockIns();
                updateSessionTimeline();
            }
            if (liveBadge) liveBadge.innerHTML = '<span class="live-dot"></span><small style="color:#4ade80;font-weight:700;font-size:.75rem;">LIVE STREAM</small>';
        });
        connection?.bind('disconnected', () => {
            if (liveBadge) liveBadge.textContent = 'Reconnecting…';
            scheduleReconnect();
        });
        connection?.bind('unavailable', scheduleReconnect);
        if (liveBadge) {
            liveBadge.innerHTML = '<span class="live-dot"></span><small style="color: #4ade80; font-weight: 700; font-size: 0.75rem;">LIVE STREAM</small>';
        }
    } catch (e) {
        console.warn('[Realtime] WebSocket subscribe error:', e);
    }
}

async function overrideStatus(studentId, newStatus, event) {
    event.preventDefault();
    if (!currentSession) return;
    
    // Optimistic UI update
    const target = cachedClockins.find(c => c.id === studentId);
    const oldStatus = target ? target.status : 'Missing';
    if (target) {
        target.status = newStatus;
        target.time = (new Date()).toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' });
        renderClockinsList();
    }

    try {
        const response = await fetch('{{ route("teacher.qr.override") }}', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'Accept': 'application/json',
                'X-CSRF-TOKEN': getQrCsrfToken()
            },
            body: JSON.stringify({
                session_id: currentSession.session_id,
                student_id: studentId,
                status: newStatus
            })
        });

        const data = await response.json().catch(() => ({}));
        if (response.ok && data.success) {
            updateClockIns();
            showTeacherToast(`Student marked as ${newStatus}`, 'success');
        } else {
            if (target) target.status = oldStatus;
            renderClockinsList();
            showTeacherToast(data.message || 'Failed to update status', 'error');
        }
    } catch (error) {
        if (target) target.status = oldStatus;
        renderClockinsList();
        showTeacherToast('Network error while updating status', 'error');
    }
}

function showTeacherToast(message, type = 'info') {
    if (typeof window.showToast === 'function') {
        window.showToast(String(message ?? ''), type);
    }
}

const TEACHER_PRECISE_ACCURACY_METERS = 50;
const TEACHER_MAX_AUTO_ACCURACY_METERS = 250;
const TEACHER_FRESH_REUSE_WINDOW_MS = 8000;

function computeAutoRadiusForAccuracy(accuracyMeters) {
    const acc = Number(accuracyMeters);
    if (!Number.isFinite(acc) || acc <= TEACHER_PRECISE_ACCURACY_METERS) {
        return DEFAULT_GPS_RADIUS;
    }
    // Match backend maxAcceptableTeacherAccuracyForRadius (acc <= radius * 0.75)
    // and preserve >=50m clear classroom margin around indoor/Wi-Fi uncertainty.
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
            // Automatic Windows/laptop Wi-Fi fallback when high-accuracy GPS hardware is absent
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

    // Tier 1: Precise device GPS (<= 50m) -> exact classroom radius
    if (fix && fix.accuracy <= TEACHER_PRECISE_ACCURACY_METERS) {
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

    // Tier 2: Verified Admin Campus Anchor when device GPS is weak (>50m) or unavailable
    if (CAMPUS_GPS_ANCHOR) {
        selectedLocationSource = 'campus_anchor';
        selectedRadius = DEFAULT_GPS_RADIUS;
        return {
            source: 'campus_anchor',
            radius: DEFAULT_GPS_RADIUS,
            lat: null,
            lng: null,
            accuracy: null,
            timestamp: null,
        };
    }

    // Tier 3: Indoor/Laptop Wi-Fi location (51m..250m, e.g. ±132m) -> auto-calibrated geofence radius
    if (fix && fix.accuracy <= TEACHER_MAX_AUTO_ACCURACY_METERS) {
        const autoRadius = computeAutoRadiusForAccuracy(fix.accuracy);
        selectedLocationSource = 'device';
        selectedRadius = autoRadius;
        return {
            source: 'device',
            radius: autoRadius,
            lat: fix.latitude,
            lng: fix.longitude,
            accuracy: fix.accuracy,
            timestamp: fix.timestamp,
        };
    }

    // Tier 4: No usable GPS on this device and no Campus Anchor -> auto-pause geofence so class still starts
    selectedLocationSource = 'device';
    selectedRadius = 0;
    return { source: 'device', radius: 0, lat: null, lng: null, accuracy: null, timestamp: null };
}

// Keyboard shortcuts: 'F' or 'P' for projector mode, 'Escape' to exit
document.addEventListener('keydown', (e) => {
    if (e.key === 'Escape') {
        closeProjectorMode();
        return;
    }
    const tag = document.activeElement?.tagName;
    if (tag === 'INPUT' || tag === 'TEXTAREA' || tag === 'SELECT' || e.ctrlKey || e.metaKey || e.altKey) return;
    if ((e.key === 'f' || e.key === 'F' || e.key === 'p' || e.key === 'P') && currentSession) {
        e.preventDefault();
        openProjectorMode();
    }
});

// Clean up active polling & countdown timers on navigation away
window.addEventListener('pagehide', () => {
    if (refreshInterval) clearInterval(refreshInterval);
    if (clockinInterval) clearInterval(clockinInterval);
    if (timerInterval) clearInterval(timerInterval);
    if (refreshCountdownInterval) clearInterval(refreshCountdownInterval);
    if (scheduleCheckInterval) clearInterval(scheduleCheckInterval);
    if (sharedAudioCtx && sharedAudioCtx.state !== 'closed') {
        sharedAudioCtx.close().catch(() => {});
    }
});
</script>
@endsection
