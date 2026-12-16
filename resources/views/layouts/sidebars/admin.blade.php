@php
    $adminUser = $adminUser ?? Auth::user();
    $routeName = $routeName ?? request()->route()?->getName();
    $shell = $adminShellData ?? [
        'announcementsCount' => 0,
        'unlinkedParentsCount' => 0,
    ];
    $isSuperAdmin = $isSuperAdmin ?? (bool) $adminUser?->isSuperAdmin();
    $canViewAuditLogs = $canViewAuditLogs ?? (bool) $adminUser?->canViewAdminAuditLogs();
    $announcementsCount = (int) ($announcementsCount ?? $shell['announcementsCount'] ?? 0);
    $unlinkedParentsCount = (int) ($unlinkedParentsCount ?? $shell['unlinkedParentsCount'] ?? 0);
    $isAcademicRoute = $isAcademicRoute ?? (\App\Support\AdminNavigation::academicContext($routeName, $adminUser) !== null);
    $isSettingsMode = $isSettingsMode ?? request()->routeIs(
        'admin.profile*',
        'admin.settings*',
        'admin.admins*',
        'admin.admin.*',
        'admin.roles*',
        'admin.policies*',
        'admin.system-update*',
        'admin.system-health*',
        'admin.backups*'
    );

    if ($isSettingsMode) {
        $settingsItems = [
            [
                'label' => 'Account & 2FA',
                'title' => 'Account settings',
                'href' => route('admin.profile'),
                'active' => request()->routeIs('admin.profile*'),
                'icon' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M20 13c0 5-3.5 7.5-7.66 8.95a1 1 0 0 1-.67-.01C7.5 20.5 4 18 4 13V6a1 1 0 0 1 1-1c2 0 4.5-1.2 6.24-2.72a1.17 1.17 0 0 1 1.52 0C14.51 3.81 17 5 19 5a1 1 0 0 1 1 1z"/><path d="m9 12 2 2 4-4"/></svg>',
            ],
        ];

        if ($isSuperAdmin) {
            $settingsItems = array_merge($settingsItems, [
                [
                    'label' => 'System Settings',
                    'title' => 'System settings',
                    'href' => route('admin.settings'),
                    'active' => request()->routeIs('admin.settings*'),
                    'icon' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><line x1="21" x2="14" y1="4" y2="4"/><line x1="10" x2="3" y1="4" y2="4"/><line x1="21" x2="12" y1="12" y2="12"/><line x1="8" x2="3" y1="12" y2="12"/><line x1="21" x2="16" y1="20" y2="20"/><line x1="12" x2="3" y1="20" y2="20"/><line x1="14" x2="14" y1="2" y2="6"/><line x1="8" x2="8" y1="10" y2="14"/><line x1="16" x2="16" y1="18" y2="22"/></svg>',
                ],
                [
                    'label' => 'Administrators',
                    'title' => 'Administrators',
                    'href' => route('admin.admins'),
                    'active' => request()->routeIs('admin.admins*', 'admin.admin.*'),
                    'icon' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M22 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/></svg>',
                ],
                [
                    'label' => 'Permissions',
                    'title' => 'Permissions',
                    'href' => route('admin.roles.index'),
                    'active' => request()->routeIs('admin.roles*'),
                    'icon' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect width="18" height="11" x="3" y="11" rx="2" ry="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/></svg>',
                ],
                [
                    'label' => 'Privacy & Terms',
                    'title' => 'Privacy & terms',
                    'href' => route('admin.policies.edit'),
                    'active' => request()->routeIs('admin.policies*'),
                    'icon' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/><line x1="16" x2="8" y1="13" y2="13"/><line x1="16" x2="8" y1="17" y2="17"/></svg>',
                ],
                [
                    'label' => 'Health & Backups',
                    'title' => 'System maintenance',
                    'href' => route('admin.system-update.index'),
                    'active' => request()->routeIs('admin.system-update*', 'admin.system-health*', 'admin.backups*'),
                    'icon' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M22 12h-2.48a2 2 0 0 0-1.93 1.46l-2.35 8.36a.25.25 0 0 1-.48 0L9.24 2.18a.25.25 0 0 0-.48 0l-2.35 8.36A2 2 0 0 1 4.49 12H2"/></svg>',
                ],
            ]);
        }

        $sections = [
            ['label' => 'Settings & Access', 'items' => $settingsItems],
        ];
        $backLink = [
            'href' => route('admin.dashboard'),
            'label' => 'Back to Operations',
            'title' => 'Dashboard',
            'dataTitle' => 'Dashboard',
            'ariaLabel' => 'Back to Operations',
            'class' => 'af-nav-back',
        ];
    } else {
        $primaryItems = [
            [
                'label' => 'School Operations',
                'title' => 'Dashboard',
                'href' => route('admin.dashboard'),
                'active' => request()->routeIs('admin.dashboard'),
                'icon' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect width="7" height="9" x="3" y="3" rx="1"/><rect width="7" height="5" x="14" y="3" rx="1"/><rect width="7" height="9" x="14" y="12" rx="1"/><rect width="7" height="5" x="3" y="16" rx="1"/></svg>',
            ],
            [
                'label' => 'Academic Management',
                'title' => 'Academic Management',
                'href' => route('admin.academic.overview'),
                'active' => $isAcademicRoute,
                'icon' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M21.42 10.922a1 1 0 0 0-.019-1.838L12.83 5.18a2 2 0 0 0-1.66 0L2.6 9.08a1 1 0 0 0 0 1.832l8.57 3.908a2 2 0 0 0 1.66 0z"/><path d="M22 10v6"/><path d="M6 12.5V16a6 3 0 0 0 12 0v-3.5"/></svg>',
            ],
            [
                'label' => 'Reports & Analytics',
                'title' => 'Reports & analytics',
                'href' => route('admin.reports'),
                'active' => request()->routeIs('admin.reports*'),
                'icon' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 3v16a2 2 0 0 0 2 2h16"/><path d="M18 17V9"/><path d="M13 17V5"/><path d="M8 17v-3"/></svg>',
            ],
            [
                'label' => 'School Calendar',
                'title' => 'School calendar',
                'href' => route('admin.calendar'),
                'active' => request()->routeIs('admin.calendar*'),
                'icon' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M8 2v4"/><path d="M16 2v4"/><rect width="18" height="18" x="3" y="4" rx="2"/><path d="M3 10h18"/><path d="M8 14h.01"/><path d="M12 14h.01"/><path d="M16 14h.01"/></svg>',
            ],
            [
                'label' => 'Announcements',
                'title' => 'Announcements',
                'href' => route('admin.announcements.index'),
                'active' => request()->routeIs('admin.announcements*'),
                'badge' => $announcementsCount,
                'attrs' => $announcementsCount > 0 ? ['data-has-badge' => '1'] : [],
                'icon' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m3 11 18-5v12L3 14v-3z"/><path d="M11.6 16.8a3 3 0 1 1-5.8-1.6"/></svg>',
            ],
            [
                'label' => 'Parents & Guardians',
                'title' => 'Parents & guardians',
                'href' => route('admin.parents.index'),
                'active' => request()->routeIs('admin.parents*'),
                'badge' => $unlinkedParentsCount,
                'attrs' => $unlinkedParentsCount > 0 ? ['data-has-badge' => '1'] : [],
                'icon' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M22 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/></svg>',
            ],
        ];

        if ($canViewAuditLogs) {
            $primaryItems[] = [
                'label' => 'Audit Logs',
                'title' => 'Audit logs',
                'href' => route('admin.activity.log'),
                'active' => request()->routeIs('admin.activity.log*'),
                'icon' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M15 12h-5"/><path d="M15 8h-5"/><path d="M19 17V5a2 2 0 0 0-2-2H4"/><path d="M8 21h12a2 2 0 0 0 2-2v-1a1 1 0 0 0-1-1H11a1 1 0 0 0-1 1v1a2 2 0 1 1-4 0V5a2 2 0 1 0-4 0v2a1 1 0 0 0 1 1h3"/></svg>',
            ];
        }

        $sections = [
            ['label' => null, 'items' => $primaryItems],
        ];
        $backLink = null;
    }
@endphp

@include('layouts.sidebars.partials.brand-header', [
    'prefix' => 'af',
    'homeUrl' => route('admin.dashboard'),
    'brandExtraClass' => 'admin-sidebar-brand',
    'toggleId' => 'afSidebarToggleBtn',
    'subLabel' => $isSettingsMode ? 'Settings' : null,
])

@include('layouts.sidebars.partials.nav-items', [
    'prefix' => 'af',
    'navClass' => 'af-nav',
    'navId' => 'adminSidebarLinks',
    'navLabel' => 'Primary admin links',
    'backLink' => $backLink,
    'sections' => $sections,
])
