const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const read = (file) => fs.readFileSync(path.join(__dirname, '../..', file), 'utf8');
const css = read('public/css/motion.css');

test('every role, sign-in and registration load the shared motion last in the head', () => {
    for (const view of ['layouts/admin-shell', 'layouts/parent-shell', 'layouts/student-shell', 'layouts/teacher-shell', 'layouts/biometric-flow', 'layouts/app', 'auth/login', 'auth/register']) {
        assert.match(read(`resources/views/${view}.blade.php`), /@include\('partials\.motion-assets'\)\r?\n<\/head>/, view);
    }
});

test('reduced motion turns off every movement size', () => {
    const reduced = css.slice(css.indexOf('prefers-reduced-motion: reduce'));
    for (const size of ['press', 'icon', 'menu', 'card']) assert.match(reduced, new RegExp(`--mo-${size}-size: 1;`));
    assert.match(reduced, /--mo-rise: 0px;/);
});

test('leaving is quicker than arriving, and closed menus cannot be clicked', () => {
    const ms = (name) => Number(css.match(new RegExp(`--mo-${name}: (\\d+)ms`))[1]);
    assert.ok(ms('out') < ms('in'));
    assert.ok(ms('in') <= 200);
    assert.match(css, /-dropdown\):not\(\.open\) \{[^}]*pointer-events: none;/);
});

test('messages leave through the shared style in every role', () => {
    for (const role of ['admin', 'parent', 'student', 'teacher']) {
        assert.match(read(`public/js/${role}-frontend.js`), /toast\.classList\.add\('is-leaving'\)/, role);
    }
});

/* ── What motion.js does, with a small stand-in for the page ── */
const vm = require('node:vm');

class El {
    constructor(tag = 'button', text = '') {
        Object.assign(this, { tagName: tag.toUpperCase(), childNodes: text ? [text] : [], attrs: {}, dataset: {}, style: {}, listeners: {}, moves: [], offsetWidth: 90, offsetHeight: 40, scrollWidth: 90, clientWidth: 90, parent: null });
        const names = this.names = new Set();
        this.classList = { add: (...n) => n.forEach((x) => names.add(x)), remove: (...n) => n.forEach((x) => names.delete(x)), contains: (n) => names.has(n), toggle: (n, on) => (on ? names.add(n) : names.delete(n)) };
    }
    set className(value) { this.names.clear(); value.split(' ').filter(Boolean).forEach((n) => this.names.add(n)); }
    get className() { return [...this.names].join(' '); }
    get textContent() { return this.childNodes.map((n) => (typeof n === 'string' ? n.replace(/<[^>]*>/g, '') : n.textContent)).join(''); }
    set textContent(value) { this.childNodes = [value]; }
    get innerText() { return this.textContent; }
    get html() { return this.childNodes.map((n) => (typeof n === 'string' ? n : n.html)).join(''); }
    set innerHTML(value) { this.childNodes = [value]; }
    append(...nodes) { this.childNodes.push(...nodes); }
    replaceChildren(...nodes) { this.childNodes = nodes; }
    setAttribute(k, v) { this.attrs[k] = v; }
    getAttribute(k) { return this.attrs[k] ?? null; }
    removeAttribute(k) { delete this.attrs[k]; }
    hasAttribute(k) { return k in this.attrs; }
    addEventListener(name, run) { (this.listeners[name] ??= []).push(run); }
    fire(name, event = {}) { const e = { type: name, target: this, defaultPrevented: false, preventDefault() { this.defaultPrevented = true; }, stopImmediatePropagation() { this.stopped = true; }, ...event }; (this.listeners[name] || []).forEach((run) => run(e)); return e; }
    closest(selector) { return selector.split(',').some((s) => (s.trim().startsWith('.') ? this.names.has(s.trim().slice(1)) : s.trim().toUpperCase() === this.tagName)) ? this : null; }
    querySelector() { return null; }
    querySelectorAll() { return []; }
    getClientRects() { return [1]; }
    getBoundingClientRect() { return { left: 0, top: 0, bottom: 40, width: 90, height: 40 }; }
    animate(frames) { this.moves.push(frames); return { finished: Promise.resolve() }; }
}
class Form extends El {
    constructor(method) { super('form'); this.method = method; this.target = ''; }
}

