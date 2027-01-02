const test = require('node:test');
const assert = require('node:assert/strict');
const { readFileSync } = require('node:fs');
const vm = require('node:vm');
const path = require('node:path');

const stripModules = text => text
    .replace(/^import[\s\S]*?from\s+['"][^'"]+['"];\r?$/gm, '')
    .replace(/^export\s+\{[^}]+\};\r?$/gm, '')
    .replace(/\bexport /g, '');

const source = stripModules(readFileSync(path.resolve(__dirname, '../../resources/js/attendance-face-guidance.js'), 'utf8'));
const performanceSource = stripModules(readFileSync(path.resolve(__dirname, '../../resources/js/face-guidance-performance.js'), 'utf8'));
const diagnosticsSource = stripModules(readFileSync(path.resolve(__dirname, '../../resources/js/face-guidance-diagnostics.js'), 'utf8'));
const captureSources = ['face-capture-quality', 'face-frame-stack', 'face-outline', 'face-capture-controls'].map(name =>
    stripModules(readFileSync(path.resolve(__dirname, '../../resources/js/' + name + '.js'), 'utf8')));

function landmarks() {
    const points = Array.from({ length: 478 }, () => ({ x: .5, y: .5 }));
    for (const i of [159, 386, 70, 300]) points[i].y = .4;
    points[152].y = .75;
    return { faceLandmarks: [points], facialTransformationMatrixes: [
        { data: [1, 0, 0, 0, 0, 1, 0, 0, 0, 0, 1, 0, 0, 0, 0, 1] },
    ] };
}

function camera(adaptive = false) {
    let clock = 0;
    const signal = new AbortController();
    const context = {
        performance: { now: () => clock },
        setTimeout(fn, delay) { clock += delay; queueMicrotask(fn); },
        clearTimeout() {},
        DOMException, AbortController, Blob, navigator: { hardwareConcurrency: 2, deviceMemory: 2 },
        document: { hidden: false, createElement: makeCanvas },
        canUseLandmarkWorker: () => false,
        FilesetResolver: { forVisionTasks: async () => ({}) },
        FaceLandmarker: { createFromOptions: async () => ({ detect: landmarks }) },
        FileReader: class {
            readAsDataURL(blob) {
                this.result = 'jpeg-' + blob.frame;
                this.onload();
            }
        },
    };
    let t = 0;
    let encoded = 0;
    const video = { clientWidth: 240, clientHeight: 240, videoHeight: 640, videoWidth: 640,
        get currentTime() { return ++t; }, readyState: 4 };
    function makeCanvas() {
        const canvas = {
            width: 640, height: 640,
            getContext: () => ({
                drawImage(from) { canvas.frame = from.frame ?? t; },
                getImageData(x, y, w, h) {
                    const data = new Uint8ClampedArray(w * h * 4);
                    for (let i = 0; i < data.length; i += 4) {
                        const value = 120 + ((i / 4) % 5 < 2 ? 1 : -1) * (t === 17 ? 80 : 30);
                        data.fill(value, i, i + 4);
                    }
                    return { data };
                },
            }),
            toBlob(fn) {
                encoded++;
                const blob = new Blob(['sample-' + canvas.frame], { type: 'image/jpeg' });
                blob.frame = canvas.frame;
                fn(blob);
            },
        };
        return canvas;
    }
    vm.createContext(context);
    vm.runInContext(performanceSource, context);
    vm.runInContext(diagnosticsSource, context);
    for (const script of captureSources) vm.runInContext(script, context);
    vm.runInContext(source.replace('import.meta.env.VITE_FACE_GUIDANCE_ADAPTIVE', JSON.stringify(String(adaptive)))
        .replaceAll('import.meta.env.VITE_FACE_GUIDANCE_DIAGNOSTICS', '"true"'), context);
    const face = {
        boundingBox: { originX: 200, originY: 200, width: 240, height: 240 },
        categories: [{ score: .94 }],
        keypoints: [{ x: .4, y: .4 }, { x: .6, y: .4 }, { x: .5, y: .5 }, { x: .5, y: .6 }],
    };
    const progress = [], hints = [], chunks = [];
    const options = {
        signal: signal.signal, video, canvas: makeCanvas(), expiresIn: 70,
        poses: Array(5).fill('front'),
        detector: { detectForVideo() { return { detections: [face] }; } },
        onProgress: count => progress.push(count),
        onGuide: message => hints.push(message),
        onChunk: frames => chunks.push(frames),
    };
    return { context, signal, options, progress, hints, chunks, face, elapsed: () => clock, encoded: () => encoded };
}

test('frontal capture selects the sharper candidate, resets on a lost frame and honors the minimum duration', async () => {
    const c = camera();
    let calls = 0;
    c.options.detector.detectForVideo = () => ({ detections: ++calls === 5 ? [] : [c.face] });
    const frames = await c.context.captureSequence(c.options);
    assert.equal(c.encoded(), 5);
    assert.deepEqual(c.progress, [1, 2, 3, 4, 5]);
    assert.equal(c.chunks.length, 1);
    assert.deepEqual(c.chunks[0], frames.slice(0, 2));
    assert.ok(c.hints.includes('Show your face to the camera.'));
    assert.ok(c.elapsed() >= 3500 && c.elapsed() < 5500);
    assert.ok(calls < 45);
    assert.equal(c.options.canvas.width, 0);
});

test('live login overlaps the steady prompt and hits the capture windows after a slow camera start', async () => {
    const c = camera(true);
    const samples = [], readings = [];
    const frames = await c.context.captureSequence({
        ...c.options, livenessMode: true, startedAt: -1200,
        lighting: { observeFace(...values) { readings.push(values); } },
        onProgress: () => samples.push(c.elapsed()),
    });
    assert.equal(frames.length, 5);
    assert.equal(new Set(frames).size, 5);
    assert.ok(samples[0] >= 1000 && samples[0] < 1400, samples);
    assert.ok(c.elapsed() + 1200 >= 3600 && c.elapsed() < 3600, samples);
    assert.ok(samples.slice(1).every((t, i) => t - samples[i] >= 380), samples);
    assert.ok(readings.slice(0, -1).every(pair => pair.length === 2 && pair.every(Number.isFinite)));
    assert.deepEqual(readings.at(-1), [], 'release readings when capture ends');
});

test('quick capture includes full stability, landmark checks and distinct samples in the camera interval', async () => {
    for (const count of [3, 5]) {
        const c = camera(true);
        const times = [], countdown = [];
        let posesChecked = 0;
        c.context.FaceLandmarker.createFromOptions = async () => ({
            detect() { posesChecked++; return landmarks(); },
        });
        const samples = await c.context.captureSequence({
            ...c.options, count, poses: Array(count).fill('front'), asBlobs: count === 3,
            livenessMode: true, quickCapture: true, confirmReview: false,
            onProgress: () => times.push(c.elapsed()),
            onGuide: (_, state, _direction, seconds) => { if (state === 'valid' && seconds) countdown.push(seconds); },
        });
        assert.equal(new Set(samples).size, count);
        assert.equal(c.encoded(), count);
        assert.equal(posesChecked, count, 'check landmarks on every selected frame');
        assert.deepEqual(countdown, []);
        assert.ok(times[0] >= 420 && c.elapsed() >= 1200 && c.elapsed() <= 1500, times);
        assert.ok(times.slice(1).every((t, i) => t - times[i] >= 200), times);
    }
});

test('the student gets time to settle in: a countdown from the moment the face is in place', async () => {
    const c = camera(true);
    const times = [], hints = [];
    // Nobody in the picture for 50 seconds, then a face, which goes away once and moves the whole time.
    c.options.detector.detectForVideo = () => {
        const t = c.elapsed(), away = t < 50000 || (t > 51000 && t < 52500);
        const box = c.face.boundingBox;
        return { detections: away ? [] : [{ ...c.face, boundingBox: { ...box, originX: box.originX + (t < 55000 ? Math.floor(t / 80) % 2 * 60 : 0) } }] };
    };
    await c.context.captureSequence({
        ...c.options, expiresIn: 150, livenessMode: true, quickCapture: true, confirmReview: false, getReadyMs: 3000,
        onGuide: message => hints.push(message),
        onProgress: () => times.push(c.elapsed()),
    });
    assert.ok(times[0] >= 55500 && times[0] < 57500, String(times[0]));
    for (const left of [3, 2, 1]) assert.ok(hints.includes('Get ready · ' + left + '…'), String(left));
    assert.equal(times.length, 5);
});

test('a slow phone that needs long to save a picture does not start over, but a lost face does', async () => {
    const slowSaving = (saveMs, options = {}) => {
        const c = camera(true);
        c.context.FileReader = class {
            readAsDataURL(blob) {
                c.context.setTimeout(() => { this.result = 'jpeg-' + blob.frame; this.onload(); }, saveMs);
            }
        };
        return { c, run: () => c.context.captureSequence({
            ...c.options, livenessMode: true, quickCapture: true, confirmReview: false, ...options,
        }) };
    };
    const slow = slowSaving(1800);
    await slow.run();
    assert.deepEqual(slow.c.progress, [1, 2, 3, 4, 5]);

    const lost = slowSaving(10);
    let goneAt = null;
    lost.c.options.detector.detectForVideo = () => {
        if (lost.c.progress.length === 2) goneAt ??= lost.c.elapsed();
        return { detections: goneAt !== null && lost.c.elapsed() - goneAt < 1600 ? [] : [lost.c.face] };
    };
    await lost.run();
    assert.deepEqual(lost.c.progress, [1, 2, 0, 1, 2, 3, 4, 5]);
});

test('quick capture waits through poor lighting instead of forcing frames at the target time', async () => {
    const c = camera(true);
    const ctx = c.options.canvas.getContext('2d');
    const read = ctx.getImageData;
    ctx.getImageData = (...args) => {
        const result = read(...args);
        if (c.elapsed() < 1700) result.data.fill(12);
        return result;
    };
    c.options.canvas.getContext = () => ctx;
    const times = [];
    await c.context.captureSequence({
        ...c.options, quickCapture: true, livenessMode: true, confirmReview: false,
        onProgress: () => times.push(c.elapsed()),
    });
    assert.ok(times[0] >= 1700 + 420);
    assert.equal(times.length, 5);
    assert.ok(c.hints.some(message => message.includes('light')));
});

