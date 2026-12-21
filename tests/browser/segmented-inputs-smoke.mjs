import { spawn } from 'node:child_process';
import { once } from 'node:events';
import { createServer } from 'node:http';
import { existsSync, mkdtempSync, readFileSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { dirname, join, resolve } from 'node:path';
import assert from 'node:assert/strict';

const chrome = [process.env.CHROME_PATH, 'C:/Program Files/Google/Chrome/Application/chrome.exe',
    'C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe', '/usr/bin/chromium',
    '/usr/bin/google-chrome'].find(path => path && existsSync(path));
if (!chrome) throw new Error('Set CHROME_PATH to a Chromium executable.');

const script = readFileSync('public/js/segmented-inputs.js', 'utf8');
const partial = readFileSync('resources/views/partials/pwa-body.blade.php', 'utf8');
assert.match(partial, /js\/segmented-inputs\.js/);

const groups = [
    ['attendance', 'sf-otp-row', 'sf-otp-box'],
    ['admin-login', 'af-otp-inputs', 'af-otp-digit'],
    ['recovery', 'otp-inputs', 'otp-digit'],
    ['registration', 'otp-container', 'otp-box'],
    ['account-email', 'account-otp-grid', 'email-otp-digit account-otp-input'],
    ['account-password', 'account-otp-grid', 'otp-digit-s account-otp-input'],
    ['teacher-email', 'ts-otp-grid', 'email-otp-digit ts-otp-input'],
    ['teacher-password', 'ts-otp-grid', 'otp-digit-s ts-otp-input'],
    ['parent', 'pf-otp-row', 'pf-otp-box'],
    ['admin-password', 'adm-otp-grid', 'adm-otp-digit'],
    ['admin-email', 'adm-otp-grid', 'adm-email-otp-digit'],
];
const groupMarkup = groups.map(([id, group, inputClass]) => `<div class="${group}" data-group="${id}">${Array.from({ length: 6 }, (_, i) =>
    `<input type="text" class="${inputClass}" maxlength="1" inputmode="numeric" aria-label="${id} digit ${i + 1}">`).join('')}</div>`).join('');
const html = `<!doctype html><meta name="viewport" content="width=device-width, initial-scale=1"><main>${groupMarkup}
<input id="plainText" type="text" value="abcdef"><input id="password" type="password" value="abcdef">
<input id="search" type="search" value="abcdef"><textarea id="notes">abcdef</textarea><button id="unrelated">Unrelated control</button></main>
<script src="/segmented.js"></script><script>
document.querySelectorAll('[data-group]').forEach(group => group.addEventListener('input', () => {
    group.dataset.value = Array.from(group.querySelectorAll('input'), input => input.value).join('');
}));
</script>`;

const server = createServer((req, res) => {
    if (req.url === '/segmented.js') { res.writeHead(200, { 'Content-Type': 'text/javascript' }); res.end(script); return; }
    res.writeHead(200, { 'Content-Type': 'text/html' }); res.end(html);
});
const profile = mkdtempSync(join(tmpdir(), 'attendance-segmented-inputs-'));
const wait = ms => new Promise(resolve => setTimeout(resolve, ms));
async function waitFor(read) {
    for (let attempt = 0; attempt < 100; attempt++) {
        try { const value = await read(); if (value) return value; } catch {}
        await wait(100);
    }
    throw new Error('Timed out waiting for the browser test page.');
}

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

    let sequence = 0;
    const pending = new Map();
    socket.onmessage = event => {
        const message = JSON.parse(event.data);
        if (!pending.has(message.id)) return;
        const handler = pending.get(message.id);
        pending.delete(message.id);
        message.error ? handler.reject(new Error(message.error.message)) : handler.resolve(message.result);
    };
    const command = (method, params = {}) => new Promise((resolve, reject) => {
        const id = ++sequence;
        pending.set(id, { resolve, reject });
        socket.send(JSON.stringify({ id, method, params }));
    });
    const evaluate = async expression => {
        const result = await command('Runtime.evaluate', { expression, returnByValue: true });
        if (result.exceptionDetails) throw new Error(result.exceptionDetails.text);
        return result.result.value;
    };
    const key = async (name, autoRepeat = false) => command('Input.dispatchKeyEvent', {
        type: 'keyDown', key: name, code: name,
        windowsVirtualKeyCode: name === 'Backspace' ? 8 : 46,
        autoRepeat,
    });
    const release = async name => command('Input.dispatchKeyEvent', {
        type: 'keyUp', key: name, code: name, windowsVirtualKeyCode: name === 'Backspace' ? 8 : 46,
    });

    await command('Emulation.setDeviceMetricsOverride', { width: 1366, height: 768, deviceScaleFactor: 1, mobile: false });
    await command('Page.navigate', { url: `http://127.0.0.1:${server.address().port}/` });
    await waitFor(() => evaluate("document.readyState === 'complete' && document.querySelectorAll('[data-group]').length === 11"));

    await evaluate("plainText.focus(); plainText.setSelectionRange(6,6)");
    await key('Backspace');
    assert.equal(await evaluate('plainText.value'), 'abcde', 'One press deletes exactly one character.');

    await evaluate("plainText.value='abcdef'; plainText.focus(); plainText.setSelectionRange(6,6)");
    await key('Backspace');
    await key('Backspace', true);
    await key('Backspace', true);
    await release('Backspace');
    assert.equal(await evaluate('plainText.value'), 'abc', 'Repeated desktop Backspace events keep deleting.');
    await wait(120);
    assert.equal(await evaluate('plainText.value'), 'abc', 'Deletion stops after Backspace is released.');

    await evaluate("plainText.value='abcdef'; plainText.focus(); plainText.setSelectionRange(0,0)");
    await key('Delete');
    await key('Delete', true);
    await key('Delete', true);
    await release('Delete');
    assert.equal(await evaluate('plainText.value'), 'def', 'Repeated desktop Delete events remove characters after the cursor.');
    await wait(120);
    assert.equal(await evaluate('plainText.value'), 'def', 'Forward deletion stops after Delete is released.');

    await evaluate("plainText.value='abcdef'; plainText.focus(); plainText.setSelectionRange(3,3)");
    await key('Backspace'); await release('Backspace');
    assert.equal(await evaluate('plainText.value'), 'abdef', 'Backspace preserves text after the cursor.');
    await evaluate('plainText.setSelectionRange(2,2)');
    await key('Delete'); await release('Delete');
    assert.equal(await evaluate('plainText.value'), 'abef', 'Delete removes the character after the cursor.');

    await evaluate("plainText.value='abcdef'; plainText.focus(); plainText.setSelectionRange(1,4)");
    await key('Backspace'); await release('Backspace');
    assert.equal(await evaluate('plainText.value'), 'aef', 'A selected range is deleted once.');

    for (const id of ['password', 'search', 'notes']) {
        await evaluate(`document.getElementById('${id}').focus(); document.getElementById('${id}').setSelectionRange(6,6)`);
        await key('Backspace'); await key('Backspace', true); await release('Backspace');
        assert.equal(await evaluate(`document.getElementById('${id}').value`), 'abcd', `${id} uses native held-key deletion.`);
    }

    await evaluate("Array.from(document.querySelectorAll('[data-group=attendance] input'), (input, i) => input.value=String(i+1)); document.querySelector('[data-group=attendance] input:last-child').focus()");
    for (let i = 0; i < 6; i++) await key('Backspace', i > 0);
    await release('Backspace');
    assert.deepEqual(await evaluate("Array.from(document.querySelectorAll('[data-group=attendance] input'), input => input.value)"), ['', '', '', '', '', ''], 'Held Backspace travels across the six PIN boxes.');
    assert.equal(await evaluate("document.querySelector('[data-group=attendance]').dataset.value"), '', 'Segment edits notify listeners that sync the backing value.');
    assert.equal(await evaluate("document.activeElement.closest('[data-group]')?.dataset.group"), 'attendance', 'Deleting between segments keeps focus in the PIN field.');

    await evaluate("Array.from(document.querySelectorAll('[data-group=attendance] input'), (input, i) => input.value=i<5?String(i+1):''); const original=document.querySelector('[data-group=attendance] input:last-child'); original.focus(); window.originalEmptyPinBox=original");
    await key('Backspace');
    await evaluate("window.originalEmptyPinBox.dispatchEvent(new InputEvent('beforeinput',{inputType:'deleteContentBackward',bubbles:true,cancelable:true}))");
    assert.deepEqual(await evaluate("Array.from(document.querySelectorAll('[data-group=attendance] input'), input => input.value)"), ['1','2','3','4','',''], 'A keydown followed by beforeinput removes only one adjacent digit.');

    await evaluate("Array.from(document.querySelectorAll('[data-group=attendance] input'), (input, i) => input.value=i<5?String(i+1):''); document.querySelector('[data-group=attendance] input:last-child').focus()");
    await key('Backspace');
    await evaluate("document.activeElement.dispatchEvent(new InputEvent('beforeinput',{inputType:'deleteContentBackward',bubbles:true,cancelable:true}))");
    assert.deepEqual(await evaluate("Array.from(document.querySelectorAll('[data-group=attendance] input'), input => input.value)"), ['1','2','3','4','',''], 'A beforeinput retargeted after focus moves does not delete twice.');

    await evaluate("document.querySelector('[data-group=admin-email] input:nth-child(2)').value='2'; document.querySelector('[data-group=admin-email] input:first-child').focus()");
    await key('Delete'); await release('Delete');
    assert.deepEqual(await evaluate("Array.from(document.querySelectorAll('[data-group=admin-email] input'), input => input.value)"), ['', '', '', '', '', ''], 'Delete moves forward through a segmented code.');

    await evaluate("Array.from(document.querySelectorAll('[data-group=attendance] input'), (input, i) => input.value=String(i+1)); const firstPinBox=document.querySelector('[data-group=attendance] input:first-child'); firstPinBox.focus(); firstPinBox.setSelectionRange(0,0)");
    for (let i = 0; i < 6; i++) await key('Delete', i > 0);
    await release('Delete');
    assert.deepEqual(await evaluate("Array.from(document.querySelectorAll('[data-group=attendance] input'), input => input.value)"), ['', '', '', '', '', ''], 'Held Delete travels forward across the six PIN boxes.');

    await command('Emulation.setDeviceMetricsOverride', { width: 390, height: 844, deviceScaleFactor: 1, mobile: true });
    await command('Emulation.setUserAgentOverride', { userAgent: 'Mozilla/5.0 (Linux; Android 16) AppleWebKit/537.36 Chrome/140.0.0.0 Mobile Safari/537.36' });
    await wait(120);
    await evaluate("Array.from(document.querySelectorAll('[data-group=attendance] input'), (input, i) => input.value=i<5?String(i+1):''); document.querySelector('[data-group=attendance] input:last-child').focus()");
    for (let i = 0; i < 5; i++) {
        await evaluate("document.activeElement.dispatchEvent(new InputEvent('beforeinput',{inputType:'deleteContentBackward',bubbles:true,cancelable:true}))");
    }
    assert.deepEqual(await evaluate("Array.from(document.querySelectorAll('[data-group=attendance] input'), input => input.value)"), ['', '', '', '', '', ''], 'Mobile virtual-keyboard deletion events move backward across the PIN.');

    await evaluate("document.querySelector('[data-group=recovery] input:last-child').focus(); window.unrelatedKeyPrevented=false; unrelated.addEventListener('keydown', e=>window.unrelatedKeyPrevented=e.defaultPrevented); unrelated.focus(); unrelated.dispatchEvent(new KeyboardEvent('keydown',{key:'Backspace',bubbles:true,cancelable:true}))");
    assert.equal(await evaluate('window.unrelatedKeyPrevented'), false, 'A non-input control is unaffected.');

    console.log('Segmented input deletion passed in desktop Chrome and mobile-emulated Chrome. Eleven OTP/PIN patterns, held keys, cursor editing, selected text, password, search, textarea, forward Delete, and mobile beforeinput were checked.');
} finally {
    socket?.close();
    if (browser && browser.exitCode === null) { browser.kill(); await once(browser, 'exit').catch(() => {}); }
    server.close();
    if (dirname(resolve(profile)) === resolve(tmpdir()) && profile.includes('attendance-segmented-inputs-')) {
        rmSync(profile, { recursive: true, force: true, maxRetries: 5, retryDelay: 100 });
    }
}
