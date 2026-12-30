const test = require('node:test');
const assert = require('node:assert/strict');
const { readFileSync } = require('node:fs');
const vm = require('node:vm');
const path = require('node:path');

const source = readFileSync(path.resolve(__dirname, '../../public/js/face-camera-capture.js'), 'utf8');

function cameraApi(diagnostics = 'off', extra = {}) {
    const context = { ...extra, navigator: {}, setTimeout, clearTimeout, document: { currentScript: { dataset: { diagnostics } } } };
    vm.createContext(context);
    vm.runInContext(source, context);
    return context.FaceCameraCapture;
}

test('face camera requests a front-facing, bounded preview at a stable frame rate', () => {
    const api = cameraApi();
    const request = api.constraints();
    assert.equal(request.audio, false);
    assert.deepEqual(JSON.parse(JSON.stringify(request.video)), {
        facingMode: { ideal: 'user' },
        width: { ideal: 1280, max: 1920 },
        height: { ideal: 720, max: 1920 },
        frameRate: { ideal: 30, max: 30 },
        resizeMode: { ideal: 'none' },
    });
});

test('phones ask for the full 4:3 sensor so the picture shows more around the face', () => {
    const height = fine => cameraApi('off', { matchMedia: () => ({ matches: fine }) }).constraints().video.height.ideal;
    assert.equal(height(false), 960);
    assert.equal(height(true), 720);
});

test('overconstrained camera settings retry with compatible ideal-only sizing', async () => {
    const api = cameraApi();
    const requests = [];
    const stream = { id: 'ready' };
    const result = await api.open({ getUserMedia: async options => {
        requests.push(options);
        if (requests.length === 1) {
            const error = new Error('constraint rejected');
            error.name = 'OverconstrainedError';
            throw error;
        }
        return stream;
    } });
    assert.equal(result, stream);
    assert.equal(requests.length, 2);
    assert.deepEqual(JSON.parse(JSON.stringify(requests[1])), {
        audio: false,
        video: { facingMode: { ideal: 'user' }, width: { ideal: 1280 }, height: { ideal: 720 }, frameRate: { ideal: 24 } },
    });
});

test('permission failures remain actionable and do not trigger another camera request', async () => {
    const api = cameraApi();
    const denied = new Error('permission denied');
    denied.name = 'NotAllowedError';
    let calls = 0;
    await assert.rejects(api.open({ getUserMedia: async () => { calls++; throw denied; } }), error => error === denied);
    assert.equal(calls, 1);
});

test('autofocus is requested only when the active camera supports continuous focus', async () => {
    const api = cameraApi();
    let applied = null;
    assert.equal(await api.requestContinuousAutofocus({
        getCapabilities: () => ({ focusMode: ['manual', 'continuous'] }),
        applyConstraints: async value => { applied = value; },
    }), true);
    assert.deepEqual(JSON.parse(JSON.stringify(applied)), { advanced: [{ focusMode: 'continuous' }] });
    assert.equal(await api.requestContinuousAutofocus({
        getCapabilities: () => ({ focusMode: ['manual'] }),
        applyConstraints: async () => assert.fail('autofocus should not be requested'),
    }), false);
});

test('slow autofocus never holds capture startup open', async () => {
    const api = cameraApi();
    const supported = { getCapabilities: () => ({ focusMode: ['continuous'] }), applyConstraints: () => new Promise(() => {}) };
    assert.equal(await api.requestContinuousAutofocus(supported, 10), false);
});

test('camera diagnostics are opt-in, never retain permission errors or device IDs', async () => {
    const unavailable = { getUserMedia: async () => { throw new Error('private details'); } };
    const disabled = cameraApi();
    await assert.rejects(disabled.open(unavailable));
    assert.equal(disabled.diagnostics(), null);
    const api = cameraApi('on');
    await assert.rejects(api.open(unavailable));
    assert.deepEqual({ ...api.diagnostics() }, { status: 'CAMERA_INITIALIZATION_FAILED' });
    const track = { getSettings: () => ({ width: 720, height: 1280, frameRate: 30, deviceId: 'private' }) };
    await api.open({ getUserMedia: async () => ({ getVideoTracks: () => [track] }) });
    assert.deepEqual({ ...api.diagnostics() }, { status: 'READY', width: 720, height: 1280, frameRate: 30 });
});