test('login submission respects the server minimum, overlaps uploads and aborts when cancelled', async () => {
    const c = camera();
    const frames = ['a', 'b', 'c', 'd', 'e'];
    const options = { frames, startedAt: -1200, minElapsedMs: 3800, signal: c.signal.signal };
    const chunks = [];
    const streamer = {
        enqueue(index, part) { chunks.push([index, part]); },
        async buildFinalPayload() { return { frames_by_index: { 4: 'e' } }; },
    };
    const payload = await c.context.buildFaceLoginPayload({ ...options, streamer });
    assert.deepEqual(chunks, [[2, ['c', 'd']]]);
    assert.equal(payload.frames_by_index[4], 'e');
    assert.ok(c.elapsed() + 1200 >= 3800);
    const elapsed = c.elapsed();
    const fallback = await c.context.buildFaceLoginPayload({ ...options, minElapsedMs: 3500 });
    assert.equal(fallback.live_frames, frames);
    assert.equal(c.elapsed(), elapsed, 'elapsed challenge does not add another delay');
    c.context.setTimeout = setTimeout;
    c.context.clearTimeout = clearTimeout;
    const pending = c.context.buildFaceLoginPayload({ ...options, startedAt: elapsed });
    c.signal.abort();
    await assert.rejects(pending, { name: 'AbortError' });
});

test('dark missing faces get lighting guidance and multiple faces cannot drive the face meter', async () => {
    const c = camera();
    const readings = [];
    c.options.lighting = {
        getState: () => ({ luminance: 25 }),
        observeFace: (...values) => readings.push(values),
    };
    c.options.detector.detectForVideo = () => {
        if (c.elapsed() >= 1200) c.signal.abort();
        return { detections: c.elapsed() < 900 ? [] : [c.face, c.face] };
    };
    await assert.rejects(c.context.captureSequence(c.options), { name: 'AbortError' });
    assert.ok(c.hints.includes('Face a light and show your face to the camera.'));
    assert.ok(c.hints.includes('Keep only one face in view.'));
    assert.ok(readings.length > 1 && readings.every(values => values.length === 0));
    assert.equal(c.encoded(), 0);
});

test('continuous autofocus is capability checked and cannot block capture when unsupported', async () => {
    const c = camera();
    c.context.setTimeout = () => 1;
    c.context.clearTimeout = () => {};
    let requested = null;
    const supported = await c.context.requestContinuousAutofocus({
        getCapabilities: () => ({ focusMode: ['manual', 'continuous'] }),
        applyConstraints: async constraints => { requested = constraints; },
    });
    assert.equal(supported, true);
    assert.deepEqual(JSON.parse(JSON.stringify(requested)), { advanced: [{ focusMode: 'continuous' }] });

    const unsupported = await c.context.requestContinuousAutofocus({
        getCapabilities: () => ({ focusMode: ['manual'] }),
        applyConstraints: async () => assert.fail('unsupported focus should not be requested'),
    });
    assert.equal(unsupported, false);
    const failed = await c.context.requestContinuousAutofocus({
        getCapabilities: () => ({ focusMode: ['continuous'] }),
        applyConstraints: async () => { throw new Error('camera refused focus setting'); },
    });
    assert.equal(failed, false);
});

test('native dimensions are preserved in landscape and portrait and never inferred from CSS', () => {
    const c = camera();
    for (const [w, h, targetW, targetH] of [[1280,720,1280,720], [720,1280,720,1280],
        [1920,1080,1280,720], [640,480,640,480], [480,640,480,640]]) {
        const video = { videoWidth: w, videoHeight: h, clientWidth: 100, clientHeight: 400 };
        const canvas = {};
        let args;
        c.context.drawPreview(video, canvas, { drawImage(...inputs) { args = inputs; } });
        assert.deepEqual(args, [video, 0, 0, targetW, targetH]);
        assert.deepEqual(canvas, { width: targetW, height: targetH });
    }
    for (const [w,h] of [[480,480], [639,480], [1280,360], [0,0]]) {
        assert.throws(() => c.context.drawPreview({ videoWidth:w, videoHeight:h }, {}, {}), /640/);
    }
});

test('a steady window requires strict consecutive usable frames and resets on any failure or movement', () => {
    const { context } = camera();
    const history = context.createStabilityWindow();
    const good = { cx: .5, cy: .5, width: .45 }, missing = { message: 'absent' };
    for (let i = 0; i < 5; i++) assert.equal(history.observe(good, i * 100).ready, false);
    assert.equal(history.observe(good, 500).ready, true);
    // Any single invalid frame immediately resets the consecutive streak.
    assert.equal(history.observe(missing, 600).ready, false);
    assert.equal(history.observe(good, 700).ready, false);
    assert.equal(history.observe(good, 800).good, 2);
    // Excessive per-frame movement clears stability and flags moving.
    const moved = history.observe({ ...good, cx: .55 }, 900);
    assert.equal(moved.ready, false);
    assert.equal(moved.moving, true);
    assert.equal(moved.good, 1);
    // Size jump clears stability.
    history.clear();
    for (let i = 0; i < 6; i++) history.observe(good, i * 100);
    assert.equal(history.observe({ ...good, width: .55 }, 600).ready, false);
});

test('the first sample waits for light and focus to settle, but never for long', () => {
    const { context } = camera();
    const face = (faceLuma, focus) => ({ cx: .5, cy: .5, width: .45, faceLuma, focus });
    const run = samples => {
        const window = context.createStabilityWindow();
        return samples.map((sample, i) => window.observe(sample, i * 100).ready);
    };
    const repeat = (n, make) => Array.from({ length: n }, (_, i) => make(i));
    assert.equal(run(repeat(6, () => face(118, 60))).at(-1), true, 'a settled picture is not delayed');
    // The camera brightens from 95 to 118, as in a refused phone scan.
    const brightening = run([...repeat(6, i => face(95 + i * 4.6, 60)), ...repeat(8, () => face(118, 60))]);
    assert.equal(brightening[5], false);
    assert.equal(brightening.at(-1), true);
    assert.equal(run([...repeat(5, () => face(118, 200)), face(118, 40)]).at(-1), false, 'a sudden blur is not sampled');
    // A fast device looks every 60 ms, so its short history must still cover the whole steady time.
    const fast = context.createStabilityWindow({ ...context.captureQuality, window: 7, required: 5, steadyMs: 380 });
    const seen = repeat(20, i => fast.observe(face(Math.min(118, 95 + i * 3), 60), i * 60).ready);
    assert.equal(seen[7], false);
    assert.equal(seen.at(-1), true, 'a scan that had to settle still starts');
    const flicker = run(repeat(24, i => face(i % 2 ? 100 : 130, 60)));
    assert.equal(flicker[12], false);
    assert.equal(flicker.at(-1), true, 'flickering light never blocks a scan');
});

test('a person who cannot hold still gets more room to move after a few seconds, within the server limit', () => {
    const { context } = camera();
    const limits = context.resolveCaptureLimits(context.captureQuality, { livenessMode: true });
    assert.equal(context.easeMovement(limits, 3000), limits);
    const eased = context.easeMovement(limits, 60000);
    assert.ok(Math.abs(eased.maxFrameStep - limits.maxFrameStep * 1.5) < 1e-9);
    assert.ok(eased.maxDrift < .16 && eased.maxSizeChange < .22);
    for (const key of ['focus', 'brightnessMin', 'confidence', 'required', 'steadyMs']) assert.equal(eased[key], limits[key]);
});

test('phones notice light from behind, and ask for more after a refusal', () => {
    const { context } = camera();
    const seen = (size, brightness) => ({ code: null, state: 'valid', message: null, brightness, faceLuma: brightness,
        ovalRx: .4, width: size * 4 / 3, height: size });
    const phone = options => context.createBestPictureHold({ closeOnly: true, ...options });
    const dark = seen(.3, 60);
    assert.equal(phone().apply(dark, 0, false, 150), true);
    assert.match(dark.message, /light behind you/);
    assert.equal(phone().apply(seen(.3, 110), 0, false, 200), false, 'a white wall behind a visible face is fine');
    assert.equal(phone().apply(seen(.3, 80), 0), false);
    assert.equal(phone({ careful: true }).apply(seen(.3, 80), 0), true);
    assert.equal(phone().apply(seen(.48, 120), 0), false);
    const retry = phone({ careful: true }), near = seen(.48, 120);
    assert.equal(retry.apply(near, 0), true);
    assert.equal(near.message, 'Move back a little.');
    assert.equal(retry.apply(seen(.48, 80), 10000), false, 'it is still only advice');
});

test('no brightness, sharpness or position score can override a failed gate', () => {
    const c = camera(), canvas = c.options.canvas;
    const inspect = face => c.context.inspectFace(canvas, canvas.getContext('2d'), face);
    for (const score of [undefined, NaN, .7, 1.01]) {
        assert.equal(inspect({ ...c.face, categories: [{ score }] }).code, 'LOW_DETECTION_CONFIDENCE');
    }
    assert.equal(inspect({ ...c.face, boundingBox: { ...c.face.boundingBox, originX: 10 } }).code, 'FACE_OUTSIDE_OVAL');
    assert.equal(inspect({ ...c.face, boundingBox: { ...c.face.boundingBox, originX: 145 } }).code, 'FACE_NOT_CENTERED');
    assert.equal(inspect({ ...c.face, boundingBox: { ...c.face.boundingBox, height: 150 } }).code, 'FACE_TOO_SMALL');
    assert.equal(inspect({ ...c.face, boundingBox: { originX: 60, originY: 40, width: 520, height: 520 } }).code, 'FACE_TOO_CLOSE');
    assert.equal(inspect({ ...c.face, keypoints: [{ x:.42, y:.3 }, ...c.face.keypoints.slice(1)] }).code, 'HEAD_POSITION_INVALID');
    for (const [value, expected] of [[255, 'OVEREXPOSED_IMAGE'], [0, 'INSUFFICIENT_LIGHTING']]) {
        const ctx = canvas.getContext('2d');
        const pixels = ctx.getImageData(0, 0, 240, 240);
        pixels.data.fill(value, 110 * 240 * 4, 130 * 240 * 4);
        const result = c.context.inspectFace(canvas, { getImageData: () => pixels }, c.face);
        assert.equal(result.code, expected);
        assert.ok(result.brightness > 68 && result.brightness < 195);
        assert.equal(result.quality, undefined);
    }
});

