{{-- Three-dot menu for secondary actions, shared by every role. Put the usual links, buttons and
     forms in the slot: they keep their own colours, confirmations and handlers.
     With `text` the trigger is a small labelled button (for example "Export") instead of the dots. --}}
@props(['label' => 'More actions', 'text' => null])
@php($menuId = 'actionMenu' . \Illuminate\Support\Str::random(8))
<div {{ $attributes->class(['action-menu', 'has-text' => $text]) }} data-action-menu>
    <button type="button" class="action-menu-btn" popovertarget="{{ $menuId }}" aria-expanded="false" aria-controls="{{ $menuId }}" @unless($text) aria-label="{{ $label }}" title="More actions" @endunless>
        @if($text)
            <span>{{ $text }}</span>
            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg>
        @else
            <svg width="16" height="16" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><circle cx="12" cy="5" r="1.7"/><circle cx="12" cy="12" r="1.7"/><circle cx="12" cy="19" r="1.7"/></svg>
        @endif
    </button>
    <div class="action-menu-list" id="{{ $menuId }}" popover role="group" aria-label="{{ $label }}">
        {{ $slot }}
    </div>
</div>
