const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

// Runs the real presence script from the Blade file with a fake location result and server.
const blade = fs.readFileSync(path.join(__dirname, '../../resources/views/partials/student-presence-guardian.blade.php'), 'utf8');
const source = blade.match(/<script[^>]*>([\s\S]*?)<\/script>/)[1]
    .replace(/\{\{ route\("([^"]+)"\) \}\}/g, '/$1');

async function pingWith(result, geolocation = {}) {
    const requests = [];
    const element = { style: {}, textContent: '', addEventListener() {}, setAttribute() {}, getAttribute: () => 'token' };
    let ready;
    const document = {
        hidden: false,
        addEventListener: (type, fn) => { if (type === 'DOMContentLoaded') ready = fn; },
        getElementById: () => element,
        querySelector: () => element,
    };
    const window = { addEventListener() {}, getOrCreateDeviceKey: () => 'phone' };
    if (result) window.GpsSampler = { capturePosition: async () => result };
    vm.runInNewContext(source, {
        window, document, console,
        navigator: { geolocation },
        sessionStorage: { getItem: () => null, setItem() {}, removeItem() {} },
        localStorage: { getItem: () => null, setItem() {}, removeItem() {} },
        setTimeout: () => 1, clearTimeout() {}, setInterval: () => 1, clearInterval() {},
        fetch: async (url, options) => {
            requests.push(JSON.parse(options.body));
            return { ok: true, json: async () => ({ success: true, status: 'Present', monitoring_status: 'unreliable_gps', message: 'server text' }) };
        },
    });
    ready();
    const guardian = window.studentPresenceGuardian;
    guardian.activeSession = { session_id: 7, status: 'Present', monitoring_status: 'active', radius: 50 };
    await guardian.pingNow(false);
    return { requests, guardian };
}

for (const reason of ['timeout', 'unstable', 'low_accuracy', 'insufficient_samples']) {
    test(`tells the server at once when the phone has no usable position: ${reason}`, async () => {
        const { requests, guardian } = await pingWith({ ok: false, reason, bestRawAccuracy: null });
        assert.equal(requests.length, 1);
        assert.equal(requests[0].error_code, 'weak_signal');
        assert.equal(requests[0].session_id, 7);
        assert.equal(guardian.activeSession.monitoring_status, 'unreliable_gps');
    });
}

test('blocked location is still reported as blocked, not as weak signal', async () => {
    const { requests } = await pingWith({ ok: false, reason: 'permission_denied', error: { code: 1, message: 'denied' } });
    assert.equal(requests[0].error_code, 'permission_denied');
});

test('a phone without the sampler reports a timeout as weak signal and switched-off location as unavailable', async () => {
    const sensor = (code) => ({ getCurrentPosition: (ok, fail) => fail({ code, message: 'x' }) });
    assert.equal((await pingWith(null, sensor(3))).requests[0].error_code, 'weak_signal');
    assert.equal((await pingWith(null, sensor(2))).requests[0].error_code, 'position_unavailable');
});
