'use strict';

const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

function makeClassList(initial = []) {
    const set = new Set(initial);
    return {
        add: (...cls) => cls.forEach((c) => set.add(c)),
        remove: (...cls) => cls.forEach((c) => set.delete(c)),
        contains: (c) => set.has(c),
        toggle: (c, force) => {
            if (typeof force === 'boolean') {
                if (force) set.add(c); else set.delete(c);
                return force;
            }
            if (set.has(c)) { set.delete(c); return false; }
            set.add(c); return true;
        },
    };
}

function makeElement(tag, id = '', classes = []) {
    const attrs = new Map();
    const listeners = new Map();
    const children = [];
    const el = {
        tagName: tag.toUpperCase(),
        id,
        hidden: false,
        disabled: false,
        isConnected: true,
        dataset: {},
        style: {
            setProperty(k, v) { this[k] = v; },
        },
        className: classes.join(' '),
        classList: makeClassList(classes),
        children,
        textContent: '',
        innerHTML: '',
        focused: false,
        setAttribute(k, v) {
            attrs.set(k, String(v));
            if (k === 'class') el.classList = makeClassList(String(v).split(/\s+/).filter(Boolean));
        },
        getAttribute(k) { return attrs.has(k) ? attrs.get(k) : null; },
        hasAttribute(k) { return attrs.has(k); },
        removeAttribute(k) { attrs.delete(k); },
        addEventListener(type, fn) {
            if (!listeners.has(type)) listeners.set(type, []);
            listeners.get(type).push(fn);
        },
        dispatch(type, event = {}) {
            const ev = Object.assign({
                type,
                target: el,
                defaultPrevented: false,
                preventDefault() { this.defaultPrevented = true; },
                stopPropagation() {},
            }, event);
            (listeners.get(type) || []).forEach((fn) => fn(ev));
            return ev;
        },
        append(...nodes) {
            nodes.forEach((n) => {
                n.parentNode = el;
                children.push(n);
            });
        },
        appendChild(n) {
            n.parentNode = el;
            children.push(n);
            return n;
        },
        remove() {
            el.isConnected = false;
            if (el.parentNode) {
                const idx = el.parentNode.children.indexOf(el);
                if (idx !== -1) el.parentNode.children.splice(idx, 1);
            }
        },
        get firstElementChild() { return children[0] || null; },
        querySelector() { return null; },
        querySelectorAll() { return []; },
        contains(target) { return target === el || children.includes(target); },
        closest() { return null; },
        focus() { el.focused = true; },
    };
    return el;
}

function loadAdminFrontend(opts = {}) {
    const code = fs.readFileSync(path.resolve(__dirname, '../../public/js/admin-frontend.js'), 'utf8');
    const storage = new Map(Object.entries(opts.storage || {}));
    const docListeners = new Map();
    const winListeners = new Map();

    const htmlEl = makeElement('html');
    const bodyEl = makeElement('body', '', ['af-body', 'admin-portal']);
    const metaTheme = makeElement('meta');
    const toastContainer = makeElement('div', 'toastContainer');
    const sidebarBtn = makeElement('button', 'afSidebarToggleBtn');
    const confirmModal = makeElement('div', 'afConfirmModal', ['af-modal-backdrop']);
    const confirmTitle = makeElement('h3', 'afConfirmTitle');
    const confirmMsg = makeElement('p', 'afConfirmMessage');
    const confirmAccept = makeElement('button', 'afConfirmAcceptBtn');
    const confirmCancel = makeElement('button', 'afConfirmCancelBtn');
    const confirmClose = makeElement('button', 'afConfirmCloseBtn');
    confirmModal.querySelectorAll = () => [confirmCancel, confirmAccept];

    const navProgress = makeElement('div', 'afNavProgress');

    const byId = new Map([
        ['toastContainer', toastContainer],
        ['afSidebarToggleBtn', sidebarBtn],
        ['afConfirmModal', confirmModal],
        ['afConfirmTitle', confirmTitle],
        ['afConfirmMessage', confirmMsg],
        ['afConfirmAcceptBtn', confirmAccept],
        ['afConfirmCancelBtn', confirmCancel],
        ['afConfirmCloseBtn', confirmClose],
        ['afNavProgress', navProgress],
    ]);

    const document = {
        documentElement: htmlEl,
        body: bodyEl,
        activeElement: sidebarBtn,
        visibilityState: 'visible',
        getElementById: (id) => byId.get(id) || null,
        querySelector: (sel) => {
            if (sel === 'meta[name="theme-color"]') return metaTheme;
            if (sel === '.af-modal-backdrop.open') return confirmModal.classList.contains('open') ? confirmModal : null;
            return null;
        },
        querySelectorAll: () => [],
        createElement: (tag) => makeElement(tag),
        addEventListener: (type, fn) => {
            if (!docListeners.has(type)) docListeners.set(type, []);
            docListeners.get(type).push(fn);
        },
    };

    const windowObj = {
        location: { origin: 'https://campus.test', pathname: '/admin/dashboard', search: '' },
        innerHeight: 800,
        matchMedia: (query) => ({
            matches: query === '(max-width: 1099.98px)' ? opts.isTablet === true : opts.isDesktop !== false,
        }),
        getComputedStyle: () => ({ display: 'flex', visibility: 'visible' }),
        requestAnimationFrame: (cb) => cb(),
        setTimeout: (cb) => 1,
        clearTimeout: () => {},
        setInterval: () => 1,
        addEventListener: (type, fn) => {
            if (!winListeners.has(type)) winListeners.set(type, []);
            winListeners.get(type).push(fn);
        },
        localStorage: {
            getItem: (k) => (storage.has(k) ? storage.get(k) : null),
            setItem: (k, v) => storage.set(k, String(v)),
            removeItem: (k) => storage.delete(k),
        },
    };

    const sandbox = {
        window: windowObj,
        document,
        localStorage: windowObj.localStorage,
        URL,
        HTMLFormElement: function HTMLFormElement() {},
        console,
    };
    windowObj.document = document;
    windowObj.window = windowObj;

    vm.runInNewContext(code, sandbox);
    (docListeners.get('DOMContentLoaded') || []).forEach((fn) => fn());

    return {
        window: windowObj,
        document,
        storage,
        toastContainer,
        sidebarBtn,
        confirmModal,
        confirmTitle,
        confirmMsg,
        confirmAccept,
        confirmCancel,
        navProgress,
        docListeners,
    };
}

