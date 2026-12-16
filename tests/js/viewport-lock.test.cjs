'use strict';

const test = require('node:test');
const assert = require('node:assert/strict');
const { initViewportLock } = require('../../public/js/viewport-lock.js');

function createMockEnv(initialWidth, initialHeight, initialInsets, options) {
    const cssVars = {};
    const listeners = { resize: [], orientationchange: [], pagehide: [] };
    const docListeners = { DOMContentLoaded: [], focusin: [], focusout: [] };
    const vvListeners = { resize: [] };
    let currentInsets = Object.assign({ top: 32, right: 0, bottom: 24, left: 0 }, initialInsets || {});
    const configuredSmallViewportHeight = options && options.smallViewportHeight;
    const configuredLargeViewportHeight = options && options.largeViewportHeight;
    let smallViewportHeight = configuredSmallViewportHeight || 0;
    let largeViewportHeight = configuredLargeViewportHeight || initialHeight;
    let timeoutQueue = [];
    const flushTimers = () => {
        while (timeoutQueue.length) timeoutQueue.shift()();
    };
    let styleWrites = 0;

    const classes = new Set();
    const bodyClasses = new Set(['sf-body']);
    const docEl = {
        clientWidth: initialWidth,
        clientHeight: initialHeight,
        appendChild: () => {},
        classList: {
            add: (c) => classes.add(c),
            remove: (c) => classes.delete(c),
            toggle: (c, force) => (force ? classes.add(c) : classes.delete(c)),
            contains: (c) => classes.has(c),
        },
        style: {
            setProperty: (k, v) => { styleWrites++; cssVars[k] = String(v); },
            getPropertyValue: (k) => cssVars[k] || '',
        },
    };

    const doc = {
        documentElement: docEl,
        activeElement: null,
        body: {
            appendChild: () => {},
            classList: {
                add: (c) => bodyClasses.add(c),
                remove: (c) => bodyClasses.delete(c),
                toggle: (c, force) => (force ? bodyClasses.add(c) : bodyClasses.delete(c)),
                contains: (c) => bodyClasses.has(c),
            },
        },
        createElement: () => {
            const element = {
                setAttribute: () => {},
                style: { cssText: '' },
                getBoundingClientRect: () => ({
                    height: element.style.cssText.includes('height:100svh')
                        ? smallViewportHeight
                        : (element.style.cssText.includes('height:100lvh') ? largeViewportHeight : 0),
                }),
                remove: () => {},
            };
            return element;
        },
        addEventListener: (event, fn) => {
            if (!docListeners[event]) docListeners[event] = [];
            docListeners[event].push(fn);
        },
    };

    const visualViewport = {
        width: initialWidth,
        height: initialHeight,
        addEventListener: (event, fn) => {
            if (!vvListeners[event]) vvListeners[event] = [];
            vvListeners[event].push(fn);
        },
    };

    const win = {
        innerWidth: initialWidth,
        innerHeight: initialHeight,
        visualViewport,
        matchMedia: (q) => ({
            matches: q.includes('max-width: 767.98px') ? win.innerWidth <= 767 : false,
        }),
        screen: {
            orientation: {
                type: initialWidth > initialHeight ? 'landscape-primary' : 'portrait-primary',
            },
        },
        getComputedStyle: () => ({
            paddingTop: currentInsets.top + 'px',
            paddingRight: currentInsets.right + 'px',
            paddingBottom: currentInsets.bottom + 'px',
            paddingLeft: currentInsets.left + 'px',
        }),
        addEventListener: (event, fn) => {
            if (!listeners[event]) listeners[event] = [];
            listeners[event].push(fn);
        },
        setTimeout: (fn) => {
            timeoutQueue.push(fn);
            return timeoutQueue.length;
        },
        clearTimeout: () => {},
    };

    return {
        win,
        doc,
        cssVars,
        bodyClasses,
        styleWrites: () => styleWrites,
        fireDocumentEvent: event => {
            docListeners[event].forEach(fn => fn({ target: doc.activeElement }));
            flushTimers();
        },
        setInsets: (next) => { currentInsets = Object.assign({}, currentInsets, next); },
        setSmallViewportHeight: (height) => { smallViewportHeight = height; },
        setLargeViewportHeight: (height) => { largeViewportHeight = height; },
        fireDomReady: () => {
            docListeners.DOMContentLoaded.forEach((fn) => fn());
        },
        fireResize: (w, h) => {
            win.innerWidth = w;
            win.innerHeight = h;
            docEl.clientWidth = w;
            docEl.clientHeight = h;
            visualViewport.width = w;
            visualViewport.height = h;
            if (win.screen.orientation) win.screen.orientation.type = w > h ? 'landscape-primary' : 'portrait-primary';
            listeners.resize.forEach((fn) => fn());
        },
        fireVisualViewportResize: (h) => {
            visualViewport.height = h;
            vvListeners.resize.forEach((fn) => fn());
        },
        fireOrientationChange: (w, h) => {
            win.innerWidth = w;
            win.innerHeight = h;
            docEl.clientWidth = w;
            docEl.clientHeight = h;
            visualViewport.width = w;
            visualViewport.height = h;
            if (!configuredSmallViewportHeight && smallViewportHeight > 0) smallViewportHeight = h;
            if (!configuredLargeViewportHeight) largeViewportHeight = h;
            win.screen.orientation.type = w > h ? 'landscape-primary' : 'portrait-primary';
            listeners.orientationchange.forEach((fn) => fn());
            flushTimers();
        },
    };
}

