import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import vm from 'node:vm';
import { webcrypto } from 'node:crypto';

const SCRIPT_PATH = path.resolve(process.cwd(), 'public/js/login-device.js');
const SCRIPT_SOURCE = fs.readFileSync(SCRIPT_PATH, 'utf8');

class MockElement {
    constructor(id = '', tag = 'div') {
        this.id = id;
        this.tagName = tag.toUpperCase();
        this.hidden = false;
        this.disabled = false;
        this.checked = false;
        this.value = '';
        this.textContent = '';
        this.innerHTML = '';
        this.style = {};
        this.dataset = {};
        this.inert = false;
        this.elements = {};
        this._listeners = new Map();
    }

    addEventListener(type, fn) {
        if (!this._listeners.has(type)) this._listeners.set(type, []);
        this._listeners.get(type).push(fn);
    }

    dispatchEvent(event) {
        const list = this._listeners.get(event.type) || [];
        for (const fn of list) fn(event);
        return true;
    }
}

async function generateNonExtractablePair() {
    return webcrypto.subtle.generateKey(
        {
            name: 'RSASSA-PKCS1-v1_5',
            modulusLength: 2048,
            publicExponent: new Uint8Array([1, 0, 1]),
            hash: 'SHA-256',
        },
        false,
        ['sign', 'verify']
    );
}

function createIndexedDbMock(storedKey, failOpen = false) {
    return {
        open() {
            const req = { result: null, onupgradeneeded: null, onerror: null, onblocked: null, onsuccess: null };
            queueMicrotask(() => {
                if (failOpen) {
                    req.onerror?.();
                    return;
                }
                const db = {
                    createObjectStore() {},
                    close() {},
                    transaction() {
                        const tx = {
                            oncomplete: null,
                            onabort: null,
                            objectStore() {
                                return {
                                    get() {
                                        const getReq = { result: storedKey };
                                        queueMicrotask(() => tx.oncomplete?.());
                                        return getReq;
                                    },
                                    add(val) {
                                        storedKey = val;
                                        queueMicrotask(() => tx.oncomplete?.());
                                        return { result: val };
                                    },
                                };
                            },
                        };
                        return tx;
                    },
                };
                req.result = db;
                req.onsuccess?.();
            });
            return req;
        },
    };
}

function createHarness({ storedKey = null, failDb = false, secureContext = true, fetchImpl }) {
    const form = new MockElement('loginForm', 'form');
    form.dataset = { deviceUrl: '/login/device/challenge', resume: '0' };

    const identifier = new MockElement('idInput', 'input');
    const password = new MockElement('loginPassword', 'input');
    const remember = new MockElement('rememberDevice', 'input');
    remember.disabled = false;
    const ticket = new MockElement('deviceTicket', 'input');
    ticket.disabled = true;
    const csrf = new MockElement('csrfToken', 'input');
    csrf.value = 'test-csrf-token';

    form.elements = {
        identifier,
        password,
        remember,
        device_ticket: ticket,
        _token: csrf,
    };

    const choice = new MockElement('rememberChoice', 'label');
    choice.hidden = false;
    const statusBox = new MockElement('loginDeviceStatus', 'div');
    statusBox.hidden = true;
    statusBox.dataset = { deviceState: 'idle' };
    const statusIcon = new MockElement('loginDeviceStatusIcon', 'span');
    const statusTitle = new MockElement('loginDeviceStatusTitle', 'div');
    const statusDesc = new MockElement('loginDeviceStatusDesc', 'div');
    const fpMessage = new MockElement('fpMessage', 'div');
    fpMessage.style = { display: 'none' };
    const passkeyAvailability = new MockElement('passkeyAvailability', 'p');
    passkeyAvailability.hidden = true;

    const byId = new Map([
        ['loginForm', form],
        ['idInput', identifier],
        ['loginPassword', password],
        ['rememberDevice', remember],
        ['rememberChoice', choice],
        ['loginDeviceStatus', statusBox],
        ['loginDeviceStatusIcon', statusIcon],
        ['loginDeviceStatusTitle', statusTitle],
        ['loginDeviceStatusDesc', statusDesc],
        ['fpMessage', fpMessage],
        ['passkeyAvailability', passkeyAvailability],
    ]);

    const docListeners = new Map();
    const winListeners = new Map();
    const accountChangeEvents = [];

    const documentObj = {
        hidden: false,
        getElementById(id) { return byId.get(id) || null; },
        addEventListener(type, fn) {
            if (!docListeners.has(type)) docListeners.set(type, []);
            docListeners.get(type).push(fn);
        },
        dispatchEvent(evt) {
            if (evt.type === 'login-device:account-changed') {
                accountChangeEvents.push(evt.detail);
            }
            for (const fn of docListeners.get(evt.type) || []) fn(evt);
            return true;
        },
    };

    const windowObj = {
        isSecureContext: secureContext,
        crypto: secureContext ? webcrypto : undefined,
        indexedDB: secureContext ? createIndexedDbMock(storedKey, failDb) : undefined,
        location: { replace() {} },
        addEventListener(type, fn) {
            if (!winListeners.has(type)) winListeners.set(type, []);
            winListeners.get(type).push(fn);
        },
    };

    const sandbox = {
        window: windowObj,
        document: documentObj,
        crypto: windowObj.crypto,
        indexedDB: windowObj.indexedDB,
        fetch: fetchImpl,
        AbortController,
        TextEncoder,
        CustomEvent: class CustomEvent {
            constructor(type, init = {}) {
                this.type = type;
                this.detail = init.detail;
            }
        },
        btoa: str => Buffer.from(str, 'binary').toString('base64'),
        setTimeout: (fn, ms, ...args) => {
            const t = setTimeout(fn, ms, ...args);
            t.unref?.();
            return t;
        },
        clearTimeout,
        Uint8Array,
        Date,
        Number,
        Math,
        Boolean,
        String,
        Error,
        Promise,
    };

    vm.runInNewContext(SCRIPT_SOURCE, sandbox, { filename: 'public/js/login-device.js' });

    return {
        window: windowObj,
        form,
        identifier,
        remember,
        ticket,
        choice,
        statusBox,
        statusTitle,
        statusDesc,
        fpMessage,
        passkeyAvailability,
        accountChangeEvents,
    };
}

