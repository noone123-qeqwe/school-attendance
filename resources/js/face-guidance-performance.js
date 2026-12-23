// Performance hints affect camera guidance only. The server validates every
// captured frame with the same models, thresholds and liveness rules.
// Android exposes thermal pressure through the existing origin-restricted bridge.
// Browser and older wrapper implementations can safely omit it.
export function readFaceRuntimeCapabilities(track, bridge = globalThis.AndroidDeviceBridge) {
    let native = {}, cameraFrameRate;
    try {
        if (bridge?.isNativeApp?.() === true && typeof bridge.getFacePerformanceCapabilities === 'function') {
            const value = JSON.parse(bridge.getFacePerformanceCapabilities());
            if (value && typeof value === 'object') native = value;
        }
    } catch (_) {}
    try { cameraFrameRate = Number(track?.getSettings?.().frameRate); } catch (_) {}
    return {
        lowRamDevice: native.lowRamDevice === true,
        memoryPressure: native.memoryPressure === true,
        thermalStatus: Number.isInteger(native.thermalStatus) && native.thermalStatus >= 0
            ? native.thermalStatus : null,
        cameraFrameRate: Number.isFinite(cameraFrameRate) && cameraFrameRate > 0 ? cameraFrameRate : null,
    };
}

export function createGuidancePerformance(capabilities = {}, readRuntime = () => ({})) {
    const cores = Number(capabilities.hardwareConcurrency) || 0;
    const memory = Number(capabilities.deviceMemory) || 0;
    let average = 0;
    let samples = 0;
    let profile = 'balanced';
    let runtime = {};
    let lastRuntimeRead = -Infinity;

    function observe(duration, now = performance.now()) {
        if (!Number.isFinite(duration) || duration < 0) return;
        if (now - lastRuntimeRead >= 2000) {
            try { runtime = readRuntime() || {}; } catch (_) { runtime = {}; }
            lastRuntimeRead = now;
        }
        average = samples ? average * 0.7 + duration * 0.3 : duration;
        samples++;
        if (runtime.lowRamDevice || runtime.memoryPressure || runtime.thermalStatus >= 3 ||
            (runtime.cameraFrameRate && runtime.cameraFrameRate <= 15) ||
            (cores && cores <= 2) || (memory && memory <= 2) || average > 85) {
            profile = 'lightweight';
        } else if (!(runtime.thermalStatus >= 2) && samples >= 3 && cores >= 8 && (!memory || memory >= 6) && average < 35) {
            profile = 'high';
        } else {
            profile = 'balanced';
        }
    }

    return {
        observe,
        get profile() { return profile; },
        // Keep the original cadence while selecting a sample. Slow guidance
        // only while searching, preserving the capture windows and deadlines.
        interval(selecting) {
            return selecting ? 125 : profile === 'lightweight' ? 240 : profile === 'balanced' ? 165 : 125;
        },
        // Between captured samples, keep checking the face while avoiding
        // unnecessary inference on constrained devices. Selection stays at 125 ms.
        idleInterval() {
            return profile === 'lightweight' ? 500 : profile === 'balanced' ? 350 : 280;
        },
    };
}

let gpuSupport;
export function canProbeGuidanceGpu() {
    if (gpuSupport !== undefined) return gpuSupport;
    gpuSupport = false;
    let gl;
    try {
        if (typeof WebGL2RenderingContext === 'undefined') return false;
        gl = document.createElement('canvas').getContext('webgl2');
        const info = gl?.getExtension('WEBGL_debug_renderer_info');
        const renderer = info && gl.getParameter(info.UNMASKED_RENDERER_WEBGL);
        // Software renderers can spend seconds compiling shaders on first use.
        gpuSupport = typeof renderer === 'string' && !/swiftshader|llvmpipe|softpipe|software|basic render|offscreen/i.test(renderer);
    } catch (_) {
        gpuSupport = false;
    } finally {
        try { gl?.getExtension('WEBGL_lose_context')?.loseContext(); } catch (_) {}
    }
    return gpuSupport;
}

function comparable(a, b, width, height) {
    if (a.length !== 1 || b.length !== 1) return false;
    const x = a[0].boundingBox, y = b[0].boundingBox;
    if (!x || !y || !width || !height) return false;
    if (![x.originX, x.originY, x.width, x.height, y.originX, y.originY, y.width, y.height].every(Number.isFinite)) return false;
    if (Math.abs(x.originX - y.originX) > width * 0.03 || Math.abs(x.originY - y.originY) > height * 0.03 ||
        Math.abs(x.width - y.width) > width * 0.05 || Math.abs(x.height - y.height) > height * 0.05) return false;
    const ak = a[0].keypoints || [], bk = b[0].keypoints || [];
    return ak.length === bk.length && ak.every((p, i) => [p.x, p.y, bk[i].x, bk[i].y].every(Number.isFinite) &&
        Math.abs(p.x - bk[i].x) <= 0.04 && Math.abs(p.y - bk[i].y) <= 0.04);
}

// Probe the optional GPU delegate against the CPU on the same in-memory frame.
// The delegate is returned only when outputs agree and its startup cost can
// plausibly be recovered. Caller owns and must close a returned detector.
async function createGpuWithinBudget(createGpu, signal, timeoutMs) {
    let timer, onAbort;
    const pending = Promise.resolve().then(createGpu);
    const timeout = new Promise(resolve => {
        timer = setTimeout(() => resolve(null), timeoutMs);
        onAbort = () => resolve(null);
        signal?.addEventListener('abort', onAbort, { once: true });
        if (signal?.aborted) onAbort();
    });
    try {
        const instance = await Promise.race([pending, timeout]);
        if (!instance) {
            // A delegate that finishes initializing after timeout still needs closing.
            pending.then(late => { try { late?.close?.(); } catch (_) {} }, () => {});
            signal?.throwIfAborted();
        }
        return instance;
    } finally {
        clearTimeout(timer);
        signal?.removeEventListener('abort', onAbort);
    }
}

export async function probeGuidanceGpu({ cpu, createGpu, canvas, timestamp, signal, now = () => performance.now(), startupTimeoutMs = 750 }) {
    let gpu = null;
    try {
        signal?.throwIfAborted();
        const start = now();
        gpu = await createGpuWithinBudget(createGpu, signal, startupTimeoutMs);
        signal?.throwIfAborted();
        if (!gpu || now() - start > startupTimeoutMs) return null;
        const run = detector => {
            const t = now();
            const result = detector.detectForVideo(canvas, timestamp());
            return { detections: result.detections || [], elapsed: now() - t };
        };
        // Warm the delegate before measuring steady-state execution.
        run(gpu);
        const startup = now() - start;
        if (startup > startupTimeoutMs) return null;
        const cpuTimes = [], gpuTimes = [];
        for (let i = 0; i < 3; i++) {
            signal?.throwIfAborted();
            const a = run(cpu), b = run(gpu);
            if (!comparable(a.detections, b.detections, canvas.width, canvas.height)) return null;
            cpuTimes.push(a.elapsed);
            gpuTimes.push(b.elapsed);
        }
        const median = values => values.sort((a, b) => a - b)[1];
        const cpuMs = median(cpuTimes), gpuMs = median(gpuTimes);
        if (cpuMs - gpuMs < 3 || gpuMs > cpuMs * 0.8 || startup > (cpuMs - gpuMs) * 30) return null;
        const selected = gpu;
        gpu = null;
        return selected;
    } catch (_) {
        signal?.throwIfAborted();
        return null;
    } finally {
        try { gpu?.close?.(); } catch (_) {}
    }
}
