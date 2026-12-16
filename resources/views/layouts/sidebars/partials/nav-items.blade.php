@php
    $prefix = $prefix ?? 'sf';
    $navClass = $navClass ?? "{$prefix}-sidebar-nav";
    $navId = $navId ?? null;
    $navRole = $navRole ?? null;
    $navLabel = $navLabel ?? 'Navigation';
    $itemClass = $itemClass ?? ($prefix === 'af' ? 'af-nav-link nav-link' : "{$prefix}-nav-item nav-link");
    $sectionClass = $sectionClass ?? ($prefix === 'af' ? 'af-nav-section-lbl' : "{$prefix}-nav-section");
    $badgeClass = $badgeClass ?? match ($prefix) {
        'af' => 'af-badge',
        'tf' => 'tf-oc-badge',
        'pf' => 'pf-oc-badge',
        default => 'sf-nav-badge',
    };
    $backLink = $backLink ?? null;
    $sections = $sections ?? [];
@endphp

@if(is_array($backLink) && !empty($backLink['href']))
    <div class="{{ $prefix }}-sidebar-back-wrap">
        <a href="{{ $backLink['href'] }}"
           class="{{ $backLink['class'] ?? ($prefix === 'af' ? 'af-nav-back' : "{$prefix}-sidebar-back") }}"
           @if(!empty($backLink['id'])) id="{{ $backLink['id'] }}" @endif
           title="{{ $backLink['title'] ?? $backLink['label'] }}"
           data-title="{{ $backLink['dataTitle'] ?? $backLink['title'] ?? $backLink['label'] }}"
           aria-label="{{ $backLink['ariaLabel'] ?? $backLink['title'] ?? $backLink['label'] }}">
            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m12 19-7-7 7-7"/><path d="M19 12H5"/></svg>
            <span>{{ $backLink['label'] }}</span>
        </a>
    </div>
@endif

<nav class="{{ $navClass }}" @if($navId) id="{{ $navId }}" @endif @if($navRole) role="{{ $navRole }}" @endif aria-label="{{ $navLabel }}">
    @foreach($sections as $section)
        @if(!empty($section['label']))
            <div class="{{ $sectionClass }}">{{ $section['label'] }}</div>
        @endif

        @foreach($section['items'] ?? [] as $item)
            @php
                $tag = ($item['type'] ?? 'link') === 'button' ? 'button' : 'a';
                $isActive = (bool) ($item['active'] ?? false);
                $extraClass = trim((string) ($item['extraClass'] ?? ''));
                $classes = trim($itemClass . ($extraClass !== '' ? ' ' . $extraClass : '') . ($isActive ? ' active' : ''));
                $badgeCount = isset($item['badge']) ? (int) $item['badge'] : 0;
                $alwaysRenderBadge = !empty($item['alwaysRenderBadge']);
                $attrs = is_array($item['attrs'] ?? null) ? $item['attrs'] : [];
                $titleText = (string) ($item['title'] ?? $item['label']);
                $dataTitle = (string) ($item['dataTitle'] ?? $titleText);
                $ariaLabel = (string) ($item['ariaLabel'] ?? $item['label']);
                $suppressAriaCurrent = !empty($item['suppressAriaCurrent']) || (($attrs['role'] ?? null) === 'tab');
            @endphp

            @if($tag === 'button')
                <button type="button"
                        class="{{ $classes }}"
                        title="{{ $titleText }}"
                        data-title="{{ $dataTitle }}"
                        aria-label="{{ $ariaLabel }}"
                        @if($isActive && !$suppressAriaCurrent) aria-current="page" @endif
                        @foreach($attrs as $attrKey => $attrVal)
                            @if($attrVal === true)
                                {{ $attrKey }}
                            @elseif($attrVal !== false && $attrVal !== null)
                                {{ $attrKey }}="{{ $attrVal }}"
                            @endif
                        @endforeach>
                    {!! $item['icon'] ?? '' !!}
                    <span class="{{ $prefix }}-nav-label nav-link-text">{{ $item['label'] }}</span>
                </button>
            @else
                <a href="{{ $item['href'] }}"
                   class="{{ $classes }}"
                   title="{{ $titleText }}"
                   data-title="{{ $dataTitle }}"
                   aria-label="{{ $ariaLabel }}"
                   @if($isActive) aria-current="page" @endif
                   @foreach($attrs as $attrKey => $attrVal)
                       @if($attrVal === true)
                           {{ $attrKey }}
                       @elseif($attrVal !== false && $attrVal !== null)
                           {{ $attrKey }}="{{ $attrVal }}"
                       @endif
                   @endforeach>
                    {!! $item['icon'] ?? '' !!}
                    <span class="{{ $prefix }}-nav-label nav-link-text">{{ $item['label'] }}</span>
                    @if($alwaysRenderBadge || $badgeCount > 0)
                        <span class="{{ $badgeClass }}"
                              @if(!empty($item['badgeAttrs']) && is_array($item['badgeAttrs']))
                                  @foreach($item['badgeAttrs'] as $bKey => $bVal)
                                      @if($bVal === true)
                                          {{ $bKey }}
                                      @elseif($bVal !== false && $bVal !== null)
                                          {{ $bKey }}="{{ $bVal }}"
                                      @endif
                                  @endforeach
                              @endif
                              @if($badgeCount <= 0) hidden @endif>{{ $badgeCount > 99 ? '99+' : $badgeCount }}</span>
                    @endif
                </a>
            @endif
        @endforeach
    @endforeach
</nav>
