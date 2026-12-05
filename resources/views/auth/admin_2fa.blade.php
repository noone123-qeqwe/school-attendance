@extends('layouts.app')

@section('page-title', 'Admin Authentication')

@section('content')
<div class="af-gate-card-wrap">
    <section class="af-card af-gate-card" aria-labelledby="admin2faTitle">
        <div class="af-gate-head">
            <div class="af-gate-icon" aria-hidden="true">
                <i class="bi bi-shield-lock-fill"></i>
            </div>
            <h1 id="admin2faTitle" class="af-gate-title">Admin Authentication</h1>
            <p class="af-gate-sub">
                Enter the 6-digit security code sent to your email to unlock the Admin Portal.
                <span class="af-gate-hint">Check your <strong>Spam / Junk folder</strong> if it does not arrive in your inbox.</span>
            </p>
        </div>

        @if(app()->environment('local', 'testing') && session('dev_otp'))
        <div id="adminDevOtpBanner" class="af-gate-dev-banner">
            <div class="af-gate-dev-label">
                <i class="bi bi-code-slash" aria-hidden="true"></i> Local Dev 2FA OTP
            </div>
            <div id="adminDevOtpCode" class="af-gate-dev-code">{{ session('dev_otp') }}</div>
            <button type="button" id="adminDevOtpBtn" class="af-btn af-btn-ghost is-sm" data-autofill-otp="{{ session('dev_otp') }}">
                <i class="bi bi-box-arrow-in-down" aria-hidden="true"></i> Click to Autofill
            </button>
        </div>
        @else
        <div id="adminDevOtpBanner" class="af-gate-dev-banner" hidden>
            <div class="af-gate-dev-label">
                <i class="bi bi-code-slash" aria-hidden="true"></i> Local Dev 2FA OTP
            </div>
            <div id="adminDevOtpCode" class="af-gate-dev-code"></div>
            <button type="button" id="adminDevOtpBtn" class="af-btn af-btn-ghost is-sm">
                <i class="bi bi-box-arrow-in-down" aria-hidden="true"></i> Click to Autofill
            </button>
        </div>
        @endif

        @isset($emailError)
            @if($emailError)
                <div class="af-flash-banner is-error" role="alert" data-alert-required>
                    <i class="bi bi-envelope-x" aria-hidden="true"></i>
                    <span>{{ $emailError }}</span>
                </div>
            @endif
        @else
            @if(session('info'))
                <div class="af-flash-banner is-info" role="status">
                    <i class="bi bi-info-circle" aria-hidden="true"></i>
                    <span>{{ session('info') }}</span>
                </div>
            @endif
        @endisset

        @if($errors->any())
            <div class="af-flash-banner is-error" role="alert" data-alert-required>
                <i class="bi bi-exclamation-circle" aria-hidden="true"></i>
                <span>{{ $errors->first() }}</span>
            </div>
        @endif

        <div id="resendAlert" class="af-flash-banner is-info" role="status" hidden></div>

        <form method="POST" action="{{ route('admin.2fa.verify') }}" id="otpForm">
            @csrf
            <input type="hidden" name="otp" id="otpHidden">

            <div class="af-otp-inputs" role="group" aria-label="6-digit verification code">
                @for($i = 1; $i <= 6; $i++)
                    <input type="text"
                           name="otp_digits[]"
                           class="af-otp-digit"
                           maxlength="1"
                           inputmode="numeric"
                           pattern="[0-9]"
                           id="d{{ $i }}"
                           aria-label="Digit {{ $i }} of 6"
                           autocomplete="{{ $i === 1 ? 'one-time-code' : 'off' }}">
                @endfor
            </div>

            <button type="submit" class="af-btn af-btn-primary af-btn-full af-gate-submit">
                <i class="bi bi-check2-circle" aria-hidden="true"></i>
                <span>Verify &amp; Continue</span>
            </button>
        </form>

        <div class="af-gate-foot">
            <span>Didn't receive a code?</span>
            <form action="{{ route('admin.2fa.resend') }}" method="POST" id="resendForm" style="display:inline;margin:0;">
                @csrf
                <button type="button" id="resendBtn" class="af-link" style="background:none;border:0;padding:0;cursor:pointer;">Resend Code</button>
            </form>
        </div>

        <div class="af-gate-signout">
            <form method="POST" action="{{ route('logout') }}" style="margin:0;">
                @csrf
                <button type="submit" class="af-btn af-btn-ghost is-sm">Sign out and use another account</button>
            </form>
        </div>
    </section>
</div>

