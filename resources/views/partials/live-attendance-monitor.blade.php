@php
    $monitorRole = $role ?? 'teacher';
    $monitorSubject = $subject ?? ($session?->subject ?? null);
    $monitorClassParts = array_filter([
        $monitorSubject?->course ? trim((string) $monitorSubject->course) : null,
        $monitorSubject?->year_level ? 'Year ' . trim((string) $monitorSubject->year_level) : null,
        $monitorSubject?->section ? 'Sec ' . trim((string) $monitorSubject->section) : null,
    ]);
    $monitorClassLabel = $monitorClassParts !== [] ? implode(' · ', $monitorClassParts) : 'Class';
    $monitorSubjectLabel = $monitorSubject
        ? ($monitorSubject->name . ' (' . $monitorSubject->code . ')')
        : ($session?->subject_code ?? 'Subject');
    $monitorStartedAt = $session?->created_at
        ? $session->created_at->copy()->timezone('Asia/Manila')->format('h:i A')
        : ($initialStartedAt ?? 'Just now');
    $monitorVisible = (bool) ($initiallyVisible ?? false);
    $monitorCanControl = (bool) ($canControlSession ?? ($monitorRole === 'teacher'));
    $monitorCanOverride = (bool) ($canOverrideStatus ?? ($monitorRole === 'teacher'));
    $monitorRootId = $rootId ?? 'liveAttendanceMonitor';
@endphp

