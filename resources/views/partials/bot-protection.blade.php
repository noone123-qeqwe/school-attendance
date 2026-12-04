{{-- Bot Protection: Invisible honeypot field + optional Cloudflare Turnstile widget --}}
@if(config('security.honeypot_enabled', true))
<div aria-hidden="true" style="position:absolute;left:-9999px;width:1px;height:1px;overflow:hidden;opacity:0;pointer-events:none;">
    <label for="{{ $honeypotId ?? 'website_hp' }}">Leave this field blank</label>
    <input type="text" id="{{ $honeypotId ?? 'website_hp' }}" name="website_hp" value="" tabindex="-1" autocomplete="off">
</div>
@endif

@php
    $turnstileSiteKey = trim((string) config('security.turnstile_site_key', ''));
    $turnstileSecretKey = trim((string) config('security.turnstile_secret_key', ''));
    $showTurnstile = !empty($withTurnstile) && $turnstileSiteKey !== '' && $turnstileSecretKey !== '';
@endphp

@if($showTurnstile)
    <div class="cf-turnstile my-2" data-sitekey="{{ $turnstileSiteKey }}" data-theme="dark"></div>
    @once
        <script @cspNonce src="https://challenges.cloudflare.com/turnstile/v0/api.js" async defer></script>
    @endonce
@endif
