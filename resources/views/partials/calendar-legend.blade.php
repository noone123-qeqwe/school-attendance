<div class="ac-legend" aria-label="Calendar legend">
    <span><i class="is-day" aria-hidden="true"></i>Today</span>
    @foreach(['present' => 'Present', 'late' => 'Late', 'absent' => 'Absent', 'excused' => 'Excused', 'holiday' => 'Holiday', 'exam' => 'Exam', 'event' => 'Event'] as $kind => $label)
        <span><i class="is-{{ $kind }}" aria-hidden="true"></i>{{ $label }}</span>
    @endforeach
</div>
