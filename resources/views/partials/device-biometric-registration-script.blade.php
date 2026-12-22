@php($isFingerprintOnly = !empty($fingerprintOnly))
let bioAbortController = null;
let passkeySupportCheck = 0;
let lastCapabilityResult = null;

function isConsentSatisfied() {
    const consentBox = document.getElementById('bioConsentCheckbox');
    return consentBox?.checked === true;
}

function syncRegistrationButtonState() {
    const button = document.getElementById('startBioBtn');
    const status = (!lastCapabilityResult?.available && document.getElementById('deviceUnavailableStatus'))
        || document.getElementById(@json($isFingerprintOnly ? 'deviceBiometricStatus' : 'devicePasskeyStatus'));
    if (!button) return;

    const available = Boolean(lastCapabilityResult && lastCapabilityResult.available === true);
    const consentOk = isConsentSatisfied();
    button.disabled = !available || !consentOk || Boolean(bioAbortController);

    if (!status) return;
    if (!lastCapabilityResult) {
        status.hidden = false;
        status.textContent = 'Checking device compatibility…';
        return;
    }

    if (!available) {
        status.hidden = false;
        status.textContent = window.DevicePasskeys?.message(lastCapabilityResult, 'create')
            || 'Fingerprint or face registration is unavailable in this browser.';
        if (lastCapabilityResult.reason === 'update-app') {
            const update = document.createElement('a');
            update.href = '{{ route("pwa.download.apk") }}';
            update.textContent = 'Download the Android update';
            status.append(' ', update);
        }
        return;
    }

    if (!consentOk) {
        status.hidden = false;
        status.textContent = 'Confirm your consent above to enable registration.';
        return;
    }

    status.hidden = false;
    status.textContent = 'Ready. Your device will ask you to confirm with fingerprint or face recognition, or its supported unlock method.';
}

