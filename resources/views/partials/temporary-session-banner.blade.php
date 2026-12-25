@if(Auth::check() && session('device_usage.mode') === 'temporary' && !request()->routeIs('device.auth.*', 'mobile.scan', 'password.change.form', 'student.pending-approval'))
<div class="temp-session-banner" id="temporarySessionBanner" role="status">
    <details open>
        <summary><i class="bi bi-shield-exclamation" aria-hidden="true"></i><strong>Temporary Session Active</strong><i class="bi bi-chevron-down" aria-hidden="true"></i></summary>
        <p>This device is not registered under your account. Your access will end when you log out or your temporary session expires.</p>
    </details>
    <form action="{{ route('logout') }}" method="POST">
        @csrf
        <button type="submit">Log Out</button>
    </form>
</div>
{{-- Explained in full once for each sign-in, then one line. Runs before the page is drawn, so nothing jumps. --}}
<script @cspNonce>
(() => {
    const seen = @json(Auth::id() . ':' . session('device_usage.authenticated_at'));
    try {
        if (sessionStorage.getItem('temporaryNoticeSeen') === seen) document.querySelector('#temporarySessionBanner details').open = false;
        sessionStorage.setItem('temporaryNoticeSeen', seen);
    } catch (_) { /* Without storage the full notice stays. */ }
})();
</script>
@endif
