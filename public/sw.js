const APP_VERSION = '9.1.187';
const CACHE_VERSION = 'v20261209001';
const CACHE_NAME = `attendance-${CACHE_VERSION}`;
const STATIC_CACHE_NAME = CACHE_NAME;
const RUNTIME_CACHE_NAME = `attendance-runtime-${CACHE_VERSION}`;
const FALLBACK_IMAGE = `data:image/svg+xml;utf8,<svg xmlns="http://www.w3.org/2000/svg" width="200" height="200" viewBox="0 0 24 24" fill="none" stroke="%23CFA46F" stroke-width="1" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="3" width="18" height="18" rx="2" ry="2"/><circle cx="8.5" cy="8.5" r="1.5"/><polyline points="21 15 16 10 5 21"/></svg>`;

// Core essential resources to pre-cache on install (lean footprint; heavy & role-specific assets cache on demand)
const PRECACHE_ASSETS = [
    '/images/logo.png',
    '/images/icons/icon-192x192.png',
    '/css/alert-banners.css',
    '/css/pwa-ui.css',
    '/js/password-toggle.js',
    '/js/alert-banners.js',
    '/js/offline-attendance.js',
    '/js/gps-sampler.js',
];


// Maximum items to keep in runtime cache
const MAX_RUNTIME_ITEMS = 100;

async function trimCache(cacheName, maxItems) {
    try {
        const cache = await caches.open(cacheName);
        const keys = await cache.keys();
        if (keys.length > maxItems) {
            const excess = keys.slice(0, keys.length - maxItems);
            await Promise.all(excess.map((key) => cache.delete(key)));
        }
    } catch (e) {
        console.warn('[PWA SW] Cache trim error:', e);
    }
}

// Install: precache essential offline assets and activate immediately
self.addEventListener('install', (event) => {
    self.skipWaiting();

    event.waitUntil(
        caches.open(STATIC_CACHE_NAME).then((cache) => {
            return cache.addAll(PRECACHE_ASSETS).catch((err) => {
                console.warn('[PWA SW] Pre-cache partial warning:', err);
            });
        }).then(() => {
            // Instantly notify all open window clients that an update is installed and ready
            return self.clients.matchAll({ type: 'window', includeUncontrolled: true }).then((windowClients) => {
                windowClients.forEach((client) => {
                    client.postMessage({
                        type: 'SW_UPDATED',
                        version: CACHE_VERSION,
                        timestamp: Date.now()
                    });
                });
            }).catch(() => {});
        })
    );
});


// Activate: retire old caches and stop preloading navigations previously handled here.
self.addEventListener('activate', (event) => {
    const validCaches = [STATIC_CACHE_NAME, RUNTIME_CACHE_NAME];
    event.waitUntil(
        caches.keys().then((cacheNames) => {
            const ownedCaches = cacheNames.filter((cacheName) =>
                cacheName.startsWith('attendance-v') || cacheName.startsWith('attendance-runtime-v')
            );
            return Promise.all([
                ...ownedCaches.filter(cacheName => !validCaches.includes(cacheName)).map(cacheName => caches.delete(cacheName)),
                // Remove the retired fallback even on an update with the same cache version.
                caches.open(STATIC_CACHE_NAME).then(cache => cache.delete('/offline')),
            ]);
        }).then(() => {
            if (self.registration.navigationPreload) {
                return self.registration.navigationPreload.disable();
            }
        }).then(() => {
            return self.clients.claim();
        })
    );
});

