const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const source = fs.readFileSync(path.join(__dirname, '../../public/js/device-usage.js'), 'utf8');
const flush = () => new Promise((resolve) => setImmediate(resolve));

// Runs the page script with a fake clock and a scripted answer for each status check.
async function open(answers) {
    let now = 1_000_000;
    const timers = new Map();
    let nextTimer = 1;
    const element = () => ({
        dataset: {}, style: {}, elements: { _token: { value: 't' }, password: { addEventListener() {} }, label: {} },
        addEventListener() {}, querySelector: element, querySelectorAll: () => [], contains: () => false,
    });
    const dialog = Object.assign(element(), { dataset: { accountId: '7', mode: 'personal', prompt: '0' } });
    const redirects = [];
    const stored = new Map([['attendance_saved_identifier', 'me']]);
    const storage = {
        removeItem: (key) => stored.delete(key), setItem: (key, value) => stored.set(key, value),
        getItem: (key) => stored.get(key) ?? null, clear() {},
    };
    const root = { style: { visibility: '' } };
    let checks = 0;
    const context = {
        AbortController, URL, console, Promise, Math, String, Object, Error, Infinity,
        Date: class extends Date { static now() { return now; } },
        document: {
            visibilityState: 'visible', documentElement: root, addEventListener() {}, querySelector: () => null,
            querySelectorAll: () => [], getElementById: (id) => (id === 'deviceUsageDialog' ? dialog : null),
        },
        localStorage: storage, sessionStorage: storage, history: { replaceState() {} },
        location: { href: 'https://school.test/excuses/create/1', replace: (url) => redirects.push(url), reload() {} },
        setTimeout(fn, delay) { timers.set(nextTimer, { fn, at: now + delay }); return nextTimer++; },
        clearTimeout: (id) => timers.delete(id),
        fetch: () => {
            const answer = answers[Math.min(checks++, answers.length - 1)];
            if (answer === 'offline') return Promise.reject(new TypeError('Failed to fetch'));
            return Promise.resolve({ ok: answer.status === 200, status: answer.status, json: async () => answer.body });
        },
    };
    context.window = { addEventListener() {}, LoginDevice: null };
    vm.runInNewContext(source, context);
    await flush(); await flush();
    return {
        redirects, stored, root, checks: () => checks,
        async advance(ms) {
            now += ms;
            for (const [id, timer] of [...timers]) if (timer.at <= now) { timers.delete(id); timer.fn(); }
            await flush(); await flush();
        },
    };
}
const ok = (seconds = 600, user = 7) => ({ status: 200, body: { user_id: user, mode: 'personal', remaining_seconds: seconds } });

for (const [name, answer] of [['server error', { status: 500 }], ['rate limit', { status: 429 }], ['lost connection', 'offline']]) {
    test(`a ${name} keeps the page and checks again`, async () => {
        const page = await open([answer, ok()]);
        assert.deepEqual(page.redirects, []);
        assert.equal(page.stored.get('attendance_saved_identifier'), 'me');
        assert.equal(page.root.style.visibility, '');
        await page.advance(15000);
        assert.equal(page.checks(), 2);
        assert.deepEqual(page.redirects, []);
    });
}

for (const [name, answer] of [['401', { status: 401 }], ['419', { status: 419 }], ['another account', ok(600, 8)]]) {
    test(`${name} still ends the session`, async () => {
        const page = await open([answer]);
        assert.deepEqual(page.redirects, ['/login']);
        assert.equal(page.stored.has('attendance_saved_identifier'), false);
    });
}

test('an unreachable server cannot keep an expired session open', async () => {
    const page = await open([ok(30), 'offline']);
    await page.advance(20000);
    assert.deepEqual(page.redirects, []);
    await page.advance(11000);
    assert.deepEqual(page.redirects, ['/login']);
});
