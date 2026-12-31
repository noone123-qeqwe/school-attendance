const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');

const GpsSampler = require('../../public/js/gps-sampler.js');

test('isNullIsland and normalizeSample reject (0,0) and near-zero coordinates', () => {
    assert.equal(GpsSampler.isNullIsland(0, 0), true);
    assert.equal(GpsSampler.isNullIsland(0.00005, -0.00005), true);
    assert.equal(GpsSampler.isNullIsland(NaN, 123.6), true);
    assert.equal(GpsSampler.isNullIsland(12.37186, 123.62011), false);

    const now = Date.now();
    assert.equal(
        GpsSampler.normalizeSample({ coords: { latitude: 0, longitude: 0, accuracy: 8 }, timestamp: now }),
        null
    );
    assert.equal(
        GpsSampler.normalizeSample({ coords: { latitude: 0.00005, longitude: 0.00005, accuracy: 8 }, timestamp: now }),
        null
    );

    // Valid sample normalizes cleanly (including unmistakably swapped impossible latitude > 90)
    const swapped = GpsSampler.normalizeSample({
        coords: { latitude: 123.62011, longitude: 12.37186, accuracy: 12 },
        timestamp: now,
    });
    assert.ok(swapped);
    assert.equal(swapped.lat, 12.37186);
    assert.equal(swapped.lng, 123.62011);
});

test('distanceMeters matches IUGG sphere Haversine parity with PHP LocationIntegrityService', () => {
    // 1 degree of latitude on R=6,371,000m sphere = pi/180 * 6371000 = 111194.92664m
    const degLat = GpsSampler.distanceMeters(12.0, 123.0, 13.0, 123.0);
    assert.ok(Math.abs(degLat - 111194.92664) < 0.01);

    // Zero distance for identical points
    assert.equal(GpsSampler.distanceMeters(12.37186, 123.62011, 12.37186, 123.62011), 0);

    // ~50m offset north at 12.37186N
    const d50 = GpsSampler.distanceMeters(12.37186, 123.62011, 12.37231, 123.62011);
    assert.ok(d50 > 49.5 && d50 < 50.5);
});

test('near distances follow the true shape of the earth and read well', () => {
    // Reference values from the Vincenty formula on WGS84.
    assert.ok(Math.abs(GpsSampler.distanceMeters(12.37186, 123.62011, 12.37206, 123.62011) - 22.125) < 0.005);
    assert.ok(Math.abs(GpsSampler.distanceMeters(12.37186, 123.62011, 12.37186, 123.62034) - 25.013) < 0.005);
    assert.ok(Math.abs(GpsSampler.distanceMeters(12.33, 123.66, 12.19, 123.84) - 24967.434) < 0.1);
    assert.deepEqual([18.4, 999.6, 25135].map(GpsSampler.distanceText), ['18 m', '1.0 km', '25.1 km']);
});

test('fuseCluster drops distant outlier and does not artificially deflate uncertainty below best sensor fix', () => {
    const now = Date.now();
    const samples = [
        { lat: 12.37186, lng: 123.62011, acc: 10, timestamp: now - 1000 },
        { lat: 12.37187, lng: 123.62012, acc: 12, timestamp: now - 500 },
        { lat: 12.37500, lng: 123.62500, acc: 15, timestamp: now }, // ~640m outlier
    ];

    const est = GpsSampler.fuseCluster(samples, { maxSpreadMeters: 60 });
    assert.ok(est);
    assert.equal(est.clustered, true);
    assert.equal(est.sampleCount, 2);
    assert.ok(est.acc >= 10);
    assert.ok(GpsSampler.distanceMeters(est.lat, est.lng, 12.37186, 123.62011) < 3);
});

test('capturePosition called with no arguments never throws TypeError on undefined options.signal', async () => {
    const result = await GpsSampler.capturePosition();
    assert.equal(result.ok, false);
    assert.equal(result.reason, 'unsupported');
});