test('strict oval geometry rejects forehead, chin, cheek and landmark boundary violations and returns exact states', () => {
    const c = camera(), canvas = c.options.canvas;
    const inspect = face => c.context.inspectFace(canvas, canvas.getContext('2d'), face);

    const oval16x9 = c.context.getOvalBounds(1280, 720);
    const oval9x16 = c.context.getOvalBounds(720, 1280);
    assert.ok(Math.abs(oval16x9.heightPx / oval16x9.widthPx - 1.28) < 0.01);
    assert.ok(Math.abs(oval9x16.heightPx / oval9x16.widthPx - 1.28) < 0.01);
    assert.ok(oval9x16.rx * 2 >= 0.79);
    assert.ok(oval16x9.ry * 2 >= 0.85);

    // Forehead above oval top -> invalid (Red)
    const highForehead = inspect({ ...c.face, boundingBox: { originX: 200, originY: 45, width: 240, height: 240 } });
    assert.equal(highForehead.code, 'FACE_OUTSIDE_OVAL');
    assert.equal(highForehead.state, 'invalid');
    assert.equal(highForehead.message, 'Move your face to the middle of the picture.');

    // Chin below oval bottom -> invalid (Red)
    const lowChin = inspect({ ...c.face, boundingBox: { originX: 200, originY: 370, width: 240, height: 240 } });
    assert.equal(lowChin.code, 'FACE_OUTSIDE_OVAL');
    assert.equal(lowChin.state, 'invalid');

    // Right cheek outside oval -> invalid (Red)
    const rightCheek = inspect({ ...c.face, boundingBox: { originX: 330, originY: 200, width: 240, height: 240 } });
    assert.equal(rightCheek.code, 'FACE_OUTSIDE_OVAL');
    assert.equal(rightCheek.state, 'invalid');

    // Valid centered sharp face -> valid (Green)
    const valid = inspect(c.face);
    assert.equal(valid.message, undefined);
    assert.equal(valid.state, 'valid');
    assert.equal(valid.positioned, true);
    assert.equal(valid.lit, true);
    assert.equal(valid.sharp, true);
});

test('obstruction and noisy-blur bypass attempts are rejected and never count samples', async () => {
    const c = camera(), canvas = c.options.canvas;
    // Mask covering mouth keypoint region (flat solid pixels around mouth y=0.6 -> local y=184)
    const ctx = canvas.getContext('2d');
    const masked = ctx.getImageData(0, 0, 240, 240);
    for (let row = 155; row < 215; row++) {
        for (let col = 60; col < 180; col++) {
            const idx = (row * 240 + col) * 4;
            masked.data[idx] = masked.data[idx + 1] = masked.data[idx + 2] = 175;
            masked.data[idx + 3] = 255;
        }
    }
    const obstructed = c.context.inspectFace(canvas, { getImageData: () => masked }, c.face);
    assert.equal(obstructed.code, 'FACE_OBSTRUCTED');
    assert.equal(obstructed.state, 'invalid');
    assert.equal(obstructed.message, 'Keep your eyes, nose, and mouth clearly visible.');

    // Face outside oval throughout entire capture window must produce 0 captured samples.
    const c2 = camera();
    const outFace = { ...c2.face, boundingBox: { originX: 340, originY: 200, width: 240, height: 240 } };
    c2.options.detector.detectForVideo = () => ({ detections: [outFace] });
    c2.options.count = 3;
    c2.options.poses = null;
    await assert.rejects(c2.context.captureSequence({ ...c2.options, expiresIn: 4 }), /timed out/);
    assert.deepEqual(c2.progress, []);
    assert.equal(c2.encoded(), 0);
});

test('excessive movement resets stability and prevents invalid sample counting', async () => {
    const c = camera();
    let step = 0;
    c.options.detector.detectForVideo = () => {
        // Oscillate face center by 4% every frame (exceeds maxFrameStep 0.024)
        const offset = (++step % 2 === 0) ? 26 : -26;
        return {
            detections: [{
                ...c.face,
                boundingBox: { ...c.face.boundingBox, originX: 200 + offset },
            }],
        };
    };
    c.options.count = 3;
    c.options.poses = null;
    await assert.rejects(c.context.captureSequence({ ...c.options, expiresIn: 4 }), /timed out/);
    assert.deepEqual(c.progress, []);
    assert.equal(c.encoded(), 0);
    assert.ok(c.hints.includes('Hold still.'));
});

test('detailed landmarks check eyes, brows, jaw, pose, oval contour and multiple people', () => {
    const { context } = camera();
    for (const i of [70, 300, 159, 374, 1, 61, 152, 397]) {
        const invalid = landmarks();
        invalid.faceLandmarks[0][i] = undefined;
        assert.equal(context.inspectLandmarks(invalid, 640, 640).code, 'LANDMARK_DETECTION_FAILED');
    }
    // Forehead landmark (#10) outside the top of the oval -> FACE_OUTSIDE_OVAL
    const outsideForehead = landmarks();
    outsideForehead.faceLandmarks[0][10] = { x: .5, y: .03 };
    assert.equal(context.inspectLandmarks(outsideForehead, 640, 640).code, 'FACE_OUTSIDE_OVAL');
    // Cheek landmark (#234) outside the left of the oval -> FACE_OUTSIDE_OVAL
    const outsideCheek = landmarks();
    outsideCheek.faceLandmarks[0][234] = { x: .10, y: .5 };
    assert.equal(context.inspectLandmarks(outsideCheek, 640, 640).code, 'FACE_OUTSIDE_OVAL');

    const pair = landmarks();
    pair.faceLandmarks.push([]);
    assert.equal(context.inspectLandmarks(pair, 640, 640).code, 'MULTIPLE_FACES');
    for (const i of [1, 2, 6]) {
        const tilted = landmarks();
        tilted.facialTransformationMatrixes[0].data[i] = .4;
        assert.equal(context.inspectLandmarks(tilted, 640, 640).code, 'HEAD_POSITION_INVALID');
    }
    assert.equal(context.inspectLandmarks(landmarks(), 640, 640).message, undefined);
});

test('frozen camera data is never captured twice or streamed', async () => {
    const c = camera();
    c.context.FileReader = class { readAsDataURL() { this.result = 'unchanged'; this.onload(); } };
    await assert.rejects(c.context.captureSequence(c.options), /timed out/);
    assert.deepEqual(c.progress, [1]);
    assert.equal(c.chunks.length, 0);
    assert.ok(c.hints.some(message => message.includes('repeated')));
});

test('quality diagnostics contain only bounded numeric readings and known statuses', async () => {
    const c = camera();
    c.face.categories[0].label = 'sensitive test label';
    await c.context.captureSequence(c.options);
    const snapshot = c.context.getFaceCaptureDiagnostics();
    assert.equal(snapshot.status, 'READY');
    assert.equal(snapshot.landmarks, 'checked');
    assert.equal(snapshot.face_confidence, .94);
    assert.equal(snapshot.selected, 5);
    assert.equal(snapshot.singleFace, snapshot.analyzed);
    assert.ok(snapshot.steadyMs >= 450 && snapshot.goodFrames >= 6);
    assert.ok(Object.values(snapshot).every(value => ['READY', 'checked'].includes(value) || Number.isFinite(value)));
    c.context.clearFaceGuidanceDiagnostics();
    assert.equal(c.context.getFaceCaptureDiagnostics(), null);
});

test('face guidance gives an unobstructed alignment prompt when facial landmarks are missing', () => {
    const c = camera();
    const guidance = c.context.inspectFace(c.options.canvas, c.options.canvas.getContext('2d'), {
        ...c.face,
        keypoints: [],
    });
    assert.equal(guidance.message, 'Keep your eyes, nose, and mouth clearly visible.');
});

test('face guidance asks for lighting or refocus when a sample is too dark or blurred', () => {
    const c = camera();
    const canvas = { width: 240, height: 240 };
    const darkPixels = new Uint8ClampedArray(100 * 100 * 4);
    for (let i = 0; i < darkPixels.length; i += 4) {
        const v = (i / 4) % 5 < 2 ? 25 : 10;
        darkPixels[i] = darkPixels[i + 1] = darkPixels[i + 2] = v;
        darkPixels[i + 3] = 255;
    }
    const dark = { getImageData: () => ({ data: darkPixels }) };
    const alignment = {
        categories: [{ score: .94 }],
        boundingBox: { originX: 70, originY: 70, width: 100, height: 100 },
        keypoints: [{ x: .4, y: .4 }, { x: .6, y: .4 }, { x: .5, y: .5 }, { x: .5, y: .6 }],
    };
    assert.equal(c.context.inspectFace(canvas, dark, alignment).message, 'Improve the lighting.');

    const softGradient = new Uint8ClampedArray(100 * 100 * 4);
    for (let y = 0; y < 100; y++) {
        for (let x = 0; x < 100; x++) {
            const index = (y * 100 + x) * 4;
            const value = 75 + x * 0.65 + y * 0.35;
            softGradient[index] = softGradient[index + 1] = softGradient[index + 2] = value;
            softGradient[index + 3] = 255;
        }
    }
    const flat = { getImageData: () => ({ data: softGradient }) };
    assert.equal(c.context.inspectFace(canvas, flat, alignment).message, 'Image is blurry. Please adjust your position.');
});

test('adaptive lightweight capture preserves sample count and minimum duration', async () => {
    const c = camera(true);
    const frames = await c.context.captureSequence({ ...c.options, cameraInitMs: 123 });
    assert.equal(frames.length, 5);
    assert.deepEqual(c.progress, [1, 2, 3, 4, 5]);
    assert.ok(c.elapsed() >= 3500 && c.elapsed() < 5500);
    assert.equal(c.options.canvas.width, 0);
    const metrics = c.context.getFaceGuidanceDiagnostics();
    assert.equal(metrics.attempts, 1);
    assert.equal(metrics.completed, 1);
    assert.equal(metrics.cameraMs.medianMs, 123);
    assert.equal(metrics.encodeMs.count, 5);
});

test('interrupted capture records a failure without retaining camera data', async () => {
    const c = camera(true);
    c.options.detector.detectForVideo = () => { c.signal.abort(); return { detections: [] }; };
    await assert.rejects(c.context.captureSequence(c.options), { name: 'AbortError' });
    const metrics = c.context.getFaceGuidanceDiagnostics();
    assert.equal(metrics.attempts, 1);
    assert.equal(metrics.completed, 0);
    assert.equal(metrics.cameraMs, null);
    assert.equal(metrics.encodeMs, null);
});