<script @cspNonce>
(function () {
    const digits = Array.from(document.querySelectorAll('.af-otp-digit'));
    const otpHidden = document.getElementById('otpHidden');
    const otpForm = document.getElementById('otpForm');
    const resendBtn = document.getElementById('resendBtn');
    const resendAlert = document.getElementById('resendAlert');
    const devBtn = document.getElementById('adminDevOtpBtn');

    function updateHidden() {
        if (otpHidden) {
            otpHidden.value = digits.map((d) => d.value).join('');
        }
    }

    function autofillAdminOtp(code) {
        if (!code) return;
        const clean = String(code).replace(/\D/g, '').slice(0, 6);
        clean.split('').forEach((ch, idx) => {
            if (digits[idx]) digits[idx].value = ch;
        });
        updateHidden();
        if (digits[5]) digits[5].focus();
    }

    window.autofillAdminOtp = autofillAdminOtp;

    if (devBtn) {
        devBtn.addEventListener('click', () => {
            const preset = devBtn.getAttribute('data-autofill-otp') || document.getElementById('adminDevOtpCode')?.textContent || '';
            autofillAdminOtp(preset.trim());
        });
    }

    function showBanner(message, tone) {
        if (!resendAlert) return;
        resendAlert.hidden = false;
        resendAlert.className = 'af-flash-banner ' + (tone === 'error' ? 'is-error' : 'is-info');
        resendAlert.textContent = '';
        const icon = document.createElement('i');
        icon.className = tone === 'error' ? 'bi bi-exclamation-circle' : 'bi bi-info-circle';
        icon.setAttribute('aria-hidden', 'true');
        const span = document.createElement('span');
        span.textContent = String(message || '');
        resendAlert.append(icon, span);
    }

    digits.forEach((input, idx) => {
        input.addEventListener('input', (e) => {
            const clean = e.target.value.replace(/\D/g, '');
            if (clean.length > 1) {
                autofillAdminOtp(clean);
                return;
            }
            e.target.value = clean;
            if (e.target.value && idx < digits.length - 1) digits[idx + 1].focus();
            updateHidden();
        });
        input.addEventListener('keydown', (e) => {
            if (e.key === 'Backspace' && !e.target.value && idx > 0) digits[idx - 1].focus();
        });
        input.addEventListener('paste', (e) => {
            const paste = (e.clipboardData || window.clipboardData).getData('text').replace(/\D/g, '').slice(0, 6);
            autofillAdminOtp(paste);
            e.preventDefault();
        });
    });

    if (otpForm) {
        otpForm.addEventListener('submit', (e) => {
            updateHidden();
            if (!otpHidden || otpHidden.value.length !== 6) {
                e.preventDefault();
                showBanner('Please enter all 6 digits of your verification code.', 'error');
                const firstEmpty = digits.find((d) => !d.value) || digits[0];
                firstEmpty?.focus();
            }
        });
    }

    digits[0]?.focus();

    if (resendBtn) {
        resendBtn.addEventListener('click', async function (e) {
            e.preventDefault();
            resendBtn.disabled = true;
            resendBtn.textContent = 'Sending…';
            try {
                const csrf = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '{{ csrf_token() }}';
                const response = await fetch('{{ route("admin.2fa.resend") }}', {
                    method: 'POST',
                    headers: { 'X-CSRF-TOKEN': csrf, 'Accept': 'application/json' },
                    credentials: 'same-origin',
                });
                const data = await response.json().catch(() => ({}));
                showBanner(data.message || (response.ok ? 'A new verification code has been sent.' : 'Unable to resend verification code.'), response.ok && data.success !== false ? 'info' : 'error');

                if (data.success) {
                    const devBanner = document.getElementById('adminDevOtpBanner');
                    const devCode = document.getElementById('adminDevOtpCode');
                    if (data.dev_otp && devBanner && devCode) {
                        devCode.textContent = String(data.dev_otp);
                        if (devBtn) devBtn.setAttribute('data-autofill-otp', String(data.dev_otp));
                        devBanner.hidden = false;
                    }
                    let count = 60;
                    const timer = setInterval(() => {
                        count--;
                        resendBtn.textContent = `Resend in ${count}s`;
                        if (count <= 0) {
                            clearInterval(timer);
                            resendBtn.disabled = false;
                            resendBtn.textContent = 'Resend Code';
                        }
                    }, 1000);
                } else {
                    resendBtn.disabled = false;
                    resendBtn.textContent = 'Resend Code';
                }
            } catch (err) {
                showBanner('Network error while resending code. Please try again.', 'error');
                resendBtn.disabled = false;
                resendBtn.textContent = 'Resend Code';
            }
        });
    }
})();
</script>
@endsection
