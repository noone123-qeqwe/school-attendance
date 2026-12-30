<section class="sf-card" id="attendance-records" aria-labelledby="attendanceRecordsTitle" tabindex="-1">
    @php
        $activeStatusFilter = $filters['status'] ?? '';
        $baseRecordParams = array_filter([
            'year' => $year,
            'month' => $month,
            'q' => $filters['q'] ?? null,
            'record_date' => $filters['record_date'] ?? null,
        ]);
        $activeFilterCount = count(array_filter([
            $filters['q'] ?? null,
            $filters['status'] ?? null,
            $filters['record_date'] ?? null,
        ]));
    @endphp

    <div class="sf-card-head">
        <div>
            <h2 class="sf-card-title" id="attendanceRecordsTitle">Attendance History</h2>
        </div>
        <div class="sf-filter-pills" role="navigation" aria-label="Filter records by status">
            <a href="{{ route('student.calendar', $baseRecordParams) }}#attendance-records"
               data-calendar-month-link
               class="sf-filter-pill {{ $activeStatusFilter === '' ? 'active' : '' }}"
               @if($activeStatusFilter === '') aria-current="true" @endif>
                All <span class="sf-mono" style="opacity:0.75;">{{ $totals['all'] }}</span>
            </a>
            <a href="{{ route('student.calendar', $activeStatusFilter === 'Present' ? $baseRecordParams : array_merge($baseRecordParams, ['status' => 'Present'])) }}#attendance-records"
               data-calendar-month-link
               class="sf-filter-pill {{ $activeStatusFilter === 'Present' ? 'active' : '' }}"
               @if($activeStatusFilter === 'Present') aria-current="true" @endif>
                Present <span class="sf-mono" style="opacity:0.75;">{{ $totals['Present'] ?? 0 }}</span>
            </a>
            <a href="{{ route('student.calendar', $activeStatusFilter === 'Late' ? $baseRecordParams : array_merge($baseRecordParams, ['status' => 'Late'])) }}#attendance-records"
               data-calendar-month-link
               class="sf-filter-pill {{ $activeStatusFilter === 'Late' ? 'active' : '' }}"
               @if($activeStatusFilter === 'Late') aria-current="true" @endif>
                Late <span class="sf-mono" style="opacity:0.75;">{{ $totals['Late'] ?? 0 }}</span>
            </a>
            <a href="{{ route('student.calendar', $activeStatusFilter === 'Absent' ? $baseRecordParams : array_merge($baseRecordParams, ['status' => 'Absent'])) }}#attendance-records"
               data-calendar-month-link
               class="sf-filter-pill {{ $activeStatusFilter === 'Absent' ? 'active' : '' }}"
               @if($activeStatusFilter === 'Absent') aria-current="true" @endif>
                Absent <span class="sf-mono" style="opacity:0.75;">{{ $totals['Absent'] ?? 0 }}</span>
            </a>
            <a href="{{ route('student.calendar', $activeStatusFilter === 'Excused' ? $baseRecordParams : array_merge($baseRecordParams, ['status' => 'Excused'])) }}#attendance-records"
               data-calendar-month-link
               class="sf-filter-pill {{ $activeStatusFilter === 'Excused' ? 'active' : '' }}"
               @if($activeStatusFilter === 'Excused') aria-current="true" @endif>
                Excused <span class="sf-mono" style="opacity:0.75;">{{ $totals['Excused'] ?? 0 }}</span>
            </a>
        </div>
    </div>

    {{-- Inline Search & Date Filter --}}
    <div class="sf-records-filter">
        <form method="GET" action="{{ route('student.calendar') }}#attendance-records" class="sf-records-filter-form">
            <input type="hidden" name="year" value="{{ $year }}" data-calendar-month="year">
            <input type="hidden" name="month" value="{{ $month }}" data-calendar-month="month">
            @if(!empty($filters['status']))
                <input type="hidden" name="status" value="{{ $filters['status'] }}">
            @endif
            <div>
                <label class="sf-label" for="attendanceRecordsSearch">Search class or teacher</label>
                <input type="search" class="sf-input" id="attendanceRecordsSearch" name="q" maxlength="120" placeholder="Class or teacher" value="{{ $filters['q'] ?? '' }}">
            </div>
            <div>
                <label class="sf-label" for="studentRecordDate">Date</label>
                <input type="date" class="sf-input" id="studentRecordDate" name="record_date" value="{{ $filters['record_date'] ?? '' }}">
            </div>
            <div class="sf-records-filter-actions">
                <button type="submit" class="sf-btn sf-btn-primary">Filter</button>
                @if($activeFilterCount > 0)
                    <a class="sf-btn sf-btn-ghost" href="{{ route('student.calendar', compact('year', 'month')) }}#attendance-records" data-calendar-month-link>Clear</a>
                @endif
            </div>
        </form>
    </div>

    {{-- Records List --}}
    <div class="sf-records-list" id="recordsContainer">
        @php $lastDay = null; @endphp
        @forelse($records as $record)
            @php
                $parsedDate = \Carbon\Carbon::parse($record->date);
                $clockInTime = $record->time_in ? \Carbon\Carbon::parse($record->time_in)->format('g:i A') : ($record->checked_in_at ? $record->checked_in_at->format('g:i A') : null);
                $missedClass = in_array($record->status, ['Absent', 'Escaped', 'Excused'], true);
                $clockInText = $clockInTime ?? ($missedClass ? 'No check-in' : '—');
                $instName = $record->subject?->instructorUser?->name ?? $record->subject?->instructor ?? 'No teacher yet';
                // A missed class has no check-in, so it has no check-in method either.
                $methodLabel = $clockInTime === null && $missedClass ? null : $record->methodLabel();
                $displayStatus = ($record->excused || $record->status === 'Excused') ? 'Excused' : $record->status;
                $statusSlug = match (strtolower((string) $displayStatus)) {
                    'present' => 'present',
                    'late' => 'late',
                    'excused' => 'excused',
                    default => 'absent',
                };
                $pillClass = match ($statusSlug) {
                    'present' => 'is-emerald',
                    'late' => 'is-amber',
                    'excused' => 'is-sky',
                    default => 'is-danger',
                };
            @endphp
            @if($lastDay !== $parsedDate->toDateString())
                @php $lastDay = $parsedDate->toDateString(); @endphp
                @include('partials.calendar-day-heading', ['date' => $parsedDate])
            @endif
            <article class="ac-row record-card is-{{ $statusSlug }}" data-status="{{ $record->status }}" data-excused="{{ $record->excused || $record->status === 'Excused' ? '1' : '0' }}">
                <span class="ac-row-time">{{ $clockInText }}</span>
                <div class="ac-row-name">
                    <span>{{ $record->subject->name ?? $record->subject_name ?? $record->subject_code }}</span>
                    @if($record->subject_code)
                        <span class="sf-code-chip is-rose">{{ $record->subject_code }}</span>
                    @endif
                </div>
                <span class="ac-row-meta">{{ $instName }}@if($methodLabel) · {{ $methodLabel }}@endif</span>
                <div class="ac-row-actions">
                    <span class="sf-pill ac-status {{ $pillClass }}">{{ $displayStatus }}</span>

                    @if($record->status === 'Absent' && !$record->excuseSubmission)
                        <a href="{{ route('excuses.create', $record) }}" class="sf-btn sf-btn-secondary sf-btn-sm">Submit excuse</a>
                    @elseif($record->excuseSubmission)
                        <span class="sf-pill {{ $record->excuseSubmission->status === 'approved' ? 'is-emerald' : ($record->excuseSubmission->status === 'rejected' ? 'is-danger' : 'is-amber') }}">
                            Excuse: {{ $record->excuseSubmission->status === 'rejected' ? 'declined' : $record->excuseSubmission->status }}
                        </span>
                    @endif

                    @if($record->correction)
                        <span class="sf-pill is-sky">Correction {{ $record->correction->status === 'rejected' ? 'declined' : $record->correction->status }}</span>
                    @elseif(in_array($record->status, ['Late', 'Absent']))
                        <button type="button" class="sf-btn sf-btn-ghost sf-btn-sm"
                                onclick="openCorrectionModal({{ $record->id }}, {{ \Illuminate\Support\Js::from($record->subject->name ?? $record->subject_code) }}, '{{ $parsedDate->format('M d, Y') }}', '{{ $record->status }}')">
                            Request correction
                        </button>
                    @endif
                </div>
            </article>
        @empty
            <div class="sf-empty-state">
                <span class="sf-empty-icon-box">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect width="18" height="18" x="3" y="4" rx="2"/><path d="M16 2v4"/><path d="M8 2v4"/><path d="M3 10h18"/></svg>
                </span>
                <h3>{{ $records->total() ? 'No records on this page' : 'No attendance records yet' }}</h3>
                <p>Use Check in to scan a classroom QR code or enter the check-in code.</p>
                <a {{ app(\App\Services\AttendanceWindow::class)->link('*', route('mobile.scan')) }} class="sf-btn sf-btn-secondary sf-btn-sm" style="margin-top:6px;">Open Scanner</a>
            </div>
        @endforelse
    </div>

    @if($records->hasPages())
        <div class="sf-pagination-wrap" style="padding:12px 16px;border-top:1px solid var(--sf-border);" data-calendar-month-pagination>
            {{ $records->onEachSide(1)->links('pagination::bootstrap-5') }}
        </div>
    @endif