function updateCapabilityPresentation(result) {
    const stage = document.getElementById('bioCapabilityStage');
    const pill = document.getElementById('bioStatePill');
    const pillText = document.getElementById('bioStatePillText');
    const spinner = document.getElementById('bioCapabilitySpinner');
    const pad = document.getElementById('bioSensorPad');
    const padIcon = document.getElementById('bioSensorPadIcon');
    const heroIcon = document.getElementById('bioMethodHeroIcon');
    const capTitle = document.getElementById('bioCapabilityTitle');
    const capDesc = document.getElementById('bioCapabilityDesc');
    const unsupportedPanel = document.getElementById('bioUnsupportedPanel');
    const unsupportedDetail = document.getElementById('bioUnsupportedDetail');
    const controlsWrap = document.getElementById('bioRegistrationControls');
    const btnText = document.getElementById('startBioBtnText');
    const btnIcon = document.getElementById('startBioBtnIcon');
    const nameInput = document.getElementById('bioDeviceNameInput');
    const systemEnrollmentButton = document.getElementById('bioOpenSystemEnrollment');

    if (spinner) spinner.hidden = true;

    const available = Boolean(result && result.available === true);
    const enrollmentRequired = result?.reason === 'enrollment-required';
    if (systemEnrollmentButton) systemEnrollmentButton.hidden = !result?.canOpenEnrollment;

    const deviceIcon = document.getElementById('bioDeviceIcon');
    if (deviceIcon) {
        deviceIcon.className = ['windows', 'macos', 'linux', 'chromeos'].includes(result?.platform?.os)
            ? 'bi bi-laptop' : 'bi bi-phone';
    }
    if (nameInput && !nameInput.value && !nameInput.dataset.edited && result?.defaultDeviceName) {
        nameInput.value = result.defaultDeviceName;
    }

    if (available) {
        if (stage) stage.dataset.state = 'ready';
        if (pill) pill.dataset.tone = 'ready';
        if (pillText) pillText.textContent = 'Device ready';
        if (pad) {
            pad.classList.remove('is-unsupported', 'is-awaiting');
            pad.classList.add('is-ready');
        }
        if (padIcon) padIcon.className = 'bi bi-shield-check';
        if (heroIcon) heroIcon.className = 'bi bi-shield-lock';
        if (capTitle) capTitle.textContent = result.authenticatorLabel || 'Device Passkey Verification ready';
        if (capDesc) capDesc.textContent = stage
            ? (result?.authModality === 'fingerprint_only'
                ? 'Confirm with your dedicated fingerprint sensor to link a hardware-backed security key for sign-in and attendance.'
                : 'Use your device’s screen lock to create a WebAuthn passkey for sign-in and attendance.')
            : result.disclaimer || 'Your device confirms your identity locally. The school stores a protected verification key and device details.';
        if (btnText) btnText.textContent = result?.authModality === 'fingerprint_only' ? 'Register Fingerprint Key' : 'Register Device Passkey';
        if (btnIcon) btnIcon.className = result?.authModality === 'fingerprint_only' ? 'bi bi-fingerprint' : 'bi bi-shield-check';
        if (unsupportedPanel) unsupportedPanel.hidden = true;
        if (controlsWrap) controlsWrap.hidden = false;
    } else {
        if (stage) stage.dataset.state = 'unsupported';
        if (pill) pill.dataset.tone = 'warning';
        if (pillText) pillText.textContent = 'Setup unavailable';
        if (pad) {
            pad.classList.remove('is-ready', 'is-awaiting');
            pad.classList.add('is-unsupported');
        }
        if (padIcon) padIcon.className = 'bi bi-exclamation-triangle';
        if (capTitle) capTitle.textContent = enrollmentRequired ? 'Set up device biometrics' : 'Biometric registration unavailable';
        const reasonMsg = window.DevicePasskeys?.message(result || { reason: 'unsupported' }, 'create')
            || 'This browser cannot register fingerprint or face sign-in on this device.';
        if (capDesc) capDesc.textContent = stage
            ? (enrollmentRequired ? 'Set up biometrics on your device before linking it to your account.'
                : 'You can still sign in with your password or set up face verification for attendance.')
            : reasonMsg;
        if (unsupportedDetail) unsupportedDetail.textContent = reasonMsg;
        if (unsupportedPanel) unsupportedPanel.hidden = false;
        if (controlsWrap) controlsWrap.hidden = true;
    }
}

async function refreshDevicePasskeySupport() {
    const check = ++passkeySupportCheck;
    const result = await (window.DevicePasskeys?.check('create') || { available: false, reason: 'unsupported' });
    if (check === passkeySupportCheck) {
        lastCapabilityResult = result;
        updateCapabilityPresentation(result);
        syncRegistrationButtonState();
    }
    return Boolean(result && result.available === true);
}

function initializeDevicePasskeyRegistration() {
    const start = document.getElementById('startBioBtn');
    if (!start) return;

    start.addEventListener('click', beginDevicePasskeyRegistration);
    document.getElementById('retryBtn')?.addEventListener('click', beginDevicePasskeyRegistration);
    document.getElementById('cancelBioBtn')?.addEventListener('click', cancelBiometricRegistration);
    document.getElementById('doneBioBtn')?.addEventListener('click', cancelBiometricRegistration);
    document.getElementById('backToIdleBtn')?.addEventListener('click', cancelBiometricRegistration);
    document.getElementById('bioConsentCheckbox')?.addEventListener('change', syncRegistrationButtonState);
    document.getElementById('bioDeviceNameInput')?.addEventListener('input', event => { event.target.dataset.edited = 'true'; });
    document.getElementById('bioCheckAgain')?.addEventListener('click', async (event) => {
        const button = event.currentTarget;
        button.disabled = true;
        try {
            if (await refreshDevicePasskeySupport()) document.getElementById('bioDeviceNameInput')?.focus();
        } finally {
            button.disabled = false;
        }
    });
    document.getElementById('bioOpenSystemEnrollment')?.addEventListener('click', async (event) => {
        const button = event.currentTarget;
        button.disabled = true;
        const opened = await window.DevicePasskeys?.openNativeBiometricEnrollmentSettings?.();
        const status = document.getElementById('deviceUnavailableStatus');
        if (status && lastCapabilityResult?.canOpenEnrollment) {
            status.textContent = opened
                ? 'Complete biometric setup in Android Settings, then return here and check again.'
                : 'Android could not open biometric setup. Open your device’s security settings, set up biometrics, then check again.';
        }
        button.disabled = false;
    });

    window.addEventListener('pagehide', cancelBiometricRegistration);
    document.addEventListener('visibilitychange', () => {
        if (!document.hidden && !bioAbortController && lastCapabilityResult?.canOpenEnrollment) refreshDevicePasskeySupport();
    });
    window.addEventListener('focus', () => {
        if (!bioAbortController) refreshDevicePasskeySupport();
    });

    refreshDevicePasskeySupport();
    loadDevices();
}