test('multiple faces discard tracked frames and invalidate a previously uploaded prefix', async () => {
    const c = camera();
    let second = false, reset = 0;
    c.options.onReset = () => reset++;
    c.options.detector.detectForVideo = () => {
        if (!second && c.chunks.length) {
            second = true;
            return { detections: [c.face, c.face] };
        }
        return { detections: [c.face] };
    };
    const frames = await c.context.captureSequence(c.options);
    assert.equal(reset, 1);
    assert.equal(c.chunks.length, 1);
    assert.deepEqual(c.progress, [1, 2, 0, 1, 2, 3, 4, 5]);
    assert.equal(frames.includes(c.chunks[0][0]), false);
});

test('enrollment keeps three blobs local, stops on interruption and rejects old tickets', async () => {
    const c = camera();
    const samples = await c.context.captureSequence({ ...c.options, count: 3, asBlobs: true, poses: null, onChunk: null });
    assert.equal(samples.length, 3);
    assert.ok(samples.every(s => s instanceof Blob));
    assert.deepEqual(c.progress, [1, 2, 3]);
    await assert.rejects(c.context.captureSequence({ ...c.options, poses: ['front', 'left'] }), /Refresh/);
    c.options.video.readyState = 0;
    await assert.rejects(c.context.captureSequence(c.options), /paused/);
    c.signal.abort();
    await assert.rejects(c.context.captureSequence(c.options), { name: 'AbortError' });
});

test('only acknowledged frame indices are omitted from the final upload and reset forces full resubmission', async () => {
    const c = camera();
    const all = ['a', 'b', 'c', 'd', 'e'];
    c.context.fetch = async () => ({ ok: true, json: async () => ({ ok: true, stored: [0, 1, 4] }) });
    c.context.setTimeout = setTimeout;
    const streamer = c.context.createChunkStreamer({ url: '/chunk', graceMs: 50 });
    streamer.enqueue(0, all.slice(0, 2));
    const final = await streamer.buildFinalPayload(all);
    assert.deepEqual({ ...final.frames_by_index }, { 2: 'c', 3: 'd', 4: 'e' });
    streamer.abort();
    assert.equal((await streamer.buildFinalPayload(all)).live_frames, all);
    c.context.fetch = async () => new Promise(() => {});
    const slow = c.context.createChunkStreamer({ url: '/chunk', graceMs: 10 });
    slow.enqueue(0, all.slice(0, 2));
    assert.equal((await slow.buildFinalPayload(all)).live_frames, all);
});

test('quality hysteresis holds brief <=400ms soft adjust dips without resetting countdown while failing hard errors immediately', () => {
    const { context } = camera();
    const h = context.createQualityHysteresis({ graceMs: 420, livenessMode: false });
    const validSample = { cx: 0.5, cy: 0.5, positioned: true, lit: true, sharp: true, state: 'valid' };
    assert.equal(h.observe(validSample, true, 1000).gateSatisfied, true);

    // Soft lighting adjust dip for 250ms stays held without resetting countdown.
    const softDip = { cx: 0.505, cy: 0.5, code: 'INSUFFICIENT_LIGHTING', state: 'adjust', message: 'Improve the lighting.', positioned: true };
    const held = h.observe(softDip, false, 1250);
    assert.equal(held.gateSatisfied, true);
    assert.equal(held.isGraceHold, true);

    // Persisting beyond graceMs (420ms) cleanly releases back to adjust.
    const expired = h.observe(softDip, false, 1700);
    assert.equal(expired.gateSatisfied, false);

    // Hard safety failures (e.g. face outside oval) bypass grace immediately (0ms).
    assert.equal(h.observe(validSample, true, 2000).gateSatisfied, true);
    const hardFail = h.observe({ cx: 0.5, cy: 0.5, code: 'FACE_OUTSIDE_OVAL', state: 'invalid', message: 'Move your face to the middle of the picture.' }, false, 2050);
    assert.equal(hardFail.gateSatisfied, false);
    assert.equal(hardFail.isGraceHold, false);
});

test('livenessMode permits natural eyelid blinks, prompts for natural motion, counts down 3-2-1, and disables manual capture', async () => {
    const c = camera();
    // Simulate a natural blink (upper eyelid y >= lower eyelid y) in landmarks.
    const blinkLandmarks = landmarks();
    blinkLandmarks.faceLandmarks[0][159].y = 0.52;
    blinkLandmarks.faceLandmarks[0][145].y = 0.50;
    const normalResult = c.context.inspectLandmarks(blinkLandmarks, 640, 640, c.context.captureQuality);
    assert.equal(normalResult.code, 'LANDMARK_DETECTION_FAILED');
    const livenessLimits = c.context.resolveCaptureLimits(c.context.captureQuality, { livenessMode: true });
    const liveResult = c.context.inspectLandmarks(blinkLandmarks, 640, 640, livenessLimits);
    assert.equal(liveResult.message, undefined, 'livenessMode should allow natural blinks');

    // Run 3-frame livenessMode capture with 2400ms countdown and verify 3 -> 2 -> 1 + motion prompt.
    const seenSeconds = [];
    const seenMessages = [];
    const frames = await c.context.captureSequence({
        ...c.options,
        count: 3,
        asBlobs: true,
        poses: null,
        onChunk: null,
        livenessMode: true,
        allowManual: false,
        countdownMs: 2400,
        onGuide(msg, state, _dir, secs) {
            seenMessages.push(msg);
            if (state === 'valid' && secs) seenSeconds.push(secs);
        },
    });
    assert.equal(frames.length, 3);
    assert.ok(seenSeconds.includes(3) && seenSeconds.includes(2) && seenSeconds.includes(1),
        `expected 3, 2, 1 countdown steps, saw: ${seenSeconds.join(',')}`);
    assert.ok(seenMessages.some(m => m.includes('Blink naturally')));
    assert.equal(seenMessages.some(m => m.includes('Hold still for liveness')), false);
});

test('capture controls preserve fixed action height with data-capturing instead of display:none and omit actions when allowManual is false', () => {
    const { context } = camera();
    const created = [];
    function makeEl(tag) {
        const el = {
            tagName: tag.toUpperCase(),
            className: '',
            hidden: false,
            disabled: false,
            textContent: '',
            dataset: {},
            children: [],
            style: { setProperty() {}, removeProperty() {} },
            append(...items) { items.forEach(i => { i.parentNode = el; el.children.push(i); }); },
            after(item) { created.push(item); },
            remove() {},
        };
        return el;
    }
    context.document.createElement = makeEl;
    const anchor = makeEl('p');
    const box = makeEl('div');
    const video = { parentElement: box, videoWidth: 640, videoHeight: 480, clientWidth: 320, clientHeight: 240, addEventListener() {}, removeEventListener() {} };

    const withManual = context.createCaptureControls(anchor, video, { allowManual: true });
    const panel1 = created[0];
    const actionsEl = panel1.children.find(c => c.className === 'face-sample-actions');
    assert.ok(actionsEl, 'expected actions row when allowManual is true');
    withManual.update({ positioned: true, lit: true, sharp: true, state: 'valid' }, true, true);
    assert.equal(actionsEl.hidden, false, 'actions container must NOT collapse via hidden during capture');
    assert.equal(actionsEl.dataset.capturing, '1');
    withManual.dispose();

    created.length = 0;
    const noManual = context.createCaptureControls(anchor, video, { allowManual: false });
    const panel2 = created[0];
    assert.equal(panel2.dataset.manualDisabled, '1');
    assert.equal(panel2.children.some(c => c.className === 'face-sample-actions'), false);
    noManual.dispose();
});

test('confirmReview: false skips manual confirmation pause and streams chunks automatically on 5-frame verification', async () => {
    const c = camera();
    const createdPanels = [];
    function makeControlEl(tag) {
        const el = {
            tagName: tag.toUpperCase(),
            className: '',
            hidden: false,
            disabled: false,
            textContent: '',
            dataset: {},
            children: [],
            style: { setProperty() {}, removeProperty() {} },
            append(...items) { items.forEach(i => { i.parentNode = el; el.children.push(i); }); },
            after(item) { createdPanels.push(item); },
            remove() {},
        };
        return el;
    }
    const origCreateElement = c.context.document.createElement;
    c.context.document.createElement = tag => (tag === 'canvas' ? origCreateElement(tag) : makeControlEl(tag));
    const anchor = makeControlEl('div');
    c.options.video.parentElement = anchor;
    c.options.video.addEventListener = () => {};
    c.options.video.removeEventListener = () => {};

    const seenStates = [];
    const frames = await c.context.captureSequence({
        ...c.options,
        controlsAfter: anchor,
        livenessMode: true,
        allowManual: false,
        confirmReview: false,
        onGuide(msg, state) {
            c.hints.push(msg);
            seenStates.push(state);
        },
    });
    assert.equal(frames.length, 5);
    assert.equal(c.chunks.length, 1, 'Progressive 2-frame chunk should stream during capture when confirmReview is false');
    assert.deepEqual(c.chunks[0], frames.slice(0, 2));
    assert.equal(seenStates.includes('review'), false, 'Must not pause in review state when confirmReview is false');
    assert.equal(createdPanels.length, 1, 'Readiness pills panel should still mount');
    assert.equal(createdPanels[0].dataset.manualDisabled, '1');
});

