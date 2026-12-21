const test = require('node:test');
const assert = require('node:assert/strict');
const { readFileSync } = require('node:fs');
const vm = require('node:vm');
const path = require('node:path');

const source = readFileSync(path.resolve(__dirname, '../../public/js/face-camera-capture.js'), 'utf8');

function cameraApi() {
    const context = { navigator: {}, setTimeout, clearTimeout };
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
        width: { ideal: 640, max: 960 },
        height: { ideal: 640, max: 960 },
        frameRate: { ideal: 24, max: 30 },
        resizeMode: { ideal: 'crop-and-scale' },
    });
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
        video: { facingMode: { ideal: 'user' }, width: { ideal: 640 }, height: { ideal: 640 }, frameRate: { ideal: 24 } },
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