function setBioRegistrationStage(stage) {
    document.querySelectorAll('[data-bio-step]').forEach(step => {
        const stepNumber = Number(step.dataset.bioStep);
        if (stepNumber < stage) step.dataset.complete = 'true';
        else delete step.dataset.complete;
        if (stepNumber === stage) step.setAttribute('aria-current', 'step');
        else step.removeAttribute('aria-current');
    });
}

function focusBiometricHeading(element) {
    if (!element) return;
    element.setAttribute('tabindex', '-1');
    element.focus({ preventScroll: true });
}

function showRegistrationView(id) {
    const setup = document.getElementById('bioDeviceSetup');
    if (setup) setup.dataset.view = id;
    ['bioIdleView', 'bioScanningView', 'bioSuccessView', 'bioErrorView'].forEach(view => {
        const element = document.getElementById(view);
        if (element) element.style.display = view === id ? 'block' : 'none';
    });
}

function showDeviceActionStatus(message, isError = false) {
    const el = document.getElementById('deviceActionStatus');
    if (!el) return;
    if (!message) {
        el.hidden = true;
        el.textContent = '';
        return;
    }
    el.hidden = false;
    el.textContent = message;
    el.style.color = isError ? '#ffb3bc' : '#6ee7b7';
}

function cancelBiometricRegistration() {
    bioAbortController?.abort();
    bioAbortController = null;
    const consent = document.getElementById('bioConsentCheckbox');
    if (consent) consent.checked = false;
    const confirmBtn = document.getElementById('confirmBioBtn');
    if (confirmBtn) confirmBtn.hidden = true;
    showRegistrationView('bioIdleView');
    setBioRegistrationStage(1);
    syncRegistrationButtonState();
    if (document.visibilityState !== 'hidden') {
        document.getElementById('startBioBtn')?.focus({ preventScroll: true });
    }
}

