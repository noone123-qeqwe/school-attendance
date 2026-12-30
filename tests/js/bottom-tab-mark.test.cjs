const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

const source = fs.readFileSync(path.resolve(__dirname, '../../public/js/navigation-controls.js'), 'utf8');

/** A bottom menu with two tabs, the first one open. The page has no form, which must not matter. */
function menu() {
    const tab = (...names) => {
        const list = new Set(names);
        return { classList: { add: (n) => list.add(n), remove: (n) => list.delete(n) }, has: (n) => list.has(n) };
    };
    const tabs = [tab('active'), tab()];
    const on = {}, onWindow = {};
    const nav = {
        addEventListener: (name, run) => { on[name] = run; },
        querySelector: () => tabs.find((t) => t.has('active')) ?? null,
        querySelectorAll: () => tabs.filter((t) => t.has('active')),
    };
    vm.runInNewContext(source, {
        URL,
        document: { referrer: '', addEventListener() {}, getElementById: (id) => (id === 'mobileBottomNav' ? nav : null), querySelectorAll: () => [] },
        window: { location: new URL('https://school.test/home'), addEventListener: (name, run) => { (onWindow[name] ??= []).push(run); } },
    });
    return {
        tap: (index, more = {}) => on.click({ button: 0, target: { closest: () => tabs[index] }, ...more }),
        comeBack: () => onWindow.pageshow.forEach((run) => run({})),
        open: () => tabs.map((t) => t.has('active')),
    };
}

test('the tapped tab is marked before the page arrives, and the old one is marked again after going back', () => {
    const page = menu();
    page.tap(1);
    assert.deepEqual(page.open(), [false, true]);
    page.comeBack();
    assert.deepEqual(page.open(), [true, false]);
});

test('opening a tab in a new window, or a stopped tap, changes nothing', () => {
    const page = menu();
    page.tap(1, { ctrlKey: true });
    page.tap(1, { defaultPrevented: true });
    assert.deepEqual(page.open(), [true, false]);
});
