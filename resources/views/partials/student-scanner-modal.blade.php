<!-- Student QR & check-in code Attendance Scanner -->
@php($scannerPage = request()->routeIs('mobile.scan'))
@php($checkIn = app(\App\Services\AttendanceWindow::class)->payload(Auth::user()))
<div id="studentScannerModal"
     class="sf-scanner-screen {{ $scannerPage ? 'scanner-page-screen' : '' }}"
     style="display:none;{{ $scannerPage ? '' : 'position:fixed;inset:0;z-index:1300;' }}"
     @if($scannerPage) role="region" aria-labelledby="scannerPageTitle" @else role="dialog" aria-modal="true" aria-label="Student Attendance Scanner" @endif>

    {{-- Top Floating Bar --}}
    <div class="sf-scanner-topbar">
        <span aria-hidden="true"></span>

        <div style="display:flex;align-items:center;gap:8px;">
            <button type="button" id="torchCameraBtn" data-action="toggle-torch" class="sf-icon-btn" title="Flashlight" aria-label="Flashlight" aria-pressed="false" style="display:none;border-radius:50%;">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><polygon points="13 2 3 14 12 14 11 22 21 10 12 10 13 2"/></svg>
            </button>
            <button type="button" id="flipCameraBtn" data-action="flip-camera" class="sf-icon-btn" title="Switch Camera" aria-label="Switch Camera" style="display:none;border-radius:50%;">
                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <path d="M3 7h3l2-3h8l2 3h3a2 2 0 0 1 2 2v9a2 2 0 0 1-2 2H3a2 2 0 0 1-2-2V9a2 2 0 0 1 2-2Z"/>
                    <path d="M7 11h10l-2.5-2.5M17 15H7l2.5 2.5"/>
                </svg>
            </button>
            <button type="button" data-action="close-scanner" class="sf-icon-btn" style="border-radius:50%;" title="{{ $scannerPage ? 'Back to dashboard' : 'Close scanner' }}" aria-label="{{ $scannerPage ? 'Back to dashboard' : 'Close scanner' }}">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M18 6 6 18"/><path d="m6 6 12 12"/></svg>
            </button>
        </div>
    </div>

    {{-- Mode Switcher (Compact Segmented Pill) --}}
    <div class="sf-segmented" id="mobileModeSwitcher" role="group" aria-label="Check-in method" style="margin-top:14px;">
        <button type="button" id="tabScanMode" class="sf-segmented-btn active" data-action="switch-scan" aria-pressed="true" aria-controls="scannerActiveView">
            Scan QR
        </button>
        <button type="button" id="tabCodeMode" class="sf-segmented-btn" data-action="switch-code" aria-pressed="false" aria-controls="scannerCodeView">
            Enter code
        </button>
    </div>

    <div class="sf-scanner-center">
        @if($scannerPage)
            <h1 id="scannerPageTitle" class="sf-sr-only">Attendance check-in</h1>
        @endif

        {{-- Shown in place of the scanner while no class of this student is running --}}
        <div id="scannerClosedView" style="display:none;width:100%;">
            <div class="sf-card" style="padding:24px 20px;text-align:center;">
                <h2 style="margin:0 0 6px;font-size:1.125rem;font-weight:700;color:var(--sf-text);">Attendance is closed</h2>
                <p class="aw-reason" data-aw-reason="*" role="status" style="font-size:0.875rem;">{{ $checkIn['message'] }}</p>
                <p style="margin:10px 0 18px;font-size:0.8125rem;line-height:1.5;color:var(--sf-text-muted);">You can check in only during class time. This page opens the scanner by itself when your class begins.</p>
                <a href="{{ route('student.classes') }}" class="sf-btn sf-btn-primary sf-btn-block">See my schedule</a>
            </div>
        </div>

        {{-- Mode 1: Camera QR Scanner --}}
        <div id="scannerActiveView" style="width:100%;display:flex;flex-direction:column;align-items:center;">
            <h2 style="margin:0 0 4px;font-size:1.25rem;font-weight:700;color:var(--sf-text);">Scan Classroom QR</h2>
            <p class="sf-scanner-sub">Point the camera at your teacher's QR code</p>

            <div id="scannerVideoContainer" class="sf-viewfinder">
                <div id="reader"></div>
                <div class="sf-vf-corner tl" aria-hidden="true"></div>
                <div class="sf-vf-corner tr" aria-hidden="true"></div>
                <div class="sf-vf-corner bl" aria-hidden="true"></div>
                <div class="sf-vf-corner br" aria-hidden="true"></div>
                <div id="scannerLaser" class="sf-vf-laser" style="display:none;" aria-hidden="true"></div>

                <div id="scannerLoadingOverlay" style="position:absolute;inset:0;display:flex;flex-direction:column;align-items:center;justify-content:center;gap:10px;background:rgba(10,5,7,0.84);z-index:6;color:var(--sf-text-soft);font-size:0.78125rem;" role="status">
                    <div class="spinner-border spinner-border-sm" style="color:var(--sf-rose);width:26px;height:26px;" aria-hidden="true"></div>
                    <span>Starting camera...</span>
                </div>

                <div id="scannerProcessingOverlay" style="position:absolute;inset:0;display:none;flex-direction:column;align-items:center;justify-content:center;gap:8px;background:rgba(10,5,7,0.9);z-index:7;color:var(--sf-text);font-size:0.8125rem;font-weight:600;" role="status">
                    <div class="spinner-border spinner-border-sm" style="color:var(--sf-emerald);width:28px;height:28px;" aria-hidden="true"></div>
                    <span>Verifying attendance...</span>
                    <div class="processing-sub" style="font-size:0.75rem;color:var(--sf-text-muted);font-weight:500;"></div>
                </div>

                <div id="scannerFallbackNotice" style="position:absolute;inset:0;display:none;flex-direction:column;align-items:center;justify-content:center;padding:22px;background:var(--sf-surface);z-index:8;text-align:center;">
                    <div id="fallbackIconWrap" style="font-size:1.625rem;color:var(--sf-rose);margin-bottom:8px;"></div>
                    <h3 id="fallbackTitle" style="margin:0 0 6px;font-size:0.9375rem;font-weight:700;color:var(--sf-text);">Camera Access Required</h3>
                    <p id="scannerFallbackText" style="margin:0 0 14px;font-size:0.75rem;color:var(--sf-text-secondary);line-height:1.45;">Camera access is required to scan the attendance QR code.</p>
                    <div style="display:flex;flex-direction:column;gap:8px;width:100%;">
                        <button type="button" class="sf-btn sf-btn-primary sf-btn-block" id="retryCameraBtn" data-action="allow-camera">
                            <span id="retryCameraBtnText">Allow Camera</span>
                        </button>
                        <button type="button" class="sf-btn sf-btn-secondary sf-btn-block" data-action="switch-code">
                            Enter the code instead
                        </button>
                    </div>
                </div>
            </div>

            <div id="scannerGpsBadge" class="sf-pill" data-gps-state="searching" role="status" aria-live="polite" style="margin-top:16px;max-width:310px;height:auto;white-space:normal;line-height:1.4;text-align:left;border-radius:14px;">
                <svg style="flex-shrink:0;" width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M20 10c0 6-8 12-8 12s-8-6-8-12a8 8 0 0 1 16 0Z"/><circle cx="12" cy="10" r="3"/></svg>
                <span class="scanner-gps-text">Acquiring GPS location...</span>
            </div>
            <div data-gps-help hidden style="width:100%;max-width:310px;margin:10px auto 0;">
                <button type="button" class="sf-btn sf-btn-secondary sf-btn-block" data-action="allow-location">Turn on location</button>
                <p data-gps-steps role="alert" data-alert-required hidden style="margin:8px 0 0;font-size:0.8125rem;line-height:1.5;color:var(--sf-text-secondary);text-align:left;"></p>
            </div>

            <div style="display:flex;flex-direction:column;gap:8px;width:100%;max-width:310px;margin-top:14px;">
                <button type="button" class="sf-btn sf-btn-secondary sf-btn-block" data-action="paste-copied-code" id="cameraPasteBtn">
                    Paste code
                </button>
            </div>
        </div>

        {{-- Mode 2: check-in code view --}}
        <div id="scannerCodeView" style="display:none;width:100%;">
            <div class="sf-card" style="padding:22px 20px;text-align:left;">
                <h2 style="margin:0 0 3px;font-size:1.0625rem;font-weight:700;color:var(--sf-text);">Enter the check-in code</h2>
                <p style="margin:0 0 14px;font-size:0.75rem;color:var(--sf-text-muted);">Type the 6 numbers your teacher shows in class</p>

                <label class="sf-label" for="sfPinBox0">Check-in code</label>
                <div class="sf-otp-row" role="group" aria-label="6-digit check-in code">
                    @for($p = 0; $p < 6; $p++)
                        <input type="text"
                               id="sfPinBox{{ $p }}"
                               class="sf-otp-box"
                               maxlength="1"
                               inputmode="numeric"
                               autocomplete="{{ $p === 0 ? 'one-time-code' : 'off' }}"
                               aria-label="Digit {{ $p + 1 }} of 6"
                               data-pin-idx="{{ $p }}">
                    @endfor
                </div>

                {{-- Backing input kept synchronized for full token paste & existing logic --}}
                <input type="text" id="directSessionCodeInput" class="sf-sr-only" maxlength="500" autocomplete="off" aria-label="Check-in code">

                <div id="codeEntryHint" style="font-size:0.75rem;color:var(--sf-text-muted);margin-bottom:10px;" aria-live="polite">
                    You can also paste a copied code
                </div>

                <div id="scannerCodeGpsBadge" class="sf-pill" data-gps-state="searching" role="status" aria-live="polite" style="margin-bottom:16px;max-width:310px;height:auto;white-space:normal;line-height:1.4;text-align:left;border-radius:14px;">
                    <svg style="flex-shrink:0;" width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M20 10c0 6-8 12-8 12s-8-6-8-12a8 8 0 0 1 16 0Z"/><circle cx="12" cy="10" r="3"/></svg>
                    <span class="scanner-gps-text">Acquiring GPS location...</span>
                </div>
            <div data-gps-help hidden style="width:100%;max-width:none;margin:0 0 14px;">
                <button type="button" class="sf-btn sf-btn-secondary sf-btn-block" data-action="allow-location">Turn on location</button>
                <p data-gps-steps role="alert" data-alert-required hidden style="margin:8px 0 0;font-size:0.8125rem;line-height:1.5;color:var(--sf-text-secondary);text-align:left;"></p>
            </div>

                <div style="display:flex;flex-direction:column;gap:8px;">
                    <button type="button" id="codeSubmitBtn" class="sf-btn sf-btn-primary sf-btn-lg sf-btn-block" data-action="submit-code">
                        Check in
                    </button>
                    <button type="button" id="pasteClipboardBtn" class="sf-btn sf-btn-secondary sf-btn-block" data-action="paste-copied-code">
                        Paste code
                    </button>
                    <button type="button" id="switchToCameraBtn" class="sf-btn sf-btn-ghost sf-btn-block" data-action="switch-scan">
                        Use the camera
                    </button>
                </div>
            </div>
        </div>

        {{-- Mode 3: Verification Result View --}}
        <div id="scannerResultView" style="display:none;width:100%;">
            <div class="sf-card" style="padding:24px 20px;text-align:center;">
                <div id="resultStatusIcon" style="width:60px;height:60px;border-radius:16px;margin:0 auto 14px;display:flex;align-items:center;justify-content:center;font-size:1.75rem;"></div>
                <h2 id="resultTitle" style="margin:0 0 6px;font-size:1.125rem;font-weight:700;color:var(--sf-text);"></h2>
                <p id="resultSubtitle" style="margin:0 0 16px;font-size:0.78125rem;color:var(--sf-text-secondary);"></p>

                <div id="resultDetailsBox" style="text-align:left;padding:12px 14px;border-radius:11px;background:var(--sf-surface-2);border:1px solid var(--sf-border);margin-bottom:14px;display:flex;flex-direction:column;gap:8px;font-size:0.78125rem;">
                    <div style="display:flex;justify-content:space-between;align-items:center;">
                        <span style="color:var(--sf-text-muted);">Status</span>
                        <span id="resultBadge" class="sf-pill"></span>
                    </div>
                    <div style="display:flex;justify-content:space-between;align-items:center;gap:10px;">
                        <span style="color:var(--sf-text-muted);">Class</span>
                        <strong id="resultSubject" style="color:var(--sf-text);text-align:right;"></strong>
                    </div>
                    <div style="display:flex;justify-content:space-between;align-items:center;gap:10px;">
                        <span style="color:var(--sf-text-muted);">Teacher</span>
                        <span id="resultInstructor" style="color:var(--sf-text-soft);text-align:right;"></span>
                    </div>
                    <div style="display:flex;justify-content:space-between;align-items:center;gap:10px;">
                        <span style="color:var(--sf-text-muted);">Section</span>
                        <span id="resultSection" style="color:var(--sf-text-soft);"></span>
                    </div>
                    <div style="display:flex;justify-content:space-between;align-items:center;gap:10px;">
                        <span style="color:var(--sf-text-muted);">Recorded At</span>
                        <span id="resultTimestamp" class="sf-mono" style="color:var(--sf-rose);"></span>
                    </div>
                </div>

                <div id="resultAutoCloseNotice" style="display:none;margin-bottom:14px;">
                    <div style="font-size:0.75rem;color:var(--sf-emerald);margin-bottom:6px;">
                        Redirecting in <strong id="autoCloseCountdown">3</strong>s...
                    </div>
                    <div class="sf-progress-track">
                        <div id="autoCloseProgressFill" class="sf-progress-fill" style="width:100%;"></div>
                    </div>
                </div>

                <div style="display:flex;gap:8px;">
                    <button type="button" id="resultRetryBtn" data-action="result-retry" class="sf-btn sf-btn-primary" style="flex:1;display:none;">Try Again</button>
                    <button type="button" id="resultDoneBtn" data-action="result-done" class="sf-btn sf-btn-primary" style="flex:1;">Done</button>
                </div>
            </div>
        </div>
    </div>