function page({ reduced = false, clipboard = async () => {}, ...more } = {}) {
    const messages = [], timers = [];
    const window = Object.assign(new El('window'), { matchMedia: () => ({ matches: reduced }), showToast: (message, tone) => messages.push([tone, message]) });
    const document = Object.assign(new El('document'), { createElement: (tag) => new El(tag), body: new El('body'), documentElement: new El('html'), getElementById: () => null, execCommand: () => false, forms: [] });
    const context = { window, document, navigator: { clipboard: { writeText: clipboard } }, HTMLFormElement: Form, Element: El, setTimeout: (run, ms) => { timers.push([ms, run]); return timers.length; }, clearTimeout() {}, getComputedStyle: () => ({}), MutationObserver: class { observe() {} }, innerHeight: 800, console, ...more };
    vm.runInNewContext(read('public/js/motion.js'), context);
    return { window, document, messages, Motion: window.Motion, wait: (limit) => timers.splice(0).forEach(([ms, run]) => { if (ms <= limit) run(); else timers.push([ms, run]); }) };
}

test('a save shows progress at once, and the check only after the server said yes', async () => {
    const { Motion, wait } = page(), button = new El('button', 'Save changes');
    let answer;
    const saving = Motion.save(button, () => new Promise((resolve) => { answer = resolve; }));
    assert.equal(button.textContent, 'Saving…');
    assert.equal(button.getAttribute('aria-busy'), 'true');
    assert.ok(!button.html.includes('mo-check'), 'no check while waiting');
    assert.equal(button.moves.length, 0);

    answer('ok');
    assert.equal(await saving, 'ok');
    assert.match(button.html, /mo-check/);
    assert.equal(button.textContent, 'Saved');
    assert.equal(button.moves.length, 1, 'it pulses once');
    wait(1400);
    assert.equal(button.textContent, 'Save changes');
});

test('a refused save never shows success and the button works again', async () => {
    const { Motion } = page(), button = new El('button', 'Save changes');
    const seen = [];
    const add = button.classList.add;
    button.classList.add = (...names) => { seen.push(...names); add(...names); };
    await assert.rejects(Motion.save(button, async () => { throw new Error('No'); }), /No/);
    assert.ok(!seen.includes('mo-done'));
    assert.equal(button.moves.length, 0);
    assert.equal(button.textContent, 'Save changes');
    assert.equal(button.getAttribute('aria-busy'), null);
    assert.equal(button.getAttribute('aria-disabled'), null);
});

test('a second press while saving does nothing', () => {
    const { Motion, window } = page(), button = new El('button', 'Approve');
    assert.equal(Motion.busy(button), true);
    assert.equal(Motion.busy(button), false);
    const press = window.fire('click', { target: button });
    assert.ok(press.defaultPrevented && press.stopped);
    Motion.idle(button);
    assert.ok(!window.fire('click', { target: button }).defaultPrevented);
});

test('a form that loads a new page is sent once and says so', () => {
    const { window, wait } = page(), button = new El('button', 'Submit request'), form = new Form('post');
    assert.ok(!window.fire('submit', { target: form, submitter: button }).defaultPrevented);
    wait(0);
    assert.equal(button.textContent, 'Sending…');
    assert.ok(window.fire('submit', { target: form, submitter: button }).defaultPrevented, 'the second one is stopped');

    // A form its own script already handled is left alone.
    const other = new El('button', 'Save'), own = new Form('post');
    window.fire('submit', { target: own, submitter: other, defaultPrevented: true });
    wait(0);
    assert.equal(other.textContent, 'Save');
});

