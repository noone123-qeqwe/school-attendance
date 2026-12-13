@php
    $routeName = request()->route()?->getName();
    $academic = \App\Support\AdminNavigation::academicContext($routeName, auth()->user());
    $adminGroup = $academic ? null : \App\Support\AdminNavigation::currentGroup(auth()->user(), $routeName);
    $crumbLabel = null;
    if ($adminGroup && !request()->routeIs('admin.dashboard')) {
        $ctx = \App\Support\AdminNavigation::context(auth()->user(), $routeName);
        $crumbLabel = strcasecmp((string) $adminGroup['label'], 'School operations') === 0
            ? ($ctx['title'] ?? $adminGroup['label'])
            : $adminGroup['label'];
    }
@endphp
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
                    <a href="{{ route($destination) }}" @if($tab['label'] === $academic['label']) aria-current="{{ $routeName === $destination ? 'page' : 'location' }}" @endif>{{ $tab['label'] }}</a>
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
        @endif
    </div>
@elseif($crumbLabel)
    <nav aria-label="Breadcrumb" class="admin-breadcrumb">
        <a href="{{ route('admin.dashboard') }}">School Operations</a>
        <i class="bi bi-chevron-right" aria-hidden="true"></i>
        <span>{{ $crumbLabel }}</span>
    </nav>
@endif
