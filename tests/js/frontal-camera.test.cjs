const test = require('node:test');
const assert = require('node:assert/strict');
const { readFileSync } = require('node:fs');
const vm = require('node:vm');
const path = require('node:path');

const source = readFileSync(path.resolve(__dirname, '../../resources/js/attendance-face-guidance.js'), 'utf8')
    .replace(/^import .*;$/gm, '').replace(/\bexport /g, '');
const performanceSource = readFileSync(path.resolve(__dirname, '../../resources/js/face-guidance-performance.js'), 'utf8')
    .replace(/\bexport /g, '');
const diagnosticsSource = readFileSync(path.resolve(__dirname, '../../resources/js/face-guidance-diagnostics.js'), 'utf8')
    .replace(/\bexport /g, '');

function camera(adaptive = false) {
    let clock = 0;
    const signal = new AbortController();
    const context = {
        performance: { now: () => clock },
        setTimeout(fn, delay) { clock += delay; queueMicrotask(fn); },
        clearTimeout() {},
        DOMException, AbortController, Blob, navigator: { hardwareConcurrency: 2, deviceMemory: 2 },
        document: { hidden: false, createElement: makeCanvas },
        FileReader: class {
            readAsDataURL(blob) {
                this.result = 'jpeg-' + blob.frame;
                this.onload();
            }
        },
    };
    let t = 0;
    let encoded = 0;
    const video = { clientWidth: 240, clientHeight: 240, videoHeight: 240, videoWidth: 240,
        get currentTime() { return ++t; }, readyState: 4 };
    function makeCanvas() {
        const canvas = {
            getContext: () => ({
                drawImage(from) { canvas.frame = from.frame ?? t; },
                getImageData() {
                    const data = new Uint8ClampedArray(100 * 100 * 4);
                    for (let i = 0; i < data.length; i += 4) {
                        const value = 120 + ((i / 4) % 3 ? 1 : -1) * (t === 1 ? 80 : 30);
                        data.fill(value, i, i + 4);
                    }
                    return { data };
                },
            }),
            toBlob(fn) {
                encoded++;
                const blob = new Blob(['sample'], { type: 'image/jpeg' });
                blob.frame = canvas.frame;
                fn(blob);
            },
        };
        return canvas;
    }
    vm.createContext(context);
    vm.runInContext(performanceSource, context);
    vm.runInContext(diagnosticsSource, context);
    vm.runInContext(source.replace('import.meta.env.VITE_FACE_GUIDANCE_ADAPTIVE', JSON.stringify(String(adaptive)))
        .replaceAll('import.meta.env.VITE_FACE_GUIDANCE_DIAGNOSTICS', '"true"'), context);
    const face = {
        boundingBox: { originX: 70, originY: 70, width: 100, height: 100 },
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

test('frontal capture selects the sharper candidate, tolerates a lost frame and honors the minimum duration', async () => {
    const c = camera();
    let calls = 0;
    c.options.detector.detectForVideo = () => ({ detections: ++calls === 5 ? [] : [c.face] });
    const frames = await c.context.captureSequence(c.options);
    assert.equal(frames[0], 'jpeg-1');
    assert.equal(c.encoded(), 5);
    assert.deepEqual(c.progress, [1, 2, 3, 4, 5]);
    assert.equal(c.chunks.length, 1);
    assert.deepEqual(c.chunks[0], frames.slice(0, 2));
    assert.ok(c.hints.includes('Center your full face in the oval and clear the camera view.'));
    assert.ok(c.elapsed() >= 3500 && c.elapsed() < 5000);
    assert.ok(calls < 35);
    assert.equal(c.options.canvas.width, 0);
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

test('face guidance gives an unobstructed alignment prompt when facial landmarks are missing', () => {
    const c = camera();
    const guidance = c.context.inspectFace(c.options.canvas, c.options.canvas.getContext('2d'), {
        boundingBox: { originX: 70, originY: 70, width: 100, height: 100 },
        keypoints: [],
    });
    assert.equal(guidance.message, 'Keep both eyes and the center of your face unobstructed.');
});

test('face guidance asks for front light or refocus when a sample is too dark or blurred', () => {
    const c = camera();
    const canvas = { width: 240, height: 240 };
    const dark = { getImageData: () => ({ data: new Uint8ClampedArray(100 * 100 * 4) }) };
    const alignment = {
        boundingBox: { originX: 70, originY: 70, width: 100, height: 100 },
        keypoints: [{ x: .4, y: .4 }, { x: .6, y: .4 }, { x: .5, y: .5 }, { x: .5, y: .6 }],
    };
    assert.equal(c.context.inspectFace(canvas, dark, alignment).message, 'Add light in front of your face.');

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
    assert.equal(c.context.inspectFace(canvas, flat, alignment).message, 'Hold still and let the camera focus.');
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
    c.signal.abort();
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
