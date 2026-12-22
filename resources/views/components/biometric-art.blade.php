@props(['method'])
<div {{ $attributes->class('bio-art') }} data-method="{{ $method }}" aria-hidden="true">
    <svg class="bio-viewfinder-corner" viewBox="0 0 240 240" fill="none" stroke="currentColor">
        <circle cx="120" cy="120" r="117" opacity=".17"/>
        <circle cx="120" cy="120" r="109" opacity=".55" stroke-width="4" stroke-dasharray="1 4.35"/>
        <circle cx="120" cy="120" r="100" opacity=".32"/>
        <path class="bio-confirm-mark" d="m79 119 28 28 55-57" pathLength="1" stroke-width="10" stroke-linecap="round" stroke-linejoin="round"/>
        <g class="bio-orbit" stroke-linecap="round">
            <circle cx="120" cy="120" r="100" stroke-width="2" stroke-dasharray="48 266.16" transform="rotate(-52 120 120)"/>
            <circle cx="220" cy="120" r="3" fill="currentColor"/>
            <circle cx="20" cy="120" r="3" fill="currentColor"/>
        </g>
    </svg>
    <img src="{{ asset($method === 'face' ? 'images/face-contours.webp' : 'images/registration-fingerprint.webp') }}" alt="" width="240" height="240" decoding="async">
</div>
