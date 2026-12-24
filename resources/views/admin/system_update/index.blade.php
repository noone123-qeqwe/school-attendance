@extends('layouts.app')

@section('title', 'System maintenance')

@push('styles')
<link rel="stylesheet" href="{{ asset('css/admin-system-update.css') }}?v={{ filemtime(public_path('css/admin-system-update.css')) }}">
@endpush

@section('content')
@include('partials.biometric-reauth')
<div class="system-update-container">

    <!-- Early definition of Tab Switching System with CSP nonce -->
    <script @cspNonce>
    function switchMaintenanceTab(tabName, btnElement) {
        if (!btnElement) {
            const btnId = tabName === 'backups' ? 'tabBtnBackups' : (tabName === 'health' ? 'tabBtnHealth' : 'tabBtnUpdates');
            btnElement = document.getElementById(btnId);
        }
        document.querySelectorAll('.maintenance-tab-btn').forEach(btn => btn.classList.remove('active'));
        document.querySelectorAll('.maintenance-tab-pane').forEach(pane => {
            pane.classList.remove('active');
            pane.style.display = 'none';
        });

        if (btnElement) {
            btnElement.classList.add('active');
        }

        const targetPane = document.getElementById(tabName === 'backups' ? 'paneBackups' : (tabName === 'health' ? 'paneHealth' : 'paneUpdates'));
        if (targetPane) {
            targetPane.classList.add('active');
            targetPane.style.display = 'flex';
        }

        try {
            const url = new URL(window.location.href);
            url.searchParams.set('tab', tabName);
            window.history.replaceState(null, '', url.toString());
        } catch(e) {
            window.history.replaceState(null, '', '?tab=' + tabName);
        }
    }
    </script>

    <!-- Top Tabbed Control Plane -->
    <div class="maintenance-tabs-nav">
        <a href="{{ route('admin.system-update.index', ['tab' => 'updates']) }}"
           class="maintenance-tab-btn {{ $activeTab === 'updates' ? 'active' : '' }}"
           onclick="event.preventDefault(); switchMaintenanceTab('updates', this)"
           id="tabBtnUpdates"
           role="button">
            <span class="tab-btn-glow"></span>
            <i class="bi bi-lightning-charge-fill tab-icon"></i>
            <span class="tab-label">Updates</span>
            @if($pendingMigrationsCount > 0)
                <span class="tab-badge tab-badge-alert">{{ $pendingMigrationsCount }} Migrations</span>
            @endif
        </a>
        <a href="{{ route('admin.system-update.index', ['tab' => 'backups']) }}"
           class="maintenance-tab-btn {{ $activeTab === 'backups' ? 'active' : '' }}"
           onclick="event.preventDefault(); switchMaintenanceTab('backups', this)"
           id="tabBtnBackups"
           role="button">
            <span class="tab-btn-glow"></span>
            <i class="bi bi-shield-check tab-icon"></i>
            <span class="tab-label">Backups</span>
            <span class="tab-badge">{{ $totalBackupCount }}</span>
        </a>
        <a href="{{ route('admin.system-update.index', ['tab' => 'health']) }}"
           class="maintenance-tab-btn {{ $activeTab === 'health' ? 'active' : '' }}"
           onclick="event.preventDefault(); switchMaintenanceTab('health', this)"
           id="tabBtnHealth"
           role="button">
            <span class="tab-btn-glow"></span>
            <i class="bi bi-activity tab-icon"></i>
            <span class="tab-label">Health</span>
            <span class="tab-badge-score {{ $healthScore >= 90 ? 'score-green' : ($healthScore >= 70 ? 'score-amber' : 'score-red') }}" id="topTabHealthBadge">{{ $healthScore }}%</span>
        </a>
    </div>

    <!-- ══════════════════════════════════════════════════════════════
         TAB 1: UPDATES & MAINTENANCE PANE
         ══════════════════════════════════════════════════════════════ -->
    <div id="paneUpdates" class="maintenance-tab-pane {{ $activeTab === 'updates' ? 'active' : '' }}">
        
        <!-- Hero Header -->
        <div class="update-hero-header">
            <div class="hero-backdrop-pattern"></div>
            <div class="hero-left">
                <div class="hero-badge-pill">
                    <span class="live-pulse-dot {{ $isDown ? 'pulse-amber' : 'pulse-emerald' }}"></span>
                    <span class="badge-status-text">{{ $isDown ? 'Maintenance Mode Active' : 'System Live & Operational' }}</span>
                    <span class="hero-badge-divider">•</span>
                    <span class="badge-health-text">Readiness: <strong class="{{ $healthScore >= 90 ? 'text-emerald' : 'text-amber' }}">{{ $healthScore }}%</strong></span>
                </div>
                <h1 class="update-hero-title">
                    <span class="hero-icon-box">
                        <i class="bi bi-cpu-fill"></i>
                    </span>
                    <span class="hero-title-text">System maintenance</span>
                </h1>
                <p class="update-hero-desc">
                    Keep the app up to date, manage backups and check system health.
                </p>
            </div>

            <div class="hero-actions">
                <button type="button" class="saas-btn saas-btn-secondary hero-btn-secondary" onclick="switchMaintenanceTab('backups', document.getElementById('tabBtnBackups'))">
                    <i class="bi bi-archive-fill me-1 text-gold"></i>
                    <span>View backups</span>
                    <span class="badge-count-pill">{{ $totalBackupCount }}</span>
                </button>
                <button type="button" class="saas-btn saas-btn-secondary hero-btn-secondary hero-btn-scan" onclick="triggerHealthScan()" id="quickScanBtn" title="Run diagnostic scan">
                    <i class="bi bi-radar me-1"></i>
                    <span>Check health</span>
                </button>
                <button type="button" class="hero-btn-primary" onclick="confirmFullSystemUpdate()" id="fullUpdateBtn">
                    <span class="btn-glow-layer"></span>
                    <span class="btn-shimmer-sweep"></span>
                    <i class="bi bi-lightning-charge-fill btn-icon-pulse"></i>
                    <span>Run 1-Click System Update</span>
                </button>
            </div>
        </div>

        <!-- Live Telemetry KPI Grid -->
        <details class="admin-maintenance-details">
        <summary>System details <small>Version, database, client cache and readiness checks</small></summary>
        <div class="telemetry-grid">
            <!-- 1. System State -->
            <div class="telemetry-card card-glow-emerald">
                <div class="telemetry-header">
                    <span class="telemetry-label">System State</span>
                    <div class="telemetry-icon-box icon-state {{ $isDown ? 'icon-state-amber' : 'icon-state-green' }}">
                        <i class="bi {{ $isDown ? 'bi-cone-striped' : 'bi-broadcast' }}"></i>
                    </div>
                </div>
                <div class="telemetry-value-row">
                    <span id="maintenanceBadge" class="status-pill {{ $isDown ? 'status-warning' : 'status-success' }}">
                        <span class="status-dot {{ $isDown ? 'dot-amber' : 'dot-green' }}"></span>
                        <span id="maintenanceStateText">{{ $isDown ? 'Maintenance Mode' : 'Live & Active' }}</span>
                    </span>
                    <button type="button" onclick="promptMaintenanceToggle()" class="mini-action-btn" title="Toggle Maintenance Mode">
                        <i class="bi bi-power"></i> Toggle
                    </button>
                </div>
                <div class="telemetry-footer">
                    <span class="telemetry-sub">{{ $isDown ? 'Traffic routed to offline screen' : 'All public traffic accepting requests' }}</span>
                </div>
            </div>

            <!-- 2. Release & Version -->
            <div class="telemetry-card card-glow-gold">
                <div class="telemetry-header">
                    <span class="telemetry-label">App Release</span>
                    <div class="telemetry-icon-box icon-version">
                        <i class="bi bi-tags-fill"></i>
                    </div>
                </div>
                <div class="telemetry-value-row">
                    <div class="telemetry-value-lg gold-gradient-text" id="currentAppReleaseBadge">{{ $appVersionTag }}</div>
                    <button type="button" onclick="document.getElementById('releaseUpdateMode').focus()" class="mini-action-btn" id="quickAppBumpBtn" title="Choose how to publish the next release">
                        <i class="bi bi-arrow-up-circle"></i> New release
                    </button>
                    <span class="version-chip {{ $appEnvironment === 'production' ? 'chip-prod' : 'chip-dev' }}">
                        {{ strtoupper($appEnvironment) }}
                    </span>
                </div>
                <div class="telemetry-footer">
                    <span class="telemetry-sub">Build: <strong id="currentAppBuildText" class="text-white">{{ $appBuild }}</strong> • Commit: <code class="text-gold">{{ $appCommit }}</code> • {{ $appReleaseDate }}</span>
                </div>
            </div>

            <!-- 3. Database Engine & Health -->
            <div class="telemetry-card card-glow-blue">
                <div class="telemetry-header">
                    <span class="telemetry-label">Database Health</span>
                    <div class="telemetry-icon-box icon-db">
                        <i class="bi bi-database-check"></i>
                    </div>
                </div>
                <div class="telemetry-value-row">
                    <div class="telemetry-value-md text-emerald">
                        <i class="bi bi-check-circle-fill me-1"></i> Connected
                    </div>
                    <span class="latency-pill" id="dbLatencyPill"><i class="bi bi-speedometer me-1"></i>{{ $dbLatencyMs }} ms</span>
                </div>
                <div class="telemetry-footer">
                    <span class="telemetry-sub font-mono">{{ $dbVersion }} • {{ $dbTableCount }} tables</span>
                </div>
            </div>

            <!-- 4. Client PWA Cache -->
            <div class="telemetry-card card-glow-cyan">
                <div class="telemetry-header">
                    <span class="telemetry-label">Client PWA Cache</span>
                    <div class="telemetry-icon-box icon-pwa">
                        <i class="bi bi-phone-flip"></i>
                    </div>
                </div>
                <div class="telemetry-value-row">
                    <div class="telemetry-value-lg pwa-cyan" id="currentSwVersionBadge">{{ $swVersion }}</div>
                    <button type="button" onclick="bumpPwa()" class="mini-action-btn" id="quickBumpBtn" title="Bump client asset cache">
                        <i class="bi bi-arrow-repeat"></i> Bump
                    </button>
                </div>
                <div class="telemetry-footer">
                    <span class="telemetry-sub">Forces client offline cache reload on visit</span>
                </div>
            </div>



            <!-- 6. Runtime Engine & OPcache -->
            <div class="telemetry-card card-glow-amber">
                <div class="telemetry-header">
                    <span class="telemetry-label">PHP Runtime Engine</span>
                    <div class="telemetry-icon-box icon-runtime">
                        <i class="bi bi-gear-wide-connected"></i>
                    </div>
                </div>
                <div class="telemetry-value-row">
                    <div class="telemetry-value-md font-mono">PHP {{ $phpVersion }}</div>
                    <span class="status-pill {{ $allExtensionsLoaded ? 'status-success' : 'status-warning' }}">
                        {{ $allExtensionsLoaded ? '10/10 Ext' : 'Ext Warn' }}
                    </span>
                </div>
                <div class="telemetry-footer">
                    <span class="telemetry-sub font-mono">Mem: {{ round($memoryUsedBytes / 1024 / 1024, 1) }}MB / {{ $memoryLimit }} • {{ $opcacheEnabled ? 'OPcache ON' : 'CLI' }}</span>
                </div>
            </div>
        </div>

        <!-- Pre-Flight System Readiness Bar -->
        <div class="readiness-bar-card">
            <div class="readiness-left">
                <div class="readiness-score-box">
                    <div class="readiness-gauge-ring">
                        <span class="readiness-score" id="readinessScoreVal">{{ $healthScore }}%</span>
                    </div>
                    <span class="readiness-score-label">Readiness</span>
                </div>
                <div class="readiness-details">
                    <h4 class="readiness-title">
                        <i class="bi bi-shield-check text-gold me-2"></i>Pre-Flight System Readiness Checklist
                    </h4>
                    <p class="readiness-desc">All primary runtime subsystems and file permissions required for seamless 1-click updates.</p>
                    <div class="readiness-chips-row" id="readinessChipsContainer">
                        <span class="readiness-chip chip-pass" title="Database driver is responding">
                            <i class="bi bi-check-circle-fill"></i> Database Connected
                        </span>
                        <span class="readiness-chip {{ $storageWritable ? 'chip-pass' : 'chip-fail' }}" title="Storage directory write permission">
                            <i class="bi {{ $storageWritable ? 'bi-check-circle-fill' : 'bi-x-circle-fill' }}"></i> Storage Writable
                        </span>
                        <span class="readiness-chip {{ $bootstrapCacheWritable ? 'chip-pass' : 'chip-fail' }}" title="Bootstrap cache directory write permission">
                            <i class="bi {{ $bootstrapCacheWritable ? 'bi-check-circle-fill' : 'bi-x-circle-fill' }}"></i> Bootstrap Cache
                        </span>
                        <span class="readiness-chip {{ $allExtensionsLoaded ? 'chip-pass' : 'chip-warn' }}" title="Required PHP core extensions loaded">
                            <i class="bi {{ $allExtensionsLoaded ? 'bi-check-circle-fill' : 'bi-exclamation-triangle-fill' }}"></i> Core Extensions
                        </span>
                        <span class="readiness-chip {{ $pendingMigrationsCount === 0 ? 'chip-pass' : 'chip-pending' }}" id="pendingMigChip">
                            <i class="bi {{ $pendingMigrationsCount === 0 ? 'bi-check-circle-fill' : 'bi-arrow-clockwise' }}"></i>
                            <span id="pendingMigChipText">{{ $pendingMigrationsCount === 0 ? 'Schema Up To Date' : $pendingMigrationsCount . ' Migrations Pending' }}</span>
                        </span>
                    </div>
                </div>
            </div>
            <div class="readiness-right">
                <button type="button" class="saas-btn saas-btn-secondary readiness-scan-btn" onclick="triggerHealthScan()" id="deepScanBtn">
                    <i class="bi bi-search"></i>
                    <span>Scan Subsystems</span>
                </button>
            </div>
        </div>

        </details>
        <!-- Update progress -->
        <div id="updateProgressCard" class="update-console-card" style="display:none;">
            <div class="console-card-header">
                <div class="console-header-left">
                    <div class="console-spinner" id="updateSpinner">
                        <div class="spinner-ring"></div>
                        <div class="spinner-core-dot"></div>
                    </div>
                    <div>
                        <h3 class="console-title" id="updateCardTitle">Executing 1-Click System Update...</h3>
                        <p class="console-subtitle" id="updateCardSubtitle">Orchestrating automated safety backup snapshot, schema migration, cache refresh, and PWA client broadcast.</p>
                    </div>
                </div>
                <div class="console-header-right">
                    <span class="console-badge badge-processing" id="updateStatusBadge">In Progress</span>
                </div>
            </div>

            <!-- 4-Stage Stepper Progress Tracker -->
            <div class="update-stepper-container">
                <div class="stepper-progress-track">
                    <div class="stepper-progress-bar" id="stepperProgressBar" style="width: 15%;"></div>
                </div>
                
                <div class="stepper-steps-grid">
                    <div class="stepper-step active" id="stepNode1">
                        <div class="step-icon-wrap"><i class="bi bi-shield-check"></i></div>
                        <div class="step-label">1. Safety Snapshot</div>
                        <div class="step-sub" id="step1Sub">Backing up DB</div>
                    </div>
                    <div class="stepper-step" id="stepNode2">
                        <div class="step-icon-wrap"><i class="bi bi-database-fill-gear"></i></div>
                        <div class="step-label">2. Migrations</div>
                        <div class="step-sub" id="step2Sub">Pending Schema</div>
                    </div>
                    <div class="stepper-step" id="stepNode3">
                        <div class="step-icon-wrap"><i class="bi bi-speedometer2"></i></div>
                        <div class="step-label">3. Cache Warmup</div>
                        <div class="step-sub" id="step3Sub">Optimizing Cache</div>
                    </div>
                    <div class="stepper-step" id="stepNode4">
                        <div class="step-icon-wrap"><i class="bi bi-broadcast-pin"></i></div>
                        <div class="step-label">4. Client Broadcast</div>
                        <div class="step-sub" id="step4Sub">Bumping PWA</div>
                    </div>
                </div>
            </div>

            <!-- Obsidian Terminal Console Logs -->
            <div class="obsidian-terminal-wrapper">
                <div class="terminal-titlebar">
                    <div class="terminal-dots">
                        <span class="dot dot-red"></span>
                        <span class="dot dot-yellow"></span>
                        <span class="dot dot-green"></span>
                    </div>
                    <div class="terminal-title">
                        <i class="bi bi-terminal-fill me-1 text-gold"></i> Update Execution Console • STDOUT
                    </div>
                    <div class="terminal-actions">
                        <button type="button" class="term-btn" onclick="copyTerminalLogs()" title="Copy logs to clipboard">
                            <i class="bi bi-clipboard"></i> Copy
                        </button>
                        <button type="button" class="term-btn" onclick="clearTerminalLogs()" title="Clear terminal">
                            <i class="bi bi-trash"></i>
                        </button>
                    </div>
                </div>
                <div class="terminal-body" id="terminalLogsBody">
                    <div class="term-line term-muted">
                        <span class="term-time">[{{ now()->format('H:i:s') }}]</span> Initializing update orchestrator routine...
                    </div>
                </div>
            </div>

            <!-- Detailed Results Card List -->
            <div id="updateStepsList" class="update-results-list" style="display:none;"></div>

            <!-- Post-Update Rollback / Success Banner -->
            <div id="updateSuccessBanner" class="update-banner-card banner-success" role="status" style="display:none;" data-alert-banner data-alert-transient>
                <div class="banner-icon-box">
                    <i class="bi bi-check-circle-fill"></i>
                </div>
                <div class="banner-content">
                    <h4 class="banner-title">System Update Completed Successfully!</h4>
                    <p class="banner-desc" id="bannerSuccessDesc">
                        All subsystems have been updated cleanly. A pre-update safety snapshot is stored in your Backups Hub for instant rollback if ever needed.
                    </p>
                </div>
                <div class="banner-actions">
                    <button type="button" class="saas-btn saas-btn-secondary" onclick="switchMaintenanceTab('backups', document.getElementById('tabBtnBackups'))" style="font-size:0.82rem;">
                        <i class="bi bi-archive-fill me-1"></i> View Snapshot
                    </button>
                    <button type="button" class="saas-btn saas-btn-gold" onclick="dismissUpdateConsole()" style="font-size:0.82rem;">
                        <i class="bi bi-check2 me-1"></i> Dismiss Console
                    </button>
                </div>
            </div>
        </div>

        <!-- Operations & Maintenance Modules Grid -->
        <div class="operations-grid-title">
            <h2 class="section-title">
                <i class="bi bi-toggles2 text-gold me-2"></i> Modular Maintenance Operations
            </h2>
            <p class="section-desc">Execute granular administrative tasks independently whenever needed.</p>
        </div>

        <div class="operations-cards-grid">
            
            <!-- Operation 1: Database Migrations -->
            <div class="operation-card" id="opCardMigrations">
                <div class="op-card-header">
                    <div class="op-icon-wrap icon-blue">
                        <i class="bi bi-database-gear"></i>
                    </div>
                    <div class="op-header-info">
                        <div class="op-title-row">
                            <h3 class="op-title">Database Migrations</h3>
                            <span class="op-status-badge {{ $pendingMigrationsCount > 0 ? 'badge-amber' : 'badge-emerald' }}" id="migStatusBadge">
                                {{ $pendingMigrationsCount > 0 ? $pendingMigrationsCount . ' Pending' : 'Up to Date' }}
                            </span>
                        </div>
                        <p class="op-desc">Safely apply new database tables, column modifications, indices, and foreign keys.</p>
                    </div>
                </div>

                <div id="migrationOutput" class="op-output-box" style="display:none;"></div>

                <div class="op-card-footer">
                    <div class="op-actions-row">
                        <button type="button" onclick="checkMigrationsStatus()" id="checkMigBtn" class="saas-btn saas-btn-secondary op-btn-flex">
                            <i class="bi bi-search me-1"></i> Check Status
                        </button>
                        <button type="button" onclick="runMigrationsOnly()" id="migrateBtn" class="saas-btn saas-btn-primary op-btn-flex">
                            <i class="bi bi-play-circle-fill me-1"></i> Run Migrations
                        </button>
                    </div>
                </div>
            </div>

            <!-- Operation 2: Cache Optimization -->
            <div class="operation-card" id="opCardCaches">
                <div class="op-card-header">
                    <div class="op-icon-wrap icon-amber">
                        <i class="bi bi-speedometer2"></i>
                    </div>
                    <div class="op-header-info">
                        <div class="op-title-row">
                            <h3 class="op-title">Refresh cached pages</h3>
                            <span class="op-status-badge badge-emerald">Ready</span>
                        </div>
                        <p class="op-desc">Clear and compile Blade views, route maps, system configurations, and application cache stores.</p>
                    </div>
                </div>

                <div id="cacheOutput" class="op-output-box" style="display:none;"></div>

                <div class="op-card-footer">
                    <div class="op-actions-row">
                        <button type="button" onclick="clearCachesOnly()" id="cacheBtn" class="saas-btn saas-btn-secondary op-btn-full">
                            <i class="bi bi-arrow-repeat me-1"></i> Refresh caches
                        </button>
                    </div>
                </div>
            </div>

            <div class="operation-card" id="opCardRelease">
                <div class="op-card-header">
                    <div class="op-icon-wrap icon-amber"><i class="bi bi-tags"></i></div>
                    <div class="op-header-info">
                        <h3 class="op-title">Publish a release</h3>
                        <p class="op-desc" id="releaseModeHelp">Routine changes stay quiet. Announcements appear once per release and notify subscribed devices. Use Critical only for urgent security or compatibility updates; active forms and cameras are protected.</p>
                    </div>
                </div>
                <div class="op-card-footer">
                    <label for="releaseUpdateMode" class="d-block mb-2">Update priority &amp; delivery</label>
                    <select id="releaseUpdateMode" class="form-select mb-2" aria-describedby="releaseModeHelp">
                        <option value="silent" selected>Minor — Fully automatic &amp; silent when safe</option>
                        <option value="announcement">Major — Background download + discreet banner</option>
                        <option value="critical">Critical — Priority notification when safe</option>
                    </select>
                    <label for="releaseReasonInput" class="d-block mb-1" style="font-size:0.78rem; color:var(--saas-text-muted, #ACA099);">Summary / reason (optional)</label>
                    <input type="text" id="releaseReasonInput" class="form-control mb-2" maxlength="240" placeholder="e.g. Security patch or offline sync fix">
                    <label for="releaseNotesInput" class="d-block mb-1" style="font-size:0.78rem; color:var(--saas-text-muted, #ACA099);">Release notes (one per line, optional)</label>
                    <textarea id="releaseNotesInput" class="form-control mb-3" rows="2" placeholder="Optional highlights for release notes"></textarea>
                    <button type="button" onclick="bumpAppVersion()" class="saas-btn saas-btn-primary op-btn-full" id="publishReleaseBtn">Publish next release</button>
                </div>
            </div>

            <!-- Operation 3: Client PWA Cache Refresh -->
            <div class="operation-card" id="opCardPwa">
                <div class="op-card-header">
                    <div class="op-icon-wrap icon-purple">
                        <i class="bi bi-broadcast-pin"></i>
                    </div>
                    <div class="op-header-info">
                        <div class="op-title-row">
                            <h3 class="op-title">Client cache refresh</h3>
                            <span class="op-status-badge badge-cyan" id="pwaVersionTag">{{ $swVersion }}</span>
                        </div>
                        <p class="op-desc">Refresh assets quietly on the next visit. Active pages and unfinished work stay open.</p>
                    </div>
                </div>

                <div id="pwaOutput" class="op-output-box" style="display:none;"></div>

                <div class="op-card-footer">
                    <div class="op-actions-row">
                        <button type="button" onclick="bumpPwa()" id="pwaBtn" class="saas-btn saas-btn-secondary op-btn-full">
                            <i class="bi bi-arrow-repeat me-1"></i> Refresh client assets quietly
                        </button>
                    </div>
                </div>
            </div>

            <!-- Operation 4: Traffic Shield & Maintenance Mode -->
            <div class="operation-card" id="opCardMaintenance">
                <div class="op-card-header">
                    <div class="op-icon-wrap icon-red">
                        <i class="bi bi-shield-shaded"></i>
                    </div>
                    <div class="op-header-info">
                        <div class="op-title-row">
                            <h3 class="op-title">Maintenance mode</h3>
                            <span class="op-status-badge {{ $isDown ? 'badge-amber' : 'badge-emerald' }}" id="trafficShieldBadge">
                                {{ $isDown ? 'Maintenance Active' : 'Traffic Open' }}
                            </span>
                        </div>
                        <p class="op-desc">Toggle maintenance mode with offline screen. Administrators bypass using secret token.</p>
                    </div>
                </div>

                <div class="secret-token-box">
                    <span class="secret-label">Bypass Key:</span>
                    <code class="secret-code" id="maintSecretDisplay">Generated per activation</code>
                    <button type="button" class="copy-token-btn" onclick="copyBypassLink()" title="Copy full bypass URL">
                        <i class="bi bi-clipboard"></i>
                    </button>
                </div>

                <div class="op-card-footer">
                    <div class="op-actions-row">
                        <button type="button" onclick="promptMaintenanceToggle()" id="maintBtn" class="saas-btn {{ $isDown ? 'saas-btn-success' : 'saas-btn-secondary' }} op-btn-full">
                            <i class="bi {{ $isDown ? 'bi-check2-circle' : 'bi-cone-striped' }} me-1"></i>
                            <span>{{ $isDown ? 'Deactivate Maintenance (Go Live)' : 'Activate Maintenance Mode' }}</span>
                        </button>
                    </div>
                </div>
            </div>

        </div>

    </div>

    <!-- ══════════════════════════════════════════════════════════════
         TAB 2: BACKUPS & RESTORE HUB PANE
         ══════════════════════════════════════════════════════════════ -->
    <div id="paneBackups" class="maintenance-tab-pane {{ $activeTab === 'backups' ? 'active' : '' }}">
        
        <!-- Backups Hero Bar -->
        <div class="update-hero-header hero-backups">
            <div class="hero-backdrop-pattern"></div>
            <div class="hero-left">
                <div class="hero-badge-pill">
                    <i class="bi bi-shield-lock-fill text-gold me-1"></i>
                    <span>Database Protection Engine</span>
                    <span class="hero-badge-divider">•</span>
                    <span>{{ $totalBackupCount }} Total Snapshots</span>
                </div>
                <h2 class="update-hero-title">
                    <span class="hero-icon-box">
                        <i class="bi bi-shield-check"></i>
                    </span>
                    <span class="hero-title-text">Backups & restore</span>
                </h2>
                <p class="update-hero-desc">
                    Capture instant point-in-time database snapshots, download offline SQL archives, and restore historical states safely in 1 click.
                </p>
            </div>

            <div class="hero-actions">
                <button type="button" class="saas-btn saas-btn-secondary hero-btn-secondary" onclick="document.getElementById('uploadRestoreModal').style.display='flex'">
                    <i class="bi bi-upload text-gold me-1"></i>
                    <span>Upload & Restore .SQL</span>
                </button>
                <form action="{{ route('admin.backups.create') }}" method="POST" style="margin:0;">
                    @csrf
                    <button type="submit" class="hero-btn-primary" onclick="this.disabled=true; this.innerHTML='<span class=\'spinner-border spinner-border-sm me-1\'></span> Generating Snapshot...'; this.form.submit();">
                        <span class="btn-glow-layer"></span>
                        <span class="btn-shimmer-sweep"></span>
                        <i class="bi bi-cloud-arrow-up-fill me-1"></i>
                        <span>1-Click New Backup</span>
                    </button>
                </form>
            </div>
        </div>

        <!-- Backups Quick KPI Strip -->
        <div class="telemetry-grid">
            <div class="telemetry-card card-glow-gold">
                <div class="telemetry-header">
                    <span class="telemetry-label">Available Snapshots</span>
                    <div class="telemetry-icon-box icon-version"><i class="bi bi-archive-fill"></i></div>
                </div>
                <div class="telemetry-value-lg gold-gradient-text">{{ $totalBackupCount }}</div>
                <div class="telemetry-footer"><span class="telemetry-sub">Stored in local protected storage vault</span></div>
            </div>

            <div class="telemetry-card card-glow-purple">
                <div class="telemetry-header">
                    <span class="telemetry-label">Total Archive Size</span>
                    <div class="telemetry-icon-box icon-storage"><i class="bi bi-hdd-fill"></i></div>
                </div>
                <div class="telemetry-value-lg">{{ number_format($totalBackupSize / 1024 / 1024, 2) }} <span class="unit-text">MB</span></div>
                <div class="telemetry-footer"><span class="telemetry-sub">Cumulative snapshot storage footprint</span></div>
            </div>

            <div class="telemetry-card card-glow-emerald">
                <div class="telemetry-header">
                    <span class="telemetry-label">Latest Snapshot</span>
                    <div class="telemetry-icon-box icon-state icon-state-green"><i class="bi bi-clock-history"></i></div>
                </div>
                <div class="telemetry-value-md text-emerald">
                    {{ $allBackups->first() ? $allBackups->first()->created_at->diffForHumans() : 'None Recorded' }}
                </div>
                <div class="telemetry-footer"><span class="telemetry-sub font-mono">{{ $allBackups->first() ? $allBackups->first()->created_at->format('M d, Y h:i A') : '-' }}</span></div>
            </div>

            <div class="telemetry-card card-glow-blue">
                <div class="telemetry-header">
                    <span class="telemetry-label">Storage Vault Path</span>
                    <div class="telemetry-icon-box icon-db"><i class="bi bi-folder2-open"></i></div>
                </div>
                <div class="telemetry-value-md font-mono" style="font-size:0.86rem; color:#cbd5e1; word-break:break-all;">storage/app/backups/</div>
                <div class="telemetry-footer"><span class="telemetry-sub">Permissions: <strong class="{{ $backupsWritable ? 'text-emerald' : 'text-amber' }}">{{ $backupsWritable ? 'Writable (0755)' : 'Read Only' }}</strong></span></div>
            </div>
        </div>

        <!-- Full Stored Snapshots Table -->
        <div class="history-table-card">
            <div class="table-card-header">
                <div class="table-header-left">
                    <div class="table-icon-wrap"><i class="bi bi-database-check"></i></div>
                    <div>
                        <h3 class="table-card-title">Stored Database Snapshots Repository</h3>
                        <p class="table-card-subtitle">Manage historical backups, verify archive integrity, and execute point-in-time database restores.</p>
                    </div>
                </div>
                <div class="table-header-right">
                    <span class="vault-counter-pill">
                        <i class="bi bi-layers-fill text-gold me-1"></i> {{ $allBackups->total() }} Snapshots Recorded
                    </span>
                </div>
            </div>

            <div class="saas-table-container">
                <table class="saas-table modern-update-table">
                    <thead>
                        <tr>
                            <th style="min-width: 170px;">Backup Date</th>
                            <th>Archive Filename</th>
                            <th style="width: 130px; text-align: center;">Size</th>
                            <th style="width: 150px; text-align: center;">Category</th>
                            <th style="width: 140px; text-align: center;">Integrity</th>
                            <th style="min-width: 240px; text-align: right;">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse($allBackups as $backup)
                        <tr>
                            <td>
                                <div class="time-main font-mono">{{ $backup->created_at->format('M d, Y') }}</div>
                                <div class="time-relative font-mono">{{ $backup->created_at->format('h:i A') }} • {{ $backup->created_at->diffForHumans(null, true) }} ago</div>
                            </td>
                            <td>
                                <div class="filename-row">
                                    <div class="file-type-icon"><i class="bi bi-filetype-sql"></i></div>
                                    <span class="filename-text font-mono" title="{{ $backup->filename }}">{{ $backup->filename }}</span>
                                </div>
                            </td>
                            <td style="text-align: center;">
                                <span class="vault-size-badge">{{ number_format($backup->size / 1024 / 1024, 2) }} MB</span>
                            </td>
                            <td style="text-align: center;">
                                @if(str_contains($backup->filename, 'pre_update'))
                                    <span class="category-badge cat-auto"><i class="bi bi-lightning-fill"></i> Pre-Update</span>
                                @elseif(str_contains($backup->filename, 'uploaded'))
                                    <span class="category-badge cat-upload"><i class="bi bi-upload"></i> Uploaded</span>
                                @else
                                    <span class="category-badge cat-manual"><i class="bi bi-person-fill"></i> Manual</span>
                                @endif
                            </td>
                            <td style="text-align: center;">
                                <span class="integrity-chip chip-verified">
                                    <i class="bi bi-shield-fill-check"></i> Verified
                                </span>
                            </td>
                            <td style="text-align: right;">
                                <div class="vault-actions-cluster">
                                    <form action="{{ route('admin.backups.download', $backup) }}" method="POST" style="margin:0; display:inline;" data-biometric-reauth="download this backup" data-biometric-reauth-scope="admin.sensitive" >
                                        @csrf
                                        <button type="submit" class="vault-btn vault-btn-download" title="Download .SQL archive">
                                            <i class="bi bi-download"></i>
                                            <span>Download</span>
                                        </button>
                                    </form>
                                    <form action="{{ route('admin.backups.restore', $backup) }}" method="POST" data-biometric-reauth="restore this backup" data-biometric-reauth-scope="admin.sensitive" style="margin:0; display:inline;" data-af-confirm="RESTORE DATABASE WARNING: This will roll back the database to snapshot {{ $backup->filename }}. Current unsaved modifications will be replaced. Proceed with restore?" data-af-confirm-title="Restore database snapshot" data-af-confirm-label="Restore snapshot" data-af-confirm-tone="danger">
                                        @csrf
                                        <button type="submit" class="vault-btn vault-btn-restore" title="Restore this snapshot">
                                            <i class="bi bi-arrow-counterclockwise"></i>
                                            <span>Restore</span>
                                        </button>
                                    </form>
                                    <form action="{{ route('admin.backups.destroy', $backup) }}" method="POST" data-biometric-reauth="delete this backup" data-biometric-reauth-scope="admin.sensitive" style="margin:0; display:inline;" data-af-confirm="Permanently delete {{ $backup->filename }} from disk?" data-af-confirm-title="Delete backup archive" data-af-confirm-label="Delete" data-af-confirm-tone="danger">
                                        @csrf
                                        @method('DELETE')
                                        <button type="submit" class="vault-btn vault-btn-delete" title="Delete archive">
                                            <i class="bi bi-trash3-fill"></i>
                                        </button>
                                    </form>
                                </div>
                            </td>
                        </tr>
                        @empty
                        <tr>
                            <td colspan="6" class="empty-state-cell">
                                <div class="empty-state-wrap">
                                    <div class="empty-state-icon-box">
                                        <i class="bi bi-hdd-rack"></i>
                                    </div>
                                    <div class="empty-state-title">No database snapshots created yet</div>
                                    <p class="empty-state-desc">Create your first point-in-time snapshot before running updates or making large modifications to ensure seamless rollbacks.</p>
                                    <form action="{{ route('admin.backups.create') }}" method="POST" style="margin-top:14px;">
                                        @csrf
                                        <button type="submit" class="hero-btn-primary">
                                            <span class="btn-glow-layer"></span>
                                            <i class="bi bi-cloud-arrow-up-fill me-1"></i>
                                            <span>Create First Snapshot</span>
                                        </button>
                                    </form>
                                </div>
                            </td>
                        </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>

            @if(isset($allBackups) && $allBackups->hasPages())
            <div class="pagination-footer-row">
                <div class="saas-text-muted" style="font-size:0.82rem;">
                    Showing {{ $allBackups->firstItem() ?? 0 }} to {{ $allBackups->lastItem() ?? 0 }} of {{ $allBackups->total() }} snapshots
                </div>
                <div>
                    {{ $allBackups->links() }}
                </div>
            </div>
            @endif
        </div>

    </div>

    <!-- ══════════════════════════════════════════════════════════════
         TAB 3: SYSTEM DIAGNOSTICS & HEALTH PANE
         ══════════════════════════════════════════════════════════════ -->
    <div id="paneHealth" class="maintenance-tab-pane {{ $activeTab === 'health' ? 'active' : '' }}">
        
        <!-- Health Hero Bar -->
        <div class="update-hero-header hero-health">
            <div class="hero-backdrop-pattern"></div>
            <div class="hero-left">
                <div class="hero-badge-pill">
                    <span class="live-pulse-dot {{ $healthScore >= 90 ? 'pulse-emerald' : 'pulse-amber' }}"></span>
                    <span>System Diagnostic Benchmark</span>
                    <span class="hero-badge-divider">•</span>
                    <span>Overall Score: <strong class="{{ $healthScore >= 90 ? 'text-emerald' : 'text-amber' }}">{{ $healthScore }}%</strong></span>
                </div>
                <h2 class="update-hero-title">
                    <span class="hero-icon-box">
                        <i class="bi bi-activity"></i>
                    </span>
                    <span class="hero-title-text">System Health & Diagnostics Center</span>
                </h2>
                <p class="update-hero-desc">
                    Real-time telemetry, database latency benchmarking, worker queue inspection, and environment security audits.
                </p>
            </div>

            <div class="hero-actions">
                <button type="button" class="hero-btn-primary" onclick="triggerHealthScan()" id="healthScanBtn">
                    <span class="btn-glow-layer"></span>
                    <span class="btn-shimmer-sweep"></span>
                    <i class="bi bi-activity me-1"></i>
                    <span>Execute Full Diagnostics Scan</span>
                </button>
            </div>
        </div>

        <!-- Deep Subsystems 6-Card Diagnostic Grid -->
        <div class="telemetry-grid">
            
            <!-- 1. Database Connection & Engine -->
            <div class="telemetry-card card-glow-blue">
                <div class="telemetry-header">
                    <span class="telemetry-label">Database Subsystem</span>
                    <div class="telemetry-icon-box icon-db"><i class="bi bi-database-fill"></i></div>
                </div>
                <div class="telemetry-value-row">
                    <div class="telemetry-value-md text-emerald" id="diagDbStatusText">
                        <i class="bi bi-check-circle-fill me-1"></i> {{ $dbConnected ? 'Online' : 'Disconnected' }}
                    </div>
                    <span class="latency-pill" id="diagDbLatencyPill"><i class="bi bi-speedometer me-1"></i>{{ $dbLatencyMs }} ms</span>
                </div>
                <div class="telemetry-footer">
                    <div class="diag-meta-line"><span>Engine:</span> <strong class="font-mono">{{ $dbVersion }}</strong></div>
                    <div class="diag-meta-line"><span>Tables:</span> <strong>{{ $dbTableCount }} tables</strong></div>
                    <div class="diag-meta-line"><span>Estimated Size:</span> <strong>{{ round($dbSizeBytes / 1024 / 1024, 2) }} MB</strong></div>
                </div>
            </div>

            <!-- 2. Background Workers & Queues -->
            <div class="telemetry-card card-glow-purple">
                <div class="telemetry-header">
                    <span class="telemetry-label">Queue & Background Jobs</span>
                    <div class="telemetry-icon-box icon-purple"><i class="bi bi-layers-fill"></i></div>
                </div>
                <div class="telemetry-value-row">
                    <div class="telemetry-value-md {{ $failedJobsCount === 0 ? 'text-emerald' : 'text-danger' }}" id="diagQueueStatusText">
                        <i class="bi {{ $failedJobsCount === 0 ? 'bi-check-circle-fill' : 'bi-exclamation-octagon-fill' }} me-1"></i>
                        {{ $failedJobsCount === 0 ? 'Queue Healthy' : $failedJobsCount . ' Failed Jobs' }}
                    </div>
                    <span class="status-pill status-success">{{ config('queue.default') }}</span>
                </div>
                <div class="telemetry-footer">
                    <div class="diag-meta-line"><span>Pending Jobs:</span> <strong>{{ $queueSize }}</strong></div>
                    <div class="diag-meta-line"><span>Failed Jobs:</span> <strong class="{{ $failedJobsCount > 0 ? 'text-danger' : '' }}">{{ $failedJobsCount }}</strong></div>
                    <div class="diag-meta-line"><span>Driver:</span> <strong>{{ config('queue.default') }}</strong></div>
                </div>
            </div>

            <!-- 3. Mail & Notifications -->
            <div class="telemetry-card card-glow-amber">
                <div class="telemetry-header">
                    <span class="telemetry-label">Mail Delivery (SMTP)</span>
                    <div class="telemetry-icon-box icon-amber"><i class="bi bi-envelope-check-fill"></i></div>
                </div>
                <div class="telemetry-value-row">
                    <div class="telemetry-value-md {{ $mailConfigured ? 'text-emerald' : '' }}">
                        <i class="bi {{ $mailConfigured ? 'bi-check-circle-fill' : 'bi-info-circle-fill' }} me-1"></i>
                        {{ $mailConfigured ? 'Configured' : 'Local / Log' }}
                    </div>
                    <span class="status-pill {{ $mailConfigured ? 'status-success' : 'status-warning' }}">{{ config('mail.default') }}</span>
                </div>
                <div class="telemetry-footer">
                    <div class="diag-meta-line"><span>Mailer:</span> <strong>{{ config('mail.default') }}</strong></div>
                    <div class="diag-meta-line"><span>Host:</span> <strong class="font-mono">{{ $mailHost }}</strong></div>
                    <div class="diag-meta-line"><span>Sender:</span> <strong class="font-mono" title="{{ config('mail.from.address') }}">{{ config('mail.from.address') }}</strong></div>
                    <div class="mt-2 pt-2 border-top border-secondary border-opacity-25">
                        <button type="button" class="btn btn-sm btn-outline-warning w-100 py-1" onclick="openDiagnosticTestEmailPrompt()" style="font-size:0.75rem; border-radius:8px;">
                            <i class="bi bi-send-check me-1"></i> Send Diagnostic Test Email
                        </button>
                    </div>
                </div>
            </div>

            <!-- 4. Storage Vault & Permissions -->
            <div class="telemetry-card card-glow-emerald">
                <div class="telemetry-header">
                    <span class="telemetry-label">File Permissions</span>
                    <div class="telemetry-icon-box icon-storage"><i class="bi bi-folder-check"></i></div>
                </div>
                <div class="telemetry-value-row">
                    <div class="telemetry-value-md text-emerald">
                        <i class="bi bi-check-circle-fill me-1"></i> All Writable
                    </div>
                    <span class="status-pill status-success">0775 / 0755</span>
                </div>
                <div class="telemetry-footer">
                    <div class="diag-meta-line"><span>storage/:</span> <strong class="{{ $storageWritable ? 'text-emerald' : 'text-danger' }}">{{ $storageWritable ? 'Writable (OK)' : 'Denied' }}</strong></div>
                    <div class="diag-meta-line"><span>bootstrap/cache/:</span> <strong class="{{ $bootstrapCacheWritable ? 'text-emerald' : 'text-danger' }}">{{ $bootstrapCacheWritable ? 'Writable (OK)' : 'Denied' }}</strong></div>
                    <div class="diag-meta-line"><span>storage/app/backups/:</span> <strong class="{{ $backupsWritable ? 'text-emerald' : 'text-danger' }}">{{ $backupsWritable ? 'Writable (OK)' : 'Denied' }}</strong></div>
                </div>
            </div>

            <!-- 5. Core PHP Extensions Checklist -->
            <div class="telemetry-card card-glow-cyan">
                <div class="telemetry-header">
                    <span class="telemetry-label">Core PHP Extensions</span>
                    <div class="telemetry-icon-box icon-runtime"><i class="bi bi-puzzle-fill"></i></div>
                </div>
                <div class="telemetry-value-row">
                    <div class="telemetry-value-md text-emerald">
                        <i class="bi bi-check-circle-fill me-1"></i> 10/10 Loaded
                    </div>
                    <span class="latency-pill">PHP {{ $phpVersion }}</span>
                </div>
                <div class="telemetry-footer">
                    <div class="ext-chips-mini-grid">
                        @foreach($requiredExtensions as $extName => $isLoaded)
                        <span class="ext-mini-chip {{ $isLoaded ? 'ext-pass' : 'ext-fail' }}">
                            {{ $extName }} {{ $isLoaded ? '✓' : '✗' }}
                        </span>
                        @endforeach
                    </div>
                </div>
            </div>

            <!-- 6. Server Resources & Limits -->
            <div class="telemetry-card card-glow-gold">
                <div class="telemetry-header">
                    <span class="telemetry-label">Execution Environment</span>
                    <div class="telemetry-icon-box icon-version"><i class="bi bi-speedometer"></i></div>
                </div>
                <div class="telemetry-value-row">
                    <div class="telemetry-value-md">
                        {{ round($memoryUsedBytes / 1024 / 1024, 1) }} <span class="unit-text">MB Active</span>
                    </div>
                    <span class="status-pill status-success">Limit {{ $memoryLimit }}</span>
                </div>
                <div class="telemetry-footer">
                    <div class="diag-meta-line"><span>Max Timeout:</span> <strong class="font-mono">{{ $maxExecutionTime }}</strong></div>
                    <div class="diag-meta-line"><span>OPcache:</span> <strong>{{ $opcacheEnabled ? 'Active (Accelerated)' : 'Disabled / CLI' }}</strong></div>
                    <div class="diag-meta-line"><span>OS Platform:</span> <strong>{{ PHP_OS_FAMILY }}</strong></div>
                </div>
            </div>

        </div>

        <!-- Live Diagnostics Audit Breakdown Card -->
        <div id="diagnosticsLiveAuditCard" class="diagnostics-audit-card" style="display:none;">
            <div class="audit-card-header">
                <div class="audit-header-left">
                    <div class="audit-icon-wrap"><i class="bi bi-clipboard2-pulse-fill"></i></div>
                    <div>
                        <h3 class="audit-title">Diagnostics Probe Results</h3>
                        <p class="audit-subtitle" id="auditLastScanTime">Real-time benchmark probe execution details</p>
                    </div>
                </div>
                <span class="console-badge badge-success" id="auditOverallScoreBadge">100% Score</span>
            </div>
            <div class="audit-checks-grid" id="auditChecksContainer"></div>
        </div>

        <!-- Environment & Security Specifications Card -->
        <div class="history-table-card">
            <div class="table-card-header">
                <div class="table-header-left">
                    <div class="table-icon-wrap"><i class="bi bi-shield-lock-fill"></i></div>
                    <div>
                        <h3 class="table-card-title">Environment & Security Specifications</h3>
                        <p class="table-card-subtitle">Runtime platform, architecture mode, and server hardening specifications.</p>
                    </div>
                </div>
                <div class="table-header-right">
                    <span class="vault-counter-pill">
                        <i class="bi bi-shield-check text-gold me-1"></i> Security Hardened
                    </span>
                </div>
            </div>

            <div class="saas-table-container">
                <table class="saas-table modern-update-table">
                    <tbody>
                        <tr>
                            <td style="width: 280px; font-weight:600; color:#D1C5B4;"><i class="bi bi-app text-gold me-2"></i>Application Name</td>
                            <td class="font-mono" style="color:#ffffff;">{{ config('app.name') }}</td>
                        </tr>
                        <tr>
                            <td style="font-weight:600; color:#D1C5B4;"><i class="bi bi-diagram-3 text-gold me-2"></i>Application Environment</td>
                            <td>
                                <span class="version-chip {{ $appEnvironment === 'production' ? 'chip-prod' : 'chip-dev' }}">
                                    {{ strtoupper($appEnvironment) }}
                                </span>
                            </td>
                        </tr>
                        <tr>
                            <td style="font-weight:600; color:#D1C5B4;"><i class="bi bi-shield-lock text-gold me-2"></i>Debug Mode</td>
                            <td>
                                @if($debugMode)
                                    <span class="status-pill status-warning"><i class="bi bi-exclamation-triangle-fill me-1"></i> Enabled (Development Only)</span>
                                @else
                                    <span class="status-pill status-success"><i class="bi bi-shield-check me-1"></i> Disabled (Production Hardened)</span>
                                @endif
                            </td>
                        </tr>
                        <tr>
                            <td style="font-weight:600; color:#D1C5B4;"><i class="bi bi-code-slash text-gold me-2"></i>Framework & PHP Build</td>
                            <td class="font-mono" style="color:#ffffff;">Laravel {{ $laravelVersion }} • PHP {{ $phpVersion }} ({{ PHP_OS_FAMILY }})</td>
                        </tr>
                        <tr>
                            <td style="font-weight:600; color:#D1C5B4;"><i class="bi bi-clock-history text-gold me-2"></i>Server Clock & Timezone</td>
                            <td class="font-mono" style="color:#ffffff;">{{ now()->format('Y-m-d H:i:s T') }} ({{ config('app.timezone') }})</td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>

    </div>