test('capturePosition prunes stale readings that expire before settle completes', async () => {
    const now = Date.now();
    const mockGeo = {
        watchPosition(onSuccess) {
            // Sample 1 is already 190ms old with maxAgeMs = 200ms -> will expire during settle!
            onSuccess({
                coords: { latitude: 12.37186, longitude: 123.62011, accuracy: 18 },
                timestamp: now - 190,
            });
            setTimeout(() => {
                onSuccess({
                    coords: { latitude: 12.37187, longitude: 123.62011, accuracy: 20 },
                    timestamp: Date.now(),
                });
            }, 60);
            return 1;
        },
        clearWatch() {},
    };

    const result = await GpsSampler.capturePosition({
        geolocation: mockGeo,
        timeoutMs: 300,
        settleMs: 120,
        maxAgeMs: 200,
        minClusterSamples: 2,
        allowSingleFallback: true,
        targetAccuracy: 5,
    });

    assert.equal(result.ok, true);
    // Sample 1 expired before sample 2 arrived at t+60ms (age 250ms > 200ms), so only sample 2 remains
    assert.equal(result.sampleCount, 1);
    assert.equal(result.fix.lat, 12.37187);
});

test('qr-verify.js never passes raw HTML <i> icon markup inside showMsg text strings', () => {
    const qrVerifySource = fs.readFileSync(path.resolve(__dirname, '../../public/js/qr-verify.js'), 'utf8');
    assert.equal(/showMsg\([^)]*<i\s+class=/i.test(qrVerifySource), false);
});

test('capturePosition does not prematurely abort via settleTimer before minClusterSamples arrive when allowSingleFallback is false', async () => {
    const mockGeo = {
        watchPosition(onSuccess) {
            onSuccess({
                coords: { latitude: 12.37186, longitude: 123.62011, accuracy: 22 },
                timestamp: Date.now(),
            });
            setTimeout(() => {
                onSuccess({
                    coords: { latitude: 12.37187, longitude: 123.62011, accuracy: 20 },
                    timestamp: Date.now(),
                });
            }, 90);
            return 1;
        },
        clearWatch() {},
    };

    const result = await GpsSampler.capturePosition({
        geolocation: mockGeo,
        timeoutMs: 300,
        settleMs: 30,
        maxAgeMs: 5000,
        minClusterSamples: 2,
        allowSingleFallback: false,
        targetAccuracy: 5,
    });

    assert.equal(result.ok, true);
    assert.equal(result.sampleCount, 2);
    assert.equal(result.reason, 'clustered');
});

test('capturePosition prunes stale bestCoarseSample before timeout coarse_fallback', async () => {
    const startTs = Date.now();
    const mockGeo = {
        watchPosition(onSuccess) {
            // Coarse sample aged 140ms with maxAgeMs=160ms expires before timeoutMs=90ms completes!
            onSuccess({
                coords: { latitude: 12.37186, longitude: 123.62011, accuracy: 120 },
                timestamp: startTs - 140,
            });
            return 1;
        },
        clearWatch() {},
    };

    const result = await GpsSampler.capturePosition({
        geolocation: mockGeo,
        timeoutMs: 90,
        settleMs: 30,
        maxAgeMs: 160,
        maxAcceptableAccuracy: 50,
        fallbackToBestCoarse: true,
    });

    assert.equal(result.ok, false);
    assert.equal(result.fix, null);
});

test('normalizeCoordinates and isNullIsland reject null, empty strings, and booleans instead of coercing to 0', () => {
    assert.equal(GpsSampler.normalizeCoordinates(null, 123.62011), null);
    assert.equal(GpsSampler.normalizeCoordinates('', 123.62011), null);
    assert.equal(GpsSampler.normalizeCoordinates(false, 123.62011), null);
    assert.equal(GpsSampler.normalizeCoordinates(12.37186, null), null);
    assert.equal(GpsSampler.isNullIsland(null, 123.62011), true);
    assert.equal(GpsSampler.normalizeSample({ coords: { latitude: null, longitude: 123.62011, accuracy: 10 }, timestamp: Date.now() }), null);
});