test('continuous exposure and white balance respect advertised camera modes', async () => {
    let applied;
    await cameraApi().requestContinuousAutofocus({
        getCapabilities: () => ({ focusMode: ['fixed'], exposureMode: ['continuous'], whiteBalanceMode: ['continuous'] }),
        applyConstraints: async request => { applied = request; },
    });
    assert.deepEqual(JSON.parse(JSON.stringify(applied.advanced)), [{ whiteBalanceMode: 'continuous' }, { exposureMode: 'continuous' }]);
});

test('progressive VGA and bare front-camera fallbacks open older webcams and inspectCameraTrack classifies hardware tiers', async () => {
    const api = cameraApi();
    const requests = [];
    const stream = { id: 'sd-cam' };
    const result = await api.open({
        getUserMedia: async options => {
            requests.push(JSON.parse(JSON.stringify(options)));
            if (requests.length < 4) {
                const err = new Error('overconstrained');
                err.name = 'OverconstrainedError';
                throw err;
            }
            return stream;
        },
    });
    assert.equal(result, stream);
    assert.equal(requests.length, 4);
    assert.deepEqual(requests[2], { audio: false, video: { facingMode: { ideal: 'user' }, width: { ideal: 640 }, height: { ideal: 480 } } });
    assert.deepEqual(requests[3], { audio: false, video: { facingMode: { ideal: 'user' } } });

    const fhd = api.inspectCameraTrack({
        getSettings: () => ({ width: 1920, height: 1080, frameRate: 30 }),
        getCapabilities: () => ({ focusMode: ['continuous', 'manual'] }),
    });
    assert.equal(fhd.resolutionTier, 'fhd');
    assert.equal(fhd.fpsTier, 'high');
    assert.equal(fhd.fixedFocus, false);

    const vgaFixed = api.inspectCameraTrack({
        getSettings: () => ({ width: 640, height: 480, frameRate: 15 }),
        getCapabilities: () => ({ focusMode: ['fixed'] }),
    });
    assert.equal(vgaFixed.resolutionTier, 'vga');
    assert.equal(vgaFixed.fpsTier, 'low');
    assert.equal(vgaFixed.fixedFocus, true);

    const sdCam = api.inspectCameraTrack({
        getSettings: () => ({ width: 480, height: 360, frameRate: 12 }),
        getCapabilities: () => ({}),
    });
    assert.equal(sdCam.resolutionTier, 'sd');
    assert.equal(sdCam.fpsTier, 'low');
});

test('a camera with slow HD steps down once to smooth VGA and other cameras are left alone', async () => {
    const api = cameraApi();
    const open = async (settings, capabilities, apply) => {
        const requests = [];
        const track = {
            getSettings: () => settings, getCapabilities: () => capabilities, stop() {},
            applyConstraints: async request => { requests.push(request); await apply?.(); },
        };
        const stream = { getTracks: () => [track], getVideoTracks: () => [track] };
        assert.equal(await api.open({ getUserMedia: async () => stream }), stream);
        return JSON.parse(JSON.stringify(requests));
    };
    const slowHd = { width: 1280, height: 720, frameRate: 10 };
    assert.deepEqual(await open(slowHd, { frameRate: { max: 30 } }), [{
        facingMode: { ideal: 'user' }, width: { ideal: 640 }, height: { ideal: 480 }, frameRate: { ideal: 30 },
    }]);
    // A rejected change keeps the original stream.
    assert.equal((await open(slowHd, {}, async () => { throw new Error('unsupported'); })).length, 1);
    assert.deepEqual(await open({ width: 1280, height: 720, frameRate: 30 }, {}), []);
    assert.deepEqual(await open({ width: 640, height: 480, frameRate: 10 }, {}), []);
    assert.deepEqual(await open(slowHd, { frameRate: { max: 15 } }), []);
    assert.deepEqual(await open({}, {}), []);
});