test('copying shows the check only when it worked', async () => {
    const good = page(), button = new El('button', 'Copy');
    assert.equal(await good.Motion.copy('123', button, { done: 'Code copied.' }), true);
    assert.match(button.html, /mo-check/);
    assert.deepEqual(good.messages, [['success', 'Code copied.']]);

    const bad = page({ clipboard: async () => { throw new Error('blocked'); } }), other = new El('button', 'Copy');
    bad.document.createElement = (tag) => Object.assign(new El(tag), { select() {}, remove() {} });
    assert.equal(await bad.Motion.copy('123', other), false);
    assert.equal(other.textContent, 'Copy');
    assert.equal(bad.messages[0][0], 'error');
});

test('with reduced motion nothing pulses, crossfades or grows, and everything still works', async () => {
    let views = 0;
    const { Motion, document } = page({ reduced: true }), button = new El('button', 'Save');
    document.startViewTransition = () => { views += 1; };
    await Motion.save(button, async () => {});
    assert.equal(button.moves.length, 0);
    let opened = 0, swapped = 0;
    Motion.grow(new El('div'), new El('div'), () => { opened += 1; });
    Motion.swapIcon(button, () => { swapped += 1; });
    assert.deepEqual([opened, swapped, views], [1, 1, 0]);
    const reduced = css.slice(css.lastIndexOf('prefers-reduced-motion: reduce'));
    for (const name of ['.mo-check path', '.sf-att-bar', '.mo-spring', 'details.more', '.mo-spin']) assert.ok(reduced.includes(name), name);
});

test('a card still opens where the browser cannot grow it', () => {
    const { Motion } = page();
    let opened = 0;
    Motion.grow(new El('div'), new El('div'), () => { opened += 1; });
    Motion.grow(null, null, () => { opened += 1; });
    assert.equal(opened, 2);
});

test('a sheet follows the finger down and gives less and less upward', () => {
    const { Motion, wait } = page(), sheet = new El('div');
    let closed = 0;
    Object.assign(sheet, { scrollHeight: 100, clientHeight: 100 });
    sheet.closest = () => null;
    Motion.sheet(sheet, { close: () => { closed += 1; } });
    const drag = (from, to) => {
        sheet.fire('touchstart', { touches: [{ clientY: from }] });
        sheet.fire('touchmove', { touches: [{ clientY: to }] });
        return parseFloat(sheet.style.translate.split(' ')[1]);
    };
    const near = -drag(400, 300);
    sheet.fire('touchend');
    const far = -drag(400, 0);
    sheet.fire('touchend');
    assert.ok(near > 0 && near < 60 && far > near && far < 48, `${near} ${far}`);
    assert.equal(sheet.style.translate, '', 'it springs back');
    assert.equal(closed, 0);
    assert.equal(drag(100, 160), 60);
    sheet.fire('touchend');
    assert.equal(closed, 0);
    drag(100, 200);
    sheet.fire('touchend');
    assert.equal(closed, 1);
    wait(400);
    assert.equal(sheet.style.translate, '');
});

test('a message waits for the next page, and shows once', () => {
    const store = {}, sessionStorage = { getItem: (k) => store[k] ?? null, setItem: (k, v) => { store[k] = v; }, removeItem: (k) => { delete store[k]; } };
    let loads = 0;
    const first = page({ sessionStorage, location: { reload: () => { loads += 1; } } });
    first.Motion.reload('Excuse declined.');
    assert.equal(loads, 1);
    assert.equal(first.messages.length, 0);
    for (const expected of [1, 0]) {
        const next = page({ sessionStorage });
        next.document.fire('DOMContentLoaded');
        assert.equal(next.messages.length, expected);
    }
});

