@extends('layouts.app')
@section('portal-title', 'Reset Password')

@push('styles')
<link rel="stylesheet" href="{{ asset('css/auth-recovery.css') }}?v={{ filemtime(public_path('css/auth-recovery.css')) }}">
@endpush

@section('content')
<div class="otp-wrapper">
    <div class="otp-card">
        <div class="recovery-stepper" aria-label="Account recovery progress">
            <div class="recovery-step is-done">
                <span class="recovery-step-num">&#10003;</span>
                <span>Account</span>
            </div>
            <div class="recovery-step is-done">
                <span class="recovery-step-num">&#10003;</span>
                <span>Verify</span>
            </div>
            <div class="recovery-step is-active" aria-current="step">
                <span class="recovery-step-num">3</span>
                <span>Reset</span>
            </div>
        </div>

        <div class="text-center mb-4">
            <div class="step-badge is-success">
                <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/><path d="m9 12 2 2 4-4"/></svg>
                <span>Step 3 · New Password</span>
            </div>
            <div class="otp-icon" aria-hidden="true">
                <svg width="26" height="26" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="7.5" cy="15.5" r="5.5"/><path d="m21 2-9.6 9.6"/><path d="m15.5 7.5 3 3L22 7l-3-3"/></svg>
            </div>
            <h1 class="reset-title">Create New Password</h1>
            <p class="reset-subtitle">Account verified. Choose a strong new password to complete recovery.</p>
        </div>

        @if($errors->any())
        <div class="alert-err"><i class="bi bi-exclamation-circle me-2"></i>{{ $errors->first() }}</div>
        @endif

        <form method="POST" action="{{ route('otp.reset') }}">
            @csrf
            <input type="hidden" name="reset_token" value="{{ $resetToken ?? session('password_reset_token') }}">
            <div>
                <label class="field-label" for="pw1">New Password</label>
                <div class="pw-wrap">
                    <span class="field-icon" aria-hidden="true">
                        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect width="18" height="11" x="3" y="11" rx="2" ry="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/></svg>
                    </span>
                    <input type="password" name="password" id="pw1" class="field-input has-leading-icon has-trailing-action" placeholder="At least 12 characters" minlength="12" required autocomplete="new-password" autocapitalize="none" autocorrect="off" spellcheck="false">
                    <button type="button" class="eye-btn" onclick="togglePw('pw1',this,event)" data-toggle-password="pw1" aria-controls="pw1" aria-label="Show password" title="Show password" aria-pressed="false"><i class="bi bi-eye-slash"></i></button>
                </div>
                <p class="pw-hint-row">Use 12+ characters with uppercase, lowercase, a number, and a symbol.</p>
            </div>
            <div>
                <label class="field-label" for="pw2">Confirm Password</label>
                <div class="pw-wrap">
                    <span class="field-icon" aria-hidden="true">
                        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/><path d="m9 12 2 2 4-4"/></svg>
                    </span>
                    <input type="password" name="password_confirmation" id="pw2" class="field-input has-leading-icon has-trailing-action" placeholder="Repeat new password" minlength="12" required autocomplete="new-password" autocapitalize="none" autocorrect="off" spellcheck="false">
                    <button type="button" class="eye-btn" onclick="togglePw('pw2',this,event)" data-toggle-password="pw2" aria-controls="pw2" aria-label="Show password confirmation" title="Show password confirmation" aria-pressed="false"><i class="bi bi-eye-slash"></i></button>
                </div>
            </div>
            <button type="submit" class="submit-btn">
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><polyline points="20 6 9 17 4 12"/></svg>
                <span>Reset Password</span>
            </button>
        </form>

        <div class="back-link">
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
function togglePw(id, btn, e) {
    if (window.togglePassword && window.togglePassword !== togglePw) {
        window.togglePassword(id, btn, e);
        return;
    }
    if (e) {
        if (e._pwToggled) return;
        e._pwToggled = true;
        if (e.preventDefault) e.preventDefault();
        if (e.stopPropagation) e.stopPropagation();
    }
    let button = btn;
    if (!button && e && e.target) {
        button = e.target.closest('.eye-btn, .eye-toggle, [data-toggle-password]');
    }
    const now = Date.now();
    if (button) {
        if (button._lastToggleTime && (now - button._lastToggleTime < 300)) return;
        button._lastToggleTime = now;
    }

    const i = typeof id === 'string' ? document.getElementById(id) : id;
    if (!i) return;

    const isCurrentlyFocused = (document.activeElement === i);
    let start = null;
    let end = null;
    try {
        start = i.selectionStart;
        end = i.selectionEnd;
    } catch (err) {}

    const isPw = i.type === 'password';
    i.type = isPw ? 'text' : 'password';
    const ic = button ? button.querySelector('i') : null;
    if (ic) ic.className = isPw ? 'bi bi-eye' : 'bi bi-eye-slash';
    if (button) {
        button.style.color = isPw ? '#D8BEC4' : '';
        const isConf = i.name === 'password_confirmation' || i.id === 'pw2';
        const label = isPw 
            ? (isConf ? 'Hide password confirmation' : 'Hide password')
            : (isConf ? 'Show password confirmation' : 'Show password');
        button.setAttribute('aria-label', label);
        button.setAttribute('title', label);
        button.setAttribute('aria-pressed', isPw ? 'true' : 'false');
    }

    if (isCurrentlyFocused) {
        try {
            i.focus({ preventScroll: true });
            if (start !== null && end !== null) {
                i.setSelectionRange(start, end);
            }
        } catch (err) {}
    }
}
window.togglePw = togglePw;
window.togglePassword = togglePw;
window.toggleEye = togglePw;
</script>

@endsection
