const APP_VERSION = '9.1.321';
const CACHE_VERSION = 'v20261230010';
const CACHE_NAME = `attendance-${CACHE_VERSION}`;
const STATIC_CACHE_NAME = CACHE_NAME;
const RUNTIME_CACHE_NAME = `attendance-runtime-${CACHE_VERSION}`;
// Versioned MediaPipe WASM + TFLite assets (~3.4 MB gzipped) are immutable; keep across app bumps.
const FACE_GUIDANCE_CACHE_NAME = 'attendance-face-guidance-v1';
const FALLBACK_IMAGE = `data:image/svg+xml;utf8,<svg xmlns="http://www.w3.org/2000/svg" width="200" height="200" viewBox="0 0 24 24" fill="none" stroke="%23CFA46F" stroke-width="1" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="3" width="18" height="18" rx="2" ry="2"/><circle cx="8.5" cy="8.5" r="1.5"/><polyline points="21 15 16 10 5 21"/></svg>`;

// Core essential resources to pre-cache on install (lean footprint; heavy & role-specific assets cache on demand)
const PRECACHE_ASSETS = [
    '/images/logo-288.webp',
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

function getHeaderLower(response, name) {
    if (!response || !response.headers || typeof response.headers.get !== 'function') {
        return '';
    }
    return String(response.headers.get(name) || '').toLowerCase();
}

function isValidAssetResponse(url, networkResponse, { allowOpaque = true } = {}) {
    if (!networkResponse || networkResponse.type === 'error') return false;
    if (networkResponse.status !== 200 && (!allowOpaque || networkResponse.status !== 0)) {
        return false;
    }

    const cc = getHeaderLower(networkResponse, 'Cache-Control');
    if (cc.includes('no-store') || cc.includes('private')) return false;

    if (networkResponse.status === 200) {
        const contentLength = getHeaderLower(networkResponse, 'Content-Length');
        if (contentLength === '0') return false;

        const contentType = getHeaderLower(networkResponse, 'Content-Type');
        const pathname = url && url.pathname ? url.pathname.toLowerCase() : '';
        if ((pathname.endsWith('.js') || pathname.endsWith('.mjs') || pathname.endsWith('.css')
            || pathname.endsWith('.wasm') || pathname.endsWith('.tflite') || pathname.endsWith('.task')
            || /\.(png|jpe?g|webp|gif|svg|ico)$/.test(pathname)) && contentType.startsWith('text/html')) {
            return false;
        }
    }

    return true;
}

async function fetchPrecacheAsset(assetUrl, attempt = 0) {
    const req = typeof Request === 'function' ? new Request(assetUrl, { cache: 'reload' }) : assetUrl;
    try {
        const response = await fetch(req);
        const resolvedUrl = new URL(assetUrl, self.location.origin);
        if (!isValidAssetResponse(resolvedUrl, response, { allowOpaque: false })) {
            throw new Error(`Invalid precache response for ${assetUrl}`);
        }
        return response;
    } catch (err) {
        if (attempt < 1) {
            await new Promise((resolve) => setTimeout(resolve, 300));
            return fetchPrecacheAsset(assetUrl, attempt + 1);
        }
        throw err;
    }
}

// Install: download & verify core assets in background, then wait for a safe activation boundary.
// Never force skipWaiting() during install while active tabs may be running older code.
self.addEventListener('install', (event) => {
    event.waitUntil((async () => {
        const existingKeys = await caches.keys().catch(() => []);
        const isFreshCache = !existingKeys.includes(STATIC_CACHE_NAME);

        const cache = await caches.open(STATIC_CACHE_NAME);
        try {
            const fetchedPairs = await Promise.all(
                PRECACHE_ASSETS.map(async (assetUrl) => ({
                    assetUrl,
                    response: await fetchPrecacheAsset(assetUrl),
                }))
            );
            await Promise.all(
                fetchedPairs.map(({ assetUrl, response }) => cache.put(assetUrl, response))
            );
        } catch (err) {
            if (isFreshCache) {
                await caches.delete(STATIC_CACHE_NAME).catch(() => {});
            }
            throw err;
        }

        if (self.clients && typeof self.clients.matchAll === 'function') {
            try {
                const windowClients = await self.clients.matchAll({ type: 'window', includeUncontrolled: true });
                windowClients.forEach((client) => {
                    client.postMessage({
                        type: 'SW_UPDATE_READY',
                        version: CACHE_VERSION,
                        appVersion: APP_VERSION,
                        timestamp: Date.now(),
                    });
                });
            } catch (e) {}
        }
    })());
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
                ...ownedCaches.filter((cacheName) => !validCaches.includes(cacheName)).map((cacheName) => caches.delete(cacheName)),
                // Remove the retired fallback even on an update with the same cache version.
                caches.open(STATIC_CACHE_NAME).then((cache) => cache.delete('/offline')),
            ]);
        }).then(() => {
            if (self.registration && self.registration.navigationPreload) {
                return self.registration.navigationPreload.disable();
            }
        }).then(() => {
            return self.clients.claim();
        }).then(() => {
            if (self.clients && typeof self.clients.matchAll === 'function') {
                return self.clients.matchAll({ type: 'window', includeUncontrolled: true }).then((windowClients) => {
                    windowClients.forEach((client) => {
                        client.postMessage({
                            type: 'SW_ACTIVATED',
                            version: CACHE_VERSION,
                            appVersion: APP_VERSION,
                            timestamp: Date.now(),
                        });
                    });
                }).catch(() => {});
            }
        })
    );
});