async function loadDevices() {
    const list = document.getElementById('deviceList');
    const badge = document.getElementById('deviceCountBadge');
    if (!list) return;
    list.setAttribute('aria-busy', 'true');
    list.innerHTML = '';

    const loadingState = document.createElement('div');
    loadingState.className = 'device-list-loading bio-device-loading';
    loadingState.setAttribute('role', 'status');
    const loadingIcon = document.createElement('span');
    loadingIcon.className = 'biometric-spinner';
    loadingIcon.setAttribute('aria-hidden', 'true');
    const loadingText = document.createElement('span');
    loadingText.textContent = 'Checking your registered devices…';
    loadingState.appendChild(loadingIcon);
    loadingState.appendChild(loadingText);
    list.appendChild(loadingState);

    try {
        const res = await fetch('{{ route("webauthn.devices") }}', {
            credentials: 'same-origin',
            headers: { 'Accept': 'application/json' }
        });
        if (!res.ok) throw new Error('Device list request failed.');
        const devices = await res.json();
        if (!Array.isArray(devices)) throw new Error('Device list response was invalid.');
        list.innerHTML = '';
        list.removeAttribute('aria-busy');

        if (devices.length > 0) {
            if (badge) {
                badge.textContent = `${devices.length} active`;
                badge.classList.remove('is-error');
                badge.classList.add('is-active');
            }

            if (!document.getElementById('bioDeviceSetup')) {
                const activeSummary = document.createElement('div');
                activeSummary.className = 'bio-device-banner is-active';
                activeSummary.innerHTML = `
                    <i class="bi bi-check-circle-fill" aria-hidden="true" style="font-size:1.15rem;"></i>
                    <div>WebAuthn device verification is <strong>active</strong> on your account.</div>`;
                list.appendChild(activeSummary);
            }

            devices.forEach(d => {
                const div = document.createElement('div');
                div.className = 'device-item-card';
                const registeredAt = d.registered_at || d.created_at;
                const createdStr = registeredAt
                    ? new Date(registeredAt).toLocaleDateString(undefined, { month: 'short', day: 'numeric', year: 'numeric' })
                    : 'Registered';
                const lastUsedStr = d.last_used_at
                    ? 'Last used ' + new Date(d.last_used_at).toLocaleDateString(undefined, { month: 'short', day: 'numeric', year: 'numeric' })
                    : 'Not used yet';

                div.innerHTML = `
                    <div class="device-item-left">
                        <div class="device-item-icon">
                            <i class="bi ${d.auth_modality === 'fingerprint_only' ? 'bi-fingerprint' : 'bi-shield-lock'}" aria-hidden="true"></i>
                        </div>
                        <div class="device-item-info">
                            <div class="device-item-name" style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
                                <span data-device-name></span>
                            </div>
                            <div class="device-item-meta">
                                <span class="device-meta-verified"><i class="bi bi-shield-check me-1" aria-hidden="true"></i><span data-device-meta></span></span>
                                <span class="device-meta-dot" aria-hidden="true">•</span>
                                <span class="device-meta-date">Added ${createdStr} · ${lastUsedStr}</span>
                            </div>
                        </div>
                    </div>
                    <div class="device-item-actions" style="display:flex;gap:6px;flex-wrap:wrap">
                        <button class="device-remove-btn" type="button" data-rename-device>Rename</button>
                        <button class="device-remove-btn" type="button" title="Remove biometric sign-in">
                            <i class="bi bi-trash3 me-1" aria-hidden="true"></i>Remove
                        </button>
                    </div>`;
                const rawName = (d.name || d.device_name || '').trim();
                const displayName = @if($isFingerprintOnly) (rawName && rawName.toLowerCase() !== 'device passkey') ? rawName : 'Registered device' @else rawName || 'Registered device' @endif;
                div.querySelector('[data-device-name]').textContent = displayName;
                const attachmentLabel = d.auth_modality === 'fingerprint_only'
                    ? 'Fingerprint Verification'
                    : (d.authenticator_attachment === 'cross-platform' ? 'Security key' : 'Device Passkey Verification');
                div.querySelector('[data-device-meta]').textContent = d.user_agent_summary && d.user_agent_summary !== displayName
                    ? `${attachmentLabel} · ${d.user_agent_summary}`
                    : attachmentLabel;
                const renameButton = div.querySelector('[data-rename-device]');
                renameButton.setAttribute('aria-label', 'Rename ' + displayName);
                renameButton.addEventListener('click', () => renameRegisteredDevice(d.credential_id, displayName));
                const removeButton = div.querySelector('.device-remove-btn[title]');
                removeButton.setAttribute('aria-label', 'Remove ' + displayName);
                removeButton.addEventListener('click', () => removeDevice(d.credential_id, removeButton));
                list.appendChild(div);
            });
        } else {
            if (badge) {
                badge.textContent = '';
                badge.classList.remove('is-active', 'is-error');
            }
            const emptyDiv = document.createElement('div');
            emptyDiv.id = 'noDevices';
            emptyDiv.className = 'bio-device-empty';
            emptyDiv.textContent = 'No devices registered yet.';
            list.appendChild(emptyDiv);
        }
    } catch (e) {
        console.error('Failed to load biometric devices', e);
        list.innerHTML = '';
        list.removeAttribute('aria-busy');
        if (badge) {
            badge.textContent = 'Could not load devices';
            badge.classList.remove('is-active');
            badge.classList.add('is-error');
        }
        const errorState = document.createElement('div');
        errorState.className = 'device-list-error bio-device-error';
        errorState.setAttribute('role', 'alert');
        const errorText = document.createElement('span');
        errorText.textContent = 'We couldn’t load your registered devices. Check your connection and try again.';
        const retryButton = document.createElement('button');
        retryButton.type = 'button';
        retryButton.className = 'device-load-retry flow-button';
        retryButton.innerHTML = '<i class="bi bi-arrow-repeat" aria-hidden="true"></i> Try again';
        retryButton.addEventListener('click', function () {
            retryButton.disabled = true;
            retryButton.textContent = 'Checking again…';
            return loadDevices();
        });
        errorState.appendChild(errorText);
        errorState.appendChild(retryButton);
        list.appendChild(errorState);
    }
}