const wait = ms => new Promise(resolve => setTimeout(resolve, ms));

// A busy computer can take much longer than usual, so wait for the result and not for a fixed time.
async function until(ready, what) {
    for (const end = Date.now() + 15000; !ready();) {
        if (Date.now() > end) throw new Error(`Timed out waiting for ${what}`);
        await wait(5);
    }
}
const checked = h => until(() => h.window.LoginDevice.state() !== 'checking', 'the device check to finish');

test('dynamically offers Remember Me only to the recognized account when switching Kevin and John without page refresh', async () => {
    const kevinKey = await generateNonExtractablePair();
    const kevinTicket = 'a'.repeat(64);
    const recognizeCalls = [];

    const h = createHarness({
        storedKey: kevinKey,
        fetchImpl: async (url, init) => {
            const body = JSON.parse(init.body);
            if (url.endsWith('/challenge')) {
                return { ok: true, json: async () => ({ challenge: '1'.repeat(64) }) };
            }
            recognizeCalls.push(body.identifier);
            if (body.identifier === '2026-1001') {
                return { ok: true, json: async () => ({ ticket: kevinTicket, expires_in: 300 }) };
            }
            return { ok: true, json: async () => ({ ticket: null, expires_in: 300 }) };
        },
    });

    // Initial idle state: Remember me is the default visible option, and the status box is hidden.
    assert.equal(h.window.LoginDevice.state(), 'idle');
    assert.equal(h.choice.hidden, false);
    assert.equal(h.remember.disabled, false);
    assert.equal(h.statusBox.hidden, true);

    // 1. Kevin enters his student ID on Kevin's phone -> checked quietly (no wrong option shown).
    h.identifier.value = '2026-1001';
    h.identifier.dispatchEvent({ type: 'input' });
    assert.equal(h.window.LoginDevice.state(), 'checking');
    assert.equal(h.choice.hidden, false);
    assert.equal(h.statusBox.hidden, true);

    // Wait for debounce + async RSA sign & backend recognize.
    await checked(h);
    assert.equal(h.window.LoginDevice.state(), 'personal');
    assert.equal(h.choice.hidden, false);
    assert.equal(h.remember.disabled, false);
    assert.equal(h.ticket.value, kevinTicket);
    assert.equal(h.statusBox.dataset.deviceState, 'personal');
    assert.equal(h.statusTitle.textContent, 'Personal Device — Recognized');

    // Kevin selects Remember Me.
    h.remember.checked = true;
    h.remember.dispatchEvent({ type: 'change' });
    assert.deepEqual({ ...h.window.LoginDevice.options('2026-1001') }, { device_ticket: kevinTicket, remember: true });

    // Seed stale client hints to verify account switch wipes them.
    h.fpMessage.textContent = 'Kevin passkey ready';
    h.fpMessage.style.display = 'block';
    h.passkeyAvailability.textContent = 'Kevin device';
    h.passkeyAvailability.hidden = false;

    // 2. Account switches to John's ID WITHOUT refreshing the page.
    h.identifier.value = '2026-1002';
    h.identifier.dispatchEvent({ type: 'input' });

    // Immediately revokes Kevin's Remember Me, ticket, and stale client hints while checking.
    assert.equal(h.window.LoginDevice.state(), 'checking');
    assert.equal(h.choice.hidden, false);
    assert.equal(h.remember.checked, false);
    assert.equal(h.remember.disabled, true);
    assert.equal(h.ticket.value, '');
    assert.equal(h.fpMessage.textContent, '');
    assert.equal(h.passkeyAvailability.hidden, true);

    await checked(h);
    assert.equal(h.window.LoginDevice.state(), 'temporary');
    assert.equal(h.choice.hidden, false);
    assert.equal(h.remember.disabled, true);
    assert.equal(h.statusBox.hidden, true);

    // 3. Switch back to Kevin's ID -> Personal Device & Remember me reappear automatically.
    h.identifier.value = '2026-1001';
    h.identifier.dispatchEvent({ type: 'change' });
    await checked(h);
    assert.equal(h.window.LoginDevice.state(), 'personal');
    assert.equal(h.choice.hidden, false);
    assert.equal(h.remember.disabled, false);

    // 4. Clearing identifier resets cleanly to idle (Remember me restored as default, unchecked, ticket cleared).
    h.identifier.value = '';
    h.identifier.dispatchEvent({ type: 'input' });
    assert.equal(h.window.LoginDevice.state(), 'idle');
    assert.equal(h.choice.hidden, false);
    assert.equal(h.remember.disabled, false);
    assert.equal(h.remember.checked, false);
    assert.equal(h.ticket.value, '');
    assert.equal(h.statusBox.hidden, true);
    assert.deepEqual(recognizeCalls, ['2026-1001', '2026-1002', '2026-1001']);
});

