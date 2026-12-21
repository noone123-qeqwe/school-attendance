(() => {
    'use strict';

    // Only a non-exportable signing key and its public counterpart live here.
    // No username, password, session token or saved account list is stored.
    const algorithm = 'RSASSA-PKCS1-v1_5';
    const DEBOUNCE_MS = 250;

    function supportsDeviceCrypto() {
        return Boolean(window.isSecureContext && window.crypto?.subtle && window.indexedDB);
    }

    function storage(save) {
        return new Promise((resolve, reject) => {
            let open;
            try {
                open = indexedDB.open('attendance-login-device', 1);
            } catch (error) {
                reject(error);
                return;
            }
            open.onupgradeneeded = () => open.result.createObjectStore('keys');
            open.onerror = open.onblocked = () => reject(new Error('Device storage unavailable'));
            open.onsuccess = () => {
                const db = open.result;
                try {
                    const tx = db.transaction('keys', save ? 'readwrite' : 'readonly');
                    const store = tx.objectStore('keys');
                    const request = save ? store.add(save, 'browser') : store.get('browser');
                    tx.oncomplete = () => resolve(save || request.result);
                    tx.onabort = () => reject(new Error('Device key unavailable'));
                } catch (error) { reject(error); }
                finally { db.close(); }
            };
        });
    }

    async function browserKey(create) {
        if (!supportsDeviceCrypto()) return null;
        const key = await storage();
        if (key || !create) return key;
        const pair = await crypto.subtle.generateKey({
            name: algorithm, modulusLength: 2048, publicExponent: new Uint8Array([1, 0, 1]), hash: 'SHA-256'
        }, false, ['sign', 'verify']);
        return storage(pair);
    }

    async function post(url, body, csrf, signal) {
        const result = await fetch(url, {
            method: 'POST', credentials: 'same-origin', cache: 'no-store', signal,
            headers: { 'X-CSRF-TOKEN': csrf, Accept: 'application/json', 'Content-Type': 'application/json' },
            body: JSON.stringify(body)
        });
        if (!result.ok) throw new Error('Device check unavailable');
        return result.json();
    }

    async function proof(url, purpose, csrf, signal) {
        const pair = await browserKey(purpose === 'authorize');
        if (!pair || pair.privateKey.extractable) return null;
        const { challenge } = await post(url, { purpose }, csrf, signal);
        if (!/^[a-f0-9]{64}$/.test(challenge)) return null;
        const signature = await crypto.subtle.sign(algorithm, pair.privateKey, new TextEncoder().encode(challenge));
        const key = await crypto.subtle.exportKey('spki', pair.publicKey);
        const encode = buffer => btoa(String.fromCharCode(...new Uint8Array(buffer)));
        return { challenge, public_key: encode(key), signature: encode(signature) };
    }

    window.LoginDevice = { proof };
    const form = document.getElementById('loginForm');
    if (!form) return;

    const identifier = form.elements.identifier;
    const checkbox = form.elements.remember;
    const ticket = form.elements.device_ticket;
    const hint = document.getElementById('temporarySession');
    const choice = document.getElementById('rememberChoice');
    const statusBox = document.getElementById('loginDeviceStatus');
    const statusIcon = document.getElementById('loginDeviceStatusIcon');
    const statusTitle = document.getElementById('loginDeviceStatusTitle');
    const statusDesc = document.getElementById('loginDeviceStatusDesc');
    const challengeUrl = form.dataset.deviceUrl;
    const endpoint = name => challengeUrl.replace(/challenge$/, name);
    const csrf = form.elements._token.value;

    let current = '';
    let lastAccount = '';
    let resolvedAccount = '';
    let desiredRemember = false;
    let expires = 0;
    let state = 'idle';
    let seq = 0;
    let timer;
    let pending;

    const ICONS = {
        personal: '<svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round"><path d="m5 12 5 5 9-10"/></svg>',
        temporary: '<svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"><path d="M12 9v4"/><path d="M12 17h.01"/><path d="M10.3 3.9 1.8 18a2 2 0 0 0 1.7 3h17a2 2 0 0 0 1.7-3L13.7 3.9a2 2 0 0 0-3.4 0Z"/></svg>',
        unavailable: '<svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="9"/><path d="m15 9-6 6"/><path d="m9 9 6 6"/></svg>',
    };

    function clearAuthorizationCredentials() {
        current = '';
        expires = 0;
        checkbox.checked = false;
        ticket.value = '';
        checkbox.disabled = true;
        ticket.disabled = true;
    }

    function clearClientAccountHints() {
        const fpMessage = document.getElementById('fpMessage');
        if (fpMessage) {
            fpMessage.textContent = '';
            fpMessage.style.display = 'none';
        }
        const passkeyAvailability = document.getElementById('passkeyAvailability');
        if (passkeyAvailability) {
            passkeyAvailability.textContent = '';
            passkeyAvailability.hidden = true;
        }
        document.dispatchEvent(new CustomEvent('login-device:account-changed', {
            detail: { identifier: identifier.value.trim() }
        }));
    }

    function renderStatus(nextState, customTitle, customDesc) {
        state = nextState;

        if (nextState === 'idle') {
            clearAuthorizationCredentials();
            desiredRemember = false;
            choice.hidden = false;
            checkbox.disabled = false;
            checkbox.checked = false;
            hint.textContent = 'Temporary Session';
            hint.hidden = true;
            if (statusBox) {
                statusBox.dataset.deviceState = 'idle';
                statusBox.hidden = true;
            }
            return;
        }

        if (nextState === 'checking') {
            clearAuthorizationCredentials();
            choice.hidden = true;
            hint.hidden = true;
            if (statusBox) {
                statusBox.dataset.deviceState = 'checking';
                if (statusIcon) statusIcon.innerHTML = '';
                if (statusTitle) statusTitle.textContent = customTitle || 'Checking Device';
                if (statusDesc) statusDesc.textContent = customDesc || 'Verifying whether this device is authorized under your account…';
                statusBox.hidden = false;
            }
            return;
        }

        if (nextState === 'personal') {
            choice.hidden = false;
            checkbox.disabled = false;
            checkbox.checked = desiredRemember;
            ticket.disabled = false;
            hint.hidden = true;
            if (statusBox) {
                statusBox.dataset.deviceState = 'personal';
                if (statusIcon) statusIcon.innerHTML = ICONS.personal;
                if (statusTitle) statusTitle.textContent = 'Personal Device — Recognized';
                if (statusDesc) statusDesc.textContent = 'This device is recognized and authorized under your account. Keep me logged in on this authorized device.';
                statusBox.hidden = false;
            }
            return;
        }

        if (nextState === 'unavailable') {
            clearAuthorizationCredentials();
            choice.hidden = true;
            hint.textContent = 'Temporary Session';
            hint.hidden = false;
            if (statusBox) {
                statusBox.dataset.deviceState = 'unavailable';
                if (statusIcon) statusIcon.innerHTML = ICONS.unavailable;
                if (statusTitle) statusTitle.textContent = 'Device Check Unavailable';
                if (statusDesc) statusDesc.textContent = 'Could not verify device authorization status. Remember me is disabled and your session will be temporary.';
                statusBox.hidden = false;
            }
            return;
        }

        // Default fail-closed state: unrecognized / borrowed device
        clearAuthorizationCredentials();
        choice.hidden = true;
        hint.textContent = 'Temporary Session';
        hint.hidden = false;
        if (statusBox) {
            statusBox.dataset.deviceState = 'temporary';
            if (statusIcon) statusIcon.innerHTML = ICONS.temporary;
            if (statusTitle) statusTitle.textContent = 'Temporary Session — Unrecognized Device';
            if (statusDesc) {
                statusDesc.textContent = "You're using a device that is not registered under your account. Your session will be temporary. Remember to log out after using this device. Additional verification is required before accessing your account.";
            }
            statusBox.hidden = false;
        }
    }

    function check(delay = DEBOUNCE_MS, refresh = false) {
        clearTimeout(timer);
        pending?.abort();
        pending = null;
        const requestSeq = ++seq;
        const account = identifier.value.trim();

        if (account !== lastAccount) {
            // Preserve a user's pre-typed Remember me selection only when transitioning from idle;
            // always wipe Remember me preference when switching between two distinct accounts.
            if (lastAccount !== '' || account === '') {
                desiredRemember = false;
            }
            lastAccount = account;
            clearClientAccountHints();
        }

        if (!account) {
            resolvedAccount = '';
            renderStatus('idle');
            return;
        }

        // Keep an unexpired ticket for the exact same account when quietly refreshing.
        const keepPersonal = refresh && current === account && Date.now() < expires && state === 'personal';
        if (!keepPersonal) {
            resolvedAccount = '';
            renderStatus('checking');
        }

        timer = setTimeout(async () => {
            if (requestSeq !== seq || identifier.value.trim() !== account) return;
            if (!supportsDeviceCrypto()) {
                resolvedAccount = account;
                renderStatus('unavailable');
                return;
            }

            const controller = pending = new AbortController();
            const timeout = setTimeout(() => controller.abort(), 8000);
            try {
                let pair;
                try {
                    pair = await browserKey(false);
                } catch {
                    if (requestSeq === seq && identifier.value.trim() === account) {
                        resolvedAccount = account;
                        renderStatus('unavailable');
                    }
                    return;
                }

                if (requestSeq !== seq || identifier.value.trim() !== account || controller.signal.aborted) return;

                // Browser supports WebCrypto/IndexedDB but has never been authorized by any account.
                if (!pair || pair.privateKey?.extractable) {
                    resolvedAccount = account;
                    renderStatus('temporary');
                    return;
                }

                const { challenge } = await post(challengeUrl, { purpose: 'recognize' }, csrf, controller.signal);
                if (requestSeq !== seq || identifier.value.trim() !== account || controller.signal.aborted) return;
                if (!/^[a-f0-9]{64}$/.test(challenge)) {
                    resolvedAccount = account;
                    renderStatus('unavailable');
                    return;
                }

                const signature = await crypto.subtle.sign(algorithm, pair.privateKey, new TextEncoder().encode(challenge));
                const key = await crypto.subtle.exportKey('spki', pair.publicKey);
                const encode = buffer => btoa(String.fromCharCode(...new Uint8Array(buffer)));
                const data = await post(endpoint('recognize'), {
                    challenge,
                    public_key: encode(key),
                    signature: encode(signature),
                    identifier: account,
                }, csrf, controller.signal);

                if (requestSeq !== seq || pending !== controller || identifier.value.trim() !== account || controller.signal.aborted) {
                    return;
                }

                if (!data || typeof data !== 'object' || !('ticket' in data)) {
                    resolvedAccount = account;
                    renderStatus('unavailable');
                    return;
                }

                if (typeof data.ticket === 'string' && /^[a-f0-9]{64}$/.test(data.ticket)) {
                    const ttlSeconds = Math.max(60, Number(data.expires_in) || 300);
                    current = account;
                    resolvedAccount = account;
                    expires = Date.now() + ttlSeconds * 1000;
                    ticket.value = data.ticket;
                    renderStatus('personal');
                    timer = setTimeout(() => check(0, true), Math.max(15000, (ttlSeconds - 30) * 1000));
                } else {
                    resolvedAccount = account;
                    renderStatus('temporary');
                }
            } catch {
                if (requestSeq === seq && pending === controller && identifier.value.trim() === account) {
                    resolvedAccount = account;
                    renderStatus('unavailable');
                }
            } finally {
                clearTimeout(timeout);
                if (pending === controller) pending = null;
            }
        }, delay);
    }

    window.LoginDevice.options = account => {
        if (!current || current !== String(account || '').trim() || Date.now() >= expires) {
            return { remember: false };
        }
        return { device_ticket: ticket.value, remember: Boolean(checkbox.checked) };
    };
    window.LoginDevice.state = () => state;
    window.LoginDevice.recheck = () => check(0, false);

    checkbox.addEventListener('change', () => {
        if (state === 'idle' || state === 'personal') {
            desiredRemember = Boolean(checkbox.checked);
        }
    });

    identifier.addEventListener('input', () => check(DEBOUNCE_MS, false));
    identifier.addEventListener('change', () => check(0, true));
    identifier.addEventListener('blur', () => {
        const account = identifier.value.trim();
        if (account && (state === 'checking' || resolvedAccount !== account)) {
            check(0, true);
        }
    });

    form.addEventListener('submit', () => {
        if (!window.LoginDevice.options(identifier.value).device_ticket) {
            clearAuthorizationCredentials();
        }
        pending?.abort();
        clearTimeout(timer);
    });

    window.addEventListener('pageshow', event => {
        if (event.persisted) {
            identifier.value = form.elements.password.value = '';
            check(0, false);
        }
    });

    document.addEventListener('visibilitychange', () => {
        if (document.hidden) clearTimeout(timer);
        else if (identifier.value.trim()) check(0, true);
    });

    async function resume() {
        // Keep a typed account from racing automatic resume on a shared browser.
        const controller = new AbortController();
        const timeout = setTimeout(() => controller.abort(), 10000);
        form.inert = true;
        renderStatus('checking', 'Resuming Session', 'Verifying your authorized personal device…');
        try {
            const signed = await proof(challengeUrl, 'resume', csrf, controller.signal);
            const data = await post(endpoint('resume'), signed || {}, csrf, controller.signal);
            if (data.resumed) {
                location.replace(data.redirect);
                return;
            }
        } catch { /* Ordinary sign-in remains available. */ }
        finally { clearTimeout(timeout); }
        form.inert = false;
        renderStatus('idle');
        if (identifier.value.trim()) check(0, false);
    }

    renderStatus('idle');
    if (form.dataset.resume === '1') resume();
    else if (identifier.value.trim()) check(0, false);
})();
