@props(['counts'])
@php($statuses = ['present' => 'Present', 'late' => 'Late', 'excused' => 'Excused', 'absent' => 'Absent'])

<div class="overview-distribution" aria-hidden="true">
    @foreach($statuses as $key => $label)
        @if($counts[$key])
            <span class="is-{{ $key }}" style="flex: {{ (int) $counts[$key] }}"></span>
        @endif
    @endforeach
</div>
<div class="overview-counts">
    @foreach($statuses as $key => $label)
        <span class="is-{{ $key }}"><b>{{ number_format($counts[$key]) }}</b>{{ $label }}</span>
    @endforeach
</div>
