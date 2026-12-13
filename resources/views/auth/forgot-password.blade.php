@extends('layouts.app')
@section('portal-title', 'Account Recovery')

@push('styles')
<link rel="stylesheet" href="{{ asset('css/auth-recovery.css') }}?v={{ filemtime(public_path('css/auth-recovery.css')) }}">
@endpush

@section('content')
<div class="otp-wrapper">
    <div class="otp-card">
        <div class="recovery-stepper" aria-label="Account recovery progress">
            <div class="recovery-step is-active" aria-current="step">
                <span class="recovery-step-num">1</span>
                <span>Account</span>
            </div>
            <div class="recovery-step">
                <span class="recovery-step-num">2</span>
                <span>Verify</span>
            </div>
            <div class="recovery-step">
                <span class="recovery-step-num">3</span>
                <span>Reset</span>
            </div>
        </div>

        @if(!empty($accountUser))
        {{-- State A: Account Found from Login or Direct Identifier Lookup --}}
        <div class="text-center">
            <div class="step-badge is-success">
                <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/><path d="m9 12 2 2 4-4"/></svg>
                <span>Account Found</span>
            </div>
            <div class="otp-icon is-success" aria-hidden="true">
                <svg width="26" height="26" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><polyline points="16 11 18 13 22 9"/></svg>
            </div>
            <h1 class="reset-title">Confirm Your Account</h1>
            <p class="reset-subtitle">We’ll send a 6-digit verification code to your registered email.</p>
        </div>

        @if(session('info'))
        <div class="alert-info mt-3"><i class="bi bi-info-circle me-2"></i>{{ session('info') }}</div>
        @endif

        @if($errors->any())
        <div class="alert-err mt-3">
            <div class="alert-err-title">
                <i class="bi bi-exclamation-triangle-fill"></i> Unable to Verify Account
            </div>
            <div>{{ $errors->first() }}</div>
        </div>
        @endif

        <div class="account-summary-card">
            <div class="account-summary-name">{{ $accountUser->name }}</div>
            <div class="account-id-pill">
                <span>{{ $accountIdentifierType }}:</span>
                <strong>{{ $accountIdentifierValue }}</strong>
            </div>
            <div class="account-email-note">
                Verification code destination
                <strong class="account-email-value">{{ $maskedEmail }}</strong>
            </div>
        </div>

        <form method="POST" action="{{ route('otp.forgot.send') }}" class="mt-4">
            @csrf
            <input type="hidden" name="identifier" value="{{ $accountIdentifierValue }}">
            @include('partials.bot-protection', ['honeypotId' => 'forgot_confirm_website_hp', 'withTurnstile' => true])

            <button type="submit" class="submit-btn" id="send-otp-btn">
                <span>Send Verification Code</span>
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><line x1="22" y1="2" x2="11" y2="13"/><polygon points="22 2 15 22 11 13 2 9 22 2"/></svg>
            </button>
        </form>

        <div class="text-center mt-3">
            <a href="{{ route('otp.forgot.form') }}" class="recovery-alt-link" style="font-size:0.82rem;">
                Not your account? Use another identifier
            </a>
        </div>

        @else
        {{-- State B: Find Your Account (Fallback when no identifier entered or unknown) --}}
        <div class="text-center">
            <div class="step-badge">
                <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect width="18" height="11" x="3" y="11" rx="2" ry="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/></svg>
                <span>Step 1 · Find Account</span>
            </div>
            <div class="otp-icon" aria-hidden="true">
                <svg width="26" height="26" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M19 21v-2a4 4 0 0 0-4-4H9a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/></svg>
            </div>
            <h1 class="reset-title">Find Your Account</h1>
            <p class="reset-subtitle">Enter your Student ID, registered email, or mobile number to recover access.</p>
        </div>

        @if(session('info'))
        <div class="alert-info mt-3"><i class="bi bi-info-circle me-2"></i>{{ session('info') }}</div>
        @endif

        @if(!empty($errorMessage) || $errors->any())
        <div class="alert-err mt-3">
            <div class="alert-err-title">
                <i class="bi bi-exclamation-triangle-fill"></i> Unable to Verify Account
            </div>
            <div>{{ $errorMessage ?: $errors->first() }}</div>
        </div>
        @endif

        <form method="POST" action="{{ route('otp.forgot.send') }}" class="mt-4">
            @csrf

            @php
                $oldIdentifier = old('identifier');
                $oldAccountId = old('account_id');
                $resolvedIdentifierInput = is_scalar($oldIdentifier) && (string) $oldIdentifier !== ''
                    ? (string) $oldIdentifier
                    : (is_scalar($oldAccountId) && (string) $oldAccountId !== ''
                        ? (string) $oldAccountId
                        : (is_scalar($accountIdentifierValue ?? null) ? (string) $accountIdentifierValue : ''));
            @endphp
            <!-- Student ID, Email, or Mobile Number -->
            <div class="field-input-group">
                <label class="field-label" for="identifier">Student ID, Email, or Mobile Number</label>
                <div class="field-input-wrap">
                    <span class="field-icon" aria-hidden="true">
                        <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M19 21v-2a4 4 0 0 0-4-4H9a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/></svg>
                    </span>
                    <input type="text"
                           name="identifier"
                           id="identifier"
                           class="field-input has-leading-icon"
                           placeholder="e.g. 20260001, user@gmail.com, or 09248901234"
                           value="{{ $resolvedIdentifierInput }}"
                           required
                           autocomplete="username"
                           autofocus>
                </div>
                @if($errors->has('identifier'))
                <p class="field-error-text">{{ $errors->first('identifier') }}</p>
                @endif
            </div>

            @include('partials.bot-protection', ['honeypotId' => 'forgot_lookup_website_hp', 'withTurnstile' => true])

            <button type="submit" class="submit-btn" id="continue-btn">
                <span>Continue</span>
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.3" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 12h14"/><path d="m12 5 7 7-7 7"/></svg>
            </button>
        </form>
        @endif

        <div class="back-link">
            Remember your password? <a href="{{ route('login') }}">Sign in</a>
        </div>

        <div class="recovery-legal-footer">
            <a href="{{ route('privacy') }}" target="_blank">Privacy Policy</a>
            <span class="recovery-legal-sep" aria-hidden="true">&middot;</span>
            <a href="{{ route('terms') }}" target="_blank">Terms &amp; Conditions</a>
        </div>
    </div>