test('repeated status, navigation and resume events leave the captured shell untouched', () => {
    const env = createMockEnv(384, 854);
    const api = initViewportLock(env.win, env.doc);
    env.fireDomReady();
    env.doc.activeElement = { tagName: 'INPUT', type: 'text' };
    const writes = env.styleWrites();
    for (let i = 0; i < 20; i++) {
        for (const h of [813, 765, 806, 854]) {
            env.fireResize(384, h);
            env.fireVisualViewportResize(h);
            env.fireDocumentEvent('visibilitychange');
            assert.equal(api.getUsableHeight(), 854);
            assert.equal(api.isKeyboardOpen(), false);
        }
    }
    assert.equal(env.styleWrites(), writes);
});

test('fullscreen and system-bar height changes preserve the baseline until rotation', () => {
    const env = createMockEnv(390, 760);
    env.win.screen.height = 844;
    const api = initViewportLock(env.win, env.doc);
    env.fireDomReady();
    env.doc.fullscreenElement = env.doc.documentElement;
    env.fireResize(390, 844);
    env.fireDocumentEvent('fullscreenchange');
    assert.equal(api.getUsableHeight(), 844);
    env.doc.fullscreenElement = null;
    env.fireResize(390, 760);
    env.fireDocumentEvent('fullscreenchange');
    assert.equal(api.getUsableHeight(), 760);
    env.win.screen.height = 520;
    env.fireResize(390, 520);
    assert.equal(api.getUsableHeight(), 760);
    env.fireOrientationChange(844, 390);
    assert.equal(api.getUsableHeight(), 390);
    assert.equal(api.getLockedOrientation(), 'landscape');
});

test('tablet keyboard changes the usable height while zoom and hardware keyboard focus do not', () => {
    const env = createMockEnv(820, 1080);
    const api = initViewportLock(env.win, env.doc);
    env.fireDomReady();
    env.doc.activeElement = { tagName: 'TEXTAREA' };
    env.fireDocumentEvent('focusin');
    assert.equal(api.isKeyboardOpen(), false);
    env.win.visualViewport.scale = 2;
    env.fireVisualViewportResize(540);
    assert.equal(api.isKeyboardOpen(), false);
    env.win.visualViewport.scale = 1;
    env.fireVisualViewportResize(680);
    assert.equal(api.getUsableHeight(), 680);
    assert.equal(api.getLockedHeight(), 1080);
    env.doc.activeElement = null;
    env.fireDocumentEvent('focusout');
    assert.equal(api.getUsableHeight(), 1080);
    assert.equal(env.bodyClasses.has('keyboard-open'), false);
});

