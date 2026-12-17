const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

const worker = fs.readFileSync(path.join(__dirname, '../../public/sw.js'), 'utf8');

class FakeRequest {
    constructor(url, opts = {}) {
        this.url = url;
        this.cache = opts.cache || 'default';
    }
}

function loadWorker({ caches, registration, clients, fetch, Response, Request = FakeRequest } = {}) {
    const listeners = new Map();
    const selfObj = {
        addEventListener: (event, listener) => listeners.set(event, listener),
        location: { origin: 'https://attendance.test' },
        registration,
        clients,
        skipWaitingCalls: 0,
        skipWaiting: () => { selfObj.skipWaitingCalls++; },
    };
    vm.runInNewContext(worker, {
        self: selfObj,
        caches,
        fetch,
        Response,
        Request,
        URL,
        setTimeout,
        clearTimeout,
    });
    return { listeners, self: selfObj };
}

test('page navigations go directly through the browser', () => {
    const { listeners } = loadWorker();
    const handleFetch = listeners.get('fetch');

    for (const page of ['/', '/home', '/teacher/classroom', '/offline', '/up']) {
        handleFetch({
            request: { method: 'GET', mode: 'navigate', url: 'https://attendance.test' + page },
            respondWith: () => assert.fail('Navigation must not get a service worker response'),
        });
    }
});

test('install does not force skipWaiting and precaches assets with cache:reload', async () => {
    const version = worker.match(/const CACHE_VERSION = '([^']+)'/)[1];
    const staticCache = 'attendance-' + version;
    const fetchedRequests = [];
    const putKeys = [];
    const postedMessages = [];

    const { listeners, self } = loadWorker({
        caches: {
            keys: async () => [],
            open: async (name) => {
                assert.equal(name, staticCache);
                return { put: async (url, res) => putKeys.push({ url, res }) };
            },
            delete: async () => assert.fail('Successful install must not delete static cache'),
        },
        fetch: async (req) => {
            fetchedRequests.push(req);
            return {
                status: 200,
                type: 'basic',
                headers: {
                    get: (k) => k.toLowerCase() === 'content-type'
                        ? (String(req.url).endsWith('.js') ? 'application/javascript' : 'text/css')
                        : null,
                },
            };
        },
        clients: {
            matchAll: async () => [{ postMessage: (msg) => postedMessages.push(msg) }],
        },
    });

    let completion;
    listeners.get('install')({ waitUntil: (p) => { completion = p; } });
    await completion;

    assert.equal(self.skipWaitingCalls, 0);
    assert.ok(fetchedRequests.length >= 6);
    assert.ok(fetchedRequests.every((r) => r instanceof FakeRequest && r.cache === 'reload'));
    assert.equal(putKeys.length, fetchedRequests.length);
    assert.equal(postedMessages.length, 1);
    assert.equal(postedMessages[0].type, 'SW_UPDATE_READY');
});

test('install rejects and rolls back fresh cache when precache receives HTML for JS', async () => {
    const version = worker.match(/const CACHE_VERSION = '([^']+)'/)[1];
    const staticCache = 'attendance-' + version;
    const deleted = [];

    const { listeners } = loadWorker({
        caches: {
            keys: async () => ['attendance-v20260101001'],
            open: async () => ({ put: async () => {} }),
            delete: async (name) => deleted.push(name),
        },
        fetch: async (req) => {
            const url = typeof req === 'string' ? req : req.url;
            return {
                status: 200,
                type: 'basic',
                headers: {
                    get: (k) => k.toLowerCase() === 'content-type'
                        ? (url.endsWith('.js') ? 'text/html; charset=utf-8' : 'text/css')
                        : null,
                },
            };
        },
    });

    let completion;
    listeners.get('install')({ waitUntil: (p) => { completion = p; } });
    await assert.rejects(completion, /Invalid precache response/);
    assert.deepEqual(deleted, [staticCache]);
});

