// Run against an isolated local Laravel server with LOGIN_TEST_URL set if needed.
import { spawn } from 'node:child_process';
import { once } from 'node:events';
import { existsSync, mkdtempSync, readFileSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { dirname, join, resolve } from 'node:path';
import assert from 'node:assert/strict';

const url = process.env.LOGIN_TEST_URL || 'http://127.0.0.1:18746/login';
const chrome = [process.env.CHROME_PATH, 'C:/Program Files/Google/Chrome/Application/chrome.exe',
    'C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe', '/usr/bin/chromium',
    '/usr/bin/google-chrome'].find(path => path && existsSync(path));
if (!chrome) throw new Error('Set CHROME_PATH to a Chromium executable.');
const sleep = ms => new Promise(resolve => setTimeout(resolve, ms));
async function waitFor(read) {
    for (let i = 0; i < 100; i++) {
        try { const value = await read(); if (value) return value; } catch {}
        await sleep(150);
    }
    throw new Error('Timed out waiting for the login page.');
}
const profile = mkdtempSync(join(tmpdir(), 'attendance-bio-layout-'));
let browser, socket;
try {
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
    for (const [width, height] of [[390, 800], [768, 900], [1366, 768]]) {
        await command('Emulation.setDeviceMetricsOverride', { width, height, deviceScaleFactor: 1, mobile: width < 769 });
        await command('Page.navigate', { url: `${url}?layout_test=${width}` });
        await waitFor(() => evaluate(`location.search === '?layout_test=${width}' && document.readyState === 'complete' && typeof handleBiometricLogin === 'function'`));
        await evaluate(`document.getElementById('fpRowBtn').click()`);
        await waitFor(() => evaluate(`document.querySelectorAll('.bio-method-card').length === 2`));
        const state = await evaluate(`(() => {
            const cards = [...document.querySelectorAll('.bio-method-card')];
            const modal = document.getElementById('biometricModal');
            const rect = modal.getBoundingClientRect();
            return { names: cards.map(c => c.dataset.bioMethod), text: cards.map(c => c.textContent),
                diagnostics: !!document.getElementById('bioFingerprintDiagnostics'),
                password: document.getElementById('bioModalSecondaryBtn').textContent.trim(),
                cancel: !document.getElementById('bioModalCancelBtn').hidden,
                visible: rect.width > 0 && rect.height > 0, overflow: document.documentElement.scrollWidth > innerWidth };
        })()`);
        assert.deepEqual(state.names, ['face', 'fingerprint']);
        assert.match(state.text[0], /registered face/);
        assert.match(state.text[1], /Device Passkey Verification|Fingerprint Verification/);
        if (state.text[1].includes('Device Passkey Verification')) {
            assert.match(state.text[1], /cannot guarantee fingerprint-only authentication/i);
        }
        assert.equal(state.diagnostics, false);
        assert.match(state.password, /Use password/i);
        assert.ok(state.cancel && state.visible && !state.overflow, JSON.stringify(state));
        await evaluate(`document.getElementById('bioModalSecondaryBtn').click()`);
        await waitFor(() => evaluate(`!document.getElementById('biometricModal').classList.contains('active')`));
        await waitFor(() => evaluate(`document.activeElement === document.getElementById('loginPassword')`));
        console.log(`Biometric choices and password fallback passed at ${width}x${height}`);
    }
} finally {
    socket?.close();
    if (browser && browser.exitCode === null) { browser.kill(); await once(browser, 'exit').catch(() => {}); }
    if (dirname(resolve(profile)) === resolve(tmpdir()) && profile.includes('attendance-bio-layout-')) {
        rmSync(profile, { recursive: true, force: true, maxRetries: 5, retryDelay: 200 });
    }
}