test('qr-verify.js accepts a stationary single consistent fix at fastFallbackTimer, rejects disagreeing fixes, and displays boundary metrics', () => {
    const fs = require('node:fs');
    const path = require('node:path');
    const vm = require('node:vm');

    const source = fs.readFileSync(path.join(__dirname, '../../public/js/qr-verify.js'), 'utf8');

    function createQrVerifyHarness(watchImpl) {
        const elements = {};
        const makeEl = (id) => {
            const el = {
                id,
                value: '',
                textContent: '',
                innerHTML: '',
                className: '',
                style: {},
                children: [],
                dataset: {},
                onclick: null,
                setAttribute() {},
                addEventListener() {},
                replaceChildren() { this.children = []; this.textContent = ''; },
                appendChild(child) {
                    this.children.push(child);
                    if (child && typeof child.textContent === 'string') {
                        this.textContent += child.textContent;
                    }
                },
            };
            elements[id] = el;
            return el;
        };

        ['vIcon', 'vTitle', 'vSub', 'vMsg', 'retryFpBtn', 'latInput', 'lngInput', 'accuracyInput', 'dot2', 'dot3', 'line2', 'faceScanArea'].forEach(makeEl);

        const scheduled = [];
        const cleared = new Set();
        let nextTimerId = 1;

        const sandbox = {
            console: { log() {}, debug() {}, warn() {}, error() {} },
            Date,
            Math,
            Number,
            Boolean,
            String,
            Infinity,
            NaN,
            setTimeout(fn, ms) {
                const id = nextTimerId++;
                scheduled.push({ id, fn, ms });
                return id;
            },
            clearTimeout(id) { cleared.add(id); },
            document: {
                getElementById(id) { return elements[id] || makeEl(id); },
                querySelector() { return null; },
                addEventListener() {},
                createElement(tag) {
                    return { tagName: tag, className: '', style: {}, textContent: '', setAttribute() {} };
                },
                createTextNode(text) { return { textContent: String(text) }; },
            },
            navigator: {
                geolocation: {
                    watchPosition: watchImpl,
                    clearWatch() {},
                },
            },
            window: null,
        };
        sandbox.window = sandbox;
        sandbox.GpsSampler = GpsSampler;
        sandbox.addEventListener = () => {};
        sandbox.__QR_VERIFY_CONFIG__ = {
            studentNumber: '2026-0001',
            qrToken: 'tok-test',
            csrfToken: 'csrf-test',
            classroomLat: 12.37186,
            classroomLng: 123.62011,
            radiusMeters: 50,
            gpsVerificationEnabled: true,
            hasFaceMethod: false,
            hasFingerprint: true,
            pageStatus: 'ready',
        };

        vm.runInNewContext(source, sandbox);
        // Prevent biometric step from needing full WebAuthn DOM
        sandbox.startBiometric = () => {};
        return { sandbox, elements, scheduled, cleared };
    }

    // 1. Stationary phone: 1 clean fix (12m inside 50m radius) accepted by 3s fastFallbackTimer
    const h1 = createQrVerifyHarness((onSuccess) => {
        onSuccess({
            coords: { latitude: 12.37190, longitude: 123.62011, accuracy: 12 },
            timestamp: Date.now(),
        });
        return 101;
    });
    h1.sandbox.startGPS();
    const fastTimer1 = h1.scheduled.find(t => t.ms === 3000 && !h1.cleared.has(t.id));
    assert.ok(fastTimer1, 'fastFallbackTimer should be scheduled at 3000ms');
    fastTimer1.fn();
    assert.equal(h1.elements.vTitle.textContent, 'Inside Classroom');
    assert.equal(Number(h1.elements.accuracyInput.value), 12);

    // 2. Two disagreeing readings (~150m apart) must NOT be accepted by fastFallbackTimer
    const h2 = createQrVerifyHarness((onSuccess) => {
        const now = Date.now();
        onSuccess({ coords: { latitude: 12.37186, longitude: 123.62011, accuracy: 10 }, timestamp: now });
        onSuccess({ coords: { latitude: 12.37320, longitude: 123.62011, accuracy: 10 }, timestamp: now + 500 });
        return 102;
    });
    h2.sandbox.startGPS();
    const fastTimer2 = h2.scheduled.find(t => t.ms === 3000 && !h2.cleared.has(t.id));
    assert.ok(fastTimer2);
    fastTimer2.fn();
    assert.notEqual(h2.elements.vTitle.textContent, 'Inside Classroom');

    // 3. An unclear place is explained in plain words, without the phone's possible error.
    const shown = [];
    h1.sandbox.showMsg = (type, text) => shown.push(text);
    h1.sandbox.showLocationUncertainError(38, 60);
    h1.sandbox.showLocationUncertainError(58, 22);
    assert.match(shown[0], /cannot find your exact place in here\. Move near a window/);
    assert.match(shown[1], /about 58 m from the room\. You must be within 50 m\. Go inside/);
    assert.doesNotMatch(shown.join(), /±|GPS/);

    // 4. syncGeofenceConfig updates live radius and scaled accuracy ceiling dynamically
    h1.sandbox.syncGeofenceConfig({
        gps_verification_enabled: true,
        classroom_lat: 12.37200,
        classroom_lng: 123.62020,
        radius_meters: 100,
    });
    assert.equal(h1.sandbox.RADIUS_METERS, 100);
    assert.equal(h1.sandbox.GPS_MAX_ACCEPTABLE_ACCURACY, 65);
    assert.equal(h1.sandbox.CLASSROOM_LAT, 12.372);
});