test('disregards out-of-order delayed response when student switches accounts mid-flight', async () => {
    const kevinKey = await generateNonExtractablePair();
    let releaseKevin;

    const h = createHarness({
        storedKey: kevinKey,
        fetchImpl: async (url, init) => {
            const body = JSON.parse(init.body);
            if (url.endsWith('/challenge')) {
                return { ok: true, json: async () => ({ challenge: '2'.repeat(64) }) };
            }
            if (body.identifier === '2026-1001') {
                await new Promise(resolve => { releaseKevin = resolve; });
                return { ok: true, json: async () => ({ ticket: 'b'.repeat(64), expires_in: 300 }) };
            }
            return { ok: true, json: async () => ({ ticket: null, expires_in: 300 }) };
        },
    });

    // Trigger immediate lookup for Kevin (hangs on slow network).
    h.identifier.value = '2026-1001';
    h.identifier.dispatchEvent({ type: 'change' });
    await until(() => releaseKevin, 'the lookup for Kevin to start');

    // Before Kevin's response returns, switch to John.
    h.identifier.value = '2026-1002';
    h.identifier.dispatchEvent({ type: 'change' });
    await checked(h);
    assert.equal(h.window.LoginDevice.state(), 'temporary');

    // Now Kevin's stale response finally arrives -> MUST be ignored!
    releaseKevin();
    await wait(60);
    assert.equal(h.window.LoginDevice.state(), 'temporary');
    assert.equal(h.choice.hidden, false);
    assert.equal(h.remember.disabled, true);
    assert.equal(h.ticket.value, '');
});

