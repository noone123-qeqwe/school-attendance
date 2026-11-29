@php
    $shell = $parentShellData ?? [
        'childrenCount' => 0,
        'pendingExcusesCount' => 0,
        'unreadAlertsCount' => (int) ($parentUnreadCount ?? 0),
        'selectedChildId' => null,
    ];
    $selectedChildId = $shell['selectedChildId'] ?? null;
    $pendingExcuses = (int) ($shell['pendingExcusesCount'] ?? 0);
    $unreadAlerts = (int) ($shell['unreadAlertsCount'] ?? 0);
    $childrenCount = (int) ($shell['childrenCount'] ?? 0);

    $pfNavItems = [
        [
            'key' => 'dashboard',
            'label' => 'Family Overview',
            'route' => 'parent.dashboard',
            'active' => request()->routeIs('parent.dashboard'),
            'childAware' => true,
            'badge' => 0,
            'icon' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect width="7" height="9" x="3" y="3" rx="1"/><rect width="7" height="5" x="14" y="3" rx="1"/><rect width="7" height="9" x="14" y="12" rx="1"/><rect width="7" height="5" x="3" y="16" rx="1"/></svg>',
        ],
        [
            'key' => 'calendar',
            'label' => 'Attendance & Calendar',
            'route' => 'parent.calendar',
            'active' => request()->routeIs('parent.calendar*', 'parent.attendance.calendar', 'parent.child', 'parent.child.warnings'),
            'childAware' => true,
            'badge' => 0,
            'icon' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M8 2v4"/><path d="M16 2v4"/><rect width="18" height="18" x="3" y="4" rx="2"/><path d="M3 10h18"/><path d="m9 16 2 2 4-4"/></svg>',
        ],
        [
            'key' => 'schedule',
            'label' => 'Class Schedule',
            'route' => 'parent.schedule',
            'active' => request()->routeIs('parent.schedule'),
            'childAware' => true,
            'badge' => 0,
            'icon' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg>',
        ],
        [
            'key' => 'excuses',
            'label' => 'Excuse Requests',
            'route' => 'parent.excuses',
            'active' => request()->routeIs('parent.excuses*', 'parent.excuse*', 'parent.child.excuse'),
            'childAware' => false,
            'badge' => $pendingExcuses,
            'icon' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M15 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V7Z"/><path d="M14 2v4a2 2 0 0 0 2 2h4"/><path d="M10 9H8"/><path d="M16 13H8"/><path d="M16 17H8"/></svg>',
        ],
        [
            'key' => 'alerts',
            'label' => 'Alerts',
            'route' => 'parent.notifications',
            'active' => request()->routeIs('parent.notifications*'),
            'childAware' => false,
            'badge' => $unreadAlerts,
            'unreadAttr' => true,
            'icon' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M6 8a6 6 0 0 1 12 0c0 7 3 9 3 9H3s3-2 3-9"/><path d="M10.3 21a1.94 1.94 0 0 0 3.4 0"/></svg>',
        ],
        [
            'key' => 'children',
            'label' => 'My Children',
            'route' => 'parent.link.form',
            'active' => request()->routeIs('parent.link*'),
            'childAware' => false,
            'badge' => $childrenCount,
            'icon' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M22 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/></svg>',
        ],
    ];
@endphp

<div class="pf-sidebar-head parent-sidebar-brand">
    <a href="{{ route('parent.dashboard') }}" class="pf-brand" aria-label="{{ config('app.name') }} home">
        <img src="{{ asset('images/logo.png') }}" class="pf-brand-logo" alt="School logo">
        <span class="pf-brand-text">
            <span class="pf-brand-title">{{ config('app.name') }}</span>
        </span>
    </a>
    <button type="button" class="pf-sidebar-toggle" id="burgerBtn" onclick="window.toggleSidebar?.()" aria-controls="sidebar" aria-expanded="true" aria-label="Collapse sidebar" title="Toggle sidebar">
        <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect width="18" height="18" x="3" y="3" rx="2"/><path d="M9 3v18"/><path d="m16 15-3-3 3-3"/></svg>
    </button>
</div>

<nav class="sidebar-nav parent-sidebar-nav" aria-label="Parent navigation">
    @foreach($pfNavItems as $item)
        @php
            $href = \App\Support\ParentNavigation::url($item['route'], $item['childAware'] ? $selectedChildId : null);
        @endphp
        <a href="{{ $href }}"
           class="pf-nav-item nav-link {{ $item['active'] ? 'active' : '' }}"
           title="{{ $item['label'] }}"
           data-title="{{ $item['label'] }}"
           aria-label="{{ $item['label'] }}"
           @if($item['childAware']) data-parent-child-context @endif
           @if($item['active']) aria-current="page" @endif>
            {!! $item['icon'] !!}
            <span class="pf-nav-label nav-link-text">{{ $item['label'] }}</span>
            @if(!empty($item['unreadAttr']))
                <span class="pf-oc-badge" data-parent-unread-count @if($item['badge'] <= 0) hidden @endif aria-label="{{ $item['badge'] }} unread alerts">{{ $item['badge'] > 99 ? '99+' : $item['badge'] }}</span>
            @elseif($item['badge'] > 0)
                <span class="pf-oc-badge">{{ $item['badge'] > 99 ? '99+' : $item['badge'] }}</span>
            @endif
        </a>
    @endforeach
</nav>