test('captures CSS 100svh for interactive shell and 100lvh for backgrounds on mobile startup', () => {
    const env = createMockEnv(390, 724, { top: 28, right: 0, bottom: 16, left: 0 }, {
        smallViewportHeight: 724,
        largeViewportHeight: 844,
    });
    const api = initViewportLock(env.win, env.doc);
    env.fireDomReady();

    assert.equal(api.getLockedHeight(), 724);
    assert.equal(api.getBackgroundHeight(), 844);
    assert.equal(env.cssVars['--oc-shell-h'], '724px');
    assert.equal(env.cssVars['--oc-lvh-fallback'], '724px');
    assert.equal(env.cssVars['--oc-bg-h-fallback'], '844px');

    // A focused input must not turn a system-bar or browser-toolbar resize into keyboard mode.
    env.doc.activeElement = { tagName: 'INPUT', type: 'text' };
    env.fireResize(390, 744);
    assert.equal(env.doc.documentElement.classList.contains('oc-kb-open'), false);
    assert.equal(api.getUsableHeight(), 724);

    env.fireResize(390, 844);
    assert.equal(api.getLockedHeight(), 724);
    assert.equal(api.getBackgroundHeight(), 844);
    assert.equal(env.cssVars['--oc-shell-h'], '724px');

    env.fireResize(390, 680);
    assert.equal(api.getLockedHeight(), 724);
    assert.equal(env.cssVars['--oc-shell-h'], '724px');
    assert.equal(env.cssVars['--oc-bg-h-fallback'], '844px');
});

test('locks initial full height and static safe-area insets and ignores Android status/nav bar vertical resizes', () => {
    const env = createMockEnv(390, 844, { top: 28, right: 0, bottom: 16, left: 0 });
    env.win.screen.height = 844;
    const api = initViewportLock(env.win, env.doc);
    env.fireDomReady();

    assert.equal(api.isSafeAreaLocked(), true);
    assert.equal(env.doc.documentElement.classList.contains('oc-mobile-shell'), true);
    assert.equal(env.doc.documentElement.classList.contains('oc-immersive'), false);
    assert.equal(env.cssVars['--oc-lvh-fallback'], '844px');
    assert.equal(env.cssVars['--oc-sat-static'], '28px');
    assert.equal(env.cssVars['--oc-sab-static'], '16px');

    // Simulate user swiping down Android status bar & revealing bottom navigation bar:
    env.setInsets({ top: 44, bottom: 48 });
    env.win.screen.height = 680;
    env.fireResize(390, 680);

    // Locked height, static safe-area insets, and keyboard state MUST NOT CHANGE
    assert.equal(env.cssVars['--oc-lvh-fallback'], '844px');
    assert.equal(env.cssVars['--oc-sat-static'], '28px');
    assert.equal(env.cssVars['--oc-sab-static'], '16px');
    assert.equal(env.doc.documentElement.classList.contains('oc-kb-open'), false);
    assert.equal(env.doc.documentElement.classList.contains('oc-short-vh'), false);

    // Simulate bars hiding back to 844px
    env.setInsets({ top: 28, bottom: 16 });
    env.win.screen.height = 844;
    env.fireResize(390, 844);
    assert.equal(env.cssVars['--oc-lvh-fallback'], '844px');
    assert.equal(env.cssVars['--oc-sat-static'], '28px');
    assert.equal(env.cssVars['--oc-sab-static'], '16px');
});

test('fullscreen PWA keeps its login height through bar swipes while an input has focus', () => {
    const env = createMockEnv(384, 854);
    const media = env.win.matchMedia;
    let onChange;
    const fullscreen = { matches: true, addEventListener: (_, fn) => { onChange = fn; } };
    env.win.matchMedia = query => query === '(display-mode: fullscreen)' ? fullscreen : media(query);
    env.bodyClasses.delete('sf-body');
    const api = initViewportLock(env.win, env.doc);
    env.fireDomReady();
    env.doc.activeElement = { tagName: 'INPUT', type: 'text' };
    const classes = env.doc.documentElement.classList;
    for (const h of [813, 765, 806, 854]) {
        env.fireResize(384, h);
        assert.equal(classes.contains('oc-immersive'), true);
        assert.equal(classes.contains('oc-kb-open'), false);
        assert.equal(api.getLockedHeight(), 854);
    }
    fullscreen.matches = false;
    onChange();
    assert.equal(classes.contains('oc-immersive'), false);
});

