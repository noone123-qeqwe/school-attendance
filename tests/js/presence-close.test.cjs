const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

// Closing the panel only hides it. Runs the real script from the Blade file.
const blade = fs.readFileSync(path.join(__dirname, '../../resources/views/partials/student-presence-guardian.blade.php'), 'utf8');
const source = blade.match(/<script[^>]*>([\s\S]*?)<\/script>/)[1].replace(/\{\{ route\("([^"]+)"\) \}\}/g, '/$1');

function openPage(store = {}) {
    const elements = {};
    const timers = [];
    let ready;
    const window = { addEventListener() {} };
    vm.runInNewContext(source, {
        window, console, navigator: {}, fetch: async () => ({ ok: false }),
        document: {
            hidden: true, addEventListener: (type, fn) => { if (type === 'DOMContentLoaded') ready = fn; },
            getElementById: id => elements[id] ??= { id, style: {}, textContent: '', setAttribute() {} }, querySelector: () => null,
        },
        sessionStorage: { getItem: key => store[key] ?? null, setItem: (key, value) => { store[key] = value; }, removeItem: key => { delete store[key]; } },
        localStorage: { getItem: () => null, setItem() {} },
        setTimeout: () => 1, clearTimeout() {}, clearInterval() {}, setInterval: (fn, ms) => timers.push(ms),
    });
    ready();
    const guardian = window.studentPresenceGuardian;
    return {
        guardian, store, timers, elements,
        shown: () => elements.studentPresenceGuardian.style.display === 'block',
        session: (id, state, radius = 50, status = 'Present') => guardian.startMonitoring({ session_id: id, monitoring_status: state, radius, status, subject_code: 'IT112' }),
        state: (state, status = 'Present') => guardian.updateUiState({ monitoring_status: state, status }),
    };
}

test('there is a labelled close button', () => {
    assert.match(blade, /id="presenceCloseBtn"[^>]*onclick="[^"]*\.close\(\)"[^>]*aria-label="Close"/);
});

test('a closed panel stays closed on the next page, and shows for the next class', () => {
    const page = openPage();
    page.session(7, 'disabled', 0, 'Late');
    assert.equal(page.shown(), true);
    assert.equal(page.elements.presencePingBtn.style.display, 'none', 'no location button while location checks are off');
    page.guardian.close();
    assert.equal(page.shown(), false);
    page.state('disabled', 'Late');
    assert.equal(page.shown(), false);

    const next = openPage(page.store);
    next.session(7, 'disabled', 0, 'Late');
    assert.equal(next.shown(), false);
    next.session(8, 'disabled', 0);
    assert.equal(next.shown(), true);
});

test('closing never stops the location checks', () => {
    const page = openPage();
    page.session(7, 'active');
    page.guardian.close();
    assert.equal(page.guardian.shouldRunGpsHeartbeats(page.guardian.activeSession), true);
    const before = page.timers.length;
    page.session(7, 'active');
    assert.equal(page.shown(), false);
    assert.equal(page.timers.length, before + 1, 'the 45 second check is still set');
});

test('a warning or an escaped mark opens a closed panel again, every time', () => {
    const page = openPage();
    page.session(7, 'active');
    page.guardian.close();
    page.state('warning');
    assert.equal(page.shown(), true);
    page.guardian.close();
    assert.equal(page.shown(), false);
    page.state('active');
    assert.equal(page.shown(), false);
    page.state('warning');
    assert.equal(page.shown(), true, 'a second warning shows again');
    page.guardian.close();
    page.state('escaped', 'Escaped');
    assert.equal(page.shown(), true);
});

test('blocked location, or location checks turned on later, open it again', () => {
    const blocked = openPage();
    blocked.session(7, 'active');
    blocked.guardian.close();
    blocked.guardian.handleLocationError('denied', 1);
    assert.equal(blocked.shown(), true);

    const later = openPage();
    later.session(7, 'disabled', 0);
    later.guardian.close();
    later.session(7, 'active', 50);
    assert.equal(later.shown(), true);
});
