@php
    $teacherUser = Auth::user();
    $shell = $teacherShellData ?? [
        'classesCount' => 0,
        'pendingExcusesCount' => (int) ($pendingExcusesCount ?? 0),
        'pendingCorrectionsCount' => (int) ($pendingCorrectionsCount ?? 0),
        'pendingRequestsCount' => (int) (($pendingExcusesCount ?? 0) + ($pendingCorrectionsCount ?? 0)),
        'unreadNotificationsCount' => 0,
        'initials' => 'FC',
        'shortName' => $teacherUser?->name ?? 'Faculty',
        'department' => $teacherUser?->department ?: 'Faculty',
        'position' => $teacherUser?->position ?: 'Faculty Member',
        'employeeId' => $teacherUser?->employee_id ?: '',
        'subjectsQuickList' => [],
    ];
    $isGateRoute = request()->routeIs('password.change.form') || (bool) ($teacherUser?->must_change_password);
    $hasCustomAvatar = !empty($teacherUser?->profile_image);
    $avatarUrl = $hasCustomAvatar ? $teacherUser->profile_photo_url_with_version : null;

    $resolvedPageTitle = html_entity_decode(trim((string) View::yieldContent('page-title')), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    if ($resolvedPageTitle === '') {
        $ctx = \App\Support\TeacherNavigation::context(request()->route()?->getName());
        $resolvedPageTitle = $ctx['title'] ?? 'Teacher Portal';
    }

    $pendingRequests = (int) ($shell['pendingRequestsCount'] ?? 0);
    $classesCount = (int) ($shell['classesCount'] ?? 0);
    $unreadNotifCount = (int) ($shell['unreadNotificationsCount'] ?? 0);

    $tfCommands = [
        [
            'label' => 'Take Attendance (Live QR)',
            'hint' => 'Pick a class and launch a live QR attendance session',
            'keywords' => 'take attendance qr live scan code session pin',
            'url' => route('teacher.classroom.index', ['task' => 'attendance']),
            'icon' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect width="5" height="5" x="3" y="3" rx="1"/><rect width="5" height="5" x="16" y="3" rx="1"/><rect width="5" height="5" x="3" y="16" rx="1"/><path d="M21 16h-3a2 2 0 0 0-2 2v3"/><path d="M21 21v.01"/><path d="M12 7v3a2 2 0 0 1-2 2H7"/><path d="M3 12h.01"/><path d="M12 3h.01"/><path d="M12 16v.01"/><path d="M16 12h1"/><path d="M21 12v.01"/><path d="M12 21v-1"/></svg>',
        ],
        [
            'label' => 'Go to Dashboard',
            'hint' => 'Faculty overview, schedule, and pending excuse queue',
            'keywords' => 'home dashboard overview faculty',
            'url' => route('teacher.dashboard'),
            'icon' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect width="7" height="7" x="3" y="3" rx="1"/><rect width="7" height="7" x="14" y="3" rx="1"/><rect width="7" height="7" x="14" y="14" rx="1"/><rect width="7" height="7" x="3" y="14" rx="1"/></svg>',
        ],
        [
            'label' => 'My Classes',
            'hint' => 'Assigned subjects, student lists, records, and materials',
            'keywords' => 'classes subjects courses roster records',
            'url' => route('teacher.classroom.index'),
            'icon' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M2 3h6a4 4 0 0 1 4 4v14a3 3 0 0 0-3-3H2z"/><path d="M22 3h-6a4 4 0 0 0-4 4v14a3 3 0 0 1 3-3h7z"/></svg>',
        ],
        [
            'label' => 'Excuses & Corrections',
            'hint' => 'Review student excuse submissions and absence letters',
            'keywords' => 'excuses reviews pending approve decline',
            'url' => route('teacher.excuse.reviews'),
            'icon' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M15 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V7Z"/><path d="M14 2v4a2 2 0 0 0 2 2h4"/><path d="m9 15 2 2 4-4"/></svg>',
        ],
        [
            'label' => 'Correction Requests',
            'hint' => 'Review student requests for attendance adjustments',
            'keywords' => 'corrections requests adjust attendance',
            'url' => route('teacher.corrections'),
            'icon' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 20h9"/><path d="M16.5 3.5a2.12 2.12 0 0 1 3 3L7 19l-4 1 1-4Z"/></svg>',
        ],
        [
            'label' => 'Absent Report',
            'hint' => 'Inspect daily absences, excuse records, or issue warnings',
            'keywords' => 'absent report missed class warning',
            'url' => route('teacher.absent'),
            'icon' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><line x1="17" x2="22" y1="8" y2="13"/><line x1="22" x2="17" y1="8" y2="13"/></svg>',
        ],
        [
            'label' => 'Student Record',
            'hint' => 'Search enrolled students, standing, and warnings',
            'keywords' => 'students roster directory search standing',
            'url' => route('teacher.students'),
            'icon' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M22 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/></svg>',
        ],
        [
            'label' => 'Attendance Reports',
            'hint' => 'Daily, weekly, monthly, ranking summaries & exports',
            'keywords' => 'reports export pdf csv excel analytics ranking',
            'url' => route('teacher.reports'),
            'icon' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 3v18h18"/><path d="M18 17V9"/><path d="M13 17V5"/><path d="M8 17v-3"/></svg>',
        ],
        [
            'label' => 'School Calendar',
            'hint' => 'Academic holidays, exams, and campus events',
            'keywords' => 'calendar holidays events exams schedule',
            'url' => route('teacher.calendar'),
            'icon' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M8 2v4"/><path d="M16 2v4"/><rect width="18" height="18" x="3" y="4" rx="2"/><path d="M3 10h18"/></svg>',
        ],
        [
            'label' => 'Add New Subject',
            'hint' => 'Create a new assigned class and meeting schedule',
            'keywords' => 'add create new class subject schedule',
            'url' => route('teacher.subjects.create'),
            'icon' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><path d="M8 12h8"/><path d="M12 8v8"/></svg>',
        ],
        [
            'label' => 'Submit Faculty Excuse',
            'hint' => 'File an absence notice for one of your classes',
            'keywords' => 'submit faculty excuse absence form',
            'url' => route('teacher.excuses.create'),
            'icon' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M15 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V7Z"/><path d="M14 2v4a2 2 0 0 0 2 2h4"/><path d="M12 18v-6"/><path d="M9 15h6"/></svg>',
        ],
        [
            'label' => 'Notifications',
            'hint' => 'View sent warnings and school alerts',
            'keywords' => 'notifications alerts warnings inbox',
            'url' => route('teacher.notifications'),
            'icon' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M6 8a6 6 0 0 1 12 0c0 7 3 9 3 9H3s3-2 3-9"/><path d="M10.3 21a1.94 1.94 0 0 0 3.4 0"/></svg>',
        ],
        [
            'label' => 'Open Faculty Settings',
            'hint' => 'Profile photo, password, email, passkeys, recovery codes',
            'keywords' => 'settings profile security password email passkeys recovery preferences',
            'url' => route('teacher.profile'),
            'icon' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12.22 2h-.44a2 2 0 0 0-2 2v.18a2 2 0 0 1-1 1.73l-.43.25a2 2 0 0 1-2 0l-.15-.08a2 2 0 0 0-2.73.73l-.22.38a2 2 0 0 0 .73 2.73l.15.1a2 2 0 0 1 1 1.72v.51a2 2 0 0 1-1 1.74l-.15.09a2 2 0 0 0-.73 2.73l.22.38a2 2 0 0 0 2.73.73l.15-.08a2 2 0 0 1 2 0l.43.25a2 2 0 0 1 1 1.73V20a2 2 0 0 0 2 2h.44a2 2 0 0 0 2-2v-.18a2 2 0 0 1 1-1.73l.43-.25a2 2 0 0 1 2 0l.15.08a2 2 0 0 0 2.73-.73l.22-.39a2 2 0 0 0-.73-2.73l-.15-.08a2 2 0 0 1-1-1.74v-.5a2 2 0 0 1 1-1.74l.15-.09a2 2 0 0 0 .73-2.73l-.22-.38a2 2 0 0 0-2.73-.73l-.15.08a2 2 0 0 1-2 0l-.43-.25a2 2 0 0 1-1-1.73V4a2 2 0 0 0-2-2z"/><circle cx="12" cy="12" r="3"/></svg>',
        ],
    ];

    foreach ($shell['subjectsQuickList'] ?? [] as $subj) {
        $tfCommands[] = [
            'label' => $subj['code'] . ' — ' . $subj['name'],
            'hint' => $subj['section'] . ' · ' . $subj['room'],
            'keywords' => 'class subject course qr ' . $subj['code'] . ' ' . $subj['name'] . ' ' . $subj['section'] . ' ' . $subj['room'],
            'url' => route('teacher.classroom.show', $subj['code']),
            'icon' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M4 19.5v-15A2.5 2.5 0 0 1 6.5 2H19a1 1 0 0 1 1 1v18a1 1 0 0 1-1 1H6.5a1 1 0 0 1 0-5H20"/></svg>',
        ];
    }

    $bnHomeActive = request()->routeIs('teacher.dashboard');
    $bnClassesActive = request()->routeIs('teacher.classroom*', 'teacher.subjects*', 'teacher.attendance*') && !(request()->routeIs('teacher.classroom.index') && request('task') === 'attendance');
    $bnQrActive = request()->routeIs('teacher.qr*') || (request()->routeIs('teacher.classroom.index') && request('task') === 'attendance');
    $bnCalendarActive = request()->routeIs('teacher.calendar*');
    $bnExcusesActive = request()->routeIs('teacher.excuse.*', 'teacher.corrections*', 'teacher.absent*', 'teacher.excuses*');
    $reverbEnabled = config('broadcasting.default') === 'reverb'
        && filled(config('broadcasting.connections.reverb.key'))
        && filled(config('broadcasting.connections.reverb.options.host'))
        && strtolower((string) config('broadcasting.connections.reverb.options.scheme', 'https')) === 'https';
    $showMobileBack = !$isGateRoute && request()->routeIs(
        'teacher.qr*',
        'teacher.classroom.show',
        'teacher.classroom.assistant-attendance.*',
        'teacher.subjects.*',
        'teacher.excuses.create',
        'teacher.student',
        'teacher.students*',
        'teacher.reports*',
        'teacher.notifications*',
        'teacher.attendance.*'
    );
    $mobileBackUrl = match (true) {
        request()->routeIs('teacher.excuses.create') => route('teacher.excuses'),
        request()->routeIs('teacher.student', 'teacher.students.preview') => route('teacher.students'),
        request()->routeIs('teacher.attendance.preview') => request('subject')
            ? route('teacher.classroom.show', ['subjectCode' => request('subject'), 'tab' => 'records'])
            : route('teacher.classroom.index', ['task' => 'records']),
        request()->routeIs('teacher.qr*', 'teacher.classroom.show', 'teacher.classroom.assistant-attendance.*', 'teacher.subjects.*') => route('teacher.classroom.index'),
        default => route('teacher.dashboard'),
    };
@endphp
<!doctype html>
<html lang="en" data-teacher-theme="dark" class="dark">
<head>
    <script @cspNonce>
        (function () {
            try {
                localStorage.removeItem('teacher_portal_theme');
            } catch (e) {}
            document.documentElement.setAttribute('data-teacher-theme', 'dark');
            document.documentElement.classList.add('dark');
        })();
    </script>
    @include('partials.alert-banner-assets')
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="auth-user-id" content="{{ Auth::id() ?? '' }}">
    @if($reverbEnabled)
    <meta name="reverb-app-key" content="{{ config('broadcasting.connections.reverb.key') }}">
    <meta name="reverb-host" content="{{ config('broadcasting.connections.reverb.options.host') }}">
    <meta name="reverb-port" content="{{ config('broadcasting.connections.reverb.options.port') }}">
    <meta name="reverb-scheme" content="{{ config('broadcasting.connections.reverb.options.scheme') }}">
    @endif
    <title>{{ config('app.name') }} | @yield('portal-title', 'Teacher Portal')</title>

    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link rel="preconnect" href="https://cdn.jsdelivr.net" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&family=JetBrains+Mono:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet" integrity="sha384-9ndCyUaIbzAi2FUVXJi0CjmCapSmO7SnpJef0486qhLnuZ2cdeRhO02iuK6FUUVM" crossorigin="anonymous">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.1/font/bootstrap-icons.css" integrity="sha384-4LISF5TTJX/fLmGSxO53rV4miRxdg84mZsxmO8Rx5jGtp/LbrixFETvWa5a6sESd" crossorigin="anonymous">

    @include('partials.pwa-tags')
    @if(request()->routeIs('teacher.profile*'))
        <link rel="stylesheet" href="{{ asset('css/profile-photo-manager.css') }}?v={{ filemtime(public_path('css/profile-photo-manager.css')) }}">
    @endif
    <link rel="stylesheet" href="{{ asset('css/osmena-tokens.css') }}?v={{ filemtime(public_path('css/osmena-tokens.css')) }}">
    <link rel="stylesheet" href="{{ asset('css/teacher-frontend.css') }}?v={{ filemtime(public_path('css/teacher-frontend.css')) }}">

    @if(request()->routeIs('teacher.qr*'))
        <script @cspNonce src="{{ asset('js/gps-sampler.js') }}?v={{ filemtime(public_path('js/gps-sampler.js')) }}" defer></script>
    @endif
    @if($reverbEnabled)
        @vite(['resources/js/app.js'])
    @endif
    @stack('styles')
</head>
<body @class([
    'tf-body',
    'teacher-portal',
    'tf-gate-mode' => $isGateRoute,
])
    data-notif-poll-url="{{ $isGateRoute ? '' : route('notifications.poll') }}"
    data-notif-read-url="{{ $isGateRoute ? '' : route('notifications.read') }}">

    <a href="#mainContent" class="tf-skip-link">Skip to main content</a>
    <div class="tf-nav-progress" id="tfNavProgress" aria-hidden="true"></div>

    <div class="tf-shell">
        @unless($isGateRoute)
        <aside class="tf-sidebar" id="sidebar" aria-label="Sidebar">
            @hasSection('role-sidebar')
                @yield('role-sidebar')
            @else
                @include('layouts.sidebars.teacher')
            @endif

            <div class="tf-sidebar-footer">
                <div class="tf-account-popover" id="tfAccountPopover" role="menu" aria-label="Faculty account options">
                    <div class="tf-popover-head">
                        <strong>{{ $teacherUser->name }}</strong>
                        <span>{{ $shell['employeeId'] ?: $teacherUser->email }}</span>
                    </div>
                    <a href="{{ route('teacher.profile') }}" class="tf-popover-item" role="menuitem">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12.22 2h-.44a2 2 0 0 0-2 2v.18a2 2 0 0 1-1 1.73l-.43.25a2 2 0 0 1-2 0l-.15-.08a2 2 0 0 0-2.73.73l-.22.38a2 2 0 0 0 .73 2.73l.15.1a2 2 0 0 1 1 1.72v.51a2 2 0 0 1-1 1.74l-.15.09a2 2 0 0 0-.73 2.73l.22.38a2 2 0 0 0 2.73.73l.15-.08a2 2 0 0 1 2 0l.43.25a2 2 0 0 1 1 1.73V20a2 2 0 0 0 2 2h.44a2 2 0 0 0 2-2v-.18a2 2 0 0 1 1-1.73l.43-.25a2 2 0 0 1 2 0l.15.08a2 2 0 0 0 2.73-.73l.22-.39a2 2 0 0 0-.73-2.73l-.15-.08a2 2 0 0 1-1-1.74v-.5a2 2 0 0 1 1-1.74l.15-.09a2 2 0 0 0 .73-2.73l-.22-.38a2 2 0 0 0-2.73-.73l-.15.08a2 2 0 0 1-2 0l-.43-.25a2 2 0 0 1-1-1.73V4a2 2 0 0 0-2-2z"/><circle cx="12" cy="12" r="3"/></svg>
                        <span>Settings</span>
                    </a>
                    <a href="{{ route('teacher.students') }}" class="tf-popover-item" role="menuitem">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M22 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/></svg>
                        <span>Student Record</span>
                    </a>
                    <a href="{{ route('teacher.notifications') }}" class="tf-popover-item" role="menuitem">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M6 8a6 6 0 0 1 12 0c0 7 3 9 3 9H3s3-2 3-9"/><path d="M10.3 21a1.94 1.94 0 0 0 3.4 0"/></svg>
                        <span>Notifications</span>
                    </a>
                    <button type="button" class="tf-popover-item is-danger" data-trigger-logout role="menuitem">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><polyline points="16 17 21 12 16 7"/><line x1="21" x2="9" y1="12" y2="12"/></svg>
                        <span>Log out</span>
                    </button>
                </div>

                <button type="button" class="tf-account-trigger" id="tfSidebarAccountBtn" aria-haspopup="menu" aria-expanded="false" aria-controls="tfAccountPopover" aria-label="Open faculty account menu">
                    <span class="tf-avatar">
                        @if($hasCustomAvatar)
                            <img src="{{ $avatarUrl }}" class="user-avatar-img" alt="{{ $teacherUser->name }}">
                        @else
                            {{ $shell['initials'] }}
                        @endif
                    </span>
                    <span class="tf-account-meta">
                        <span class="tf-account-name">{{ $shell['shortName'] }}</span>
                        <span class="tf-account-role">{{ $shell['department'] }}@if(!empty($shell['employeeId'])) &middot; {{ $shell['employeeId'] }}@endif</span>
                    </span>
                    <svg class="tf-account-chevron" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m7 15 5 5 5-5"/><path d="m7 9 5-5 5 5"/></svg>
                </button>
            </div>
        </aside>
        @endunless

        <div class="tf-main-wrap">
            @unless($isGateRoute)
            <header class="tf-topbar" id="topHeader">
                <div class="tf-topbar-left">
                    @if(request()->routeIs('teacher.profile*'))
                        <a href="{{ route('teacher.dashboard') }}"
                           class="tf-settings-dashboard-back"
                           id="teacherBackToDashboardLink"
                           aria-label="Back to Dashboard"
                           title="Back to Dashboard">
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m12 19-7-7 7-7"/><path d="M19 12H5"/></svg>
                        </a>
                    @elseif($showMobileBack)
                        <a href="{{ $mobileBackUrl }}"
                           class="mobile-back-btn d-md-none"
                           aria-label="Go back">
                            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m12 19-7-7 7-7"/><path d="M19 12H5"/></svg>
                        </a>
                    @else
                        <img src="{{ asset('images/logo.png') }}" class="tf-mobile-crest" alt="Osmeña Colleges">
                    @endif
                    <div class="tf-topbar-brand-copy">
                        <div class="tf-topbar-title">{{ $resolvedPageTitle }}</div>
                        @if(request()->routeIs('teacher.dashboard'))
                            <div class="tf-topbar-date-sub">
                                <span id="teacherDate">{{ now('Asia/Manila')->format('D, M j, Y') }}</span>
                                <span aria-hidden="true">&middot;</span>
                                <span id="teacherClock" class="tf-mono" title="Campus Local Time">{{ now('Asia/Manila')->format('g:i A') }}</span>
                            </div>
                        @else
                            <div class="tf-topbar-mobile-sub">Osmeña Colleges Mobo</div>
                        @endif
                    </div>
                </div>

                <div class="tf-topbar-right">
                    <button type="button"
                            id="headerSearchBar"
                            class="tf-cmd-trigger"
                            aria-label="Search classes, students, or pages (Ctrl + K)"
                            title="Search classes, students... (Ctrl + K)">
                        <span class="tf-cmd-trigger-left">
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="11" cy="11" r="8"/><path d="m21 21-4.3-4.3"/></svg>
                            <span>Search classes, students...</span>
                        </span>
                        <span class="tf-kbd-group" aria-hidden="true">
                            <kbd class="tf-kbd" id="headerSearchModKey">Ctrl</kbd>
                            <kbd class="tf-kbd">K</kbd>
                        </span>
                    </button>

                    <div class="tf-notif-wrap">
                        <button type="button" class="tf-icon-btn" id="topNavNotifBtn" aria-label="Notifications" aria-expanded="false" aria-controls="tfNotifDropdown">
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M6 8a6 6 0 0 1 12 0c0 7 3 9 3 9H3s3-2 3-9"/><path d="M10.3 21a1.94 1.94 0 0 0 3.4 0"/></svg>
                            <span class="tf-notif-dot" id="topNavNotifDot" @if($unreadNotifCount <= 0) hidden @endif></span>
                            <span class="tf-notif-badge-num tf-oc-badge" id="topNavNotifCount" @if($unreadNotifCount <= 0) hidden @endif>{{ $unreadNotifCount > 99 ? '99+' : $unreadNotifCount }}</span>
                        </button>
                    </div>

                    <button type="button" class="tf-mobile-avatar-btn" id="tfMobileAvatarBtn" aria-label="Open faculty menu for {{ $teacherUser->name }}">
                        <span class="tf-avatar">
                            @if($hasCustomAvatar)
                                <img src="{{ $avatarUrl }}" class="user-avatar-img" alt="{{ $teacherUser->name }}">
                            @else
                                {{ $shell['initials'] }}
                            @endif
                        </span>
                    </button>
                </div>
            </header>
            @endunless

            <main class="tf-content{{ request()->routeIs('teacher.profile*') ? ' is-narrow' : '' }}" id="mainContent">
                @yield('content')
            </main>
        </div>
    </div>

    @unless($isGateRoute)
    {{-- Notification Dropdown (mounted outside .tf-topbar to avoid backdrop-filter fixed-position trapping on mobile) --}}
    <div class="tf-notif-dropdown" id="tfNotifDropdown" role="region" aria-label="Recent notifications">
        <div class="tf-notif-dd-head">
            <span class="tf-notif-dd-title">Notifications</span>
            <button type="button" class="tf-notif-dd-mark" id="tfNotifMarkAllBtn" @if($unreadNotifCount <= 0) hidden @endif>
                Mark all read
            </button>
        </div>
        <div class="tf-notif-dd-list" id="topNavNotifList">
            <div class="tf-notif-dd-empty">Loading notifications...</div>
        </div>
        <a href="{{ route('teacher.notifications') }}" class="tf-notif-dd-foot">
            View all notifications
            <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 12h14"/><path d="m12 5 7 7-7 7"/></svg>
        </a>
    </div>

    {{-- Mobile 5-Slot Bottom Navigation with Elevated Maroon Live QR Center FAB --}}
    <nav class="mobile-bottom-nav tf-bottom-nav" id="mobileBottomNav" aria-label="Primary teacher navigation">
        <a href="{{ route('teacher.dashboard') }}"
           class="tf-bn-item {{ $bnHomeActive ? 'active' : '' }}"
           @if($bnHomeActive) aria-current="page" @endif>
            <span class="tf-bn-icon">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect width="7" height="7" x="3" y="3" rx="1"/><rect width="7" height="7" x="14" y="3" rx="1"/><rect width="7" height="7" x="14" y="14" rx="1"/><rect width="7" height="7" x="3" y="14" rx="1"/></svg>
            </span>
            <span>Home</span>
        </a>

        <a href="{{ route('teacher.classroom.index') }}"
           class="tf-bn-item {{ $bnClassesActive ? 'active' : '' }}"
           @if($bnClassesActive) aria-current="page" @endif>
            <span class="tf-bn-icon">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M2 3h6a4 4 0 0 1 4 4v14a3 3 0 0 0-3-3H2z"/><path d="M22 3h-6a4 4 0 0 0-4 4v14a3 3 0 0 1 3-3h7z"/></svg>
                @if($classesCount > 0)
                    <span class="tf-bn-badge tf-oc-badge">{{ $classesCount > 99 ? '99+' : $classesCount }}</span>
                @endif
            </span>
            <span>Classes</span>
        </a>

        <a href="{{ route('teacher.classroom.index', ['task' => 'attendance']) }}"
           class="tf-bn-fab-slot mbn-item-featured {{ $bnQrActive ? 'active' : '' }}"
           aria-label="Live QR Attendance"
           @if($bnQrActive) aria-current="page" @endif>
            <span class="tf-bn-fab">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect width="5" height="5" x="3" y="3" rx="1"/><rect width="5" height="5" x="16" y="3" rx="1"/><rect width="5" height="5" x="3" y="16" rx="1"/><path d="M21 16h-3a2 2 0 0 0-2 2v3"/><path d="M21 21v.01"/><path d="M12 7v3a2 2 0 0 1-2 2H7"/><path d="M3 12h.01"/><path d="M12 3h.01"/><path d="M12 16v.01"/><path d="M16 12h1"/><path d="M21 12v.01"/><path d="M12 21v-1"/></svg>
            </span>
            <span class="tf-bn-fab-label">Live QR</span>
        </a>

        <a href="{{ route('teacher.calendar') }}"
           class="tf-bn-item {{ $bnCalendarActive ? 'active' : '' }}"
           @if($bnCalendarActive) aria-current="page" @endif>
            <span class="tf-bn-icon">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M8 2v4"/><path d="M16 2v4"/><rect width="18" height="18" x="3" y="4" rx="2"/><path d="M3 10h18"/></svg>
            </span>
            <span>Calendar</span>
        </a>

        <a href="{{ route('teacher.excuse.reviews') }}"
           class="tf-bn-item {{ $bnExcusesActive ? 'active' : '' }}"
           @if($bnExcusesActive) aria-current="page" @endif>
            <span class="tf-bn-icon">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M15 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V7Z"/><path d="M14 2v4a2 2 0 0 0 2 2h4"/><path d="m9 15 2 2 4-4"/></svg>
                @if($pendingRequests > 0)
                    <span class="tf-bn-badge tf-oc-badge" aria-label="{{ $pendingRequests }} pending requests">{{ $pendingRequests > 99 ? '99+' : $pendingRequests }}</span>
                @endif
            </span>
            <span>Excuses</span>
        </a>
    </nav>

    {{-- Mobile Centered Floating Faculty Menu Modal --}}
    <div class="tf-modal-backdrop" id="tfMobileAccountModal" role="dialog" aria-modal="true" aria-hidden="true" aria-label="Faculty account menu">
        <div class="tf-modal-card is-sm">
            <div class="tf-mobile-acc-head">
                <span class="tf-avatar is-lg">
                    @if($hasCustomAvatar)
                        <img src="{{ $avatarUrl }}" class="user-avatar-img" alt="{{ $teacherUser->name }}">
                    @else
                        {{ $shell['initials'] }}
                    @endif
                </span>
                <div class="tf-mobile-acc-copy">
                    <div class="tf-mobile-acc-name">{{ $teacherUser->name }}</div>
                    <div class="tf-mono tf-mobile-acc-sub">{{ $shell['employeeId'] ? $shell['employeeId'] . ' · ' : '' }}{{ $shell['department'] }}</div>
                </div>
            </div>
            <div class="tf-mobile-acc-list">
                <a href="{{ route('teacher.profile') }}" class="tf-popover-item is-lg">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12.22 2h-.44a2 2 0 0 0-2 2v.18a2 2 0 0 1-1 1.73l-.43.25a2 2 0 0 1-2 0l-.15-.08a2 2 0 0 0-2.73.73l-.22.38a2 2 0 0 0 .73 2.73l.15.1a2 2 0 0 1 1 1.72v.51a2 2 0 0 1-1 1.74l-.15.09a2 2 0 0 0-.73 2.73l.22.38a2 2 0 0 0 2.73.73l.15-.08a2 2 0 0 1 2 0l.43.25a2 2 0 0 1 1 1.73V20a2 2 0 0 0 2 2h.44a2 2 0 0 0 2-2v-.18a2 2 0 0 1 1-1.73l.43-.25a2 2 0 0 1 2 0l.15.08a2 2 0 0 0 2.73-.73l.22-.39a2 2 0 0 0-.73-2.73l-.15-.08a2 2 0 0 1-1-1.74v-.5a2 2 0 0 1 1-1.74l.15-.09a2 2 0 0 0 .73-2.73l-.22-.38a2 2 0 0 0-2.73-.73l-.15.08a2 2 0 0 1-2 0l-.43-.25a2 2 0 0 1-1-1.73V4a2 2 0 0 0-2-2z"/><circle cx="12" cy="12" r="3"/></svg>
                    <span>Faculty Settings</span>
                </a>
                <a href="{{ route('teacher.reports') }}" class="tf-popover-item is-lg">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 3v18h18"/><path d="M18 17V9"/><path d="M13 17V5"/><path d="M8 17v-3"/></svg>
                    <span>Attendance Reports</span>
                </a>
                <a href="{{ route('teacher.students') }}" class="tf-popover-item is-lg">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M22 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/></svg>
                    <span>Student Record</span>
                </a>
                <a href="{{ route('teacher.notifications') }}" class="tf-popover-item is-lg">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M6 8a6 6 0 0 1 12 0c0 7 3 9 3 9H3s3-2 3-9"/><path d="M10.3 21a1.94 1.94 0 0 0 3.4 0"/></svg>
                    <span>Notifications</span>
                </a>
                <div class="tf-popover-divider"></div>
                <button type="button" class="tf-popover-item is-lg is-danger" data-trigger-logout>
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><polyline points="16 17 21 12 16 7"/><line x1="21" x2="9" y1="12" y2="12"/></svg>
                    <span>Log out</span>
                </button>
            </div>
        </div>
        <button type="button" class="tf-modal-circle-close" data-close-modal="tfMobileAccountModal" aria-label="Close faculty menu">
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M18 6 6 18"/><path d="m6 6 12 12"/></svg>
        </button>
    </div>

    {{-- Logout Confirmation Modal --}}
    <form id="globalLogoutForm" action="{{ route('logout') }}" method="POST" style="display:none;">
        @csrf
    </form>
    <div class="tf-modal-backdrop" id="logoutConfirmModal" role="dialog" aria-modal="true" aria-hidden="true" aria-labelledby="logoutConfirmTitle">
        <div class="tf-modal-card is-sm">
            <div class="tf-modal-head">
                <div>
                    <h3 id="logoutConfirmTitle">Confirm Log Out</h3>
                    <p>End your current Smart Attendance faculty session</p>
                </div>
                <button type="button" class="tf-modal-close" data-close-modal="logoutConfirmModal" aria-label="Close">
                    <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M18 6 6 18"/><path d="m6 6 12 12"/></svg>
                </button>
            </div>
            <div class="tf-modal-body">
                <p style="margin:0;color:var(--tf-text-secondary);font-size:13px;">Are you sure you want to log out of the Teacher Portal?</p>
            </div>
            <div class="tf-modal-foot">
                <button type="button" class="tf-btn tf-btn-ghost" data-close-modal="logoutConfirmModal">Cancel</button>
                <button type="button" class="tf-btn tf-btn-danger" id="confirmLogoutModalBtn">Log Out</button>
            </div>
        </div>
    </div>

    {{-- Reusable Faculty Action Confirmation & Note Modal (replaces native confirm/alert) --}}
    <div class="tf-modal-backdrop" id="tfConfirmModal" role="dialog" aria-modal="true" aria-hidden="true" aria-labelledby="tfConfirmTitle">
        <div class="tf-modal-card is-sm">
            <div class="tf-modal-head">
                <div>
                    <h3 id="tfConfirmTitle">Confirm Action</h3>
                    <p id="tfConfirmSubtitle" hidden></p>
                </div>
                <button type="button" class="tf-modal-close" id="tfConfirmCloseBtn" aria-label="Close">
                    <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M18 6 6 18"/><path d="m6 6 12 12"/></svg>
                </button>
            </div>
            <div class="tf-modal-body">
                <p id="tfConfirmMessage" style="margin:0;color:var(--tf-text-secondary);font-size:13px;line-height:1.55;"></p>
                <div id="tfConfirmNoteWrap" style="margin-top:14px;" hidden>
                    <label for="tfConfirmNoteInput" class="tf-label" id="tfConfirmNoteLabel">Note</label>
                    <textarea id="tfConfirmNoteInput" class="tf-textarea" rows="3" placeholder="Add a note..."></textarea>
                    <div id="tfConfirmNoteError" style="margin-top:6px;font-size:12px;color:var(--tf-danger);" role="alert" hidden></div>
                </div>
            </div>
            <div class="tf-modal-foot">
                <button type="button" class="tf-btn tf-btn-ghost" id="tfConfirmCancelBtn">Cancel</button>
                <button type="button" class="tf-btn tf-btn-danger" id="tfConfirmOkBtn">Confirm</button>
            </div>
        </div>
    </div>

    {{-- Linear Command Palette (Ctrl+K) --}}
    <div class="tf-modal-backdrop" id="cmdPaletteOverlay" role="dialog" aria-modal="true" aria-hidden="true" aria-label="Command palette">
        <div class="tf-cmd-card">
            <div class="tf-cmd-input-row">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="11" cy="11" r="8"/><path d="m21 21-4.3-4.3"/></svg>
                <input type="text" id="cmdPaletteInput" class="tf-cmd-input" placeholder="Search classes, students, or faculty actions..." autocomplete="off" spellcheck="false">
                <kbd class="tf-kbd">ESC</kbd>
            </div>
            <div class="tf-cmd-body" id="cmdPaletteBody">
                <div class="tf-cmd-group-label" id="cmdPaletteGroupLabel">Quick Navigation &amp; Actions</div>
                <div class="tf-cmd-list" id="cmdPaletteItems"></div>
            </div>
        </div>
    </div>
    @endunless

    {{-- Linear Toast Container --}}
    <div class="tf-toast-container" id="toastContainer" role="status" aria-live="polite" aria-atomic="false"></div>

    @unless($isGateRoute)
        @include('components.mobile.install-prompt')
    @endunless

    <script @cspNonce src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js" integrity="sha384-geWF76RCwLtnZ8qwWowPQNguL3RmwHVBC9FhGdlKrxdiJJigb/j/68SIy3Te4Bkz" crossorigin="anonymous" defer></script>
    <script @cspNonce>
        window.__TF_COMMANDS__ = @json($tfCommands);
    </script>
    <script @cspNonce src="{{ asset('js/teacher-frontend.js') }}?v={{ filemtime(public_path('js/teacher-frontend.js')) }}" defer></script>
    <script @cspNonce>
        document.addEventListener('DOMContentLoaded', function () {
            window.openDsModal = window.openTfModal;
            window.closeDsModal = window.closeTfModal;

            var isApple = /(Mac|iPhone|iPod|iPad)/i.test(navigator.platform || navigator.userAgent);
            var modKey = document.getElementById('headerSearchModKey');
            if (modKey && isApple) modKey.textContent = '⌘';

            var mobileAvatarBtn = document.getElementById('tfMobileAvatarBtn');
            if (mobileAvatarBtn) {
                mobileAvatarBtn.addEventListener('click', function () {
                    window.openTfModal?.('tfMobileAccountModal');
                });
            }

            document.querySelectorAll('[data-trigger-logout]').forEach(function (btn) {
                btn.addEventListener('click', function (e) {
                    e.preventDefault();
                    window.closeTfModal?.('tfMobileAccountModal');
                    window.openTfModal?.('logoutConfirmModal');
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
