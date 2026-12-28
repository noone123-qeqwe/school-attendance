@extends('layouts.biometric-flow')

@section('title', 'Face registration')
@section('pageClass', 'face-registration-page')

@section('biometricStatus')
    <span class="bio-state-pill" id="cameraState" role="status">
        <i class="bi bi-camera-video-off" aria-hidden="true"></i>
        <span>Camera off</span>
    </span>
@endsection

@section('content')
@include('partials.biometric-reauth')
@php
    $bioStatus = $biometricFaceStatus ?? [];
    $activeProvider = $bioStatus['active_provider'] ?? 'local_live';
    $providerConfigured = (bool) ($bioStatus['provider_configured'] ?? true);
@endphp
<section class="biometric-flow-card bio-face-studio-grid" id="cameraFaceEnrollment"
    data-challenge-url="{{ route('profile.face.start') }}"
    data-enrollment-url="{{ route('profile.face.enroll') }}"
    data-enroll-session-url="{{ route('biometrics.face.enroll.session') }}"
    data-enroll-complete-url="{{ route('biometrics.face.enroll.complete') }}"
    data-enroll-status-url="{{ route('biometrics.face.enroll.status') }}"
    data-session-cancel-url="{{ route('biometrics.face.session.cancel') }}"
    data-active-provider="{{ $activeProvider }}"
    data-provider-configured="{{ $providerConfigured ? '1' : '0' }}"
    data-approved="{{ !empty($hasFaceConsent) ? '1' : '0' }}"
    data-replace="{{ $hasCameraFaceEnrollment ? '1' : '0' }}"
    @if($faceEnrollmentAvailable) data-guidance-url="{{ Vite::asset('resources/js/attendance-face-guidance.js') }}" @endif
    aria-labelledby="faceHeading" data-phase="idle">
    <div class="bio-visual">
        <div class="face-camera-stage" id="cameraFaceStage">
            <x-biometric-art method="face" class="face-camera-placeholder bio-illustration" />
            @if($faceEnrollmentAvailable)
                <div id="cameraFacePreviewWrap" class="biometric-camera-preview" style="display:none">
                    <video id="cameraFaceVideo" autoplay muted playsinline aria-label="Live camera preview"></video>
                    <div class="biometric-face-guide" id="cameraFaceGuide" aria-hidden="true">
                        <span>Center your face</span>
                        <svg class="face-guide-ring" viewBox="0 0 200 256" preserveAspectRatio="none" aria-hidden="true">
                            <ellipse class="face-guide-ring-track" cx="100" cy="128" rx="96" ry="124" pathLength="100"></ellipse>
                            <path class="face-guide-ring-fill" d="M100 4a96 124 0 1 1 0 248a96 124 0 1 1 0-248Z" pathLength="100"></path>
                        </svg>
                    </div>
                    <canvas id="cameraFaceCanvas" style="display:none"></canvas>
                </div>
                <div id="cameraFaceLivenessHost" class="bio-liveness-sdk-host" hidden aria-label="Live biometric liveness check"></div>
            @endif
        </div>
        @if($faceEnrollmentAvailable)
            <ol class="bio-steps face-pose-progress" aria-label="Registration progress">
                <li data-face-step aria-current="step"><span>1</span>Scan</li>
                <li data-face-step><span>2</span>Review</li>
                <li data-face-step><span>3</span>Verify &amp; Save</li>
            </ol>
        @endif
    </div>
    <div class="bio-panel">
        <h1 id="faceHeading">@yield('title')</h1>
        <section class="bio-enrollment-summary" aria-label="Face enrollment details">
            <div class="bio-enrollment-photo" data-face-photo-frame>
                @if($hasCameraFaceEnrollment)
                    <img src="{{ route('profile.face.enrollment.photo') }}" alt="Your enrolled face photo" width="88" height="104" data-face-photo>
                    <div class="bio-enrollment-photo-fallback" data-face-photo-fallback hidden>
                        <i class="bi bi-image" aria-hidden="true"></i>
                        <span class="sf-sr-only">Photo unavailable</span>
                    </div>
                @else
                    <div class="bio-enrollment-photo-empty" data-face-photo-empty>
                        <i class="bi bi-person-bounding-box" aria-hidden="true"></i>
                        <span class="sf-sr-only">No face photo</span>
                    </div>
                @endif
            </div>
            <div class="bio-enrollment-meta">
                <span class="bio-enrollment-status {{ $hasCameraFaceEnrollment ? 'is-enrolled' : 'is-empty' }}" id="faceEnrollmentStatusBadge">
                    <i class="bi {{ $hasCameraFaceEnrollment ? 'bi-check-circle-fill' : 'bi-dash-circle' }}" aria-hidden="true"></i>
                    <span>{{ $hasCameraFaceEnrollment ? 'Enrolled' : 'Not Enrolled' }}</span>
                </span>
                @if($hasCameraFaceEnrollment)
                    <span class="sf-sr-only" id="faceEnrollmentDateLabel">Enrollment date</span>
                    @if($faceEnrollmentRecord?->updated_at)
                        <time class="bio-enrollment-date" id="faceEnrollmentDateValue" datetime="{{ $faceEnrollmentRecord->updated_at->toIso8601String() }}">{{ $faceEnrollmentRecord->updated_at->format('F j, Y') }}</time>
                    @else
                        <span class="bio-enrollment-date" id="faceEnrollmentDateValue">Verified</span>
                    @endif
                    @if($faceEnrollmentAvailable)
                        @if($biometricFaceStatus['update_suggested'] ?? false)
                            <p>Recent face checks didn’t match this scan. If your look has changed, scan again below. If those checks weren’t you, change your password.</p>
                        @endif
                        <p>Your current scan stays active until we verify its replacement.</p>
                    @endif
                @else
                    <div class="bio-enrollment-date-label" id="faceEnrollmentDateLabel">Face sign-in is optional</div>
                    <span class="bio-enrollment-date" id="faceEnrollmentDateValue" hidden></span>
                @endif
            </div>
        </section>
        @if($faceEnrollmentAvailable)
            <div class="bio-prep">
                <p class="bio-intro">Look straight at the camera. We’ll take three samples and check that you’re present.</p>
                <ul class="bio-tips">
                    <li><i class="bi bi-sun" aria-hidden="true"></i>Use even lighting without glare.</li>
                    <li><i class="bi bi-person-bounding-box" aria-hidden="true"></i>Keep your eyes, nose and mouth visible.</li>
                    <li><i class="bi bi-shield-check" aria-hidden="true"></i>Use your live camera. Photos won’t work.</li>
                </ul>
            </div>
            <p id="cameraFacePoseInstruction" tabindex="-1" aria-live="polite" class="bio-intro"></p>
            <p id="cameraFaceStatus" class="biometric-flow-status" role="status" aria-live="polite"></p>

            {{-- Accurate 7-stage verification progress (steps complete ONLY after their real operation succeeds) --}}
            <ol class="bio-verify-stages" id="cameraFaceStages" hidden aria-label="Biometric verification stages">
                <li data-stage="init_camera"><span class="bio-stage-dot" aria-hidden="true"></span>Initializing camera</li>
                <li data-stage="detect_face"><span class="bio-stage-dot" aria-hidden="true"></span>Detecting your face</li>
                <li data-stage="check_quality"><span class="bio-stage-dot" aria-hidden="true"></span>Checking image quality</li>
                <li data-stage="capture_live"><span class="bio-stage-dot" aria-hidden="true"></span>Capturing live verification data</li>
                <li data-stage="verify_liveness"><span class="bio-stage-dot" aria-hidden="true"></span>Performing liveness verification</li>
                <li data-stage="compare_face"><span class="bio-stage-dot" aria-hidden="true"></span>Comparing your face</li>
                <li data-stage="save_enrollment"><span class="bio-stage-dot" aria-hidden="true"></span>Saving your biometric registration</li>
            </ol>

            <div class="bio-error-banner" id="cameraFaceErrorBox" role="alert" hidden>
                <div class="bio-error-head">
                    <i class="bi bi-exclamation-circle-fill" aria-hidden="true"></i>
                    <strong id="cameraFaceErrorTitle">Verification could not be completed</strong>
                </div>
                <p id="cameraFaceErrorText"></p>
                <div class="bio-error-meta" id="cameraFaceErrorCode" hidden></div>
            </div>

            <div class="bio-slow-banner" id="cameraFaceSlowBanner" role="status" hidden>
                <i class="bi bi-hourglass-split" aria-hidden="true"></i>
                <span>Verification is taking longer than expected. Hold on, or cancel to start a fresh scan.</span>
            </div>

            @include('partials.camera-light-controls', ['cameraLightId' => 'cameraFaceLight', 'pushAssets' => true])

            <div class="bio-field-group" id="cameraFacePasswordGroup" hidden>
                <label for="cameraFacePassword">Account password</label>
                <div class="bio-input-wrap">
                    <i class="bi bi-lock" aria-hidden="true"></i>
                    <input id="cameraFacePassword" class="bio-text-input" type="password"
                        autocomplete="current-password" maxlength="1024" placeholder="Enter your account password">
                </div>
            </div>
            <div class="bio-consent-card">
                <input type="checkbox" id="cameraFaceConsentCheckbox" value="1" {{ !empty($hasFaceConsent) ? 'checked' : '' }}>
                <label for="cameraFaceConsentCheckbox">
                    @if(auth()->user()->isTeacher())
                        I agree to store an encrypted face reference for optional face sign-in.
                    @else
                        @if(empty($hasFaceConsent)) I am an adult and @endif I agree to store one encrypted face photo and template for sign-in, liveness and attendance checks, and to check that no other account uses my face.
                        @if(empty($hasFaceConsent)) Minors need guardian consent recorded by the school. @endif
                        You can ask your teacher to record attendance instead.
                    @endif
                </label>
            </div>
            <div class="biometric-flow-actions">
                <button type="button" id="cameraFaceStartBtn" class="flow-button flow-primary" disabled>
                    <i class="bi bi-camera" aria-hidden="true"></i> Start face scan
                </button>
                <button type="button" id="cameraFaceSaveBtn" hidden class="flow-button flow-primary">{{ $hasCameraFaceEnrollment ? 'Verify & replace saved face' : 'Register face' }}</button>
                <button type="button" id="cameraFaceRetakeBtn" hidden class="flow-button">
                    <i class="bi bi-arrow-counterclockwise" aria-hidden="true"></i> Retake scan
                </button>
                <button type="button" id="cameraFaceRetryLivenessBtn" hidden class="flow-button flow-primary">
                    <i class="bi bi-arrow-clockwise" aria-hidden="true"></i> Retry liveness check
                </button>
                <button type="button" id="cameraFaceStartOverBtn" hidden class="flow-button">
                    <i class="bi bi-arrow-counterclockwise" aria-hidden="true"></i> Start over
                </button>
                <button type="button" id="cameraFaceCancelBtn" hidden class="flow-button">Cancel capture</button>
                <a id="cameraFaceDone" class="flow-button flow-primary" href="{{ route('settings') }}#tab-biometrics" hidden>
                    <i class="bi bi-check-lg" aria-hidden="true"></i> Done
                </a>
            </div>
            <p class="bio-privacy-note"><i class="bi bi-lock" aria-hidden="true"></i><span>Samples stay on this device until the live check finishes. Your saved face is encrypted. <a href="{{ route('privacy') }}" target="_blank" rel="noopener">Privacy Notice</a></span></p>
        @else
            <p id="cameraFaceUnavailableNotice" class="bio-intro" role="status">Face registration is currently unavailable. Contact your administrator for help.</p>
            <a href="{{ route('settings.biometrics.fingerprint') }}" class="flow-button flow-primary"><i class="bi bi-fingerprint" aria-hidden="true"></i> Try fingerprint setup</a>
        @endif
    </div>