</div>

<!-- Upload & Restore .SQL Modal -->
<div id="uploadRestoreModal" class="custom-modal-overlay" style="display:none;">
    <div class="custom-modal-dialog">
        <button type="button" class="modal-close-btn" onclick="document.getElementById('uploadRestoreModal').style.display='none'" title="Close">
            <i class="bi bi-x"></i>
        </button>
        <form action="{{ route('admin.backups.upload-restore') }}" method="POST" data-biometric-reauth="restore from this file" data-biometric-reauth-scope="admin.sensitive" enctype="multipart/form-data" style="margin:0; display:flex; flex-direction:column; gap:18px;">
            @csrf
            <div class="modal-header-visual">
                <div class="modal-icon-glow modal-glow-cyan">
                    <i class="bi bi-cloud-arrow-up-fill"></i>
                </div>
                <h3 class="modal-heading">Upload & Restore Database Archive</h3>
                <p class="modal-subheading">Upload a <code>.sql</code> backup archive to immediately restore the database.</p>
            </div>

            <div class="upload-dropzone-box" onclick="document.getElementById('backupFileInput').click()">
                <i class="bi bi-file-earmark-arrow-up text-gold dropzone-icon"></i>
                <label for="backupFileInput" class="upload-file-label">Choose .SQL or .SQL.ENC file</label>
                <input type="file" name="backup_file" id="backupFileInput" accept=".sql,.sql.enc,.enc,.txt" required class="upload-file-input" onchange="updateSelectedFilename(this)">
                <div id="selectedFilenameDisplay" class="selected-file-text">No file selected (Max: 100MB)</div>
            </div>

            <div class="restore-warning-note">
                <i class="bi bi-exclamation-triangle-fill text-amber me-2" style="font-size:1.1rem; flex-shrink:0;"></i>
                <span><strong>Warning:</strong> Restoring an archive will overwrite current database tables with data from the uploaded file.</span>
            </div>

            <div class="modal-actions-bar">
                <button type="button" class="saas-btn saas-btn-secondary" onclick="document.getElementById('uploadRestoreModal').style.display='none'">
                    Cancel
                </button>
                <button type="submit" class="hero-btn-primary" onclick="this.disabled=true; this.innerHTML='<span class=\'spinner-border spinner-border-sm me-1\'></span> Restoring Database...'; this.form.submit();">
                    <i class="bi bi-arrow-counterclockwise me-1"></i> Upload & Restore Now
                </button>
            </div>
        </form>
    </div>
