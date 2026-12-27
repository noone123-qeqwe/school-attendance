@props(['type' => null])
@php $level = \App\Support\NotificationLevel::for($type); @endphp
{{-- Each level has its own shape and word, so it never depends on color alone. --}}
<span {{ $attributes->class(['notif-level', 'is-' . $level->value]) }}><i class="notif-level-mark" aria-hidden="true"></i>{{ $level->label() }}</span>