function requestCredentialAuthorization(scope, action) {
    return window.requestBiometricAuthorization(action, scope);
}

async function renameRegisteredDevice(credentialId, currentName) {
    const name = window.prompt('Enter a name for this passkey', currentName)?.trim();
    if (!name || name === currentName) return;
    if (name.length > 80) { showDeviceActionStatus('Use a name of 80 characters or fewer.'); return; }
    const authorization = await requestCredentialAuthorization('webauthn.rename', 'rename this registered passkey');
    if (!authorization) return;
    try {
        const response = await fetch('{{ route("webauthn.rename") }}', {
            method: 'PATCH', credentials: 'same-origin',
            headers: { 'X-CSRF-TOKEN': '{{ csrf_token() }}', 'Content-Type': 'application/json', 'Accept': 'application/json',
                'X-Biometric-Authorization': authorization },
            body: JSON.stringify({ credential_id: credentialId, device_name: name })
        });
        const data = await response.json().catch(() => ({}));
        if (!response.ok || !data.success) {
            if (['REAUTHENTICATION_REQUIRED', 'REAUTHORIZATION_EXPIRED', 'REAUTHORIZATION_REVOKED'].includes(data.code)) {
                window.invalidateBiometricAuthorization?.('webauthn.rename', authorization);
            }
            throw new Error(data.message || 'Could not rename this passkey.');
        }
        await window.revokeBiometricAuthorization?.('webauthn.rename');
        await loadDevices();
        showDeviceActionStatus('Passkey renamed.');
    } catch (error) {
        showDeviceActionStatus(error.message || 'Could not rename this passkey.');
    }
}

