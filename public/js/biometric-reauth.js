(function () {
    'use strict';

    const script = document.currentScript;
    const endpoint = script.dataset.verifyUrl;
    const revokeEndpoint = script.dataset.revokeUrl;
    const csrf = document.querySelector('meta[name="csrf-token"]')?.content || script.dataset.csrf;
    const pending = new Map();
    const grants = new Map();

    const EYE_OPEN_SVG = '<svg class="eye-svg eye-svg--show" viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" hidden><path d="M2 12s3.6-7 10-7 10 7 10 7-3.6 7-10 7-10-7-10-7Z"/><circle cx="12" cy="12" r="3"/></svg>';
    const EYE_OFF_SVG = '<svg class="eye-svg eye-svg--hide" viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M10.733 5.076a10.744 10.744 0 0 1 11.205 6.575 1 1 0 0 1 0 .696 10.747 10.747 0 0 1-1.444 2.49"/><path d="M14.084 14.158a3 3 0 0 1-4.242-4.242"/><path d="M17.479 17.499a10.75 10.75 0 0 1-15.417-5.151 1 1 0 0 1 0-.696 10.75 10.75 0 0 1 4.446-5.143"/><path d="m2 2 20 20"/></svg>';

    function cacheGrant(scope, data) {
        if (!data?.success || data.scope !== scope || typeof data.token !== 'string' || !data.token) return null;
        const expiresAt = Number(data.expires_at) * 1000;
        if (!Number.isFinite(expiresAt) || expiresAt <= Date.now()) return null;
        const grant = { token: data.token, expiresAt };
        grants.set(scope, grant);
        return grant;
    }

    async function requestGrant(scope, password, signal) {
        const response = await fetch(endpoint, {
            method: 'POST', credentials: 'same-origin', signal,
            headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': csrf },
            body: JSON.stringify(password ? { scope, current_password: password } : { scope }),
        });
        const data = await response.json().catch(() => ({}));
        return { response, data };
    }

    function showConfirmation(action, scope, noticeMessage = '') {
        return new Promise(resolve => {
            const dialog = document.createElement('dialog');
            dialog.className = 'pk-reauth-dialog';
            dialog.setAttribute('aria-labelledby', 'biometricReauthTitle');
            dialog.style.cssText = 'width:min(92vw,420px);border:1px solid var(--sf-border-strong,#514047);border-radius:18px;padding:0;background:var(--sf-surface-2,#21171b);color:var(--sf-text,#fff);box-shadow:0 24px 80px #0009';
            dialog.innerHTML = `<form style="padding:22px;display:grid;gap:14px">
                <div>
                    <h2 id="biometricReauthTitle" style="font-size:1.15rem;margin:0 0 6px">Verify Your Identity</h2>
                    <p data-description style="margin:0;font-size:.9rem;opacity:.82"></p>
                </div>
                <p data-notice role="status" hidden style="margin:0;padding:10px 12px;border-radius:10px;background:rgba(245,158,11,0.12);border:1px solid rgba(251,191,36,0.35);color:#fde68a;font-size:.84rem;line-height:1.45"></p>
                <label style="display:grid;gap:6px;font-size:.88rem;font-weight:600">Account password
                    <span style="position:relative;display:flex;align-items:center;width:100%">
                        <input type="password" autocomplete="current-password" maxlength="1024" required data-pw-toggle-enhanced="1"
                               style="width:100%;box-sizing:border-box;font-size:16px;padding:11px 44px 11px 12px;border:1px solid #79646d;border-radius:9px;background:#190f13;color:#fff">
                        <button type="button" data-toggle data-pw-toggle="1" aria-label="Show password" title="Show password" aria-pressed="false"
                                style="position:absolute;right:4px;top:50%;transform:translateY(-50%);width:38px;height:38px;border:0;border-radius:8px;background:transparent;color:rgba(232,221,213,0.82);display:inline-flex;align-items:center;justify-content:center;cursor:pointer;padding:0">
                            ${EYE_OPEN_SVG}${EYE_OFF_SVG}
                        </button>
                    </span>
                </label>
                <p data-error role="alert" hidden style="color:#fda4af;margin:0;font-size:.86rem;line-height:1.45"></p>
                <div style="display:flex;justify-content:flex-end;gap:8px">
                    <button type="button" data-cancel style="min-height:44px;padding:8px 14px;border-radius:9px;background:transparent;color:inherit;border:1px solid #79646d;cursor:pointer">Cancel</button>
                    <button type="submit" style="min-height:44px;padding:8px 16px;border-radius:9px;background:#be123c;color:white;border:0;font-weight:600;cursor:pointer">Continue</button>
                </div>
            </form>`;

            dialog.querySelector('[data-description]').textContent = 'Enter your current account password to ' + action + '.';
            const notice = dialog.querySelector('[data-notice]');
            if (notice && noticeMessage) {
                notice.textContent = noticeMessage;
                notice.hidden = false;
            }

            const form = dialog.querySelector('form');
            const input = form.querySelector('input');
            const toggleBtn = form.querySelector('[data-toggle]');
            const submit = form.querySelector('[type=submit]');
            const error = form.querySelector('[data-error]');
            const controller = new AbortController();
            let result = null;
            let closed = false;

            const syncToggleVisual = () => {
                const isVisible = input.type === 'text';
                const showSvg = toggleBtn.querySelector('.eye-svg--show');
                const hideSvg = toggleBtn.querySelector('.eye-svg--hide');
                if (showSvg && hideSvg) {
                    if (isVisible) {
                        showSvg.removeAttribute('hidden');
                        hideSvg.setAttribute('hidden', '');
                    } else {
                        showSvg.setAttribute('hidden', '');
                        hideSvg.removeAttribute('hidden');
                    }
                }
                const label = isVisible ? 'Hide password' : 'Show password';
                toggleBtn.setAttribute('aria-label', label);
                toggleBtn.setAttribute('title', label);
                toggleBtn.setAttribute('aria-pressed', isVisible ? 'true' : 'false');
            };

            const flipVisibility = (event) => {
                if (event) {
                    event.preventDefault();
                    event.stopPropagation();
                }
                const wasFocused = document.activeElement === input;
                const currentValue = input.value;
                let start = null;
                let end = null;
                try {
                    start = input.selectionStart;
                    end = input.selectionEnd;
                } catch (_) {}

                input.type = input.type === 'password' ? 'text' : 'password';
                if (input.value !== currentValue) input.value = currentValue;
                syncToggleVisual();

                if (wasFocused) {
                    try {
                        input.focus({ preventScroll: true });
                        if (start !== null && end !== null) input.setSelectionRange(start, end);
                    } catch (_) {}
                }
            };

            // Keep mobile virtual keyboard open on touch while still supporting keyboard/programmatic clicks.
            toggleBtn.addEventListener('pointerdown', (e) => {
                if (e.button !== undefined && e.button !== 0) return;
                toggleBtn._suppressNextClick = true;
                setTimeout(() => { toggleBtn._suppressNextClick = false; }, 400);
                flipVisibility(e);
            });
            toggleBtn.addEventListener('click', (e) => {
                if (toggleBtn._suppressNextClick) {
                    toggleBtn._suppressNextClick = false;
                    e.preventDefault();
                    return;
                }
                flipVisibility(e);
            });

            const finish = () => {
                if (closed) return;
                closed = true;
                controller.abort();
                input.value = '';
                dialog.remove();
                resolve(result);
            };
            const close = () => { if (dialog.close && dialog.open) dialog.close(); else finish(); };
            dialog.addEventListener('close', finish, { once: true });
            dialog.addEventListener('cancel', () => { result = null; });
            form.querySelector('[data-cancel]').onclick = close;

            form.onsubmit = async event => {
                event.preventDefault();
                if (submit.disabled || !form.reportValidity()) return;
                submit.disabled = true;
                window.Motion?.busy(submit, 'Checking…');
                error.hidden = true;
                try {
                    const { response, data } = await requestGrant(scope, input.value, controller.signal);
                    if (!response.ok || !cacheGrant(scope, data)) {
                        if (response.status === 401 || response.redirected) {
                            throw new Error('Your sign-in session expired. Sign in again, then retry this action.');
                        }
                        if (data.code === 'REAUTHENTICATION_FAILED') {
                            throw new Error(data.message || 'The password you entered is incorrect. Please try again.');
                        }
                        throw new Error(data.message || 'Verification failed. Please try again.');
                    }
                    result = data.token;
                    close();
                } catch (err) {
                    if (!controller.signal.aborted) {
                        error.textContent = err.message || 'The password you entered is incorrect. Please try again.';
                        error.hidden = false;
                        input.value = '';
                        input.focus();
                    }
                } finally {
                    window.Motion?.idle(submit);
                    submit.disabled = false;
                }
            };

            document.body.appendChild(dialog);
            if (dialog.showModal) dialog.showModal();
            else { dialog.setAttribute('open', ''); dialog.setAttribute('aria-modal', 'true'); }
            input.focus();
        });
    }

    async function obtainAuthorization(action, scope) {
        if (typeof scope !== 'string' || !scope) {
            throw new Error('This sensitive action is missing its authorization scope. Refresh and try again.');
        }
        const cached = grants.get(scope);
        if (cached && cached.expiresAt > Date.now() + 1000) return cached.token;
        grants.delete(scope);

        let expiredNotice = '';
        try {
            const { response, data } = await requestGrant(scope, null);
            const grant = cacheGrant(scope, data);
            if (response.ok && grant) return grant.token;
            if (response.status === 401 || response.redirected) {
                window.showToast?.('Your sign-in session expired. Sign in again, then retry this action.', 'error');
                return null;
            }
            if (data.code === 'REAUTHORIZATION_EXPIRED') {
                expiredNotice = data.message || 'Your verification session has expired. Please verify your identity again.';
            } else if (!['REAUTHENTICATION_REQUIRED', 'REAUTHORIZATION_REVOKED'].includes(data.code)) {
                throw new Error(data.message || 'Could not check your authorization. Please retry.');
            }
        } catch (error) {
            if (error instanceof TypeError) {
                window.showToast?.('Could not reach the server. Check your connection and retry.', 'error');
                return null;
            }
            window.showToast?.(error instanceof Error && error.message
                ? error.message : 'Could not check your authorization. Please retry.', 'error');
            return null;
        }

        return showConfirmation(action || 'complete this sensitive action', scope, expiredNotice);
    }

    window.requestBiometricAuthorization = function (action = 'manage biometric authentication', scope = 'webauthn.register') {
        const existing = pending.get(scope);
        if (existing) return existing;
        const request = obtainAuthorization(action, scope).finally(() => pending.delete(scope));
        pending.set(scope, request);
        return request;
    };

    // Kept as a compatibility alias while older page fragments are updated.
    window.requestBiometricPassword = window.requestBiometricAuthorization;

    window.invalidateBiometricAuthorization = function (scope, token) {
        const grant = grants.get(scope);
        if (grant && (!token || grant.token === token)) grants.delete(scope);
    };

    window.revokeBiometricAuthorization = async function (scope) {
        const grant = grants.get(scope);
        if (!grant || !revokeEndpoint) return false;
        try {
            const response = await fetch(revokeEndpoint, {
                method: 'POST', credentials: 'same-origin',
                headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': csrf,
                    'X-Biometric-Authorization': grant.token },
                body: JSON.stringify({ scope }),
            });
            const data = await response.json().catch(() => ({}));
            if (!response.ok || !data.success) {
                if (['REAUTHORIZATION_EXPIRED', 'REAUTHORIZATION_REVOKED'].includes(data.code)
                    && grants.get(scope)?.token === grant.token) grants.delete(scope);
                return false;
            }
            if (grants.get(scope)?.token === grant.token) grants.delete(scope);
            return true;
        } catch (_) {
            return false;
        }
    };

    document.addEventListener('submit', async event => {
        if (event.defaultPrevented) return;
        const form = event.target.closest('form[data-biometric-reauth]');
        if (!form || form.dataset.verified === '1') return;
        event.preventDefault();
        const scope = form.dataset.biometricReauthScope;
        const token = await window.requestBiometricAuthorization(form.dataset.biometricReauth, scope);
        if (!token) return;
        let field = form.querySelector('[name="_biometric_reauth_token"]');
        if (!field) {
            field = document.createElement('input');
            field.type = 'hidden';
            field.name = '_biometric_reauth_token';
            form.appendChild(field);
        }
        field.value = token;
        form.dataset.verified = '1';
        // The admin "Are you sure?" pop-up already ran before the password prompt.
        if (form.hasAttribute('data-af-confirm')) form.dataset.afConfirmed = '1';
        form.requestSubmit();
    });
})();
