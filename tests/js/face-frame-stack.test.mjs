import test from 'node:test';
import assert from 'node:assert/strict';
import { createFarFaceFinder, createFrameStack, facialDetail, findShift } from '../../resources/js/face-frame-stack.js';

const size = 64;
const scene = (x, y) => 120 + 50 * Math.sin(x / 5) * Math.cos(y / 7) + 25 * Math.sin((x + y) / 3);
const picture = (dx = 0, dy = 0) => Float32Array.from({ length: size * size }, (_, i) => scene((i % size) - dx, Math.floor(i / size) - dy));
const greys = values => { const data = new Uint8ClampedArray(values.length * 4); values.forEach((v, i) => data.fill(v, i * 4, i * 4 + 3)); return data; };

test('finds how far the face moved between two frames', () => {
    for (const [dx, dy] of [[0, 0], [3, -2], [-5, 4]]) {
        const { x, y } = findShift(picture(), picture(dx, dy), size, 6);
        assert.ok(Math.abs(x - dx) < .1 && Math.abs(y - dy) < .1, `${x}, ${y}`);
    }
});

test('lines up a face that moved by part of a pixel', () => {
    const soft = (dx = 0, dy = 0) => Float32Array.from({ length: size * size },
        (_, i) => 120 + 60 * Math.sin(((i % size) - dx) / 5) * Math.cos((Math.floor(i / size) - dy) / 6));
    const { x, y } = findShift(soft(), soft(1.5, -.6), size, 6);
    assert.ok(Math.abs(x - 1.5) < .25 && Math.abs(y + .6) < .25, `${x}, ${y}`);
});

test('refuses to line up a head that moved too far', () => {
    assert.equal(findShift(picture(), picture(6, 0), size, 6), null);
});

test('a smoothed picture has less facial detail', () => {
    const flat = picture().map(value => 120 + (value - 120) * .5);
    assert.ok(facialDetail(flat, size, size) < facialDetail(picture(), size, size) * .3);
});

// A tiny canvas: every picture is a plain list of greys, and only what the code uses exists.
function setup(t, frames) {
    const saved = globalThis.document;
    t.after(() => { globalThis.document = saved; });
    const makeCanvas = () => {
        const el = { width: 1, height: 1, values: null, draws: [] };
        const ctx = {
            globalAlpha: 1,
            drawImage(source) { el.draws.push({ source, alpha: ctx.globalAlpha }); el.values = source.values ?? source.read?.() ?? el.values; },
            getImageData: (x, y, w, h) => ({ data: greys(Array.from({ length: w * h }, (_, i) => {
                const px = (i % w) * size / w, py = Math.floor(i / w) * size / h;
                return (el.values || (() => 0))(px, py);
            })) }),
        };
        el.getContext = () => ctx;
        return el;
    };
    globalThis.document = { hidden: false, createElement: makeCanvas };
    let index = -1;
    const video = { get currentTime() { return index; }, read: () => frames[Math.min(index, frames.length - 1)] };
    const chosen = makeCanvas();
    chosen.width = chosen.height = size;
    chosen.values = scene;
    return { video, chosen, wait: async () => { index++; }, makeCanvas };
}
const box = { x: 8, y: 8, width: 48, height: 48 };

test('averages the next camera frames with equal weight', async t => {
    const { video, chosen, wait } = setup(t, [scene, scene, scene]);
    assert.equal(await createFrameStack({ video, wait }).improve(chosen, box), 4);
    assert.deepEqual(chosen.draws.map(draw => Number(draw.alpha.toFixed(3))), [.5, .333, .25]);
});

test('keeps the original picture when averaging would blur the face', async t => {
    const blurred = (x, y) => 120 + (scene(x, y) - 120) * .4;
    const { video, chosen, wait } = setup(t, [blurred, blurred, blurred]);
    assert.equal(await createFrameStack({ video, wait }).improve(chosen, box), 1);
    assert.equal(chosen.values, scene);
});

