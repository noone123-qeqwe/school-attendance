{{-- The way to get the app before signing in, also after deleting it. Shown only on mobile/tablet browsers, not desktop or inside the app.
     The link itself downloads the app; js/pwa-runtime.js (.pwa-install-trigger) adds a short note, and steps on iPhone. --}}
@php
    $getAppAgent = (string) request()->userAgent();
    $showGetAppLink = !\App\Helpers\DeviceHelper::isDesktop() && !str_contains($getAppAgent, 'SmartAttendanceApp/');
@endphp
@if($showGetAppLink)
<div class="{{ $class ?? 'glass-link-row' }}" id="smartAppDownloadRow">
    Want it on your device? <a href="{{ route('pwa.download.apk', [], false) }}" class="pwa-install-trigger" download><i class="bi bi-download" aria-hidden="true" style="margin-right:6px"></i>Get the app</a>
</div>
@endif
