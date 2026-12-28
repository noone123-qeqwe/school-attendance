const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const source = fs.readFileSync(path.join(__dirname, '../../public/js/settings-page.js'), 'utf8');
const flush = async () => { for (let i = 0; i < 6; i++) await new Promise((resolve) => setImmediate(resolve)); };

// Runs one "attendance phone" handler from the settings page with two taps close together.
function setup(name, buttonId) {
    const start = source.indexOf(`window.${name} = async function`);
    const code = source.slice(start).split(/\r?\n\};/)[0] + '\n};';
    const button = { id: buttonId, innerHTML: 'Normal text', disabled: false };
    const timers = [];
    const toasts = [];
    const requests = [];
    let allow;
    const allowed = new Promise((resolve) => { allow = resolve; });
    const window = { requestBiometricAuthorization: () => allowed, getOrCreateDeviceKey: () => 'k', deviceBindingExists: true };
    const context = vm.createContext({
        window, console: { error() {} }, AbortController, JSON,
        document: {
            querySelector: (s) => (s.includes('device-usage-mode') ? { content: 'personal' } : { getAttribute: () => 't' }),
            querySelectorAll: (s) => (s.includes(buttonId) ? [button] : []), getElementById: () => null,
        },
        localStorage: { getItem: () => '' , setItem() {}, removeItem() {} },
        requestConfirmation: async () => true, requestMaskedPassword: async () => 'pw',
        updateDeviceBindingUI() {}, showToast: (message, type) => toasts.push([type, message]),
        setTimeout: (fn, ms) => { timers.push({ fn, ms }); return timers.length; }, clearTimeout() {},
        fetch: (url, options) => new Promise((resolve, reject) => {
            requests.push({ resolve });
            options.signal?.addEventListener('abort', () => reject(Object.assign(new Error('aborted'), { name: 'AbortError' })));
        }),
    });
    vm.runInContext(code, context);
    return { run: () => window[name](), button, timers, toasts, requests, allow: () => allow('token') };
}

for (const [name, id] of [['handleBindCurrentDevice', 'tabDeviceBindBtn'], ['handleUnbindDevice', 'tabDeviceUnbindBtn']]) {
    test(`${name}: a double tap sends one request and the button returns to normal`, async () => {
        const page = setup(name, id);
        const taps = [page.run(), page.run()];
        await flush();
        page.allow();
        await flush();
        assert.equal(page.requests.length, 1);
        assert.notEqual(page.button.innerHTML, 'Normal text');
        page.requests[0].resolve({ ok: true, json: async () => ({ success: true }) });
        await Promise.all(taps);
        assert.equal(page.button.innerHTML, 'Normal text');
        assert.equal(page.button.disabled, false);

        page.run();
        await flush();
        assert.equal(page.requests.length, 2);
    });

    test(`${name}: an answer that never comes ends the wait`, async () => {
        const page = setup(name, id);
        const tap = page.run();
        page.allow();
        await flush();
        assert.equal(page.timers.length, 1);
        page.timers[0].fn();
        await tap;
        assert.equal(page.button.innerHTML, 'Normal text');
        assert.equal(page.toasts[0][0], 'error');
    });
}
