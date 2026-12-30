<section class="sf-card sf-standing" aria-label="Student overview">
    <a class="sf-standing-link" href="{{ route('student.calendar') }}">
        <div class="sf-standing-head">
            <h2 class="sf-card-title">Attendance rate</h2>
            <i class="bi bi-arrow-up-right" aria-hidden="true"></i>
        </div>
        <div class="sf-standing-rate">
            <strong>{{ $attendanceStanding['rate'] === null ? '—' : $attendanceStanding['rate'] . '%' }}</strong>
            <span>{{ $attendanceStanding['total'] ? number_format($attendanceStanding['attended']) . ' of ' . number_format($attendanceStanding['total']) . ' attended' : 'No records yet' }}</span>
        </div>
        <x-attendance-distribution :counts="$attendanceStanding" />
    </a>

    <div class="sf-standing-actions">
        <a href="#today-schedule">
            <i class="bi bi-calendar3" aria-hidden="true"></i>
            Classes today <b>{{ $todaySchedule->count() }}</b>
        </a>
        <a href="{{ route('student.calendar', ['status' => 'Absent']) }}">
            <i class="bi bi-calendar-x" aria-hidden="true"></i>
            Absences <b>{{ $attendanceStanding['absent'] }}</b>
        </a>
        <a href="{{ route('excuses') }}">
            <i class="bi bi-file-earmark-text" aria-hidden="true"></i>
            Pending excuses <b>{{ $pendingExcusesCount }}</b>
        </a>
    </div>

    @if($recentExcuseRequests->isNotEmpty())
        <details class="sf-request-history">
            <summary>Recent excuse updates</summary>
            @foreach($recentExcuseRequests as $request)
                @php
                    $tone = match ($request->status) {
                        'approved' => 'is-emerald',
                        'rejected' => 'is-danger',
                        default => 'is-amber',
                    };
                @endphp
                <a href="{{ route('excuses') }}">
                    <span>{{ $request->attendance?->subject_code ?: 'General' }} · {{ ($request->attendance?->date ?? $request->created_at)?->format('M j, Y') }}</span>
                    <span class="sf-pill {{ $tone }}">{{ $request->status === 'rejected' ? 'Declined' : ucfirst($request->status) }}</span>
                </a>
            @endforeach
        </details>
    @endif
</section>
