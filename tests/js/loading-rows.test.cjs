const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

const root = path.resolve(__dirname, '../..');
const source = fs.readFileSync(path.join(root, 'public/js/loading-rows.js'), 'utf8');

function element() {
    const classes = new Set();
    return {
        children: [], attributes: {}, className: '', textContent: '', innerHTML: '',
        classList: { add: (c) => classes.add(c), remove: (c) => classes.delete(c), contains: (c) => classes.has(c) },
        setAttribute(name, value) { this.attributes[name] = value; },
        append(...nodes) { this.children.push(...nodes); },
        replaceChildren(...nodes) { this.children = nodes; this.changed?.(); },
        querySelector() { return this.children.find((node) => node.className.startsWith('loading-rows')) || null; },
    };
}

function setup() {
    let now = 0;
    const timers = [];
    const window = {};
    vm.runInNewContext(source, {
        window, WeakSet,
        performance: { now: () => now },
        setTimeout: (run) => timers.push(run),
        document: { createElement: element, addEventListener() {}, querySelectorAll: () => [] },
        MutationObserver: class {
            constructor(run) { this.run = run; }
            observe(target) { this.target = target; target.changed = this.run; }
            disconnect() { this.target.changed = null; }
        },
    });
    return { show: window.LoadingRows.show, wait: (ms) => { now += ms; }, runTimers: () => timers.splice(0).forEach((run) => run()) };
}

test('screen readers hear the message once and never the empty rows', () => {
    const { show } = setup();
    const list = element();
    show(list, 'Loading alerts…', 'notice', 2);
    const [box] = list.children;
    assert.equal(box.attributes.role, 'status');
    assert.equal(box.children[0].textContent, 'Loading alerts…');
    assert.deepEqual(box.children.slice(1).map((row) => row.attributes['aria-hidden']), ['true', 'true']);
});

test('real content fades in once, and later refreshes do not fade', () => {
    const { show, wait, runTimers } = setup();
    const list = element();
    show(list, 'Loading', 'event');
    wait(600);
    list.replaceChildren(element());
    assert.equal(list.classList.contains('loading-settled'), true);
    runTimers();
    assert.equal(list.classList.contains('loading-settled'), false);
    list.replaceChildren(element());
    assert.equal(list.classList.contains('loading-settled'), false);
});

test('a fast answer appears at once, with no fade', () => {
    const { show, wait } = setup();
    const list = element();
    show(list, 'Loading', 'event');
    wait(90);
    list.replaceChildren(element());
    assert.equal(list.classList.contains('loading-settled'), false);
});

test('asking twice keeps the same rows, and a missing list is ignored', () => {
    const { show } = setup();
    const list = element();
    show(list, 'Loading', 'event');
    const [box] = list.children;
    show(list, 'Loading again', 'event');
    assert.equal(list.children[0], box);
    assert.doesNotThrow(() => show(null, 'Loading', 'event'));
});