test('a height-only resize cannot turn a portrait WebView into a landscape layout', () => {
    const env = createMockEnv(384, 853, { top: 41, bottom: 24 });
    delete env.win.screen.orientation;
    const api = initViewportLock(env.win, env.doc);
    env.setInsets({ top: 82, bottom: 48 });
    for (const height of [812, 764, 320, 764, 853]) {
        env.fireResize(384, height);
        assert.equal(api.getLockedHeight(), 853);
        assert.equal(api.getLockedOrientation(), 'portrait');
        assert.equal(env.cssVars['--oc-sat-static'], '41px');
        assert.equal(env.cssVars['--oc-sab-static'], '24px');
    }
});

test('recalculates locked height and safe-area insets cleanly on true orientation change', () => {
    const env = createMockEnv(390, 844, { top: 28, right: 0, bottom: 16, left: 0 });
    initViewportLock(env.win, env.doc);

    env.setInsets({ top: 0, left: 28, right: 0, bottom: 16 });
    env.fireOrientationChange(844, 390);

    assert.equal(env.cssVars['--oc-lvh-fallback'], '390px');
    assert.equal(env.cssVars['--oc-sat-static'], '0px');
    assert.equal(env.cssVars['--oc-sal-static'], '28px');
});

test('uses AndroidDeviceBridge static cutout insets and supports live native inset push', () => {
    const env = createMockEnv(390, 760, { top: 0, right: 0, bottom: 0, left: 0 });
    env.win.AndroidDeviceBridge = {
        getStaticSafeAreaInsets: () => JSON.stringify({ top: 34, right: 0, bottom: 0, left: 0 }),
        getStableViewportHeight: () => 844,
    };

    const api = initViewportLock(env.win, env.doc);

    assert.equal(api.isNativeApp(), true);
    assert.equal(env.doc.documentElement.classList.contains('oc-native-app'), true);
    assert.equal(env.doc.documentElement.classList.contains('oc-immersive'), true);
    assert.equal(env.doc.documentElement.classList.contains('oc-vh-locked'), true);
    assert.equal(env.cssVars['--oc-lvh-fallback'], '844px');
    assert.equal(env.cssVars['--oc-sat-static'], '34px');
    assert.equal(env.cssVars['--oc-sab-static'], '0px');

    // Native Android can push updated cutout insets after cold-start layout or rotation
    api.applyNativeInsets({ top: 36, right: 0, bottom: 0, left: 0 });
    assert.equal(env.cssVars['--oc-sat-static'], '36px');
    assert.equal(env.cssVars['--oc-sab-static'], '0px');

    // Vertical resize when dragging system bars must not change locked height or insets
    env.fireResize(390, 700);
    assert.equal(env.cssVars['--oc-lvh-fallback'], '844px');
    assert.equal(env.cssVars['--oc-sat-static'], '36px');
    assert.equal(env.cssVars['--oc-sab-static'], '0px');
});

test('handles virtual keyboard inset cleanly without triggering on system bar shifts', () => {
    const env = createMockEnv(390, 844, { top: 28, right: 0, bottom: 16, left: 0 });
    initViewportLock(env.win, env.doc);
    env.fireDomReady();

    // Non-input focus + small 48px visualViewport shrink (e.g. browser chrome / system bar) -> NOT keyboard
    env.fireVisualViewportResize(796);
    assert.equal(env.doc.documentElement.classList.contains('oc-kb-open'), false);
    assert.equal(env.cssVars['--oc-keyboard-inset'], '0px');

    // Focus editable input + 300px visualViewport shrink -> keyboard opens & adds clearance
    env.doc.activeElement = { tagName: 'INPUT', type: 'text' };
    env.fireVisualViewportResize(544);
    assert.equal(env.doc.documentElement.classList.contains('oc-kb-open'), true);
    assert.equal(env.bodyClasses.has('keyboard-open'), true);
    assert.equal(env.cssVars['--oc-keyboard-inset'], '300px');

    // Keyboard dismisses -> restores cleanly
    env.doc.activeElement = null;
    env.fireVisualViewportResize(844);
    assert.equal(env.doc.documentElement.classList.contains('oc-kb-open'), false);
    assert.equal(env.bodyClasses.has('keyboard-open'), false);
    assert.equal(env.cssVars['--oc-keyboard-inset'], '0px');

    // Layout-resizing keyboard (Android Chrome / adjustResize where innerHeight + visualViewport shrink together)
    let scrolledIntoView = false;
    env.doc.activeElement = {
        tagName: 'INPUT',
        type: 'search',
        getBoundingClientRect: () => ({ top: 520, bottom: 554 }),
        scrollIntoView: () => { scrolledIntoView = true; },
    };
    env.fireResize(390, 660);
    assert.equal(scrolledIntoView, false);
    env.win.visualViewport.height = 500;
    env.fireResize(390, 500);
    assert.equal(env.doc.documentElement.classList.contains('oc-kb-open'), true);
    assert.equal(env.bodyClasses.has('keyboard-open'), true);
    assert.equal(env.cssVars['--oc-keyboard-inset'], '0px');
    assert.equal(scrolledIntoView, true);

    // Restores cleanly when keyboard closes
    env.doc.activeElement = null;
    env.win.visualViewport.height = 844;
    env.fireResize(390, 844);
    assert.equal(env.doc.documentElement.classList.contains('oc-kb-open'), false);
    assert.equal(env.bodyClasses.has('keyboard-open'), false);
});