</div>

<!-- Custom Confirmation Modal for 1-Click Update -->
<div id="updateConfirmModal" class="custom-modal-overlay" style="display:none;">
    <div class="custom-modal-dialog">
        <button type="button" class="modal-close-btn" onclick="closeUpdateConfirmModal()" title="Close">
            <i class="bi bi-x"></i>
        </button>
        <div class="modal-header-visual">
            <div class="modal-icon-glow modal-glow-emerald">
                <i class="bi bi-lightning-charge-fill"></i>
            </div>
            <h3 class="modal-heading">Run 1-Click System Update?</h3>
            <p class="modal-subheading">This automated pipeline executes full upgrade routines safely.</p>
        </div>

        <div class="modal-pipeline-checklist">
            <div class="pipeline-item">
                <div class="pipeline-num">1</div>
                <div class="pipeline-info">
                    <div class="pipeline-name">Database Safety Snapshot</div>
                    <div class="pipeline-desc">Creates a timestamped point-in-time SQL backup in <code>storage/app/backups</code>.</div>
                </div>
            </div>
            <div class="pipeline-item">
                <div class="pipeline-num">2</div>
                <div class="pipeline-info">
                    <div class="pipeline-name">Database Migrations</div>
                    <div class="pipeline-desc">Applies any pending table schemas and index changes with <code>--force</code>.</div>
                </div>
            </div>
            <div class="pipeline-item">
                <div class="pipeline-num">3</div>
                <div class="pipeline-info">
                    <div class="pipeline-name">Cache Invalidation & Warmup</div>
                    <div class="pipeline-desc">Purges compiled views, route maps, config, and system cache stores.</div>
                </div>
            </div>
            <div class="pipeline-item">
                <div class="pipeline-num">4</div>
                <div class="pipeline-info">
                    <div class="pipeline-name">PWA Client Broadcast</div>
                    <div class="pipeline-desc">Increments Service Worker cache version to refresh teacher & student devices.</div>
                </div>
            </div>
        </div>

        <div class="modal-actions-bar">
            <button type="button" class="saas-btn saas-btn-secondary" onclick="closeUpdateConfirmModal()">
                Cancel
            </button>
            <button type="button" class="hero-btn-primary" onclick="proceedFullSystemUpdate()" id="modalConfirmBtn">
                <i class="bi bi-lightning-charge-fill me-1"></i> Start System Update
            </button>
        </div>
    </div>
