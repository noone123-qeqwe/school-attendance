@extends('layouts.app')
@section('page-title', 'Account settings')

@section('content')
<style>
    /* Profile header */
    .adm-profile-header {
        display: flex;
        align-items: center;
        gap: 18px;
        background: var(--af-surface-card);
        border: 1px solid var(--af-border);
        border-radius: 16px;
        padding: 18px 22px;
        margin-bottom: 18px;
        box-shadow: var(--af-shadow-card);
    }

    /* Avatar */
    .adm-profile-avatar {
        position: relative;
        width: 96px;
        height: 96px;
        border-radius: 50%;
        border: 3px solid var(--af-border-strong);
        box-shadow: var(--af-shadow-card);
        background: var(--af-surface-2);
        overflow: hidden;
        cursor: pointer;
        transition: transform 0.25s ease, box-shadow 0.25s ease;
        flex-shrink: 0;
    }
    .adm-profile-avatar:hover { transform: scale(1.04); }
    .adm-profile-avatar img { width: 100%; height: 100%; object-fit: cover; }
    .adm-avatar-overlay {
        position: absolute; inset: 0;
        background: rgba(0, 0, 0, 0.5);
        display: flex; flex-direction: column;
        align-items: center; justify-content: center;
        opacity: 0; transition: opacity 0.2s ease;
        border-radius: 50%; color: #ffffff;
        font-size: 0.75rem; font-weight: 600; gap: 3px;
    }
    .adm-profile-avatar:hover .adm-avatar-overlay { opacity: 1; }

    /* Meta row */
    .adm-profile-meta {
        flex: 1;
        min-width: 0;
        display: flex;
        align-items: center;
        justify-content: space-between;
        flex-wrap: wrap;
        gap: 10px;
    }
    .adm-profile-name { font-size: 1.25rem; font-weight: 700; color: var(--af-text); letter-spacing: -0.02em; }
    .adm-profile-email { font-size: 0.82rem; color: var(--af-text-secondary); margin-top: 2px; }
    .adm-role-badge {
        display: inline-flex; align-items: center; gap: 6px;
        background: var(--af-brand-pill-bg); color: var(--af-rose);
        font-size: 0.75rem; font-weight: 700;
        padding: 5px 13px; border-radius: 999px;
        border: 1px solid var(--af-brand-pill-border);
    }

    /* Info card */
    .adm-info-card {
        background: var(--af-surface-card);
        border-radius: 14px;
        border: 1px solid var(--af-border);
        box-shadow: var(--af-shadow-card);
        overflow: hidden;
        margin-bottom: 16px;
    }
    .adm-info-card-head {
        padding: 15px 20px;
        border-bottom: 1px solid var(--af-border);
        display: flex; align-items: center; gap: 11px;
    }
    .adm-info-card-icon {
        width: 34px; height: 34px; border-radius: 9px;
        display: flex; align-items: center; justify-content: center; font-size: 0.95rem;
        background: var(--af-brand-pill-bg);
        border: 1px solid var(--af-brand-pill-border);
        color: var(--af-rose);
        flex-shrink: 0;
    }
    .adm-info-card-title { font-size: 0.9rem; font-weight: 700; color: var(--af-text); }
    .adm-info-card-sub { font-size: 0.76rem; color: var(--af-text-muted); margin-top: 1px; }
    .adm-info-card-body { padding: 8px 20px 18px; }

    .adm-info-row {
        display: flex; align-items: center; gap: 13px;
        padding: 12px 0; border-bottom: 1px solid var(--af-border);
    }
    .adm-info-row:last-child { border-bottom: none; }
    .adm-info-icon {
        width: 34px; height: 34px; border-radius: 9px;
        background: var(--af-surface-2); border: 1px solid var(--af-border);
        display: flex; align-items: center; justify-content: center;
        color: var(--af-rose); font-size: 0.9rem; flex-shrink: 0;
    }
    .adm-info-lbl { font-size: 0.75rem; font-weight: 600; color: var(--af-text-muted); text-transform: uppercase; letter-spacing: 0.05em; }
    .adm-info-val { font-size: 0.88rem; font-weight: 600; color: var(--af-text); margin-top: 2px; }

    /* Form inputs */
    .adm-form-label {
        font-size: 0.75rem; font-weight: 700; color: var(--af-text-muted);
        text-transform: uppercase; letter-spacing: 0.05em;
        display: block; margin-bottom: 6px;
    }
    .adm-form-input,
    .adm-input {
        width: 100%; padding: 10px 13px;
        border-radius: 10px; border: 1px solid var(--af-border);
        font-size: 0.86rem; font-family: var(--af-font-sans);
        background: var(--af-input-bg); color: var(--af-text);
        transition: border-color 0.16s ease, box-shadow 0.16s ease; outline: none;
    }
    .adm-form-input:focus,
    .adm-input:focus {
        border-color: var(--af-rose);
        box-shadow: 0 0 0 2px rgba(216, 190, 196, 0.18);
    }
    .pw-wrap { position: relative; }
    .pw-wrap .adm-form-input { padding-right: 44px; }
    .eye-btn {
        position: absolute; right: 12px; top: 50%;
        transform: translateY(-50%);
        color: var(--af-text-muted); font-size: 1rem;
        cursor: pointer; background: none; border: none; padding: 0;
        transition: color 0.16s ease; line-height: 1;
    }
    .eye-btn:hover { color: var(--af-text); }

    .adm-save-btn {
        padding: 10px 22px;
        background: var(--af-brand-grad);
        color: #ffffff; font-weight: 600; font-size: 0.84rem;
        border: 1px solid rgba(216, 190, 196, 0.38); border-radius: 10px; cursor: pointer;
        box-shadow: 0 3px 12px rgba(78, 28, 40, 0.32);
        transition: filter 0.16s ease, transform 0.12s ease;
    }
    .adm-save-btn:hover { filter: brightness(1.08); }
    .adm-save-btn:active { transform: scale(0.98); }

    .adm-otp-grid {
        display: grid;
        grid-template-columns: repeat(6, minmax(0, 1fr));
        gap: 8px;
        margin-bottom: 14px;
    }
    .adm-otp-digit,
    .adm-email-otp-digit {
        width: 100%; height: 48px; border-radius: 9px;
        border: 1px solid var(--af-border-strong);
        font-size: 1.15rem; font-weight: 700; text-align: center;
        color: var(--af-text); background: var(--af-input-bg); outline: none;
        transition: border-color 0.16s ease;
    }
    .adm-otp-digit:focus,
    .adm-email-otp-digit:focus {
        border-color: var(--af-rose);
    }

    .flash-ok {
        background: var(--af-emerald-bg); border: 1px solid var(--af-emerald-border); color: var(--af-emerald);
        border-radius: 12px; padding: 12px 16px; font-size: 0.86rem;
        margin-bottom: 16px; display: flex; align-items: center; gap: 10px;
    }
    .flash-err {
        background: var(--af-danger-bg); border: 1px solid var(--af-danger-border); color: var(--af-danger);
        border-radius: 12px; padding: 12px 16px; font-size: 0.86rem;
        margin-bottom: 16px; display: flex; align-items: center; gap: 10px;
    }
    .adm-sec-block {
        margin-bottom: 22px;
        padding-bottom: 22px;
        border-bottom: 1px solid var(--af-border);
    }
    .adm-sec-heading {
        font-size: 0.75rem; font-weight: 700; color: var(--af-text-muted);
        text-transform: uppercase; letter-spacing: 0.05em; margin-bottom: 10px;
    }
    .adm-sec-help { font-size: 0.83rem; color: var(--af-text-secondary); margin-bottom: 12px; }
    .adm-email-chip {
        display: flex; align-items: center; gap: 10px; padding: 10px 14px;
        background: var(--af-surface-2); border-radius: 10px; border: 1px solid var(--af-border);
        margin-bottom: 12px; color: var(--af-text); font-size: 0.86rem; font-weight: 600;
    }
    .adm-otp-notice {
        background: var(--af-brand-pill-bg); border: 1px solid var(--af-brand-pill-border);
        color: var(--af-rose); border-radius: 10px; padding: 10px 14px;
        font-size: 0.82rem; margin-bottom: 14px;
    }
    .adm-cancel-btn {
        padding: 10px 18px; background: var(--af-surface-2); color: var(--af-text-soft);
        border: 1px solid var(--af-border); border-radius: 10px; font-weight: 600;
        font-size: 0.84rem; cursor: pointer;
    }
