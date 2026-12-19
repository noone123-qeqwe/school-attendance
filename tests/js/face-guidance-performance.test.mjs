import test from 'node:test';
import assert from 'node:assert/strict';
import { createGuidancePerformance, probeGuidanceGpu } from '../../resources/js/face-guidance-performance.js';

test('profiles adapt to measured cost and preserve selection cadence', () => {
    const low = createGuidancePerformance({ hardwareConcurrency: 2, deviceMemory: 2 });
    low.observe(10);
    assert.equal(low.profile, 'lightweight');
    assert.equal(low.interval(false), 240);
    assert.equal(low.interval(true), 125);
    const high = createGuidancePerformance({ hardwareConcurrency: 8, deviceMemory: 8 });
    for (let i = 0; i < 3; i++) high.observe(20);
    assert.equal(high.profile, 'high');
    for (let i = 0; i < 12; i++) high.observe(130);
    assert.equal(high.profile, 'lightweight');
    const unknown = createGuidancePerformance({});
    unknown.observe(NaN);
    unknown.observe(30);
    assert.equal(unknown.profile, 'balanced');
});

function fixture({ cpuMs = 20, gpuMs = 8, startup = 40, mismatch = false, fail = false } = {}) {
    let clock = 0, closed = 0;
    const detection = { boundingBox: { originX: 10, originY: 10, width: 40, height: 40 }, keypoints: [{ x: .5, y: .5 }] };
    const cpu = { detectForVideo() { clock += cpuMs; return { detections: [detection] }; } };
    const gpu = {
        detectForVideo() {
            clock += gpuMs;
            return { detections: [mismatch ? { ...detection, boundingBox: { ...detection.boundingBox, originX: 90 } } : detection] };
        },
        close() { closed++; },
    };
    return {
        options: { cpu, canvas: { width: 100, height: 100 }, timestamp: () => clock, now: () => clock,
            createGpu: async () => { clock += startup; if (fail) throw new Error('unsupported'); return gpu; } },
        gpu, closed: () => closed,
    };
}

test('GPU is selected only when comparable and faster after startup cost', async () => {
    const good = fixture();
    assert.equal(await probeGuidanceGpu(good.options), good.gpu);
    assert.equal(good.closed(), 0);
    for (const options of [{ gpuMs: 22 }, { gpuMs: 800 }, { mismatch: true }, { startup: 800 }, { startup: 400 }]) {
        const rejected = fixture(options);
        assert.equal(await probeGuidanceGpu(rejected.options), null);
        assert.equal(rejected.closed(), 1);
    }
    assert.equal(await probeGuidanceGpu(fixture({ fail: true }).options), null);
});

test('software WebGL renderers stay on CPU and release the probe context', async () => {
    const oldDocument = globalThis.document;
    const oldWebGL = globalThis.WebGL2RenderingContext;
    let released = 0;
    try {
        globalThis.WebGL2RenderingContext = class {};
        globalThis.document = { createElement: () => ({ getContext: () => ({
            getExtension: name => name === 'WEBGL_debug_renderer_info' ? { UNMASKED_RENDERER_WEBGL: 1 } : { loseContext: () => released++ },
            getParameter: () => 'SwiftShader',
        }) }) };
        const module = await import('../../resources/js/face-guidance-performance.js?software-test');
        assert.equal(module.canProbeGuidanceGpu(), false);
        assert.equal(module.canProbeGuidanceGpu(), false);
        assert.equal(released, 1);
    } finally {
        if (oldDocument === undefined) delete globalThis.document; else globalThis.document = oldDocument;
        if (oldWebGL === undefined) delete globalThis.WebGL2RenderingContext; else globalThis.WebGL2RenderingContext = oldWebGL;
    }
});

test('cancellation closes a newly created delegate', async () => {
    const f = fixture();
    const controller = new AbortController();
    const create = f.options.createGpu;
    f.options.createGpu = async () => { const gpu = await create(); controller.abort(); return gpu; };
    await assert.rejects(probeGuidanceGpu({ ...f.options, signal: controller.signal }), { name: 'AbortError' });
    assert.equal(f.closed(), 1);
});
