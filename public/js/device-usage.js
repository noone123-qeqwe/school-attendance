(function () {
    'use strict';
    var dialog = document.getElementById('deviceUsageDialog');
    if (!dialog) return;
    var personal = dialog.querySelector('.device-usage-personal');
    var form = dialog.querySelector('form');
    if (dialog.dataset.retry === '1') form.querySelector('[value="personal"]').checked = true;
    function update() {
        var selected = form.querySelector('[name="mode"]:checked')?.value === 'personal';
        personal.hidden = !selected;
        personal.querySelectorAll('input').forEach(function (input) {
            input.disabled = !selected;
            if (!selected) input.value = input.type === 'password' ? '' : input.value;
            if (!selected && input.type === 'checkbox') input.checked = false;
        });
    }
    function open() {
        if (dialog.open) return;
        update();
        if (typeof dialog.showModal === 'function') dialog.showModal();
        else dialog.setAttribute('open', '');
    }
    form.addEventListener('change', update);
    document.addEventListener('click', function (event) {
        if (event.target.closest('[data-device-usage-open]')) {
            event.preventDefault();
            open();
        }
    });
    // Escape keeps the already active temporary session.
    update();
    if (dialog.dataset.prompt === '1') open();

    var lastSent = Date.now();
    var expiryTimer;
    function checkSession() {
        clearTimeout(expiryTimer);
        return fetch('/device-usage/status', { credentials: 'same-origin', cache: 'no-store', headers: { 'Accept': 'application/json' } })
            .then(function (response) {
                if (!response.ok) throw new Error('Session unavailable');
                return response.json();
            }).then(function (status) {
                if (String(status.user_id) !== dialog.dataset.accountId) throw new Error('Account changed');
                document.documentElement.style.visibility = '';
                expiryTimer = setTimeout(function () {
                    document.documentElement.style.visibility = 'hidden';
                    checkSession();
                }, Math.max(1000, status.remaining_seconds * 1000 + 250));
            }).catch(function () {
                endLocalSession();
            });
    }
    checkSession();
    document.addEventListener('visibilitychange', function () {
        if (document.visibilityState === 'hidden') document.documentElement.style.visibility = 'hidden';
        else checkSession();
    });
    function activity(event) {
        if (!event.isTrusted || document.visibilityState !== 'visible' || Date.now() - lastSent < 60000) return;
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
