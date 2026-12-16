(function (global) {
    'use strict';

    // Keep the mobile application shell stable across system bar overlays, browser chrome,
    // native Android WebView insets, orientation changes, and virtual keyboard transitions.
    function initViewportLock(win, doc) {
        if (!win || !doc || !doc.documentElement) return null;

        var docEl = doc.documentElement;
        var lockedWidth = 0;
        var lockedHeight = 0;
        var lastShellH = 0;
        var lastBgH = 0;
        var lockedOrientation = '';
        var safeAreaCaptured = false;
        var lastSafeAreaKey = '';
        var lastSafeOrientation = '';
        var lastSafeInsets = { top: 0, right: 0, bottom: 0, left: 0 };
        var lastFullscreenElement = doc.fullscreenElement || null;
        var orientTimer = null;
        var kbBlurTimer = null;
        var wasKbOpen = false;
        var locked = false;
        // Reserve the existing chrome tolerance for keyboard detection and
        // window managers that also resize the reported display during a swipe.
        var chromeTolerance = 120;
        var usableHeight = 0;
        var lastKeyboardInset = -1;
        var ua = (win.navigator && typeof win.navigator.userAgent === 'string') ? win.navigator.userAgent : '';
        var nativeBridge = win.AndroidDeviceBridge || null;
        var isNativeApp = Boolean(nativeBridge) || /SmartAttendanceApp/i.test(ua);
        var fullscreen = typeof win.matchMedia === 'function' && win.matchMedia('(display-mode: fullscreen)');
        var standalone = typeof win.matchMedia === 'function' && win.matchMedia('(display-mode: standalone)');

        function syncImmersiveMode() {
            if (docEl.classList) {
                var isFullscreen = Boolean(doc.fullscreenElement || (fullscreen && fullscreen.matches));
                var isStandalone = Boolean((standalone && standalone.matches) || (win.navigator && win.navigator.standalone === true));
                docEl.classList.toggle('oc-immersive', isNativeApp || isFullscreen);
                docEl.classList.toggle('oc-edge-to-edge', isNativeApp || isFullscreen || isStandalone);
            }
        }

        if (docEl.classList && isNativeApp) {
            docEl.classList.add('oc-native-app');
        }
        syncImmersiveMode();
        if (fullscreen && fullscreen.addEventListener) {
            fullscreen.addEventListener('change', handleFullscreenChange);
        }
        if (standalone && standalone.addEventListener) {
            standalone.addEventListener('change', handleFullscreenChange);
        }

        function shouldLockHeight(width) {
            if (isNativeApp) return true;
            if (/Android|iPhone|iPad|iPod|Mobile/i.test(ua)) return true;
            if (typeof win.matchMedia === 'function') {
                try {
                    if (win.matchMedia('(pointer: coarse)').matches) return true;
                    if (win.matchMedia('(pointer: fine)').matches) return false;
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

        function readViewportUnitHeight(unit) {
            if (!doc.createElement || !docEl.appendChild) return 0;
            var probe = doc.createElement('div');
            probe.setAttribute('aria-hidden', 'true');
            probe.style.cssText = [
                'position:fixed',
                'top:0',
                'left:0',
                'width:0',
                'height:' + unit,
                'visibility:hidden',
                'pointer-events:none'
            ].join(';');

            docEl.appendChild(probe);
            var bounds = typeof probe.getBoundingClientRect === 'function'
                ? probe.getBoundingClientRect()
                : null;
            var height = bounds ? Number(bounds.height) : 0;
            probe.remove();
            return Number.isFinite(height) && height > 0 ? Math.round(height) : 0;
        }

        // The Android window already separates docked IME and bar insets.
        // Only browsers and older wrappers need to infer this from a height delta.
        function readNativeKeyboard() {
            if (!nativeBridge || typeof nativeBridge.isDockedKeyboardVisible !== 'function') return null;
            try {
                return Boolean(nativeBridge.isDockedKeyboardVisible());
            } catch (_) {
                return null;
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
                    force: Boolean(parsed.force),
                };
            } catch (_) {
                return null;
            }
        }

        function applyStaticSafeAreas(insets, options) {
            if (!insets || typeof insets !== 'object') return;
            var force = Boolean((options && options.force) || insets.force);
            var currentOrientation = getOrientation();
            var top = Math.max(0, Math.round(Number(insets.top) || 0));
            var right = Math.max(0, Math.round(Number(insets.right) || 0));
            var bottom = Math.max(0, Math.round(Number(insets.bottom) || 0));
            var left = Math.max(0, Math.round(Number(insets.left) || 0));

            // Guard against transient 0-inset collapses on the same orientation
            // (e.g., OEM shade swipes), while allowing real non-zero changes (3-button <-> gesture).
            if (!force && safeAreaCaptured && lastSafeOrientation === currentOrientation) {
                if (lastSafeInsets.top > 0 && top === 0) top = lastSafeInsets.top;
                if (lastSafeInsets.right > 0 && right === 0) right = lastSafeInsets.right;
                if (lastSafeInsets.bottom > 0 && bottom === 0) bottom = lastSafeInsets.bottom;
                if (lastSafeInsets.left > 0 && left === 0) left = lastSafeInsets.left;
            }

            lastSafeOrientation = currentOrientation;
            lastSafeInsets = { top: top, right: right, bottom: bottom, left: left };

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
            var nativeHeight = readNativeStableHeight();
            var smallH = readViewportUnitHeight('100svh');
            var largeH = readViewportUnitHeight('100lvh');
            var innerH = Number(win.innerHeight) || Number(docEl.clientHeight) || 0;

            var bgH = Math.round(nativeHeight || Math.max(largeH, innerH, smallH));
            var shellH;
            if (nativeHeight > 0) {
                // Full edge-to-edge native window (reconcile 1-2dp fractional density rounding).
                shellH = Math.round(innerH > 0 && Math.abs(nativeHeight - innerH) <= 2 ? innerH : nativeHeight);
            } else {
                // Web & PWA: lock interactive shell to 100svh (smallest stable viewport) so
                // persistent Android/Chrome bars never clip bottom nav or login footer off-screen.
                shellH = Math.round(smallH > 0 ? smallH : innerH);
            }

            locked = shouldLockHeight(w);
            if (shellH > 0) {
                lockedHeight = shellH;
                if (shellH !== lastShellH) {
                    lastShellH = shellH;
                    docEl.style.setProperty('--oc-shell-h', shellH + 'px');
                    docEl.style.setProperty('--oc-lvh-fallback', shellH + 'px');
                }
                if (docEl.classList) {
                    docEl.classList.toggle('oc-vh-locked', locked);
                    docEl.classList.toggle('oc-short-vh', lockedHeight <= 760);
                    docEl.classList.toggle('oc-xshort-vh', lockedHeight <= 640);
                }
            }
            if (bgH > 0 && bgH !== lastBgH) {
                lastBgH = bgH;
                docEl.style.setProperty('--oc-bg-h-fallback', bgH + 'px');
            }
            lockedWidth = w;
            lockedOrientation = getOrientation();
        }

        function captureStaticSafeAreas(options) {
            var nativeInsets = readNativeStaticSafeAreas();
            if (nativeInsets) {
                applyStaticSafeAreas(nativeInsets, options);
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

            applyStaticSafeAreas({ top: topPx, right: rightPx, bottom: bottomPx, left: leftPx }, options);
            return true;
        }

        function isEditableElement(el) {
            if (!el || !el.tagName) return false;
            var tag = String(el.tagName).toUpperCase();
            if (tag === 'TEXTAREA' || el.isContentEditable) return true;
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
            var isScanner = cls.contains('sf-scanner-mode') || cls.contains('biometric-flow-page');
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
            var active = doc.activeElement;
            var editable = isEditableElement(active);
            var vv = win.visualViewport;
            var layoutH = Number(win.innerHeight) || Number(docEl.clientHeight) || 0;
            var vvH = vv && Number(vv.height) > 0 ? Number(vv.height) : layoutH;
            var visualDelta = Math.max(0, Math.round(layoutH - vvH));
            var lockedDelta = lockedHeight > 0 ? Math.max(0, Math.round(lockedHeight - vvH)) : 0;
            // A small chrome delta, hardware-keyboard focus or pinch zoom alone
            // is not a virtual keyboard. WebViews may resize both viewports.
            var nativeKeyboard = readNativeKeyboard();
            var kbOpen = nativeKeyboard !== null ? nativeKeyboard
                : locked && editable && (!vv || !vv.scale || vv.scale === 1)
                    && Math.max(visualDelta, lockedDelta) > chromeTolerance;
            var extraInset = !isNativeApp && kbOpen && visualDelta > chromeTolerance ? visualDelta : 0;
            // Native root padding already removes the IME from the WebView.
            // Pinch zoom or a visual-only resize must not shrink it a second time.
            var nextHeight = kbOpen ? Math.round(nativeKeyboard ? layoutH : vvH) : lockedHeight;
            var heightChanged = nextHeight !== usableHeight;
            if (heightChanged) {
                usableHeight = nextHeight;
                docEl.style.setProperty('--oc-usable-h', usableHeight + 'px');
            }
            if (extraInset !== lastKeyboardInset) {
                lastKeyboardInset = extraInset;
                docEl.style.setProperty('--oc-keyboard-inset', extraInset + 'px');
            }
            if (kbOpen !== wasKbOpen) {
                docEl.classList.toggle('oc-kb-open', kbOpen);
                var keyboardClass = doc.body.classList.contains('af-body') ? 'af-keyboard-open' : 'keyboard-open';
                doc.body.classList.toggle(keyboardClass, kbOpen);
            }

            // The first animation frame can leave the field visible while
            // the fully expanded keyboard would cover it.
            if (kbOpen && (heightChanged || !wasKbOpen)) {
                var reveal = function () {
                    if (doc.activeElement === active && usableHeight === nextHeight) {
                        ensureEditableVisible(active, nextHeight);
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
            captureStaticSafeAreas({ force: true });
            syncMobileShellClass();
            syncKeyboardState();
        }

        function handleResize() {
            var currentWidth = win.innerWidth || docEl.clientWidth || 0;
            if (!currentWidth || !win.innerHeight) return;
            // Height-only resize events are commonly caused by system/browser UI. Rebase on
            // width changes (including phone rotation) and the explicit orientation event only.
            // This also keeps older Android APKs stable if their bridge reports the resized
            // DecorView height rather than full WindowMetrics bounds.
            if (!locked || !lockedHeight || currentWidth !== lockedWidth) {
                lockAll();
            } else {
                syncKeyboardState();
            }
        }

        function handleFullscreenChange() {
            syncImmersiveMode();
            var currentFs = doc.fullscreenElement || null;
            if (currentFs !== lastFullscreenElement) {
                lastFullscreenElement = currentFs;
                handleOrientationChange();
            }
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
        usableHeight = lockedHeight;
        if (usableHeight) docEl.style.setProperty('--oc-usable-h', usableHeight + 'px');
        captureStaticSafeAreas();
        doc.addEventListener('DOMContentLoaded', function () {
            if (!safeAreaCaptured) captureStaticSafeAreas();
            syncMobileShellClass();
            syncKeyboardState();
            initMainScrollRestoration();
        }, { once: true });

        doc.addEventListener('fullscreenchange', handleFullscreenChange);
        doc.addEventListener('visibilitychange', function () {
            if (!doc.hidden) handleResize();
        });
        win.addEventListener('pageshow', handleResize);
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
                // The native IME resize already schedules a visibility check.
                // Don't scroll a focused input again on a system-bar interaction.
                if (isEditableElement(target) && (readNativeKeyboard() === null || wasKbOpen)) {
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
            getBackgroundHeight: function () { return lastBgH || lockedHeight; },
            getUsableHeight: function () { return usableHeight || lockedHeight; },
            isKeyboardOpen: function () { return wasKbOpen; },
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
