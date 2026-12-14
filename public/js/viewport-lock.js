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
        var lockedOrientation = '';
        var safeAreaCaptured = false;
        var orientTimer = null;

        function getOrientation() {
            if (win.screen && win.screen.orientation && typeof win.screen.orientation.type === 'string') {
                return win.screen.orientation.type.indexOf('landscape') !== -1 ? 'landscape' : 'portrait';
            }
            var w = win.innerWidth || docEl.clientWidth || 0;
            var h = win.innerHeight || docEl.clientHeight || 0;
            return w > h ? 'landscape' : 'portrait';
        }

        function captureStableHeight() {
            var h = Math.max(
                Number(win.innerHeight) || 0,
                Number(docEl.clientHeight) || 0
            );
            if (h > 0) {
                docEl.style.setProperty('--oc-lvh-fallback', Math.round(h) + 'px');
                if (docEl.classList) {
                    docEl.classList.toggle('oc-short-vh', h <= 760);
                    docEl.classList.toggle('oc-xshort-vh', h <= 640);
                }
            }
            lockedWidth = win.innerWidth || docEl.clientWidth || 0;
            lockedOrientation = getOrientation();
        }

        function captureStaticSafeAreas() {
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

            docEl.style.setProperty('--oc-sat-static', Math.round(topPx) + 'px');
            docEl.style.setProperty('--oc-sar-static', Math.round(rightPx) + 'px');
            docEl.style.setProperty('--oc-sab-static', Math.round(bottomPx) + 'px');
            docEl.style.setProperty('--oc-sal-static', Math.round(leftPx) + 'px');
            safeAreaCaptured = true;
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

        // Capture height synchronously in <head> before first paint
        captureStableHeight();

        // Capture static safe-area insets as soon as <body> exists
        if (doc.body) {
            captureStaticSafeAreas();
        } else {
            doc.addEventListener('DOMContentLoaded', function () {
                if (!safeAreaCaptured) captureStaticSafeAreas();
            }, { once: true });
        }

        win.addEventListener('resize', handleResize, { passive: true });
        win.addEventListener('orientationchange', handleOrientationChange, { passive: true });

        var api = {
            refresh: lockAll,
            getLockedWidth: function () { return lockedWidth; },
            getLockedOrientation: function () { return lockedOrientation; },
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
