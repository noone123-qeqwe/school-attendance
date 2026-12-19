@auth
    @php($showDeviceChoice = session()->pull('device_usage.prompt', false))
    <dialog id="deviceUsageDialog" class="device-usage-dialog" data-account-id="{{ Auth::id() }}" data-prompt="{{ $showDeviceChoice || session('device_usage_retry') ? '1' : '0' }}" data-retry="{{ session('device_usage_retry') ? '1' : '0' }}" aria-labelledby="deviceUsageTitle">
        <form method="POST" action="{{ route('device.usage.choose') }}">
            @csrf
            <h2 id="deviceUsageTitle">Are you using your own device?</h2>
            <p>Your account starts in temporary mode. Choose personal only on a device you trust.</p>
            <label class="device-usage-option">
                <input type="radio" name="mode" value="temporary" checked>
                <span><strong>Temporary Device</strong><small>Recommended for borrowed or shared phones. You will be signed out after inactivity.</small></span>
            </label>
            <label class="device-usage-option">
                <input type="radio" name="mode" value="personal">
                <span><strong>Personal Device</strong><small>Enables optional remember sign-in and verified credential setup in Settings.</small></span>
            </label>
            <div class="device-usage-personal" hidden>
                @if($errors->getBag('deviceUsage')->any())
                    <p role="alert">{{ $errors->getBag('deviceUsage')->first() }}</p>
                @endif
                <label><input type="checkbox" name="remember" value="1"> Keep me signed in on this device</label>
                <label>Account password <small>If your sign-in was more than five minutes ago</small>
                    <input type="password" name="password" autocomplete="current-password">
                </label>
            </div>
            <button type="submit">Continue</button>
        </form>
    </dialog>
    <link rel="stylesheet" href="{{ asset('css/device-usage.css') }}?v={{ filemtime(public_path('css/device-usage.css')) }}">
    <script @cspNonce src="{{ asset('js/device-usage.js') }}?v={{ filemtime(public_path('js/device-usage.js')) }}" defer></script>
@endauth
