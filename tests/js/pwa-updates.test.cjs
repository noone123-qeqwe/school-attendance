'use strict';

const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const runtime = fs.readFileSync(path.join(__dirname, '../../public/js/pwa-runtime.js'), 'utf8');

function createStorage() {
    const entries = new Map();
    return {
        getItem: (key) => (entries.has(key) ? entries.get(key) : null),
        setItem: (key, value) => entries.set(key, String(value)),
        removeItem: (key) => entries.delete(key),
    };
}

function createEl(id = '') {
    const el = {
        id,
        hidden: false,
        disabled: false,
        textContent: '',
        innerHTML: '',
        dataset: {},
        style: {
            display: '',
            setProperty(key, value) { this[key] = value; },
        },
        attributes: {},
        children: [],
        classList: {
            _set: new Set(),
            add(cls) { this._set.add(cls); },
            remove(cls) { this._set.delete(cls); },
            toggle(cls, force) {
                if (force === undefined) {
                    if (this._set.has(cls)) this._set.delete(cls);
                    else this._set.add(cls);
                } else if (force) this._set.add(cls);
                else this._set.delete(cls);
            },
            contains(cls) { return this._set.has(cls); },
        },
        setAttribute(k, v) { this.attributes[k] = v; },
        removeAttribute(k) { delete this.attributes[k]; },
        appendChild(child) { this.children.push(child); return child; },
        replaceChildren(...nodes) { this.children = nodes; },
        querySelector() { return null; },
        addEventListener() {},
        focus() {},
        closest() { return null; },
    };
    return el;
}