// Fetch Strategy:
// 1. Navigation (HTML pages): Direct through the browser
// 2. Static Assets (CSS, JS, Fonts): Stale-While-Revalidate
// 3. Media/Images: Cache-First with network fallback
// 4. API & Non-GET requests: Direct network pass-through
// 5. Connectivity probes: Always bypass cache (network-only)
self.addEventListener('fetch', (event) => {
    const request = event.request;

    // Let the browser navigate directly and handle connection errors.
    if (request.method !== 'GET' || request.mode === 'navigate') {
        return;
    }

    const url = new URL(request.url);

    // 5. Connectivity probes — always bypass SW cache (network-only)
    if (url.pathname === '/api/ping' ||
        url.pathname === '/up' ||
        (url.pathname === '/manifest.json' && url.search.includes('_t='))) {
        event.respondWith(
            fetch(request, { cache: 'no-store' })
        );
        return;
    }

    // Never intercept or cache private authenticated attachments/endpoints
    if (url.pathname.startsWith('/excuse-attachments/') ||
        url.pathname.startsWith('/qr/') ||
        url.pathname.startsWith('/admin/') ||
        url.pathname.startsWith('/teacher/') ||
        url.pathname.startsWith('/parent/') ||
        url.pathname.startsWith('/student/') ||
        url.pathname.startsWith('/pwa/')) {
        return;
    }

    const isCacheableResponse = (networkResponse) => {
        if (!networkResponse || networkResponse.type === 'error') return false;
        if (networkResponse.status !== 200 && networkResponse.status !== 0) return false;
        const cc = (networkResponse.headers && typeof networkResponse.headers.get === 'function')
            ? String(networkResponse.headers.get('Cache-Control') || '').toLowerCase()
            : '';
        if (cc.includes('no-store') || cc.includes('private')) return false;
        return true;
    };

    // 2. Static Assets (CSS, JS, Web Fonts) -> Stale-While-Revalidate
    const isStyleOrScript = (
        url.pathname.startsWith('/css/') ||
        url.pathname.startsWith('/js/') ||
        url.pathname.startsWith('/build/') ||
        url.hostname.includes('fonts.googleapis.com') ||
        url.hostname.includes('fonts.gstatic.com') ||
        url.hostname.includes('cdn.jsdelivr.net')
    );

    if (isStyleOrScript) {
        const isVersionedAsset = (
            url.pathname.startsWith('/build/') ||
            ((url.pathname.startsWith('/css/') || url.pathname.startsWith('/js/')) && url.searchParams.has('v'))
        );

        event.respondWith(
            caches.match(request).then((cachedResponse) => {
                // Versioned (?v=mtime) and Vite content-hashed (/build/) assets are immutable for that URL.
                if (cachedResponse && isVersionedAsset) {
                    return cachedResponse;
                }

                const fetchPromise = fetch(request).then((networkResponse) => {
                    if (isCacheableResponse(networkResponse)) {
                        const responseToCache = networkResponse.clone();
                        caches.open(RUNTIME_CACHE_NAME).then((cache) => {
                            return cache.put(request, responseToCache).then(() => trimCache(RUNTIME_CACHE_NAME, MAX_RUNTIME_ITEMS));
                        }).catch(() => {});
                    }
                    return networkResponse;
                }).catch(() => {
                    if (cachedResponse) return cachedResponse;
                    return typeof Response !== 'undefined' && typeof Response.error === 'function'
                        ? Response.error()
                        : new Response('', { status: 503, statusText: 'Offline' });
                });

                return cachedResponse || fetchPromise;
            })
        );
        return;
    }

    // 3. Static Images & Icons -> Cache-First
    const isImage = (
        url.pathname.startsWith('/images/') ||
        request.destination === 'image'
    );

    if (isImage) {
        event.respondWith(
            caches.match(request).then((cachedResponse) => {
                if (cachedResponse) {
                    return cachedResponse;
                }
                return fetch(request).then((networkResponse) => {
                    if (isCacheableResponse(networkResponse)) {
                        const responseToCache = networkResponse.clone();
                        caches.open(RUNTIME_CACHE_NAME).then((cache) => {
                            return cache.put(request, responseToCache).then(() => trimCache(RUNTIME_CACHE_NAME, MAX_RUNTIME_ITEMS));
                        }).catch(() => {});
                    }
                    return networkResponse;
                }).catch(() => {
                    return new Response(FALLBACK_IMAGE, {
                        headers: { 'Content-Type': 'image/svg+xml' }
                    });
                });
            })
        );
        return;
    }

    // 4. All other requests pass through natively to the browser
});

// Message Listener (skipWaiting, clearCache)
self.addEventListener('message', (event) => {
    if (!event.data) return;
    const action = event.data.action || event.data.type;
    if (action === 'skipWaiting' || action === 'SKIP_WAITING') {
        self.skipWaiting();
    }
    if (action === 'clearCache' || action === 'CLEAR_CACHE') {
        caches.keys().then((keys) => {
            return Promise.all(keys.filter((key) => key.startsWith('attendance-')).map((key) => caches.delete(key)));
        });
    }
});

// Background Sync: Offline Attendance Auto-Upload
// When the browser regains connectivity, the SyncManager fires this event.
// We notify all open windows to trigger the OfflineAttendance sync engine.
self.addEventListener('sync', (event) => {
    if (event.tag === 'sync-offline-attendance') {
        event.waitUntil(
            self.clients.matchAll({ type: 'window', includeUncontrolled: true }).then((windowClients) => {
                windowClients.forEach((client) => {
                    client.postMessage({
                        type: 'OFFLINE_ATTENDANCE_SYNC',
                        timestamp: Date.now()
                    });
                });
            }).catch((err) => {
                console.warn('[PWA SW] Background sync notification error:', err);
            })
        );
    }
});
