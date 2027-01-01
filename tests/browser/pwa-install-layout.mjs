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
const partial = readFileSync(join(root, 'resources/views/partials/pwa-body.blade.php'), 'utf8');
const markup = partial.match(/<div class="pwa-network-toast"[^\n]*/)[0];
const link = readFileSync(join(root, 'resources/views/partials/get-app-link.blade.php'), 'utf8')
    .match(/<a [\s\S]*<\/a>/)[0].replace(/\{\{[\s\S]*?\}\}/, '/download/apk');
const files = new Map([
    ['/student.css', ['text/css', 'public/css/student-frontend.css']],
    ['/student.js', ['text/javascript', 'public/js/student-frontend.js']],
    ['/pwa.css', ['text/css', 'public/css/pwa-ui.css']],
    ['/alerts.css', ['text/css', 'public/css/alert-banners.css']],
    ['/runtime.js', ['text/javascript', 'public/js/pwa-runtime.js']],
]);
const server = createServer((req, res) => {
    const file = files.get(req.url);
    if (file) { res.writeHead(200, { 'Content-Type': file[0] }); res.end(readFileSync(join(root, file[1]))); return; }
    if (req.url === '/download/apk') {
        res.writeHead(200, { 'Content-Type': 'application/vnd.android.package-archive', 'Content-Disposition': 'attachment; filename=SmartAttendance.apk' });
        res.end('test app'); return;
    }
    if (req.url.split('?')[0] !== '/') { res.writeHead(404); res.end(); return; }
    res.writeHead(200, { 'Content-Type': 'text/html' });
    res.end(`<!doctype html><meta name="viewport" content="width=device-width, initial-scale=1">
        <link rel="stylesheet" href="/student.css"><div class="sf-toast-container" id="toastContainer"></div><script src="/student.js"></script><link rel="stylesheet" href="/pwa.css"><link rel="stylesheet" href="/alerts.css">
        <div id="smartAppDownloadRow">${link}</div>${markup}<script>window.__PWA_CONFIG__ = {};</script><script src="/runtime.js"></script>`);
});
const sleep = ms => new Promise(resolve => setTimeout(resolve, ms));
async function waitFor(read) {
    for (let i = 0; i < 100; i++) {
        try { const value = await read(); if (value) return value; } catch {}
        await sleep(150);
    }
    throw new Error('Timed out waiting for Chromium.');
}
const profile = mkdtempSync(join(tmpdir(), 'attendance-pwa-layout-'));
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
        const result = await command('Runtime.evaluate', { expression, returnByValue: true });
        if (result.exceptionDetails) throw new Error(result.exceptionDetails.text);
        return result.result.value;
    };
    const downloads = join(profile, 'app-downloads');
    await command('Browser.setDownloadBehavior', { behavior: 'allow', downloadPath: downloads });
    const phone = 'Mozilla/5.0 (Linux; Android 16) Chrome/140.0 Mobile Safari/537.36';
    const cases = [
        [320, phone, 'android'], [390, phone, 'android'], [768, phone, 'android'],
        [1366, 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) Chrome/140.0 Safari/537.36', 'desktop'],
        [391, 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) Version/18.0 Mobile/15E148 Safari/604.1', 'iphone'],
    ];
    for (const [width, userAgent, mode] of cases) {
        rmSync(downloads, { recursive: true, force: true });
        await command('Emulation.setDeviceMetricsOverride', { width, height: 800, deviceScaleFactor: 1, mobile: mode !== 'desktop' });
        await command('Emulation.setUserAgentOverride', { userAgent });
        await command('Page.navigate', { url: `http://127.0.0.1:${server.address().port}/?width=${width}` });
        await waitFor(() => evaluate(`location.search === '?width=${width}' && typeof checkIsStandalone === 'function' && document.readyState === 'complete'`));
        await evaluate("showToast('Device preference updated.')");
        assert.ok(await evaluate("document.querySelector('.sf-toast').getAnimations({subtree:true}).length === 0 && !document.querySelector('.sf-toast-bar')"));
        await evaluate("document.querySelector('.sf-toast').click()");
        await waitFor(() => evaluate("!document.querySelector('.sf-toast')"));
        if (mode === 'desktop') {
            assert.equal(await evaluate("getComputedStyle(document.querySelector('#smartAppDownloadRow')).display"), 'none');
            assert.equal(await evaluate("document.querySelector('#smartAppDownloadRow a').offsetWidth"), 0);
            assert.ok(await evaluate("document.documentElement.scrollWidth <= innerWidth"));
            await evaluate("sessionStorage.clear(); localStorage.clear()");
            console.log(`Get the app hidden at ${width}px (desktop)`);
            continue;
        }
        // Someone who had the app and deleted it: the old saved note must not hide the link.
        await evaluate("localStorage.setItem('pwa_app_installed', 'true'); localStorage.setItem('pwa_apk_downloaded', 'true'); location.search = '?again=" + width + "'");
        await waitFor(() => evaluate(`location.search === '?again=${width}' && typeof checkIsStandalone === 'function' && document.readyState === 'complete'`));
        assert.ok(await evaluate("document.querySelector('#smartAppDownloadRow a').offsetWidth > 0"));
        // One tap: the file arrives (not on an iPhone), only a short note shows and the page stays.
        await evaluate("document.querySelector('#smartAppDownloadRow a').click()");
        const note = await waitFor(() => evaluate("document.querySelector('#pwaNetworkToast.show')?.textContent"));
        const getsFile = mode === 'android';
        assert.match(note, getsFile ? /Download started/ : /Add to Home Screen/);
        if (getsFile) await waitFor(() => existsSync(join(downloads, 'SmartAttendance.apk')));
        else { await sleep(800); assert.ok(!existsSync(join(downloads, 'SmartAttendance.apk'))); }
        assert.ok(await evaluate(`location.search === '?again=${width}' && !document.querySelector('[role="dialog"]') && document.documentElement.scrollWidth <= innerWidth`));
        await evaluate("sessionStorage.clear(); localStorage.clear()");
        console.log(`Get the app passed at ${width}px${getsFile ? '' : ' (iPhone)'}`);
    }
} finally {
    socket?.close();
    if (browser && browser.exitCode === null) { browser.kill(); await once(browser, 'exit').catch(() => {}); }
    server.close();
    if (dirname(resolve(profile)) === resolve(tmpdir()) && profile.includes('attendance-pwa-layout-')) {
        rmSync(profile, { recursive: true, force: true, maxRetries: 5, retryDelay: 200 });
    }
}