test('inner-skin metering and adaptive low-light limits tolerate dark bangs/haircuts and dim rooms while rejecting pitch dark and blur', () => {
    const c = camera(), canvas = c.options.canvas;
    const baseData = canvas.getContext('2d').getImageData(0, 0, 240, 240).data;

    // 1. Paint jet-black bangs along top hair crown (rows 0..45) and side hair (cols < 32 / > 208).
    // Inner facial skin stays well exposed -> must NOT fail with INSUFFICIENT_LIGHTING.
    const bangsData = new Uint8ClampedArray(baseData);
    for (let r = 0; r < 240; r++) {
        for (let col = 0; col < 240; col++) {
            if (r < 45 || col < 32 || col > 208) {
                const idx = (r * 240 + col) * 4;
                bangsData[idx] = bangsData[idx + 1] = bangsData[idx + 2] = 4;
                bangsData[idx + 3] = 255;
            }
        }
    }
    const bangsResult = c.context.inspectFace(canvas, { getImageData: () => ({ data: bangsData }) }, c.face);
    assert.equal(bangsResult.state, 'valid');
    assert.equal(bangsResult.code, undefined);

    const original = c.context.inspectFace(canvas, { getImageData: () => ({ data: baseData }) }, c.face);
    assert.equal(bangsResult.faceLuma, original.faceLuma);
    assert.equal(bangsResult.quality, original.quality, 'edges around a new haircut must not win frame selection');

    const sideLit = new Uint8ClampedArray(baseData);
    for (let y = 96; y < 144; y++) {
        for (let x = 45; x < 195; x++) {
            const i = (y * 240 + x) * 4;
            const value = sideLit[i] + (x < 120 ? -55 : 55);
            sideLit[i] = sideLit[i + 1] = sideLit[i + 2] = value;
        }
    }
    const uneven = c.context.inspectFace(canvas, { getImageData: () => ({ data: sideLit }) }, c.face);
    assert.equal(uneven.state, 'valid');
    assert.ok(uneven.sideDifference > 90);
    assert.ok(original.quality > uneven.quality, 'prefer even exposure over deep side shadows');

    // 2. Dim sharp face (brightness ~46, realistic facial contrast ~19) passes liveness low-light limits cleanly.
    const dimSharp = new Uint8ClampedArray(240 * 240 * 4);
    for (let r = 0; r < 240; r++) {
        for (let col = 0; col < 240; col++) {
            const idx = (r * 240 + col) * 4;
            const v = Math.round(46 + 22 * Math.sin(col / 3.5) * Math.cos(r / 3.5));
            dimSharp[idx] = dimSharp[idx + 1] = dimSharp[idx + 2] = v;
            dimSharp[idx + 3] = 255;
        }
    }
    const lowLightLimits = c.context.resolveCaptureLimits(c.context.captureQuality, {
        livenessMode: true,
        lowLightBoost: 0.35,
    });
    const dimRes = c.context.inspectFace(canvas, { getImageData: () => ({ data: dimSharp }) }, c.face, lowLightLimits);
    assert.equal(dimRes.state, 'valid');
    assert.equal(dimRes.lit, true);
    assert.equal(dimRes.sharp, true);

    // 3. Pitch-dark frame (brightness ~18) is still strictly rejected even under low-light boost.
    const pitchDark = new Uint8ClampedArray(baseData.length);
    for (let i = 0; i < baseData.length; i += 4) {
        const v = Math.round(baseData[i] * 0.14);
        pitchDark[i] = pitchDark[i + 1] = pitchDark[i + 2] = v;
        pitchDark[i + 3] = 255;
    }
    const pitchRes = c.context.inspectFace(canvas, { getImageData: () => ({ data: pitchDark }) }, c.face, lowLightLimits);
    assert.equal(pitchRes.code, 'INSUFFICIENT_LIGHTING');
    assert.equal(pitchRes.state, 'invalid');

    // 4. Blurry dim frame (smooth low-frequency gradient around brightness ~54, contrast ~13) still fails as blurry.
    const dimBlurry = new Uint8ClampedArray(240 * 240 * 4);
    for (let r = 0; r < 240; r++) {
        for (let col = 0; col < 240; col++) {
            const idx = (r * 240 + col) * 4;
            const v = Math.round(18 + (col / 240) * 56 + (r / 240) * 28);
            dimBlurry[idx] = dimBlurry[idx + 1] = dimBlurry[idx + 2] = v;
            dimBlurry[idx + 3] = 255;
        }
    }
    const blurRes = c.context.inspectFace(canvas, { getImageData: () => ({ data: dimBlurry }) }, c.face, lowLightLimits);
    assert.equal(blurRes.code, 'IMAGE_TOO_BLURRY');
});

test('camera quality and speed profiles adapt canvas resolution, soft optics, stability streaks, and live captions', () => {
    const { context } = camera();

    const slowVga = context.detectCameraQualityProfile({
        width: 640, height: 480, frameRate: 14, fixedFocus: true, analysisMs: 85, performanceProfile: 'lightweight', allowCompactResolution: true,
    });
    assert.equal(slowVga.resolutionTier, 'vga');
    assert.equal(slowVga.opticsTier, 'soft');
    assert.equal(slowVga.speedTier, 'slow');

    const fastFhd = context.detectCameraQualityProfile({
        width: 1920, height: 1080, frameRate: 30, fixedFocus: false, noiseRatio: 1.5, analysisMs: 18, performanceProfile: 'high', allowCompactResolution: true,
    });
    assert.equal(fastFhd.resolutionTier, 'fhd');
    assert.equal(fastFhd.opticsTier, 'crisp');
    assert.equal(fastFhd.speedTier, 'fast');

    const reviewProfile = context.detectCameraQualityProfile({ width: 720, height: 1280, analysisMs: 85 });
    const reviewLimits = context.resolveCaptureLimits(context.captureQuality, { cameraProfile: reviewProfile });
    const portrait = {};
    context.drawPreview({ videoWidth: 720, videoHeight: 1280 }, portrait, { drawImage() {} }, reviewLimits);
    assert.deepEqual(portrait, { width: 720, height: 1280 });

    const slowLimits = context.resolveCaptureLimits(context.captureQuality, { livenessMode: true, cameraProfile: slowVga });
    const fastLimits = context.resolveCaptureLimits(context.captureQuality, { livenessMode: true, cameraProfile: fastFhd });
    assert.equal(slowLimits.maxLongSide, 768);
    assert.equal(fastLimits.maxLongSide, 1280);
    assert.equal(slowLimits.required, 4);
    assert.equal(slowLimits.sampleStreak, 2);
    assert.ok(slowLimits.focus < fastLimits.focus, 'soft fixed-focus optics should get a lower focus threshold');

    // Compact SD webcam (480x360) succeeds under livenessMode resolved limits while default captureQuality still rejects < 640x480.
    const sdCanvas = {};
    context.drawPreview({ videoWidth: 480, videoHeight: 360 }, sdCanvas, { drawImage() {} }, slowLimits);
    assert.deepEqual(sdCanvas, { width: 480, height: 360 });

    // Dynamic stability window honors slow-device 4-frame streak with >= 420ms wall-clock span.
    const stability = context.createStabilityWindow(context.captureQuality);
    const good = { cx: .5, cy: .5, width: .45 };
    assert.equal(stability.observe(good, 0, slowLimits).ready, false);
    assert.equal(stability.observe(good, 160, slowLimits).ready, false);
    assert.equal(stability.observe(good, 320, slowLimits).ready, false);
    assert.equal(stability.observe(good, 480, slowLimits).ready, true);

    // Adaptive live captions provide camera-warmup, fixed-focus distance, and low-FPS directions.
    const warmup = context.buildAdaptiveCaption(
        { code: 'INSUFFICIENT_LIGHTING', state: 'adjust', message: 'Improve the lighting.' },
        { livenessMode: true, cameraProfile: slowVga, elapsedMs: 250, allowWarmup: true }
    );
    assert.equal(warmup.isWarmup, true);
    assert.equal(warmup.message, 'Adjusting to your camera…');

    const fixedBlur = context.buildAdaptiveCaption(
        { code: 'IMAGE_TOO_BLURRY', state: 'adjust', message: 'Image is blurry. Please adjust your position.', width: 0.62 },
        { livenessMode: true, cameraProfile: slowVga, elapsedMs: 1200, allowWarmup: true }
    );
    assert.ok(fixedBlur.direction.includes('Fixed-focus camera'));

    const lowFpsHold = context.buildAdaptiveCaption(
        { state: 'adjust' },
        { livenessMode: true, cameraProfile: slowVga, elapsedMs: 1200, allowWarmup: true }
    );
    assert.ok(lowFpsHold.direction.includes('Low frame rate'));
});

test('grainy camera frames are located on a clean view without weakening the bystander veto', () => {
    const { context } = camera();
    const canvas = { width: 1280, height: 720 };
    const view = { render: () => ({ width: 160, height: 90 }) };
    const face = (score, originX = 50) => ({
        boundingBox: { originX, originY: 30, width: 48, height: 48 }, categories: [{ score }], keypoints: [{ x: .4, y: .4 }],
    });
    const retry = (original, cleaned) => context.retryDetectionClean({ detections: original }, () => ({ detections: cleaned }), canvas, view).detections;

    const [located] = retry([], [face(.9)]);
    assert.deepEqual({ ...located.boundingBox }, { originX: 400, originY: 240, width: 384, height: 384 });
    assert.deepEqual(located.keypoints, [{ x: .4, y: .4 }]);
    assert.equal(retry([face(.72)], [face(.9)])[0].categories[0].score, .9);
    // A clear original, or a worse retry, keeps the original result.
    assert.equal(retry([face(.93, 7)], [face(.99)])[0].boundingBox.originX, 7);
    assert.equal(retry([face(.75, 7)], [face(.71)])[0].boundingBox.originX, 7);
    assert.equal(retry([face(.75, 7)], [])[0].boundingBox.originX, 7);
    // Two people in either image always remain two people.
    assert.equal(retry([face(.9), face(.8)], [face(.9)]).length, 2);
    assert.equal(retry([face(.75)], [face(.9), face(.8)]).length, 2);

    const found = { faceLandmarks: [[]] }, missing = { faceLandmarks: [] };
    assert.equal(context.retryLandmarksClean(missing, () => found, canvas, view), found);
    assert.equal(context.retryLandmarksClean(found, () => { throw new Error('unexpected retry'); }, canvas, view), found);
});

test('a 640 x 360 webcam completes the standard attendance capture', async () => {
    const c = camera();
    c.options.video.videoWidth = 640;
    c.options.video.videoHeight = 360;
    c.face.boundingBox = { originX: 220, originY: 90, width: 200, height: 200 };
    const frames = await c.context.captureSequence(c.options);
    assert.equal(frames.length, 5);
});

const boxAt = (cx, cy, size, width = 1280, height = 720) => ({
    originX: cx * width - size / 2, originY: cy * height - size / 2, width: size, height: size,
});

test('the guide follows and fits the face, ignores jitter and returns to the middle', () => {
    const { context } = camera();
    const limits = context.resolveCaptureLimits(undefined, { livenessMode: true });
    const guide = context.createGuideTracker();
    const see = (box, now) => guide.observe(box, 1280, 720, limits, now);
    const idle = see(null, 0);
    assert.equal(idle.cx, .5);
    const near = see(boxAt(.35, .5, 280), 100);
    assert.ok(Math.abs(near.cx - .35) < .01, near.cx);
    assert.ok(near.rx < idle.rx);
    assert.ok(Math.abs(near.heightPx / near.widthPx - 1.28) < .001, 'keeps its proportions');
    assert.equal(see(boxAt(.352, .503, 284), 200), near, 'jitter does not move the guide');
    const small = context.createGuideTracker().observe(boxAt(.5, .5, 190), 1280, 720, limits, 0);
    assert.ok(small.rx < near.rx);
    let moved = near;
    for (let i = 0; i < 8; i++) moved = see(boxAt(.6, .5, 280), 300 + i * 100);
    assert.ok(Math.abs(moved.cx - .6) < .01, moved.cx);
    assert.equal(see(null, 1200), moved, 'a brief detection gap does not move the guide');
    assert.equal(see(null, 2000).cx, .5);
});