</style>

@php
    $adminRoleLabel = $user->adminRoleLabel();
@endphp

@if($errors->any())
<div class="flash-err" role="alert"><i class="bi bi-exclamation-circle-fill fs-5" aria-hidden="true"></i><span>{{ $errors->first() }}</span></div>
@endif

<header class="admin-section-masthead">
    <div>
        <h1 data-same-title>Account settings</h1>
        <p>Manage your profile details, sign-in methods, and account security.</p>
    </div>
</header>
<section class="adm-profile-header" id="admProfileSection" aria-label="Profile">
    <div class="adm-avatar-wrapper">
        <x-profile-photo-manager :user="$user" :size="96" avatar-id="adminAvatarDisplay" />
    </div>

    <!-- Name + role -->
    <div class="adm-profile-meta">
        <div>
            <div class="adm-profile-name">{{ $user->name }}</div>
            <div class="adm-profile-email">{{ $user->email }}</div>
            <div class="adm-profile-member">Member since {{ $user->created_at->format('F j, Y') }}</div>
        </div>
        <div class="adm-role-badge">
            <i class="bi bi-shield-fill" aria-hidden="true"></i> {{ $adminRoleLabel }}
        </div>
    </div>
</section>

<nav class="adm-settings-nav" aria-label="Account settings sections">
    <a href="#admProfileSection"><i class="bi bi-person-circle" aria-hidden="true"></i><span>Profile</span></a>
    <a href="#admEmailSection"><i class="bi bi-envelope" aria-hidden="true"></i><span>Email</span></a>
    <a href="#admPhoneSection"><i class="bi bi-telephone" aria-hidden="true"></i><span>Phone</span></a>
    <a href="#admPasswordSection"><i class="bi bi-key" aria-hidden="true"></i><span>Password</span></a>
    <a href="#admPasskeysSection"><i class="bi bi-fingerprint" aria-hidden="true"></i><span>Biometrics</span></a>
    <a href="#admRecoverySection"><i class="bi bi-shield-check" aria-hidden="true"></i><span>Recovery codes</span></a>