test('upgrading removes the legacy offline page and disables navigation preload', async () => {
    const version = worker.match(/const CACHE_VERSION = '([^']+)'/)[1];
    const staticCache = 'attendance-' + version;
    const runtimeCache = 'attendance-runtime-' + version;
    const oldCache = 'attendance-v00000000000';
    const removed = [];
    const actions = [];
    const { listeners } = loadWorker({
        caches: {
            keys: async () => [staticCache, runtimeCache, oldCache, 'other-app'],
            delete: async name => removed.push(name),
            open: async name => {
                assert.equal(name, staticCache);
                return { delete: async request => removed.push(request) };
            },
        },
        registration: {
            navigationPreload: { disable: async () => actions.push('disabled preload') },
        },
        clients: { claim: async () => actions.push('claimed clients') },
    });
    let completion;
    listeners.get('activate')({ waitUntil: promise => { completion = promise; } });

    await completion;
    assert.deepEqual(removed, [oldCache, '/offline']);
    assert.deepEqual(actions, ['disabled preload', 'claimed clients']);
});

test('private authenticated routes and binary downloads bypass service worker interception', () => {
    const { listeners } = loadWorker();
    const handleFetch = listeners.get('fetch');
    const privatePaths = [
        '/excuse-attachments/42/0',
        '/admin/students',
        '/teacher/qr/10',
        '/parent/child/5',
        '/student/profile',
        '/qr/scan/token123',
        '/pwa/version',
        '/download/apk',
        '/downloads/SmartAttendance.apk',
    ];

    for (const p of privatePaths) {
        handleFetch({
            request: { method: 'GET', mode: 'cors', url: 'https://attendance.test' + p },
            respondWith: () => assert.fail(`Path ${p} must bypass service worker caching`),
        });
    }
});

test('/api/version always bypasses cache with no-store', async () => {
    const fetched = [];
    const { listeners } = loadWorker({
        fetch: async (req, opts) => {
            fetched.push({ url: req.url, cache: opts?.cache });
            return { ok: true, status: 200 };
        },
    });
    let responsePromise;
    listeners.get('fetch')({
        request: { method: 'GET', mode: 'cors', url: 'https://attendance.test/api/version' },
        respondWith: (p) => { responsePromise = p; },
    });
    await responsePromise;
    assert.deepEqual(fetched, [{ url: 'https://attendance.test/api/version', cache: 'no-store' }]);
});

test('responses marked private, no-store, or HTML under JS URL are never cached', async () => {
    const putCalls = [];
    const privateResponse = {
        ok: true,
        status: 200,
        type: 'basic',
        headers: { get: (k) => (k.toLowerCase() === 'cache-control' ? 'private, no-store' : null) },
        clone() { return this; },
    };
    const htmlScriptResponse = {
        ok: true,
        status: 200,
        type: 'basic',
        headers: { get: (k) => (k.toLowerCase() === 'content-type' ? 'text/html' : null) },
        clone() { return this; },
    };

    const { listeners } = loadWorker({
        caches: {
            match: async () => undefined,
            open: async () => ({
                put: async (req, res) => putCalls.push({ req, res }),
            }),
        },
        fetch: async (req) => (req.url.endsWith('.js') ? htmlScriptResponse : privateResponse),
        Response: globalThis.Response,
    });

    let p1;
    listeners.get('fetch')({
        request: { method: 'GET', mode: 'cors', url: 'https://attendance.test/images/private-badge.png' },
        respondWith: (p) => { p1 = p; },
    });
    assert.equal(await p1, privateResponse);

    let p2;
    listeners.get('fetch')({
        request: { method: 'GET', mode: 'cors', url: 'https://attendance.test/js/broken.js' },
        respondWith: (p) => { p2 = p; },
    });
    assert.equal(await p2, htmlScriptResponse);
    assert.equal(putCalls.length, 0);
});

test('message listener supports SKIP_WAITING and GET_VERSION', () => {
    const replies = [];
    const { listeners, self } = loadWorker();
    const handleMessage = listeners.get('message');

    handleMessage({ data: { type: 'SKIP_WAITING' } });
    assert.equal(self.skipWaitingCalls, 1);

    handleMessage({
        data: { type: 'GET_VERSION' },
        ports: [{ postMessage: (msg) => replies.push(msg) }],
    });
    assert.equal(replies.length, 1);
    assert.equal(replies[0].type, 'SW_VERSION');
    assert.ok(replies[0].version);
    assert.ok(replies[0].cacheVersion);
});

