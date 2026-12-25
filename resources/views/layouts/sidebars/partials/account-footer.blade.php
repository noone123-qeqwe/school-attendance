@php
    $prefix = $prefix ?? 'sf';
    $footerClass = $footerClass ?? ($prefix === 'af' ? 'af-sidebar-foot' : "{$prefix}-sidebar-footer");
    $popoverId = $popoverId ?? "{$prefix}AccountPopover";
    $popoverLabel = $popoverLabel ?? 'Account options';
    $popoverItemClass = $popoverItemClass ?? ($prefix === 'af' ? 'af-pop-item' : "{$prefix}-popover-item");
    $triggerId = $triggerId ?? ($prefix === 'af' ? 'afAccountTriggerBtn' : "{$prefix}SidebarAccountBtn");
    $triggerLabel = $triggerLabel ?? 'Open account menu';
    $fullName = (string) ($fullName ?? 'User');
    $shortName = (string) ($shortName ?? $fullName);
    $identitySub = (string) ($identitySub ?? '');
    $roleLabel = (string) ($roleLabel ?? '');
    $initials = (string) ($initials ?? 'US');
    $avatarUrl = $avatarUrl ?? null;
    $items = $items ?? [];
    $showDevices = $showDevices ?? true;
    $logoutAttrs = is_array($logoutAttrs ?? null) ? $logoutAttrs : ['data-trigger-logout' => true];
@endphp

<div class="{{ $footerClass }}">
    <div class="{{ $prefix }}-account-popover" id="{{ $popoverId }}" role="menu" aria-label="{{ $popoverLabel }}">
        <div class="{{ $prefix }}-popover-head">
            <strong>{{ $fullName }}</strong>
            @if($identitySub !== '')
                <span>{{ $identitySub }}</span>
            @endif
        </div>
        @foreach($items as $item)
            <a href="{{ $item['href'] }}" class="{{ $popoverItemClass }}" role="menuitem">
                {!! $item['icon'] ?? '' !!}
                <span>{{ $item['label'] }}</span>
            </a>
        @endforeach
        @if($showDevices)
        <a href="{{ route('device.usage.show') }}" class="{{ $popoverItemClass }}" role="menuitem" data-device-usage-open>
            <span>Manage devices</span>
        </a>
        @endif
        <button type="button"
                class="{{ $popoverItemClass }} is-danger"
                @foreach($logoutAttrs as $lKey => $lVal)
                    @if($lVal === true)
                        {{ $lKey }}
                    @elseif($lVal !== false && $lVal !== null)
                        {{ $lKey }}="{{ $lVal }}"
                    @endif
                @endforeach
                role="menuitem">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><polyline points="16 17 21 12 16 7"/><line x1="21" x2="9" y1="12" y2="12"/></svg>
            <span>Log out</span>
        </button>
    </div>

    <button type="button"
            class="{{ $prefix }}-account-trigger"
            id="{{ $triggerId }}"
            aria-haspopup="menu"
            aria-expanded="false"
            aria-controls="{{ $popoverId }}"
            aria-label="{{ $triggerLabel }}">
        <span class="{{ $prefix }}-avatar" data-avatar-slot data-initials="{{ $initials }}">
            @if($avatarUrl)
                <img src="{{ $avatarUrl }}" class="user-avatar-img" alt="{{ $fullName }}">
            @else
                {{ $initials }}
            @endif
        </span>
        <span class="{{ $prefix }}-account-meta">
            <span class="{{ $prefix }}-account-name">{{ $shortName }}</span>
            <span class="{{ $prefix }}-account-role">{{ $roleLabel }}</span>
        </span>
        <svg class="{{ $prefix }}-account-chevron" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m7 15 5 5 5-5"/><path d="m7 9 5-5 5 5"/></svg>
    </button>
</div>
