import test from 'node:test';
import assert from 'node:assert/strict';
import { canUseLandmarkWorker, createLandmarkClient } from '../../resources/js/face-landmark-client.js';
import { createOutlineSampler } from '../../resources/js/face-outline.js';
import { placeArrow } from '../../resources/js/face-head-turn.js';

function setup(answer, start = { ready: true }) {
    const seen = { fallbacks: 0, closed: 0, terminated: 0 };
    const worker = {
        postMessage(data) {
            if (data.start) { if (start) queueMicrotask(() => worker.onmessage({ data: start })); return; }
            const reply = answer(data);
            if (reply) queueMicrotask(() => worker.onmessage({ data: { id: data.id, ...reply } }));
        },
        terminate() { seen.terminated++; },
    };
    return { seen, options: {
        createWorker: () => worker, runtime: '/r', options: {}, startMs: 30, answerMs: 30,
        toBitmap: async image => ({ image, close() {} }),
        fallback: async () => { seen.fallbacks++; return { detect: () => 'page', close() { seen.closed++; } }; },
    } };
}

test('the worker answers each picture with its own points', async () => {
    const { seen, options } = setup(({ image }) => ({ result: { faceLandmarks: [image.image] } }));
    const client = await createLandmarkClient(options);
    const all = await Promise.all(['a', 'b'].map(name => client.detect(name)));
    assert.deepEqual(all.map(r => r.faceLandmarks[0]), ['a', 'b']);
    assert.equal(seen.fallbacks, 0);
});

test('the check runs in the page when the worker cannot start, fails or stops answering', async () => {
    for (const start of [{ ready: false, error: 'no' }, null]) {
        const { seen, options } = setup(() => null, start);
        const client = await createLandmarkClient(options);
        assert.equal(await client.detect('a'), 'page');
        assert.equal(seen.terminated, 1);
    }
    for (const reply of [{ error: 'broken' }, null]) {
        const { seen, options } = setup(() => reply);
        const client = await createLandmarkClient(options);
        assert.equal(await client.detect('a'), 'page');
        assert.equal(await client.detect('b'), 'page');
        assert.equal(seen.fallbacks, 1, 'the page model is loaded once');
        assert.equal(seen.terminated, 1);
    }
});

test('phones with little memory keep the check in the page', () => {
    const scope = memory => ({ Worker() {}, OffscreenCanvas() {}, createImageBitmap() {}, navigator: { deviceMemory: memory } });
    assert.equal(canUseLandmarkWorker(scope(4)), true);
    assert.equal(canUseLandmarkWorker(scope(undefined)), true);
    assert.equal(canUseLandmarkWorker(scope(2)), false);
    assert.equal(canUseLandmarkWorker({ ...scope(4), Worker: undefined }), false);
});

test('the outline keeps following the face while the scan waits, also on a slow phone', async () => {
    let clock = 0, tracked = 0, done;
    const real = [globalThis.document, performance.now];
    globalThis.document = { createElement: () => ({ getContext: () => ({ drawImage() {} }) }) };
    performance.now = () => clock;
    try {
        const video = { readyState: 4, videoWidth: 480, videoHeight: 640, get currentTime() { return clock / 1000; } };
        const sampler = createOutlineSampler({
            video, outline: { ready: false, track() { tracked++; } }, wait: async ms => { clock += ms; },
            detect: () => { clock += 60; return [{ keypoints: [] }]; }, measure: () => ({ turn: 0 }),
        });
        for (let i = 0; i < 40; i++) { clock += 1; sampler.look(); }
        const before = tracked;
        clock += 1; sampler.look();
        assert.equal(tracked, before, 'normally a slow phone stops looking, so the scan is not held up');
        const job = new Promise(resolve => { done = resolve; });
        const waiting = sampler.during(job, undefined);
        while (tracked < before + 4) await null;
        done('points');
        assert.equal(await waiting, 'points');
        await assert.rejects(sampler.during(Promise.reject(new Error('lost'))), /lost/);
    } finally { [globalThis.document, performance.now] = real; }
});

test('an edge traced by the worker is carried to where the face is by then', async () => {
    let clock = 0, answer, asked = 0;
    const real = [globalThis.document, performance.now], lines = [];
    globalThis.document = { createElement: () => ({ getContext: () => ({ drawImage() {} }) }) };
    performance.now = () => clock;
    try {
        const video = { readyState: 4, videoWidth: 480, videoHeight: 640, get currentTime() { return clock / 1000; } };
        const at = x => [[.4, .4], [.6, .4], [.5, .5], [.5, .6]].map(([px, y]) => ({ x: px + x, y }));
        let x = 0;
        const sampler = createOutlineSampler({
            video, outline: { ready: false, track(face) { lines.push(face); } }, wait: async () => {},
            detect: () => [{ keypoints: at(x) }], measure: () => ({ turn: 0, plain: true }),
            trace: () => { asked++; return new Promise(resolve => { answer = resolve; }); },
        });
        clock = 300; sampler.look();
        clock = 340; x = .1; sampler.look();
        assert.equal(asked, 1, 'one question at a time');
        assert.equal(lines.at(-1).plain, true);
        answer({ cx: .5, cy: .5, rx: .1, ry: .1, tilt: 0 });
        await new Promise(resolve => setImmediate(resolve));
        clock = 380; sampler.look();
        assert.ok(Math.abs(lines.at(-1).cx - .6) < 1e-6);
    } finally { [globalThis.document, performance.now] = real; }
});