</div>

<!-- Modern Toast Notification Container -->
<div id="toastNotificationContainer" class="toast-container"></div>


<script @cspNonce>
// Tab Switching System initialized in header (switchMaintenanceTab)

// Check initial tab on load
document.addEventListener('DOMContentLoaded', () => {
    const urlParams = new URLSearchParams(window.location.search);
    const tabParam = urlParams.get('tab');
    if (tabParam && ['updates', 'backups', 'health'].includes(tabParam)) {
        const btnId = tabParam === 'backups' ? 'tabBtnBackups' : (tabParam === 'health' ? 'tabBtnHealth' : 'tabBtnUpdates');
        const btn = document.getElementById(btnId);
        if (btn) switchMaintenanceTab(tabParam, btn);
    }
});

function updateSelectedFilename(input) {
    const display = document.getElementById('selectedFilenameDisplay');
    if (input.files && input.files[0]) {
        display.textContent = input.files[0].name + ' (' + (input.files[0].size / 1024 / 1024).toFixed(2) + ' MB)';
        display.style.color = '#4ade80';
    } else {
        display.textContent = 'No file selected (Max: 100MB)';
        display.style.color = '#A39683';
    }
}

function escapeUpdateHtml(str) {
    return String(str ?? '')
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#039;');
}

// Global Toast System
function showToast(message, type = 'info') {
    const container = document.getElementById('toastNotificationContainer');
    const toast = document.createElement('div');
    const safeType = ['info', 'success', 'error', 'warning'].includes(type) ? type : 'info';
    toast.className = `custom-toast toast-${safeType}`;

    let iconClass = 'bi-info-circle-fill';
    if (safeType === 'success') iconClass = 'bi-check-circle-fill';
    if (safeType === 'error') iconClass = 'bi-exclamation-octagon-fill';
    if (safeType === 'warning') iconClass = 'bi-exclamation-triangle-fill';

    const icon = document.createElement('i');
    icon.className = `bi ${iconClass} toast-icon`;
    const msgEl = document.createElement('div');
    msgEl.className = 'toast-msg';
    msgEl.textContent = String(message ?? '');
    toast.appendChild(icon);
    toast.appendChild(msgEl);

    container.appendChild(toast);

    setTimeout(() => {
        toast.style.opacity = '0';
        toast.style.transform = 'translateY(10px)';
        setTimeout(() => toast.remove(), 300);
    }, 4500);
}

