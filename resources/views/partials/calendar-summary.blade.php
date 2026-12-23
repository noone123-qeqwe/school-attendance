{{-- Month totals for the student and parent calendars. $ids: rate, bar, period, present, late, absent, excused, campus. --}}
<section class="ac-summary" aria-label="Monthly attendance summary" aria-live="polite">
    <div>
        <div class="ac-rate-top">
            <span class="ac-rate-val" id="{{ $ids['rate'] }}">—</span>
            <span class="ac-rate-lbl">attendance in <span id="{{ $ids['period'] }}">{{ \Carbon\Carbon::create($year, $month, 1)->format('F Y') }}</span>@isset($who) · {{ $who }}@endisset</span>
        </div>
        <div class="ac-bar" id="{{ $ids['bar'] }}" aria-hidden="true"></div>
    </div>
    <dl class="ac-counts">
        @foreach(['present' => 'Present', 'late' => 'Late', 'absent' => 'Absent', 'excused' => 'Excused', 'campus' => 'Events'] as $key => $label)
            <div>
                <dt class="{{ $key === 'campus' ? 'is-holiday' : 'is-'.$key }}">{{ $label }}</dt>
                <dd id="{{ $ids[$key] }}">0</dd>
            </div>
        @endforeach
    </dl>
</section>
