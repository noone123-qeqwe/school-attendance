@php
    $routeName = request()->route()?->getName();
    $academic = \App\Support\AdminNavigation::academicContext($routeName, auth()->user());
    $adminGroup = $academic ? null : \App\Support\AdminNavigation::currentGroup(auth()->user(), $routeName);
    // The pages behind the sidebar items: the lit sidebar item already says where you are.
    $isMainPage = request()->routeIs('admin.reports', 'admin.calendar', 'admin.announcements.index', 'admin.parents.index', 'admin.activity.log');
    $crumbLabel = null;
    if ($adminGroup && !$isMainPage && !request()->routeIs('admin.dashboard')) {
        $ctx = \App\Support\AdminNavigation::context(auth()->user(), $routeName);
        $crumbLabel = strcasecmp((string) $adminGroup['label'], 'School operations') === 0
            ? ($ctx['title'] ?? $adminGroup['label'])
            : $adminGroup['label'];
    }
@endphp
@if($academic || $isMainPage)
    <link rel="stylesheet" href="{{ asset('css/admin-academic.css') }}?v={{ filemtime(public_path('css/admin-academic.css')) }}">
@endif
@if($academic)
    <div class="academic-workspace">
        <div class="academic-workspace-top">
            <a class="academic-workspace-title" href="{{ route('admin.academic.overview') }}">
                <i class="bi bi-mortarboard" aria-hidden="true"></i>
                <span>Academic Management</span>
            </a>
            <nav class="academic-tabs" aria-label="Academic Management tabs">
                @foreach(\App\Support\AdminNavigation::academicTabs(auth()->user()) as $tab)
                    <?php $destination = $tab['items'][0][1]; ?>
                    <a href="{{ route($destination) }}" @if($tab['label'] === $academic['label']) aria-current="{{ $routeName === $destination ? 'page' : 'location' }}" @endif>{{ Str::before($tab['label'], ' & ') }}@if(str_contains($tab['label'], ' & '))<span class="academic-tab-rest"> &amp; {{ Str::after($tab['label'], ' & ') }}</span>@endif</a>
                @endforeach
            </nav>
        </div>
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
    {{-- On phones the tabs scroll sideways, so the open one must be in view. --}}
    <script @cspNonce>
        (() => {
            const showOpenTabs = () => document.querySelectorAll('.academic-workspace nav').forEach(nav => {
                const open = nav.querySelector('[aria-current]');
                if (open) nav.scrollLeft += open.getBoundingClientRect().left - nav.getBoundingClientRect().left - (nav.clientWidth - open.offsetWidth) / 2;
            });
            showOpenTabs();
            // The tabs get wider once the fonts are in.
            window.addEventListener('load', showOpenTabs);
            window.addEventListener('resize', showOpenTabs);
        })();
    </script>
@elseif($crumbLabel)
    <nav aria-label="Breadcrumb" class="admin-breadcrumb">
        <a href="{{ route('admin.dashboard') }}">School Operations</a>
        <i class="bi bi-chevron-right" aria-hidden="true"></i>
        <span>{{ $crumbLabel }}</span>
    </nav>
@endif