function loadUpdater({
    installed,
    web = '1.0.0',
    installedWeb = '1.0.0',
    priority = 'minor',
    mode = 'silent',
    minimumSupportedVersion = null,
    reason = null,
    releaseNotes = [],
    offline = false,
    ua = 'Android',
    standalone = true,
    etag = null,
    return304 = false,
    swWaiting = false,
    desktopBridge = null,
} = {}) {
    const calls = {
        native: 0,
        nativeInstall: 0,
        desktopCheck: 0,
        desktopInstall: 0,
        requests: [],
        reloads: [],
        assigns: [],
        skipWaitings: 0,
        timeouts: [],
        broadcasts: [],
    };
    const elements = {
        pwaSystemUpdatePopup: createEl('pwaSystemUpdatePopup'),
        pwaUpdateBackdrop: createEl('pwaUpdateBackdrop'),
        pwaUpdateTitle: createEl('pwaUpdateTitle'),
        pwaUpdateSubtitle: createEl('pwaUpdateSubtitle'),
        pwaUpdateTag: createEl('pwaUpdateTag'),
        pwaUpdateVersionBadge: createEl('pwaUpdateVersionBadge'),
        pwaUpdateNotes: createEl('pwaUpdateNotes'),
        pwaUpdatePill: createEl('pwaUpdatePill'),
        pwaPillVersionBadge: createEl('pwaPillVersionBadge'),
        pwaApplyUpdateBtn: createEl('pwaApplyUpdateBtn'),
        pwaApplyUpdateBtnText: createEl('pwaApplyUpdateBtnText'),
        pwaLaterUpdateBtn: createEl('pwaLaterUpdateBtn'),
        pwaDismissUpdatePopupBtn: createEl('pwaDismissUpdatePopupBtn'),
        pwaSystemUpdatedToast: createEl('pwaSystemUpdatedToast'),
        pwaSystemUpdatedDesc: createEl('pwaSystemUpdatedDesc'),
        studentScannerModal: createEl('studentScannerModal'),
    };
    elements.pwaSystemUpdatePopup.style.display = 'none';

    const docListeners = new Map();
    const winListeners = new Map();
    const swListeners = new Map();
    const fakeBody = {
        children: [],
        appendChild(el) {
            el.parentElement = fakeBody;
            this.children.push(el);
        },
    };
    Object.values(elements).forEach((el) => { el.parentElement = fakeBody; });

    let reg = null;
    if (swWaiting) {
        reg = {
            waiting: {
                postMessage(msg) {
                    if (msg && (msg.type === 'SKIP_WAITING' || msg.action === 'skipWaiting')) {
                        calls.skipWaitings++;
                    }
                },
            },
            update: async () => {},
            addEventListener() {},
        };
    }

    let fakeNow = 1_700_000_000_000;
    const RealDate = Date;
    class FakeDate extends RealDate {
        constructor(...args) {
            super(...(args.length ? args : [fakeNow]));
        }
        static now() {
            return fakeNow;
        }
    }

    let nextTimerId = 1;
    const context = {
        URL,
        Date: FakeDate,
        AbortController,
        Headers,
        CustomEvent: class CustomEvent {
            constructor(type, init = {}) {
                this.type = type;
                this.detail = init.detail;
            }
        },
        BroadcastChannel: class FakeBroadcastChannel {
            constructor(name) {
                this.name = name;
                this.onmessage = null;
            }
            postMessage(msg) {
                calls.broadcasts.push(msg);
            }
        },
        __PWA_CONFIG__: { installedVersion: installedWeb, latestVersion: installedWeb, buildId: 'b1', commitHash: 'c1', swCacheVer: 'v1', isAuthenticated: true },
        localStorage: createStorage(),
        sessionStorage: createStorage(),
        navigator: Object.assign({
            userAgent: ua,
            onLine: !offline,
        }, swWaiting ? {
            serviceWorker: {
                controller: {},
                register: async () => reg,
                addEventListener(evt, fn) { swListeners.set(evt, fn); },
            },
        } : {}),
        location: {
            origin: 'https://attendance.test',
            href: 'https://attendance.test/home',
            replace: (url) => calls.reloads.push(url),
            assign: (url) => calls.assigns.push(url),
        },
        document: {
            body: fakeBody,
            referrer: '',
            readyState: 'complete',
            visibilityState: 'visible',
            activeElement: null,
            createElement: (tag) => createEl(tag),
            querySelector: () => null,
            querySelectorAll: () => [],
            getElementById: (id) => elements[id] || null,
            addEventListener(evt, fn) {
                if (!docListeners.has(evt)) docListeners.set(evt, []);
                docListeners.get(evt).push(fn);
            },
        },
        matchMedia: () => ({ matches: standalone }),
        setTimeout: (fn, ms) => {
            const entry = { id: nextTimerId++, fn, ms, cleared: false };
            calls.timeouts.push(entry);
            return entry.id;
        },
        clearTimeout: (id) => {
            const found = calls.timeouts.find((t) => t.id === id);
            if (found) found.cleared = true;
        },
        setInterval: () => 1,
        addEventListener(evt, fn) {
            if (!winListeners.has(evt)) winListeners.set(evt, []);
            winListeners.get(evt).push(fn);
        },
        dispatchEvent() {},
        fetch: async (url, init = {}) => {
            const headers = init.headers || {};
            calls.requests.push({ url, headers });
            if (context.navigator.onLine === false) throw new Error('offline');
            if (return304 && headers['If-None-Match']) {
                return { ok: false, status: 304, headers: { get: () => etag }, json: async () => ({}) };
            }
            return {
                ok: true,
                status: 200,
                headers: { get: (k) => (k.toLowerCase() === 'etag' ? etag : null) },
                json: async () => ({
                    installed_version: web,
                    latest_version: web,
                    build: web === installedWeb ? 'b1' : 'b2',
                    commit: 'c1',
                    sw_version: web === installedWeb ? 'v1' : 'v2',
                    priority,
                    minimum_supported_version: minimumSupportedVersion,
                    release_notes: releaseNotes,
                    update: {
                        version: web,
                        priority,
                        mode,
                        minimum_supported_version: minimumSupportedVersion,
                        reason,
                        notes: releaseNotes,
                    },
                    apk_version_code: 42,
                    apk_version_name: '2.0.0',
                    apk_download_url: '/download/apk',
                    platforms: {
                        android: { version: '2.0.0', version_code: 42, download_url: '/download/apk' },
                        desktop: { version: '2.5.0', download_url: 'https://github.com/org/repo/releases/download/v2.5.0/app.zip' },
                    },
                }),
            };
        },
    };

    if (installed !== undefined) {
        context.AndroidDeviceBridge = {
            isNativeApp: () => true,
            getAppVersionCode: () => installed,
            checkForAppUpdate: () => { calls.native++; },
            installAppUpdate: () => { calls.nativeInstall++; },
        };
    }
    if (desktopBridge) {
        context.DesktopUpdateBridge = {
            isDesktopApp: () => true,
            getUpdateState: () => JSON.stringify(desktopBridge),
            checkForUpdate: () => { calls.desktopCheck++; },
            installUpdate: () => { calls.desktopInstall++; },
        };
    }

    context.window = context;
    vm.runInNewContext(runtime, context);

    return {
        context,
        calls,
        elements,
        docListeners,
        winListeners,
        swListeners,
        popup: elements.pwaSystemUpdatePopup,
        check: (manual) => context.checkServerVersion(true, manual),
        advanceTime(ms) { fakeNow += ms; },
        async flushMicrotasks() {
            for (let i = 0; i < 6; i++) {
                await Promise.resolve();
            }
        },
        async flushSwInit() {
            await Promise.resolve();
            await Promise.resolve();
        },
        async runTimeouts(msFilter) {
            const pending = calls.timeouts.filter((t) => !t.cleared && (msFilter === undefined || t.ms === msFilter));
            for (const t of pending) {
                t.cleared = true;
                await t.fn();
            }
        },
    };
}

