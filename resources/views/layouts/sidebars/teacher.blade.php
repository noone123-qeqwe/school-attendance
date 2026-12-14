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
@endphp

<div class="tf-sidebar-head teacher-sidebar-brand">
    <a href="{{ route('teacher.dashboard') }}" class="tf-brand" aria-label="{{ config('app.name') }} home">
        <img src="{{ asset('images/logo.png') }}" class="tf-brand-logo" alt="School logo">
        <span class="tf-brand-text">
            <span class="tf-brand-title">{{ config('app.name') }}</span>
            <span class="tf-brand-sub">Teacher Portal</span>
        </span>
    </a>
    <button type="button" class="tf-sidebar-toggle" id="burgerBtn" aria-controls="sidebar" aria-expanded="true" aria-label="Collapse sidebar" title="Collapse sidebar">
        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect width="18" height="18" x="3" y="3" rx="2"/><path d="M9 3v18"/><path d="m16 15-3-3 3-3"/></svg>
    </button>
</div>

<nav class="sidebar-nav teacher-sidebar-nav" aria-label="Teacher navigation">
    @foreach(\App\Support\TeacherNavigation::sidebarSections() as $items)
        @foreach($items as [$key, $label, $destination, $icon, $patterns, , $query])
            @php
                $active = \App\Support\TeacherNavigation::isActive($key, $patterns);
                $badgeCount = match ($key) {
                    'classes' => $classesCount,
                    'requests' => $pendingRequests,
                    default => 0,
                };
            @endphp
            <a href="{{ route($destination, $query) }}"
               class="tf-nav-item nav-link {{ $active ? 'active' : '' }}"
               title="{{ $label }}"
               data-title="{{ $label }}"
               @if($badgeCount > 0) data-has-badge="true" @endif
               aria-label="{{ $label }}"
               @if($active) aria-current="page" @endif>
                {!! $tfNavIcons[$key] ?? '<i class="bi ' . e($icon) . '" aria-hidden="true"></i>' !!}
                <span class="tf-nav-label nav-link-text">{{ $label }}</span>
                @if($badgeCount > 0)
                    <span class="tf-oc-badge" @if($key === 'requests') aria-label="{{ $badgeCount }} pending requests" @endif>{{ $badgeCount > 99 ? '99+' : $badgeCount }}</span>
                @endif
            </a>
        @endforeach
    @endforeach
</nav>