test('enforces Dark Oxblood only and strips stale admin_portal_theme', () => {
    const env = loadAdminFrontend({ storage: { admin_portal_theme: 'light' } });
    assert.equal(env.document.documentElement.getAttribute('data-admin-theme'), 'dark');
    assert.equal(env.storage.has('admin_portal_theme'), false);
    assert.equal(env.window.setAdminTheme('light'), 'dark');
    assert.equal(env.document.documentElement.getAttribute('data-admin-theme'), 'dark');
});

test('normalizes unknown toast tones to info, sets ARIA roles, and caps toast stack at 4', () => {
    const env = loadAdminFrontend();
    env.window.showAfToast('Warn', 'warning_3');
    env.window.showAfToast('Custom', 'custom_event');
    env.window.showAfToast('Ok', 'success');
    env.window.showAfToast('Err', 'danger');
    env.window.showAfToast('Fifth', 'info');

    assert.equal(env.toastContainer.children.length, 4);
    assert.equal(env.toastContainer.children[0].className, 'af-toast is-info');
    assert.equal(env.toastContainer.children[0].getAttribute('role'), 'status');
    assert.equal(env.toastContainer.children[2].className, 'af-toast is-error');
    assert.equal(env.toastContainer.children[2].getAttribute('role'), 'alert');
});

test('afConfirm opens accessible modal, resolves true on accept, and restores focus', async () => {
    const env = loadAdminFrontend();
    const promise = env.window.afConfirm('Delete this record?', {
        title: 'Delete record',
        confirmLabel: 'Delete',
        tone: 'danger',
    });

    assert.equal(env.confirmModal.classList.contains('open'), true);
    assert.equal(env.confirmModal.getAttribute('aria-hidden'), 'false');
    assert.equal(env.confirmTitle.textContent, 'Delete record');
    assert.equal(env.confirmMsg.textContent, 'Delete this record?');
    assert.equal(env.confirmCancel.focused, true);

    env.confirmAccept.dispatch('click');
    const result = await promise;
    assert.equal(result, true);
    assert.equal(env.confirmModal.classList.contains('open'), false);
    assert.equal(env.sidebarBtn.focused, true);
});

test('sidebarMini syncs aria-expanded and writes unified true/false on desktop', () => {
    const env = loadAdminFrontend({ storage: { sidebarMini: '1' }, isDesktop: true });
    assert.equal(env.document.body.classList.contains('af-sidebar-collapsed'), true);
    assert.equal(env.sidebarBtn.getAttribute('aria-expanded'), 'false');

    env.sidebarBtn.dispatch('click');
    assert.equal(env.document.body.classList.contains('af-sidebar-collapsed'), false);
    assert.equal(env.sidebarBtn.getAttribute('aria-expanded'), 'true');
    assert.equal(env.storage.get('sidebarMini'), 'false');
});

test('sidebar stays expanded by default on a computer unless saved collapsed', () => {
    const env = loadAdminFrontend({ isDesktop: true });
    assert.equal(env.document.body.classList.contains('af-sidebar-collapsed'), false);
    assert.equal(env.sidebarBtn.getAttribute('aria-expanded'), 'true');

    env.sidebarBtn.dispatch('click');
    assert.equal(env.document.body.classList.contains('af-sidebar-collapsed'), true);
    assert.equal(env.sidebarBtn.getAttribute('aria-expanded'), 'false');
    assert.equal(env.storage.get('sidebarMini'), 'true');
});

test('sidebar starts narrow on a tablet until the person opens it', () => {
    const env = loadAdminFrontend({ isDesktop: true, isTablet: true });
    assert.equal(env.document.body.classList.contains('af-sidebar-collapsed'), true);
    assert.equal(env.storage.has('sidebarMini'), false);

    env.sidebarBtn.dispatch('click');
    assert.equal(env.document.body.classList.contains('af-sidebar-collapsed'), false);
    assert.equal(env.storage.get('sidebarMini'), 'false');
});

test('nav progress bar skips CSV/PDF/export URLs so downloads never hang', () => {
    const env = loadAdminFrontend();
    const clickHandlers = env.docListeners.get('click') || [];

    const exportAnchor = makeElement('a');
    exportAnchor.href = 'https://campus.test/admin/reports/csv?type=daily';
    exportAnchor.setAttribute('href', '/admin/reports/csv?type=daily');
    exportAnchor.closest = (sel) => (sel === 'a[href]' ? exportAnchor : null);

    clickHandlers.forEach((fn) => fn({ target: exportAnchor, defaultPrevented: false, preventDefault() {} }));
    assert.equal(env.navProgress.classList.contains('is-active'), false);

    const pageAnchor = makeElement('a');
    pageAnchor.href = 'https://campus.test/admin/students';
    pageAnchor.setAttribute('href', '/admin/students');
    pageAnchor.closest = (sel) => (sel === 'a[href]' ? pageAnchor : null);

    clickHandlers.forEach((fn) => fn({ target: pageAnchor, defaultPrevented: false, preventDefault() {} }));
    assert.equal(env.navProgress.classList.contains('is-active'), true);
});
