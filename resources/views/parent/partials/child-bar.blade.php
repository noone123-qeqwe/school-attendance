{{-- Phones have no child list in the top bar, so each page of one child starts with this.
     Needs $child and $children. --}}
@php
    $barParts = preg_split('/\s+/', trim((string) $child->name)) ?: [];
    $barInitials = mb_strtoupper(mb_substr($barParts[0] ?? 'S', 0, 1) . (count($barParts) > 1 ? mb_substr(end($barParts), 0, 1) : ''));
    $barSection = trim(($child->course ?: 'Student') . ' ' . ($child->section ?: ''));
    $barCanSwitch = $children->count() > 1;
@endphp
<{{ $barCanSwitch ? 'button' : 'div' }} class="pf-child-bar d-md-none"
    @if($barCanSwitch) type="button" data-open-child-picker aria-haspopup="dialog" aria-controls="pfChildPickerModal" aria-label="{{ $child->name }}. Switch child" @endif>
    <span class="pf-child-mini-avatar" aria-hidden="true">{{ $barInitials }}</span>
    <span class="pf-child-bar-copy">
        <strong>{{ $child->name }}</strong>
        <small>{{ $barSection }}</small>
    </span>
    @if($barCanSwitch)
        <span class="pf-child-bar-switch">Switch child</span>
    @endif
</{{ $barCanSwitch ? 'button' : 'div' }}>
