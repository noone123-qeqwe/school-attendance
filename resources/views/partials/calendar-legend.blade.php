<div class="ac-legend" aria-label="Calendar legend">
    <span class="ac-legend-lead">One bar per class</span>
    @foreach(['present' => 'Present', 'late' => 'Late', 'absent' => 'Absent', 'excused' => 'Excused', 'holiday' => 'Holiday', 'exam' => 'Exam', 'event' => 'Event'] as $kind => $label)
        <span><i class="is-{{ $kind }}" aria-hidden="true"></i>{{ $label }}</span>
    @endforeach
</div>
