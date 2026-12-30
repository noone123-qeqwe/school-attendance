@extends('layouts.app')
@section('page-title', 'Account settings')

@section('content')
<style>
    .acct-head { display: flex; align-items: center; gap: 16px; padding: 16px 18px; margin-bottom: 14px; }
    .acct-head h2 { margin: 0; font-size: 1.125rem; font-weight: 700; color: var(--af-text); overflow-wrap: anywhere; }
    .acct-head p { margin: 2px 0 0; font-size: 0.8125rem; color: var(--af-text-secondary); }
    .acct-list { padding: 0; margin-bottom: 14px; overflow: hidden; }
    .acct-row + .acct-row { border-top: 1px solid var(--af-border); }
    .acct-row > summary { display: grid; grid-template-columns: 150px minmax(0, 1fr) auto; align-items: center; gap: 2px 14px; min-height: 56px; padding: 10px 18px; cursor: pointer; list-style: none; }
    .acct-row > summary::-webkit-details-marker { display: none; }
    .acct-row > summary:focus-visible { outline: 2px solid var(--af-rose); outline-offset: -2px; }
    .acct-row h3 { margin: 0; font-size: 0.875rem; font-weight: 600; color: var(--af-text); }
    .acct-value { min-width: 0; font-size: 0.875rem; color: var(--af-text-secondary); overflow-wrap: anywhere; }
    .acct-change { font-size: 0.8125rem; font-weight: 600; color: var(--af-rose); }
    .acct-row[open] .acct-change-open, .acct-row:not([open]) .acct-change-close { display: none; }
    .acct-body { max-width: 520px; padding: 2px 18px 20px; font-size: 0.875rem; color: var(--af-text-secondary); }
    .acct-body p { margin: 0 0 12px; line-height: 1.5; }
    .acct-field { margin-bottom: 14px; }
    .acct-hint { margin: 6px 0 0 !important; font-size: 0.8125rem; color: var(--af-text-muted); }
    .acct-buttons { display: flex; flex-wrap: wrap; gap: 8px; }
    .acct-digits { display: grid; grid-template-columns: repeat(6, minmax(0, 1fr)); gap: 8px; }
    .acct-digits input { width: 100%; height: 48px; border: 1px solid var(--af-border-strong); border-radius: 9px; background: var(--af-input-bg); color: var(--af-text); font-size: 1.15rem; font-weight: 700; text-align: center; }
    .acct-digits input:focus { outline: 2px solid var(--af-rose); outline-offset: 1px; }
    .pw-wrap { position: relative; }
    .pw-wrap input { padding-right: 48px; }
    .eye-btn { position: absolute; inset: 0 0 0 auto; width: 44px; padding: 0; border: 0; background: none; color: var(--af-text-muted); cursor: pointer; }
    .acct-codes { margin-top: 14px; }
    .acct-codes p { color: var(--af-danger); font-weight: 600; }
    .flash-err { margin-bottom: 14px; padding: 12px 16px; border: 1px solid var(--af-danger-border); border-radius: 12px; background: var(--af-danger-bg); color: var(--af-danger); font-size: 0.875rem; }
    @media (max-width: 575.98px) {
        .acct-row > summary { grid-template-columns: minmax(0, 1fr) auto; }
        .acct-row h3 { grid-column: 1; }
        .acct-value { grid-area: 2 / 1; }
        .acct-change { grid-area: 1 / 2 / span 2; }
        .acct-body .acct-buttons > * { flex: 1 1 auto; }
    }
</style>

@php
    $adminRoleLabel = $user->adminRoleLabel();
@endphp

@if($errors->any())
<div class="flash-err" role="alert">{{ $errors->first() }}</div>
@endif

<header class="admin-section-masthead">
    <div>
        <h1 data-same-title>Account settings</h1>
        <p>Your photo, contact details and ways to sign in.</p>
    </div>
</header>
<section class="saas-card acct-head" id="admProfileSection" aria-label="Profile">
    <x-profile-photo-manager :user="$user" :size="72" avatar-id="adminAvatarDisplay" />
    <div>
        <h2>{{ $user->name }}</h2>
        <p>{{ $adminRoleLabel }} · Member since {{ $user->created_at->format('F Y') }}</p>
    </div>
</section>