test('the guide never leaves the picture or its allowed range', () => {
    const { context } = camera();
    for (const [width, height] of [[1280, 720], [720, 1280], [640, 480], [640, 360]]) {
        for (const cx of [0, .2, .8, 1]) for (const cy of [0, .3, .9]) for (const size of [60, 200, 600]) {
            const g = context.createGuideTracker().observe(boxAt(cx, cy, size, width, height), width, height);
            assert.ok(g.cx - g.rx >= 0 && g.cx + g.rx <= 1 && g.cy - g.ry >= 0 && g.cy + g.ry <= 1);
            assert.ok(Math.abs(g.cx - .5) <= .2401 && Math.abs(g.cy - .5) <= .1401);
        }
    }
});

test('following the face changes only its position check, never distance or image quality', () => {
    const c = camera();
    const limits = c.context.resolveCaptureLimits(undefined, { livenessMode: true });
    const inspect = (box, follow = true) => {
        const canvas = { width: 1280, height: 720 };
        const at = (u, v) => ({ x: (box.originX + box.width * u) / 1280, y: (box.originY + box.height * v) / 720 });
        const face = { boundingBox: box, categories: [{ score: .95 }], keypoints: [at(.3, .3), at(.7, .3), at(.5, .55), at(.5, .78)] };
        const guide = follow ? c.context.createGuideTracker().observe(box, 1280, 720, limits, 0) : null;
        return c.context.inspectFace(canvas, c.options.canvas.getContext('2d'), face, limits, null, guide);
    };
    const side = boxAt(.32, .5, 270);
    assert.equal(inspect(side, false).code, 'FACE_OUTSIDE_OVAL');
    assert.equal(inspect(side).positioned, true);
    assert.equal(inspect(boxAt(.32, .5, 120)).code, 'FACE_TOO_SMALL');
    assert.equal(inspect(boxAt(.5, .5, 640)).code, 'FACE_TOO_CLOSE');
    assert.equal(inspect(boxAt(.04, .5, 270)).code, 'FACE_OUTSIDE_OVAL');
});

test('glasses glare is named before upload, while a bright scene or a small highlight is not glare', () => {
    const c = camera(), canvas = c.options.canvas;
    const clean = canvas.getContext('2d').getImageData(0, 0, 240, 240);
    const [e1, e2] = c.face.keypoints.map(p => ({
        x: p.x * canvas.width - c.face.boundingBox.originX, y: p.y * canvas.height - c.face.boundingBox.originY }));
    const unit = Math.hypot(e2.x - e1.x, e2.y - e1.y);
    const inspect = (halfWidth, halfHeight, lift = 0) => {
        const data = new Uint8ClampedArray(clean.data);
        for (let i = 0; lift && i < data.length; i++) if (i % 4 !== 3) data[i] += lift;
        for (let y = Math.ceil(e1.y - halfHeight * unit); y < e1.y + halfHeight * unit; y++) {
            for (let x = Math.ceil(e1.x - halfWidth * unit); x < e1.x + halfWidth * unit; x++) {
                data.fill(252, (y * 240 + x) * 4, (y * 240 + x) * 4 + 4);
            }
        }
        return c.context.inspectFace(canvas, { getImageData: () => ({ data }) }, c.face);
    };
    const glare = inspect(.35, .2);
    assert.deepEqual([glare.code, glare.state], ['FACE_GLARE', 'adjust']);
    assert.match(glare.message, /glasses/);
    assert.ok(!glare.lit);
    const plain = inspect(0, 0), small = inspect(.12, .1);
    assert.equal(plain.eyeGlare, 0);
    assert.notEqual(small.code, 'FACE_GLARE');
    assert.ok(small.eyeGlare > 0 && small.eyeGlare < .36);
    assert.notEqual(inspect(.35, .2, 100).code, 'FACE_GLARE');
});

test('a far or dim face on a computer camera gets advice for a few seconds, then scans anyway', () => {
    const { context } = camera();
    const { rx } = context.getOvalBounds(1280, 720);
    // Face widths are shares of a 1280 x 720 picture.
    const good = (width, brightness = 120) => ({
        code: null, state: 'valid', message: null, width, height: width * 1280 / 720, ovalRx: rx, brightness,
    });
    const hold = context.createBestPictureHold();
    const far = good(.23);
    assert.equal(hold.apply(far, 1000), true);
    assert.deepEqual([far.code, far.state, far.message], ['FACE_TOO_SMALL', 'adjust', 'Move a little closer.']);
    assert.equal(hold.apply(good(.27), 2000), false, 'a well placed, bright face scans at once');
    assert.equal(context.createBestPictureHold().apply(good(.27, 92), 0), true, 'webcam scans this dim were always refused');
    assert.equal(context.createBestPictureHold().apply(good(.27, 118), 0), false);
    const dim = good(.27, 70);
    assert.equal(hold.apply(dim, 3000), true);
    assert.deepEqual([dim.code, dim.state], ['INSUFFICIENT_LIGHTING', 'adjust']);
    assert.match(dim.message, /light in front of you/);
    const both = good(.23, 70);
    hold.apply(both, 10900);
    assert.equal(both.code, 'FACE_TOO_SMALL', 'moving closer to the screen also brings light');
    const late = good(.23, 70);
    assert.equal(hold.apply(late, 11000), false, 'both hints share one short wait, so the scan is never blocked');
    assert.equal(late.code, null);
    assert.equal(hold.apply(good(.23), 14000), false, 'the wait is not repeated');

    const lit = context.createBestPictureHold();
    const changing = good(.27, 130);
    assert.equal(lit.apply(changing, 0, true), true, 'no samples while the page light and the camera are still changing');
    assert.deepEqual([changing.state, changing.message], ['adjust', 'Adjusting to your lighting…']);
    assert.equal(lit.apply(good(.27, 130), 2000, false), false);
    assert.equal(lit.apply(good(.27, 130), 10000, true), false, 'this shares the same limited wait');

    const other = context.createBestPictureHold();
    const blurry = { ...good(.23), code: 'IMAGE_TOO_BLURRY', state: 'adjust', message: 'Blurry' };
    assert.equal(other.apply(blurry, 0), false);
    assert.equal(blurry.message, 'Blurry');
    assert.equal(other.apply(good(NaN, NaN), 0), false);
    // The same head size in a 640 x 480 picture is judged the same way.
    const vga = context.getOvalBounds(640, 480).rx;
    const onVga = width => ({ ...good(width * vga / rx), height: width * vga / rx * 640 / 480, ovalRx: vga });
    assert.equal(other.apply(onVga(.27), 0), false);
    assert.equal(other.apply(onVga(.23), 0), true);
});

test('a face too close for the live-person check is asked to move back on every device', () => {
    const { context } = camera();
    // The browser box is square in pixels. Sizes are shares of the picture height.
    const seen = (size, w, h, brightness = 120) => ({
        code: null, state: 'valid', message: null, brightness, ovalRx: context.getOvalBounds(w, h).rx,
        width: size * h / w, height: size,
    });
    for (const [w, h, fine, close] of [[1280, 720, .50, .58], [720, 960, .48, .57], [720, 1280, .36, .42]]) {
        for (const closeOnly of [false, true]) {
            const good = seen(fine, w, h), near = seen(close, w, h);
            assert.equal(context.createBestPictureHold({ closeOnly }).apply(good, 0), false, `${w}x${h}`);
            assert.equal(context.createBestPictureHold({ closeOnly }).apply(near, 0), true, `${w}x${h}`);
            assert.deepEqual([near.code, near.state, near.message], ['FACE_TOO_CLOSE', 'adjust', 'Move back a little.']);
        }
    }
    const phone = context.createBestPictureHold({ closeOnly: true });
    assert.equal(phone.apply(seen(.2, 720, 1280, 60), 0, true), false, 'phones get no far, dim or page-light wait');
    assert.equal(phone.apply(seen(.45, 720, 1280), 1000), true);
    assert.equal(phone.apply(seen(.45, 720, 1280), 11000), false, 'it is advice, so the scan still goes ahead');
});

test('lighting advice names the cause and waits while the camera corrects itself', () => {
    const { context } = camera();
    const dark = { code: 'INSUFFICIENT_LIGHTING', faceLuma: 40, sideDifference: 5 };
    assert.equal(context.describeLighting(dark, 50).issue, 'dark');
    assert.equal(context.describeLighting(dark, 150).issue, 'backlit');
    assert.equal(context.describeLighting({ ...dark, sideDifference: 70 }, 50).issue, 'uneven');
    assert.equal(context.describeLighting({ code: 'OVEREXPOSED_IMAGE' }).issue, 'bright');
    assert.equal(context.describeLighting({ code: 'IMAGE_TOO_BLURRY' }), null);
    const caption = context.buildAdaptiveCaption({ ...dark, message: 'Too dark.' }, { correctingLight: true });
    assert.deepEqual([caption.message, caption.state], ['Adjusting to your lighting…', 'adjust']);
    assert.equal(context.buildAdaptiveCaption({ code: 'FACE_TOO_SMALL', message: 'Move closer.', state: 'adjust' },
        { correctingLight: true }).message, 'Move closer.');
    const pixels = new Uint8ClampedArray(32 * 24 * 4).fill(200);
    for (let y = 6; y < 24; y++) for (let x = 10; x < 22; x++) pixels.fill(20, (y * 32 + x) * 4, (y * 32 + x) * 4 + 4);
    assert.ok(Math.abs(context.measureSurroundings(pixels, 32, 24, { left: .35, right: .65, top: .3, bottom: .8 }) - 200) < 1);
});

