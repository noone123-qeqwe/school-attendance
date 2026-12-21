@auth
    <dialog id="deviceUsageDialog" class="device-usage-dialog" data-account-id="{{ Auth::id() }}"
            data-mode="{{ session('device_usage.mode', 'temporary') }}" data-prompt="{{ request()->boolean('manage_devices') ? '1' : '0' }}"
            data-challenge="{{ route('device.usage.challenge', [], false) }}" data-list="{{ route('device.usage.devices', [], false) }}"
            aria-labelledby="deviceUsageTitle">
        <h2 id="deviceUsageTitle">Authorized devices</h2>
        <p>Only authorize a browser you use privately. This enables Remember me on your next sign-in.</p>
        <div data-device-list aria-live="polite"></div>
        <button type="button" data-authorize hidden>Authorize this browser</button>
        <form method="POST" action="{{ route('device.usage.choose') }}" autocomplete="off" hidden>
            @csrf
            <p data-confirm></p>
            <div class="device-usage-personal">
                <label data-name>Device name
                    <input type="text" name="label" maxlength="64" required placeholder="e.g. My phone">
                </label>
                <label>Confirm your account password
                    <input type="password" name="password" autocomplete="off" required maxlength="1024">
                </label>
            </div>
            <button type="submit">Authorize</button>
        </form>
        <p role="alert" data-device-error hidden></p>
        <button type="button" class="device-secondary" data-close>Close</button>
    </dialog>
    <link rel="stylesheet" href="{{ asset('css/device-usage.css') }}?v={{ filemtime(public_path('css/device-usage.css')) }}">
    <script @cspNonce src="{{ asset('js/login-device.js') }}?v={{ filemtime(public_path('js/login-device.js')) }}" defer></script>
    <script @cspNonce src="{{ asset('js/device-usage.js') }}?v={{ filemtime(public_path('js/device-usage.js')) }}" defer></script>
@endauth
