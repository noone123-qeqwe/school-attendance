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
const markup = partial.slice(partial.indexOf('<!-- Floating PWA Install Banner -->'),
    partial.indexOf('<!-- Automatic "System Updated'))
    .replace(/@endunless/g, '').replace(/\{\{[\s\S]*?\}\}/g, 'test');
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
    if (req.url.split('?')[0] !== '/') { res.writeHead(404); res.end(); return; }
    res.writeHead(200, { 'Content-Type': 'text/html' });
    res.end(`<!doctype html><meta name="viewport" content="width=device-width, initial-scale=1">
        <link rel="stylesheet" href="/student.css"><div class="sf-toast-container" id="toastContainer"></div><script src="/student.js"></script><link rel="stylesheet" href="/pwa.css"><link rel="stylesheet" href="/alerts.css">
        <div id="smartAppDownloadRow"><a href="/download/apk" class="pwa-install-trigger" data-display="inline">Get the app</a></div>${markup}<script>window.__PWA_CONFIG__ = {};</script><script src="/runtime.js"></script>`);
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
    for (const width of [320, 390, 768]) {
        await command('Emulation.setDeviceMetricsOverride', { width, height: 800, deviceScaleFactor: 1, mobile: true });
        await command('Emulation.setUserAgentOverride', { userAgent: 'Mozilla/5.0 (Linux; Android 16) Chrome/140.0 Mobile Safari/537.36' });
        await command('Page.navigate', { url: `http://127.0.0.1:${server.address().port}/?width=${width}` });
        await waitFor(() => evaluate(`location.search === '?width=${width}' && typeof showPwaGuideModal === 'function' && document.readyState === 'complete'`));
        await evaluate("showToast('Device preference updated.')");
        assert.ok(await evaluate("document.querySelector('.sf-toast').getAnimations({subtree:true}).length === 0 && !document.querySelector('.sf-toast-bar')"));
        await evaluate("document.querySelector('.sf-toast').click()");
        await waitFor(() => evaluate("!document.querySelector('.sf-toast')"));
        await waitFor(() => evaluate("getComputedStyle(document.querySelector('#pwaInstallBanner')).display === 'flex'"));
        assert.equal(await evaluate("document.querySelectorAll('.pwa-banner-actions > *').length"), 1);
        await evaluate("document.querySelector('#pwaBannerInstallBtn').click()");
        await sleep(2500);
        assert.equal(await evaluate("getComputedStyle(document.querySelector('#pwaInstallBanner')).display"), 'none');
        assert.ok(await evaluate("document.querySelector('#pwaModalDownloadApkBtn').offsetWidth > 0 && !document.querySelector('#pwaHeroTagline').textContent.includes('&amp;')"));
        assert.ok(await evaluate("document.querySelector('.pwa-ios-sheet').scrollWidth <= innerWidth"));
        await evaluate("document.querySelector('#pwaModalCloseIcon').click()");
        assert.equal(await evaluate("getComputedStyle(document.querySelector('#pwaInstallBanner')).display"), 'none');
        // Someone who had the app and deleted it: the old saved note must not hide the ways to get it back.
        await evaluate("sessionStorage.clear(); localStorage.clear(); localStorage.setItem('pwa_app_installed', 'true'); localStorage.setItem('pwa_apk_downloaded', 'true'); location.href = '/?again=${width}'".replace('${width}', width));
        await waitFor(() => evaluate(`location.search === '?again=${width}' && document.readyState === 'complete' && getComputedStyle(document.querySelector('#pwaInstallBanner')).display === 'flex'`));
        assert.ok(await evaluate("document.querySelector('#smartAppDownloadRow a').offsetWidth > 0"));
        await evaluate("document.querySelector('#smartAppDownloadRow a').click()");
        assert.ok(await evaluate("location.pathname === '/' && document.querySelector('#pwaModalDownloadApkBtn').dataset.action === 'download' && document.querySelector('#pwaModalDownloadApkBtn').offsetWidth > 0"));
        await evaluate("sessionStorage.clear(); localStorage.clear()");
        console.log(`Install guide and banner passed at ${width}px`);
    }
} finally {
    socket?.close();
    if (browser && browser.exitCode === null) { browser.kill(); await once(browser, 'exit').catch(() => {}); }
    server.close();
    if (dirname(resolve(profile)) === resolve(tmpdir()) && profile.includes('attendance-pwa-layout-')) {
        rmSync(profile, { recursive: true, force: true, maxRetries: 5, retryDelay: 200 });
    }
}