async function removeDevice(credentialId, btn) {
    const confirmed = typeof window.sfConfirmAction === 'function'
        ? await window.sfConfirmAction({
            title: 'Remove Registered Device',
            message: 'This device will immediately stop working for sign-in and attendance until you register it again.',
            confirmLabel: 'Remove Device',
            danger: true
        })
        : window.confirm('Remove biometric sign-in from this device? It will stop working for sign-in and attendance until registered again.');
    if (!confirmed) return;
    const authorization = await requestCredentialAuthorization('webauthn.remove', 'remove this device credential');
    if (!authorization) return;
    showDeviceActionStatus('');
    try {
        if (btn) {
            btn.disabled = true;
            btn.setAttribute('aria-busy', 'true');
            btn.textContent = 'Removing…';
        }
        const res = await fetch('{{ route("webauthn.remove") }}', {
            method: 'DELETE',
            credentials: 'same-origin',
            headers: {
                'X-CSRF-TOKEN': '{{ csrf_token() }}',
                'Content-Type': 'application/json',
                'Accept': 'application/json',
                'X-Biometric-Authorization': authorization
            },
            body: JSON.stringify({ credential_id: credentialId, reason: 'user_revoked' })
        });
        const data = await res.json().catch(() => ({}));
        if (!res.ok || data.success === false) {
            if (['REAUTHENTICATION_REQUIRED', 'REAUTHORIZATION_EXPIRED', 'REAUTHORIZATION_REVOKED'].includes(data.code)) {
                window.invalidateBiometricAuthorization?.('webauthn.remove', authorization);
            }
            throw new Error(data.message || 'Could not remove biometric sign-in. Please try again.');
        }
        await window.revokeBiometricAuthorization?.('webauthn.remove');
        window.DevicePasskeys?.forgetBrowserPasskey?.(credentialId);
        await loadDevices();
        showDeviceActionStatus(data.message || 'Biometric sign-in removed from this device.');
        if (typeof showToast === 'function') {
            showToast(data.message || 'Biometric sign-in removed from this device.', 'info');
        }
    } catch (err) {
        console.error('Failed to revoke biometric device', err);
        if (btn) {
            btn.disabled = false;
            btn.removeAttribute('aria-busy');
            btn.innerHTML = '<i class="bi bi-trash3 me-1"></i>Remove';
        }
        showDeviceActionStatus(err.message || 'Could not remove biometric sign-in. Please try again.', true);
        if (typeof showToast === 'function') {
            showToast(err.message || 'Could not remove biometric sign-in. Please try again.', 'error');
        }
    }
}

