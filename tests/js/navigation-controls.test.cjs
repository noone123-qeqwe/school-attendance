const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

const source = fs.readFileSync(path.resolve(__dirname, '../../public/js/navigation-controls.js'), 'utf8');
const site = 'https://school.test';

/** Opens a page and gives back where its links lead. */
function open({ at, from, back = [], previous = [] }) {
    const links = (hrefs) => hrefs.map((href) => ({ href: site + href }));
    const named = links(back);
    const anywhere = links(previous);
    const document = {
        referrer: from ? (from.startsWith('http') ? from : site + from) : '',
        addEventListener() {},
        getElementById: () => null,
        querySelectorAll: (selector) => (selector.includes('data-back-previous') ? anywhere : selector.includes('ui-back-link') ? named : []),
    };
    vm.runInNewContext(source, { document, URL, window: { location: new URL(site + at), addEventListener() {} } });
    return [...named, ...anywhere].map((link) => link.href.replace(site, ''));
}

test('back returns to the list with the filters and page that were open', () => {
    assert.deepEqual(open({ at: '/admin/student/4/edit', from: '/admin/students?search=ana&page=3', back: ['/admin/students'] }), ['/admin/students?search=ana&page=3']);
});

test('back keeps its own target when the person came from somewhere else', () => {
    for (const from of ['/admin/dashboard', '', 'https://other.test/admin/students?search=ana']) {
        assert.deepEqual(open({ at: '/admin/student/4/edit', from, back: ['/admin/students'] }), ['/admin/students'], from);
    }
});

test('back never changes to a different tab than the one it names', () => {
    assert.deepEqual(open({ at: '/x', from: '/teacher/classroom?tab=qr', back: ['/teacher/classroom?tab=students'] }), ['/teacher/classroom?tab=students']);
});

test('a page opened from anywhere returns there, but never to signing in or itself', () => {
    assert.deepEqual(open({ at: '/privacy', from: '/settings?tab=legal', previous: ['/dashboard'] }), ['/settings?tab=legal']);
    for (const from of ['/login', '/terms', '/privacy']) {
        assert.deepEqual(open({ at: '/privacy', from, previous: ['/dashboard'] }), ['/dashboard'], from);
    }
});

/** A page with one guarded form; `type` fills a field and `leave` tells whether the browser would warn. */
function guarded(fields, rejected = false) {
    const on = { document: {}, window: {} };
    const listen = (bag) => (name, run) => { (bag[name] ??= []).push(run); };
    const form = { elements: fields, isConnected: true, parentElement: { closest: () => null } };
    const target = { form, closest: () => form };
    const document = {
        referrer: '',
        addEventListener: listen(on.document),
        getElementById: (id) => (id === 'mobileBottomNav' ? null : { open: false, hasAttribute: (name) => rejected && name === 'data-rejected' }),
        querySelectorAll: (selector) => (selector.includes('data-guard-unsaved') ? [form] : []),
    };
    vm.runInNewContext(source, { document, URL, WeakMap, WeakSet, JSON, window: { location: new URL(site), addEventListener: listen(on.window) } });
    const send = (name, event) => on.document[name]?.forEach((run) => run(event));
    return {
        focus: () => send('focusin', { target }),
        type(field, change) { Object.assign(field, change); send('input', { target }); },
        submit: () => send('submit', { target: form }),
        leave() {
            let warned = false;
            on.window.beforeunload.forEach((run) => run({ preventDefault() { warned = true; } }));
            return warned;
        },
    };
}

test('leaving warns only while typing is unsaved, even in fields that have no name', () => {
    const reason = { type: 'text', id: 'correctionReasonInput', name: '', value: '' };
    const page = guarded([reason]);
    page.focus();
    assert.equal(page.leave(), false, 'nothing typed');
    page.type(reason, { value: 'Was present' });
    assert.equal(page.leave(), true, 'typed');
    page.type(reason, { value: '' });
    assert.equal(page.leave(), false, 'typing removed again');
    page.type(reason, { value: 'Was present' });
    page.submit();
    assert.equal(page.leave(), false, 'being saved');
    page.type(reason, { value: 'Was present, late' });
    assert.equal(page.leave(), true, 'typed again after saving');
});

test('ticked boxes and chosen files count as changes', () => {
    const box = { type: 'checkbox', name: 'active', value: '1', checked: false };
    const file = { type: 'file', name: 'attachment', value: '', files: [] };
    const page = guarded([box, file]);
    page.focus();
    page.type(box, { checked: true });
    assert.equal(page.leave(), true);
    page.type(box, { checked: false });
    page.type(file, { files: [{ name: 'note.pdf', size: 10 }] });
    assert.equal(page.leave(), true);
});

test('a form that came back with an error still counts as unsaved until it is sent again', () => {
    const page = guarded([{ type: 'text', name: 'code', value: 'ITE100 X' }], true);
    assert.equal(page.leave(), true);
    page.focus();
    assert.equal(page.leave(), true);
    page.submit();
    assert.equal(page.leave(), false);
});

test('a row or panel button opens its target and says so', () => {
    const listeners = [];
    const document = { referrer: '', addEventListener: (type, run) => type === 'click' && listeners.push(run), getElementById: () => null, querySelectorAll: () => [] };
    vm.runInNewContext(source, { document, URL, window: { location: new URL(`${site}/admin/students`), addEventListener() {} } });
    const classes = new Set();
    const row = { classList: { toggle: (name) => (classes.delete(name) ? false : (classes.add(name), true)) } };
    const attributes = {};
    const button = { matches: () => true, closest: () => row, setAttribute: (name, value) => { attributes[name] = value; }, getAttribute: () => null };
    const click = () => listeners.forEach((run) => run({ target: { closest: (selector) => (selector.includes('data-row-toggle') ? button : null) } }));
    click();
    assert.deepEqual([classes.has('is-open'), attributes['aria-expanded']], [true, 'true']);
    click();
    assert.deepEqual([classes.has('is-open'), attributes['aria-expanded']], [false, 'false']);
});
