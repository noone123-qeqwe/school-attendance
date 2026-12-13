const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

const worker = fs.readFileSync(path.join(__dirname, '../../public/sw.js'), 'utf8');

function loadWorker({ caches, registration, clients, fetch, Response } = {}) {
    const listeners = new Map();
    vm.runInNewContext(worker, {
        self: {
            addEventListener: (event, listener) => listeners.set(event, listener),
            location: { origin: 'https://attendance.test' },
            registration,
            clients,
        },
        caches,
        fetch,
        Response,
        URL,
    });
    return listeners;
}

test('page navigations go directly through the browser', () => {
    const handleFetch = loadWorker().get('fetch');

    for (const page of ['/', '/home', '/teacher/classroom', '/offline', '/up']) {
        handleFetch({
            request: { method: 'GET', mode: 'navigate', url: 'https://attendance.test' + page },
            respondWith: () => assert.fail('Navigation must not get a service worker response'),
        });
    }
});

test('upgrading removes the legacy offline page and disables navigation preload', async () => {
    const version = worker.match(/const CACHE_VERSION = '([^']+)'/)[1];
    const staticCache = 'attendance-' + version;
    const runtimeCache = 'attendance-runtime-' + version;
    const oldCache = 'attendance-v00000000000';
    const removed = [];
    const actions = [];
    const listeners = loadWorker({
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

test('private authenticated routes and excuse attachments bypass service worker interception', () => {
    const handleFetch = loadWorker().get('fetch');
    const privatePaths = [
        '/excuse-attachments/42/0',
        '/admin/students',
        '/teacher/qr/10',
        '/parent/child/5',
        '/student/profile',
        '/qr/scan/token123',
        '/pwa/version',
    ];

    for (const p of privatePaths) {
        handleFetch({
            request: { method: 'GET', mode: 'cors', url: 'https://attendance.test' + p },
            respondWith: () => assert.fail(`Private path ${p} must bypass service worker caching`),
        });
    }
});

test('responses marked private or no-store are never written to runtime cache', async () => {
    const putCalls = [];
    const privateResponse = {
        ok: true,
        type: 'basic',
        headers: { get: (k) => (k.toLowerCase() === 'cache-control' ? 'private, no-store' : null) },
        clone() { return this; },
    };
    const listeners = loadWorker({
        caches: {
            match: async () => undefined,
            open: async () => ({
                put: async (req, res) => putCalls.push({ req, res }),
            }),
        },
        fetch: async () => privateResponse,
        Response: globalThis.Response,
    });

    let responsePromise;
    listeners.get('fetch')({
        request: { method: 'GET', mode: 'cors', url: 'https://attendance.test/images/private-badge.png' },
        respondWith: (p) => { responsePromise = p; },
    });

    const result = await responsePromise;
    assert.equal(result, privateResponse);
    assert.equal(putCalls.length, 0);
});

test('offline uncached static asset resolves to a valid Response instead of null', async () => {
    const listeners = loadWorker({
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