<section class="saas-card acct-list" id="admSecuritySection" aria-label="Email, phone &amp; password">
    <details class="acct-row" id="admEmailSection" @if($errors->hasAny(['new_email', 'current_password'])) open @endif>
        <summary>
            <h3>Email</h3>
            <span class="acct-value">{{ $user->email }}</span>
            <span class="acct-change"><span class="acct-change-open">Change</span><span class="acct-change-close">Close</span></span>
        </summary>
        <div class="acct-body">
            <div id="admEmailStep1">
                <div class="acct-field">
                    <label class="saas-label" for="admInputNewEmail">New email</label>
                    <input type="email" id="admInputNewEmail" class="saas-input" autocomplete="email" placeholder="name@gmail.com">
                    <p class="acct-hint">We send a 6-digit code to the new email to check that it is yours.</p>
                </div>
                <button type="button" onclick="admRequestEmailOtp()" id="admSendEmailOtpBtn" class="saas-btn saas-btn-primary">Send code</button>
            </div>
            <div id="admEmailStep2" style="display:none;">
                <p role="status" aria-live="polite">We sent a code to <strong id="admEmailSentDest">{{ $user->email }}</strong>.</p>
                <form action="{{ route('otp.email.change') }}" method="POST">
                    @csrf
                    <div class="acct-field">
                    <label class="saas-label" for="aed1">6-digit code</label>
                    <div class="acct-digits" role="group" aria-label="Code from your new email">
                        @for($j = 1; $j <= 6; $j++)
                        <input type="text" class="adm-email-otp-digit" maxlength="{{ $j === 1 ? 6 : 1 }}" inputmode="numeric" autocomplete="{{ $j === 1 ? 'one-time-code' : 'off' }}" id="aed{{ $j }}" aria-label="Digit {{ $j }} of 6">
                        @endfor
                    </div>
                    </div>
                    <input type="hidden" name="otp" id="admEmailOtpHidden">
                    <input type="hidden" name="new_email" id="admConfirmNewEmailInput">
                    <div class="acct-field">
                        <label class="saas-label" for="admEmailCurrentPassword">Current password</label>
                        <input type="password" name="current_password" id="admEmailCurrentPassword" class="saas-input" autocomplete="current-password" required>
                    </div>
                    <div class="acct-buttons">
                        <button type="submit" class="saas-btn saas-btn-primary" onclick="admCollectEmailOtp()">Change email</button>
                        <button type="button" onclick="admCancelEmailOtp()" class="saas-btn saas-btn-secondary">Cancel</button>
                    </div>
                </form>
            </div>
        </div>
    </details>
    <details class="acct-row" id="admPhoneSection" @if($errors->has('phone')) open @endif>
        <summary>
            <h3>Phone</h3>
            <span class="acct-value">{{ $user->phone ?: 'Not added' }}</span>
            <span class="acct-change"><span class="acct-change-open">{{ $user->phone ? 'Change' : 'Add' }}</span><span class="acct-change-close">Close</span></span>
        </summary>
        <div class="acct-body">
            @include('partials.phone-number-form', ['labelClass' => 'visually-hidden', 'inputClass' => 'saas-input', 'buttonClass' => 'saas-btn saas-btn-primary'])
        </div>
    </details>
    <details class="acct-row" id="admPasswordSection" @if($errors->has('password')) open @endif>
        <summary>
            <h3>Password</h3>
            <span class="acct-value">Not shown</span>
            <span class="acct-change"><span class="acct-change-open">Change</span><span class="acct-change-close">Close</span></span>
        </summary>
        <div class="acct-body">
            <div id="admOtpStep1">
                <p>We send a 6-digit code to {{ $user->email }} first, to check that it is you.</p>
                <button type="button" onclick="admRequestOtp()" id="admSendOtpBtn" class="saas-btn saas-btn-primary">Send code</button>
            </div>
            <div id="admOtpStep2" style="display:none;">
                <p role="status" aria-live="polite">We sent a code to <strong>{{ $user->email }}</strong>.</p>
                <form action="{{ route('otp.change') }}" method="POST">
                    @csrf
                    <div class="acct-field">
                    <label class="saas-label" for="ad1">6-digit code</label>
                    <div class="acct-digits" role="group" aria-label="Code from your email">
                        @for($i = 1; $i <= 6; $i++)
                        <input type="text" class="adm-otp-digit" maxlength="{{ $i === 1 ? 6 : 1 }}" inputmode="numeric" autocomplete="{{ $i === 1 ? 'one-time-code' : 'off' }}" id="ad{{ $i }}" aria-label="Digit {{ $i }} of 6">
                        @endfor
                    </div>
                    </div>
                    <input type="hidden" name="otp" id="admOtpHidden">
                    <div class="acct-field">
                        <label class="saas-label" for="apw1">New password</label>
                        <div class="pw-wrap">
                            <input type="password" name="password" id="apw1" class="saas-input" autocomplete="new-password" minlength="12" required>
                            <button type="button" class="eye-btn" onclick="togglePw('apw1',this,event)" data-toggle-password="apw1" aria-controls="apw1" aria-label="Show password" title="Show password" aria-pressed="false"><i class="bi bi-eye-slash" aria-hidden="true"></i></button>
                        </div>
                        <p class="acct-hint">At least 12 characters, with big and small letters, a number and a symbol.</p>
                    </div>
                    <div class="acct-field">
                        <label class="saas-label" for="apw2">New password again</label>
                        <div class="pw-wrap">
                            <input type="password" name="password_confirmation" id="apw2" class="saas-input" autocomplete="new-password" minlength="12" required>
                            <button type="button" class="eye-btn" onclick="togglePw('apw2',this,event)" data-toggle-password="apw2" aria-controls="apw2" aria-label="Show password confirmation" title="Show password confirmation" aria-pressed="false"><i class="bi bi-eye-slash" aria-hidden="true"></i></button>
                        </div>
                    </div>
                    <div class="acct-buttons">
                        <button type="submit" class="saas-btn saas-btn-primary" onclick="admCollectOtp()">Change password</button>
                        <button type="button" onclick="admCancelOtp()" class="saas-btn saas-btn-secondary">Cancel</button>
                    </div>
                </form>
            </div>
        </div>
    </details>
    <details class="acct-row" id="admPasskeysSection">
        <summary>
            <h3>Fingerprint or face</h3>
            <span class="acct-value">Sign in with this device</span>
            <span class="acct-change"><span class="acct-change-open">Manage</span><span class="acct-change-close">Close</span></span>
        </summary>
        <div class="acct-body">
            <p id="webauthnUnsupported" role="status" style="display:none;"><span id="webauthnUnsupportedMsg">Fingerprint or face sign-in is unavailable on this device.</span></p>
            <div id="deviceList" class="acct-field"><div id="noDevices">No fingerprint or face saved yet.</div></div>
            <button type="button" onclick="registerDevicePasskey()" id="registerFpBtn" disabled class="saas-btn saas-btn-primary">Add this device</button>
            <div id="fpMessage" style="margin-top:12px;display:none;"></div>
        </div>
    </details>
    <details class="acct-row" id="admRecoverySection">
        <summary>
            <h3>Recovery codes</h3>
            <span class="acct-value">For when you cannot sign in</span>
            <span class="acct-change"><span class="acct-change-open">Make new</span><span class="acct-change-close">Close</span></span>
        </summary>
        <div class="acct-body">
            <p>Use one of these codes to sign in if you cannot use your email or your device. New codes replace the old ones.</p>
            <button type="button" onclick="generateRecoveryCodes()" id="generateCodesBtn" class="saas-btn saas-btn-primary">Make new codes</button>
            <div id="recoveryCodesList" class="acct-codes" style="display:none;">
                <p role="alert" data-alert-required>Save these codes in a safe place. They will not be shown again.</p>
                <div id="codesContainer" class="acct-buttons"></div>
            </div>
        </div>
    </details>