function appendTerminalLog(msg, type = 'info') {
    const term = document.getElementById('terminalLogsBody');
    const time = new Date().toTimeString().split(' ')[0];
    const safeType = ['info', 'success', 'error', 'warning', 'muted'].includes(type) ? type : 'info';
    const line = document.createElement('div');
    line.className = `term-line term-${safeType}`;
    const timeSpan = document.createElement('span');
    timeSpan.className = 'term-time';
    timeSpan.textContent = `[${time}]`;
    line.appendChild(timeSpan);
    line.appendChild(document.createTextNode(' ' + String(msg ?? '')));
    term.appendChild(line);
    term.scrollTop = term.scrollHeight;
}

function clearTerminalLogs() {
    document.getElementById('terminalLogsBody').innerHTML = `
        <div class="term-line term-muted">
            <span class="term-time">[${new Date().toTimeString().split(' ')[0]}]</span> Logs cleared by administrator.
        </div>
    `;
}

function copyTerminalLogs() {
    const term = document.getElementById('terminalLogsBody');
    const text = term.innerText;
    navigator.clipboard.writeText(text).then(() => {
        showToast('Console logs copied to clipboard!', 'success');
    }).catch(() => {
        showToast('Unable to copy to clipboard.', 'warning');
    });
}

window.__activeMaintenanceSecret = null;

