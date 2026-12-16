@php
    $shell = $teacherShellData ?? [
        'classesCount' => 0,
        'pendingRequestsCount' => (($pendingExcusesCount ?? 0) + ($pendingCorrectionsCount ?? 0)),
    ];
    $classesCount = (int) ($shell['classesCount'] ?? 0);
    $pendingRequests = (int) ($shell['pendingRequestsCount'] ?? (($pendingExcusesCount ?? 0) + ($pendingCorrectionsCount ?? 0)));

    $tfNavIcons = [
        'home' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect width="7" height="7" x="3" y="3" rx="1"/><rect width="7" height="7" x="14" y="3" rx="1"/><rect width="7" height="7" x="14" y="14" rx="1"/><rect width="7" height="7" x="3" y="14" rx="1"/></svg>',
        'classes' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M2 3h6a4 4 0 0 1 4 4v14a3 3 0 0 0-3-3H2z"/><path d="M22 3h-6a4 4 0 0 0-4 4v14a3 3 0 0 1 3-3h7z"/></svg>',
        'calendar' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M8 2v4"/><path d="M16 2v4"/><rect width="18" height="18" x="3" y="4" rx="2"/><path d="M3 10h18"/></svg>',
        'requests' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M15 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V7Z"/><path d="M14 2v4a2 2 0 0 0 2 2h4"/><path d="m9 15 2 2 4-4"/></svg>',
        'reports' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 3v18h18"/><path d="M18 17V9"/><path d="M13 17V5"/><path d="M8 17v-3"/></svg>',
    ];

    $teacherNavItems = [];
    foreach (\App\Support\TeacherNavigation::sidebarSections() as $items) {
        foreach ($items as [$key, $label, $destination, $icon, $patterns, , $query]) {
            $badgeCount = match ($key) {
                'classes' => $classesCount,
                'requests' => $pendingRequests,
                default => 0,
            };
            $teacherNavItems[] = [
                'label' => $label,
                'href' => route($destination, $query),
                'active' => \App\Support\TeacherNavigation::isActive($key, $patterns),
                'badge' => $badgeCount,
                'attrs' => $badgeCount > 0 ? ['data-has-badge' => 'true'] : [],
                'badgeAttrs' => ($key === 'requests' && $badgeCount > 0) ? ['aria-label' => $badgeCount . ' pending requests'] : [],
                'icon' => $tfNavIcons[$key] ?? '<i class="bi ' . e($icon) . '" aria-hidden="true"></i>',
            ];
        }
    }
@endphp

@include('layouts.sidebars.partials.brand-header', [
    'prefix' => 'tf',
    'homeUrl' => route('teacher.dashboard'),
    'headExtraClass' => 'teacher-sidebar-brand',
    'toggleId' => 'burgerBtn',
])

@include('layouts.sidebars.partials.nav-items', [
    'prefix' => 'tf',
    'navClass' => 'sidebar-nav teacher-sidebar-nav',
    'navLabel' => 'Teacher navigation',
    'sections' => [
        ['label' => null, 'items' => $teacherNavItems],
    ],
])
