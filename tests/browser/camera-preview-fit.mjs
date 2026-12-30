import { spawn } from 'node:child_process';
import { once } from 'node:events';
import { createServer } from 'node:http';
import { existsSync, mkdtempSync, readFileSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { dirname, join, resolve } from 'node:path';
import assert from 'node:assert/strict';

const root = resolve(import.meta.dirname, '../..');
const chrome = [process.env.CHROME_PATH, 'C:/Program Files/Google/Chrome/Application/chrome.exe',
    'C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe', '/usr/bin/chromium',
    '/usr/bin/google-chrome'].find(path => path && existsSync(path));
if (!chrome) throw new Error('Set CHROME_PATH to a Chromium executable.');
// The face-check previews must be filled by the camera picture, without empty bars.
const files = new Map([
    ['/device.css', ['text/css', 'public/css/device-authorization.css']],
    ['/qr.css', ['text/css', 'public/css/qr-verify.css']],
    ['/sample.css', ['text/css', 'public/css/face-sample-controls.css']],
    ['/capture.js', ['text/javascript', 'public/js/face-camera-capture.js']],
]);
const pages = {
    device: ['<div class="da-shell"><main class="da-card"><div class="da-camera-box" id="deviceAuthCameraBox"><video id="deviceAuthVideo" autoplay playsinline muted></video></div></main></div>', 'device'],
    attendance: ['<div style="padding:16px"><div id="faceCapturePanel"><div class="camera-viewport-card"><video id="faceCameraVideo" class="camera-video" autoplay playsinline muted></video></div></div></div>', 'qr'],
};
const server = createServer((req, res) => {
    const file = files.get(req.url);
    if (file) { res.writeHead(200, { 'Content-Type': file[0] }); res.end(readFileSync(join(root, file[1]))); return; }
    const page = pages[new URL(req.url, 'http://x').searchParams.get('page')];
    if (!page) { res.writeHead(404); res.end(); return; }
    res.writeHead(200, { 'Content-Type': 'text/html' });
    res.end(`<!doctype html><meta name="viewport" content="width=device-width, initial-scale=1"><link rel="stylesheet" href="/${page[1]}.css"><link rel="stylesheet" href="/sample.css">${page[0]}<script src="/capture.js"></script>`);
});
const sleep = ms => new Promise(resolve => setTimeout(resolve, ms));
async function waitFor(read) {
    for (let i = 0; i < 100; i++) {
        try { const value = await read(); if (value) return value; } catch {}
        await sleep(150);
    }
    throw new Error('Timed out waiting for Chromium.');
}
const profile = mkdtempSync(join(tmpdir(), 'attendance-camera-fit-'));
let browser, socket;
try {
    server.listen(0, '127.0.0.1');
    await once(server, 'listening');
    browser = spawn(chrome, ['--headless=new', '--disable-background-networking', '--no-first-run',
        '--remote-debugging-port=0', `--user-data-dir=${profile}`, 'about:blank'], { windowsHide: true, stdio: 'ignore' });
    const port = await waitFor(() => Number(readFileSync(join(profile, 'DevToolsActivePort'), 'utf8').split('\n')[0]));
    const target = await (await fetch(`http://127.0.0.1:${port}/json/new?about:blank`, { method: 'PUT' })).json();
    socket = new WebSocket(target.webSocketDebuggerUrl);
    await new Promise((resolve, reject) => { socket.onopen = resolve; socket.onerror = reject; });
    let id = 0;
    const pending = new Map();
    socket.onmessage = event => { const msg = JSON.parse(event.data); if (pending.has(msg.id)) { pending.get(msg.id)(msg); pending.delete(msg.id); } };
    const command = (method, params = {}) => new Promise((resolve, reject) => {
        const key = ++id;
        pending.set(key, msg => msg.error ? reject(new Error(msg.error.message)) : resolve(msg.result));
        socket.send(JSON.stringify({ id: key, method, params }));
    });
    const evaluate = async expression => {
        const result = await command('Runtime.evaluate', { expression, returnByValue: true, awaitPromise: true });
        if (result.exceptionDetails) throw new Error(result.exceptionDetails.text);
        return result.result.value;
    };
    for (const page of Object.keys(pages)) {
        for (const [width, height, w, h] of [[360, 760, 720, 1280], [360, 640, 720, 1280], [390, 800, 480, 640], [800, 360, 1280, 720], [1366, 768, 1280, 720]]) {
            await command('Emulation.setDeviceMetricsOverride', { width, height, deviceScaleFactor: 1, mobile: width < 1000 });
            await command('Page.navigate', { url: `http://127.0.0.1:${server.address().port}/?page=${page}&size=${width}x${height}x${w}` });
            await waitFor(() => evaluate(`location.search.endsWith('&size=${width}x${height}x${w}') && document.readyState === 'complete' && !!window.FaceCameraCapture`));
            const r = await evaluate(`(async () => {
                const canvas = Object.assign(document.createElement('canvas'), { width: ${w}, height: ${h} }), paint = canvas.getContext('2d');
                setInterval(() => { paint.fillStyle = '#7a9'; paint.fillRect(0, 0, ${w}, ${h}); }, 50);
                const video = document.querySelector('video');
                video.srcObject = canvas.captureStream(20);
                await video.play();
                window.FaceCameraCapture.fitPreview(video);
                await new Promise(done => setTimeout(done, 150));
                const scale = Math.min(video.clientWidth / video.videoWidth, video.clientHeight / video.videoHeight), box = video.parentElement.getBoundingClientRect();
                return { barX: video.clientWidth - video.videoWidth * scale, barY: video.clientHeight - video.videoHeight * scale,
                    gapX: box.width - video.clientWidth, gapY: box.height - video.clientHeight,
                    offX: video.offsetLeft * 2 + video.clientWidth - video.parentElement.clientWidth, offY: video.offsetTop * 2 + video.clientHeight - video.parentElement.clientHeight,
                    width: box.width, height: box.height, room: video.parentElement.parentElement.clientWidth, wide: document.documentElement.scrollWidth - innerWidth };
            })()`);
            assert.ok(r.barX < 3 && r.barY < 3, `${page} ${width}x${height}: empty space beside the picture ${JSON.stringify(r)}`);
            assert.ok(r.gapX < 3 && r.gapY < 3 && Math.abs(r.offX) < 3 && Math.abs(r.offY) < 3, `${page} ${width}x${height}: the picture must cover the box from its middle ${JSON.stringify(r)}`);
            if (page === 'device') assert.ok(Math.abs(r.width - r.height) < 1, `The sign-in box must be square ${JSON.stringify(r)}`);
            assert.ok(r.wide <= 0 && r.height <= height * .73 + 1 && r.width > 120, JSON.stringify(r));
            if (process.env.SHOTS) {
                const { writeFileSync } = await import('node:fs');
                writeFileSync(join(process.env.SHOTS, `${page}-${width}x${height}.png`), Buffer.from((await command('Page.captureScreenshot')).data, 'base64'));
            }
            console.log(`${page} ${width}x${height}, camera ${w}x${h}: box ${Math.round(r.width)}x${Math.round(r.height)}`);
        }
    }
} finally {
    socket?.close();
    if (browser && browser.exitCode === null) { browser.kill(); await once(browser, 'exit').catch(() => {}); }
    server.close();
    if (dirname(resolve(profile)) === resolve(tmpdir()) && profile.includes('attendance-camera-fit-')) {
        rmSync(profile, { recursive: true, force: true, maxRetries: 5, retryDelay: 200 });
    }
}