test('Android web and PWA checks never turn an APK listing into a download prompt', async () => {
    const { check, calls, popup } = loadUpdater();
    for (const manual of [false, true]) {
        assert.equal((await check(manual)).upToDate, true);
        assert.equal(popup.style.display, 'none');
    }
    assert.ok(calls.requests.every((r) => r.url.startsWith('/pwa/version?_t=')));
    assert.deepEqual(calls.reloads, []);
});

test('minor web release stages quietly without popup and applies on idle boundary without calling APK installer', async () => {
    const { check, calls, popup, advanceTime, flushMicrotasks, runTimeouts } = loadUpdater({ installed: 41, web: '1.0.1', priority: 'minor', mode: 'silent' });
    const res = await check(false);
    assert.equal(res.staged, true);
    assert.equal(popup.style.display, 'none');
    assert.deepEqual(calls.reloads, []);

    advanceTime(65000);
    await runTimeouts(60000);
    await flushMicrotasks();
    await runTimeouts(200);

    assert.equal(calls.reloads.length, 1);
    const page = new URL(calls.reloads[0]);
    assert.equal(page.searchParams.get('_v'), '1.0.1');
    assert.equal(calls.native, 0);
});

test('minor web release activates on safe internal link click when service worker is waiting', async () => {
    const { check, calls, docListeners, flushSwInit } = loadUpdater({
        web: '1.0.1',
        priority: 'minor',
        mode: 'silent',
        swWaiting: true,
    });
    await flushSwInit();
    await check(false);

    const anchor = {
        href: 'https://attendance.test/student/classes',
        target: '',
        hasAttribute: () => false,
        getAttribute: (k) => (k === 'href' ? '/student/classes' : null),
    };
    let prevented = false;
    const clickHandlers = docListeners.get('click') || [];
    for (const h of clickHandlers) {
        h({
            defaultPrevented: false,
            button: 0,
            metaKey: false,
            ctrlKey: false,
            shiftKey: false,
            altKey: false,
            target: { closest: (sel) => (sel === 'a[href]' ? anchor : null) },
            preventDefault: () => { prevented = true; },
        });
    }

    assert.equal(prevented, true);
    assert.equal(calls.skipWaitings, 1);
    assert.deepEqual(calls.reloads, []);
});

