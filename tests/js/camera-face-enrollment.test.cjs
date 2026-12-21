'use strict';

const test = require('node:test');
const assert = require('node:assert/strict');
const { readFileSync } = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const sdkSource = readFileSync(path.resolve(__dirname, '../../public/js/face-liveness-sdk.js'), 'utf8');
const enrollSource = readFileSync(path.resolve(__dirname, '../../public/js/camera-face-enrollment.js'), 'utf8');

function createFakeDom(options = {}) {
    const elementsById = new Map();
    let now = 1000;
    let nextTimerId = 1;
    const timers = new Map();

    function makeClassList() {
        const set = new Set();
        return {
            add: c => set.add(c),
            remove: c => set.delete(c),
            contains: c => set.has(c),
            toggle(c, force) {
                if (force === undefined) {
                    if (set.has(c)) { set.delete(c); return false; }
                    set.add(c); return true;
                }
                if (force) set.add(c); else set.delete(c);
                return Boolean(force);
            },
        };
    }

    function makeElement(tag, id = null, extra = {}) {
        const listeners = new Map();
        const attrs = new Map();
        const styles = new Map();
        const children = [];
        const el = {
            tagName: tag.toUpperCase(),
            id: id || '',
            hidden: false,
            disabled: false,
            checked: false,
            value: '',
            textContent: '',
            innerHTML: '',
            width: 0,
            height: 0,
            dataset: {},
            children,
            classList: makeClassList(),
            style: {
                display: '',
                setProperty: (k, v) => styles.set(k, String(v)),
                getPropertyValue: k => styles.get(k) || '',
            },
            addEventListener(type, fn) {
                if (!listeners.has(type)) listeners.set(type, []);
                listeners.get(type).push(fn);
            },
            click() {
                for (const fn of (listeners.get('click') || [])) fn({ preventDefault() {} });
            },
            focus() {},
            scrollIntoView() {},
            setAttribute(k, v) { attrs.set(k, String(v)); },
            getAttribute(k) { return attrs.get(k) ?? null; },
            removeAttribute(k) { attrs.delete(k); },
            hasChildNodes: () => children.length > 0,
            appendChild(child) { children.push(child); return child; },
            getContext: () => ({ drawImage() {} }),
            querySelector(sel) {
                if (sel === 'span') return children.find(c => c.tagName === 'SPAN') || null;
                if (sel === 'i') return children.find(c => c.tagName === 'I') || null;
                const stageMatch = sel.match(/^\[data-stage="([^"]+)"\]$/);
                if (stageMatch) return children.find(c => c.dataset.stage === stageMatch[1]) || null;
                return null;
            },
            querySelectorAll(sel) {
                if (sel === '[data-face-step]') return stepItems;
                return [];
            },
            ...extra,
        };
        if (id) elementsById.set(id, el);
        return el;
    }

    const stepItems = [0, 1, 2].map(() => makeElement('li'));
    const root = makeElement('section', 'cameraFaceEnrollment', {
        dataset: {
            enrollSessionUrl: '/api/biometrics/face/enroll/session',
            enrollCompleteUrl: '/api/biometrics/face/enroll/complete',
            enrollStatusUrl: '/api/biometrics/face/enroll/status',
            sessionCancelUrl: '/api/biometrics/face/session/cancel',
            guidanceUrl: '/guidance.js',
            approved: '1',
            replace: '0',
            phase: 'idle',
        },
    });
    makeElement('button', 'cameraFaceStartBtn', { innerHTML: 'Start face scan' });
    makeElement('video', 'cameraFaceVideo');
    makeElement('canvas', 'cameraFaceCanvas');
    makeElement('div', 'cameraFacePreviewWrap');
    makeElement('div', 'cameraFaceLivenessHost', { hidden: true });
    makeElement('div', 'cameraFaceStage');
    makeElement('button', 'cameraFaceSaveBtn', { hidden: true, textContent: 'Register face' });
    makeElement('button', 'cameraFaceRetakeBtn', { hidden: true, textContent: 'Retake scan' });
    makeElement('button', 'cameraFaceRetryLivenessBtn', { hidden: true, textContent: 'Retry liveness check' });
    makeElement('button', 'cameraFaceStartOverBtn', { hidden: true, textContent: 'Start over' });
    makeElement('button', 'cameraFaceCancelBtn', { hidden: true, textContent: 'Cancel capture' });
    makeElement('p', 'cameraFaceStatus');
    makeElement('p', 'cameraFacePoseInstruction');
    const guide = makeElement('div', 'cameraFaceGuide');
    guide.appendChild(makeElement('span', null, { textContent: 'Center your face' }));
    makeElement('a', 'cameraFaceDone', { hidden: true });
    makeElement('input', 'cameraFacePassword');
    makeElement('div', 'cameraFacePasswordGroup', { hidden: true });
    makeElement('input', 'cameraFaceConsentCheckbox', { checked: true });
    const cameraState = makeElement('span', 'cameraState');
    cameraState.appendChild(makeElement('i'));
    cameraState.appendChild(makeElement('span'));
    makeElement('h1', 'faceHeading', { textContent: 'Face registration' });
    const stagesEl = makeElement('ol', 'cameraFaceStages', { hidden: true });
    const stageKeys = ['init_camera', 'detect_face', 'check_quality', 'capture_live', 'verify_liveness', 'compare_face', 'save_enrollment'];
    stageKeys.forEach(k => {
        const li = makeElement('li');
        li.dataset.stage = k;
        li.dataset.state = 'pending';
        stagesEl.appendChild(li);
    });
    makeElement('div', 'cameraFaceErrorBox', { hidden: true });
    makeElement('strong', 'cameraFaceErrorTitle');
    makeElement('p', 'cameraFaceErrorText');
    makeElement('div', 'cameraFaceErrorCode', { hidden: true });
    makeElement('div', 'cameraFaceSlowBanner', { hidden: true });
    makeElement('span', 'faceEnrollmentStatusBadge');
    makeElement('div', 'faceEnrollmentDateLabel');
    makeElement('span', 'faceEnrollmentDateValue');
    makeElement('span', 'cameraFaceLight');

    let captureCallCount = 0;
    const captureCalls = [];
    const activeStagesSeen = [];

    function snapshotActiveStages() {
        const active = stagesEl.children
            .filter(li => li.dataset.state === 'active')
            .map(li => li.dataset.stage);
        activeStagesSeen.push(active);
        return active;
    }

    const fakeGuidanceMod = {
        acquireDetector: async () => ({}),
        captureSequence: async (opts) => {
            captureCallCount++;
            captureCalls.push(opts);
            snapshotActiveStages();
            if (typeof opts.onGuide === 'function') {
                opts.onGuide('Center your face.', 'adjust', 'Center your face.', 1, { stability: 0.4 });
                // Even if adjust passed seconds=1, guideLabel must NEVER show "· 1" when yellow.
                if (opts.livenessMode) {
                    opts.onGuide('Blink naturally or nod slightly · 3…', 'valid', 'Blink naturally', 3, { countdownProgress: 0.1 });
                    opts.onGuide('Blink naturally or nod slightly · 2…', 'valid', 'Blink naturally', 2, { countdownProgress: 0.5 });
                    opts.onGuide('Blink naturally or nod slightly · 1…', 'valid', 'Blink naturally', 1, { countdownProgress: 0.9 });
                } else {
                    opts.onGuide('Hold still. Capturing in 1…', 'valid', 'Hold still.', 1, { countdownProgress: 0.9 });
                }
            }
            opts.onProgress?.(1);
            opts.onProgress?.(2);
            opts.onProgress?.(3);
            // Simulate captureSequence's finally clearing the canvas it was passed
            if (opts.canvas) opts.canvas.width = 0;
            return [
                new Blob(['sample-a-' + captureCallCount], { type: 'image/jpeg' }),
                new Blob(['sample-b-' + captureCallCount], { type: 'image/jpeg' }),
                new Blob(['sample-c-' + captureCallCount], { type: 'image/jpeg' }),
            ];
        },
    };

    const documentObj = {
        readyState: 'complete',
        hidden: false,
        getElementById: id => elementsById.get(id) || null,
        createElement: tag => makeElement(tag),
        querySelector(sel) {
            if (sel === 'meta[name="csrf-token"]') return { content: 'csrf-test' };
            if (sel === '[data-face-photo-frame]') return makeElement('div');
            return null;
        },
        addEventListener() {},
    };

    let lightingStartCalls = [];
    const context = {
        document: documentObj,
        navigator: {
            userAgent: 'TestMobile/1.0',
            mediaDevices: { getUserMedia: async () => ({}) },
        },
        performance: { now: () => now },
        AbortController,
        Blob,
        FormData,
        URL: {
            createObjectURL: () => 'blob:fake-preview',
            revokeObjectURL() {},
        },
        Image: class {
            set src(v) { this._src = v; }
            async decode() { this.naturalWidth = 320; this.naturalHeight = 240; }
        },
        FileReader: class {
            readAsDataURL() { this.result = 'data:image/jpeg;base64,ZmFrZQ=='; this.onload(); }
        },
        setTimeout(fn, delay) {
            const id = nextTimerId++;
            timers.set(id, { id, fn, at: now + Math.max(0, Number(delay) || 0) });
            return id;
        },
        clearTimeout(id) { timers.delete(id); },
        addEventListener() {},
        requestBiometricAuthorization: async () => 'auth-token-1',
        revokeBiometricAuthorization: async () => {},
        CameraLighting: {
            mount: () => ({
                start: (stream, opts) => lightingStartCalls.push(opts),
                stop() {},
            }),
        },
        FaceCameraCapture: {
            openManaged: async () => ({
                stream: { id: 'stream-1' },
                track: { id: 'track-1' },
                isActive: () => true,
                pausePreview() {},
                resumePreview: async () => true,
                stop() {},
            }),
            requestContinuousAutofocus: async () => true,
            stopAll() {},
            classifyError: err => ({ code: 'CAMERA_INITIALIZATION_FAILED', message: err?.message || 'err' }),
        },
        fetch: options.fetch,
    };
    context.window = context;

    // Replace dynamic import(root.dataset.guidanceUrl) cleanly for vm execution
    const patchedEnrollSource = enrollSource.replace(
        'const mod = await import(root.dataset.guidanceUrl);',
        'const mod = window.__testGuidanceMod;'
    );
    context.__testGuidanceMod = fakeGuidanceMod;

    vm.createContext(context);
    vm.runInContext(sdkSource, context);
    vm.runInContext(patchedEnrollSource, context);

    async function flush(steps = 12) {
        for (let i = 0; i < steps; i++) await Promise.resolve();
    }

    async function advance(ms) {
        const target = now + ms;
        while (true) {
            let earliest = null;
            for (const entry of timers.values()) {
                if (entry.at <= target && (!earliest || entry.at < earliest.at)) earliest = entry;
            }
            if (!earliest) break;
            timers.delete(earliest.id);
            now = earliest.at;
            earliest.fn();
            await flush();
        }
        now = target;
        await flush();
    }

    return {
        elementsById,
        stagesEl,
        root,
        captureCalls,
        activeStagesSeen,
        lightingStartCalls,
        snapshotActiveStages,
        flush,
        advance,
    };
}

