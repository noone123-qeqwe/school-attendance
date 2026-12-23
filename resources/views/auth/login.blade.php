<!DOCTYPE html>
<html lang="en" class="oc-scroll-page login-page">
<head>
    @include('partials.alert-banner-assets')
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <title>Sign In - {{ config('app.name') }}</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link rel="preconnect" href="https://cdn.jsdelivr.net" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&family=JetBrains+Mono:wght@400;500&display=swap" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet" integrity="sha384-9ndCyUaIbzAi2FUVXJi0CjmCapSmO7SnpJef0486qhLnuZ2cdeRhO02iuK6FUUVM" crossorigin="anonymous">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.1/font/bootstrap-icons.css" integrity="sha384-4LISF5TTJX/fLmGSxO53rV4miRxdg84mZsxmO8Rx5jGtp/LbrixFETvWa5a6sESd" crossorigin="anonymous">
    <link rel="stylesheet" href="{{ asset('css/premium.css') }}?v={{ filemtime(public_path('css/premium.css')) }}">
    <link rel="preload" as="image" href="/images/background.jpg">
    @include('partials.pwa-tags', ['pwaThemeColor' => '#14151B'])
    <link rel="stylesheet" href="{{ asset('css/auth-login.css') }}?v={{ filemtime(public_path('css/auth-login.css')) }}">
    <link rel="stylesheet" href="{{ asset('css/biometric-flow.css') }}?v={{ filemtime(public_path('css/biometric-flow.css')) }}">
    <link rel="stylesheet" href="{{ asset('css/face-capture-feedback.css') }}?v={{ filemtime(public_path('css/face-capture-feedback.css')) }}">
</head>
<body>
<svg xmlns="http://www.w3.org/2000/svg" width="0" height="0" aria-hidden="true" style="position:absolute">
    <defs>
        <g id="signin-person"><circle cx="12" cy="7.5" r="4"/><path d="M4.5 21v-2a5 5 0 0 1 5-5h5a5 5 0 0 1 5 5v2"/></g>
        <g id="signin-key"><circle cx="16" cy="8" r="5.5"/><path d="m12 12-9 9m3-3 2 2m1-5 2 2"/></g>
        <g id="signin-lock-fill"><rect x="4.5" y="10" width="15" height="11" rx="2.5"/><path d="M7.5 10V7a4.5 4.5 0 0 1 9 0v3M12 14v3"/></g>
        <g id="signin-fingerprint"><path d="M5 5.5a10 10 0 0 1 14 0M3 13v-1a9 9 0 0 1 18 0v1M4.5 18C6 16 6 14 6 12a6 6 0 1 1 12 0c0 3 .5 4 1.5 5.5M7 20c2-3 2-6 2-8a3 3 0 1 1 6 0c0 3 0 5 2 8M10 22c1.5-3 2-6 2-10m1 6 1 4"/></g>
        <g id="signin-person-bounding-box"><path d="M3 8V5q0-2 2-2h3m8 0h3q2 0 2 2v3m0 8v3q0 2-2 2h-3M8 21H5q-2 0-2-2v-3M8 9v1m8-1v1m-7 5q3 3 6 0"/></g>
        <g id="signin-check-circle"><path d="m5 12 5 5 9-10"/></g>
        <g id="signin-shield-lock"><path d="M12 2 3.5 5v6q0 7 8.5 11 8.5-4 8.5-11V5Z"/><path d="m8.5 12 2.5 2.5 5-5"/></g>
        <g id="signin-chevron-right"><path d="m9 6 6 6-6 6"/></g>
        <g id="signin-phone"><rect x="5" y="2" width="14" height="20" rx="3"/><path d="M11 18h2"/></g>
        <g id="signin-arrow-clockwise"><path d="M20 10a8 8 0 1 0-1 7M20 4v6h-6"/></g>
        <g id="signin-clock-history"><circle cx="12" cy="12" r="9"/><path d="M12 6v6l4 2"/></g>
        <g id="signin-camera-video-off"><path d="M3 3l18 18M8 5h8v6l6-4v10l-3-2M3 7v11h12"/></g>
    </defs>
</svg>

</div>

<div class="login-layout">
<header class="login-topbar">
    <img src="/images/815973132_28114561508245819_4078090034639789685_n.jpg" alt="" class="campus-photo" fetchpriority="high">
    <div class="login-topbar-brand">
        <img src="{{ asset('images/logo.png') }}" alt="" class="glass-logo">
        <div class="login-topbar-copy">
            <div class="login-topbar-title">Smart Classroom Attendance</div>
            <div class="login-topbar-sub">Osme&ntilde;a Colleges Mobo &middot; Est. 1948</div>
        </div>
    </div>
    <div class="campus-caption">
        <span class="campus-meta">Mobo Campus &middot; Est. 1948</span>
        <div>Osme&ntilde;a Colleges</div>
        <p class="campus-caption-subtitle">Your campus attendance portal</p>
    </div>
</header>

<!-- Footer Info Modals -->
<div id="footerModalOverlay" style="display:none;position:fixed;inset:0;height:var(--oc-usable-h,auto);background:rgba(0,0,0,0.65);z-index:99999;backdrop-filter:blur(6px);opacity:0;transition:opacity 0.25s;">
    <div id="footerModalContent" style="position:absolute;top:50%;left:50%;transform:translate(-50%,-50%) scale(0.95);background:linear-gradient(145deg,#1a1218 0%,#0d0a0f 100%);border:1px solid rgba(207,164,111,0.25);border-radius:20px;padding:32px;max-width:520px;width:92%;max-height:80%;overflow-y:auto;color:#f3e7cd;box-shadow:0 25px 60px rgba(0,0,0,0.5);transition:transform 0.25s;">
        <button type="button" id="footerModalCloseBtn" aria-label="Close" style="position:absolute;top:14px;right:14px;background:rgba(255,255,255,0.08);border:none;color:#b39b82;width:32px;height:32px;border-radius:50%;font-size:1.1rem;cursor:pointer;display:flex;align-items:center;justify-content:center;">&times;</button>
        <div id="footerModalBody"></div>
    </div>
</div>
<script @cspNonce>
const footerModals = {
    privacy: `<h3 style="margin:0 0 16px;color:#cfa46f;font-size:1.2rem;"><i class="bi bi-shield-lock-fill me-2"></i>Privacy Policy</h3>
        <p style="color:#b39b82;line-height:1.7;font-size:0.9rem;">The Smart Classroom Attendance System collects only the data necessary for attendance tracking. This includes:</p>
        <ul style="color:#b39b82;line-height:1.9;font-size:0.85rem;padding-left:20px;">
            <li>Student information (name, ID, course, section)</li>
            <li>Attendance records (timestamps, location data during scan)</li>
            <li>Device identifiers for binding verification</li>
            <li>Biometric credential IDs (WebAuthn — no biometric data is stored)</li>
        </ul>
        <p style="color:#b39b82;line-height:1.7;font-size:0.9rem;">Your data is stored securely and is only accessible to authorized school personnel. We do not share personal data with third parties.</p>`,
    terms: `<h3 style="margin:0 0 16px;color:#cfa46f;font-size:1.2rem;"><i class="bi bi-file-earmark-text-fill me-2"></i>Terms of Service</h3>
        <p style="color:#b39b82;line-height:1.7;font-size:0.9rem;">By using the Smart Classroom Attendance System, you agree to:</p>
        <ul style="color:#b39b82;line-height:1.9;font-size:0.85rem;padding-left:20px;">
            <li>Use the system only for legitimate attendance purposes</li>
            <li>Not share your login credentials with others</li>
            <li>Not attempt to manipulate or falsify attendance records</li>
            <li>Report any system issues to the school administration</li>
            <li>Comply with the institution's academic policies</li>
        </ul>
        <p style="color:#b39b82;line-height:1.7;font-size:0.9rem;">Violations may result in disciplinary action as determined by the institution.</p>`
};
function showFooterModal(type) {
    var body = document.getElementById('footerModalBody');
    if (body) body.innerHTML = footerModals[type] || '';
    const overlay = document.getElementById('footerModalOverlay');
    if (overlay) {
        overlay.style.display = 'block';
        requestAnimationFrame(() => {
            overlay.style.opacity = '1';
            var content = document.getElementById('footerModalContent');
            if (content) content.style.transform = 'translate(-50%,-50%) scale(1)';
        });
    }
}
function closeFooterModal() {
    const overlay = document.getElementById('footerModalOverlay');
    if (!overlay) return;
    overlay.style.opacity = '0';
    var content = document.getElementById('footerModalContent');
    if (content) content.style.transform = 'translate(-50%,-50%) scale(0.95)';
    setTimeout(() => { overlay.style.display = 'none'; }, 250);
}
window.showFooterModal = showFooterModal;
window.closeFooterModal = closeFooterModal;

document.addEventListener('DOMContentLoaded', function() {
    document.querySelectorAll('[data-footer-modal]').forEach(function(link) {
        link.addEventListener('click', function(e) {
            e.preventDefault();
            var type = link.getAttribute('data-footer-modal');
            showFooterModal(type);
        });
    });
    var overlay = document.getElementById('footerModalOverlay');
    if (overlay) {
        overlay.addEventListener('click', function(e) {
            if (e.target === overlay) {
                closeFooterModal();
            }
        });
    }
    var closeBtn = document.getElementById('footerModalCloseBtn');
    if (closeBtn) {
        closeBtn.addEventListener('click', function(e) {
            e.preventDefault();
            closeFooterModal();
        });
    }
});

function syncPasswordToggleButton(button, input) {
    if (!button || !input) return;
    const isVisible = input.type === 'text';
    const showSvg = button.querySelector('.eye-svg--show');
    const hideSvg = button.querySelector('.eye-svg--hide');
    if (showSvg && hideSvg) {
        // Hidden password -> eye-off icon; revealed password -> eye icon.
        // Use DOM attributes because SVGElement does not inherit HTMLElement.hidden.
        if (isVisible) {
            showSvg.removeAttribute('hidden');
            hideSvg.setAttribute('hidden', '');
        } else {
            showSvg.setAttribute('hidden', '');
            hideSvg.removeAttribute('hidden');
        }
    } else {
        const icon = button.querySelector('i');
        if (icon) {
            icon.className = isVisible ? 'bi bi-eye' : 'bi bi-eye-slash';
        }
    }
    const isConf = input.name === 'password_confirmation' || (input.id && (input.id.includes('2') || input.id.includes('conf') || input.id.endsWith('_confirmation')));
    const label = isVisible
        ? (isConf ? 'Hide password confirmation' : 'Hide password')
        : (isConf ? 'Show password confirmation' : 'Show password');
    button.setAttribute('aria-label', label);
    button.setAttribute('title', label);
    button.setAttribute('aria-pressed', isVisible ? 'true' : 'false');
}

function toggleEye(inputId, btn, e) {
    if (e) {
        if (e._pwToggled) return;
        e._pwToggled = true;
        if (e.preventDefault) e.preventDefault();
        if (e.stopPropagation) e.stopPropagation();
    }

    let button = btn;
    if (!button && e && e.target && e.target.closest) {
        button = e.target.closest('.eye-toggle, .eye-btn, [data-toggle-password], [id^="btn-toggle-password"]');
    }

    if (!inputId && button) {
        inputId = button.getAttribute('data-toggle-password') || button.getAttribute('aria-controls');
    }

    let input = null;
    if (typeof inputId === 'string') {
        input = document.getElementById(inputId);
    } else if (inputId && inputId.nodeType === 1) {
        input = inputId;
    }

    if (!input && button && button.parentElement) {
        input = button.parentElement.querySelector('input[type="password"], input[type="text"]');
    }
    if (!input) return;

    if (!button) {
        const id = input.id;
        if (id) {
            button = document.querySelector(`button[data-toggle-password="${id}"], button[aria-controls="${id}"], button[onclick*="${id}"]`);
        }
        if (!button && input.parentElement) {
            button = input.parentElement.querySelector('.eye-toggle, .eye-btn, [data-toggle-password], [id^="btn-toggle-password"]');
        }
    }

    // Capture focus state, value, and cursor selection range
    const isCurrentlyFocused = (document.activeElement === input);
    const currentValue = input.value;
    let start = null;
    let end = null;
    try {
        start = input.selectionStart;
        end = input.selectionEnd;
    } catch (err) {}

    // Toggle between masked password and readable text
    input.type = (input.type === 'password') ? 'text' : 'password';
    if (input.value !== currentValue) {
        input.value = currentValue;
    }

    // Synchronize icon and accessibility state
    syncPasswordToggleButton(button, input);

    // Keep input focus and restore cursor without page jump
    if (isCurrentlyFocused) {
        try {
            input.focus({ preventScroll: true });
            if (start !== null && end !== null) {
                input.setSelectionRange(start, end);
            }
        } catch (err) {}
    }
}
window.toggleEye = toggleEye;
window.togglePw = toggleEye;
window.togglePassword = toggleEye;

function resolveToggleTargetInput(btn) {
    if (!btn) return null;
    const targetId = btn.getAttribute('data-toggle-password') || btn.getAttribute('aria-controls');
    let input = targetId ? document.getElementById(targetId) : null;
    if (!input && btn.parentElement) {
        input = btn.parentElement.querySelector('input[type="password"], input[type="text"]');
    }
    return input;
}

function setupPasswordToggleListeners() {
    if (window.__pwToggleBound) return;
    window.__pwToggleBound = true;

    // 1. Pointerdown (mouse & touch): keeps input focus and mobile keyboard open, toggles immediately
    document.addEventListener('pointerdown', function(e) {
        if (e.button !== undefined && e.button !== 0) return;
        const btn = e.target && e.target.closest ? e.target.closest('.eye-toggle, .eye-btn, [data-toggle-password], [id^="btn-toggle-password"]') : null;
        if (!btn) return;

        e.preventDefault();
        btn._suppressNextClick = true;
        clearTimeout(btn._suppressClickTimer);
        btn._suppressClickTimer = setTimeout(function() {
            btn._suppressNextClick = false;
        }, 1200);

        toggleEye(resolveToggleTargetInput(btn), btn, e);
    });

    // 2. Touchstart fallback for older browsers without PointerEvent
    if (!window.PointerEvent) {
        document.addEventListener('touchstart', function(e) {
            const btn = e.target && e.target.closest ? e.target.closest('.eye-toggle, .eye-btn, [data-toggle-password], [id^="btn-toggle-password"]') : null;
            if (!btn) return;

            e.preventDefault();
            btn._suppressNextClick = true;
            clearTimeout(btn._suppressClickTimer);
            btn._suppressClickTimer = setTimeout(function() {
                btn._suppressNextClick = false;
            }, 1200);

            toggleEye(resolveToggleTargetInput(btn), btn, e);
        }, { passive: false });
    }

    // 3. Click handler (keyboard Space/Enter activation, screen readers, and synthetic clicks)
    document.addEventListener('click', function(e) {
        const btn = e.target && e.target.closest ? e.target.closest('.eye-toggle, .eye-btn, [data-toggle-password], [id^="btn-toggle-password"]') : null;
        if (!btn) return;

        e.preventDefault();
        if (e.stopPropagation) e.stopPropagation();

        if (btn._suppressNextClick) {
            btn._suppressNextClick = false;
            clearTimeout(btn._suppressClickTimer);
            return;
        }

        toggleEye(resolveToggleTargetInput(btn), btn, e);
    });

    // Ensure initial icon state matches input type on load / bfcache restore
    function syncAllToggles() {
        document.querySelectorAll('.eye-toggle, .eye-btn, [data-toggle-password]').forEach(function(btn) {
            syncPasswordToggleButton(btn, resolveToggleTargetInput(btn));
        });
    }
    syncAllToggles();
    window.addEventListener('pageshow', syncAllToggles);
}

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', setupPasswordToggleListeners);
} else {
    setupPasswordToggleListeners();
}
</script>


