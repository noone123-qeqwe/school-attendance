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