test('preserves Step 1 samples on Step 3 liveness failure, shows Retake scan on Step 2, never dual-activates stages, and retries cleanly', async () => {
    let completeAttempt = 0;
    const h = createFakeDom({
        fetch: async (url) => {
            if (url.includes('/enroll/session')) {
                return {
                    ok: true,
                    status: 200,
                    json: async () => ({
                        success: true,
                        session_id: 'sess-' + (completeAttempt + 1),
                        provider: 'local_live',
                        expires_in_seconds: 60,
                    }),
                };
            }
            if (url.includes('/enroll/complete')) {
                completeAttempt++;
                h.snapshotActiveStages();
                if (completeAttempt === 1) {
                    return {
                        ok: false,
                        status: 422,
                        json: async () => ({
                            success: false,
                            error_code: 'FACE_GLARE_DETECTED',
                            message: 'Reduce glare on your glasses or face and retry.',
                        }),
                    };
                }
                return {
                    ok: true,
                    status: 200,
                    json: async () => ({
                        success: true,
                        enrolled: true,
                        enrolled_date_display: 'Today',
                        message: 'Face registered securely.',
                    }),
                };
            }
            return { ok: true, status: 200, json: async () => ({ success: true, enrolled: true }) };
        },
    });

    // Step 1: Start scan -> reaches Step 2 Review
    h.elementsById.get('cameraFaceStartBtn').click();
    await h.flush(30);

    assert.equal(h.root.dataset.phase, 'review');
    assert.equal(h.elementsById.get('cameraFaceSaveBtn').hidden, false);
    assert.equal(h.elementsById.get('cameraFaceRetakeBtn').hidden, false);
    assert.equal(h.elementsById.get('cameraFaceCanvas').width, 320, 'Step 1 preview canvas must be preserved');
    assert.equal(h.captureCalls.length, 1);
    assert.equal(h.captureCalls[0].allowManual, true);
    assert.equal(h.captureCalls[0].countdownMs, 2400);
    assert.equal(h.lightingStartCalls[0].stage, h.elementsById.get('cameraFaceStage'));

    // Step 2 -> Step 3: Tap "Register face" -> fails with FACE_GLARE_DETECTED
    h.elementsById.get('cameraFaceSaveBtn').click();
    await h.flush(40);

    assert.equal(h.captureCalls.length, 2);
    assert.equal(h.captureCalls[1].livenessMode, true, 'Step 3 must enable livenessMode');
    assert.equal(h.captureCalls[1].allowManual, false, 'Step 3 must disable manual capture');
    // Must stay in liveness_failed (NOT kicked back to idle!) with Step 1 canvas & samples intact
    assert.equal(h.root.dataset.phase, 'liveness_failed');
    assert.equal(h.elementsById.get('cameraFaceCanvas').width, 320, 'Step 1 preview must remain intact after Step 3 capture');
    assert.equal(h.elementsById.get('cameraFaceRetryLivenessBtn').hidden, false);
    assert.equal(h.elementsById.get('cameraFaceStartOverBtn').hidden, false);
    assert.equal(h.elementsById.get('cameraFaceStartBtn').hidden, true);
    assert.equal(h.elementsById.get('cameraFaceErrorBox').hidden, false);
    assert.ok(h.elementsById.get('cameraFaceErrorCode').textContent.includes('FACE_GLARE_DETECTED'));

    // Checklist invariant: never more than 1 stage active simultaneously
    for (const activeList of h.activeStagesSeen) {
        assert.ok(activeList.length <= 1, `Expected at most 1 active checklist stage, saw: ${activeList.join(', ')}`);
    }

    // Retry liveness directly -> reuses preserved Step 1 samples without restarting Step 1
    h.elementsById.get('cameraFaceRetryLivenessBtn').click();
    await h.flush(40);

    assert.equal(h.root.dataset.phase, 'saved');
    assert.equal(completeAttempt, 2);
    assert.equal(h.captureCalls.length, 3, 'Retry should run only Step 3 live capture, not re-run Step 1');
});

