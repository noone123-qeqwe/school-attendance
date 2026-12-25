const metaContent = (name) => document.querySelector(`meta[name="${name}"]`)?.content?.trim() ?? '';

const reverbKey = metaContent('reverb-app-key');
const reverbHost = metaContent('reverb-host') || window.location.hostname;
const reverbPort = metaContent('reverb-port');
const rawScheme = metaContent('reverb-scheme').toLowerCase();
const reverbScheme = rawScheme || (window.location.protocol === 'https:' ? 'https' : 'http');
const authUserId = metaContent('auth-user-id');

const isLocalHost = (host) => {
    const normalized = String(host || '').toLowerCase();
    return normalized === 'localhost' || normalized === '127.0.0.1' || normalized === '::1' || normalized === '[::1]';
};

const pageIsLocal = isLocalHost(window.location.hostname);
const reverbIsLocal = isLocalHost(reverbHost);
const forceTLS = reverbScheme === 'https';
const port = Number(reverbPort || (forceTLS ? 443 : 8080));

// Only connect when runtime <meta name="reverb-*"> tags explicitly enable Reverb over WSS.
// Never fall back to build-time VITE_REVERB_* env vars, never target localhost from a non-local
// origin, and avoid plain ws: connections blocked by the app's connect-src wss: CSP policy.
const canConnectReverb = Boolean(
    reverbKey
    && reverbHost
    && forceTLS
    && (!reverbIsLocal || pageIsLocal)
);

window.Echo = null;
window.adminEcho = null;
window.teacherEcho = null;

if (canConnectReverb) {
    Promise.all([import('laravel-echo'), import('pusher-js')])
        .then(([echoMod, pusherMod]) => {
            const Echo = echoMod.default || echoMod;
            const Pusher = pusherMod.default || pusherMod;

            window.Pusher = Pusher;
            window.Echo = new Echo({
                broadcaster: 'reverb',
                key: reverbKey,
                wsHost: reverbHost,
                wsPort: port,
                wssPort: port,
                forceTLS: true,
                // 'ws' names the WebSocket transport itself; without it nothing can connect.
                // forceTLS above still keeps every connection on wss://.
                enabledTransports: ['ws', 'wss'],
            });
            window.adminEcho = window.Echo;
            window.teacherEcho = window.Echo;

            if (window.Echo && authUserId) {
                try {
                    window.Echo.private(`notifications.${authUserId}`)
                        .listen('.notification.sent', (event) => {
                            window.refreshNotificationBell?.();
                            if (typeof window.showToast === 'function') {
                                window.showToast(event.message, event.type || 'custom');
                            }
                        })
                        .listen('.LiveNotification', (event) => {
                            window.refreshNotificationBell?.();
                            if (typeof window.showToast === 'function') {
                                window.showToast(event.message || event.title || 'New notification', event.type || 'info');
                            }
                        });
                } catch (error) {
                    console.warn('Live notifications could not be initialized.', error);
                }
            }
        })
        .catch((error) => {
            console.warn('Live notifications are unavailable.', error);
        });
}
