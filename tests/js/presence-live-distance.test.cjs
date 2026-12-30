const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const GpsSampler = require('../../public/js/gps-sampler.js');

// The distance follows the student between the server checks. Runs the real script from the Blade file.
const blade = fs.readFileSync(path.join(__dirname, '../../resources/views/partials/student-presence-guardian.blade.php'), 'utf8');
const source = blade.match(/<script[^>]*>([\s\S]*?)<\/script>/)[1].replace(/\{\{ route\("([^"]+)"\) \}\}/g, '/$1');
const LAT = 12.37186;
const LNG = 123.62011;

function openPage(session = {}) {
    let now = 1800000000000;
    let watcher = null;
    let ready;
    let onVisibility;
    const elements = {};
    const document = {
        hidden: false,
        addEventListener: (type, fn) => { if (type === 'DOMContentLoaded') ready = fn; if (type === 'visibilitychange') onVisibility = fn; },
        getElementById: id => elements[id] ??= { id, style: {}, textContent: '', setAttribute() {} },
        querySelector: () => null,
    };
    const window = { addEventListener() {}, getOrCreateDeviceKey: () => 'phone', GpsSampler };
    class FakeDate extends Date { static now() { return now; } }
    vm.runInNewContext(source, {
        window, document, console, Date: FakeDate,
        navigator: { geolocation: { watchPosition: (ok) => { watcher = ok; return 0; }, clearWatch: (id) => { assert.equal(id, 0); watcher = null; } } },
        fetch: async () => ({ ok: false }),
        sessionStorage: { getItem: () => null, setItem() {}, removeItem() {} }, localStorage: { getItem: () => null, setItem() {} },
        setTimeout: () => 1, clearTimeout() {}, setInterval: () => 1, clearInterval() {},
    });
    ready();
    const guardian = window.studentPresenceGuardian;
    let checks = 0;
    guardian.pingNow = () => { checks++; guardian.lastPingAt = now; if (guardian.live) guardian.live.checked = guardian.live.distance; };
    guardian.startMonitoring({ session_id: 7, status: 'Present', monitoring_status: 'active', radius: 25, classroom_lat: LAT, classroom_lng: LNG, ...session });
    return {
        guardian,
        watching: () => watcher !== null,
        checks: () => checks,
        distance: () => elements.presenceDistanceVal.textContent,
        text: () => elements.presenceSubtitle.textContent,
        walk(meters, { seconds = 2, accuracy = 5 } = {}) {
            now += seconds * 1000;
            watcher({ coords: { latitude: LAT + meters / 111195, longitude: LNG, accuracy }, timestamp: now });
        },
        hide(hidden) { document.hidden = hidden; document.visibilityState = hidden ? 'hidden' : 'visible'; onVisibility(); },
    };
}

test('the distance changes as the student walks, without a server check for each step', () => {
    const page = openPage();
    const before = page.checks();
    page.walk(4);
    assert.equal(page.distance(), '4m');
    assert.equal(page.text(), 'In class (4m) • Status: Present');
    page.walk(20);
    assert.equal(page.distance(), '20m');
    page.walk(60);
    assert.equal(page.distance(), '60m');
    assert.equal(page.text(), '60m from class. Stay within 25m.');
    assert.equal(page.checks(), before);
});

test('the server hears about a real move soon, but not about every step', () => {
    const page = openPage();
    page.walk(4);
    const before = page.checks();
    page.walk(40, { seconds: 15 });
    assert.equal(page.checks(), before + 1);
    page.walk(55);
    page.walk(70);
    assert.equal(page.checks(), before + 1, 'at most one check every 15 seconds');
    page.walk(80, { seconds: 15 });
    assert.equal(page.checks(), before + 2);
});

test('a phone lying still does not jump or ask for extra checks', () => {
    const page = openPage();
    page.walk(8);
    const before = page.checks();
    for (const meters of [12, 6, 11, 5, 10, 7, 12, 6]) {
        page.walk(meters, { seconds: 8 });
        assert.ok(Math.abs(parseInt(page.distance(), 10) - 8) <= 3, page.distance());
    }
    assert.equal(page.checks(), before);
});

test('an older server answer does not put the distance back, and a poor reading is ignored', () => {
    const page = openPage();
    page.walk(18);
    page.guardian.updateUiState({ status: 'Present', monitoring_status: 'active', radius: 25, distance: 3 });
    assert.equal(page.distance(), '18m');
    page.walk(200, { accuracy: 135 });
    assert.equal(page.distance(), '18m');
});

test('a warning counts down the distance while the student walks back', () => {
    const page = openPage();
    page.guardian.updateUiState({ status: 'Present', monitoring_status: 'warning', radius: 25, distance: 60 });
    page.walk(50);
    assert.equal(page.text(), '50m away. Return to classroom immediately.');
    page.walk(30);
    assert.equal(page.text(), '30m away. Return to classroom immediately.');
});

test('the center moves with the teacher', () => {
    const page = openPage();
    page.guardian.updateUiState({ status: 'Present', monitoring_status: 'active', radius: 25, classroom_lat: LAT + 20 / 111195, classroom_lng: LNG });
    page.walk(20);
    assert.equal(page.distance(), '0m');
});

test('the GPS is off while the page is hidden, after class, and when checks are off', () => {
    const page = openPage();
    assert.equal(page.watching(), true);
    page.hide(true);
    assert.equal(page.watching(), false);
    page.hide(false);
    assert.equal(page.watching(), true);
    page.guardian.handleSessionEnded({ status: 'Present', session_active: false });
    assert.equal(page.watching(), false);
    assert.equal(openPage({ monitoring_status: 'disabled', radius: 0 }).watching(), false);
    assert.equal(openPage({ status: 'Escaped', monitoring_status: 'escaped' }).watching(), false);
});