</div>

{{-- Outside Classroom Range Popup Modal --}}
<div id="outsideRangePopupModal" class="sf-modal-backdrop" style="display:none;z-index:1400;" role="dialog" aria-modal="true" aria-labelledby="outsideRangeTitle">
    <div class="sf-modal-card">
        <div class="sf-modal-head">
            <div>
                <span class="sf-pill is-danger" style="margin-bottom:6px;">Too far from class</span>
                <h3 id="outsideRangeTitle">Outside Classroom Range</h3>
            </div>
            <button type="button" class="sf-modal-close" data-action="close-outside-popup" aria-label="Close dialog">
                <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M18 6 6 18"/><path d="m6 6 12 12"/></svg>
            </button>
        </div>
        <div class="sf-modal-body" style="display:flex;flex-direction:column;gap:12px;">
            <p id="outsideRangeMessage" style="margin:0;font-size:0.78125rem;color:var(--sf-text-secondary);line-height:1.5;">
                You are too far from the classroom to record attendance. You must be physically inside the room during class.
            </p>
            <div class="sf-drawer-info-grid">
                <div class="sf-info-tile">
                    <small>Your Distance</small>
                    <strong id="outsideRangeDetectedDist" class="sf-mono" style="color:var(--sf-danger);">-- m</strong>
                    <span>Outside boundary</span>
                </div>
                <div class="sf-info-tile">
                    <small>Allowed Radius</small>
                    <strong id="outsideRangeAllowedRadius" class="sf-mono" style="color:var(--sf-amber-text);">{{ \App\Services\LocationIntegrityService::DEFAULT_SESSION_RADIUS_METERS }} m</strong>
                    <span>Maximum limit</span>
                </div>
            </div>
            <div style="display:flex;flex-direction:column;gap:8px;margin-top:4px;">
                <button type="button" class="sf-btn sf-btn-primary sf-btn-block" data-action="outside-retry-scan">Refresh GPS &amp; Retry Scan</button>
                <button type="button" class="sf-btn sf-btn-ghost sf-btn-block" data-action="close-outside-popup">Dismiss</button>
            </div>
        </div>
    </div>
</div>

<script nonce="{{ csp_nonce() }}" src="{{ asset('js/html5-qrcode.min.js') }}?v={{ filemtime(public_path('js/html5-qrcode.min.js')) }}" defer></script>
<script nonce="{{ csp_nonce() }}">
let html5QrScanner = null;
let isScannerStarting = false;
let isScannerRunning = false;
let scannerStartSerial = 0;
let isScanInFlight = false;
let currentFacingMode = "environment";
let torchEnabled = false;
let studentGeoCoords = null;
let studentGeoTimestamp = 0;
let studentGeoSamples = [];
let studentGeoPromise = null;
let studentGeoRequestSerial = 0;
let studentGeoAbortController = null;
let lastStudentGpsError = null;
let locationAsked = false;
let studentLocationWatchId = null;
let scanAttemptSerial = 0;
let currentScannerMode = 'scan';
let autoCloseTimer = null;
let autoCloseCountdownInterval = null;
const scannerGpsVerificationEnabled = @json(app(\App\Services\FeatureFlagService::class)->enabled('feature.gps_verification'));
const studentScannerPageUrl = @json(route('mobile.scan'));
const studentDashboardUrl = @json(route('home'));
const isDedicatedStudentScannerPage = @json(request()->routeIs('mobile.scan'));

function getScannerCsrfToken() {
    return document.querySelector('meta[name="csrf-token"]')?.content || '{{ csrf_token() }}';
}

function syncPinBoxesFromBacking() {
    const backing = document.getElementById('directSessionCodeInput');
    const clean = (backing?.value || '').replace(/[^0-9A-Za-z]/g, '').toUpperCase().slice(0, 6);
    for (let i = 0; i < 6; i++) {
        const box = document.getElementById('sfPinBox' + i);
        if (box) box.value = clean[i] || '';
    }
}

function focusPinBox(index) {
    const box = document.getElementById('sfPinBox' + index);
    if (!box) return;
    try {
        box.focus({ preventScroll: true });
    } catch (_) {
        box.focus();
    }
}

function syncBackingFromPinBoxes() {
    const backing = document.getElementById('directSessionCodeInput');
    if (!backing) return;
    let combined = '';
    for (let i = 0; i < 6; i++) {
        const box = document.getElementById('sfPinBox' + i);
        combined += (box?.value || '').replace(/[^0-9A-Za-z]/g, '').toUpperCase();
    }
    backing.value = combined.length > 3 ? (combined.slice(0, 3) + ' ' + combined.slice(3, 6)) : combined;
}

