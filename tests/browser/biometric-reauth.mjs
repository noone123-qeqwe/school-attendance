import { spawn } from 'node:child_process';
import { existsSync, mkdtempSync, readFileSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import assert from 'node:assert/strict';

const chrome = [process.env.CHROME_PATH, 'C:/Program Files/Google/Chrome/Application/chrome.exe',
    'C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe', '/usr/bin/chromium', '/usr/bin/google-chrome'].find(p => p && existsSync(p));
assert.ok(chrome, 'Set CHROME_PATH to a Chromium executable.');
const profile = mkdtempSync(join(tmpdir(), 'biometric-dialog-'));
const delay = ms => new Promise(resolve => setTimeout(resolve, ms));
let browser, socket;
try {
    browser = spawn(chrome, ['--headless=new', '--no-first-run', '--disable-background-networking', '--remote-debugging-port=0', `--user-data-dir=${profile}`, 'about:blank'], { windowsHide: true, stdio: 'ignore' });
    let port;
    for (let i = 0; i < 100 && !port; i++) {
        try { port = Number(readFileSync(join(profile, 'DevToolsActivePort'), 'utf8').split('\n')[0]); } catch {}
        if (!port) await delay(100);
    }
    assert.ok(port, 'Chromium did not start.');
    const target = await (await fetch(`http://127.0.0.1:${port}/json/new?about:blank`, { method: 'PUT' })).json();
    socket = new WebSocket(target.webSocketDebuggerUrl);
    await new Promise((resolve, reject) => { socket.onopen = resolve; socket.onerror = reject; });
    let seq = 0;
    const pending = new Map();
    socket.onmessage = event => { const m = JSON.parse(event.data); if (pending.has(m.id)) { const p = pending.get(m.id); pending.delete(m.id); m.error ? p.reject(m.error) : p.resolve(m.result); } };
    const call = (method, params = {}) => new Promise((resolve, reject) => { const id = ++seq; pending.set(id, { resolve, reject }); socket.send(JSON.stringify({ id, method, params })); });
    const evaluate = async expression => { const r = await call('Runtime.evaluate', { expression, awaitPromise: true, returnByValue: true }); if (r.exceptionDetails) throw Error(r.exceptionDetails.text); return r.result.value; };
    const source = readFileSync('public/js/biometric-reauth.js', 'utf8');
    for (const width of [390, 1366]) {
        await call('Emulation.setDeviceMetricsOverride', { width, height: 800, deviceScaleFactor: 1, mobile: width < 600 });
        await call('Page.navigate', { url: 'about:blank' });
        await delay(100);
        await evaluate(`document.head.innerHTML = '<meta name="viewport" content="width=device-width, initial-scale=1">'; document.body.innerHTML = '<main>Settings</main>'; window.fetch = async (_, opts) => ({ok: JSON.parse(opts.body).current_password === 'correct', json: async () => ({success: JSON.parse(opts.body).current_password === 'correct', message: 'Incorrect password'})}); const script = document.createElement('script'); script.dataset.verifyUrl = '/verify'; script.dataset.csrf = 'test'; script.textContent = ${JSON.stringify(source)}; document.body.appendChild(script); window.result = window.requestBiometricPassword('register a credential'); void 0`);
        const bounds = await evaluate(`(() => { const r = document.querySelector('dialog').getBoundingClientRect(); return {left:r.left,right:r.right,top:r.top,bottom:r.bottom}; })()`);
        assert.ok(bounds.left >= 0 && bounds.right <= width && bounds.top >= 0 && bounds.bottom <= 800, 'Dialog should fit viewport.');
        await evaluate(`document.querySelector('dialog [data-toggle]').click(); document.querySelector('dialog input').type === 'text' || (()=>{throw Error('toggle')})(); document.querySelector('dialog input').value='wrong'; document.querySelector('dialog form').requestSubmit(); void 0`);
        await delay(100);
        assert.equal(await evaluate(`!document.querySelector('dialog [data-error]').hidden`), true);
        await evaluate(`document.querySelector('dialog input').value='correct'; document.querySelector('dialog form').requestSubmit(); void 0`);
        assert.equal(await evaluate('window.result'), 'correct');
        await evaluate(`window.result = window.requestBiometricPassword('remove a credential'); document.querySelector('dialog [data-cancel]').click(); void 0`);
        assert.equal(await evaluate('window.result'), null);
    }
    console.log('Biometric re-auth dialog passed at mobile and desktop widths.');
} finally {
    socket?.close(); browser?.kill();
    await delay(300);
    try { rmSync(profile, { recursive: true, force: true, maxRetries: 5, retryDelay: 100 }); } catch {}
}