async function beginDevicePasskeyRegistration() {
    if (bioAbortController) return;
    if (!isConsentSatisfied()) {
        syncRegistrationButtonState();
        document.getElementById('bioConsentCheckbox')?.focus({ preventScroll: true });
        return;
    }

    const controller = new AbortController();
    bioAbortController = controller;
    syncRegistrationButtonState();

    const statusTitle = document.getElementById('fpScanningTitle');
    const statusText = document.getElementById('fpStatusSub');
    const activeLabel = document.getElementById('bioActiveStateLabel');
    const confirmButton = document.getElementById('confirmBioBtn');
    const deviceNameInput = document.getElementById('bioDeviceNameInput');

    function showClassifiedError(classified) {
        const errorTitle = document.getElementById('bioErrorTitle');
        const errorDesc = document.getElementById('bioErrorDesc');
        const retryBtn = document.getElementById('retryBtn');
        if (errorTitle) errorTitle.textContent = classified.title || 'Registration could not finish';
        if (errorDesc) errorDesc.textContent = classified.message || 'Please try again.';
        if (retryBtn) retryBtn.hidden = classified.retryable === false;
        showRegistrationView('bioErrorView');
        focusBiometricHeading(errorTitle);
    }

    let authorization = null;
    try {
        const available = await refreshDevicePasskeySupport();
        if (controller.signal.aborted) return;
        if (!available) {
            showRegistrationView('bioIdleView');
            setBioRegistrationStage(1);
            return;
        }

        if (activeLabel) activeLabel.textContent = 'Connecting…';
        authorization = await requestCredentialAuthorization('webauthn.register', 'set up biometric authentication');
        if (!authorization || controller.signal.aborted) return;
        if (statusTitle) statusTitle.textContent = 'Preparing biometric verification';
        if (statusText) statusText.textContent = 'Your device will ask you to verify your identity.';
        showRegistrationView('bioScanningView');
        setBioRegistrationStage(2);
        focusBiometricHeading(statusTitle);

        const optRes = await fetch('{{ route("webauthn.register.options") }}', {
            credentials: 'same-origin',
            headers: {
                'X-CSRF-TOKEN': '{{ csrf_token() }}',
                'Accept': 'application/json',
                'X-Biometric-Authorization': authorization,
                'ngrok-skip-browser-warning': 'true'
            },
            signal: controller.signal
        });
        const options = await optRes.json().catch(() => ({}));
        if (controller.signal.aborted) return;
        if (!optRes.ok || !options.challenge || !options.user) {
            const err = new Error(options.message || 'Could not start registration. Please try again.');
            err.status = optRes.status;
            err.code = options.code;
            throw err;
        }

        const scan = () => {
            if (confirmButton) confirmButton.hidden = true;
            if (activeLabel) activeLabel.textContent = 'Waiting for verification';
            if (statusTitle) statusTitle.textContent = 'Complete your device prompt';
            if (statusText) {
                statusText.textContent = lastCapabilityResult?.usesNativeAndroidPrompt
                    ? 'Follow the biometric prompt shown by Android to continue.'
                    : 'Use the verification method shown by your device to continue.';
            }
            return window.DevicePasskeys.registerCredential(options, controller.signal);
        };

        let registration;
        if (window.DevicePasskeys.needsTap('create')) {
            if (activeLabel) activeLabel.textContent = 'Ready for device prompt';
            if (statusTitle) statusTitle.textContent = 'Open device prompt';
            if (statusText) statusText.textContent = 'Tap below to confirm fingerprint or face registration on your device.';
            if (confirmButton) confirmButton.hidden = false;
            registration = await window.DevicePasskeys.confirmOnClick(confirmButton, scan, controller.signal);
        } else {
            registration = await scan();
        }
        if (controller.signal.aborted || !registration) return;

        setBioRegistrationStage(3);
        if (activeLabel) activeLabel.textContent = 'Saving…';
        if (statusTitle) statusTitle.textContent = 'Linking your device';
        if (statusText) statusText.textContent = 'Keep this page open while we verify your device.';

        const chosenName = (deviceNameInput && deviceNameInput.value.trim())
            || lastCapabilityResult?.defaultDeviceName
            || undefined;

        const saveRes = await fetch('{{ route("webauthn.register") }}', {
            method: 'POST',
            credentials: 'same-origin',
            signal: controller.signal,
            headers: {
                'X-CSRF-TOKEN': '{{ csrf_token() }}',
                'Content-Type': 'application/json',
                'Accept': 'application/json',
                'X-Biometric-Authorization': authorization
            },
            body: JSON.stringify({
                ...registration,
                device_name: chosenName,
                biometric_type: lastCapabilityResult?.biometricType || 'device_lock',
                consent_accepted: isConsentSatisfied()
            })
        });
        const result = await saveRes.json().catch(() => ({}));
        if (controller.signal.aborted) return;

        if (!saveRes.ok || !result.success) {
            const saveErr = new Error(result.message || 'Server validation failed. Please try again.');
            saveErr.status = saveRes.status;
            saveErr.code = result.code;
            throw saveErr;
        }

        await window.revokeBiometricAuthorization?.('webauthn.register');
        // Only show registration success AFTER server-side cryptographic validation returns 200 OK.
        window.DevicePasskeys.confirmRegistration(registration);
        setBioRegistrationStage(4);
        const successDesc = document.getElementById('bioSuccessDesc');
        if (successDesc && result.device?.device_name) {
            successDesc.textContent = `Use ${result.device.device_name} to sign in. Attendance rules still apply.`;
        }
        showRegistrationView('bioSuccessView');
        focusBiometricHeading(document.getElementById('bioSuccessTitle'));
        window.triggerHaptic?.('success');
        await loadDevices();
    } catch (error) {
        if (controller.signal.aborted) return;
        if (['REAUTHENTICATION_REQUIRED', 'REAUTHORIZATION_EXPIRED', 'REAUTHORIZATION_REVOKED'].includes(error.code)) {
            window.invalidateBiometricAuthorization?.('webauthn.register', authorization);
        }
        const classified = window.DevicePasskeys?.classifyError
            ? window.DevicePasskeys.classifyError(error, 'register')
            : { title: 'Registration failed', message: error.message || 'Please try again.', retryable: true };
        showClassifiedError(classified);
    } finally {
        if (bioAbortController === controller) {
            if (confirmButton) confirmButton.hidden = true;
            bioAbortController = null;
            syncRegistrationButtonState();
        }
    }
}