test('fading grain is not mistaken for a blurred face', async t => {
    const face = (x, y) => 120 + 60 * Math.sin(x * 1.3) * Math.cos(y * 1.1);
    const grainy = seed => (x, y) => face(x, y) + 60 * (Math.abs(Math.sin((x + 1) * 12.9898 + (y + 1) * 78.233 + seed * 37.7) * 43758.5453) % 1 - .5);
    const { video, chosen, wait } = setup(t, [grainy(2), grainy(3), grainy(4)]);
    chosen.values = grainy(1);
    // The fake canvas keeps the last frame, so stand in for a real average.
    const all = [grainy(1), grainy(2), grainy(3), grainy(4)];
    const context = chosen.getContext(), draw = context.drawImage;
    context.drawImage = source => { draw(source); if (context.globalAlpha < .3) chosen.values = (x, y) => all.reduce((sum, f) => sum + f(x, y), 0) / 4; };
    assert.equal(await createFrameStack({ video, wait }).improve(chosen, box), 4);
});

test('a frozen camera adds nothing and does not hang', async t => {
    const { video, chosen } = setup(t, [scene]);
    const wait = () => new Promise(resolve => setTimeout(resolve, 5));
    assert.equal(await createFrameStack({ video, wait, maxMs: 40 }).improve(chosen, box), 1);
    assert.equal(chosen.draws.length, 0);
});

test('stops at once when the scan is cancelled', async t => {
    const { video, chosen, wait } = setup(t, [scene]);
    await assert.rejects(createFrameStack({ video, wait }).improve(chosen, box, AbortSignal.abort()), { name: 'AbortError' });
});

test('skips an extra frame with a sudden structural occlusion or head jerk instead of ghosting it', async t => {
    const occluded = (x, y) => (y > 24 && y < 44 ? 10 : 230);
    const { video, chosen, wait } = setup(t, [scene, occluded, scene]);
    assert.equal(await createFrameStack({ video, wait }).improve(chosen, box), 3);
    assert.deepEqual(chosen.draws.map(draw => Number(draw.alpha.toFixed(3))), [.5, .333]);
});

test('recognises a far face only to ask the person to come closer', t => {
    const { makeCanvas } = setup(t, []);
    const canvas = makeCanvas(); canvas.width = 1280; canvas.height = 720;
    const seen = pixels => () => ({ detections: pixels.map(width => ({ boundingBox: { originX: 90, originY: 90, width, height: width } })) });
    const finder = createFarFaceFinder();
    assert.equal(finder.isFar(canvas, seen([50]), 0), true);
    assert.equal(finder.isFar(canvas, seen([]), 100), true, 'keeps the advice still between looks');
    assert.equal(finder.isFar(canvas, seen([]), 400), false);
    assert.equal(finder.isFar(canvas, seen([150]), 800), false, 'a normal face is not far');
    assert.equal(finder.isFar(canvas, seen([50, 50]), 1200), false);
});

test('skips extra frame waiting on clean bright frames while stacking in grainy or dim conditions', async t => {
    const clean = setup(t, [scene, scene, scene]);
    assert.equal(await createFrameStack({ video: clean.video, wait: clean.wait })
        .improve(clean.chosen, box, undefined, { noiseRatio: 1.12, faceLuma: 132, speedTier: 'fast' }), 1);
    assert.equal(clean.chosen.draws.length, 0);

    const mild = setup(t, [scene, scene, scene]);
    assert.equal(await createFrameStack({ video: mild.video, wait: mild.wait })
        .improve(mild.chosen, box, undefined, { noiseRatio: 1.65, faceLuma: 96, speedTier: 'balanced' }), 2);

    const dimGrain = setup(t, [scene, scene, scene]);
    assert.equal(await createFrameStack({ video: dimGrain.video, wait: dimGrain.wait })
        .improve(dimGrain.chosen, box, undefined, { noiseRatio: 2.35, faceLuma: 68, speedTier: 'balanced' }), 4);
});