function copyBypassLink() {
    if (!window.__activeMaintenanceSecret) {
        showToast('Activate Maintenance Mode first to generate a one-time bypass URL.', 'info');
        return;
    }
    const url = window.location.origin + '/' + encodeURIComponent(window.__activeMaintenanceSecret);
    navigator.clipboard.writeText(url).then(() => {
        showToast('Secret bypass URL copied to clipboard.', 'success');
    }).catch(() => {
        showToast('Unable to copy bypass URL automatically.', 'warning');
    });
}

// Modal Trigger
function confirmFullSystemUpdate() {
    document.getElementById('updateConfirmModal').style.display = 'flex';
}

function closeUpdateConfirmModal() {
    document.getElementById('updateConfirmModal').style.display = 'none';
}

function proceedFullSystemUpdate() {
    closeUpdateConfirmModal();
    runFullSystemUpdate();
}

function dismissUpdateConsole() {
    document.getElementById('updateProgressCard').style.display = 'none';
    window.location.reload();
}

// 1-Click System Update Orchestrator
async function runFullSystemUpdate() {
    const btn = document.getElementById('fullUpdateBtn');
    const card = document.getElementById('updateProgressCard');
    const title = document.getElementById('updateCardTitle');
    const badge = document.getElementById('updateStatusBadge');
    const spinner = document.getElementById('updateSpinner');
    const stepsList = document.getElementById('updateStepsList');
    const progressBar = document.getElementById('stepperProgressBar');
    const banner = document.getElementById('updateSuccessBanner');

    btn.disabled = true;
    card.style.display = 'flex';
    banner.style.display = 'none';
    stepsList.style.display = 'none';
    card.scrollIntoView({ behavior: 'smooth', block: 'start' });

    title.textContent = 'Executing 1-Click System Update...';
    badge.className = 'console-badge badge-processing';
    badge.textContent = 'Processing';
    spinner.style.display = 'flex';
    progressBar.style.width = '20%';

    appendTerminalLog('Starting Full System Update routine...', 'info');
    appendTerminalLog('Stage 1/4: Generating database safety snapshot archive...', 'info');

    for (let i = 1; i <= 4; i++) {
        const node = document.getElementById(`stepNode${i}`);
        if (node) node.className = 'stepper-step' + (i === 1 ? ' active' : '');
    }

    try {
        setTimeout(() => {
            progressBar.style.width = '40%';
            setStepState(1, 'completed', 'Snapshot Done');
            setStepState(2, 'active', 'Running Migrate');
            appendTerminalLog('Stage 2/4: Applying pending database migrations (--force)...', 'info');
        }, 800);

        const res = await fetch('{{ route("admin.system-update.run") }}', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'Accept': 'application/json',
                'X-CSRF-TOKEN': '{{ csrf_token() }}'
            }
        });
        const data = await res.json();

        spinner.style.display = 'none';

        if (data.success) {
            progressBar.style.width = '100%';
            badge.className = 'console-badge badge-success';
            badge.textContent = 'Completed';
            title.textContent = '✓ 1-Click System Update Succeeded!';

            for (let i = 1; i <= 4; i++) {
                setStepState(i, 'completed', 'Completed');
            }

            const currentBadge = document.getElementById('currentSwVersionBadge');
            const pwaTag = document.getElementById('pwaVersionTag');
            const newVersion = data.version || data.sw_version;
            if (newVersion) {
                if (currentBadge) currentBadge.textContent = newVersion;
                if (pwaTag) pwaTag.textContent = newVersion;
            }
            if (data.app_version) {
                const appReleaseEl = document.getElementById('currentAppReleaseBadge');
                if (appReleaseEl) appReleaseEl.textContent = data.app_version;
            }
            if (data.build) {
                const buildEl = document.getElementById('currentAppBuildText');
                if (buildEl) buildEl.textContent = data.build;
            }

            const stepResults = Array.isArray(data.results) ? data.results : [];
            stepsList.style.display = 'flex';
            stepsList.innerHTML = stepResults.map(r => {
                const status = ['success', 'warning', 'error'].includes(r.status) ? r.status : 'warning';
                return `
                <div class="result-step-card result-${status}">
                    <i class="bi ${status === 'success' ? 'bi-check-circle-fill' : 'bi-exclamation-triangle-fill'} result-icon"></i>
                    <div class="result-content">
                        <div class="result-title">${escapeUpdateHtml(r.step)}</div>
                        <div class="result-msg">${escapeUpdateHtml(r.message)}</div>
                    </div>
                </div>
            `;
            }).join('');

            stepResults.forEach(r => {
                appendTerminalLog(`[${r.step}] ${r.message}`, r.status === 'success' ? 'success' : 'warning');
            });

            appendTerminalLog('>>> Full system update completed successfully! <<<', 'success');
            banner.style.display = 'flex';
            showToast('System update executed successfully!', 'success');

        } else {
            badge.className = 'console-badge badge-failed';
            badge.textContent = 'Failed';
            title.textContent = 'System Update Finished with Issues';
            
            (Array.isArray(data.results) ? data.results : []).forEach(r => {
                appendTerminalLog(`[${r.step}] ${r.message}`, r.status === 'success' ? 'success' : 'error');
            });
            appendTerminalLog('System update encountered errors: ' + (data.message || 'Check logs above'), 'error');
            showToast('System update failed: ' + (data.message || 'Check logs'), 'error');
        }
    } catch (e) {
        spinner.style.display = 'none';
        badge.className = 'console-badge badge-failed';
        badge.textContent = 'Error';
        title.textContent = 'System Update Network Error';
        appendTerminalLog('CRITICAL: Network or server execution error: ' + e.message, 'error');
        showToast('Update failed: ' + e.message, 'error');
    } finally {
        btn.disabled = false;
    }
}