test('standalone PWA and transparent Android edge-to-edge bars expose both top and bottom safe-area insets', () => {
    const env = createMockEnv(390, 844, { top: 47, right: 0, bottom: 34, left: 0 });
    const media = env.win.matchMedia;
    env.win.matchMedia = query => query === '(display-mode: standalone)'
        ? { matches: true, addEventListener: () => {} }
        : media(query);

    const api = initViewportLock(env.win, env.doc);
    env.fireDomReady();

    assert.equal(env.doc.documentElement.classList.contains('oc-edge-to-edge'), true);
    assert.equal(env.cssVars['--oc-sat-static'], '47px');
    assert.equal(env.cssVars['--oc-sab-static'], '34px');

    // Native Android pushes transparent status + 3-button nav insets (both top and bottom)
    api.applyNativeInsets({ top: 32, right: 0, bottom: 48, left: 0 });
    assert.equal(env.cssVars['--oc-sat-static'], '32px');
    assert.equal(env.cssVars['--oc-sab-static'], '48px');
});

test('native bar, focus and IME events use the window and docked keyboard independently', () => {
    const env = createMockEnv(360, 808);
    let windowHeight = 808;
    let docked = false;
    env.win.AndroidDeviceBridge = {
        getStableViewportHeight: () => windowHeight,
        isDockedKeyboardVisible: () => docked,
        getStaticSafeAreaInsets: () => ({ top: 38, bottom: 48 }),
    };
    const api = initViewportLock(env.win, env.doc);
    env.fireDomReady();
    let reveals = 0;
    env.doc.activeElement = {
        tagName: 'INPUT', type: 'password',
        getBoundingClientRect: () => ({ top: 700, bottom: 746 }),
        scrollIntoView: () => { reveals++; },
    };
    const writes = env.styleWrites();
    env.fireResize(360, 650);
    env.fireDocumentEvent('focusin');
    env.fireDocumentEvent('visibilitychange');
    env.fireResize(360, 808);
    assert.equal(api.isKeyboardOpen(), false);
    assert.equal(env.styleWrites(), writes);
    assert.equal(reveals, 0);

    // Even a compact keyboard is real. A visual-only resize is not a
    // second keyboard, and must not produce a second scroll.
    docked = true;
    env.fireResize(360, 708);
    env.fireVisualViewportResize(570);
    assert.equal(api.isKeyboardOpen(), true);
    assert.equal(api.getUsableHeight(), 708);
    assert.equal(api.getLockedHeight(), 808);
    assert.equal(env.cssVars['--oc-keyboard-inset'], '0px');
    assert.equal(reveals, 1);

    docked = false;
    env.fireResize(360, 808);
    assert.equal(api.isKeyboardOpen(), false);
    assert.equal(api.getUsableHeight(), 808);
    // A height-only system UI change with the same width must keep the shell baseline.
    windowHeight = 690;
    env.fireResize(360, 690);
    assert.equal(api.getLockedHeight(), 808);
    assert.equal(api.getUsableHeight(), 808);
    assert.equal(api.isKeyboardOpen(), false);
});

