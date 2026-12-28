const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const source = fs.readFileSync(path.join(__dirname, '../../public/js/device-usage.js'), 'utf8');
const flush = async () => { for (let i = 0; i < 6; i++) await new Promise((resolve) => setImmediate(resolve)); };

function element(extra = {}) {
    const handlers = {};
    return Object.assign({
        dataset: {}, style: {}, hidden: false, disabled: false, textContent: '', value: '',
        addEventListener: (name, fn) => { handlers[name] = fn; },
        fire: (name, event = {}) => handlers[name]?.({ preventDefault() {}, target: { closest: () => null }, ...event }),
        focus() { handlers.focus?.(); }, append() {}, setAttribute() {},
    }, extra);
}

// The dialog with a phone that is not authorized yet. `answer` decides how the server replies to Authorize.
async function open({ answer, proof }) {
    let now = 1_000_000;
    let reloads = 0;
    const calls = { proofs: 0, sent: [] };
    const submit = element();
    const extras = { '[type=submit]': submit, '[data-name]': element(), '[data-confirm]': element() };
    const form = element({
        hidden: true, action: '/device-usage', reset() {}, querySelector: (s) => extras[s],
        elements: { _token: { value: 't' }, password: element(), label: element({ value: 'My phone' }) },
    });
    const parts = { form, '[data-device-list]': element(), '[data-device-error]': element({ hidden: true }),
        '[data-authorize]': element({ hidden: true }), '[data-close]': element() };
    const dialog = element({
        open: false, showModal() { this.open = true; }, close() {}, querySelector: (s) => parts[s],
        dataset: { accountId: '7', mode: 'temporary', prompt: '1', list: '/device-usage/devices', challenge: '/c' },
    });
    let sendList;
    const list = new Promise((resolve) => { sendList = resolve; });
    const context = {
        AbortController, URL, console,
        Date: class extends Date { static now() { return now; } },
        document: { visibilityState: 'visible', documentElement: { style: {} }, addEventListener() {}, querySelector: () => null,
            querySelectorAll: () => [], createElement: () => element(), getElementById: (id) => (id === 'deviceUsageDialog' ? dialog : null) },
        localStorage: { getItem: () => null, setItem() {}, removeItem() {} }, sessionStorage: { getItem: () => null, setItem() {}, removeItem() {} },
        history: { replaceState() {} }, location: { href: 'https://school.test/settings', replace() {}, reload() { reloads++; } },
        setTimeout: () => 1, clearTimeout() {},
        fetch: async (url, options = {}) => {
            if (url === '/device-usage/devices') { await list; return { ok: true, status: 200, json: async () => ({ current: null, devices: [] }) }; }
            if (options.method === 'POST' && url === '/device-usage') { calls.sent.push(JSON.parse(options.body)); return answer(); }
            return { ok: true, status: 200, json: async () => ({ user_id: 7, mode: 'temporary', remaining_seconds: 600 }) };
        },
        window: { addEventListener() {}, LoginDevice: { proof: async () => { calls.proofs++; return proof ? proof(calls.proofs) : { challenge: 'c' + calls.proofs }; } } },
    };
    vm.runInNewContext(source, context);
    await flush();
    return {
        calls, submit, form, authorize: parts['[data-authorize]'], error: parts['[data-device-error]'], sendList,
        reloads: () => reloads, wait: (ms) => { now += ms; },
        async start() { parts['[data-authorize]'].fire('click'); form.elements.password.focus(); await flush(); },
        async submitForm() { form.elements.password.value = 'pw'; const done = form.fire('submit'); await flush(); return done; },
    };
}
const reply = (status, body = {}) => async () => ({ ok: status === 200, status, json: async () => body });

test('Authorize is offered before the device list has loaded and stays hidden behind the form', async () => {
    const page = await open({ answer: reply(200) });
    assert.equal(page.authorize.hidden, false);
    await page.start();
    page.sendList();
    await flush();
    assert.equal(page.authorize.hidden, true);
    assert.equal(page.form.hidden, false);
});

test('the device part is ready before Authorize is pressed and is used once', async () => {
    const page = await open({ answer: reply(200) });
    await page.start();
    assert.equal(page.calls.proofs, 1);
    await page.submitForm();
    assert.equal(page.calls.proofs, 1);
    assert.deepEqual(page.calls.sent, [{ password: 'pw', label: 'My phone', challenge: 'c1' }]);
});

test('after success the button stays busy until the page reloads', async () => {
    const page = await open({ answer: reply(200) });
    await page.start();
    await page.submitForm();
    assert.equal(page.reloads(), 1);
    assert.equal(page.submit.disabled, true);
    assert.equal(page.submit.textContent, 'Authorized. Reloading…');
});

test('a wrong password frees the button and the next try uses a new challenge', async () => {
    const page = await open({ answer: reply(422, { message: 'The password is incorrect.' }) });
    await page.start();
    await page.submitForm();
    assert.equal(page.submit.disabled, false);
    assert.equal(page.submit.textContent, 'Authorize device');
    assert.equal(page.error.textContent, 'The password is incorrect.');
    await page.submitForm();
    assert.equal(page.calls.sent[1].challenge, 'c2');
});

test('an old or failed early part is replaced when Authorize is pressed', async () => {
    const slow = await open({ answer: reply(200) });
    await slow.start();
    slow.wait(61000);
    await slow.submitForm();
    assert.equal(slow.calls.sent[0].challenge, 'c2');

    const failed = await open({ answer: reply(200), proof: (n) => (n === 1 ? Promise.reject(new Error('offline')) : { challenge: 'c' + n }) });
    await failed.start();
    await failed.submitForm();
    assert.equal(failed.calls.sent[0].challenge, 'c2');
});