<!-- Auth scene -->
<main class="auth-scene" aria-labelledby="loginTitle">
    <div id="authCard" class="glass-card auth-card-enter">
        <div class="glass-card-sheen" aria-hidden="true"></div>
        <div class="glass-card-inner">
        <header class="login-heading" aria-live="polite">
            <div class="login-card-seal" aria-hidden="true">
                <img src="{{ asset('images/logo.png') }}" alt="">
            </div>
            <h1 class="glass-title" id="loginTitle">Welcome Back</h1>
            <p class="glass-sub" id="loginIntro">Sign in with your ID number, email, or mobile</p>
        </header>

        <!-- Errors -->
        @if(session('success'))
        <div class="glass-success-alert" role="status" data-alert-transient><i class="bi bi-check-circle me-2" aria-hidden="true"></i>{{ session('success') }}</div>
        @endif
        @if(session('error'))
        <div class="glass-alert" role="alert" data-alert-transient><i class="bi bi-exclamation-circle me-2"></i>{{ session('error') }}</div>
        @endif
        @if($errors->any())
        <div class="glass-alert" role="alert" data-alert-transient><i class="bi bi-exclamation-circle me-2"></i>{{ $errors->first() }}</div>
        @endif

        <!-- Single unified form -->
        <form method="POST" action="{{ route('login.submit') }}" id="loginForm" autocomplete="off"
              data-device-url="{{ route('login.device.challenge', [], false) }}"
              data-resume="{{ request()->hasCookie(\App\Services\DeviceUsageService::PERSONAL_COOKIE) ? '1' : '0' }}">
            @csrf
            <input type="hidden" name="device_fingerprint" id="deviceFingerprint">
            <input type="hidden" name="device_key" id="deviceKey">
            @php
                $qrToken = old('qr_token', session('qr_token') ?? request('qr_token'));
            @endphp
            @if($qrToken)
                <input type="hidden" name="qr_token" value="{{ $qrToken }}">
            @endif


            <div class="login-field-group">
                <label class="login-field-label" for="idInput">ID Number, Email, or Mobile</label>
                <div class="glass-input-wrap">
                    <svg class="g-icon" width="19" height="19" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><use href="#signin-person"/></svg>
                    <input type="text" name="identifier" id="idInput"
                           class="glass-input has-action @error('identifier') is-invalid @enderror"
                           placeholder="e.g. 1234569"
                           autocomplete="off" autocapitalize="none" spellcheck="false"
                           value="{{ old('identifier') }}" required
                           @error('identifier') aria-invalid="true" aria-describedby="identifierError" @enderror>
                    <button type="button" id="clearIdBtn" class="field-clear" aria-label="Clear account" hidden>
                        <svg class="clear-icon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m6 6 12 12M6 18 18 6"/></svg>
                    </button>
                </div>
                @error('identifier')
                    <div class="invalid-feedback-custom" id="identifierError">{{ $message }}</div>
                @enderror
            </div>

            <div class="login-field-group login-field-group--password">
                <label class="login-field-label" for="loginPassword">Password</label>
                <div class="glass-input-wrap glass-input-wrap--password">
                    <svg class="g-icon" width="19" height="19" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><use href="#signin-lock-fill"/></svg>
                    <input type="password" name="password" id="loginPassword"
                           class="glass-input has-action @error('password') is-invalid @enderror"
                           placeholder="Enter your password"
                           required autocomplete="off"
                           @error('password') aria-invalid="true" aria-describedby="passwordError" @enderror>
                    <button type="button" id="toggleLoginPassword" class="eye-toggle" data-toggle-password="loginPassword" aria-controls="loginPassword" aria-label="Show password" title="Show password" aria-pressed="false">
                        <svg class="eye-svg eye-svg--show" viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" hidden><path d="M2 12s3.6-7 10-7 10 7 10 7-3.6 7-10 7-10-7-10-7Z"/><circle cx="12" cy="12" r="3"/></svg>
                        <svg class="eye-svg eye-svg--hide" viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M10.733 5.076a10.744 10.744 0 0 1 11.205 6.575 1 1 0 0 1 0 .696 10.747 10.747 0 0 1-1.444 2.49"/><path d="M14.084 14.158a3 3 0 0 1-4.242-4.242"/><path d="M17.479 17.499a10.75 10.75 0 0 1-15.417-5.151 1 1 0 0 1 0-.696 10.75 10.75 0 0 1 4.446-5.143"/><path d="m2 2 20 20"/></svg>
                    </button>
                </div>
                @error('password')
                    <div class="invalid-feedback-custom" id="passwordError">{{ $message }}</div>
                @enderror
                <div class="login-forgot-row">
                    <span id="loginDeviceChoice" aria-live="polite">
                        <span class="glass-remember-label" id="temporarySession" hidden>Temporary Session</span>
                        <label class="glass-remember-label" id="rememberChoice">
                            <input type="checkbox" class="glass-remember-check" id="rememberDevice" name="remember" value="1" autocomplete="off">
                            Remember me
                        </label>
                        <input type="hidden" name="device_ticket" disabled>
                    </span>
                    <a href="{{ route('otp.forgot.form') }}" id="forgotPasswordLink" class="glass-forgot-link">Forgot password?</a>
                </div>
                <div class="login-device-status" id="loginDeviceStatus" data-device-state="idle" role="status" aria-live="polite" hidden>
                    <span class="login-device-status-icon" id="loginDeviceStatusIcon" aria-hidden="true"></span>
                    <div class="login-device-status-copy">
                        <div class="login-device-status-title" id="loginDeviceStatusTitle"></div>
                        <div class="login-device-status-desc" id="loginDeviceStatusDesc"></div>
                    </div>
                </div>
            </div>
            @include('partials.bot-protection', ['honeypotId' => 'login_website_hp', 'withTurnstile' => true])
            <button type="submit" class="glass-btn glass-btn-primary btn-shine" id="loginSubmitBtn">
                <span>Sign in</span>
                <svg class="login-submit-arrow" width="19" height="19" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 12h16m-7-7 7 7-7 7"/></svg>
            </button>

            <div id="fingerprintSection">
                <div id="fpMessage" role="status" style="display:none;"></div>
                <p class="fp-row-hint" id="passkeyAvailability" role="status" hidden></p>
                <div id="passkeyControls">
                    <div class="glass-divider">OR</div>
                    <button type="button" class="fp-row" id="fpRowBtn" aria-labelledby="fpLabel" aria-describedby="fpRowHint" aria-haspopup="dialog" aria-controls="biometricModal">
                        <span id="fpIcon" aria-hidden="true">
                            <svg class="bio-print" width="25" height="25" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><use href="#signin-fingerprint"/></svg>
                            <svg class="bio-face" width="25" height="25" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><use href="#signin-person-bounding-box"/></svg>
                            <svg class="bio-done" width="25" height="25" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><use href="#signin-check-circle"/></svg>
                        </span>
                        <span class="fp-row-copy">
                            <span class="fp-row-label" id="fpLabel">Sign in with Biometrics</span>
                            <span class="fp-row-description" id="fpRowHint">Use this device’s secure sign-in options</span>
                        </span>
                        <svg class="fp-row-arrow" width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m9 18 6-6-6-6"/></svg>
                    </button>
                </div>
            </div>
            <div class="login-recovery-row">
                <button type="button" id="useRecoveryCodeLink" aria-controls="recoveryForm"><svg class="recovery-icon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><use href="#signin-key"/></svg>Use recovery code</button>
            </div>
        </form>

        <form method="POST" action="{{ route('recovery.login') }}" id="recoveryForm" style="display:none;">
            @csrf
            <input type="hidden" name="device_fingerprint" id="recoveryDeviceFingerprint">
            <input type="hidden" name="device_key" id="recoveryDeviceKey">
            <div class="login-field-group">
                <label class="login-field-label" for="recoveryIdentifier">ID Number, Email, or Mobile</label>
                <div class="glass-input-wrap">
                    <svg class="g-icon" width="19" height="19" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><use href="#signin-person"/></svg>
                    <input type="text" id="recoveryIdentifier" name="identifier" class="glass-input" placeholder="ID, email, or mobile" required autocomplete="username" autocapitalize="none" spellcheck="false">
                </div>
            </div>
            <div class="login-field-group">
                <label class="login-field-label" for="recoveryCode">Recovery code</label>
                <div class="glass-input-wrap">
                    <svg class="g-icon" width="19" height="19" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><use href="#signin-key"/></svg>
                    <input type="text" id="recoveryCode" name="recovery_code" class="glass-input" placeholder="e.g. A1B2-C3D4" required autocomplete="off" spellcheck="false">
                </div>
            </div>
            @include('partials.bot-protection', ['honeypotId' => 'recovery_website_hp', 'withTurnstile' => true])
            <button type="submit" class="glass-btn glass-btn-primary" id="recoverySubmitBtn">Sign in with code</button>
            <button type="button" class="glass-btn glass-btn-secondary" id="backToLoginBtn"><x-back-arrow /> Back to sign in</button>
        </form>

        <div class="glass-link-row">
            Don’t have an account? <a href="{{ route('register') }}">Register here</a>
        </div>
        </div>
    </div>
</main>

<footer class="login-footer">
    <small class="login-footer-copyright"><span class="login-footer-copyright-main">&copy; {{ date('Y') }} Osme&ntilde;a Colleges.</span> <span class="login-footer-copyright-rights">All rights reserved.</span></small>
    <div class="login-footer-right">
        <nav class="login-footer-links" aria-label="Legal links">
            <a href="{{ route('privacy') }}"><i class="bi bi-shield-lock" aria-hidden="true"></i>Privacy Policy</a>
            <a href="{{ route('terms') }}"><i class="bi bi-file-earmark-text" aria-hidden="true"></i>Terms of Service</a>
        </nav>
    </div>
</footer>
</div>

@php
    $loginFaceOrchestrator = app(\App\Services\Biometric\FaceBiometricOrchestrator::class);
    $loginFaceProvider = $loginFaceOrchestrator->activeProvider();
    $loginFaceReady = app(\App\Services\FeatureFlagService::class)->enabled('feature.face_verification')
        && ($loginFaceOrchestrator->usesGoBackend()
            ? app(\App\Services\Biometric\GoBiometricClient::class)->isEnabled()
            : app(\App\Services\LiveProfileFaceMatcher::class)->attendanceReady());
@endphp
<!-- Biometric Not Registered / Setup & Status Modal -->
<div id="biometricModal" class="bio-modal-overlay" style="display:none;" aria-hidden="true" role="dialog" aria-modal="true" aria-labelledby="bioModalTitle" aria-describedby="bioModalDesc"
     data-face-guidance-url="{{ Vite::asset('resources/js/attendance-face-guidance.js') }}"
     data-face-options-url="{{ route('webauthn.face.options') }}"
     data-face-chunk-url="{{ route('webauthn.face.chunk') }}"
     data-face-login-url="{{ route('webauthn.face.login') }}"
     data-face-provider="{{ $loginFaceProvider }}"
     data-face-verify-session-url="{{ route('biometrics.face.verify.session') }}"
     data-face-verify-complete-url="{{ route('biometrics.face.verify.complete') }}"
     data-face-session-cancel-url="{{ route('biometrics.face.session.cancel') }}"
     data-face-login-enabled="{{ $loginFaceReady ? 'true' : 'false' }}"
     data-apk-download-url="{{ \Illuminate\Support\Facades\Route::has('pwa.download.apk') ? route('pwa.download.apk') : url('/download/apk') }}">
    <div class="bio-modal-backdrop" id="bioModalBackdrop"></div>
    <div class="bio-modal-dialog">
        <div class="bio-modal-card">
            <!-- Close button -->
            <button type="button" class="bio-modal-close" id="bioModalCloseBtn" aria-label="Close">
                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="m6 6 12 12M6 18 18 6"/></svg>
            </button>

            <aside class="bio-auth-visual" aria-hidden="true">
                <div class="bio-auth-visual-stage">
                    <span class="bio-auth-visual-orbit"></span>
                    <img class="bio-auth-visual-face" src="{{ asset('images/registration-face.svg') }}" alt="" width="856" height="856" loading="lazy" decoding="async">
                    <img class="bio-auth-visual-fingerprint" src="{{ asset('images/registration-fingerprint.webp') }}" alt="" width="856" height="856" loading="lazy" decoding="async">
                    <svg class="bio-auth-visual-password" width="48" height="48" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><use href="#signin-shield-lock"/></svg>
                </div>
                <span class="bio-auth-visual-kicker"><i class="bi bi-shield-lock" aria-hidden="true"></i> Secure campus sign-in</span>
                <p class="bio-auth-visual-caption" id="bioAuthVisualCaption">Verify with the secure sign-in method on your device.</p>
            </aside>

            <header class="bio-dialog-heading">
                <div class="bio-dialog-icon" aria-hidden="true">
                    <svg width="24" height="24" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" fill="none">
                        <use id="bioModalIcon" href="#signin-shield-lock"/>
                    </svg>
                </div>
                <h2 class="bio-modal-title" id="bioModalTitle" tabindex="-1">Sign in with biometrics</h2>
                <div class="bio-modal-user-pill" id="bioModalUserPill" style="display:none;">
                    <i class="bi bi-person-badge" aria-hidden="true"></i><span id="bioModalUserText"></span>
                </div>
            </header>
            <p class="bio-modal-desc" id="bioModalDesc">Choose a verification option below to sign in.</p>

            <!-- Biometric / Sign-In Option Selection List -->
            <div id="bioModalMethodsWrap" style="display:none;">
                <div class="bio-method-list" id="bioModalMethodsList" role="group" aria-label="Sign-in options"></div>
            </div>

            <div id="bioModalProgress" class="bio-dialog-progress" role="status" hidden>
                <span id="bioModalProgressIcon" class="biometric-spinner" aria-hidden="true"></span>
                <span id="bioModalProgressText"></span>
            </div>

            <!-- Inline Identifier Input (when Face Verification starts without a typed ID) -->
            <div id="bioModalIdentifierWrap" style="display:none;">
                <label class="bio-modal-input-label" for="bioModalIdentifierInput">Student ID, Email, or Mobile</label>
                <div class="glass-input-wrap">
                    <i class="bi bi-person-fill g-icon"></i>
                    <input type="text" id="bioModalIdentifierInput" class="glass-input" placeholder="Enter your Student ID or Email" autocomplete="username">
                </div>
            </div>

            <!-- Guided Live Camera Face Verification Panel -->
            <div id="bioModalFaceWrap" hidden>
                <div class="bio-login-progress-wrap" style="margin-top:0;margin-bottom:10px;">
                    <div class="bio-login-progress-meta">
                        <span id="bioFaceProgressLabel">0/5 samples captured</span>
                        <span id="bioFaceLivenessStatus" role="status">Starting camera…</span>
                    </div>
                    <div class="bio-login-progress-bar" role="progressbar" aria-label="Face verification samples"
                        aria-valuemin="0" aria-valuemax="5" aria-valuenow="0">
                        <div class="bio-login-progress-fill" id="bioFaceProgressFill" style="width:0%"></div>
                    </div>
                    <progress id="bioFaceProgress" value="0" max="5" hidden></progress>
                </div>
                <div class="bio-login-camera-box" id="bioFaceCameraBox" data-phase="starting">
                    <video id="bioFaceCameraVideo" class="bio-login-face-feed" autoplay playsinline muted></video>
                    <canvas id="bioFaceCaptureCanvas" style="display:none;"></canvas>
                    <div class="bio-login-reticle-corner tl"></div>
                    <div class="bio-login-reticle-corner tr"></div>
                    <div class="bio-login-reticle-corner bl"></div>
                    <div class="bio-login-reticle-corner br"></div>
                    <div class="bio-login-laser-bar" id="bioFaceLaserBar"></div>
                    <div class="bio-face-oval-reticle" id="bioFaceOvalGuide" data-state="searching"></div>
                    <div class="bio-login-hud-badge" id="bioFaceStatusPill">
                        <span class="bio-login-pulse-dot" id="bioFaceStatusDot" aria-hidden="true"></span>
                        <span id="bioFaceStatusText" aria-live="polite" aria-atomic="true">Starting camera…</span>
                    </div>
                </div>
                @include('partials.camera-light-controls', ['cameraLightId' => 'bioFaceLight'])
                <p id="bioFaceCaptureConfirmation" class="bio-face-confirm-text" role="status"></p>
            </div>

            <!-- Inline Password Verification Field (for setup flow) -->
            <div id="bioModalPasswordWrap" style="display:none;">
                <label class="bio-modal-input-label" for="bioModalPasswordInput">Account password</label>
                <div class="glass-input-wrap">
                    <i class="bi bi-lock-fill g-icon"></i>
                    <input type="password" id="bioModalPasswordInput" required maxlength="1024" class="glass-input has-eye" placeholder="Enter your password" autocomplete="current-password">
                    <button type="button" class="eye-toggle" data-toggle-password="bioModalPasswordInput" aria-controls="bioModalPasswordInput" aria-label="Show password" title="Show password" aria-pressed="false">
                        <svg class="eye-svg eye-svg--show" viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" hidden><path d="M2 12s3.6-7 10-7 10 7 10 7-3.6 7-10 7-10-7-10-7Z"/><circle cx="12" cy="12" r="3"/></svg>
                        <svg class="eye-svg eye-svg--hide" viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M10.733 5.076a10.744 10.744 0 0 1 11.205 6.575 1 1 0 0 1 0 .696 10.747 10.747 0 0 1-1.444 2.49"/><path d="M14.084 14.158a3 3 0 0 1-4.242-4.242"/><path d="M17.479 17.499a10.75 10.75 0 0 1-15.417-5.151 1 1 0 0 1 0-.696 10.75 10.75 0 0 1 4.446-5.143"/><path d="m2 2 20 20"/></svg>
                    </button>
                </div>
            </div>

            <!-- Explicit Consent for Device Credential Registration -->
            <div id="bioModalConsentWrap" style="display:none;margin-bottom:14px;">
                <label for="bioModalConsentCheckbox" style="display:flex;align-items:flex-start;gap:10px;padding:11px 13px;border-radius:12px;border:1px solid rgba(255,255,255,0.16);background:rgba(28, 18, 18,0.52);font-size:0.78rem;line-height:1.45;color:#D6CCC6;cursor:pointer;text-align:left;">
                    <input type="checkbox" id="bioModalConsentCheckbox" style="margin-top:3px;width:16px;height:16px;flex-shrink:0;cursor:pointer;">
                    <span>I agree to link this device key to my account. Anyone authorized by this device can unlock the key. Sign-in also requires my account password. My fingerprint stays on the device.</span>
                </label>
            </div>

            <!-- Inline Alert Message -->
            <!-- Action Buttons -->
            <div class="bio-modal-actions">
                <button type="button" class="glass-btn glass-btn-primary" id="bioModalPrimaryBtn">
                    Set up biometrics
                </button>
                <button type="button" class="bio-modal-secondary-btn" id="bioModalSecondaryBtn">
                    Enter password
                </button>
                <button type="button" class="bio-modal-secondary-btn" id="bioModalCancelBtn" hidden>
                    Cancel
                </button>
            </div>
        </div>
    </div>
