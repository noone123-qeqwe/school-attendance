@props(['label', 'hint' => null, 'open' => false, 'as' => 'span'])
{{-- Details most people do not need, behind one line. Pass :open when something inside already matters, such as an error. --}}
<details {{ $attributes->class(['more']) }} @if($open) open @endif>
    <summary><{{ $as }} class="more-label">{{ $label }}</{{ $as }}>@if(filled($hint))<small class="more-hint">{{ $hint }}</small>@endif</summary>
    <div class="more-body">{{ $slot }}</div>
</details>
