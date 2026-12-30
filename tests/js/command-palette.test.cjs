const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

const bladePath = path.resolve(__dirname, '../../resources/views/components/command-palette.blade.php');
const blade = fs.readFileSync(bladePath, 'utf8');

function extractScript() {
    const startToken = '<script nonce="{{ csp_nonce() }}">';
    const start = blade.indexOf(startToken);
    const end = blade.lastIndexOf('</script>');
    assert.ok(start !== -1 && end !== -1, 'Could not find command palette script block');
    let code = blade.slice(start + startToken.length, end);

    const mockItems = JSON.stringify([
        { id: 'dashboard', label: 'Dashboard', hint: 'Student home & daily overview', icon: 'bi-grid-fill', category: 'navigation', badge: 'Home', url: '/dashboard' },
        { id: 'code', label: 'Enter Attendance Code', hint: 'Enter 6-digit session PIN or scan QR', icon: 'bi-qr-code-scan', category: 'action', badge: 'Check-in', action: 'openScanner', url: '/dashboard?open_code=1' },
        { id: 'excuses', label: 'Excuse Submissions', hint: 'Submit absence excuse & check status', icon: 'bi-file-earmark-medical-fill', category: 'action', badge: 'Excuses', url: '/excuses' },
        { id: 'classes', label: 'My Classes', hint: 'Enrolled subjects, instructors & rooms', icon: 'bi-folder-fill', category: 'academic', badge: 'Classes', url: '/classes' },
        { id: 'schedule', label: 'My Schedule', hint: 'Weekly timetable & scheduled classes', icon: 'bi-calendar-week-fill', category: 'academic', badge: 'Schedule', url: '/schedule' },
        { id: 'calendar', label: 'Attendance & School Calendar', hint: 'Detailed attendance records, clock-in history, school events, and holidays', icon: 'bi-calendar-check-fill', category: 'academic', badge: 'Calendar', url: '/calendar' },
        { id: 'notifications', label: 'Notifications', hint: 'Class announcements & attendance warnings', icon: 'bi-bell-fill', category: 'navigation', badge: 'Alerts', url: '/notifications' },
        { id: 'settings', label: 'Settings', hint: 'Account preferences, security & profile', icon: 'bi-gear-fill', category: 'system', badge: 'Account', url: '/settings' }
    ]);

    const authStart = code.indexOf('@auth');
    const authEnd = code.indexOf('@endauth');
    assert.ok(authStart !== -1 && authEnd !== -1, 'Expected @auth block in command palette script');
    code = code.slice(0, authStart) + `navItems = ${mockItems};` + code.slice(authEnd + '@endauth'.length);
    code = code.replace(/\{\{--[\s\S]*?--\}\}/g, '');
    return code;
}

class FakeClassList {
    constructor() {
        this.set = new Set();
    }
    add(...names) { names.forEach((n) => this.set.add(n)); }
    remove(...names) { names.forEach((n) => this.set.delete(n)); }
    toggle(name, force) {
        if (force === undefined) {
            if (this.set.has(name)) this.set.delete(name);
            else this.set.add(name);
            return;
        }
        if (force) this.set.add(name);
        else this.set.delete(name);
    }
    contains(name) { return this.set.has(name); }
}

class FakeElement {
    constructor(tagName, id = null) {
        this.tagName = tagName.toUpperCase();
        this.id = id;
        this.classList = new FakeClassList();
        this._className = '';
        this.attrs = {};
        this.children = [];
        this.parentNode = null;
        this.styleMap = {};
        this.style = {
            setProperty: (k, v) => { this.styleMap[k] = String(v); },
            removeProperty: (k) => { delete this.styleMap[k]; },
            getPropertyValue: (k) => this.styleMap[k] || ''
        };
        this.listeners = {};
        this._innerHTML = '';
        this.textContent = '';
        this.value = '';
        this.scrollTop = 0;
        this.scrolledIntoViewCalls = 0;
    }

    set className(val) {
        this._className = val;
        this.classList = new FakeClassList();
        val.split(/\s+/).filter(Boolean).forEach((c) => this.classList.add(c));
    }

    get className() {
        return Array.from(this.classList.set).join(' ');
    }

    set innerHTML(val) {
        this._innerHTML = String(val);
        if (val === '') this.children = [];
    }

    get innerHTML() {
        return this._innerHTML;
    }