test('the outline is drawn around the detected head on a mirrored preview', () => {
    const { context } = camera();
    const box = { originX: 300, originY: 200, width: 200, height: 200 };
    const bounds = context.fullFaceBox(box, 1280, 720, { foreheadExpand: .12, chinExpand: .04 });
    const face = context.measureOutline(bounds, [{ x: .28, y: .38 }, { x: .34, y: .38 }], 1280, 720);
    assert.equal(face.tilt, 0);
    assert.ok(face.rx > bounds.rx && face.ry > bounds.ry, 'the line stays outside the measured head');

    // 1280 x 720 fitted into 320 x 320 leaves 70 px above and below the picture.
    const view = { videoWidth: 1280, videoHeight: 720, clientWidth: 320, clientHeight: 320, offsetLeft: 5, offsetTop: 0 };
    const plain = context.placeOutline(face, view, false), mirrored = context.placeOutline(face, view, true);
    assert.ok(Math.abs(plain.x - (5 + 400 / 4)) < .01);
    assert.ok(Math.abs(mirrored.x - (5 + 320 - 400 / 4)) < .01);
    assert.ok(plain.y > 70 && plain.y < 250);
    assert.equal(context.placeOutline(face, { ...view, videoWidth: 0, videoHeight: 0 }, false), null);
});

test('the outline tilts with the head and ignores unusable eye points', () => {
    const { context } = camera();
    const bounds = { cx: .5, cy: .5, rx: .1, ry: .2 };
    const eyes = [{ x: .45, y: .40 }, { x: .55, y: .45 }];
    const tilt = context.measureOutline(bounds, eyes, 640, 480).tilt;
    assert.ok(Math.abs(tilt - Math.atan2(.05 * 480, .1 * 640)) < 1e-9);
    // The detector may list either eye first.
    assert.equal(context.measureOutline(bounds, [...eyes].reverse(), 640, 480).tilt, tilt);
    for (const bad of [null, [], [{ x: NaN, y: 0 }, { x: 1, y: 1 }], [{ x: .5, y: .1 }, { x: .51, y: .9 }]]) {
        assert.equal(context.measureOutline(bounds, bad, 640, 480).tilt, 0);
    }
    assert.equal(context.measureOutline(null, eyes, 640, 480), null);
    assert.equal(context.measureOutline({ ...bounds, rx: 0 }, eyes, 640, 480), null);

    const view = { videoWidth: 640, videoHeight: 480, clientWidth: 640, clientHeight: 480 };
    const face = context.measureOutline(bounds, eyes, 640, 480);
    assert.equal(context.placeOutline(face, view, true).tilt, -context.placeOutline(face, view, false).tilt);
    assert.match(context.outlinePath(context.placeOutline(face, view, false)), /^M[-\d. ]+(C[-\d. ]+){32}Z$/);
});

test('the line is four arcs that meet when the scan is done', () => {
    const { context } = camera();
    const arc = closed => Number.parseFloat(context.outlineDashes(closed).array);
    assert.ok(arc(0) > 5 && arc(0) < arc(.5) && arc(.5) < 25);
    assert.equal(arc(0) + Number(context.outlineDashes(0).array.split(' ')[1]), 25, 'the pattern repeats four times in 100');
    assert.equal(context.outlineDashes(1).array, 'none');
    assert.deepEqual(context.outlineDashes(7), context.outlineDashes(1));
    assert.deepEqual(context.outlineDashes(-1), context.outlineDashes(0));
});

// 478 points on an egg-shaped face: 80 px wide, 120 px high, seen in a 640 x 480 picture.
function facePoints(tilt, bulge = 0) {
    const place = (u, v) => ({ x: (320 + u * Math.cos(tilt) - v * Math.sin(tilt)) / 640, y: (240 + u * Math.sin(tilt) + v * Math.cos(tilt)) / 480 });
    const points = Array.from({ length: 478 }, (_, i) => {
        const a = i / 478 * Math.PI * 2, u = Math.cos(a) * 40;
        return place(u > 0 ? u + bulge * Math.max(0, Math.sin(a)) : u, Math.sin(a) * 60);
    });
    points[10] = place(0, -60);
    points[152] = place(0, 60);
    return { faceLandmarks: [points] };
}

test('the outline traces the edge of the face at any tilt', () => {
    const { context } = camera();
    for (const tilt of [0, .4, -.9, 1.3]) {
        const face = context.traceOutline(facePoints(tilt), 640, 480);
        assert.ok(Math.abs(face.tilt - tilt) < 1e-6);
        assert.ok(face.rx * 640 > 40 && face.rx * 640 < 45 && face.ry * 480 > 60 && face.ry * 480 < 67, 'just outside the skin');
        assert.ok(Math.abs(face.cx * 640 - 320) < 5 && Math.abs(face.cy * 480 - 240) < 5);
        assert.equal(face.shape.length, 32);
        assert.ok(face.shape.every(r => Math.abs(r - 1) < .03), 'an oval face gives an oval line');
    }
    const view = { videoWidth: 640, videoHeight: 480, clientWidth: 640, clientHeight: 480 };
    const turned = context.traceOutline(facePoints(0, 25), 640, 480);
    const plain = context.placeOutline(turned, view, false), mirrored = context.placeOutline(turned, view, true);
    assert.notEqual(plain.shape[4].toFixed(3), plain.shape[12].toFixed(3), 'a turned face is not symmetric');
    assert.equal(mirrored.shape[4], plain.shape[12]);
    assert.equal(mirrored.shape[0], plain.shape[16]);

    const two = facePoints(0);
    two.faceLandmarks.push(two.faceLandmarks[0]);
    const broken = facePoints(0);
    broken.faceLandmarks[0][3] = { x: NaN, y: 0 };
    for (const bad of [null, {}, { faceLandmarks: [] }, two, broken]) assert.equal(context.traceOutline(bad, 640, 480), null);
});

test('a traced line is carried along by the detector points', () => {
    const { context } = camera();
    const face = context.traceOutline(facePoints(0), 640, 480);
    const from = [[-15, -15], [15, -15], [0, 5], [0, 25]].map(([u, v]) => ({ x: (320 + u) / 640, y: (240 + v) / 480 }));
    const a = .3, move = ({ x, y }) => {
        const u = (x * 640 - 320) * 1.2, v = (y * 480 - 240) * 1.2;
        return { x: (360 + u * Math.cos(a) - v * Math.sin(a)) / 640, y: (250 + u * Math.sin(a) + v * Math.cos(a)) / 480 };
    };
    const next = context.carryOutline(face, from, from.map(move), 640, 480), centre = move({ x: face.cx, y: face.cy });
    assert.ok(Math.abs(next.tilt - a) < 1e-6 && Math.abs(next.rx / face.rx - 1.2) < 1e-6);
    assert.ok(Math.abs(next.cx - centre.x) < 1e-6 && Math.abs(next.cy - centre.y) < 1e-6);
    assert.equal(next.shape, face.shape);
    assert.equal(context.carryOutline(face, from, from.slice(0, 2), 640, 480), null);
    assert.equal(context.carryOutline(face, from, from.map(p => ({ x: p.x * 3, y: p.y * 3 })), 640, 480), null, 'a wild reading');
});

test('without face points, a turned head gets a narrower line', () => {
    const { context } = camera();
    const bounds = { cx: .5, cy: .5, rx: .1, ry: .2 };
    const points = nose => [{ x: .45, y: .45 }, { x: .55, y: .45 }, { x: nose, y: .52 }];
    const turn = nose => context.measureOutline(bounds, points(nose), 640, 480).turn;
    assert.ok(Math.abs(turn(.5)) < 1e-9, 'a front view is not turned');
    assert.ok(turn(.53) > .4 && turn(.47) < -.4);
    assert.equal(turn(.9), 1);
    assert.equal(context.measureOutline(bounds, points(.5).slice(0, 2), 640, 480).turn, 0, 'no nose, no turn');
    // A tilted head looking straight ahead is not a turned one: move the nose along the head's own axis.
    const a = .3, w = 640, h = 480;
    const spin = (u, v) => ({ x: .5 + (u * Math.cos(a) - v * Math.sin(a)) / w, y: .5 + (u * Math.sin(a) + v * Math.cos(a)) / h });
    assert.ok(Math.abs(context.measureOutline(bounds, [spin(-30, 0), spin(30, 0), spin(0, 35)], w, h).turn) < 1e-9);
    const front = context.headShape(0), side = context.headShape(1);
    assert.ok(side[0] < front[0] && side[8] === front[8], 'narrower, not shorter');
    assert.ok(front[4] < front[28], 'the jaw is narrower than the forehead');
});

test('the frame rests on a still face and keeps up with a moving one', () => {
    const { context } = camera();
    const face = cx => ({ cx, cy: .5, rx: .1, ry: .2, tilt: 0, turn: 0 });
    const still = context.createFaceFollower();
    let wander = 0;
    for (let i = 0; i < 60; i++) {
        still.see(face(.5 + (i % 2 ? .001 : -.001)), i * 66);
        if (i > 5) wander = Math.max(wander, Math.abs(still.where(i * 66).cx - .5));
    }
    assert.ok(wander < .0004, 'most detector noise is ignored: ' + wander);
    assert.equal(still.moving(59 * 66), false);

    const moving = context.createFaceFollower();
    for (let i = 0; i < 30; i++) moving.see(face(.2 + i * .01), i * 66);
    const last = 29 * 66, seen = .2 + 29 * .01;
    assert.ok(Math.abs(moving.where(last).cx - seen) < .003);
    const ahead = moving.where(last + 33).cx - moving.where(last).cx;
    assert.ok(ahead > .001 && ahead < .006, 'it moves on between detections: ' + ahead);
    assert.equal(moving.moving(last), true);
    assert.equal(moving.where(last + 5000).cx, moving.where(last + 70).cx, 'it never runs far ahead of the last detection');
    assert.equal(moving.moving(last + 5000), false);
    // A full check and a quick look can read the same frame, and a slow check can finish late.
    const twice = context.createFaceFollower();
    for (let i = 0; i < 10; i++) {
        twice.see(face(.5), i * 100);
        twice.see(face(.53), i * 100);
        assert.ok(Math.abs(twice.where(i * 100 + 70).cx - .515) < .03, 'one frame says nothing about speed: ' + twice.where(i * 100 + 70).cx);
    }
    const before = twice.where(900).cx;
    twice.see(face(.2), 700);
    assert.equal(twice.where(900).cx, before, 'an older frame changes nothing');
    moving.reset();
    assert.equal(moving.where(last), null);
});

