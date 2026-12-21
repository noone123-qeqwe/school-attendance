@extends('layouts.app')
@section('portal-title', 'Verify Code')

@push('styles')
<link rel="stylesheet" href="{{ asset('css/auth-recovery.css') }}?v={{ filemtime(public_path('css/auth-recovery.css')) }}">
@endpush

@section('content')
<div class="otp-wrapper">
    <div class="otp-card">
        @if($purpose === 'forgot_password')
        <div class="recovery-stepper" aria-label="Account recovery progress">
            <div class="recovery-step is-done">
                <span class="recovery-step-num">&#10003;</span>
                <span>Account</span>
            </div>
            <div class="recovery-step is-active" aria-current="step">
                <span class="recovery-step-num">2</span>
                <span>Verify</span>
            </div>
            <div class="recovery-step">
                <span class="recovery-step-num">3</span>
                <span>Reset</span>
            </div>
        </div>
        @endif

        <div class="text-center mb-3">
            @php
                $effectiveIdentifier = $identifier ?? session('otp_identifier') ?? old('identifier', old('email', ''));
                $displayEmail = $maskedEmail ?? session('otp_masked_email') ?? '';
            @endphp

            <div class="otp-icon" aria-hidden="true">
                <svg width="26" height="26" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/><path d="m9 12 2 2 4-4"/></svg>
            </div>

            @if($purpose === 'forgot_password')
            <div class="otp-sent-box">
                <div class="otp-sent-heading">
                    <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><polyline points="20 6 9 17 4 12"/></svg>
                    <span>Verification Code Sent</span>
                </div>
                <div class="otp-sent-target">
                    Sent to <strong>{{ $displayEmail ?: $effectiveIdentifier }}</strong>
                </div>
            </div>
            <h1 class="reset-title">Enter Verification Code</h1>
            <p class="reset-subtitle">Enter the 6-digit code sent to your registered email.</p>
            @else
            <h1 class="reset-title">Verify Your Email</h1>
            <p class="reset-subtitle">
                We sent a 6-digit verification code to
                @if(!empty($displayEmail))
                    <strong style="color:var(--oc-text); word-break:break-all;">{{ $displayEmail }}</strong>
                @elseif(!empty($effectiveIdentifier))
                    <strong style="color:var(--oc-text); word-break:break-all;">{{ $effectiveIdentifier }}</strong>
                @else
                    your email address
                @endif
            </p>
            @endif
            <div class="otp-spam-hint">
                <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="flex-shrink:0;" aria-hidden="true"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>
                <span>Check your <strong>Spam / Junk</strong> folder if the email doesn’t appear in your inbox.</span>
            </div>
        </div>

        <div id="verify-alert" class="alert-err" style="display:none;"></div>
        <div id="verify-success" class="alert-success-inline" style="display:none;"></div>

        @if(session('info'))
        <div class="alert-info"><i class="bi bi-info-circle me-2"></i>{{ session('info') }}</div>
        @endif
        @if($errors->any())
        <div class="alert-err" id="server-alert-err"><i class="bi bi-exclamation-circle me-2"></i>{{ $errors->first() }}</div>
        @endif

        <form method="POST" action="{{ route('otp.verify') }}" id="otpForm" novalidate>
            @csrf
            <input type="hidden" name="purpose" value="{{ $purpose }}">
            <input type="hidden" name="identifier" id="identifierInput" value="{{ $effectiveIdentifier }}">
            <input type="hidden" name="otp" id="otpHidden" value="{{ old('otp', '') }}">

            @if(empty($effectiveIdentifier))
            <div class="field-input-group">
                <label class="field-label" for="identifierVisible">Email Address</label>
                <div class="field-input-wrap">
                    <span class="field-icon" aria-hidden="true">
                        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect width="20" height="16" x="2" y="4" rx="2"/><path d="m22 7-8.97 5.7a1.94 1.94 0 0 1-2.06 0L2 7"/></svg>
                    </span>
                    <input type="email" class="field-input has-leading-icon" id="identifierVisible" placeholder="Enter your email address" value="{{ old('email', old('identifier')) }}" autocomplete="email" required>
                </div>
            </div>
            @endif

            <!-- 6 digit boxes (Auto-centered & Responsive) -->
            <div class="otp-inputs" id="otpInputsContainer" title="Click anywhere to enter code">
                @php
                    $oldOtpDigits = str_split(substr((string)old('otp', ''), 0, 6));
                @endphp
                @for($i = 0; $i < 6; $i++)
                <input type="text"
                       name="otp_digits[]"
                       class="otp-digit {{ !empty($oldOtpDigits[$i]) ? 'filled' : '' }}"
                       maxlength="1"
                       inputmode="numeric"
                       pattern="[0-9]*"
                       id="d{{ $i + 1 }}"
                       data-index="{{ $i }}"
                       value="{{ $oldOtpDigits[$i] ?? '' }}"
                       autocomplete="{{ $i === 0 ? 'one-time-code' : 'off' }}"
                       aria-label="OTP Digit {{ $i + 1 }}">
                @endfor
            </div>

            <div class="otp-expiry-row">
                Code expires in <span id="expiry-timer" class="otp-expiry-timer">10:00</span>
            </div>

            <button type="submit" class="submit-btn" id="verifyBtn">
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><polyline points="20 6 9 17 4 12"/></svg>
                <span>Verify Code</span>
            </button>
        </form>

        <div class="recovery-divider-block">
            <p class="recovery-muted-note">Didn’t receive the code?</p>
            <button type="button" class="recovery-btn-ghost" id="btn-resend-forgot">
                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M21 12a9 9 0 1 1-9-9c2.52 0 4.93 1 6.74 2.74L21 8"/><path d="M21 3v5h-5"/></svg>
                <span>Resend Code</span>
            </button>
            <div id="resend-cooldown-text" class="recovery-cooldown" style="display:none;">
                Resend available in <span id="resend-seconds" style="font-weight:700;">30</span> seconds
            </div>
        </div>

        <div class="resend-link">
            <a class="recovery-back" href="{{ route('login') }}"><x-back-arrow /> Back to Sign In</a>
        </div>

        <div class="recovery-legal-footer">
            <a href="{{ route('privacy') }}" target="_blank">Privacy Policy</a>
            <span class="recovery-legal-sep" aria-hidden="true">&middot;</span>
            <a href="{{ route('terms') }}" target="_blank">Terms &amp; Conditions</a>
        </div>
    </div>
