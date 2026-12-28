@php
    // Android phones that are not already using the installed app. The browser shortcut also counts as a browser.
    $agent = (string) request()->userAgent();
    $offerAndroidApp = str_contains($agent, 'Android') && !str_contains($agent, 'SmartAttendanceApp/');
@endphp
@if($offerAndroidApp)
    @if($student ?? false)
        <div class="sf-card" id="androidAppCard">
            <div class="sf-card-head">
                <h3 class="sf-card-title">Get alerts on this phone</h3>
            </div>
            <div class="sf-card-body">
                <p style="margin:0 0 12px;font-size:0.78125rem;color:var(--sf-text-secondary);">
                    You are using the browser version, which shows alerts only while it is open. Download the Android app, then open the file to install it.
                </p>
                <a href="{{ route('pwa.download.apk', [], false) }}" download class="sf-btn sf-btn-secondary sf-btn-sm">Download Android app</a>
            </div>
        </div>
    @else
        <section class="device-usage-settings" id="androidAppCard" aria-labelledby="androidAppTitle">
            <div>
                <h3 id="androidAppTitle">Get alerts on this phone</h3>
                <p>You are using the browser version, which shows alerts only while it is open. Download the Android app, then open the file to install it.</p>
            </div>
            <a href="{{ route('pwa.download.apk', [], false) }}" download>Download Android app</a>
        </section>
    @endif
@endif