</div>

@include('partials.face-camera-capture-script')
<script src="{{ asset('js/login-device.js') }}?v={{ filemtime(public_path('js/login-device.js')) }}" @cspNonce defer></script>
<script src="{{ asset('js/device-passkey-capabilities.js') }}?v={{ filemtime(public_path('js/device-passkey-capabilities.js')) }}" @cspNonce></script>
<script @cspNonce>
// Account identifiers are never persisted by the portal.
var idInput = document.getElementById('idInput');
var clearIdBtn = document.getElementById('clearIdBtn');
function forgetLoginHints() {
    try {
        ['attendance_saved_accounts', 'attendance_saved_identifier', 'attendance_remember_identifier',
            'attendance_browser_passkeys'].forEach(function (key) { localStorage.removeItem(key); });
        window.AndroidDeviceBridge?.setLastIdentifier?.('');
    } catch (_) {}
}
function updateAccountBanner() {
    if (clearIdBtn && idInput) clearIdBtn.hidden = !idInput.value.trim();
}
function clearSavedAccount() {
    forgetLoginHints();
    if (idInput) { idInput.value = ''; idInput.dispatchEvent(new Event('input')); idInput.focus(); }
    var password = document.getElementById('loginPassword');
    if (password) password.value = '';
    updateAccountBanner();
    if (typeof updateForgotHref === 'function') updateForgotHref();
}
window.clearAllSavedAccounts = clearSavedAccount;
forgetLoginHints();
updateAccountBanner();

if (clearIdBtn) {
    clearIdBtn.addEventListener('click', function(e) {
        e.preventDefault();
        clearSavedAccount();
    });
}


function clearErrorStates() {
    var alerts = document.querySelectorAll('.glass-alert, .invalid-feedback-custom');
    alerts.forEach(function(el) { el.style.display = 'none'; });
    if (idInput) idInput.classList.remove('is-invalid');
    var pass = document.getElementById('loginPassword');
    if (pass) pass.classList.remove('is-invalid');
    updateAccountBanner();
}

if (idInput) {
    idInput.addEventListener('input', function() {
        clearErrorStates();
        updateAccountBanner();
    });
    idInput.addEventListener('change', updateAccountBanner);
}
var passInput = document.getElementById('loginPassword');
if (passInput) {
    passInput.addEventListener('input', clearErrorStates);
}

// Show the loading state on submit.
var loginForm = document.getElementById('loginForm');
if (loginForm) {
    loginForm.addEventListener('submit', function() {
        clearErrorStates();

        if (idInput && idInput.value) {
            idInput.value = idInput.value.trim();
        }

        var btn = document.getElementById('loginSubmitBtn');
        if (btn) {
            setTimeout(function() {
                btn.disabled = true;
                btn.innerHTML = '<span class="btn-spinner"></span>Signing in…';
            }, 10);
        }
    });
}

// Switch between Login Form and Recovery Code Form
var recoveryForm = document.getElementById('recoveryForm');
var loginTitle = document.getElementById('loginTitle');
var loginIntro = document.getElementById('loginIntro');
var defaultLoginTitle = loginTitle.textContent;
var defaultLoginIntro = loginIntro.textContent;
function showSignInForm(recovering) {
    loginForm.style.display = recovering ? 'none' : 'block';
    recoveryForm.style.display = recovering ? 'block' : 'none';
    loginTitle.textContent = recovering ? 'Account recovery' : defaultLoginTitle;
    loginIntro.textContent = recovering ? 'Sign in with one of your saved recovery codes.' : defaultLoginIntro;
    var recoveryId = document.getElementById('recoveryIdentifier');
    if (recovering) {
        recoveryId.value = idInput.value;
        (recoveryId.value.trim() ? document.getElementById('recoveryCode') : recoveryId).focus();
    } else {
        document.getElementById('recoveryCode').value = '';
        idInput.focus();
    }
}

document.getElementById('useRecoveryCodeLink').addEventListener('click', function() {
    showSignInForm(true);
});

if (recoveryForm) {
    recoveryForm.addEventListener('submit', function() {
        try {
            var devKey = (typeof window.getOrCreateDeviceKey === 'function')
                ? window.getOrCreateDeviceKey()
                : (localStorage.getItem('student_device_key') || localStorage.getItem('attendance_device_uuid') || '');
            var rfpInput = document.getElementById('recoveryDeviceFingerprint');
            var rkeyInput = document.getElementById('recoveryDeviceKey');
            if (rfpInput && devKey) rfpInput.value = devKey;
            if (rkeyInput && devKey) rkeyInput.value = devKey;
        } catch (e) {}

        var rbtn = document.getElementById('recoverySubmitBtn');
        if (rbtn) {
            setTimeout(function() {
                rbtn.disabled = true;
                rbtn.innerHTML = '<span class="btn-spinner"></span>Signing in…';
            }, 10);
        }
    });
}

document.getElementById('backToLoginBtn').addEventListener('click', function() {
    showSignInForm(false);
});

// ── BIOMETRIC / WEBAUTHN AUTHENTICATION ─────────────────────────────────────
var fpSec = document.getElementById('fingerprintSection');
var fpRowBtn = document.getElementById('fpRowBtn');
var fpLabel = document.getElementById('fpLabel');
var fpHint = document.getElementById('fpHint');
var fpIcon = document.getElementById('fpIcon');
var biometricQrToken = document.querySelector('#loginForm input[name="qr_token"]')?.value;

var bioAbortController = null;
var bioAbortReason = null; // 'user' | 'timeout' | 'superseded' | null
var activeBioAttemptId = 0;
var bioWatchdogTimer = null;
var biometricReturnFocus = null;
var biometricPreviousOverflow = '';
var isBioPending = false;
var biometricRedirectStarted = false;
var passkeySignInCheck = null;
var cachedPasskeyCapability = null;
var cameraSignInCheck = null;
var cachedCameraCapability = null;
var cameraDeviceChangeBound = false;
var cachedServerMethods = null;
var bioFaceStream = null;
var bioFaceDetector = null;
var bioFaceLighting = null;

function getActiveDeviceCopy(capability) {
    var cap = capability || cachedPasskeyCapability || null;
    if (cap && cap.signInCopy) return cap.signInCopy;
    if (window.DevicePasskeys && typeof window.DevicePasskeys.getDeviceSignInCopy === 'function') {
        return window.DevicePasskeys.getDeviceSignInCopy(cap);
    }
    return {
        os: 'unknown',
        osLabel: 'This Device',
        isDesktop: false,
        passkeyName: 'Device biometrics',
        passkeyShort: 'biometric sign-in',
        passkeyDesc: 'Use fingerprint or face recognition supported by your device. It may request its own unlock method if needed.',
        passkeyIcon: 'bi-shield-lock',
        passkeyBtnLabel: 'Verify with biometrics',
        passkeyUseBtn: 'Use device biometrics',
        passkeyRetryName: 'Try device verification again',
        passkeyPromptTitle: 'Device biometric sign-in',
        passkeyPromptMessage: 'Enter your Student ID, Email, or Mobile Number to check for biometric sign-in registered on this device.',
        passkeyPromptBtn: 'Verify with biometrics',
        passkeyNoCredTitle: 'No biometric sign-in registered on this device',
        passkeyLinkTitle: 'Link this device',
        passkeyIncompleteTitle: 'Device verification incomplete',
        passkeyUnavailableTitle: 'Device verification unavailable',
        passkeyRegisterDesc: 'Confirm your account password, then verify on a trusted device.',
        passkeyVerifyTitle: 'Verify with device biometrics',
        passkeyVerifyMessage: 'Follow the fingerprint, face, or supported unlock prompt on your device.',
        faceDesc: 'Capture a live camera face scan to verify liveness and sign in.'
    };
}

function buildFaceSignInOption(capability) {
    var copy = getActiveDeviceCopy(capability);
    return {
        id: 'face',
        name: 'Face verification',
        desc: copy.faceDesc || 'Capture a live camera face scan to verify liveness and sign in.',
        icon: 'bi-person-bounding-box',
        accentClass: 'bio-method-icon-box--face'
    };
}

function refreshCameraCapability(forceRefresh) {
    if (!forceRefresh && cameraSignInCheck) return cameraSignInCheck;
    if (!forceRefresh && cachedCameraCapability) return Promise.resolve(cachedCameraCapability);

    if (!cameraDeviceChangeBound
        && typeof navigator !== 'undefined'
        && navigator.mediaDevices
        && typeof navigator.mediaDevices.addEventListener === 'function') {
        cameraDeviceChangeBound = true;
        navigator.mediaDevices.addEventListener('devicechange', function() {
            cachedCameraCapability = null;
            refreshCameraCapability(true);
        });
    }

    var probe = (window.DevicePasskeys && typeof window.DevicePasskeys.checkCamera === 'function')
        ? window.DevicePasskeys.checkCamera()
        : Promise.resolve({
            available: Boolean(
                window.isSecureContext
                && typeof navigator !== 'undefined'
                && navigator.mediaDevices
                && typeof navigator.mediaDevices.getUserMedia === 'function'
            ),
            verified: false,
            cameraCount: null,
            reason: null
        });

    cameraSignInCheck = Promise.resolve(probe).then(function(result) {
        cachedCameraCapability = result || { available: false, verified: false, reason: 'unknown' };
        syncBiometricRowButton();
        return cachedCameraCapability;
    }).catch(function() {
        cachedCameraCapability = { available: false, verified: false, reason: 'unknown' };
        syncBiometricRowButton();
        return cachedCameraCapability;
    }).finally(function() {
        cameraSignInCheck = null;
    });
    return cameraSignInCheck;
}

function syncBiometricRowButton() {
    if (isBioPending || biometricRedirectStarted) return;
    var copy = getActiveDeviceCopy(cachedPasskeyCapability);
    var hasPasskey = Boolean(cachedPasskeyCapability && cachedPasskeyCapability.available);
    var serverMethods = getPreloadedServerMethods();
    var hasFace = canRequestFaceSignIn(serverMethods, cachedCameraCapability);

    if (fpLabel) {
        if (hasPasskey && hasFace) {
            fpLabel.textContent = 'Sign in with Biometrics';
        } else if (hasPasskey) {
            fpLabel.textContent = 'Sign in with ' + copy.passkeyName;
        } else if (hasFace) {
            fpLabel.textContent = 'Sign in with Face Verification';
        } else {
            fpLabel.textContent = 'Sign in with Biometrics';
        }
    }
    if (fpIcon) fpIcon.dataset.icon = !hasPasskey && hasFace ? 'face' : 'print';
    if (typeof updateBiometricHint === 'function') {
        updateBiometricHint();
    }
}

function getBioFaceLightControl() {
    if (!bioFaceLighting && typeof window.CameraLighting?.mount === 'function') {
        bioFaceLighting = window.CameraLighting.mount(document.getElementById('bioFaceLight'));
    }
    return bioFaceLighting;
}

var bioFaceGuidancePromise = null;
function loadBioFaceGuidance(url) {
    if (!url) return Promise.reject(createWebAuthnError('NotSupportedError', 'Face detection assets are not available.'));
    if (!bioFaceGuidancePromise) {
        bioFaceGuidancePromise = import(url).catch(function(err) {
            bioFaceGuidancePromise = null;
            throw err;
        });
    }
    return bioFaceGuidancePromise;
}

function stopFaceLoginCapture(disposeModel) {
    try { bioFaceLighting?.stop?.(); } catch (e) {}
    if (bioFaceStream && typeof bioFaceStream.getTracks === 'function') {
        bioFaceStream.getTracks().forEach(function(track) {
            try { track.stop(); } catch (e) {}
        });
    }
    bioFaceStream = null;
    if (disposeModel) {
        if (bioFaceGuidancePromise) {
            bioFaceGuidancePromise.then(function(mod) { mod?.disposeDetector?.(); }).catch(function() {});
        } else if (bioFaceDetector && typeof bioFaceDetector.close === 'function') {
            try { bioFaceDetector.close(); } catch (e) {}
        }
        bioFaceDetector = null;
    }
    var video = document.getElementById('bioFaceCameraVideo');
    if (video) video.srcObject = null;
    var canvas = document.getElementById('bioFaceCaptureCanvas');
    if (canvas) canvas.width = 0;
}
if (typeof window !== 'undefined' && typeof window.addEventListener === 'function') {
    window.addEventListener('pagehide', function() { stopFaceLoginCapture(true); });
}

function createWebAuthnError(name, message, extra) {
    var err = new Error(message);
    err.name = name || 'Error';
    if (extra && typeof extra === 'object') {
        Object.keys(extra).forEach(function(key) { err[key] = extra[key]; });
    }
    return err;
}

function clearBioWatchdog() {
    if (bioWatchdogTimer) {
        clearTimeout(bioWatchdogTimer);
        bioWatchdogTimer = null;
    }
}

function abortActiveBiometricAttempt(reason) {
    clearBioWatchdog();
    stopFaceLoginCapture();
    bioAbortReason = reason || 'user';
    if (bioAbortController) {
        try { bioAbortController.abort(); } catch (e) {}
        bioAbortController = null;
    }
}

function startNewBiometricAttempt() {
    if (bioAbortController || bioWatchdogTimer) {
        abortActiveBiometricAttempt('superseded');
    }
    activeBioAttemptId += 1;
    bioAbortReason = null;
    bioAbortController = new AbortController();
    return {
        id: activeBioAttemptId,
        controller: bioAbortController,
        signal: bioAbortController.signal
    };
}

function isStaleBiometricAttempt(attemptObj) {
    return !attemptObj
        || attemptObj.id !== activeBioAttemptId
        || attemptObj.controller.signal.aborted;
}

async function fetchJsonWithTimeout(url, options, timeoutMs, attemptObj) {
    var reqTimeout = timeoutMs || 15000;
    var reqController = new AbortController();
    var timedOut = false;

    var onAttemptAbort = function() {
        try { reqController.abort(); } catch (e) {}
    };
    if (attemptObj && attemptObj.signal) {
        if (attemptObj.signal.aborted) {
            throw createWebAuthnError('AbortError', 'Operation cancelled.');
        }
        attemptObj.signal.addEventListener('abort', onAttemptAbort, { once: true });
    }

    var timer = setTimeout(function() {
        timedOut = true;
        try { reqController.abort(); } catch (e) {}
    }, reqTimeout);

    try {
        var fetchOptions = Object.assign({}, options || {}, { signal: reqController.signal });
        var response = await fetch(url, fetchOptions);
        var rawText = await response.text();
        var data = null;
        if (rawText) {
            try {
                data = JSON.parse(rawText);
            } catch (parseErr) {
                data = null;
            }
        }
        return { response: response, data: data };
    } catch (err) {
        if (timedOut) {
            throw createWebAuthnError('TimeoutError', 'The server took too long to respond. Please check your connection and try again.');
        }
        if (attemptObj && attemptObj.signal && attemptObj.signal.aborted) {
            throw createWebAuthnError(
                bioAbortReason === 'timeout' ? 'TimeoutError' : 'AbortError',
                bioAbortReason === 'timeout'
                    ? 'The verification request timed out.'
                    : 'Verification was cancelled.'
            );
        }
        throw err;
    } finally {
        clearTimeout(timer);
        if (attemptObj && attemptObj.signal) {
            attemptObj.signal.removeEventListener('abort', onAttemptAbort);
        }
    }
}

async function runWithCredentialWatchdog(credentialPromiseFactory, timeoutMs, attemptObj) {
    var watchdogMs = Math.min(Math.max(Number(timeoutMs) || 45000, 15000), 65000) + 2500;
    clearBioWatchdog();

    return new Promise(function(resolve, reject) {
        var settled = false;
        var finish = function(fn, val) {
            if (settled) return;
            settled = true;
            clearBioWatchdog();
            if (attemptObj && attemptObj.signal) {
                attemptObj.signal.removeEventListener('abort', onAbort);
            }
            fn(val);
        };

        var onAbort = function() {
            if (bioAbortReason === 'timeout') {
                finish(reject, createWebAuthnError('TimeoutError', 'Biometric verification timed out before your device completed the prompt.'));
            } else {
                finish(reject, createWebAuthnError('AbortError', 'Verification was cancelled.'));
            }
        };

        if (attemptObj && attemptObj.signal) {
            if (attemptObj.signal.aborted) {
                onAbort();
                return;
            }
            attemptObj.signal.addEventListener('abort', onAbort, { once: true });
        }

        bioWatchdogTimer = setTimeout(function() {
            if (!settled && attemptObj && attemptObj.id === activeBioAttemptId) {
                abortActiveBiometricAttempt('timeout');
            }
        }, watchdogMs);

        var credPromise;
        try {
            credPromise = credentialPromiseFactory();
        } catch (syncErr) {
            finish(reject, syncErr);
            return;
        }

        Promise.resolve(credPromise).then(
            function(cred) { finish(resolve, cred); },
            function(err) { finish(reject, err); }
        );
    });
}

