const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

// Closing the panel only hides it. Runs the real script from the Blade file.
const blade = fs.readFileSync(path.join(__dirname, '../../resources/views/partials/student-presence-guardian.blade.php'), 'utf8');
const source = blade.match(/<script[^>]*>([\s\S]*?)<\/script>/)[1].replace(/\{\{ route\("([^"]+)"\) \}\}/g, '/$1');

function openPage(store = {}, app = null) {
    const elements = {};
    const timers = [];
    const buzzes = [];
    let ready;
    const window = { addEventListener() {}, getOrCreateDeviceKey: () => 'phone-key', ...(app ? { AndroidDeviceBridge: app } : {}) };
    vm.runInNewContext(source, {
        window, console, navigator: { vibrate: pattern => buzzes.push(pattern) }, fetch: async () => ({ ok: false }),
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
        guardian, store, timers, elements, buzzes,
        shown: () => elements.studentPresenceGuardian.style.display === 'block',
        session: (id, state, radius = 50, status = 'Present') => guardian.startMonitoring({ session_id: id, monitoring_status: state, radius, status, subject_code: 'IT112', session_ends_at: 1800000000 }),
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

test('the phone vibrates while the student is outside, and stops when they return or close the warning', () => {
    const page = openPage();
    const nextCheck = () => { page.guardian.lastVibratedAt -= 45000; };
    page.session(7, 'active');
    assert.equal(page.buzzes.length, 0);
    page.state('warning');
    page.state('warning');
    assert.equal(page.buzzes.length, 1, 'two answers in a row are one vibration');
    nextCheck();
    page.state('warning');
    assert.equal(page.buzzes.length, 2);
    page.guardian.close();
    nextCheck();
    page.state('warning');
    assert.equal(page.buzzes.length, 2, 'closing the warning stops it');
    page.state('escaped', 'Escaped');
    assert.equal(page.buzzes.length, 3, 'the Escaped mark always vibrates once');
    nextCheck();
    page.state('escaped', 'Escaped');
    assert.equal(page.buzzes.length, 3);
});

function fakeApp() {
    const calls = [];
    return { calls, startClassLocation: details => calls.push(JSON.parse(details)), stopClassLocation: () => calls.push('stop'), vibrateAlert: () => calls.push('vibrate') };
}

test('the app keeps checking only while a class session with location checks is open', () => {
    const app = fakeApp();
    const page = openPage({}, app);
    page.session(7, 'active');
    assert.deepEqual(app.calls.at(-1), { session_id: 7, ends_at: 1800000000, subject: 'IT112', csrf: '', device_key: 'phone-key' });
    page.guardian.close();
    assert.notEqual(app.calls.at(-1), 'stop', 'closing the panel does not stop it');

    for (const end of [
        () => page.state('escaped', 'Escaped'),
        () => page.guardian.handleSessionEnded({ status: 'Present' }),
        () => page.guardian.stopMonitoring(),
        () => page.session(7, 'disabled', 0),
        () => page.session(7, 'manual_verified'),
    ]) {
        page.session(7, 'active');
        assert.equal(app.calls.at(-1).session_id, 7);
        end();
        assert.equal(app.calls.at(-1), 'stop');
    }
});

test('the app vibrates by itself, and an app without these functions still works', () => {
    const app = fakeApp();
    const page = openPage({}, app);
    page.session(7, 'active');
    page.state('warning');
    assert.equal(app.calls.at(-1), 'vibrate');
    assert.equal(page.buzzes.length, 0);

    const older = openPage({}, { isNativeApp: () => true });
    older.session(7, 'active');
    older.state('warning');
    assert.equal(older.buzzes.length, 1);
});
