{{-- Heads each day in the attendance history. Needs $date (Carbon). --}}
@php
    $dayKey = $date->toDateString();
    $dayToday = now('Asia/Manila');
    $dayRelative = $dayKey === $dayToday->toDateString()
        ? 'Today'
        : ($dayKey === $dayToday->copy()->subDay()->toDateString() ? 'Yesterday' : null);
@endphp
<h3 class="ac-day">
    @if($dayRelative)
        {{ $dayRelative }} <span>{{ $date->format('l, M j, Y') }}</span>
    @else
        {{ $date->format('l') }} <span>{{ $date->format('M j, Y') }}</span>
    @endif
</h3>