</nav>

@include('partials.device-usage-settings')
<section class="adm-info-card adm-security-card" id="admSecuritySection" aria-labelledby="admSecuritySectionTitle">
            <div class="adm-info-card-head">
                <div class="adm-info-card-icon"><i class="bi bi-shield-lock-fill"></i></div>
                <div><h2 class="adm-info-card-title" id="admSecuritySectionTitle">Email, phone &amp; password</h2><div class="adm-info-card-sub">Update your contact details, sign-in, and recovery methods</div></div>
            </div>
            <div class="adm-info-card-body adm-security-card-grid">

                <!-- Change Email via OTP -->
                <section class="adm-sec-block" id="admEmailSection" aria-labelledby="admEmailSectionTitle">
                    <h3 class="adm-sec-heading" id="admEmailSectionTitle">Email address</h3>

                    <div id="admEmailStep1">
                        <div class="adm-email-chip">
                            <i class="bi bi-envelope-fill" style="color:var(--af-rose);"></i>
                            <span>{{ $user->email }}</span>
                        </div>
                        <div style="margin-bottom:12px;">
                            <label class="adm-form-label" for="admInputNewEmail">New Email Address (where OTP will be sent)</label>
                            <input type="email" id="admInputNewEmail" class="adm-input" placeholder="Enter new email (e.g. yourname@gmail.com)">
                        </div>
                        <p class="adm-sec-help">
                            A 6-digit security code will be sent to this email address to verify ownership before updating.
                        </p>
                        <button type="button" onclick="admRequestEmailOtp()" id="admSendEmailOtpBtn" class="adm-save-btn">
                            <i class="bi bi-send-fill me-2"></i>Send Verification OTP
                        </button>
                    </div>

                    <div id="admEmailStep2" style="display:none;">
                        <div class="adm-otp-notice" role="status" aria-live="polite">
                            <i class="bi bi-envelope-check me-2"></i>OTP sent to <strong id="admEmailSentDest">{{ $user->email }}</strong>
                        </div>
                        <form action="{{ route('otp.email.change') }}" method="POST">
                            @csrf
                            <label class="adm-form-label" for="aed1">Enter 6-digit code</label>
                            <div class="adm-otp-grid" role="group" aria-label="Email verification code">
                                @for($j=1;$j<=6;$j++)
                                <input type="text" class="adm-email-otp-digit" maxlength="{{ $j === 1 ? 6 : 1 }}" inputmode="numeric" autocomplete="{{ $j === 1 ? 'one-time-code' : 'off' }}" id="aed{{$j}}" aria-label="Email verification code digit {{$j}}">
                                @endfor
                            </div>
                            <p class="adm-field-hint">Enter the code from your email. You can paste all 6 digits.</p>
                            <input type="hidden" name="otp" id="admEmailOtpHidden">
                            <div class="mb-3">
                                <label class="adm-form-label" for="admConfirmNewEmailInput">New Email Address</label>
                                <input type="email" name="new_email" id="admConfirmNewEmailInput" class="adm-input" placeholder="name@gmail.com" required>
                            </div>
                            <div class="mb-3">
                                <label class="adm-form-label" for="admEmailCurrentPassword">Current Password</label>
                                <input type="password" name="current_password" id="admEmailCurrentPassword" class="adm-input" placeholder="Enter your current password to confirm" autocomplete="current-password" required>
                            </div>
                            <div style="display:flex;gap:10px;">
                                <button type="button" onclick="admCancelEmailOtp()" class="adm-cancel-btn">Cancel</button>
                                <button type="submit" class="adm-save-btn" style="flex:1;" onclick="admCollectEmailOtp()"><i class="bi bi-check2 me-2"></i>Change Email</button>
                            </div>
                        </form>
                    </div>
                </section>

                <!-- OTP Password Change -->
                <section class="adm-sec-block" id="admPhoneSection" aria-labelledby="admPhoneSectionTitle">
                    <h3 class="adm-sec-heading" id="admPhoneSectionTitle">Phone number</h3>
                    @include('partials.phone-number-form', ['labelClass' => 'adm-form-label', 'inputClass' => 'adm-input', 'buttonClass' => 'adm-save-btn'])
                </section>

                <section class="adm-sec-block" id="admPasswordSection" aria-labelledby="admPasswordSectionTitle">
                    <h3 class="adm-sec-heading" id="admPasswordSectionTitle">Password</h3>
                    <div id="admOtpStep1">
                        <p class="adm-sec-help">
                            We'll send a 6-digit OTP to <strong>{{ $user->email }}</strong> to verify it's you.
                        </p>
                        <button type="button" onclick="admRequestOtp()" id="admSendOtpBtn" class="adm-save-btn">
                            <i class="bi bi-send-fill me-2"></i>Send OTP to Email
                        </button>
                    </div>
                    <div id="admOtpStep2" style="display:none;">
                        <div class="adm-otp-notice" role="status" aria-live="polite">
                            <i class="bi bi-check-circle me-2" aria-hidden="true"></i>OTP sent to {{ $user->email }}
                        </div>
                        <form action="{{ route('otp.change') }}" method="POST">
                            @csrf
                            <label class="adm-form-label" for="ad1">Enter 6-digit code</label>
                            <div class="adm-otp-grid" role="group" aria-label="Password verification code">
                                @for($i=1;$i<=6;$i++)
                                <input type="text" class="adm-otp-digit" maxlength="{{ $i === 1 ? 6 : 1 }}" inputmode="numeric" autocomplete="{{ $i === 1 ? 'one-time-code' : 'off' }}" id="ad{{$i}}" aria-label="Password verification code digit {{$i}}">
                                @endfor
                            </div>
                            <p class="adm-field-hint">Enter the code from your email. You can paste all 6 digits.</p>
                            <input type="hidden" name="otp" id="admOtpHidden">
                            <div class="mb-3">
                                <label class="adm-form-label" for="apw1">New Password</label>
                                <div class="pw-wrap">
                                    <input type="password" name="password" id="apw1" class="adm-form-input" placeholder="12+ chars, mixed case, number, symbol" minlength="12" required>
                                    <button type="button" class="eye-btn" onclick="togglePw('apw1',this,event)" data-toggle-password="apw1" aria-controls="apw1" aria-label="Show password" title="Show password" aria-pressed="false"><i class="bi bi-eye-slash"></i></button>
                                </div>
                                <p class="adm-field-hint">Use at least 12 characters, including uppercase and lowercase letters, a number, and a symbol.</p>
                            </div>
                            <div class="mb-4">
                                <label class="adm-form-label" for="apw2">Confirm Password</label>
                                <div class="pw-wrap">
                                    <input type="password" name="password_confirmation" id="apw2" class="adm-form-input" placeholder="Repeat new password" minlength="12" required>
                                    <button type="button" class="eye-btn" onclick="togglePw('apw2',this,event)" data-toggle-password="apw2" aria-controls="apw2" aria-label="Show password confirmation" title="Show password confirmation" aria-pressed="false"><i class="bi bi-eye-slash"></i></button>
                                </div>
                            </div>
                            <div style="display:flex;gap:10px;">
                                <button type="button" onclick="admCancelOtp()" class="adm-cancel-btn">Cancel</button>
                                <button type="submit" class="adm-save-btn" style="flex:1;" onclick="admCollectOtp()"><i class="bi bi-check2 me-2"></i>Change Password</button>
                            </div>
                        </form>
                    </div>
                </section>

                <!-- Device biometrics -->
                <section class="adm-sec-block" id="admPasskeysSection" aria-labelledby="admPasskeysSectionTitle">
                    <h3 class="adm-sec-heading" id="admPasskeysSectionTitle">Fingerprint &amp; face registration</h3>

                    <div id="webauthnUnsupported" role="status" style="display:none;background:var(--af-danger-bg);border:1px solid var(--af-danger-border);color:var(--af-danger);border-radius:12px;padding:13px 16px;font-size:.84rem;margin-bottom:14px;">
                        <div style="display:flex;align-items:flex-start;gap:10px;">
                            <i class="bi bi-exclamation-triangle" style="font-size:1.1rem;flex-shrink:0;margin-top:2px;"></i>
                            <div id="webauthnUnsupportedMsg" style="font-size:.8rem;line-height:1.4;">
                                Fingerprint or face sign-in is unavailable on this device.
                            </div>
                        </div>
                    </div>

                    <div style="margin-bottom:14px;">
                        <div id="deviceList">
                            <div style="text-align:center;padding:16px;color:var(--af-text-muted);font-size:.84rem;background:var(--af-surface-2);border-radius:10px;border:1px dashed var(--af-border-strong);" id="noDevices">
                                <i class="bi bi-shield-lock" style="font-size:1.7rem;display:block;margin-bottom:6px;opacity:.55;color:var(--af-rose);"></i>
                                No biometric sign-in registered yet.
                            </div>
                        </div>
                    </div>

                    <button type="button" onclick="registerDevicePasskey()" id="registerFpBtn" disabled class="adm-save-btn" style="background:linear-gradient(135deg,#059669,#10b981);border-color:rgba(52,211,153,0.4);color:#ffffff;">
                        <i class="bi bi-shield-lock me-2"></i>Register device biometrics
                    </button>
                    <div id="fpMessage" style="margin-top:12px;font-size:.82rem;display:none;"></div>
                </section>

                <!-- Recovery Codes -->
                <section class="adm-sec-block adm-recovery-settings-card" id="admRecoverySection" aria-labelledby="admRecoverySectionTitle">
                    <h3 class="adm-sec-heading" id="admRecoverySectionTitle">Recovery codes</h3>
                    <p class="adm-sec-help">
                        Recovery codes can be used to log in if you lose access to your email or device biometrics.
                    </p>
                    <button type="button" onclick="generateRecoveryCodes()" id="generateCodesBtn" class="adm-save-btn" style="background:linear-gradient(135deg,#b45309,#92400e);border-color:rgba(251,191,36,0.4);color:#ffffff;">
                        <i class="bi bi-key-fill me-2"></i>Generate Recovery Codes
                    </button>

                    <div id="recoveryCodesList" style="display:none;margin-top:14px;background:var(--af-surface-2);border:1px solid var(--af-border);border-radius:10px;padding:14px;">
                        <div style="font-size:.85rem;font-weight:600;color:var(--af-danger);margin-bottom:10px;">
                            <i class="bi bi-exclamation-triangle-fill me-2"></i>Save these codes in a safe place. They will not be shown again.
                        </div>
                        <div id="codesContainer" style="display:flex;flex-wrap:wrap;gap:8px;">
                            <!-- Codes will be injected here -->
                        </div>
                    </div>
                </section>

            </div>
        </section>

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
    const resetBtn = () => {
        btn.disabled = false;
        btn.innerHTML = '<i class="bi bi-send-fill me-2"></i>Send OTP to Email';
    };
    btn.disabled = true;
    btn.innerHTML = '<i class="bi bi-hourglass-split me-2"></i>Sending...';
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
            window.showAfToast?.(data.message || 'Failed to send OTP.', 'error');
        }
    }).catch(() => {
        resetBtn();
        window.showAfToast?.('Network error while sending OTP. Please try again.', 'error');
    });
}