test('quietly disables Remember Me but keeps it in view on network error or missing WebCrypto', async () => {
    const kevinKey = await generateNonExtractablePair();

    // Case 1: Backend returns 503.
    const hErr = createHarness({
        storedKey: kevinKey,
        fetchImpl: async () => ({ ok: false, status: 503, json: async () => ({}) }),
    });
    hErr.identifier.value = '2026-1001';
    hErr.identifier.dispatchEvent({ type: 'change' });
    await checked(hErr);
    assert.equal(hErr.window.LoginDevice.state(), 'unavailable');
    assert.equal(hErr.statusBox.hidden, true);
    assert.equal(hErr.choice.hidden, false);
    assert.equal(hErr.remember.disabled, true);

    // Case 2: Non-secure browser context without WebCrypto.
    const hInsecure = createHarness({
        storedKey: null,
        secureContext: false,
        fetchImpl: async () => { throw new Error('should not fetch'); },
    });
    hInsecure.identifier.value = '2026-1001';
    hInsecure.identifier.dispatchEvent({ type: 'change' });
    await checked(hInsecure);
    assert.equal(hInsecure.window.LoginDevice.state(), 'unavailable');
    assert.equal(hInsecure.choice.hidden, false);
    assert.equal(hInsecure.remember.disabled, true);
});

test('treats browser without registered keypair as temporary and strips tampered Remember Me on submit', async () => {
    const h = createHarness({
        storedKey: null,
        fetchImpl: async () => { throw new Error('should not query server without device key'); },
    });

    h.identifier.value = '2026-1002';
    h.identifier.dispatchEvent({ type: 'change' });
    await checked(h);

    assert.equal(h.window.LoginDevice.state(), 'temporary');
    assert.equal(h.statusBox.hidden, true);
    assert.equal(h.choice.hidden, false);
    assert.equal(h.remember.disabled, true);

    // Simulate DevTools tampering: attacker enables & checks Remember Me and injects fake ticket.
    h.remember.disabled = false;
    h.remember.checked = true;
    h.ticket.disabled = false;
    h.ticket.value = 'f'.repeat(64);

    h.form.dispatchEvent({ type: 'submit' });

    assert.equal(h.remember.checked, false);
    assert.equal(h.remember.disabled, true);
    assert.equal(h.ticket.value, '');
    assert.equal(h.ticket.disabled, true);
});

test('preserves Remember me choice from default idle state for recognized owner, but clears it for borrowed account', async () => {
    const kevinKey = await generateNonExtractablePair();
    const kevinTicket = 'c'.repeat(64);
    const h = createHarness({
        storedKey: kevinKey,
        fetchImpl: async (url, init) => {
            const body = JSON.parse(init.body);
            if (url.endsWith('/challenge')) {
                return { ok: true, json: async () => ({ challenge: '3'.repeat(64) }) };
            }
            if (body.identifier === '2026-1001') {
                return { ok: true, json: async () => ({ ticket: kevinTicket, expires_in: 300 }) };
            }
            return { ok: true, json: async () => ({ ticket: null, expires_in: 300 }) };
        },
    });

    // User ticks the default Remember me box before typing Kevin's ID.
    assert.equal(h.choice.hidden, false);
    h.remember.checked = true;
    h.remember.dispatchEvent({ type: 'change' });

    h.identifier.value = '2026-1001';
    h.identifier.dispatchEvent({ type: 'change' });
    await checked(h);

    assert.equal(h.window.LoginDevice.state(), 'personal');
    assert.equal(h.choice.hidden, false);
    assert.equal(h.remember.disabled, false);
    assert.equal(h.remember.checked, true);

    // Switching to John immediately clears Remember me and switches to Temporary Session.
    h.identifier.value = '2026-1002';
    h.identifier.dispatchEvent({ type: 'change' });
    await checked(h);

    assert.equal(h.window.LoginDevice.state(), 'temporary');
    assert.equal(h.choice.hidden, false);
    assert.equal(h.remember.disabled, true);
    assert.equal(h.remember.checked, false);
});

test('typing never shows a device warning, because the page cannot know whether the account exists', async () => {
    for (const secureContext of [true, false]) {
        const h = createHarness({
            storedKey: null,
            secureContext,
            fetchImpl: async () => { throw new Error('should not query server without device key'); },
        });
        for (const typed of ['a', 'ad', 'nobody@example.test']) {
            h.identifier.value = typed;
            h.identifier.dispatchEvent({ type: 'input' });
            assert.equal(h.statusBox.hidden, true, `while checking "${typed}"`);
            await checked(h);
            assert.equal(h.statusBox.hidden, true, `after checking "${typed}"`);
        }
        h.identifier.dispatchEvent({ type: 'blur' });
        await wait(40);
        assert.equal(h.statusBox.hidden, true);
        // The session still counts as temporary, so Remember me stays off.
        assert.equal(h.remember.disabled, true);
        assert.deepEqual({ ...h.window.LoginDevice.options('nobody@example.test') }, { remember: false });
    }
});