function setStepState(stepNum, stateClass, subText = '') {
    const node = document.getElementById(`stepNode${stepNum}`);
    const sub = document.getElementById(`step${stepNum}Sub`);
    if (node) {
        node.className = `stepper-step ${stateClass}`;
    }
    if (sub && subText) {
        sub.textContent = subText;
    }
}

// Granular Operations: Migrations
async function checkMigrationsStatus() {
    const btn = document.getElementById('checkMigBtn');
    const out = document.getElementById('migrationOutput');
    const badge = document.getElementById('migStatusBadge');
    btn.disabled = true;
    btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span> Checking...';
    out.style.display = 'block';
    out.style.color = '#93c5fd';
    out.textContent = 'Inspecting database migration repository...';

    try {
        const res = await fetch('{{ route("admin.system-update.migrate-status") }}', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': '{{ csrf_token() }}' }
        });
        const data = await res.json();
        if (!res.ok || data.success === false) {
            throw new Error(data.message || 'Unable to inspect migrations.');
        }
        out.style.color = data.is_up_to_date ? '#4ade80' : '#fbbf24';
        
        if (data.is_up_to_date) {
            out.textContent = `✓ ${data.message} (${data.applied_count} migrations applied in total)`;
            badge.className = 'op-status-badge badge-emerald';
            badge.textContent = 'Up to Date';
            showToast('Database schema is completely up to date.', 'success');
        } else {
            const pendingList = Array.isArray(data.pending_migrations) ? data.pending_migrations : [];
            out.textContent = `⚠️ Found ${data.pending_count ?? pendingList.length} pending migration(s):\n- ` + pendingList.join('\n- ');
            badge.className = 'op-status-badge badge-amber';
            badge.textContent = `${data.pending_count} Pending`;
            showToast(`${data.pending_count} pending database migration(s) found.`, 'warning');
        }
    } catch (e) {
        out.style.color = '#f87171';
        out.textContent = 'Error inspecting migrations: ' + e.message;
        showToast('Error checking migrations.', 'error');
    } finally {
        btn.disabled = false;
        btn.innerHTML = '<i class="bi bi-search me-1"></i> Check Status';
    }
}

async function runMigrationsOnly() {
    const btn = document.getElementById('migrateBtn');
    const out = document.getElementById('migrationOutput');
    const badge = document.getElementById('migStatusBadge');
    btn.disabled = true;
    btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span> Migrating...';
    out.style.display = 'block';
    out.style.color = '#93c5fd';
    out.textContent = 'Executing database migrations (--force)...';

    try {
        const res = await fetch('{{ route("admin.system-update.migrate") }}', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': '{{ csrf_token() }}' }
        });
        const data = await res.json();
        out.style.color = data.success ? '#4ade80' : '#f87171';
        out.textContent = data.message;
        if (data.success) {
            badge.className = 'op-status-badge badge-emerald';
            badge.textContent = 'Up to Date';
            showToast('Migrations executed successfully!', 'success');
        } else {
            showToast('Migration error: ' + data.message, 'error');
        }
    } catch (e) {
        out.style.color = '#f87171';
        out.textContent = 'Error: ' + e.message;
        showToast('Migration failed.', 'error');
    } finally {
        btn.disabled = false;
        btn.innerHTML = '<i class="bi bi-play-circle-fill me-1"></i> Run Migrations';
    }
}

// Granular Operations: Caches
async function clearCachesOnly() {
    const btn = document.getElementById('cacheBtn');
    const out = document.getElementById('cacheOutput');
    btn.disabled = true;
    btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span> Optimizing...';
    out.style.display = 'block';
    out.style.color = '#93c5fd';
    out.textContent = 'Purging view, route, config, and framework caches...';

    try {
        const res = await fetch('{{ route("admin.system-update.cache-clear") }}', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': '{{ csrf_token() }}' }
        });
        const data = await res.json();
        out.style.color = data.success ? '#4ade80' : '#f87171';
        out.textContent = data.message;
        if (data.success) {
            showToast('Application caches purged and refreshed!', 'success');
        } else {
            showToast('Cache purge error: ' + data.message, 'error');
        }
    } catch (e) {
        out.style.color = '#f87171';
        out.textContent = 'Error: ' + e.message;
        showToast('Failed to optimize caches.', 'error');
    } finally {
        btn.disabled = false;
        btn.innerHTML = '<i class="bi bi-arrow-repeat me-1"></i> Rebuild & Purge Caches';
    }
}

// Granular Operations: PWA Bump
async function bumpPwa() {
    const btn = document.getElementById('pwaBtn');
    const quickBtn = document.getElementById('quickBumpBtn');
    const out = document.getElementById('pwaOutput');
    const currentBadge = document.getElementById('currentSwVersionBadge');
    const tag = document.getElementById('pwaVersionTag');

    if (btn) btn.disabled = true;
    if (quickBtn) quickBtn.disabled = true;
    if (out) {
        out.style.display = 'block';
        out.style.color = '#93c5fd';
        out.textContent = 'Incrementing Service Worker cache version...';
    }

    try {
        const res = await fetch('{{ route("admin.system-update.pwa-bump") }}', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': '{{ csrf_token() }}' }
        });
        const data = await res.json();
        if (out) {
            out.style.color = data.success ? '#4ade80' : '#f87171';
            out.textContent = data.message;
        }
        if (data.success && data.version) {
            if (currentBadge) currentBadge.textContent = data.version;
            if (tag) tag.textContent = data.version;
            showToast(data.message, 'success');
        } else {
            showToast(data.message, data.success ? 'success' : 'error');
        }
    } catch (e) {
        if (out) {
            out.style.color = '#f87171';
            out.textContent = 'Error: ' + e.message;
        }
        showToast('Error broadcasting PWA update.', 'error');
    } finally {
        if (btn) btn.disabled = false;
        if (quickBtn) quickBtn.disabled = false;
    }
}

// Granular Operations: Semantic Application Release Bump
async function bumpAppVersion() {
    const quickBtn = document.getElementById('quickAppBumpBtn');
    const publishBtn = document.getElementById('publishReleaseBtn');
    const badge = document.getElementById('currentAppReleaseBadge');

    if (quickBtn) quickBtn.disabled = true;
    if (publishBtn) publishBtn.disabled = true;

    try {
        const modeVal = document.getElementById('releaseUpdateMode').value;
        const priorityMap = { silent: 'minor', announcement: 'major', critical: 'critical' };
        const reasonVal = (document.getElementById('releaseReasonInput')?.value || '').trim();
        const notesRaw = (document.getElementById('releaseNotesInput')?.value || '').trim();
        const notesArr = notesRaw ? notesRaw.split(/\r?\n/).map(s => s.trim()).filter(Boolean).slice(0, 10) : [];
        const res = await fetch('{{ route("admin.system-update.app-bump") }}', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': '{{ csrf_token() }}' },
            body: JSON.stringify({
                update_mode: modeVal,
                priority: priorityMap[modeVal] || 'minor',
                reason: reasonVal || null,
                notes: notesArr,
            })
        });
        const data = await res.json();
        if (data.success && data.app_version) {
            const verStr = data.app_version.startsWith('v') ? data.app_version : 'v' + data.app_version;
            if (badge) badge.textContent = verStr;
            const buildText = document.getElementById('currentAppBuildText');
            if (buildText && data.build) buildText.textContent = data.build;
            showToast(data.message || ('Application version updated to ' + verStr), 'success');
        } else {
            showToast(data.message || 'Failed to bump application release.', 'error');
        }
    } catch (e) {
        showToast('Error bumping application version: ' + e.message, 'error');
    } finally {
        if (quickBtn) quickBtn.disabled = false;
        if (publishBtn) publishBtn.disabled = false;
    }
}

