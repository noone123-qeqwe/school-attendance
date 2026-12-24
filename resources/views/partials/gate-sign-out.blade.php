{{-- The way out of a screen that must be finished before the app opens. --}}
<form method="POST" action="{{ route('logout') }}" class="nav-gate-exit">
    @csrf
    <button type="submit">Sign out</button>
</form>