<section id="{{ $monitorRootId }}"
         class="lam-shell"
         data-live-monitor
         data-role="{{ $monitorRole }}"
         data-session-id="{{ $session?->id ?? '' }}"
         data-subject-code="{{ $monitorSubject?->code ?? ($session?->subject_code ?? '') }}"
         data-clockins-url="{{ $clockinsUrl ?? '' }}"
         data-can-override="{{ $monitorCanOverride ? '1' : '0' }}"
         aria-label="Live Attendance Monitor"
         @if(!$monitorVisible) hidden @endif>

    {{-- 1. Unified Command Header (No Duplicate Subject Title or Stacked Chrome) --}}
    <header class="lam-header">
        <div class="lam-header-left">
            <div class="lam-kicker-row">
                <span class="lam-kicker">LIVE ATTENDANCE MONITOR</span>
                <span class="lam-live-pill" data-lam-session-pill>
                    <span class="lam-live-dot" aria-hidden="true"></span>
                    <span data-lam-session-status>Session Active</span>
                </span>
                <span class="lam-conn-pill" data-lam-conn-pill title="Real-time synchronization status">
                    <span class="lam-conn-dot" aria-hidden="true"></span>
                    <span data-lam-conn-text>Live Sync</span>
                </span>
            </div>

            <h1 class="lam-title" data-lam-subject-label>{{ $monitorSubjectLabel }}</h1>

            <div class="lam-subtitle-row">
                <span class="lam-subtitle-item">
                    <span>Class:</span>
                    <strong data-lam-class-label>{{ $monitorClassLabel }}</strong>
                </span>
                <span class="lam-subtitle-sep" aria-hidden="true">•</span>
                <span class="lam-subtitle-item">
                    <i class="bi bi-clock" aria-hidden="true"></i>
                    <span>Started:</span>
                    <strong class="lam-mono" data-lam-started-at>{{ $monitorStartedAt }}</strong>
                </span>
            </div>
        </div>

        <div class="lam-controls">
            <button type="button"
                    class="lam-btn lam-btn-primary"
                    data-lam-action="toggle-qr"
                    data-lam-qr-toggle-btn
                    aria-expanded="false">
                <i class="bi bi-qr-code" data-lam-qr-toggle-icon aria-hidden="true"></i>
                <span data-lam-qr-toggle-text>Show QR Code</span>
            </button>

            @if($monitorCanControl)
                <button type="button" class="lam-btn" data-lam-action="projector">
                    <i class="bi bi-display" aria-hidden="true"></i>
                    <span>Projector</span>
                </button>
                <button type="button" class="lam-btn lam-btn-danger" data-lam-action="end-session">
                    <i class="bi bi-stop-circle" aria-hidden="true"></i>
                    <span>End Session</span>
                </button>
            @endif
        </div>
    </header>

    {{-- 2. Dedicated 4-Card Live Telemetry Strip --}}
    <div class="lam-kpi-strip" aria-live="polite">
        <div class="lam-kpi-card">
            <div class="lam-kpi-top">
                <span class="lam-kpi-label">Students Checked In</span>
                <span class="lam-kpi-badge lam-mono" data-lam-progress-pct>0%</span>
            </div>
            <div class="lam-kpi-value-row">
                <div class="lam-kpi-value-group">
                    <span class="lam-kpi-num is-emerald lam-mono" data-lam-present-count>0</span>
                    <span class="lam-kpi-sub">of <span class="lam-mono" data-lam-total-count>0</span> enrolled</span>
                </div>
            </div>
            <div class="lam-progress-track" aria-hidden="true">
                <span class="lam-progress-present" data-lam-bar-present style="width: 0%;"></span>
                <span class="lam-progress-late" data-lam-bar-late style="width: 0%;"></span>
            </div>
        </div>

        <div class="lam-kpi-card">
            <div class="lam-kpi-top">
                <span class="lam-kpi-label">Present</span>
            </div>
            <div class="lam-kpi-value-row">
                <span class="lam-kpi-num is-emerald lam-mono" data-lam-kpi-present>0</span>
                <span class="lam-kpi-sub">On time</span>
            </div>
        </div>

        <div class="lam-kpi-card">
            <div class="lam-kpi-top">
                <span class="lam-kpi-label">Late</span>
            </div>
            <div class="lam-kpi-value-row">
                <span class="lam-kpi-num is-amber lam-mono" data-lam-kpi-late>0</span>
                <span class="lam-kpi-sub">Past grace</span>
            </div>
        </div>

        <div class="lam-kpi-card">
            <div class="lam-kpi-top">
                <span class="lam-kpi-label">Time Remaining</span>
                @if($monitorCanControl)
                    <button type="button" class="lam-kpi-extend-btn" data-lam-action="extend" title="Extend session by 10 minutes">
                        <i class="bi bi-plus-circle" aria-hidden="true"></i>
                        <span>+10 min</span>
                    </button>
                @endif
            </div>
            <div class="lam-kpi-value-row">
                <span class="lam-kpi-num lam-mono" data-lam-remaining>--:--</span>
                <span class="lam-kpi-sub">Session timer</span>
            </div>
        </div>
    </div>

    {{-- 3. Sync Error / Connection Recovery Banner --}}
    <div class="lam-sync-banner" data-lam-sync-banner role="alert" hidden>
        <div class="lam-sync-banner-copy">
            <i class="bi bi-exclamation-triangle-fill" aria-hidden="true"></i>
            <span data-lam-sync-error-text>Connection interrupted. Retrying live attendance sync…</span>
        </div>
        <button type="button" class="lam-btn" data-lam-action="retry-sync" style="min-height: 32px; padding: 4px 12px;">
            <i class="bi bi-arrow-clockwise" aria-hidden="true"></i>
            <span>Retry Sync</span>
        </button>
    </div>

    {{-- 4. Recessed Segmented Filter Bar & Instant Search --}}
    <div class="lam-toolbar">
        <div class="lam-segmented" role="tablist" aria-label="Filter attendance entries">
            <button type="button" class="lam-filter-pill is-active" role="tab" aria-selected="true" data-lam-filter="checked_in">
                <span>Checked In</span>
                <span class="lam-filter-count lam-mono" data-lam-count="checked_in">0</span>
            </button>
            <button type="button" class="lam-filter-pill" role="tab" aria-selected="false" data-lam-filter="present">
                <span>Present</span>
                <span class="lam-filter-count lam-mono" data-lam-count="present">0</span>
            </button>
            <button type="button" class="lam-filter-pill" role="tab" aria-selected="false" data-lam-filter="late">
                <span>Late</span>
                <span class="lam-filter-count lam-mono" data-lam-count="late">0</span>
            </button>
            <button type="button" class="lam-filter-pill is-alert-pill" role="tab" aria-selected="false" data-lam-filter="alerts" data-lam-alerts-tab hidden>
                <span>Alerts</span>
                <span class="lam-filter-count lam-mono" data-lam-count="alerts">0</span>
            </button>
            <button type="button" class="lam-filter-pill" role="tab" aria-selected="false" data-lam-filter="unmarked">
                <span>Not Checked In</span>
                <span class="lam-filter-count lam-mono" data-lam-count="unmarked">0</span>
            </button>
            <button type="button" class="lam-filter-pill" role="tab" aria-selected="false" data-lam-filter="all">
                <span>All</span>
                <span class="lam-filter-count lam-mono" data-lam-count="all">0</span>
            </button>
        </div>

        <div class="lam-search-wrap">
            <i class="bi bi-search" aria-hidden="true"></i>
            <input type="search"
                   class="lam-search-input"
                   data-lam-search
                   placeholder="Search student name or ID..."
                   aria-label="Search student name or ID">
        </div>
    </div>

    {{-- 5. Adaptive Stage: Real-Time Student Selfie Feed + Non-Blocking Live QR Side-Dock --}}
    <div class="lam-stage" data-lam-stage>
        <div class="lam-feed-column">
            <div class="lam-feed-grid" data-lam-feed aria-live="polite" aria-busy="false">
                <div class="lam-empty">
                    <div class="lam-empty-radar" aria-hidden="true">
                        <div class="lam-empty-icon">
                            <i class="bi bi-qr-code-scan"></i>
                        </div>
                    </div>
                    <h2 class="lam-empty-title">Waiting for Students</h2>
                    <p class="lam-empty-sub">Students appear here automatically with their verified selfie as soon as they scan the QR code or enter the class attendance code.</p>
                    <div class="lam-empty-checks">
                        <span><i class="bi bi-broadcast" aria-hidden="true"></i>Real-time sync active</span>
                        <span><i class="bi bi-shield-check" aria-hidden="true"></i>Duplicate prevention on</span>
                        <span><i class="bi bi-camera-fill" aria-hidden="true"></i>Verified selfies enabled</span>
                    </div>
                </div>
            </div>
        </div>

        @if(!empty($qrDockPartial))
            <aside class="lam-qr-dock" data-lam-qr-dock aria-label="Active Attendance QR Code" hidden>
                @include($qrDockPartial)
            </aside>
        @endif
    </div>

    {{-- 6. Integrated Optional Footer Slot (e.g., Teacher Session Activity Log) --}}
    @if(!empty($footerPartial))
        <div class="lam-footer-slot">
            @include($footerPartial)
        </div>
    @endif

    {{-- 7. Selfie Verification Lightbox Modal --}}
    <div class="lam-modal-backdrop" data-lam-lightbox role="dialog" aria-modal="true" aria-labelledby="lamLightboxName" hidden>
        <div class="lam-modal-card">
            <div class="lam-modal-head">
                <h3 class="lam-modal-title" id="lamLightboxName" data-lam-lb-name>Student Verification Selfie</h3>
                <button type="button" class="lam-modal-close" data-lam-lb-close aria-label="Close selfie preview">
                    <i class="bi bi-x-lg" aria-hidden="true"></i>
                </button>
            </div>
            <img src="" alt="Student check-in selfie" class="lam-lightbox-img" data-lam-lb-img>
            <div class="lam-lightbox-meta">
                <div>
                    <div class="lam-student-id lam-mono" data-lam-lb-id>Student ID: —</div>
                    <div class="lam-checkin-time lam-mono mt-1" data-lam-lb-time>Checked in: —</div>
                </div>
                <span class="lam-status-badge is-present" data-lam-lb-status>Present</span>
            </div>
        </div>
    </div>
</section>