test('offline uncached static asset resolves to a valid Response instead of null', async () => {
    const { listeners } = loadWorker({
        caches: {
            match: async () => undefined,
            open: async () => ({ put: async () => {} }),
        },
        fetch: async () => { throw new Error('Network offline'); },
        Response: globalThis.Response,
    });

    let responsePromise;
    listeners.get('fetch')({
        request: { method: 'GET', mode: 'no-cors', url: 'https://attendance.test/css/missing.css' },
        respondWith: (p) => { responsePromise = p; },
    });

    const result = await responsePromise;
    assert.ok(result instanceof globalThis.Response, 'Offline fallback must be a Response object');
});

test('/face-guidance/v1/ WASM and TFLite assets cache-first into immutable bucket surviving version upgrades', async () => {
    const version = worker.match(/const CACHE_VERSION = '([^']+)'/)[1];
    const staticCache = 'attendance-' + version;
    const runtimeCache = 'attendance-runtime-' + version;
    const faceCache = 'attendance-face-guidance-v1';
    const stored = new Map();
    const removed = [];
    let fetchCalls = 0;

    const wasmResponse = {
        ok: true,
        status: 200,
        type: 'basic',
        headers: { get: (k) => (k.toLowerCase() === 'content-type' ? 'application/wasm' : null) },
        clone() { return this; },
    };
    const htmlWasmResponse = {
        ok: true,
        status: 200,
        type: 'basic',
        headers: { get: (k) => (k.toLowerCase() === 'content-type' ? 'text/html' : null) },
        clone() { return this; },
    };

    const { listeners } = loadWorker({
        caches: {
            keys: async () => [staticCache, runtimeCache, faceCache, 'attendance-v00000000000'],
            delete: async (name) => removed.push(name),
            match: async (req) => stored.get(req.url),
            open: async (name) => ({
                put: async (req, res) => stored.set(name + '::' + req.url, res) && stored.set(req.url, res),
                delete: async () => {},
            }),
        },
        fetch: async (req) => {
            fetchCalls += 1;
            return req.url.includes('broken') ? htmlWasmResponse : wasmResponse;
        },
        clients: { claim: async () => {}, matchAll: async () => [] },
        registration: {},
        Response: globalThis.Response,
    });

    const wasmReq = { method: 'GET', mode: 'cors', url: 'https://attendance.test/face-guidance/v1/vision_wasm_internal.wasm' };
    let first;
    listeners.get('fetch')({ request: wasmReq, respondWith: (p) => { first = p; } });
    assert.equal(await first, wasmResponse);
    assert.equal(fetchCalls, 1);
    assert.ok(stored.has(faceCache + '::' + wasmReq.url));

    let second;
    listeners.get('fetch')({ request: wasmReq, respondWith: (p) => { second = p; } });
    assert.equal(await second, wasmResponse);
    assert.equal(fetchCalls, 1, 'second request should be served straight from immutable face-guidance cache');

    const badReq = { method: 'GET', mode: 'cors', url: 'https://attendance.test/face-guidance/v1/broken.wasm' };
    let bad;
    listeners.get('fetch')({ request: badReq, respondWith: (p) => { bad = p; } });
    assert.equal(await bad, htmlWasmResponse);
    assert.equal(stored.has(faceCache + '::' + badReq.url), false);

    let activateDone;
    listeners.get('activate')({ waitUntil: (p) => { activateDone = p; } });
    await activateDone;
    assert.deepEqual(removed, ['attendance-v00000000000'], 'activate must preserve attendance-face-guidance-v1');

    removed.length = 0;
    listeners.get('message')({ data: { action: 'clearCache', keepCurrent: true } });
    await new Promise((r) => setTimeout(r, 0));
    assert.deepEqual(removed, ['attendance-v00000000000']);
});