function updateScannerGpsStatus(state, message) {
    document.querySelectorAll('#scannerGpsBadge, #scannerCodeGpsBadge').forEach(badge => {
        if (!scannerGpsVerificationEnabled) {
            badge.style.display = 'none';
            return;
        }
        badge.style.display = '';
        badge.setAttribute('data-gps-state', state);
        badge.className = 'sf-pill ' + (state === 'ready' ? 'is-emerald' : (state === 'error' ? 'is-danger' : 'is-amber'));
        const textEl = badge.querySelector('.scanner-gps-text');
        if (textEl) textEl.textContent = message;
    });
    const blocked = scannerGpsVerificationEnabled && state === 'error' && lastStudentGpsError?.reason === 'permission_denied';
    document.querySelectorAll('[data-gps-help]').forEach(help => {
        help.hidden = !blocked;
        const steps = help.querySelector('[data-gps-steps]');
        steps.hidden = !locationAsked;
        if (blocked && locationAsked) {
            steps.textContent = window.AndroidBridge || window.AndroidDeviceBridge
                ? 'Location is still blocked. Open your phone settings, choose Apps, then this app, then Permissions, and allow Location. Come back here afterwards.'
                : 'Location is still blocked. Tap the icon beside the web address, open Permissions or Site settings, and allow Location. Come back here afterwards.';
        }
    });
}

// Asks again. A browser that was told "never" stays silent, so the steps appear instead.
function requestLocationAccess() {
    locationAsked = true;
    stopContinuousLocationWatch();
    startContinuousLocationWatch();
    refreshStudentLocation(true);
}

function startContinuousLocationWatch() {
    if (!scannerGpsVerificationEnabled) {
        updateScannerGpsStatus('disabled', 'GPS check disabled');
        return;
    }
    if (!navigator.geolocation) {
        updateScannerGpsStatus('error', 'Location unsupported on this browser');
        return;
    }
    if (studentLocationWatchId !== null) return;
    updateScannerGpsStatus('searching', 'Acquiring GPS location...');
    studentLocationWatchId = navigator.geolocation.watchPosition(
        pos => {
            if (!pos || !pos.coords) return;
            const acc = pos.coords.accuracy || 0;
            const fixTs = Math.round(Number(pos.timestamp));
            if (!Number.isFinite(acc) || acc <= 0 || !Number.isFinite(fixTs)) return;

            if (window.GpsSampler) {
                // Protect precise <=50m fixes from coarse spike dilution while still tracking 51-100m
                // coarse indoor fixes when no precise fix is available; staleAfterMs 4s keeps timestamp fresh
                // while maxAgeMs 12s tolerates normal Android/iOS GNSS lag.
                const merged = window.GpsSampler.mergeContinuousSamples(studentGeoSamples, pos, {
                    windowMs: 12000, maxAcceptableAccuracy: 50, maxBufferSize: 5,
                });
                studentGeoSamples = merged.buffer;
                const candidate = merged.estimate;
                if (candidate && window.GpsSampler.shouldReplaceContinuousFix(studentGeoCoords, candidate, {
                    staleAfterMs: 4000, maxAgeMs: 12000, maxAcceptableAccuracy: 50,
                })) {
                    studentGeoCoords = { lat: candidate.lat, lng: candidate.lng, acc: candidate.acc, timestamp: candidate.timestamp };
                    studentGeoTimestamp = candidate.timestamp;
                    lastStudentGpsError = null;
                }
            } else {
                const lat = Number(pos.coords.latitude);
                const lng = Number(pos.coords.longitude);
                const validCoords = Number.isFinite(lat) && Number.isFinite(lng)
                    && Math.abs(lat) <= 90 && Math.abs(lng) <= 180
                    && !(Math.abs(lat) < 0.0001 && Math.abs(lng) < 0.0001);
                if (validCoords && (!studentGeoCoords || acc <= (studentGeoCoords.acc || Infinity) || (Date.now() - studentGeoTimestamp > 4000 && acc <= 100))) {
                    studentGeoCoords = { lat: lat, lng: lng, acc: acc, timestamp: fixTs };
                    studentGeoTimestamp = fixTs;
                    lastStudentGpsError = null;
                }
            }

            const isFresh = studentGeoCoords && (Date.now() - studentGeoTimestamp < 12000);
            if (isFresh && studentGeoCoords.acc <= 50) {
                updateScannerGpsStatus('ready', `Location ready (±${Math.round(studentGeoCoords.acc)}m)`);
            } else if (isFresh && studentGeoCoords.acc <= 100) {
                updateScannerGpsStatus('searching', `Indoor GPS (±${Math.round(studentGeoCoords.acc)}m)...`);
            } else {
                updateScannerGpsStatus('searching', `Refining GPS (±${Math.round(acc)}m)...`);
            }
        },
        err => {
            if (err && err.code === 1) {
                lastStudentGpsError = { reason: 'permission_denied', bestRawAccuracy: null };
                updateScannerGpsStatus('error', 'Location is off. It is needed to check in.');
            }
        },
        { enableHighAccuracy: true, timeout: 10000, maximumAge: 0 }
    );
}

function stopContinuousLocationWatch() {
    if (studentLocationWatchId !== null && navigator.geolocation) {
        navigator.geolocation.clearWatch(studentLocationWatchId);
        studentLocationWatchId = null;
    }
    if (studentGeoAbortController) {
        try { studentGeoAbortController.abort(); } catch (_) {}
        studentGeoAbortController = null;
    }
    studentGeoPromise = null;
}

// A reading this exact is used at once. A weaker one is only used when nothing better comes in time:
// it is more often refused, because the phone then puts the student further from the room.
const STUDENT_GOOD_ACCURACY_METERS = 12;

function refreshStudentLocation(force = false) {
    if (!scannerGpsVerificationEnabled || !navigator.geolocation) return Promise.resolve(null);
    const now = Date.now();
    if (force) {
        studentGeoCoords = null;
        studentGeoTimestamp = 0;
        studentGeoSamples = [];
        lastStudentGpsError = null;
    } else if (studentGeoCoords && (now - studentGeoTimestamp < 5500) && (studentGeoCoords.acc <= STUDENT_GOOD_ACCURACY_METERS)) {
        return Promise.resolve(studentGeoCoords);
    }

    if (!window.GpsSampler) {
        return new Promise((resolve) => {
            navigator.geolocation.getCurrentPosition(
                (pos) => {
                    const lat = Number(pos?.coords?.latitude);
                    const lng = Number(pos?.coords?.longitude);
                    const acc = Number(pos?.coords?.accuracy);
                    const ts = Math.round(Number(pos?.timestamp));
                    const valid = Number.isFinite(lat) && Number.isFinite(lng) && Number.isFinite(acc) && acc > 0 && acc <= 100
                        && Number.isFinite(ts) && Math.abs(lat) <= 90 && Math.abs(lng) <= 180
                        && !(Math.abs(lat) < 0.0001 && Math.abs(lng) < 0.0001);
                    if (valid) {
                        const coords = { lat, lng, acc, timestamp: ts };
                        studentGeoCoords = coords;
                        studentGeoTimestamp = ts;
                        lastStudentGpsError = null;
                        updateScannerGpsStatus(acc <= 50 ? 'ready' : 'searching', `${acc <= 50 ? 'Location ready' : 'Indoor GPS'} (±${Math.round(acc)}m)`);
                        resolve(coords);
                    } else {
                        lastStudentGpsError = { reason: Number.isFinite(acc) ? 'low_accuracy' : 'unavailable', bestRawAccuracy: Number.isFinite(acc) ? acc : null };
                        resolve(null);
                    }
                },
                (err) => {
                    lastStudentGpsError = { reason: err && err.code === 1 ? 'permission_denied' : 'timeout', bestRawAccuracy: null };
                    resolve(null);
                },
                { enableHighAccuracy: true, timeout: 5000, maximumAge: 0 }
            );
        });
    }

    if (studentGeoPromise && !force) return studentGeoPromise;

    if (studentGeoAbortController) {
        try { studentGeoAbortController.abort(); } catch (_) {}
        studentGeoAbortController = null;
    }
    const controller = typeof AbortController === 'function' ? new AbortController() : null;
    studentGeoAbortController = controller;

    const requestSerial = ++studentGeoRequestSerial;
    studentGeoPromise = window.GpsSampler.capturePosition({
        signal: controller ? controller.signal : undefined,
        timeoutMs: 5000, settleMs: 4000, maxAgeMs: 10000, targetAccuracy: STUDENT_GOOD_ACCURACY_METERS, maxAcceptableAccuracy: 50,
        minClusterSamples: 2, allowSingleFallback: true, requireClusterIfDisagreeing: true,
        fallbackToBestCoarse: true, maxSamples: 5, maxSpreadMeters: 60,
        onSample: ({ estimate, bestRawAccuracy, sampleCount }) => {
            if (requestSerial !== studentGeoRequestSerial) return;
            if (estimate) updateScannerGpsStatus('searching', `Locking GPS (±${Math.round(estimate.acc)}m${sampleCount > 1 ? `, ${sampleCount} fixes` : ''})...`);
            else if (Number.isFinite(bestRawAccuracy)) updateScannerGpsStatus('searching', `Refining GPS (±${Math.round(bestRawAccuracy)}m)...`);
        },
    }).then((result) => {
        if (requestSerial !== studentGeoRequestSerial) return null;
        studentGeoPromise = null;
        if (studentGeoAbortController === controller) studentGeoAbortController = null;
        if (result.reason === 'aborted') return null;

        // The watch kept running meanwhile. Never swap its better reading for a weaker one.
        const watchIsBetter = !force && studentGeoCoords && result.reason !== 'unstable' && result.reason !== 'permission_denied'
            && Date.now() - studentGeoTimestamp < 5500 && studentGeoCoords.acc < (result.fix?.acc ?? Infinity);
        if (!watchIsBetter && result.ok && result.fix && result.fix.acc <= 100) {
            const coords = { lat: result.fix.lat, lng: result.fix.lng, acc: result.fix.acc, timestamp: result.fix.timestamp };
            studentGeoCoords = coords;
            studentGeoTimestamp = coords.timestamp;
            studentGeoSamples = [coords];
            lastStudentGpsError = null;
            if (coords.acc <= 50) {
                updateScannerGpsStatus('ready', `Location ready (±${Math.round(coords.acc)}m)`);
            } else {
                updateScannerGpsStatus('searching', `Indoor GPS (±${Math.round(coords.acc)}m)`);
            }
            return coords;
        }

        // Preserve a fresh continuous-watch fix on stationary phones if non-forced capture timed out.
        const finishNow = Date.now();
        if (!force && result.reason !== 'permission_denied' && result.reason !== 'unstable'
            && studentGeoCoords && (finishNow - studentGeoTimestamp < 12000) && studentGeoCoords.acc <= 100) {
            lastStudentGpsError = null;
            if (studentGeoCoords.acc <= 50) {
                updateScannerGpsStatus('ready', `Location ready (±${Math.round(studentGeoCoords.acc)}m)`);
            } else {
                updateScannerGpsStatus('searching', `Indoor GPS (±${Math.round(studentGeoCoords.acc)}m)`);
            }
            return studentGeoCoords;
        }

        lastStudentGpsError = {
            reason: result.reason || 'unavailable',
            bestRawAccuracy: Number.isFinite(result.bestRawAccuracy) ? result.bestRawAccuracy : null,
        };
        if (result.reason === 'permission_denied' || !studentGeoCoords || (finishNow - studentGeoTimestamp >= 12000)) {
            studentGeoCoords = null;
            studentGeoTimestamp = 0;
        }
        const advice = window.GpsSampler.locationAdvice(result.bestRawAccuracy);
        const accMsg = result.reason === 'permission_denied'
            ? 'Location is off. It is needed to check in.'
            : advice || (result.reason === 'unstable'
                ? 'GPS unstable indoors — hold steady near window'
                : (Number.isFinite(result.bestRawAccuracy)
                    ? `GPS signal weak (±${Math.round(result.bestRawAccuracy)}m) — move near window`
                    : 'GPS unavailable — move near window'));
        updateScannerGpsStatus('error', accMsg);
        return null;
    });
    return studentGeoPromise;
}

