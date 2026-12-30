<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>Authorize This Device | {{ config('app.name') }}</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&family=JetBrains+Mono:wght@500;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.1/font/bootstrap-icons.css" integrity="sha384-4LISF5TTJX/fLmGSxO53rV4miRxdg84mZsxmO8Rx5jGtp/LbrixFETvWa5a6sESd" crossorigin="anonymous">
    <link rel="stylesheet" href="{{ asset('css/device-authorization.css') }}?v={{ filemtime(public_path('css/device-authorization.css')) }}">
    @include('partials.face-camera-capture-script')
</head>
<body class="device-auth-page">
@php
    $guidanceAsset = Vite::asset('resources/js/attendance-face-guidance.js');
    $deviceAuthConfig = [
        'faceVerified' => (bool) $faceVerified,
        'faceReady' => (bool) $faceReady,
        'methods' => $methods,
        'faceGuidanceUrl' => $guidanceAsset,
        'routes' => [
            'faceOptions' => route('device.auth.face.options'),
            'faceChunk' => route('device.auth.face.chunk'),
            'faceVerify' => route('device.auth.face.verify'),
            'otpSend' => route('device.auth.otp.send'),
            'otpVerify' => route('device.auth.otp.verify'),
            'recoveryVerify' => route('device.auth.recovery.verify'),
            'complete' => route('device.auth.complete'),
        ],
    ];
@endphp

