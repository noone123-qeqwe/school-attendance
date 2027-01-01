@extends('layouts.app')
@section('focused-attendance-verification', 'true')
@php
    $qrFaceGuidanceUrl = !empty($hasFaceMethod) ? Vite::asset('resources/js/attendance-face-guidance.js') : null;
@endphp
@push('styles')
<link rel="stylesheet" href="{{ asset('css/qr-verify.css') }}?v={{ filemtime(public_path('css/qr-verify.css')) }}">
@if($qrFaceGuidanceUrl)
<link rel="modulepreload" href="{{ $qrFaceGuidanceUrl }}">
@endif
@endpush
@section('content')
@include('partials.biometric-reauth')
<div class="verify-wrapper">
    <header class="verify-navigation">
        <a href="{{ ($classUrl ?? null) ?: route('mobile.scan') }}"><x-back-arrow /> {{ ($classUrl ?? null) ? 'Back to class' : 'Back to scanner' }}</a>
        <h1>Verify attendance</h1>
    </header>
    <div class="verify-card">

        {{-- Subject info --}}
        <div class="subject-pill">
            <div class="subject-pill-label">Clocking in for</div>
            <div class="subject-pill-name">{{ $subject->name }}</div>
            <div class="subject-pill-meta">
                <i class="bi bi-clock me-1"></i>
                @if($subject->start_time)
                    {{ \Carbon\Carbon::parse($subject->start_time)->format('h:i A') }}
                @endif
                &nbsp;&middot;&nbsp; {{ $subject->code }}
            </div>
        </div>

        {{-- Step indicators --}}
        @php
            $isVerifySetup = isset($status) && $status === 'setup';
        @endphp
        <div class="step-row" aria-label="Verification progress">
            <div class="step-item">
                <div class="sdot done" id="dot1"><i class="bi bi-check2" aria-hidden="true"></i></div>
                <span class="step-caption">Code</span>
            </div>
            <div class="sline {{ $isVerifySetup ? '' : 'done' }}" id="line1"></div>
            <div class="step-item">
                <div class="sdot {{ $isVerifySetup ? 'pending' : 'active' }}" id="dot2">2</div>
                <span class="step-caption">Location</span>
            </div>
            <div class="sline" id="line2"></div>
            <div class="step-item">
                <div class="sdot {{ $isVerifySetup ? 'active' : 'pending' }}" id="dot3">3</div>
                <span class="step-caption">Biometric</span>
            </div>
        </div>

        @if(isset($status) && $status === 'setup')
        <div class="verify-setup-card">
            <div class="verify-setup-icon" aria-hidden="true">
                <i class="bi bi-person-bounding-box"></i>
            </div>
            <div style="font-size:1.12rem;font-weight:800;color:#FAF8F5;margin-bottom:6px;">Biometric Verification Required</div>
            <p style="font-size:0.86rem;color:#D6CCC6;line-height:1.5;margin-bottom:18px;">
                {{ $message ?? 'You must have a registered face profile or device biometric sign-in on this account before clocking in with QR attendance.' }}
            </p>
            <div class="d-flex flex-column gap-2">
                @if(app(\App\Services\FeatureFlagService::class)->enabled('feature.face_verification'))
                <a href="{{ route('settings.biometrics.face') }}" class="btn-verify-face" style="text-decoration:none;">
                    <i class="bi bi-camera" aria-hidden="true"></i> Register Your Face
                </a>
                @endif
                <a href="{{ route('settings.biometrics.fingerprint') }}" class="btn-retry-face" style="text-decoration:none;">
                    <i class="bi bi-fingerprint" aria-hidden="true"></i> Or Register Fingerprint
                </a>
            </div>
            <p class="small mt-3 mb-0" style="color:#baa3ab;">Ask your teacher for help if you can’t use either method.</p>
        </div>
        @endif

        {{-- Face or fingerprint. A way that is not saved yet shows how to set it up. --}}
        @if(!empty($hasFaceMethod) || (!empty($hasFingerprint) && !empty($canSetUpFace)))
        <div class="method-selector" id="methodSelector" role="group" aria-label="How to check in" style="display: none;">
            <button type="button" class="method-btn @if($defaultMethod === 'fingerprint') active @endif" id="btnMethodFp" aria-pressed="{{ $defaultMethod === 'fingerprint' ? 'true' : 'false' }}" onclick="switchMethod('fingerprint')">
                <i class="bi bi-fingerprint" aria-hidden="true"></i> Fingerprint
            </button>
            <button type="button" class="method-btn @if($defaultMethod === 'face') active @endif" id="btnMethodFace" aria-pressed="{{ $defaultMethod === 'face' ? 'true' : 'false' }}" onclick="switchMethod('face')">
                <i class="bi bi-person-bounding-box" aria-hidden="true"></i> Face
            </button>
        </div>
        @endif

        @if(!empty($hasFaceMethod))
        <div id="faceScanArea" style="display: none;">
            <div id="faceAttendanceNotice" class="face-match-disclosure">
                <p class="face-match-note" role="note">
                    <i class="bi bi-camera" aria-hidden="true"></i>
                    <span>Take your time to get in position. When your face is in place, a short countdown starts. You may also be asked to turn your head.</span>
                </p>
                <details class="face-match-details">
                    <summary>How we use your camera</summary>
                    <p>The school server temporarily processes still images to check liveness and compare them with your encrypted face profile. One encrypted check-in photo may be kept for attendance review by your teacher. No video is saved. You can use a registered device or ask your teacher for help instead. <a href="{{ route('privacy') }}">Privacy notice</a></p>
                    <form method="POST" action="{{ route('student.face-attendance-consent.withdraw') }}" id="qrWithdrawConsentForm" data-biometric-reauth="withdraw camera attendance consent and delete your face profile" data-biometric-reauth-scope="student.face-attendance-consent.withdraw">
                        @csrf
                        @method('DELETE')
                        <button type="submit" class="btn-retry-face" id="qrWithdrawConsentBtn">Withdraw camera attendance consent</button>
                    </form>
                </details>
                <button type="button" class="btn-verify-face mt-2" id="btnStartFace" onclick="startFaceScan()">
                    <i class="bi bi-camera" aria-hidden="true"></i> Start camera
                </button>
            </div>
            <div id="faceCapturePanel" hidden>
            <div class="face-capture-summary">
                <label for="faceCaptureProgress" id="faceProgressLabel">0/5 samples captured</label>
                <span id="faceLivenessStatus" role="status">Liveness check pending</span>
            </div>
            <progress id="faceCaptureProgress" value="0" max="5"></progress>
            <p id="facePoseInstruction" aria-live="polite"></p>
            <div class="camera-viewport-card">
                {{-- The empty poster hides Android's grey play icon while the camera is off. --}}
                <video id="faceCameraVideo" poster="data:image/gif;base64,R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7" class="camera-video" autoplay playsinline muted></video>
                <canvas id="faceCaptureCanvas" style="display: none;"></canvas>

                <div class="face-reticle-overlay">
                    <div class="face-oval-guide" id="faceOvalGuide">
                        <div class="face-laser-line" id="faceLaserLine"></div>
                        <div class="face-corner tl"></div>
                        <div class="face-corner tr"></div>
                        <div class="face-corner bl"></div>
                        <div class="face-corner br"></div>
                        <div id="faceSuccessCheck" style="display:none;position:absolute;inset:0;align-items:center;justify-content:center;font-size:3.5rem;color:#10b981;animation:popIn 0.3s ease;">
                            <i class="bi bi-check-circle-fill"></i>
                        </div>
                    </div>
                </div>

                <div class="camera-status-pill" id="cameraStatusPill">
                    <span class="status-dot pulsing" id="cameraStatusDot" aria-hidden="true"></span>
                    <span id="cameraStatusText" aria-live="polite" aria-atomic="true">Show your face to the camera</span>
                </div>
            </div>

            <p id="faceCaptureConfirmation" role="status"></p>
            @include('partials.camera-light-controls', ['cameraLightId' => 'faceMatchLight'])
            </div>
            <div class="d-flex flex-wrap gap-2 mt-2">
                <button type="button" class="btn-retry-face" id="btnCancelFace" onclick="showFaceIntro()" hidden>Close camera</button>
                <button type="button" class="btn-retry-face" id="btnRetryFace" onclick="startFaceScan()" hidden>Try camera again</button>
            </div>
            <p class="v-sub mt-2">Ask your teacher for help if you can’t use the camera.</p>
        </div>
        @endif

        {{-- Dynamic content area --}}
        <div id="vIcon"  class="v-icon" style="background:rgba(96, 165, 250, 0.16); @if(isset($status) && $status === 'setup') display:none; @endif">
            <i class="bi bi-geo-alt-fill" style="color:#60a5fa;"></i>
        </div>
        <div class="v-title" id="vTitle" style="@if(isset($status) && $status === 'setup') display:none; @endif">Checking Location</div>
        <div class="v-sub"   id="vSub" style="@if(isset($status) && $status === 'setup') display:none; @endif">Verifying you are inside the classroom...</div>
        <div class="v-msg"   id="vMsg"></div>

        {{-- Retry fingerprint button (shown only on fp error) --}}
        <button class="retry-btn" id="retryFpBtn" onclick="doFingerprint()">
            <i class="bi bi-fingerprint"></i> Try Fingerprint Again
        </button>

        @if(!empty($canSetUpFace))
        <div id="faceSetupOption" style="display: none; margin-top: 12px;">
            <a href="{{ route('settings.biometrics.face') }}" class="btn-retry-face" style="text-decoration: none;">
                <i class="bi bi-person-bounding-box" aria-hidden="true"></i> Set up face verification
            </a>
            <p class="v-sub" style="margin: 8px 0 0;">Save your face once, then scan the class code again.</p>
        </div>
        @endif

        @if(!empty($hasFaceMethod) && empty($hasFingerprint))
        <div id="fingerprintSetupOption" style="display: none; margin-top: 12px;">
            <a href="{{ route('settings.biometrics.fingerprint') }}" class="btn-retry-face" style="text-decoration: none;">
                <i class="bi bi-fingerprint" aria-hidden="true"></i> Set up fingerprint
            </a>
            <p class="v-sub" style="margin: 8px 0 0;">Save your fingerprint once, then scan the class code again.</p>
        </div>
        @endif

        {{-- Hidden form --}}
        <form id="attendanceForm" action="{{ route('qr.confirm') }}" method="POST" style="display:none;">
            @csrf
            <input type="hidden" name="token" value="{{ $token }}">
            <input type="hidden" name="latitude" id="latInput">
            <input type="hidden" name="longitude" id="lngInput">
            <input type="hidden" name="accuracy" id="accuracyInput">
            <input type="hidden" name="credential" id="credentialInput">
            <input type="hidden" name="device_key" id="deviceKeyInput">
            <input type="hidden" name="device_fingerprint" id="deviceFingerprintInput">
        </form>
    </div>
</div>

<!-- OUTSIDE RANGE ALERT POPUP MODAL -->
<div id="outsideRangePopupModal" class="outside-range-popup-backdrop" style="display: none;" role="dialog" aria-modal="true" aria-labelledby="outsideRangeTitle">
    <div class="outside-range-popup-card">
        <!-- Close icon button -->
        <button type="button" class="outside-range-close-btn" onclick="closeOutsideRangePopup()" aria-label="Close dialog">
            <i class="bi bi-x-lg"></i>
        </button>

        <!-- Animated Warning Icon -->
        <div class="outside-range-icon-pulse">
            <div class="outside-range-icon-inner">
                <i class="bi bi-geo-alt-fill"></i>
            </div>
        </div>

        <!-- Headline & Subtitle -->
        <div class="outside-range-badge">
            <i class="bi bi-shield-exclamation me-1"></i> TOO FAR FROM CLASS
        </div>
        <h3 id="outsideRangeTitle" class="outside-range-headline">You are too far from the room</h3>
        <p id="outsideRangeMessage" class="outside-range-desc">
            Go inside the room and try again.
        </p>

        <!-- Range Metrics Display -->
        <div class="outside-range-metrics-box">
            <div class="outside-range-metric-col detected">
                <div class="metric-label"><i class="bi bi-person-walking me-1"></i> You are</div>
                <div class="metric-val" id="outsideRangeDetectedDist">-- m</div>
                <div class="metric-sub text-danger">from the room</div>
            </div>
            <div class="outside-range-divider"></div>
            <div class="outside-range-metric-col allowed">
                <div class="metric-label"><i class="bi bi-broadcast me-1"></i> The limit is</div>
                <div class="metric-val" id="outsideRangeAllowedRadius">{{ \App\Services\LocationIntegrityService::DEFAULT_SESSION_RADIUS_METERS }} m</div>
                <div class="metric-sub text-warning">from the room</div>
            </div>
        </div>

        <!-- Action Buttons -->
        <div class="outside-range-actions">
            <button type="button" class="outside-range-btn-primary" onclick="retryScanFromOutsidePopup()">
                <i class="bi bi-arrow-repeat me-1"></i> Retry Location Check
            </button>
            <a href="{{ ($classUrl ?? null) ?: route('home') }}" class="outside-range-btn-secondary" style="text-decoration:none;">
                <x-back-arrow /> {{ ($classUrl ?? null) ? 'Back to class' : 'Back to Dashboard' }}
            </a>
            <button type="button" class="outside-range-btn-text" onclick="closeOutsideRangePopup()">
                Dismiss
            </button>
        </div>
    </div>
</div>

@php
    $qrVerifyConfig = [
        'studentNumber' => (string) (Auth::user()->student_number ?? ''),
        'qrToken' => (string) $token,
        'csrfToken' => csrf_token(),
        'classroomLat' => (isset($classroomLat) && $classroomLat !== null) ? (float) $classroomLat : null,
        'classroomLng' => (isset($classroomLng) && $classroomLng !== null) ? (float) $classroomLng : null,
        'radiusMeters' => (isset($radiusMeters) && $radiusMeters !== null) ? (int) $radiusMeters : (int) \App\Models\Setting::get('gps_radius', \App\Services\LocationIntegrityService::DEFAULT_SESSION_RADIUS_METERS),
        'gpsVerificationEnabled' => app(\App\Services\FeatureFlagService::class)->enabled('feature.gps_verification'),
        'faceAdditionalFactor' => $faceAdditionalFactor ?? 'none',
        'hasFaceMethod' => !empty($hasFaceMethod),
        'hasFingerprint' => !empty($hasFingerprint),
        'fingerprintAppOnly' => !empty($fingerprintAppOnly),
        'fingerprintAppOnlyText' => \App\Services\FingerprintCheckIn::APP_ONLY,
        'fingerprintFaceReason' => $fingerprintFaceReason ?? null,
        'activeMethod' => $defaultMethod ?? (!empty($hasFaceMethod) ? 'face' : 'fingerprint'),
        'faceGuidanceUrl' => $qrFaceGuidanceUrl,
        'pageStatus' => $status ?? 'ready',
        'routes' => [
            'verifyComplete' => route('qr.verify.complete'),
            'verifyOptions' => route('qr.verify.options'),
            'verifyFaceChunk' => route('qr.verify.chunk'),
            'fingerprintSetup' => route('settings.biometrics.fingerprint'),
            'scan' => route('mobile.scan'),
        ],
    ];
@endphp
@include('partials.face-camera-capture-script')
<script @cspNonce>
window.__QR_VERIFY_CONFIG__ = @json($qrVerifyConfig);
</script>
<script src="{{ asset('js/device-passkey-capabilities.js') }}?v={{ filemtime(public_path('js/device-passkey-capabilities.js')) }}" @cspNonce></script>
<script src="{{ asset('js/qr-verify.js') }}?v={{ filemtime(public_path('js/qr-verify.js')) }}" @cspNonce></script>
@endsection