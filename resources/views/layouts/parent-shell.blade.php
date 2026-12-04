@php
    $parentUser = Auth::user();
    $shell = $parentShellData ?? [
        'childrenCount' => 0,
        'pendingExcusesCount' => 0,
        'unreadAlertsCount' => (int) ($parentUnreadCount ?? 0),
        'selectedChildId' => null,
        'initials' => 'GD',
        'shortName' => $parentUser?->name ?? 'Guardian',
        'childrenList' => [],
    ];
    $isGateRoute = request()->routeIs('password.change.form') || (bool) ($parentUser?->must_change_password);
    $hasCustomAvatar = !empty($parentUser?->profile_image);
    $avatarUrl = $hasCustomAvatar ? $parentUser->profile_photo_url_with_version : null;

    $selectedChildId = $shell['selectedChildId'] ?? null;
    $childrenList = $shell['childrenList'] ?? [];
    $selectedChildItem = collect($childrenList)->firstWhere('id', $selectedChildId) ?? ($childrenList[0] ?? null);
    $pendingExcuses = (int) ($shell['pendingExcusesCount'] ?? 0);
    $unreadAlerts = (int) ($shell['unreadAlertsCount'] ?? 0);
    $childrenCount = (int) ($shell['childrenCount'] ?? 0);

    $resolvedPageTitle = html_entity_decode(trim((string) View::yieldContent('page-title')), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    if ($resolvedPageTitle === '') {
        $resolvedPageTitle = match (true) {
            request()->routeIs('parent.dashboard') => 'Family Overview',
            request()->routeIs('parent.calendar*', 'parent.attendance.calendar', 'parent.child') => 'Attendance & School Calendar',
            request()->routeIs('parent.child.warnings') => 'Warnings & Notices',
            request()->routeIs('parent.schedule') => 'Class Schedule',
            request()->routeIs('parent.excuses', 'parent.excuse.show') => 'Excuse Requests',
            request()->routeIs('parent.excuses.create_general', 'parent.child.excuse') => 'Submit Excuse Letter',
            request()->routeIs('parent.notifications*') => 'Attendance Alerts',
            request()->routeIs('parent.link*') => 'My Children',
            request()->routeIs('parent.profile*') => 'Account Settings',
            default => 'Parent Portal',
        };
    }

    $mobileSubTitle = match (true) {
        request()->routeIs('parent.calendar*', 'parent.attendance.calendar', 'parent.child') => $selectedChildItem['section_label'] ?? 'Osmeña Colleges Mobo',
        request()->routeIs('parent.schedule') => $selectedChildItem['name'] ?? 'Weekly Timetable',
        request()->routeIs('parent.excuses', 'parent.excuse.show') => $pendingExcuses . ' Pending',
        request()->routeIs('parent.notifications*') => $unreadAlerts . ' Unread',
        request()->routeIs('parent.link*') => $childrenCount . ' Linked',
        request()->routeIs('parent.profile*') => 'Parent / Guardian',
        default => 'Osmeña Colleges Mobo',
    };

    $showGlobalChildSwitcher = !empty($childrenList) && !request()->routeIs('parent.profile*', 'parent.link*', 'parent.excuses.create_general', 'parent.child.excuse', 'parent.excuse.show');
    $isMobileSubPage = request()->routeIs('parent.notifications*', 'parent.link*', 'parent.profile*', 'parent.excuses.create_general', 'parent.child.excuse', 'parent.excuse.show', 'parent.child.warnings');
    $mobileBackFallback = match (true) {
        request()->routeIs('parent.excuse.show', 'parent.excuses.create_general', 'parent.child.excuse') => route('parent.excuses'),
        request()->routeIs('parent.child.warnings') => route('parent.calendar', $selectedChildId ? ['child_id' => $selectedChildId] : []),
        default => route('parent.dashboard'),
    };

    $pfCommands = [
        [
            'label' => 'Family Overview',
            'hint' => 'Selected child attendance KPIs, subject breakdown, and check-ins',
            'keywords' => 'home dashboard overview family child attendance',
            'url' => \App\Support\ParentNavigation::url('parent.dashboard', $selectedChildId),
            'icon' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect width="7" height="9" x="3" y="3" rx="1"/><rect width="7" height="5" x="14" y="3" rx="1"/><rect width="7" height="9" x="14" y="12" rx="1"/><rect width="7" height="5" x="3" y="16" rx="1"/></svg>',
        ],
        [
            'label' => 'Attendance & School Calendar',
            'hint' => 'Monthly attendance calendar, detailed records, and warnings',
            'keywords' => 'calendar attendance records logs holidays events warnings',
            'url' => \App\Support\ParentNavigation::url('parent.calendar', $selectedChildId),
            'icon' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M8 2v4"/><path d="M16 2v4"/><rect width="18" height="18" x="3" y="4" rx="2"/><path d="M3 10h18"/><path d="m9 16 2 2 4-4"/></svg>',
        ],
        [
            'label' => 'Class Schedule',
            'hint' => 'Weekly timetable, class rooms, and assigned instructors',
            'keywords' => 'schedule timetable classes subjects rooms instructors',
            'url' => \App\Support\ParentNavigation::url('parent.schedule', $selectedChildId),
            'icon' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg>',
        ],
        [
            'label' => 'Submit Excuse Letter',
            'hint' => 'Send an absence excuse letter with supporting document',
            'keywords' => 'submit excuse absence letter upload document form',
            'url' => route('parent.excuses.create_general', $selectedChildId ? ['child_id' => $selectedChildId] : []),
            'icon' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M4 22h14a2 2 0 0 0 2-2V7l-5-5H6a2 2 0 0 0-2 2v4"/><path d="M14 2v4a2 2 0 0 0 2 2h4"/><path d="M3 15h6"/><path d="M6 12v6"/></svg>',
        ],
        [
            'label' => 'Excuse Requests',
            'hint' => 'Track pending, approved, and rejected excuse letters',
            'keywords' => 'excuses requests status history pending approved',
            'url' => route('parent.excuses'),
            'icon' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M15 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V7Z"/><path d="M14 2v4a2 2 0 0 0 2 2h4"/><path d="M10 9H8"/><path d="M16 13H8"/><path d="M16 17H8"/></svg>',
        ],
        [
            'label' => 'Attendance Alerts',
            'hint' => 'Read absence alerts, warning notices, and check-in messages',
            'keywords' => 'alerts notifications warnings messages unread',
            'url' => route('parent.notifications'),
            'icon' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M6 8a6 6 0 0 1 12 0c0 7 3 9 3 9H3s3-2 3-9"/><path d="M10.3 21a1.94 1.94 0 0 0 3.4 0"/></svg>',
        ],
        [
            'label' => 'My Children & Link Student',
            'hint' => 'Manage linked students or link a child with a 6-digit code',
            'keywords' => 'children link student code otp family unlink',
            'url' => route('parent.link.form'),
            'icon' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M22 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/></svg>',
        ],
        [
            'label' => 'Account Settings',
            'hint' => 'Profile photo, email, password, passkeys, recovery codes, theme',
            'keywords' => 'settings profile security password email passkey recovery preferences',
            'url' => route('parent.profile'),
            'icon' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12.22 2h-.44a2 2 0 0 0-2 2v.18a2 2 0 0 1-1 1.73l-.43.25a2 2 0 0 1-2 0l-.15-.08a2 2 0 0 0-2.73.73l-.22.38a2 2 0 0 0 .73 2.73l.15.1a2 2 0 0 1 1 1.72v.51a2 2 0 0 1-1 1.74l-.15.09a2 2 0 0 0-.73 2.73l.22.38a2 2 0 0 0 2.73.73l.15-.08a2 2 0 0 1 2 0l.43.25a2 2 0 0 1 1 1.73V20a2 2 0 0 0 2 2h.44a2 2 0 0 0 2-2v-.18a2 2 0 0 1 1-1.73l.43-.25a2 2 0 0 1 2 0l.15.08a2 2 0 0 0 2.73-.73l.22-.39a2 2 0 0 0-.73-2.73l-.15-.08a2 2 0 0 1-1-1.74v-.5a2 2 0 0 1 1-1.74l.15-.09a2 2 0 0 0 .73-2.73l-.22-.38a2 2 0 0 0-2.73-.73l-.15.08a2 2 0 0 1-2 0l-.43-.25a2 2 0 0 1-1-1.73V4a2 2 0 0 0-2-2z"/><circle cx="12" cy="12" r="3"/></svg>',
        ],
        [
            'label' => 'Toggle Light / Dark Theme',
            'hint' => 'Switch between Dark Oxblood and Light Porcelain',
            'keywords' => 'theme dark light oxblood porcelain appearance mode',
            'action' => 'toggleTheme',
            'icon' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="4"/><path d="M12 2v2"/><path d="M12 20v2"/><path d="m4.93 4.93 1.41 1.41"/><path d="m17.66 17.66 1.41 1.41"/><path d="M2 12h2"/><path d="M20 12h2"/><path d="m6.34 17.66-1.41 1.41"/><path d="m19.07 4.93-1.41 1.41"/></svg>',
        ],
    ];

    foreach ($childrenList as $childOpt) {
        $pfCommands[] = [
            'label' => 'View ' . $childOpt['name'],
            'hint' => ($childOpt['student_number'] ? 'ID ' . $childOpt['student_number'] . ' · ' : '') . $childOpt['section_label'],
            'keywords' => 'child student switch ' . $childOpt['name'] . ' ' . $childOpt['student_number'] . ' ' . $childOpt['section_label'],
            'url' => route('parent.dashboard', ['child_id' => $childOpt['id']]),
            'icon' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="8" r="5"/><path d="M20 21a8 8 0 0 0-16 0"/></svg>',
        ];
    }

    $bnHomeActive = request()->routeIs('parent.dashboard');
    $bnCalActive = request()->routeIs('parent.calendar*', 'parent.attendance.calendar', 'parent.child', 'parent.child.warnings');
    $bnExcuseFabActive = request()->routeIs('parent.excuses.create_general', 'parent.child.excuse');
    $bnSchedActive = request()->routeIs('parent.schedule');
    $bnReqActive = request()->routeIs('parent.excuses', 'parent.excuse.show');
    $reverbEnabled = config('broadcasting.default') === 'reverb'
        && filled(config('broadcasting.connections.reverb.key'))
        && filled(config('broadcasting.connections.reverb.options.host'))
        && strtolower((string) config('broadcasting.connections.reverb.options.scheme', 'https')) === 'https';
@endphp
<!doctype html>
<html lang="en" data-parent-theme="dark" class="dark">
<head>
    <script @cspNonce>
        (function () {
            try {
                var saved = localStorage.getItem('parent_portal_theme');
                var theme = saved === 'light' ? 'light' : 'dark';
                document.documentElement.setAttribute('data-parent-theme', theme);
                document.documentElement.classList.toggle('dark', theme === 'dark');
            } catch (e) {}
        })();
    </script>
    @include('partials.alert-banner-assets')
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover, interactive-widget=resizes-content">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="auth-user-id" content="{{ Auth::id() ?? '' }}">
    @if($reverbEnabled)
    <meta name="reverb-app-key" content="{{ config('broadcasting.connections.reverb.key') }}">
    <meta name="reverb-host" content="{{ config('broadcasting.connections.reverb.options.host') }}">
    <meta name="reverb-port" content="{{ config('broadcasting.connections.reverb.options.port') }}">
    <meta name="reverb-scheme" content="{{ config('broadcasting.connections.reverb.options.scheme') }}">
    @endif
    <title>{{ config('app.name') }} | @yield('portal-title', 'Parent Portal')</title>

    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link rel="preconnect" href="https://cdn.jsdelivr.net" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&family=JetBrains+Mono:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet" integrity="sha384-9ndCyUaIbzAi2FUVXJi0CjmCapSmO7SnpJef0486qhLnuZ2cdeRhO02iuK6FUUVM" crossorigin="anonymous">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.1/font/bootstrap-icons.css" integrity="sha384-4LISF5TTJX/fLmGSxO53rV4miRxdg84mZsxmO8Rx5jGtp/LbrixFETvWa5a6sESd" crossorigin="anonymous">

    @include('partials.pwa-tags')
    @if(request()->routeIs('parent.profile*'))
        <link rel="stylesheet" href="{{ asset('css/profile-photo-manager.css') }}?v={{ filemtime(public_path('css/profile-photo-manager.css')) }}">
    @endif
    <link rel="stylesheet" href="{{ asset('css/parent-frontend.css') }}?v={{ filemtime(public_path('css/parent-frontend.css')) }}">

    @if($reverbEnabled)
        @vite(['resources/js/app.js'])
    @endif
    @stack('styles')
</head>
<body @class([
    'pf-body',
    'parent-portal',
])
    data-notif-poll-url="{{ $isGateRoute ? '' : route('notifications.poll') }}"
    data-notif-read-url="{{ $isGateRoute ? '' : route('parent.notifications.read') }}">

    <a href="#mainContent" class="pf-skip-link">Skip to main content</a>
    <div class="pf-nav-progress" id="pfNavProgress" aria-hidden="true"></div>

    <div class="pf-shell">
        <aside class="pf-sidebar" id="sidebar" aria-label="Sidebar">
            @hasSection('role-sidebar')
                @yield('role-sidebar')
            @else
                @include('layouts.sidebars.parent')
            @endif

            <div class="pf-sidebar-footer">
                <div class="pf-account-popover" id="pfAccountPopover" role="menu" aria-label="Guardian account options">
                    <div class="pf-popover-head">
                        <strong>{{ $parentUser->name }}</strong>
                        <span>{{ $parentUser->email }}</span>
                    </div>
                    <a href="{{ route('parent.profile') }}" class="pf-popover-item" role="menuitem">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12.22 2h-.44a2 2 0 0 0-2 2v.18a2 2 0 0 1-1 1.73l-.43.25a2 2 0 0 1-2 0l-.15-.08a2 2 0 0 0-2.73.73l-.22.38a2 2 0 0 0 .73 2.73l.15.1a2 2 0 0 1 1 1.72v.51a2 2 0 0 1-1 1.74l-.15.09a2 2 0 0 0-.73 2.73l.22.38a2 2 0 0 0 2.73.73l.15-.08a2 2 0 0 1 2 0l.43.25a2 2 0 0 1 1 1.73V20a2 2 0 0 0 2 2h.44a2 2 0 0 0 2-2v-.18a2 2 0 0 1 1-1.73l.43-.25a2 2 0 0 1 2 0l.15.08a2 2 0 0 0 2.73-.73l.22-.39a2 2 0 0 0-.73-2.73l-.15-.08a2 2 0 0 1-1-1.74v-.5a2 2 0 0 1 1-1.74l.15-.09a2 2 0 0 0 .73-2.73l-.22-.38a2 2 0 0 0-2.73-.73l-.15.08a2 2 0 0 1-2 0l-.43-.25a2 2 0 0 1-1-1.73V4a2 2 0 0 0-2-2z"/><circle cx="12" cy="12" r="3"/></svg>
                        <span>Settings</span>
                    </a>
                    <a href="{{ route('parent.link.form') }}" class="pf-popover-item" role="menuitem">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M22 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/></svg>
                        <span>My Children</span>
                    </a>
                    <a href="{{ route('parent.notifications') }}" class="pf-popover-item" role="menuitem">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M6 8a6 6 0 0 1 12 0c0 7 3 9 3 9H3s3-2 3-9"/><path d="M10.3 21a1.94 1.94 0 0 0 3.4 0"/></svg>
                        <span>Alerts</span>
                    </a>
                    <button type="button" class="pf-popover-item is-danger" data-trigger-logout role="menuitem">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><polyline points="16 17 21 12 16 7"/><line x1="21" x2="9" y1="12" y2="12"/></svg>
                        <span>Sign out</span>
                    </button>
                </div>

                <button type="button" class="pf-account-trigger" id="pfSidebarAccountBtn" aria-haspopup="menu" aria-label="Open guardian account menu">
                    <span class="pf-avatar">
                        @if($hasCustomAvatar)
                            <img src="{{ $avatarUrl }}" class="user-avatar-img" alt="{{ $parentUser->name }}">
                        @else
                            {{ $shell['initials'] }}
                        @endif
                    </span>
                    <span class="pf-account-meta">
                        <span class="pf-account-name">{{ $shell['shortName'] }}</span>
                        <span class="pf-account-role">Parent / Guardian</span>
                    </span>
                    <svg class="pf-account-chevron" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m7 15 5 5 5-5"/><path d="m7 9 5-5 5 5"/></svg>
                </button>

                <button type="button" class="pf-theme-icon-btn" data-action="toggle-theme" title="Switch Light / Dark Theme" aria-label="Switch Light or Dark Theme">
                    <svg data-theme-icon-sun viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="4"/><path d="M12 2v2"/><path d="M12 20v2"/><path d="m4.93 4.93 1.41 1.41"/><path d="m17.66 17.66 1.41 1.41"/><path d="M2 12h2"/><path d="M20 12h2"/><path d="m6.34 17.66-1.41 1.41"/><path d="m19.07 4.93-1.41 1.41"/></svg>
                    <svg data-theme-icon-moon style="display:none;" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 3a6 6 0 0 0 9 9 9 9 0 1 1-9-9Z"/></svg>
                </button>
            </div>
        </aside>

        <div class="pf-main-wrap">
            <header class="pf-topbar" id="topHeader">
                <div class="pf-topbar-left">
                    @if($isMobileSubPage)
                        <a href="{{ $mobileBackFallback }}"
                           class="mobile-back-btn d-md-none"
                           id="pfMobileBackBtn"
                           aria-label="Go back">
                            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m12 19-7-7 7-7"/><path d="M19 12H5"/></svg>
                        </a>
                    @else
                        <img src="{{ asset('images/logo.png') }}" class="pf-mobile-crest" alt="Osmeña Colleges">
                    @endif
                    <div class="pf-topbar-brand-copy">
                        <div class="pf-topbar-title" id="pfTopbarTitle">{{ $resolvedPageTitle }}</div>
                        <div class="pf-topbar-mobile-sub" id="pfTopbarMobileSub">{{ $mobileSubTitle }}</div>
                    </div>
                </div>

                <div class="pf-topbar-right">
                    <button type="button"
                            id="headerSearchBar"
                            class="pf-cmd-trigger"
                            onclick="window.openCommandPalette?.()"
                            aria-label="Search child pages or actions (Ctrl + K)"
                            title="Quick jump (Ctrl + K)">
                        <span class="pf-cmd-trigger-left">
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="11" cy="11" r="8"/><path d="m21 21-4.3-4.3"/></svg>
                            <span>Quick jump...</span>
                        </span>
                        <span class="pf-kbd-group" aria-hidden="true">
                            <kbd class="pf-kbd" id="headerSearchModKey">Ctrl</kbd>
                            <kbd class="pf-kbd">K</kbd>
                        </span>
                    </button>

                    @if($showGlobalChildSwitcher)
                        <div class="pf-child-switcher" id="childSwitcherWrap">
                            <label for="globalChildSelect" class="pf-child-switcher-label">Child:</label>
                            <select id="globalChildSelect" class="pf-child-switcher-select" aria-label="Select child">
                                @foreach($childrenList as $childOpt)
                                    <option value="{{ $childOpt['id'] }}" @selected((int) $selectedChildId === (int) $childOpt['id'])>
                                        {{ $childOpt['name'] }} ({{ $childOpt['section_label'] }})
                                    </option>
                                @endforeach
                            </select>
                        </div>
                    @endif

                    <a href="{{ route('parent.excuses.create_general', $selectedChildId ? ['child_id' => $selectedChildId] : []) }}"
                       class="pf-topbar-cta"
                       id="headerSubmitExcuseBtn">
                        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 22h14a2 2 0 0 0 2-2V7l-5-5H6a2 2 0 0 0-2 2v4"/><path d="M14 2v4a2 2 0 0 0 2 2h4"/><path d="M3 15h6"/><path d="M6 12v6"/></svg>
                        <span>Submit Excuse</span>
                    </a>

                    <div class="pf-notif-wrap">
                        <button type="button" class="pf-icon-btn" id="topNavNotifBtn" aria-label="Alerts" aria-expanded="false">
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M6 8a6 6 0 0 1 12 0c0 7 3 9 3 9H3s3-2 3-9"/><path d="M10.3 21a1.94 1.94 0 0 0 3.4 0"/></svg>
                            <span class="pf-notif-dot" id="topNavNotifDot" @if($unreadAlerts <= 0) hidden @endif></span>
                            <span class="pf-notif-badge-num pf-oc-badge" id="topNavNotifCount" data-parent-unread-count @if($unreadAlerts <= 0) hidden @endif>{{ $unreadAlerts > 99 ? '99+' : $unreadAlerts }}</span>
                        </button>
                        <div class="pf-notif-dropdown" id="pfNotifDropdown" role="region" aria-label="Recent alerts">
                            <div class="pf-notif-dd-head">
                                <span class="pf-notif-dd-title">Attendance Alerts</span>
                                <button type="button" class="pf-notif-dd-mark" id="pfNotifMarkAllBtn" onclick="window.markAllRead?.()" @if($unreadAlerts <= 0) hidden @endif>
                                    Mark all read
                                </button>
                            </div>
                            <div class="pf-notif-dd-list" id="topNavNotifList">
                                <div class="pf-notif-dd-empty">Loading alerts...</div>
                            </div>
                            <a href="{{ route('parent.notifications') }}" class="pf-notif-dd-foot">
                                View all alerts
                                <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 12h14"/><path d="m12 5 7 7-7 7"/></svg>
                            </a>
                        </div>
                    </div>

                    <button type="button" class="pf-mobile-avatar-btn" id="pfMobileAvatarBtn" aria-label="Open guardian menu for {{ $parentUser->name }}">
                        <span class="pf-avatar">
                            @if($hasCustomAvatar)
                                <img src="{{ $avatarUrl }}" class="user-avatar-img" alt="{{ $parentUser->name }}">
                            @else
                                {{ $shell['initials'] }}
                            @endif
                        </span>
                    </button>
                </div>
            </header>

            <main class="pf-content{{ request()->routeIs('parent.profile*') ? ' is-narrow' : '' }}" id="mainContent">
                @yield('content')
            </main>
        </div>
    </div>

    {{-- Mobile 5-Slot Bottom Navigation with Elevated Maroon Excuse FAB --}}
    <nav class="mobile-bottom-nav pf-bottom-nav" id="mobileBottomNav" aria-label="Primary guardian navigation">
        <a href="{{ \App\Support\ParentNavigation::url('parent.dashboard', $selectedChildId) }}"
           class="pf-bn-item {{ $bnHomeActive ? 'active' : '' }}"
           data-parent-child-context
           @if($bnHomeActive) aria-current="page" @endif>
            <span class="pf-bn-icon">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect width="7" height="9" x="3" y="3" rx="1"/><rect width="7" height="5" x="14" y="3" rx="1"/><rect width="7" height="9" x="14" y="12" rx="1"/><rect width="7" height="5" x="3" y="16" rx="1"/></svg>
            </span>
            <span>Home</span>
        </a>

        <a href="{{ \App\Support\ParentNavigation::url('parent.calendar', $selectedChildId) }}"
           class="pf-bn-item {{ $bnCalActive ? 'active' : '' }}"
           data-parent-child-context
           @if($bnCalActive) aria-current="page" @endif>
            <span class="pf-bn-icon">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M8 2v4"/><path d="M16 2v4"/><rect width="18" height="18" x="3" y="4" rx="2"/><path d="M3 10h18"/><path d="m9 16 2 2 4-4"/></svg>
            </span>
            <span>Calendar</span>
        </a>

        <a href="{{ route('parent.excuses.create_general', $selectedChildId ? ['child_id' => $selectedChildId] : []) }}"
           class="pf-bn-fab-slot mbn-item-featured {{ $bnExcuseFabActive ? 'active' : '' }}"
           aria-label="Submit Excuse"
           @if($bnExcuseFabActive) aria-current="page" @endif>
            <span class="pf-bn-fab">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 22h14a2 2 0 0 0 2-2V7l-5-5H6a2 2 0 0 0-2 2v4"/><path d="M14 2v4a2 2 0 0 0 2 2h4"/><path d="M3 15h6"/><path d="M6 12v6"/></svg>
            </span>
            <span class="pf-bn-fab-label">Excuse</span>
        </a>

        <a href="{{ \App\Support\ParentNavigation::url('parent.schedule', $selectedChildId) }}"
           class="pf-bn-item {{ $bnSchedActive ? 'active' : '' }}"
           data-parent-child-context
           @if($bnSchedActive) aria-current="page" @endif>
            <span class="pf-bn-icon">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg>
            </span>
            <span>Schedule</span>
        </a>

        <a href="{{ route('parent.excuses') }}"
           class="pf-bn-item {{ $bnReqActive ? 'active' : '' }}"
           @if($bnReqActive) aria-current="page" @endif>
            <span class="pf-bn-icon">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M15 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V7Z"/><path d="M14 2v4a2 2 0 0 0 2 2h4"/><path d="M10 9H8"/><path d="M16 13H8"/><path d="M16 17H8"/></svg>
                @if($pendingExcuses > 0)
                    <span class="pf-bn-badge pf-oc-badge" aria-label="{{ $pendingExcuses }} pending requests">{{ $pendingExcuses > 99 ? '99+' : $pendingExcuses }}</span>
                @endif
            </span>
            <span>Requests</span>
        </a>
    </nav>

    {{-- Mobile Centered Floating Guardian Menu Modal --}}
    <div class="pf-modal-backdrop" id="pfMobileAccountModal" role="dialog" aria-modal="true" aria-hidden="true" aria-label="Guardian account menu">
        <div class="pf-modal-card is-sm">
            <div class="pf-mobile-acc-head">
                <span class="pf-avatar is-lg">
                    @if($hasCustomAvatar)
                        <img src="{{ $avatarUrl }}" class="user-avatar-img" alt="{{ $parentUser->name }}">
                    @else
                        {{ $shell['initials'] }}
                    @endif
                </span>
                <div class="pf-mobile-acc-copy">
                    <div class="pf-mobile-acc-name">{{ $parentUser->name }}</div>
                    <div class="pf-mono pf-mobile-acc-sub">Parent / Guardian · {{ $childrenCount }} {{ $childrenCount === 1 ? 'child' : 'children' }}</div>
                </div>
            </div>
            <div class="pf-mobile-acc-list">
                <a href="{{ route('parent.profile') }}" class="pf-popover-item is-lg">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12.22 2h-.44a2 2 0 0 0-2 2v.18a2 2 0 0 1-1 1.73l-.43.25a2 2 0 0 1-2 0l-.15-.08a2 2 0 0 0-2.73.73l-.22.38a2 2 0 0 0 .73 2.73l.15.1a2 2 0 0 1 1 1.72v.51a2 2 0 0 1-1 1.74l-.15.09a2 2 0 0 0-.73 2.73l.22.38a2 2 0 0 0 2.73.73l.15-.08a2 2 0 0 1 2 0l.43.25a2 2 0 0 1 1 1.73V20a2 2 0 0 0 2 2h.44a2 2 0 0 0 2-2v-.18a2 2 0 0 1 1-1.73l.43-.25a2 2 0 0 1 2 0l.15.08a2 2 0 0 0 2.73-.73l.22-.39a2 2 0 0 0-.73-2.73l-.15-.08a2 2 0 0 1-1-1.74v-.5a2 2 0 0 1 1-1.74l.15-.09a2 2 0 0 0 .73-2.73l-.22-.38a2 2 0 0 0-2.73-.73l-.15.08a2 2 0 0 1-2 0l-.43-.25a2 2 0 0 1-1-1.73V4a2 2 0 0 0-2-2z"/><circle cx="12" cy="12" r="3"/></svg>
                    <span>Account Settings</span>
                </a>
                <a href="{{ route('parent.link.form') }}" class="pf-popover-item is-lg">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M22 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/></svg>
                    <span>My Children</span>
                </a>
                <a href="{{ route('parent.notifications') }}" class="pf-popover-item is-lg">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M6 8a6 6 0 0 1 12 0c0 7 3 9 3 9H3s3-2 3-9"/><path d="M10.3 21a1.94 1.94 0 0 0 3.4 0"/></svg>
                    <span>Attendance Alerts</span>
                </a>
                <button type="button" class="pf-popover-item is-lg" data-action="toggle-theme">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="4"/><path d="M12 2v2"/><path d="M12 20v2"/><path d="m4.93 4.93 1.41 1.41"/><path d="m17.66 17.66 1.41 1.41"/><path d="M2 12h2"/><path d="M20 12h2"/><path d="m6.34 17.66-1.41 1.41"/><path d="m19.07 4.93-1.41 1.41"/></svg>
                    <span>Switch Light / Dark Theme</span>
                </button>
                <div class="pf-popover-divider"></div>
                <button type="button" class="pf-popover-item is-lg is-danger" data-trigger-logout>
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><polyline points="16 17 21 12 16 7"/><line x1="21" x2="9" y1="12" y2="12"/></svg>
                    <span>Sign out</span>
                </button>
            </div>
        </div>
        <button type="button" class="pf-modal-circle-close" data-close-modal="pfMobileAccountModal" aria-label="Close guardian menu">
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M18 6 6 18"/><path d="m6 6 12 12"/></svg>
        </button>
    </div>

    {{-- Mobile Switch Child Modal --}}
    @if(!empty($childrenList))
    <div class="pf-modal-backdrop" id="pfChildPickerModal" role="dialog" aria-modal="true" aria-hidden="true" aria-label="Switch child">
        <div class="pf-modal-card is-sm">
            <div class="pf-modal-head">
                <div>
                    <h3>Switch Child</h3>
                    <p>View attendance, calendar, and excuses for:</p>
                </div>
                <button type="button" class="pf-modal-close" data-close-modal="pfChildPickerModal" aria-label="Close">
                    <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M18 6 6 18"/><path d="m6 6 12 12"/></svg>
                </button>
            </div>
            <div class="pf-modal-body">
                <div class="pf-child-picker-list">
                    @foreach($childrenList as $childOpt)
                        <button type="button"
                                class="pf-child-picker-option {{ (int) $selectedChildId === (int) $childOpt['id'] ? 'is-active' : '' }}"
                                data-pf-pick-child="{{ $childOpt['id'] }}">
                            <span class="pf-child-mini-avatar">{{ $childOpt['initials'] }}</span>
                            <span class="pf-child-picker-copy">
                                <strong>{{ $childOpt['name'] }}</strong>
                                <span>{{ $childOpt['section_label'] }}@if($childOpt['student_number']) · {{ $childOpt['student_number'] }}@endif</span>
                            </span>
                            @if((int) $selectedChildId === (int) $childOpt['id'])
                                <svg class="pf-child-picker-check" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><polyline points="20 6 9 17 4 12"/></svg>
                            @endif
                        </button>
                    @endforeach
                </div>
                <a href="{{ route('parent.link.form') }}" class="pf-btn pf-btn-ghost pf-btn-full" style="margin-top:12px;">
                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><line x1="19" x2="19" y1="8" y2="14"/><line x1="22" x2="16" y1="11" y2="11"/></svg>
                    <span>Link Another Student</span>
                </a>
            </div>
        </div>
        <button type="button" class="pf-modal-circle-close" data-close-modal="pfChildPickerModal" aria-label="Close child switcher">
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M18 6 6 18"/><path d="m6 6 12 12"/></svg>
        </button>
    </div>
    @endif

    {{-- Logout Confirmation Modal --}}
    <form id="globalLogoutForm" action="{{ route('logout') }}" method="POST" style="display:none;">
        @csrf
    </form>
    <div class="pf-modal-backdrop" id="logoutConfirmModal" role="dialog" aria-modal="true" aria-hidden="true" aria-labelledby="logoutConfirmTitle">
        <div class="pf-modal-card is-sm">
            <div class="pf-modal-head">
                <div>
                    <h3 id="logoutConfirmTitle">Confirm Sign Out</h3>
                    <p>End your current Smart Attendance guardian session</p>
                </div>
                <button type="button" class="pf-modal-close" data-close-modal="logoutConfirmModal" aria-label="Close">
                    <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M18 6 6 18"/><path d="m6 6 12 12"/></svg>
                </button>
            </div>
            <div class="pf-modal-body">
                <p style="margin:0;color:var(--pf-text-secondary);font-size:13px;">Are you sure you want to sign out of the Parent &amp; Guardian Portal?</p>
            </div>
            <div class="pf-modal-foot">
                <button type="button" class="pf-btn pf-btn-ghost" data-close-modal="logoutConfirmModal">Cancel</button>
                <button type="button" class="pf-btn pf-btn-danger" id="confirmLogoutModalBtn">Sign Out</button>
            </div>
        </div>
    </div>

    {{-- Linear Command Palette (Ctrl+K) --}}
    <div class="pf-modal-backdrop" id="cmdPaletteOverlay" role="dialog" aria-modal="true" aria-hidden="true" aria-label="Command palette">
        <div class="pf-cmd-card">
            <div class="pf-cmd-input-row">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="11" cy="11" r="8"/><path d="m21 21-4.3-4.3"/></svg>
                <input type="text" id="cmdPaletteInput" class="pf-cmd-input" placeholder="Search children, pages, or guardian actions..." autocomplete="off" spellcheck="false">
                <kbd class="pf-kbd">ESC</kbd>
            </div>
            <div class="pf-cmd-body" id="cmdPaletteBody">
                <div class="pf-cmd-group-label" id="cmdPaletteGroupLabel">Quick Navigation &amp; Actions</div>
                <div class="pf-cmd-list" id="cmdPaletteItems"></div>
            </div>
        </div>
    </div>

    {{-- Toast Container --}}
    <div class="pf-toast-container" id="toastContainer" role="status" aria-live="polite" aria-atomic="false"></div>

    @unless($isGateRoute)
        @include('components.mobile.install-prompt')
    @endunless

    <script @cspNonce src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js" integrity="sha384-geWF76RCwLtnZ8qwWowPQNguL3RmwHVBC9FhGdlKrxdiJJigb/j/68SIy3Te4Bkz" crossorigin="anonymous"></script>
    <script @cspNonce>
        window.__PF_COMMANDS__ = @json($pfCommands);
    </script>
    <script @cspNonce src="{{ asset('js/parent-frontend.js') }}?v={{ filemtime(public_path('js/parent-frontend.js')) }}"></script>
    <script @cspNonce src="{{ asset('js/parent-workspace.js') }}?v={{ filemtime(public_path('js/parent-workspace.js')) }}"></script>
    <script @cspNonce>
        window.openDsModal = window.openPfModal;
        window.closeDsModal = window.closePfModal;

        document.addEventListener('DOMContentLoaded', function () {
            var isApple = /(Mac|iPhone|iPod|iPad)/i.test(navigator.platform || navigator.userAgent);
            var modKey = document.getElementById('headerSearchModKey');
            if (modKey && isApple) modKey.textContent = '⌘';

            var mobileAvatarBtn = document.getElementById('pfMobileAvatarBtn');
            if (mobileAvatarBtn) {
                mobileAvatarBtn.addEventListener('click', function () {
                    window.openPfModal?.('pfMobileAccountModal');
                });
            }

            document.querySelectorAll('[data-trigger-logout]').forEach(function (btn) {
                btn.addEventListener('click', function (e) {
                    e.preventDefault();
                    window.closePfModal?.('pfMobileAccountModal');
                    window.openPfModal?.('logoutConfirmModal');
                });
            });

            var confirmLogoutBtn = document.getElementById('confirmLogoutModalBtn');
            if (confirmLogoutBtn) {
                confirmLogoutBtn.addEventListener('click', function () {
                    document.getElementById('globalLogoutForm')?.submit();
                });
            }

            @if(session('success')) window.showToast?.(@json(session('success')), 'success'); @endif
            @if(session('error')) window.showToast?.(@json(session('error')), 'error'); @endif
            @if(session('warning')) window.showToast?.(@json(session('warning')), 'warning'); @endif
            @if(session('info')) window.showToast?.(@json(session('info')), 'info'); @endif
            @if(session('status')) window.showToast?.(@json(session('status')), 'info'); @endif
        });
    </script>

    @yield('scripts')
    @stack('scripts')
    @include('partials.pwa-body')
</body>
</html>
