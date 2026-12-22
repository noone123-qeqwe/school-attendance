const test = require('node:test');
const assert = require('node:assert/strict');
const { readFileSync } = require('node:fs');
const vm = require('node:vm');
const path = require('node:path');

const cameraSource = readFileSync(path.resolve(__dirname, '../../public/js/face-camera-capture.js'), 'utf8');
const sdkSource = readFileSync(path.resolve(__dirname, '../../public/js/face-liveness-sdk.js'), 'utf8');

function makeEnv(extra = {}) {
    const context = {
        navigator: { userAgent: 'TestBrowser/1.0' },
        performance: { now: () => Date.now() },
        setTimeout,
        clearTimeout,
        document: { currentScript: { dataset: { diagnostics: 'off' } } },
        ...extra,
    };
    vm.createContext(context);
    vm.runInContext(cameraSource, context);
    vm.runInContext(sdkSource, context);
    return context;
}

test('FaceCameraCapture.openManaged confirms live video dimensions and releases tracks on stop', async () => {
    const env = makeEnv();
    let stopped = 0;
    const listeners = {};
    const track = {
        readyState: 'live',
        muted: false,
        enabled: true,
        stop() { stopped++; this.readyState = 'ended'; },
        addEventListener(name, fn) { listeners[name] = fn; },
        removeEventListener(name) { delete listeners[name]; },
    };
    const stream = {
        getTracks: () => [track],
        getVideoTracks: () => [track],
    };
    const video = {
        readyState: 4,
        videoWidth: 1280,
        videoHeight: 720,
        srcObject: null,
        async play() {},
    };
    const cam = await env.FaceCameraCapture.openManaged({
        video,
        mediaDevices: { getUserMedia: async () => stream },
    });
    assert.equal(cam.isActive(), true);
    assert.equal(cam.metrics.width, 1280);
    cam.pausePreview();
    assert.equal(track.enabled, false);
    assert.equal(await cam.resumePreview(), true);
    assert.equal(track.enabled, true);
    cam.stop();
    assert.equal(stopped, 1);
    assert.equal(video.srcObject, null);
    assert.equal(cam.isActive(), false);
});

test('managed enrollment starts autofocus during preview startup and releases a cancelled stream', async () => {
    const env = makeEnv();
    const abort = new AbortController();
    let play, focus, stopped = 0;
    const track = {
        readyState: 'live',
        getCapabilities: () => ({ focusMode: ['continuous'] }),
        applyConstraints: () => new Promise(resolve => { focus = resolve; }),
        stop() { stopped++; },
    };
    const stream = { getTracks: () => [track], getVideoTracks: () => [track] };
    const video = {
        readyState: 4, videoWidth: 640, videoHeight: 480,
        play: () => new Promise(resolve => { play = resolve; }),
    };
    const opening = env.FaceCameraCapture.openManaged({
        video, signal: abort.signal, mediaDevices: { getUserMedia: async () => stream },
    });
    await new Promise(resolve => setImmediate(resolve));
    assert.equal(typeof play, 'function');
    assert.equal(typeof focus, 'function');
    play();
    await new Promise(resolve => setImmediate(resolve));
    abort.abort();
    focus();
    await assert.rejects(opening, error => error.code === 'CAMERA_STREAM_INTERRUPTED');
    assert.equal(stopped, 1);
    assert.equal(video.srcObject, null);
});

test('FaceCameraCapture.openManaged emits CAMERA_STREAM_INTERRUPTED when video track ends mid-session', async () => {
    const env = makeEnv();
    const listeners = { ended: [], mute: [], unmute: [] };
    const track = {
        readyState: 'live',
        muted: false,
        enabled: true,
        stop() { this.readyState = 'ended'; },
        addEventListener(name, fn) { (listeners[name] ||= []).push(fn); },
        removeEventListener(name, fn) {
            if (!listeners[name]) return;
            listeners[name] = listeners[name].filter(cb => cb !== fn);
        },
    };
    const stream = { getTracks: () => [track], getVideoTracks: () => [track] };
    const video = { readyState: 4, videoWidth: 640, videoHeight: 480, srcObject: null, async play() {} };
    let interrupted = null;
    await env.FaceCameraCapture.openManaged({
        video,
        mediaDevices: { getUserMedia: async () => stream },
        onInterrupted: info => { interrupted = info; },
    });
    track.readyState = 'ended';
    listeners.ended.forEach(fn => fn());
    assert.equal(interrupted?.code, 'CAMERA_STREAM_INTERRUPTED');
});

test('FaceCameraCapture.openManaged rejects denied camera permission with CAMERA_PERMISSION_DENIED', async () => {
    const env = makeEnv({
        navigator: {
            userAgent: 'Test',
            permissions: { query: async () => ({ state: 'denied' }) },
        },
    });
    await assert.rejects(
        env.FaceCameraCapture.openManaged({
            mediaDevices: { getUserMedia: async () => assert.fail('getUserMedia should not run when denied') },
        }),
        err => err.error_code === 'CAMERA_PERMISSION_DENIED'
    );
});