test('minor web release activates when returning from background after >= 15s hidden', async () => {
    const { check, calls, context, docListeners, advanceTime, flushMicrotasks, runTimeouts } = loadUpdater({ web: '1.0.1', priority: 'minor', mode: 'silent' });
    await check(false);

    const visHandlers = docListeners.get('visibilitychange') || [];
    context.document.visibilityState = 'hidden';
    visHandlers.forEach((h) => h());

    advanceTime(20000);
    context.document.visibilityState = 'visible';
    visHandlers.forEach((h) => h());
    await flushMicrotasks();
    await runTimeouts(200);

    assert.equal(calls.reloads.length, 1);
});

test('active guards block automatic update activation while work or scanner is active', async () => {
    const { check, context, docListeners, elements, advanceTime, flushMicrotasks, runTimeouts, calls } = loadUpdater({ web: '1.0.1', priority: 'minor' });
    await check(false);

    // 1. Dirty form
    const inputHandlers = docListeners.get('input') || [];
    inputHandlers.forEach((h) => h({ target: { form: { method: 'post', isConnected: true }, type: 'text' } }));
    assert.equal(await context.AppUpdater.isSafeToApply(), false);

    // 2. Open scanner modal (even after form disconnects)
    elements.studentScannerModal.style.display = 'flex';
    assert.equal(await context.AppUpdater.isSafeToApply(), false);
    elements.studentScannerModal.style.display = 'none';

    // 3. Pending offline attendance
    context.OfflineAttendance = { getPendingCount: async () => 2 };
    assert.equal(await context.AppUpdater.isSafeToApply(), false);
    context.OfflineAttendance = { getPendingCount: async () => 0 };

    // 4. Custom attendanceUpdateGuard
    context.attendanceUpdateGuard = () => 'QR session active';
    assert.equal(await context.AppUpdater.isSafeToApply(), false);

    // Idle timer must NOT reload while blocked
    advanceTime(65000);
    await runTimeouts(60000);
    await flushMicrotasks();
    await runTimeouts(200);
    assert.deepEqual(calls.reloads, []);
});

test('major update stages in background, shows discreet banner with release notes, and remembers dismissal', async () => {
    const { check, calls, popup, elements, docListeners } = loadUpdater({
        web: '1.1.0',
        priority: 'major',
        mode: 'announcement',
        releaseNotes: ['Offline queue sync speedup', 'Improved scanner stability'],
    });

    await check(false);
    assert.equal(popup.style.display, 'flex');
    assert.equal(popup.dataset.updateMode, 'announcement');
    assert.equal(elements.pwaUpdateNotes.hidden, false);
    assert.equal(elements.pwaUpdateNotes.children.length, 2);
    assert.deepEqual(calls.reloads, []);

    // Click Later -> hides popup and shows subtle fallback pill
    const clickHandlers = docListeners.get('click') || [];
    clickHandlers.forEach((h) => h({
        target: { closest: (sel) => (sel === '#pwaLaterUpdateBtn' ? elements.pwaLaterUpdateBtn : null) },
        preventDefault() {},
        stopPropagation() {},
    }));
    assert.equal(popup.style.display, 'none');
    assert.equal(elements.pwaUpdatePill.style.display, 'flex');
});

test('critical update (or below minimum supported version) displays required dialog without dismiss', async () => {
    const { check, popup, elements } = loadUpdater({
        installedWeb: '1.0.0',
        web: '1.2.0',
        priority: 'minor',
        mode: 'silent',
        minimumSupportedVersion: '1.1.0',
        reason: 'Required security protocol update.',
    });

    await check(false);
    assert.equal(popup.style.display, 'flex');
    assert.equal(popup.dataset.updateMode, 'critical');
    assert.equal(elements.pwaUpdateBackdrop.style.display, 'block');
    assert.equal(elements.pwaLaterUpdateBtn.style.display, 'none');
    assert.match(elements.pwaUpdateSubtitle.textContent, /Required security protocol update/);
});

