const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

const scriptPath = path.resolve(__dirname, '../../public/js/student-calendar-tabs.js');
const script = fs.readFileSync(scriptPath, 'utf8');

class FakeTab {
    constructor(key, panelId) {
        this.dataset = { calWorkspaceTab: key };
        this.attributes = { 'aria-controls': panelId };
        this.classList = {
            values: new Set(),
            toggle(name, enabled) {
                if (enabled) this.values.add(name);
                else this.values.delete(name);
            },
        };
        this.listeners = {};
        this.focused = false;
    }

    getAttribute(name) { return this.attributes[name] ?? null; }
    setAttribute(name, value) { this.attributes[name] = String(value); }
    addEventListener(name, callback) { this.listeners[name] = callback; }
    focus() { this.focused = true; }

    dispatch(name, event = {}) {
        this.focused = false;
        this.listeners[name]?.({ currentTarget: this, preventDefault() { this.prevented = true; }, ...event });
    }
}

function createCalendar({ initialTab = 'calendar', hash = '', isStacked = true } = {}) {
    const tabs = [new FakeTab('calendar', 'scalWorkspaceCalendar'), new FakeTab('records', 'scalWorkspaceRecords')];
    const panels = {
        scalWorkspaceCalendar: { hidden: false },
        scalWorkspaceRecords: { hidden: false },
    };
    const tabList = {
        dataset: { initialTab },
        querySelectorAll: () => tabs,
    };
    const windowListeners = {};
    const window = {
        location: { hash },
        matchMedia: () => ({ matches: isStacked }),
        addEventListener(name, callback) { windowListeners[name] = callback; },
    };
    const document = {
        querySelector: () => tabList,
        getElementById: (id) => panels[id] || null,
    };

    vm.runInNewContext(script, { document, window });
    return { tabs, panels, window, windowListeners };
}

function selectedKey(tabs) {
    return tabs.find((tab) => tab.attributes['aria-selected'] === 'true')?.dataset.calWorkspaceTab;
}

test('deep links and server filters select one tab and expose only that panel on mobile', () => {
    const byFilter = createCalendar({ initialTab: 'records' });
    assert.equal(selectedKey(byFilter.tabs), 'records');
    assert.equal(byFilter.tabs[0].attributes.tabindex, '-1');
    assert.equal(byFilter.tabs[1].attributes.tabindex, '0');
    assert.equal(byFilter.panels.scalWorkspaceCalendar.hidden, true);
    assert.equal(byFilter.panels.scalWorkspaceRecords.hidden, false);

    const byHash = createCalendar({ initialTab: 'calendar', hash: '#attendance-records' });
    assert.equal(selectedKey(byHash.tabs), 'records');
});

test('arrow, Home, and End keys move focus and automatically activate the matching panel', () => {
    const { tabs, panels } = createCalendar();
    let prevented = false;

    tabs[0].dispatch('keydown', { key: 'ArrowRight', preventDefault() { prevented = true; } });
    assert.equal(prevented, true);
    assert.equal(selectedKey(tabs), 'records');
    assert.equal(tabs[1].focused, true);
    assert.equal(panels.scalWorkspaceCalendar.hidden, true);
    assert.equal(panels.scalWorkspaceRecords.hidden, false);

    tabs[1].dispatch('keydown', { key: 'ArrowRight' });
    assert.equal(selectedKey(tabs), 'calendar', 'Right Arrow wraps to the first tab');

    tabs[0].dispatch('keydown', { key: 'End' });
    assert.equal(selectedKey(tabs), 'records');

    tabs[1].dispatch('keydown', { key: 'Home' });
    assert.equal(selectedKey(tabs), 'calendar');
    assert.equal(tabs[0].focused, true);
});

test('click selection stays in sync and resizing restores the full desktop workspace', () => {
    const { tabs, panels, window, windowListeners } = createCalendar();

    tabs[1].dispatch('click');
    assert.equal(selectedKey(tabs), 'records');
    assert.equal(panels.scalWorkspaceCalendar.hidden, true);

    window.matchMedia = () => ({ matches: false });
    windowListeners.resize();
    assert.equal(panels.scalWorkspaceCalendar.hidden, false);
    assert.equal(panels.scalWorkspaceRecords.hidden, false);
    assert.equal(selectedKey(tabs), 'records');

    window.matchMedia = () => ({ matches: true });
    windowListeners.resize();
    assert.equal(panels.scalWorkspaceCalendar.hidden, true);
    assert.equal(panels.scalWorkspaceRecords.hidden, false);
});