async function checkPasskeyAvailability(operation) {
    return await window.DevicePasskeys?.check(operation) || { available: false, reason: 'unknown' };
}

function passkeyAvailabilityMessage(result, operation) {
    if (result && result.reason === 'insecure') {
        return operation === 'create'
            ? 'Biometric setup requires a secure (HTTPS) connection.'
            : 'Biometric sign-in requires a secure (HTTPS) connection. Sign in with your password.';
    }
    if (result && result.reason === 'unavailable') {
        return operation === 'create'
            ? 'This browser couldn’t find fingerprint or face sign-in on this device. Check your device settings.'
            : 'Enable fingerprint or face recognition in your device settings, then try again.';
    }
    if (result && result.reason === 'unsupported') {
        return 'This browser does not support device biometric sign-in. Sign in with your password.';
    }
    return window.DevicePasskeys?.message(result, operation)
        || 'Biometric availability couldn’t be checked. Sign in with your password.';
}

function refreshPasskeySignIn() {
    if (passkeySignInCheck) return passkeySignInCheck;

    var status = document.getElementById('passkeyAvailability');
    var controls = document.getElementById('passkeyControls');
    if (controls) controls.hidden = false;
    if (fpRowBtn) fpRowBtn.disabled = isBioPending;
    var cameraPromise = refreshCameraCapability(false);
    passkeySignInCheck = Promise.all([checkPasskeyAvailability('get'), cameraPromise]).then(function(results) {
        var result = results[0];
        cachedPasskeyCapability = result;
        if (status) {
            status.hidden = true;
            status.textContent = '';
        }
        if (controls) controls.hidden = false;
        if (fpRowBtn) fpRowBtn.disabled = isBioPending;
        syncBiometricRowButton();
        return result;
    }).finally(function() {
        passkeySignInCheck = null;
    });
    return passkeySignInCheck;
}

function completeBiometricLogin(result) {
    if (biometricRedirectStarted) return;
    biometricRedirectStarted = true;
    isBioPending = true;
    if (fpLabel) fpLabel.textContent = '✓ Authenticated! Opening dashboard...';
    if (fpHint) fpHint.textContent = 'Loading your dashboard';
    if (fpIcon) fpIcon.dataset.icon = 'done';
    if (fpRowBtn) {
        fpRowBtn.disabled = true;
        fpRowBtn.style.opacity = '1';
        fpRowBtn.removeAttribute('title');
    }
    if (typeof showBiometricProgress === 'function') {
        showBiometricProgress('Signed in', 'Opening your dashboard.', '', 'Opening dashboard…', { complete: true });
    }

    // Begin the navigation before optional account storage or native bridge
    // calls. A slow device bridge must not hold up the dashboard request.
    window.location.replace(result.redirect || '{{ route("home") }}');

    forgetLoginHints();
}

function resetBiometricButton() {
    clearBioWatchdog();
    isBioPending = false;
    if (!fpRowBtn) return;
    fpRowBtn.disabled = false;
    fpRowBtn.style.opacity = '1';
    fpRowBtn.style.cursor = 'pointer';
    fpRowBtn.removeAttribute('title');
    syncBiometricRowButton();
}

function biometricText(copy) {
    return String(copy || '')
        .replace(/^<i class="bi [^"]+"><\/i>/, '')
        .replace(/<br\s*\/?>/gi, '\n')
        .replace(/<\/?strong>/gi, '')
        .trim();
}

function showFpMessage(type, html) {
    var el = document.getElementById('fpMessage');
    if (!el) return;
    var styles = {
        info:    'background:rgba(212,175,55,0.15);border:1px solid rgba(212,175,55,0.4);color:#f3e7cd;',
        warning: 'background:rgba(248,113,113,0.15);border:1px solid rgba(248,113,113,0.4);color:#fca5a5;',
        error:   'background:rgba(220,38,38,0.2);border:1px solid rgba(220,38,38,0.4);color:#fca5a5;',
        success: 'background:rgba(74,222,128,0.15);border:1px solid rgba(74,222,128,0.4);color:#86efac;'
    };
    el.style.cssText = (styles[type] || styles.info) + 'display:block;border-radius:10px;padding:10px 14px;font-size:0.8rem;margin-bottom:8px;line-height:1.5;';
    el.textContent = biometricText(html);
    clearTimeout(el._timer);
    el._timer = setTimeout(function() { el.style.display = 'none'; }, 10000);
}

function hideFpMessage() {
    var el = document.getElementById('fpMessage');
    if (el) { el.style.display = 'none'; clearTimeout(el._timer); }
}

function focusPasswordField() {
    var passInput = document.getElementById('loginPassword');
    if (passInput) {
        passInput.focus();
        passInput.style.borderColor = '#d4af37';
        passInput.style.boxShadow = '0 0 0 4px rgba(212, 175, 55, 0.35)';
        setTimeout(function() {
            passInput.style.borderColor = '';
            passInput.style.boxShadow = '';
        }, 1500);
    }
}

// ── BIOMETRIC MODAL CONTROLLER & SETUP FLOW ─────────────────────────────────
let activeSetupIdentifier = '';
let currentPrimaryModalCallback = null;
let currentSecondaryModalCallback = null;
function signInIconHref(icon) {
    var id = 'signin-' + (icon || '').replace(/^bi-/, '');
    return document.getElementById(id) ? '#' + id : '#signin-shield-lock';
}

function signInIcon(icon, size) {
    var svg = document.getElementById('bioModalIcon').ownerSVGElement.cloneNode(false);
    svg.setAttribute('aria-hidden', 'true');
    svg.setAttribute('width', size);
    svg.setAttribute('height', size);
    var use = document.createElementNS(svg.namespaceURI, 'use');
    use.setAttribute('href', signInIconHref(icon));
    svg.appendChild(use);
    return svg;
}

function openBiometricModal(config) {
    config = config || {};
    if (Array.isArray(config.methods)) {
        config.methods = config.methods.filter(function (method) { return method.id !== 'setup_device'; });
    }
    var modal = document.getElementById('biometricModal');
    if (!modal) return;
    
    var titleEl = document.getElementById('bioModalTitle');
    var descEl = document.getElementById('bioModalDesc');
    var pillEl = document.getElementById('bioModalUserPill');
    var pillTextEl = document.getElementById('bioModalUserText');
    var methodsWrap = document.getElementById('bioModalMethodsWrap');
    var methodsList = document.getElementById('bioModalMethodsList');
    var primaryBtn = document.getElementById('bioModalPrimaryBtn');
    var secondaryBtn = document.getElementById('bioModalSecondaryBtn');
    var cancelBtn = document.getElementById('bioModalCancelBtn');
    var passWrap = document.getElementById('bioModalPasswordWrap');
    var consentWrap = document.getElementById('bioModalConsentWrap');
    var consentBox = document.getElementById('bioModalConsentCheckbox');
    var idWrap = document.getElementById('bioModalIdentifierWrap');
    var faceWrap = document.getElementById('bioModalFaceWrap');
    var progress = document.getElementById('bioModalProgress');
    var progressText = document.getElementById('bioModalProgressText');
    var progressIcon = document.getElementById('bioModalProgressIcon');
    var wasOpen = modal.classList.contains('active');
    if (!wasOpen) {
        biometricReturnFocus = document.activeElement === document.body ? fpRowBtn : document.activeElement;
        biometricPreviousOverflow = document.body.style.overflow;
    }
    if (!config.showFaceCapture) {
        stopFaceLoginCapture();
    }
    hideFpMessage();
    modal.dataset.tone = config.badgeType || 'info';
    var isFaceView = !!config.showFaceCapture
        || config.headerIcon === 'bi-person-bounding-box'
        || /face/i.test(config.title || '');
    var hasFaceChoice = Array.isArray(config.methods) && config.methods.some(function(method) { return method.id === 'face'; });
    var hasDeviceChoice = Array.isArray(config.methods) && config.methods.some(function(method) { return method.id === 'fingerprint'; });
    var hasMethodChoices = Array.isArray(config.methods) && config.methods.length > 0;
    var authView = config.complete
        ? 'success'
        : (isFaceView
            ? 'face'
            : (hasFaceChoice && hasDeviceChoice
                ? 'choices'
                : (hasFaceChoice ? 'face' : (hasDeviceChoice ? 'device' : (hasMethodChoices ? 'password' : 'device')))));
    modal.dataset.authView = authView;
    var visualCaption = document.getElementById('bioAuthVisualCaption');
    if (visualCaption) {
        visualCaption.textContent = authView === 'face'
            ? 'Follow the guide while your camera checks your live face scan.'
            : (authView === 'choices'
                ? 'Choose a sign-in method available on this device.'
                : (authView === 'success'
                    ? 'Your identity is confirmed. Signing you in automatically…'
                    : (authView === 'password'
                        ? 'Use your account password to sign in.'
                        : 'Your device confirms the sign-in. Raw biometric data stays on your device.')));
    }
    var dismissible = !config.complete && config.dismissible !== false;
    modal.dataset.dismissible = String(dismissible);
    if (titleEl) titleEl.textContent = config.title || 'Sign in with biometrics';
    if (descEl) descEl.textContent = biometricText(config.message || 'Choose a verification option below to sign in.');
    if (progress) progress.hidden = !config.progress;
    if (progressText) progressText.textContent = config.progress || '';
    if (progressIcon) {
        progressIcon.className = config.complete ? 'bi bi-check-circle-fill bio-progress-complete' : 'biometric-spinner';
    }
    var closeBtn = document.getElementById('bioModalCloseBtn');
    if (closeBtn) closeBtn.hidden = !dismissible;
    
    if (config.identifier) {
        activeSetupIdentifier = config.identifier;
        if (pillEl) pillEl.style.display = 'inline-flex';
        if (pillTextEl) pillTextEl.textContent = config.identifier;
    } else {
        if (pillEl) pillEl.style.display = 'none';
    }
    
    if (idWrap) {
        idWrap.style.display = config.showIdentifier ? 'block' : 'none';
        var modalIdInput = document.getElementById('bioModalIdentifierInput');
        if (modalIdInput && typeof config.prefillIdentifier === 'string') {
            modalIdInput.value = config.prefillIdentifier;
        }
    }
    if (faceWrap) {
        faceWrap.hidden = !config.showFaceCapture;
    }
    if (passWrap) {
        passWrap.style.display = config.showPassword ? 'block' : 'none';
    }
    if (consentWrap) {
        consentWrap.style.display = config.showConsent ? 'block' : 'none';
        if (consentBox && config.resetConsent) {
            consentBox.checked = false;
        }
    }

    if (methodsWrap && methodsList) {
        if (Array.isArray(config.methods) && config.methods.length > 0) {
            methodsWrap.style.display = 'block';
            methodsList.innerHTML = '';
            config.methods.forEach(function(method) {
                var card = document.createElement('button');
                card.type = 'button';
                card.className = 'bio-method-card';
                if (method.disabled) {
                    card.classList.add('is-unavailable');
                    card.setAttribute('aria-disabled', 'true');
                }
                card.setAttribute('data-bio-method', method.id);
                card.setAttribute('aria-label', method.name + ' - ' + method.desc + (method.availabilityNote ? ' ' + method.availabilityNote : ''));

                var leftDiv = document.createElement('div');
                leftDiv.className = 'bio-method-left';

                var iconBox = document.createElement('div');
                iconBox.className = 'bio-method-icon-box' + (method.accentClass ? ' ' + method.accentClass : '');
                iconBox.appendChild(signInIcon(method.icon, 21));
                leftDiv.appendChild(iconBox);

                var infoDiv = document.createElement('div');
                infoDiv.className = 'bio-method-info';
                var nameDiv = document.createElement('div');
                nameDiv.className = 'bio-method-name';
                nameDiv.textContent = method.name;
                var descDiv = document.createElement('div');
                descDiv.className = 'bio-method-desc';
                descDiv.textContent = method.desc;
                infoDiv.appendChild(nameDiv);
                infoDiv.appendChild(descDiv);
                if (method.availabilityNote) {
                    var availabilityDiv = document.createElement('span');
                    availabilityDiv.className = 'bio-method-availability';
                    availabilityDiv.textContent = method.availabilityNote;
                    infoDiv.appendChild(availabilityDiv);
                }
                leftDiv.appendChild(infoDiv);

                var arrowIcon = signInIcon('bi-chevron-right', 17);
                arrowIcon.classList.add('bio-method-arrow');

                card.appendChild(leftDiv);
                card.appendChild(arrowIcon);

                card.addEventListener('click', function(e) {
                    e.preventDefault();
                    if (method.disabled) return;
                    if (typeof config.onMethodSelect === 'function') {
                        config.onMethodSelect(method);
                    }
                });

                methodsList.appendChild(card);
            });
        } else {
            methodsWrap.style.display = 'none';
            methodsList.innerHTML = '';
        }
    }

    currentPrimaryModalCallback = typeof config.onPrimaryClick === 'function' ? config.onPrimaryClick : handleSetupBiometricsClick;
    currentSecondaryModalCallback = typeof config.onSecondaryClick === 'function' ? config.onSecondaryClick : closeBiometricModalAndFocusPassword;

    if (primaryBtn) {
        primaryBtn.hidden = !!(config.hidePrimaryBtn || config.primaryBtnText === false);
        primaryBtn.style.display = primaryBtn.hidden ? 'none' : '';
        primaryBtn.textContent = biometricText(config.primaryBtnText || 'Set up biometrics');
        primaryBtn.disabled = !!config.primaryDisabled;
    }

    if (secondaryBtn) {
        if (config.secondaryBtnText === '' || config.secondaryBtnText === false) {
            secondaryBtn.hidden = true;
        } else {
            secondaryBtn.hidden = false;
            secondaryBtn.textContent = biometricText(config.secondaryBtnText || 'Enter password');
        }
        secondaryBtn.style.display = secondaryBtn.hidden ? 'none' : '';
    }
    if (cancelBtn) {
        cancelBtn.hidden = !config.showCancelBtn;
        cancelBtn.style.display = cancelBtn.hidden ? 'none' : '';
    }
    
    var modalIcon = document.getElementById('bioModalIcon');
    if (modalIcon) {
        modalIcon.setAttribute('href', signInIconHref(config.headerIcon));
    }

    modal.style.display = 'flex';
    modal.classList.add('active');
    modal.setAttribute('aria-hidden', 'false');
    document.body.style.overflow = 'hidden';
    if (!config.complete) {
        var firstMethodBtn = methodsList ? methodsList.querySelector('button.bio-method-card') : null;
        var focusTarget = config.showIdentifier
            ? document.getElementById('bioModalIdentifierInput')
            : (config.showPassword
                ? document.getElementById('bioModalPasswordInput')
                : (firstMethodBtn || (primaryBtn && !primaryBtn.hidden && !primaryBtn.disabled ? primaryBtn : titleEl)));
        focusTarget?.focus({ preventScroll: true });
    }
}

function showBiometricProgress(title, message, identifier, progress, options = {}) {
    openBiometricModal({
        title, message, identifier,
        hidePrimaryBtn: true,
        headerIcon: options.complete ? 'bi-check-circle' : (options.icon || 'bi-shield-lock'),
        badgeType: options.complete ? 'success' : 'info',
        complete: options.complete,
        dismissible: options.dismissible,
        progress: options.complete ? 'Your account is ready.' : progress,
        secondaryBtnText: options.complete ? false : (options.allowPassword ? 'Use password' : (options.dismissible === false ? false : 'Cancel')),
        showCancelBtn: Boolean(options.allowPassword),
        onSecondaryClick: options.allowPassword ? closeBiometricModalAndFocusPassword : closeBiometricModal
    });
}

function closeBiometricModal() {
    abortActiveBiometricAttempt('user');
    resetBiometricButton();
    var modal = document.getElementById('biometricModal');
    if (!modal) return;
    if (!modal.classList.contains('active')) return;
    modal.classList.remove('active');
    var passwordInput = document.getElementById('bioModalPasswordInput');
    if (passwordInput) passwordInput.value = '';
    (biometricReturnFocus || fpRowBtn)?.focus({ preventScroll: true });
    biometricReturnFocus = null;
    modal.setAttribute('aria-hidden', 'true');
    modal.style.display = 'none';
    document.body.style.overflow = biometricPreviousOverflow;
}

function closeBiometricModalAndFocusPassword() {
    closeBiometricModal();
    focusPasswordField();
}

function closeBiometricModalAndFocusIdentifier() {
    closeBiometricModal();
    setTimeout(function() {
        if (idInput) {
            idInput.focus();
            idInput.style.borderColor = '#d4af37';
            idInput.style.boxShadow = '0 0 0 4px rgba(212, 175, 55, 0.35)';
            setTimeout(function() { 
                if (idInput) {
                    idInput.style.borderColor = ''; 
                    idInput.style.boxShadow = '';
                }
            }, 2500);
        }
    }, 320);
}

