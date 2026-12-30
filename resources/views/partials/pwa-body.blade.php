@php
    $reqAttrs = request()->attributes;
    $versionService = $versionService ?? app(\App\Services\VersionService::class);
    $installedVersion = $installedVersion ?? $appInstalledVersion ?? $versionService->getInstalledVersion();
    $latestVersion = $latestVersion ?? $appVersion ?? $versionService->getVersion();
    $buildId = $buildId ?? $appBuild ?? $versionService->getBuild();
    $commitHash = $commitHash ?? $appCommit ?? $versionService->getCommit();
    $swCacheVer = $swCacheVer ?? $reqAttrs->get('pwa_sw_cache_ver') ?? $versionService->getSwVersion();
    $swFileMtime = $swFileMtime ?? $reqAttrs->get('pwa_sw_file_mtime') ?? (file_exists(public_path('sw.js')) ? filemtime(public_path('sw.js')) : time());
    $swQueryVer = $swQueryVer ?? ('v' . preg_replace('/[^0-9]/', '', (string) $swCacheVer) . '_' . $swFileMtime);
    $initialChangelog = $initialChangelog ?? app(\App\Services\ChangelogService::class)->getRelease((string) $latestVersion);
@endphp
<!-- Automatic "System Updated ✓" Success Toast -->
<div class="pwa-toast-system-updated" id="pwaSystemUpdatedToast" style="display: none;" role="status" aria-live="polite">
    <div class="pwa-toast-icon-wrap">
        <svg class="pwa-toast-check-icon" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="#22c55e" stroke-width="2.8" stroke-linecap="round" stroke-linejoin="round">
            <polyline points="20 6 9 17 4 12"></polyline>
        </svg>
    </div>
    <div class="pwa-toast-content">
        <div class="pwa-toast-title" id="pwaSystemUpdatedTitle">System Updated <span class="pwa-toast-check">&#x2713;</span></div>
        <div class="pwa-toast-desc" id="pwaSystemUpdatedDesc">You are now using the latest version.</div>
    </div>
    <button type="button" class="pwa-toast-close" id="pwaDismissUpdatedToastBtn" aria-label="Dismiss">&times;</button>
</div>

<!-- System Update Notification -->
<div class="pwa-update-backdrop" id="pwaUpdateBackdrop" style="display: none;"></div>
<div class="pwa-update-banner" id="pwaSystemUpdatePopup" role="dialog" aria-modal="true" aria-labelledby="pwaUpdateTitle" style="display: none;">
    <div class="pwa-update-accent-bar"></div>
    <div class="pwa-update-glow"></div>
    <div class="pwa-update-inner">
        <div class="pwa-update-banner-header" data-alert-controls>
            <div class="pwa-update-icon-container">
                <div class="pwa-update-icon-glow-ring"></div>
                <img src="/images/icons/icon-72x72.png" class="pwa-update-app-icon" alt="Smart Attendance">
                <span class="pwa-update-pulse-indicator" title="New build ready"></span>
            </div>
            <div class="pwa-update-text-area">
                <div class="pwa-update-meta">
                    <span class="pwa-update-tag" id="pwaUpdateTag">&#10003; Update Ready</span>
                    <span class="pwa-update-version-badge" id="pwaUpdateVersionBadge">{{ $initialChangelog['version_display'] ?? ('v' . $latestVersion) }}</span>
                </div>
                <div class="pwa-update-title" id="pwaUpdateTitle">New Version Available</div>
                <div class="pwa-update-subtitle" id="pwaUpdateSubtitle">Improvements and fixes are ready to install.</div>
                <ul class="pwa-update-notes" id="pwaUpdateNotes" hidden></ul>
                <span style="display:none;" aria-hidden="true">Update Ready Refresh Now</span>
            </div>
            <button type="button" class="alert-dismiss-button" id="pwaDismissUpdatePopupBtn" aria-label="Dismiss update notice">
                <span aria-hidden="true">&times;</span>
            </button>
        </div>
        <div class="pwa-update-banner-actions">
            <button type="button" class="pwa-btn-update-later" id="pwaLaterUpdateBtn">Later</button>
            <button type="button" class="pwa-btn-update-apply" id="pwaApplyUpdateBtn">
                <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" class="pwa-update-spin-icon" style="display:none; animation: ptr-spin 0.8s linear infinite;"><path d="M21.5 2v6h-6M21.34 15.57a10 10 0 1 1-.57-8.38l5.67-5.67"/></svg>
                <span id="pwaApplyUpdateBtnText">Update Now</span>
                <svg class="pwa-btn-arrow-icon" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><line x1="5" y1="12" x2="19" y2="12"></line><polyline points="12 5 19 12 12 19"></polyline></svg>
            </button>
        </div>
    </div>
</div>

<!-- Floating Subtle Fallback Pill (Appears when update is available if modal is snoozed/dismissed) -->
<div class="pwa-update-pill" id="pwaUpdatePill" style="display: none;" role="button" tabindex="0" aria-label="Update Available">
    <span class="pwa-pill-dot"></span>
    <span class="pwa-pill-text">Update Available <strong id="pwaPillVersionBadge">{{ $initialChangelog['version_display'] ?? ('v' . $latestVersion) }}</strong></span>
    <span class="pwa-pill-btn">Update</span>
</div>

<!-- Real-time Connectivity & Install Toast -->
<div class="pwa-network-toast" id="pwaNetworkToast" role="status" aria-live="polite" aria-atomic="true"></div>

@php
    $pwaRuntimeConfig = [
        'installedVersion' => (string) $installedVersion,
        'latestVersion' => (string) $latestVersion,
        'buildId' => (string) $buildId,
        'commitHash' => (string) $commitHash,
        'swCacheVer' => (string) $swCacheVer,
        'swFileMtime' => (int) $swFileMtime,
        'swQueryVer' => (string) $swQueryVer,
        'isAuthenticated' => Auth::check(),
    ];
@endphp
<script @cspNonce>
window.__PWA_CONFIG__ = @json($pwaRuntimeConfig);
</script>
<link rel="stylesheet" href="{{ asset('css/password-toggle.css') }}?v={{ file_exists(public_path('css/password-toggle.css')) ? filemtime(public_path('css/password-toggle.css')) : time() }}">
<script @cspNonce src="{{ asset('js/segmented-inputs.js') }}?v={{ filemtime(public_path('js/segmented-inputs.js')) }}"></script>
<script @cspNonce src="{{ asset('js/password-toggle.js') }}?v={{ file_exists(public_path('js/password-toggle.js')) ? filemtime(public_path('js/password-toggle.js')) : time() }}" defer></script>
<script @cspNonce src="{{ asset('js/pwa-runtime.js') }}?v={{ filemtime(public_path('js/pwa-runtime.js')) }}" defer></script>
@include('partials.device-usage')

@if(app(\App\Services\PhoneNotifications\PhoneNotificationService::class)->shouldRegister(request()))
<script @cspNonce src="{{ asset('js/phone-notifications.js') }}?v={{ filemtime(public_path('js/phone-notifications.js')) }}"
    data-url="{{ route('phone-notifications.store') }}"
    data-firebase="{{ json_encode(app(\App\Services\PhoneNotifications\FirebaseSettings::class)->androidApp()) }}"></script>
@endif
