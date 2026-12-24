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
    const evaluate = async expression => { const r = await call('Runtime.evaluate', { expression, awaitPromise: true, returnByValue: true }); if (r.exceptionDetails) throw Error(r.exceptionDetails.exception?.description || r.exceptionDetails.text); return r.result.value; };

    const reauthSource = readFileSync('public/js/biometric-reauth.js', 'utf8');
    const toggleSource = readFileSync('public/js/password-toggle.js', 'utf8');
    const adminSource = readFileSync('public/js/admin-frontend.js', 'utf8');
    const toggleCss = readFileSync('public/css/password-toggle.css', 'utf8');

    for (const width of [390, 1366]) {
        await call('Emulation.setDeviceMetricsOverride', { width, height: 800, deviceScaleFactor: 1, mobile: width < 600 });
        await call('Page.navigate', { url: 'about:blank' });
        await delay(100);
        await evaluate(`
            document.head.innerHTML = '<meta name="viewport" content="width=device-width, initial-scale=1">';
            const styleEl = document.createElement('style');
            styleEl.textContent = ${JSON.stringify(toggleCss)};
            document.head.appendChild(styleEl);
            document.body.innerHTML = '<main style="padding:16px"><form id="bareForm"><label>Settings Password<input type="password" id="barePwd" value="SecretPass!123" style="width:100%;padding:10px"></label></form><div style="position:relative"><input type="password" id="rolePwd" value="RolePass!1"><button type="button" class="ts-eye-btn" data-tf-toggle-pw="rolePwd" aria-label="Show password"><i class="bi bi-eye-slash"></i></button></div></main>';
            window.__grants = new Map();
            window.__expired = new Set();
            window.fetch = async (url, opts) => {
                const body = JSON.parse(opts.body);
                if (url === '/revoke') {
                    window.__grants.delete(body.scope);
                    return { ok: true, json: async () => ({ success: true }) };
                }
                const existing = window.__grants.get(body.scope);
                if (body.current_password === 'correct') {
                    const grant = { success: true, scope: body.scope, token: 'token-' + body.scope, expires_at: Math.floor(Date.now() / 1000) + 300 };
                    window.__grants.set(body.scope, grant);
                    window.__expired.delete(body.scope);
                    return { ok: true, json: async () => grant };
                }
                if (!body.current_password && existing) return { ok: true, json: async () => existing };
                if (!body.current_password && window.__expired.has(body.scope)) {
                    return { ok: false, status: 403, json: async () => ({ success: false, code: 'REAUTHORIZATION_EXPIRED', message: 'Your verification session has expired. Please verify your identity again.' }) };
                }
                if (body.current_password) {
                    return { ok: false, status: 422, json: async () => ({ success: false, code: 'REAUTHENTICATION_FAILED', message: 'The password you entered is incorrect. Please try again.' }) };
                }
                return { ok: false, status: 403, json: async () => ({ success: false, code: 'REAUTHENTICATION_REQUIRED', message: 'Confirm your account password to continue.' }) };
            };
            const toggleScript = document.createElement('script');
            toggleScript.textContent = ${JSON.stringify(toggleSource)};
            document.body.appendChild(toggleScript);

            const script = document.createElement('script');
            script.dataset.verifyUrl = '/verify';
            script.dataset.revokeUrl = '/revoke';
            script.dataset.csrf = 'test';
            script.textContent = ${JSON.stringify(reauthSource)};
            document.body.appendChild(script);
            void 0;
        `);
        await delay(50);

        // 1. Verify universal auto-enhancement on bare password field (#barePwd):
        //    eye-off when hidden -> click -> eye when revealed (value preserved) -> click -> eye-off when hidden.
        const bareCheck = await evaluate(`(() => {
            const input = document.getElementById('barePwd');
            const btn = document.querySelector('[data-toggle-password="barePwd"]');
            const inRect = input.getBoundingClientRect();
            const btnRect = btn.getBoundingClientRect();
            const hiddenInit = {
                type: input.type,
                val: input.value,
                label: btn.getAttribute('aria-label'),
                eyeOffVisible: !btn.querySelector('.eye-svg--hide').hasAttribute('hidden'),
                eyeOpenHidden: btn.querySelector('.eye-svg--show').hasAttribute('hidden'),
                insideRight: btnRect.right <= inRect.right + 1 && btnRect.left >= inRect.right - 48,
            };
            btn.click();
            const shown = {
                type: input.type,
                val: input.value,
                label: btn.getAttribute('aria-label'),
                eyeOpenVisible: !btn.querySelector('.eye-svg--show').hasAttribute('hidden'),
                eyeOffHidden: btn.querySelector('.eye-svg--hide').hasAttribute('hidden'),
            };
            btn.click();
            const hiddenAgain = {
                type: input.type,
                val: input.value,
                label: btn.getAttribute('aria-label'),
                eyeOffVisible: !btn.querySelector('.eye-svg--hide').hasAttribute('hidden'),
            };
            return { hiddenInit, shown, hiddenAgain };
        })()`);
        assert.deepEqual(bareCheck.hiddenInit, { type: 'password', val: 'SecretPass!123', label: 'Show password', eyeOffVisible: true, eyeOpenHidden: true, insideRight: true });
        assert.deepEqual(bareCheck.shown, { type: 'text', val: 'SecretPass!123', label: 'Hide password', eyeOpenVisible: true, eyeOffHidden: true });
        assert.deepEqual(bareCheck.hiddenAgain, { type: 'password', val: 'SecretPass!123', label: 'Show password', eyeOffVisible: true });

        // 1b. Verify form.reset() reverts a revealed password input to masked + eye-off,
        //     and role-specific custom toggles (data-tf-toggle-pw) are never duplicated or double-toggled.
        const extraCheck = await evaluate(`(() => {
            const input = document.getElementById('barePwd');
            const btn = document.querySelector('[data-toggle-password="barePwd"]');
            btn.click(); // reveal
            document.getElementById('bareForm').reset();
            const roleWrapCount = document.querySelectorAll('#rolePwd').length;
            const roleParentBtns = document.getElementById('rolePwd').parentElement.querySelectorAll('button').length;
            return {
                resetType: input.type,
                resetEyeOff: !btn.querySelector('.eye-svg--hide').hasAttribute('hidden'),
                roleWrapCount,
                roleParentBtns,
            };
        })()`);
        assert.deepEqual(extraCheck, { resetType: 'password', resetEyeOff: true, roleWrapCount: 1, roleParentBtns: 1 });

        // 2. Verify "Verify Your Identity" dialog geometry, inline right-side eye-off/eye icon, wrong password message, and retry persistence.
        await evaluate(`
            window.first = window.requestBiometricAuthorization('register your face', 'profile.face.start');
            window.second = window.requestBiometricAuthorization('register your face', 'profile.face.start');
            void 0;
        `);
        await delay(50);

        const dialogCheck = await evaluate(`(() => {
            const dlg = document.querySelector('dialog');
            const input = dlg.querySelector('input');
            const toggle = dlg.querySelector('[data-toggle]');
            const dRect = dlg.getBoundingClientRect();
            const iRect = input.getBoundingClientRect();
            const tRect = toggle.getBoundingClientRect();
            input.value = 'MySecret99!';
            const init = {
                fitsViewport: dRect.left >= 0 && dRect.right <= ${width} && dRect.top >= 0 && dRect.bottom <= 800,
                insideRight: tRect.right <= iRect.right + 1 && tRect.left >= iRect.right - 48,
                eyeOffVisible: !toggle.querySelector('.eye-svg--hide').hasAttribute('hidden'),
                eyeOpenHidden: toggle.querySelector('.eye-svg--show').hasAttribute('hidden'),
                label: toggle.getAttribute('aria-label'),
            };
            toggle.click();
            const revealed = {
                type: input.type,
                val: input.value,
                eyeOpenVisible: !toggle.querySelector('.eye-svg--show').hasAttribute('hidden'),
                eyeOffHidden: toggle.querySelector('.eye-svg--hide').hasAttribute('hidden'),
                label: toggle.getAttribute('aria-label'),
            };
            toggle.click();
            const maskedAgain = { type: input.type, val: input.value, label: toggle.getAttribute('aria-label') };
            return { init, revealed, maskedAgain };
        })()`);
        assert.deepEqual(dialogCheck.init, { fitsViewport: true, insideRight: true, eyeOffVisible: true, eyeOpenHidden: true, label: 'Show password' });
        assert.deepEqual(dialogCheck.revealed, { type: 'text', val: 'MySecret99!', eyeOpenVisible: true, eyeOffHidden: true, label: 'Hide password' });
        assert.deepEqual(dialogCheck.maskedAgain, { type: 'password', val: 'MySecret99!', label: 'Show password' });

        // Wrong password displays clear message without closing dialog.
        await evaluate(`document.querySelector('dialog input').value = 'wrong'; document.querySelector('dialog form').requestSubmit(); void 0;`);
        await delay(100);
        assert.equal(await evaluate(`document.querySelector('dialog [data-error]').textContent`), 'The password you entered is incorrect. Please try again.');

        // Correct password authorizes once and resolves pending callers.
        await evaluate(`document.querySelector('dialog input').value = 'correct'; document.querySelector('dialog form').requestSubmit(); void 0;`);
        assert.deepEqual(await evaluate(`Promise.all([window.first, window.second])`), ['token-profile.face.start', 'token-profile.face.start']);

        // Multiple consecutive Retake / Retry calls reuse the active grant WITHOUT reopening the dialog!
        for (let attempt = 1; attempt <= 3; attempt++) {
            const retried = await evaluate(`window.requestBiometricAuthorization('register your face', 'profile.face.start')`);
            assert.equal(retried, 'token-profile.face.start');
            assert.equal(await evaluate(`document.querySelectorAll('dialog').length`), 0, `Retry #${attempt} must not reopen Verify Your Identity.`);
        }

        // Expired authorization shows the expired notice inside the reopened dialog.
        await evaluate(`
            window.invalidateBiometricAuthorization('profile.face.start');
            window.__grants.delete('profile.face.start');
            window.__expired.add('profile.face.start');
            window.reauthAfterExpiry = window.requestBiometricAuthorization('register your face', 'profile.face.start');
            void 0;
        `);
        for (let i = 0; i < 20 && !(await evaluate(`!!document.querySelector('dialog [data-notice]')`)); i++) await delay(25);
        assert.equal(await evaluate(`document.querySelector('dialog [data-notice]').hidden`), false);
        assert.equal(await evaluate(`document.querySelector('dialog [data-notice]').textContent`), 'Your verification session has expired. Please verify your identity again.');
        await evaluate(`document.querySelector('dialog [data-cancel]').click(); void 0;`);
        assert.equal(await evaluate(`window.reauthAfterExpiry`), null);
    }
    // Admin forms with an "Are you sure?" pop-up ask once, then for the password, then submit once.
    await call('Page.navigate', { url: 'about:blank' });
    await delay(100);
    await evaluate(`
        document.body.innerHTML = '<form id="risky" data-af-confirm="Delete?" data-biometric-reauth="delete this" data-biometric-reauth-scope="admin.sensitive"><button>Delete</button></form>'
            + '<div class="af-modal-backdrop" id="afConfirmModal"><h3 id="afConfirmTitle"></h3><p id="afConfirmMessage"></p><button id="afConfirmCancelBtn"></button><button id="afConfirmAcceptBtn"></button></div>';
        window.fetch = async (url, opts) => JSON.parse(opts.body).current_password === 'correct'
            ? { ok: true, json: async () => ({ success: true, scope: 'admin.sensitive', token: 'admin-token', expires_at: Math.floor(Date.now() / 1000) + 300 }) }
            : { ok: false, status: 403, json: async () => ({ success: false, code: 'REAUTHENTICATION_REQUIRED' }) };
        for (const source of [${JSON.stringify(reauthSource)}, ${JSON.stringify(adminSource)}]) {
            const script = document.createElement('script');
            script.dataset.verifyUrl = '/verify';
            script.textContent = source;
            document.body.appendChild(script);
        }
        document.dispatchEvent(new Event('DOMContentLoaded'));
        window.asked = 0;
        window.sent = [];
        new MutationObserver(() => { if (document.getElementById('afConfirmMessage').textContent) window.asked++; })
            .observe(document.getElementById('afConfirmMessage'), { childList: true });
        window.addEventListener('submit', event => {
            if (event.target.id === 'risky' && !event.defaultPrevented) {
                event.preventDefault();
                window.sent.push(new FormData(event.target).get('_biometric_reauth_token'));
            }
        });
        document.querySelector('#risky button').click();
        void 0;
    `);
    await delay(50);
    assert.equal(await evaluate(`window.asked`), 1);
    assert.equal(await evaluate(`document.querySelectorAll('dialog').length`), 0, 'The password prompt waits for the pop-up.');
    await evaluate(`document.getElementById('afConfirmAcceptBtn').click(); void 0;`);
    for (let i = 0; i < 20 && !(await evaluate(`!!document.querySelector('dialog')`)); i++) await delay(25);
    assert.deepEqual(await evaluate(`window.sent`), []);
    await evaluate(`document.querySelector('dialog input').value = 'correct'; document.querySelector('dialog form').requestSubmit(); void 0;`);
    await delay(150);
    assert.equal(await evaluate(`window.asked`), 1, 'The pop-up must not appear a second time.');
    assert.deepEqual(await evaluate(`window.sent`), ['admin-token']);

    console.log('Biometric re-auth dialog & universal password visibility toggle passed at mobile (390px) and desktop (1366px).');
} finally {
    socket?.close(); browser?.kill();
    await delay(300);
    try { rmSync(profile, { recursive: true, force: true, maxRetries: 5, retryDelay: 100 }); } catch {}
}
