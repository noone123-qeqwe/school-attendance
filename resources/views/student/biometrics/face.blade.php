@extends('layouts.biometric-flow')

@section('title', 'Face registration')
@section('pageClass', 'face-registration-page')

@section('content')
@include('partials.biometric-reauth')
<section class="biometric-flow-card bio-face-studio-grid" id="cameraFaceEnrollment"
    data-challenge-url="{{ route('profile.face.start') }}" data-approved="{{ !empty($hasFaceConsent) ? '1' : '0' }}"
    data-replace="{{ $hasCameraFaceEnrollment ? '1' : '0' }}" data-enrollment-url="{{ route('profile.face.enroll') }}"
    @if($faceEnrollmentAvailable) data-guidance-url="{{ Vite::asset('resources/js/attendance-face-guidance.js') }}" @endif
    aria-labelledby="faceHeading" data-phase="idle">
    <div class="bio-visual">
        <div class="face-camera-stage" id="cameraFaceStage">
            <div class="face-camera-placeholder bio-illustration" aria-hidden="true">
                <img src="{{ asset('images/registration-face.svg') }}" alt="" width="856" height="856" fetchpriority="high">
            </div>
            @if($faceEnrollmentAvailable)
                <div id="cameraFacePreviewWrap" class="biometric-camera-preview" style="display:none">
                    <video id="cameraFaceVideo" autoplay muted playsinline aria-label="Live camera preview"></video>
                    <div class="biometric-face-guide" id="cameraFaceGuide" aria-hidden="true">
                        <span>Center your face</span>
                        <span class="face-guide-stability"><span></span></span>
                    </div>
                    <canvas id="cameraFaceCanvas" style="display:none"></canvas>
                </div>
            @endif
            <div class="bio-viewfinder-corner" aria-hidden="true"></div>
            <span class="bio-state-pill" id="cameraState">
                <i class="bi bi-camera-video-off" aria-hidden="true"></i>
                <span>Camera off</span>
            </span>
        </div>
        @if($faceEnrollmentAvailable)
            <ol class="bio-steps face-pose-progress" aria-label="Registration progress">
                <li data-face-step aria-current="step"><span>1</span>Scan</li>
                <li data-face-step><span>2</span>Review</li>
                <li data-face-step><span>3</span>Save</li>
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
                        <span>Photo unavailable</span>
                    </div>
                @else
                    <div class="bio-enrollment-photo-empty">
                        <i class="bi bi-person-bounding-box" aria-hidden="true"></i>
                        <span>No face photo</span>
                    </div>
                @endif
            </div>
            <div class="bio-enrollment-meta">
                <span class="bio-enrollment-status {{ $hasCameraFaceEnrollment ? 'is-enrolled' : 'is-empty' }}">
                    <i class="bi {{ $hasCameraFaceEnrollment ? 'bi-check-circle-fill' : 'bi-dash-circle' }}" aria-hidden="true"></i>
                    {{ $hasCameraFaceEnrollment ? 'Enrolled' : 'Not Enrolled' }}
                </span>
                @if($hasCameraFaceEnrollment)
                    <div class="bio-enrollment-date-label">Enrollment date</div>
                    @if($faceEnrollmentRecord?->updated_at)
                        <time class="bio-enrollment-date" datetime="{{ $faceEnrollmentRecord->updated_at->toIso8601String() }}">{{ $faceEnrollmentRecord->updated_at->format('F j, Y') }}</time>
                    @else
                        <span class="bio-enrollment-date">Date unavailable</span>
                    @endif
                @else
                    <div class="bio-enrollment-date-label">Face sign-in is optional</div>
                @endif
            </div>
        </section>
        @if($faceEnrollmentAvailable)
            <div class="bio-prep">
                <p class="bio-intro">Look straight at the camera. We’ll capture three clear samples automatically.</p>
                <ul class="bio-tips">
                    <li><i class="bi bi-sun" aria-hidden="true"></i>Face a light source to avoid shadows.</li>
                    <li><i class="bi bi-person-bounding-box" aria-hidden="true"></i>Keep both eyes visible and hold still.</li>
                </ul>
                @if($hasCameraFaceEnrollment)
                    <p class="bio-notice">Your current face stays registered until a new scan passes all checks.</p>
                @endif
            </div>
            <p id="cameraFacePoseInstruction" tabindex="-1" aria-live="polite" class="bio-intro"></p>
            <p id="cameraFaceStatus" class="biometric-flow-status" role="status"></p>
            @include('partials.camera-light-controls', ['cameraLightId' => 'cameraFaceLight', 'pushAssets' => true])

            <div class="bio-field-group" id="cameraFacePasswordGroup" hidden>
                <label for="cameraFacePassword">Password for {{ auth()->user()->student_number }}</label>
                <div class="bio-input-wrap">
                    <i class="bi bi-lock" aria-hidden="true"></i>
                    <input id="cameraFacePassword" class="bio-text-input" type="password"
                        autocomplete="current-password" maxlength="1024" placeholder="Enter your account password">
                </div>
            </div>
            <div class="bio-consent-card">
                <input type="checkbox" id="cameraFaceConsentCheckbox" value="1" {{ !empty($hasFaceConsent) ? 'checked' : '' }}>
                <label for="cameraFaceConsentCheckbox">
                    @if(empty($hasFaceConsent)) I am an adult and @endif I agree to store one encrypted face photo and template for sign-in, liveness and attendance checks.
                    @if(empty($hasFaceConsent)) Minors need guardian consent recorded by the school. @endif
                    You can ask your teacher to record attendance instead.
                </label>
            </div>
            <div class="biometric-flow-actions">
                <button type="button" id="cameraFaceStartBtn" class="flow-button flow-primary" disabled>
                    <i class="bi bi-camera" aria-hidden="true"></i> Start face scan
                </button>
                <button type="button" id="cameraFaceSaveBtn" hidden class="flow-button flow-primary">{{ $hasCameraFaceEnrollment ? 'Replace saved face' : 'Register face' }}</button>
                <button type="button" id="cameraFaceRetakeBtn" hidden class="flow-button">
                    <i class="bi bi-arrow-counterclockwise" aria-hidden="true"></i> Retake
                </button>
                <button type="button" id="cameraFaceCancelBtn" hidden class="flow-button">Cancel capture</button>
                <a id="cameraFaceDone" class="flow-button flow-primary" href="{{ route('settings') }}#tab-biometrics" hidden>
                    <i class="bi bi-check-lg" aria-hidden="true"></i> Done
                </a>
            </div>
            <p class="bio-privacy-note"><i class="bi bi-lock" aria-hidden="true"></i><span>Samples stay here until you save. Your registered face is private. <a href="{{ route('privacy') }}" target="_blank" rel="noopener">Privacy Notice</a></span></p>
        @else
            <p id="cameraFaceUnavailableNotice" class="bio-intro" role="status">Face registration is currently unavailable. Contact your administrator for help.</p>
            <a href="{{ route('settings.biometrics.fingerprint') }}" class="flow-button flow-primary"><i class="bi bi-fingerprint" aria-hidden="true"></i> Try fingerprint setup</a>
        @endif
    </div>
</section>
@if(!empty($hasCameraFaceEnrollment) || !empty($hasFaceConsent))
    <form method="POST" action="{{ route('student.face-attendance-consent.withdraw') }}" class="bio-withdraw-form" id="bioWithdrawConsentForm" data-biometric-reauth="withdraw consent and delete your face profile" data-biometric-reauth-scope="student.face-attendance-consent.withdraw">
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
