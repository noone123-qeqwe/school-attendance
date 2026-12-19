// Desktop Chrome smoke test using a generated drawing and real MediaPipe.
// Run with CHROME_PATH and optionally FACE_TEST_PYTHON set to local executables.
import { spawn, spawnSync } from 'node:child_process';
import { existsSync, mkdtempSync, readFileSync } from 'node:fs';
import { createServer } from 'node:http';
import { once } from 'node:events';
import { tmpdir } from 'node:os';
import { join, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import { build } from 'vite';

const root = fileURLToPath(new URL('../../', import.meta.url));
const candidates = [process.env.CHROME_PATH,
    'C:/Program Files/Google/Chrome/Application/chrome.exe',
    'C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe',
    '/usr/bin/google-chrome', '/usr/bin/chromium', '/usr/bin/chromium-browser'];
const chrome = candidates.find(path => path && existsSync(path));
if (!chrome) throw new Error('Set CHROME_PATH to a Chrome or Edge executable.');
const python = process.env.FACE_TEST_PYTHON || (process.platform === 'win32' ? 'py' : 'python3');
const pythonArgs = process.platform === 'win32' && python === 'py' ? ['-3'] : [];
const drawing = spawnSync(python, [...pythonArgs, '-c',
    "import sys,cv2; sys.path.insert(0,'tests/python'); from synthetic_face_fixture import render_face; " +
    "ok,buf=cv2.imencode('.png',render_face()); assert ok; sys.stdout.buffer.write(buf.tobytes())"],
    { cwd: root, maxBuffer: 8 * 1024 * 1024 });
if (drawing.status !== 0) throw new Error(`Drawing generation failed: ${drawing.stderr?.toString()}`);

const page = `<!doctype html><meta charset="utf-8"><title>Face guidance test</title>
<video id="video" muted autoplay playsinline style="width:640px;height:640px"></video>
<script>window.addEventListener('error', e => { window.__faceSmokeResult = { error: String(e.message || e.type) }; });</script>
<script type="module">
const profile = new URL(location.href).searchParams.get('profile');
const constrained = ['low', 'throttled'].includes(profile);
Object.defineProperty(navigator, 'hardwareConcurrency', { value: constrained ? 2 : 8 });
Object.defineProperty(navigator, 'deviceMemory', { value: constrained ? 2 : 8 });
let thermalReads = 0, lastThermalStatus = null;
if (profile === 'thermal') {
  window.AndroidDeviceBridge = { isNativeApp: () => true, getFacePerformanceCapabilities: () => {
    lastThermalStatus = thermalReads++ ? 3 : 0;
    return JSON.stringify({ thermalStatus: lastThermalStatus });
  } };
}
let lastGuide = '', stream, detector, mod, timer, blankUntil = 0, interrupted = false, resets = 0;
const progress = [];
try {
  window.__faceSmokeStage = 'loading module';
  mod = await import(profile === 'baseline' ? '/guidance-baseline.js' : '/guidance.js');
  window.__faceSmokeStage = 'loading drawing';
  const image = new Image(); image.src = '/synthetic-face.png'; await image.decode();
  const canvas = document.createElement('canvas'); canvas.width = canvas.height = 640;
  const ctx = canvas.getContext('2d');
  const draw = () => {
    if (profile === 'cancel' || performance.now() < blankUntil) { ctx.fillStyle = '#222'; ctx.fillRect(0, 0, 640, 640); }
    else ctx.drawImage(image, 0, 0);
  };
  draw(); timer = setInterval(draw, 33); stream = canvas.captureStream(30);
  const video = document.getElementById('video'); video.srcObject = stream;
  window.__faceSmokeStage = 'starting video'; await video.play();
  window.__faceSmokeStage = 'loading detector';
  detector = await mod.acquireDetector();
  window.__faceSmokeStage = 'capturing';
  const start = performance.now();
  const controller = new AbortController();
  const abortTimer = profile === 'cancel' ? setTimeout(() => controller.abort(), 700) : null;
  try {
    const frames = await mod.captureSequence({ video, canvas: document.createElement('canvas'), detector,
      poses: Array(5).fill('front'), signal: controller.signal, expiresIn: 30, startedAt: start,
      onGuide: message => { lastGuide = message; },
      onProgress: count => {
        progress.push(count);
        if (profile === 'reacquire' && count === 2 && !interrupted) {
          interrupted = true; blankUntil = performance.now() + 2500;
        }
      },
      onChunk: () => {}, onReset: () => { resets++; } });
    window.__faceSmokeResult = { profile, frames: frames.length, elapsedMs: Math.round(performance.now() - start),
      diagnostics: mod.getFaceGuidanceDiagnostics(), lastGuide, resets, progress, thermalReads, lastThermalStatus };
  } catch (error) {
    if (profile === 'cancel' && controller.signal.aborted && error.name === 'AbortError') {
      window.__faceSmokeResult = { profile, cancelled: true, diagnostics: mod.getFaceGuidanceDiagnostics(), lastGuide };
    } else throw error;
  } finally { clearTimeout(abortTimer); }
} catch (error) {
  window.__faceSmokeResult = { profile, error: String(error), lastGuide };
} finally {
  clearInterval(timer); stream?.getTracks().forEach(t => t.stop()); mod?.disposeDetector();
}
</script>`;

async function buildGuidance(adaptive) {
    const bundle = await build({ configFile: false, root, publicDir: false, logLevel: 'error',
    define: { 'import.meta.env.VITE_FACE_GUIDANCE_ADAPTIVE': JSON.stringify(String(adaptive)),
        'import.meta.env.VITE_FACE_GUIDANCE_DIAGNOSTICS': '"true"' },
    build: { write: false, minify: false, lib: {
        entry: resolve(root, 'resources/js/attendance-face-guidance.js'), formats: ['es'], fileName: 'guidance',
    } } });
    const outputs = (Array.isArray(bundle) ? bundle : [bundle]).flatMap(item => item.output);
    const guidance = outputs.find(item => item.type === 'chunk' && item.isEntry)?.code;
    if (!guidance) throw new Error('The guidance bundle was not generated.');
    return guidance;
}
const guidance = await buildGuidance(true);
const baselineGuidance = await buildGuidance(false);
const assets = new Map(['vision_wasm_internal.js', 'vision_wasm_internal.wasm',
    'vision_wasm_nosimd_internal.js', 'vision_wasm_nosimd_internal.wasm', 'blaze-face-short-range.tflite']
    .map(name => [`/face-guidance/v1/${name}`, name]));
for (const name of assets.values()) {
    if (!existsSync(resolve(root, 'public/face-guidance/v1', name))) {
        throw new Error(`Missing ${name}. Prepare the face guidance assets as in Dockerfile first.`);
    }
}
const server = createServer((req, res) => {
    const path = new URL(req.url, 'http://127.0.0.1').pathname;
    if (path === '/face-guidance-smoke') { res.setHeader('Content-Type', 'text/html'); res.end(page); }
    else if (path === '/guidance.js') { res.setHeader('Content-Type', 'text/javascript'); res.end(guidance); }
    else if (path === '/guidance-baseline.js') { res.setHeader('Content-Type', 'text/javascript'); res.end(baselineGuidance); }
    else if (path === '/synthetic-face.png') { res.setHeader('Content-Type', 'image/png'); res.end(drawing.stdout); }
    else if (assets.has(path)) {
        const name = assets.get(path);
        res.setHeader('Content-Type', name.endsWith('.js') ? 'text/javascript' : name.endsWith('.wasm') ? 'application/wasm' : 'application/octet-stream');
        res.end(readFileSync(resolve(root, 'public/face-guidance/v1', name)));
    } else { res.statusCode = 404; res.end(); }
});
const profileDir = mkdtempSync(join(tmpdir(), 'attendance-face-chrome-'));
let browser;
const sleep = ms => new Promise(resolve => setTimeout(resolve, ms));
async function waitFor(fn, timeout) {
    const deadline = Date.now() + timeout;
    while (Date.now() < deadline) {
        const value = await fn().catch(() => null);
        if (value) return value;
        await sleep(250);
    }
    throw new Error('Timed out waiting for the browser test.');
}
async function evaluate(wsUrl, url, throttleRate = 1) {
    const socket = new WebSocket(wsUrl);
    try {
        await new Promise((resolve, reject) => { socket.onopen = resolve; socket.onerror = reject; });
        let id = 0;
        const pending = new Map();
        const browserErrors = [];
        socket.onmessage = event => {
            const msg = JSON.parse(event.data);
            if (msg.id && pending.has(msg.id)) { pending.get(msg.id)(msg); pending.delete(msg.id); }
            if (msg.method === 'Runtime.exceptionThrown' || msg.method === 'Log.entryAdded' ||
                msg.method === 'Network.loadingFailed' || (msg.method === 'Network.responseReceived' && msg.params.response.status >= 400)) {
                browserErrors.push(JSON.stringify(msg.params).slice(0, 1000));
                if (browserErrors.length > 10) browserErrors.shift();
            }
        };
        for (const method of ['Runtime.enable', 'Log.enable', 'Network.enable']) socket.send(JSON.stringify({ id: ++id, method }));
        const command = (method, params = {}) => new Promise((resolve, reject) => {
            const n = ++id;
            pending.set(n, msg => msg.error ? reject(new Error(msg.error.message)) : resolve(msg.result));
            socket.send(JSON.stringify({ id: n, method, params }));
        });
        if (throttleRate > 1) await command('Emulation.setCPUThrottlingRate', { rate: throttleRate });
        await command('Page.navigate', { url });
        let lastState;
        const read = () => new Promise(resolve => {
            const n = ++id; pending.set(n, msg => resolve(msg.result?.result?.value));
            socket.send(JSON.stringify({ id: n, method: 'Runtime.evaluate',
                params: { expression: '({href: location.href, ready: document.readyState, stage: window.__faceSmokeStage, result: window.__faceSmokeResult || null})', returnByValue: true } }));
        }).then(state => { lastState = state; return state?.result || null; });
        try { return await waitFor(read, Number(process.env.FACE_SMOKE_TIMEOUT_MS) || 50000); }
        catch (error) { throw new Error(`Browser did not finish. Last state ${JSON.stringify(lastState)}. Errors ${browserErrors.join(' | ')}. ${error.message}`); }
    } finally { socket.close(); }
}
try {
    server.listen(0, '127.0.0.1');
    await once(server, 'listening');
    const port = server.address().port;
    browser = spawn(chrome, ['--headless=new', '--disable-background-networking', '--disable-component-update',
        ...(process.env.FACE_CHROME_NO_SANDBOX === 'true' ? ['--no-sandbox'] : []), '--disable-dev-shm-usage',
        '--disable-background-timer-throttling', '--disable-renderer-backgrounding', '--disable-backgrounding-occluded-windows',
        '--no-first-run', '--no-default-browser-check', '--use-gl=angle', '--use-angle=swiftshader',
        '--enable-unsafe-swiftshader', '--remote-debugging-port=0', `--user-data-dir=${profileDir}`, 'about:blank'],
        { windowsHide: true, stdio: 'ignore' });
    const debugPort = await waitFor(async () => {
        const file = join(profileDir, 'DevToolsActivePort');
        return existsSync(file) && readFileSync(file, 'utf8').split('\n')[0];
    }, 20000);
    for (const profile of ['baseline', 'low', 'high', 'throttled', 'thermal', 'reacquire', 'cancel']) {
        const url = `http://127.0.0.1:${port}/face-guidance-smoke?profile=${profile}`;
        const target = await (await fetch(`http://127.0.0.1:${debugPort}/json/new?about:blank`, { method: 'PUT' })).json();
        const result = await evaluate(target.webSocketDebuggerUrl, url, profile === 'throttled' ? 4 : 1);
        console.log(JSON.stringify(result));
        await fetch(`http://127.0.0.1:${debugPort}/json/close/${target.id}`);
        const passed = profile === 'cancel' ? result.cancelled && result.diagnostics?.completed === 0
            : result.frames === 5 && result.diagnostics?.completed === 1 &&
                (profile !== 'reacquire' || (result.resets > 0 && result.progress.includes(0))) &&
                (profile !== 'thermal' || (result.thermalReads >= 2 && result.lastThermalStatus === 3));
        if (result.error || !passed) {
            throw new Error(`Real MediaPipe capture failed for ${profile}.`);
        }
    }
} finally {
    browser?.kill();
    server.closeAllConnections();
    await new Promise(resolve => server.close(resolve));
    // The isolated Chrome profile is left in the OS temporary directory.
}