</section>
@include('partials.device-usage-settings')

@include('partials.profile-device-passkey-capability')
<script @cspNonce>
function togglePw(id, btn, e) {
    if (e && e.preventDefault) e.preventDefault();
    if (window.togglePassword) {
        window.togglePassword(id, btn, e);
        return;
    }
    const i = typeof id === 'string' ? document.getElementById(id) : id;
    if (!i) return;

    let start = null;
    let end = null;
    try {
        start = i.selectionStart;
        end = i.selectionEnd;
    } catch (err) {}

    const isPw = i.type === 'password';
    i.type = isPw ? 'text' : 'password';
    const ic = btn ? btn.querySelector('i') : null;
    if (ic) ic.className = isPw ? 'bi bi-eye' : 'bi bi-eye-slash';
    if (btn) {
        btn.style.color = isPw ? 'var(--af-rose)' : '';
        const isConf = i.name === 'password_confirmation' || i.id === 'apw2';
        const label = isPw 
            ? (isConf ? 'Hide password confirmation' : 'Hide password')
            : (isConf ? 'Show password confirmation' : 'Show password');
        btn.setAttribute('aria-label', label);
        btn.setAttribute('title', label);
        btn.setAttribute('aria-pressed', isPw ? 'true' : 'false');
    }

    try {
        if (start !== null && end !== null && document.activeElement === i) {
            i.setSelectionRange(start, end);
        }
    } catch (err) {}
}

