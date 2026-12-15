'use strict';

const test = require('node:test');
const assert = require('node:assert/strict');
const { initViewportLock } = require('../../public/js/viewport-lock.js');

function createMockEnv(initialWidth, initialHeight, initialInsets) {
    const cssVars = {};
    const listeners = { resize: [], orientationchange: [] };
    let currentInsets = Object.assign({ top: 32, right: 0, bottom: 24, left: 0 }, initialInsets || {});
    let timeoutQueue = [];

    const classes = new Set();
    const docEl = {
        clientWidth: initialWidth,
        clientHeight: initialHeight,
        classList: {
            toggle: (c, force) => (force ? classes.add(c) : classes.delete(c)),
            contains: (c) => classes.has(c),
        },
        style: {
            setProperty: (k, v) => { cssVars[k] = String(v); },
            getPropertyValue: (k) => cssVars[k] || '',
        },
    };

    const doc = {
        documentElement: docEl,
        body: {
            appendChild: () => {},
        },
        createElement: () => ({
            setAttribute: () => {},
            style: {},
            remove: () => {},
        }),
        addEventListener: () => {},
    };

    const win = {
        innerWidth: initialWidth,
        innerHeight: initialHeight,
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
        setInsets: (next) => { currentInsets = Object.assign({}, currentInsets, next); },
        fireResize: (w, h) => {
            win.innerWidth = w;
            win.innerHeight = h;
            docEl.clientWidth = w;
            docEl.clientHeight = h;
            if (win.screen.orientation) win.screen.orientation.type = w > h ? 'landscape-primary' : 'portrait-primary';
            listeners.resize.forEach((fn) => fn());
        },
        fireOrientationChange: (w, h) => {
            win.innerWidth = w;
            win.innerHeight = h;
            docEl.clientWidth = w;
            docEl.clientHeight = h;
            win.screen.orientation.type = w > h ? 'landscape-primary' : 'portrait-primary';
            listeners.orientationchange.forEach((fn) => fn());
            while (timeoutQueue.length) {
                const fn = timeoutQueue.shift();
                fn();
            }
        },
    };
}

test('locks initial full height and static safe-area insets and ignores Android status/nav bar vertical resizes', () => {
    const env = createMockEnv(390, 844, { top: 28, right: 0, bottom: 0, left: 0 });
    const api = initViewportLock(env.win, env.doc);

    assert.equal(api.isSafeAreaLocked(), true);
    assert.equal(env.cssVars['--oc-lvh-fallback'], '844px');
    assert.equal(env.cssVars['--oc-sat-static'], '28px');
    assert.equal(env.cssVars['--oc-sab-static'], '0px');

    // Simulate user swiping down Android status bar & revealing bottom navigation bar:
    // viewport shrinks vertically (844 -> 724) and transient safe-area insets spike
    env.setInsets({ top: 44, bottom: 48 });
    env.fireResize(390, 724);

    // Locked height, static safe-area insets, and height-tier classes MUST NOT CHANGE
    assert.equal(env.cssVars['--oc-lvh-fallback'], '844px');
    assert.equal(env.cssVars['--oc-sat-static'], '28px');
    assert.equal(env.cssVars['--oc-sab-static'], '0px');
    assert.equal(env.doc.documentElement.classList.contains('oc-short-vh'), false);

    // Simulate bars auto-hiding back to 844px
    env.setInsets({ top: 28, bottom: 0 });
    env.fireResize(390, 844);
    assert.equal(env.cssVars['--oc-lvh-fallback'], '844px');
    assert.equal(env.cssVars['--oc-sat-static'], '28px');
    assert.equal(env.cssVars['--oc-sab-static'], '0px');
});

test('a height-only resize cannot turn a portrait WebView into a landscape layout', () => {
    const env = createMockEnv(384, 853, { top: 41, bottom: 0 });
    delete env.win.screen.orientation;
    const api = initViewportLock(env.win, env.doc);
    env.setInsets({ top: 82, bottom: 48 });
    for (const height of [812, 764, 320, 764, 853]) {
        env.fireResize(384, height);
        assert.equal(api.getLockedHeight(), 853);
        assert.equal(api.getLockedOrientation(), 'portrait');
        assert.equal(env.cssVars['--oc-sat-static'], '41px');
        assert.equal(env.cssVars['--oc-sab-static'], '0px');
    }
});

test('recalculates locked height and safe-area insets cleanly on true orientation change', () => {
    const env = createMockEnv(390, 844, { top: 28, right: 0, bottom: 0, left: 0 });
    initViewportLock(env.win, env.doc);

    env.setInsets({ top: 0, left: 28, right: 0, bottom: 0 });
    env.fireOrientationChange(844, 390);

    assert.equal(env.cssVars['--oc-lvh-fallback'], '390px');
    assert.equal(env.cssVars['--oc-sat-static'], '0px');
    assert.equal(env.cssVars['--oc-sal-static'], '28px');
});

test('uses AndroidDeviceBridge static cutout and full screen height on native WebView and marks oc-native-app + oc-vh-locked', () => {
    const env = createMockEnv(390, 760, { top: 0, right: 0, bottom: 0, left: 0 });
    env.doc.documentElement.classList.add = (c) => env.doc.documentElement.classList.toggle(c, true);
    env.win.AndroidDeviceBridge = {
        getStaticSafeAreaInsets: () => JSON.stringify({ top: 34, right: 0, bottom: 0, left: 0 }),
        getStableViewportHeight: () => 844,
    };

    const api = initViewportLock(env.win, env.doc);

    assert.equal(api.isNativeApp(), true);
    assert.equal(env.doc.documentElement.classList.contains('oc-native-app'), true);
    assert.equal(env.doc.documentElement.classList.contains('oc-vh-locked'), true);
    assert.equal(env.cssVars['--oc-lvh-fallback'], '844px');
    assert.equal(env.cssVars['--oc-sat-static'], '34px');
    assert.equal(env.cssVars['--oc-sab-static'], '0px');

    // Vertical resize when dragging system bars must not change locked height or cutout insets
    env.fireResize(390, 700);
    assert.equal(env.cssVars['--oc-lvh-fallback'], '844px');
    assert.equal(env.cssVars['--oc-sat-static'], '34px');
});