</section>

{{-- Correction request --}}
<div class="sf-modal-backdrop" id="correctionModal" aria-hidden="true" role="dialog" aria-modal="true" aria-labelledby="corrModalTitle">
    <div class="sf-modal-card">
        <div class="sf-modal-head">
            <div>
                <h3 id="corrModalTitle">Request a correction</h3>
                <p id="corrDetails">Tell your teacher what is wrong with this record.</p>
            </div>
            <button type="button" class="sf-modal-close" aria-label="Close" onclick="closeCorrectionModal()">
                <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M18 6 6 18"/><path d="m6 6 12 12"/></svg>
            </button>
        </div>
        <form data-guard-unsaved id="correctionForm" method="POST" action="{{ route('corrections.store') }}">
            @csrf
            <input type="hidden" name="attendance_id" id="corrAttendanceId">
            <div class="sf-modal-body">
                <label class="sf-label" for="corrReason">What should be corrected? *</label>
                <textarea name="reason" id="corrReason" class="sf-textarea" placeholder="Explain why this attendance record should be corrected..." required rows="4"></textarea>
            </div>
            <div class="sf-modal-foot">
                <button type="button" class="sf-btn sf-btn-ghost" onclick="closeCorrectionModal()">Cancel</button>
                <button type="submit" id="recordsCorrectionSubmitBtn" class="sf-btn sf-btn-primary">Send request</button>
            </div>
        </form>
    </div>
</div>

<script @cspNonce>
function openCorrectionModal(attendanceId, subjectName, date, currentStatus) {
    document.getElementById('corrAttendanceId').value = attendanceId;
    document.getElementById('corrDetails').textContent = subjectName + ' · ' + date + ' (' + currentStatus + ')';
    window.openSfModal?.('correctionModal');
}
function closeCorrectionModal() {
    window.closeSfModal?.('correctionModal');
    document.getElementById('correctionForm')?.reset();
}
document.getElementById('correctionForm')?.addEventListener('submit', function () {
    const btn = document.getElementById('recordsCorrectionSubmitBtn');
    if (btn) { btn.disabled = true; btn.textContent = 'Submitting…'; }
});
</script>