// A scan that joins a capture already in progress only gets what is left of its 5 s.
// Give it one full capture of its own before settling for a weak location or none.
async function acquireScanLocation(alreadyWaited = false) {
    const usable = () => (studentGeoCoords && Date.now() - studentGeoTimestamp < 10000 && studentGeoCoords.acc <= 100 ? studentGeoCoords : null);
    if (alreadyWaited && usable()) return usable();
    // A code can stop working 5 s after it was read, so a usable location is sent before that.
    const full = captureScanLocation();
    const capped = await Promise.race([full, new Promise((resolve) => setTimeout(() => resolve('late'), 4000))]);
    return capped === 'late' ? (usable() || full) : capped;
}

async function captureScanLocation() {
    const joinedEarlierCapture = studentGeoPromise !== null;
    const location = await refreshStudentLocation(false);
    const goodEnough = location && location.acc <= STUDENT_GOOD_ACCURACY_METERS;
    if (goodEnough || !joinedEarlierCapture || studentLocationWatchId === null || lastStudentGpsError?.reason === 'permission_denied') return location;
    return (await refreshStudentLocation(false)) || location;
}

// While the location is still getting better, the camera keeps reading and the newest code is used. The
// teacher's code changes every 15 s, so waiting with an old one would only make it expire.
const CODE_HOLD_MAX_MS = 9000;
const CODE_HOLD_NO_PROGRESS_MS = 3500;
const CODE_LAST_SEEN_MS = 3000;
let heldCode = null;

// Upper floors, thick walls and trees make a phone slow or wrong at first. After such a refusal the next scan
// knows where the room is, and measures until the phone is inside it. The rule itself stays the same.
const CODE_HOLD_WEAK_SIGNAL_MS = 25000;
const WEAK_SIGNAL_MEMORY_MS = 600000;
let weakSignalRoom = null;

function noteLocationRefusal(data) {
    const room = data?.gps_config;
    if (!['location_uncertain', 'unreliable_gps', 'outside_classroom'].includes(data?.error_type)) return;
    if (!room || room.classroom_lat == null || room.classroom_lng == null || !(Number(room.radius_meters) > 0)) return;
    weakSignalRoom = { lat: Number(room.classroom_lat), lng: Number(room.classroom_lng), radius: Number(room.radius_meters), at: Date.now() };
}

// The same rule as LocationIntegrityService::isInside.
function isInRoom(location, room) {
    return location.acc <= room.radius && window.GpsSampler.distanceMeters(location.lat, location.lng, room.lat, room.lng) <= room.radius;
}

function locationMayStillImprove(now) {
    if (!scannerGpsVerificationEnabled || studentLocationWatchId === null || lastStudentGpsError?.reason === 'permission_denied') return false;
    const fresh = studentGeoCoords && now - studentGeoTimestamp < 5500;
    if (weakSignalRoom && window.GpsSampler && now - weakSignalRoom.at < WEAK_SIGNAL_MEMORY_MS) {
        return !(fresh && isInRoom(studentGeoCoords, weakSignalRoom)) && now - heldCode.since <= CODE_HOLD_WEAK_SIGNAL_MS;
    }
    if (fresh && studentGeoCoords.acc <= STUDENT_GOOD_ACCURACY_METERS) return false;
    if (now - heldCode.since > CODE_HOLD_MAX_MS) return false;
    if (fresh && studentGeoCoords.acc < heldCode.bestAcc * 0.9) {
        heldCode.bestAcc = studentGeoCoords.acc;
        heldCode.progressAt = now;
    }
    return now - heldCode.progressAt < CODE_HOLD_NO_PROGRESS_MS;
}

function onCameraCode(text) {
    if (isScanInFlight) return;
    const now = Date.now();
    if (!heldCode) heldCode = { since: now, progressAt: now, bestAcc: Infinity, timer: null };
    clearTimeout(heldCode.timer);
    if (locationMayStillImprove(now)) {
        updateScannerGpsStatus('searching', weakSignalRoom
            ? 'Weak signal. Keep the code in view and stay near a window...'
            : 'Code found. Hold still while your location gets exact...');
        // The phone was moved away from the code: send it while it still works.
        heldCode.timer = setTimeout(() => sendHeldCode(text), CODE_LAST_SEEN_MS);
        return;
    }
    sendHeldCode(text);
}

function sendHeldCode(text) {
    const waited = Boolean(heldCode) && Date.now() - heldCode.since > 1000;
    dropHeldCode();
    if (currentScannerMode === 'scan') onQrScanSuccess(text, 'qr', waited);
}

function dropHeldCode() {
    clearTimeout(heldCode?.timer);
    heldCode = null;
}

// Location watch starts cleanly inside openStudentScanner() on DOMContentLoaded

function switchScannerMode(mode) {
    currentScannerMode = mode;
    const tabScan = document.getElementById('tabScanMode');
    const tabCode = document.getElementById('tabCodeMode');
    const scanView = document.getElementById('scannerActiveView');
    const codeView = document.getElementById('scannerCodeView');
    const resultView = document.getElementById('scannerResultView');
    const torchBtn = document.getElementById('torchCameraBtn');
    const codeBtn = document.getElementById('codeSubmitBtn');
    const hint = document.getElementById('codeEntryHint');

    tabScan?.setAttribute('aria-pressed', String(mode === 'scan'));
    tabCode?.setAttribute('aria-pressed', String(mode === 'code'));
    tabScan?.classList.toggle('active', mode === 'scan');
    tabCode?.classList.toggle('active', mode === 'code');
    if (resultView) resultView.style.display = 'none';

    if (mode === 'scan') {
        if (scanView) scanView.style.display = 'flex';
        if (codeView) codeView.style.display = 'none';
        startHtml5Scanner();
    } else {
        if (scanView) scanView.style.display = 'none';
        if (codeView) codeView.style.display = 'block';
        if (torchBtn) torchBtn.style.display = 'none';
        const flipBtn = document.getElementById('flipCameraBtn');
        if (flipBtn) flipBtn.style.display = 'none';
        if (codeBtn) { codeBtn.disabled = false; codeBtn.textContent = 'Check in'; }
        if (hint) { hint.style.color = 'var(--sf-text-muted)'; hint.textContent = 'You can also paste a copied code'; }
        safeStopScanner();
        setTimeout(() => focusPinBox(0), 60);
    }
    window.triggerHaptic?.('light');
}

function handleCopiedCodeInput(rawText) {
    if (!rawText) return;
    const text = String(rawText).trim();
    if (!text) return;
    if (currentScannerMode !== 'code') switchScannerMode('code');

    const input = document.getElementById('directSessionCodeInput');
    const hint = document.getElementById('codeEntryHint');
    const parsed = extractQrToken(text);

    if (parsed.code && parsed.code.length === 6) {
        const c = parsed.code.toUpperCase();
        if (input) input.value = c.substring(0, 3) + ' ' + c.substring(3);
        syncPinBoxesFromBacking();
        if (hint) { hint.style.color = 'var(--sf-emerald)'; hint.textContent = 'Code found: ' + c; }
        window.triggerHaptic?.('success');
        setTimeout(() => submitDirectCode(), 250);
        return;
    }

    if (parsed.token || (parsed.code && parsed.code.length >= 4)) {
        if (input) input.value = parsed.token || parsed.code;
        if (hint) { hint.style.color = 'var(--sf-emerald)'; hint.textContent = 'Code found.'; }
        window.triggerHaptic?.('success');
        setTimeout(() => onQrScanSuccess(parsed.token || parsed.code, 'code'), 250);
        return;
    }

    if (hint) { hint.style.color = 'var(--sf-amber-text)'; hint.textContent = 'No 6-digit code in what you copied.'; }
}

