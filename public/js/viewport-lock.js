(function (global) {
    'use strict';

    /**
     * Global Static Viewport & Safe-Area Lock
     * Locks initial full-height fallback (--oc-lvh-fallback) and safe-area insets
     * (--oc-sat-static / --oc-sar-static / --oc-sab-static / --oc-sal-static)
     * so swiping the Android status bar, navigation bar, or mobile browser chrome
     * NEVER resizes the root layout, background, header, cards, or footer.
     *
     * Recalculates ONLY on true orientation changes or meaningful horizontal width
     * changes (e.g. desktop window resize / foldable / split-screen), never on
     * vertical-only height changes caused by transient system bars or keyboard.
     */
    function initViewportLock(win, doc) {
        if (!win || !doc || !doc.documentElement) return null;

        var docEl = doc.documentElement;
        var lockedWidth = 0;
        var lockedHeight = 0;
        var lockedOrientation = '';
        var safeAreaCaptured = false;
        var orientTimer = null;
        var ua = (win.navigator && typeof win.navigator.userAgent === 'string') ? win.navigator.userAgent : '';
        var nativeBridge = win.AndroidDeviceBridge || null;
        var isNativeApp = Boolean(nativeBridge) || /SmartAttendanceApp/i.test(ua);

        if (docEl.classList && isNativeApp) {
            docEl.classList.add('oc-native-app');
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
            docEl.style.setProperty('--oc-sat-static', Math.round(insets.top) + 'px');
            docEl.style.setProperty('--oc-sar-static', Math.round(insets.right) + 'px');
            docEl.style.setProperty('--oc-sab-static', Math.round(insets.bottom) + 'px');
            docEl.style.setProperty('--oc-sal-static', Math.round(insets.left) + 'px');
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

        function lockAll() {
            captureStableHeight();
            captureStaticSafeAreas();
        }

        function handleResize() {
            var currentWidth = win.innerWidth || docEl.clientWidth || 0;
            var currentOrientation = getOrientation();
            // Ignore vertical-only viewport changes (Android status/nav bar drag, browser toolbar, IME)
            if (currentOrientation === lockedOrientation && Math.abs(currentWidth - lockedWidth) <= 24) {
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

        // Capture height and native cutout insets synchronously in <head> before first paint
        captureStableHeight();
        if (!captureStaticSafeAreas()) {
            doc.addEventListener('DOMContentLoaded', function () {
                if (!safeAreaCaptured) captureStaticSafeAreas();
            }, { once: true });
        }

        win.addEventListener('resize', handleResize, { passive: true });
        win.addEventListener('orientationchange', handleOrientationChange, { passive: true });

        var api = {
            refresh: lockAll,
            getLockedWidth: function () { return lockedWidth; },
            getLockedHeight: function () { return lockedHeight; },
            getLockedOrientation: function () { return lockedOrientation; },
            isNativeApp: function () { return isNativeApp; },
            isSafeAreaLocked: function () { return safeAreaCaptured; },
        };
        win.OCViewportLock = api;
        return api;
    }

    if (typeof global !== 'undefined' && typeof global.document !== 'undefined') {
        initViewportLock(global, global.document);
    }

    if (typeof module !== 'undefined' && module.exports) {
        module.exports = { initViewportLock: initViewportLock };
    }
})(typeof window !== 'undefined' ? window : globalThis);