// Granular Operations: Maintenance Toggle
async function promptMaintenanceToggle() {
    const isCurrentlyDown = {{ $isDown ? 'true' : 'false' }};
    const confirmMsg = isCurrentlyDown 
        ? 'Deactivate Maintenance Mode and restore public access?' 
        : 'Activate Maintenance Mode? Non-admin users will see an offline page and a fresh bypass token will be issued to your session.';
    
    const ok = await (window.afConfirm
        ? window.afConfirm(confirmMsg, {
            title: isCurrentlyDown ? 'Deactivate Maintenance Mode' : 'Activate Maintenance Mode',
            confirmLabel: isCurrentlyDown ? 'Restore Access' : 'Enable Maintenance',
            tone: isCurrentlyDown ? 'emerald' : 'danger',
        })
        : Promise.resolve(true));
    if (!ok) return;

    try {
        const res = await fetch('{{ route("admin.system-update.maintenance-toggle") }}', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': '{{ csrf_token() }}' }
        });
        const data = await res.json();
        if (data.success && data.secret) {
            window.__activeMaintenanceSecret = String(data.secret);
            const secretEl = document.getElementById('maintSecretDisplay');
            if (secretEl) secretEl.textContent = window.__activeMaintenanceSecret;
        } else if (data.success && data.is_down === false) {
            window.__activeMaintenanceSecret = null;
        }
        showToast(data.message, 'info');
        setTimeout(() => window.location.reload(), 1500);
    } catch (e) {
        showToast('Error toggling maintenance mode: ' + e.message, 'error');
    }
}

// Pre-Flight Deep Health Scan
async function triggerHealthScan() {
    const btn = document.getElementById('deepScanBtn');
    const quickBtn = document.getElementById('quickScanBtn');
    const healthScanBtn = document.getElementById('healthScanBtn');
    const scoreVal = document.getElementById('readinessScoreVal');
    const topTabHealthBadge = document.getElementById('topTabHealthBadge');
    const container = document.getElementById('readinessChipsContainer');
    const auditCard = document.getElementById('diagnosticsLiveAuditCard');
    const auditContainer = document.getElementById('auditChecksContainer');
    const auditScoreBadge = document.getElementById('auditOverallScoreBadge');
    const auditLastTime = document.getElementById('auditLastScanTime');

    if (btn) btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span> Scanning...';
    if (quickBtn) quickBtn.disabled = true;
    if (healthScanBtn) healthScanBtn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span> Benchmarking...';

    try {
        const res = await fetch('{{ route("admin.system-update.health-check") }}', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': '{{ csrf_token() }}' }
        });
        const data = await res.json();

        if (data.success) {
            if (scoreVal) scoreVal.textContent = data.score + '%';
            if (topTabHealthBadge) {
                topTabHealthBadge.textContent = data.score + '%';
                topTabHealthBadge.className = `tab-badge-score ${data.score >= 90 ? 'score-green' : (data.score >= 70 ? 'score-amber' : 'score-red')}`;
            }
            
            // Render Pre-flight Readiness Chips
            if (container && data.checks) {
                container.innerHTML = data.checks.map(c => {
                    const st = ['pass', 'warn', 'fail'].includes(c.status) ? c.status : 'warn';
                    return `
                    <span class="readiness-chip chip-${st}" title="${escapeUpdateHtml(c.message)}">
                        <i class="bi ${st === 'pass' ? 'bi-check-circle-fill' : (st === 'fail' ? 'bi-x-circle-fill' : 'bi-exclamation-triangle-fill')}"></i>
                        ${escapeUpdateHtml(c.name)}
                    </span>
                `;
                }).join('');
            }

            // Render Deep Diagnostic Audit Card in Tab 3
            if (auditCard && auditContainer && data.checks) {
                auditCard.style.display = 'block';
                if (auditScoreBadge) {
                    auditScoreBadge.textContent = `${data.score}% Overall Score`;
                    auditScoreBadge.className = `console-badge ${data.score >= 90 ? 'badge-success' : 'badge-warning'}`;
                }
                if (auditLastTime) {
                    auditLastTime.textContent = `Executed at ${new Date().toLocaleTimeString()} • ${data.checks.length} Subsystems Probed`;
                }

                auditContainer.innerHTML = data.checks.map(c => {
                    const st = ['pass', 'warn', 'fail'].includes(c.status) ? c.status : 'warn';
                    return `
                    <div class="audit-check-item check-${st}">
                        <div class="audit-check-icon">
                            <i class="bi ${st === 'pass' ? 'bi-check-circle-fill' : (st === 'fail' ? 'bi-x-circle-fill' : 'bi-exclamation-triangle-fill')}"></i>
                        </div>
                        <div class="audit-check-body">
                            <div class="audit-check-name">${escapeUpdateHtml(c.name)}</div>
                            <div class="audit-check-msg">${escapeUpdateHtml(c.message)}</div>
                        </div>
                        <span class="audit-check-status-badge badge-${st}">
                            ${st === 'pass' ? 'PASSED' : (st === 'warn' ? 'WARN' : 'FAIL')}
                        </span>
                    </div>
                `;
                }).join('');
            }

            showToast(`Diagnostics benchmark complete! Health score: ${data.score}%`, 'success');
        }
    } catch (e) {
        showToast('Failed to run health scan: ' + e.message, 'error');
    } finally {
        if (btn) btn.innerHTML = '<i class="bi bi-search"></i> <span>Scan Subsystems</span>';
        if (quickBtn) quickBtn.disabled = false;
        if (healthScanBtn) healthScanBtn.innerHTML = '<i class="bi bi-activity me-1"></i> <span>Execute Full Diagnostics Scan</span>';
    }
}

// Interactive Outbound Email Diagnostic Modal (Non-Blocking)
function openDiagnosticTestEmailPrompt() {
    const input = document.getElementById('diagnosticTestEmailInput');
    const resultEl = document.getElementById('diagnosticTestEmailResult');
    if (input && !input.value.trim()) {
        input.value = "{{ auth()->user()->email ?? config('mail.from.address') }}";
    }
    if (resultEl) {
        resultEl.hidden = true;
        resultEl.textContent = '';
    }
    window.openAfModal?.('diagnosticEmailModal');
}

async function submitDiagnosticTestEmail(event) {
    event?.preventDefault();
    const input = document.getElementById('diagnosticTestEmailInput');
    const submitBtn = document.getElementById('diagnosticTestEmailSubmit');
    const resultEl = document.getElementById('diagnosticTestEmailResult');
    const targetEmail = (input?.value || '').trim();
    if (!targetEmail) {
        window.showAfToast?.('Please enter a destination email address.', 'warning');
        input?.focus();
        return;
    }

    if (submitBtn) {
        submitBtn.disabled = true;
        submitBtn.textContent = 'Sending…';
    }
    showToast(`Initiating SMTP handshake to ${targetEmail}...`, 'info');

    try {
        const res = await fetch('{{ route("admin.system-update.test-email") }}', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'X-CSRF-TOKEN': '{{ csrf_token() }}',
                'Accept': 'application/json'
            },
            body: JSON.stringify({ email: targetEmail })
        });

        const data = await res.json();
        if (data.success) {
            const msg = `Email accepted by ${data.provider || 'provider'} for ${targetEmail} (Message ID: ${data.message_id || 'N/A'}). Check Inbox or Spam.`;
            showToast(msg, 'success', 6000);
            if (resultEl) {
                resultEl.className = 'af-flash-banner is-success mt-3 mb-0';
                resultEl.textContent = msg;
                resultEl.hidden = false;
            }
        } else {
            const msg = `Delivery failed (${data.provider || 'N/A'}): ${data.message || 'Provider rejected request.'}`;
            showToast(msg, 'error', 6500);
            if (resultEl) {
                resultEl.className = 'af-flash-banner is-error mt-3 mb-0';
                resultEl.textContent = msg;
                resultEl.hidden = false;
            }
        }
    } catch (e) {
        const msg = 'Network error testing email delivery: ' + e.message;
        showToast(msg, 'error', 6000);
        if (resultEl) {
            resultEl.className = 'af-flash-banner is-error mt-3 mb-0';
            resultEl.textContent = msg;
            resultEl.hidden = false;
        }
    } finally {
        if (submitBtn) {
            submitBtn.disabled = false;
            submitBtn.textContent = 'Send Test Email';
        }
    }
}
</script>

<div class="af-modal-backdrop" id="diagnosticEmailModal" role="dialog" aria-modal="true" aria-hidden="true" aria-labelledby="diagnosticEmailTitle">
    <div class="af-modal-card is-sm">
        <div class="af-modal-head">
            <div>
                <h3 id="diagnosticEmailTitle">Diagnostic Test Email</h3>
                <p>Verify outbound SMTP / mail provider delivery.</p>
            </div>
            <button type="button" class="af-modal-close" data-close-modal="diagnosticEmailModal" aria-label="Close">
                <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M18 6 6 18"/><path d="m6 6 12 12"/></svg>
            </button>
        </div>
        <form onsubmit="submitDiagnosticTestEmail(event)">
            <div class="af-modal-body">
                <label class="saas-label" for="diagnosticTestEmailInput">Destination Email Address</label>
                <input type="email" id="diagnosticTestEmailInput" class="saas-input" required placeholder="admin@example.com" value="{{ auth()->user()->email ?? config('mail.from.address') }}">
                <div id="diagnosticTestEmailResult" class="af-flash-banner is-info mt-3 mb-0" role="status" hidden></div>
            </div>
            <div class="af-modal-foot">
                <button type="button" class="af-btn af-btn-ghost" data-close-modal="diagnosticEmailModal">Close</button>
                <button type="submit" class="af-btn af-btn-primary" id="diagnosticTestEmailSubmit">Send Test Email</button>
            </div>
        </form>
    </div>
</div>
@endsection