test('parents see alerts as read at once, and unread again when the server refuses', async () => {
    const source = read('public/js/parent-frontend.js');
    const part = source.slice(source.indexOf('    // Shows alerts as read at once'), source.indexOf('    /* ── 6. Linear Command Palette'));
    const run = async (ok) => {
        const card = Object.assign(new El('article'), { dataset: { parentAlertUnread: 'true' } }), mark = Object.assign(new El('span', 'New'), { hidden: false });
        card.querySelectorAll = () => [mark];
        const badge = Object.assign(new El('span', '1'), { hidden: false, children: [] }), messages = [];
        const document = { body: { dataset: { notifReadUrl: '/read' } }, getElementById: () => null, querySelector: () => null, querySelectorAll: (q) => (q.includes('alert-unread') ? [card] : q.includes('unread-count') ? [badge] : []) };
        const window = { showToast: (message, tone) => messages.push(tone), refreshNotificationBell() {} };
        let answer, sent = 0;
        vm.runInNewContext(part, { window, document, unreadTotal: () => 1, syncUnreadBadges: (n) => { badge.hidden = n === 0; badge.textContent = String(n); }, fetch: () => { sent += 1; return new Promise((resolve) => { answer = resolve; }); } });
        const done = window.markAllRead();
        window.markAllRead();
        const during = [card.dataset.parentAlertUnread, mark.hidden, badge.hidden];
        answer({ ok, status: ok ? 200 : 500, json: async () => ({ success: ok }) });
        await done;
        return { sent, messages, during, after: [card.dataset.parentAlertUnread, mark.hidden, badge.hidden, badge.textContent] };
    };
    assert.deepEqual(await run(false), { sent: 1, messages: ['error'], during: ['false', true, true], after: ['true', false, false, '1'] });
    assert.deepEqual(await run(true), { sent: 1, messages: ['success'], during: ['false', true, true], after: ['false', true, true, '0'] });
});

test('every kind of dialog uses the shared movement, and closing ones cannot be clicked', () => {
    for (const name of ['.sf-modal-backdrop', '.saas-modal-backdrop', '.custom-modal-overlay', '.ds-modal', '.sch-modal-backdrop', '.hcal-modal-overlay', '.lam-modal-backdrop', '.modal.fade']) assert.ok(css.includes(name), name);
    assert.match(css, /lam-modal-backdrop\[hidden\] \{\s*opacity: 0;\s*pointer-events: none;/);
    // The page behind only dims: it is never scaled or moved.
    assert.doesNotMatch(css, /(#mainContent|\.(sf|tf|pf|af)-(main|content|shell))[^{]*\{[^}]*(scale|translate|transform)/);
});

test('things pressed again and again do not animate', () => {
    assert.match(css, /cmd-palette-item[^{]*\{ transition: none !important; \}/);
    assert.match(css, /\.tab-pane\)\.active \{ animation: none; \}/);
    for (const file of ['public/js/settings-page.js', 'public/js/teacher-settings.js']) assert.doesNotMatch(read(file).replace(/\/\/.*/g, ''), /scrollIntoView\(\{ behavior: 'smooth', (inline|block: 'nearest')/, file);
});

test('decisions that change attendance wait for the server', () => {
    const excuses = read('resources/views/teacher/partials/excuse-reviews-tab.blade.php');
    const approve = excuses.slice(excuses.indexOf("getElementById('approveExcuseForm')?.addEventListener"));
    assert.ok(approve.indexOf('Motion.busy') < approve.indexOf('await fetch'));
    assert.ok(approve.indexOf('await parseExcuseJson') < approve.indexOf('markRowApprovedUi'));
    assert.doesNotMatch(read('public/js/motion.js'), /disabled = true/, 'a waiting button keeps its look and focus');
});

test('report pages show three everyday reports first, and the menu holds the others', () => {
    for (const file of ['teacher/reports', 'admin/reports/index']) {
        const view = read(`resources/views/${file}.blade.php`);
        assert.match(view, /->slice\(3\)->except\(\$type\)/, file);
        assert.match(view, /<x-action-menu text="More reports">\s*@foreach\(\$moreReports/, file);
    }
});
