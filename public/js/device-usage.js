(function () {
    'use strict';
    var dialog = document.getElementById('deviceUsageDialog');
    if (!dialog) return;
    const form = dialog.querySelector('form');
    const list = dialog.querySelector('[data-device-list]');
    const error = dialog.querySelector('[data-device-error]');
    const authorize = dialog.querySelector('[data-authorize]');
    const submit = form.querySelector('[type=submit]');
    const close = dialog.querySelector('[data-close]');
    const csrf = form.elements._token.value;
    let saving = false;
    let revokeId = null;
    let current = null;
    let early = null;

    // Get the device's part ready while the password is typed, so Authorize has less to wait for.
    // The server's challenge lasts 90 seconds; an older one is not used.
    function prepareProof() {
        if (revokeId || saving || (early && Date.now() - early.at < 60000)) return;
        const controller = new AbortController();
        const timeout = setTimeout(() => controller.abort(), 45000);
        const entry = { at: Date.now() };
        entry.proof = window.LoginDevice.proof(dialog.dataset.challenge, 'authorize', csrf, controller.signal)
            .catch(() => null).finally(() => clearTimeout(timeout));
        early = entry;
    }

    async function deviceProof(signal) {
        const ready = early && Date.now() - early.at < 60000 ? await early.proof : null;
        early = null;
        return ready || window.LoginDevice.proof(dialog.dataset.challenge, 'authorize', csrf, signal);
    }

    function showError(message) {
        error.textContent = message;
        error.hidden = false;
    }

    function showForm(device) {
        revokeId = device?.id || null;
        form.reset();
        form.hidden = false;
        list.hidden = authorize.hidden = error.hidden = true;
        form.querySelector('[data-name]').hidden = form.elements.label.disabled = !!device;
        form.querySelector('[data-confirm]').textContent = device
            ? 'Revoke “' + device.label + '”? ' + (device.id === current
                ? 'You’ll be signed out of this device.' : 'That device will need to sign in again.')
            : 'This won’t change your attendance device.';
        submit.textContent = device ? 'Revoke device' : 'Authorize device';
        close.textContent = 'Cancel';
        (device ? form.elements.password : form.elements.label).focus();
    }

    async function loadDevices() {
        list.hidden = false;
        list.textContent = 'Checking devices…';
        authorize.hidden = dialog.dataset.mode === 'personal';
        try {
            const response = await fetch(dialog.dataset.list, { cache: 'no-store', headers: { Accept: 'application/json' } });
            if (!response.ok) throw new Error();
            const data = await response.json();
            current = data.current;
            list.textContent = data.devices.length ? '' : 'No authorized devices yet.';
            for (const device of data.devices) {
                const row = document.createElement('div');
                row.className = 'device-usage-list-item';
                const name = document.createElement('div');
                name.textContent = device.label;
                const seen = document.createElement('small');
                const registeredOn = device.created_at ? new Date(device.created_at).toLocaleDateString() : '';
                const lastUsedOn = device.last_used_at ? new Date(device.last_used_at).toLocaleDateString() : '';
                seen.textContent = (device.id === current ? 'This device · Authorized · ' : 'Authorized · ') +
                    (registeredOn ? 'Registered ' + registeredOn + ' · ' : '') +
                    'Last used ' + lastUsedOn;
                const button = document.createElement('button');
                button.type = 'button';
                button.className = 'device-secondary';
                button.textContent = 'Revoke';
                button.setAttribute('aria-label', 'Revoke ' + device.label);
                button.addEventListener('click', () => showForm(device));
                name.append(seen);
                row.append(name, button);
                list.append(row);
            }
            if (form.hidden) authorize.hidden = !!current;
        } catch {
            list.textContent = 'Could not load your devices. Close and reopen to retry.';
        }
    }

    function open() {
        if (dialog.open) return;
        dialog.showModal();
        loadDevices();
    }
    authorize.addEventListener('click', () => showForm(null));
    form.elements.password.addEventListener('focus', prepareProof);
    close.addEventListener('click', () => {
        if (form.hidden) return dialog.close();
        form.reset();
        form.hidden = error.hidden = true;
        close.textContent = 'Close';
        list.hidden = false;
        authorize.hidden = !!current;
    });
    dialog.addEventListener('cancel', event => { if (saving) event.preventDefault(); });
    dialog.addEventListener('close', () => {
        form.reset();
        form.hidden = error.hidden = true;
        close.textContent = 'Close';
        list.textContent = '';
    });
    form.addEventListener('submit', async event => {
        event.preventDefault();
        if (saving) return;
        saving = submit.disabled = close.disabled = true;
        const submitText = submit.textContent;
        let reloading = false;
        submit.textContent = revokeId ? 'Revoking…' : 'Authorizing…';
        error.hidden = true;
        const password = form.elements.password.value;
        form.elements.password.value = '';
        const controller = new AbortController();
        const timeout = setTimeout(() => controller.abort(), 45000);
        try {
            const signed = revokeId ? null : await deviceProof(controller.signal);
            if (!revokeId && !signed) {
                showError('Use HTTPS and enable browser storage to authorize this device.');
                return;
            }
            const response = await fetch(revokeId ? dialog.dataset.list + '/' + revokeId : form.action, {
                method: revokeId ? 'DELETE' : 'POST', credentials: 'same-origin', signal: controller.signal,
                headers: { 'X-CSRF-TOKEN': csrf, Accept: 'application/json', 'Content-Type': 'application/json' },
                body: JSON.stringify(revokeId ? { password } : { password, label: form.elements.label.value, ...signed })
            });
            if (response.status === 401 || response.status === 419) return endLocalSession();
            const data = await response.json();
            if (!response.ok) {
                showError(response.status === 429 ? 'Too many attempts. Try again in a minute.' :
                    data.message || 'Check your password and try again.');
                return;
            }
            if (data.signed_out) return endLocalSession();
            if (revokeId) {
                close.textContent = 'Close';
                form.hidden = true;
                await loadDevices();
            } else {
                // Stay busy until the new page shows, so a finished step never looks like nothing happened.
                reloading = true;
                submit.textContent = 'Authorized. Reloading…';
                window.studentSettingsRememberReturn?.();
                location.reload();
            }
        } catch {
            showError('Could not confirm this change. Check your connection and browser storage, then try again.');
        } finally {
            clearTimeout(timeout);
            if (!reloading) {
                saving = submit.disabled = close.disabled = false;
                submit.textContent = submitText;
            }
        }
    });
    document.addEventListener('click', event => {
        if (event.target.closest('[data-device-usage-open]')) {
            event.preventDefault();
            open();
        }
    });
    if (dialog.dataset.prompt === '1') {
        const url = new URL(location.href);
        url.searchParams.delete('manage_devices');
        history.replaceState(history.state, '', url);
        open();
    }

    var lastSent = Date.now();
    var expiryTimer;
    // When the server last said this session ends. Unknown until the first successful check.
    var sessionEndsAt = Infinity;
    function checkSession() {
        clearTimeout(expiryTimer);
        var controller = new AbortController();
        var requestTimeout = setTimeout(function () { controller.abort(); }, 10000);
        return fetch('/device-usage/status', { credentials: 'same-origin', cache: 'no-store', signal: controller.signal, headers: { 'Accept': 'application/json' } })
            .then(function (response) {
                if (response.status === 401 || response.status === 419) return null;
                if (!response.ok) throw new Error('Status check unavailable');
                return response.json();
            }).then(function (status) {
                // Only the server can say that the person is signed out or is someone else.
                if (!status || String(status.user_id) !== dialog.dataset.accountId) return endLocalSession();
                sessionEndsAt = Date.now() + status.remaining_seconds * 1000;
                if (!saving && status.mode !== dialog.dataset.mode) return location.reload();
                document.documentElement.style.visibility = '';
                clearTimeout(expiryTimer);
                expiryTimer = setTimeout(function () {
                    if (status.remaining_seconds <= 60) document.documentElement.style.visibility = 'hidden';
                    checkSession();
                }, Math.max(1000, Math.min(60000, status.remaining_seconds * 1000 + 250)));
            }).catch(function () {
                // A server or network problem is not a sign-out: keep the page and try again.
                // Once the known end time has passed, still close it to protect a shared device.
                if (Date.now() >= sessionEndsAt) return endLocalSession();
                if (document.visibilityState !== 'hidden') document.documentElement.style.visibility = '';
                clearTimeout(expiryTimer);
                expiryTimer = setTimeout(checkSession, Math.max(1000, Math.min(15000, sessionEndsAt - Date.now() + 250)));
            }).finally(function () { clearTimeout(requestTimeout); });
    }
    checkSession();
    document.addEventListener('visibilitychange', function () {
        if (document.visibilityState === 'hidden') document.documentElement.style.visibility = 'hidden';
        else checkSession();
    });
    function activity(event) {
        if (saving || !event.isTrusted || document.visibilityState !== 'visible' || Date.now() - lastSent < 60000) return;
        var token = document.querySelector('meta[name="csrf-token"]')?.content;
        if (!token) return;
        lastSent = Date.now();
        fetch('/device-usage/activity', {
            method: 'POST', credentials: 'same-origin', cache: 'no-store',
            headers: { 'X-CSRF-TOKEN': token, 'Accept': 'application/json' }
        }).then(function (response) {
            if (response.status === 401 || response.status === 419) endLocalSession();
            else if (response.ok) checkSession();
        }).catch(function () {});
    }
    ['pointerdown', 'keydown', 'touchstart'].forEach(function (type) {
        document.addEventListener(type, activity, { passive: true });
    });
    // A history restoration must recheck the server session before showing account data.
    window.addEventListener('pageshow', function (event) {
        if (event.persisted) location.reload();
    });
    document.addEventListener('submit', function (event) {
        if (event.target.matches('form[action$="/logout"]')) {
            try {
                ['attendance_saved_accounts', 'attendance_saved_identifier', 'attendance_remember_identifier',
                    'attendance_browser_passkeys'].forEach(function (key) { localStorage.removeItem(key); });
                Object.keys(localStorage).filter(function (key) { return key.indexOf('parentSelectedChild:') === 0; })
                    .forEach(function (key) { localStorage.removeItem(key); });
                sessionStorage.clear();
            } catch (_) {}
        }
    });
    function clearLocalHints() {
        try {
            ['attendance_saved_accounts', 'attendance_saved_identifier', 'attendance_remember_identifier',
                'attendance_browser_passkeys'].forEach(function (key) { localStorage.removeItem(key); });
            Object.keys(localStorage).filter(function (key) { return key.indexOf('parentSelectedChild:') === 0; })
                .forEach(function (key) { localStorage.removeItem(key); });
            sessionStorage.clear();
            localStorage.setItem('attendance_logout_event', String(Date.now()));
        } catch (_) {}
    }
    function clearRosterCache() {
        return new Promise(function (resolve) {
            if (!window.indexedDB) { resolve(); return; }
            var request = indexedDB.open('offline_attendance_db');
            var timeout = setTimeout(resolve, 1500);
            function done() { clearTimeout(timeout); resolve(); }
            request.onupgradeneeded = function () { request.transaction.abort(); };
            request.onerror = done;
            request.onsuccess = function () {
                var db = request.result;
                if (!db.objectStoreNames.contains('roster_cache')) { db.close(); done(); return; }
                var tx = db.transaction('roster_cache', 'readwrite');
                tx.objectStore('roster_cache').clear();
                tx.oncomplete = tx.onerror = tx.onabort = function () { db.close(); done(); };
            };
        });
    }
    function logout() {
        clearLocalHints();
        document.documentElement.style.visibility = 'hidden';
        clearRosterCache().finally(function () { document.getElementById('globalLogoutForm')?.submit(); });
    }
    function endLocalSession() {
        clearLocalHints();
        document.documentElement.style.visibility = 'hidden';
        clearRosterCache().finally(function () { location.replace('/login'); });
    }
    var logoutConfirm = document.getElementById('confirmLogoutModalBtn');
    if (logoutConfirm) logoutConfirm.addEventListener('click', function (event) {
        if (!document.getElementById('globalLogoutForm')) return;
        event.preventDefault();
        event.stopImmediatePropagation();
        logout();
    }, true);
    window.addEventListener('storage', function (event) {
        if (event.key === 'attendance_logout_event') {
            document.documentElement.style.visibility = 'hidden';
            clearRosterCache().finally(function () { location.replace('/login'); });
        }
    });
})();
