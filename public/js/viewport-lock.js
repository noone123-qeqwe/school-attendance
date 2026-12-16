(function (global) {
    'use strict';

    // Keep the mobile application shell stable across system bar overlays, browser chrome,
    // native Android WebView insets, orientation changes, and virtual keyboard transitions.
    function initViewportLock(win, doc) {
        if (!win || !doc || !doc.documentElement) return null;

        var docEl = doc.documentElement;
        var lockedWidth = 0;
        var lockedHeight = 0;
        var lockedOrientation = '';
        var safeAreaCaptured = false;
        var lastSafeAreaKey = '';
        var orientTimer = null;
        var kbBlurTimer = null;
        var wasKbOpen = false;
        var ua = (win.navigator && typeof win.navigator.userAgent === 'string') ? win.navigator.userAgent : '';
        var nativeBridge = win.AndroidDeviceBridge || null;
        var isNativeApp = Boolean(nativeBridge) || /SmartAttendanceApp/i.test(ua);
        var fullscreen = typeof win.matchMedia === 'function' && win.matchMedia('(display-mode: fullscreen)');

        function syncImmersiveMode() {
            if (docEl.classList) {
                docEl.classList.toggle('oc-immersive', isNativeApp || Boolean(fullscreen && fullscreen.matches));
            }
        }

        if (docEl.classList && isNativeApp) {
            docEl.classList.add('oc-native-app');
        }
        syncImmersiveMode();
        if (fullscreen && fullscreen.addEventListener) {
            fullscreen.addEventListener('change', syncImmersiveMode);
        }

        function shouldLockHeight(width) {
            if (isNativeApp) return true;
            if (/Android|iPhone|iPad|iPod|Mobile/i.test(ua)) return true;
            if (typeof win.matchMedia === 'function') {
                try {
                    if (win.matchMedia('(pointer: coarse)').matches) return true;
                } catch (_) {}
            }
            return width > 0 && width <= 1024;
        }

        function getOrientation() {
            if (win.screen && win.screen.orientation && typeof win.screen.orientation.type === 'string') {
                return win.screen.orientation.type.indexOf('landscape') !== -1 ? 'landscape' : 'portrait';
            }
            var w = win.innerWidth || docEl.clientWidth || 0;
            var h = win.innerHeight || docEl.clientHeight || 0;
            return w > h ? 'landscape' : 'portrait';
        }

        function readNativeStableHeight() {
            if (!nativeBridge || typeof nativeBridge.getStableViewportHeight !== 'function') return 0;
            try {
                var val = Number(nativeBridge.getStableViewportHeight());
                return Number.isFinite(val) && val > 0 ? Math.round(val) : 0;
            } catch (_) {
                return 0;
            }
        }

        function readNativeStaticSafeAreas() {
            if (!nativeBridge || typeof nativeBridge.getStaticSafeAreaInsets !== 'function') return null;
            try {
                var raw = nativeBridge.getStaticSafeAreaInsets();
                var parsed = typeof raw === 'string' ? JSON.parse(raw) : raw;
                if (!parsed || typeof parsed !== 'object') return null;
                return {
                    top: Math.max(0, Math.round(Number(parsed.top) || 0)),
                    right: Math.max(0, Math.round(Number(parsed.right) || 0)),
                    bottom: Math.max(0, Math.round(Number(parsed.bottom) || 0)),
                    left: Math.max(0, Math.round(Number(parsed.left) || 0)),
                };
            } catch (_) {
                return null;
            }
        }

        function applyStaticSafeAreas(insets) {
            if (!insets || typeof insets !== 'object') return;
            var top = Math.max(0, Math.round(Number(insets.top) || 0));
            var right = Math.max(0, Math.round(Number(insets.right) || 0));
            var bottom = Math.max(0, Math.round(Number(insets.bottom) || 0));
            var left = Math.max(0, Math.round(Number(insets.left) || 0));
            var nextKey = top + ':' + right + ':' + bottom + ':' + left;
            if (nextKey === lastSafeAreaKey && safeAreaCaptured) return;
            lastSafeAreaKey = nextKey;
            docEl.style.setProperty('--oc-sat-static', top + 'px');
            docEl.style.setProperty('--oc-sar-static', right + 'px');
            docEl.style.setProperty('--oc-sab-static', bottom + 'px');
            docEl.style.setProperty('--oc-sal-static', left + 'px');
            safeAreaCaptured = true;
        }

        function captureStableHeight() {
            var w = win.innerWidth || docEl.clientWidth || 0;
            var h = Math.max(
                Number(win.innerHeight) || 0,
                Number(docEl.clientHeight) || 0,
                readNativeStableHeight()
            );
            var lockActive = shouldLockHeight(w);
            if (h > 0) {
                lockedHeight = Math.round(h);
                docEl.style.setProperty('--oc-lvh-fallback', lockedHeight + 'px');
                if (docEl.classList) {
                    docEl.classList.toggle('oc-vh-locked', lockActive);
                    docEl.classList.toggle('oc-short-vh', lockedHeight <= 760);
                    docEl.classList.toggle('oc-xshort-vh', lockedHeight <= 640);
                }
            }
            lockedWidth = w;
            lockedOrientation = getOrientation();
        }

        function captureStaticSafeAreas() {
            var nativeInsets = readNativeStaticSafeAreas();
            if (nativeInsets) {
                applyStaticSafeAreas(nativeInsets);
                return true;
            }
            if (!doc.body || typeof win.getComputedStyle !== 'function') return false;

            var probe = doc.createElement('div');
            probe.setAttribute('aria-hidden', 'true');
            probe.style.cssText = [
                'position:fixed',
                'top:0',
                'left:0',
                'width:0',
                'height:0',
                'visibility:hidden',
                'pointer-events:none',
                'padding-top:env(safe-area-inset-top, 0px)',
                'padding-right:env(safe-area-inset-right, 0px)',
                'padding-bottom:env(safe-area-inset-bottom, 0px)',
                'padding-left:env(safe-area-inset-left, 0px)'
            ].join(';');

            doc.body.appendChild(probe);
            var cs = win.getComputedStyle(probe);
            var topPx = parseFloat(cs.paddingTop) || 0;
            var rightPx = parseFloat(cs.paddingRight) || 0;
            var bottomPx = parseFloat(cs.paddingBottom) || 0;
            var leftPx = parseFloat(cs.paddingLeft) || 0;
            probe.remove();

            applyStaticSafeAreas({ top: topPx, right: rightPx, bottom: bottomPx, left: leftPx });
            return true;
        }

        function isEditableElement(el) {
            if (!el || !el.tagName) return false;
            var tag = String(el.tagName).toUpperCase();
            if (tag === 'TEXTAREA' || tag === 'SELECT' || el.isContentEditable) return true;
            if (tag === 'INPUT') {
                var t = String(el.type || 'text').toLowerCase();
                return ['checkbox', 'radio', 'button', 'submit', 'reset', 'file', 'range', 'color', 'hidden'].indexOf(t) === -1;
            }
            return false;
        }

        function syncMobileShellClass() {
            if (!doc.body || !doc.body.classList || !docEl.classList) return;
            var cls = doc.body.classList;
            var isPortal = cls.contains('sf-body') || cls.contains('tf-body') || cls.contains('pf-body') || cls.contains('af-body');
            var isScanner = cls.contains('sf-scanner-mode');
            docEl.classList.toggle('oc-mobile-shell', Boolean(isPortal && !isScanner));
        }

        function ensureEditableVisible(target, visibleHeight) {
            if (!isEditableElement(target) || typeof target.scrollIntoView !== 'function') return;
            if (typeof target.getBoundingClientRect === 'function' && visibleHeight > 0) {
                var header = typeof doc.getElementById === 'function' ? doc.getElementById('topHeader') : null;
                var topBound = (header && typeof header.getBoundingClientRect === 'function')
                    ? Math.max(12, header.getBoundingClientRect().bottom + 8)
                    : 12;
                var bottomBound = Math.max(topBound + 40, visibleHeight - 16);
                var rect = target.getBoundingClientRect();
                if (rect.top >= topBound && rect.bottom <= bottomBound) {
                    return;
                }
            }
            try {
                target.scrollIntoView({ block: 'center', behavior: 'instant' });
            } catch (_) {
                try { target.scrollIntoView({ block: 'nearest' }); } catch (__) {}
            }
        }

        function syncKeyboardState() {
            if (!doc.body || !doc.body.classList) return;
            var isMobile = typeof win.matchMedia === 'function'
                ? win.matchMedia('(max-width: 767.98px)').matches
                : ((win.innerWidth || docEl.clientWidth || 0) <= 767);
            if (!isMobile) {
                wasKbOpen = false;
                docEl.style.setProperty('--oc-keyboard-inset', '0px');
                if (docEl.classList) docEl.classList.remove('oc-kb-open');
                return;
            }

            var active = doc.activeElement;
            var editable = isEditableElement(active);
            var vv = win.visualViewport;
            var layoutH = Number(win.innerHeight) || Number(docEl.clientHeight) || 0;
            var vvH = vv && Number(vv.height) > 0 ? Number(vv.height) : layoutH;
            var visualDelta = Math.max(0, Math.round(layoutH - vvH));
            var lockedDelta = lockedHeight > 0 ? Math.max(0, Math.round(lockedHeight - vvH)) : 0;
            var kbOpen = Boolean(editable && (visualDelta > 120 || lockedDelta > 120));

            // Only add bottom scroll clearance when the keyboard overlays the layout viewport
            // (visualDelta > 120). When the browser or native WebView shrinks the layout container
            // directly above the keyboard (visualDelta <= 120), the flex shell already fits cleanly.
            var extraInset = (!isNativeApp && kbOpen && visualDelta > 120) ? visualDelta : 0;
            docEl.style.setProperty('--oc-keyboard-inset', extraInset + 'px');
            if (docEl.classList) docEl.classList.toggle('oc-kb-open', kbOpen);

            if (doc.body.classList.contains('af-body')) {
                doc.body.classList.toggle('af-keyboard-open', kbOpen);
            } else if (doc.body.classList.contains('sf-body') || doc.body.classList.contains('tf-body') || doc.body.classList.contains('pf-body')) {
                doc.body.classList.toggle('keyboard-open', kbOpen);
            }

            if (kbOpen && !wasKbOpen && active) {
                var reveal = function () {
                    if (doc.activeElement === active) {
                        ensureEditableVisible(active, vvH);
                    }
                };
                if (typeof win.requestAnimationFrame === 'function') {
                    win.requestAnimationFrame(reveal);
                } else {
                    reveal();
                }
            }
            wasKbOpen = kbOpen;
        }

        function initMainScrollRestoration() {
            if (!win.sessionStorage || !win.location || typeof doc.getElementById !== 'function') return;
            var mainEl = doc.getElementById('mainContent');
            if (!mainEl) return;

            var storageKey = 'oc_main_scroll:' + win.location.pathname + win.location.search;
            var isBackForward = false;
            try {
                var navEntries = win.performance && typeof win.performance.getEntriesByType === 'function'
                    ? win.performance.getEntriesByType('navigation')
                    : null;
                isBackForward = Boolean(navEntries && navEntries[0] && navEntries[0].type === 'back_forward');
            } catch (_) {}

            if (isBackForward) {
                try {
                    var saved = parseInt(win.sessionStorage.getItem(storageKey) || '', 10);
                    if (Number.isFinite(saved) && saved > 0) {
                        var restore = function () { mainEl.scrollTop = saved; };
                        if (typeof win.requestAnimationFrame === 'function') {
                            win.requestAnimationFrame(restore);
                        } else {
                            restore();
                        }
                    }
                } catch (_) {}
            }

            win.addEventListener('pagehide', function () {
                try {
                    if (mainEl.scrollTop > 0) {
                        win.sessionStorage.setItem(storageKey, String(Math.round(mainEl.scrollTop)));
                    } else {
                        win.sessionStorage.removeItem(storageKey);
                    }
                } catch (_) {}
            }, { passive: true });
        }

        function lockAll() {
            captureStableHeight();
            captureStaticSafeAreas();
            syncMobileShellClass();
            syncKeyboardState();
        }

        function handleResize() {
            var currentWidth = win.innerWidth || docEl.clientWidth || 0;
            // A keyboard or transient bars can change viewport height without rotating.
            // Recalculate locked dimensions only on genuine horizontal width changes.
            if (lockedHeight && Math.abs(currentWidth - lockedWidth) <= 24) {
                syncKeyboardState();
                return;
            }
            lockAll();
        }

        function handleOrientationChange() {
            if (orientTimer) win.clearTimeout(orientTimer);
            orientTimer = win.setTimeout(function () {
                orientTimer = null;
                lockAll();
            }, 220);
        }

        // Capture height and native insets synchronously in <head> before first paint
        captureStableHeight();
        if (!captureStaticSafeAreas()) {
            doc.addEventListener('DOMContentLoaded', function () {
                if (!safeAreaCaptured) captureStaticSafeAreas();
                syncMobileShellClass();
                syncKeyboardState();
                initMainScrollRestoration();
            }, { once: true });
        } else {
            doc.addEventListener('DOMContentLoaded', function () {
                syncMobileShellClass();
                syncKeyboardState();
                initMainScrollRestoration();
            }, { once: true });
        }

        win.addEventListener('resize', handleResize, { passive: true });
        win.addEventListener('orientationchange', handleOrientationChange, { passive: true });
        if (win.screen && win.screen.orientation && win.screen.orientation.addEventListener) {
            win.screen.orientation.addEventListener('change', handleOrientationChange);
        }

        if (win.visualViewport && typeof win.visualViewport.addEventListener === 'function') {
            win.visualViewport.addEventListener('resize', syncKeyboardState, { passive: true });
        }
        if (typeof doc.addEventListener === 'function') {
            doc.addEventListener('focusin', function (e) {
                if (kbBlurTimer) {
                    win.clearTimeout(kbBlurTimer);
                    kbBlurTimer = null;
                }
                syncKeyboardState();
                var target = e && e.target;
                if (isEditableElement(target)) {
                    win.setTimeout(function () {
                        if (doc.activeElement === target) {
                            var vv = win.visualViewport;
                            var visibleH = vv && Number(vv.height) > 0
                                ? Number(vv.height)
                                : (Number(win.innerHeight) || Number(docEl.clientHeight) || 0);
                            ensureEditableVisible(target, visibleH);
                        }
                    }, 180);
                }
            }, { passive: true });

            doc.addEventListener('focusout', function () {
                if (kbBlurTimer) win.clearTimeout(kbBlurTimer);
                kbBlurTimer = win.setTimeout(function () {
                    kbBlurTimer = null;
                    syncKeyboardState();
                }, 140);
            }, { passive: true });
        }

        var api = {
            refresh: lockAll,
            applyNativeInsets: applyStaticSafeAreas,
            getLockedHeight: function () { return lockedHeight; },
            getLockedOrientation: function () { return lockedOrientation; },
            isSafeAreaLocked: function () { return safeAreaCaptured; },
            isNativeApp: function () { return isNativeApp; },
        };

        win.__ocViewportLock = api;
        return api;
    }

    if (typeof module !== 'undefined' && module.exports) {
        module.exports = { initViewportLock: initViewportLock };
    }
    if (typeof window !== 'undefined' && typeof document !== 'undefined') {
        initViewportLock(window, document);
    }
})(typeof window !== 'undefined' ? window : globalThis);
