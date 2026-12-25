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
<link rel="stylesheet" href="/controls.css">
<main style="width:288px;background:#1c1016;color:white"><div style="position:relative">
<video id="video" muted autoplay playsinline style="width:100%;height:300px;object-fit:contain"></video>
</div></main>
<script>window.addEventListener('error', e => { window.__faceSmokeResult = { error: String(e.message || e.type) }; });</script>
<script src="/camera-lighting.js"></script>
<script type="module">
const profile = new URL(location.href).searchParams.get('profile');
const interactive = ['review', 'manual', 'abort-review'].includes(profile);
const enrollment = ['enroll', 'quick-enroll', 'dim-enroll'].includes(profile);
// Computers first wait up to ten seconds for a closer, brighter face. One scenario keeps that wait.
const media = window.matchMedia.bind(window);
window.matchMedia = query => query === '(pointer: fine)' ? { matches: profile === 'off-center-login' } : media(query);
const dim = profile === 'dim-enroll' || profile === 'dim-login';
const glasses = ['glasses-login', 'glare'].includes(profile);
const followed = ['off-center-login', 'frame-edge'].includes(profile);
const quick = dim || followed || glasses || profile.startsWith('quick-') || profile === 'grainy-login';
const lighting = dim ? window.CameraLighting.mount(document.createElement('div')) : null;
let peakBoost = 0;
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
let lastGuide = '', stream, detector, mod, timer, blankUntil = 0, interrupted = false, resets = 0, uiTimer;
const progress = [];
try {
  window.__faceSmokeStage = 'loading module';
  mod = await import(profile === 'baseline' ? '/guidance-baseline.js' : '/guidance.js');
  window.__faceSmokeStage = 'loading drawing';
  const image = new Image(); image.src = '/synthetic-face.png'; await image.decode();
  const canvas = document.createElement('canvas'); canvas.width = canvas.height = 640;
  if (profile === 'review') { canvas.width = 1280; canvas.height = 720; }
  if (followed) { canvas.width = 1280; canvas.height = 720; }
  if (profile === 'manual') { canvas.width = 720; canvas.height = 1280; }
  const ctx = canvas.getContext('2d');
  let tick = 0;
  // Coarse sensor grain, as from a budget webcam at high gain.
  const grain = Array.from({ length: profile === 'grainy-login' ? 4 : 0 }, () => {
    const layer = document.createElement('canvas'); layer.width = layer.height = 640;
    const g = layer.getContext('2d'), pixels = g.createImageData(640, 640);
    for (let i = 0; i < pixels.data.length; i += 4) {
      const n = (Math.random() + Math.random() + Math.random() - 1.5) * 170;
      pixels.data.fill(n > 0 ? 255 : 0, i, i + 3); pixels.data[i + 3] = Math.min(255, Math.abs(n));
    }
    g.putImageData(pixels, 0, 0); return layer;
  });
  const draw = () => {
    ctx.filter = 'none';
    if (profile === 'cancel' || performance.now() < blankUntil) { ctx.fillStyle = '#222'; ctx.fillRect(0, 0, 640, 640); }
    else if (profile === 'outside-oval') {
      ctx.fillStyle = '#73706f'; ctx.fillRect(0, 0, 640, 640);
      // Shift face so right cheek/temple extends well outside the canonical oval.
      ctx.drawImage(image, 155, 0);
    } else if (followed) {
      ctx.fillStyle = '#73706f'; ctx.fillRect(0, 0, 1280, 720);
      ctx.drawImage(image, profile === 'frame-edge' ? -300 : 70, 40, 640, 640);
    } else if (profile === 'blurry') {
      ctx.filter = 'blur(5px)';
      ctx.drawImage(image, 0, 0);
      ctx.filter = 'none';
    } else if (profile === 'review' || profile === 'manual') {
      ctx.fillStyle = '#73706f'; ctx.fillRect(0, 0, canvas.width, canvas.height);
      const size = profile === 'manual' ? 980 : 900;
      ctx.drawImage(image, (canvas.width - size) / 2, (canvas.height - size) / 2, size, size);
    } else if (dim) {
      ctx.drawImage(image, 0, 0);
      if (!enrollment) {
        // Vary the hairline without covering the eyes.
        ctx.fillStyle = '#201917'; ctx.beginPath();
        ctx.ellipse(320, 166, 124, 60, 0, 0, Math.PI * 2); ctx.fill();
      }
      // Synthetic camera response to the actual controller's fill signal.
      const boost = lighting.getState().boost;
      peakBoost = Math.max(peakBoost, boost);
      ctx.fillStyle = 'rgba(0,0,0,' + Math.min(1, Math.max(.06, .75 - 1.5 * boost)) + ')';
      ctx.fillRect(0, 0, 640, 640);
      ctx.fillStyle = '#fafafa'; ctx.fillRect(0, 0, 180, 640);
    } else ctx.drawImage(image, 0, 0);
    if (glasses) {
      // Same frames and lens reflection as change_look() in synthetic_face_fixture.py.
      ctx.strokeStyle = '#1c1919'; ctx.lineWidth = 5;
      for (const side of [-1, 1]) {
        ctx.beginPath(); ctx.ellipse(320 + side * 52, 270, 40, 31, 0, 0, Math.PI * 2);
        if (profile === 'glare') { ctx.fillStyle = '#fcfcfc'; ctx.fill(); }
        ctx.stroke();
      }
      ctx.beginPath(); ctx.moveTo(308, 268); ctx.lineTo(332, 268); ctx.stroke();
    }
    if (grain.length) ctx.drawImage(grain[tick % grain.length], 0, 0);
    // Distinct test frames like a running camera. The drawing is never sent
    // to an account or used to assert that liveness has succeeded.
    ctx.fillStyle = 'rgb(' + (++tick % 256) + ',60,60)';
    ctx.fillRect(0, 0, 32, 32);
  };
  draw(); timer = setInterval(draw, 33); stream = canvas.captureStream(30);
  const video = document.getElementById('video'); video.srcObject = stream;
  window.__faceSmokeStage = 'starting video'; await video.play();
  window.__faceSmokeStage = 'loading detector';
  detector = await mod.acquireDetector();
  window.__faceSmokeStage = 'capturing';
  lighting?.start(stream, { video });
  const start = performance.now();
  const controller = new AbortController();
  let chunks = 0, reviews = 0, requested = false, confirmed = false, uiError = '';
  if (interactive) uiTimer = setInterval(() => {
    const controls = document.querySelector('.face-sample-controls');
    if (!controls) return;
    const [secondary, primary] = controls.querySelectorAll('button');
    if (controls.scrollWidth > controls.clientWidth || controls.parentElement.scrollWidth > 288) uiError = 'Horizontal overflow';
    if (profile === 'manual' && !requested) {
      if (primary.hidden) secondary.click();
      if (!primary.disabled) { requested = true; primary.click(); }
    }
    const preview = document.querySelector('.face-sample-preview');
    if (!preview || primary.disabled || confirmed) return;
    if (stream.getVideoTracks()[0].enabled || chunks || preview.naturalWidth !== canvas.width ||
        preview.naturalHeight !== canvas.height || primary.offsetHeight < 44 || secondary.offsetHeight < 44)
      uiError = 'Invalid review, running camera or premature upload';
    reviews++;
    if (profile === 'abort-review') controller.abort();
    else if (profile === 'review' && reviews === 1) secondary.click();
    else { confirmed = true; primary.click(); }
  }, 40);
  const negative = ['outside-oval', 'blurry', 'frame-edge', 'glare'].includes(profile);
  const abortTimer = profile === 'cancel' ? setTimeout(() => controller.abort(), 700)
    : negative ? setTimeout(() => controller.abort(), 2200) : null;
  let lastState = '', outlineX = null, outlineShown = false;
  const outlineLengths = [];
  try {
    const frames = await mod.captureSequence({ video, canvas: document.createElement('canvas'), detector,
      poses: Array(enrollment ? 3 : 5).fill('front'), count: enrollment ? 3 : 5, asBlobs: enrollment,
      controlsAfter: interactive || enrollment || followed ? video.parentElement : null,
      signal: controller.signal, expiresIn: 30, startedAt: start,
      lighting, livenessMode: quick, quickCapture: quick, confirmReview: !quick,
      onGuide: (message, state) => {
        lastGuide = message; lastState = state;
        const outline = video.parentElement.querySelector('.face-outline');
        if (!outline) return;
        outlineShown ||= outline.dataset.visible === '1';
        // The outline eases into place, so read it once the checks have passed.
        const line = outline.querySelector('.face-outline-line'), drawn = line.getBBox();
        if (state === 'valid' && drawn.width) outlineLengths.push(Number.parseFloat(line.getAttribute('stroke-dasharray')) || 25);
        if (state === 'valid' && drawn.width) outlineX = drawn.x + drawn.width / 2 - video.clientWidth / 2;
      },
      onProgress: count => {
        progress.push(count);
        if (profile === 'reacquire' && count === 2 && !interrupted) {
          interrupted = true; blankUntil = performance.now() + 2500;
        }
      },
      onChunk: () => { chunks++; }, onReset: () => { resets++; } });
    if (uiError || (interactive && (!confirmed || chunks !== 1 || document.querySelector('.face-sample-controls'))) ||
        (profile === 'manual' && !requested) || (profile === 'review' && (reviews !== 2 || !progress.includes(0))) ||
        (enrollment && !frames.every(f => f instanceof Blob))) throw new Error(uiError || 'Incomplete capture or review');
    window.__faceSmokeResult = { profile, frames: frames.length, elapsedMs: Math.round(performance.now() - start),
      diagnostics: mod.getFaceGuidanceDiagnostics(), quality: mod.getFaceCaptureDiagnostics(),
      lastGuide, lastState, outlineX, outlineShown, outlineGrowth: Math.max(...outlineLengths) / outlineLengths[0], resets, progress, thermalReads, lastThermalStatus, peakBoost };
  } catch (error) {
    if (['cancel', 'abort-review', 'outside-oval', 'blurry', 'frame-edge', 'glare'].includes(profile) && controller.signal.aborted && error.name === 'AbortError' &&
        !chunks && !uiError && !document.querySelector('.face-sample-controls,.face-sample-preview')) {
      window.__faceSmokeResult = { profile, cancelled: true, diagnostics: mod.getFaceGuidanceDiagnostics(),
        quality: mod.getFaceCaptureDiagnostics(), progress, lastGuide, lastState };
    } else throw error;
  } finally { clearTimeout(abortTimer); }
} catch (error) {
  window.__faceSmokeResult = { profile, error: String(error), lastGuide, quality: mod?.getFaceCaptureDiagnostics() };
} finally {
  lighting?.stop(); clearInterval(uiTimer); clearInterval(timer); stream?.getTracks().forEach(t => t.stop()); mod?.disposeDetector();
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
    'vision_wasm_nosimd_internal.js', 'vision_wasm_nosimd_internal.wasm', 'blaze-face-short-range.tflite', 'face-landmarker.task']
    .map(name => [`/face-guidance/v1/${name}`, name]));
