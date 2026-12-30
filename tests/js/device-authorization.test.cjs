'use strict';

const test = require('node:test');
const assert = require('node:assert/strict');
const { readFileSync } = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const source = readFileSync(path.resolve(__dirname, '../../public/js/device-authorization.js'), 'utf8');

function createHarness({ faceVerifyHandler, guidanceOverrides = {} } = {}) {
    const elements = new Map();

    function makeEl(id, extra = {}) {
        const listeners = new Map();
        const classes = new Set();
        const el = {
            id,
            hidden: false,
            disabled: false,
            value: '',
            textContent: '',
            className: '',
            width: 0,
            srcObject: null,
            dataset: {},
            style: {},
            parentElement: {},
            classList: {
                add: c => classes.add(c),
                remove: c => classes.delete(c),
                contains: c => classes.has(c),
                toggle(c, force) {
                    if (force === undefined) {
                        if (classes.has(c)) { classes.delete(c); return false; }
                        classes.add(c); return true;
                    }
                    if (force) classes.add(c); else classes.delete(c);
                    return Boolean(force);
                },
            },
            addEventListener(type, fn) {
                if (!listeners.has(type)) listeners.set(type, []);
                listeners.get(type).push(fn);
            },
            click() {
                for (const fn of (listeners.get('click') || [])) fn({ preventDefault() {} });
            },
            play() { return Promise.resolve(); },
            focus() {},
            ...extra,
        };
        elements.set(id, el);
        return el;
    }

    const config = {
        faceVerified: false,
        faceReady: true,
        methods: null,
        faceGuidanceUrl: '/build/guidance.js',
        routes: {
            faceOptions: '/device-authorization/face/options',
            faceChunk: '/device-authorization/face/chunk',
            faceVerify: '/device-authorization/face/verify',
            otpSend: '/device-authorization/otp/send',
            otpVerify: '/device-authorization/otp/verify',
            recoveryVerify: '/device-authorization/recovery/verify',
            complete: '/device-authorization/complete',
        },
    };

    makeEl('deviceAuthApp', { dataset: { config: JSON.stringify(config) } });
    for (const id of [
        'daScreenIntro', 'daScreenFace', 'daScreenMethods', 'daScreenOtp', 'daScreenRecovery',
        'daStep1', 'daStep2', 'daStep3',
        'daFaceAlert', 'daMethodAlert', 'daOtpAlert', 'daRecoveryAlert',
        'deviceAuthVideo', 'deviceAuthCanvas', 'deviceAuthOvalGuide',
        'daCameraStatusDot', 'daCameraStatusText', 'daFaceProgressLabel',
        'daFaceLivenessStatus', 'daFaceProgressFill', 'daRetryFaceBtn', 'deviceAuthLight',
        'daContinueFaceBtn', 'daSelectSmsBtn', 'daSelectEmailBtn', 'daSelectRecoveryBtn',
        'daSmsMethodSub', 'daEmailMethodSub', 'daRecoveryMethodSub',
        'daOtpHeading', 'daOtpSubtitle', 'daOtpSendBtn', 'daOtpVerifySection',
        'daOtpInput', 'daOtpVerifyBtn', 'daOtpResendBtn', 'daOtpExpiryText', 'daOtpCooldownText',
        'daRecoveryInput', 'daRecoveryVerifyBtn',
    ]) {
        makeEl(id);
    }

    let trackStopped = false;
    let trackStopCount = 0;
    const fakeStream = {
        getTracks: () => [{
            stop() {
                trackStopped = true;
                trackStopCount += 1;
            },
        }],
        getVideoTracks: () => [{}],
    };

    const fetchCalls = [];
    const guidanceCalls = {
        captureOpts: null,
        buildPayloadOpts: null,
    };

    const sampleMethods = {
        sms: { has_contact: true, service_ready: true, available: true, masked: '1234' },
        email: { has_contact: true, service_ready: true, available: true, masked: 'i***@gmail.com' },
        recovery_code: { available: true, remaining_count: 5 },
    };

    const guidanceModule = {
        async acquireDetector() { return { detect() {} }; },
        createChunkStreamer() {
            return {
                enqueue() {},
                abort() {},
                async buildFinalPayload(frames) { return { live_frames: frames }; },
            };
        },
        async captureSequence(opts) {
            guidanceCalls.captureOpts = opts;
            opts.onGuide?.('Hold still', 'valid', 'Hold still');
            opts.onProgress?.(5);
            return ['f0', 'f1', 'f2', 'f3', 'f4'];
        },
        async buildFaceLoginPayload({ frames, streamer, startedAt, minElapsedMs, signal }) {
            guidanceCalls.buildPayloadOpts = { frames, startedAt, minElapsedMs, aborted: signal.aborted };
            assert.equal(signal.aborted, false, 'signal must not be aborted before buildFaceLoginPayload');
            assert.equal(trackStopped, true, 'camera stream should already be closed before building payload');
            return streamer ? streamer.buildFinalPayload(frames) : { live_frames: frames };
        },
        ...guidanceOverrides,
    };

    const visited = [];
    const windowListeners = new Map();
    const win = {
        FaceCameraCapture: {
            async open() {
                trackStopped = false;
                return fakeStream;
            },
            async requestContinuousAutofocus() {},
        },
        CameraLighting: {
            mount: () => ({ start() {}, stop() {} }),
        },
        __deviceAuthGuidanceLoader: () => guidanceModule,
        location: { replace(url) { visited.push(url); } },
        addEventListener(type, fn) {
            if (!windowListeners.has(type)) windowListeners.set(type, []);
            windowListeners.get(type).push(fn);
        },
    };

    const context = vm.createContext({
        window: win,
        document: {
            getElementById: id => elements.get(id) || null,
            querySelector: sel => sel === 'meta[name="csrf-token"]' ? { content: 'csrf-token' } : null,
            querySelectorAll: () => [],
        },
        navigator: {
            mediaDevices: { getUserMedia: async () => fakeStream },
        },
        performance: { now: () => 5000 },
        AbortController,
        DOMException,
        setTimeout: (fn, ms) => setTimeout(fn, ms).unref(),
        clearTimeout,
        setInterval: (fn, ms) => setInterval(fn, ms).unref(),
        clearInterval,
        fetch: async (url, init) => {
            const record = {
                url,
                body: JSON.parse(init.body || '{}'),
                signalAbortedAtCall: Boolean(init.signal?.aborted),
                trackStoppedAtCall: trackStopped,
            };
            fetchCalls.push(record);
            if (init.signal?.aborted) {
                throw new DOMException('Aborted', 'AbortError');
            }
            if (url === config.routes.faceOptions) {
                return {
                    ok: true,
                    status: 200,
                    async json() {
                        return {
                            success: true,
                            face_challenge: {
                                id: 'a'.repeat(64),
                                poses: ['front', 'front', 'front', 'front', 'front'],
                                min_elapsed_ms: 3500,
                                expires_in: 70,
                            },
                        };
                    },
                };
            }
            if (url === config.routes.faceVerify) {
                if (typeof faceVerifyHandler === 'function') {
                    return faceVerifyHandler(record, init);
                }
                return {
                    ok: true,
                    status: 200,
                    async json() {
                        return {
                            success: true,
                            title: 'Face Verification Successful',
                            message: 'Choose one additional verification method.',
                            methods: sampleMethods,
                        };
                    },
                };
            }
            throw new Error('Unexpected fetch URL: ' + url);
        },
    });

    vm.runInContext(source, context, { filename: 'device-authorization.js' });

    return {
        elements,
        fetchCalls,
        guidanceCalls,
        visited,
        getTrackStopCount: () => trackStopCount,
    };
}