</div>

<script @cspNonce>
(function() {
    const digits = Array.from(document.querySelectorAll('.otp-digit'));
    const otpHidden = document.getElementById('otpHidden');
    const otpContainer = document.getElementById('otpInputsContainer');
    const otpForm = document.getElementById('otpForm');
    const verifyBtn = document.getElementById('verifyBtn');
    const resendBtn = document.getElementById('btn-resend-forgot');
    const identifierVisible = document.getElementById('identifierVisible');
    const identifierInput = document.getElementById('identifierInput');

    function getCombinedOtp() {
        return digits.map(d => d.value.trim()).join('');
    }

    function syncOtp() {
        const combined = getCombinedOtp();
        if (otpHidden) {
            otpHidden.value = combined;
        }
        digits.forEach(d => {
            if (d.value.trim().length > 0) {
                d.classList.add('filled');
            } else {
                d.classList.remove('filled');
            }
        });
        return combined;
    }

    // Container click -> focus first empty box or the last box
    if (otpContainer) {
        otpContainer.addEventListener('click', function(e) {
            if (e.target.classList.contains('otp-digit')) return;
            const firstEmpty = digits.find(d => !d.value.trim());
            if (firstEmpty) {
                firstEmpty.focus();
                firstEmpty.select();
            } else if (digits.length > 0) {
                digits[digits.length - 1].focus();
                digits[digits.length - 1].select();
            }
        });
    }

    function distributeCode(code, startIdx = 0) {
        const chars = code.replace(/\D/g, '').slice(0, 6).split('');
        chars.forEach((ch, idx) => {
            const targetIdx = startIdx + idx;
            if (targetIdx < digits.length) {
                digits[targetIdx].value = ch;
            }
        });
        syncOtp();
        hideVerifyAlerts();

        const nextEmpty = digits.find(d => !d.value.trim());
        if (nextEmpty) {
            nextEmpty.focus();
            nextEmpty.select();
        } else if (digits.length > 0) {
            digits[digits.length - 1].focus();
            digits[digits.length - 1].select();
        }
    }

    digits.forEach((input, idx) => {
        input.addEventListener('focus', function() {
            this.select();
        });

        input.addEventListener('input', function(e) {
            const clean = this.value.replace(/\D/g, '');
            if (clean.length > 1) {
                distributeCode(clean, idx);
                return;
            }
            this.value = clean;
            syncOtp();
            hideVerifyAlerts();
            if (clean && idx < digits.length - 1) {
                digits[idx + 1].focus();
                digits[idx + 1].select();
            }
        });

        input.addEventListener('keydown', function(e) {
            if (e.key === 'Backspace') {
                if (!this.value && idx > 0) {
                    e.preventDefault();
                    digits[idx - 1].value = '';
                    digits[idx - 1].focus();
                    syncOtp();
                } else {
                    setTimeout(syncOtp, 0);
                }
            } else if (e.key === 'ArrowLeft' && idx > 0) {
                e.preventDefault();
                digits[idx - 1].focus();
                digits[idx - 1].select();
            } else if (e.key === 'ArrowRight' && idx < digits.length - 1) {
                e.preventDefault();
                digits[idx + 1].focus();
                digits[idx + 1].select();
            } else if (e.key === 'Delete') {
                this.value = '';
                syncOtp();
            }
        });

        input.addEventListener('paste', function(e) {
            e.preventDefault();
            const pasteData = (e.clipboardData || window.clipboardData)?.getData('text') || '';
            const pinMatch = pasteData.match(/(?:code|pin|otp)[:\s#\-_]*([0-9]{6})\b/i) ||
                             pasteData.match(/\b([0-9]{6})\b/) ||
                             pasteData.match(/([0-9]{3})[\s\-_]+([0-9]{3})/);
            let cleanPaste = '';
            if (pinMatch) {
                cleanPaste = pinMatch[1] ? (pinMatch[2] ? pinMatch[1] + pinMatch[2] : pinMatch[1]) : pinMatch[0].replace(/\D/g, '');
            } else {
                cleanPaste = pasteData.replace(/\D/g, '').slice(0, 6);
            }
            if (cleanPaste) {
                distributeCode(cleanPaste, 0);
            }
        });
    });

    if (identifierVisible && identifierInput) {
        identifierVisible.addEventListener('input', function() {
            identifierInput.value = this.value.trim();
        });
    }

    let isSubmitting = false;

    if (otpForm) {
        otpForm.addEventListener('submit', function(e) {
            const otp = syncOtp();

            if (identifierVisible && !identifierInput.value.trim()) {
                e.preventDefault();
                showVerifyError('Please enter your email address.');
                identifierVisible.focus();
                return false;
            }

            if (otp.length === 0) {
                e.preventDefault();
                showVerifyError('Please enter your 6-digit verification code.');
                digits[0].focus();
                return false;
            }

            if (otp.length < 6) {
                e.preventDefault();
                showVerifyError('Please enter all 6 digits of your verification code.');
                const firstEmpty = digits.find(d => !d.value.trim()) || digits[0];
                firstEmpty.focus();
                return false;
            }

            if (isSubmitting) {
                e.preventDefault();
                return false;
            }

            isSubmitting = true;
            if (verifyBtn) {
                verifyBtn.disabled = true;
                verifyBtn.innerHTML = '<span class="spinner-border spinner-border-sm me-2" role="status" aria-hidden="true"></span>VERIFYING...';
            }
        });
    }

    function hideVerifyAlerts() {
        const errEl = document.getElementById('verify-alert');
        if (errEl) errEl.style.display = 'none';
        const srvErr = document.getElementById('server-alert-err');
        if (srvErr) srvErr.style.display = 'none';
    }

    function showVerifyError(msg) {
        const errEl = document.getElementById('verify-alert');
        const succEl = document.getElementById('verify-success');
        if (succEl) succEl.style.display = 'none';
        const srvErr = document.getElementById('server-alert-err');
        if (srvErr) srvErr.style.display = 'none';
        if (!errEl) return;
        errEl.replaceChildren();
        const icon = document.createElement('i');
        icon.className = 'bi bi-exclamation-circle me-2';
        errEl.appendChild(icon);
        errEl.appendChild(document.createTextNode(String(msg ?? '')));
        errEl.style.display = 'block';
    }

    function showVerifySuccess(msg) {
        const errEl = document.getElementById('verify-alert');
        const succEl = document.getElementById('verify-success');
        if (errEl) errEl.style.display = 'none';
        const srvErr = document.getElementById('server-alert-err');
        if (srvErr) srvErr.style.display = 'none';
        if (!succEl) return;
        succEl.replaceChildren();
        const icon = document.createElement('i');
        icon.className = 'bi bi-check-circle me-2';
        succEl.appendChild(icon);
        succEl.appendChild(document.createTextNode(String(msg ?? '')));
        succEl.style.display = 'block';
    }

    // ── Resend OTP Handling ──
    let isResending = false;
    let cooldownInterval;

    function startResendCooldown(seconds = 30) {
        clearInterval(cooldownInterval);
        const cooldownText = document.getElementById('resend-cooldown-text');
        const secondsSpan = document.getElementById('resend-seconds');
        if (!resendBtn || !cooldownText || !secondsSpan) return;

        resendBtn.disabled = true;
        cooldownText.style.display = 'block';
        let remaining = seconds;
        secondsSpan.textContent = remaining;

        cooldownInterval = setInterval(() => {
            remaining--;
            if (remaining <= 0) {
                clearInterval(cooldownInterval);
                resendBtn.disabled = false;
                cooldownText.style.display = 'none';
            } else {
                secondsSpan.textContent = remaining;
            }
        }, 1000);
    }

    if (resendBtn) {
        resendBtn.addEventListener('click', function(e) {
            e.preventDefault();
            if (isResending) return;

            const identifier = (identifierInput ? identifierInput.value : '') ||
                               (identifierVisible ? identifierVisible.value : '');
            if (!identifier.trim()) {
                showVerifyError('Please specify your registered email or identifier.');
                if (identifierVisible) identifierVisible.focus();
                return;
            }

            const requestId = (typeof crypto !== 'undefined' && crypto.randomUUID)
                ? crypto.randomUUID()
                : 'req_' + Date.now() + '_' + Math.random().toString(36).substring(2, 9);

            isResending = true;
            const originalHtml = resendBtn.innerHTML;
            resendBtn.disabled = true;
            resendBtn.innerHTML = '<span class="spinner-border spinner-border-sm me-1" role="status" aria-hidden="true"></span> Sending...';

            fetch('{{ route("otp.forgot.resend") }}', {
                method: 'POST',
                headers: {
                    'X-CSRF-TOKEN': '{{ csrf_token() }}',
                    'X-Request-Id': requestId,
                    'Content-Type': 'application/json',
                    'Accept': 'application/json'
                },
                body: JSON.stringify({ identifier: identifier.trim(), request_id: requestId, is_resend: true })
            }).then(async r => {
                const isJson = r.headers.get('content-type')?.includes('application/json');
                const data = isJson ? await r.json() : null;
                if (!r.ok) {
                    const retrySecs = data ? (data.retryAfter || data.retry_after || data.cooldown) : null;
                    let errorMsg = data && data.message ? data.message : 'Unable to send verification code. Please try again.';
                    if (r.status === 429 && retrySecs) {
                        errorMsg = `Please wait ${retrySecs} seconds before requesting another code.`;
                    }
                    const err = new Error(errorMsg);
                    err.status = r.status;
                    err.cooldown = retrySecs;
                    throw err;
                }
                return data;
            }).then(data => {
                isResending = false;
                resendBtn.innerHTML = originalHtml;
                if (data.success) {
                    showVerifySuccess('A new verification code has been sent.');
                    startExpiryTimer(600);
                    startResendCooldown(data.cooldown || data.retryAfter || 30);
                    digits.forEach(d => { d.value = ''; d.classList.remove('filled'); });
                    syncOtp();
                    digits[0].focus();
                } else {
                    resendBtn.disabled = false;
                    showVerifyError(data.message || 'Unable to send verification code. Please try again.');
                }
            }).catch(err => {
                isResending = false;
                resendBtn.innerHTML = originalHtml;
                showVerifyError(err.message || 'Unable to send verification code. Please try again.');
                if (err.cooldown) {
                    startResendCooldown(err.cooldown);
                } else {
                    resendBtn.disabled = false;
                }
            });
        });
    }

    // ── 10-Minute Expiry Timer ──
    let expiryInterval;
    function startExpiryTimer(duration = 600) {
        clearInterval(expiryInterval);
        let time = duration;
        const display = document.getElementById('expiry-timer');
        if (!display) return;
        display.style.color = '#D8BEC4';
        const update = () => {
            const m = Math.floor(time / 60);
            const s = time % 60;
            display.textContent = m + ':' + (s < 10 ? '0' : '') + s;
        };
        update();
        expiryInterval = setInterval(() => {
            time--;
            if (time < 0) {
                clearInterval(expiryInterval);
                display.textContent = 'Expired';
                display.style.color = '#F07184';
            } else {
                update();
            }
        }, 1000);
    }

    // Initial setup
    syncOtp();
    const firstEmpty = digits.find(d => !d.value.trim()) || digits[0];
    firstEmpty.focus();
    startExpiryTimer(600);
    startResendCooldown(30);
})();
</script>
@endsection
