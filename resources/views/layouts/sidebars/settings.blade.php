@php
    $settingsUser = $settingsUser ?? Auth::user();
    $isStudentUser = (bool) $settingsUser?->isStudent();
    $isTeacherUser = (bool) $settingsUser?->isTeacher();
    $isParentUser = (bool) $settingsUser?->isParent();
    $prefix = match (true) {
        $isTeacherUser => 'tf',
        $isParentUser => 'pf',
        default => 'sf',
    };
    $contentId = $isTeacherUser ? 'teacherSettingsContent' : 'studentSettingsContent';
    $dashboardUrl = \App\Support\SettingsNavigation::dashboardUrl($settingsUser);
    $settingsGroups = \App\Support\SettingsNavigation::groups($settingsUser);

    $settingsIcons = [
        'profile' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="8" r="5"/><path d="M20 21a8 8 0 0 0-16 0"/></svg>',
        'family' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M22 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/></svg>',
        'credentials' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect width="18" height="11" x="3" y="11" rx="2" ry="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/></svg>',
        'biometrics' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 10a2 2 0 0 0-2 2c0 1.02-.1 2.51-.26 4"/><path d="M14 13.12c0 2.38 0 6.38-1 8.88"/><path d="M17.29 21.02c.12-.6.43-2.3.5-3.02"/><path d="M2 12a10 10 0 0 1 18-6"/><path d="M2 16h.01"/><path d="M21.8 16c.2-2 .131-5.354 0-6"/><path d="M5 19.5C5.5 18 6 15 6 12a6 6 0 0 1 .34-2"/><path d="M8.65 22c.21-.66.45-1.32.57-2"/><path d="M9 6.8a6 6 0 0 1 9 5.2v2"/></svg>',
        'passkeys' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 10a2 2 0 0 0-2 2c0 1.02-.1 2.51-.26 4"/><path d="M14 13.12c0 2.38 0 6.38-1 8.88"/><path d="M17.29 21.02c.12-.6.43-2.3.5-3.02"/><path d="M2 12a10 10 0 0 1 18-6"/><path d="M2 16h.01"/><path d="M21.8 16c.2-2 .131-5.354 0-6"/><path d="M5 19.5C5.5 18 6 15 6 12a6 6 0 0 1 .34-2"/><path d="M8.65 22c.21-.66.45-1.32.57-2"/><path d="M9 6.8a6 6 0 0 1 9 5.2v2"/></svg>',
        'device' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect width="14" height="20" x="5" y="2" rx="2" ry="2"/><path d="M12 18h.01"/></svg>',
        'recovery' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m21 2-2 2m-7.61 7.61a5.5 5.5 0 1 1-7.778 7.778 5.5 5.5 0 0 1 7.777-7.777zm0 0L15.5 7.5m0 0 3 3L22 7l-3-3m-3.5 3.5L19 4"/></svg>',
        'preferences' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><line x1="21" x2="14" y1="4" y2="4"/><line x1="10" x2="3" y1="4" y2="4"/><line x1="21" x2="12" y1="12" y2="12"/><line x1="8" x2="3" y1="12" y2="12"/><line x1="21" x2="16" y1="20" y2="20"/><line x1="12" x2="3" y1="20" y2="20"/><line x1="14" x2="14" y1="2" y2="6"/><line x1="8" x2="8" y1="10" y2="14"/><line x1="16" x2="16" y1="18" y2="22"/></svg>',
    ];

    $sections = [];
    foreach ($settingsGroups as $groupLabel => $items) {
        $sectionItems = [];
        foreach ($items as $item) {
            $href = $item['href'] ?? null;
            $sectionItems[] = [
                'type' => $href ? 'link' : 'button',
                'href' => $href,
                'label' => $item['label'],
                'active' => $item['destination'] === ($isStudentUser ? 'credentials' : 'profile'),
                'extraClass' => 'settings-sidebar-item',
                'attrs' => $href ? [] : [
                    'data-settings-page' => $item['destination'],
                    'aria-controls' => $contentId,
                ],
                'icon' => $settingsIcons[$item['destination']] ?? '',
            ];
        }
        $sections[] = [
            'label' => $groupLabel,
            'items' => $sectionItems,
        ];
    }

    $backLink = $isTeacherUser ? null : [
        'href' => $dashboardUrl,
        'id' => 'settingsBackToDashboardLink',
        'label' => 'Back to app',
        'title' => 'Back to Dashboard',
        'dataTitle' => 'Back to Dashboard',
        'ariaLabel' => 'Back to Dashboard',
    ];
@endphp

@include('layouts.sidebars.partials.brand-header', [
    'prefix' => $prefix,
    'homeUrl' => $dashboardUrl,
    'headExtraClass' => $isStudentUser ? '' : 'settings-sidebar-brand',
    'toggleId' => 'burgerBtn',
    'toggleOnClick' => $isStudentUser ? 'window.toggleSidebar?.()' : null,
    'toggleDataAction' => $isParentUser ? 'toggle-sidebar' : null,
])

@include('layouts.sidebars.partials.nav-items', [
    'prefix' => $prefix,
    'navClass' => "{$prefix}-sidebar-nav settings-sidebar-nav",
    'navLabel' => 'Settings navigation',
    'backLink' => $backLink,
    'sections' => $sections,
])