test('the turn arrow stands beside the face, at its height, and never leaves the picture', () => {
    const view = { offsetLeft: 10, offsetTop: 20, clientWidth: 360, clientHeight: 480 };
    const face = { x: 190, y: 200, rx: 80 };
    assert.deepEqual(placeArrow(face, view, true), { x: 60, y: 200 });
    assert.deepEqual(placeArrow(face, view, false), { x: 320, y: 200 });
    for (const big of [{ x: 190, y: -40, rx: 175 }, { x: 190, y: 900, rx: 175 }]) for (const left of [true, false]) {
        const { x, y } = placeArrow(big, view, left);
        assert.ok(x - 28 >= 10 && x + 28 <= 370 && y - 28 >= 20 && y + 28 <= 500);
    }
    assert.equal(placeArrow(null, view, true).y, 260, 'without a known face it is in the middle');
});

test('the turn arrow stays inside a box that cuts off the sides of the camera picture', () => {
    // Device authorization on a laptop: a square box around a wide picture.
    const view = { offsetLeft: -189, offsetTop: 0, clientWidth: 864, clientHeight: 486, parentElement: { clientWidth: 486, clientHeight: 486 } };
    for (const face of [{ x: 243, y: 243, rx: 105 }, { x: 170, y: 243, rx: 140 }, null]) for (const left of [true, false]) {
        const { x, y } = placeArrow(face, view, left);
        assert.ok(x - 28 >= 0 && x + 28 <= 486 && y - 28 >= 0 && y + 28 <= 486, JSON.stringify({ face, left, x, y }));
    }
});

test('a slow worker still traces the face, and learned edges are carried without a tracer', async () => {
    let clock = 0, asked = 0;
    const real = [globalThis.document, performance.now], lines = [];
    globalThis.document = { createElement: () => ({ getContext: () => ({ drawImage() {} }) }) };
    performance.now = () => clock;
    try {
        const video = { readyState: 4, videoWidth: 480, videoHeight: 640, get currentTime() { return clock / 1000; } };
        const points = [[.4, .4], [.6, .4], [.5, .5], [.5, .6]].map(([x, y]) => ({ x, y }));
        const edge = { cx: .5, cy: .5, rx: .1, ry: .1, tilt: 0, traced: true };
        const make = trace => createOutlineSampler({
            video, outline: { ready: false, track(face) { lines.push(face); } }, wait: async () => {},
            detect: () => [{ keypoints: points }], measure: () => ({ turn: 0, plain: true }), trace,
        });
        let answer = null;
        const sampler = make(() => { asked++; return new Promise(resolve => { answer = () => resolve(edge); }); });
        for (let i = 0; i < 400; i++) {
            clock += 40; sampler.look();
            // Every answer takes 320 ms.
            if (answer && i % 8 === 7) { answer(); answer = null; await new Promise(resolve => setImmediate(resolve)); }
        }
        assert.ok(asked >= 5, asked + ' questions');
        const turns = make(undefined);
        turns.learn(edge, { keypoints: points }, clock);
        clock += 40; turns.look();
        assert.equal(lines.at(-1).traced, true);
    } finally { [globalThis.document, performance.now] = real; }
});

test('closing while a question is open does not load the page model', async () => {
    const { seen, options } = setup(() => null);
    const client = await createLandmarkClient({ ...options, answerMs: 5000 });
    const open = client.detect('a');
    await null; await null; await null;
    client.close();
    await assert.rejects(open, { name: 'AbortError' });
    assert.equal(seen.fallbacks, 0);
});

test('forwards transferable model buffer zero-copy on worker startup', async () => {
    let postedTransfer = null;
    const modelBuf = new ArrayBuffer(16);
    const worker = {
        postMessage(data, transfer) {
            if (data.start) {
                postedTransfer = transfer;
                queueMicrotask(() => worker.onmessage({ data: { ready: true } }));
            }
        },
        terminate() {},
    };
    const client = await createLandmarkClient({
        createWorker: () => worker,
        runtime: '/r',
        options: { baseOptions: { modelAssetBuffer: new Uint8Array(modelBuf) } },
        transfer: [modelBuf],
        fallback: async () => ({ detect: () => 'page', close() {} }),
    });
    assert.equal(client.remote, true);
    assert.deepEqual(postedTransfer, [modelBuf]);
    client.close();
});
