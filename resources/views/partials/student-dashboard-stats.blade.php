<a href="{{ route('student.calendar') }}" class="sf-kpi-tile">
    <div class="sf-kpi-top">
        <span class="sf-kpi-label">Attendance rate</span>
        <svg class="sf-kpi-icon is-emerald" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="10"/><path d="m9 12 2 2 4-4"/></svg>
    </div>
    <div class="sf-kpi-val-row">
        <span class="sf-kpi-val {{ ($attendanceStanding['rate'] ?? null) !== null && $attendanceStanding['rate'] < 80 ? 'is-danger' : '' }}">{{ ($attendanceStanding['rate'] ?? null) !== null ? $attendanceStanding['rate'] . '%' : '—' }}</span>
        <span class="sf-kpi-sub">{{ $attendanceStanding['total'] > 0 ? $attendanceStanding['attended'] . ' of ' . $attendanceStanding['total'] . ' records' : 'No records yet' }}</span>
    </div>
</a>

<a href="#today-schedule" class="sf-kpi-tile">
    <div class="sf-kpi-top">
        <span class="sf-kpi-label">Classes today</span>
        <svg class="sf-kpi-icon is-sky" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="4" width="18" height="17" rx="2"/><path d="M16 2v4M8 2v4M3 10h18"/></svg>
    </div>
    <div class="sf-kpi-val-row">
        <span class="sf-kpi-val">{{ $todaySchedule->count() }}</span>
        <span class="sf-kpi-sub">{{ \Illuminate\Support\Str::plural('class', $todaySchedule->count()) }} scheduled</span>
    </div>
</a>

<a href="{{ route('student.calendar', ['status' => 'Absent']) }}" class="sf-kpi-tile">
    <div class="sf-kpi-top">
        <span class="sf-kpi-label">Absences</span>
        <svg class="sf-kpi-icon is-rose" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="10"/><path d="m15 9-6 6m0-6 6 6"/></svg>
    </div>
    <div class="sf-kpi-val-row">
        <span class="sf-kpi-val {{ $attendanceStanding['absent'] > 0 ? 'is-danger' : '' }}">{{ $attendanceStanding['absent'] }}</span>
        <span class="sf-kpi-sub">{{ $unresolvedAbsencesCount > 0 ? $unresolvedAbsencesCount . ' ' . \Illuminate\Support\Str::plural('excuse needed', $unresolvedAbsencesCount) : 'Recorded sessions' }}</span>
    </div>
</a>

<a href="{{ route('excuses') }}" class="sf-kpi-tile">
    <div class="sf-kpi-top">
        <span class="sf-kpi-label">Pending excuses</span>
        <svg class="sf-kpi-icon is-amber" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M15 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V7Z"/><path d="M14 2v4a2 2 0 0 0 2 2h4"/><path d="M10 9H8M16 13H8M16 17H8"/></svg>
    </div>
    <div class="sf-kpi-val-row">
        <span class="sf-kpi-val">{{ $pendingExcusesCount }}</span>
        <span class="sf-kpi-sub">awaiting review</span>
    </div>
</a>