test('gps-sampler rounds fractional timestamps, accepts Android GNSS +8s clock skew, and decouples continuous watch staleAfterMs from maxAgeMs', () => {
    const now = Date.now();
    // Fractional WebView timestamps round cleanly; boolean/empty timestamps rejected
    const sample = GpsSampler.normalizeSample({
        coords: { latitude: 12.37186, longitude: 123.62011, accuracy: 12 },
        timestamp: now + 0.6,
    });
    assert.equal(sample.timestamp, Math.round(now + 0.6));
    assert.equal(GpsSampler.normalizeSample({ coords: { latitude: 12.37186, longitude: 123.62011, accuracy: 12 }, timestamp: '' }), null);
    assert.equal(GpsSampler.normalizeSample({ coords: { latitude: 12.37186, longitude: 123.62011, accuracy: 12 }, timestamp: false }), null);

    // +8s ahead GNSS timestamp is valid under default 10s clock-skew tolerance; +12s ahead rejected
    assert.equal(GpsSampler.isValidSample({ coords: { latitude: 12.37186, longitude: 123.62011, accuracy: 12 }, timestamp: now + 8000 }, { nowMs: now }), true);
    assert.equal(GpsSampler.isValidSample({ coords: { latitude: 12.37186, longitude: 123.62011, accuracy: 12 }, timestamp: now + 12000 }, { nowMs: now }), false);

    // shouldReplaceContinuousFix refreshes timestamp after 4s even when candidate timestamp lags Date.now() by 6s
    const current = { lat: 12.37186, lng: 123.62011, acc: 10, timestamp: now - 11000 };
    const candidate = { lat: 12.37187, lng: 123.62011, acc: 18, timestamp: now - 6000 };
    assert.equal(
        GpsSampler.shouldReplaceContinuousFix(current, candidate, {
            nowMs: now,
            staleAfterMs: 4000,
            maxAgeMs: 12000,
            maxAcceptableAccuracy: 50,
        }),
        true
    );
});

test('teacher automatic geofence capture accepts ±132m indoor Wi-Fi fix, locks ±20m immediately, and rejects ±350m IP fix', async () => {
    const teacherOptions = {
        timeoutMs: 400,
        settleMs: 60,
        targetAccuracy: 25,
        singleImmediateAccuracy: 25,
        maxAcceptableAccuracy: 250,
        minClusterSamples: 2,
        allowSingleFallback: true,
        requireClusterIfDisagreeing: false,
        maxSamples: 5,
    };

    // 1. ±132m indoor laptop Wi-Fi fix resolves cleanly via settleTimer
    const wifiGeo = {
        watchPosition(onSuccess) {
            setTimeout(() => onSuccess({
                coords: { latitude: 12.37186, longitude: 123.62011, accuracy: 132 },
                timestamp: Date.now(),
            }), 15);
            return 1;
        },
        clearWatch() {},
    };
    const wifiRes = await GpsSampler.capturePosition({ ...teacherOptions, geolocation: wifiGeo });
    assert.equal(wifiRes.ok, true);
    assert.equal(wifiRes.fix.acc, 132);

    // 2. ±20m precise GPS fix resolves immediately via singleImmediateAccuracy
    const gpsGeo = {
        watchPosition(onSuccess) {
            onSuccess({
                coords: { latitude: 12.37186, longitude: 123.62011, accuracy: 20 },
                timestamp: Date.now(),
            });
            return 2;
        },
        clearWatch() {},
    };
    const gpsRes = await GpsSampler.capturePosition({ ...teacherOptions, geolocation: gpsGeo });
    assert.equal(gpsRes.ok, true);
    assert.equal(gpsRes.reason, 'immediate');
    assert.equal(gpsRes.fix.acc, 20);

    // 3. ±350m coarse IP fix is rejected (> 250m ceiling)
    const ipGeo = {
        watchPosition(onSuccess) {
            setTimeout(() => onSuccess({
                coords: { latitude: 12.37186, longitude: 123.62011, accuracy: 350 },
                timestamp: Date.now(),
            }), 15);
            return 3;
        },
        clearWatch() {},
    };
    const ipRes = await GpsSampler.capturePosition({ ...teacherOptions, geolocation: ipGeo });
    assert.equal(ipRes.ok, false);
    assert.equal(ipRes.reason, 'low_accuracy');
});

