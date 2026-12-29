@php
    $prefix = $prefix ?? 'sf';
    $homeUrl = $homeUrl ?? url('/');
    $headExtraClass = trim((string) ($headExtraClass ?? ''));
    $brandExtraClass = trim((string) ($brandExtraClass ?? ''));
    $toggleClass = $toggleClass ?? ($prefix === 'af' ? 'af-sidebar-collapse-btn' : "{$prefix}-sidebar-toggle");
    $toggleId = $toggleId ?? 'burgerBtn';
    $toggleOnClick = $toggleOnClick ?? null;
    $toggleDataAction = $toggleDataAction ?? null;
    $subLabel = isset($subLabel) && trim((string) $subLabel) !== '' ? trim((string) $subLabel) : null;
    $headClasses = trim("{$prefix}-sidebar-head {$headExtraClass}");
    $brandClasses = trim("{$prefix}-brand {$brandExtraClass}");
@endphp

<div class="{{ $headClasses }}">
    <a href="{{ $homeUrl }}" class="{{ $brandClasses }}" aria-label="{{ config('app.name') }} home">
        <img src="{{ asset('images/logo-288.webp') }}" class="{{ $prefix }}-brand-logo" alt="School logo">
        <span class="{{ $prefix }}-brand-text">
            <span class="{{ $prefix }}-brand-title">{{ config('app.name') }}</span>
            @if($subLabel !== null)
                <span class="{{ $prefix }}-brand-sub">{{ $subLabel }}</span>
            @endif
        </span>
    </a>
    <button type="button"
            class="{{ $toggleClass }}"
            id="{{ $toggleId }}"
            @if($toggleOnClick) onclick="{{ $toggleOnClick }}" @endif
            @if($toggleDataAction) data-action="{{ $toggleDataAction }}" @endif
            aria-controls="sidebar"
            aria-expanded="true"
            aria-label="Collapse sidebar"
            title="Collapse sidebar">
        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect width="18" height="18" x="3" y="3" rx="2"/><path d="M9 3v18"/><path d="m16 15-3-3 3-3"/></svg>
    </button>
</div>
