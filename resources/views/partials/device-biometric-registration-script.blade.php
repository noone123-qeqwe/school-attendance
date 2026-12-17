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
            || @json($isFingerprintOnly ? 'Fingerprint registration is unavailable in this browser.' : 'Device passkey registration is unavailable in this browser.');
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
    status.textContent = 'Ready for registration. Your operating system will open its native verification prompt.';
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
        if (capTitle) capTitle.textContent = result.authenticatorLabel || 'Platform authenticator ready';
        if (capDesc) capDesc.textContent = stage
            ? (result?.usesNativeAndroidPrompt
                ? 'Confirm with your fingerprint or another supported biometric to link this device for sign-in and attendance.'
                : 'Use your device’s built-in verification prompt for sign-in and attendance. It may ask for a fingerprint, face scan, or screen lock.')
            : result.disclaimer || 'Your device verifies you locally. The school saves a public key and device details.';
        if (btnText) btnText.textContent = 'Register this device';
        if (btnIcon) btnIcon.className = 'bi bi-shield-check';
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
        if (capTitle) capTitle.textContent = enrollmentRequired ? 'Set up device biometrics' : 'Platform authentication unavailable';
        const reasonMsg = window.DevicePasskeys?.message(result || { reason: 'unsupported' }, 'create')
            || @json($isFingerprintOnly ? 'This browser cannot register biometric authentication on this device.' : 'This browser cannot create a platform passkey.');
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
                            <i class="bi ${d.biometric_type === 'fingerprint' ? 'bi-fingerprint' : 'bi-shield-lock'}" aria-hidden="true"></i>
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
                    <button class="device-remove-btn" type="button" title="Revoke credential">
                        <i class="bi bi-trash3 me-1" aria-hidden="true"></i>Revoke
                    </button>`;
                const rawName = (d.name || d.device_name || '').trim();
                const displayName = @if($isFingerprintOnly) (rawName && rawName.toLowerCase() !== 'device passkey') ? rawName : 'Registered device' @else rawName || 'Device passkey' @endif;
                div.querySelector('[data-device-name]').textContent = displayName;
                const attachmentLabel = @if($isFingerprintOnly) (d.authenticator_attachment === 'platform' ? (d.biometric_type === 'fingerprint' ? 'Fingerprint' : 'This device') : 'Security key') @else (d.authenticator_attachment === 'platform' ? 'Platform passkey' : 'Security key') @endif;
                div.querySelector('[data-device-meta]').textContent = d.user_agent_summary
                    ? `${attachmentLabel} · ${d.user_agent_summary}`
                    : attachmentLabel;
                const removeButton = div.querySelector('.device-remove-btn');
                removeButton.setAttribute('aria-label', 'Revoke ' + displayName);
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

function requestCredentialRemovalPassword() {
    return new Promise(resolve => {
        const dialog = document.createElement('dialog');
        dialog.setAttribute('aria-labelledby', 'credentialReauthTitle');
        dialog.style.cssText = 'width:min(92vw,420px);border:1px solid var(--sf-border-strong,#334155);border-radius:18px;padding:0;background:var(--sf-surface-2,#111827);color:var(--sf-text,#f8fafc);box-shadow:0 24px 80px #0009';
        dialog.innerHTML = `
            <form style="padding:22px;display:grid;gap:14px">
                <div>
                    <h2 id="credentialReauthTitle" style="font-size:1.05rem;margin:0 0 6px">Confirm your password</h2>
                    <p style="font-size:.9rem;color:var(--sf-text-secondary,#cbd5e1);margin:0">Enter your password to remove this device from your account.</p>
                </div>
                <label style="display:grid;gap:6px;font-size:.88rem" for="credentialReauthPassword">
                    Account password
                    <input id="credentialReauthPassword" type="password" autocomplete="current-password" required
                        style="width:100%;box-sizing:border-box;font-size:16px;border:1px solid var(--sf-border-strong,#475569);border-radius:10px;padding:11px 12px;background:var(--sf-input-bg,#0f172a);color:var(--sf-text,#f8fafc)">
                </label>
                <div style="display:flex;flex-wrap:wrap;justify-content:flex-end;gap:8px">
                    <button type="button" data-reauth-cancel style="min-height:44px;cursor:pointer;border:1px solid var(--sf-border-strong,#475569);border-radius:9px;padding:9px 13px;background:transparent;color:inherit">Cancel</button>
                    <button type="submit" style="min-height:44px;cursor:pointer;border:0;border-radius:9px;padding:9px 13px;background:#be123c;color:#fff;font-weight:700">Verify and revoke</button>
                </div>
            </form>`;
        const form = dialog.querySelector('form');
        const passwordInput = dialog.querySelector('#credentialReauthPassword');
        let password = null;
        let settled = false;
        const finish = () => {
            if (settled) return;
            settled = true;
            dialog.remove();
            resolve(password);
        };
        const closeDialog = value => {
            if (typeof dialog.close === 'function') {
                dialog.close(value);
            } else {
                finish();
            }
        };

        form.addEventListener('submit', event => {
            event.preventDefault();
            if (!passwordInput.reportValidity()) return;
            password = passwordInput.value;
            closeDialog('verified');
        });
        dialog.querySelector('[data-reauth-cancel]').addEventListener('click', () => closeDialog('cancel'));
        dialog.addEventListener('close', finish, { once: true });
        dialog.addEventListener('cancel', () => { password = null; }, { once: true });
        dialog.addEventListener('keydown', event => {
            if (event.key === 'Escape') {
                event.preventDefault();
                password = null;
                closeDialog('cancel');
            }
        });
        document.body.appendChild(dialog);
        if (typeof dialog.showModal === 'function') {
            dialog.showModal();
            passwordInput.focus();
        } else {
            dialog.setAttribute('open', '');
            dialog.setAttribute('role', 'dialog');
            dialog.setAttribute('aria-modal', 'true');
            dialog.style.position = 'fixed';
            dialog.style.inset = '50% auto auto 50%';
            dialog.style.transform = 'translate(-50%, -50%)';
            passwordInput.focus();
        }
    });
}

async function removeDevice(credentialId, btn) {
    const confirmed = typeof window.sfConfirmAction === 'function'
        ? await window.sfConfirmAction({
            title: @json($isFingerprintOnly ? 'Remove Registered Device' : 'Revoke Device Passkey'),
            message: @json($isFingerprintOnly ? 'This device will immediately stop working for sign-in and attendance until you register it again.' : 'This passkey will immediately stop working for sign-in and attendance until re-registered.'),
            confirmLabel: @json($isFingerprintOnly ? 'Remove Device' : 'Revoke Passkey'),
            danger: true
        })
        : window.confirm('Revoke this device credential? It will immediately stop working for sign-in and attendance until re-registered.');
    if (!confirmed) return;
    let currentPassword = await requestCredentialRemovalPassword();
    if (!currentPassword) return;
    showDeviceActionStatus('');
    try {
        if (btn) {
            btn.disabled = true;
            btn.setAttribute('aria-busy', 'true');
            btn.textContent = 'Revoking…';
        }
        const res = await fetch('{{ route("webauthn.remove") }}', {
            method: 'DELETE',
            credentials: 'same-origin',
            headers: {
                'X-CSRF-TOKEN': '{{ csrf_token() }}',
                'Content-Type': 'application/json',
                'Accept': 'application/json'
            },
            body: JSON.stringify({ credential_id: credentialId, reason: 'user_revoked', current_password: currentPassword })
        });
        currentPassword = '';
        const data = await res.json().catch(() => ({}));
        if (!res.ok || data.success === false) {
            throw new Error(data.message || 'Could not revoke this credential. Please try again.');
        }
        window.DevicePasskeys?.forgetBrowserPasskey?.(credentialId);
        await loadDevices();
        showDeviceActionStatus(data.message || 'Device credential revoked.');
        if (typeof showToast === 'function') {
            showToast(data.message || 'Device credential revoked.', 'info');
        }
    } catch (err) {
        currentPassword = '';
        console.error('Failed to revoke biometric device', err);
        if (btn) {
            btn.disabled = false;
            btn.removeAttribute('aria-busy');
            btn.innerHTML = '<i class="bi bi-trash3 me-1"></i>Revoke';
        }
        showDeviceActionStatus(err.message || 'Could not revoke this credential. Please try again.', true);
        if (typeof showToast === 'function') {
            showToast(err.message || 'Could not revoke this credential. Please try again.', 'error');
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

    try {
        const available = await refreshDevicePasskeySupport();
        if (controller.signal.aborted) return;
        if (!available) {
            showRegistrationView('bioIdleView');
            setBioRegistrationStage(1);
            return;
        }

        if (activeLabel) activeLabel.textContent = 'Connecting…';
        if (statusTitle) statusTitle.textContent = @json($isFingerprintOnly ? 'Preparing verification' : 'Preparing your passkey');
        if (statusText) statusText.textContent = 'Your device will ask you to verify your identity.';
        showRegistrationView('bioScanningView');
        setBioRegistrationStage(2);
        focusBiometricHeading(statusTitle);

        const optRes = await fetch('{{ route("webauthn.register.options") }}', {
            credentials: 'same-origin',
            headers: {
                'X-CSRF-TOKEN': '{{ csrf_token() }}',
                'Accept': 'application/json',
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
            if (statusText) statusText.textContent = 'Tap below to open your operating system’s authentication prompt.';
            if (confirmButton) confirmButton.hidden = false;
            registration = await window.DevicePasskeys.confirmOnClick(confirmButton, scan, controller.signal);
        } else {
            registration = await scan();
        }
        if (controller.signal.aborted || !registration) return;

        setBioRegistrationStage(3);
        if (activeLabel) activeLabel.textContent = 'Saving…';
        if (statusTitle) statusTitle.textContent = 'Linking your device';
        if (statusText) statusText.textContent = @json($isFingerprintOnly ? 'Keep this page open while we verify your device.' : 'Keep this page open while we verify your passkey.');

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
                'Accept': 'application/json'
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

        // Only show registration success AFTER server-side cryptographic validation returns 200 OK.
        window.DevicePasskeys.confirmRegistration(registration);
        setBioRegistrationStage(4);
        const successDesc = document.getElementById('bioSuccessDesc');
        if (successDesc && result.device?.device_name) {
            successDesc.textContent = `You can now use ${result.device.device_name} to sign in and check in for class.`;
        }
        showRegistrationView('bioSuccessView');
        focusBiometricHeading(document.getElementById('bioSuccessTitle'));
        window.triggerHaptic?.('success');
        await loadDevices();
    } catch (error) {
        if (controller.signal.aborted) return;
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
