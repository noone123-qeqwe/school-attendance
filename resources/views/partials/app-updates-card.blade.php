@php
    $variant = $variant ?? 'default';
    $isAdminVariant = $variant === 'admin';
    $versionService = app(\App\Services\VersionService::class);
    $installedVer = ltrim($versionService->getInstalledVersion(), 'vV ');
    $latestVer = ltrim($versionService->getLatestVersion(), 'vV ');
    $latestDate = \Carbon\Carbon::parse($versionService->getReleaseDate())->format('M j, Y');
    // Only the newest release's date is stored, so an older installed version has none to show.
    $installedDate = $installedVer === $latestVer ? $latestDate : '';
    $policy = $versionService->getUpdatePolicy();
    $initialNotes = is_array($policy['notes'] ?? null) ? array_slice($policy['notes'], 0, 5) : [];
    $checkBtnId = $isAdminVariant ? 'adminCheckUpdateBtn' : 'checkUpdateBtn';
    $feedbackId = $isAdminVariant ? 'adminUpdateFeedback' : 'updateFeedbackArea';
@endphp
<div class="app-updates-widget" data-app-updates-widget data-variant="{{ $variant }}">
    <div class="app-updates-head">
        <div style="flex:1; min-width:0;">
            <div class="app-updates-title-row">
                <strong style="font-size:{{ $isAdminVariant ? '0.85rem' : '0.9rem' }};">App updates</strong>
                <span class="app-updates-badge" data-update-status-badge data-tone="is-neutral">Automatic</span>
            </div>
            <div id="{{ $isAdminVariant ? 'adminUpdateStatusText' : 'updateStatusText' }}"
                 data-update-status
                 style="font-size:0.78rem; opacity:0.75; margin-top:3px; line-height:1.4;">
                Automatic updates enabled — routine updates download and apply when safe.
            </div>
        </div>
    </div>

    <div class="app-updates-meta-grid">
        <div class="app-updates-meta-item">
            <span class="app-updates-meta-label">App version</span>
            <span class="app-updates-meta-value"><span data-update-installed>v{{ $installedVer }}</span><span data-update-installed-date>{{ $installedDate ? ' · '.$installedDate : '' }}</span></span>
        </div>
        <div class="app-updates-meta-item" data-update-new @if($installedVer === $latestVer) hidden @endif>
            <span class="app-updates-meta-label">New version</span>
            <span class="app-updates-meta-value"><span data-update-latest>v{{ $latestVer }}</span><span data-update-latest-date> · {{ $latestDate }}</span></span>
        </div>
    </div>

    <div class="app-updates-notes-wrap" data-update-notes-wrap @if(empty($initialNotes)) hidden @endif>
        <div class="app-updates-notes-title">Release Notes</div>
        <ul class="app-updates-notes-list" data-update-notes-list>
            @foreach($initialNotes as $note)
                <li>{{ $note }}</li>
            @endforeach
        </ul>
    </div>

    <div class="app-updates-actions">
        <button type="button"
                id="{{ $checkBtnId }}"
                data-update-check-btn
                class="{{ $isAdminVariant ? 'saas-btn saas-btn-secondary' : ($variant === 'student' ? 'sf-btn sf-btn-secondary sf-btn-sm' : ($variant === 'teacher' ? 'ts-btn ts-btn-secondary' : ($variant === 'parent' ? 'pf-btn pf-btn-secondary' : 'sbtn btn-gold'))) }}"
                style="{{ $isAdminVariant ? 'width:100%; justify-content:center; font-size:0.82rem; padding:8px 12px;' : 'padding:8px 16px; font-size:0.82rem; white-space:nowrap;' }}">
            <i class="bi bi-cloud-arrow-down me-1" aria-hidden="true"></i> Check for Updates
        </button>
        <button type="button"
                data-update-apply-btn
                hidden
                class="{{ $isAdminVariant ? 'saas-btn saas-btn-primary' : ($variant === 'student' ? 'sf-btn sf-btn-primary sf-btn-sm' : ($variant === 'teacher' ? 'ts-btn ts-btn-gold' : ($variant === 'parent' ? 'pf-btn pf-btn-primary' : 'sbtn btn-gold'))) }}"
                style="{{ $isAdminVariant ? 'width:100%; justify-content:center; font-size:0.82rem; padding:8px 12px;' : 'padding:8px 16px; font-size:0.82rem; white-space:nowrap;' }}">
            Update Now
        </button>
    </div>

    <div id="{{ $feedbackId }}" data-update-feedback class="app-updates-feedback" style="display:none;"></div>
</div>