async function flushMicrotasks(turns = 12) {
    for (let i = 0; i < turns; i += 1) {
        await new Promise(resolve => setImmediate(resolve));
    }
}

test('face verification closes webcam without self-aborting faceVerify and advances to step 3', async () => {
    const { elements, fetchCalls, guidanceCalls, getTrackStopCount } = createHarness();

    elements.get('daContinueFaceBtn').click();
    await flushMicrotasks();

    const verifyCall = fetchCalls.find(c => c.url === '/device-authorization/face/verify');
    assert.ok(verifyCall, 'faceVerify POST must be sent after 5/5 capture completes');
    assert.equal(verifyCall.signalAbortedAtCall, false, 'faceVerify signal must not be aborted when fetch starts');
    assert.equal(verifyCall.trackStoppedAtCall, true, 'camera tracks must be stopped before faceVerify POST');
    assert.equal(getTrackStopCount(), 1, 'camera tracks should be stopped cleanly');
    assert.equal(guidanceCalls.captureOpts.quickCapture, true);
    assert.equal(guidanceCalls.buildPayloadOpts.minElapsedMs, 3500);
    assert.equal(elements.get('daScreenFace').hidden, true);
    assert.equal(elements.get('daScreenMethods').hidden, false);
    assert.equal(elements.get('daFaceAlert').hidden, true);
});

test('a passed face check opens the dashboard without asking for a code', async () => {
    const { elements, visited } = createHarness({
        faceVerifyHandler: async () => ({
            ok: true,
            status: 200,
            async json() {
                return { success: true, code: 'FACE_VERIFIED', message: 'Opening your dashboard…', redirect: '/home' };
            },
        }),
    });
    elements.get('daScreenMethods').hidden = true;

    elements.get('daContinueFaceBtn').click();
    await flushMicrotasks();

    assert.deepEqual(visited, ['/home']);
    assert.equal(elements.get('daScreenMethods').hidden, true);
    assert.equal(elements.get('daFaceLivenessStatus').textContent, 'Opening your dashboard…');
});

test('failed faceVerify surfaces error banner and reveals retry button instead of staying stuck', async () => {
    const { elements, fetchCalls } = createHarness({
        faceVerifyHandler: async () => ({
            ok: false,
            status: 401,
            async json() {
                return { success: false, message: 'Liveness check failed.' };
            },
        }),
    });

    elements.get('daContinueFaceBtn').click();
    await flushMicrotasks();

    assert.equal(fetchCalls.filter(c => c.url === '/device-authorization/face/verify').length, 1);
    assert.equal(elements.get('daScreenFace').hidden, false);
    assert.equal(elements.get('daFaceAlert').hidden, false);
    assert.match(elements.get('daFaceAlert').textContent, /Liveness check failed/);
    assert.equal(elements.get('daRetryFaceBtn').hidden, false);
    assert.equal(elements.get('daCameraStatusText').textContent, 'Face verification unsuccessful');
});

test('a locked account sees a countdown and cannot start another scan', async () => {
    const { elements, fetchCalls } = createHarness({
        faceVerifyHandler: async () => ({
            ok: false,
            status: 429,
            async json() {
                return { success: false, code: 'TOO_MANY_ATTEMPTS', message: 'Too many verification attempts.', retry_after: 720 };
            },
        }),
    });
    elements.get('daContinueFaceBtn').click();
    await flushMicrotasks();

    const retry = elements.get('daRetryFaceBtn');
    assert.equal(retry.hidden, false);
    assert.equal(retry.disabled, true);
    assert.match(retry.textContent, /^Try again in 1[12]:\d\d$/);
    assert.equal(elements.get('daFaceLivenessStatus').textContent, 'Not verified');
    const calls = fetchCalls.length;
    retry.click();
    await flushMicrotasks();
    assert.equal(fetchCalls.length, calls);
});