// Keep segmented OTP entry, paste, and mobile one-time-code autofill in sync.
function admBindOtpDigits(digits, syncHidden) {
    const fillFrom = (start, value) => {
        const clean = String(value || '').replace(/\D/g, '').slice(0, digits.length - start);
        clean.split('').forEach((digit, offset) => {
            digits[start + offset].value = digit;
        });
        if (clean.length) digits[Math.min(start + clean.length, digits.length - 1)].focus();
        syncHidden();
    };

    digits.forEach((input, idx) => {
        input.addEventListener('input', (event) => {
            const clean = event.target.value.replace(/\D/g, '');
            if (clean.length > 1) {
                fillFrom(idx, clean);
                return;
            }
            event.target.value = clean.slice(0, 1);
            if (event.target.value && idx < digits.length - 1) digits[idx + 1].focus();
            syncHidden();
        });
        input.addEventListener('paste', (event) => {
            const pasted = event.clipboardData?.getData('text');
            if (!pasted) return;
            event.preventDefault();
            fillFrom(idx, pasted);
        });
        input.addEventListener('keydown', (event) => {
            if (event.key === 'Backspace' && !event.target.value && idx > 0) digits[idx - 1].focus();
        });
    });
}

const admDigits = document.querySelectorAll('.adm-otp-digit');
admBindOtpDigits(admDigits, () => admCollectOtp());

function admCollectOtp() {
    document.getElementById('admOtpHidden').value = Array.from(admDigits).map(d => d.value).join('');
}

function admRequestOtp() {
    const btn = document.getElementById('admSendOtpBtn');
    const resetBtn = () => window.Motion.idle(btn);
    window.Motion.busy(btn, 'Sending…');
    fetch('{{ route("otp.change.send") }}', {
        method: 'POST',
        headers: { 'X-CSRF-TOKEN': '{{ csrf_token() }}', 'Content-Type': 'application/json', 'Accept': 'application/json' }
    }).then(r => r.json()).then(data => {
        resetBtn();
        if (data.success) {
            document.getElementById('admOtpStep1').style.display = 'none';
            document.getElementById('admOtpStep2').style.display = 'block';
            if (data.dev_otp && admDigits) {
                const str = String(data.dev_otp).trim();
                admDigits.forEach((d, i) => { if (str[i]) d.value = str[i]; });
                admCollectOtp();
            }
            if (admDigits[0]) admDigits[0].focus();
        } else {
            window.showAfToast?.(data.message || 'The code could not be sent.', 'error');
        }
    }).catch(() => {
        resetBtn();
        window.showAfToast?.('No connection. Please try again.', 'error');
    });
}

function admCancelOtp() {
    document.getElementById('admOtpStep1').style.display = 'block';
    document.getElementById('admOtpStep2').style.display = 'none';
    admDigits.forEach(d => d.value = '');
}

// Admin Email OTP
const admEmailDigits = document.querySelectorAll('.adm-email-otp-digit');
admBindOtpDigits(admEmailDigits, () => admCollectEmailOtp());

function admCollectEmailOtp() {
    document.getElementById('admEmailOtpHidden').value = Array.from(admEmailDigits).map(d => d.value).join('');
}