test('a device whose exact request fails uses its Wi-Fi location, and every watch is stopped', async () => {
    const open = new Set();
    let next = 1;
    const geolocation = {
        watchPosition(onSuccess, onError, options) {
            const id = next++;
            open.add(id);
            setTimeout(() => (options.enableHighAccuracy
                ? onError({ code: 2 })
                : onSuccess({ coords: { latitude: 12.37186, longitude: 123.62011, accuracy: 28 }, timestamp: Date.now() })), 5);
            return id;
        },
        clearWatch(id) { open.delete(id); },
    };
    const result = await GpsSampler.capturePosition({ geolocation, timeoutMs: 500, settleMs: 30 });
    assert.equal(result.ok, true);
    assert.equal(result.fix.acc, 28);
    assert.equal(open.size, 0);
});

test('locationAdvice names the right setting for each kind of device', () => {
    const advice = (userAgent, accuracy, inApp = false, maxTouchPoints = 5) => GpsSampler.locationAdvice(accuracy, { inApp, navigator: { userAgent, maxTouchPoints } });
    const android = 'Mozilla/5.0 (Linux; Android 14) Chrome/130 Mobile';
    assert.match(advice(android, 2000, true), /this app, Permissions, Location, and turn on Use precise location/);
    assert.match(advice(android, 2000), /your browser, Permissions/);
    assert.match(advice('Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) Safari', 4000), /Precise Location/);
    assert.match(advice('Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15) Safari', 4000), /Precise Location/);
    assert.match(advice('Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15) Safari', 126, false, 0), /computer/);
    assert.match(advice('Mozilla/5.0 (Windows NT 10.0) Chrome/130', 126, false, 0), /Use a phone/);
    assert.equal(advice(android, 80), null);
    assert.equal(advice('Mozilla/5.0 (Windows NT 10.0) Chrome/130', 30, false, 0), null);
    assert.equal(advice(android, null), null);
});

test('a room is set by a phone that goes quiet or has a wrong clock', async () => {
    const survey = (readings, skew = 0) => {
        const timers = [];
        const startedAt = Date.now();
        return GpsSampler.capturePosition({
            ...GpsSampler.roomSurveyOptions(25),
            timeoutMs: 1500,
            settleMs: 40,
            recheckMs: 10,
            isConclusive: () => Date.now() - startedAt >= 120,
            allowSingleFallback: true,
            geolocation: {
                watchPosition(onSuccess) {
                    for (let i = 0; i < readings; i++) {
                        timers.push(setTimeout(() => onSuccess({ coords: { latitude: 12.3718 + i * 1e-6, longitude: 123.6201, accuracy: 18 }, timestamp: Date.now() + skew }), 5 + i * 5));
                    }
                    return 1;
                },
                clearWatch() { timers.forEach(clearTimeout); },
            },
        }).then((result) => ({ ...result, took: Date.now() - startedAt }));
    };
    for (const skew of [0, 60000, -60000]) {
        const result = await survey(4, skew);
        assert.equal(result.ok, true);
        assert.equal(result.fix.acc, 18);
        assert.ok(result.took < 1000, 'it does not wait for the time limit');
        assert.ok(Math.abs(Date.now() - result.fix.timestamp) < 1500, 'the age is measured on the phone');
    }
    assert.ok(GpsSampler.roomSurveyOptions(25).maxAgeMs >= 40000);
});
