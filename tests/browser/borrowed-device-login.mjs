// Run against an isolated test server with two disposable accounts.
import { spawn } from 'node:child_process';
import { once } from 'node:events';
import { existsSync, mkdtempSync, readFileSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import assert from 'node:assert/strict';

const base = process.env.DEVICE_TEST_URL || 'http://127.0.0.1:18746';
const accounts = [1, 2].map(n => ({
    identifier: process.env['DEVICE_TEST_USER_' + n],
    password: process.env['DEVICE_TEST_PASSWORD_' + n],
}));
assert.ok(accounts.every(a => a.identifier && a.password), 'Provide two disposable test accounts.');
const chrome = [process.env.CHROME_PATH, 'C:/Program Files/Google/Chrome/Application/chrome.exe',
    'C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe', '/usr/bin/chromium',
    '/usr/bin/google-chrome'].find(path => path && existsSync(path));
assert.ok(chrome, 'Set CHROME_PATH to a Chromium executable.');
const sleep = ms => new Promise(resolve => setTimeout(resolve, ms));
async function waitFor(read) {
    for (let i = 0; i < 160; i++) {
        try { const value = await read(); if (value) return value; } catch {}
        await sleep(150);
    }
    throw new Error('Timed out waiting for the test page.');
}
const profile = mkdtempSync(join(tmpdir(), 'attendance-device-browser-'));
let browser, socket;
try {
    browser = spawn(chrome, ['--headless=new', '--disable-background-networking', '--no-first-run',
        '--remote-debugging-port=0', `--user-data-dir=${profile}`, 'about:blank'],
        { windowsHide: true, stdio: 'ignore' });
    const port = await waitFor(() => Number(readFileSync(join(profile, 'DevToolsActivePort'), 'utf8').split('\n')[0]));
    const target = await (await fetch(`http://127.0.0.1:${port}/json/new?about:blank`, { method: 'PUT' })).json();
    socket = new WebSocket(target.webSocketDebuggerUrl);
    await new Promise((resolve, reject) => { socket.onopen = resolve; socket.onerror = reject; });
    let id = 0;
    const pending = new Map();
    socket.onmessage = event => {
        const msg = JSON.parse(event.data);
        if (msg.method === 'Network.responseReceived' && msg.params.response.url.includes('/device-usage/')) {
            console.log('Device usage response:', msg.params.response.status, new URL(msg.params.response.url).pathname);
        }
        if (msg.method === 'Runtime.exceptionThrown') console.error('Browser exception:', msg.params.exceptionDetails.exception?.description || msg.params.exceptionDetails.text);
        if (pending.has(msg.id)) { pending.get(msg.id)(msg); pending.delete(msg.id); }
    };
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
    await command('Network.enable');
    await command('Runtime.enable');
    const login = async account => {
        await waitFor(() => evaluate("!!document.getElementById('loginForm')"));
        await evaluate(`(() => {
            const id = document.getElementById('idInput'), pw = document.getElementById('loginPassword');
            id.value = ${JSON.stringify(account.identifier)}; id.dispatchEvent(new Event('input', { bubbles: true }));
            pw.value = ${JSON.stringify(account.password)}; pw.dispatchEvent(new Event('input', { bubbles: true }));
            document.getElementById('loginForm').requestSubmit();
        })()`);
        await waitFor(() => evaluate("!!document.querySelector('#deviceUsageDialog[open]')"));
    };
    const choose = async personal => {
        await evaluate(`(() => {
            const dialog = document.getElementById('deviceUsageDialog');
            if (${personal}) {
                dialog.querySelector('[value="personal"]').click();
                dialog.querySelector('[name="remember"]').checked = true;
            }
            dialog.querySelector('form').requestSubmit();
        })()`);
        await waitFor(() => evaluate(`document.readyState === 'complete' && !document.querySelector('#deviceUsageDialog[open]') &&
            document.querySelector('meta[name="device-usage-mode"]')?.content === '${personal ? 'personal' : 'temporary'}'`));
    };
    const logout = async () => {
        const state = await evaluate(`({ path: location.pathname, confirm: !!document.getElementById('confirmLogoutModalBtn'), form: !!document.getElementById('globalLogoutForm') })`);
        if (!state.confirm) throw new Error('Logout controls missing: ' + JSON.stringify(state));
        await evaluate("document.getElementById('confirmLogoutModalBtn').click()");
        await waitFor(() => evaluate("!!document.getElementById('loginForm')"));
    };
    await command('Emulation.setDeviceMetricsOverride', { width: 390, height: 800, deviceScaleFactor: 1, mobile: true });
    await command('Page.navigate', { url: base + '/' });
    await waitFor(() => evaluate("document.readyState === 'complete' && document.getElementById('pwaInstallBanner')?.style.display === 'flex'"));
    await evaluate("window.showPwaGuideModal()");
    await waitFor(() => evaluate("document.getElementById('pwaIosModal')?.style.display === 'flex'"));
    assert.equal(await evaluate("getComputedStyle(document.getElementById('pwaInstallBanner')).display"), 'none');
    await evaluate("document.getElementById('pwaModalCloseIcon').click()");
    await waitFor(() => evaluate("document.getElementById('pwaIosModal')?.style.display === 'none'"));
    console.log('Mobile install guide keeps the floating banner hidden');
    for (const [width, height] of [[390, 800], [768, 900], [1366, 768]]) {
        await command('Emulation.setDeviceMetricsOverride', { width, height, deviceScaleFactor: 1, mobile: width < 769 });
        await command('Page.navigate', { url: base + '/login' });
        await login(accounts[0]);
        const layout = await evaluate(`(() => {
            const dialog = document.getElementById('deviceUsageDialog'), r = dialog.getBoundingClientRect();
            return { temporary: dialog.querySelector('[value="temporary"]').checked,
                personal: dialog.querySelector('[value="personal"]').checked,
                visible: r.width > 0 && r.height > 0, overflow: document.documentElement.scrollWidth > innerWidth,
                saved: localStorage.getItem('attendance_saved_identifier') };
        })()`);
        assert.deepEqual(layout, { temporary: true, personal: false, visible: true, overflow: false, saved: null });
        await choose(false);
        let cookies = (await command('Network.getCookies', { urls: [base] })).cookies;
        assert.ok(!cookies.some(c => c.name.startsWith('remember_web_')));
        await logout();
        await login(accounts[1]);
        await choose(true);
        cookies = (await command('Network.getCookies', { urls: [base] })).cookies;
        assert.ok(cookies.some(c => c.name.startsWith('remember_web_')));
        await logout();
        cookies = (await command('Network.getCookies', { urls: [base] })).cookies;
        assert.ok(!cookies.some(c => c.name.startsWith('remember_web_')));
        console.log(`Borrowed and personal device flows passed at ${width}×${height}`);
    }
} finally {
    socket?.close();
    if (browser && browser.exitCode === null) { browser.kill(); await once(browser, 'exit').catch(() => {}); }
    rmSync(profile, { recursive: true, force: true, maxRetries: 5, retryDelay: 200 });
}
