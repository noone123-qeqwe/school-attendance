/* Registers the installed Android app for phone notifications. Loaded only there. */
(function () {
    'use strict';
    const script = document.currentScript;
    const bridge = window.AndroidDeviceBridge;
    // Older versions of the app cannot receive notifications.
    if (!script || !bridge || typeof bridge.enablePhoneNotifications !== 'function') return;

    let sent = false;
    window.__ocPhoneNotificationToken = function (token) {
        if (sent || typeof token !== 'string' || !token) return;
        sent = true;
        fetch(script.dataset.url, {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                'Content-Type': 'application/json',
                Accept: 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
                'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content || '',
            },
            body: JSON.stringify({ token }),
        }).catch(() => { sent = false; });
    };

    try {
        bridge.enablePhoneNotifications(script.dataset.firebase);
    } catch (error) {
        // The next page tries again.
    }
})();