test('FaceCameraCapture.openManaged fails with CAMERA_FRAME_UNAVAILABLE when camera yields zero dimensions', async () => {
    const env = makeEnv();
    let stopped = 0;
    const track = {
        readyState: 'live',
        muted: false,
        stop() { stopped++; this.readyState = 'ended'; },
        addEventListener() {},
        removeEventListener() {},
    };
    const stream = { getTracks: () => [track], getVideoTracks: () => [track] };
    const video = { readyState: 0, videoWidth: 0, videoHeight: 0, srcObject: null, async play() {} };
    await assert.rejects(
        env.FaceCameraCapture.openManaged({
            video,
            timeoutMs: 120,
            mediaDevices: { getUserMedia: async () => stream },
        }),
        err => err.error_code === 'CAMERA_FRAME_UNAVAILABLE'
    );
    assert.equal(stopped, 1, 'stream must be cleaned up after frame timeout');
});

test('FaceLivenessSDK runs official FaceTec Browser SDK session and returns genuine 3D FaceScan', async () => {
    let initCalledWith = null;
    const env = makeEnv({
        FaceTecSDK: {
            initializeInDevelopmentMode(devKey, encKey, cb) {
                initCalledWith = { devKey, encKey };
                cb(true);
            },
            createFaceTecAPIUserAgentString: id => 'facetec-ua-' + id,
            FaceTecSession: function (processor, token) {
                assert.equal(token, 'ft-token-xyz');
                processor.processSessionResultWhileFaceTecSDKWaits(
                    {
                        sessionId: 'ft-1',
                        faceScan: 'M0QtRkFDRS1TQ0FO',
                        auditTrail: ['audit-img-1'],
                        lowQualityAuditTrail: ['low-img-1'],
                    },
                    { proceedToNextStep() {}, cancel() {} }
                );
            },
        },
    });

    const out = await env.FaceLivenessSDK.runSession({
        session_id: 'enr_1',
        provider: 'facetec',
        provider_session_id: 'ft-token-xyz',
        client_payload: {
            session_token: 'ft-token-xyz',
            device_key_identifier: 'dev-key-1',
            public_face_scan_encryption_key: 'PUB-ENC-KEY',
        },
    });
    assert.equal(initCalledWith.devKey, 'dev-key-1');
    assert.equal(out.face_scan, 'M0QtRkFDRS1TQ0FO');
    assert.equal(out.audit_trail_image, 'audit-img-1');
    assert.equal(out.client_user_agent, 'facetec-ua-ft-1');
});

test('FaceLivenessSDK prefers native Android bridge inside WebView when provider is bundled', async () => {
    const env = makeEnv({
        AndroidFaceBiometricBridge: {
            getFaceLivenessCapabilities: () => JSON.stringify({ supported_providers: ['facetec'] }),
            startFaceLivenessSession: async payload => {
                const req = JSON.parse(payload);
                assert.equal(req.provider, 'facetec');
                return JSON.stringify({
                    provider: 'facetec',
                    session_id: req.session_id,
                    face_scan: 'NATIVE-ANDROID-3D-SCAN',
                });
            },
        },
    });

    const res = await env.FaceLivenessSDK.runSession({
        session_id: 'enr_native_1',
        provider: 'facetec',
        provider_session_id: 'ft-native-tok',
        client_payload: { session_token: 'ft-native-tok' },
    });
    assert.equal(res.face_scan, 'NATIVE-ANDROID-3D-SCAN');
});

test('FaceLivenessSDK runs AWS Rekognition Amplify session and maps timeout errors accurately', async () => {
    const env = makeEnv({
        SmartAttendanceAwsLiveness: {
            async startSession({ sessionId, region }) {
                assert.equal(sessionId, 'aws-sess-99');
                assert.equal(region, 'us-east-1');
            },
        },
    });
    const ok = await env.FaceLivenessSDK.runSession({
        session_id: 'enr_aws_1',
        provider: 'aws_rekognition',
        provider_session_id: 'aws-sess-99',
        client_payload: { session_id: 'aws-sess-99', region: 'us-east-1' },
    });
    assert.equal(ok.provider_session_id, 'aws-sess-99');

    const envTimeout = makeEnv({
        SmartAttendanceAwsLiveness: {
            async startSession() {
                const e = new Error('stream timed out');
                e.state = 'TIMEOUT';
                throw e;
            },
        },
    });
    await assert.rejects(
        envTimeout.FaceLivenessSDK.runSession({
            session_id: 'enr_aws_2',
            provider: 'aws_rekognition',
            provider_session_id: 'aws-sess-timeout',
            client_payload: { session_id: 'aws-sess-timeout', region: 'us-east-1' },
        }),
        err => err.error_code === 'LIVENESS_NETWORK_TIMEOUT'
    );
});

test('FaceLivenessSDK exposes all 26 canonical structured error messages including glare, motion, and rate limit', () => {
    const env = makeEnv();
    assert.equal(Object.keys(env.FaceLivenessSDK.ERROR_MESSAGES).length, 26);
    assert.ok(env.FaceLivenessSDK.ERROR_MESSAGES.FACE_GLARE_DETECTED.toLowerCase().includes('glare'));
    assert.ok(env.FaceLivenessSDK.ERROR_MESSAGES.LIVENESS_MOTION_REQUIRED.toLowerCase().includes('blink'));
    assert.ok(env.FaceLivenessSDK.ERROR_MESSAGES.LIVENESS_RATE_LIMITED.toLowerCase().includes('attempts'));
});