document.addEventListener('keydown', function(e) {
    var modal = document.getElementById('biometricModal');
    if (!modal?.classList.contains('active')) return;
    if (e.key === 'Escape' && modal.dataset.dismissible !== 'false') {
        e.preventDefault();
        closeBiometricModal();
    }
    if (e.key !== 'Tab') return;
    var controls = Array.from(modal.querySelectorAll('button:not(:disabled), input:not(:disabled), a[href]'))
        .filter(control => control.getClientRects().length > 0);
    var first = controls[0];
    var last = controls.at(-1);
    if (!first || (!modal.contains(document.activeElement) || (e.shiftKey && document.activeElement === first) || (!e.shiftKey && document.activeElement === last))) {
        e.preventDefault();
        (e.shiftKey ? last : first)?.focus();
    }
});

function showPasskeySetupUnavailable(identifier, capability) {
    var updateUrl = capability?.reason === 'update-app' && document.getElementById('biometricModal')?.dataset?.apkDownloadUrl;
    openBiometricModal({
        title: 'Biometric setup unavailable',
        identifier: identifier,
        message: passkeyAvailabilityMessage(capability, 'create'),
        badgeType: 'warning',
        primaryBtnText: updateUrl ? 'Download app update' : 'Enter password',
        secondaryBtnText: 'Back to options',
        onPrimaryClick: updateUrl ? function() { window.location.assign(updateUrl); } : closeBiometricModalAndFocusPassword,
        onSecondaryClick: function() { openBiometricSignInChoices(identifier); }
    });
}

async function openBiometricSetupModal(identifier, signal) {
    var capability = await checkPasskeyAvailability('create');
    if (signal?.aborted) return;
    resetBiometricButton();
    activeSetupIdentifier = identifier || (idInput ? idInput.value.trim() : '');
    if (!capability.available) {
        showPasskeySetupUnavailable(activeSetupIdentifier, capability);
        return;
    }
    openBiometricModal({
        title: 'Register this device',
        headerIcon: capability.supportsFingerprintSpecificUi ? 'bi-fingerprint' : 'bi-shield-lock',
        identifier: activeSetupIdentifier,
        message: 'Confirm your password and consent below. ' + (capability.disclaimer || 'Your device verifies you locally. The school saves a public key and device details.'),
        showPassword: true,
        showConsent: true,
        resetConsent: true,
        badgeType: 'info',
        primaryBtnText: capability.supportsFingerprintSpecificUi ? 'Verify & register fingerprint' : 'Verify & register device',
        secondaryBtnText: 'Enter password',
        showCancelBtn: true,
        onPrimaryClick: handleSetupBiometricsClick,
        onSecondaryClick: closeBiometricModalAndFocusPassword
    });
}

async function handleSetupBiometricsClick() {
    if (isBioPending) return;
    var passInputInForm = document.getElementById('loginPassword');
    var passInputInModal = document.getElementById('bioModalPasswordInput');
    var consentBox = document.getElementById('bioModalConsentCheckbox');
    
    var password = passInputInModal?.value || passInputInForm?.value || '';

    if (!consentBox?.checked) {
        openBiometricModal({
            title: 'Consent required',
            identifier: activeSetupIdentifier,
            message: 'Please check the consent box below to link this device’s fingerprint or face sign-in to your account.',
            showPassword: true,
            showConsent: true,
            badgeType: 'warning',
            primaryBtnText: 'Verify and set up biometrics',
            secondaryBtnText: 'Enter password',
            showCancelBtn: true,
            onPrimaryClick: handleSetupBiometricsClick,
            onSecondaryClick: closeBiometricModalAndFocusPassword
        });
        return;
    }

    if (!password) {
        openBiometricModal({
            title: 'VERIFY YOUR ACCOUNT',
            identifier: activeSetupIdentifier,
            message: 'Confirm your account password to register fingerprint or face sign-in for this device.',
            showPassword: true,
            showConsent: true,
            badgeType: 'warning',
            primaryBtnText: 'Verify and set up biometrics',
            secondaryBtnText: 'Enter password',
            showCancelBtn: true,
            onPrimaryClick: handleSetupBiometricsClick,
            onSecondaryClick: closeBiometricModalAndFocusPassword
        });
        return;
    }

    passInputInModal.value = '';
    await startBiometricRegistration(activeSetupIdentifier, password, consentBox.checked);
}

async function startBiometricRegistration(identifier, password, consentAccepted) {
    if (consentAccepted !== true) return;
    if (window.location.hostname === '127.0.0.1') {
        const targetUrl = window.location.href.replace('//127.0.0.1', '//localhost');
        window.location.replace(targetUrl);
        return;
    }

    var attemptObj = startNewBiometricAttempt();
    isBioPending = true;
    showBiometricProgress('Preparing biometric registration', 'Checking fingerprint and face sign-in support on this device.', identifier, 'Checking this browser…');

    try {
        var capability = await checkPasskeyAvailability('create');
        if (isStaleBiometricAttempt(attemptObj)) return;
        if (!capability.available) {
            resetBiometricButton();
            showPasskeySetupUnavailable(identifier, capability);
            return;
        }

        showBiometricProgress('Checking your password', 'After this check, your device will ask you to confirm biometric registration.', identifier, 'Step 1 of 2 · Checking account');
        var optFetch = await fetchJsonWithTimeout('{{ route("webauthn.setup.options") }}', {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                'X-CSRF-TOKEN': '{{ csrf_token() }}',
                'Content-Type': 'application/json',
                'Accept': 'application/json'
            },
            body: JSON.stringify({ identifier: identifier, password: password, consent_accepted: consentAccepted })
        }, 15000, attemptObj);
        if (isStaleBiometricAttempt(attemptObj)) return;

        var optRes = optFetch.response;
        var opts = optFetch.data;

        if (!optRes.ok || !opts || !opts.success) {
            resetBiometricButton();
            if (optRes.status === 419) {
                openBiometricModal({
                    title: 'Session expired',
                    identifier: identifier,
                    message: 'Your security token expired. Refresh the page and try again, or sign in with your password.',
                    badgeType: 'warning',
                    primaryBtnText: 'Refresh page',
                    secondaryBtnText: 'Enter password',
                    showCancelBtn: true,
                    onPrimaryClick: function() { window.location.reload(); },
                    onSecondaryClick: closeBiometricModalAndFocusPassword
                });
                return;
            }
            var errMsg = (opts && opts.message) || 'Verification failed. Please check your password.';
            openBiometricModal({
                title: 'ACCOUNT VERIFICATION FAILED',
                identifier: identifier,
                message: errMsg,
                showPassword: true,
                badgeType: 'danger',
                primaryBtnText: 'Try again',
                secondaryBtnText: 'Enter password',
                showCancelBtn: true,
                onPrimaryClick: handleSetupBiometricsClick,
                onSecondaryClick: closeBiometricModalAndFocusPassword
            });
            return;
        }

        const scan = () => {
            showBiometricProgress('Confirm on your device', 'Follow your fingerprint or face prompt to register this device.', identifier, 'Waiting for your device…', { icon: 'bi-shield-lock' });
            return runWithCredentialWatchdog(
                () => window.DevicePasskeys.registerFingerprint(opts, attemptObj.signal), opts.timeout, attemptObj
            );
        };
        let registration;
        if (window.DevicePasskeys.needsTap('create')) {
            registration = await new Promise((resolve, reject) => {
                const cancel = () => resolve(null);
                attemptObj.signal.addEventListener('abort', cancel, { once: true });
                openBiometricModal({
                    title: 'Ready to register',
                    identifier,
                    message: 'Confirm fingerprint or face registration on this device.',
                    primaryBtnText: 'Register biometrics',
                    secondaryBtnText: 'Enter password',
                    showCancelBtn: true,
                    onSecondaryClick: closeBiometricModalAndFocusPassword,
                    onPrimaryClick: () => {
                        attemptObj.signal.removeEventListener('abort', cancel);
                        scan().then(resolve, reject);
                    }
                });
            });
        } else {
            registration = await scan();
        }
        if (isStaleBiometricAttempt(attemptObj) || !registration) return;
        showBiometricProgress('Saving biometric sign-in', 'Linking this device to your account.', identifier, 'Saving credential…');
        var setupDeviceKey = window.getOrCreateDeviceKey?.() || '';
        var saveFetch = await fetchJsonWithTimeout('{{ route("webauthn.setup.register") }}', {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                'Content-Type': 'application/json',
                'X-CSRF-TOKEN': '{{ csrf_token() }}',
                'Accept': 'application/json'
            },
            body: JSON.stringify({
                ...registration,
                device_name: capability?.defaultDeviceName || undefined,
                biometric_type: capability?.biometricType || 'device_lock',
                consent_accepted: consentAccepted,
                remember: false,
                device_key: setupDeviceKey,
                qr_token: biometricQrToken
            })
        }, 15000, attemptObj);
        if (isStaleBiometricAttempt(attemptObj)) return;

        var saveRes = saveFetch.response;
        var regResult = saveFetch.data;

        if (saveRes.ok && regResult && regResult.success) {
            window.DevicePasskeys.confirmRegistration(registration);
            resetBiometricButton();
            forgetLoginHints();
            if (idInput) { idInput.value = identifier; updateAccountBanner(); }

            openBiometricModal({
                title: 'Biometrics ready',
                headerIcon: 'bi-shield-lock',
                identifier: identifier,
                message: 'Your device key is ready. Use it with your account password to sign in.',
                badgeType: 'success',
                primaryBtnText: 'Continue',
                secondaryBtnText: false,
                onPrimaryClick: function() {
                    closeBiometricModal();
                    window.location.href = regResult.redirect || '{{ route("home") }}';
                }
            });
        } else {
            throw new Error((regResult && regResult.message) || 'Failed to save biometric credential.');
        }
    } catch (err) {
        if (attemptObj.id !== activeBioAttemptId || (attemptObj.signal.aborted && bioAbortReason !== 'timeout')) return;
        console.error('Biometric setup error:', err);
        resetBiometricButton();

        if (showNativeBiometricError(err, identifier, 'register')) return;
        if (err.name === 'TimeoutError') {
            openBiometricModal({
                title: 'Setup timed out',
                identifier: identifier,
                message: 'Biometric registration timed out. Make sure fingerprint or face recognition is enabled in your device settings, then try again or sign in with your password.',
                badgeType: 'warning',
                primaryBtnText: 'Try again',
                secondaryBtnText: 'Enter password',
                showCancelBtn: true,
                onPrimaryClick: handleSetupBiometricsClick,
                onSecondaryClick: closeBiometricModalAndFocusPassword
            });
            return;
        }
        if (err.name === 'NotAllowedError') {
            showFpMessage('warning', 'Biometric registration was cancelled or timed out.');
            openBiometricModal({
                title: 'Registration cancelled',
                identifier: identifier,
                message: 'Biometric setup was cancelled or didn’t finish. You can try registering again, or sign in using your password.',
                badgeType: 'warning',
                primaryBtnText: 'Try again',
                secondaryBtnText: 'Enter password',
                showCancelBtn: true,
                onPrimaryClick: handleSetupBiometricsClick,
                onSecondaryClick: closeBiometricModalAndFocusPassword
            });
            return;
        }
        var msg = 'Biometric setup could not be completed.';
        if (navigator.onLine === false) {
            msg = 'You appear to be offline. Reconnect to the internet and try again.';
        } else if (err.name === 'InvalidStateError') {
            msg = 'Fingerprint or face sign-in from this device is already registered on this account.';
        } else if (err.name === 'SecurityError') {
            msg = 'This page domain or HTTPS configuration does not allow fingerprint or face registration here.';
        } else if (err.message) {
            msg = err.message;
        }
        showFpMessage('error', msg);
        openBiometricModal({
            title: 'Biometric setup failed',
            identifier: identifier,
            message: msg + ' You can sign in using your password or try setup again.',
            badgeType: 'warning',
            primaryBtnText: 'Try again',
            secondaryBtnText: 'Enter password',
            showCancelBtn: true,
            onPrimaryClick: handleSetupBiometricsClick,
            onSecondaryClick: closeBiometricModalAndFocusPassword
        });
    }
}

// Direct action to register biometrics on this account
function handleDirectReEnrollClick(e) {
    if (e) e.preventDefault();
    hideFpMessage();
    var idVal = idInput ? idInput.value.trim() : '';
    if (!idVal) {
        showFpMessage('warning', 'Please enter your Student ID, Email, or Mobile Number first.');
        openBiometricModal({
            title: 'Enter account identifier',
            message: 'Please enter your Student ID, Email, or Mobile Number first so we can register biometric sign-in on this account.',
            badgeType: 'warning',
            primaryBtnText: 'Enter identifier',
            secondaryBtnText: 'Cancel',
            onPrimaryClick: closeBiometricModalAndFocusIdentifier,
            onSecondaryClick: closeBiometricModal
        });
        if (idInput) {
            idInput.focus();
            idInput.style.borderColor = '#d4af37';
            setTimeout(function() { if (idInput) idInput.style.borderColor = ''; }, 2500);
        }
        return;
    }
    openBiometricSetupModal(idVal);
}

// Handle biometric login button click
async function handleBiometricLogin() {
    if (biometricRedirectStarted) return;
    hideFpMessage();

    if (isBioPending) return;

    return openBiometricSignInChoices(idInput ? idInput.value.trim() : '');
}

function canRequestFaceSignIn(serverOpts, cameraCap) {
    if (serverOpts && serverOpts.face_login_enabled === false) return false;
    var resolvedCamera = cameraCap !== undefined ? cameraCap : cachedCameraCapability;
    if (resolvedCamera && resolvedCamera.available === false) return false;
    return Boolean(
        window.isSecureContext
        && typeof navigator !== 'undefined'
        && navigator.mediaDevices
        && typeof navigator.mediaDevices.getUserMedia === 'function'
    );
}

function updateFaceCaptureStatus(message, statusText, visualState) {
    var pillText = document.getElementById('bioFaceStatusText');
    var liveness = document.getElementById('bioFaceLivenessStatus');
    var statusDot = document.getElementById('bioFaceStatusDot');
    if (pillText && message) pillText.textContent = message;
    if (liveness && (statusText || message)) liveness.textContent = statusText || message;
    if (statusDot && visualState) statusDot.dataset.state = visualState;
}

function promptModalIdentifier(config, prefill, errorMessage) {
    openBiometricModal({
        title: config.title,
        headerIcon: config.headerIcon,
        badgeType: errorMessage ? 'warning' : 'info',
        message: errorMessage || config.message,
        showIdentifier: true,
        prefillIdentifier: prefill || '',
        primaryBtnText: config.primaryBtnText,
        secondaryBtnText: 'Enter password',
        showCancelBtn: true,
        onPrimaryClick: function() {
            var modalIdInput = document.getElementById('bioModalIdentifierInput');
            var entered = modalIdInput ? modalIdInput.value.trim() : '';
            if (!entered) {
                promptModalIdentifier(config, '', 'Enter your Student ID, Email, or Mobile Number to continue.');
                return;
            }
            if (idInput) {
                idInput.value = entered;
                if (typeof updateAccountBanner === 'function') updateAccountBanner();
                window.LoginDevice?.recheck?.();
            }
            config.onSubmit(entered);
        },
        onSecondaryClick: closeBiometricModalAndFocusPassword
    });
}

function promptFaceIdentifier(prefill, errorMessage) {
    promptModalIdentifier({
        title: 'Face verification',
        headerIcon: 'bi-person-bounding-box',
        message: 'Enter your Student ID, Email, or Mobile Number so we can check your registered face profile.',
        primaryBtnText: 'Start camera',
        onSubmit: startFaceVerificationLogin
    }, prefill, errorMessage);
}

function promptFingerprintIdentifier(prefill, errorMessage, authenticationMethod) {
    var copy = getActiveDeviceCopy();
    promptModalIdentifier({
        title: copy.passkeyPromptTitle,
        headerIcon: copy.passkeyIcon,
        message: copy.passkeyPromptMessage,
        primaryBtnText: copy.passkeyPromptBtn,
        onSubmit: function(identifier) { startFingerprintWithIdentifier(identifier, authenticationMethod); }
    }, prefill, errorMessage);
}

function getPreloadedServerMethods() {
    if (cachedServerMethods) return cachedServerMethods;
    var attr = document.getElementById('biometricModal')?.dataset?.faceLoginEnabled;
    if (attr === 'true' || attr === 'false') {
        var faceEnabled = attr === 'true';
        cachedServerMethods = {
            success: true,
            discoverable: true,
            available_methods: faceEnabled ? ['fingerprint', 'face'] : ['fingerprint'],
            face_login_enabled: faceEnabled
        };
        return cachedServerMethods;
    }
    return null;
}

async function fetchAvailableBiometricMethods(attemptObj) {
    try {
        var resFetch = await fetchJsonWithTimeout('{{ route("webauthn.available.methods") }}', {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                'X-CSRF-TOKEN': '{{ csrf_token() }}',
                'Content-Type': 'application/json',
                'Accept': 'application/json'
            },
            body: JSON.stringify({})
        }, 10000, attemptObj);
        if (resFetch.response.ok && resFetch.data && resFetch.data.success) {
            cachedServerMethods = resFetch.data;
            return resFetch.data;
        }
    } catch (err) {
        if (attemptObj && attemptObj.signal && attemptObj.signal.aborted) {
            throw err;
        }
    }
    return null;
}