async function pasteCopiedCodeFromClipboard() {
    let text = '';
    try {
        if (navigator.clipboard && navigator.clipboard.readText) {
            text = await navigator.clipboard.readText();
        }
    } catch (err) {}
    if (text) {
        handleCopiedCodeInput(text);
    } else {
        switchScannerMode('code');
        focusPinBox(0);
        const hint = document.getElementById('codeEntryHint');
        if (hint) { hint.style.color = 'var(--sf-amber-text)'; hint.textContent = 'Paste the code into the first box.'; }
    }
}

function submitDirectCode() {
    if (isScanInFlight) return;
    const input = document.getElementById('directSessionCodeInput');
    const rawVal = (input?.value || '').trim();
    const hint = document.getElementById('codeEntryHint');
    const parsed = extractQrToken(rawVal);
    const codeVal = parsed.code || (parsed.token ? '' : rawVal.replace(/[^0-9A-Za-z]/g, ''));
    const tokenVal = parsed.token;

    if (!codeVal && !tokenVal) {
        if (hint) { hint.style.color = 'var(--sf-danger)'; hint.textContent = 'Please enter all 6 numbers.'; }
        focusPinBox(0);
        window.triggerHaptic?.('error');
        return;
    }

    if (hint) { hint.style.color = 'var(--sf-rose)'; hint.textContent = 'Verifying code...'; }
    const codeBtn = document.getElementById('codeSubmitBtn');
    if (codeBtn) { codeBtn.disabled = true; codeBtn.textContent = 'Checking code…'; }
    onQrScanSuccess(tokenVal || codeVal, 'code');
}

function isCheckInOpen() {
    return window.AttendanceWindow ? window.AttendanceWindow.get('*').open : @json($checkIn['open']);
}

let isScannerClosed = false;

function showScannerClosed(closed) {
    isScannerClosed = closed;
    document.getElementById('scannerClosedView').style.display = closed ? 'block' : 'none';
    document.getElementById('mobileModeSwitcher').style.display = closed ? 'none' : '';
    if (!closed) return;
    ['scannerActiveView', 'scannerCodeView', 'scannerResultView', 'torchCameraBtn', 'flipCameraBtn'].forEach((id) => {
        document.getElementById(id).style.display = 'none';
    });
    stopContinuousLocationWatch();
    safeStopScanner();
}

// Follow the class schedule while the page is open. A check-in that is being sent, or its result, stays on screen.
function followClassSchedule() {
    if (!isDedicatedStudentScannerPage || document.getElementById('studentScannerModal').style.display === 'none') return;
    const open = isCheckInOpen();
    if (open === !isScannerClosed) return;
    if (open) {
        openStudentScanner(currentScannerMode);
    } else if (!isScanInFlight && document.getElementById('scannerResultView').style.display === 'none') {
        showScannerClosed(true);
    }
}

function openStudentScanner(initialMode = 'scan', autoPaste = false) {
    if (!isDedicatedStudentScannerPage) {
        const scanUrl = new URL(studentScannerPageUrl, window.location.origin);
        scanUrl.searchParams.set(initialMode === 'code' ? 'open_code' : 'open_scanner', '1');
        if (autoPaste) scanUrl.searchParams.set('paste', '1');
        window.location.assign(scanUrl.toString());
        return;
    }
    const modal = document.getElementById('studentScannerModal');
    if (!modal) return;
    currentScannerMode = initialMode;
    if (!isCheckInOpen()) {
        modal.style.display = 'flex';
        showScannerClosed(true);
        return;
    }
    showScannerClosed(false);
    if (scannerGpsVerificationEnabled) {
        startContinuousLocationWatch();
        refreshStudentLocation(true);
        navigator.permissions?.query({ name: 'geolocation' }).then(permission => {
            permission.onchange = () => { if (permission.state === 'granted') requestLocationAccess(); };
        }).catch(() => {});
    } else {
        updateScannerGpsStatus('disabled', 'GPS check disabled');
    }
    modal.style.display = 'flex';
    resetScannerView();
    switchScannerMode(initialMode);
    if (autoPaste) setTimeout(() => pasteCopiedCodeFromClipboard(), 120);
}

let isNavigatingAwayFromScanner = false;

function stopCameraStreamsNow(resetStarting = true) {
    dropHeldCode();
    isScannerRunning = false;
    if (resetStarting) {
        scannerStartSerial++;
        isScannerStarting = false;
    }
    const reader = document.getElementById('reader');
    if (reader) {
        reader.querySelectorAll('video').forEach(v => {
            if (v.srcObject) {
                try { v.srcObject.getTracks().forEach(t => t.stop()); } catch (e) {}
                v.srcObject = null;
            }
        });
    }
}

async function safeStopScanner(resetStarting = true) {
    dropHeldCode();
    if (html5QrScanner) {
        try {
            const state = typeof html5QrScanner.getState === 'function' ? html5QrScanner.getState() : null;
            if (state === 2 || state === 3 || isScannerRunning) await html5QrScanner.stop();
        } catch (e) {}
    }
    stopCameraStreamsNow(resetStarting);
    const loadingOverlay = document.getElementById('scannerLoadingOverlay');
    if (loadingOverlay) loadingOverlay.style.display = 'none';
    const laser = document.getElementById('scannerLaser');
    if (laser) laser.style.display = 'none';
    const torchBtn = document.getElementById('torchCameraBtn');
    torchEnabled = false;
    if (torchBtn) { torchBtn.style.display = 'none'; torchBtn.setAttribute('aria-pressed', 'false'); }
    const flipBtn = document.getElementById('flipCameraBtn');
    if (flipBtn) flipBtn.style.display = 'none';
}

async function safeClearScanner(resetStarting = true) {
    await safeStopScanner(resetStarting);
    if (html5QrScanner) {
        try { await html5QrScanner.clear(); } catch (e) {}
        html5QrScanner = null;
    }
    const reader = document.getElementById('reader');
    if (reader) reader.innerHTML = '';
}

async function waitForHtml5Qrcode(maxWaitMs = 3000) {
    const startTime = Date.now();
    while (typeof Html5Qrcode === 'undefined') {
        if (Date.now() - startTime > maxWaitMs) return false;
        await new Promise(r => setTimeout(r, 100));
    }
    return true;
}

async function startHtml5Scanner() {
    if (currentScannerMode !== 'scan' || isScannerClosed) return;
    if (isScannerStarting) return;
    if (isScannerRunning) {
        const activeVideo = document.querySelector('#reader video');
        if (activeVideo && !activeVideo.paused && !activeVideo.ended && activeVideo.readyState >= 2) return;
        isScannerRunning = false;
    }

    hideCameraError();
    const loadingOverlay = document.getElementById('scannerLoadingOverlay');
    if (loadingOverlay) loadingOverlay.style.display = 'flex';

    if (!window.isSecureContext && window.location.hostname !== 'localhost' && window.location.hostname !== '127.0.0.1') {
        if (loadingOverlay) loadingOverlay.style.display = 'none';
        showCameraError("unsupported", "The camera does not work on this address. Enter the code instead.");
        return;
    }
    if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) {
        if (loadingOverlay) loadingOverlay.style.display = 'none';
        showCameraError("unsupported", "The camera does not work in this browser. Enter the code instead.");
        return;
    }

    const mySerial = ++scannerStartSerial;
    isScannerStarting = true;
    const isSuperseded = () => (mySerial !== scannerStartSerial || currentScannerMode !== 'scan');

    try {
        const libLoaded = await waitForHtml5Qrcode();
        if (isSuperseded()) {
            if (mySerial === scannerStartSerial) isScannerStarting = false;
            if (loadingOverlay) loadingOverlay.style.display = 'none';
            return;
        }
        if (!libLoaded) {
            isScannerStarting = false;
            if (loadingOverlay) loadingOverlay.style.display = 'none';
            showCameraError("init_failed", "Unable to initialize the QR scanner. Please retry.");
            return;
        }

        await safeClearScanner(false);
        if (isSuperseded()) {
            if (mySerial === scannerStartSerial) isScannerStarting = false;
            return;
        }
        if (loadingOverlay) loadingOverlay.style.display = 'flex';
        const readerContainer = document.getElementById('reader');
        if (readerContainer) readerContainer.innerHTML = '';
        html5QrScanner = new Html5Qrcode("reader");

        const qrConfig = {
            fps: 15,
            qrbox: (w, h) => {
                const s = Math.max(Math.floor(Math.min(w, h) * 0.78), 180);
                return { width: s, height: s };
            },
            experimentalFeatures: { useBarCodeDetectorIfSupported: true }
        };

        let started = false;
        let lastError = null;
        try {
            await html5QrScanner.start({ facingMode: currentFacingMode }, qrConfig, onCameraCode);
            started = true;
        } catch (err1) {
            lastError = err1;
            if (isSuperseded()) {
                if (mySerial === scannerStartSerial) isScannerStarting = false;
                return;
            }
            if (err1.name === 'NotAllowedError' || err1.name === 'PermissionDeniedError') throw err1;
            try { await html5QrScanner.clear(); } catch (e) {}
            html5QrScanner = new Html5Qrcode("reader");
        }

        if (started && isSuperseded()) {
            safeStopScanner(false);
            if (mySerial === scannerStartSerial) isScannerStarting = false;
            return;
        }

        if (!started && !isSuperseded()) {
            try {
                const cameras = await Html5Qrcode.getCameras();
                if (isSuperseded()) {
                    if (mySerial === scannerStartSerial) isScannerStarting = false;
                    return;
                }
                if (cameras && cameras.length > 0) {
                    let sel = cameras[0];
                    if (currentFacingMode === 'environment') {
                        const backCam = cameras.find(c => /back|rear|environment|main|world/i.test(c.label));
                        if (backCam) sel = backCam;
                    } else {
                        const frontCam = cameras.find(c => /front|user|face/i.test(c.label));
                        if (frontCam) sel = frontCam;
                    }
                    await html5QrScanner.start(sel.id, qrConfig, onCameraCode);
                    started = true;
                }
            } catch (err2) {
                lastError = err2;
                if (isSuperseded()) {
                    if (mySerial === scannerStartSerial) isScannerStarting = false;
                    return;
                }
                if (err2.name === 'NotAllowedError' || err2.name === 'PermissionDeniedError') throw err2;
                try { await html5QrScanner.clear(); } catch (e) {}
                html5QrScanner = new Html5Qrcode("reader");
            }
        }

        if (!started && !isSuperseded()) {
            await html5QrScanner.start({ facingMode: { ideal: currentFacingMode } }, qrConfig, onCameraCode);
            started = true;
        }

        if (isSuperseded()) {
            if (started) safeStopScanner(false);
            if (mySerial === scannerStartSerial) isScannerStarting = false;
            return;
        }
        if (!started) throw lastError || new Error("Unable to start scanner");
        onScannerSuccessfullyStarted();
    } catch (err) {
        if (mySerial !== scannerStartSerial) return;
        isScannerStarting = false;
        isScannerRunning = false;
        if (loadingOverlay) loadingOverlay.style.display = 'none';
        if (currentScannerMode === 'scan') {
            const errName = err ? (err.name || '') : '';
            if (errName === 'NotAllowedError' || errName === 'PermissionDeniedError') showCameraError('permission_denied');
            else if (errName === 'NotFoundError' || errName === 'DevicesNotFoundError') showCameraError('camera_unavailable', 'No camera found. Enter the code instead.');
            else showCameraError('camera_unavailable', 'The camera did not open. You can enter the code instead.');
        }
    }
}

