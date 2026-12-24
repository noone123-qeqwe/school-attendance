@php
    $adminUser = Auth::user();
    $routeName = request()->route()?->getName();
    $shell = $adminShellData ?? [
        'announcementsCount' => 0,
        'unlinkedParentsCount' => 0,
        'pendingExcusesCount' => 0,
        'unreadNotificationsCount' => (int) ($adminUnreadCount ?? 0),
        'initials' => 'AD',
        'shortName' => $adminUser?->name ?? 'Administrator',
        'subRoleLabel' => 'Administrator',
    ];

    $canMutate = (bool) $adminUser?->canMutateAsAdmin();
    $canViewAuditLogs = (bool) $adminUser?->canViewAdminAuditLogs();
    $isAuditor = !$canMutate;
    $hasCustomAvatar = !empty($adminUser?->profile_image);
    $avatarUrl = $hasCustomAvatar ? $adminUser->profile_photo_url_with_version : null;

    $announcementsCount = (int) ($shell['announcementsCount'] ?? 0);
    $unlinkedParentsCount = (int) ($shell['unlinkedParentsCount'] ?? 0);
    $unreadNotifs = (int) ($shell['unreadNotificationsCount'] ?? 0);

    $adminContext = $adminUser ? \App\Support\AdminNavigation::context($adminUser, $routeName) : ['title' => 'School Operations', 'group' => 'Workspace'];
    $isAcademicRoute = \App\Support\AdminNavigation::academicContext($routeName, $adminUser) !== null;
    $isSettingsMode = request()->routeIs(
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

    $resolvedPageTitle = html_entity_decode(trim((string) View::yieldContent('page-title')), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    if ($resolvedPageTitle === '' || strcasecmp($resolvedPageTitle, 'Dashboard') === 0) {
        $resolvedPageTitle = request()->routeIs('admin.dashboard') ? 'School Operations' : ($adminContext['title'] ?? 'School Operations');
    }

    $mobileTabs = $adminUser ? \App\Support\MobileNavigation::tabs($adminUser) : [];
    $primaryRoutes = $adminUser ? \App\Support\MobileNavigation::primaryRoutes($adminUser) : [];
    $adminNavGroups = $adminUser ? \App\Support\AdminNavigation::groups($adminUser) : [];

    $reverbEnabled = config('broadcasting.default') === 'reverb'
        && filled(config('broadcasting.connections.reverb.key'))
        && filled(config('broadcasting.connections.reverb.options.host'))
        && strtolower((string) config('broadcasting.connections.reverb.options.scheme', 'https')) === 'https';

    $isGateRoute = request()->routeIs('admin.2fa.*', 'password.change.form') || (bool) ($adminUser?->must_change_password);
    $schoolDisplayName = (string) config('app.name', 'Smart Attendance');
    try {
        $configuredSchool = trim((string) \App\Models\Setting::get('school_name', ''));
        if ($configuredSchool !== '') {
            $schoolDisplayName = $configuredSchool;
        }
    } catch (\Throwable) {
        // Ignore if settings table is not migrated yet.
    }
    $showMobileBack = !request()->routeIs('admin.dashboard');
    $mobileBackHref = match (true) {
        request()->routeIs('admin.student.*', 'admin.students.preview', 'admin.student') => route('admin.students'),
        request()->routeIs('admin.teacher.*') => route('admin.teachers'),
        request()->routeIs('admin.admin.*') => route('admin.admins'),
        request()->routeIs('admin.subjects.*', 'admin.enrollments.*') => route('admin.subjects'),
        request()->routeIs('admin.attendance.preview') => route('admin.attendance'),
        request()->routeIs('admin.class-terms.index') => route('admin.subjects'),
        request()->routeIs('admin.mis-imports.show') => route('admin.mis-imports.index'),
        request()->routeIs('admin.mis-imports.mapping') => route('admin.mis-imports.show', request()->route('batch')),
        $isAcademicRoute && !request()->routeIs('admin.academic.overview') => route('admin.academic.overview'),
        default => route('admin.dashboard'),
    };
@endphp
<!doctype html>
<html lang="en" data-admin-theme="dark" class="dark">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="auth-user-id" content="{{ Auth::id() ?? '' }}">
    @if($reverbEnabled)
    <meta name="reverb-app-key" content="{{ config('broadcasting.connections.reverb.key') }}">
    <meta name="reverb-host" content="{{ config('broadcasting.connections.reverb.options.host') }}">
    <meta name="reverb-port" content="{{ config('broadcasting.connections.reverb.options.port') }}">
    <meta name="reverb-scheme" content="{{ config('broadcasting.connections.reverb.options.scheme', 'https') }}">
    @endif
    <title>{{ $resolvedPageTitle }} — {{ config('app.name') }}</title>

    @include('partials.pwa-tags')
    @include('partials.alert-banner-assets')

    <script @cspNonce>
        (function () {
            try {
                localStorage.removeItem('admin_portal_theme');
                document.documentElement.setAttribute('data-admin-theme', 'dark');
                document.documentElement.classList.add('dark');
                var meta = document.querySelector('meta[name="theme-color"]');
                if (meta) meta.setAttribute('content', '#0E0709');
            } catch (e) {}
        })();
    </script>

    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link rel="preconnect" href="https://cdn.jsdelivr.net" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&family=JetBrains+Mono:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet" integrity="sha384-9ndCyUaIbzAi2FUVXJi0CjmCapSmO7SnpJef0486qhLnuZ2cdeRhO02iuK6FUUVM" crossorigin="anonymous">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.1/font/bootstrap-icons.css" integrity="sha384-4LISF5TTJX/fLmGSxO53rV4miRxdg84mZsxmO8Rx5jGtp/LbrixFETvWa5a6sESd" crossorigin="anonymous">
    @if(request()->routeIs('admin.profile*'))
        <link rel="stylesheet" href="{{ asset('css/profile-photo-manager.css') }}?v={{ filemtime(public_path('css/profile-photo-manager.css')) }}">
    @endif
    <link rel="stylesheet" href="{{ asset('css/osmena-tokens.css') }}?v={{ filemtime(public_path('css/osmena-tokens.css')) }}">
    <link rel="stylesheet" href="{{ asset('css/command-palette.css') }}?v={{ filemtime(public_path('css/command-palette.css')) }}">
    <link rel="stylesheet" href="{{ asset('css/admin-frontend.css') }}?v={{ filemtime(public_path('css/admin-frontend.css')) }}">
    <link rel="stylesheet" href="{{ asset('css/portal-sidebar.css') }}?v={{ filemtime(public_path('css/portal-sidebar.css')) }}">
    @if(request()->routeIs('admin.settings*'))
        <link rel="stylesheet" href="{{ asset('css/settings-polish.css') }}?v={{ filemtime(public_path('css/settings-polish.css')) }}">
    @endif
    @if(request()->routeIs('admin.profile*', 'admin.settings*'))
        <link rel="stylesheet" href="{{ asset('css/settings-content-ux.css') }}?v={{ filemtime(public_path('css/settings-content-ux.css')) }}">
    @endif
    <script @cspNonce src="{{ asset('js/gps-sampler.js') }}?v={{ filemtime(public_path('js/gps-sampler.js')) }}" defer></script>
    @if($reverbEnabled && !$isGateRoute)
        @vite(['resources/js/app.js'])
    @endif
    @stack('styles')
</head>
<body class="af-body admin-portal {{ $isGateRoute ? 'af-gate-mode' : '' }}">
    <a href="#mainContent" class="af-skip-link">Skip to main content</a>
    <div class="af-nav-progress" id="afNavProgress" aria-hidden="true"></div>

    @if($isGateRoute)
        <main class="af-content af-gate-main" id="mainContent">
            @yield('content')
        </main>
    @else
        <div class="af-shell">
            {{-- ── Desktop Sidebar (268px expanded / 72px mini — Unified Portal Sidebar) ── --}}
            <aside class="af-sidebar oc-sidebar" id="sidebar" aria-label="Admin workspace navigation">
                @hasSection('role-sidebar')
                    @yield('role-sidebar')
                @else
                    @include('layouts.sidebars.admin')
                @endif

                @php
                    $afAccountItems = [
                        [
                            'href' => route('admin.profile'),
                            'label' => 'Account & Settings',
                            'icon' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12.22 2h-.44a2 2 0 0 0-2 2v.18a2 2 0 0 1-1 1.73l-.43.25a2 2 0 0 1-2 0l-.15-.08a2 2 0 0 0-2.73.73l-.22.38a2 2 0 0 0 .73 2.73l.15.1a2 2 0 0 1 1 1.72v.51a2 2 0 0 1-1 1.74l-.15.09a2 2 0 0 0-.73 2.73l.22.38a2 2 0 0 0 2.73.73l.15-.08a2 2 0 0 1 2 0l.43.25a2 2 0 0 1 1 1.73V20a2 2 0 0 0 2 2h.44a2 2 0 0 0 2-2v-.18a2 2 0 0 1 1-1.73l.43-.25a2 2 0 0 1 2 0l.15.08a2 2 0 0 0 2.73-.73l.22-.39a2 2 0 0 0-.73-2.73l-.15-.08a2 2 0 0 1-1-1.74v-.5a2 2 0 0 1 1-1.74l.15-.09a2 2 0 0 0 .73-2.73l-.22-.38a2 2 0 0 0-2.73-.73l-.15.08a2 2 0 0 1-2 0l-.43-.25a2 2 0 0 1-1-1.73V4a2 2 0 0 0-2-2z"/><circle cx="12" cy="12" r="3"/></svg>',
                        ],
                    ];
                    if ($canMutate) {
                        $afAccountItems[] = [
                            'href' => route('admin.settings'),
                            'label' => 'System Settings',
                            'icon' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><line x1="21" x2="14" y1="4" y2="4"/><line x1="10" x2="3" y1="4" y2="4"/><line x1="21" x2="12" y1="12" y2="12"/><line x1="8" x2="3" y1="12" y2="12"/><line x1="21" x2="16" y1="20" y2="20"/><line x1="12" x2="3" y1="20" y2="20"/><line x1="14" x2="14" y1="2" y2="6"/><line x1="8" x2="8" y1="10" y2="14"/><line x1="16" x2="16" y1="18" y2="22"/></svg>',
                        ];
                        $afAccountItems[] = [
                            'href' => route('admin.system-update.index'),
                            'label' => 'Health & Backups',
                            'icon' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M22 12h-2.48a2 2 0 0 0-1.93 1.46l-2.35 8.36a.25.25 0 0 1-.48 0L9.24 2.18a.25.25 0 0 0-.48 0l-2.35 8.36A2 2 0 0 1 4.49 12H2"/></svg>',
                        ];
                    }
                @endphp

                @include('layouts.sidebars.partials.account-footer', [
                    'prefix' => 'af',
                    'popoverId' => 'afAccountPopover',
                    'popoverLabel' => 'Admin account options',
                    'triggerId' => 'afAccountTriggerBtn',
                    'triggerLabel' => 'Open admin account menu',
                    'fullName' => $adminUser->name,
                    'shortName' => $shell['shortName'],
                    'identitySub' => $adminUser->employee_id ?: $adminUser->email,
                    'roleLabel' => $shell['subRoleLabel'],
                    'initials' => $shell['initials'],
                    'avatarUrl' => $avatarUrl,
                    'items' => $afAccountItems,
                    'logoutAttrs' => ['data-open-af-modal' => 'logoutConfirmModal'],
                ])
            </aside>

            {{-- ── Main Workspace ── --}}
            <div class="af-main-wrap">
                <header class="af-topbar" id="topHeader">
                    <div class="af-topbar-left">
                        @if($showMobileBack)
                            <a href="{{ $mobileBackHref }}" class="mobile-back-btn d-md-none" aria-label="Go back">
                                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m12 19-7-7 7-7"/><path d="M19 12H5"/></svg>
                            </a>
                        @else
                            <img src="{{ asset('images/logo.png') }}" alt="{{ config('app.name') }}" class="af-mobile-crest">
                        @endif
                        <div class="af-topbar-title-wrap">
                            <span class="af-topbar-title">{{ $resolvedPageTitle }}</span>
                            <div class="af-topbar-mobile-sub">{{ $schoolDisplayName }}</div>
                        </div>
                    </div>

                    <div class="af-topbar-right">
                        {{-- Command Palette Trigger (Desktop Pill + Mobile Icon) --}}
                        <button type="button" class="af-cmd-trigger" data-open-cmd-palette aria-label="Search admin pages">
                            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="11" cy="11" r="8"/><path d="m21 21-4.3-4.3"/></svg>
                            <span>Search admin...</span>
                            <kbd class="af-cmd-kbd">Ctrl K</kbd>
                        </button>
                        <button type="button" class="af-icon-btn af-mobile-search-btn" data-open-cmd-palette aria-label="Search admin pages">
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="11" cy="11" r="8"/><path d="m21 21-4.3-4.3"/></svg>
                        </button>

                        @unless($isAuditor)
                            <a href="{{ route('admin.announcements.index') }}" class="af-btn af-btn-primary af-topbar-announce-btn">
                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m3 11 18-5v12L3 14v-3z"/><path d="M11.6 16.8a3 3 0 1 1-5.8-1.6"/></svg>
                                <span>Announce</span>
                            </a>
                        @endunless

                        {{-- Notification Bell Button (Dropdown detached outside .af-topbar to prevent backdrop-filter trapping) --}}
                        <div class="af-notif-wrap">
                            <button type="button"
                                    class="af-icon-btn"
                                    id="topNavNotifBtn"
                                    data-poll-url="{{ route('notifications.poll') }}"
                                    data-mark-all-url="{{ route('admin.notifications.markAllRead') }}"
                                    aria-label="Notifications"
                                    aria-expanded="false"
                                    aria-controls="afNotifDropdown">
                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M6 8a6 6 0 0 1 12 0c0 7 3 9 3 9H3s3-2 3-9"/><path d="M10.3 21a1.94 1.94 0 0 0 3.4 0"/></svg>
                                <span class="af-notif-dot" id="topNavNotifDot" @if($unreadNotifs === 0) hidden @endif></span>
                                <span class="af-badge af-notif-badge-num" id="topNavNotifBadge" @if($unreadNotifs === 0) hidden @endif>{{ $unreadNotifs > 99 ? '99+' : $unreadNotifs }}</span>
                            </button>
                        </div>

                        {{-- Mobile Avatar Button --}}
                        <button type="button" class="af-mobile-avatar-btn" id="afMobileAccountBtn" data-open-af-modal="afMobileAccountModal" aria-label="Admin settings and account">
                            <span class="af-avatar">
                                @if($avatarUrl)
                                    <img src="{{ $avatarUrl }}" alt="{{ $adminUser->name }}">
                                @else
                                    {{ $shell['initials'] }}
                                @endif
                            </span>
                        </button>
                    </div>
                </header>

                <main class="af-content" id="mainContent">
                    @include('partials.admin-page-context')

                    @if(session('success'))
                        <div class="af-flash-banner is-success" role="status">
                            <i class="bi bi-check-circle-fill" aria-hidden="true"></i>
                            <span>{{ session('success') }}</span>
                        </div>
                    @endif
                    @if(session('error'))
                        <div class="af-flash-banner is-error" role="alert">
                            <i class="bi bi-exclamation-octagon-fill" aria-hidden="true"></i>
                            <span>{{ session('error') }}</span>
                        </div>
                    @endif
                    @if(session('info'))
                        <div class="af-flash-banner is-info" role="status">
                            <i class="bi bi-info-circle-fill" aria-hidden="true"></i>
                            <span>{{ session('info') }}</span>
                        </div>
                    @endif

                    @yield('content')
                </main>
            </div>
        </div>

        {{-- Detached Notification Dropdown (outside .af-topbar so backdrop-filter never traps fixed positioning or z-index) --}}
        <div class="af-notif-dropdown" id="afNotifDropdown" role="region" aria-label="Recent notifications">
            <div class="af-notif-dd-head">
                <span class="af-notif-dd-title">Notifications</span>
                @unless($isAuditor)
                    <button type="button" class="af-notif-dd-mark" id="afNotifMarkAllBtn" @if($unreadNotifs === 0) hidden @endif>Mark all read</button>
                @endunless
            </div>
            <div class="af-notif-dd-list" id="topNavNotifList">
                <div class="af-notif-dd-empty">Loading notifications…</div>
            </div>
            <a href="{{ route('admin.notifications') }}" class="af-notif-dd-foot">
                <span>View all notifications</span>
                <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 12h14"/><path d="m12 5 7 7-7 7"/></svg>
            </a>
        </div>

        {{-- ── Mobile 5-Slot Bottom Navigation with Elevated Center Announce FAB ── --}}
        <nav class="mobile-bottom-nav af-bottom-nav" id="mobileBottomNav" aria-label="Mobile admin navigation">
            @foreach($mobileTabs as $tab)
                @php
                    $isActive = \App\Support\AdminNavigation::matches($tab['active'], $routeName);
                @endphp
                @if($tab['route'])
                    <a href="{{ route($tab['route'], $tab['query'] ?? []) }}"
                       class="af-bn-item {{ $isActive ? 'active' : '' }} {{ !empty($tab['featured']) ? 'is-fab' : '' }}"
                       @if($isActive) aria-current="page" @endif>
                        @if(!empty($tab['featured']))
                            <span class="af-bn-fab-box" aria-hidden="true">
                                <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="m3 11 18-5v12L3 14v-3z"/><path d="M11.6 16.8a3 3 0 1 1-5.8-1.6"/></svg>
                            </span>
                        @elseif($tab['key'] === 'admin.dashboard')
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect width="7" height="9" x="3" y="3" rx="1"/><rect width="7" height="5" x="14" y="3" rx="1"/><rect width="7" height="9" x="14" y="12" rx="1"/><rect width="7" height="5" x="3" y="16" rx="1"/></svg>
                        @elseif($tab['key'] === 'admin.academic.overview')
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M21.42 10.922a1 1 0 0 0-.019-1.838L12.83 5.18a2 2 0 0 0-1.66 0L2.6 9.08a1 1 0 0 0 0 1.832l8.57 3.908a2 2 0 0 0 1.66 0z"/><path d="M22 10v6"/><path d="M6 12.5V16a6 3 0 0 0 12 0v-3.5"/></svg>
                        @elseif($tab['key'] === 'admin.calendar')
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M8 2v4"/><path d="M16 2v4"/><rect width="18" height="18" x="3" y="4" rx="2"/><path d="M3 10h18"/></svg>
                        @else
                            <i class="bi {{ $tab['icon'] }}" style="font-size:18px;" aria-hidden="true"></i>
                        @endif
                        <span>{{ $tab['shortLabel'] }}</span>
                    </a>
                @else
                    <button type="button"
                            class="af-bn-item {{ $isActive ? 'active' : '' }}"
                            data-open-af-modal="moreSheet"
                            aria-haspopup="dialog"
                            aria-controls="moreSheet">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect width="18" height="18" x="3" y="3" rx="2"/><path d="M3 12h18"/><path d="M12 3v18"/></svg>
                        @if($unlinkedParentsCount > 0)
                            <span class="af-bn-badge">{{ $unlinkedParentsCount }}</span>
                        @endif
                        <span>{{ $tab['shortLabel'] }}</span>
                    </button>
                @endif
            @endforeach
        </nav>

        {{-- ── Mobile More Sheet (Zero Overlap with Bottom Nav Primary Routes) ── --}}
        <div class="af-modal-backdrop" id="moreSheet" role="dialog" aria-modal="true" aria-hidden="true" aria-labelledby="moreSheetTitle">
            <div class="af-modal-card">
                <div class="af-modal-head">
                    <div>
                        <h3 id="moreSheetTitle">Admin Workspace</h3>
                        <p>Operations, family records, and system access</p>
                    </div>
                    <button type="button" class="af-modal-close" data-close-modal="moreSheet" aria-label="Close">
                        <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M18 6 6 18"/><path d="m6 6 12 12"/></svg>
                    </button>
                </div>
                <div class="af-modal-body" id="moreSheetContent">
                    @foreach($adminNavGroups as $group)
                        @php
                            $secondaryItems = array_values(array_filter(
                                $group['items'],
                                static fn (array $item): bool => !in_array($item[1], $primaryRoutes, true)
                            ));
                        @endphp
                        @if(count($secondaryItems) > 0)
                            <div class="af-more-group-title">{{ $group['label'] }}</div>
                            <div class="af-more-list">
                                @foreach($secondaryItems as $item)
                                    @php
                                        $moreBadge = match ($item[1]) {
                                            'admin.parents.index' => $unlinkedParentsCount,
                                            'admin.announcements.index' => $announcementsCount,
                                            default => 0,
                                        };
                                    @endphp
                                    <a href="{{ route($item[1]) }}" class="af-more-link">
                                        <i class="bi {{ $item[2] }}" aria-hidden="true"></i>
                                        <span class="af-more-link-label">{{ $item[0] }}</span>
                                        @if($moreBadge > 0)
                                            <span class="af-badge af-more-link-badge">{{ $moreBadge }}</span>
                                        @endif
                                    </a>
                                @endforeach
                            </div>
                        @endif
                    @endforeach
                </div>
            </div>
            <button type="button" class="af-modal-circle-close" data-close-modal="moreSheet" aria-label="Close workspace menu">
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M18 6 6 18"/><path d="m6 6 12 12"/></svg>
            </button>
        </div>

        {{-- ── Mobile Account & Theme Modal ── --}}
        <div class="af-modal-backdrop" id="afMobileAccountModal" role="dialog" aria-modal="true" aria-hidden="true" aria-labelledby="afMobileAccountTitle">
            <div class="af-modal-card is-sm">
                <div class="af-modal-head">
                    <div style="display:flex;align-items:center;gap:10px;min-width:0;">
                        <span class="af-avatar">
                            @if($avatarUrl)
                                <img src="{{ $avatarUrl }}" alt="{{ $adminUser->name }}">
                            @else
                                {{ $shell['initials'] }}
                            @endif
                        </span>
                        <div style="min-width:0;">
                            <h3 id="afMobileAccountTitle" style="white-space:nowrap;overflow:hidden;text-overflow:ellipsis;">{{ $adminUser->name }}</h3>
                            <p>{{ $shell['subRoleLabel'] }}</p>
                        </div>
                    </div>
                    <button type="button" class="af-modal-close" data-close-modal="afMobileAccountModal" aria-label="Close">
                        <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M18 6 6 18"/><path d="m6 6 12 12"/></svg>
                    </button>
                </div>
                <div class="af-modal-body af-modal-stack">
                    <a href="{{ route('admin.profile') }}" class="af-more-link"><i class="bi bi-shield-check" aria-hidden="true"></i><span>Account &amp; 2FA</span></a>
                    @if($canMutate)
                        <a href="{{ route('admin.settings') }}" class="af-more-link"><i class="bi bi-sliders" aria-hidden="true"></i><span>System Settings</span></a>
                        <a href="{{ route('admin.system-update.index') }}" class="af-more-link"><i class="bi bi-tools" aria-hidden="true"></i><span>Health &amp; Backups</span></a>
                    @endif
                    <button type="button" class="af-btn af-btn-danger af-btn-full" data-switch-af-modal="afMobileAccountModal:logoutConfirmModal">
                        Sign out
                    </button>
                </div>
            </div>
            <button type="button" class="af-modal-circle-close" data-close-modal="afMobileAccountModal" aria-label="Close account menu">
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M18 6 6 18"/><path d="m6 6 12 12"/></svg>
            </button>
        </div>

        {{-- ── Logout Confirmation Modal ── --}}
        <div class="af-modal-backdrop" id="logoutConfirmModal" role="dialog" aria-modal="true" aria-hidden="true" aria-labelledby="logoutConfirmTitle">
            <div class="af-modal-card is-sm">
                <div class="af-modal-head">
                    <div>
                        <h3 id="logoutConfirmTitle">Sign out of Admin Portal</h3>
                        <p>Your 2FA session will be cleared on this device.</p>
                    </div>
                    <button type="button" class="af-modal-close" data-close-modal="logoutConfirmModal" aria-label="Close">
                        <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M18 6 6 18"/><path d="m6 6 12 12"/></svg>
                    </button>
                </div>
                <div class="af-modal-foot">
                    <button type="button" class="af-btn af-btn-ghost" data-close-modal="logoutConfirmModal">Cancel</button>
                    <form method="POST" action="{{ route('logout') }}" style="margin:0;">
                        @csrf
                        <button type="submit" class="af-btn af-btn-danger">Sign out</button>
                    </form>
                </div>
            </div>
        </div>

        {{-- ── Reusable Non-Blocking Action Confirmation Modal ── --}}
        <div class="af-modal-backdrop" id="afConfirmModal" role="dialog" aria-modal="true" aria-hidden="true" aria-labelledby="afConfirmTitle">
            <div class="af-modal-card is-sm">
                <div class="af-modal-head">
                    <div>
                        <h3 id="afConfirmTitle">Confirm action</h3>
                        <p id="afConfirmMessage">Are you sure you want to continue?</p>
                    </div>
                    <button type="button" class="af-modal-close" id="afConfirmCloseBtn" data-close-modal="afConfirmModal" aria-label="Close">
                        <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M18 6 6 18"/><path d="m6 6 12 12"/></svg>
                    </button>
                </div>
                <div class="af-modal-foot">
                    <button type="button" class="af-btn af-btn-ghost" id="afConfirmCancelBtn" data-close-modal="afConfirmModal">Cancel</button>
                    <button type="button" class="af-btn af-btn-danger" id="afConfirmAcceptBtn">Confirm</button>
                </div>
            </div>
        </div>

        {{-- Global Command Palette (Ctrl+K) --}}
        <x-command-palette />
    @endif

    <div class="af-toast-container" id="toastContainer" aria-live="polite" aria-atomic="true"></div>

    <script @cspNonce src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js" integrity="sha384-geWF76RCwLtnZ8qwWowPQNguL3RmwHVBC9FhGdlKrxdiJJigb/j/68SIy3Te4Bkz" crossorigin="anonymous"></script>
    <script @cspNonce src="{{ asset('js/admin-frontend.js') }}?v={{ filemtime(public_path('js/admin-frontend.js')) }}"></script>
    <script @cspNonce src="{{ asset('js/admin-workspace.js') }}?v={{ filemtime(public_path('js/admin-workspace.js')) }}"></script>
    @include('partials.navigation-controls')
    @include('partials.pwa-body')
    @yield('scripts')
    @stack('scripts')
</body>
</html>