</div>

<script @cspNonce>
document.addEventListener('DOMContentLoaded', function() {
    function isValidGmailFormat(email) {
        if (!email || typeof email !== 'string') return false;
        var clean = email.trim().toLowerCase();
        var parts = clean.split('@');
        if (parts.length !== 2) return false;
        var username = parts[0];
        var domain = parts[1];
        if (domain !== 'gmail.com' && domain !== 'googlemail.com') {
            return false;
        }
        var unmasked = username.replace(/\./g, '');
        if (unmasked.length < 6 || unmasked.length > 30) {
            return false;
        }
        if (username.startsWith('.') || username.endsWith('.')) {
            return false;
        }
        if (username.includes('..')) {
            return false;
        }
        return /^[a-z0-9.]+$/.test(username);
    }

    var identifierInput = document.getElementById('identifier');
    var clientErrorMsg = document.getElementById('client-identifier-error');

    function validateIdentifierEmail() {
        if (!identifierInput) return true;
        var val = identifierInput.value.trim();
        if (val.indexOf('@') !== -1) {
            if (!isValidGmailFormat(val)) {
                if (!clientErrorMsg) {
                    clientErrorMsg = document.createElement('p');
                    clientErrorMsg.id = 'client-identifier-error';
                    clientErrorMsg.className = 'field-error-text';
                    identifierInput.closest('.field-input-group').appendChild(clientErrorMsg);
                }
                clientErrorMsg.textContent = 'Please enter a valid Gmail address (e.g., username@gmail.com).';
                clientErrorMsg.style.display = 'block';
                identifierInput.style.borderColor = '#F07184';
                return false;
            }
        }
        if (clientErrorMsg) {
            clientErrorMsg.style.display = 'none';
        }
        identifierInput.style.borderColor = '';
        return true;
    }

    if (identifierInput) {
        identifierInput.addEventListener('input', function() {
            if (clientErrorMsg && clientErrorMsg.style.display !== 'none') {
                validateIdentifierEmail();
            }
        });
        identifierInput.addEventListener('blur', function() {
            validateIdentifierEmail();
        });
    }

    var forms = document.querySelectorAll('form');
    forms.forEach(function(f) {
        f.addEventListener('submit', function(e) {
            if (identifierInput && f.contains(identifierInput)) {
                if (!validateIdentifierEmail()) {
                    e.preventDefault();
                    identifierInput.focus();
                    return false;
                }
            }
            var btn = f.querySelector('button[type="submit"]');
            if (btn && !btn.disabled) {
                setTimeout(function() {
                    btn.disabled = true;
                    btn.style.opacity = '0.75';
                    btn.innerHTML = '<span class="spinner-border spinner-border-sm me-2" role="status" aria-hidden="true"></span>Processing...';
                }, 10);
            }
        });
    });
});
</script>
@endsection
