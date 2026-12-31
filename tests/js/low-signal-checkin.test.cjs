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

test('verify page accepts a phone inside the area with a normal indoor signal', async () => {
    // The area is 50 m here. The error reaches past the edge, but the phone itself is inside.
    for (const [north, acc] of [[26, 40], [45, 10]]) {
        const result = await runVerifyPage(singleFix(4, north, acc));
        assert.equal(result.accepted, true, `${north} m, exact to ${acc} m: ${result.title}`);
    }
});

test('verify page still refuses late fixes that are outside, at the edge, too weak or in disagreement', async () => {
    assert.equal((await runVerifyPage(singleFix(4, 120, 10))).accepted, false);
    assert.equal((await runVerifyPage(singleFix(4, 55, 10))).accepted, false);
    assert.equal((await runVerifyPage(singleFix(4, 60, 40))).accepted, false);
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
        function showLocationProgress() {}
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

function openCamera(sensor) {
    const world = openScanner(sensor);
    vm.runInContext(`
        var isScanInFlight = false, currentScannerMode = 'scan', sent = null;
        async function onQrScanSuccess(text, method, waited) {
            isScanInFlight = true;
            const codeAt = Date.now();
            const location = await acquireScanLocation(waited);
            sent = { text, location, waitedAfterCode: (Date.now() - codeAt) / 1000 };
        }
    `, world.sandbox);
    return world;
}

// The camera reads a code ten times a second from one moment on, for as long as it is in view.
async function pointCameraAt(world, from, seconds = 20) {
    await world.run(from * 1000);
    for (let i = 0; i < seconds * 10 && !world.sandbox.isScanInFlight; i++) {
        world.sandbox.onCameraCode(`code-${Math.floor(world.elapsed() / 15)}`);
        await world.run(100);
    }
    await world.run(20000, () => world.sandbox.sent);
    return world.sandbox.sent;
}

test('the camera keeps reading until the location is good and sends the newest code', async () => {
    const world = openCamera((elapsed) => ({ delay: 1, north: 5, acc: Math.max(8, 60 - elapsed * 3.2) }));
    const result = await pointCameraAt(world, 9);
    assert.ok(result.location.acc <= 12, `used ${result.location.acc} m`);
    assert.equal(result.text, `code-${Math.floor(world.elapsed() / 15)}`);
    assert.equal(result.waitedAfterCode, 0);
});

test('a phone that stops improving or loses the code does not wait for long', async () => {
    const stuck = openCamera(() => ({ delay: 1, north: 5, acc: 22 }));
    const result = await pointCameraAt(stuck, 3);
    assert.equal(result.location.acc >= 22, true);
    assert.ok(stuck.elapsed() - 3 < 5, `took ${stuck.elapsed() - 3}s`);
    const moved = openCamera((elapsed) => ({ delay: 1, north: 5, acc: Math.max(8, 60 - elapsed * 3) }));
    const once = await pointCameraAt(moved, 5, 0.2);
    assert.equal(once.text, 'code-0');
    assert.ok(moved.elapsed() <= 9.5, `took ${moved.elapsed()}s`);
});

test('a location that is already good is sent with the first code', async () => {
    const world = openCamera(() => ({ delay: 1, north: 5, acc: 8 }));
    await pointCameraAt(world, 6);
    assert.ok(world.elapsed() <= 6.2);
});

test('a typed code waits for a better reading, but never long enough to expire', async () => {
    // The phone warms up from 40 m to 8 m; a 40 m reading can never fit in a 25 m area.
    const warmingUp = (elapsed) => ({ delay: 1, north: 5, acc: Math.max(8, 40 - elapsed * 5) });
    for (const seconds of [2, 4]) {
        const { location, waited } = await scanAt(openScanner(warmingUp), seconds);
        assert.ok(location.acc < 40 - seconds * 5, `typed at ${seconds}s used a ${location.acc} m reading`);
        assert.ok(waited <= 4.1, `waited ${waited}s`);
    }
});

test('a good reading is used at once, and a phone that never gets better still finishes', async () => {
    const good = await scanAt(openScanner(() => ({ delay: 1, north: 5, acc: 8 })), 6);
    assert.equal(good.waited, 0);
    const weak = await scanAt(openScanner(() => ({ delay: 1, north: 5, acc: 30 })), 6);
    assert.equal(weak.location.acc >= 30, true);
    assert.ok(weak.waited <= 5.1, `waited ${weak.waited}s`);
});

test('a scan with no location signal at all still fails within a bounded time', async () => {
    const { location, waited } = await scanAt(openScanner(() => null), 4);
    assert.equal(location, null);
    assert.ok(waited <= 6.1, `waited ${waited}s`);
});

// The check after the face scan. The area is 50 m here.
async function lastCheck(sensor) {
    const world = createWorld(sensor);
    vm.runInContext(verifySource, world.sandbox);
    let result = null;
    world.sandbox.getFreshStablePosition().then((value) => { result = value; });
    await world.run(30000, () => result);
    const inside = Boolean(result.fix) && Math.abs(result.fix.lat - LAT) * METERS_PER_DEGREE <= 50 && result.fix.acc <= 50;
    return { inside, seconds: world.elapsed() };
}

test('the check after the face scan keeps measuring while the answer is unclear', async () => {
    const improving = await lastCheck((elapsed) => ({ delay: 1, north: elapsed < 6 ? 60 : 20, acc: elapsed < 6 ? 40 : 12 }));
    assert.equal(improving.inside, true);
    assert.ok(improving.seconds <= 10, `took ${improving.seconds}s`);
    const clear = await lastCheck(() => ({ delay: 1, north: 5, acc: 8 }));
    assert.equal(clear.inside, true);
    assert.ok(clear.seconds <= 2.1, `took ${clear.seconds}s`);
});

test('more time never lets an outside or unclear place in', async () => {
    for (const [fix, limit] of [[{ north: 90, acc: 8 }, 10.1], [{ north: 55, acc: 10 }, 20.1], [{ north: 60, acc: 40 }, 20.1]]) {
        const result = await lastCheck(() => ({ delay: 1, ...fix }));
        assert.equal(result.inside, false);
        assert.ok(result.seconds <= limit, `took ${result.seconds}s`);
    }
});

test('the check after the face scan waits for a phone under trees', async () => {
    const trees = await lastCheck((elapsed) => ({ delay: 1, north: elapsed < 14 ? 60 : 8, acc: elapsed < 14 ? 30 : 14 }));
    assert.equal(trees.inside, true);
    assert.ok(trees.seconds > 10 && trees.seconds <= 20.1, `took ${trees.seconds}s`);
});

// The first scan was refused in a class with a 25 m area. Now the student scans again.
async function scanAgain(sensor, seconds = 40, refusal = 'location_uncertain') {
    const world = openCamera(sensor);
    world.sandbox.refusal = { error_type: refusal, gps_config: { classroom_lat: LAT, classroom_lng: LNG, radius_meters: 25 } };
    vm.runInContext('noteLocationRefusal(refusal)', world.sandbox);
    const result = await pointCameraAt(world, 3, seconds);
    const off = Math.abs(result.location.lat - LAT) * METERS_PER_DEGREE;
    return { inside: off <= 25 && result.location.acc <= 25, held: world.elapsed() - 3, text: result.text, now: world.elapsed() };
}

test('after an unclear result the next scan measures until the phone is in the room', async () => {
    // Fifth floor under trees: 30 m off and only exact to 24 m, then better after 17 s without any step between.
    const trees = (elapsed) => ({ delay: 1, north: elapsed < 17 ? 30 : 6, acc: elapsed < 17 ? 24 : 11 });
    const first = openCamera(trees);
    assert.ok((await pointCameraAt(first, 3)).location.acc > 12);
    const again = await scanAgain(trees);
    assert.equal(again.inside, true);
    assert.ok(again.held <= 25.2, `held ${again.held}s`);
    assert.equal(again.text, `code-${Math.floor(again.now / 15)}`);
    // The phone says it is exact, but it is too far off at first.
    assert.equal((await scanAgain((elapsed) => ({ delay: 1, north: elapsed < 12 ? 30 : 5, acc: 9 }), 40, 'outside_classroom')).inside, true);
});

test('the longer scan ends in time, is quick when the signal is good, and lets nobody in from outside', async () => {
    const good = await scanAgain(() => ({ delay: 1, north: 4, acc: 9 }));
    assert.ok(good.inside && good.held <= 0.5, `held ${good.held}s`);
    for (const fix of [{ north: 60, acc: 8 }, { north: 5, acc: 30 }]) {
        const never = await scanAgain(() => ({ delay: 1, ...fix }));
        assert.equal(never.inside, false);
        assert.ok(never.held <= 25.5, `held ${never.held}s`);
    }
    // Moved away from the code: it is sent while it still works.
    assert.ok((await scanAgain(() => ({ delay: 1, north: 5, acc: 30 }), 0.3)).held <= 3.6);
});

// A teacher saves a room. 25 m is needed.
async function survey(sensor) {
    const world = createWorld(sensor);
    let outcome = null;
    vm.runInContext('GpsSampler.capturePosition({ maxAcceptableAccuracy: 250, ...GpsSampler.roomSurveyOptions(25) })', world.sandbox)
        .then((value) => { outcome = value; });
    await world.run(60000, () => outcome);
    return { acc: outcome.fix?.acc ?? Infinity, off: Math.abs((outcome.fix?.lat ?? 0) - LAT) * METERS_PER_DEGREE, seconds: world.elapsed() };
}

test('a room can be saved in any kind of building, and the time fits the signal', async () => {
    const open = await survey(() => ({ delay: 1, north: 0, acc: 5 }));
    assert.ok(open.acc <= 10 && open.seconds <= 9, JSON.stringify(open));
    const thickWalls = await survey(() => ({ delay: 1, north: 0, acc: 18 }));
    assert.ok(thickWalls.acc <= 25 && thickWalls.seconds >= 20 && thickWalls.seconds <= 22, JSON.stringify(thickWalls));
    // A basement: 90 m at first, good enough only after half a minute. It used to give up at 15 s.
    const basement = await survey((elapsed) => ({ delay: 1, north: elapsed < 28 ? 30 : 2, acc: elapsed < 28 ? 90 - elapsed * 2 : 16 }));
    assert.ok(basement.acc <= 25 && basement.seconds <= 40.1, JSON.stringify(basement));
    assert.ok(basement.off < 10, JSON.stringify(basement));
    const quiet = await survey((_, index) => (index === 0 ? { delay: 1, north: 0, acc: 12 } : null));
    assert.ok(quiet.acc <= 25 && quiet.seconds <= 9.1, JSON.stringify(quiet));
});

test('a room whose signal never gets good enough is not saved as exact', async () => {
    const never = await survey(() => ({ delay: 1, north: 0, acc: 45 }));
    assert.ok(never.acc > 25 && never.seconds <= 40.1, JSON.stringify(never));
    const silent = await survey(() => null);
    assert.equal(silent.acc, Infinity);
    // Readings that jump around are never averaged into a false exact place.
    const jumping = await survey((_, index) => ({ delay: 1, north: index % 2 ? 60 : -60, acc: 40 }));
    assert.ok(jumping.acc > 25, JSON.stringify(jumping));
});

test('the scan request cannot hang forever on a stalled connection', () => {
    const scanRequest = scannerBlade.slice(scannerBlade.indexOf('route("qr.scan.process")'), scannerBlade.indexOf('function renderScanSuccess'));
    assert.match(scanRequest, /signal: scanRequestController\.signal/);
});

test('the class center is averaged from several readings, and a silent phone still finishes', async () => {
    const page = read('resources/views/teacher/qr.blade.php');
    const options = page.slice(page.indexOf('return window.GpsSampler.capturePosition({'), page.indexOf('}).then(async (result) => {'))
        .replace('return window.GpsSampler.capturePosition(', '').replace(/signal:.*\n/, '') + '}';
    assert.doesNotMatch(options, /singleImmediateAccuracy/);
    const capture = async (sensor) => {
        const world = createWorld(sensor);
        let outcome = null;
        vm.runInContext(`(() => { const patient = true, survey = null, TEACHER_MAX_INDOOR_ACCURACY_METERS = 250; return GpsSampler.capturePosition(${options}); })()`, world.sandbox)
            .then((value) => { outcome = value; });
        await world.run(20000, () => outcome);
        return { outcome, waited: world.elapsed() };
    };
    // The first reading claims 3 m but is 12 m off; the rest are right.
    const jumpy = await capture((_, index) => ({ delay: 1, north: index === 0 ? 12 : 0, acc: index === 0 ? 3 : 5 }));
    assert.ok(jumpy.outcome.fix.sampleCount >= 7);
    assert.ok(Math.abs(jumpy.outcome.fix.lat - LAT) * METERS_PER_DEGREE < 3);
    const silent = await capture((_, index) => (index === 0 ? { delay: 1, north: 0, acc: 6 } : null));
    assert.equal(silent.outcome.ok, true);
    assert.ok(silent.waited <= 9.1);
});