    setAttribute(k, v) { this.attrs[k] = String(v); }
    getAttribute(k) { return this.attrs[k] ?? null; }
    removeAttribute(k) { delete this.attrs[k]; }
    appendChild(child) {
        child.parentNode = this;
        this.children.push(child);
        return child;
    }
    addEventListener(type, fn) {
        (this.listeners[type] ||= []).push(fn);
    }
    dispatchEvent(evt) {
        evt.target ||= this;
        evt.stopPropagation ||= () => { evt._stopped = true; };
        let node = this;
        while (node && !evt._stopped) {
            evt.currentTarget = node;
            (node.listeners[evt.type] || []).forEach((fn) => fn.call(node, evt));
            node = evt.bubbles === false ? null : node.parentNode;
        }
    }
    click() {
        this.dispatchEvent({ type: 'click', target: this, preventDefault() {} });
    }
    focus() {}
    scrollIntoView() { this.scrolledIntoViewCalls++; }
    closest(selector) {
        if (selector === '.cmd-cat-pill' && this.classList.contains('cmd-cat-pill')) return this;
        return this.parentNode ? this.parentNode.closest(selector) : null;
    }
    querySelector(selector) {
        return this.querySelectorAll(selector)[0] || null;
    }
    querySelectorAll(selector) {
        const matches = [];
        const visit = (node) => {
            for (const child of node.children) {
                if (selector.startsWith('[data-cat="')) {
                    const wanted = selector.slice('[data-cat="'.length, -2);
                    if (child.getAttribute('data-cat') === wanted) matches.push(child);
                } else if (selector === '.cmd-cat-pill' && child.classList.contains('cmd-cat-pill')) {
                    matches.push(child);
                } else if (selector === '.cmd-palette-items-list .cmd-palette-item' && child.classList.contains('cmd-palette-item')) {
                    matches.push(child);
                }
                visit(child);
            }
        };
        visit(this);
        return matches;
    }
}

function createHarness(initialLocalStorage = {}) {
    const byId = new Map();
    const register = (tag, id, parent) => {
        const el = new FakeElement(tag, id);
        if (id) byId.set(id, el);
        if (parent) parent.appendChild(el);
        return el;
    };

    const overlay = register('div', 'cmdPaletteOverlay');
    const palette = register('div', 'cmdPalette', overlay);
    const grabber = register('div', 'cmdPaletteGrabber', palette);
    const input = register('input', 'cmdPaletteInput', palette);
    const clearBtn = register('button', 'cmdPaletteClearBtn', palette);
    const closeBtn = register('button', 'cmdPaletteCloseBtn', palette);
    const bodyEl = register('div', 'cmdPaletteBody', palette);
    const liveStatus = register('span', 'cmdPaletteLiveStatus', bodyEl);
    const mainGroup = register('div', 'cmdPaletteMainGroup', bodyEl);
    const groupLabel = register('div', 'cmdPaletteGroupLabel', mainGroup);
    const itemsContainer = register('div', 'cmdPaletteItems', mainGroup);
    const emptyState = register('div', 'cmdPaletteEmpty', bodyEl);
    const emptyTitle = register('div', 'cmdEmptyTitle', emptyState);
    const emptyActions = register('div', 'cmdEmptyActions', emptyState);
    const emptyClearBtn = register('button', 'cmdEmptyClearBtn', emptyActions);

    const bodyNode = new FakeElement('body');
    const docEl = new FakeElement('html');
    docEl.clientHeight = 844;

    const vvListeners = {};
    const visualViewport = {
        height: 844,
        offsetTop: 0,
        addEventListener(type, fn) { (vvListeners[type] ||= []).push(fn); },
        removeEventListener(type, fn) {
            vvListeners[type] = (vvListeners[type] || []).filter((f) => f !== fn);
        },
        emitResize(height, offsetTop = 0) {
            this.height = height;
            this.offsetTop = offsetTop;
            (vvListeners.resize || []).forEach((fn) => fn());
        }
    };

    const windowListeners = {};
    const docListeners = {};
    const localStorageMap = new Map(Object.entries(initialLocalStorage));
    const windowObj = {
        visualViewport,
        innerHeight: 844,
        addEventListener(t, fn) { (windowListeners[t] ||= []).push(fn); },
        removeEventListener(t, fn) { windowListeners[t] = (windowListeners[t] || []).filter((f) => f !== fn); },
        requestAnimationFrame(cb) { cb(); return 1; },
        cancelAnimationFrame() {},
    };
    const documentObj = {
        body: bodyNode,
        documentElement: docEl,
        getElementById: (id) => byId.get(id) || null,
        createElement: (tag) => new FakeElement(tag),
        querySelector: () => null,
        addEventListener(t, fn) { (docListeners[t] ||= []).push(fn); },
    };

    vm.runInNewContext(extractScript(), {
        window: windowObj,
        document: documentObj,
        localStorage: {
            getItem: (k) => (localStorageMap.has(k) ? localStorageMap.get(k) : null),
            setItem: (k, v) => localStorageMap.set(k, String(v)),
            removeItem: (k) => localStorageMap.delete(k),
        },
        setTimeout: (fn) => { fn(); return 1; },
        clearTimeout() {},
    });

    return {
        windowObj,
        documentObj,
        overlay,
        palette,
        grabber,
        input,
        clearBtn,
        closeBtn,
        bodyEl,
        mainGroup,
        groupLabel,
        itemsContainer,
        liveStatus,
        emptyState,
        emptyTitle,
        emptyActions,
        emptyClearBtn,
        visualViewport,
    };
}

