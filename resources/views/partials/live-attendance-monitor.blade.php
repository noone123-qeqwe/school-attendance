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

    {{-- 1. Monitor Header --}}
    <header class="lam-header">
        <div class="lam-header-left">
            <div class="lam-kicker-row">
                <span class="lam-kicker">LIVE ATTENDANCE</span>
                <span class="lam-live-pill" data-lam-session-pill>
                    <span class="lam-live-dot" aria-hidden="true"></span>
                    <span data-lam-session-status>Session Active</span>
                </span>
                <span class="lam-conn-pill" data-lam-conn-pill title="Real-time synchronization status">
                    <span class="lam-conn-dot" aria-hidden="true"></span>
                    <span data-lam-conn-text>Live Sync</span>
                </span>
            </div>

            <h2 class="lam-title">Live Attendance Monitor</h2>

            <div class="lam-meta-grid">
                <span class="lam-meta-item">
                    <span>Class:</span>
                    <strong data-lam-class-label>{{ $monitorClassLabel }}</strong>
                </span>
                <span class="lam-meta-item">
                    <span>Subject:</span>
                    <strong data-lam-subject-label>{{ $monitorSubjectLabel }}</strong>
                </span>
                <span class="lam-meta-item">
                    <i class="bi bi-clock" aria-hidden="true"></i>
                    <span>Started:</span>
                    <strong class="lam-mono" data-lam-started-at>{{ $monitorStartedAt }}</strong>
                </span>
                <span class="lam-meta-item" data-lam-remaining-wrap>
                    <i class="bi bi-hourglass-split" aria-hidden="true"></i>
                    <span>Ends in:</span>
                    <strong class="lam-mono" data-lam-remaining>--:--</strong>
                </span>
            </div>
        </div>

        <div class="lam-header-right">
            <div class="lam-present-box" aria-live="polite">
                <div class="lam-present-top">
                    <span class="lam-present-label">Students Present</span>
                    <span class="lam-present-pct lam-mono" data-lam-progress-pct>0%</span>
                </div>
                <div class="lam-present-count-row">
                    <span class="lam-present-num lam-mono" data-lam-present-count>0</span>
                    <span class="lam-present-of">of <span class="lam-mono" data-lam-total-count>0</span> enrolled</span>
                </div>
                <div class="lam-progress-track" aria-hidden="true">
                    <span class="lam-progress-present" data-lam-bar-present style="width: 0%;"></span>
                    <span class="lam-progress-late" data-lam-bar-late style="width: 0%;"></span>
                </div>
            </div>

            <div class="lam-controls">
                <button type="button" class="lam-btn lam-btn-primary" data-lam-action="show-qr">
                    <i class="bi bi-qr-code" aria-hidden="true"></i>
                    <span>Show QR Code</span>
                </button>

                @if($monitorCanControl)
                    <button type="button" class="lam-btn" data-lam-action="projector">
                        <i class="bi bi-display" aria-hidden="true"></i>
                        <span>Projector</span>
                    </button>
                    <button type="button" class="lam-btn" data-lam-action="extend">
                        <i class="bi bi-clock-history" aria-hidden="true"></i>
                        <span>+10 min</span>
                    </button>
                    <button type="button" class="lam-btn lam-btn-danger" data-lam-action="end-session">
                        <i class="bi bi-stop-circle" aria-hidden="true"></i>
                        <span>End Session</span>
                    </button>
                @endif
            </div>
        </div>
    </header>

    {{-- 2. Sync Error / Connection Recovery Banner --}}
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

    {{-- 3. Filter Pills & Instant Search --}}
    <div class="lam-toolbar">
        <div class="lam-filter-group" role="tablist" aria-label="Filter attendance entries">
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

    {{-- 4. Real-Time Student Cards Container --}}
    <div class="lam-feed-grid" data-lam-feed aria-live="polite" aria-busy="false">
        <div class="lam-empty">
            <div class="lam-empty-icon" aria-hidden="true">
                <i class="bi bi-qr-code-scan"></i>
            </div>
            <h3 class="lam-empty-title">Waiting for Students</h3>
            <p class="lam-empty-sub">Students who successfully scan the attendance QR code will appear here automatically.</p>
            <button type="button" class="lam-btn lam-btn-primary mt-1" data-lam-action="show-qr">
                <i class="bi bi-qr-code" aria-hidden="true"></i>
                <span>Show QR Code</span>
            </button>
        </div>
    </div>

    {{-- 5. Selfie Verification Lightbox Modal --}}
    <div class="lam-modal-backdrop" data-lam-lightbox role="dialog" aria-modal="true" aria-labelledby="lamLightboxName" hidden>
        <div class="lam-modal-card" style="max-width: 420px;">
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
