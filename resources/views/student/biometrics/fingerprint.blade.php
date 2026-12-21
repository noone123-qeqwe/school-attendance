@extends('layouts.biometric-flow')

@section('title', 'Device biometric registration')
@section('pageClass', 'fingerprint-registration-page')

@section('content')
@include('partials.biometric-reauth')
<section class="biometric-flow-card" id="bioDeviceSetup" aria-label="Register this device">
    <div class="bio-visual">
        <div class="bio-sensor-stage" id="bioCapabilityStage" data-state="checking">
            <div class="bio-sensor-pad bio-illustration" id="bioSensorPad" aria-hidden="true">
                <img src="{{ asset('images/registration-fingerprint.webp') }}" alt="" width="856" height="856" fetchpriority="high">
            </div>
            <div class="bio-viewfinder-corner" aria-hidden="true"></div>
            <span class="bio-state-pill" id="bioStatePill" data-tone="info" role="status">
                <span class="biometric-spinner" id="bioCapabilitySpinner" aria-hidden="true"></span>
                <span id="bioStatePillText">Checking device…</span>
            </span>
        </div>
        <ol class="bio-steps bio-registration-steps" aria-label="Registration steps">
            <li data-bio-step="1" aria-current="step"><span>1</span>Setup</li>
            <li data-bio-step="2"><span>2</span>Verify</li>
            <li data-bio-step="3"><span>3</span>Save</li>
        </ol>
    </div>
    <div class="bio-panel">
        <div id="bioIdleView">
            <h1 id="bioRegistrationHeading">@yield('title')</h1>
            <p class="bio-intro" id="bioCapabilityDesc">Checking how this device can verify you for sign-in and attendance.</p>
            <div id="bioUnsupportedPanel" hidden>
                <div class="bio-notice" id="deviceUnavailableStatus" role="status"></div>
                <div class="biometric-flow-actions">
                    <button type="button" id="bioOpenSystemEnrollment" class="flow-button flow-primary" hidden><i class="bi bi-shield-lock" aria-hidden="true"></i> Set up device biometrics</button>
                    <button type="button" id="bioCheckAgain" class="flow-button flow-primary"><i class="bi bi-arrow-clockwise" aria-hidden="true"></i> Check again</button>
                    <a href="{{ route('settings.biometrics.face') }}" class="flow-button">
                        <i class="bi bi-person-bounding-box" aria-hidden="true"></i> Set up Face Verification
                    </a>
                </div>
            </div>
            <div id="bioRegistrationControls">
                <div class="bio-field-group">
                    <label for="bioDeviceNameInput">Device name <span>Optional</span></label>
                    <div class="bio-input-wrap">
                        <i class="bi bi-phone" id="bioDeviceIcon" aria-hidden="true"></i>
                        <input type="text" id="bioDeviceNameInput" class="bio-text-input" maxlength="80" autocomplete="off" placeholder="My phone or laptop">
                    </div>
                </div>
                <div class="bio-consent-card">
                    <input type="checkbox" id="bioConsentCheckbox">
                    <label for="bioConsentCheckbox">I agree to link this device to {{ auth()->user()->student_number }} for sign-in and attendance. Anyone authorized by this device can unlock its key.</label>
                </div>
                <button type="button" id="startBioBtn" class="flow-button flow-primary" aria-describedby="deviceBiometricStatus" disabled>
                    <i class="bi bi-shield-lock" id="startBioBtnIcon" aria-hidden="true"></i>
                    <span id="startBioBtnText">Register this device</span>
                </button>
                <p id="deviceBiometricStatus" class="sf-sr-only" role="status">Checking device compatibility…</p>
                <p class="bio-privacy-note"><i class="bi bi-lock" aria-hidden="true"></i><span>Your biometric data stays on this device. On web browsers, this registers a WebAuthn Device Passkey (browsers cannot guarantee fingerprint-only verification). On a borrowed phone, use camera face verification or your password instead.</span></p>
            </div>
        </div>
        <div id="bioScanningView" style="display:none" aria-live="polite">
            <div class="bio-prompt-label"><span class="biometric-spinner" aria-hidden="true"></span><span id="bioActiveStateLabel"></span></div>
            <h2 id="fpScanningTitle">Verify on this device</h2>
            <p class="bio-intro" id="fpStatusSub">Follow the prompt on your device.</p>
            <div class="biometric-flow-actions">
                <button type="button" id="confirmBioBtn" class="flow-button flow-primary" hidden>Open device prompt</button>
                <button type="button" id="cancelBioBtn" class="flow-button">Cancel registration</button>
            </div>
        </div>
        <div id="bioSuccessView" style="display:none" role="status">
            <i class="bi bi-check-circle bio-result" aria-hidden="true"></i>
            <h2 id="bioSuccessTitle">Device registered</h2>
            <p class="bio-intro" id="bioSuccessDesc">Use your registered device to sign in. Attendance rules still apply.</p>
            <div class="biometric-flow-actions">
                <a href="{{ route('settings') }}#tab-biometrics" class="flow-button flow-primary">Done</a>
                <button type="button" id="doneBioBtn" class="flow-button">Register another device</button>
            </div>
        </div>
        <div id="bioErrorView" style="display:none" role="alert" data-alert-required>
            <i class="bi bi-exclamation-circle bio-result" aria-hidden="true"></i>
            <h2 id="bioErrorTitle">Registration could not finish</h2>
            <p class="bio-intro" id="bioErrorDesc"></p>
            <div class="biometric-flow-actions">
                <button type="button" id="retryBtn" class="flow-button flow-primary">Try again</button>
                <button type="button" id="backToIdleBtn" class="flow-button"><x-back-arrow /> Back</button>
            </div>
        </div>
    </div>
</section>

<section class="bio-devices" aria-labelledby="registeredDevicesTitle">
    <div class="bio-section-heading">
        <i class="bi bi-pc-display-horizontal" aria-hidden="true"></i>
        <h2 id="registeredDevicesTitle">Registered devices</h2>
        <span id="deviceCountBadge" class="device-count" role="status">Loading…</span>
    </div>
    <p id="deviceActionStatus" class="biometric-flow-status" role="status" hidden></p>
    <div id="deviceList"></div>
</section>
@endsection

@push('scripts')
<script src="{{ asset('js/device-passkey-capabilities.js') }}?v={{ filemtime(public_path('js/device-passkey-capabilities.js')) }}" @cspNonce></script>
<script @cspNonce>
@include('partials.device-biometric-registration-script', ['fingerprintOnly' => true])

initializeDevicePasskeyRegistration();
</script>
@endpush
