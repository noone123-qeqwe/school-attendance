'use strict';

const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

// One press fires pointerdown and then click. Buttons with their own onclick call
// togglePassword() from the click before the shared listener sees it.
function page() {
    const listeners = {};
    const input = { id: 'pw', nodeType: 1, type: 'password', value: 'secret', name: 'password', getAttribute: () => null };
    const icon = { className: '' };
    const attributes = { 'data-toggle-password': 'pw' };
    const button = {
        getAttribute: name => attributes[name] ?? null,
        setAttribute: (name, value) => { attributes[name] = value; },
        querySelector: selector => selector === 'i' ? icon : null,
        closest: () => button,
    };
    const document = {
        readyState: 'complete', activeElement: null,
        getElementById: id => id === 'pw' ? input : null,
        querySelector: () => null, querySelectorAll: () => [],
        addEventListener: (type, listener) => { (listeners[type] ??= []).push(listener); },
    };
    const window = { PointerEvent: function PointerEvent() {}, addEventListener() {} };
    vm.runInNewContext(fs.readFileSync(path.join(__dirname, '../../public/js/password-toggle.js'), 'utf8'),
        { window, document, setTimeout: () => 1, clearTimeout() {}, console, MutationObserver: class { observe() {} } });
    const fire = (type, inline) => {
        const event = { type, target: button, button: 0, stopped: false, preventDefault() {}, stopPropagation() { this.stopped = true; } };
        if (inline) window.togglePassword('pw', button, event);
        if (!event.stopped) (listeners[type] || []).forEach(listener => listener(event));
    };
    return { input, attributes, press: inline => { fire('pointerdown'); fire('click', inline); }, key: inline => fire('click', inline) };
}

for (const inline of [true, false]) {
    test(`one press shows the password and the next hides it (${inline ? 'own onclick' : 'shared listener'})`, () => {
        const { input, attributes, press } = page();
        press(inline);
        assert.equal(input.type, 'text');
        assert.equal(attributes['aria-pressed'], 'true');
        press(inline);
        assert.equal(input.type, 'password');
        assert.equal(attributes['aria-pressed'], 'false');
    });

    test(`the keyboard toggles it too (${inline ? 'own onclick' : 'shared listener'})`, () => {
        const { input, key } = page();
        key(inline);
        assert.equal(input.type, 'text');
    });
}