function onScannerSuccessfullyStarted() {
    if (currentScannerMode !== 'scan') { safeStopScanner(); return; }
    isScannerRunning = true;
    isScannerStarting = false;
    const loadingOverlay = document.getElementById('scannerLoadingOverlay');
    if (loadingOverlay) loadingOverlay.style.display = 'none';
    hideCameraError();
    const laser = document.getElementById('scannerLaser');
    if (laser) laser.style.display = 'block';
    const torchBtn = document.getElementById('torchCameraBtn');
    if (torchBtn) torchBtn.style.display = currentFacingMode === 'environment' ? 'inline-flex' : 'none';
    const flipBtn = document.getElementById('flipCameraBtn');
    if (flipBtn && navigator.mediaDevices?.enumerateDevices) {
        navigator.mediaDevices.enumerateDevices().then((devices) => {
            const cams = devices.filter((d) => d.kind === 'videoinput');
            flipBtn.style.display = cams.length >= 2 ? 'inline-flex' : 'none';
        }).catch(() => {});
    }
}

function showCameraError(type = 'init_failed', customMsg = null) {
    if (currentScannerMode !== 'scan') return;
    const notice = document.getElementById('scannerFallbackNotice');
    const text = document.getElementById('scannerFallbackText');
    const title = document.getElementById('fallbackTitle');
    const retryBtn = document.getElementById('retryCameraBtn');
    const laser = document.getElementById('scannerLaser');
    const loadingOverlay = document.getElementById('scannerLoadingOverlay');
    if (loadingOverlay) loadingOverlay.style.display = 'none';
    if (laser) laser.style.display = 'none';
    if (title) title.textContent = type === 'permission_denied' ? 'Camera Permission Denied' : (type === 'unsupported' ? 'Camera Not Supported' : 'Camera Unavailable');
    if (text) text.textContent = customMsg || 'Please allow camera access in your browser settings or enter the code instead.';
    if (retryBtn) retryBtn.style.display = type === 'unsupported' ? 'none' : 'inline-flex';
    if (notice) notice.style.display = 'flex';
}

function hideCameraError() {
    const notice = document.getElementById('scannerFallbackNotice');
    if (notice) notice.style.display = 'none';
}

function requestCameraAgain() {
    isScannerStarting = false;
    isScannerRunning = false;
    hideCameraError();
    startHtml5Scanner();
}

async function toggleTorch() {
    if (!html5QrScanner || !isScannerRunning) return;
    const torchBtn = document.getElementById('torchCameraBtn');
    const nextEnabled = !torchEnabled;
    try {
        await html5QrScanner.applyVideoConstraints({ advanced: [{ torch: nextEnabled }] });
        torchEnabled = nextEnabled;
        torchBtn?.setAttribute('aria-pressed', String(torchEnabled));
    } catch (e) {
        window.showToast?.('Flashlight is not supported on this device.', 'info', 2500);
    }
}

function closeStudentScanner(returnToDashboard = true) {
    clearAutoCloseTimer();
    stopContinuousLocationWatch();
    isScanInFlight = false;
    if (isDedicatedStudentScannerPage && returnToDashboard) {
        isNavigatingAwayFromScanner = true;
        stopCameraStreamsNow();
        window.sfStartNavProgress?.();
        window.location.replace(studentDashboardUrl);
        return;
    }
    const modal = document.getElementById('studentScannerModal');
    if (modal) modal.style.display = 'none';
    safeClearScanner();
}

function clearAutoCloseTimer() {
    if (autoCloseTimer) { clearTimeout(autoCloseTimer); autoCloseTimer = null; }
    if (autoCloseCountdownInterval) { clearInterval(autoCloseCountdownInterval); autoCloseCountdownInterval = null; }
}

function resetScannerView() {
    clearAutoCloseTimer();
    isScanInFlight = false;
    const resultView = document.getElementById('scannerResultView');
    const overlay = document.getElementById('scannerProcessingOverlay');
    const codeInput = document.getElementById('directSessionCodeInput');
    const autoCloseNotice = document.getElementById('resultAutoCloseNotice');
    if (resultView) resultView.style.display = 'none';
    if (overlay) overlay.style.display = 'none';
    if (autoCloseNotice) autoCloseNotice.style.display = 'none';
    if (codeInput) codeInput.value = '';
    syncPinBoxesFromBacking();
}

