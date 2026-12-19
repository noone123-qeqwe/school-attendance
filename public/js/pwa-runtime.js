const __PWA_CFG__ = window.__PWA_CONFIG__ || {};
    // ── Universal Multi-Layer Persistent Device Key & Hardware Fingerprinting ──
    (function() {
        // Fast deterministic FNV-1a 32-bit hashing
        function fnv1a(str) {
            var hash = 2166136261;
            for (var i = 0; i < str.length; i++) {
                hash ^= str.charCodeAt(i);
                hash = Math.imul(hash, 16777619);
            }
            return (hash >>> 0).toString(16);
        }

        // In-memory memoization so fetch/XHR interceptors never spin up WebGL, 2D Canvas,
        // or IndexedDB transactions repeatedly during page loads and button clicks.
        var _cachedWebGlInfo = null;
        var _cachedDeviceTelemetry = null;
        var _cachedDeviceFingerprint = null;
        var _cachedDeviceModel = null;
        var _cachedDeviceKey = null;
        var _deviceKeySynced = false;

        // Extract GPU vendor & renderer via WebGL unmasked debug extension (computed once per page)
        function getWebGlInfo() {
            if (_cachedWebGlInfo !== null) return _cachedWebGlInfo;
            var out = { vendor: '', renderer: '' };
            try {
                var c = document.createElement('canvas');
                var gl = c.getContext('webgl') || c.getContext('experimental-webgl');
                if (gl) {
                    var dbg = gl.getExtension('WEBGL_debug_renderer_info');
                    if (dbg) {
                        out.vendor = gl.getParameter(dbg.UNMASKED_VENDOR_WEBGL) || '';
                        out.renderer = gl.getParameter(dbg.UNMASKED_RENDERER_WEBGL) || '';
                    }
                    try { gl.getExtension('WEBGL_lose_context')?.loseContext(); } catch(e) {}
                }
            } catch(e) {}
            _cachedWebGlInfo = out;
            return out;
        }

        // Comprehensive Device Telemetry & Environmental Diagnostics (memoized per page)
        window.getDeviceTelemetry = function() {
            if (_cachedDeviceTelemetry !== null) return _cachedDeviceTelemetry;
            try {
                var gl = getWebGlInfo();
                var s = window.screen || {};
                var n = navigator || {};
                var tz = '';
                try { tz = Intl.DateTimeFormat().resolvedOptions().timeZone || ''; } catch(e) {}

                var connType = 'unknown';
                try {
                    if (n.connection) {
                        connType = n.connection.effectiveType || n.connection.type || 'standard';
                    }
                } catch(e) {}

                _cachedDeviceTelemetry = {
                    screen_res: (s.width || 0) + 'x' + (s.height || 0),
                    pixel_ratio: window.devicePixelRatio || 1,
                    color_depth: s.colorDepth || 24,
                    cores: n.hardwareConcurrency || 4,
                    memory_gb: n.deviceMemory || null,
                    touch_points: n.maxTouchPoints || 0,
                    platform: n.platform || '',
                    timezone: tz,
                    gpu_vendor: gl.vendor,
                    gpu_renderer: gl.renderer,
                    webdriver: !!n.webdriver,
                    connection_type: connType,
                };
                return _cachedDeviceTelemetry;
            } catch(e) {
                return {};
            }
        };

        // Generate deterministic client hardware environment fingerprint (memoized per page)
        window.getDeviceFingerprint = function() {
            if (_cachedDeviceFingerprint !== null) return _cachedDeviceFingerprint;
            try {
                var gl = getWebGlInfo();
                var components = [
                    (window.screen ? window.screen.width + 'x' + window.screen.height + 'x' + window.screen.colorDepth : ''),
                    (window.devicePixelRatio || 1),
                    (navigator.hardwareConcurrency || 4),
                    (navigator.maxTouchPoints || 0),
                    (navigator.platform || ''),
                    (Intl && Intl.DateTimeFormat ? Intl.DateTimeFormat().resolvedOptions().timeZone : ''),
                    gl.vendor,
                    gl.renderer
                ];

                // Add lightweight canvas fingerprinting
                try {
                    var canvas = document.createElement('canvas');
                    canvas.width = 120;
                    canvas.height = 30;
                    var ctx = canvas.getContext('2d');
                    if (ctx) {
                        ctx.textBaseline = 'top';
                        ctx.font = '14px Arial';
                        ctx.fillStyle = '#f60';
                        ctx.fillRect(10, 1, 62, 20);
                        ctx.fillStyle = '#069';
                        ctx.fillText('SmartAtt_Fp', 2, 15);
                        ctx.fillStyle = 'rgba(102, 204, 0, 0.7)';
                        ctx.fillText('SmartAtt_Fp', 4, 17);
                        components.push(canvas.toDataURL());
                    }
                } catch(ce) {}

                var raw = components.join('###');
                _cachedDeviceFingerprint = fnv1a(raw) + fnv1a(raw.split('').reverse().join(''));
                return _cachedDeviceFingerprint;
            } catch(e) {
                return 'fp_fallback';
            }
        };

        // Determine user-friendly hardware device model (memoized per page)
        window.getDeviceModel = function() {
            if (_cachedDeviceModel !== null) return _cachedDeviceModel;
            try {
                if (window.AndroidDeviceBridge && typeof window.AndroidDeviceBridge.getNativeDeviceModel === 'function') {
                    _cachedDeviceModel = window.AndroidDeviceBridge.getNativeDeviceModel();
                    return _cachedDeviceModel;
                }
                var ua = navigator.userAgent || '';
                if (/iPhone/i.test(ua)) _cachedDeviceModel = 'Apple iPhone';
                else if (/iPad/i.test(ua)) _cachedDeviceModel = 'Apple iPad';
                else if (/Android/i.test(ua)) {
                    var m = ua.match(/Android[^;]+; ([^)]+)\)/);
                    _cachedDeviceModel = (m && m[1]) ? m[1].replace(/Build\/.+/, '').trim() : 'Android Mobile';
                } else if (/Macintosh/i.test(ua)) _cachedDeviceModel = 'Mac OS Computer';
                else if (/Windows/i.test(ua)) _cachedDeviceModel = 'Windows PC';
                else _cachedDeviceModel = 'Web Browser Device';
                return _cachedDeviceModel;
            } catch(e) {
                return 'Personal Device';
            }
        };

        // IndexedDB resilient storage layer
        function saveToIndexedDb(key) {
            if (!window.indexedDB) return;
            try {
                var req = indexedDB.open('smart_attendance_device_db', 1);
                req.onupgradeneeded = function(e) {
                    var db = e.target.result;
                    if (!db.objectStoreNames.contains('device_store')) {
                        db.createObjectStore('device_store');
                    }
                };
                req.onsuccess = function(e) {
                    try {
                        var db = e.target.result;
                        var tx = db.transaction('device_store', 'readwrite');
                        tx.objectStore('device_store').put(key, 'student_device_key');
                    } catch(err) {}
                };
            } catch(e) {}
        }

        function restoreFromIndexedDb() {
            if (!window.indexedDB) return;
            try {
                var req = indexedDB.open('smart_attendance_device_db', 1);
                req.onsuccess = function(e) {
                    try {
                        var db = e.target.result;
                        if (!db.objectStoreNames.contains('device_store')) return;
                        var tx = db.transaction('device_store', 'readonly');
                        var getReq = tx.objectStore('device_store').get('student_device_key');
                        getReq.onsuccess = function() {
                            var val = getReq.result;
                            if (val && typeof val === 'string' && val.length > 8) {
                                if (!localStorage.getItem('student_device_key')) {
                                    localStorage.setItem('student_device_key', val);
                                    localStorage.setItem('attendance_device_uuid', val);
                                    var sec = location.protocol === 'https:' ? '; Secure' : '';
                                    document.cookie = 'student_device_key=' + encodeURIComponent(val) + '; path=/; max-age=31536000; SameSite=Lax' + sec;
                                }
                            }
                        };
                    } catch(err) {}
                };
            } catch(e) {}
        }
        // Restore a device key only when an explicit device operation requests it.

        // Multi-tier device key accessor & healing engine (memoized per page)
        var temporaryDeviceKey = '';
        window.getOrCreateDeviceKey = function(persist) {
            if (persist !== true) {
                var personal = document.querySelector('meta[name="device-usage-mode"]')?.content === 'personal';
                if (personal) {
                    try {
                        var existing = localStorage.getItem('student_device_key') || localStorage.getItem('attendance_device_uuid');
                        if (existing) return existing;
                        if (window.AndroidDeviceBridge?.getNativeDeviceId) return window.AndroidDeviceBridge.getNativeDeviceId();
                    } catch (_) {}
                }
                if (!temporaryDeviceKey) temporaryDeviceKey = (typeof crypto !== 'undefined' && crypto.randomUUID)
                    ? crypto.randomUUID() : 'temporary_' + Date.now().toString(36) + '_' + Math.random().toString(36).slice(2);
                return temporaryDeviceKey;
            }
            if (_cachedDeviceKey && _deviceKeySynced) {
                return _cachedDeviceKey;
            }
            try {
                var key = null;

                // Tier 1: Native Android app bridge (100% persistent across app installs)
                if (window.AndroidDeviceBridge && typeof window.AndroidDeviceBridge.getNativeDeviceId === 'function') {
                    key = window.AndroidDeviceBridge.getNativeDeviceId();
                }

                // Tier 2: localStorage
                if (!key) {
                    key = localStorage.getItem('student_device_key') || localStorage.getItem('attendance_device_uuid');
                }

                // Tier 3: Cookies
                if (!key) {
                    var m = document.cookie.match(/(?:^|;\s*)student_device_key=([^;]+)/);
                    if (m && m[1]) key = decodeURIComponent(m[1]);
                }

                // Tier 4: sessionStorage
                if (!key) {
                    key = sessionStorage.getItem('student_device_key') || sessionStorage.getItem('attendance_device_uuid');
                }

                // Tier 5: Fresh generation if uninitialized
                if (!key || key === 'undefined' || key === 'null' || key.trim() === '') {
                    key = (typeof crypto !== 'undefined' && crypto.randomUUID)
                        ? crypto.randomUUID()
                        : ('dev_' + Date.now().toString(36) + '_' + Math.random().toString(36).substring(2, 14));
                }

                // Synchronize across all persistence layers once per page load
                try {
                    if (localStorage.getItem('student_device_key') !== key) {
                        localStorage.setItem('student_device_key', key);
                        localStorage.setItem('attendance_device_uuid', key);
                    }
                    if (sessionStorage.getItem('student_device_key') !== key) {
                        sessionStorage.setItem('student_device_key', key);
                        sessionStorage.setItem('attendance_device_uuid', key);
                    }
                    var sec = location.protocol === 'https:' ? '; Secure' : '';
                    document.cookie = 'student_device_key=' + encodeURIComponent(key) + '; path=/; max-age=31536000; SameSite=Lax' + sec;
                    saveToIndexedDb(key);
                } catch(syncErr) {}

                _cachedDeviceKey = key;
                _deviceKeySynced = true;
                return key;
            } catch(e) {
                return '';
            }
        };

        // Device keys are created on demand during explicit registration.

        var LIGHTWEIGHT_READONLY_PATHS = [
            '/pwa/version',
            '/api/version',
            '/notifications/poll',
            '/api/ping',
            '/student/calendar/data',
            '/teacher/calendar/data',
            '/parent/calendar/data',
        ];

        function isSameOriginUrl(urlInput) {
            try {
                var rawUrl = typeof urlInput === 'string'
                    ? urlInput
                    : (urlInput && typeof urlInput.url === 'string' ? urlInput.url : '');
                if (!rawUrl) return false;
                return new URL(rawUrl, window.location.origin).origin === window.location.origin;
            } catch (e) {
                return false;
            }
        }

        function shouldSkipHeavyDeviceHeaders(urlInput, method) {
            var m = String(method || 'GET').toUpperCase();
            if (m !== 'GET' && m !== 'HEAD') return false;
            try {
                var rawUrl = typeof urlInput === 'string'
                    ? urlInput
                    : (urlInput && typeof urlInput.url === 'string' ? urlInput.url : '');
                if (!rawUrl) return false;
                var parsed = new URL(rawUrl, window.location.origin);
                if (parsed.origin !== window.location.origin) return true;
                return LIGHTWEIGHT_READONLY_PATHS.indexOf(parsed.pathname) !== -1;
            } catch (e) {
                return false;
            }
        }

        // Attach device headers to fetch requests
        if (typeof window.fetch === 'function' && !window.__deviceFetchIntercepted) {
            window.__deviceFetchIntercepted = true;
            var _origFetch = window.fetch;
            window.fetch = function(input, init) {
                try {
                    init = init || {};
                    var reqMethod = init.method || (input && typeof input === 'object' && input.method ? input.method : 'GET');
                    var sameOrigin = isSameOriginUrl(input);
                    var skipHeavy = !sameOrigin || shouldSkipHeavyDeviceHeaders(input, reqMethod);

                    if (sameOrigin) {
                        var devKey  = window.getOrCreateDeviceKey ? window.getOrCreateDeviceKey() : '';
                        var devFp   = (!skipHeavy && window.getDeviceFingerprint) ? window.getDeviceFingerprint() : '';
                        var devMod  = (!skipHeavy && window.getDeviceModel) ? window.getDeviceModel() : '';
                        var devMeta = (!skipHeavy && window.getDeviceTelemetry) ? JSON.stringify(window.getDeviceTelemetry()) : '';

                        if (devKey) {
                            if (!init.headers) init.headers = {};
                            if (init.headers instanceof Headers) {
                                if (!init.headers.has('X-Device-Key')) init.headers.set('X-Device-Key', devKey);
                                if (!skipHeavy) {
                                    if (!init.headers.has('X-Device-Fingerprint')) init.headers.set('X-Device-Fingerprint', devFp || devKey);
                                    if (!init.headers.has('X-Device-Model') && devMod) init.headers.set('X-Device-Model', devMod);
                                    if (!init.headers.has('X-Device-Metadata') && devMeta) init.headers.set('X-Device-Metadata', devMeta);
                                }
                            } else if (Array.isArray(init.headers)) {
                                init.headers.push(['X-Device-Key', devKey]);
                                if (!skipHeavy) {
                                    init.headers.push(['X-Device-Fingerprint', devFp || devKey]);
                                    if (devMod) init.headers.push(['X-Device-Model', devMod]);
                                    if (devMeta) init.headers.push(['X-Device-Metadata', devMeta]);
                                }
                            } else {
                                if (!init.headers['X-Device-Key']) init.headers['X-Device-Key'] = devKey;
                                if (!skipHeavy) {
                                    if (!init.headers['X-Device-Fingerprint']) init.headers['X-Device-Fingerprint'] = devFp || devKey;
                                    if (!init.headers['X-Device-Model'] && devMod) init.headers['X-Device-Model'] = devMod;
                                    if (!init.headers['X-Device-Metadata'] && devMeta) init.headers['X-Device-Metadata'] = devMeta;
                                }
                            }
                        }
                        if (!init.credentials) {
                            init.credentials = 'same-origin';
                        }
                    }
                } catch(err) {}
                var m = String((init && init.method) || (input && typeof input === 'object' && input.method) || 'GET').toUpperCase();
                if (isSameOriginUrl(input) && m !== 'GET' && m !== 'HEAD' && m !== 'OPTIONS') {
                    window.__pwaInFlightMutations = (window.__pwaInFlightMutations || 0) + 1;
                    var mutationPromise = _origFetch.call(this, input, init);
                    if (mutationPromise && typeof mutationPromise.finally === 'function') {
                        return mutationPromise.finally(function() {
                            window.__pwaInFlightMutations = Math.max(0, (window.__pwaInFlightMutations || 1) - 1);
                        });
                    }
                    window.__pwaInFlightMutations = Math.max(0, (window.__pwaInFlightMutations || 1) - 1);
                    return mutationPromise;
                }
                return _origFetch.call(this, input, init);
            };
        }

        // Attach device headers to same-origin XMLHttpRequest
        if (typeof window.XMLHttpRequest !== 'undefined' && !window.__deviceXHRIntercepted) {
            window.__deviceXHRIntercepted = true;
            var _origOpen = XMLHttpRequest.prototype.open;
            var _origSend = XMLHttpRequest.prototype.send;
            XMLHttpRequest.prototype.open = function() {
                var method = arguments[0] || 'GET';
                var url = arguments[1] || '';
                this.__requestMethod = method;
                this.__requestUrl = url;
                this.__isSameOrigin = (
                    typeof url === 'string' && (
                        url.startsWith('/') ||
                        url.startsWith(window.location.origin) ||
                        !url.startsWith('http')
                    )
                );
                return _origOpen.apply(this, arguments);
            };
            XMLHttpRequest.prototype.send = function() {
                try {
                    if (this.__isSameOrigin) {
                        var skipHeavy = shouldSkipHeavyDeviceHeaders(this.__requestUrl, this.__requestMethod);
                        var devKey  = window.getOrCreateDeviceKey ? window.getOrCreateDeviceKey() : '';
                        var devFp   = (!skipHeavy && window.getDeviceFingerprint) ? window.getDeviceFingerprint() : '';
                        var devMod  = (!skipHeavy && window.getDeviceModel) ? window.getDeviceModel() : '';
                        var devMeta = (!skipHeavy && window.getDeviceTelemetry) ? JSON.stringify(window.getDeviceTelemetry()) : '';
                        if (devKey) {
                            this.setRequestHeader('X-Device-Key', devKey);
                            if (!skipHeavy) {
                                this.setRequestHeader('X-Device-Fingerprint', devFp || devKey);
                                if (devMod) this.setRequestHeader('X-Device-Model', devMod);
                                if (devMeta) this.setRequestHeader('X-Device-Metadata', devMeta);
                            }
                        }
                    }
                } catch(e) {}
                return _origSend.apply(this, arguments);
            };
        }

        // Automatically inject hidden device binding fields into HTML forms on submit
        document.addEventListener('submit', function(e) {
            var form = e.target;
            if (form && form.tagName === 'FORM' && form.method && form.method.toUpperCase() === 'POST') {
                try {
                    var devKey  = window.getOrCreateDeviceKey ? window.getOrCreateDeviceKey() : '';
                    var devFp   = window.getDeviceFingerprint ? window.getDeviceFingerprint() : '';
                    var devMod  = window.getDeviceModel ? window.getDeviceModel() : '';
                    var devMeta = window.getDeviceTelemetry ? JSON.stringify(window.getDeviceTelemetry()) : '';

                    if (devKey && !form.querySelector('input[name="device_key"]')) {
                        var inp1 = document.createElement('input');
                        inp1.type = 'hidden';
                        inp1.name = 'device_key';
                        inp1.value = devKey;
                        form.appendChild(inp1);
                    }
                    if (devFp && !form.querySelector('input[name="device_fingerprint"]')) {
                        var inp2 = document.createElement('input');
                        inp2.type = 'hidden';
                        inp2.name = 'device_fingerprint';
                        inp2.value = devFp;
                        form.appendChild(inp2);
                    }
                    if (devMod && !form.querySelector('input[name="device_model"]')) {
                        var inp3 = document.createElement('input');
                        inp3.type = 'hidden';
                        inp3.name = 'device_model';
                        inp3.value = devMod;
                        form.appendChild(inp3);
                    }
                    if (devMeta && !form.querySelector('input[name="device_metadata"]')) {
                        var inp4 = document.createElement('input');
                        inp4.type = 'hidden';
                        inp4.name = 'device_metadata';
                        inp4.value = devMeta;
                        form.appendChild(inp4);
                    }
                } catch(formErr) {}
            }
        }, true);
    })();

    // ── 1. Unified Automatic & Non-Intrusive Update Engine ──
    let swRegistration = null;
    let deferredPrompt = null;
    let latestDetectedVersion = null;
    let latestDetectedSwVersion = null;
    let latestDetectedBuildId = null;
    let latestDetectedCommitHash = null;
    let currentChangelogData = null;
    let latestUpdatePolicy = { mode: 'silent', priority: 'minor', version: null, minimum_supported_version: null, reason: null, notes: [] };
    let isCheckingVersion = false;
    let checkVersionPromise = null;
    let lastVersionCheckTime = 0;
    let isApplyingUpdate = false;
    let lastUserActivityAt = Date.now();
    let hiddenAt = null;
    let idleActivateTimer = null;
    let criticalRetryTimer = null;
    let safeNavigationBound = false;
    let lastKnownOfflinePending = 0;
    const VERSION_CHECK_POLL_MS = 600000; // 10 minutes
    const VERSION_CHECK_COOLDOWN_MS = 300000; // 5 minutes
    const IDLE_ACTIVATE_MS = 60000; // 60 seconds idle before silent apply
    const HIDDEN_ACTIVATE_MS = 15000; // 15 seconds backgrounded before return apply
    const UPDATE_STATE_STORAGE_KEY = 'pwa_update_state_v1';

    function detectUserAgent() {
        return (typeof navigator !== 'undefined' && navigator.userAgent) ? String(navigator.userAgent) : '';
    }

    function isNativeDesktopApp() {
        const ua = detectUserAgent();
        return Boolean(
            (window.DesktopUpdateBridge && typeof window.DesktopUpdateBridge.isDesktopApp === 'function' && window.DesktopUpdateBridge.isDesktopApp()) ||
            (/SmartAttendanceApp/i.test(ua) && /Windows/i.test(ua))
        );
    }

    function isNativeAndroidApp() {
        if (isNativeDesktopApp()) return false;
        const ua = detectUserAgent();
        return Boolean(
            (window.AndroidDeviceBridge && typeof window.AndroidDeviceBridge.isNativeApp === 'function' && window.AndroidDeviceBridge.isNativeApp()) ||
            window.AttendancePasskey ||
            (/SmartAttendanceApp/i.test(ua) && !/Windows/i.test(ua))
        );
    }

    function checkIsStandalone() {
        return isNativeAndroidApp() ||
               isNativeDesktopApp() ||
               (typeof window.matchMedia === 'function' && (
                   window.matchMedia('(display-mode: standalone)').matches ||
                   window.matchMedia('(display-mode: fullscreen)').matches ||
                   window.matchMedia('(display-mode: minimal-ui)').matches
               )) ||
               window.navigator?.standalone === true ||
               (document.referrer || '').includes('android-app://');
    }

    function detectPlatform() {
        if (isNativeAndroidApp()) return 'android';
        if (isNativeDesktopApp()) return 'desktop';
        if (checkIsStandalone()) return 'pwa';
        return 'web';
    }

    function getEffectiveCooldownMs() {
        try {
            const conn = navigator.connection || navigator.mozConnection || navigator.webkitConnection;
            if (conn && (conn.saveData || /^(2g|slow-2g)$/i.test(conn.effectiveType || ''))) {
                return VERSION_CHECK_COOLDOWN_MS * 2;
            }
        } catch (e) {}
        return VERSION_CHECK_COOLDOWN_MS;
    }

    function getEffectivePollMs() {
        try {
            const conn = navigator.connection || navigator.mozConnection || navigator.webkitConnection;
            if (conn && (conn.saveData || /^(2g|slow-2g)$/i.test(conn.effectiveType || ''))) {
                return VERSION_CHECK_POLL_MS * 2;
            }
        } catch (e) {}
        return VERSION_CHECK_POLL_MS;
    }

    // ── Handle URL Version Query Sync & Parameter Cleanup ──
    try {
        const _url = new URL(window.location.href);
        const _vParam = _url.searchParams.get('_v');
        if (_vParam) {
            // _v is only a cache-busting hint, never proof of installation.
            _url.searchParams.delete('_v');
            _url.searchParams.delete('_t');
            if (window.history && typeof window.history.replaceState === 'function') {
                window.history.replaceState({}, document.title, _url.toString());
            }
        }
    } catch(e) {}

    // Immutable constants capturing the document version as rendered by the server
    const DOC_INSTALLED_VER = document.querySelector('meta[name="app-installed-version"]')?.content || (__PWA_CFG__.installedVersion || '');
    const DOC_LATEST_VER = document.querySelector('meta[name="app-latest-version"]')?.content || (__PWA_CFG__.latestVersion || '');
    const DOC_BUILD_ID = document.querySelector('meta[name="app-build-id"]')?.content || (__PWA_CFG__.buildId || '');
    const DOC_COMMIT_HASH = document.querySelector('meta[name="app-commit-hash"]')?.content || (__PWA_CFG__.commitHash || '');
    const DOC_SW_VER = document.querySelector('meta[name="sw-build-version"]')?.content || (__PWA_CFG__.swCacheVer || '');
    const DOC_SW_MTIME = parseInt(document.querySelector('meta[name="sw-build-mtime"]')?.content || String(__PWA_CFG__.swFileMtime || 0), 10);
    let latestServerTimestamp = DOC_SW_MTIME;

    function loadPersistedUpdateState() {
        try {
            const raw = localStorage.getItem(UPDATE_STATE_STORAGE_KEY);
            if (!raw) return {};
            const parsed = JSON.parse(raw);
            return (parsed && typeof parsed === 'object') ? parsed : {};
        } catch (e) {
            return {};
        }
    }

    const _persistedUpdate = loadPersistedUpdateState();
    const updaterState = {
        status: 'idle',
        platform: detectPlatform(),
        installedVersion: DOC_INSTALLED_VER,
        installedBuild: DOC_BUILD_ID,
        nativeVersion: '',
        nativeVersionCode: null,
        latestVersion: DOC_LATEST_VER || DOC_INSTALLED_VER,
        latestBuild: DOC_BUILD_ID,
        latestNativeVersion: '',
        latestNativeVersionCode: null,
        priority: 'minor',
        mode: 'silent',
        minimumSupportedVersion: null,
        reason: null,
        releaseNotes: [],
        releaseDate: '',
        channel: 'stable',
        lastCheckedAt: _persistedUpdate.lastCheckedAt || null,
        lastUpdatedAt: _persistedUpdate.lastUpdatedAt || null,
        lastUpdatedVersion: _persistedUpdate.lastUpdatedVersion || null,
        downloadProgress: null,
        error: null,
        updateAvailable: false,
        webUpdateAvailable: false,
        nativeUpdateAvailable: false,
        nativeStagedReady: false,
        nativeCanInstall: false,
        swWaiting: false,
        etag: _persistedUpdate.etag || null,
        cachedManifest: _persistedUpdate.cachedManifest || null,
        failureCount: 0,
        nextAllowedCheckAt: 0,
    };

    const stateSubscribers = new Set();
    let nativeStateSnapshot = null;

    function persistUpdateState() {
        try {
            localStorage.setItem(UPDATE_STATE_STORAGE_KEY, JSON.stringify({
                lastCheckedAt: updaterState.lastCheckedAt,
                lastUpdatedAt: updaterState.lastUpdatedAt,
                lastUpdatedVersion: updaterState.lastUpdatedVersion,
                etag: updaterState.etag,
                cachedManifest: updaterState.cachedManifest,
            }));
        } catch (e) {}
    }

    function getPublicStateSnapshot() {
        return {
            status: updaterState.status,
            platform: updaterState.platform,
            installedVersion: updaterState.installedVersion,
            installedBuild: updaterState.installedBuild,
            nativeVersion: updaterState.nativeVersion,
            nativeVersionCode: updaterState.nativeVersionCode,
            latestVersion: updaterState.latestVersion,
            latestBuild: updaterState.latestBuild,
            latestNativeVersion: updaterState.latestNativeVersion,
            latestNativeVersionCode: updaterState.latestNativeVersionCode,
            priority: updaterState.priority,
            mode: updaterState.mode,
            minimumSupportedVersion: updaterState.minimumSupportedVersion,
            reason: updaterState.reason,
            releaseNotes: Array.isArray(updaterState.releaseNotes) ? updaterState.releaseNotes.slice() : [],
            releaseDate: updaterState.releaseDate,
            channel: updaterState.channel,
            lastCheckedAt: updaterState.lastCheckedAt,
            lastUpdatedAt: updaterState.lastUpdatedAt,
            lastUpdatedVersion: updaterState.lastUpdatedVersion,
            downloadProgress: updaterState.downloadProgress,
            error: updaterState.error,
            updateAvailable: updaterState.updateAvailable,
            webUpdateAvailable: updaterState.webUpdateAvailable,
            nativeUpdateAvailable: updaterState.nativeUpdateAvailable,
            nativeStagedReady: updaterState.nativeStagedReady,
            nativeCanInstall: updaterState.nativeCanInstall,
            swWaiting: updaterState.swWaiting,
        };
    }

    function emitUpdaterState() {
        const snapshot = getPublicStateSnapshot();
        stateSubscribers.forEach(fn => {
            try { fn(snapshot); } catch (e) {}
        });
        try {
            if (typeof window.CustomEvent === 'function' && typeof window.dispatchEvent === 'function') {
                window.dispatchEvent(new CustomEvent('app-update:state', { detail: snapshot }));
            }
        } catch (e) {}
        syncSettingsWidgets(snapshot);
    }

    function formatUpdateTimestamp(ms) {
        if (!ms || !Number.isFinite(Number(ms))) return 'Not checked yet';
        const diffSec = Math.max(0, Math.round((Date.now() - Number(ms)) / 1000));
        if (diffSec < 45) return 'Just now';
        if (diffSec < 3600) return Math.floor(diffSec / 60) + 'm ago';
        if (diffSec < 86400) return Math.floor(diffSec / 3600) + 'h ago';
        try {
            return new Date(Number(ms)).toLocaleDateString(undefined, { month: 'short', day: 'numeric', year: 'numeric' });
        } catch (e) {
            return 'Recently';
        }
    }

    function syncSettingsWidgets(snapshot) {
        if (!document.querySelectorAll) return;
        const widgets = document.querySelectorAll('[data-app-updates-widget]');
        if (!widgets || !widgets.length) return;

        widgets.forEach(widget => {
            const installedEl = widget.querySelector('[data-update-installed]');
            if (installedEl) {
                let verLabel = 'v' + String(snapshot.installedVersion || DOC_INSTALLED_VER).replace(/^v/i, '');
                if (snapshot.platform === 'android' && snapshot.nativeVersion) {
                    verLabel += ' · Android v' + String(snapshot.nativeVersion).replace(/^v/i, '') + (snapshot.nativeVersionCode ? ' (' + snapshot.nativeVersionCode + ')' : '');
                } else if (snapshot.platform === 'desktop' && snapshot.nativeVersion) {
                    verLabel += ' · Desktop v' + String(snapshot.nativeVersion).replace(/^v/i, '');
                }
                installedEl.textContent = verLabel;
            }

            const latestEl = widget.querySelector('[data-update-latest]');
            if (latestEl) {
                let latestText = 'v' + String(snapshot.latestVersion || snapshot.installedVersion || DOC_INSTALLED_VER).replace(/^v/i, '');
                if (snapshot.platform === 'android' && snapshot.latestNativeVersion) {
                    latestText += ' · APK v' + String(snapshot.latestNativeVersion).replace(/^v/i, '');
                } else if (snapshot.platform === 'desktop' && snapshot.latestNativeVersion) {
                    latestText += ' · Desktop v' + String(snapshot.latestNativeVersion).replace(/^v/i, '');
                }
                latestEl.textContent = latestText;
            }

            const badgeEl = widget.querySelector('[data-update-status-badge]');
            const statusEl = widget.querySelector('[data-update-status]');
            const applyBtn = widget.querySelector('[data-update-apply-btn]');

            let badgeLabel = 'Automatic';
            let badgeTone = 'is-neutral';
            let statusLine = 'Automatic updates enabled — routine updates apply when safe.';

            if (snapshot.status === 'checking') {
                badgeLabel = 'Checking...';
                badgeTone = 'is-info';
                statusLine = 'Checking centralized release channel for updates...';
            } else if (snapshot.status === 'downloading') {
                const pct = snapshot.downloadProgress != null ? (' ' + snapshot.downloadProgress + '%') : '';
                badgeLabel = 'Downloading' + pct;
                badgeTone = 'is-info';
                statusLine = 'Downloading update in the background without interrupting your session.';
            } else if (snapshot.status === 'applying') {
                badgeLabel = 'Applying...';
                badgeTone = 'is-info';
                statusLine = 'Activating verified update...';
            } else if (snapshot.status === 'ready' || snapshot.updateAvailable) {
                badgeLabel = snapshot.priority === 'critical' ? 'Action Needed' : 'Update Ready';
                badgeTone = snapshot.priority === 'critical' ? 'is-danger' : 'is-amber';
                statusLine = snapshot.nativeStagedReady
                    ? (snapshot.platform === 'desktop'
                        ? 'Desktop update verified and ready to install on restart or exit.'
                        : 'Android update verified and ready for in-place installation.')
                    : 'Update verified and staged — it will apply automatically at a safe time.';
            } else if (snapshot.status === 'offline') {
                badgeLabel = 'Offline';
                badgeTone = 'is-danger';
                statusLine = 'Offline mode — update checks resume automatically when reconnected.';
            } else if (snapshot.status === 'error') {
                badgeLabel = 'Retry Queued';
                badgeTone = 'is-danger';
                statusLine = snapshot.error || 'Temporary connection issue — retry scheduled automatically.';
            } else if (snapshot.status === 'up_to_date') {
                badgeLabel = 'Up to Date';
                badgeTone = 'is-emerald';
                statusLine = 'You are running the latest compatible release.';
            }

            if (badgeEl) {
                badgeEl.textContent = badgeLabel;
                badgeEl.dataset.tone = badgeTone;
            }
            if (statusEl) {
                statusEl.textContent = statusLine;
            }

            const lastCheckedEl = widget.querySelector('[data-update-last-checked]');
            if (lastCheckedEl) {
                lastCheckedEl.textContent = formatUpdateTimestamp(snapshot.lastCheckedAt);
            }

            const lastUpdatedEl = widget.querySelector('[data-update-last-updated]');
            if (lastUpdatedEl) {
                lastUpdatedEl.textContent = snapshot.lastUpdatedAt
                    ? (formatUpdateTimestamp(snapshot.lastUpdatedAt) + (snapshot.lastUpdatedVersion ? (' (v' + String(snapshot.lastUpdatedVersion).replace(/^v/i, '') + ')') : ''))
                    : 'Initial install';
            }

            const notesWrap = widget.querySelector('[data-update-notes-wrap]');
            const notesList = widget.querySelector('[data-update-notes-list]');
            if (notesWrap && notesList) {
                notesList.replaceChildren();
                const notes = Array.isArray(snapshot.releaseNotes) ? snapshot.releaseNotes : [];
                if (notes.length > 0) {
                    notes.slice(0, 5).forEach(note => {
                        const li = document.createElement('li');
                        li.textContent = note;
                        notesList.appendChild(li);
                    });
                    notesWrap.hidden = false;
                } else {
                    notesWrap.hidden = true;
                }
            }

            if (applyBtn) {
                const canApplyNow = Boolean(snapshot.webUpdateAvailable || (snapshot.nativeStagedReady && snapshot.nativeCanInstall !== false));
                applyBtn.hidden = !canApplyNow;
                if (canApplyNow) {
                    applyBtn.textContent = snapshot.nativeStagedReady && !snapshot.webUpdateAvailable
                        ? (snapshot.platform === 'desktop' ? 'Restart to Update' : 'Install Update')
                        : 'Update Now';
                }
            }
        });
    }

    function bindSettingsWidgets() {
        if (!document.querySelectorAll) return;
        const widgets = document.querySelectorAll('[data-app-updates-widget]');
        if (!widgets || !widgets.length) return;

        widgets.forEach(widget => {
            const checkBtn = widget.querySelector('[data-update-check-btn]');
            if (checkBtn && !checkBtn.__appUpdaterBound) {
                checkBtn.__appUpdaterBound = true;
                checkBtn.addEventListener('click', () => handleManualSettingsCheck(widget, checkBtn));
            }
            const applyBtn = widget.querySelector('[data-update-apply-btn]');
            if (applyBtn && !applyBtn.__appUpdaterBound) {
                applyBtn.__appUpdaterBound = true;
                applyBtn.addEventListener('click', () => applySystemUpdate());
            }
        });
        syncSettingsWidgets(getPublicStateSnapshot());
    }

    async function handleManualSettingsCheck(widget, btn) {
        const feedback = widget.querySelector('[data-update-feedback]');
        const originalText = btn.textContent;
        btn.disabled = true;
        btn.textContent = 'Checking...';
        if (feedback) {
            feedback.style.display = 'block';
            feedback.dataset.tone = 'info';
            feedback.textContent = 'Checking server and platform update channels...';
        }

        try {
            const result = await checkServerVersion(true, true);
            const state = getPublicStateSnapshot();
            if (!feedback) return;

            if (result && result.checkFailed) {
                feedback.dataset.tone = 'error';
                feedback.textContent = (navigator.onLine === false)
                    ? 'You are offline. Automatic checks will resume when reconnected.'
                    : 'Unable to check for updates right now. Automatic retry is scheduled.';
            } else if (result && (result.updateAvailable || result.apkUpdateAvailable) || state.updateAvailable) {
                feedback.dataset.tone = 'amber';
                feedback.textContent = state.nativeStagedReady
                    ? 'A verified update is downloaded and ready to install.'
                    : 'A compatible update is ready. Click Update Now or let it apply safely when idle.';
            } else {
                feedback.dataset.tone = 'success';
                feedback.textContent = 'You are up to date (v' + String(state.installedVersion || DOC_INSTALLED_VER).replace(/^v/i, '') + ').';
            }
        } catch (err) {
            if (feedback) {
                feedback.dataset.tone = 'error';
                feedback.textContent = 'Unable to complete update check: ' + (err?.message || 'Network error');
            }
        } finally {
            btn.disabled = false;
            btn.textContent = originalText || 'Check for Updates';
            syncSettingsWidgets(getPublicStateSnapshot());
        }
    }

    function releaseKey(build, commit, swVersion) {
        return [build || '', commit || '', swVersion || ''].join('|');
    }

    function getLatestReleaseKey() {
        return releaseKey(latestDetectedBuildId || DOC_BUILD_ID, latestDetectedCommitHash || DOC_COMMIT_HASH, latestDetectedSwVersion || DOC_SW_VER);
    }

    function hasUnappliedRelease() {
        const latest = getLatestReleaseKey();
        // The HTML currently on screen is the only trustworthy evidence that a
        // release actually loaded. A localStorage flag can survive a failed reload.
        const loaded = releaseKey(DOC_BUILD_ID, DOC_COMMIT_HASH, DOC_SW_VER);
        if (latest === loaded) {
            try { localStorage.setItem('pwa_applied_release_key', loaded); } catch(e) {}
            return false;
        }
        return latest !== '||';
    }

    // Announcement identity is the published version, never a build or git commit.
    function getUpdateAnnouncementKey(version) {
        return 'release:' + String(version).replace(/^[vV]/, '');
    }

    function readUpdatePreference(key) {
        try { return localStorage.getItem(key) || sessionStorage.getItem(key) || ''; } catch (e) {
            try { return sessionStorage.getItem(key) || ''; } catch (ignored) { return ''; }
        }
    }

    function writeUpdatePreference(key, value) {
        try { localStorage.setItem(key, value); } catch (e) {}
        try { sessionStorage.setItem(key, value); } catch (e) {}
    }

    function normalizePriority(rawPriority, rawMode) {
        const p = String(rawPriority || '').trim().toLowerCase();
        if (p === 'minor' || p === 'major' || p === 'critical') return p;
        const m = String(rawMode || '').trim().toLowerCase();
        if (m === 'critical') return 'critical';
        if (m === 'announcement') return 'major';
        return 'minor';
    }

    function priorityToPromptMode(priority) {
        if (priority === 'critical') return 'critical';
        if (priority === 'major') return 'announcement';
        return 'silent';
    }

    function updatePromptMode(version, isManualCheck = false) {
        const minimum = latestUpdatePolicy.minimum_supported_version;
        if (typeof minimum === 'string' && /^\d+(\.\d+)*$/.test(minimum)
                && compareSemver(minimum, version) <= 0 && compareSemver(getInstalledVersion(), minimum) < 0) {
            return 'critical';
        }
        const policyMatches = latestUpdatePolicy.version === version;
        const priority = policyMatches
            ? normalizePriority(latestUpdatePolicy.priority, latestUpdatePolicy.mode)
            : 'minor';
        if (priority === 'minor') {
            return isManualCheck ? 'announcement' : 'silent';
        }
        // Rebuilding the same release never repeats its announcement or critical prompt.
        if (compareSemver(version, getInstalledVersion()) <= 0) {
            return isManualCheck ? 'announcement' : 'silent';
        }
        return priorityToPromptMode(priority);
    }

    // Cross-tab synchronization via BroadcastChannel
    let pwaBroadcastChannel = null;
    try {
        if ('BroadcastChannel' in window) {
            pwaBroadcastChannel = new BroadcastChannel('pwa_update_channel');
            pwaBroadcastChannel.onmessage = function(e) {
                if (e.data && e.data.type === 'APP_UPDATED') {
                    // Refresh manifest state without interrupting an active sibling tab.
                    checkServerVersion(false, false);
                }
            };
        }
    } catch(e) {}

    window.addEventListener('storage', function(e) {
        if (e.key === 'pwa_tab_updated_at' && e.newValue) {
            checkServerVersion(false, false);
        }
    });

    function extractReleaseNotes(serverData, changelog) {
        const notes = [];
        const addItems = (list) => {
            if (!Array.isArray(list)) return;
            for (const item of list) {
                if (typeof item === 'string' && item.trim() && !notes.includes(item.trim())) {
                    notes.push(item.trim());
                }
            }
        };
        addItems(serverData?.release_notes);
        addItems(serverData?.update?.notes);
        if (notes.length === 0 && changelog) {
            addItems(changelog.security);
            addItems(changelog.features);
            addItems(changelog.improvements);
            addItems(changelog.bugFixes);
        }
        return notes.slice(0, 5);
    }

    function renderPopupReleaseNotes(notes) {
        const notesEl = document.getElementById('pwaUpdateNotes');
        if (!notesEl) return;
        notesEl.replaceChildren();
        const list = Array.isArray(notes) ? notes.filter(n => typeof n === 'string' && n.trim()) : [];
        if (list.length === 0) {
            notesEl.hidden = true;
            return;
        }
        list.slice(0, 4).forEach(note => {
            const li = document.createElement('li');
            li.textContent = note;
            notesEl.appendChild(li);
        });
        notesEl.hidden = false;
    }

    function updateChangelogUI(changelog) {
        if (!changelog) return;
        currentChangelogData = changelog;

        const badge = document.getElementById('pwaUpdateVersionBadge');
        if (badge) {
            badge.textContent = changelog.version_display || ('Version ' + (changelog.version || latestDetectedVersion || DOC_LATEST_VER));
        }

        const pillBadge = document.getElementById('pwaPillVersionBadge');
        if (pillBadge) {
            const clean = String(changelog.version || latestDetectedVersion || DOC_LATEST_VER).trim();
            pillBadge.textContent = clean.startsWith('v') ? clean : 'v' + clean;
        }

        const titleEl = document.getElementById('pwaUpdateTitle');
        if (titleEl) {
            titleEl.textContent = 'Update Available';
        }

        const subEl = document.getElementById('pwaUpdateSubtitle');
        if (subEl) {
            const verDisplay = changelog.version || latestDetectedVersion || DOC_LATEST_VER;
            subEl.textContent = changelog.description || ('A new version (Version ' + verDisplay + ') is available to install.');
        }
    }

    // ── 1.1 Semantic & Continuous Version Comparison (Latest Version > Installed Version) ──
    function parseSemver(v) {
        if (!v && v !== 0) return [0];
        let cleaned = String(v).trim().replace(/^Version\s*/i, '').replace(/^[vV]/, '');
        if (cleaned.includes('_')) {
            cleaned = cleaned.split('_')[0];
        }
        const parts = cleaned.split('.').map(function(p) {
            const num = parseInt(p.replace(/[^\d]/g, ''), 10);
            return isNaN(num) ? 0 : num;
        });
        return parts.length ? parts : [0];
    }

    function compareSemver(v1, v2) {
        const p1 = parseSemver(v1);
        const p2 = parseSemver(v2);
        const maxLen = Math.max(p1.length, p2.length);
        for (let i = 0; i < maxLen; i++) {
            const num1 = p1[i] !== undefined ? p1[i] : 0;
            const num2 = p2[i] !== undefined ? p2[i] : 0;
            if (num1 > num2) return 1;
            if (num1 < num2) return -1;
        }
        return 0;
    }

    function parseSwNum(v) {
        if (!v) return 0;
        const num = parseInt(String(v).replace(/[^\d]/g, ''), 10);
        return isNaN(num) ? 0 : num;
    }

    function getInstalledVersion() {
        // Server-rendered HTML identifies the code this tab is actually running.
        return document.querySelector('meta[name="app-installed-version"]')?.content || DOC_INSTALLED_VER;
    }

    function getInstalledSwVersion() {
        const metaSw = document.querySelector('meta[name="sw-build-version"]')?.content || DOC_SW_VER || '';
        const storedSw = localStorage.getItem('pwa_installed_sw_version');
        if (metaSw && storedSw) {
            if (parseSwNum(metaSw) >= parseSwNum(storedSw)) {
                localStorage.setItem('pwa_installed_sw_version', metaSw);
                return metaSw;
            }
            return storedSw;
        }
        return metaSw || storedSw || '';
    }

    function getLatestVersion(serverData = null) {
        if (serverData && (serverData.installed_version || serverData.latest_version)) {
            return serverData.installed_version || serverData.latest_version;
        }
        return DOC_LATEST_VER || DOC_INSTALLED_VER;
    }

    // ── 1.2 DOM Health: Ensure PWA Modals & Overlays live in document.body ──
    function ensurePwaModalsInBody() {
        if (!document.body) return false;
        ['pwaInstallBanner', 'pwaIosModal', 'pwaUpdateBackdrop', 'pwaSystemUpdatePopup', 'pwaUpdatePill', 'pwaSystemUpdatedToast', 'pwaNetworkToast'].forEach(function(id) {
            const el = document.getElementById(id);
            if (el && el.parentElement !== document.body) {
                document.body.appendChild(el);
            }
        });
        return true;
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', () => {
            ensurePwaModalsInBody();
            bindSettingsWidgets();
        });
    } else {
        ensurePwaModalsInBody();
        bindSettingsWidgets();
    }

    try {
        const _stored = localStorage.getItem('pwa_installed_version');
        if (!_stored) {
            localStorage.setItem('pwa_installed_version', DOC_INSTALLED_VER);
            localStorage.setItem('pwa_app_version', DOC_INSTALLED_VER);
            if (DOC_SW_VER) localStorage.setItem('pwa_installed_sw_version', DOC_SW_VER);
            if (DOC_SW_MTIME) localStorage.setItem('pwa_applied_sw_mtime', String(DOC_SW_MTIME));
        }
    } catch(e) {}

    function getAppliedSwMtime() {
        const stored = localStorage.getItem('pwa_applied_sw_mtime');
        if (stored) {
            return parseInt(stored, 10);
        }
        return DOC_SW_MTIME || 0;
    }

    function checkInstantUpdateAvailable() {
        // Never offer an update based only on cached HTML or a published version
        // number. The server check confirms a deployable build is available.
        return false;
    }

    function showUpdateFallbackPill(version = null) {
        const installedVer = getInstalledVersion();
        const targetVer = version || latestDetectedVersion || getLatestVersion();
        if (compareSemver(targetVer, installedVer) <= 0 && !hasUnappliedRelease() && !updaterState.nativeStagedReady) {
            hideUpdateFallbackPill();
            return;
        }
        ensurePwaModalsInBody();
        const pill = document.getElementById('pwaUpdatePill');
        if (!pill) return;
        const badge = document.getElementById('pwaPillVersionBadge');
        if (badge) {
            const clean = String(targetVer).trim();
            badge.textContent = clean.startsWith('v') ? clean : 'v' + clean;
        }
        pill.style.display = 'flex';
        void pill.offsetHeight;
        pill.classList.add('show');
    }

    function hideUpdateFallbackPill() {
        const pill = document.getElementById('pwaUpdatePill');
        if (!pill) return;
        pill.classList.remove('show');
        pill.style.display = 'none';
    }

    function hideModalElementsIfUpToDate() {
        const popup = document.getElementById('pwaSystemUpdatePopup');
        if (popup) {
            popup.classList.remove('show');
            popup.style.display = 'none';
        }
        const backdrop = document.getElementById('pwaUpdateBackdrop');
        if (backdrop) {
            backdrop.classList.remove('show');
            backdrop.style.display = 'none';
        }
        hideUpdateFallbackPill();
    }

    // ── Toast Helper: "System Updated ✓" (Auto-dismissing unobtrusive notification) ──
    let systemUpdatedToastTimer = null;
    function showSystemUpdatedToast(version = null) {
        ensurePwaModalsInBody();
        const toast = document.getElementById('pwaSystemUpdatedToast');
        if (!toast) return;

        if (version) {
            const descEl = document.getElementById('pwaSystemUpdatedDesc');
            if (descEl) {
                const cleanVer = String(version).trim();
                const verText = cleanVer.startsWith('v') ? cleanVer : 'v' + cleanVer;
                descEl.textContent = 'You are now using the latest version (' + verText + ').';
            }
        }

        toast.classList.remove('pwa-toast-hide');
        toast.style.display = 'flex';

        if (systemUpdatedToastTimer) clearTimeout(systemUpdatedToastTimer);
        systemUpdatedToastTimer = setTimeout(hideSystemUpdatedToast, 4000);
    }

    function hideSystemUpdatedToast() {
        const toast = document.getElementById('pwaSystemUpdatedToast');
        if (!toast) return;
        toast.classList.add('pwa-toast-hide');
        setTimeout(() => {
            toast.style.display = 'none';
            toast.classList.remove('pwa-toast-hide');
        }, 300);
    }

    // ── Activity & Unsaved-Work Safety Tracking ──
    const dirtyUpdateForms = new Set();
    const dirtyStandaloneFields = new Set();

    function markUserActive() {
        lastUserActivityAt = Date.now();
        if (updaterState.webUpdateAvailable && updaterState.priority === 'minor') {
            scheduleIdleActivation();
        }
    }

    ['pointerdown', 'keydown', 'touchstart', 'wheel'].forEach(evtName => {
        try { document.addEventListener(evtName, markUserActive, { passive: true, capture: true }); } catch (e) {}
    });

    document.addEventListener('input', trackUpdateFormChanges, true);
    document.addEventListener('change', trackUpdateFormChanges, true);
    document.addEventListener('reset', event => {
        dirtyUpdateForms.delete(event.target);
        if (event.target && event.target.elements) {
            Array.from(event.target.elements).forEach(el => dirtyStandaloneFields.delete(el));
        }
    }, true);
    document.addEventListener('keydown', event => {
        const popup = document.getElementById('pwaSystemUpdatePopup');
        if (event.key === 'Tab' && popup?.dataset.updateMode === 'critical' && popup.classList.contains('show')) {
            event.preventDefault();
            document.getElementById('pwaApplyUpdateBtn')?.focus({ preventScroll: true });
        }
    });

    function trackUpdateFormChanges(event) {
        markUserActive();
        const field = event.target;
        if (!field || field.type === 'search' || field.dataset?.updateSafe === 'true') return;
        if (field.form) {
            if (String(field.form.method || '').toLowerCase() === 'get') return;
            dirtyUpdateForms.add(field.form);
            return;
        }
        if (/^(INPUT|TEXTAREA|SELECT)$/i.test(field.tagName || '')) {
            dirtyStandaloneFields.add(field);
        }
    }

    function activeAttendanceUpdateReason() {
        for (const form of dirtyUpdateForms) {
            if (form.isConnected) return 'Save your changes or leave this page before updating.';
            dirtyUpdateForms.delete(form);
        }
        for (const field of dirtyStandaloneFields) {
            if (field.isConnected) return 'Finish editing your input before updating.';
            dirtyStandaloneFields.delete(field);
        }
        if (document.activeElement && document.activeElement.isContentEditable) {
            return 'Finish editing before updating.';
        }
        if ((window.__pwaInFlightMutations || 0) > 0) {
            return 'Please wait for your current save to finish before updating.';
        }
        if (typeof document.querySelectorAll === 'function') {
            const cameraActive = Array.from(document.querySelectorAll('video')).some(video =>
                video.srcObject?.getVideoTracks?.().some(track => track.readyState === 'live')
            );
            if (cameraActive) return 'Finish using the camera before updating.';
        }
        const scanner = document.getElementById('studentScannerModal');
        if (scanner && scanner.style.display === 'flex') {
            return 'Close the attendance scanner before updating.';
        }
        if (typeof document.querySelector === 'function') {
            const openModal = document.querySelector('.modal.show, [role="dialog"][aria-modal="true"]:not(#pwaSystemUpdatePopup):not(#pwaIosModal)');
            if (openModal && openModal.style?.display !== 'none') {
                return 'Close the active dialog before updating.';
            }
        }
        if (typeof window.attendanceUpdateGuard === 'function') {
            try { return window.attendanceUpdateGuard() || null; } catch (e) {
                return 'Finish the attendance session before updating.';
            }
        }
        return null;
    }

    async function updateBlockReason() {
        const activeReason = activeAttendanceUpdateReason();
        if (activeReason) return activeReason;
        if (window.OfflineAttendance?.getPendingCount) {
            try {
                const pending = await window.OfflineAttendance.getPendingCount();
                lastKnownOfflinePending = Number(pending) || 0;
                if (lastKnownOfflinePending > 0) {
                    return lastKnownOfflinePending + ' attendance record' + (lastKnownOfflinePending === 1 ? ' is' : 's are') + ' waiting to sync. Sync them before updating.';
                }
            } catch (e) {
                return 'Unable to verify offline attendance records. Please reconnect and try again.';
            }
        }
        return null;
    }

    function hasActiveBlockingWorkSync() {
        if (activeAttendanceUpdateReason()) return true;
        if (lastKnownOfflinePending > 0) return true;
        return false;
    }

    function isUserIdle(idleMs = IDLE_ACTIVATE_MS) {
        return (Date.now() - lastUserActivityAt) >= idleMs;
    }

    // ── Safe Lifecycle Activation (Non-Intrusive by Default) ──
    function clearIdleTimer() {
        if (idleActivateTimer) {
            clearTimeout(idleActivateTimer);
            idleActivateTimer = null;
        }
    }

    function scheduleIdleActivation() {
        clearIdleTimer();
        if (!updaterState.webUpdateAvailable || updaterState.priority !== 'minor') return;
        const remaining = Math.max(0, IDLE_ACTIVATE_MS - (Date.now() - lastUserActivityAt));
        idleActivateTimer = setTimeout(async () => {
            idleActivateTimer = null;
            if (!updaterState.webUpdateAvailable || updaterState.priority !== 'minor') return;
            if (document.visibilityState === 'hidden') return;
            if (navigator.onLine === false) return;
            if (!isUserIdle(IDLE_ACTIVATE_MS)) {
                scheduleIdleActivation();
                return;
            }
            const blocked = await updateBlockReason();
            if (!blocked) {
                await applySystemUpdate({ silent: true });
            } else {
                scheduleIdleActivation();
            }
        }, remaining);
    }

    function installSafeNavigationActivation() {
        if (safeNavigationBound) return;
        safeNavigationBound = true;
        document.addEventListener('click', (event) => {
            if (!updaterState.webUpdateAvailable || updaterState.priority !== 'minor') return;
            if (!swRegistration || !swRegistration.waiting) return;
            if (event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
            const anchor = event.target && typeof event.target.closest === 'function' ? event.target.closest('a[href]') : null;
            if (!anchor) return;
            if (anchor.target && anchor.target !== '_self') return;
            if (anchor.hasAttribute('download')) return;
            const rawHref = anchor.getAttribute('href') || '';
            if (!rawHref || rawHref.startsWith('#')) return;

            let targetUrl;
            try {
                targetUrl = new URL(anchor.href, window.location.href);
            } catch (e) {
                return;
            }
            if (targetUrl.origin !== window.location.origin) return;
            if (targetUrl.pathname === window.location.pathname && targetUrl.search === window.location.search && targetUrl.hash) return;
            if (/^\/(logout|download|downloads)\b/i.test(targetUrl.pathname)) return;
            if (navigator.onLine === false || hasActiveBlockingWorkSync()) return;

            event.preventDefault();
            const targetVer = latestDetectedVersion || getLatestVersion();
            try {
                sessionStorage.setItem('pwa_pending_release_key', getLatestReleaseKey());
                sessionStorage.setItem('pwa_pending_version', targetVer);
                sessionStorage.setItem('pwa_updating', 'true');
            } catch (e) {}

            let navigated = false;
            const proceed = () => {
                if (navigated) return;
                navigated = true;
                try {
                    window.location.assign(targetUrl.toString());
                } catch (err) {
                    window.location.href = targetUrl.toString();
                }
            };

            if ('serviceWorker' in navigator && navigator.serviceWorker && typeof navigator.serviceWorker.addEventListener === 'function') {
                navigator.serviceWorker.addEventListener('controllerchange', proceed, { once: true });
            }
            try {
                swRegistration.waiting.postMessage({ action: 'skipWaiting', type: 'SKIP_WAITING' });
            } catch (e) {}
            setTimeout(proceed, 250);
        }, true);
    }

    function scheduleSafeActivation() {
        if (!updaterState.webUpdateAvailable) return;
        installSafeNavigationActivation();
        if (updaterState.priority === 'minor') {
            scheduleIdleActivation();
        }
    }

    // ── Toast/Prompt Helper: Priority-aware Update Prompt ──
    async function showUpdateReadyPrompt(version = null, force = false, changelog = null, isManualCheck = false) {
        if (version) latestDetectedVersion = version;

        const isNativeOnly = Boolean(updaterState.nativeStagedReady && !updaterState.webUpdateAvailable);
        const targetVersion = version || (isNativeOnly ? (updaterState.latestNativeVersion || updaterState.installedVersion) : (latestDetectedVersion || getLatestVersion()));
        const installedVer = getInstalledVersion();
        let promptMode = isNativeOnly
            ? (updaterState.priority === 'critical' ? 'critical' : (updaterState.priority === 'major' || isManualCheck ? 'announcement' : 'silent'))
            : updatePromptMode(targetVersion, isManualCheck);

        if (promptMode === 'silent' && !isManualCheck) {
            hideModalElementsIfUpToDate();
            return;
        }

        if (!isManualCheck && !isNativeOnly && compareSemver(targetVersion, installedVer) <= 0 && !hasUnappliedRelease()) {
            hideModalElementsIfUpToDate();
            return;
        }

        if (!document.body || !document.getElementById('pwaSystemUpdatePopup')) {
            if (document.readyState === 'loading') {
                document.addEventListener('DOMContentLoaded', function() {
                    showUpdateReadyPrompt(targetVersion, force, changelog, isManualCheck);
                }, { once: true });
                return;
            }
        }

        ensurePwaModalsInBody();

        const activeWorkReason = await updateBlockReason();
        if (activeWorkReason && !isManualCheck) {
            hideModalElementsIfUpToDate();
            if (promptMode === 'critical') {
                if (criticalRetryTimer) clearTimeout(criticalRetryTimer);
                criticalRetryTimer = setTimeout(() => {
                    criticalRetryTimer = null;
                    showUpdateReadyPrompt(targetVersion, false, changelog, false);
                }, 5000);
            }
            return;
        }
        if (criticalRetryTimer) {
            clearTimeout(criticalRetryTimer);
            criticalRetryTimer = null;
        }
        // A manual check during work can explain the update without trapping
        // the user in a required dialog that prevents saving that same work.
        if (activeWorkReason && isManualCheck) promptMode = 'announcement';

        const popup = document.getElementById('pwaSystemUpdatePopup');
        if (popup && (popup.classList.contains('show') || popup.style.display === 'flex') && !force && !isManualCheck
                && popup.dataset.updateMode === promptMode && popup.dataset.updateVersion === targetVersion) {
            return;
        }

        const currentUpdateKey = getUpdateAnnouncementKey(targetVersion);
        const dismissedTag = readUpdatePreference('pwa_update_dismissed_tag');
        const announcedTag = readUpdatePreference('pwa_update_announced_tag');
        if (!isManualCheck && promptMode !== 'critical' && (dismissedTag === currentUpdateKey || announcedTag === currentUpdateKey)) {
            hideModalElementsIfUpToDate();
            return;
        }

        hideUpdateFallbackPill();

        if (changelog) {
            updateChangelogUI(changelog);
        } else if (version && !isNativeOnly) {
            const verParam = '?v=' + encodeURIComponent(version);
            fetch('/pwa/version' + verParam, { cache: 'no-store' })
                .then(function(r) { return r.json(); })
                .then(function(d) {
                    if (d && d.changelog) {
                        updateChangelogUI(d.changelog);
                        renderPopupReleaseNotes(extractReleaseNotes(d, d.changelog));
                    }
                })
                .catch(function() {});
        }

        renderPopupReleaseNotes(updaterState.releaseNotes);

        const tagEl = document.getElementById('pwaUpdateTag');
        if (tagEl) {
            tagEl.textContent = promptMode === 'critical' ? '! Required Update' : '\u2713 Update Ready';
        }

        const titleEl = document.getElementById('pwaUpdateTitle');
        if (titleEl) titleEl.textContent = promptMode === 'critical' ? 'Important Update Required' : 'Update Available';

        const badge = document.getElementById('pwaUpdateVersionBadge');
        if (badge) {
            const cleanVer = String(targetVersion).trim();
            badge.textContent = cleanVer.toLowerCase().startsWith('v') ? ('Version ' + cleanVer.substring(1)) : ('Version ' + cleanVer);
        }

        const subEl = document.getElementById('pwaUpdateSubtitle');
        if (subEl) {
            if (activeWorkReason) {
                subEl.textContent = activeWorkReason;
            } else if (promptMode === 'critical') {
                subEl.textContent = updaterState.reason || 'A critical update is required to stay compatible. Your session and data will be preserved.';
            } else if (isNativeOnly) {
                subEl.textContent = updaterState.platform === 'desktop'
                    ? 'Smart Attendance Desktop ' + badge?.textContent + ' is downloaded and verified. Restart when ready to finish updating.'
                    : 'Smart Attendance ' + badge?.textContent + ' is downloaded and verified. Tap Install Update to upgrade in-place.';
            } else {
                subEl.textContent = compareSemver(targetVersion, installedVer) > 0
                    ? 'Version ' + String(targetVersion).replace(/^v/i, '') + ' is ready in the background.'
                    : 'A new app update is ready to activate.';
            }
        }

        const btnText = document.getElementById('pwaApplyUpdateBtnText');
        if (btnText) {
            btnText.textContent = isNativeOnly
                ? (updaterState.platform === 'desktop' ? 'Restart to Update' : 'Install Update')
                : 'Update Now';
        }

        const backdrop = document.getElementById('pwaUpdateBackdrop');
        if (backdrop) {
            backdrop.classList.toggle('show', promptMode === 'critical');
            backdrop.style.setProperty('display', promptMode === 'critical' ? 'block' : 'none', 'important');
        }

        for (const id of ['pwaLaterUpdateBtn', 'pwaDismissUpdatePopupBtn']) {
            const button = document.getElementById(id);
            if (button) button.style.setProperty('display', promptMode === 'critical' ? 'none' : '', 'important');
        }
        if (popup) {
            popup.dataset.updateMode = promptMode;
            popup.dataset.updateVersion = targetVersion;
            popup.setAttribute('role', promptMode === 'critical' ? 'dialog' : 'region');
            if (promptMode === 'critical') popup.setAttribute('aria-modal', 'true');
            else popup.removeAttribute('aria-modal');
            popup.setAttribute('aria-labelledby', 'pwaUpdateTitle');
            popup.setAttribute('aria-describedby', 'pwaUpdateSubtitle');
            popup.classList.add('show');
            popup.style.setProperty('display', 'flex', 'important');
        }
        if (promptMode === 'announcement' && !isManualCheck) {
            writeUpdatePreference('pwa_update_announced_tag', currentUpdateKey);
        }
        if (promptMode === 'critical') {
            document.getElementById('pwaApplyUpdateBtn')?.focus({ preventScroll: true });
        }
    }

    function showAppUpdatePopup(version, force = false, changelog = null) {
        return showUpdateReadyPrompt(version, force, changelog, force);
    }

    function hideAppUpdatePopup(version) {
        const targetVersion = version || latestDetectedVersion || getLatestVersion();
        const popup = document.getElementById('pwaSystemUpdatePopup');
        if (popup?.dataset.updateMode === 'critical' && popup.classList.contains('show')) return;
        if (popup) {
            popup.classList.remove('show');
            popup.style.display = 'none';
        }

        const backdrop = document.getElementById('pwaUpdateBackdrop');
        if (backdrop) {
            backdrop.classList.remove('show');
            backdrop.style.display = 'none';
        }

        const currentUpdateKey = getUpdateAnnouncementKey(targetVersion);
        const dismissNow = String(Date.now());
        writeUpdatePreference('pwa_update_dismissed_ver', targetVersion);
        writeUpdatePreference('pwa_update_dismissed_tag', currentUpdateKey);
        writeUpdatePreference('pwa_update_dismissed_at', dismissNow);

        // Keep a subtle pill available if user explicitly dismissed a staged major/native update
        if (updaterState.updateAvailable && (updaterState.priority === 'major' || updaterState.nativeStagedReady)) {
            showUpdateFallbackPill(targetVersion);
        } else {
            hideUpdateFallbackPill();
        }
    }

    async function applySystemUpdate({ silent = false } = {}) {
        if (isApplyingUpdate) return false;

        // If only a native wrapper update is staged, invoke the platform installer safely
        if (updaterState.nativeStagedReady && !updaterState.webUpdateAvailable) {
            if (updaterState.platform === 'android' && window.AndroidDeviceBridge && typeof window.AndroidDeviceBridge.installAppUpdate === 'function') {
                hideModalElementsIfUpToDate();
                window.AndroidDeviceBridge.installAppUpdate();
                return true;
            }
            if (updaterState.platform === 'desktop' && window.DesktopUpdateBridge && typeof window.DesktopUpdateBridge.installUpdate === 'function') {
                hideModalElementsIfUpToDate();
                window.DesktopUpdateBridge.installUpdate();
                return true;
            }
        }

        if (navigator.onLine === false) {
            return false;
        }

        const blocked = await updateBlockReason();
        if (blocked) {
            const subtitle = document.getElementById('pwaUpdateSubtitle');
            if (subtitle && !silent) subtitle.textContent = blocked;
            return false;
        }

        isApplyingUpdate = true;
        clearIdleTimer();
        if (criticalRetryTimer) {
            clearTimeout(criticalRetryTimer);
            criticalRetryTimer = null;
        }
        updaterState.status = 'applying';
        emitUpdaterState();

        const btnText = document.getElementById('pwaApplyUpdateBtnText');
        if (btnText && !silent) btnText.textContent = 'Updating...';
        const applyBtn = document.getElementById('pwaApplyUpdateBtn');
        if (applyBtn && !silent) {
            const spinIcon = applyBtn.querySelector('.pwa-update-spin-icon');
            if (spinIcon) spinIcon.style.display = 'inline-block';
            applyBtn.style.opacity = '0.85';
            applyBtn.style.pointerEvents = 'none';
        }

        const targetVer = latestDetectedVersion || getLatestVersion();
        const targetKey = getLatestReleaseKey();
        try {
            sessionStorage.setItem('pwa_pending_release_key', targetKey);
            sessionStorage.setItem('pwa_pending_version', targetVer);
            sessionStorage.setItem('pwa_updating', 'true');
            writeUpdatePreference('pwa_update_dismissed_tag', getUpdateAnnouncementKey(targetVer));
        } catch (e) {}

        if (pwaBroadcastChannel) {
            try {
                pwaBroadcastChannel.postMessage({ type: 'APP_UPDATED', version: targetVer });
                pwaBroadcastChannel.postMessage({ type: 'VERSION_CHANGED', version: targetVer });
            } catch(e) {}
        }
        try { localStorage.setItem('pwa_tab_updated_at', String(Date.now())); } catch(e) {}

        hideModalElementsIfUpToDate();

        let swActivationPromise = Promise.resolve();
        if (swRegistration && swRegistration.waiting) {
            swActivationPromise = new Promise(resolve => {
                let done = false;
                const finish = () => {
                    if (!done) {
                        done = true;
                        resolve();
                    }
                };
                if ('serviceWorker' in navigator && navigator.serviceWorker && typeof navigator.serviceWorker.addEventListener === 'function') {
                    navigator.serviceWorker.addEventListener('controllerchange', finish, { once: true });
                }
                try {
                    swRegistration.waiting.postMessage({ action: 'skipWaiting', type: 'SKIP_WAITING' });
                } catch(e) {
                    finish();
                }
                setTimeout(finish, 900);
            });
        }

        let reloaded = false;
        const doReload = async () => {
            if (reloaded) return;
            const reason = await updateBlockReason();
            if (reason || navigator.onLine === false) {
                isApplyingUpdate = false;
                updaterState.status = 'ready';
                emitUpdaterState();
                try {
                    sessionStorage.removeItem('pwa_updating');
                    sessionStorage.removeItem('pwa_pending_release_key');
                    sessionStorage.removeItem('pwa_pending_version');
                } catch (e) {}
                if (applyBtn) {
                    applyBtn.style.opacity = '';
                    applyBtn.style.pointerEvents = '';
                    const spinIcon = applyBtn.querySelector('.pwa-update-spin-icon');
                    if (spinIcon) spinIcon.style.display = 'none';
                }
                if (!silent && reason) {
                    await showUpdateReadyPrompt(targetVer, true, currentChangelogData, true);
                    const subtitle = document.getElementById('pwaUpdateSubtitle');
                    if (subtitle) subtitle.textContent = reason;
                }
                return;
            }
            reloaded = true;
            try {
                const currentUrl = new URL(window.location.href);
                currentUrl.searchParams.set('_v', targetVer);
                currentUrl.searchParams.set('_t', String(Date.now()));
                window.location.replace(currentUrl.toString());
            } catch(e) {
                window.location.reload();
            }
        };

        // Clean only retired caches (never wipe the active/new target SW cache)
        const retiredCacheCleanup = ('caches' in window && latestDetectedSwVersion)
            ? caches.keys()
                .then(keys => Promise.all(
                    keys
                        .filter(k => (k.startsWith('attendance-v') || k.startsWith('attendance-runtime-v'))
                            && k !== ('attendance-' + latestDetectedSwVersion)
                            && k !== ('attendance-runtime-' + latestDetectedSwVersion))
                        .map(k => caches.delete(k))
                ))
                .catch(() => {})
            : Promise.resolve();

        Promise.all([swActivationPromise, retiredCacheCleanup])
            .then(() => setTimeout(doReload, 200))
            .catch(() => setTimeout(doReload, 200));

        setTimeout(doReload, 1200);
        return true;
    }

    function onNativeState(rawState) {
        let state = rawState;
        if (typeof rawState === 'string') {
            try { state = JSON.parse(rawState); } catch (e) { return; }
        }
        if (!state || typeof state !== 'object') return;
        nativeStateSnapshot = state;

        if (state.platform === 'android' || state.platform === 'desktop') {
            updaterState.platform = state.platform;
        }
        if (state.installedVersion) updaterState.nativeVersion = String(state.installedVersion);
        if (state.installedVersionCode != null) updaterState.nativeVersionCode = Number(state.installedVersionCode);
        if (state.latestVersion) updaterState.latestNativeVersion = String(state.latestVersion);
        if (state.latestVersionCode != null) updaterState.latestNativeVersionCode = Number(state.latestVersionCode);
        if (state.downloadProgress != null) updaterState.downloadProgress = Number(state.downloadProgress);
        if (state.lastCheckedAt && (!updaterState.lastCheckedAt || Number(state.lastCheckedAt) > updaterState.lastCheckedAt)) {
            updaterState.lastCheckedAt = Number(state.lastCheckedAt);
        }
        if (state.lastUpdatedAt && (!updaterState.lastUpdatedAt || Number(state.lastUpdatedAt) > updaterState.lastUpdatedAt)) {
            updaterState.lastUpdatedAt = Number(state.lastUpdatedAt);
            updaterState.lastUpdatedVersion = state.lastUpdatedVersion || updaterState.nativeVersion;
            persistUpdateState();
        }
        if (Array.isArray(state.releaseNotes) && state.releaseNotes.length > 0 && (!updaterState.releaseNotes || updaterState.releaseNotes.length === 0)) {
            updaterState.releaseNotes = state.releaseNotes.slice(0, 5);
        }
        if (state.reason && !updaterState.reason) updaterState.reason = state.reason;

        updaterState.nativeUpdateAvailable = Boolean(state.requiresNativeUpdate);
        updaterState.nativeStagedReady = Boolean(state.stagedReady);
        updaterState.nativeCanInstall = state.canInstall !== false;
        updaterState.updateAvailable = Boolean(updaterState.webUpdateAvailable || updaterState.nativeStagedReady);

        if (state.justUpdated && state.installedVersion) {
            try {
                const shownNativeVer = sessionStorage.getItem('pwa_native_updated_toast_ver');
                if (shownNativeVer !== String(state.installedVersion)) {
                    sessionStorage.setItem('pwa_native_updated_toast_ver', String(state.installedVersion));
                    showSystemUpdatedToast(state.installedVersion);
                }
            } catch (e) {
                showSystemUpdatedToast(state.installedVersion);
            }
        }

        const nativePriority = normalizePriority(state.priority, null);
        if (updaterState.nativeStagedReady && !updaterState.webUpdateAvailable) {
            updaterState.priority = nativePriority;
            updaterState.mode = priorityToPromptMode(nativePriority);
            updaterState.status = 'ready';
            if (nativePriority === 'critical' || nativePriority === 'major') {
                showUpdateReadyPrompt(state.latestVersion || updaterState.latestNativeVersion, false, null, false);
            } else {
                showUpdateFallbackPill(state.latestVersion || updaterState.latestNativeVersion);
            }
        } else if (state.status === 'downloading' && !updaterState.webUpdateAvailable) {
            updaterState.status = 'downloading';
        } else if (state.status === 'error' && !updaterState.webUpdateAvailable) {
            updaterState.error = state.error || 'Native update check encountered an issue.';
        }

        emitUpdaterState();
    }

    function hydrateNativeBridgeState() {
        try {
            if (isNativeAndroidApp() && window.AndroidDeviceBridge) {
                if (typeof window.AndroidDeviceBridge.getUpdateState === 'function') {
                    onNativeState(window.AndroidDeviceBridge.getUpdateState());
                } else if (typeof window.AndroidDeviceBridge.getAppVersionCode === 'function') {
                    updaterState.nativeVersionCode = Number(window.AndroidDeviceBridge.getAppVersionCode()) || null;
                }
            } else if (isNativeDesktopApp() && window.DesktopUpdateBridge && typeof window.DesktopUpdateBridge.getUpdateState === 'function') {
                onNativeState(window.DesktopUpdateBridge.getUpdateState());
            }
        } catch (e) {}
    }

    // Android & Desktop check natively in the background on launch/resume.
    // Manual checks and staged-native notifications route cleanly through the bridge.
    function requestNativeUpdate(serverData, isManualCheck = false) {
        if (isNativeDesktopApp() && window.DesktopUpdateBridge) {
            try {
                if (isManualCheck && typeof window.DesktopUpdateBridge.checkForUpdate === 'function') {
                    window.DesktopUpdateBridge.checkForUpdate();
                }
                const desktopMeta = serverData?.platforms?.desktop;
                if (desktopMeta && desktopMeta.version && updaterState.nativeVersion && compareSemver(desktopMeta.version, updaterState.nativeVersion) > 0) {
                    return Boolean(desktopMeta.download_url);
                }
            } catch (e) {}
            return false;
        }

        const bridge = window.AndroidDeviceBridge;
        const available = Number(serverData?.apk_version_code || serverData?.platforms?.android?.version_code);
        if (!Number.isSafeInteger(available) || available <= 0 ||
                typeof bridge?.getAppVersionCode !== 'function' ||
                typeof bridge.checkForAppUpdate !== 'function') return false;

        try {
            const installed = Number(bridge.getAppVersionCode());
            if (!Number.isSafeInteger(installed) || installed <= 0 || installed >= available) return false;
            if (isManualCheck) {
                bridge.checkForAppUpdate();
            }
            return true;
        } catch (e) {
            return false;
        }
    }

    async function checkServerVersion(force = false, isManualCheck = false) {
        const now = Date.now();
        const cooldownMs = getEffectiveCooldownMs();
        if (!force && !isManualCheck) {
            if (now < updaterState.nextAllowedCheckAt) {
                return { upToDate: true, throttled: true };
            }
            if (now - lastVersionCheckTime < cooldownMs) {
                return { upToDate: true };
            }
            try {
                const lastSharedCheck = Math.max(
                    Number(sessionStorage.getItem('pwa_last_version_check_at') || 0),
                    Number(localStorage.getItem('pwa_last_version_check_at') || 0)
                );
                if (lastSharedCheck > 0 && (now - lastSharedCheck < cooldownMs)) {
                    lastVersionCheckTime = lastSharedCheck;
                    return { upToDate: true };
                }
            } catch(e) {}
        }

        if (navigator.onLine === false) {
            updaterState.status = 'offline';
            updaterState.error = 'Device is offline.';
            emitUpdaterState();
            return { upToDate: null, checkFailed: true, offline: true };
        }

        if (isCheckingVersion && checkVersionPromise) {
            if (isManualCheck) {
                return checkVersionPromise.then(async result => {
                    if (result?.updateAvailable && !result.apkUpdateAvailable && !result.autoApplied) {
                        await showUpdateReadyPrompt(result.version, true, currentChangelogData, true);
                    }
                    return result;
                });
            }
            return checkVersionPromise;
        }
        lastVersionCheckTime = now;
        isCheckingVersion = true;
        updaterState.status = 'checking';
        updaterState.error = null;
        emitUpdaterState();

        checkVersionPromise = (async () => {
            try {
                if (swRegistration && typeof swRegistration.update === 'function') {
                    try { swRegistration.update().catch(() => {}); } catch(e) {}
                }

                const installedVer = getInstalledVersion();
                let latestVer = getLatestVersion();
                let isUpdateAvailable = false;
                let updateChangelog = currentChangelogData;
                let serverData = null;
                let serverChecked = false;

                const controller = new AbortController();
                const timeoutId = setTimeout(() => controller.abort(), 6000);

                try {
                    const query = isManualCheck && window.AndroidDeviceBridge ? '_apk_check' : '_t';
                    const platformParam = detectPlatform();
                    const url = '/pwa/version?' + query + '=' + now + '&platform=' + encodeURIComponent(platformParam);
                    const headers = { 'Accept': 'application/json' };
                    if (updaterState.etag && updaterState.cachedManifest) {
                        headers['If-None-Match'] = updaterState.etag;
                    }

                    const res = await fetch(url, {
                        cache: 'no-store',
                        headers,
                        signal: controller.signal
                    });
                    clearTimeout(timeoutId);

                    if (res.status === 304 && updaterState.cachedManifest) {
                        serverData = updaterState.cachedManifest;
                        serverChecked = true;
                    } else if (res.ok) {
                        serverData = await res.json();
                        if (serverData) {
                            serverChecked = true;
                            const nextEtag = res.headers && typeof res.headers.get === 'function' ? res.headers.get('ETag') : null;
                            if (nextEtag) updaterState.etag = nextEtag;
                            updaterState.cachedManifest = serverData;
                        }
                    }

                    if (serverData) {
                        const checkedAt = Date.now();
                        updaterState.lastCheckedAt = checkedAt;
                        updaterState.failureCount = 0;
                        updaterState.nextAllowedCheckAt = 0;
                        try {
                            sessionStorage.setItem('pwa_last_version_check_at', String(checkedAt));
                            localStorage.setItem('pwa_last_version_check_at', String(checkedAt));
                        } catch(e) {}
                        persistUpdateState();

                        latestVer = getLatestVersion(serverData);
                        latestDetectedVersion = latestVer;
                        latestUpdatePolicy = serverData.update || { mode: 'silent', priority: 'minor', version: latestVer };
                        if (serverData.sw_version) latestDetectedSwVersion = serverData.sw_version;
                        if (serverData.build) latestDetectedBuildId = serverData.build;
                        if (serverData.commit) latestDetectedCommitHash = serverData.commit;
                        if (serverData.timestamp) latestServerTimestamp = serverData.timestamp;
                        if (serverData.changelog && compareSemver(serverData.changelog.version, latestVer) === 0) {
                            updateChangelog = serverData.changelog;
                            updateChangelogUI(updateChangelog);
                        }

                        const currentActiveVer = installedVer || serverData.installed_version || latestVer;
                        if (currentActiveVer) {
                            const liveVerTag = 'v' + String(currentActiveVer).replace(/^v/i, '');
                            document.querySelectorAll('[data-app-version-tag], #loginAppVersionDesktop, #loginAppVersionMobile, #currentAppReleaseBadge, #pwaCurrentVersionBadge').forEach(el => {
                                el.textContent = liveVerTag;
                            });
                        }

                        const priority = normalizePriority(
                            serverData.priority || latestUpdatePolicy.priority,
                            latestUpdatePolicy.mode
                        );
                        const minSupported = serverData.minimum_supported_version || latestUpdatePolicy.minimum_supported_version || null;
                        const forcedCritical = typeof minSupported === 'string' && /^\d+(\.\d+)*$/.test(minSupported)
                            && compareSemver(installedVer, minSupported) < 0;

                        updaterState.latestVersion = latestVer;
                        updaterState.latestBuild = serverData.build || updaterState.latestBuild;
                        updaterState.releaseDate = serverData.release_date || updaterState.releaseDate;
                        updaterState.channel = serverData.channel || updaterState.channel;
                        updaterState.minimumSupportedVersion = minSupported;
                        updaterState.priority = forcedCritical ? 'critical' : priority;
                        updaterState.mode = priorityToPromptMode(updaterState.priority);
                        updaterState.reason = latestUpdatePolicy.reason || null;
                        updaterState.releaseNotes = extractReleaseNotes(serverData, updateChangelog);

                        if (serverData.platforms?.android && updaterState.platform === 'android') {
                            updaterState.latestNativeVersion = serverData.platforms.android.version || '';
                            updaterState.latestNativeVersionCode = serverData.platforms.android.version_code || null;
                        } else if (serverData.platforms?.desktop && updaterState.platform === 'desktop') {
                            updaterState.latestNativeVersion = serverData.platforms.desktop.version || '';
                        }

                        isUpdateAvailable = compareSemver(latestVer, installedVer) > 0 || hasUnappliedRelease();
                        updaterState.webUpdateAvailable = isUpdateAvailable;
                    }
                } catch (fetchErr) {
                    clearTimeout(timeoutId);
                }

                if (!serverChecked && !isUpdateAvailable) {
                    updaterState.failureCount += 1;
                    const backoffMs = Math.min(900000, 60000 * Math.pow(2, updaterState.failureCount - 1));
                    updaterState.nextAllowedCheckAt = Date.now() + backoffMs;
                    updaterState.status = navigator.onLine === false ? 'offline' : 'error';
                    updaterState.error = navigator.onLine === false ? 'Device is offline.' : 'Server unreachable; retry scheduled.';
                    emitUpdaterState();
                    return { upToDate: null, checkFailed: true };
                }

                updaterState.updateAvailable = Boolean(isUpdateAvailable || updaterState.nativeStagedReady);

                if (isUpdateAvailable) {
                    const swInstalling = Boolean(swRegistration && swRegistration.installing && !swRegistration.waiting);
                    updaterState.status = swInstalling ? 'downloading' : 'ready';
                    updaterState.swWaiting = Boolean(swRegistration && swRegistration.waiting);
                    emitUpdaterState();

                    scheduleSafeActivation();

                    if (isManualCheck || updaterState.priority === 'major' || updaterState.priority === 'critical') {
                        await showUpdateReadyPrompt(latestVer, isManualCheck, updateChangelog, isManualCheck);
                    }
                    return {
                        upToDate: false,
                        updateAvailable: true,
                        staged: true,
                        priority: updaterState.priority,
                        version: latestVer,
                    };
                } else if (isManualCheck && requestNativeUpdate(serverData, true)) {
                    updaterState.nativeUpdateAvailable = true;
                    updaterState.updateAvailable = true;
                    updaterState.status = updaterState.nativeStagedReady ? 'ready' : 'downloading';
                    emitUpdaterState();
                    return {
                        upToDate: false,
                        updateAvailable: true,
                        apkUpdateAvailable: updaterState.platform === 'android',
                        desktopUpdateAvailable: updaterState.platform === 'desktop',
                        version: (serverData && (serverData.apk_version_name || serverData.platforms?.desktop?.version)) || installedVer
                    };
                } else {
                    if (updaterState.platform === 'android' || updaterState.platform === 'desktop') {
                        requestNativeUpdate(serverData, isManualCheck);
                    }
                    if (!updaterState.nativeStagedReady) {
                        updaterState.status = 'up_to_date';
                        hideModalElementsIfUpToDate();
                    }
                    emitUpdaterState();
                    return { upToDate: !updaterState.nativeStagedReady, version: installedVer };
                }
            } finally {
                isCheckingVersion = false;
            }
        })();

        return checkVersionPromise;
    }

    // Confirm installation only after the new document has actually loaded.
    try {
        const pendingKey = sessionStorage.getItem('pwa_pending_release_key');
        const pendingVer = sessionStorage.getItem('pwa_pending_version');
        if (pendingKey) {
            sessionStorage.removeItem('pwa_pending_release_key');
            sessionStorage.removeItem('pwa_pending_version');
            sessionStorage.removeItem('pwa_updating');
            if (pendingKey === releaseKey(DOC_BUILD_ID, DOC_COMMIT_HASH, DOC_SW_VER)
                    && compareSemver(getInstalledVersion(), pendingVer) >= 0) {
                localStorage.setItem('pwa_applied_release_key', pendingKey);
                updaterState.lastUpdatedAt = Date.now();
                updaterState.lastUpdatedVersion = pendingVer || DOC_INSTALLED_VER;
                persistUpdateState();
                setTimeout(() => showSystemUpdatedToast(pendingVer), 400);
            }
        }
    } catch(e) {}

    window.AppUpdater = {
        check: (opts = {}) => checkServerVersion(Boolean(opts?.force || opts?.manual), Boolean(opts?.manual)),
        apply: (opts = {}) => applySystemUpdate(opts),
        dismiss: (version = null) => hideAppUpdatePopup(version),
        getState: () => getPublicStateSnapshot(),
        subscribe: (fn) => {
            if (typeof fn !== 'function') return () => {};
            stateSubscribers.add(fn);
            try { fn(getPublicStateSnapshot()); } catch (e) {}
            return () => stateSubscribers.delete(fn);
        },
        onNativeState,
        bindSettingsWidgets,
        detectPlatform,
        isSafeToApply: async () => !(await updateBlockReason()),
    };

    // Backward-compatible global helpers
    window.showSystemUpdatedToast = showSystemUpdatedToast;
    window.hideSystemUpdatedToast = hideSystemUpdatedToast;
    window.showUpdateReadyPrompt = showUpdateReadyPrompt;
    window.showAppUpdatePopup = showAppUpdatePopup;
    window.hideAppUpdatePopup = hideAppUpdatePopup;
    window.applySystemUpdate = applySystemUpdate;
    window.checkServerVersion = checkServerVersion;
    window.checkInstantUpdateAvailable = checkInstantUpdateAvailable;
    window.showUpdateFallbackPill = showUpdateFallbackPill;
    window.hideUpdateFallbackPill = hideUpdateFallbackPill;

    // ── Universal Background Lifecycle Triggers Across Desktop & Mobile ──
    try {
        if (DOC_INSTALLED_VER && DOC_LATEST_VER && compareSemver(DOC_INSTALLED_VER, DOC_LATEST_VER) >= 0) {
            localStorage.setItem('app_installed_version', DOC_INSTALLED_VER);
            localStorage.setItem('pwa_installed_version', DOC_INSTALLED_VER);
            localStorage.setItem('pwa_app_version', DOC_INSTALLED_VER);
        }
    } catch(e) {}

    hydrateNativeBridgeState();

    setTimeout(() => {
        if (document.visibilityState && document.visibilityState !== 'visible') return;
        if ('requestIdleCallback' in window) {
            window.requestIdleCallback(() => {
                if (!document.visibilityState || document.visibilityState === 'visible') checkServerVersion(false, false);
            }, { timeout: 5000 });
        } else {
            checkServerVersion(false, false);
        }
    }, /\bAndroid\b/i.test(detectUserAgent()) ? 1200 : 15000);

    setInterval(() => {
        if (!document.visibilityState || document.visibilityState === 'visible') {
            checkServerVersion(false, false);
        }
    }, getEffectivePollMs());

    let resumeVersionCheckTimer = null;
    function checkVersionOnResume(force = false) {
        if (document.visibilityState && document.visibilityState !== 'visible') return;
        if (resumeVersionCheckTimer) clearTimeout(resumeVersionCheckTimer);
        resumeVersionCheckTimer = setTimeout(() => {
            resumeVersionCheckTimer = null;
            checkServerVersion(force, false);
        }, 250);
    }

    document.addEventListener('visibilitychange', () => {
        if (document.visibilityState === 'hidden') {
            hiddenAt = Date.now();
            return;
        }
        if (document.visibilityState === 'visible') {
            const wasHiddenMs = hiddenAt ? (Date.now() - hiddenAt) : 0;
            hiddenAt = null;
            if (wasHiddenMs >= HIDDEN_ACTIVATE_MS && updaterState.webUpdateAvailable && updaterState.priority === 'minor') {
                updateBlockReason().then(blocked => {
                    if (!blocked && navigator.onLine !== false) {
                        applySystemUpdate({ silent: true });
                    }
                });
                return;
            }
            checkVersionOnResume(false);
        }
    });

    window.addEventListener('focus', () => checkVersionOnResume(false));
    window.addEventListener('pageshow', (event) => {
        if (event && event.persisted) {
            checkVersionOnResume(false);
        }
    });
    window.addEventListener('online', () => {
        updaterState.failureCount = 0;
        updaterState.nextAllowedCheckAt = 0;
        checkVersionOnResume(true);
    });
    window.addEventListener('popstate', () => {
        checkServerVersion(false, false);
    });

    // ── 2. Service Worker Registration & Real-Time Lifecycle Sync ──
    if ('serviceWorker' in navigator && navigator.serviceWorker) {
        if (typeof navigator.serviceWorker.addEventListener === 'function') {
            navigator.serviceWorker.addEventListener('controllerchange', () => {
                // Only the explicit apply action owns a guarded reload. A worker
                // activation, including one from another tab, never refreshes this page.
                if (sessionStorage.getItem('pwa_updating') !== 'true') {
                    checkServerVersion(false, false);
                }
            });
        }

        const initServiceWorker = async () => {
            try {
                const reg = await navigator.serviceWorker.register('/sw.js', {
                    scope: '/',
                    updateViaCache: 'none'
                });
                swRegistration = reg;

                if (reg.waiting) {
                    updaterState.swWaiting = true;
                    scheduleSafeActivation();
                    checkServerVersion(false, false);
                }

                reg.addEventListener('updatefound', () => {
                    const newWorker = reg.installing;
                    if (newWorker) {
                        if (updaterState.webUpdateAvailable) {
                            updaterState.status = 'downloading';
                            emitUpdaterState();
                        }
                        newWorker.addEventListener('statechange', () => {
                            if (newWorker.state === 'installed') {
                                updaterState.swWaiting = Boolean(reg.waiting);
                                if (updaterState.webUpdateAvailable) {
                                    updaterState.status = 'ready';
                                    scheduleSafeActivation();
                                    emitUpdaterState();
                                } else {
                                    checkServerVersion(false, false);
                                }
                            } else if (newWorker.state === 'redundant' && updaterState.webUpdateAvailable) {
                                updaterState.status = 'error';
                                updaterState.error = 'Background update verification failed; continuing on current version.';
                                emitUpdaterState();
                            }
                        });
                    }
                });

                navigator.serviceWorker.addEventListener('message', (event) => {
                    if (!event.data) return;
                    if (event.data.type === 'SW_UPDATE_READY' || event.data.type === 'UPDATE_AVAILABLE' || event.data.type === 'UPDATE_WAITING') {
                        updaterState.swWaiting = Boolean(swRegistration && swRegistration.waiting);
                        checkServerVersion(false, false);
                    }
                });
            } catch (err) {
                console.warn('PWA service worker registration notice:', err);
            }
        };

        if (document.readyState === 'complete') {
            initServiceWorker();
        } else {
            window.addEventListener('load', initServiceWorker, { once: true });
        }
    }

    // ── 3. Standalone State & Universal Install Display Logic ──

    async function checkIsAppInstalled() {
        if (checkIsStandalone()) return true;
        if (localStorage.getItem('pwa_apk_downloaded') === 'true') return true;
        if ('getInstalledRelatedApps' in navigator) {
            try {
                const related = await navigator.getInstalledRelatedApps();
                if (related && related.length > 0) {
                    localStorage.setItem('pwa_app_installed', 'true');
                    return true;
                }
            } catch(e) {}
        }
        if (deferredPrompt) {
            localStorage.removeItem('pwa_app_installed');
            return false;
        }
        return false;
    }

    function scheduleInstallBanner() {
        if (__PWA_CFG__.isAuthenticated) {
            // Suppress install banner and prompts completely on authenticated dashboard/portal
            return;
        }
        if (checkIsStandalone()) return;
        if (localStorage.getItem('pwa_app_installed') === 'true' || localStorage.getItem('pwa_apk_downloaded') === 'true') return;
        if (sessionStorage.getItem('pwa_banner_dismissed') === 'true') return;
        const dismissedUntil = localStorage.getItem('pwa_banner_dismissed_until');
        if (dismissedUntil && Date.now() < parseInt(dismissedUntil, 10)) return;

        setTimeout(() => {
            if (checkIsStandalone()) return;
            if (document.body.classList.contains('pwa-guide-open')) return;
            if (localStorage.getItem('pwa_app_installed') === 'true' || localStorage.getItem('pwa_apk_downloaded') === 'true') return;
            const banner = document.getElementById('pwaInstallBanner');
            if (banner && banner.style.display !== 'flex') {
                banner.style.display = 'flex';
            }
        }, 2200);
    }

    function hideInstallBanner(dismissDays = 0) {
        const banner = document.getElementById('pwaInstallBanner');
        if (banner) banner.style.display = 'none';
        sessionStorage.setItem('pwa_banner_dismissed', 'true');
        if (dismissDays > 0) {
            localStorage.setItem('pwa_banner_dismissed_until', String(Date.now() + dismissDays * 86400000));
        }
    }

    function syncPwaInstallVisibility() {
        const triggers = document.querySelectorAll('.pwa-install-trigger');
        const banner = document.getElementById('pwaInstallBanner');
        const downloadRow = document.getElementById('smartAppDownloadRow');
        if (__PWA_CFG__.isAuthenticated) {
        // On authenticated dashboard/portal: ensure no install triggers or banner are visible
        triggers.forEach(el => { el.style.setProperty('display', 'none', 'important'); el.style.visibility = 'hidden'; });
        if (banner) banner.style.display = 'none';
        if (downloadRow) downloadRow.style.display = 'none';
        } else {
        const standalone = checkIsStandalone();
        const installedFlag = localStorage.getItem('pwa_app_installed') === 'true' || localStorage.getItem('pwa_apk_downloaded') === 'true';
        if (standalone || installedFlag) {
            triggers.forEach(el => { el.style.setProperty('display', 'none', 'important'); el.style.visibility = 'hidden'; });
            if (banner) banner.style.display = 'none';
            if (downloadRow) downloadRow.style.display = 'none';
            return;
        }

        if ('getInstalledRelatedApps' in navigator) {
            navigator.getInstalledRelatedApps().then(related => {
                if (related && related.length > 0) {
                    localStorage.setItem('pwa_app_installed', 'true');
                    triggers.forEach(el => { el.style.setProperty('display', 'none', 'important'); el.style.visibility = 'hidden'; });
                    if (banner) banner.style.display = 'none';
                    if (downloadRow) downloadRow.style.display = 'none';
                }
            }).catch(() => {});
        }

        triggers.forEach(el => {
            if (el.id === 'pwaBannerInstallBtn') return;
            el.style.setProperty('display', el.getAttribute('data-display') || 'inline-flex', 'important');
            el.style.visibility = 'visible';
        });

        scheduleInstallBanner();
        }
    }

    // Initialize display when DOM is ready and window loads
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', syncPwaInstallVisibility);
    } else {
        syncPwaInstallVisibility();
    }
    window.addEventListener('load', syncPwaInstallVisibility);

    // ── 4. Capture Native beforeinstallprompt Event ──
    window.addEventListener('beforeinstallprompt', (e) => {
        e.preventDefault();
        deferredPrompt = e;
        if (!checkIsStandalone() && localStorage.getItem('pwa_apk_downloaded') !== 'true') {
            localStorage.removeItem('pwa_app_installed');
        }
        console.log('[PWA] Native install prompt captured and ready.');
        syncPwaInstallVisibility();
    });

    // ── 5. Redesigned Guide Modal Builder & Download Handler ──
    let isDownloadingApk = false;

    function handleHeroCtaClick(btn) {
        if (!btn) return;
        const action = btn.getAttribute('data-action') || 'download';

        // 1. If already installed: open application
        if (action === 'open') {
            closePwaGuideModal();
            window.location.href = '/home';
            return;
        }

        // 2. If desktop / browser native prompt is available
        if (action === 'native_prompt') {
            if (deferredPrompt) {
                closePwaGuideModal();
                triggerPwaInstall();
            } else {
                showNetworkToast('Follow the installation steps below', 'online');
            }
            return;
        }

        // 3. If guide action (iOS, desktop browser menu)
        if (action === 'guide') {
            const stepsSec = document.getElementById('pwaMiniStepsSection');
            if (stepsSec) {
                stepsSec.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
            }
            return;
        }

        // 4. If direct APK download (Android / Default)
        if (action === 'download') {
            if (isDownloadingApk) return;
            isDownloadingApk = true;

            const apkUrl = btn.getAttribute('data-apk-url') || '/download/apk';
            const labelEl = document.getElementById('pwaDlLabel');
            const iconEl = document.getElementById('pwaDlIcon');
            const progressEl = document.getElementById('pwaDlProgressBar');
            const alertEl = document.getElementById('pwaDlStatusAlert');

            // 1. Set DOWNLOADING state
            if (labelEl) labelEl.textContent = 'DOWNLOADING...';
            if (iconEl) iconEl.className = 'bi bi-arrow-repeat pwa-dl-icon pwa-spin-fast';
            if (progressEl) {
                progressEl.style.transition = 'width 0.75s ease-out';
                progressEl.style.width = '70%';
            }

            if (window.triggerHaptic) {
                window.triggerHaptic('light');
            } else if (navigator.vibrate) {
                navigator.vibrate(50);
            }

            // 2. After simulated packaging delay, trigger file download & complete progress
            setTimeout(() => {
                const tempLink = document.createElement('a');
                tempLink.href = apkUrl;
                tempLink.download = 'SmartAttendance.apk';
                tempLink.style.display = 'none';
                document.body.appendChild(tempLink);
                tempLink.click();
                setTimeout(() => { tempLink.remove(); }, 300);

                if (progressEl) {
                    progressEl.style.width = '100%';
                }

                // DOWNLOAD STARTED state
                if (labelEl) labelEl.textContent = 'DOWNLOAD STARTED';
                if (iconEl) iconEl.className = 'bi bi-check-circle-fill pwa-dl-icon';

                // Reveal status banner
                if (alertEl) {
                    alertEl.style.display = 'flex';
                }

                // Mark APK as downloaded so the floating install banner stops appearing.
                try {
                    localStorage.setItem('pwa_apk_downloaded', 'true');
                    localStorage.setItem('pwa_app_installed', 'true');
                } catch (e) {}
                hideInstallBanner(30);
                syncPwaInstallVisibility();

                if (window.triggerHaptic) {
                    window.triggerHaptic('success');
                } else if (navigator.vibrate) {
                    navigator.vibrate([60, 40, 60]);
                }

                // After 3.5s, ready to download again if needed
                setTimeout(() => {
                    if (progressEl) {
                        progressEl.style.transition = 'none';
                        progressEl.style.width = '0%';
                    }
                    if (labelEl) labelEl.textContent = 'Download Again';
                    if (iconEl) iconEl.className = 'bi bi-arrow-down-circle-fill pwa-dl-icon';
                    isDownloadingApk = false;
                }, 3500);
            }, 800);
        }
    }

    async function checkAppInstallStateAgain(btn) {
        if (btn) {
            btn.style.opacity = '0.7';
            btn.disabled = true;
        }

        if ('serviceWorker' in navigator && swRegistration) {
            try { await swRegistration.update(); } catch(e) {}
        }

        const isStandalone = checkIsStandalone();
        const isInstalled = isStandalone || await checkIsAppInstalled();

        if (btn) {
            btn.style.opacity = '1';
            btn.disabled = false;
        }

        if (isInstalled) {
            showNetworkToast('✓ Smart Attendance is installed!', 'online');
            showPwaGuideModal('already_installed');
            return;
        }

        if (deferredPrompt) {
            closePwaGuideModal();
            triggerPwaInstall();
            return;
        }

        showNetworkToast('Checking app... Open your Downloads folder and tap the APK to install.', 'online');
    }

    let installBannerBeforeGuide = false;
    function showPwaGuideModal(forceMode = null) {
        ensurePwaModalsInBody();
        const modal = document.getElementById('pwaIosModal');
        const banner = document.getElementById('pwaInstallBanner');
        if (banner && !document.body.classList.contains('pwa-guide-open')) {
            installBannerBeforeGuide = banner.style.display === 'flex';
            banner.style.display = 'none';
        }
        const titleEl = document.getElementById('pwaModalTitle');
        const badgeEl = document.getElementById('pwaHeroBadge');
        const verifiedEl = document.getElementById('pwaHeroVerified');
        const heroTitleEl = document.getElementById('pwaHeroTitle');
        const versionEl = document.getElementById('pwaHeroVersion');
        const sizeEl = document.getElementById('pwaHeroSize');
        const platformEl = document.getElementById('pwaHeroPlatform');
        const taglineEl = document.getElementById('pwaHeroTagline');
        const heroDlBtn = document.getElementById('pwaModalDownloadApkBtn');
        const dlIcon = document.getElementById('pwaDlIcon');
        const dlLabel = document.getElementById('pwaDlLabel');
        const dlProgressBar = document.getElementById('pwaDlProgressBar');
        const dlStatusAlert = document.getElementById('pwaDlStatusAlert');
        const heroTrustText = document.getElementById('pwaHeroTrustText');
        const stepsHeader = document.getElementById('pwaStepsHeaderTitle');
        const stepsGrid = document.getElementById('pwaModalSteps');
        const helpDetails = document.getElementById('pwaHelpDetails');
        const helpContent = document.getElementById('pwaHelpContent');
        const closeBtn = document.getElementById('pwaIosCloseBtn');
        const checkBtn = document.getElementById('pwaResetStateBtn');

        if (!modal) return;

        // Reset previous download progress and banner state on each open
        if (dlProgressBar) {
            dlProgressBar.style.transition = 'none';
            dlProgressBar.style.width = '0%';
        }
        if (dlStatusAlert) {
            dlStatusAlert.style.display = 'none';
        }
        if (helpDetails) {
            helpDetails.removeAttribute('open');
        }

        const ua = (window.navigator.userAgent || '').toLowerCase();
        const isIos = /iphone|ipad|ipod/.test(ua);
        const isIosSafari = isIos && !ua.includes('crios') && !ua.includes('fxios') && !ua.includes('edgios');
        const isInApp = /fban|fbav|fb_iab|fbios|instagram|line\/|twitter|snapchat|micromessenger|tiktok|kakaotalk|threads/i.test(ua);
        const isSamsung = ua.includes('samsungbrowser');
        const isAndroid = /android/.test(ua);
        const isSecure = window.isSecureContext || window.location.hostname === 'localhost' || window.location.hostname === '127.0.0.1';

        // Default close behavior
        if (closeBtn) {
            closeBtn.textContent = 'Got It';
            closeBtn.onclick = (e) => {
                e.preventDefault();
                closePwaGuideModal();
            };
        }

        if (forceMode === 'already_installed' || checkIsStandalone()) {
            if (titleEl) titleEl.textContent = 'App Installed';
            if (badgeEl) {
                badgeEl.textContent = '✓ Installed';
                badgeEl.style.color = '#4ADE80';
                badgeEl.style.borderColor = 'rgba(74, 222, 128, 0.35)';
                badgeEl.style.background = 'rgba(74, 222, 128, 0.12)';
            }
            if (taglineEl) taglineEl.textContent = 'Smart Classroom Attendance is installed and ready to use.';
            if (heroDlBtn) {
                heroDlBtn.setAttribute('data-action', 'open');
                heroDlBtn.style.background = 'linear-gradient(135deg, #22C55E 0%, #16A34A 100%)';
            }
            if (dlLabel) dlLabel.textContent = 'Open App';
            if (dlIcon) dlIcon.className = 'bi bi-box-arrow-up-right pwa-dl-icon';
            if (heroTrustText) heroTrustText.textContent = 'Official Application Ready';
            if (stepsHeader) stepsHeader.textContent = 'QUICK ACCESS';
            if (stepsGrid) {
                stepsGrid.innerHTML = `
                    <div class="pwa-mini-step-box">
                        <div class="pwa-mini-step-num" style="background:#22C55E;color:#0E0609;">1</div>
                        <div class="pwa-mini-step-label">DRAWER</div>
                        <div class="pwa-mini-step-hint">Swipe up for icon</div>
                    </div>
                    <div class="pwa-mini-step-box">
                        <div class="pwa-mini-step-num" style="background:#CFA46F;color:#0E0609;">2</div>
                        <div class="pwa-mini-step-label">SHORTCUT</div>
                        <div class="pwa-mini-step-hint">Long-press to Home</div>
                    </div>
                    <div class="pwa-mini-step-box">
                        <div class="pwa-mini-step-num" style="background:#CFA46F;color:#0E0609;">3</div>
                        <div class="pwa-mini-step-label">INSTANT</div>
                        <div class="pwa-mini-step-hint">Biometrics &amp; QR</div>
                    </div>
                `;
            }
            if (helpContent) {
                helpContent.innerHTML = `
                    <div class="pwa-help-item">
                        <span class="pwa-help-bullet"></span>
                        <div><strong>Can't Find App:</strong> Swipe up into your App Drawer and search for "Smart Attendance".</div>
                    </div>
                    <div class="pwa-help-item">
                        <span class="pwa-help-bullet"></span>
                        <div><strong>Add Shortcut:</strong> Long-press the icon and tap "Add to Home".</div>
                    </div>
                `;
            }
            if (closeBtn) closeBtn.textContent = 'Close';

        } else if (forceMode === 'insecure_context' || !isSecure) {
            if (titleEl) titleEl.textContent = 'HTTPS Required';
            if (badgeEl) {
                badgeEl.textContent = 'Security Note';
                badgeEl.style.color = '#F87171';
                badgeEl.style.borderColor = 'rgba(239, 68, 68, 0.35)';
                badgeEl.style.background = 'rgba(239, 68, 68, 0.12)';
            }
            if (taglineEl) taglineEl.textContent = 'Browsers require a secure HTTPS connection or localhost to install web apps.';
            if (heroDlBtn) heroDlBtn.setAttribute('data-action', 'guide');
            if (dlLabel) dlLabel.textContent = 'HTTPS Setup Needed';
            if (dlIcon) dlIcon.className = 'bi bi-shield-exclamation pwa-dl-icon';
            if (stepsHeader) stepsHeader.textContent = 'HOW TO ACCESS';
            if (stepsGrid) {
                stepsGrid.innerHTML = `
                    <div class="pwa-mini-step-box">
                        <div class="pwa-mini-step-num" style="background:#EF4444;color:#FFFFFF;">!</div>
                        <div class="pwa-mini-step-label">HTTP</div>
                        <div class="pwa-mini-step-hint">Unencrypted</div>
                    </div>
                    <div class="pwa-mini-step-box">
                        <div class="pwa-mini-step-num">1</div>
                        <div class="pwa-mini-step-label">LOCAL</div>
                        <div class="pwa-mini-step-hint">Use localhost</div>
                    </div>
                    <div class="pwa-mini-step-box">
                        <div class="pwa-mini-step-num">2</div>
                        <div class="pwa-mini-step-label">TUNNEL</div>
                        <div class="pwa-mini-step-hint">HTTPS tunnel</div>
                    </div>
                `;
            }
            if (helpContent) {
                helpContent.innerHTML = `
                    <div class="pwa-help-item">
                        <span class="pwa-help-bullet"></span>
                        <div><strong>On PC / Laptop:</strong> Access using <code>http://localhost:8002</code> instead of a local network IP.</div>
                    </div>
                    <div class="pwa-help-item">
                        <span class="pwa-help-bullet"></span>
                        <div><strong>On Mobile:</strong> Connect via an HTTPS tunnel (Cloudflare or ngrok).</div>
                    </div>
                `;
            }
            if (closeBtn) closeBtn.textContent = 'Close';

        } else if (isInApp) {
            if (titleEl) titleEl.textContent = 'Smart Attendance App';
            if (badgeEl) badgeEl.textContent = 'Application';
            if (taglineEl) taglineEl.textContent = 'Install or download the app for the best standalone experience.';
            if (heroDlBtn) heroDlBtn.setAttribute('data-action', 'download');
            if (dlLabel) dlLabel.textContent = 'Download APK';
            if (dlIcon) dlIcon.className = 'bi bi-arrow-down-circle-fill pwa-dl-icon';
            if (stepsHeader) stepsHeader.textContent = 'GET APP';
            if (stepsGrid) {
                stepsGrid.innerHTML = `
                    <div class="pwa-mini-step-box">
                        <div class="pwa-mini-step-num">1</div>
                        <div class="pwa-mini-step-label">DOWNLOAD</div>
                        <div class="pwa-mini-step-hint">Tap Download APK</div>
                    </div>
                    <div class="pwa-mini-step-box">
                        <div class="pwa-mini-step-num">2</div>
                        <div class="pwa-mini-step-label">INSTALL</div>
                        <div class="pwa-mini-step-hint">Open and install</div>
                    </div>
                    <div class="pwa-mini-step-box">
                        <div class="pwa-mini-step-num">3</div>
                        <div class="pwa-mini-step-label">LAUNCH</div>
                        <div class="pwa-mini-step-hint">Launch direct app</div>
                    </div>
                `;
            }

        } else if (isIosSafari || isIos) {
            if (titleEl) titleEl.textContent = 'Install on iOS';
            if (badgeEl) {
                badgeEl.textContent = 'iOS Web App';
                badgeEl.style.color = '#E8C064';
                badgeEl.style.borderColor = 'rgba(207, 164, 111, 0.3)';
                badgeEl.style.background = 'rgba(207, 164, 111, 0.15)';
            }
            if (platformEl) platformEl.textContent = 'iOS';
            if (sizeEl) sizeEl.textContent = 'PWA';
            if (taglineEl) taglineEl.textContent = 'Add to your Home Screen for faster clock-in & biometric access.';
            if (heroDlBtn) {
                heroDlBtn.setAttribute('data-action', 'guide');
                heroDlBtn.style.background = 'linear-gradient(135deg, #E8C064 0%, #CFA46F 100%)';
            }
            if (dlLabel) dlLabel.textContent = 'Follow Steps Below';
            if (dlIcon) dlIcon.className = 'bi bi-phone pwa-dl-icon';
            if (heroTrustText) heroTrustText.textContent = 'Official Web Application';
            if (stepsHeader) stepsHeader.textContent = 'HOW TO INSTALL';
            if (stepsGrid) {
                stepsGrid.innerHTML = `
                    <div class="pwa-mini-step-box">
                        <div class="pwa-mini-step-num">1</div>
                        <div class="pwa-mini-step-label">SHARE</div>
                        <div class="pwa-mini-step-hint">Tap Safari Share</div>
                    </div>
                    <div class="pwa-mini-step-box">
                        <div class="pwa-mini-step-num">2</div>
                        <div class="pwa-mini-step-label">ADD</div>
                        <div class="pwa-mini-step-hint">Add to Home Screen</div>
                    </div>
                    <div class="pwa-mini-step-box">
                        <div class="pwa-mini-step-num">3</div>
                        <div class="pwa-mini-step-label">OPEN</div>
                        <div class="pwa-mini-step-hint">Launch from Home</div>
                    </div>
                `;
            }
            if (helpContent) {
                helpContent.innerHTML = `
                    <div class="pwa-help-item">
                        <span class="pwa-help-bullet"></span>
                        <div><strong>Must Use Safari:</strong> On iOS, Chrome and third-party browsers cannot directly add PWAs to the Home Screen. Open in Safari to install.</div>
                    </div>
                    <div class="pwa-help-item">
                        <span class="pwa-help-bullet"></span>
                        <div><strong>Can't Find "Add to Home Screen":</strong> In Safari, tap the Share icon and scroll down in the action sheet.</div>
                    </div>
                `;
            }

        } else if (!isAndroid) {
            // Desktop PC / Mac / Linux
            if (titleEl) titleEl.textContent = 'Install on Computer';
            if (badgeEl) {
                badgeEl.textContent = 'Desktop Web App';
                badgeEl.style.color = '#E8C064';
                badgeEl.style.borderColor = 'rgba(207, 164, 111, 0.3)';
                badgeEl.style.background = 'rgba(207, 164, 111, 0.15)';
            }
            if (platformEl) platformEl.textContent = 'Desktop';
            if (sizeEl) sizeEl.textContent = 'PWA';
            if (taglineEl) taglineEl.textContent = 'Install directly onto your computer for rapid desktop access.';
            if (heroDlBtn) {
                if (deferredPrompt) {
                    heroDlBtn.setAttribute('data-action', 'native_prompt');
                    if (dlLabel) dlLabel.textContent = 'Install App';
                    if (dlIcon) dlIcon.className = 'bi bi-download pwa-dl-icon';
                } else {
                    heroDlBtn.setAttribute('data-action', 'guide');
                    if (dlLabel) dlLabel.textContent = 'Install via Browser';
                    if (dlIcon) dlIcon.className = 'bi bi-laptop pwa-dl-icon';
                }
                heroDlBtn.style.background = 'linear-gradient(135deg, #E8C064 0%, #CFA46F 100%)';
            }
            if (heroTrustText) heroTrustText.textContent = 'Official Web Application';
            if (stepsHeader) stepsHeader.textContent = 'HOW TO INSTALL';
            if (stepsGrid) {
                stepsGrid.innerHTML = `
                    <div class="pwa-mini-step-box">
                        <div class="pwa-mini-step-num">1</div>
                        <div class="pwa-mini-step-label">BAR</div>
                        <div class="pwa-mini-step-hint">Click ⊕ / ⬇ in URL bar</div>
                    </div>
                    <div class="pwa-mini-step-box">
                        <div class="pwa-mini-step-num">2</div>
                        <div class="pwa-mini-step-label">CONFIRM</div>
                        <div class="pwa-mini-step-hint">Click Install in popup</div>
                    </div>
                    <div class="pwa-mini-step-box">
                        <div class="pwa-mini-step-num">3</div>
                        <div class="pwa-mini-step-label">LAUNCH</div>
                        <div class="pwa-mini-step-hint">Open from Start / Apps</div>
                    </div>
                `;
            }
            if (helpContent) {
                helpContent.innerHTML = `
                    <div class="pwa-help-item">
                        <span class="pwa-help-bullet"></span>
                        <div><strong>Windows Start Menu:</strong> Installed apps appear in your Start Menu. Search for "Smart Attendance".</div>
                    </div>
                    <div class="pwa-help-item">
                        <span class="pwa-help-bullet"></span>
                        <div><strong>Desktop Shortcut:</strong> Open <code>chrome://apps</code> (or <code>brave://apps</code>), right-click Smart Attendance, and select <strong>Create shortcuts &gt; Desktop</strong>.</div>
                    </div>
                `;
            }

        } else {
            // Android Default
            if (titleEl) titleEl.textContent = 'Get Mobile App';
            if (badgeEl) {
                badgeEl.textContent = 'Official Android App';
                badgeEl.style.color = '#E8C064';
                badgeEl.style.borderColor = 'rgba(207, 164, 111, 0.3)';
                badgeEl.style.background = 'rgba(207, 164, 111, 0.15)';
            }
            if (platformEl) platformEl.textContent = 'Android';
            if (sizeEl) sizeEl.textContent = '~4 MB';
            if (taglineEl) taglineEl.textContent = 'Install for faster clock-in, biometric access & instant alerts.';
            if (heroDlBtn) {
                heroDlBtn.setAttribute('data-action', 'download');
                heroDlBtn.style.background = 'linear-gradient(135deg, #E8C064 0%, #CFA46F 100%)';
            }
            if (dlLabel) dlLabel.textContent = 'Download APK';
            if (dlIcon) dlIcon.className = 'bi bi-arrow-down-circle-fill pwa-dl-icon';
            if (heroTrustText) heroTrustText.textContent = 'Official Smart Classroom Attendance App';
            if (stepsHeader) stepsHeader.textContent = 'HOW TO INSTALL';
            if (stepsGrid) {
                stepsGrid.innerHTML = `
                    <div class="pwa-mini-step-box">
                        <div class="pwa-mini-step-num">1</div>
                        <div class="pwa-mini-step-label">DOWNLOAD</div>
                        <div class="pwa-mini-step-hint">Tap Download APK</div>
                    </div>
                    <div class="pwa-mini-step-box">
                        <div class="pwa-mini-step-num">2</div>
                        <div class="pwa-mini-step-label">INSTALL</div>
                        <div class="pwa-mini-step-hint">Open file &amp; tap Install</div>
                    </div>
                    <div class="pwa-mini-step-box">
                        <div class="pwa-mini-step-num">3</div>
                        <div class="pwa-mini-step-label">OPEN</div>
                        <div class="pwa-mini-step-hint">Launch from Drawer</div>
                    </div>
                `;
            }
            if (helpContent) {
                helpContent.innerHTML = `
                    <div class="pwa-help-item">
                        <span class="pwa-help-bullet"></span>
                        <div><strong>Samsung / Pixel:</strong> Open the downloaded APK and tap Install. The icon appears in your App Drawer (swipe up). Long-press to add to Home.</div>
                    </div>
                    <div class="pwa-help-item">
                        <span class="pwa-help-bullet"></span>
                        <div><strong>Xiaomi / Redmi / Poco:</strong> If home screen shortcuts are blocked: Settings &gt; Apps &gt; Permissions &gt; enable "Home screen shortcuts".</div>
                    </div>
                    <div class="pwa-help-item">
                        <span class="pwa-help-bullet"></span>
                        <div><strong>Browser Warning:</strong> Tap "Details" or "Download anyway" if your browser displays a standard prompt for direct APK files.</div>
                    </div>
                    <div class="pwa-help-item">
                        <span class="pwa-help-bullet"></span>
                        <div><strong>Can't Find Download:</strong> Open your phone's <strong>Files</strong> or <strong>Downloads</strong> app and tap <code>SmartAttendance.apk</code>.</div>
                    </div>
                `;
            }
        }

        const apkBannerBtn = document.getElementById('pwaBannerApkBtn');
        if (isAndroid && apkBannerBtn) {
            apkBannerBtn.style.display = 'inline-flex';
        }

        document.body.classList.add('pwa-guide-open');
        modal.style.display = 'flex';
    }

    function closePwaGuideModal() {
        const modal = document.getElementById('pwaIosModal');
        const wasOpen = document.body.classList.contains('pwa-guide-open');
        if (modal) modal.style.display = 'none';
        document.body.classList.remove('pwa-guide-open');
        const banner = document.getElementById('pwaInstallBanner');
        if (wasOpen && banner && installBannerBeforeGuide && !__PWA_CFG__.isAuthenticated
            && sessionStorage.getItem('pwa_banner_dismissed') !== 'true') banner.style.display = 'flex';
        installBannerBeforeGuide = false;
        localStorage.setItem('pwa_ios_prompt_dismissed', 'true');
    }

    function resetPwaStateAndRetry() {
        checkAppInstallStateAgain(document.getElementById('pwaResetStateBtn'));
    }

    // ── 6. Universal Trigger Install Handler ──
    async function triggerPwaInstall(triggerEl) {
        if (window.__pwaActionInProgress) return;
        window.__pwaActionInProgress = true;
        setTimeout(() => { window.__pwaActionInProgress = false; }, 1500);

        // 1. Check if ALREADY open in standalone window
        if (checkIsStandalone()) {
            showPwaGuideModal('already_installed');
            return;
        }

        // 2. Security / HTTPS check
        const isSecure = window.isSecureContext || window.location.hostname === 'localhost' || window.location.hostname === '127.0.0.1';
        if (!isSecure) {
            showPwaGuideModal('insecure_context');
            return;
        }

        // 3. Native prompt immediately available: ALWAYS prioritize native prompt
        if (deferredPrompt) {
            try {
                if (triggerEl) triggerEl.classList.add('pwa-btn-loading');
                const promptEvent = deferredPrompt;
                deferredPrompt = null;
                await promptEvent.prompt();
                const choice = await promptEvent.userChoice;
                if (triggerEl) triggerEl.classList.remove('pwa-btn-loading');
                
                if (choice && choice.outcome === 'accepted') {
                    localStorage.setItem('pwa_app_installed', 'true');
                    hideInstallBanner(30);
                    const isAndroidDevice = /android/.test(ua);
                    if (isAndroidDevice) {
                        showNetworkToast('Smart Attendance installed', 'online', 'Swipe up to open your App Drawer, then long-press to add it to Home.', 5500);
                    } else if (!isIos) {
                        showNetworkToast('Smart Attendance installed', 'online', 'Find it in Windows Start Menu or chrome://apps for a desktop shortcut.', 5500);
                    } else {
                        showNetworkToast('Smart Attendance installed', 'online', 'Launch it anytime from your Home screen.', 4800);
                    }
                    syncPwaInstallVisibility();
                    return;
                } else {
                    showNetworkToast('Installation postponed', 'offline', 'You can install Smart Attendance anytime from the menu.', 4000);
                    return;
                }
            } catch(err) {
                console.warn('[PWA] Prompt error:', err);
                if (triggerEl) triggerEl.classList.remove('pwa-btn-loading');
            }
        }

        // 4. If deferredPrompt not yet available, wait briefly in case beforeinstallprompt is in flight
        const ua = (window.navigator.userAgent || '').toLowerCase();
        const isIos = /iphone|ipad|ipod/.test(ua);
        if (!deferredPrompt && !isIos && isSecure && !window.__pwaWaitedBeforePrompt) {
            window.__pwaWaitedBeforePrompt = true;
            if (triggerEl) {
                const originalHtml = triggerEl.innerHTML;
                triggerEl.innerHTML = '<span class="pwa-spinner"></span> Opening installer...';
                triggerEl.classList.add('pwa-btn-loading');

                const promptFired = await Promise.race([
                    new Promise(resolve => {
                        const handler = () => {
                            window.removeEventListener('beforeinstallprompt', handler);
                            resolve(true);
                        };
                        window.addEventListener('beforeinstallprompt', handler, { once: true });
                    }),
                    new Promise(resolve => setTimeout(() => resolve(false), 900))
                ]);

                triggerEl.innerHTML = originalHtml;
                triggerEl.classList.remove('pwa-btn-loading');

                if (promptFired && deferredPrompt) {
                    try {
                        const promptEvent = deferredPrompt;
                        deferredPrompt = null;
                        await promptEvent.prompt();
                        const choice = await promptEvent.userChoice;
                        if (choice && choice.outcome === 'accepted') {
                            localStorage.setItem('pwa_app_installed', 'true');
                            hideInstallBanner(30);
                            showNetworkToast('Smart Attendance installed', 'online', 'Check your App Drawer (swipe up) or Home screen.', 5500);
                            syncPwaInstallVisibility();
                            return;
                        } else {
                            showNetworkToast('Installation postponed', 'offline', 'You can install anytime from the browser menu.', 4000);
                            return;
                        }
                    } catch(e) {}
                }
            }
        }

        // 5. Show browser-tailored guide modal (iOS Safari, desktop address bar, Android menu, etc.)
        showPwaGuideModal();
    }

    // Expose helpers globally
    window.triggerPwaInstall = triggerPwaInstall;
    window.showPwaGuideModal = showPwaGuideModal;
    window.closePwaGuideModal = closePwaGuideModal;
    window.checkIsStandalone = checkIsStandalone;

    // ── 7. Global Event Delegation (Guarantees ALL install buttons work anytime) ──
    document.addEventListener('keydown', (e) => {
        if (e.key === 'Escape') {
            closePwaGuideModal();
        }
    });

    document.addEventListener('click', (e) => {
        const target = e.target;
        if (!target) return;

        // Install button clicked
        const installTrigger = target.closest('.pwa-install-trigger') || target.closest('#pwaInstallBtn') || target.closest('#downloadAppBtn');
        if (installTrigger) {
            e.preventDefault();
            e.stopPropagation();
            triggerPwaInstall(installTrigger);
            return;
        }

        // Close floating banner
        const closeBannerTrigger = target.closest('#pwaBannerCloseBtn');
        if (closeBannerTrigger) {
            e.preventDefault();
            hideInstallBanner(3);
            return;
        }

        // Direct APK download links (login page or floating banner)
        const apkDirectLink = target.closest('a[download="SmartAttendance.apk"], #pwaBannerApkBtn');
        if (apkDirectLink) {
            try {
                localStorage.setItem('pwa_apk_downloaded', 'true');
                localStorage.setItem('pwa_app_installed', 'true');
            } catch (err) {}
            hideInstallBanner(30);
            syncPwaInstallVisibility();
            return;
        }

        // Download APK / Hero CTA in redesigned modal
        const heroCtaTrigger = target.closest('#pwaModalDownloadApkBtn');
        if (heroCtaTrigger) {
            e.preventDefault();
            e.stopPropagation();
            handleHeroCtaClick(heroCtaTrigger);
            return;
        }

        // Check Again button in modal
        const resetTrigger = target.closest('#pwaResetStateBtn');
        if (resetTrigger) {
            e.preventDefault();
            e.stopPropagation();
            checkAppInstallStateAgain(resetTrigger);
            return;
        }

        // Close guide modal
        const closeTrigger = target.closest('#pwaIosCloseBtn') || target.closest('#pwaModalCloseIcon');
        if (closeTrigger) {
            e.preventDefault();
            closePwaGuideModal();
            return;
        }

        // Modal backdrop click
        const iosModal = document.getElementById('pwaIosModal');
        if (iosModal && target === iosModal) {
            closePwaGuideModal();
            return;
        }

        // Dismiss "System Updated ✓" Toast
        const dismissUpdatedToast = target.closest('#pwaDismissUpdatedToastBtn');
        if (dismissUpdatedToast) {
            e.preventDefault();
            hideSystemUpdatedToast();
            return;
        }

        // Floating update pill clicked
        const pillTrigger = target.closest('#pwaUpdatePill');
        if (pillTrigger) {
            e.preventDefault();
            e.stopPropagation();
            hideUpdateFallbackPill();
            showUpdateReadyPrompt(latestDetectedVersion || updaterState.latestNativeVersion, true, currentChangelogData, true);
            return;
        }

        // Apply Update button clicked ("Refresh Now")
        const applyUpdateBtn = target.closest('#pwaApplyUpdateBtn');
        if (applyUpdateBtn) {
            e.preventDefault();
            applySystemUpdate();
            return;
        }

        // Dismiss Update Ready prompt (Dismiss for current session)
        const dismissUpdateBtn = target.closest('#pwaDismissUpdatePopupBtn') || target.closest('#pwaLaterUpdateBtn') || (target.id === 'pwaUpdateBackdrop');
        if (dismissUpdateBtn) {
            e.preventDefault();
            hideAppUpdatePopup(latestDetectedVersion);
            return;
        }
    });

    window.addEventListener('appinstalled', () => {
        deferredPrompt = null;
        const installBanner = document.getElementById('pwaInstallBanner');
        const iosModal = document.getElementById('pwaIosModal');
        const downloadRow = document.getElementById('smartAppDownloadRow');
        if (installBanner) installBanner.style.display = 'none';
        if (iosModal) iosModal.style.display = 'none';
        document.body.classList.remove('pwa-guide-open');
        if (downloadRow) downloadRow.style.display = 'none';
        localStorage.setItem('pwa_prompt_dismissed', 'true');
        localStorage.setItem('pwa_app_installed', 'true');
        document.querySelectorAll('.pwa-install-trigger').forEach(el => {
            el.style.display = 'none';
        });
        const currentUa = (window.navigator.userAgent || '').toLowerCase();
        if (/android/.test(currentUa)) {
            showNetworkToast('Smart Attendance installed', 'online', 'Check your App Drawer (swipe up) to add it to Home.', 5500);
        } else if (!/iphone|ipad|ipod/.test(currentUa)) {
            showNetworkToast('Smart Attendance installed', 'online', 'Find it in Windows Start Menu or chrome://apps for a desktop shortcut.', 5500);
        }
    });

    // ── 7. Real-time Network Connectivity & Install Notifications ──
    let networkToastTimer = null;
    function hideNetworkToast() {
        const toast = document.getElementById('pwaNetworkToast');
        if (networkToastTimer) {
            clearTimeout(networkToastTimer);
            networkToastTimer = null;
        }
        if (toast) {
            toast.classList.remove('show');
        }
    }

    function showNetworkToast(message, type, subtitle, durationMs) {
        const toast = document.getElementById('pwaNetworkToast');
        if (!toast) return;
        const tone = type === 'offline' ? 'offline' : 'online';
        const cleanTitle = String(message || '').replace(/^[✓⚡]\s*/, '').trim();
        const cleanSub = typeof subtitle === 'string' ? subtitle.trim() : '';
        const duration = Number.isFinite(durationMs) && durationMs > 0 ? durationMs : (cleanSub ? 5000 : 3800);

        if (networkToastTimer) {
            clearTimeout(networkToastTimer);
            networkToastTimer = null;
        }

        toast.replaceChildren();

        if (cleanTitle === 'Smart Attendance installed') {
            toast.textContent = cleanSub ? `${cleanTitle}. ${cleanSub}` : cleanTitle;
            toast.className = 'pwa-network-toast pwa-toast-text show';
            networkToastTimer = setTimeout(hideNetworkToast, 2000);
            return;
        }

        const iconWrap = document.createElement('span');
        iconWrap.className = 'pwa-nt-icon';
        iconWrap.setAttribute('aria-hidden', 'true');
        iconWrap.innerHTML = tone === 'offline'
            ? '<svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><line x1="2" y1="2" x2="22" y2="22"/><path d="M8.5 16.5a5 5 0 0 1 7 0"/><path d="M2 8.82a15 15 0 0 1 4.17-2.65"/><path d="M10.66 5c4.01-.36 8.14.9 11.34 3.76"/><path d="M16.85 11.25a10 10 0 0 1 2.22 1.68"/><path d="M5 13a10 10 0 0 1 5.24-2.76"/><line x1="12" y1="20" x2="12.01" y2="20"/></svg>'
            : '<svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><polyline points="20 6 9 17 4 12"/></svg>';

        const body = document.createElement('div');
        body.className = 'pwa-nt-body';

        const titleEl = document.createElement('div');
        titleEl.className = 'pwa-nt-title';
        titleEl.textContent = cleanTitle;
        body.appendChild(titleEl);

        if (cleanSub) {
            const descEl = document.createElement('div');
            descEl.className = 'pwa-nt-desc';
            descEl.textContent = cleanSub;
            body.appendChild(descEl);
        }

        const closeBtn = document.createElement('button');
        closeBtn.type = 'button';
        closeBtn.className = 'pwa-nt-close';
        closeBtn.setAttribute('aria-label', 'Dismiss notification');
        closeBtn.textContent = '\u00D7';
        closeBtn.addEventListener('click', hideNetworkToast);

        const progress = document.createElement('span');
        progress.className = 'pwa-nt-progress';
        progress.setAttribute('aria-hidden', 'true');
        progress.style.animation = `pwaToastProgress ${duration}ms linear forwards`;

        toast.append(iconWrap, body, closeBtn, progress);
        toast.className = `pwa-network-toast show ${tone}`;

        networkToastTimer = setTimeout(hideNetworkToast, duration);
    }

    window.addEventListener('offline', () => {
        updaterState.status = 'offline';
        emitUpdaterState();
        showNetworkToast('You are offline', 'offline', 'Offline mode is active. Changes will sync when reconnected.', 4500);
    });

    window.addEventListener('online', () => {
        if (updaterState.status === 'offline') {
            updaterState.status = updaterState.updateAvailable ? 'ready' : 'idle';
            emitUpdaterState();
        }
        showNetworkToast('Back online', 'online', 'Connection restored.', 3500);
    });

    // Discard profile data left behind by the retired offline page.
    try {
        localStorage.removeItem('cached_user_profile');
        localStorage.removeItem('cached_student_profile');
        localStorage.removeItem('cached_csrf_token');
    } catch (e) {}
// Keyboard activation for update pill
document.getElementById('pwaUpdatePill')?.addEventListener('keydown', function (e) { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); this.click(); } });
