@php
    $shell = $studentShellData ?? [
        'hasActiveAssistantAssignment' => (bool) ($hasActiveAssistantAssignment ?? false),
        'classesCount' => 0,
        'recordsCount' => 0,
        'excusesCount' => 0,
    ];
    $navIcons = [
        'home' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect width="7" height="7" x="3" y="3" rx="1"/><rect width="7" height="7" x="14" y="3" rx="1"/><rect width="7" height="7" x="14" y="14" rx="1"/><rect width="7" height="7" x="3" y="14" rx="1"/></svg>',
        'classes' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M2 3h6a4 4 0 0 1 4 4v14a3 3 0 0 0-3-3H2z"/><path d="M22 3h-6a4 4 0 0 0-4 4v14a3 3 0 0 1 3-3h7z"/></svg>',
        'assistant' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect width="5" height="5" x="3" y="3" rx="1"/><rect width="5" height="5" x="16" y="3" rx="1"/><rect width="5" height="5" x="3" y="16" rx="1"/><path d="M21 16h-3a2 2 0 0 0-2 2v3"/><path d="M12 7v3a2 2 0 0 1-2 2H7"/></svg>',
        'attendance' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M8 2v4"/><path d="M16 2v4"/><rect width="18" height="18" x="3" y="4" rx="2"/><path d="M3 10h18"/><path d="M8 14h.01"/><path d="M12 14h.01"/><path d="M16 14h.01"/><path d="M8 18h.01"/><path d="M12 18h.01"/></svg>',
        'excuses' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M15 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V7Z"/><path d="M14 2v4a2 2 0 0 0 2 2h4"/><path d="M10 9H8"/><path d="M16 13H8"/><path d="M16 17H8"/></svg>',
    ];
    $navBadges = [
        'classes' => $shell['classesCount'] ?? null,
        'attendance' => $shell['recordsCount'] ?? null,
        'excuses' => $shell['excusesCount'] ?? null,
    ];

    $studentNavItems = [];
    foreach (\App\Support\StudentNavigation::sidebarItems(!empty($hasActiveAssistantAssignment)) as $item) {
        $badgeValue = $navBadges[$item['key']] ?? null;
        $studentNavItems[] = [
            'label' => $item['label'],
            'href' => route($item['route']),
            'active' => request()->routeIs(...$item['active']),
            'badge' => $badgeValue !== null ? (int) $badgeValue : 0,
            'icon' => $navIcons[$item['key']] ?? '',
        ];
    }
@endphp

@include('layouts.sidebars.partials.brand-header', [
    'prefix' => 'sf',
    'homeUrl' => route('home'),
    'toggleId' => 'burgerBtn',
    'toggleOnClick' => 'window.toggleSidebar?.()',
])

@include('layouts.sidebars.partials.nav-items', [
    'prefix' => 'sf',
    'navClass' => 'sf-sidebar-nav',
    'navLabel' => 'Student navigation',
    'sections' => [
        ['label' => null, 'items' => $studentNavItems],
    ],
])