function admCancelOtp() {
    const btn = document.getElementById('admSendOtpBtn');
    if (btn) {
        btn.disabled = false;
        btn.innerHTML = '<i class="bi bi-send-fill me-2"></i>Send OTP to Email';
    }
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
    const resetEmailBtn = () => {
        btn.disabled = false;
        btn.innerHTML = '<i class="bi bi-send-fill me-2"></i>Send Verification OTP';
    };
    btn.disabled = true;
    btn.innerHTML = '<i class="bi bi-hourglass-split me-2"></i>Sending...';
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
            window.showAfToast?.(data.message || 'Failed to send OTP.', 'error');
        }
    }).catch(() => {
        resetEmailBtn();
        window.showAfToast?.('Network error. Please try again.', 'error');
    });
}

function admCancelEmailOtp() {
    const btn = document.getElementById('admSendEmailOtpBtn');
    if (btn) {
        btn.disabled = false;
        btn.innerHTML = '<i class="bi bi-send-fill me-2"></i>Send Verification OTP';
    }
    document.getElementById('admEmailStep1').style.display = 'block';
    document.getElementById('admEmailStep2').style.display = 'none';
    admEmailDigits.forEach(d => d.value = '');
}

async function generateRecoveryCodes() {
    const confirmed = await (window.afConfirm
        ? window.afConfirm('Generating new recovery codes will invalidate all your existing codes.', {
            title: 'Generate recovery codes',
            confirmLabel: 'Generate codes',
            tone: 'primary',
        })
        : Promise.resolve(true));
    if (!confirmed) return;
    const authorization = await window.requestBiometricAuthorization('create new recovery codes', 'recovery.generate');
    if (!authorization) return;

    const btn = document.getElementById('generateCodesBtn');
    const originalText = btn.innerHTML;
    btn.disabled = true;
    btn.innerHTML = '<span class="spinner-border spinner-border-sm me-2"></span>Generating...';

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
            window.showAfToast?.('New recovery codes generated. Save them in a safe place now.', 'success', 5500);
        } else {
            window.showAfToast?.(data.message || 'Failed to generate recovery codes.', 'error');
        }
    })
    .catch(() => {
        btn.disabled = false;
        btn.innerHTML = originalText;
        window.showAfToast?.('Network error. Please try again.', 'error');
    });
}

// Passkey device loading & revocation handled centrally by partials.profile-device-passkey-capability.
</script>
@endsection