async function fetchFingerprintLoginOptions(identifier, attemptObj) {
    return fetchJsonWithTimeout('{{ route("webauthn.login.options") }}', {
        method: 'POST',
        credentials: 'same-origin',
        headers: {
            'X-CSRF-TOKEN': '{{ csrf_token() }}',
            'Content-Type': 'application/json',
            'Accept': 'application/json'
        },
        body: JSON.stringify({ identifier: identifier, biometric_method: 'device_lock' })
    }, 15000, attemptObj);
}

function showMissingDeviceKey(identifier, options) {
    var methods = [];
    var canUseCamera = canRequestFaceSignIn(options);
    if (canUseCamera) methods.push(buildFaceSignInOption());
    methods.push({
        id: 'password', name: 'Enter password', desc: 'Sign in to this account without linking the device.',
        icon: 'bi-lock-fill', accentClass: 'bio-method-icon-box--password'
    });
    openBiometricModal({
        title: 'No matching key for this account',
        headerIcon: getActiveDeviceCopy().passkeyIcon,
        identifier: identifier,
        badgeType: 'warning',
        message: 'On a borrowed device, sign in with your password'
            + (canUseCamera ? ' or use the app’s camera to verify your face.' : '.')
            + ' You can enroll a credential in Settings on a personal device.',
        methods: methods,
        hidePrimaryBtn: true,
        secondaryBtnText: false,
        showCancelBtn: true,
        onMethodSelect: function(selected) {
            if (selected.id === 'face') startFaceVerificationLogin(identifier);
            else closeBiometricModalAndFocusPassword();
        }
    });
}

async function startFingerprintWithIdentifier(identifier, authenticationMethod) {
    if (biometricRedirectStarted || isBioPending) return;
    authenticationMethod = authenticationMethod || window.DevicePasskeys.verificationMethod(cachedPasskeyCapability) || 'device-biometric';
    var resolvedIdentifier = (identifier || (idInput ? idInput.value : '') || '').trim();
    if (!resolvedIdentifier) {
        promptFingerprintIdentifier('', undefined, authenticationMethod);
        return;
    }

    var copy = getActiveDeviceCopy();
    var attemptObj = startNewBiometricAttempt();
    showBiometricProgress('Checking device registration', 'Looking for a device linked to your account.', resolvedIdentifier, 'Checking account…', { icon: copy.passkeyIcon, allowPassword: true });
    try {
        var optFetch = await fetchFingerprintLoginOptions(resolvedIdentifier, attemptObj);
        if (isStaleBiometricAttempt(attemptObj)) return;
        var optRes = optFetch.response;
        var opts = optFetch.data;
        if (opts?.code === 'BIOMETRIC_UNAVAILABLE'
            || (optRes.ok && opts?.success && (!Array.isArray(opts.allowCredentials) || opts.allowCredentials.length === 0))) {
            showMissingDeviceKey(resolvedIdentifier, opts);
            return;
        }
        if (!optRes.ok || !opts || !opts.success) {
            if (optRes.status === 419) {
                throw createWebAuthnError('SessionExpiredError', 'Your session security token expired. Refresh this page and try again.');
            }
            if (optRes.status === 429) {
                throw createWebAuthnError('RateLimitError', 'Too many sign-in attempts. Wait a moment and try again.');
            }
            throw new Error((opts && opts.message) || 'Device sign-in could not be started.');
        }
        // A borrowed phone may have strong biometrics and only another account's key.
        // Check the selected account before collecting a password or starting a prompt.
        if (opts.requires_password && window.DevicePasskeys.needsRegistrationChoice?.(opts)) {
            showMissingDeviceKey(resolvedIdentifier, opts);
            return;
        }
        authenticationMethod = window.DevicePasskeys.resolveVerificationMethod(authenticationMethod, opts);
        if (opts.requires_password || window.DevicePasskeys.needsTap('get', opts)) {
            var readyAt = performance.now();
            openBiometricModal({
                title: authenticationMethod === 'fingerprint' ? 'Verify fingerprint' : copy.passkeyVerifyTitle,
                headerIcon: authenticationMethod === 'fingerprint' ? 'bi-fingerprint' : copy.passkeyIcon,
                identifier: resolvedIdentifier,
                message: opts.requires_password
                    ? (authenticationMethod === 'fingerprint'
                        ? 'Enter the password for this account, then use its enrolled fingerprint. Face unlock and device PIN are not used for this option.'
                        : 'Enter the password for this account, then complete your device’s verification prompt.')
                    : (authenticationMethod === 'fingerprint'
                        ? 'Use the enrolled fingerprint to unlock this account’s strong security key. Face unlock and device PIN are not used.'
                        : copy.passkeyVerifyMessage),
                showPassword: Boolean(opts.requires_password),
                primaryBtnText: authenticationMethod === 'fingerprint' ? 'Verify with fingerprint' : copy.passkeyBtnLabel,
                secondaryBtnText: 'Use password only',
                showCancelBtn: true,
                onPrimaryClick: function() {
                    if (isStaleBiometricAttempt(attemptObj)) return;
                    var field = document.getElementById('bioModalPasswordInput');
                    if (opts.requires_password && !field?.value) {
                        field?.focus();
                        field?.reportValidity?.();
                        return;
                    }
                    var password = opts.requires_password ? field.value : undefined;
                    if (field) field.value = '';
                    if (performance.now() - readyAt > 45000) startFingerprintWithIdentifier(resolvedIdentifier, authenticationMethod);
                    else performBiometricLogin(resolvedIdentifier, opts, password, authenticationMethod);
                },
                onSecondaryClick: closeBiometricModalAndFocusPassword
            });
            return;
        }
        performBiometricLogin(resolvedIdentifier, opts, undefined, authenticationMethod);
    } catch (err) {
        if (!isStaleBiometricAttempt(attemptObj)) handleBiometricSignInError(err, resolvedIdentifier, null, authenticationMethod);
    }
}

