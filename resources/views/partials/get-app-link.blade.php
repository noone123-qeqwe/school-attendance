{{-- The way to get the app before signing in, also after deleting it. Hidden only inside the app itself;
     css/js: .pwa-install-trigger opens the download guide (js/pwa-runtime.js). Android still downloads without scripts. --}}
@unless(str_contains((string) request()->userAgent(), 'SmartAttendanceApp/'))
<div class="{{ $class ?? 'glass-link-row' }}" id="smartAppDownloadRow">
    Want it on your device? <a href="{{ route('pwa.download.apk', [], false) }}" class="pwa-install-trigger"><i class="bi bi-download" aria-hidden="true" style="margin-right:6px"></i>Get the app</a>
</div>
@endunless