<div class="da-shell" id="deviceAuthApp" data-config='@json($deviceAuthConfig)'>
    <header class="da-topbar">
        <a href="{{ route('login') }}" class="da-brand">
            <img src="{{ asset('images/logo-288.webp') }}" alt="School logo">
            <span>{{ config('app.name') }}</span>
        </a>
        <form method="POST" action="{{ route('device.auth.cancel') }}">
            @csrf
            <button type="submit" class="da-cancel-link">
                <i class="bi bi-x-lg" aria-hidden="true"></i> Cancel
            </button>
        </form>
    </header>

    <main class="da-card">
        <ol class="da-stepper" aria-label="Device authorization steps">
            <li id="daStep1" class="{{ $faceVerified ? 'is-done' : 'is-active' }}"><span>1</span>Notice</li>
            <li id="daStep2" class="{{ $faceVerified ? 'is-done' : '' }}"><span>2</span>Face check</li>
            <li id="daStep3" class="{{ $faceVerified ? 'is-active' : '' }}"><span>3</span>{{ $codeRequired ? 'Verify code' : 'Dashboard' }}</li>
        </ol>

        <div class="da-account-pill">
            <i class="bi bi-person-check" aria-hidden="true"></i>
            <span>Signing in as <strong>{{ $accountName }}</strong>@if($accountIdentifier) ({{ $accountIdentifier }})@endif</span>
        </div>

        {{-- SCREEN 1: Device Authorization Required --}}
        <section id="daScreenIntro" @if($faceVerified) hidden @endif>
            <div class="da-badge da-badge--warn">
                <i class="bi bi-shield-exclamation" aria-hidden="true"></i> Temporary Device Detected
            </div>
            <h1 class="da-title">Authorize This Device</h1>
            <p class="da-desc">
                This device is not registered under your account. Verify your identity to securely access your account using this device.
            </p>
            <div class="da-info-box">
                <div class="da-info-item">
                    <i class="bi bi-person-bounding-box" aria-hidden="true"></i>
                    <span><strong>{{ $codeRequired ? 'Step 1 — ' : '' }}Mandatory Live Face Verification:</strong> Confirm your identity against your registered facial profile.{{ $codeRequired ? '' : ' Your dashboard opens when it passes.' }}</span>
                </div>
                @if($codeRequired)
                <div class="da-info-item">
                    <i class="bi bi-key" aria-hidden="true"></i>
                    <span><strong>Step 2 — One Additional Verification Method:</strong> Choose SMS OTP, Email OTP, or a single-use Recovery Code belonging to your account.</span>
                </div>
                @endif
                <div class="da-info-item">
                    <i class="bi bi-clock-history" aria-hidden="true"></i>
                    <span><strong>Temporary Access Only:</strong> This borrowed device will not be saved to your account, Remember me stays off, and the device owner’s registration remains unchanged.</span>
                </div>
            </div>
            <div class="da-actions">
                <button type="button" id="daContinueFaceBtn" class="da-btn da-btn-primary">
                    <i class="bi bi-camera" aria-hidden="true"></i> Continue to Face Verification
                </button>
            </div>
        </section>

        {{-- SCREEN 2: Live Face Verification --}}
        <section id="daScreenFace" hidden>
            <h1 class="da-title">Verify Your Identity</h1>
            <p class="da-desc">Look at the camera to verify your identity.</p>

            <div id="daFaceAlert" class="da-alert da-alert--err" role="alert" hidden></div>

            <div class="da-progress-row">
                <span id="daFaceProgressLabel">0/5 samples captured</span>
                <span id="daFaceLivenessStatus" role="status">Starting camera…</span>
            </div>
            <div class="da-progress-track">
                <div class="da-progress-fill" id="daFaceProgressFill"></div>
            </div>

            <div class="da-camera-box" id="deviceAuthCameraBox">
                {{-- The empty poster hides Android's grey play icon while the camera is off. --}}
                <video id="deviceAuthVideo" poster="data:image/gif;base64,R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7" autoplay playsinline muted aria-label="Live face verification camera"></video>
                <canvas id="deviceAuthCanvas" style="display:none;"></canvas>
                <div class="da-oval-guide" id="deviceAuthOvalGuide" data-state="invalid" aria-hidden="true"></div>
                <div class="da-camera-pill">
                    <span class="da-status-dot" id="daCameraStatusDot" data-state="adjust" aria-hidden="true"></span>
                    <span id="daCameraStatusText" aria-live="polite" aria-atomic="true">Show your face to the camera.</span>
                </div>
            </div>
            @include('partials.camera-light-controls', ['cameraLightId' => 'deviceAuthLight'])

            <div class="da-actions">
                <button type="button" id="daRetryFaceBtn" class="da-btn da-btn-primary" hidden>
                    <i class="bi bi-arrow-clockwise" aria-hidden="true"></i> Try Face Verification Again
                </button>
            </div>
            <p class="da-desc" style="margin:12px 0 0;font-size:0.78rem;">
                Camera unavailable or unable to verify? Return to your registered personal device or ask your instructor for manual attendance assistance.
            </p>
        </section>

        {{-- SCREEN 3: Additional Verification Selection --}}
        <section id="daScreenMethods" @unless($faceVerified) hidden @endunless>
            <div class="da-badge da-badge--ok">
                <i class="bi bi-check-circle-fill" aria-hidden="true"></i> Face Verification Successful
            </div>
            <h1 class="da-title">Additional Security Verification</h1>
            <p class="da-desc">
                Your face has been successfully verified. Choose one additional method to authorize this device.
            </p>

            <div id="daMethodAlert" class="da-alert da-alert--ok" role="status" hidden></div>

            <div class="da-method-list">
                <button type="button" class="da-method-card" id="daSelectSmsBtn">
                    <span class="da-method-icon"><i class="bi bi-chat-dots" aria-hidden="true"></i></span>
                    <span>
                        <div class="da-method-name">SMS Verification</div>
                        <div class="da-method-sub" id="daSmsMethodSub">Send a 6-digit code to your registered mobile number.</div>
                    </span>
                    <span class="da-method-tag">OTP</span>
                </button>

                <button type="button" class="da-method-card" id="daSelectEmailBtn">
                    <span class="da-method-icon"><i class="bi bi-envelope-check" aria-hidden="true"></i></span>
                    <span>
                        <div class="da-method-name">Email Verification</div>
                        <div class="da-method-sub" id="daEmailMethodSub">Send a 6-digit code to your registered email address.</div>
                    </span>
                    <span class="da-method-tag">OTP</span>
                </button>

                <button type="button" class="da-method-card" id="daSelectRecoveryBtn">
                    <span class="da-method-icon"><i class="bi bi-key-fill" aria-hidden="true"></i></span>
                    <span>
                        <div class="da-method-name">Security / Recovery Code</div>
                        <div class="da-method-sub" id="daRecoveryMethodSub">Enter one of your single-use account recovery codes.</div>
                    </span>
                    <span class="da-method-tag">Offline</span>
                </button>
            </div>
        </section>

        {{-- SCREEN 4A: SMS / Email OTP Entry --}}
        <section id="daScreenOtp" hidden>
            <h1 class="da-title" id="daOtpHeading">Verify Your Code</h1>
            <p class="da-desc" id="daOtpSubtitle"></p>

            <div id="daOtpAlert" class="da-alert" role="status" hidden></div>

            <div class="da-actions" style="margin-bottom:14px;">
                <button type="button" id="daOtpSendBtn" class="da-btn da-btn-primary">
                    <i class="bi bi-send" aria-hidden="true"></i> Send Verification Code
                </button>
            </div>

            <div id="daOtpVerifySection" hidden>
                <label for="daOtpInput" style="display:block;font-size:0.8rem;font-weight:700;margin-bottom:6px;color:#e6d5d4;">
                    6-Digit Verification Code
                </label>
                <input type="text" id="daOtpInput" class="da-otp-input" inputmode="numeric" pattern="[0-9]{6}" maxlength="6" autocomplete="one-time-code" placeholder="000000">
                <div class="da-timer-row">
                    <span id="daOtpExpiryText" class="da-meta-strong"></span>
                    <span id="daOtpCooldownText"></span>
                </div>
                <div class="da-actions">
                    <button type="button" id="daOtpVerifyBtn" class="da-btn da-btn-primary">
                        <i class="bi bi-shield-check" aria-hidden="true"></i> Verify Code
                    </button>
                    <button type="button" id="daOtpResendBtn" class="da-btn da-btn-secondary" disabled>
                        Resend Code
                    </button>
                </div>
            </div>

            <div class="da-actions" style="margin-top:10px;">
                <button type="button" class="da-btn da-btn-secondary" data-da-back-methods>
                    <i class="bi bi-arrow-left" aria-hidden="true"></i> Change Verification Method
                </button>
            </div>
        </section>

        {{-- SCREEN 4B: Recovery Code Entry --}}
        <section id="daScreenRecovery" hidden>
            <h1 class="da-title">Use Your Recovery Code</h1>
            <p class="da-desc">Enter one of the recovery codes you previously generated for your account.</p>

            <div id="daRecoveryAlert" class="da-alert" role="status" hidden></div>

            <label for="daRecoveryInput" style="display:block;font-size:0.8rem;font-weight:700;margin-bottom:6px;color:#e6d5d4;">
                Single-Use Recovery Code
            </label>
            <input type="text" id="daRecoveryInput" class="da-otp-input da-otp-input--recovery" maxlength="20" autocomplete="off" autocapitalize="characters" spellcheck="false" placeholder="XXXX-XXXX">

            <div class="da-actions">
                <button type="button" id="daRecoveryVerifyBtn" class="da-btn da-btn-primary">
                    <i class="bi bi-key" aria-hidden="true"></i> Verify Recovery Code
                </button>
                <button type="button" class="da-btn da-btn-secondary" data-da-back-methods>
                    <i class="bi bi-arrow-left" aria-hidden="true"></i> Change Verification Method
                </button>
            </div>
        </section>
    </main>
</div>

<script @cspNonce src="{{ asset('js/device-authorization.js') }}?v={{ filemtime(public_path('js/device-authorization.js')) }}" defer></script>
</body>
</html>