test('the outline is followed between checks, never cleared by a miss, and stops on a slow device', async () => {
    const { context } = camera();
    let clock = 0, takes = 5, found = [{}], tracked = 0;
    context.performance.now = () => clock;
    const video = { readyState: 4, currentTime: 0, videoWidth: 1280, videoHeight: 720 };
    const make = () => context.createOutlineSampler({
        video, outline: { track: face => { assert.ok(face); tracked++; } }, measure: () => ({ cx: .5 }),
        detect: view => { assert.equal(view.width, 320); assert.equal(view.height, 180); clock += takes; return found; },
        wait: async ms => { clock += ms; video.currentTime += .033; },
    });
    let sampler = make();
    await sampler.rest(200);
    assert.ok(tracked >= 4 && clock >= 200 && clock < 215, tracked + ' looks in ' + clock);
    found = []; tracked = 0;
    await sampler.rest(200);
    assert.equal(tracked, 0);
    sampler.dispose();
    found = [{}]; takes = 60; tracked = 0;
    sampler = make();
    for (let i = 0; i < 12; i++) await sampler.rest(400);
    const before = tracked;
    await sampler.rest(400);
    assert.equal(tracked, before, 'it gave up');

    // The scan's own detailed look gives slow devices the real edge too.
    const lines = [], points = [[.4, .4], [.6, .4], [.5, .5], [.5, .6]].map(([x, y]) => ({ x, y }));
    sampler = context.createOutlineSampler({ video, outline: { track: face => lines.push(face.shape) }, wait: async () => {},
        measure: () => ({ shape: 'plain' }), detect: () => [{ keypoints: points }] });
    const picture = { width: 640, height: 480 };
    sampler.checked([{ keypoints: points }], picture, 0);
    sampler.learn({ cx: .5, cy: .5, rx: .1, ry: .2, tilt: 0, shape: 'edge' }, { keypoints: points }, 0);
    sampler.checked([{ keypoints: points }], picture, 1000);
    sampler.checked([{ keypoints: points }], picture, 5000);
    assert.deepEqual(lines, ['plain', 'edge', 'plain']);

    // An older edge is reused while the head looks the same way, but not once it has turned.
    const kept = [];
    let turn = 0;
    sampler = context.createOutlineSampler({ video, outline: { track: face => kept.push(face.shape) }, wait: async () => {},
        measure: () => ({ shape: 'plain', turn }), detect: () => [{ keypoints: points }] });
    sampler.learn({ cx: .5, cy: .5, rx: .1, ry: .2, tilt: 0, shape: 'edge' }, { keypoints: points }, 0);
    sampler.checked([{ keypoints: points }], picture, 1000);
    turn = .4;
    sampler.checked([{ keypoints: points }], picture, 1100);
    assert.deepEqual(kept, ['edge', 'plain']);

    // The slow edge search runs now and then. In between its line is carried along.
    let traced = 0, traceTakes = 30, shapes = [];
    const eyes = [[.4, .4], [.6, .4], [.5, .5], [.5, .6]].map(([x, y]) => ({ x, y }));
    const trace = () => context.createOutlineSampler({
        video, outline: { track: face => shapes.push(face && face.shape) }, measure: () => ({ shape: 'plain' }),
        detect: () => { clock += 5; return [{ keypoints: eyes }]; },
        trace: () => { traced++; clock += traceTakes; return { cx: .5, cy: .5, rx: .1, ry: .2, tilt: 0, shape: 'edge' }; },
        wait: async ms => { clock += ms; video.currentTime += .033; },
    });
    sampler = trace();
    await sampler.rest(2000);
    assert.ok(traced >= 5 && traced <= 11, traced + ' traces in two seconds');
    assert.ok(shapes.length > 30 && shapes.every(shape => shape === 'edge'));
    shapes = [];
    sampler.checked([{}, {}], { width: 640, height: 480 }, clock);
    assert.deepEqual(shapes, [null], 'two faces: no line');
    // Samples are taken from a still face, so the line rests and leaves the time to the scan.
    let ready = false;
    sampler = context.createOutlineSampler({
        video, outline: { track: face => shapes.push(face.shape), get ready() { return ready; } }, measure: () => ({ shape: 'plain' }),
        detect: () => { clock += 5; return [{ keypoints: eyes }]; },
        trace: () => { traced++; return { cx: .5, cy: .5, rx: .1, ry: .2, tilt: 0, shape: 'edge' }; },
        wait: async ms => { clock += ms; video.currentTime += .033; },
    });
    await sampler.rest(300);
    ready = true; traced = 0; shapes = [];
    await sampler.rest(2000);
    assert.equal(traced, 0);
    assert.ok(shapes.length > 30 && shapes.every(shape => shape === 'edge'));
    traceTakes = 400;
    sampler = trace();
    await sampler.rest(9000);
    shapes = [];
    await sampler.rest(1500);
    assert.ok(traced <= 3 && shapes.length > 20 && shapes.every(shape => shape === 'plain'), 'too slow: keeps the plain shape');
    const start = clock;
    await context.createOutlineSampler({ video, outline: null, wait: async ms => { clock += ms; } }).rest(50);
    assert.equal(clock - start, 50);
});

test('a slow check that misses once does not throw away the pictures taken so far', async () => {
    const c = camera();
    let checks = 0;
    c.context.FaceLandmarker = { createFromOptions: async () => ({ detect() {
        // The fake timer moves the clock: this check takes 800 ms.
        c.context.setTimeout(() => {}, 800);
        checks++;
        return checks === 4 || checks === 5 ? { faceLandmarks: [] } : landmarks();
    } }) };
    const frames = await c.context.captureSequence({ ...c.options, livenessMode: true, quickCapture: true, confirmReview: false });
    assert.equal(frames.length, 5);
    assert.deepEqual(c.progress.filter((n, i) => i && n < c.progress[i - 1]), [], String(c.progress));
});

test('liveness limits accept natural handheld phone tilt and dark beards while staying inside server pose bounds', () => {
    const c = camera(), canvas = c.options.canvas;
    const baseData = canvas.getContext('2d').getImageData(0, 0, 240, 240).data;
    const liveLimits = c.context.resolveCaptureLimits(c.context.captureQuality, { livenessMode: true });

    // 1. Jet-black textured full beard on lower jaw/chin (with visible mouth) and well-lit cheeks
    // does not fail INSUFFICIENT_LIGHTING even when >15% of lower core pixels are <= 8.
    const beardedData = new Uint8ClampedArray(baseData);
    for (let r = 148; r < 240; r++) {
        for (let col = 0; col < 240; col++) {
            const inLips = r >= 152 && r <= 178 && col >= 92 && col <= 148;
            if (inLips) continue;
            const idx = (r * 240 + col) * 4;
            const hairVal = Math.max(3, Math.round(11 + 9 * Math.sin(col / 3.5) * Math.cos(r / 3.5)));
            beardedData[idx] = beardedData[idx + 1] = beardedData[idx + 2] = hairVal;
            beardedData[idx + 3] = 255;
        }
    }
    const beardRes = c.context.inspectFace(canvas, { getImageData: () => ({ data: beardedData }) }, c.face, liveLimits);
    assert.equal(beardRes.state, 'valid');
    assert.equal(beardRes.lit, true);

    // 2. 16-deg handheld phone roll passes under livenessMode while >23-deg roll is guided to straighten.
    const rotatedKeypoints = deg => {
        const rad = deg * Math.PI / 180;
        const rot = (dx, dy) => ({
            x: 0.5 + dx * Math.cos(rad) - dy * Math.sin(rad),
            y: 0.5 + dx * Math.sin(rad) + dy * Math.cos(rad),
        });
        return [rot(-0.10, -0.08), rot(0.10, -0.08), rot(0.0, 0.02), rot(0.0, 0.12)];
    };
    const tilt16 = c.context.inspectFace(
        canvas,
        canvas.getContext('2d'),
        { ...c.face, keypoints: rotatedKeypoints(16) },
        liveLimits
    );
    assert.equal(tilt16.state, 'valid');
    assert.equal(tilt16.positioned, true);

    const tilt25 = c.context.inspectFace(
        canvas,
        canvas.getContext('2d'),
        { ...c.face, keypoints: rotatedKeypoints(25) },
        liveLimits,
        { positioned: true }
    );
    assert.equal(tilt25.code, 'HEAD_POSITION_INVALID');

    // 3. Hysteresis holdPos never lets yaw exceed server's 0.23 limit.
    const overServerYaw = [
        { x: 0.40, y: 0.42 },
        { x: 0.60, y: 0.42 },
        { x: 0.547, y: 0.50 }, // yawProxy = 0.047 / 0.20 = 0.235 > 0.23
        { x: 0.50, y: 0.60 },
    ];
    const yawRes = c.context.inspectFace(
        canvas,
        canvas.getContext('2d'),
        { ...c.face, keypoints: overServerYaw },
        liveLimits,
        { positioned: true }
    );
    assert.equal(yawRes.code, 'HEAD_POSITION_INVALID');
    const baselineProfile = c.context.detectCameraQualityProfile({ width: 1280, height: 960, allowCompactResolution: true });
    assert.equal(c.context.resolveCaptureLimits(c.context.captureQuality, { livenessMode: true, cameraProfile: baselineProfile }).maxLongSide, 960);
    assert.equal(c.context.resolveCaptureLimits(c.context.captureQuality, { livenessMode: false }).maxLongSide, 1280);
});

test('progressive 2-chunk streaming precomputes frames 0..3 during capture without duplicate uploads', async () => {
    const c = camera(true);
    const posted = [];
    c.context.fetch = async (_url, init) => {
        const body = JSON.parse(init.body);
        const indices = Object.keys(body.frames_by_index).map(Number);
        posted.push(indices);
        return { ok: true, status: 200, json: async () => ({ ok: true, stored: indices }) };
    };
    const streamer = c.context.createChunkStreamer({
        url: '/face-chunk',
        signal: c.signal.signal,
    });
    const frames = await c.context.captureSequence({
        ...c.options,
        livenessMode: true,
        quickCapture: true,
        confirmReview: false,
        streamer,
        onChunk: chunk => streamer.enqueue(0, chunk),
        onReset: () => streamer.abort(),
    });
    const payload = await c.context.buildFaceLoginPayload({
        frames,
        streamer,
        startedAt: -4000,
        minElapsedMs: 3500,
        signal: c.signal.signal,
    });
    assert.deepEqual(posted, [[0, 1], [2, 3]]);
    assert.deepEqual(Object.keys(payload.frames_by_index), ['4']);
    assert.equal(payload.frames_by_index['4'], frames[4]);
});
