<section class="device-usage-settings" aria-labelledby="deviceUsageSettingsTitle">
    <div>
        <h3 id="deviceUsageSettingsTitle">Sign-in devices</h3>
        <p>{{ session('device_usage.mode') === 'personal'
            ? (session('device_usage.remember') ? 'Remember me is on for this device.' : 'Authorized device · Remember me is off.')
            : 'Temporary session · Sign out when you finish.' }}</p>
    </div>
    <button type="button" data-device-usage-open aria-haspopup="dialog" aria-controls="deviceUsageDialog">Manage devices</button>
</section>
@include('partials.android-app-link')
