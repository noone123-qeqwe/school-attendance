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
@unless(request()->routeIs('login', 'register'))
<!-- Floating PWA Install Banner -->
<div class="pwa-install-banner" id="pwaInstallBanner" style="display: none;" data-alert-controls>
    <div class="pwa-banner-icon">
        <img src="/images/icons/icon-72x72.png" alt="Smart Attendance">
    </div>
    <div class="pwa-banner-content">
        <div class="pwa-banner-title">Smart Attendance</div>
        <div class="pwa-banner-subtitle">Quick check-in and alerts</div>
    </div>
    <div class="pwa-banner-actions">
        <button type="button" class="pwa-btn-install pwa-install-trigger" id="pwaBannerInstallBtn">Get app</button>
    </div>
    <button type="button" class="alert-dismiss-button" id="pwaBannerCloseBtn" aria-label="Dismiss install banner">
        <span aria-hidden="true">&times;</span>
    </button>
</div>
@endunless

<!-- Universal PWA Install & Download Modal (Android, iOS & Desktop) -->
<div class="pwa-ios-modal" id="pwaIosModal" role="dialog" aria-modal="true" aria-labelledby="pwaModalTitle">
    <div class="pwa-ios-sheet">
        <div class="pwa-sheet-handle"></div>
        <div class="pwa-sheet-top-row">
            <div class="pwa-sheet-title-wrap">
                <span class="pwa-sheet-title-icon"><i class="bi bi-phone"></i></span>
                <h3 id="pwaModalTitle" class="pwa-sheet-title">Get Mobile App</h3>
            </div>
            <button type="button" id="pwaModalCloseIcon" class="pwa-sheet-close-btn" aria-label="Close modal">&times;</button>
        </div>

        <!-- 1. Main App Hero Card -->
        <div class="pwa-hero-card" id="pwaHeroCard">
            <div class="pwa-hero-header">
                <img src="/images/icons/icon-192x192.png" alt="Smart Attendance" class="pwa-hero-icon" id="pwaHeroIcon">
                <div class="pwa-hero-info">
                    <div style="display:flex; align-items:center; gap:6px; flex-wrap:wrap;">
                        <span class="pwa-hero-badge" id="pwaHeroBadge">Official Android App</span>
                        <span class="pwa-hero-verified" id="pwaHeroVerified"><i class="bi bi-patch-check-fill"></i> Verified</span>
                    </div>
                    <h4 class="pwa-hero-title" id="pwaHeroTitle">Smart Classroom Attendance</h4>
                    <div class="pwa-hero-meta" id="pwaHeroMeta">
                        <span id="pwaHeroVersion">v{{ $latestVersion }}</span>
                        <span class="pwa-meta-dot">•</span>
                        <span id="pwaHeroSize">~4 MB</span>
                        <span class="pwa-meta-dot">•</span>
                        <span id="pwaHeroPlatform">Android</span>
                    </div>
                </div>
            </div>

            <p class="pwa-hero-tagline" id="pwaHeroTagline">Install for faster clock-in, biometric access and instant alerts.</p>

            <!-- Main CTA Download / Action Button -->
            <div class="pwa-cta-container">
                <button type="button" id="pwaModalDownloadApkBtn" class="pwa-hero-dl-btn" data-apk-url="{{ \Illuminate\Support\Facades\Route::has('pwa.download.apk') ? route('pwa.download.apk') : url('/download/apk') }}" data-action="download">
                    <span class="pwa-dl-btn-content" id="pwaDlBtnContent" style="display:flex; align-items:center; justify-content:center; gap:8px;">
                        <i class="bi bi-arrow-down-circle-fill pwa-dl-icon" id="pwaDlIcon"></i>
                        <span class="pwa-dl-label" id="pwaDlLabel">Download APK</span>
                    </span>
                    <span class="pwa-dl-progress-bar" id="pwaDlProgressBar"></span>
                </button>

                <div id="pwaDlStatusAlert" class="pwa-dl-status-banner">
                    <i class="bi bi-check-circle-fill" style="font-size:1.05rem; flex-shrink:0;"></i>
                    <div>
                        <div style="font-weight:700;">Download Started!</div>
                        <div style="font-size:0.75rem; opacity:0.9;">If your browser asks, tap Download anyway. Then open the file to install.</div>
                    </div>
                </div>
            </div>

            <div class="pwa-hero-trust" id="pwaHeroTrust">
                <i class="bi bi-shield-check text-success"></i>
                <span id="pwaHeroTrustText">Official Smart Classroom Attendance App</span>
            </div>
        </div>

        <!-- 2. Simple 3-Step Visual Process -->
        <div class="pwa-mini-steps-section" id="pwaMiniStepsSection">
            <div class="pwa-mini-steps-title" id="pwaStepsHeaderTitle">HOW TO INSTALL</div>
            <div class="pwa-mini-steps-grid" id="pwaModalSteps">
                <div class="pwa-mini-step-box">
                    <div class="pwa-mini-step-num">1</div>
                    <div class="pwa-mini-step-label">DOWNLOAD</div>
                    <div class="pwa-mini-step-hint">Tap Download APK</div>
                </div>
                <div class="pwa-mini-step-box">
                    <div class="pwa-mini-step-num">2</div>
                    <div class="pwa-mini-step-label">INSTALL</div>
                    <div class="pwa-mini-step-hint">Open file &amp; tap Install</div>
                </div>
                <div class="pwa-mini-step-box">
                    <div class="pwa-mini-step-num">3</div>
                    <div class="pwa-mini-step-label">OPEN</div>
                    <div class="pwa-mini-step-hint">Launch from Drawer</div>
                </div>
            </div>
        </div>

        <!-- 3. Collapsible Troubleshooting Section -->
        <details class="pwa-help-details" id="pwaHelpDetails">
            <summary class="pwa-help-summary">
                <span style="display:flex; align-items:center; gap:6px;">
                    <i class="bi bi-question-circle"></i>
                    <span>Having trouble installing?</span>
                </span>
                <i class="bi bi-chevron-down pwa-help-chevron"></i>
            </summary>
            <div class="pwa-help-content" id="pwaHelpContent">
                <div class="pwa-help-item">
                    <span class="pwa-help-bullet"></span>
                    <div><strong>Samsung / Pixel:</strong> Open the downloaded APK and tap Install. The icon appears in your App Drawer (swipe up). Long-press to add to Home.</div>
                </div>
                <div class="pwa-help-item">
                    <span class="pwa-help-bullet"></span>
                    <div><strong>Xiaomi / Redmi / Poco:</strong> If home screen shortcuts are blocked: Settings &gt; Apps &gt; Permissions &gt; enable "Home screen shortcuts".</div>
                </div>
                <div class="pwa-help-item">
                    <span class="pwa-help-bullet"></span>
                    <div><strong>Browser Warning:</strong> Tap "Details" or "Download anyway" if your browser displays a standard prompt for direct APK files.</div>
                </div>
                <div class="pwa-help-item">
                    <span class="pwa-help-bullet"></span>
                    <div><strong>Can't Find Download:</strong> Open your phone's <strong>Files</strong> or <strong>Downloads</strong> app and tap <code>SmartAttendance.apk</code>.</div>
                </div>
            </div>
        </details>

        <!-- 4. Secondary Action Buttons -->
        <div class="pwa-sheet-bottom-actions">
            <button type="button" class="pwa-sheet-btn-secondary" id="pwaIosCloseBtn">Got It</button>
            <button type="button" class="pwa-sheet-btn-check" id="pwaResetStateBtn">
                <i class="bi bi-arrow-repeat me-1"></i> Check Again
            </button>
        </div>
    </div>
</div>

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
