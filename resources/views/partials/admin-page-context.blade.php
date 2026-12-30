@php
    $routeName = request()->route()?->getName();
    $academic = \App\Support\AdminNavigation::academicContext($routeName, auth()->user());
    $adminGroup = $academic ? null : \App\Support\AdminNavigation::currentGroup(auth()->user(), $routeName);
    // The pages behind the sidebar items: the lit sidebar item already says where you are.
    $isMainPage = request()->routeIs('admin.reports', 'admin.calendar', 'admin.announcements.index', 'admin.parents.index', 'admin.activity.log');
    $crumbLabel = null;
    if ($adminGroup && !$isMainPage && !request()->routeIs('admin.dashboard')) {
        $ctx = \App\Support\AdminNavigation::context(auth()->user(), $routeName);
        $crumbLabel = $adminGroup['label'] === 'School & families'
            ? ($ctx['title'] ?? $adminGroup['label'])
            : $adminGroup['label'];
    }
@endphp
@if($academic || $isMainPage)
    <link rel="stylesheet" href="{{ asset('css/admin-academic.css') }}?v={{ filemtime(public_path('css/admin-academic.css')) }}">
@endif
@if($academic)
    {{-- Styles look for this box on every one of these pages, so it stays when there is nothing to choose. --}}
    <div class="academic-workspace" @if(count($academic['items']) < 2) hidden @endif>
        @if(count($academic['items']) > 1)
            <nav class="academic-tools" aria-label="{{ $academic['label'] }} tools">
                @foreach($academic['items'] as [$label, $destination, $icon])
                    <a href="{{ route($destination) }}" @if($academic['current'][1] === $destination) aria-current="{{ $routeName === $destination ? 'page' : 'location' }}" @endif>
                        <i class="bi {{ $icon }}" aria-hidden="true"></i> {{ $label }}
                    </a>
                @endforeach
            </nav>
            {{-- Phones: the open page, with the others in a menu. --}}
            <details class="academic-menu" data-close-outside>
                <summary aria-label="{{ $academic['current'][0] }}. Other {{ $academic['label'] }} pages"><i class="bi {{ $academic['current'][2] }}" aria-hidden="true"></i><span>{{ $academic['current'][0] }}</span><i class="bi bi-chevron-down" aria-hidden="true"></i></summary>
                <ul>
                    @foreach($academic['items'] as [$label, $destination, $icon])
                        <li><a href="{{ route($destination) }}" @if($academic['current'][1] === $destination) aria-current="{{ $routeName === $destination ? 'page' : 'location' }}" @endif><i class="bi {{ $icon }}" aria-hidden="true"></i> {{ $label }}</a></li>
                    @endforeach
                </ul>
            </details>
        @endif
    </div>
@elseif($crumbLabel)
    <nav aria-label="Breadcrumb" class="admin-breadcrumb">
        <a href="{{ route('admin.dashboard') }}">Dashboard</a>
        <i class="bi bi-chevron-right" aria-hidden="true"></i>
        <span>{{ $crumbLabel }}</span>
    </nav>
@endif