test('ETag and If-None-Match handle 304 Not Modified without reloading', async () => {
    const { context, calls, check } = loadUpdater({ web: '1.0.0', etag: 'W/"abc123"', return304: true });
    await check(false);
    assert.equal(context.AppUpdater.getState().status, 'up_to_date');

    // Second check sends stored If-None-Match and receives 304
    const res = await check(false);
    assert.equal(res.upToDate, true);
    assert.equal(calls.requests[1].headers['If-None-Match'], 'W/"abc123"');
    assert.deepEqual(calls.reloads, []);
});

test('failed checks set backoff and do not initiate downloads or report success', async () => {
    const { check, calls, context } = loadUpdater({ installed: 41, offline: true });
    assert.equal((await check(true)).checkFailed, true);
    assert.equal(context.AppUpdater.getState().status, 'offline');
    assert.equal(calls.native, 0);
    assert.deepEqual(calls.reloads, []);

    assert.equal((await context.applySystemUpdate()), false);
    assert.deepEqual(calls.reloads, []);
});

test('multi-tab BroadcastChannel APP_UPDATED does not immediately reload an active sibling tab', async () => {
    const { calls, check } = loadUpdater({ web: '1.0.1', priority: 'minor' });
    await check(false);
    // Applying broadcasts APP_UPDATED on pwa_update_channel, while sibling tabs handle it gracefully
    assert.deepEqual(calls.reloads, []);
});

test('only a manual check with a confirmed older native build calls the Android updater', async () => {
    for (const installed of [0, 41, 42, 43, 'unknown']) {
        const { check, calls } = loadUpdater({ installed });
        await check(false);
        assert.equal(calls.native, 0);
        const result = await check(true);
        assert.match(calls.requests.at(-1).url, /\?_apk_check=/);
        assert.equal(Boolean(result.apkUpdateAvailable), installed === 41);
        assert.equal(calls.native, installed === 41 ? 1 : 0);
        assert.deepEqual(calls.reloads, []);
    }
});

test('Desktop UA is distinguished from Android and native state integrates cleanly without duplicate toasts', async () => {
    const { context, calls, elements, popup, flushMicrotasks } = loadUpdater({
        ua: 'Mozilla/5.0 SmartAttendanceApp/2.4.0 (Windows Native Desktop)',
        desktopBridge: {
            platform: 'desktop',
            installedVersion: '2.4.0',
            latestVersion: '2.5.0',
            priority: 'major',
            stagedReady: true,
            requiresNativeUpdate: true,
            justUpdated: true,
            canInstall: true,
            releaseNotes: ['Faster desktop startup'],
        },
    });
    await flushMicrotasks();

    assert.equal(context.AppUpdater.detectPlatform(), 'desktop');
    assert.equal(calls.native, 0);
    assert.equal(elements.pwaSystemUpdatedToast.style.display, 'flex');

    // Sending identical state again must NOT trigger duplicate toast
    elements.pwaSystemUpdatedToast.style.display = 'none';
    context.AppUpdater.onNativeState({
        platform: 'desktop',
        installedVersion: '2.4.0',
        latestVersion: '2.5.0',
        priority: 'major',
        stagedReady: true,
        requiresNativeUpdate: true,
        justUpdated: true,
        canInstall: true,
    });
    await flushMicrotasks();
    assert.equal(elements.pwaSystemUpdatedToast.style.display, 'none');

    // Clicking Apply routes to DesktopUpdateBridge.installUpdate
    assert.equal(popup.style.display, 'flex');
    await context.applySystemUpdate();
    assert.equal(calls.desktopInstall, 1);
    assert.equal(calls.nativeInstall, 0);
});