async function startFaceVerificationLogin(identifier) {
    var faceDiagnosticStartedAt = performance.now();
    var finishFaceDiagnostic = function() {};
    var faceDiagnosticOutcome = 'error';
    var faceDiagnosticFinished = false;
    if (biometricRedirectStarted || isBioPending) return;
    var resolvedIdentifier = (identifier || (idInput ? idInput.value : '') || '').trim();
    if (!resolvedIdentifier) {
        promptFaceIdentifier('');
        return;
    }

    if (!window.isSecureContext || !navigator.mediaDevices || typeof navigator.mediaDevices.getUserMedia !== 'function'
        || (cachedCameraCapability && cachedCameraCapability.available === false)) {
        var copy = getActiveDeviceCopy();
        var hasDevicePasskeys = cachedPasskeyCapability ? Boolean(cachedPasskeyCapability.available) : true;
        openBiometricModal({
            title: 'Camera unavailable',
            headerIcon: 'bi-camera-video-off',
            identifier: resolvedIdentifier,
            badgeType: 'warning',
            message: hasDevicePasskeys
                ? 'No accessible camera was detected on this device. Sign in with ' + copy.passkeyShort + ' or your password.'
                : 'No accessible camera was detected on this device. Sign in with your password.',
            primaryBtnText: hasDevicePasskeys ? copy.passkeyUseBtn : 'Enter password',
            secondaryBtnText: hasDevicePasskeys ? 'Enter password' : false,
            showCancelBtn: true,
            onPrimaryClick: function() {
                if (hasDevicePasskeys) startFingerprintWithIdentifier(resolvedIdentifier);
                else closeBiometricModalAndFocusPassword();
            },
            onSecondaryClick: closeBiometricModalAndFocusPassword
        });
        return;
    }

    var modalEl = document.getElementById('biometricModal');
    var faceGuidanceUrl = modalEl?.dataset?.faceGuidanceUrl;
    var faceOptionsUrl = modalEl?.dataset?.faceOptionsUrl || '{{ route("webauthn.face.options") }}';
    var faceLoginUrl = modalEl?.dataset?.faceLoginUrl || '{{ route("webauthn.face.login") }}';
    var faceProvider = modalEl?.dataset?.faceProvider || 'local_live';
    var faceVerifySessionUrl = modalEl?.dataset?.faceVerifySessionUrl || '{{ route("biometrics.face.verify.session") }}';
    var faceVerifyCompleteUrl = modalEl?.dataset?.faceVerifyCompleteUrl || '{{ route("biometrics.face.verify.complete") }}';
    var faceSessionCancelUrl = modalEl?.dataset?.faceSessionCancelUrl || '{{ route("biometrics.face.session.cancel") }}';
    var faceCameraErrorMessage = function(err) {
        if (window.FaceCameraCapture && typeof window.FaceCameraCapture.classifyError === 'function') {
            return window.FaceCameraCapture.classifyError(err).message;
        }
        if (err?.name === 'NotAllowedError') return 'Camera access was denied or canceled. Allow camera access in your browser settings, then try again.';
        if (err?.name === 'NotFoundError') return 'No camera was found. Connect a camera or use another device, then try again.';
        if (err?.name === 'NotReadableError') return 'The camera is busy. Close other camera apps and try again.';
        if (err?.name === 'SecurityError') return 'Camera access needs a secure HTTPS connection. Open the secure site and try again.';
        if (err?.name === 'OverconstrainedError' || err?.name === 'ConstraintNotSatisfiedError') return 'This camera could not use the requested settings. Close other camera apps and try again.';
        if (err?.name === 'AbortError') return 'Camera startup was interrupted. Choose Try face again to retry.';
        if (err?.name === 'TypeError') return 'The camera could not start with this browser configuration. Reload the page and try again.';
        return err?.message || 'The camera could not start. Check permission and try again.';
    };

    var attemptObj = startNewBiometricAttempt();
    isBioPending = true;

    // Professional Provider Path (FaceTec 3D Liveness SDK / Amazon Rekognition Face Liveness via Go Backend)
    if ((faceProvider === 'facetec' || faceProvider === 'aws_rekognition') && window.FaceLivenessSDK) {
        var activeVerifySessionId = null;
        var providerCapture = null;
        showBiometricProgress(
            'Checking face profile',
            'Verifying active face enrollment and preparing a live liveness session.',
            resolvedIdentifier,
            'Creating live verification session…',
            { icon: 'bi-person-bounding-box', allowPassword: true }
        );
        try {
            var sessFetch = await fetchJsonWithTimeout(faceVerifySessionUrl, {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    'X-CSRF-TOKEN': '{{ csrf_token() }}',
                    'Content-Type': 'application/json',
                    'Accept': 'application/json'
                },
                body: JSON.stringify({
                    identifier: resolvedIdentifier,
                    student_number: resolvedIdentifier,
                    purpose: 'verify_login'
                })
            }, 15000, attemptObj);
            if (isStaleBiometricAttempt(attemptObj)) return;
            var sessData = sessFetch.data;
            if (!sessFetch.response.ok || !sessData?.session_id) {
                throw createWebAuthnError('FaceLoginError', (sessData && sessData.message) || 'Could not create a live face verification session.', {
                    status: sessFetch.response.status,
                    code: sessData?.error_code || sessData?.code || 'LIVENESS_SESSION_CREATION_FAILED'
                });
            }
            activeVerifySessionId = sessData.session_id;
            showBiometricProgress(
                'Live face verification',
                'Complete the live liveness verification on screen to sign in.',
                resolvedIdentifier,
                'Capturing live verification data…',
                { icon: 'bi-person-bounding-box', allowPassword: true }
            );
            providerCapture = await window.FaceLivenessSDK.runSession(sessData, {
                signal: attemptObj.signal,
                onStage: function(_stage, msg) {
                    if (msg) {
                        var pt = document.getElementById('bioModalProgressText');
                        if (pt) pt.textContent = msg;
                    }
                }
            });
            if (isStaleBiometricAttempt(attemptObj)) return;
            showBiometricProgress(
                'Verifying liveness & identity',
                'Checking live human presence and matching your registered face profile.',
                resolvedIdentifier,
                'Comparing your face…',
                { icon: 'bi-person-bounding-box', allowPassword: true }
            );
            var verifyFetch = await fetchJsonWithTimeout(faceVerifyCompleteUrl, {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    'X-CSRF-TOKEN': '{{ csrf_token() }}',
                    'Content-Type': 'application/json',
                    'Accept': 'application/json'
                },
                body: JSON.stringify({
                    ...(window.LoginDevice?.options(resolvedIdentifier) || { remember: false }),
                    identifier: resolvedIdentifier,
                    student_number: resolvedIdentifier,
                    session_id: sessData.session_id,
                    provider_session_id: sessData.provider_session_id,
                    purpose: 'verify_login',
                    face_scan: providerCapture.face_scan || '',
                    audit_trail_image: providerCapture.audit_trail_image || '',
                    low_quality_audit_trail_image: providerCapture.low_quality_audit_trail_image || '',
                    client_user_agent: providerCapture.client_user_agent || navigator.userAgent,
                    qr_token: biometricQrToken
                })
            }, 25000, attemptObj);
            if (isStaleBiometricAttempt(attemptObj)) return;
            var verifyData = verifyFetch.data;
            window.FaceLivenessSDK.completeProviderUI(providerCapture, verifyData);
            if (!verifyFetch.response.ok || !verifyData?.success || verifyData?.verified !== true) {
                throw createWebAuthnError('FaceLoginError', (verifyData && verifyData.message) || 'Face verification failed.', {
                    status: verifyFetch.response.status,
                    code: verifyData?.error_code || verifyData?.code || 'FACE_MATCH_FAILED'
                });
            }
            activeVerifySessionId = null;
            completeBiometricLogin(verifyData);
            return;
        } catch (err) {
            window.FaceLivenessSDK?.completeProviderUI?.(providerCapture, { success: false });
            if (activeVerifySessionId) {
                fetch(faceSessionCancelUrl, {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: { 'X-CSRF-TOKEN': '{{ csrf_token() }}', 'Content-Type': 'application/json', 'Accept': 'application/json' },
                    body: JSON.stringify({ session_id: activeVerifySessionId, identifier: resolvedIdentifier })
                }).catch(function() {});
            }
            if (attemptObj.id !== activeBioAttemptId || (attemptObj.signal.aborted && bioAbortReason === 'user')) return;
            resetBiometricButton();
            var cannotRetryProvider = err?.code === 'FACE_LOGIN_UNAVAILABLE' || err?.code === 'FACE_ATTEMPTS_EXHAUSTED' || err?.code === 'ACCOUNT_LOCKED' || err?.status === 429 || err?.status === 404;
            var copyP = getActiveDeviceCopy();
            var canUsePasskeyP = cachedPasskeyCapability ? Boolean(cachedPasskeyCapability.available) : true;
            openBiometricModal({
                title: cannotRetryProvider ? 'Face verification unavailable' : 'Face verification incomplete',
                headerIcon: 'bi-person-bounding-box',
                identifier: resolvedIdentifier,
                badgeType: 'warning',
                message: err?.message || window.FaceLivenessSDK.errorMessage(err?.error_code || err?.code),
                primaryBtnText: cannotRetryProvider ? (canUsePasskeyP ? copyP.passkeyUseBtn : 'Enter password') : 'Try face again',
                secondaryBtnText: (cannotRetryProvider && !canUsePasskeyP) ? false : 'Enter password',
                showCancelBtn: true,
                onPrimaryClick: function() {
                    if (cannotRetryProvider) {
                        if (canUsePasskeyP) startFingerprintWithIdentifier(resolvedIdentifier);
                        else closeBiometricModalAndFocusPassword();
                    } else {
                        startFaceVerificationLogin(resolvedIdentifier);
                    }
                },
                onSecondaryClick: closeBiometricModalAndFocusPassword
            });
            return;
        }
    }

    // Database-first check: verify registered facial verification data exists before opening camera.
    showBiometricProgress(
        'Checking face profile',
        'Checking whether facial verification is registered for your account.',
        resolvedIdentifier,
        'Checking account face profile…',
        { icon: 'bi-person-bounding-box', allowPassword: true }
    );

    // Preload the local detector module/WASM while checking the database (never touches the camera).
    var guidanceWarmPromise = faceGuidanceUrl
        ? loadBioFaceGuidance(faceGuidanceUrl).then(function(mod) {
            if (!faceDiagnosticFinished) {
                finishFaceDiagnostic = mod.beginFaceVerificationDiagnostic?.('login', faceDiagnosticStartedAt) || function() {};
            }
            return Promise.resolve(
                typeof mod.acquireDetector === 'function' ? mod.acquireDetector() : mod.createDetector()
            ).then(function(detector) {
                return { guidance: mod, detector: detector };
            });
        })
        : null;
    if (guidanceWarmPromise) guidanceWarmPromise.catch(function() {});

    try {
        var optFetch = await fetchJsonWithTimeout(faceOptionsUrl, {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                'X-CSRF-TOKEN': '{{ csrf_token() }}',
                'Content-Type': 'application/json',
                'Accept': 'application/json'
            },
            body: JSON.stringify({
                device_ticket: window.LoginDevice?.options(resolvedIdentifier)?.device_ticket || null,
                identifier: resolvedIdentifier,
                student_number: resolvedIdentifier
            })
        }, 15000, attemptObj);
        if (isStaleBiometricAttempt(attemptObj)) return;

        var optionsIssuedAt = performance.now();
        var optRes = optFetch.response;
        var optData = optFetch.data;
        if (!optRes.ok || !optData?.face_challenge?.id || !Array.isArray(optData.face_challenge.poses) || optData.face_challenge.poses.length !== 5) {
            var optMsg = (optData && optData.message) || 'Face verification could not be started.';
            throw createWebAuthnError('FaceLoginError', optMsg, {
                status: optRes.status,
                code: optData?.code || null
            });
        }

        if (!faceGuidanceUrl) {
            throw createWebAuthnError('NotSupportedError', 'Face detection assets are not available.');
        }

        // Registered facial template confirmed in database — open Capture & Liveness Detection UI.
        openBiometricModal({
            title: 'Face verification',
            headerIcon: 'bi-person-bounding-box',
            identifier: resolvedIdentifier,
            message: 'Keep your full face and both eyes visible. Blink naturally while five live samples are captured and checked.',
            showFaceCapture: true,
            hidePrimaryBtn: true,
            secondaryBtnText: 'Use password',
            showCancelBtn: true,
            onSecondaryClick: closeBiometricModalAndFocusPassword
        });

        var progressEl = document.getElementById('bioFaceProgress');
        var progressFill = document.getElementById('bioFaceProgressFill');
        var progressLabel = document.getElementById('bioFaceProgressLabel');
        var confirmEl = document.getElementById('bioFaceCaptureConfirmation');
        var faceGuideEl = document.getElementById('bioFaceOvalGuide');
        var video = document.getElementById('bioFaceCameraVideo');
        var canvas = document.getElementById('bioFaceCaptureCanvas');

        if (progressEl) progressEl.value = 0;
        if (progressFill) progressFill.style.width = '0%';
        if (progressFill?.parentElement) progressFill.parentElement.setAttribute('aria-valuenow', '0');
        // Nothing has been checked yet, so stay neutral until live guidance starts.
        var cameraBox = document.getElementById('bioFaceCameraBox');
        if (cameraBox) {
            cameraBox.dataset.phase = 'starting';
            ['--camera-aspect', '--sample-oval-w', '--sample-oval-h', '--sample-oval', '--sample-oval-x', '--sample-oval-y'].forEach(function(name) {
                cameraBox.style.removeProperty(name);
            });
        }
        if (faceGuideEl) faceGuideEl.dataset.state = 'searching';
        if (progressLabel) progressLabel.textContent = '0/5 samples captured';
        if (confirmEl) confirmEl.textContent = '';
        updateFaceCaptureStatus('Starting camera…', 'Liveness check pending', 'adjust');

        var cameraStartedAt = 0;
        var stream = await runWithCredentialWatchdog(function() {
            cameraStartedAt = performance.now();
            return window.FaceCameraCapture.open().then(function(opened) {
                // getUserMedia can resolve long after the user canceled or the timer expired.
                if (isStaleBiometricAttempt(attemptObj)) {
                    opened.getTracks().forEach(function(t) { t.stop(); });
                    return null;
                }
                return opened;
            }).catch(function(error) {
                var cameraError = new Error(faceCameraErrorMessage(error));
                cameraError.name = error?.name || 'CameraError';
                cameraError.code = 'CAMERA_STARTUP';
                return Promise.reject(cameraError);
            });
        }, 25000, attemptObj);
        var cameraInitMs = performance.now() - cameraStartedAt;
        if (!stream) return;
        if (isStaleBiometricAttempt(attemptObj)) {
            stream.getTracks().forEach(function(t) { t.stop(); });
            return;
        }
        if (document.hidden) {
            stream.getTracks().forEach(function(t) { t.stop(); });
            throw new Error('Camera paused. Start a new face check.');
        }
        bioFaceStream = stream;
        if (video) video.srcObject = stream;
        // Let exposure settle while the models load, even on a cold start.
        await Promise.all([
            video?.play(),
            window.FaceCameraCapture.requestContinuousAutofocus(stream.getVideoTracks?.()[0]),
        ]);
        if (isStaleBiometricAttempt(attemptObj)) return;
        // Match the frame to the camera so the preview isn't letterboxed.
        if (cameraBox && video?.videoWidth > 0 && video.videoHeight > 0) {
            cameraBox.style.setProperty('--camera-aspect',
                String(Math.min(16 / 9, Math.max(9 / 16, video.videoWidth / video.videoHeight))));
        }
        getBioFaceLightControl()?.start?.(stream, { video: video, stage: document.getElementById('bioFaceCameraBox') || (video && video.parentElement), surround: document.querySelector('#biometricModal .bio-modal-card') });

        var loadedGuidance = await runWithCredentialWatchdog(function() {
            return guidanceWarmPromise;
        }, 15000, attemptObj);
        if (isStaleBiometricAttempt(attemptObj)) return;
        var guidance = loadedGuidance.guidance;
        bioFaceDetector = loadedGuidance.detector;
        updateFaceCaptureStatus('Preparing face detection…', 'Loading camera guidance');

        var faceChunkUrl = modalEl?.dataset?.faceChunkUrl || null;
        var streamer = (faceChunkUrl && typeof guidance.createChunkStreamer === 'function')
            ? guidance.createChunkStreamer({
                url: faceChunkUrl,
                signal: attemptObj.signal,
                headers: { 'X-CSRF-TOKEN': '{{ csrf_token() }}' },
                buildBody: function(framesByIndex) {
                    return {
                        identifier: resolvedIdentifier,
                        student_number: resolvedIdentifier,
                        face_challenge: optData.face_challenge.id,
                        frames_by_index: framesByIndex
                    };
                }
            })
            : null;
        var frames = await guidance.captureSequence({
            video: video,
            controlsAfter: video.parentElement,
            lighting: getBioFaceLightControl(),
            cameraInitMs: cameraInitMs,
            canvas: canvas,
            detector: bioFaceDetector,
            poses: optData.face_challenge.poses,
            signal: attemptObj.signal,
            expiresIn: optData.face_challenge.expires_in,
            startedAt: optionsIssuedAt,
            livenessMode: true,
            quickCapture: true,
            allowManual: false,
            confirmReview: false,
            onGuide: function(message, state) {
                var visualState = (state === 'valid' || state === 'detected' || state === 'review') ? 'valid'
                    : (state === 'adjust' ? 'adjust' : 'invalid');
                if (cameraBox) cameraBox.dataset.phase = 'live';
                if (faceGuideEl) faceGuideEl.dataset.state = visualState;
                updateFaceCaptureStatus(message, state === 'review' ? 'Camera paused'
                    : visualState === 'valid' ? 'Scanning live'
                    : visualState === 'adjust' ? 'Almost ready'
                    : 'Waiting for your face', visualState);
            },
            onProgress: function(count) {
                if (progressEl) progressEl.value = count;
                if (progressFill) progressFill.style.width = Math.round((count / 5) * 100) + '%';
                if (progressFill?.parentElement) progressFill.parentElement.setAttribute('aria-valuenow', String(count));
                if (faceGuideEl) faceGuideEl.dataset.state = count >= 5 ? 'complete' : count > 0 ? 'valid'
                    : cameraBox?.dataset.phase === 'live' ? 'invalid' : 'searching';
                if (progressLabel) progressLabel.textContent = count + '/5 samples captured';
                if (confirmEl) confirmEl.textContent = count ? 'Sample ' + count + ' of 5 validated.' : '';
                if (count) window.triggerHaptic?.('light');
            },
            onChunk: function(chunk) { if (streamer) streamer.enqueue(0, chunk); },
            onReset: function() { if (streamer) streamer.abort(); }
        });
        if (isStaleBiometricAttempt(attemptObj)) return;

        var turnFrames = optData.face_challenge.turns?.length ? await guidance.captureHeadTurns({
            video: video,
            canvas: canvas,
            turns: optData.face_challenge.turns,
            signal: attemptObj.signal,
            expiresIn: optData.face_challenge.expires_in,
            startedAt: optionsIssuedAt,
            onGuide: function(message, state) {
                if (faceGuideEl) faceGuideEl.dataset.state = state;
                updateFaceCaptureStatus(message, 'Turn toward the arrow', state);
            },
            onProgress: function(done, total) {
                if (progressFill) progressFill.style.width = Math.round((done / total) * 100) + '%';
                if (progressLabel) progressLabel.textContent = done + '/' + total + ' head turns';
                if (confirmEl) confirmEl.textContent = done ? 'Turn ' + done + ' of ' + total + ' done.' : '';
                window.triggerHaptic?.('light');
            }
        }) : null;
        if (isStaleBiometricAttempt(attemptObj)) return;

        stopFaceLoginCapture();
        showBiometricProgress(
            'Checking face verification',
            'Capture complete. You can move now while we check your face.',
            resolvedIdentifier,
            'Verifying liveness & identity…',
            { icon: 'bi-person-bounding-box', allowPassword: true }
        );

        var framePayload = await guidance.buildFaceLoginPayload({
            frames: frames,
            streamer: streamer,
            startedAt: optionsIssuedAt,
            minElapsedMs: optData.face_challenge.min_elapsed_ms,
            signal: attemptObj.signal
        });
        if (isStaleBiometricAttempt(attemptObj)) return;

        var devKey = '';

        var loginBody = Object.assign({
            ...(window.LoginDevice?.options(resolvedIdentifier) || { remember: false }),
            identifier: resolvedIdentifier,
            student_number: resolvedIdentifier,
            face_challenge: optData.face_challenge.id,
            qr_token: biometricQrToken
        }, framePayload, turnFrames ? { turn_frames: turnFrames } : {});
        var loginFetch = await fetchJsonWithTimeout(faceLoginUrl, {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                'X-CSRF-TOKEN': '{{ csrf_token() }}',
                'Content-Type': 'application/json',
                'Accept': 'application/json',
                'X-Device-Key': devKey,
                'X-Device-Fingerprint': devKey
            },
            body: JSON.stringify(loginBody)
        }, 25000, attemptObj);
        if (isStaleBiometricAttempt(attemptObj)) return;

        var loginRes = loginFetch.response;
        var loginData = loginFetch.data;
        if (!loginRes.ok || !loginData || !loginData.success) {
            faceDiagnosticOutcome = loginRes.status >= 500 ? 'error' : 'rejected';
            var failMsg = (loginData && loginData.message) || 'Face verification did not match. Try again in even lighting.';
            throw createWebAuthnError('FaceLoginError', failMsg, {
                status: loginRes.status,
                code: loginData?.code || null
            });
        }

        faceDiagnosticOutcome = 'verified';
        completeBiometricLogin(loginData);
    } catch (err) {
        if (attemptObj.id !== activeBioAttemptId || (attemptObj.signal.aborted && bioAbortReason === 'user')) return;
        stopFaceLoginCapture();
        resetBiometricButton();

        var message = err?.code === 'CAMERA_STARTUP'
            ? err.message
            : err?.name === 'NotAllowedError'
            ? 'Camera access was denied. Allow camera permission in your browser settings, or use your password.'
            : err?.name === 'NotFoundError'
                ? 'No camera was found. Use another device or sign in with your password.'
                : err?.name === 'NotReadableError'
                    ? 'The camera is busy or unavailable. Close other camera apps and try again, or use your password.'
                    : err?.name === 'SecurityError'
                        ? 'Camera access requires a secure connection. Use HTTPS or sign in with your password.'
                        : navigator.onLine === false
                            ? 'Reconnect to the internet and try again, or sign in with your password.'
                            : (err?.message || 'Face verification could not be completed. Please try again.');
        var cannotRetry = err?.code === 'FACE_LOGIN_UNAVAILABLE'
            || err?.code === 'FACE_VERIFICATION_UNAVAILABLE'
            || err?.code === 'FACE_ATTEMPTS_EXHAUSTED'
            || err?.code === 'ACCOUNT_LOCKED'
            || err?.status === 429
            || err?.status === 503;

        var copy = getActiveDeviceCopy();
        var canUsePasskey = cachedPasskeyCapability ? Boolean(cachedPasskeyCapability.available) : true;
        openBiometricModal({
            title: cannotRetry ? 'Face verification unavailable' : 'Face verification incomplete',
            headerIcon: 'bi-person-bounding-box',
            identifier: resolvedIdentifier,
            badgeType: 'warning',
            message: message,
            primaryBtnText: cannotRetry
                ? (canUsePasskey ? copy.passkeyUseBtn : 'Enter password')
                : 'Try face again',
            secondaryBtnText: (cannotRetry && !canUsePasskey) ? false : 'Enter password',
            showCancelBtn: true,
            onPrimaryClick: function() {
                if (cannotRetry) {
                    if (canUsePasskey) startFingerprintWithIdentifier(resolvedIdentifier);
                    else closeBiometricModalAndFocusPassword();
                } else {
                    startFaceVerificationLogin(resolvedIdentifier);
                }
            },
            onSecondaryClick: closeBiometricModalAndFocusPassword
        });
    } finally {
        faceDiagnosticFinished = true;
        finishFaceDiagnostic(attemptObj.signal.aborted && faceDiagnosticOutcome !== 'verified' ? 'cancelled' : faceDiagnosticOutcome);
    }
}

async function openBiometricSignInChoices(identifier) {
    var attemptObj = startNewBiometricAttempt();
    resetBiometricButton();

    function showChoices(message, methods) {
        openBiometricModal({
            title: 'Sign in with biometrics',
            headerIcon: 'bi-shield-lock',
            identifier: identifier,
            message: message,
            methods: methods,
            hidePrimaryBtn: true,
            secondaryBtnText: 'Use password',
            showCancelBtn: true,
            onSecondaryClick: closeBiometricModalAndFocusPassword,
            onMethodSelect: function(method) {
                if (method.disabled) return;
                if (method.id === 'face') startFaceVerificationLogin(identifier);
                else if (method.id === 'fingerprint') startFingerprintWithIdentifier(identifier, method.verificationMethod);
            }
        });
    }

    function renderResolvedChoices(capability, cameraCapability, serverMethods) {
        var cameraFaceSupported = canRequestFaceSignIn(serverMethods, cameraCapability);
        var faceOption = buildFaceSignInOption(capability);
        faceOption.name = 'Face Verification';
        faceOption.desc = 'Use your registered face to verify your identity securely.';
        if (!cameraFaceSupported) {
            faceOption.disabled = true;
            faceOption.availabilityNote = cameraCapability && cameraCapability.reason === 'no-camera'
                ? 'Unavailable: this device has no camera for face sign-in.'
                : 'Face verification is unavailable on this device or server. Use your password.';
        }

        var modality = window.DevicePasskeys.authModality(capability);
        var verificationMethod = window.DevicePasskeys.verificationMethod(capability);
        var isStrictFingerprint = modality === 'fingerprint_only';
        var isWebPasskey = modality === 'device_passkey';
        var methodReady = Boolean(verificationMethod);
        var unavailableNote = window.DevicePasskeys.fingerprintUnavailableReason(capability);
        var deviceOption = {
            id: 'fingerprint',
            name: isWebPasskey ? 'Device Passkey Verification' : 'Fingerprint Verification',
            desc: isStrictFingerprint
                ? "Use your device's verified fingerprint sensor to unlock your hardware security key."
                : (isWebPasskey
                    ? 'Use a WebAuthn passkey saved on this device to verify your account.'
                    : 'Fingerprint-only authentication is unavailable on this device. Use your password instead.'),
            icon: isStrictFingerprint ? 'bi-fingerprint' : 'bi-shield-lock',
            accentClass: 'bio-method-icon-box--fingerprint',
            disabled: !methodReady,
            verificationMethod: verificationMethod,
            authModality: modality,
            availabilityNote: isStrictFingerprint
                ? ''
                : (isWebPasskey
                    ? 'Uses WebAuthn Device Passkey Verification. Browsers cannot guarantee fingerprint-only authentication.'
                    : unavailableNote)
        };
        showChoices('Choose a verification method to securely sign in to your account.', [faceOption, deviceOption]);
    }

    var preloadedServerMethods = getPreloadedServerMethods();
    if (cachedPasskeyCapability && cachedCameraCapability && preloadedServerMethods) {
        renderResolvedChoices(cachedPasskeyCapability, cachedCameraCapability, preloadedServerMethods);
        return;
    }

    try {
        var results = await Promise.all([
            cachedPasskeyCapability ? Promise.resolve(cachedPasskeyCapability) : checkPasskeyAvailability('get').then(function(res) {
                cachedPasskeyCapability = res;
                return res;
            }),
            cachedCameraCapability ? Promise.resolve(cachedCameraCapability) : refreshCameraCapability(false),
            preloadedServerMethods ? Promise.resolve(preloadedServerMethods) : fetchAvailableBiometricMethods(attemptObj)
        ]);
        if (isStaleBiometricAttempt(attemptObj)) return;
        syncBiometricRowButton();
        renderResolvedChoices(results[0], results[1], results[2]);
    } catch (err) {
        if (!isStaleBiometricAttempt(attemptObj)) handleBiometricSignInError(err, identifier, null);
    }
}

