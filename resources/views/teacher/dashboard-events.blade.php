<div class="tf-cal-list">
    @forelse($upcomingEventsList as $calEvt)
        @php
            $evtCarbon = $calEvt->date instanceof \DateTimeInterface
                ? \Carbon\Carbon::instance($calEvt->date)->timezone('Asia/Manila')
                : \Carbon\Carbon::parse($calEvt->date, 'Asia/Manila');
            $evtMetaParts = array_filter([
                $calEvt->type_label ?? null,
                $calEvt->start_time ?? null,
                $calEvt->subject_code ?? null,
                !empty($calEvt->location) ? $calEvt->location : null,
            ]);
            $evtSub = !empty($evtMetaParts)
                ? implode(' · ', $evtMetaParts)
                : ($calEvt->description ?: 'Campus Event');
            $evtTypeTone = match ((string) ($calEvt->type ?? '')) {
                'holiday' => 'teal',
                'exam' => 'danger',
                'meeting' => 'amber',
                default => 'muted',
            };
        @endphp
        <a href="{{ route('teacher.calendar') }}" class="tf-cal-row">
            <div class="tf-cal-date-box" aria-hidden="true">
                <span class="tf-cal-month">{{ strtoupper($evtCarbon->format('M')) }}</span>
                <span class="tf-cal-day tf-mono">{{ $evtCarbon->format('j') }}</span>
            </div>
            <div class="tf-cal-copy">
                <div class="tf-cal-name-row">
                    <span class="tf-cal-name">{{ $calEvt->name }}</span>
                    <span class="tf-mini-badge is-{{ $evtTypeTone }}">{{ $calEvt->type_label }}</span>
                </div>
                <div class="tf-cal-sub">{{ $evtSub }}</div>
            </div>
        </a>
    @empty
        <div class="tf-cal-empty">No upcoming meetings, exams, or school holidays in the next 30 days.</div>
    @endforelse
</div>