for (const name of assets.values()) {
    if (!existsSync(resolve(root, 'public/face-guidance/v1', name))) {
        throw new Error(`Missing ${name}. Prepare the face guidance assets as in Dockerfile first.`);
    }
}
const server = createServer((req, res) => {
    const path = new URL(req.url, 'http://127.0.0.1').pathname;
    if (path === '/face-guidance-smoke') { res.setHeader('Content-Type', 'text/html'); res.end(page); }
    else if (path === '/controls.css') { res.setHeader('Content-Type', 'text/css'); res.end(readFileSync(resolve(root, 'public/css/face-sample-controls.css'))); }
    else if (path === '/camera-lighting.js') { res.setHeader('Content-Type', 'text/javascript'); res.end(readFileSync(resolve(root, 'public/js/camera-lighting.js'))); }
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
    const only = process.env.FACE_SMOKE_PROFILES?.split(',');
    for (const profile of ['manual', 'review', 'abort-review', 'enroll', 'quick-enroll', 'quick-login', 'dim-enroll', 'dim-login', 'grainy-login', 'glasses-login', 'glare', 'off-center-login', 'outside-oval', 'frame-edge', 'blurry', 'baseline', 'low', 'high', 'throttled', 'thermal', 'reacquire', 'cancel'].filter(name => !only || only.includes(name))) {
        const url = `http://127.0.0.1:${port}/face-guidance-smoke?profile=${profile}`;
        const target = await (await fetch(`http://127.0.0.1:${debugPort}/json/new?about:blank`, { method: 'PUT' })).json();
        const result = await evaluate(target.webSocketDebuggerUrl, url, profile === 'throttled' ? 4 : 1);
        console.log(JSON.stringify(result));
        await fetch(`http://127.0.0.1:${debugPort}/json/close/${target.id}`);
        const passed = ['cancel', 'abort-review'].includes(profile) ? result.cancelled && result.diagnostics?.completed === 0
            : profile === 'outside-oval' ? result.cancelled && result.progress?.length === 0 && result.quality?.singleFace > 0
                && result.quality?.status === 'FACE_OUTSIDE_OVAL' && result.lastState === 'invalid'
                && result.lastGuide === 'Move your face to the middle of the picture.'
            : profile === 'frame-edge' ? result.cancelled && result.progress?.length === 0 && result.lastState === 'invalid'
            : profile === 'glare' ? result.cancelled && result.progress?.length === 0
                && result.quality?.status === 'FACE_GLARE' && /glasses/.test(result.lastGuide)
            : profile === 'blurry' ? result.cancelled && result.progress?.length === 0 && result.quality?.singleFace > 0
                && result.quality?.status === 'IMAGE_TOO_BLURRY'
                && result.lastGuide === 'Image is blurry. Please adjust your position.'
            : result.frames === (['enroll', 'quick-enroll', 'dim-enroll'].includes(profile) ? 3 : 5) && result.diagnostics?.completed === 1 &&
                // The face sits 250 px left of the middle in a 1280 px frame shown 288 px wide.
                (profile !== 'off-center-login' || (result.outlineShown && Math.abs(result.outlineX + 56) < 12 &&
                    // The small drawing gets the computer-only hint first, then scans anyway.
                    result.elapsedMs > 10000 &&
                    // The corner arms grow as samples are taken.
                    result.outlineGrowth > 1.25)) &&
                (!profile.startsWith('dim-') || result.peakBoost > 0) &&
                (!/^(quick|dim|grainy|glasses|off-center)-/.test(profile) || (result.quality?.landmarks === 'checked' && result.quality?.selected === result.frames)) &&
                (profile !== 'reacquire' || (result.resets > 0 && result.progress.includes(0))) &&
                (profile !== 'thermal' || (result.thermalReads >= 2 && result.lastThermalStatus === 3 &&
                    result.diagnostics.execution.profiles.lightweight > 0 &&
                    result.diagnostics.execution.profiles.balanced + result.diagnostics.execution.profiles.high > 0));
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
