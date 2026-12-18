<style @cspNonce>
.pk-consent-card {
    display: flex;
    align-items: flex-start;
    gap: 12px;
    padding: 13px 15px;
    margin-bottom: 14px;
    border-radius: 12px;
    border: 1px solid var(--oc-border, rgba(219, 207, 207, 0.14));
    background: var(--oc-surface-2, #211116);
    font-size: 12.5px;
    line-height: 1.5;
    color: var(--oc-text-soft, #DBD5D3);
    cursor: pointer;
    transition: border-color 150ms ease, background-color 150ms ease;
}
.pk-consent-card:hover {
    border-color: var(--oc-border-strong, rgba(219, 207, 207, 0.24));
}
.pk-consent-card.is-checked {
    border-color: var(--oc-brand-pill-border, rgba(216, 190, 196, 0.34));
    background: var(--oc-brand-pill-bg, rgba(78, 28, 40, 0.28));
}
.pk-consent-checkbox {
    appearance: none;
    -webkit-appearance: none;
    width: 18px;
    height: 18px;
    min-width: 18px;
    margin: 2px 0 0;
    border-radius: 5px;
    border: 1.5px solid var(--oc-border-strong, rgba(219, 207, 207, 0.32));
    background: var(--oc-input-bg, #13090C);
    display: inline-grid;
    place-content: center;
    cursor: pointer;
    flex-shrink: 0;
    transition: background-color 140ms ease, border-color 140ms ease;
}
.pk-consent-checkbox::before {
    content: "";
    width: 10px;
    height: 10px;
    clip-path: polygon(14% 44%, 0 65%, 50% 100%, 100% 16%, 80% 0%, 43% 62%);
    transform: scale(0);
    background: var(--oc-cta-text, #180C10);
    transition: transform 130ms cubic-bezier(0.16, 1, 0.3, 1);
}
.pk-consent-checkbox:checked {
    background: var(--oc-cta-bg, #F3F0EC);
    border-color: var(--oc-cta-bg, #F3F0EC);
}
.pk-consent-checkbox:checked::before {
    transform: scale(1);
}
.pk-consent-checkbox:focus-visible {
    outline: 2px solid var(--oc-accent, #D8BEC4);
    outline-offset: 2px;
}
.pk-summary {
    padding: 10px 14px;
    border-radius: 11px;
    background: var(--oc-emerald-bg, rgba(69, 201, 151, 0.14));
    border: 1px solid var(--oc-emerald-border, rgba(69, 201, 151, 0.30));
    color: var(--oc-emerald, #45C997);
    font-size: 12.5px;
    font-weight: 600;
    display: flex;
    align-items: center;
    gap: 8px;
    margin-bottom: 10px;
}
.pk-device-list-stack {
    display: flex;
    flex-direction: column;
    gap: 8px;
}
.pk-device-row {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
    padding: 12px 14px;
    background: var(--oc-surface-2, #211116);
    border: 1px solid var(--oc-border, rgba(219, 207, 207, 0.11));
    border-radius: 12px;
    transition: border-color 150ms ease;
}
.pk-device-row:hover {
    border-color: var(--oc-border-strong, rgba(219, 207, 207, 0.22));
}
.pk-device-main {
    display: flex;
    align-items: center;
    gap: 12px;
    min-width: 0;
    flex: 1;
}
.pk-device-icon {
    width: 38px;
    height: 38px;
    border-radius: 10px;
    background: var(--oc-emerald-bg, rgba(69, 201, 151, 0.14));
    border: 1px solid var(--oc-emerald-border, rgba(69, 201, 151, 0.28));
    color: var(--oc-emerald, #45C997);
    display: inline-flex;
    align-items: center;
    justify-content: center;
    font-size: 16px;
    flex-shrink: 0;
}
.pk-device-info {
    min-width: 0;
    flex: 1;
}
.pk-device-title-row {
    display: flex;
    align-items: center;
    gap: 8px;
    flex-wrap: wrap;
}
.pk-device-name {
    font-size: 13.5px;
    font-weight: 650;
    color: var(--oc-text, #F3F0EC);
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
}
.pk-device-pill {
    display: inline-flex;
    align-items: center;
    padding: 2px 8px;
    border-radius: 999px;
    font-size: 10.5px;
    font-weight: 600;
    background: var(--oc-brand-pill-bg, rgba(78, 28, 40, 0.42));
    border: 1px solid var(--oc-brand-pill-border, rgba(216, 190, 196, 0.28));
    color: var(--oc-accent, #D8BEC4);
}
.pk-device-meta {
    margin-top: 2px;
    font-size: 11.5px;
    color: var(--oc-text-secondary, #B8AEAE);
    line-height: 1.4;
}
.pk-device-actions {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    flex-shrink: 0;
}
.pk-btn-rename,
.pk-btn-revoke,
.pk-retry-btn {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: 5px;
    min-height: 34px;
    padding: 6px 11px;
    border-radius: 9px;
    font-size: 12px;
    font-weight: 600;
    cursor: pointer;
    white-space: nowrap;
    transition: background-color 140ms ease, border-color 140ms ease, color 140ms ease;
}
.pk-btn-rename,
.pk-retry-btn {
    background: var(--oc-surface, #180C10);
    border: 1px solid var(--oc-border-strong, rgba(219, 207, 207, 0.2));
    color: var(--oc-text-soft, #DBD5D3);
}
.pk-btn-rename:hover,
.pk-retry-btn:hover {
    background: var(--oc-surface-3, #2A161D);
    border-color: var(--oc-accent, #D8BEC4);
    color: var(--oc-text, #F3F0EC);
}
.pk-btn-revoke {
    background: var(--oc-danger-bg, rgba(240, 113, 132, 0.14));
    border: 1px solid var(--oc-danger-border, rgba(240, 113, 132, 0.30));
    color: var(--oc-danger, #F07184);
}
.pk-btn-revoke:hover {
    background: rgba(240, 113, 132, 0.24);
    color: var(--oc-text, #F3F0EC);
}
.pk-rename-form {
    display: flex;
    align-items: center;
    gap: 6px;
    flex-wrap: wrap;
    margin-bottom: 4px;
}
.pk-rename-input {
    flex: 1 1 160px;
    min-width: 140px;
    padding: 5px 10px;
    border-radius: 8px;
    border: 1px solid var(--oc-border-accent, rgba(216, 190, 196, 0.36));
    background: var(--oc-input-bg, #13090C);
    color: var(--oc-text, #F3F0EC);
    font-size: 13px;
}
.pk-empty {
    display: flex;
    flex-direction: column;
    align-items: center;
    text-align: center;
    gap: 6px;
    padding: 24px 18px;
    border-radius: 12px;
    border: 1px dashed var(--oc-border-strong, rgba(219, 207, 207, 0.22));
    background: var(--oc-surface-2, #211116);
    color: var(--oc-text-secondary, #B8AEAE);
    font-size: 12.5px;
}
.pk-empty-icon {
    width: 42px;
    height: 42px;
    border-radius: 12px;
    background: var(--oc-brand-pill-bg, rgba(78, 28, 40, 0.42));
    border: 1px solid var(--oc-brand-pill-border, rgba(216, 190, 196, 0.26));
    color: var(--oc-accent, #D8BEC4);
    display: inline-flex;
    align-items: center;
    justify-content: center;
    font-size: 18px;
    margin-bottom: 2px;
}
.pk-empty-title {
    font-size: 13.5px;
    font-weight: 650;
    color: var(--oc-text, #F3F0EC);
}
.pk-empty-sub {
    max-width: 420px;
    color: var(--oc-text-secondary, #B8AEAE);
    line-height: 1.5;
}
.pk-error {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
    flex-wrap: wrap;
    padding: 12px 14px;
    border-radius: 12px;
    background: var(--oc-danger-bg, rgba(240, 113, 132, 0.14));
    border: 1px solid var(--oc-danger-border, rgba(240, 113, 132, 0.30));
    color: var(--oc-danger, #F07184);
    font-size: 12.5px;
    line-height: 1.45;
}
.pk-error-copy {
    display: flex;
    align-items: center;
    gap: 10px;
    flex: 1 1 220px;
}
.pk-loading {
    display: flex;
    align-items: center;
    gap: 10px;
    padding: 16px;
    border-radius: 12px;
    background: var(--oc-surface-2, #211116);
    border: 1px solid var(--oc-border, rgba(219, 207, 207, 0.11));
    color: var(--oc-text-secondary, #B8AEAE);
    font-size: 12.5px;
}
.pk-reauth-dialog {
    width: min(92vw, 420px);
    padding: 0;
    border-radius: 16px;
    border: 1px solid var(--oc-border-strong, rgba(219, 207, 207, 0.24));
    background: var(--oc-surface, #180C10);
    color: var(--oc-text, #F3F0EC);
    box-shadow: var(--oc-shadow-modal, 0 24px 64px rgba(0, 0, 0, 0.78));
}
.pk-reauth-dialog::backdrop {
    background: var(--oc-overlay, rgba(6, 2, 4, 0.78));
    backdrop-filter: blur(6px);
}
.pk-reauth-form {
    padding: 20px;
    display: flex;
    flex-direction: column;
    gap: 14px;
}
.pk-reauth-title {
    margin: 0 0 4px;
    font-size: 15.5px;
    font-weight: 700;
    color: var(--oc-text, #F3F0EC);
}
.pk-reauth-desc {
    margin: 0;
    font-size: 12.5px;
    color: var(--oc-text-secondary, #B8AEAE);
    line-height: 1.5;
}
.pk-reauth-field label {
    display: block;
    font-size: 11px;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: 0.05em;
    color: var(--oc-text-secondary, #B8AEAE);
    margin-bottom: 6px;
}
.pk-reauth-input {
    width: 100%;
    padding: 10px 12px;
    border-radius: 10px;
    border: 1px solid var(--oc-border-strong, rgba(219, 207, 207, 0.22));
    background: var(--oc-input-bg, #13090C);
    color: var(--oc-text, #F3F0EC);
    font-size: 14px;
}
.pk-reauth-actions {
    display: flex;
    justify-content: flex-end;
    gap: 8px;
    margin-top: 2px;
}
.pk-reauth-cancel,
.pk-reauth-confirm {
    min-height: 38px;
    padding: 8px 14px;
    border-radius: 10px;
    font-size: 12.5px;
    font-weight: 650;
    cursor: pointer;
}
.pk-reauth-cancel {
    background: var(--oc-surface-2, #211116);
    border: 1px solid var(--oc-border, rgba(219, 207, 207, 0.14));
    color: var(--oc-text, #F3F0EC);
}
.pk-reauth-confirm {
    background: var(--oc-danger-bg, rgba(240, 113, 132, 0.18));
    border: 1px solid var(--oc-danger-border, rgba(240, 113, 132, 0.42));
    color: var(--oc-danger, #F07184);
}
@media (max-width: 575.98px) {
    .pk-device-row {
        flex-direction: column;
        align-items: stretch;
    }
    .pk-device-actions {
        justify-content: flex-end;
        padding-top: 8px;
        border-top: 1px solid var(--oc-border, rgba(219, 207, 207, 0.1));
    }
}
@media (pointer: coarse) {
    .pk-btn-rename,
    .pk-btn-revoke,
    .pk-retry-btn,
    .pk-reauth-cancel,
    .pk-reauth-confirm {
        min-height: 44px;
    }
}
</style>
<script src="{{ asset('js/device-passkey-capabilities.js') }}?v={{ filemtime(public_path('js/device-passkey-capabilities.js')) }}" @cspNonce></script>
<script @cspNonce>
let profileRegistration = null;
let profilePasskeyCapabilityCheck = 0;
let profileLastCapability = null;

function ensureProfileConsentControl() {
    const btn = document.getElementById('registerFpBtn');
    if (!btn) return null;
    let checkbox = document.getElementById('profilePasskeyConsent');
    if (checkbox) return checkbox;

    const wrapper = document.createElement('label');
    wrapper.id = 'profilePasskeyConsentWrap';
    wrapper.className = 'pk-consent-card';
    wrapper.htmlFor = 'profilePasskeyConsent';

    checkbox = document.createElement('input');
    checkbox.type = 'checkbox';
    checkbox.id = 'profilePasskeyConsent';
    checkbox.className = 'pk-consent-checkbox';

    const text = document.createElement('span');
    text.textContent = 'I agree to link this device key to my account. Anyone authorized by this device can unlock the key. Sign-in also requires my account password. My fingerprint stays on the device.';

    wrapper.appendChild(checkbox);
    wrapper.appendChild(text);

    const mount = document.getElementById('passkeyConsentMount');
    if (mount) {
        mount.appendChild(wrapper);
    } else {
        const buttonRow = btn.parentNode;
        if (buttonRow && buttonRow.parentNode && getComputedStyle(buttonRow).display === 'flex') {
            buttonRow.parentNode.insertBefore(wrapper, buttonRow);
        } else if (buttonRow) {
            buttonRow.insertBefore(wrapper, btn);
        }
    }

    checkbox.addEventListener('change', () => {
        wrapper.classList.toggle('is-checked', checkbox.checked);
        syncProfileRegisterButton();
    });
    return checkbox;
}

function syncProfileRegisterButton() {
    const btn = document.getElementById('registerFpBtn');
    if (!btn) return;
    const consent = ensureProfileConsentControl();
    const available = Boolean(profileLastCapability && profileLastCapability.available === true);
    const consentOk = consent?.checked === true;
    const isBusy = Boolean(profileRegistration);
    if (consent) consent.disabled = isBusy;
    btn.disabled = isBusy || !available || !consentOk;

    const hint = document.getElementById('passkeyConsentHint');
    if (hint) {
        if (!available) {
            hint.hidden = true;
        } else if (isBusy) {
            hint.hidden = false;
            hint.textContent = 'Follow the prompt on your device to finish registration\u2026';
        } else if (!consentOk) {
            hint.hidden = false;
            hint.textContent = 'Confirm the consent box above to enable biometric registration.';
        } else {
            hint.hidden = false;
            hint.textContent = 'Ready \u2014 your device will ask you to confirm with fingerprint or face recognition, or its supported unlock method.';
        }
    }
}

function updatePasskeyStatusPill(count, state) {
    const badge = document.getElementById('passkeyCountBadge');
    if (!badge) return;
    badge.classList.remove('is-emerald', 'is-amber', 'is-danger');
    if (state === 'error') {
        badge.textContent = 'Connection issue';
        badge.classList.add('is-danger');
    } else if (typeof count === 'number' && count > 0) {
        badge.textContent = count + (count === 1 ? ' active key' : ' active keys');
        badge.classList.add('is-emerald');
    } else if (state === 'ready') {
        badge.textContent = '0 registered';
    }
}

async function refreshProfilePasskeyCapability() {
    const btn = document.getElementById('registerFpBtn');
    const status = document.getElementById('webauthnUnsupported');
    const message = document.getElementById('webauthnUnsupportedMsg');
    if (!btn) return false;
    ensureProfileConsentControl();
    const check = ++profilePasskeyCapabilityCheck;
    btn.disabled = true;

    const passkeys = window.DevicePasskeys;
    const result = await passkeys?.check('create') ?? { available: false, reason: 'unknown' };
    if (check === profilePasskeyCapabilityCheck) {
        profileLastCapability = result;
        if (status) status.style.display = result.available ? 'none' : 'flex';
        if (message) {
            message.textContent = result.available
                ? ''
                : (passkeys?.message(result, 'create') ?? 'Biometric registration is unavailable in this browser.');
        }
        const consentWrap = document.getElementById('profilePasskeyConsentWrap');
        if (consentWrap) consentWrap.style.display = result.available ? 'flex' : 'none';
        const setupSection = document.getElementById('passkeySetupSection');
        if (setupSection) setupSection.classList.toggle('is-unavailable', !result.available);

        const nameInput = document.getElementById('passkeyDeviceNameInput');
        if (nameInput && !nameInput.value && !nameInput.dataset.edited && result.defaultDeviceName) {
            nameInput.value = result.defaultDeviceName;
        }
        syncProfileRegisterButton();
    }
    return Boolean(result.available);
}

function showPasskeyMessage(text, tone) {
    const message = document.getElementById('fpMessage');
    if (!message) return;
    if (!text) {
        message.style.display = 'none';
        message.textContent = '';
        message.removeAttribute('data-tone');
        return;
    }
    message.style.display = 'flex';
    message.dataset.tone = tone || 'info';
    message.textContent = text;
}

async function registerDevicePasskey() {
    if (window.location.hostname === '127.0.0.1') {
        const local = new URL(location.href);
        local.hostname = 'localhost';
        location.replace(local.href);
        return;
    }
    const button = document.getElementById('registerFpBtn');
    const consent = ensureProfileConsentControl();
    if (!button || button.disabled || profileRegistration) return;
    if (!consent?.checked) {
        consent?.focus({ preventScroll: true });
        return;
    }

    const controller = new AbortController();
    const signal = controller.signal;
    profileRegistration = controller;
    const originalLabel = button.innerHTML;
    const headers = { 'Accept': 'application/json', 'X-CSRF-TOKEN': '{{ csrf_token() }}' };
    syncProfileRegisterButton();
    showPasskeyMessage('', 'info');

    try {
        const currentPassword = await requestPasskeyPassword();
        if (!currentPassword || signal.aborted) return;
        button.textContent = 'Preparing secure challenge\u2026';
        const start = await fetch('{{ route("webauthn.register.options") }}', {
            credentials: 'same-origin',
            headers,
            signal
        });
        const options = await start.json().catch(() => ({}));
        if (!start.ok || !options.challenge) {
            const optErr = new Error(options.message || 'Could not start registration.');
            optErr.status = start.status;
            optErr.code = options.code;
            throw optErr;
        }

        const scan = () => {
            button.textContent = 'Awaiting device prompt\u2026';
            return window.DevicePasskeys.registerCredential(options, signal);
        };
        button.textContent = 'Continue to device prompt';
        const registration = window.DevicePasskeys.needsTap('create')
            ? await window.DevicePasskeys.confirmOnClick(button, scan, signal)
            : await scan();
        if (signal.aborted || !registration) return;

        button.textContent = 'Validating on server\u2026';
        const nameInput = document.getElementById('passkeyDeviceNameInput');
        const chosenName = (nameInput && nameInput.value.trim())
            || profileLastCapability?.defaultDeviceName
            || undefined;

        const save = await fetch('{{ route("webauthn.register") }}', {
            method: 'POST',
            credentials: 'same-origin',
            headers: { ...headers, 'Content-Type': 'application/json' },
            signal,
            body: JSON.stringify({
                ...registration,
                device_name: chosenName,
                biometric_type: profileLastCapability?.biometricType || 'device_lock',
                current_password: currentPassword,
                consent_accepted: consent.checked
            })
        });
        const result = await save.json().catch(() => ({}));
        if (!save.ok || !result.success) {
            const saveErr = new Error(result.message || 'Could not register this device.');
            saveErr.status = save.status;
            saveErr.code = result.code;
            throw saveErr;
        }

        window.DevicePasskeys.confirmRegistration(registration);
        consent.checked = false;
        document.getElementById('profilePasskeyConsentWrap')?.classList.remove('is-checked');
        showPasskeyMessage('Device biometrics are registered and linked to your account.', 'success');
        if (typeof window.showToast === 'function') {
            window.showToast('Biometric sign-in registered successfully.', 'success');
        }
        @if($reloadAfterRegistration ?? false)
        setTimeout(() => location.reload(), 1500);
        @else
        if (typeof loadDevices === 'function') await loadDevices();
        @endif
    } catch (error) {
        if (signal.aborted) return;
        const classified = window.DevicePasskeys?.classifyError
            ? window.DevicePasskeys.classifyError(error, 'register')
            : { message: error.message || 'Device registration could not finish.' };
        showPasskeyMessage(classified.message, 'error');
    } finally {
        profileRegistration = null;
        button.innerHTML = originalLabel;
        refreshProfilePasskeyCapability();
    }
}

function resolvePasskeyIcon(device) {
    if (device.authenticator_attachment === 'cross-platform') return 'bi-key-fill';
    if (device.biometric_type === 'fingerprint') return 'bi-fingerprint';
    const ua = String(device.user_agent_summary || '').toLowerCase();
    if (/(iphone|ipad|android|mobile)/i.test(ua)) return 'bi-phone';
    if (/(mac|windows|linux|chromeos)/i.test(ua)) return 'bi-laptop';
    return 'bi-shield-lock';
}

function formatPasskeyDate(iso) {
    if (!iso) return null;
    try {
        return new Date(iso).toLocaleDateString(undefined, { month: 'short', day: 'numeric', year: 'numeric' });
    } catch (e) {
        return null;
    }
}

function requestPasskeyPassword(deviceLabel = null) {
    return new Promise((resolve) => {
        const dialog = document.createElement('dialog');
        dialog.className = 'pk-reauth-dialog';
        dialog.setAttribute('aria-labelledby', 'pkReauthTitle');

        const form = document.createElement('form');
        form.className = 'pk-reauth-form';

        const header = document.createElement('div');
        const title = document.createElement('h3');
        title.id = 'pkReauthTitle';
        title.className = 'pk-reauth-title';
        const registering = deviceLabel === null;
        title.textContent = registering ? 'Link this device' : 'Remove device biometrics';
        const desc = document.createElement('p');
        desc.className = 'pk-reauth-desc';
        desc.textContent = registering ? 'Confirm your account password before registering.' : `Enter your account password to remove "${deviceLabel}". This device will stop working for biometric sign-in until registered again.`;
        header.append(title, desc);

        const field = document.createElement('div');
        field.className = 'pk-reauth-field';
        const label = document.createElement('label');
        label.htmlFor = 'pkReauthPasswordInput';
        label.textContent = 'Current password';
        const input = document.createElement('input');
        input.id = 'pkReauthPasswordInput';
        input.type = 'password';
        input.className = 'pk-reauth-input';
        input.autocomplete = 'current-password';
        input.placeholder = 'Enter your current password';
        input.required = true;
        field.append(label, input);

        const actions = document.createElement('div');
        actions.className = 'pk-reauth-actions';
        const cancelBtn = document.createElement('button');
        cancelBtn.type = 'button';
        cancelBtn.className = 'pk-reauth-cancel';
        cancelBtn.textContent = 'Cancel';
        const confirmBtn = document.createElement('button');
        confirmBtn.type = 'submit';
        confirmBtn.className = 'pk-reauth-confirm';
        confirmBtn.textContent = registering ? 'Continue' : 'Verify & remove';
        actions.append(cancelBtn, confirmBtn);

        form.append(header, field, actions);
        dialog.appendChild(form);

        let result = null;
        let settled = false;
        const finish = () => {
            if (settled) return;
            settled = true;
            dialog.remove();
            resolve(result);
        };
        const close = () => {
            if (typeof dialog.close === 'function') dialog.close();
            else finish();
        };

        form.addEventListener('submit', (event) => {
            event.preventDefault();
            if (!input.reportValidity()) return;
            result = input.value;
            close();
        });
        cancelBtn.addEventListener('click', () => {
            result = null;
            close();
        });
        dialog.addEventListener('cancel', () => { result = null; }, { once: true });
        dialog.addEventListener('close', finish, { once: true });

        document.body.appendChild(dialog);
        if (typeof dialog.showModal === 'function') {
            dialog.showModal();
        } else {
            dialog.setAttribute('open', '');
            dialog.setAttribute('role', 'dialog');
            dialog.setAttribute('aria-modal', 'true');
        }
        input.focus();
    });
}

async function renameDevicePasskey(credentialId, nextName) {
    const res = await fetch('{{ route("webauthn.rename") }}', {
        method: 'PATCH',
        credentials: 'same-origin',
        headers: {
            'Content-Type': 'application/json',
            'Accept': 'application/json',
            'X-CSRF-TOKEN': '{{ csrf_token() }}'
        },
        body: JSON.stringify({ credential_id: credentialId, device_name: nextName })
    });
    const data = await res.json().catch(() => ({}));
    if (!res.ok || data.success === false) {
        throw new Error(data.message || 'Could not rename this device.');
    }
    return data;
}

async function loadDevices() {
    const list = document.getElementById('deviceList');
    if (!list) return;
    list.setAttribute('aria-busy', 'true');
    list.innerHTML = '';

    const loading = document.createElement('div');
    loading.className = 'pk-loading';
    loading.setAttribute('role', 'status');
    loading.innerHTML = '<span class="spinner-border spinner-border-sm" aria-hidden="true"></span><span>Checking registered devices\u2026</span>';
    list.appendChild(loading);

    try {
        const res = await fetch('{{ route("webauthn.devices") }}', {
            credentials: 'same-origin',
            headers: { 'Accept': 'application/json' }
        });
        if (!res.ok) throw new Error('Unable to load registered devices.');
        const devices = await res.json();
        list.innerHTML = '';
        list.removeAttribute('aria-busy');

        if (Array.isArray(devices) && devices.length > 0) {
            updatePasskeyStatusPill(devices.length, 'ready');

            const summary = document.createElement('div');
            summary.className = 'pk-summary';
            summary.innerHTML = '<i class="bi bi-check-circle-fill" aria-hidden="true"></i><span></span>';
            summary.querySelector('span').textContent = `${devices.length} registered device${devices.length === 1 ? '' : 's'} linked to this account for biometric sign-in.`;
            list.appendChild(summary);

            const stack = document.createElement('div');
            stack.className = 'pk-device-list-stack';

            devices.forEach((d) => {
                const row = document.createElement('div');
                row.className = 'pk-device-row';

                const main = document.createElement('div');
                main.className = 'pk-device-main';

                const iconWrap = document.createElement('div');
                iconWrap.className = 'pk-device-icon';
                iconWrap.innerHTML = `<i class="bi ${resolvePasskeyIcon(d)}" aria-hidden="true"></i>`;

                const info = document.createElement('div');
                info.className = 'pk-device-info';

                const titleRow = document.createElement('div');
                titleRow.className = 'pk-device-title-row';

                const displayName = d.name || d.device_name || 'Registered device';
                const nameEl = document.createElement('span');
                nameEl.className = 'pk-device-name';
                nameEl.textContent = displayName;

                const typePill = document.createElement('span');
                typePill.className = 'pk-device-pill';
                typePill.textContent = d.authenticator_attachment === 'cross-platform'
                    ? 'Security key'
                    : (d.biometric_type === 'fingerprint' ? 'Fingerprint' : 'Device biometrics');

                titleRow.append(nameEl, typePill);

                const createdStr = formatPasskeyDate(d.registered_at || d.created_at) || 'Registered';
                const lastUsedFormatted = formatPasskeyDate(d.last_used_at);
                const metaParts = [];
                if (d.user_agent_summary) metaParts.push(d.user_agent_summary);
                metaParts.push('Added ' + createdStr);
                metaParts.push(lastUsedFormatted ? 'Last used ' + lastUsedFormatted : 'Not used yet');

                const metaEl = document.createElement('div');
                metaEl.className = 'pk-device-meta';
                metaEl.textContent = metaParts.join(' \u00b7 ');

                info.append(titleRow, metaEl);
                main.append(iconWrap, info);

                const actions = document.createElement('div');
                actions.className = 'pk-device-actions';

                const renameBtn = document.createElement('button');
                renameBtn.type = 'button';
                renameBtn.className = 'pk-btn-rename';
                renameBtn.textContent = 'Rename';
                renameBtn.setAttribute('aria-label', 'Rename ' + displayName);

                const revokeBtn = document.createElement('button');
                revokeBtn.type = 'button';
                revokeBtn.className = 'pk-btn-revoke';
                revokeBtn.textContent = 'Remove';
                revokeBtn.setAttribute('aria-label', 'Remove ' + displayName);
                revokeBtn.addEventListener('click', () => removeDevice(d.credential_id, revokeBtn, displayName));

                renameBtn.addEventListener('click', () => {
                    if (info.querySelector('.pk-rename-form')) return;
                    const form = document.createElement('form');
                    form.className = 'pk-rename-form';

                    const input = document.createElement('input');
                    input.type = 'text';
                    input.className = 'pk-rename-input';
                    input.maxLength = 80;
                    input.value = nameEl.textContent || displayName;
                    input.setAttribute('aria-label', 'New device name');
                    input.required = true;

                    const saveBtn = document.createElement('button');
                    saveBtn.type = 'submit';
                    saveBtn.className = 'pk-btn-rename';
                    saveBtn.textContent = 'Save';

                    const cancelBtn = document.createElement('button');
                    cancelBtn.type = 'button';
                    cancelBtn.className = 'pk-btn-rename';
                    cancelBtn.textContent = 'Cancel';

                    const restore = () => {
                        form.remove();
                        titleRow.style.display = '';
                        renameBtn.style.display = '';
                    };

                    cancelBtn.addEventListener('click', restore);
                    input.addEventListener('keydown', (ev) => {
                        if (ev.key === 'Escape') {
                            ev.preventDefault();
                            restore();
                        }
                    });
                    form.addEventListener('submit', async (ev) => {
                        ev.preventDefault();
                        const nextName = input.value.trim();
                        if (!nextName) return;
                        saveBtn.disabled = true;
                        saveBtn.textContent = 'Saving\u2026';
                        try {
                            const updated = await renameDevicePasskey(d.credential_id, nextName);
                            const resolvedName = updated?.device?.device_name || nextName;
                            nameEl.textContent = resolvedName;
                            renameBtn.setAttribute('aria-label', 'Rename ' + resolvedName);
                            revokeBtn.setAttribute('aria-label', 'Remove ' + resolvedName);
                            restore();
                            showPasskeyMessage('Device name updated.', 'success');
                            if (typeof window.showToast === 'function') window.showToast('Device name updated.', 'success');
                        } catch (err) {
                            saveBtn.disabled = false;
                            saveBtn.textContent = 'Save';
                            showPasskeyMessage(err.message || 'Could not rename this device.', 'error');
                        }
                    });

                    titleRow.style.display = 'none';
                    renameBtn.style.display = 'none';
                    form.append(input, saveBtn, cancelBtn);
                    info.insertBefore(form, metaEl);
                    input.focus();
                    input.select();
                });

                actions.append(renameBtn, revokeBtn);
                row.append(main, actions);
                stack.appendChild(row);
            });

            list.appendChild(stack);
        } else {
            updatePasskeyStatusPill(0, 'ready');
            const emptyDiv = document.createElement('div');
            emptyDiv.id = 'noDevices';
            emptyDiv.className = 'pk-empty';
            emptyDiv.innerHTML =
                '<span class="pk-empty-icon"><i class="bi bi-fingerprint" aria-hidden="true"></i></span>' +
                '<div class="pk-empty-title">No biometric sign-in registered yet</div>' +
                '<div class="pk-empty-sub">Register this device to use its fingerprint or face recognition when signing in.</div>';
            list.appendChild(emptyDiv);
        }
    } catch (err) {
        console.error('Error loading passkeys:', err);
        list.removeAttribute('aria-busy');
        list.innerHTML = '';
        updatePasskeyStatusPill(0, 'error');

        const errDiv = document.createElement('div');
        errDiv.className = 'pk-error';
        errDiv.setAttribute('role', 'status');
        errDiv.setAttribute('data-alert-required', 'true');

        const copy = document.createElement('div');
        copy.className = 'pk-error-copy';
        copy.innerHTML = '<i class="bi bi-exclamation-circle-fill" aria-hidden="true"></i><span>Could not load your registered devices right now. Check your connection and try again.</span>';

        const retryBtn = document.createElement('button');
        retryBtn.type = 'button';
        retryBtn.className = 'pk-retry-btn';
        retryBtn.innerHTML = '<i class="bi bi-arrow-clockwise" aria-hidden="true"></i><span>Retry</span>';
        retryBtn.addEventListener('click', () => loadDevices());

        errDiv.append(copy, retryBtn);
        list.appendChild(errDiv);
    }
}

async function removeDevice(credentialId, btn, deviceLabel) {
    const label = deviceLabel || 'this device';
    const currentPassword = await requestPasskeyPassword(label);
    if (!currentPassword) return;

    showPasskeyMessage('', 'info');
    try {
        if (btn) {
            btn.disabled = true;
            btn.textContent = 'Revoking\u2026';
        }
        const res = await fetch('{{ route("webauthn.remove") }}', {
            method: 'DELETE',
            credentials: 'same-origin',
            headers: {
                'Content-Type': 'application/json',
                'Accept': 'application/json',
                'X-CSRF-TOKEN': '{{ csrf_token() }}'
            },
            body: JSON.stringify({
                credential_id: credentialId,
                reason: 'user_revoked',
                current_password: currentPassword
            })
        });
        const data = await res.json().catch(() => ({}));
        if (!res.ok || data.success === false) {
            throw new Error(data.message || 'Could not revoke credential.');
        }
        window.DevicePasskeys?.forgetBrowserPasskey?.(credentialId);
        showPasskeyMessage(data.message || 'Biometric sign-in removed from this device.', 'success');
        if (typeof window.showToast === 'function') {
            window.showToast(data.message || 'Biometric sign-in removed from this device.', 'info');
        }
        await loadDevices();
    } catch (err) {
        if (btn) {
            btn.disabled = false;
            btn.textContent = 'Remove';
        }
        showPasskeyMessage(err.message || 'Could not remove biometric sign-in from this device.', 'error');
        if (typeof window.showToast === 'function') {
            window.showToast(err.message || 'Could not remove biometric sign-in from this device.', 'error');
        }
    }
}

window.addEventListener('pagehide', () => profileRegistration?.abort());

function checkProfilePasskeyWhenVisible() {
    if (!document.hidden && !profileRegistration) refreshProfilePasskeyCapability();
}

document.getElementById('passkeyDeviceNameInput')?.addEventListener('input', (event) => {
    event.target.dataset.edited = 'true';
});

checkProfilePasskeyWhenVisible();
if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', () => loadDevices());
} else {
    loadDevices();
}
window.addEventListener('pageshow', (event) => {
    if (event.persisted) checkProfilePasskeyWhenVisible();
});
document.addEventListener('visibilitychange', checkProfilePasskeyWhenVisible);
</script>
