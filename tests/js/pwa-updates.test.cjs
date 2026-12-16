'use strict';

const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const runtime = fs.readFileSync(path.join(__dirname, '../../public/js/pwa-runtime.js'), 'utf8');

function loadUpdater({ installed, web = '1.0.0', offline = false } = {}) {
    const calls = { native: 0, requests: [], reloads: [], timers: [] };
    const storage = () => {
        const entries = new Map();
        return {
            getItem: key => entries.get(key) ?? null,
            setItem: (key, value) => entries.set(key, value),
            removeItem: key => entries.delete(key),
        };
    };
    const popup = {
        style: { setProperty(key, value) { this[key] = value; } },
        dataset: {}, classList: { remove() {}, add() {}, contains: () => false },
        setAttribute() {}, removeAttribute() {},
    };
    const context = {
        URL, AbortController, Headers,
        __PWA_CONFIG__: { installedVersion: '1.0.0', isAuthenticated: true },
        localStorage: storage(), sessionStorage: storage(),
        navigator: { userAgent: 'Android', onLine: !offline },
        location: {
            origin: 'https://attendance.test', href: 'https://attendance.test/login',
            replace: url => calls.reloads.push(url),
            assign: url => calls.reloads.push(url),
        },
        document: {
            body: { appendChild() {} }, referrer: '', readyState: 'complete',
            querySelector: () => null, querySelectorAll: () => [],
            getElementById: id => id === 'pwaSystemUpdatePopup' ? popup : null,
            addEventListener() {},
        },
        matchMedia: () => ({ matches: true }),
        setTimeout: (fn, ms) => { if (ms === 200) calls.timers.push(fn); },
        setInterval() {}, clearTimeout() {}, addEventListener() {},
        fetch: async url => {
            calls.requests.push(url);
            if (offline) throw new Error('offline');
            // A cached server response may include APK information on any check.
            return { ok: true, json: async () => ({
                installed_version: web, apk_version_code: 42, apk_version_name: '2.0.0',
                apk_download_url: '/download/apk',
            }) };
        },
    };
    if (installed !== undefined) {
        context.AndroidDeviceBridge = {
            isNativeApp: () => true,
            getAppVersionCode: () => installed,
            checkForAppUpdate: () => { calls.native++; },
        };
    }
    context.window = context;
    vm.runInNewContext(runtime, context);
    return { calls, popup, check: manual => context.checkServerVersion(true, manual) };
}

test('Android web and PWA checks never turn an APK listing into a download prompt', async () => {
    const { check, calls, popup } = loadUpdater();
    for (const manual of [false, true]) {
        assert.equal((await check(manual)).upToDate, true);
        assert.equal(popup.style.display, 'none');
    }
    assert.ok(calls.requests.every(url => url.startsWith('/pwa/version?_t=')));
    assert.deepEqual(calls.reloads, []);
});

test('a web release refreshes the current page once without invoking the APK installer', async () => {
    const { check, calls } = loadUpdater({ installed: 41, web: '1.0.1' });
    assert.equal((await check(false)).autoApplied, true);
    await check(false);
    for (const reload of calls.timers) await reload();
    assert.equal(calls.reloads.length, 1);
    const page = new URL(calls.reloads[0]);
    assert.equal(page.pathname, '/login');
    assert.equal(page.searchParams.get('_v'), '1.0.1');
    assert.equal(calls.native, 0);
});

test('only a manual check with a confirmed older native build calls the Android updater', async () => {
    for (const installed of [0, 41, 42, 43, 'unknown']) {
        const { check, calls } = loadUpdater({ installed });
        await check(false);
        assert.equal(calls.native, 0);
        const result = await check(true);
        assert.match(calls.requests.at(-1), /\?_apk_check=/);
        assert.equal(Boolean(result.apkUpdateAvailable), installed === 41);
        assert.equal(calls.native, installed === 41 ? 1 : 0);
        assert.deepEqual(calls.reloads, []);
    }
});

test('failed checks do not initiate downloads or report success', async () => {
    const { check, calls } = loadUpdater({ installed: 41, offline: true });
    assert.equal((await check(true)).checkFailed, true);
    assert.equal(calls.native, 0);
    assert.deepEqual(calls.reloads, []);
});
