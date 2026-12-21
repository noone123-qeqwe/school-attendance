(() => {
    'use strict';

    // Only a non-exportable signing key and its public counterpart live here.
    // No username, password, session token or saved account list is stored.
    const algorithm = 'RSASSA-PKCS1-v1_5';
    function storage(save) {
        return new Promise((resolve, reject) => {
            const open = indexedDB.open('attendance-login-device', 1);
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
        if (!window.isSecureContext || !window.crypto?.subtle || !window.indexedDB) return null;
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
    const challengeUrl = form.dataset.deviceUrl;
    const endpoint = name => challengeUrl.replace(/challenge$/, name);
    const csrf = form.elements._token.value;
    let current = '', expires = 0, timer, pending;

    function reset() {
        current = '';
        expires = 0;
        checkbox.checked = false;
        ticket.value = '';
        checkbox.disabled = ticket.disabled = choice.hidden = true;
        hint.hidden = false;
    }

    function check(delay = 300, refresh = false) {
        clearTimeout(timer);
        pending?.abort();
        const account = identifier.value.trim();
        if (!refresh || current !== account || Date.now() >= expires) reset();
        if (!account) return;
        timer = setTimeout(async () => {
            const controller = pending = new AbortController();
            const timeout = setTimeout(() => controller.abort(), 8000);
            try {
                const signed = await proof(challengeUrl, 'recognize', csrf, controller.signal);
                const data = signed && await post(endpoint('recognize'), { ...signed, identifier: account }, csrf, controller.signal);
                if (pending !== controller || identifier.value.trim() !== account) return;
                if (!data?.ticket || controller.signal.aborted) return reset();
                current = account;
                expires = Date.now() + data.expires_in * 1000;
                ticket.value = data.ticket;
                checkbox.disabled = ticket.disabled = choice.hidden = false;
                hint.hidden = true;
                timer = setTimeout(() => check(0, true), (data.expires_in - 30) * 1000);
            } catch {
                if (pending === controller) reset();
            } finally { clearTimeout(timeout); }
        }, delay);
    }

    window.LoginDevice.options = account => {
        if (!current || current !== account.trim() || Date.now() >= expires) return { remember: false };
        return { device_ticket: ticket.value, remember: checkbox.checked };
    };
    identifier.addEventListener('input', () => check());
    identifier.addEventListener('change', () => check(0, true));
    form.addEventListener('submit', () => {
        if (!window.LoginDevice.options(identifier.value).device_ticket) reset();
        pending?.abort();
        clearTimeout(timer);
    });
    window.addEventListener('pageshow', event => {
        if (event.persisted) {
            identifier.value = form.elements.password.value = '';
            check();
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
        const text = hint.textContent;
        form.inert = true;
        hint.textContent = 'Resuming your session…';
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
        hint.textContent = text;
        check();
    }

    reset();
    if (form.dataset.resume === '1') resume();
    else check();
})();
