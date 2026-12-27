(function () {
    'use strict';

    const root = document.querySelector('[data-teacher-settings]');
    if (!root) return;

    const config = window.__TEACHER_SETTINGS_CONFIG__ || {};
    const pages = {
        profile: ['Settings', 'Manage your faculty profile, account security, and notification preferences.', 'profile'],
        credentials: ['Email, phone & password', 'Keep your contact and sign-in details up to date. Changing your email or password needs a code.', 'credentials'],
        'change-email': ['Change email address', 'Verify a new Gmail address before it becomes your account email.', 'account-email'],
        'change-password': ['Change password', 'Confirm your email with a one-time code and choose a strong new password.', 'account-password'],
        biometrics: ['Fingerprint & face registration', 'Use fingerprint or face recognition supported by your device. Your biometric data stays on the device.', 'biometrics'],
        recovery: ['Recovery codes', 'Save one-time offline backup codes in case you lose access to your account.', 'recovery'],
        preferences: ['Notification preferences', 'Control how faculty alerts reach you across email and the portal.', 'preferences'],
    };
    const aliases = {
        security: 'credentials',
        passkeys: 'biometrics',
        fingerprint: 'biometrics',
        notifications: 'preferences',
    };

    const heading = document.getElementById('teacherSettingsPageTitle');
    const description = document.getElementById('teacherSettingsPageDescription');
    const backBtn = root.querySelector('[data-account-back]');
    const returnKey = 'teacher_settings_return_' + (root.dataset.teacherSettings || 'current');
    let started = false;
    const resendTimers = new Map();

    function placeAccountEditForms() {
        const sources = [
            ['email', 'teacherAccountEmailSlot'],
            ['password', 'teacherAccountPasswordSlot'],
        ];
        let moved = 0;
        sources.forEach(([name, slotId]) => {
            const source = root.querySelector('[data-account-edit-source="' + name + '"]');
            const slot = document.getElementById(slotId);
            if (source && slot) {
                slot.appendChild(source);
                moved++;
            }
        });

        if (moved === sources.length) {
            const formGrid = document.getElementById('teacherCredentialFormGrid');
            const shortcuts = document.getElementById('teacherCredentialShortcuts');
            if (formGrid) formGrid.hidden = true;
            if (shortcuts) shortcuts.hidden = false;
            root.dataset.accountFormsReady = 'true';
        }
    }

    function resolveActiveNavKey(page) {
        if (page === 'change-email' || page === 'change-password') return 'credentials';
        return page;
    }

    function rememberReturnView() {
        try {
            sessionStorage.setItem(returnKey, root.dataset.settingsView || 'profile');
        } catch (e) {}
    }

    function setEditStatus(id, message, tone) {
        const region = document.getElementById(id);
        if (!region) return false;
        region.textContent = message || '';
        region.dataset.tone = tone || 'info';
        region.hidden = !message;
        return true;
    }

    function announceEditStatus(id, message, tone) {
        if (!setEditStatus(id, message, tone) && message) {
            if (typeof window.showToast === 'function') {
                window.showToast(message, tone === 'error' ? 'error' : 'info');
            }
        }
    }

    function copyTextSafe(text) {
        if (navigator.clipboard && typeof navigator.clipboard.writeText === 'function') {
            return navigator.clipboard.writeText(text).catch(() => fallbackCopyText(text));
        }
        return fallbackCopyText(text);
    }

    function fallbackCopyText(text) {
        return new Promise((resolve, reject) => {
            try {
                const ta = document.createElement('textarea');
                ta.value = text;
                ta.setAttribute('readonly', '');
                ta.style.cssText = 'position:fixed;opacity:0;left:-9999px;';
                document.body.appendChild(ta);
                ta.select();
                const ok = document.execCommand('copy');
                document.body.removeChild(ta);
                if (ok) resolve();
                else reject(new Error('Clipboard unavailable'));
            } catch (err) {
                reject(err);
            }
        });
    }

    function setEditProgress(id, step) {
        const progress = document.getElementById(id);
        if (!progress) return;
        progress.querySelectorAll('[data-account-step]').forEach((item) => {
            const num = Number(item.dataset.accountStep);
            if (num === step) item.setAttribute('aria-current', 'step');
            else item.removeAttribute('aria-current');
            const isComplete = num < step;
            item.classList.toggle('is-complete', isComplete);
            const badge = item.querySelector('.ts-step-number');
            if (badge) {
                badge.innerHTML = isComplete ? '<i class="bi bi-check-lg" aria-hidden="true"></i>' : String(num);
            }
        });
    }

    function setButtonBusy(button, busy, busyLabel) {
        if (!button) return;
        if (!button.dataset.idleHtml) button.dataset.idleHtml = button.innerHTML;
        button.disabled = busy;
        button.setAttribute('aria-busy', busy ? 'true' : 'false');
        button.innerHTML = busy
            ? '<span class="spinner-border spinner-border-sm me-2" aria-hidden="true"></span>' + busyLabel
            : button.dataset.idleHtml;
    }

    function startResendCooldown(button, seconds) {
        if (!button) return;
        const existing = resendTimers.get(button);
        if (existing) clearInterval(existing);
        let remaining = Math.max(0, Number(seconds) || 0);
        if (remaining <= 0) {
            button.disabled = false;
            button.textContent = 'Resend code';
            return;
        }
        button.disabled = true;
        button.textContent = 'Resend in ' + remaining + 's';
        const timer = setInterval(() => {
            remaining -= 1;
            if (remaining <= 0) {
                clearInterval(timer);
                resendTimers.delete(button);
                button.disabled = false;
                button.textContent = 'Resend code';
            } else {
                button.textContent = 'Resend in ' + remaining + 's';
            }
        }, 1000);
        resendTimers.set(button, timer);
    }

    function clearResendCooldown(button) {
        if (!button) return;
        const existing = resendTimers.get(button);
        if (existing) {
            clearInterval(existing);
            resendTimers.delete(button);
        }
        button.disabled = false;
        button.textContent = 'Resend code';
    }

    function navigate(requested, options) {
        const opts = options || {};
        let page = aliases[requested] || requested;
        if (!pages[page]) page = 'profile';
        if (opts.fromHistory && started && root.dataset.settingsView === page) return page;

        root.dataset.settingsView = page;

        const activeNavKey = resolveActiveNavKey(page);
        document.querySelectorAll('[data-settings-page]').forEach((btn) => {
            const isMatch = btn.dataset.settingsPage === activeNavKey;
            btn.classList.toggle('active', isMatch);
            if (isMatch) btn.setAttribute('aria-current', 'page');
            else btn.removeAttribute('aria-current');
        });

        root.querySelectorAll('.spanel').forEach((panel) => {
            panel.classList.toggle('active', panel.id === 'tab-' + pages[page][2]);
        });

        if (backBtn) {
            backBtn.hidden = !page.startsWith('change-');
        }

        if (heading) heading.textContent = pages[page][0];
        if (description) description.textContent = pages[page][1];

        if (page === 'biometrics' && typeof window.loadDevices === 'function') {
            window.loadDevices();
        }

        const activePill = root.querySelector('.settings-mobile-pill.active');
        if (activePill && typeof activePill.scrollIntoView === 'function') {
            try {
                activePill.scrollIntoView({ behavior: 'smooth', inline: 'center', block: 'nearest' });
            } catch (e) {}
        }

        const targetHash = '#tab-' + page;
        if (opts.push && window.location.hash !== targetHash) {
            history.pushState(null, '', targetHash);
        } else if (!opts.fromHistory && started && window.location.hash !== targetHash) {
            history.replaceState(null, '', targetHash);
        }

        if (opts.focus && heading) {
            heading.focus({ preventScroll: true });
            const mainHost = document.getElementById('mainContent');
            if (mainHost && window.matchMedia('(max-width: 767.98px)').matches) {
                mainHost.scrollTo({ top: 0, behavior: 'instant' });
            } else {
                window.scrollTo({ top: 0, behavior: 'instant' });
            }
        }

        started = true;
        return page;
    }

    function syncOtpFilledStates(inputs) {
        inputs.forEach((el) => {
            el.classList.toggle('is-filled', Boolean(el.value));
        });
    }

    function wireOtpDigits(inputs) {
        inputs.forEach((input, index) => {
            input.addEventListener('input', (event) => {
                const digits = event.target.value.replace(/\D/g, '').slice(0, inputs.length);
                if (digits.length > 1) {
                    digits.split('').forEach((digit, offset) => {
                        if (inputs[index + offset]) inputs[index + offset].value = digit;
                    });
                } else {
                    event.target.value = digits;
                }
                syncOtpFilledStates(inputs);
                const next = Array.from(inputs).slice(index + 1).find((f) => !f.value)
                    || Array.from(inputs).find((f) => !f.value);
                (next || inputs[inputs.length - 1])?.focus();
            });

            input.addEventListener('keydown', (event) => {
                if (event.key === 'Backspace' && !input.value && index > 0) inputs[index - 1].focus();
                if (event.key === 'ArrowLeft' && index > 0) inputs[index - 1].focus();
                if (event.key === 'ArrowRight' && index < inputs.length - 1) inputs[index + 1].focus();
            });

            input.addEventListener('paste', (event) => {
                const pasted = (event.clipboardData || window.clipboardData).getData('text').replace(/\D/g, '').slice(0, inputs.length);
                if (!pasted) return;
                pasted.split('').forEach((digit, offset) => {
                    if (inputs[offset]) inputs[offset].value = digit;
                });
                syncOtpFilledStates(inputs);
                event.preventDefault();
                (inputs[Math.min(pasted.length, inputs.length) - 1] || inputs[0])?.focus();
            });
        });
    }

    async function parseJsonResponse(response) {
        let data = {};
        try {
            data = await response.json();
        } catch (e) {}
        if (!response.ok || data.success === false) {
            const err = new Error(data.message || 'We could not send the code. Please try again in a moment.');
            err.cooldown = data.cooldown || 0;
            err.status = response.status;
            throw err;
        }
        return data;
    }

    function initPasswordLiveChecklist() {
        const pw1 = document.getElementById('tpw1');
        const pw2 = document.getElementById('tpw2');
        const checklist = document.getElementById('teacherPwChecklist');
        const strength = document.getElementById('teacherPwStrength');
        const matchHint = document.getElementById('teacherPwMatchHint');
        if (!pw1) return;

        const updateStrength = () => {
            const val = pw1.value || '';
            const checks = {
                len: val.length >= 12,
                case: /[a-z]/.test(val) && /[A-Z]/.test(val),
                num: /\d/.test(val),
                sym: /[^A-Za-z0-9]/.test(val),
            };
            const score = Object.values(checks).filter(Boolean).length;

            if (checklist) {
                Object.entries(checks).forEach(([rule, met]) => {
                    const li = checklist.querySelector('[data-pw-rule="' + rule + '"]');
                    if (!li) return;
                    li.classList.toggle('is-met', met);
                    const icon = li.querySelector('i');
                    if (icon) icon.className = met ? 'bi bi-check-circle-fill' : 'bi bi-circle';
                });
            }

            if (strength) {
                strength.dataset.score = String(val.length ? score : 0);
            }

            updateMatch();
        };

        const updateMatch = () => {
            if (!matchHint || !pw2) return;
            const v1 = pw1.value || '';
            const v2 = pw2.value || '';
            if (!v2) {
                matchHint.hidden = true;
                matchHint.textContent = '';
                matchHint.removeAttribute('data-tone');
                return;
            }
            const matches = v1 === v2;
            matchHint.hidden = false;
            matchHint.dataset.tone = matches ? 'success' : 'error';
            matchHint.textContent = matches ? 'Passwords match.' : 'Passwords do not match yet.';
        };

        pw1.addEventListener('input', updateStrength);
        pw2?.addEventListener('input', updateMatch);
    }

    function initOtpAndCredentials() {
        const emailDigits = document.querySelectorAll('.email-otp-digit');
        const passwordDigits = document.querySelectorAll('.otp-digit-s');
        wireOtpDigits(emailDigits);
        wireOtpDigits(passwordDigits);
        initPasswordLiveChecklist();

        const sendEmailBtn = document.getElementById('sendEmailOtpBtn');
        const resendEmailBtn = document.getElementById('resendEmailOtpBtn');
        const verifyEmailBtn = document.getElementById('verifyEmailOtpBtn');
        const cancelEmailBtn = document.getElementById('cancelEmailOtpBtn');
        const sendPasswordBtn = document.getElementById('sendPasswordOtpBtn');
        const resendPasswordBtn = document.getElementById('resendPasswordOtpBtn');
        const verifyPasswordBtn = document.getElementById('verifyPasswordOtpBtn');
        const cancelPasswordBtn = document.getElementById('cancelPasswordOtpBtn');

        async function dispatchEmailOtp(targetEmail, triggerBtn, isResend) {
            setEditStatus('emailFormStatus', '', 'info');
            if (!isResend) {
                setButtonBusy(triggerBtn, true, 'Sending code\u2026');
            } else if (triggerBtn) {
                triggerBtn.disabled = true;
                triggerBtn.textContent = 'Sending\u2026';
            }

            try {
                const response = await fetch(config.routes?.otpEmailSend || '', {
                    method: 'POST',
                    headers: {
                        'X-CSRF-TOKEN': config.csrfToken || '',
                        'Content-Type': 'application/json',
                        'Accept': 'application/json',
                    },
                    body: JSON.stringify({ new_email: targetEmail }),
                });
                const data = await parseJsonResponse(response);
                document.getElementById('emailStep1').style.display = 'none';
                document.getElementById('emailStep2').style.display = 'block';
                setEditProgress('emailEditProgress', 2);
                if (!isResend) setButtonBusy(triggerBtn, false);
                startResendCooldown(resendEmailBtn, data.cooldown || 60);
                announceEditStatus('emailFormStatus', isResend ? 'A fresh verification code was sent.' : 'Code sent. Enter it below to verify the new address.', 'success');

                const dest = document.getElementById('emailSentDestination');
                if (dest) dest.textContent = data.target_email || targetEmail;
                const confirmInput = document.getElementById('confirmNewEmailInput');
                if (confirmInput) confirmInput.value = targetEmail;

                if (data.dev_otp) {
                    const codeStr = String(data.dev_otp).trim();
                    emailDigits.forEach((d, idx) => { d.value = codeStr[idx] || ''; });
                    syncOtpFilledStates(emailDigits);
                    const hidden = document.getElementById('emailOtpHidden');
                    if (hidden) hidden.value = codeStr;
                }
                emailDigits[0]?.focus();
            } catch (err) {
                if (!isResend) setButtonBusy(triggerBtn, false);
                else if (err.cooldown > 0) startResendCooldown(resendEmailBtn, err.cooldown);
                else if (triggerBtn) {
                    triggerBtn.disabled = false;
                    triggerBtn.textContent = 'Resend code';
                }
                announceEditStatus('emailFormStatus', err.message || 'We could not send the code.', 'error');
            }
        }

        if (sendEmailBtn) {
            sendEmailBtn.addEventListener('click', () => {
                const newEmailInput = document.getElementById('inputNewEmail');
                const newEmail = newEmailInput ? newEmailInput.value.trim() : '';
                if (!newEmailInput || !newEmailInput.reportValidity()) return;
                if (sendEmailBtn.disabled) return;
                dispatchEmailOtp(newEmail, sendEmailBtn, false);
            });
        }

        if (resendEmailBtn) {
            resendEmailBtn.addEventListener('click', () => {
                const confirmInput = document.getElementById('confirmNewEmailInput');
                const inputNew = document.getElementById('inputNewEmail');
                const targetEmail = (confirmInput?.value || inputNew?.value || '').trim();
                if (!targetEmail || resendEmailBtn.disabled) return;
                dispatchEmailOtp(targetEmail, resendEmailBtn, true);
            });
        }

        if (verifyEmailBtn) {
            verifyEmailBtn.addEventListener('click', () => {
                const otp = Array.from(emailDigits).map((d) => d.value).join('');
                const missing = Array.from(emailDigits).find((d) => !d.value);
                if (!/^\d{6}$/.test(otp)) {
                    announceEditStatus('emailFormStatus', 'Enter all 6 digits from the email code.', 'error');
                    (missing || emailDigits[0])?.focus();
                    return;
                }
                const form = verifyEmailBtn.closest('form');
                if (!form || !form.reportValidity()) return;
                document.getElementById('emailOtpHidden').value = otp;
                setEditStatus('emailFormStatus', '', 'info');
                rememberReturnView();
                setButtonBusy(verifyEmailBtn, true, 'Updating email\u2026');
                if (form.requestSubmit) form.requestSubmit();
                else form.submit();
            });
        }

        if (cancelEmailBtn) {
            cancelEmailBtn.addEventListener('click', () => {
                document.getElementById('emailStep1').style.display = 'block';
                document.getElementById('emailStep2').style.display = 'none';
                emailDigits.forEach((d) => { d.value = ''; });
                syncOtpFilledStates(emailDigits);
                const hidden = document.getElementById('emailOtpHidden');
                if (hidden) hidden.value = '';
                clearResendCooldown(resendEmailBtn);
                setEditProgress('emailEditProgress', 1);
                setEditStatus('emailFormStatus', '', 'info');
                document.getElementById('inputNewEmail')?.focus();
            });
        }

        async function dispatchPasswordOtp(triggerBtn, isResend) {
            setEditStatus('passwordFormStatus', '', 'info');
            if (!isResend) {
                setButtonBusy(triggerBtn, true, 'Sending code\u2026');
            } else if (triggerBtn) {
                triggerBtn.disabled = true;
                triggerBtn.textContent = 'Sending\u2026';
            }

            try {
                const response = await fetch(config.routes?.otpChangeSend || '', {
                    method: 'POST',
                    headers: {
                        'X-CSRF-TOKEN': config.csrfToken || '',
                        'Content-Type': 'application/json',
                        'Accept': 'application/json',
                    },
                });
                const data = await parseJsonResponse(response);
                document.getElementById('otpStep1').style.display = 'none';
                document.getElementById('otpStep2').style.display = 'block';
                setEditProgress('passwordEditProgress', 2);
                if (!isResend) setButtonBusy(triggerBtn, false);
                startResendCooldown(resendPasswordBtn, data.cooldown || 60);
                announceEditStatus('passwordFormStatus', isResend ? 'A fresh verification code was sent.' : 'Code sent. Enter it below to continue.', 'success');

                if (data.dev_otp) {
                    const codeStr = String(data.dev_otp).trim();
                    passwordDigits.forEach((d, idx) => { d.value = codeStr[idx] || ''; });
                    syncOtpFilledStates(passwordDigits);
                    const hidden = document.getElementById('settingsOtpHidden');
                    if (hidden) hidden.value = codeStr;
                }
                passwordDigits[0]?.focus();
            } catch (err) {
                if (!isResend) setButtonBusy(triggerBtn, false);
                else if (err.cooldown > 0) startResendCooldown(resendPasswordBtn, err.cooldown);
                else if (triggerBtn) {
                    triggerBtn.disabled = false;
                    triggerBtn.textContent = 'Resend code';
                }
                announceEditStatus('passwordFormStatus', err.message || 'We could not send the code.', 'error');
            }
        }

        if (sendPasswordBtn) {
            sendPasswordBtn.addEventListener('click', () => {
                if (sendPasswordBtn.disabled) return;
                dispatchPasswordOtp(sendPasswordBtn, false);
            });
        }

        if (resendPasswordBtn) {
            resendPasswordBtn.addEventListener('click', () => {
                if (resendPasswordBtn.disabled) return;
                dispatchPasswordOtp(resendPasswordBtn, true);
            });
        }

        if (verifyPasswordBtn) {
            verifyPasswordBtn.addEventListener('click', () => {
                const otp = Array.from(passwordDigits).map((d) => d.value).join('');
                const missing = Array.from(passwordDigits).find((d) => !d.value);
                if (!/^\d{6}$/.test(otp)) {
                    announceEditStatus('passwordFormStatus', 'Enter all 6 digits from the email code.', 'error');
                    (missing || passwordDigits[0])?.focus();
                    return;
                }
                const pw = document.getElementById('tpw1');
                const conf = document.getElementById('tpw2');
                const val = pw?.value || '';
                if (val.length < 12 || !/[a-z]/.test(val) || !/[A-Z]/.test(val) || !/\d/.test(val) || !/[^A-Za-z0-9]/.test(val)) {
                    announceEditStatus('passwordFormStatus', 'Use at least 12 characters with uppercase and lowercase letters, a number, and a symbol.', 'error');
                    pw?.focus();
                    return;
                }
                if (val !== (conf?.value || '')) {
                    announceEditStatus('passwordFormStatus', 'The passwords do not match yet. Check the confirmation field.', 'error');
                    conf?.focus();
                    return;
                }
                const form = verifyPasswordBtn.closest('form');
                if (!form || !form.reportValidity()) return;
                document.getElementById('settingsOtpHidden').value = otp;
                setEditStatus('passwordFormStatus', '', 'info');
                rememberReturnView();
                setButtonBusy(verifyPasswordBtn, true, 'Updating password\u2026');
                if (form.requestSubmit) form.requestSubmit();
                else form.submit();
            });
        }

        if (cancelPasswordBtn) {
            cancelPasswordBtn.addEventListener('click', () => {
                document.getElementById('otpStep1').style.display = 'block';
                document.getElementById('otpStep2').style.display = 'none';
                passwordDigits.forEach((d) => { d.value = ''; });
                syncOtpFilledStates(passwordDigits);
                const hidden = document.getElementById('settingsOtpHidden');
                if (hidden) hidden.value = '';
                const pw1 = document.getElementById('tpw1');
                const pw2 = document.getElementById('tpw2');
                if (pw1) {
                    pw1.value = '';
                    pw1.dispatchEvent(new Event('input'));
                }
                if (pw2) {
                    pw2.value = '';
                    pw2.dispatchEvent(new Event('input'));
                }
                clearResendCooldown(resendPasswordBtn);
                setEditProgress('passwordEditProgress', 1);
                setEditStatus('passwordFormStatus', '', 'info');
                document.getElementById('sendPasswordOtpBtn')?.focus();
            });
        }

        // Password visibility toggles are handled globally by public/js/password-toggle.js
        // (supports pointerdown mobile keyboard safety, click, keyboard, and selection preservation).
    }

    function escapeHtml(str) {
        return String(str || '').replace(/[&<>"']/g, (ch) => ({
            '&': '&amp;',
            '<': '&lt;',
            '>': '&gt;',
            '"': '&quot;',
            '\'': '&#39;',
        }[ch] || ch));
    }

    function initRecoveryAndUtilities() {
        const generateBtn = document.getElementById('generateCodesBtn');
        const copyAllBtn = document.getElementById('copyAllRecoveryBtn');
        const downloadBtn = document.getElementById('downloadRecoveryBtn');
        const printBtn = document.getElementById('printRecoveryBtn');
        const ackCheckbox = document.getElementById('recoverySavedAck');
        const hideVaultBtn = document.getElementById('hideRecoveryVaultBtn');
        const registerFpBtn = document.getElementById('registerFpBtn');
        const compactToggle = document.getElementById('compactToggle');

        function renderRecoveryChips(codes) {
            const container = document.getElementById('codesContainer');
            if (!container) return;
            container.innerHTML = '';
            codes.forEach((code) => {
                const chip = document.createElement('button');
                chip.type = 'button';
                chip.className = 'recovery-code-chip';
                chip.title = 'Click to copy ' + code;
                chip.setAttribute('aria-label', 'Copy recovery code ' + code);

                const codeSpan = document.createElement('span');
                codeSpan.className = 'recovery-code-text';
                codeSpan.textContent = code;

                const iconSpan = document.createElement('i');
                iconSpan.className = 'bi bi-copy recovery-code-copy-icon';
                iconSpan.setAttribute('aria-hidden', 'true');

                chip.append(codeSpan, iconSpan);
                chip.addEventListener('click', () => {
                    copyTextSafe(code).then(() => {
                        chip.classList.add('is-copied');
                        iconSpan.className = 'bi bi-check2 recovery-code-copy-icon';
                        if (typeof window.showToast === 'function') window.showToast('Recovery code copied!', 'success', 2200);
                        setTimeout(() => {
                            chip.classList.remove('is-copied');
                            iconSpan.className = 'bi bi-copy recovery-code-copy-icon';
                        }, 1800);
                    }).catch(() => {});
                });
                container.appendChild(chip);
            });
        }

        if (generateBtn) {
            generateBtn.addEventListener('click', async () => {
                if (typeof window.tfConfirm === 'function') {
                    const res = await window.tfConfirm({
                        title: 'Generate New Recovery Codes',
                        subtitle: 'Previous backup codes will stop working immediately',
                        message: 'Are you sure you want to generate a new set of offline recovery codes? All previously generated codes will be invalidated.',
                        confirmText: 'Generate Codes',
                        tone: 'danger',
                    });
                    if (!res.confirmed) return;
                }
                const authorization = await window.requestBiometricAuthorization('create new recovery codes', 'recovery.generate');
                if (!authorization) return;
                const orig = generateBtn.innerHTML;
                let generatedSuccessfully = false;
                generateBtn.disabled = true;
                generateBtn.innerHTML = '<span class="spinner-border spinner-border-sm me-2" aria-hidden="true"></span>Generating\u2026';

                try {
                    const response = await fetch(config.routes?.recoveryGenerate || '', {
                        method: 'POST',
                        headers: {
                            'X-Biometric-Authorization': authorization,
                            'X-CSRF-TOKEN': config.csrfToken || '',
                            'Content-Type': 'application/json',
                            'Accept': 'application/json',
                        },
                    });
                    const data = await response.json().catch(() => ({}));
                    if (response.ok && data.success && Array.isArray(data.codes)) {
                        generatedSuccessfully = true;
                        window.invalidateBiometricAuthorization('recovery.generate', authorization);
                        renderRecoveryChips(data.codes);
                        if (ackCheckbox) ackCheckbox.checked = false;
                        if (hideVaultBtn) hideVaultBtn.disabled = true;

                        const listWrap = document.getElementById('recoveryCodesList');
                        if (listWrap) listWrap.style.display = 'flex';

                        const count = data.codes.length;
                        const codeWord = count === 1 ? 'code' : 'codes';
                        const countBadge = document.getElementById('recoveryCountBadge');
                        if (countBadge) {
                            countBadge.classList.remove('is-amber');
                            countBadge.classList.add('is-emerald');
                            countBadge.textContent = count + ' unused ' + codeWord;
                        }
                        const statusSummary = document.getElementById('recoveryStatusSummary');
                        if (statusSummary) {
                            const strong = document.createElement('strong');
                            strong.className = 'tf-mono';
                            strong.id = 'recoveryUnusedCountText';
                            strong.textContent = String(count);
                            statusSummary.replaceChildren(
                                document.createTextNode('You currently have '),
                                strong,
                                document.createTextNode(' unused ' + codeWord + ' (just generated). Store copies safely in a password manager or offline notes.')
                            );
                        }

                        if (typeof window.showToast === 'function') {
                            window.showToast('New recovery codes generated! Please save them now.', 'success');
                        }
                    } else if (typeof window.showToast === 'function') {
                        window.showToast(data.message || 'Failed to generate recovery codes.', 'error');
                    }
                } catch (err) {
                    if (typeof window.showToast === 'function') {
                        window.showToast('Network error. Please try again.', 'error');
                    }
                } finally {
                    generateBtn.disabled = false;
                    generateBtn.innerHTML = generatedSuccessfully
                        ? '<i class="bi bi-key-fill" aria-hidden="true"></i><span>Regenerate Recovery Codes</span>'
                        : orig;
                }
            });
        }

        function getRenderedRecoveryCodes() {
            return Array.from(document.querySelectorAll('#codesContainer .recovery-code-chip'))
                .map((el) => (el.querySelector('.recovery-code-text')?.textContent || el.textContent || '').trim())
                .filter(Boolean);
        }

        if (copyAllBtn) {
            copyAllBtn.addEventListener('click', () => {
                const list = getRenderedRecoveryCodes();
                if (!list.length) return;
                copyTextSafe(list.join('\n')).then(() => {
                    const orig = copyAllBtn.innerHTML;
                    copyAllBtn.innerHTML = '<i class="bi bi-check2" aria-hidden="true"></i><span>Copied</span>';
                    if (typeof window.showToast === 'function') window.showToast('All recovery codes copied!', 'success');
                    setTimeout(() => { copyAllBtn.innerHTML = orig; }, 2000);
                }).catch(() => {
                    if (typeof window.showToast === 'function') {
                        window.showToast('Unable to copy automatically. Use Download TXT instead.', 'warning');
                    }
                });
            });
        }

        if (downloadBtn) {
            downloadBtn.addEventListener('click', () => {
                const list = getRenderedRecoveryCodes();
                if (!list.length) return;
                const content = 'SMART ATTENDANCE - EMERGENCY RECOVERY CODES\n'
                    + 'Generated: ' + new Date().toLocaleString() + '\n'
                    + 'Account: ' + String(config.userEmail || '') + '\n\n'
                    + list.join('\n') + '\n\nStore these keys in a safe, offline location.';
                const blob = new Blob([content], { type: 'text/plain;charset=utf-8' });
                const url = URL.createObjectURL(blob);
                const a = document.createElement('a');
                a.href = url;
                a.download = 'teacher-recovery-codes-' + Date.now() + '.txt';
                document.body.appendChild(a);
                a.click();
                document.body.removeChild(a);
                URL.revokeObjectURL(url);
                if (typeof window.showToast === 'function') window.showToast('Recovery codes downloaded!', 'info');
            });
        }

        if (printBtn) {
            printBtn.addEventListener('click', () => {
                const list = getRenderedRecoveryCodes();
                if (!list.length) return;
                const win = window.open('', '_blank', 'width=640,height=640');
                if (!win) {
                    window.print();
                    return;
                }
                const itemsHtml = list.map((c) => '<li style="padding:10px 14px;border:1px solid #d4d4d8;border-radius:8px;font-family:monospace;font-size:16px;font-weight:700;letter-spacing:2px;text-align:center;">' + escapeHtml(c) + '</li>').join('');
                win.document.write(
                    '<!doctype html><html><head><title>Recovery Codes</title></head><body style="font-family:system-ui,sans-serif;padding:32px;color:#111827;">'
                    + '<h1 style="font-size:20px;margin:0 0 6px;">Faculty Account Recovery Codes</h1>'
                    + '<p style="margin:0 0 18px;color:#4b5563;font-size:13px;">Account: ' + escapeHtml(config.userEmail || '') + ' &middot; Generated: ' + escapeHtml(new Date().toLocaleString()) + '</p>'
                    + '<ul style="list-style:none;padding:0;margin:0 0 20px;display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:10px;">' + itemsHtml + '</ul>'
                    + '<p style="font-size:12px;color:#6b7280;">Each code can be used once to regain access if you lose your email or device biometrics. Keep this sheet in a secure offline location.</p>'
                    + '</body></html>'
                );
                win.document.close();
                win.focus();
                win.print();
            });
        }

        if (ackCheckbox && hideVaultBtn) {
            ackCheckbox.addEventListener('change', () => {
                hideVaultBtn.disabled = !ackCheckbox.checked;
            });
            hideVaultBtn.addEventListener('click', () => {
                if (!ackCheckbox.checked) return;
                const listWrap = document.getElementById('recoveryCodesList');
                const container = document.getElementById('codesContainer');
                if (listWrap) listWrap.style.display = 'none';
                if (container) container.innerHTML = '';
                ackCheckbox.checked = false;
                hideVaultBtn.disabled = true;
                if (typeof window.showToast === 'function') {
                    window.showToast('Recovery codes hidden for security.', 'info');
                }
            });
        }

        root.querySelectorAll('[data-copy-text]').forEach((btn) => {
            btn.addEventListener('click', () => {
                const text = btn.getAttribute('data-copy-text') || '';
                const label = btn.getAttribute('data-copy-label') || 'Value';
                if (!text) return;
                copyTextSafe(text).then(() => {
                    const icon = btn.querySelector('i');
                    if (icon) {
                        const prev = icon.className;
                        btn.classList.add('is-copied');
                        icon.className = 'bi bi-check2';
                        setTimeout(() => {
                            btn.classList.remove('is-copied');
                            icon.className = prev;
                        }, 1800);
                    }
                    if (typeof window.showToast === 'function') {
                        window.showToast(label + ' copied!', 'success');
                    }
                }).catch(() => {
                    if (typeof window.showToast === 'function') {
                        window.showToast('Could not copy ' + label.toLowerCase() + '.', 'warning');
                    }
                });
            });
        });

        if (registerFpBtn) {
            registerFpBtn.addEventListener('click', () => {
                if (typeof window.registerDevicePasskey === 'function') {
                    window.registerDevicePasskey();
                }
            });
        }

        if (compactToggle) {
            try {
                compactToggle.checked = localStorage.getItem('sidebarMini') === 'true';
            } catch (e) {}
        }

        // Track dirty state on notification preferences form
        const prefsForm = document.getElementById('teacherPreferencesForm');
        const emailToggle = document.getElementById('notifEmailToggle');
        const pushToggle = document.getElementById('notifPushToggle');
        const dirtyHint = document.getElementById('prefsDirtyHint');
        if (prefsForm && emailToggle && pushToggle && dirtyHint) {
            const initialEmail = emailToggle.checked;
            const initialPush = pushToggle.checked;
            const syncDirty = () => {
                const isDirty = emailToggle.checked !== initialEmail || pushToggle.checked !== initialPush;
                dirtyHint.classList.toggle('is-dirty', isDirty);
                dirtyHint.textContent = isDirty ? 'You have unsaved changes' : 'All changes saved';
            };
            emailToggle.addEventListener('change', syncDirty);
            pushToggle.addEventListener('change', syncDirty);
        }
    }

    placeAccountEditForms();
    initOtpAndCredentials();
    initRecoveryAndUtilities();

    document.addEventListener('click', (event) => {
        const accountLink = event.target.closest('[data-account-page]');
        if (accountLink && root.contains(accountLink)) {
            event.preventDefault();
            navigate(accountLink.dataset.accountPage, { push: true, focus: true });
            return;
        }

        const accountBack = event.target.closest('[data-account-back]');
        if (accountBack && root.contains(accountBack)) {
            event.preventDefault();
            navigate('credentials', { push: true, focus: true });
            return;
        }

        const navBtn = event.target.closest('[data-settings-page]');
        if (!navBtn) return;
        event.preventDefault();
        navigate(navBtn.dataset.settingsPage, { push: true, focus: true });
        if (typeof window.closeSidebar === 'function' && window.matchMedia('(max-width: 767.98px)').matches) {
            window.closeSidebar();
        }
    });

    root.addEventListener('submit', (event) => {
        if (event.target instanceof HTMLFormElement && event.target.checkValidity()) {
            rememberReturnView();
        }
    });

    function syncFromHash() {
        const raw = window.location.hash.replace(/^#(?:tab-)?/, '') || 'profile';
        navigate(raw, { fromHistory: true });
    }

    window.addEventListener('popstate', syncFromHash);
    window.addEventListener('hashchange', syncFromHash);

    function bootstrapInitialView() {
        let returned = null;
        try {
            returned = sessionStorage.getItem(returnKey);
            sessionStorage.removeItem(returnKey);
        } catch (e) {}

        if (root.dataset.settingsFeedback === 'true') {
            const emailErr = root.dataset.settingsEmailError === 'true';
            const pwErr = root.dataset.settingsPasswordError === 'true';
            const destination = returned || (emailErr ? 'change-email' : (pwErr ? 'change-password' : 'preferences'));
            navigate(destination, { fromHistory: true });

            if (destination === 'change-email' && emailErr) {
                const addressErr = root.dataset.settingsEmailAddressError === 'true';
                const passwordErr = root.dataset.settingsEmailPasswordError === 'true';
                const step1 = document.getElementById('emailStep1');
                const step2 = document.getElementById('emailStep2');
                if (step1 && step2) {
                    step1.style.display = addressErr ? 'block' : 'none';
                    step2.style.display = addressErr ? 'none' : 'block';
                    setEditProgress('emailEditProgress', addressErr ? 1 : 2);
                    setEditStatus('emailFormStatus', root.dataset.settingsEmailErrorMessage || 'Check the address or code and try again.', 'error');
                    const focusTarget = addressErr
                        ? 'inputNewEmail'
                        : (passwordErr ? 'teacherEmailCurrentPassword' : 'ed1');
                    document.getElementById(focusTarget)?.focus();
                }
            }

            if (destination === 'change-password' && pwErr) {
                document.getElementById('otpStep1').style.display = 'none';
                document.getElementById('otpStep2').style.display = 'block';
                setEditProgress('passwordEditProgress', 2);
                setEditStatus('passwordFormStatus', root.dataset.settingsPasswordErrorMessage || 'Check your code and password details, then try again.', 'error');
                document.getElementById('sd1')?.focus();
            }
            return;
        }

        const hashSection = window.location.hash.replace(/^#(?:tab-)?/, '');
        const querySection = new URLSearchParams(window.location.search).get('section') || '';
        navigate(hashSection || querySection || 'profile', { fromHistory: false });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', bootstrapInitialView, { once: true });
    } else {
        bootstrapInitialView();
    }
})();