// Fetch Strategy:
// 1. Navigation (HTML pages): Direct through the browser
// 2. Static Assets (CSS, JS, Fonts): Stale-While-Revalidate
// 3. Media/Images: Cache-First with network fallback
// 4. API & Non-GET requests: Direct network pass-through
// 5. Connectivity & version probes: Always bypass cache (network-only)
self.addEventListener('fetch', (event) => {
    const request = event.request;

    // Let the browser navigate directly and handle connection errors.
    if (request.method !== 'GET' || request.mode === 'navigate') {
        return;
    }

    const url = new URL(request.url);

    // 5. Connectivity & release manifest probes — always bypass SW cache (network-only)
    if (url.pathname === '/api/ping' ||
        url.pathname === '/api/version' ||
        url.pathname === '/up' ||
        url.pathname === '/manifest.json') {
        event.respondWith(
            fetch(request, { cache: 'no-store' })
        );
        return;
    }

    // Never intercept or cache private authenticated attachments/endpoints or binary installers
    if (url.pathname.startsWith('/excuse-attachments/') ||
        url.pathname.startsWith('/qr/') ||
        url.pathname.startsWith('/admin/') ||
        url.pathname.startsWith('/teacher/') ||
        url.pathname.startsWith('/parent/') ||
        url.pathname.startsWith('/student/') ||
        url.pathname.startsWith('/pwa/') ||
        url.pathname.startsWith('/download/') ||
        url.pathname.startsWith('/downloads/')) {
        return;
    }

    // 1b. Immutable versioned face-guidance WASM/TFLite assets -> Cache-First (survives app updates)
    if (url.pathname.startsWith('/face-guidance/v1/')) {
        event.respondWith(
            caches.match(request).then((cachedResponse) => {
                if (cachedResponse) {
                    return cachedResponse;
                }
                return fetch(request).then((networkResponse) => {
                    if (isValidAssetResponse(url, networkResponse, { allowOpaque: false })) {
                        const responseToCache = networkResponse.clone();
                        caches.open(FACE_GUIDANCE_CACHE_NAME).then((cache) => cache.put(request, responseToCache)).catch(() => {});
                    }
                    return networkResponse;
                }).catch(() => {
                    return typeof Response !== 'undefined' && typeof Response.error === 'function'
                        ? Response.error()
                        : new Response('', { status: 503, statusText: 'Offline' });
                });
            })
        );
        return;
    }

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
                    if (isValidAssetResponse(url, networkResponse, { allowOpaque: true })) {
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
                    if (isValidAssetResponse(url, networkResponse, { allowOpaque: true })) {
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

// Message Listener (skipWaiting, clearCache, getVersion)
self.addEventListener('message', (event) => {
    if (!event.data) return;
    const action = event.data.action || event.data.type;
    if (action === 'skipWaiting' || action === 'SKIP_WAITING') {
        self.skipWaiting();
        return;
    }
    if (action === 'clearCache' || action === 'CLEAR_CACHE') {
        const keepCurrent = event.data.keepCurrent === true;
        const validCaches = [STATIC_CACHE_NAME, RUNTIME_CACHE_NAME, FACE_GUIDANCE_CACHE_NAME];
        caches.keys().then((keys) => {
            return Promise.all(
                keys
                    .filter((key) => key.startsWith('attendance-') && (!keepCurrent || !validCaches.includes(key)))
                    .map((key) => caches.delete(key))
            );
        });
        return;
    }
    if (action === 'getVersion' || action === 'GET_VERSION') {
        const reply = {
            type: 'SW_VERSION',
            version: APP_VERSION,
            cacheVersion: CACHE_VERSION,
        };
        if (event.ports && event.ports[0] && typeof event.ports[0].postMessage === 'function') {
            event.ports[0].postMessage(reply);
        } else if (event.source && typeof event.source.postMessage === 'function') {
            event.source.postMessage(reply);
        }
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
