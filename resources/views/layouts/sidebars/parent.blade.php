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
            'label' => 'Family Overview',
            'href' => \App\Support\ParentNavigation::url('parent.dashboard', $selectedChildId),
            'active' => request()->routeIs('parent.dashboard'),
            'attrs' => ['data-parent-child-context' => true],
            'badge' => 0,
            'icon' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect width="7" height="9" x="3" y="3" rx="1"/><rect width="7" height="5" x="14" y="3" rx="1"/><rect width="7" height="9" x="14" y="12" rx="1"/><rect width="7" height="5" x="3" y="16" rx="1"/></svg>',
        ],
        [
            'label' => 'Attendance & Calendar',
            'href' => \App\Support\ParentNavigation::url('parent.calendar', $selectedChildId),
            'active' => request()->routeIs('parent.calendar*', 'parent.attendance.calendar', 'parent.child', 'parent.child.warnings'),
            'attrs' => ['data-parent-child-context' => true],
            'badge' => 0,
            'icon' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M8 2v4"/><path d="M16 2v4"/><rect width="18" height="18" x="3" y="4" rx="2"/><path d="M3 10h18"/><path d="m9 16 2 2 4-4"/></svg>',
        ],
        [
            'label' => 'Class Schedule',
            'href' => \App\Support\ParentNavigation::url('parent.schedule', $selectedChildId),
            'active' => request()->routeIs('parent.schedule'),
            'attrs' => ['data-parent-child-context' => true],
            'badge' => 0,
            'icon' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg>',
        ],
        [
            'label' => 'Excuse Requests',
            'href' => \App\Support\ParentNavigation::url('parent.excuses', null),
            'active' => request()->routeIs('parent.excuses*', 'parent.excuse*', 'parent.child.excuse'),
            'badge' => $pendingExcuses,
            'icon' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M15 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V7Z"/><path d="M14 2v4a2 2 0 0 0 2 2h4"/><path d="M10 9H8"/><path d="M16 13H8"/><path d="M16 17H8"/></svg>',
        ],
        [
            'label' => 'Alerts',
            'href' => \App\Support\ParentNavigation::url('parent.notifications', null),
            'active' => request()->routeIs('parent.notifications*'),
            'badge' => $unreadAlerts,
            'alwaysRenderBadge' => true,
            'badgeAttrs' => [
                'data-parent-unread-count' => true,
                'aria-label' => $unreadAlerts . ' unread alerts',
            ],
            'icon' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M6 8a6 6 0 0 1 12 0c0 7 3 9 3 9H3s3-2 3-9"/><path d="M10.3 21a1.94 1.94 0 0 0 3.4 0"/></svg>',
        ],
        [
            'label' => 'My Children',
            'href' => \App\Support\ParentNavigation::url('parent.link.form', null),
            'active' => request()->routeIs('parent.link*'),
            'badge' => $childrenCount,
            'icon' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M22 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/></svg>',
        ],
    ];
@endphp

@include('layouts.sidebars.partials.brand-header', [
    'prefix' => 'pf',
    'homeUrl' => route('parent.dashboard'),
    'headExtraClass' => 'parent-sidebar-brand',
    'toggleId' => 'burgerBtn',
    'toggleDataAction' => 'toggle-sidebar',
])

@include('layouts.sidebars.partials.nav-items', [
    'prefix' => 'pf',
    'navClass' => 'sidebar-nav parent-sidebar-nav',
    'navLabel' => 'Parent navigation',
    'sections' => [
        ['label' => null, 'items' => $pfNavItems],
    ],
])