test('transient zero native safe-area insets in the same orientation do not overwrite non-zero bars', () => {
    const env = createMockEnv(390, 844, { top: 0, right: 0, bottom: 0, left: 0 });
    env.setSmallViewportHeight(844);
    env.win.AndroidDeviceBridge = {
        getStableViewportHeight: () => 844,
        getStaticSafeAreaInsets: () => JSON.stringify({ top: 32, right: 0, bottom: 48, left: 0 }),
        isDockedKeyboardVisible: () => false,
    };
    const api = initViewportLock(env.win, env.doc);
    assert.equal(env.cssVars['--oc-sat-static'], '32px');
    assert.equal(env.cssVars['--oc-sab-static'], '48px');

    // Transient zero-collapse during swipe within same orientation must be ignored
    api.applyNativeInsets({ top: 0, right: 0, bottom: 0, left: 0 });
    assert.equal(env.cssVars['--oc-sat-static'], '32px');
    assert.equal(env.cssVars['--oc-sab-static'], '48px');

    // Genuine non-zero change (e.g. 3-button 48px <-> gesture 16px) applies cleanly
    api.applyNativeInsets({ top: 32, right: 0, bottom: 16, left: 0 });
    assert.equal(env.cssVars['--oc-sat-static'], '32px');
    assert.equal(env.cssVars['--oc-sab-static'], '16px');

    // Explicit force reset (e.g. rotation to landscape cutout on left edge) allows top -> 0
    env.setSmallViewportHeight(390);
    env.fireOrientationChange(844, 390);
    api.applyNativeInsets({ top: 0, right: 0, bottom: 16, left: 32, force: true });
    assert.equal(env.cssVars['--oc-sat-static'], '0px');
    assert.equal(env.cssVars['--oc-sal-static'], '32px');
    assert.equal(env.cssVars['--oc-sab-static'], '16px');
});

test('transient display-mode matchMedia changes without document.fullscreenElement do not re-lock height', () => {
    const env = createMockEnv(390, 844, { top: 28, right: 0, bottom: 16, left: 0 }, {
        smallViewportHeight: 740,
        largeViewportHeight: 844,
    });
    const baseMedia = env.win.matchMedia;
    let fsChange = null;
    const fullscreenMq = { matches: false, addEventListener: (_, fn) => { fsChange = fn; } };
    env.win.matchMedia = (q) => q === '(display-mode: fullscreen)' ? fullscreenMq : baseMedia(q);

    const api = initViewportLock(env.win, env.doc);
    assert.equal(api.getLockedHeight(), 740);

    // Simulate transient height change + display-mode matchMedia flap without fullscreenElement toggle
    env.win.innerHeight = 680;
    env.setSmallViewportHeight(680);
    fullscreenMq.matches = true;
    fsChange();

    assert.equal(env.doc.documentElement.classList.contains('oc-immersive'), true);
    assert.equal(api.getLockedHeight(), 740);
});

test('ignores legacy Android bridge height changes during system-bar-only resizes', () => {
    const env = createMockEnv(390, 844, { top: 28, right: 0, bottom: 16, left: 0 });
    let bridgeHeight = 844;
    env.win.AndroidDeviceBridge = {
        getStableViewportHeight: () => bridgeHeight,
        getStaticSafeAreaInsets: () => JSON.stringify({ top: 28, right: 0, bottom: 16, left: 0 }),
        isDockedKeyboardVisible: () => false,
    };
    const api = initViewportLock(env.win, env.doc);

    bridgeHeight = 680;
    env.setInsets({ top: 44, bottom: 48 });
    env.fireResize(390, 680);

    assert.equal(api.getLockedHeight(), 844);
    assert.equal(api.getUsableHeight(), 844);
    assert.equal(env.cssVars['--oc-lvh-fallback'], '844px');
    assert.equal(env.cssVars['--oc-sat-static'], '28px');
    assert.equal(env.cssVars['--oc-sab-static'], '16px');
    assert.equal(env.doc.documentElement.classList.contains('oc-kb-open'), false);
});