function admRequestEmailOtp() {
    const newEmailInput = document.getElementById('admInputNewEmail');
    const newEmail = newEmailInput ? newEmailInput.value.trim() : '';
    if (newEmailInput && !newEmail) {
        window.showAfToast?.('Please enter your new email address.', 'warning');
        newEmailInput.focus();
        return;
    }
    const btn = document.getElementById('admSendEmailOtpBtn');
    const resetEmailBtn = () => window.Motion.idle(btn);
    window.Motion.busy(btn, 'Sending…');
    fetch('{{ route("otp.email.send") }}', {
        method: 'POST',
        headers: { 'X-CSRF-TOKEN': '{{ csrf_token() }}', 'Content-Type': 'application/json', 'Accept': 'application/json' },
        body: JSON.stringify({ new_email: newEmail })
    }).then(r => r.json()).then(data => {
        resetEmailBtn();
        if (data.success) {
            document.getElementById('admEmailStep1').style.display = 'none';
            document.getElementById('admEmailStep2').style.display = 'block';
            const destEl = document.getElementById('admEmailSentDest');
            if (destEl) destEl.textContent = data.target_email || newEmail || '{{ $user->email }}';
            const confirmInput = document.getElementById('admConfirmNewEmailInput');
            if (confirmInput && newEmail) confirmInput.value = newEmail;
            if (data.dev_otp && admEmailDigits) {
                const str = String(data.dev_otp).trim();
                admEmailDigits.forEach((d, i) => { if (str[i]) d.value = str[i]; });
                admCollectEmailOtp();
            }
            if (admEmailDigits[0]) admEmailDigits[0].focus();
        } else {
            window.showAfToast?.(data.message || 'The code could not be sent.', 'error');
        }
    }).catch(() => {
        resetEmailBtn();
        window.showAfToast?.('No connection. Please try again.', 'error');
    });
}

function admCancelEmailOtp() {
    document.getElementById('admEmailStep1').style.display = 'block';
    document.getElementById('admEmailStep2').style.display = 'none';
    admEmailDigits.forEach(d => d.value = '');
}

async function generateRecoveryCodes() {
    const confirmed = await (window.afConfirm
        ? window.afConfirm('New codes replace the old ones. The old codes will stop working.', {
            title: 'Make new recovery codes?',
            confirmLabel: 'Make new codes',
            tone: 'primary',
        })
        : Promise.resolve(true));
    if (!confirmed) return;
    const authorization = await window.requestBiometricAuthorization('create new recovery codes', 'recovery.generate');
    if (!authorization) return;

    const btn = document.getElementById('generateCodesBtn');
    const originalText = btn.innerHTML;
    btn.disabled = true;
    btn.innerHTML = '<span class="spinner-border spinner-border-sm me-2"></span>Making codes…';

    fetch('{{ route("recovery.generate") }}', {
        method: 'POST',
        headers: {
            'X-Biometric-Authorization': authorization,
            'X-CSRF-TOKEN': '{{ csrf_token() }}',
            'Content-Type': 'application/json',
            'Accept': 'application/json'
        }
    })
    .then(r => r.json())
    .then(data => {
        btn.disabled = false;
        btn.innerHTML = originalText;
        if (data.success) {
            window.invalidateBiometricAuthorization('recovery.generate', authorization);
            const container = document.getElementById('codesContainer');
            container.innerHTML = '';
            data.codes.forEach(code => {
                const codeEl = document.createElement('div');
                codeEl.style.cssText = 'background:var(--af-surface);border:1px solid var(--af-border);padding:8px 12px;border-radius:6px;font-family:var(--af-font-mono);font-size:1rem;color:var(--af-text);letter-spacing:1px;font-weight:700;';
                codeEl.textContent = code;
                container.appendChild(codeEl);
            });
            document.getElementById('recoveryCodesList').style.display = 'block';
            window.showAfToast?.('New codes are ready. Save them in a safe place now.', 'success', 5500);
        } else {
            window.showAfToast?.(data.message || 'The codes could not be made.', 'error');
        }
    })
    .catch(() => {
        btn.disabled = false;
        btn.innerHTML = originalText;
        window.showAfToast?.('No connection. Please try again.', 'error');
    });
}

// A link such as #admPhoneSection opens that row.
function admOpenLinkedRow() {
    const row = document.getElementById(window.location.hash.slice(1));
    if (row?.matches('details.acct-row')) row.open = true;
}
window.addEventListener('hashchange', admOpenLinkedRow);
admOpenLinkedRow();

// Passkey device loading & revocation handled centrally by partials.profile-device-passkey-capability.
</script>
@endsection