test('slow banner waits 6s into server verification (never at 2-3s) and times out cleanly at 20s with LIVENESS_NETWORK_TIMEOUT', async () => {
    let completeResolve;
    const h = createFakeDom({
        fetch: async (url, init) => {
            if (url.includes('/enroll/session')) {
                return {
                    ok: true,
                    status: 200,
                    json: async () => ({
                        success: true,
                        session_id: 'sess-slow',
                        provider: 'local_live',
                        expires_in_seconds: 60,
                    }),
                };
            }
            if (url.includes('/enroll/complete')) {
                return new Promise((resolve, reject) => {
                    completeResolve = resolve;
                    init?.signal?.addEventListener?.('abort', () => {
                        const err = new Error('Aborted');
                        err.name = 'AbortError';
                        reject(err);
                    });
                });
            }
            return { ok: true, status: 200, json: async () => ({ success: true }) };
        },
    });

    h.elementsById.get('cameraFaceStartBtn').click();
    await h.flush(30);
    assert.equal(h.root.dataset.phase, 'review');

    h.elementsById.get('cameraFaceSaveBtn').click();
    await h.flush(30);
    assert.equal(h.root.dataset.phase, 'saving');

    // Only 1 stage active during saving
    const savingActive = h.snapshotActiveStages();
    assert.deepEqual(savingActive, ['verify_liveness']);

    // At 3s into saving: slow banner MUST remain hidden and phase MUST stay saving
    await h.advance(3000);
    assert.equal(h.elementsById.get('cameraFaceSlowBanner').hidden, true);
    assert.equal(h.root.dataset.phase, 'saving');

    // At 6s into saving: slow banner appears while Cancel remains visible
    await h.advance(3100);
    assert.equal(h.elementsById.get('cameraFaceSlowBanner').hidden, false);
    assert.equal(h.elementsById.get('cameraFaceCancelBtn').hidden, false);

    // At 20s total: times out cleanly into liveness_failed with LIVENESS_NETWORK_TIMEOUT (preserving Step 1 samples)
    await h.advance(14500);
    assert.equal(h.root.dataset.phase, 'liveness_failed');
    assert.ok(h.elementsById.get('cameraFaceErrorCode').textContent.includes('LIVENESS_NETWORK_TIMEOUT'));
    assert.equal(h.elementsById.get('cameraFaceRetryLivenessBtn').hidden, false);
    void completeResolve;
});
