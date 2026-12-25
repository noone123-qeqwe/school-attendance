const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

// Runs the real scanner and verify scripts on a virtual clock with a fake location sensor.
const root = path.join(__dirname, '../..');
const read = (file) => fs.readFileSync(path.join(root, file), 'utf8');
const samplerSource = read('public/js/gps-sampler.js');
const verifySource = read('public/js/qr-verify.js');
const scannerBlade = read('resources/views/partials/student-scanner-modal.blade.php');

const LAT = 12.37186;
const LNG = 123.62011;
const METERS_PER_DEGREE = 111194.9;

function createWorld(sensor) {
    let now = 1.8e12;
    let queue = [];
    let nextId = 1;
    const watches = new Set();
    const elements = {};

    const setTimer = (fn, ms = 0) => {
        const id = nextId++;
        queue.push({ id, at: now + Math.max(0, ms), fn });
        return id;
    };
    const clearTimer = (id) => { queue = queue.filter((item) => item.id !== id); };
    const run = async (ms, until) => {
        const end = now + ms;
        for (;;) {
            for (let i = 0; i < 12; i++) await null;
            if (until?.()) return;
            const next = queue.filter((item) => item.at <= end).sort((a, b) => a.at - b.at || a.id - b.id)[0];
            if (!next) break;
            clearTimer(next.id);
            now = next.at;
            next.fn();
        }
        now = end;
    };

    // sensor(secondsSinceStart, fixIndex) -> { delay, north, acc } or null for silence
    const geolocation = {
        watchPosition(onSuccess) {
            const id = nextId++;
            watches.add(id);
            let index = 0;
            const schedule = () => {
                const fix = sensor((now - 1.8e12) / 1000, index++);
                if (!fix) return;
                setTimer(() => {
                    if (!watches.has(id)) return;
                    onSuccess({
                        coords: { latitude: LAT + fix.north / METERS_PER_DEGREE, longitude: LNG, accuracy: fix.acc },
                        timestamp: now,
                    });
                    schedule();
                }, fix.delay * 1000);
            };
            schedule();
            return id;
        },
        clearWatch(id) { watches.delete(id); },
    };

    const element = (id) => elements[id] ??= {
        id, value: '', textContent: '', className: '', style: {}, dataset: {},
        setAttribute() {}, addEventListener() {}, querySelectorAll: () => [],
        replaceChildren() { this.textContent = ''; },
        appendChild(child) { this.textContent += child.textContent || ''; },
    };
    class VirtualDate extends Date {
        static now() { return now; }
    }
    const sandbox = {
        console: { log() {}, debug() {}, warn() {}, error() {} },
        Date: VirtualDate, AbortController, setTimeout: setTimer, clearTimeout: clearTimer,
        navigator: { geolocation }, addEventListener() {},
        document: {
            readyState: 'loading', getElementById: element, querySelector: () => null, addEventListener() {},
            createElement: () => ({ style: {}, textContent: '', setAttribute() {} }),
            createTextNode: (text) => ({ textContent: String(text) }),
        },
    };
    sandbox.window = sandbox;
    sandbox.__QR_VERIFY_CONFIG__ = {
        qrToken: 'token', classroomLat: LAT, classroomLng: LNG, radiusMeters: 50,
        gpsVerificationEnabled: true, hasFingerprint: true, pageStatus: 'ready',
    };
    vm.createContext(sandbox);
    vm.runInContext(samplerSource, sandbox);
    return { sandbox, elements, run, elapsed: () => (now - 1.8e12) / 1000 };
}

async function runVerifyPage(sensor) {
    const world = createWorld(sensor);
    vm.runInContext(verifySource, world.sandbox);
    let accepted = false;
    world.sandbox.startBiometric = () => { accepted = true; };
    world.sandbox.startGPS();
    await world.run(45000, () => accepted || world.elements.retryFpBtn?.style.display === 'flex');
    return { accepted, seconds: world.elapsed(), title: world.elements.vTitle.textContent };
}

const singleFix = (seconds, north, acc) => (_, index) => (index === 0 ? { delay: seconds, north, acc } : null);

for (const seconds of [1, 2.9, 3.1, 4, 4.9, 8]) {
    test(`verify page accepts one good inside fix that arrives after ${seconds}s on a phone that then goes quiet`, async () => {
        const result = await runVerifyPage(singleFix(seconds, 10, 10));
        assert.equal(result.accepted, true, result.title);
        assert.ok(result.seconds <= seconds + 4.5, `took ${result.seconds}s`);
    });
}

test('verify page still refuses late fixes that are outside, at the edge, too weak or in disagreement', async () => {
    assert.equal((await runVerifyPage(singleFix(4, 120, 10))).accepted, false);
    assert.equal((await runVerifyPage(singleFix(4, 45, 10))).accepted, false);
    assert.equal((await runVerifyPage(singleFix(4, 0, 51))).accepted, false);
    // One inside reading and one 150 m away, both late: never pick the convenient one.
    const disagreeing = (_, index) => (index === 0 ? { delay: 4, north: 10, acc: 10 } : (index === 1 ? { delay: 1, north: 160, acc: 10 } : null));
    assert.equal((await runVerifyPage(disagreeing)).accepted, false);
});

function openScanner(sensor) {
    const world = createWorld(sensor);
    const start = scannerBlade.indexOf('function startContinuousLocationWatch()');
    const end = scannerBlade.indexOf('// Location watch starts cleanly');
    assert.ok(start > 0 && end > start);
    vm.runInContext(`
        let studentGeoCoords = null, studentGeoTimestamp = 0, studentGeoSamples = [], studentGeoPromise = null;
        let studentGeoRequestSerial = 0, studentGeoAbortController = null, lastStudentGpsError = null, studentLocationWatchId = null;
        const scannerGpsVerificationEnabled = true;
        function updateScannerGpsStatus() {}
        ${scannerBlade.slice(start, end)}
        startContinuousLocationWatch();
        refreshStudentLocation(true);
    `, world.sandbox);
    return world;
}

async function scanAt(world, seconds) {
    await world.run(seconds * 1000);
    let done = false;
    let location = null;
    world.sandbox.acquireScanLocation().then((value) => { location = value; done = true; });
    const before = world.elapsed();
    await world.run(30000, () => done);
    return { location, waited: world.elapsed() - before };
}

test('a scan made while the first fix is still loading gets its own full location wait', async () => {
    // GPS warms up for 6 s after the page opens, the QR is scanned at 4 s.
    const world = openScanner((elapsed) => ({ delay: Math.max(1, 6 - elapsed), north: 10, acc: 12 }));
    const { location, waited } = await scanAt(world, 4);
    assert.ok(location, 'the fix that arrived 2 s after the scan must be used');
    assert.equal(location.acc, 12);
    assert.ok(waited <= 6.1, `waited ${waited}s`);
});

test('a scan with no location signal at all still fails within a bounded time', async () => {
    const { location, waited } = await scanAt(openScanner(() => null), 4);
    assert.equal(location, null);
    assert.ok(waited <= 6.1, `waited ${waited}s`);
});

test('the scan request cannot hang forever on a stalled connection', () => {
    const scanRequest = scannerBlade.slice(scannerBlade.indexOf('route("qr.scan.process")'), scannerBlade.indexOf('function renderScanSuccess'));
    assert.match(scanRequest, /signal: scanRequestController\.signal/);
});