async function performBiometricLogin(studentNumber, opts, password, authenticationMethod) {
    if (biometricRedirectStarted || isBioPending) return;
    var copy = getActiveDeviceCopy();
    var attemptObj = startNewBiometricAttempt();
    isBioPending = true;

    try {
        var fingerprintOnly = authenticationMethod === 'fingerprint';
        showBiometricProgress(fingerprintOnly ? 'Verify fingerprint' : copy.passkeyVerifyTitle,
            fingerprintOnly
                ? 'Touch your fingerprint sensor to unlock this account’s security key. Face unlock and device PIN are not used.'
                : copy.passkeyVerifyMessage,
            studentNumber, 'Waiting for your device…', { icon: fingerprintOnly ? 'bi-fingerprint' : copy.passkeyIcon, allowPassword: true });
        const assertionData = await runWithCredentialWatchdog(
            () => window.DevicePasskeys.verifyFingerprint(opts, attemptObj.signal, authenticationMethod), opts.timeout, attemptObj
        );
        if (isStaleBiometricAttempt(attemptObj)) return;
        const credentialId = assertionData.id;
        showBiometricProgress('Finishing sign-in', 'Checking your device verification.', studentNumber, 'Completing sign-in…', { allowPassword: true });

        var devKey = '';

        var loginFetch = await fetchJsonWithTimeout('{{ route("webauthn.login") }}', {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                'X-CSRF-TOKEN': '{{ csrf_token() }}',
                'Content-Type': 'application/json',
                'Accept': 'application/json',
                'X-Device-Key': devKey,
                'X-Device-Fingerprint': devKey
            },
            body: JSON.stringify({
                credential_id: credentialId,
                assertion: assertionData,
                ...(window.LoginDevice?.options(studentNumber) || { remember: false }),
                student_number: studentNumber,
                identifier: studentNumber,
                biometric_method: 'device_lock',
                qr_token: biometricQrToken,
                device_key: devKey,
                device_fingerprint: devKey
            })
        }, 20000, attemptObj);
        if (isStaleBiometricAttempt(attemptObj)) return;

        var loginRes = loginFetch.response;
        var result = loginFetch.data;

        if (!loginRes.ok || !result || !result.success) {
            if (loginRes.status === 419) {
                throw createWebAuthnError('SessionExpiredError', 'Your session security token expired. Refresh the page and try again.');
            }
            if (loginRes.status === 429) {
                throw createWebAuthnError('RateLimitError', (result && result.message) || 'Too many sign-in attempts. Wait a moment and try again.');
            }
            if (result && result.code === 'CREDENTIAL_REVOKED') {
                window.DevicePasskeys?.forgetBrowserPasskey?.(credentialId);
                throw createWebAuthnError('NotFoundError', result.message || 'This device credential was revoked. Register this device again or sign in with your password.', { code: 'CREDENTIAL_REVOKED' });
            }
            if (result && result.code === 'PASSKEY_CHALLENGE_EXPIRED') {
                throw createWebAuthnError('TimeoutError', result.message || 'The verification challenge expired. Start sign-in again.', { code: 'PASSKEY_CHALLENGE_EXPIRED' });
            }
            throw createWebAuthnError('VerificationFailedError', (result && result.message) || 'Device sign-in could not be completed.', {
                status: loginRes.status,
                code: result && result.code
            });
        }
        completeBiometricLogin(result);
    } catch (err) {
        if (attemptObj.id !== activeBioAttemptId || (attemptObj.signal.aborted && bioAbortReason !== 'timeout')) return;
        handleBiometricSignInError(err, studentNumber, opts, authenticationMethod);
    }
}

function showNativeBiometricError(error, identifier, operation, authenticationMethod) {
    if (!error?.nativeBiometricCode || error.nativeBiometricCode === 'ENROLLMENT_INTERRUPTED') return false;
    var issue = window.DevicePasskeys.classifyError(error, operation);
    var retry = operation === 'register'
        ? handleSetupBiometricsClick
        : function() { startFingerprintWithIdentifier(identifier, authenticationMethod); };
    openBiometricModal({
        title: issue.title,
        identifier: identifier,
        message: issue.message,
        badgeType: 'warning',
        primaryBtnText: issue.retryable ? 'Try again' : 'Enter password',
        secondaryBtnText: issue.retryable ? 'Enter password' : 'Back to options',
        showCancelBtn: true,
        onPrimaryClick: issue.retryable ? retry : closeBiometricModalAndFocusPassword,
        onSecondaryClick: issue.retryable ? closeBiometricModalAndFocusPassword : function() { openBiometricSignInChoices(identifier); }
    });
    return true;
}

function handleBiometricSignInError(err, studentNumber, opts, authenticationMethod) {
        console.error('Biometric sign-in error:', err);
        resetBiometricButton();

        if (showNativeBiometricError(err, studentNumber, 'verify', authenticationMethod)) return;
        var hasAccountCredentials = Boolean(
            (opts && opts.has_account_credentials)
            || (opts && Array.isArray(opts.allowCredentials) && opts.allowCredentials.length > 0)
        );
        var isOutdatedNativeApk = Boolean(
            window.AndroidDeviceBridge?.isNativeApp?.()
            && typeof window.AndroidDeviceBridge?.hasLocalPasskey !== 'function'
        );

        if (isOutdatedNativeApk && (err.name === 'NotSupportedError' || err.name === 'NotFoundError' || err.name === 'TimeoutError')) {
            var apkUrl = document.getElementById('biometricModal')?.dataset?.apkDownloadUrl;
            openBiometricModal({
                title: 'Update app for fingerprint verification',
                headerIcon: 'bi-phone',
                identifier: studentNumber,
                badgeType: 'warning',
                message: 'Install the latest Smart Attendance app update to use Android device biometric verification, or sign in with Face verification or your password.',
                primaryBtnText: apkUrl ? 'Download app update' : 'Enter password',
                secondaryBtnText: canRequestFaceSignIn(opts) ? 'Face verification' : 'Enter password',
                showCancelBtn: true,
                onPrimaryClick: function() {
                    if (apkUrl) window.location.href = apkUrl;
                    else closeBiometricModalAndFocusPassword();
                },
                onSecondaryClick: function() {
                    if (canRequestFaceSignIn(opts)) startFaceVerificationLogin(studentNumber);
                    else closeBiometricModalAndFocusPassword();
                }
            });
            return;
        }

        if (err.name === 'SessionExpiredError') {
            openBiometricModal({
                title: 'Session expired',
                headerIcon: 'bi-arrow-clockwise',
                identifier: studentNumber,
                message: err.message,
                badgeType: 'warning',
                primaryBtnText: 'Refresh page',
                secondaryBtnText: 'Enter password',
                showCancelBtn: true,
                onPrimaryClick: function() { window.location.reload(); },
                onSecondaryClick: closeBiometricModalAndFocusPassword
            });
            return;
        }

        if (bioAbortReason === 'timeout' || err.name === 'TimeoutError') {
            openBiometricModal({
                title: 'Device prompt timed out',
                headerIcon: 'bi-clock-history',
                identifier: studentNumber,
                message: 'Verification did not finish in time. Try again or sign in with your password.',
                badgeType: 'warning',
                primaryBtnText: 'Try again',
                secondaryBtnText: 'Enter password',
                showCancelBtn: true,
                onPrimaryClick: function() { openBiometricSignInChoices(studentNumber); },
                onSecondaryClick: closeBiometricModalAndFocusPassword
            });
            return;
        }

        var copy = getActiveDeviceCopy();
        if (err.name === 'NotFoundError') {
            showMissingDeviceKey(studentNumber, opts);
            return;
        }
        if (err.name === 'NotAllowedError') {
            var fallbackMethods = [];
            if (hasAccountCredentials) {
                fallbackMethods.push({
                    id: 'retry_local',
                    name: copy.passkeyRetryName,
                    desc: 'Open the ' + copy.passkeyShort + ' prompt again.',
                    icon: copy.passkeyIcon,
                    accentClass: 'bio-method-icon-box--fingerprint'
                });
            }
            if (canRequestFaceSignIn(opts)) {
                fallbackMethods.push(buildFaceSignInOption());
            }
            fallbackMethods.push({
                id: 'password',
                name: 'Enter password',
                desc: 'Type your account password to sign in.',
                icon: 'bi-lock-fill',
                accentClass: 'bio-method-icon-box--password'
            });

            openBiometricModal({
                title: copy.passkeyIncompleteTitle,
                headerIcon: copy.passkeyIcon,
                identifier: studentNumber,
                message: 'Device verification was cancelled or timed out. Try again or choose another sign-in method.',
                badgeType: 'warning',
                methods: fallbackMethods,
                hidePrimaryBtn: true,
                secondaryBtnText: false,
                showCancelBtn: true,
                onMethodSelect: function(selected) {
                    if (selected.id === 'retry_local') {
                        startFingerprintWithIdentifier(studentNumber, authenticationMethod);
                    } else if (selected.id === 'face') {
                        startFaceVerificationLogin(studentNumber);
                    } else {
                        closeBiometricModalAndFocusPassword();
                    }
                }
            });
            return;
        }

        var friendlyMsg;
        if (navigator.onLine === false) {
            friendlyMsg = 'You appear to be offline. Reconnect to the internet and try again, or sign in later.';
        } else if (err.name === 'SecurityError') {
            friendlyMsg = 'This domain or HTTPS configuration blocked biometric sign-in (' + window.location.hostname + ').';
        } else if (err.name === 'NotSupportedError' || err.name === 'InvalidStateError') {
            friendlyMsg = 'This browser or device could not use a registered device credential. Sign in with your password and register this device.';
        } else {
            friendlyMsg = err.message || 'Device sign-in could not be completed.';
        }

        openBiometricModal({
            title: err.code === 'ACCOUNT_VERIFICATION_FAILED' ? 'Check your password' : copy.passkeyUnavailableTitle,
            headerIcon: copy.passkeyIcon,
            identifier: studentNumber,
            message: friendlyMsg,
            badgeType: 'warning',
            primaryBtnText: canRequestFaceSignIn(opts) ? 'Use face verification' : 'Try again',
            secondaryBtnText: 'Enter password',
            showCancelBtn: true,
            onPrimaryClick: function() {
                if (canRequestFaceSignIn(opts)) startFaceVerificationLogin(studentNumber);
                else openBiometricSignInChoices(studentNumber);
            },
            onSecondaryClick: closeBiometricModalAndFocusPassword
        });
}

// Bind DOM event listeners for biometric UI elements
function setupBiometricListeners() {
    // Re-query the controls here instead of relying only on the references
    // captured when this script first ran. Login can be restored from the
    // browser back/forward cache or replaced by a partial navigation.
    fpSec = document.getElementById('fingerprintSection');
    fpRowBtn = document.getElementById('fpRowBtn');
    fpLabel = document.getElementById('fpLabel');
    fpHint = document.getElementById('fpHint');
    fpIcon = document.getElementById('fpIcon');
    if (!isBioPending && !biometricRedirectStarted) refreshPasskeySignIn();

    if (fpRowBtn && fpRowBtn.dataset.biometricBound !== 'true') {
        fpRowBtn.dataset.biometricBound = 'true';
        fpRowBtn.addEventListener('click', function(e) {
            e.preventDefault();
            e.stopPropagation();
            handleBiometricLogin();
        });
    }

    var primaryBtn = document.getElementById('bioModalPrimaryBtn');
    if (primaryBtn && primaryBtn.dataset.biometricBound !== 'true') {
        primaryBtn.dataset.biometricBound = 'true';
        primaryBtn.addEventListener('click', function(e) {
            e.preventDefault();
            if (typeof currentPrimaryModalCallback === 'function') {
                currentPrimaryModalCallback(e);
            } else {
                handleSetupBiometricsClick();
            }
        });
    }

    var secondaryBtn = document.getElementById('bioModalSecondaryBtn');
    if (secondaryBtn && secondaryBtn.dataset.biometricBound !== 'true') {
        secondaryBtn.dataset.biometricBound = 'true';
        secondaryBtn.addEventListener('click', function(e) {
            e.preventDefault();
            if (typeof currentSecondaryModalCallback === 'function') {
                currentSecondaryModalCallback(e);
            } else {
                closeBiometricModalAndFocusPassword();
            }
        });
    }

    var cancelBtn = document.getElementById('bioModalCancelBtn');
    if (cancelBtn && cancelBtn.dataset.biometricBound !== 'true') {
        cancelBtn.dataset.biometricBound = 'true';
        cancelBtn.addEventListener('click', closeBiometricModal);
    }

    var bioModalBackdrop = document.getElementById('bioModalBackdrop');
    if (bioModalBackdrop && bioModalBackdrop.dataset.biometricBound !== 'true') {
        bioModalBackdrop.dataset.biometricBound = 'true';
        bioModalBackdrop.addEventListener('click', function(e) {
            e.preventDefault();
            if (document.getElementById('biometricModal')?.dataset.dismissible !== 'false') closeBiometricModal();
        });
    }

    var bioModalCloseBtn = document.getElementById('bioModalCloseBtn');
    if (bioModalCloseBtn && bioModalCloseBtn.dataset.biometricBound !== 'true') {
        bioModalCloseBtn.dataset.biometricBound = 'true';
        bioModalCloseBtn.addEventListener('click', function(e) {
            e.preventDefault();
            closeBiometricModal();
        });
    }

    var bioModalPass = document.getElementById('bioModalPasswordInput');
    if (bioModalPass && bioModalPass.dataset.biometricBound !== 'true') {
        bioModalPass.dataset.biometricBound = 'true';
        bioModalPass.addEventListener('keydown', function(e) {
            if (e.key === 'Enter') {
                e.preventDefault();
                currentPrimaryModalCallback?.(e);
            }
        });
    }

    var bioModalId = document.getElementById('bioModalIdentifierInput');
    if (bioModalId && bioModalId.dataset.biometricBound !== 'true') {
        bioModalId.dataset.biometricBound = 'true';
        bioModalId.addEventListener('keydown', function(e) {
            if (e.key === 'Enter') {
                e.preventDefault();
                if (typeof currentPrimaryModalCallback === 'function') {
                    currentPrimaryModalCallback(e);
                }
            }
        });
    }

}

// Delegated click handler on document ensures clicks on #fpRowBtn or its child elements
// are captured reliably across all mobile browsers and dynamic DOM states
document.addEventListener('click', function(e) {
    var btn = e.target.closest('#fpRowBtn');
    if (btn && !e.defaultPrevented) {
        e.preventDefault();
        e.stopPropagation();
        handleBiometricLogin();
    }
});

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', setupBiometricListeners);
} else {
    setupBiometricListeners();
}
window.addEventListener('pageshow', function(e) {
    if (e && e.persisted) {
        biometricRedirectStarted = false;
        if (idInput) idInput.value = '';
        if (passInput) passInput.value = '';
        updateAccountBanner();
        resetBiometricButton();
        closeBiometricModal();
    }
    setupBiometricListeners();
});
document.addEventListener('visibilitychange', function() {
    if (document.hidden && bioFaceStream) closeBiometricModal();
    if (!document.hidden && !isBioPending && !biometricRedirectStarted) refreshPasskeySignIn();
});
window.addEventListener('pagehide', function() {
    if (!biometricRedirectStarted) closeBiometricModal();
});
// Expose functions globally on window
window.handleBiometricLogin = handleBiometricLogin;
window.openBiometricModal = openBiometricModal;
window.closeBiometricModal = closeBiometricModal;
window.openBiometricSetupModal = openBiometricSetupModal;
window.handleDirectReEnrollClick = handleDirectReEnrollClick;
window.handleSetupBiometricsClick = handleSetupBiometricsClick;
window.closeBiometricModalAndFocusPassword = closeBiometricModalAndFocusPassword;
window.closeBiometricModalAndFocusIdentifier = closeBiometricModalAndFocusIdentifier;

// Restore identifier on validation error if present
@if(old('identifier'))
    if (idInput) {
        idInput.value = '{{ old('identifier') }}';
        if (typeof updateAccountBanner === 'function') updateAccountBanner();
    }
@endif

// Intelligently forward login identifier to Forgot Password flow
function updateForgotHref() {
    var link = document.getElementById('forgotPasswordLink');
    var input = document.getElementById('idInput');
    if (!link || !input) return;
    var base = '{{ route('otp.forgot.form') }}';
    var val = input.value ? input.value.trim() : '';
    if (val) {
        link.href = base + '?identifier=' + encodeURIComponent(val);
    } else {
        link.href = base;
    }
}

var idInputElem = document.getElementById('idInput');
var forgotLinkElem = document.getElementById('forgotPasswordLink');
if (idInputElem) {
    idInputElem.addEventListener('input', updateForgotHref);
    idInputElem.addEventListener('change', updateForgotHref);
    updateForgotHref();
}
if (forgotLinkElem) {
    forgotLinkElem.addEventListener('click', updateForgotHref);
    forgotLinkElem.addEventListener('mouseenter', updateForgotHref);
    forgotLinkElem.addEventListener('focus', updateForgotHref);
    forgotLinkElem.addEventListener('touchstart', updateForgotHref);
}

</script>
@include('partials.pwa-body')
</body>
</html>