</section>
@if(!empty($hasCameraFaceEnrollment) || !empty($hasFaceConsent))
    <form method="POST" action="{{ route('profile.face.withdraw') }}" class="bio-withdraw-form" id="bioWithdrawConsentForm" data-biometric-reauth="withdraw consent and delete your face profile" data-biometric-reauth-scope="profile.face.withdraw">
        @csrf
        @method('DELETE')
        <button type="submit" class="flow-button flow-danger" id="bioWithdrawConsentBtn">
            <i class="bi bi-trash3" aria-hidden="true"></i> Withdraw consent &amp; delete face profile
        </button>
    </form>
@endif
@endsection

@push('scripts')
@if($faceEnrollmentAvailable)
<script src="{{ asset('js/camera-face-enrollment.js') }}?v={{ filemtime(public_path('js/camera-face-enrollment.js')) }}" @cspNonce defer></script>
@endif
<script @cspNonce>
document.querySelectorAll('[data-face-photo]').forEach(function (photo) {
    function showUnavailablePhoto() {
        photo.hidden = true;
        const fallback = photo.closest('[data-face-photo-frame]')?.querySelector('[data-face-photo-fallback]');
        if (fallback) fallback.hidden = false;
    }
    photo.addEventListener('error', showUnavailablePhoto, { once: true });
    if (photo.complete && photo.naturalWidth === 0) showUnavailablePhoto();
});

document.getElementById('bioWithdrawConsentForm')?.addEventListener('submit', function (e) {
    if (!window.confirm('Withdraw face attendance consent and permanently delete your enrolled face profile?')) {
        e.preventDefault();
        return;
    }
});
</script>
@endpush