const labels = (h) => h.itemsContainer.children.map((el) => (el.innerHTML.match(/item-label">(.*?)<\/div>/) || [])[1]);
const type = (h, text) => { h.input.value = text; h.input.dispatchEvent({ type: 'input' }); };

test('the window opens with a short list of pages, and typing searches all of them', () => {
    const h = createHarness();
    h.windowObj.openCommandPalette();

    assert.equal(h.groupLabel.textContent, 'Pages');
    assert.equal(h.itemsContainer.children.length, 6);
    assert.equal(h.liveStatus.textContent, '');

    type(h, 'settings'); // the eighth page, so not in the short list
    assert.equal(h.groupLabel.textContent, 'Results');
    assert.match(h.itemsContainer.children[0].innerHTML, /settings/i);
    assert.match(h.liveStatus.textContent, /result/);
});

test('no match shows one message, and Clear search brings the short list back', () => {
    const h = createHarness();
    h.windowObj.openCommandPalette();
    type(h, 'zzznomatch');

    assert.equal(h.mainGroup.style.display, 'none');
    assert.equal(h.emptyState.style.display, 'flex');
    assert.equal(h.emptyTitle.textContent, 'No page found for "zzznomatch"');
    assert.equal(h.liveStatus.textContent, 'No page found');

    h.emptyClearBtn.click();
    assert.equal(h.input.value, '');
    assert.equal(h.emptyState.style.display, 'none');
    assert.equal(h.mainGroup.style.display, '');
    assert.equal(h.itemsContainer.children.length, 6);
});

test('pages opened before come first and are not listed twice', () => {
    const h = createHarness({ cmdPaletteRecent_v2: JSON.stringify([{ url: '/settings', label: 'Old name' }, null, { url: '/gone' }]) });
    h.windowObj.openCommandPalette();

    assert.equal(labels(h)[0], 'Settings');
    assert.equal(labels(h).filter((x) => x === 'Settings').length, 1);
    assert.equal(h.itemsContainer.children.length, 6);
});

test('portal palette inherits the shared height and leaves keyboard state to the shell', () => {
    const h = createHarness();
    h.windowObj.__ocViewportLock = {};
    h.windowObj.openCommandPalette();
    h.visualViewport.emitResize(755, 18);
    assert.equal(h.overlay.style.getPropertyValue('--cmd-vv-height'), '');
    assert.equal(h.overlay.style.getPropertyValue('--cmd-vv-top'), '');
    h.documentObj.body.classList.add('keyboard-open');
    h.visualViewport.emitResize(480, 0);
    h.windowObj.closeCommandPalette();
    assert.equal(h.documentObj.body.classList.contains('keyboard-open'), true);
});

test('mobile visualViewport adjusts overlay height when software keyboard opens and cleans up on close', () => {
    const h = createHarness();
    h.windowObj.openCommandPalette();

    assert.equal(h.overlay.style.getPropertyValue('--cmd-vv-height'), '844px');
    assert.equal(h.documentObj.body.classList.contains('keyboard-open'), false);

    // Simulate mobile keyboard shrinking visual viewport from 844px -> 480px
    h.visualViewport.emitResize(480, 0);
    assert.equal(h.overlay.style.getPropertyValue('--cmd-vv-height'), '480px');
    assert.equal(h.overlay.style.getPropertyValue('--cmd-bottom-inset'), '8px');
    assert.equal(h.documentObj.body.classList.contains('keyboard-open'), true);

    h.windowObj.closeCommandPalette();
    assert.equal(h.overlay.classList.contains('active'), false);
    assert.equal(h.overlay.style.getPropertyValue('--cmd-vv-height'), '');
    assert.equal(h.documentObj.body.classList.contains('keyboard-open'), false);
    assert.equal(h.documentObj.body.style.overflow, '');
    assert.equal(h.documentObj.documentElement.style.overflow, '');
});

test('tampered localStorage recent entries cannot inject javascript URLs or attribute XSS', () => {
    const poisoned = JSON.stringify([
        {
            id: 'evil',
            label: '<img src=x onerror=alert(1)>',
            hint: '<b>desc</b>',
            icon: 'bi-x" onclick="alert(1)',
            color: 'red;background:url(javascript:alert(1))',
            bg: 'url(evil)',
            url: 'javascript:alert(document.cookie)',
        },
    ]);
    const h = createHarness({ cmdPaletteRecent_v2: poisoned });
    h.windowObj.openCommandPalette();

    // Only pages this account has are listed, whatever was saved.
    assert.equal(h.itemsContainer.children.length, 6);
    h.itemsContainer.children.forEach((el) => {
        assert.doesNotMatch(el.href, /javascript:/i);
        assert.doesNotMatch(el.innerHTML, /javascript:|onclick=|<img|onerror/i);
    });
});