function extractQrToken(raw) {
    if (!raw) return { token: '', code: '' };
    let str = typeof raw === 'string' ? raw.trim() : String(raw).trim();
    if ((str.startsWith('{') && str.endsWith('}')) || (str.startsWith('[') && str.endsWith(']'))) {
        try {
            const parsed = JSON.parse(str);
            if (parsed && typeof parsed === 'object') {
                let token = parsed.token || parsed.session_token || '';
                let code = parsed.code || parsed.session_code || '';
                let url = parsed.scan_url || parsed.url || '';
                if (!token && url) {
                    const extracted = extractQrToken(url);
                    token = extracted.token;
                    code = code || extracted.code;
                }
                return { token: String(token).trim(), code: String(code).trim() };
            }
        } catch (e) {}
    }

    let token = '';
    let code = '';
    const urlMatch = str.match(/https?:\/\/[^\s'"<>]+/);
    const candidateUrl = urlMatch ? urlMatch[0] : (str.startsWith('http://') || str.startsWith('https://') ? str : null);

    if (str.includes('/qr/scan/')) {
        const parts = str.split('/qr/scan/');
        let tail = parts[1] ? parts[1].split('?')[0].split('#')[0] : '';
        try { tail = decodeURIComponent(tail); } catch (_) {}
        token = tail.replace(/['".,;:)\/]+$/, '').trim();
    } else if (candidateUrl) {
        try {
            const urlObj = new URL(candidateUrl);
            if (urlObj.searchParams.has('token')) token = urlObj.searchParams.get('token').trim();
            if (urlObj.searchParams.has('code') || urlObj.searchParams.has('session_code')) {
                code = (urlObj.searchParams.get('code') || urlObj.searchParams.get('session_code')).trim();
            }
            if (!token) {
                const pathParts = urlObj.pathname.split('/').filter(Boolean);
                if (pathParts.length > 0) token = decodeURIComponent(pathParts[pathParts.length - 1]).replace(/['".,;:)\/]+$/, '').trim();
            }
        } catch (e) {}
    }

    if (!token && !code) {
        // Detect raw QR tokens (signed aqr.* or >=16-char token with strict token charset) BEFORE
        // matching 6-digit substrings, so random digit runs inside hex HMAC tokens stay intact
        // while prefixed PIN strings (e.g. "AttendanceCode:849201") still parse as PINs.
        if ((str.startsWith('aqr.') || str.length >= 16) && /^[A-Za-z0-9._-]+$/.test(str)) {
            token = str;
        } else {
            const pinMatch = str.match(/(?:code|pin|session|attendance)[:\s#\-_]*([0-9]{3})[\s\-_]*([0-9]{3})\b/i) ||
                             str.match(/(?:code|pin|session|attendance)[:\s#\-_]*([0-9]{6})\b/i) ||
                             str.match(/(?<![0-9])([0-9]{3})[\s\-_]+([0-9]{3})(?![0-9])/) ||
                             str.match(/(?<![0-9])([0-9]{6})(?![0-9])/);
            if (pinMatch) {
                code = pinMatch[1] ? (pinMatch[2] ? pinMatch[1] + pinMatch[2] : pinMatch[1]) : pinMatch[0].replace(/\D/g, '');
            } else {
                const cleanAlphaNum = str.replace(/[^0-9A-Za-z]/g, '');
                if (cleanAlphaNum.length >= 4 && cleanAlphaNum.length <= 10 && !str.includes('/')) {
                    const endDigits = cleanAlphaNum.match(/[0-9]{6}$/);
                    code = endDigits ? endDigits[0] : cleanAlphaNum;
                } else {
                    token = str;
                }
            }
        }
    }
    return { token: token.trim(), code: code.trim() };
}

async function onQrScanSuccess(decodedText, method = 'qr', locationWaited = false) {
    if (isScanInFlight) return;
    isScanInFlight = true;
    safeStopScanner();

    const overlay = document.getElementById('scannerProcessingOverlay');
    const codeBtn = document.getElementById('codeSubmitBtn');
    const hint = document.getElementById('codeEntryHint');

    if (method === 'code' || currentScannerMode === 'code') {
        if (codeBtn) { codeBtn.disabled = true; codeBtn.textContent = 'Checking code…'; }
        if (hint) { hint.style.color = 'var(--sf-rose)'; hint.textContent = 'Verifying code...'; }
    } else {
        if (overlay) overlay.style.display = 'flex';
    }
    window.triggerHaptic?.('medium');

    const parsedData = extractQrToken(decodedText);
    const resolvedMethod = (!parsedData.token && (method === 'code' || currentScannerMode === 'code' || Boolean(parsedData.code))) ? 'code' : 'qr';
    const processingText = document.querySelector('#scannerProcessingOverlay .processing-sub');
    const thisAttempt = ++scanAttemptSerial;

    let scanLocation = null;
    let localGpsFailed = false;
    if (scannerGpsVerificationEnabled) {
        if (processingText) processingText.textContent = 'Checking location...';
        if (hint) hint.textContent = 'Checking location...';
        try { scanLocation = await acquireScanLocation(locationWaited); } catch (e) {}
        if (!isScanInFlight || thisAttempt !== scanAttemptSerial) return;
        if (!scanLocation) {
            localGpsFailed = true;
        }
    } else {
        if (processingText) processingText.textContent = 'Verifying attendance...';
    }

    const devKey = (typeof window.getOrCreateDeviceKey === 'function')
        ? window.getOrCreateDeviceKey()
        : (localStorage.getItem('student_device_key') || localStorage.getItem('attendance_device_uuid') || '');

    const payload = {
        token: parsedData.token || (resolvedMethod === 'code' ? parsedData.code : ''),
        code: parsedData.code || '',
        method: resolvedMethod,
        device_key: devKey,
        device_fingerprint: devKey,
        latitude: scanLocation?.lat ?? null,
        longitude: scanLocation?.lng ?? null,
        accuracy: scanLocation?.acc ?? null,
        location_timestamp_ms: scanLocation?.timestamp ?? null,
        location_is_mock: window.AndroidDeviceBridge?.isLocationMocked?.() === true
    };

    const scanRequestController = new AbortController();
    const scanRequestTimer = setTimeout(() => scanRequestController.abort(), 35000);
    try {
        const response = await fetch('{{ route("qr.scan.process") }}', {
            method: 'POST',
            signal: scanRequestController.signal,
            credentials: 'same-origin',
            headers: {
                'Content-Type': 'application/json',
                'X-CSRF-TOKEN': getScannerCsrfToken(),
                'Accept': 'application/json',
                'X-Device-Key': devKey,
                'X-Device-Fingerprint': devKey
            },
            body: JSON.stringify(payload)
        });
        if (!isScanInFlight || thisAttempt !== scanAttemptSerial) return;
        let data = await response.json().catch(() => ({}));
        if (overlay) overlay.style.display = 'none';

        if (!response.ok && (!data || !data.message)) {
            if (response.status === 419) {
                data = { error_type: 'session_expired', message: 'Your login session expired. Please refresh this page and try again.' };
            } else if (response.status === 429) {
                data = { error_type: 'rate_limited', message: 'Too many scan attempts. Please wait a few seconds and try again.' };
            } else {
                data = { message: 'Server returned an unexpected response (' + response.status + '). Please try again.' };
            }
        }

        if (response.ok && data.verification_url) {
            const destination = new URL(data.verification_url, window.location.origin);
            if (destination.origin === window.location.origin && destination.pathname.startsWith('/qr/scan/')) {
                isScanInFlight = false;
                if (codeBtn) { codeBtn.disabled = false; codeBtn.textContent = 'Check in'; }
                window.location.assign(destination.href);
                return;
            }
            renderScanError({ message: 'Could not open identity verification. Please scan again.' });
            return;
        }
        if (response.ok && data.success) renderScanSuccess(data);
        else {
            if (localGpsFailed && data?.error_type === 'location_required') {
                const gpsErr = lastStudentGpsError || {};
                let localMsg = 'Getting accurate location failed. Enable high-accuracy GPS, move near a window, and retry.';
                let localType = 'unreliable_gps';
                if (gpsErr.reason === 'permission_denied') {
                    localType = 'location_required';
                    localMsg = 'Location permission is blocked. Allow location access in your browser settings and try again.';
                } else if (gpsErr.reason === 'unstable') {
                    localMsg = 'GPS readings were inconsistent indoors. Hold steady near a window and try again.';
                } else if (Number.isFinite(gpsErr.bestRawAccuracy)) {
                    localMsg = window.GpsSampler?.locationAdvice(gpsErr.bestRawAccuracy) || `GPS signal accuracy is too low (±${Math.round(gpsErr.bestRawAccuracy)}m). Move near a window, enable High Accuracy GPS, and try again.`;
                }
                data = {
                    ...data,
                    error_type: localType,
                    message: localMsg,
                };
            }
            noteLocationRefusal(data);
            renderScanError(data);
        }
    } catch (error) {
        if (!isScanInFlight || thisAttempt !== scanAttemptSerial) return;
        if (overlay) overlay.style.display = 'none';
        renderScanError({ message: 'Network connection failed. Please check your connection and try again.' });
    } finally {
        clearTimeout(scanRequestTimer);
    }
}

function renderScanSuccess(data) {
    weakSignalRoom = null;
    clearAutoCloseTimer();
    const codeBtn = document.getElementById('codeSubmitBtn');
    if (codeBtn) { codeBtn.disabled = false; codeBtn.textContent = 'Check in'; }

    document.getElementById('scannerActiveView').style.display = 'none';
    document.getElementById('scannerCodeView').style.display = 'none';
    document.getElementById('scannerResultView').style.display = 'block';

    const iconBox = document.getElementById('resultStatusIcon');
    const badge = document.getElementById('resultBadge');
    const title = document.getElementById('resultTitle');
    const subtitle = document.getElementById('resultSubtitle');
    const retryBtn = document.getElementById('resultRetryBtn');
    const autoCloseNotice = document.getElementById('resultAutoCloseNotice');
    const detailsBox = document.getElementById('resultDetailsBox');
    if (detailsBox) detailsBox.style.display = 'flex';
    if (retryBtn) retryBtn.style.display = 'none';
    setDoneButton('Done', true);

    if (data.already_clocked_in) {
        iconBox.style.background = 'var(--sf-sky-bg)';
        iconBox.style.border = '1px solid var(--sf-sky-border)';
        iconBox.innerHTML = '<i class="bi bi-info-circle-fill" style="color:var(--sf-sky);"></i>';
        title.textContent = 'Already Recorded';
        subtitle.textContent = data.message || 'Attendance was already recorded for this session.';
        badge.className = 'sf-pill is-sky';
        badge.textContent = data.status || 'Present';
        if (autoCloseNotice) autoCloseNotice.style.display = 'none';
    } else {
        iconBox.style.background = 'var(--sf-emerald-bg)';
        iconBox.style.border = '1px solid var(--sf-emerald-border)';
        iconBox.innerHTML = '<i class="bi bi-check2-circle" style="color:var(--sf-emerald);"></i>';
        title.textContent = 'Attendance Recorded';
        subtitle.textContent = data.message || `Confirmed for ${data.subject || 'your class'}.`;
        badge.className = 'sf-pill ' + ((data.status || 'Present') === 'Present' ? 'is-emerald' : 'is-amber');
        badge.textContent = data.status || 'Present';
        window.sfConfettiBurst?.();
        window.triggerHaptic?.('success');

        if (autoCloseNotice) {
            autoCloseNotice.style.display = 'block';
            let secondsLeft = 3;
            const countEl = document.getElementById('autoCloseCountdown');
            const progressFill = document.getElementById('autoCloseProgressFill');
            if (countEl) countEl.textContent = secondsLeft;
            if (progressFill) progressFill.style.width = '100%';
            autoCloseCountdownInterval = setInterval(() => {
                secondsLeft--;
                if (countEl) countEl.textContent = Math.max(secondsLeft, 0);
                if (progressFill) progressFill.style.width = (Math.max(secondsLeft, 0) / 3 * 100) + '%';
                if (secondsLeft <= 0) clearInterval(autoCloseCountdownInterval);
            }, 1000);
            autoCloseTimer = setTimeout(() => finishScanAndRefresh(), 3200);
        }
    }

    try { sessionStorage.removeItem('sf_presence_none_until'); } catch (_) {}
    window.studentPresenceGuardian?.syncActiveSession(true);
    document.getElementById('resultSubject').textContent = (data.subject || 'Class') + (data.subject_code ? ' (' + data.subject_code + ')' : '');
    document.getElementById('resultInstructor').textContent = data.instructor || 'Teacher';
    document.getElementById('resultSection').textContent = data.section || 'Regular';
    document.getElementById('resultTimestamp').textContent = (data.date || '') + (data.time ? ' · ' + data.time : '');
}

// After a failed try, trying again is the main button; Close is the quiet one.
function setDoneButton(label, isMain) {
    const button = document.getElementById('resultDoneBtn');
    if (!button) return;
    button.textContent = label;
    button.classList.toggle('sf-btn-primary', isMain);
    button.classList.toggle('sf-btn-secondary', !isMain);
}

function renderScanError(data) {
    clearAutoCloseTimer();
    isScanInFlight = false;
    const codeBtn = document.getElementById('codeSubmitBtn');
    if (codeBtn) { codeBtn.disabled = false; codeBtn.textContent = 'Check in'; }

    document.getElementById('scannerActiveView').style.display = 'none';
    document.getElementById('scannerCodeView').style.display = 'none';
    document.getElementById('scannerResultView').style.display = 'block';

    const iconBox = document.getElementById('resultStatusIcon');
    const title = document.getElementById('resultTitle');
    const subtitle = document.getElementById('resultSubtitle');
    const retryBtn = document.getElementById('resultRetryBtn');
    const autoCloseNotice = document.getElementById('resultAutoCloseNotice');
    if (autoCloseNotice) autoCloseNotice.style.display = 'none';

    iconBox.style.background = 'var(--sf-danger-bg)';
    iconBox.style.border = '1px solid var(--sf-danger-border)';
    iconBox.innerHTML = '<i class="bi bi-x-circle-fill" style="color:var(--sf-danger);"></i>';

    const errType = data.error_type || '';
    const errDetail = data.error_detail || '';
    const titleMap = {
        schedule_mismatch: 'Schedule Mismatch',
        device_mismatch: 'Device Not Recognized',
        proxy_device_detected: 'Proxy Attendance Detected',
        session_expired: 'Session Expired',
        session_inactive: 'Session Ended',
        session_closed: 'Session Ended',
        invalid_code: 'Wrong code',
        invalid_token: 'Invalid QR Code',
        location_required: 'Location Required',
        unreliable_gps: 'Weak GPS Signal',
        stale_location: 'Location Reading Expired',
        location_uncertain: 'Location Not Clear Yet',
        location_jump_review: 'Location Verification Needed',
        teacher_location_unavailable: 'Classroom Location Not Set',
        attendance_finalized: 'Attendance Finalized',
        outside_classroom: 'Outside Classroom Range',
        outside_schedule: 'Attendance Closed',
    };
    title.textContent = titleMap[errDetail] || titleMap[errType] || 'Unable to Record Attendance';
    const reason = data.message || 'Please ask your teacher for help and try again.';
    // Say so only when it is certain: a lost connection or a closed record can still have a check-in.
    const notCheckedIn = errType !== '' && ![errType, errDetail].includes('attendance_finalized');
    subtitle.textContent = notCheckedIn ? `You are not checked in yet. ${reason}` : reason;
    document.getElementById('resultDetailsBox').style.display = 'none';
    if (retryBtn) retryBtn.style.display = 'inline-flex';
    setDoneButton('Close', false);
    if (errType === 'outside_classroom') showOutsideRangePopup(data);
    if (errType === 'outside_schedule') window.AttendanceWindow?.refresh();
    window.triggerHaptic?.('error');
}

function showOutsideRangePopup(data) {
    const modal = document.getElementById('outsideRangePopupModal');
    if (!modal) return;
    const rawDist = data.distance ?? data.dist ?? null;
    const rawRadius = data.radius ?? data.limit ?? 25;
    const dist = rawDist !== null && !isNaN(Number(rawDist)) ? Math.round(Number(rawDist)) : null;
    const radius = !isNaN(Number(rawRadius)) ? Math.round(Number(rawRadius)) : 25;
    document.getElementById('outsideRangeDetectedDist').textContent = dist !== null ? (window.GpsSampler?.distanceText(rawDist) ?? dist + ' m') : 'Out of range';
    document.getElementById('outsideRangeAllowedRadius').textContent = radius + ' m';
    if (data.message) document.getElementById('outsideRangeMessage').textContent = data.message;
    modal.style.display = 'flex';
    modal.querySelector('button')?.focus({ preventScroll: true });
    modal.onkeydown = (event) => {
        if (event.key !== 'Escape') return;
        event.stopPropagation();
        closeOutsideRangePopup();
    };
}

function closeOutsideRangePopup() {
    const modal = document.getElementById('outsideRangePopupModal');
    if (modal) modal.style.display = 'none';
}

function retryCurrentScanMode() {
    lastStudentGpsError = null;
    if (!isCheckInOpen()) {
        resetScannerView();
        showScannerClosed(true);
        return;
    }
    if (scannerGpsVerificationEnabled) {
        refreshStudentLocation(true);
    }
    resetScannerView();
    switchScannerMode(currentScannerMode === 'code' ? 'code' : 'scan');
}

function finishScanAndRefresh() {
    clearAutoCloseTimer();
    if (window.location.pathname.includes('/mobile/scan')) {
        closeStudentScanner(false);
        window.location.href = '{{ route("student.calendar") }}#attendance-records';
    } else {
        closeStudentScanner();
        window.location.reload();
    }
}

window.openStudentScanner = openStudentScanner;
window.closeStudentScanner = closeStudentScanner;
window.switchScannerMode = switchScannerMode;
window.submitDirectCode = submitDirectCode;
window.resetScannerView = resetScannerView;
window.retryCurrentScanMode = retryCurrentScanMode;
window.finishScanAndRefresh = finishScanAndRefresh;

document.addEventListener('DOMContentLoaded', () => {
    // Wire 6-box OTP PIN inputs (supports OS SMS/keyboard multi-digit autofill)
    const pinBoxes = Array.from(document.querySelectorAll('.sf-otp-box'));
    pinBoxes.forEach((box, idx) => {
        box.addEventListener('input', () => {
            const val = box.value.replace(/[^0-9A-Za-z]/g, '').toUpperCase();
            if (val.length > 1) {
                for (let offset = 0; offset < val.length && (idx + offset) < pinBoxes.length; offset++) {
                    pinBoxes[idx + offset].value = val[offset];
                }
                syncBackingFromPinBoxes();
                const nextIdx = Math.min(idx + val.length, pinBoxes.length - 1);
                pinBoxes[nextIdx].focus({ preventScroll: true });
                return;
            }
            box.value = val;
            syncBackingFromPinBoxes();
            if (box.value && idx < pinBoxes.length - 1) pinBoxes[idx + 1].focus({ preventScroll: true });
        });
        box.addEventListener('keydown', (e) => {
            if (e.key === 'Backspace' && !box.value && idx > 0) {
                pinBoxes[idx - 1].focus({ preventScroll: true });
                pinBoxes[idx - 1].value = '';
                syncBackingFromPinBoxes();
            } else if (e.key === 'Enter') {
                e.preventDefault();
                submitDirectCode();
            }
        });
        box.addEventListener('paste', (e) => {
            const pasted = (e.clipboardData || window.clipboardData)?.getData('text') || '';
            if (pasted) {
                e.preventDefault();
                handleCopiedCodeInput(pasted);
            }
        });
    });

    const urlParams = new URLSearchParams(window.location.search);
    if (isDedicatedStudentScannerPage) {
        const mode = urlParams.get('open_code') === '1' ? 'code' : 'scan';
        openStudentScanner(mode, urlParams.get('paste') === '1');
        document.addEventListener('attendance-window', followClassSchedule);
        if (isScannerClosed) window.AttendanceWindow?.refresh();
    }

    function handleModalAction(e) {
        const trigger = e.target.closest('[data-action]');
        if (!trigger) return;
        const action = trigger.getAttribute('data-action');
        if (!action) return;
        e.stopPropagation();
        switch (action) {
            case 'switch-scan': switchScannerMode('scan'); break;
            case 'switch-code': switchScannerMode('code'); break;
            case 'paste-copied-code': pasteCopiedCodeFromClipboard(); break;
            case 'allow-camera': requestCameraAgain(); break;
            case 'allow-location': requestLocationAccess(); break;
            case 'submit-code': submitDirectCode(); break;
            case 'close-scanner': closeStudentScanner(); break;
            case 'toggle-torch': toggleTorch(); break;
            case 'flip-camera':
                currentFacingMode = currentFacingMode === 'environment' ? 'user' : 'environment';
                safeClearScanner().then(() => startHtml5Scanner());
                break;
            case 'result-done': finishScanAndRefresh(); break;
            case 'result-retry': retryCurrentScanMode(); break;
            case 'outside-retry-scan': closeOutsideRangePopup(); retryCurrentScanMode(); break;
            case 'outside-enter-code': closeOutsideRangePopup(); resetScannerView(); switchScannerMode('code'); break;
            case 'close-outside-popup': closeOutsideRangePopup(); break;
        }
    }

    document.getElementById('studentScannerModal')?.addEventListener('click', handleModalAction, true);
    document.getElementById('outsideRangePopupModal')?.addEventListener('click', handleModalAction, true);
    window.addEventListener('pagehide', () => {
        scanAttemptSerial++;
        isScanInFlight = false;
        stopCameraStreamsNow();
        stopContinuousLocationWatch();
    });
    window.addEventListener('pageshow', (event) => {
        if (!event.persisted) return;
        isScanInFlight = false;
        isScannerStarting = false;
        isScannerRunning = false;
        const overlay = document.getElementById('scannerProcessingOverlay');
        if (overlay) overlay.style.display = 'none';
        const codeBtn = document.getElementById('codeSubmitBtn');
        if (codeBtn) { codeBtn.disabled = false; codeBtn.textContent = 'Check in'; }
        const modal = document.getElementById('studentScannerModal');
        const resultView = document.getElementById('scannerResultView');
        const showingResult = resultView && resultView.style.display !== 'none';
        if (modal && modal.style.display !== 'none' && !showingResult && !isScannerClosed) {
            if (scannerGpsVerificationEnabled) {
                stopContinuousLocationWatch();
                startContinuousLocationWatch();
                refreshStudentLocation(true);
            }
            if (currentScannerMode === 'scan') {
                startHtml5Scanner();
            }
        }
    });
    window.addEventListener('beforeunload', () => {
        if (!isNavigatingAwayFromScanner) stopCameraStreamsNow();
    });
});
</script>
