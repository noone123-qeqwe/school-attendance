// Run against an isolated test server with two disposable accounts.
import { spawn } from 'node:child_process';
import { once } from 'node:events';
import { existsSync, mkdtempSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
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
    let command, evaluate;
    async function launch() {
        browser = spawn(chrome, ['--headless=new', '--disable-background-networking', '--no-first-run',
            '--remote-debugging-port=0', `--user-data-dir=${profile}`, 'about:blank'],
            { windowsHide: true, stdio: 'ignore' });
        const port = await waitFor(async () => {
            const value = Number(readFileSync(join(profile, 'DevToolsActivePort'), 'utf8').split('\n')[0]);
            return (await fetch('http://127.0.0.1:' + value + '/json/version')).ok && value;
        });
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
        command = (method, params = {}) => new Promise((resolve, reject) => {
            const key = ++id;
            pending.set(key, msg => msg.error ? reject(new Error(msg.error.message)) : resolve(msg.result));
            socket.send(JSON.stringify({ id: key, method, params }));
        });
        evaluate = async expression => {
            const result = await command('Runtime.evaluate', { expression, returnByValue: true, awaitPromise: true });
            if (result.exceptionDetails) throw new Error(result.exceptionDetails.text);
            return result.result.value;
        };
        await command('Network.enable');
        await command('Network.setBlockedURLs', { urls: ['*fonts.googleapis.com*', '*fonts.gstatic.com*', '*cdn.jsdelivr.net*'] });
        await command('Runtime.enable');
    }
    await launch();
    const go = path => command('Page.navigate', { url: base + path });
    const ready = selector => waitFor(() => evaluate(`document.readyState === 'complete' && !!document.querySelector(${JSON.stringify(selector)})`));
    const screenshot = async name => {
        if (!process.env.DEVICE_TEST_SCREENSHOTS) return;
        const { data } = await command('Page.captureScreenshot', { format: 'png' });
        writeFileSync(join(process.env.DEVICE_TEST_SCREENSHOTS, name + '.png'), Buffer.from(data, 'base64'));
    };
    const identify = async (account, recognized) => {
        await ready('#loginForm');
        await evaluate(`(() => {
            const input = document.getElementById('idInput');
            input.value = ${JSON.stringify(account.identifier)};
            input.dispatchEvent(new Event('input', { bubbles: true }));
        })()`);
        if (recognized) await ready('#rememberChoice:not([hidden]) input:enabled');
        else await sleep(950);
        assert.deepEqual(await evaluate(`(() => {
            const cb = document.getElementById('rememberDevice');
            const status = document.getElementById('loginDeviceStatus');
            const row = document.querySelector('.login-forgot-row');
            return [!!cb.offsetWidth, cb.checked, cb.disabled, !!status.offsetWidth, row.scrollWidth <= row.clientWidth + 1,
                !!localStorage.getItem('attendance_saved_identifier')];
        })()`), [recognized, false, !recognized, recognized, true, false]);
    };
    const signIn = async (account, mode, remember = false) => {
        await evaluate(`(() => {
            if (${remember}) document.getElementById('rememberDevice').click();
            document.getElementById('loginPassword').value = ${JSON.stringify(account.password)};
            document.getElementById('loginForm').requestSubmit();
        })()`);
        await ready('#deviceUsageDialog[data-mode="' + mode + '"]:not([open])');
        await verifyCookies(remember);
    };
    const verifyCookies = async remember => {
        const cookies = (await command('Network.getCookies', { urls: [base] })).cookies;
        assert.equal(cookies.some(c => c.name === 'attendance_personal_device' && !c.session && c.httpOnly), remember);
        assert.ok(!cookies.some(c => c.name.startsWith('remember_web_')));
    };
    const logout = async () => {
        await evaluate("document.getElementById('confirmLogoutModalBtn').click()");
        await ready('#loginForm');
        await verifyCookies(false);
    };
    const manage = async () => {
        await go('/device-usage');
        await ready('#deviceUsageDialog[open]');
        await waitFor(() => evaluate("!!document.querySelector('[data-authorize]:not([hidden]),.device-usage-list-item button')"));
        assert.ok(await evaluate("document.getElementById('deviceUsageDialog').scrollWidth <= document.getElementById('deviceUsageDialog').clientWidth + 1"));
    };
    const confirm = async revoke => evaluate(`(() => {
        const dialog = document.getElementById('deviceUsageDialog');
        dialog.querySelector(${JSON.stringify(revoke ? '.device-usage-list-item button' : '[data-authorize]')}).click();
        const form = dialog.querySelector('form');
        form.elements.password.value = ${JSON.stringify(accounts[0].password)};
        if (!${revoke}) form.elements.label.value = 'Test browser';
        form.requestSubmit();
    })()`);
    const size = (width, height) => command('Emulation.setDeviceMetricsOverride', { width, height, deviceScaleFactor: 1, mobile: width < 769 });
    await size(390, 800);
    await command('Page.navigate', { url: base + '/' });
    await waitFor(() => evaluate("document.readyState === 'complete' && document.getElementById('pwaInstallBanner')?.style.display === 'flex'"));
    await evaluate("window.showPwaGuideModal()");
    await waitFor(() => evaluate("document.getElementById('pwaIosModal')?.style.display === 'flex'"));
    assert.equal(await evaluate("getComputedStyle(document.getElementById('pwaInstallBanner')).display"), 'none');
    await evaluate("document.getElementById('pwaModalCloseIcon').click()");
    await waitFor(() => evaluate("document.getElementById('pwaIosModal')?.style.display === 'none'"));
    console.log('Mobile install guide keeps the floating banner hidden');
    await go('/login');
    await identify(accounts[0], false);
    await signIn(accounts[0], 'temporary');
    await manage();
    await screenshot('authorize');
    await confirm(false);
    await ready('#deviceUsageDialog[data-mode="personal"]:not([open])');
    await verifyCookies(false);
    await logout();
    for (const [width, height] of [[320, 640], [390, 800], [768, 900], [1366, 768]]) {
        await size(width, height);
        await identify(accounts[0], true);
        await screenshot('personal-' + width);
        await evaluate("document.getElementById('rememberDevice').click()");
        await identify(accounts[1], false);
        await screenshot('borrowed-' + width);
        console.log('Recognition and identifier change passed at ' + width);
    }
    await signIn(accounts[1], 'temporary');
    await logout();
    await identify(accounts[0], true);
    await signIn(accounts[0], 'personal');
    await logout();
    await identify(accounts[0], true);
    await signIn(accounts[0], 'personal', true);
    // A real process restart must keep the non-exportable key and only the opted-in cookie.
    const closed = once(browser, 'exit');
    await command('Browser.close');
    await closed;
    await launch();
    await go('/login');
    await ready('#deviceUsageDialog[data-mode="personal"]');
    await verifyCookies(true);
    console.log('Remembered session restored after restarting Chrome.');
    await manage();
    await confirm(true);
    await ready('#loginForm');
    await verifyCookies(false);
    await identify(accounts[0], false);
    console.log('Temporary, authorized, remembered, resumed, and revoked sessions passed.');
} finally {
    socket?.close();
    if (browser && browser.exitCode === null) { browser.kill(); await once(browser, 'exit').catch(() => {}); }
    rmSync(profile, { recursive: true, force: true, maxRetries: 5, retryDelay: 200 });
}
