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

    {{-- 1. Standalone Hero Session Command Card --}}
    <header class="lam-header-card">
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
                    <strong data-lam-class-label>{{ $monitorClassLabel }}</strong>
                </span>
                <span class="lam-subtitle-sep" aria-hidden="true">•</span>
                <span class="lam-subtitle-item">
                    <span>Started:</span>
                    <strong class="lam-mono" data-lam-started-at>{{ $monitorStartedAt }}</strong>
                </span>

                @if($monitorCanControl)
                    <button type="button"
                            class="lam-code-pill"
                            id="headerCodePill"
                            data-lam-header-code-pill
                            title="Copy rotating 6-digit attendance code"
                            hidden>
                        <svg class="lam-code-ring" viewBox="0 0 20 20" width="15" height="15" aria-hidden="true">
                            <circle class="lam-code-ring-bg" cx="10" cy="10" r="7.5" />
                            <circle class="lam-code-ring-fg" cx="10" cy="10" r="7.5" data-lam-code-ring-fg />
                        </svg>
                        <span class="lam-code-label">Code:</span>
                        <strong class="lam-code-val lam-mono" data-lam-header-code>------</strong>
                        <span class="lam-code-ttl lam-mono" data-lam-header-code-ttl>(15s)</span>
                        <i class="bi bi-copy lam-code-copy-ico" aria-hidden="true"></i>
                    </button>
                @endif
            </div>
        </div>

        <div class="lam-controls">
            @if($monitorCanControl)
                <button type="button" class="lam-btn lam-btn-primary" data-lam-action="projector">
                    <i class="bi bi-qr-code" aria-hidden="true"></i>
                    <span>Show QR Code</span>
                </button>
                <button type="button" class="lam-btn lam-btn-danger" data-lam-action="end-session">
                    <i class="bi bi-stop-fill lam-stop-ico" aria-hidden="true"></i>
                    <span>End Session</span>
                </button>
            @else
                <button type="button"
                        class="lam-btn lam-btn-primary"
                        data-lam-action="toggle-qr"
                        data-lam-qr-toggle-btn
                        aria-expanded="false">
                    <i class="bi bi-qr-code" data-lam-qr-toggle-icon aria-hidden="true"></i>
                    <span data-lam-qr-toggle-text>Show QR Code</span>
                </button>
                @if($canEndSession ?? false)
                    <button type="button" class="lam-btn lam-btn-danger" data-lam-action="end-session">
                        <i class="bi bi-stop-fill lam-stop-ico" aria-hidden="true"></i>
                        <span>End Session</span>
                    </button>
                @endif
            @endif
        </div>
    </header>

    @if($monitorCanControl)
        {{-- Many students outside at once usually means the teacher let the class go and forgot to end it. --}}
        <div class="lam-sync-banner" data-lam-leaving-banner role="alert" data-alert-required hidden>
            <div class="lam-sync-banner-copy">
                <i class="bi bi-door-open" aria-hidden="true"></i>
                <span data-lam-leaving-text></span>
            </div>
            <div style="display:flex;flex-wrap:wrap;gap:8px;">
                <button type="button" class="lam-btn" data-lam-action="end-session" style="min-height: 44px; padding: 4px 12px;">
                    <span>End Session</span>
                </button>
                <button type="button" class="lam-btn" data-lam-action="hide-leaving" style="min-height: 44px; padding: 4px 12px;">
                    <span>Not dismissed</span>
                </button>
            </div>
        </div>
    @endif

    {{-- 2. Dedicated 5-Card Live Telemetry Strip (Includes Absent) --}}
    <div class="lam-kpi-strip" aria-live="polite">
        <div class="lam-kpi-card lam-kpi-card--progress" role="button" tabindex="0" data-lam-kpi-filter="checked_in" title="Filter checked-in students">
            <div class="lam-kpi-top">
                <span class="lam-kpi-label">
                    <i class="bi bi-people" aria-hidden="true"></i>
                    <span>Students Checked In</span>
                </span>
            </div>
            <div class="lam-kpi-value-row">
                <div class="lam-kpi-value-group">
                    <span class="lam-kpi-num lam-mono" data-lam-present-count>0</span>
                    <span class="lam-kpi-of">of <span class="lam-mono" data-lam-total-count>0</span> enrolled</span>
                </div>
                <span class="lam-kpi-pct lam-mono" data-lam-progress-pct>0%</span>
            </div>
            <div class="lam-progress-track" aria-hidden="true">
                <span class="lam-progress-present" data-lam-bar-present style="width: 0%;"></span>
                <span class="lam-progress-late" data-lam-bar-late style="width: 0%;"></span>
            </div>
        </div>

        <div class="lam-kpi-card lam-kpi-card--stat" role="button" tabindex="0" data-lam-kpi-filter="present" title="Filter Present students">
            <div class="lam-kpi-top">
                <span class="lam-kpi-label">
                    <i class="bi bi-check-circle is-emerald" aria-hidden="true"></i>
                    <span>Present</span>
                </span>
            </div>
            <div class="lam-kpi-value-row">
                <span class="lam-kpi-num is-emerald lam-mono" data-lam-kpi-present>0</span>
            </div>
            <div class="lam-kpi-foot">
                <span class="lam-kpi-sub is-emerald">On time</span>
            </div>
        </div>

        <div class="lam-kpi-card lam-kpi-card--stat" role="button" tabindex="0" data-lam-kpi-filter="late" title="Filter Late students">
            <div class="lam-kpi-top">
                <span class="lam-kpi-label">
                    <i class="bi bi-clock is-amber" aria-hidden="true"></i>
                    <span>Late</span>
                </span>
            </div>
            <div class="lam-kpi-value-row">
                <span class="lam-kpi-num is-amber lam-mono" data-lam-kpi-late>0</span>
            </div>
            <div class="lam-kpi-foot">
                <span class="lam-kpi-sub is-amber">Past grace</span>
            </div>
        </div>

        <div class="lam-kpi-card lam-kpi-card--stat" role="button" tabindex="0" data-lam-kpi-filter="absent" title="Filter Absent & not checked-in students">
            <div class="lam-kpi-top">
                <span class="lam-kpi-label">
                    <i class="bi bi-x-circle is-danger" aria-hidden="true"></i>
                    <span>Absent</span>
                </span>
            </div>
            <div class="lam-kpi-value-row">
                <span class="lam-kpi-num is-danger lam-mono" data-lam-kpi-absent>0</span>
            </div>
            <div class="lam-kpi-foot">
                <span class="lam-kpi-sub is-danger" data-lam-kpi-absent-sub>Not checked in</span>
            </div>
        </div>

        <div class="lam-kpi-card lam-kpi-card--timer">
            <div class="lam-kpi-top">
                <span class="lam-kpi-label">
                    <i class="bi bi-hourglass-split" aria-hidden="true"></i>
                    <span>Time Remaining</span>
                </span>
            </div>
            <div class="lam-kpi-value-row">
                <span class="lam-kpi-num lam-mono" data-lam-remaining>--:--</span>
            </div>
            <div class="lam-kpi-foot">
                <span class="lam-kpi-sub">Ends with the class</span>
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

    {{-- 4. Adaptive Stage: Unified Attendance Table Card + Non-Blocking Live QR Side-Dock --}}
    <div class="lam-stage" data-lam-stage>
        <div class="lam-table-card">
            <div class="lam-table-header">
                <div class="lam-tabs" role="tablist" aria-label="Filter attendance entries">
                    <button type="button" class="lam-tab" role="tab" aria-selected="false" data-lam-filter="all">
                        <span>All</span>
                        <span class="lam-tab-count lam-mono" data-lam-count="all">0</span>
                    </button>
                    <button type="button" class="lam-tab is-active" role="tab" aria-selected="true" data-lam-filter="checked_in">
                        <span>Checked In</span>
                        <span class="lam-tab-count lam-mono" data-lam-count="checked_in">0</span>
                    </button>
                    <button type="button" class="lam-tab" role="tab" aria-selected="false" data-lam-filter="present">
                        <span>Present</span>
                        <span class="lam-tab-count lam-mono" data-lam-count="present">0</span>
                    </button>
                    <button type="button" class="lam-tab" role="tab" aria-selected="false" data-lam-filter="late">
                        <span>Late</span>
                        <span class="lam-tab-count lam-mono" data-lam-count="late">0</span>
                    </button>
                    <button type="button" class="lam-tab is-absent-tab" role="tab" aria-selected="false" data-lam-filter="absent">
                        <span>Absent</span>
                        <span class="lam-tab-count lam-mono" data-lam-count="absent">0</span>
                    </button>
                    <button type="button" class="lam-tab" role="tab" aria-selected="false" data-lam-filter="unmarked">
                        <span>Not Checked In</span>
                        <span class="lam-tab-count lam-mono" data-lam-count="unmarked">0</span>
                    </button>
                    <button type="button" class="lam-tab is-alert-tab" role="tab" aria-selected="false" data-lam-filter="alerts" data-lam-alerts-tab hidden>
                        <span>Alerts</span>
                        <span class="lam-tab-count lam-mono" data-lam-count="alerts">0</span>
                    </button>
                </div>

                <div class="lam-table-tools">
                    <div class="lam-search-wrap">
                        <i class="bi bi-search" aria-hidden="true"></i>
                        <input type="search"
                               id="{{ $monitorRootId }}Search"
                               name="lam_roster_search"
                               class="lam-search-input"
                               data-lam-search
                               placeholder="Search student name or ID..."
                               aria-label="Search student name or ID">
                    </div>

                    @if($monitorCanOverride)
                        <button type="button" class="lam-manual-btn" data-lam-action="open-manual-checkin">
                            <i class="bi bi-plus-lg" aria-hidden="true"></i>
                            <span>Manual Check-in</span>
                        </button>
                    @endif
                </div>
            </div>

            <div class="lam-roster-list" data-lam-feed aria-live="polite" aria-busy="false">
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

    {{-- 5. Selfie Verification Lightbox Modal --}}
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

    {{-- 6. Manual Check-in & Status Update Modal (Teacher Override) --}}
    @if($monitorCanOverride)
        <div class="lam-modal-backdrop" data-lam-manual-modal role="dialog" aria-modal="true" aria-labelledby="lamManualTitle" hidden>
            <div class="lam-modal-card lam-manual-card">
                <div class="lam-modal-head">
                    <div>
                        <h3 class="lam-modal-title" id="lamManualTitle">Manual Check-in &amp; Status</h3>
                        <p class="lam-manual-subtitle">Quickly mark enrolled students as Present, Late, or Absent.</p>
                    </div>
                    <button type="button" class="lam-modal-close" data-lam-manual-close aria-label="Close manual check-in dialog">
                        <i class="bi bi-x-lg" aria-hidden="true"></i>
                    </button>
                </div>

                <div class="lam-manual-controls">
                    <div class="lam-search-wrap lam-manual-search-wrap">
                        <i class="bi bi-search" aria-hidden="true"></i>
                        <input type="search"
                               id="{{ $monitorRootId }}ManualSearch"
                               name="lam_manual_search"
                               class="lam-search-input"
                               data-lam-manual-search
                               placeholder="Search student name or ID..."
                               aria-label="Search enrolled student">
                    </div>
                    <div class="lam-manual-scope" role="group" aria-label="Filter student list in manual check-in">
                        <button type="button" class="lam-manual-scope-btn is-active" data-lam-manual-scope="pending">Absent &amp; Pending <span class="lam-mono" data-lam-manual-count="pending">0</span></button>
                        <button type="button" class="lam-manual-scope-btn" data-lam-manual-scope="all">All Enrolled <span class="lam-mono" data-lam-manual-count="all">0</span></button>
                    </div>
                </div>

                <div class="lam-manual-list" data-lam-manual-list></div>
            </div>
        </div>
    @endif
</section>
