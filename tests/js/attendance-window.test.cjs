const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const source = fs.readFileSync(path.join(__dirname, '../../public/js/attendance-window.js'), 'utf8');

function element(dataset) {
    const attributes = {};
    return {
        dataset, attributes, textContent: '', classes: new Set(),
        setAttribute: (name, value) => { attributes[name] = value; },
        removeAttribute: (name) => { delete attributes[name]; },
        classList: { toggle() {}, add() {}, remove() {} },
    };
}

/** A page with one button and one reason line, a clock that only moves when told, and a server answer. */
function page(state, answers = []) {
    const button = element({ aw: 'CS101', awHref: '/scan' });
    const anyButton = element({ aw: '*', awHref: '/scan' });
    const reason = element({ awReason: 'CS101' });
    const listeners = {};
    const env = { now: 0, wall: 1e12, timers: [], requests: 0 };
    const document = {
        hidden: false,
        getElementById: (id) => (id === 'attendanceWindowData' ? { textContent: JSON.stringify(state), dataset: { url: '/x' } } : null),
        querySelectorAll: (query) => (query === '[data-aw]' ? [button, anyButton] : [reason]),
        addEventListener: (type, fn) => { (listeners[type] ??= []).push(fn); },
        dispatchEvent() {},
    };
    const window = { addEventListener: (type, fn) => { (listeners[type] ??= []).push(fn); } };
    vm.runInNewContext(source, {
        document, window, JSON, Math, Object, String,
        performance: { now: () => env.now },
        Date: class extends Date { static now() { return env.wall; } },
        CustomEvent: class { constructor(type, options) { this.type = type; this.detail = options.detail; } },
        setTimeout: (fn, ms) => { env.timers.push({ fn, ms }); return env.timers.length; },
        clearTimeout() {},
        fetch: async () => {
            env.requests++;
            const answer = answers.shift();
            if (!answer) throw new Error('offline');
            return { ok: true, json: async () => answer };
        },
    });
    return { button, anyButton, reason, env, api: window.AttendanceWindow };
}

const subject = (open, changes_in, message) => ({ code: 'CS101', open, changes_in, message, status: open ? 'open' : 'not_yet' });
const state = (open, changes_in, message) => ({ open, changes_in, message, subjects: { CS101: subject(open, changes_in, message) } });

test('a closed class has no address and says why', () => {
    const { button, reason } = page(state(false, 60, 'Attendance opens at 8:00 AM.'));
    assert.equal(button.attributes.href, undefined);
    assert.equal(button.attributes['aria-disabled'], 'true');
    assert.equal(button.attributes.title, 'Attendance opens at 8:00 AM.');
    assert.equal(reason.textContent, 'Attendance opens at 8:00 AM.');
});

test('the button turns on when the server says the class has begun', async () => {
    const { button, env, api } = page(state(false, 60, 'Later'), [state(true, 7200, 'Open until 10:00 AM.')]);
    assert.ok(env.timers.at(-1).ms >= 60000 && env.timers.at(-1).ms < 61000);
    await api.refresh();
    assert.equal(button.attributes.href, '/scan');
    assert.equal(button.attributes['aria-disabled'], undefined);
});

test('changing the clock of the device changes nothing', () => {
    const { button, env, api } = page(state(false, 60, 'Later'));
    env.wall += 86400000;
    api.apply();
    assert.equal(button.attributes.href, undefined);

    const open = page(state(true, 60, 'Open'));
    open.env.wall -= 86400000;
    open.api.apply();
    assert.equal(open.button.attributes.href, '/scan');
});

test('without internet a class closes on time and never opens by itself', async () => {
    const open = page(state(true, 60, 'Open'));
    open.env.now = 61000;
    await open.api.refresh();
    assert.equal(open.button.attributes.href, undefined);
    assert.equal(open.anyButton.attributes.href, undefined);
    assert.equal(open.reason.textContent, 'The attendance period has ended.');
    // One question a minute, not one a second, while there is no answer.
    assert.equal(open.env.timers.at(-1).ms, 60000);

    const closed = page(state(false, 60, 'Later'));
    closed.env.now = 61000;
    await closed.api.refresh();
    assert.equal(closed.button.attributes.href, undefined);
});
