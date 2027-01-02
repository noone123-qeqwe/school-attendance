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
        document.querySelectorAll('.maintenance-tab-btn').forEach(btn => { btn.classList.remove('active'); btn.removeAttribute('aria-current'); });
        document.querySelectorAll('.maintenance-tab-pane').forEach(pane => {
            pane.classList.remove('active');
            pane.style.display = 'none';
        });

        if (btnElement) {
            btnElement.classList.add('active');
            btnElement.setAttribute('aria-current', 'page');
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

    <nav class="maintenance-tabs-nav" aria-label="System maintenance">
        @foreach(['updates' => ['Updates', 'tabBtnUpdates'], 'backups' => ['Backups', 'tabBtnBackups'], 'health' => ['Health', 'tabBtnHealth']] as $tabKey => [$tabLabel, $tabId])
        <a href="{{ route('admin.system-update.index', ['tab' => $tabKey]) }}" id="{{ $tabId }}"
           class="maintenance-tab-btn {{ $activeTab === $tabKey ? 'active' : '' }}" @if($activeTab === $tabKey) aria-current="page" @endif
           onclick="event.preventDefault(); switchMaintenanceTab('{{ $tabKey }}', this)">{{ $tabLabel }}</a>
        @endforeach
    </nav>

    <!-- ══════════════════════════════════════════════════════════════
         TAB 1: UPDATES & MAINTENANCE PANE
         ══════════════════════════════════════════════════════════════ -->
    <div id="paneUpdates" class="maintenance-tab-pane {{ $activeTab === 'updates' ? 'active' : '' }}">
        
        @php $lastBackup = \App\Models\BackupLog::latest()->first(); @endphp
        <div class="admin-page-heading">
            <div>
                <h1 class="saas-heading saas-heading-lg">System maintenance</h1>
                <p class="saas-text-muted" style="margin:0;">Keep the app up to date, save backups and check that everything works.</p>
            </div>
            <div class="admin-page-actions">
                <button type="button" class="saas-btn saas-btn-primary" onclick="confirmFullSystemUpdate()" id="fullUpdateBtn">Update the system</button>
            </div>
        </div>

        <section class="saas-card health-card" aria-label="System status">
            <dl>
                <div><dt>System</dt><dd id="maintenanceStateText" class="{{ $isDown ? 'is-warn' : '' }}">{{ $isDown ? 'Closed for maintenance' : 'Open to everyone' }}</dd></div>
                <div><dt>App version</dt><dd id="currentAppReleaseBadge">{{ $appVersionTag }}</dd></div>
                <div><dt>Database changes</dt><dd class="{{ $pendingMigrationsCount > 0 ? 'is-warn' : '' }}">{{ $pendingMigrationsCount > 0 ? $pendingMigrationsCount . ' waiting. Updating the system applies them.' : 'None waiting' }}</dd></div>
                <div><dt>Last backup</dt><dd>{{ $lastBackup ? $lastBackup->created_at->format('M j, Y g:i A') : 'None yet' }}</dd></div>
            </dl>
        </section>

        <!-- Update progress -->
        <div id="updateProgressCard" class="update-console-card" style="display:none;">
            <div class="console-card-header">
                <div class="console-header-left">
                    <div class="console-spinner" id="updateSpinner">
                        <div class="spinner-ring"></div>
                        <div class="spinner-core-dot"></div>
                    </div>
                    <div>
                        <h3 class="console-title" id="updateCardTitle">Updating the system…</h3>
                        <p class="console-subtitle" id="updateCardSubtitle">Making a backup, updating the database, then refreshing saved pages and devices.</p>
                    </div>
                </div>
                <div class="console-header-right">
                    <span class="saas-badge saas-badge-warning" id="updateStatusBadge">In progress</span>
                </div>
            </div>

            <!-- 4-Stage Stepper Progress Tracker -->
            <div class="update-stepper-container">
                <div class="stepper-progress-track">
                    <div class="stepper-progress-bar" id="stepperProgressBar" style="width: 15%;"></div>
                </div>
                
                <div class="stepper-steps-grid">
                    <div class="stepper-step active" id="stepNode1">
                        <div class="step-label">1. Backup</div>
                        <div class="step-sub" id="step1Sub">Saving a copy</div>
                    </div>
                    <div class="stepper-step" id="stepNode2">
                        <div class="step-label">2. Database</div>
                        <div class="step-sub" id="step2Sub">Waiting</div>
                    </div>
                    <div class="stepper-step" id="stepNode3">
                        <div class="step-label">3. Saved pages</div>
                        <div class="step-sub" id="step3Sub">Waiting</div>
                    </div>
                    <div class="stepper-step" id="stepNode4">
                        <div class="step-label">4. Devices</div>
                        <div class="step-sub" id="step4Sub">Waiting</div>
                    </div>
                </div>
            </div>

            <!-- Log -->
            <div class="obsidian-terminal-wrapper">
                <div class="terminal-titlebar">
                    <div class="terminal-title">
                        Update log
                    </div>
                    <div class="terminal-actions">
                        <button type="button" class="term-btn" onclick="copyTerminalLogs(this)" title="Copy logs to clipboard">
                            <i class="bi bi-clipboard"></i> Copy
                        </button>
                        <button type="button" class="term-btn" onclick="clearTerminalLogs()" title="Clear terminal" aria-label="Clear terminal logs">
                            <i class="bi bi-trash" aria-hidden="true"></i>
                        </button>
                    </div>
                </div>
                <div class="terminal-body" id="terminalLogsBody">
                    <div class="term-line term-muted">
                        <span class="term-time">[{{ now()->format('H:i:s') }}]</span> Starting the update…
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
                    <h4 class="banner-title">The system is up to date</h4>
                    <p class="banner-desc" id="bannerSuccessDesc">
                        The update finished. A backup from before the update is saved under Backups.
                    </p>
                </div>
                <div class="banner-actions">
                    <button type="button" class="saas-btn saas-btn-secondary" onclick="switchMaintenanceTab('backups', document.getElementById('tabBtnBackups'))">View backup
                    </button>
                    <button type="button" class="saas-btn saas-btn-primary" onclick="dismissUpdateConsole()">Close
                    </button>
                </div>
            </div>
        </div>

        <!-- Operations & Maintenance Modules Grid -->
        {{-- Open when one of these tasks is waiting: a database change, or a system that is still closed. --}}
        <x-more class="operations-more" as="h2" label="Single tasks" hint="Do one part of an update on its own" :open="$pendingMigrationsCount > 0 || $isDown">
        <div class="health-grid">
            <section class="saas-card health-card" id="opCardMigrations">
                <div class="health-card-head"><h3>Database changes</h3><span class="saas-badge {{ $pendingMigrationsCount > 0 ? 'saas-badge-warning' : 'saas-badge-success' }}" id="migStatusBadge">{{ $pendingMigrationsCount > 0 ? $pendingMigrationsCount . ' waiting' : 'Up to date' }}</span></div>
                <p class="op-desc">Apply database changes that came with an update.</p>
                <div id="migrationOutput" class="op-output-box" role="status" style="display:none;"></div>
                <div class="op-actions-row">
                    <button type="button" onclick="checkMigrationsStatus()" id="checkMigBtn" class="saas-btn saas-btn-secondary">Check for changes</button>
                    <button type="button" onclick="runMigrationsOnly()" id="migrateBtn" class="saas-btn saas-btn-secondary">Apply changes</button>
                </div>
            </section>
            <section class="saas-card health-card" id="opCardCaches">
                <div class="health-card-head"><h3>Refresh saved pages</h3></div>
                <p class="op-desc">Rebuild saved pages and settings if something looks out of date.</p>
                <div id="cacheOutput" class="op-output-box" role="status" style="display:none;"></div>
                <button type="button" onclick="clearCachesOnly()" id="cacheBtn" class="saas-btn saas-btn-secondary">Refresh pages</button>
            </section>
            <section class="saas-card health-card" id="opCardPwa">
                <div class="health-card-head"><h3>Refresh devices</h3></div>
                <p class="op-desc">Phones and computers get new app files on their next visit. Open pages and unfinished work are not interrupted.</p>
                <div id="pwaOutput" class="op-output-box" role="status" style="display:none;"></div>
                <button type="button" onclick="bumpPwa()" id="pwaBtn" class="saas-btn saas-btn-secondary">Refresh devices</button>
            </section>
            <section class="saas-card health-card" id="opCardMaintenance">
                <div class="health-card-head"><h3>Maintenance mode</h3><span class="saas-badge {{ $isDown ? 'saas-badge-warning' : 'saas-badge-success' }}">{{ $isDown ? 'Closed' : 'Open' }}</span></div>
                <p class="op-desc">Close the system while you work on it. Administrators can still get in with a private link.</p>
                <div class="secret-token-box">
                    <span class="secret-label">Private link:</span>
                    <code class="secret-code" id="maintSecretDisplay">Made when you turn this on</code>
                    <button type="button" class="copy-token-btn" onclick="copyBypassLink(this)" aria-label="Copy the private link" title="Copy the private link"><i class="bi bi-clipboard" aria-hidden="true"></i></button>
                </div>
                <button type="button" onclick="promptMaintenanceToggle()" id="maintBtn" class="saas-btn saas-btn-secondary">{{ $isDown ? 'Open the system again' : 'Close for maintenance' }}</button>
            </section>
            <section class="saas-card health-card" id="opCardRelease">
                <div class="health-card-head"><h3>Tell people about a new version</h3></div>
                <p class="op-desc"><span id="releaseModeHelp">Small changes stay quiet. Use an announcement for changes people should know about, and urgent only for security fixes.</span></p>
                <div>
                    <label class="saas-label" for="releaseUpdateMode">How to deliver it</label>
                    <select id="releaseUpdateMode" class="saas-input saas-select" aria-describedby="releaseModeHelp">
                        <option value="silent" selected>Small: update quietly</option>
                        <option value="announcement">Big: show a message</option>
                        <option value="critical">Urgent: alert everyone</option>
                    </select>
                </div>
                <div>
                    <label class="saas-label" for="releaseReasonInput">Reason (optional)</label>
                    <input type="text" id="releaseReasonInput" class="saas-input" maxlength="240" placeholder="Example: security fix">
                </div>
                <div>
                    <label class="saas-label" for="releaseNotesInput">What changed (optional, one per line)</label>
                    <textarea id="releaseNotesInput" class="saas-input" rows="2"></textarea>
                </div>
                <button type="button" onclick="bumpAppVersion()" class="saas-btn saas-btn-secondary" id="publishReleaseBtn">Publish new version</button>
            </section>
        </div>
        </x-more>

        <x-more as="h2" label="Technical details" hint="Version numbers and server software">
            <section class="health-card">
                <dl>
                    <div><dt>Build</dt><dd><span id="currentAppBuildText">{{ $appBuild }}</span> · {{ $appCommit }} · {{ $appReleaseDate }}</dd></div>
                    <div><dt>App files on devices</dt><dd id="currentSwVersionBadge">{{ $swVersion }}</dd></div>
                    <div><dt>Database</dt><dd>{{ $dbVersion }}</dd></div>
                    <div><dt>Server software</dt><dd>PHP {{ $phpVersion }}</dd></div>
                </dl>
            </section>
        </x-more>

    </div>

    <!-- ══════════════════════════════════════════════════════════════
         TAB 2: BACKUPS & RESTORE HUB PANE
         ══════════════════════════════════════════════════════════════ -->
    <div id="paneBackups" class="maintenance-tab-pane {{ $activeTab === 'backups' ? 'active' : '' }}">
        
        <div class="admin-page-heading">
            <div>
                <h2 class="saas-heading saas-heading-lg">Backups</h2>
                <p class="saas-text-muted" style="margin:0;">Last backup: {{ $lastBackup ? $lastBackup->created_at->format('M j, Y g:i A') . ' (' . $lastBackup->created_at->diffForHumans() . ')' : 'none yet' }}</p>
                @unless($backupsWritable)<p class="backup-folder-warning">Backups cannot be saved. The backup folder is locked.</p>@endunless
            </div>
            <div class="admin-page-actions">
                <button type="button" class="saas-btn saas-btn-secondary" onclick="window.openAfModal?.('uploadRestoreModal')">Restore from a file</button>
                <form action="{{ route('admin.backups.create') }}" method="POST" style="margin:0;">
                    @csrf
                    <button type="submit" class="saas-btn saas-btn-primary" data-busy="Making backup…">Make a backup</button>
                </form>
            </div>
        </div>

        <div class="saas-card backup-list">
            <div class="saas-table-container">
                <table class="saas-table backup-table">
                    <thead>
                        <tr>
                            <th>Made</th>
                            <th>File</th>
                            <th>Size</th>
                            <th class="text-end">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse($allBackups as $backup)
                        <tr>
                            <td data-label="Made" class="backup-made">
                                {{ $backup->created_at->format('M j, Y g:i A') }}
                                <small>{{ str_contains($backup->filename, 'pre_update') ? 'Before an update' : (str_contains($backup->filename, 'uploaded') ? 'From an uploaded file' : 'Made by hand') }}</small>
                            </td>
                            <td data-label="File" class="backup-file">{{ $backup->filename }}</td>
                            <td data-label="Size" class="backup-made">{{ number_format($backup->size / 1024 / 1024, 2) }} MB</td>
                            <td class="text-end">
                                <div class="backup-actions">
                                    <form action="{{ route('admin.backups.download', $backup) }}" method="POST" data-no-busy data-biometric-reauth="download this backup" data-biometric-reauth-scope="admin.sensitive">
                                        @csrf
                                        <button type="submit" class="saas-btn saas-btn-secondary btn-sm">Download</button>
                                    </form>
                                    <form action="{{ route('admin.backups.restore', $backup) }}" method="POST" data-biometric-reauth="restore this backup" data-biometric-reauth-scope="admin.sensitive" data-af-confirm="Go back to the backup from {{ $backup->created_at->format('M j, Y g:i A') }}? Everything saved after that time will be lost." data-af-confirm-title="Restore this backup?" data-af-confirm-label="Restore" data-af-confirm-tone="danger">
                                        @csrf
                                        <button type="submit" class="saas-btn saas-btn-secondary btn-sm">Restore</button>
                                    </form>
                                    <form action="{{ route('admin.backups.destroy', $backup) }}" method="POST" data-biometric-reauth="delete this backup" data-biometric-reauth-scope="admin.sensitive" data-af-confirm="Delete {{ $backup->filename }}? This cannot be undone." data-af-confirm-title="Delete this backup?" data-af-confirm-label="Delete" data-af-confirm-tone="danger">
                                        @csrf
                                        @method('DELETE')
                                        <button type="submit" class="saas-btn saas-btn-secondary btn-sm backup-delete">Delete</button>
                                    </form>
                                </div>
                            </td>
                        </tr>
                        @empty
                        <tr>
                            <td colspan="4" class="backup-empty">No backups yet. Make one before you update, so you can go back if something goes wrong.</td>
                        </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>

            @if(isset($allBackups) && $allBackups->hasPages())
            <div class="pagination-footer-row">
                <div class="saas-text-muted" style="font-size:0.82rem;">
                    Showing {{ $allBackups->firstItem() ?? 0 }} to {{ $allBackups->lastItem() ?? 0 }} of {{ $allBackups->total() }} backups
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
        
        @php
            $foldersOk = $storageWritable && $bootstrapCacheWritable && $backupsWritable;
            $missingExtensions = array_keys(array_filter($requiredExtensions, fn ($loaded) => !$loaded));
            $healthCards = [
                ['Database', 'bi-database', $dbConnected ? 'ok' : 'bad', $dbConnected ? 'Connected' : 'Not connected', [
                    'Response time' => $dbLatencyMs . ' ms',
                    'Version' => $dbVersion,
                    'Tables' => $dbTableCount,
                    'Size' => round($dbSizeBytes / 1024 / 1024, 2) . ' MB',
                ]],
                ['Background tasks', 'bi-list-task', $failedJobsCount === 0 ? 'ok' : 'bad', $failedJobsCount === 0 ? 'Working' : $failedJobsCount . ' failed', [
                    'Waiting' => $queueSize,
                    'Failed' => $failedJobsCount,
                    'Runs with' => config('queue.default'),
                ]],
                ['Email', 'bi-envelope', $mailConfigured ? 'ok' : 'warn', $mailConfigured ? 'Set up' : 'Not set up for sending', [
                    'Sends with' => config('mail.default'),
                    'Mail server' => $mailHost,
                    'Sender' => config('mail.from.address'),
                ]],
                ['File access', 'bi-folder-check', $foldersOk ? 'ok' : 'bad', $foldersOk ? 'Files can be saved' : 'Some folders are locked', [
                    'App files' => $storageWritable ? 'OK' : 'Cannot save',
                    'Temporary files' => $bootstrapCacheWritable ? 'OK' : 'Cannot save',
                    'Backups' => $backupsWritable ? 'OK' : 'Cannot save',
                ]],
                ['PHP add-ons', 'bi-puzzle', $missingExtensions === [] ? 'ok' : 'bad', $missingExtensions === [] ? 'All ' . count($requiredExtensions) . ' installed' : count($missingExtensions) . ' missing', array_filter([
                    'PHP version' => $phpVersion,
                    'Missing' => implode(', ', $missingExtensions),
                    'Needed' => implode(', ', array_keys($requiredExtensions)),
                ])],
                ['Server', 'bi-hdd-stack', 'ok', 'Running', [
                    'Memory in use' => round($memoryUsedBytes / 1024 / 1024, 1) . ' MB of ' . $memoryLimit,
                    'Time limit per page' => $maxExecutionTime,
                    'Code cache' => $opcacheEnabled ? 'On' : 'Off',
                    'System' => PHP_OS_FAMILY,
                ]],
            ];
        @endphp

        <div class="admin-page-heading">
            <div>
                <h2 class="saas-heading saas-heading-lg">System health</h2>
                <p class="saas-text-muted" style="margin:0;">See if the database, email, files and server are working. Score: <strong id="healthScoreText">{{ $healthScore }}%</strong></p>
            </div>
            <div class="admin-page-actions">
                <button type="button" class="saas-btn saas-btn-primary" onclick="triggerHealthScan()" id="healthScanBtn"><i class="bi bi-arrow-repeat" aria-hidden="true"></i> Check health</button>
            </div>
        </div>

        <!-- Results of the latest check -->
        <section id="diagnosticsLiveAuditCard" class="saas-card health-results" aria-labelledby="healthResultsTitle" style="display:none;">
            <div class="health-card-head">
                <h3 id="healthResultsTitle">Check results</h3>
                <span class="saas-badge saas-badge-success" id="auditOverallScoreBadge"></span>
            </div>
            <p id="auditLastScanTime" role="status"></p>
            <ul id="auditChecksContainer"></ul>
        </section>

        <div class="health-grid">
            @foreach($healthCards as [$cardTitle, $cardIcon, $cardState, $cardStatus, $cardLines])
            <section class="saas-card health-card">
                <div class="health-card-head">
                    <h3><i class="bi {{ $cardIcon }}" aria-hidden="true"></i> {{ $cardTitle }}</h3>
                    <span class="saas-badge saas-badge-{{ ['ok' => 'success', 'warn' => 'warning', 'bad' => 'danger'][$cardState] }}">{{ $cardStatus }}</span>
                </div>
                <dl>
                    @foreach($cardLines as $lineLabel => $lineValue)
                    <div><dt>{{ $lineLabel }}</dt><dd>{{ $lineValue }}</dd></div>
                    @endforeach
                </dl>
                @if($cardTitle === 'Email')
                <button type="button" class="saas-btn saas-btn-secondary" onclick="openDiagnosticTestEmailPrompt()"><i class="bi bi-send" aria-hidden="true"></i> Send a test email</button>
                @endif
            </section>
            @endforeach
        </div>

        <section class="saas-card health-card">
            <div class="health-card-head"><h3><i class="bi bi-info-circle" aria-hidden="true"></i> About this system</h3></div>
            <dl>
                <div><dt>Name</dt><dd>{{ config('app.name') }}</dd></div>
                <div><dt>Mode</dt><dd>{{ $appEnvironment === 'production' ? 'Live site' : ucfirst($appEnvironment) }}</dd></div>
                <div><dt>Debug mode</dt><dd class="{{ $debugMode ? 'is-warn' : '' }}">{{ $debugMode ? 'On. Turn it off on a live site.' : 'Off' }}</dd></div>
                <div><dt>Built with</dt><dd>Laravel {{ $laravelVersion }}, PHP {{ $phpVersion }}</dd></div>
                <div><dt>Server time</dt><dd>{{ now()->format('M j, Y g:i A') }} ({{ config('app.timezone') }})</dd></div>
            </dl>
        </section>

    </div>

</div>

<!-- Restore from a file -->
<div class="af-modal-backdrop" id="uploadRestoreModal" role="dialog" aria-modal="true" aria-hidden="true" aria-labelledby="uploadRestoreTitle">
    <div class="af-modal-card is-sm">
        <div class="af-modal-head">
            <h3 id="uploadRestoreTitle">Restore from a file</h3>
            <button type="button" class="af-modal-close" data-close-modal="uploadRestoreModal" aria-label="Close"><svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M18 6 6 18"/><path d="m6 6 12 12"/></svg></button>
        </div>
        <form action="{{ route('admin.backups.upload-restore') }}" method="POST" data-biometric-reauth="restore from this file" data-biometric-reauth-scope="admin.sensitive" enctype="multipart/form-data">
            @csrf
            <div class="af-modal-body">
                <label class="saas-label" for="backupFileInput">Backup file</label>
                <input type="file" name="backup_file" id="backupFileInput" class="saas-input" accept=".sql,.sql.enc,.enc,.txt" required aria-describedby="backupFileHelp">
                <p id="backupFileHelp" class="op-desc" style="margin:8px 0 0;">A .sql or .sql.enc file, up to 100 MB. It replaces everything in the current database.</p>
            </div>
            <div class="af-modal-foot">
                <button type="button" class="af-btn af-btn-ghost" data-close-modal="uploadRestoreModal">Cancel</button>
                <button type="submit" class="af-btn af-btn-primary" data-busy="Restoring database…">Restore</button>
            </div>
        </form>
    </div>
</div>

<!-- Confirm the update -->
<div class="af-modal-backdrop" id="updateConfirmModal" role="dialog" aria-modal="true" aria-hidden="true" aria-labelledby="updateConfirmTitle">
    <div class="af-modal-card is-sm">
        <div class="af-modal-head">
            <h3 id="updateConfirmTitle">Update the system?</h3>
            <button type="button" class="af-modal-close" data-close-modal="updateConfirmModal" aria-label="Close"><svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M18 6 6 18"/><path d="m6 6 12 12"/></svg></button>
        </div>
        <div class="af-modal-body">
            <p class="op-desc" style="margin:0 0 8px;">Four steps run one after another:</p>
            <ol class="update-steps">
                <li><strong>Make a backup</strong>, so you can go back.</li>
                <li><strong>Update the database</strong> with changes that came with the update.</li>
                <li><strong>Refresh saved pages</strong> and settings.</li>
                <li><strong>Refresh devices.</strong> They get new files on their next visit.</li>
            </ol>
        </div>
        <div class="af-modal-foot">
            <button type="button" class="af-btn af-btn-ghost" data-close-modal="updateConfirmModal">Cancel</button>
            <button type="button" class="af-btn af-btn-primary" onclick="proceedFullSystemUpdate()" id="modalConfirmBtn">Update now</button>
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
            <span class="term-time">[${new Date().toTimeString().split(' ')[0]}]</span> Log cleared.
        </div>
    `;
}

function copyTerminalLogs(button) {
    window.Motion.copy(document.getElementById('terminalLogsBody').innerText, button, { done: 'Update log copied.', failed: 'The log could not be copied.' });
}

window.__activeMaintenanceSecret = null;

function copyBypassLink(button) {
    if (!window.__activeMaintenanceSecret) {
        showToast('Close the system for maintenance first to get the private link.', 'info');
        return;
    }
    const url = window.location.origin + '/' + encodeURIComponent(window.__activeMaintenanceSecret);
    window.Motion.copy(url, button, { done: 'Private link copied.', failed: 'The private link could not be copied.' });
}

// Modal Trigger
function confirmFullSystemUpdate() {
    window.openAfModal?.('updateConfirmModal');
}

function closeUpdateConfirmModal() {
    window.closeAfModal?.('updateConfirmModal');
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

    title.textContent = 'Updating the system…';
    badge.className = 'saas-badge saas-badge-warning';
    badge.textContent = 'In progress';
    spinner.style.display = 'flex';
    progressBar.style.width = '20%';

    appendTerminalLog('Starting the update…', 'info');
    appendTerminalLog('Step 1 of 4: Making a backup…', 'info');

    for (let i = 1; i <= 4; i++) {
        const node = document.getElementById(`stepNode${i}`);
        if (node) node.className = 'stepper-step' + (i === 1 ? ' active' : '');
    }

    try {
        setTimeout(() => {
            progressBar.style.width = '40%';
            setStepState(1, 'completed', 'Backup saved');
            setStepState(2, 'active', 'Working');
            appendTerminalLog('Step 2 of 4: Updating the database…', 'info');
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
            badge.className = 'saas-badge saas-badge-success';
            badge.textContent = 'Done';
            title.textContent = 'The system is up to date';

            for (let i = 1; i <= 4; i++) {
                setStepState(i, 'completed', 'Done');
            }

            const currentBadge = document.getElementById('currentSwVersionBadge');
            const newVersion = data.version || data.sw_version;
            if (newVersion) {
                if (currentBadge) currentBadge.textContent = newVersion;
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

            appendTerminalLog('The update finished.', 'success');
            banner.style.display = 'flex';
            showToast('The system was updated.', 'success');

        } else {
            badge.className = 'saas-badge saas-badge-danger';
            badge.textContent = 'Failed';
            title.textContent = 'The update had problems';
            
            (Array.isArray(data.results) ? data.results : []).forEach(r => {
                appendTerminalLog(`[${r.step}] ${r.message}`, r.status === 'success' ? 'success' : 'error');
            });
            appendTerminalLog('The update had problems: ' + (data.message || 'Check logs above'), 'error');
            showToast('The update failed: ' + (data.message || 'Check logs'), 'error');
        }
    } catch (e) {
        spinner.style.display = 'none';
        badge.className = 'saas-badge saas-badge-danger';
        badge.textContent = 'Error';
        title.textContent = 'The update could not finish';
        appendTerminalLog('Connection or server problem: ' + e.message, 'error');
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
    out.textContent = 'Checking for database changes…';

    try {
        const res = await fetch('{{ route("admin.system-update.migrate-status") }}', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': '{{ csrf_token() }}' }
        });
        const data = await res.json();
        if (!res.ok || data.success === false) {
            throw new Error(data.message || 'The check could not run.');
        }
        out.style.color = data.is_up_to_date ? '#4ade80' : '#fbbf24';
        
        if (data.is_up_to_date) {
            out.textContent = `✓ ${data.message} (${data.applied_count} applied in total)`;
            badge.className = 'saas-badge saas-badge-success';
            badge.textContent = 'Up to date';
            showToast('The database is up to date.', 'success');
        } else {
            const pendingList = Array.isArray(data.pending_migrations) ? data.pending_migrations : [];
            out.textContent = `⚠️ Found ${data.pending_count ?? pendingList.length} database change(s) waiting:\n- ` + pendingList.join('\n- ');
            badge.className = 'saas-badge saas-badge-warning';
            badge.textContent = `${data.pending_count} waiting`;
            showToast(`${data.pending_count} database change(s) waiting.`, 'warning');
        }
    } catch (e) {
        out.style.color = '#f87171';
        out.textContent = 'The check could not run: ' + e.message;
        showToast('The check could not run.', 'error');
    } finally {
        btn.disabled = false;
        btn.innerHTML = 'Check for changes';
    }
}

async function runMigrationsOnly() {
    const btn = document.getElementById('migrateBtn');
    const out = document.getElementById('migrationOutput');
    const badge = document.getElementById('migStatusBadge');
    btn.disabled = true;
    btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span> Applying…';
    out.style.display = 'block';
    out.style.color = '#93c5fd';
    out.textContent = 'Applying database changes…';

    try {
        const res = await fetch('{{ route("admin.system-update.migrate") }}', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': '{{ csrf_token() }}' }
        });
        const data = await res.json();
        out.style.color = data.success ? '#4ade80' : '#f87171';
        out.textContent = data.message;
        if (data.success) {
            badge.className = 'saas-badge saas-badge-success';
            badge.textContent = 'Up to date';
            showToast('Database changes applied.', 'success');
        } else {
            showToast('The changes could not be applied: ' + data.message, 'error');
        }
    } catch (e) {
        out.style.color = '#f87171';
        out.textContent = 'Error: ' + e.message;
        showToast('The changes could not be applied.', 'error');
    } finally {
        btn.disabled = false;
        btn.innerHTML = 'Apply changes';
    }
}

// Granular Operations: Caches
async function clearCachesOnly() {
    const btn = document.getElementById('cacheBtn');
    const out = document.getElementById('cacheOutput');
    btn.disabled = true;
    btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span> Refreshing…';
    out.style.display = 'block';
    out.style.color = '#93c5fd';
    out.textContent = 'Refreshing saved pages and settings…';

    try {
        const res = await fetch('{{ route("admin.system-update.cache-clear") }}', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': '{{ csrf_token() }}' }
        });
        const data = await res.json();
        out.style.color = data.success ? '#4ade80' : '#f87171';
        out.textContent = data.message;
        if (data.success) {
            showToast('Saved pages refreshed.', 'success');
        } else {
            showToast('The pages could not be refreshed: ' + data.message, 'error');
        }
    } catch (e) {
        out.style.color = '#f87171';
        out.textContent = 'Error: ' + e.message;
        showToast('The pages could not be refreshed.', 'error');
    } finally {
        btn.disabled = false;
        btn.innerHTML = 'Refresh pages';
    }
}

// Granular Operations: PWA Bump
async function bumpPwa() {
    const btn = document.getElementById('pwaBtn');
    const out = document.getElementById('pwaOutput');
    const currentBadge = document.getElementById('currentSwVersionBadge');

    if (btn) btn.disabled = true;
    if (out) {
        out.style.display = 'block';
        out.style.color = '#93c5fd';
        out.textContent = 'Refreshing devices…';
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
            showToast(data.message, 'success');
        } else {
            showToast(data.message, data.success ? 'success' : 'error');
        }
    } catch (e) {
        if (out) {
            out.style.color = '#f87171';
            out.textContent = 'Error: ' + e.message;
        }
        showToast('The devices could not be refreshed.', 'error');
    } finally {
        if (btn) btn.disabled = false;
    }
}

// Granular Operations: Semantic Application Release Bump
async function bumpAppVersion() {
    const publishBtn = document.getElementById('publishReleaseBtn');
    const badge = document.getElementById('currentAppReleaseBadge');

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
            showToast(data.message || 'The release could not be published.', 'error');
        }
    } catch (e) {
        showToast('The release could not be published: ' + e.message, 'error');
    } finally {
        if (publishBtn) publishBtn.disabled = false;
    }
}

// Granular Operations: Maintenance Toggle
async function promptMaintenanceToggle() {
    const isCurrentlyDown = {{ $isDown ? 'true' : 'false' }};
    const confirmMsg = isCurrentlyDown 
        ? 'Open the system so everyone can use it again?' 
        : 'Close the system for maintenance? Everyone except administrators will see a maintenance page. You will get a private link to stay in.';
    
    const ok = await (window.afConfirm
        ? window.afConfirm(confirmMsg, {
            title: isCurrentlyDown ? 'Open the system' : 'Close for maintenance',
            confirmLabel: isCurrentlyDown ? 'Open it' : 'Close it',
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
        showToast('The change could not be saved: ' + e.message, 'error');
    }
}

// Pre-Flight Deep Health Scan
async function triggerHealthScan() {
    const healthScanBtn = document.getElementById('healthScanBtn');
    const auditCard = document.getElementById('diagnosticsLiveAuditCard');
    const auditContainer = document.getElementById('auditChecksContainer');
    const auditScoreBadge = document.getElementById('auditOverallScoreBadge');
    const auditLastTime = document.getElementById('auditLastScanTime');

    if (healthScanBtn) healthScanBtn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span> Checking...';

    try {
        const res = await fetch('{{ route("admin.system-update.health-check") }}', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': '{{ csrf_token() }}' }
        });
        const data = await res.json();

        if (data.success) {
            const healthScoreText = document.getElementById('healthScoreText');
            if (healthScoreText) healthScoreText.textContent = data.score + '%';
            // Render Deep Diagnostic Audit Card in Tab 3
            if (auditCard && auditContainer && data.checks) {
                auditCard.style.display = 'block';
                if (auditScoreBadge) {
                    auditScoreBadge.textContent = `${data.score}%`;
                    auditScoreBadge.className = `saas-badge ${data.score >= 90 ? 'saas-badge-success' : 'saas-badge-warning'}`;
                }
                if (auditLastTime) {
                    auditLastTime.textContent = `${data.checks.length} checks at ${new Date().toLocaleTimeString()}`;
                }

                auditContainer.innerHTML = data.checks.map(c => {
                    const st = ['pass', 'warn', 'fail'].includes(c.status) ? c.status : 'warn';
                    return `
                    <li>
                        <div><strong>${escapeUpdateHtml(c.name)}</strong><span>${escapeUpdateHtml(c.message)}</span></div>
                        <span class="saas-badge saas-badge-${st === 'pass' ? 'success' : (st === 'warn' ? 'warning' : 'danger')}">${st === 'pass' ? 'OK' : (st === 'warn' ? 'Check this' : 'Failed')}</span>
                    </li>
                `;
                }).join('');
            }

            showToast(`Health check finished. Score: ${data.score}%`, 'success');
        }
    } catch (e) {
        showToast('The health check could not run: ' + e.message, 'error');
    } finally {
        if (healthScanBtn) healthScanBtn.innerHTML = '<i class="bi bi-arrow-repeat" aria-hidden="true"></i> Check health';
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

    if (!window.Motion.busy(submitBtn, 'Sending…')) return;
    let sent = false;
    showToast(`Sending a test email to ${targetEmail}…`, 'info');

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
            sent = true;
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
        if (sent) window.Motion.saved(submitBtn, 'Sent');
        else window.Motion.idle(submitBtn);
    }
}
</script>

<div class="af-modal-backdrop" id="diagnosticEmailModal" role="dialog" aria-modal="true" aria-hidden="true" aria-labelledby="diagnosticEmailTitle">
    <div class="af-modal-card is-sm">
        <div class="af-modal-head">
            <div>
                <h3 id="diagnosticEmailTitle">Send a test email</h3>
                <p>Check that the system can send email.</p>
            </div>
            <button type="button" class="af-modal-close" data-close-modal="diagnosticEmailModal" aria-label="Close">
                <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M18 6 6 18"/><path d="m6 6 12 12"/></svg>
            </button>
        </div>
        <form onsubmit="submitDiagnosticTestEmail(event)">
            <div class="af-modal-body">
                <label class="saas-label" for="diagnosticTestEmailInput">Send it to</label>
                <input type="email" id="diagnosticTestEmailInput" class="saas-input" required placeholder="admin@example.com" value="{{ auth()->user()->email ?? config('mail.from.address') }}">
                <div id="diagnosticTestEmailResult" class="af-flash-banner is-info mt-3 mb-0" role="status" hidden></div>
            </div>
            <div class="af-modal-foot">
                <button type="button" class="af-btn af-btn-ghost" data-close-modal="diagnosticEmailModal">Close</button>
                <button type="submit" class="af-btn af-btn-primary" id="diagnosticTestEmailSubmit">Send</button>
            </div>
        </form>
    </div>
</div>
@endsection
