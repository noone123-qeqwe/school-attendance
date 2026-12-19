(function () {
    'use strict';
    const script = document.currentScript;
    const endpoint = script.dataset.verifyUrl;
    const csrf = document.querySelector('meta[name="csrf-token"]')?.content || script.dataset.csrf;
    let pending = null;

    window.requestBiometricPassword = function (action = 'manage biometric authentication') {
        if (pending) return Promise.resolve(null);
        pending = new Promise(resolve => {
            const dialog = document.createElement('dialog');
            dialog.className = 'pk-reauth-dialog';
            dialog.setAttribute('aria-labelledby', 'biometricReauthTitle');
            dialog.style.cssText = 'width:min(92vw,420px);border:1px solid var(--sf-border-strong,#514047);border-radius:18px;padding:0;background:var(--sf-surface-2,#21171b);color:var(--sf-text,#fff);box-shadow:0 24px 80px #0009';
            dialog.innerHTML = `<form style="padding:22px;display:grid;gap:14px">
                <div><h2 id="biometricReauthTitle" style="font-size:1.15rem;margin:0 0 6px">Verify Your Identity</h2><p data-description style="margin:0;font-size:.9rem;opacity:.8"></p></div>
                <label style="display:grid;gap:6px">Account password
                    <input type="password" autocomplete="current-password" maxlength="1024" required style="width:100%;box-sizing:border-box;font-size:16px;padding:11px;border:1px solid #79646d;border-radius:9px;background:#190f13;color:#fff">
                </label>
                <button type="button" data-toggle style="justify-self:start;background:transparent;border:0;color:inherit;cursor:pointer">Show password</button>
                <p data-error role="alert" hidden style="color:#fda4af;margin:0"></p>
                <div style="display:flex;justify-content:flex-end;gap:8px"><button type="button" data-cancel style="min-height:44px;padding:8px 14px;border-radius:9px;background:transparent;color:inherit;border:1px solid #79646d">Cancel</button>
                <button type="submit" style="min-height:44px;padding:8px 14px;border-radius:9px;background:#be123c;color:white;border:0">Continue</button></div>
            </form>`;
            dialog.querySelector('[data-description]').textContent = 'Enter your current account password to ' + action + '.';
            const form = dialog.querySelector('form');
            const input = form.querySelector('input');
            const submit = form.querySelector('[type=submit]');
            const error = form.querySelector('[data-error]');
            const controller = new AbortController();
            let result = null;
            const finish = () => { controller.abort(); input.value = ''; dialog.remove(); resolve(result); };
            const close = () => { if (dialog.close) dialog.close(); else finish(); };
            dialog.addEventListener('close', finish, { once: true });
            dialog.addEventListener('cancel', () => { result = null; });
            form.querySelector('[data-cancel]').onclick = close;
            form.querySelector('[data-toggle]').onclick = function () {
                input.type = input.type === 'password' ? 'text' : 'password';
                this.textContent = input.type === 'password' ? 'Show password' : 'Hide password';
            };
            form.onsubmit = async event => {
                event.preventDefault();
                if (submit.disabled || !form.reportValidity()) return;
                submit.disabled = true; error.hidden = true;
                try {
                    const response = await fetch(endpoint, { method: 'POST', credentials: 'same-origin', signal: controller.signal,
                        headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': csrf },
                        body: JSON.stringify({ current_password: input.value }) });
                    const data = await response.json().catch(() => ({}));
                    if (!response.ok || !data.success) throw new Error(data.message || 'Verification failed. Please try again.');
                    result = input.value; close();
                } catch (err) {
                    if (!controller.signal.aborted) { error.textContent = err.message || 'Verification failed.'; error.hidden = false; input.value = ''; input.focus(); }
                } finally { submit.disabled = false; }
            };
            document.body.appendChild(dialog);
            if (dialog.showModal) dialog.showModal(); else { dialog.setAttribute('open', ''); dialog.setAttribute('aria-modal', 'true'); }
            input.focus();
        });
        return pending.finally(() => { pending = null; });
    };
    document.addEventListener('submit', async event => {
        if (event.defaultPrevented) return;
        const form = event.target.closest('form[data-biometric-reauth]');
        if (!form || form.dataset.verified === '1') return;
        event.preventDefault();
        const password = await window.requestBiometricPassword(form.dataset.biometricReauth);
        if (!password) return;
        let field = form.querySelector('[name=current_password]');
        if (!field) { field = document.createElement('input'); field.type = 'hidden'; field.name = 'current_password'; form.appendChild(field); }
        field.value = password; form.dataset.verified = '1';
        form.requestSubmit();
    });
})();
