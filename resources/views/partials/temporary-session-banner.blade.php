@if(Auth::check() && session('device_usage.mode') === 'temporary' && !request()->routeIs('device.auth.*', 'mobile.scan', 'password.change.form', 'student.pending-approval'))
<div class="temp-session-banner" id="temporarySessionBanner" role="status">
    <details open>
        <summary><i class="bi bi-shield-exclamation" aria-hidden="true"></i><strong>Temporary Session Active</strong><i class="bi bi-chevron-down" aria-hidden="true"></i></summary>
        <p>This device is not registered under your account. Your access will end when you sign out or your temporary session expires.</p>
    </details>
    <form action="{{ route('logout') }}" method="POST">
        @csrf
        <button type="submit">Sign out</button>
    </form>
    <button type="button" class="temp-session-close" aria-label="Close this notice" title="Close"><i class="bi bi-x-lg" aria-hidden="true"></i></button>
</div>
{{-- Explained in full once for each sign-in, then one line. Closing it lasts until the next sign-in. Runs before the page is drawn, so nothing jumps. --}}
<script @cspNonce>
(() => {
    const seen = @json(Auth::id() . ':' . session('device_usage.authenticated_at'));
    const banner = document.getElementById('temporarySessionBanner');
    banner.querySelector('.temp-session-close').addEventListener('click', () => {
        banner.remove();
        try { sessionStorage.setItem('temporaryNoticeClosed', seen); } catch (_) { /* Closed on this page only. */ }
    });
    try {
        if (sessionStorage.getItem('temporaryNoticeClosed') === seen) return banner.remove();
        if (sessionStorage.getItem('temporaryNoticeSeen') === seen) banner.querySelector('details').open = false;
        sessionStorage.setItem('temporaryNoticeSeen', seen);
    } catch (_) { /* Without storage the full notice stays. */ }
})();
</script>
@endif
