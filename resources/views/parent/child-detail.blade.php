<section class="pf-stack" id="attendance-records" aria-labelledby="attendanceRecordsTitle" tabindex="-1">
    {{-- Quick Status Filter Pills --}}
    <div class="pf-filter-row">
        <div class="pf-filter-pills is-fit" role="group" aria-label="Filter attendance records by status">
            @php $activeStatus = $filters['status'] ?? ''; @endphp
            @foreach(['' => 'All', 'Present' => 'Present', 'Late' => 'Late', 'Absent' => 'Absent', 'Excused' => 'Excused'] as $val => $lbl)
                @php
                    $pillParams = array_filter([
                        'child_id' => $child->id,
                        'year' => $year,
                        'month' => $month,
                        'subject' => $filters['subject'] ?? null,
                        'status' => $val ?: null,
                        'date_from' => $filters['date_from'] ?? null,
                        'date_to' => $filters['date_to'] ?? null,
                        'tab' => 'records',
                    ]);
                @endphp
                <a href="{{ route('parent.calendar', $pillParams) }}#attendance-records"
                   class="pf-filter-pill {{ $activeStatus === $val ? 'active' : '' }}"
                   data-calendar-month-link>{{ $lbl }}</a>
            @endforeach
        </div>
        <span class="pf-card-sub pf-tabular" id="attendanceRecordsTitle">
            {{ $records->total() }} {{ \Illuminate\Support\Str::plural('record', $records->total()) }}
            @if(($total ?? 0) > 0)
                · Overall {{ $rate }}%
                @if(($excused ?? 0) > 0)
                    · {{ $excused }} excused
                @endif
            @endif
        </span>
    </div>

    {{-- Detailed Filters Form --}}
    <div class="pf-card is-tight">
        <form method="GET" action="{{ route('parent.calendar') }}#attendance-records" class="pf-records-filter-grid" data-compact-filters>
            <input type="hidden" name="child_id" value="{{ $child->id }}">
            <input type="hidden" name="year" value="{{ $year }}" data-calendar-month="year">
            <input type="hidden" name="month" value="{{ $month }}" data-calendar-month="month">
            <input type="hidden" name="tab" value="records">

            <div>
                <label class="pf-label" for="parentRecordSubject">Subject</label>
                <select name="subject" id="parentRecordSubject" class="pf-select">
                    <option value="">All Subjects</option>
                    @foreach($subjects as $subj)
                        <option value="{{ $subj->code }}" @selected(($filters['subject'] ?? '') === $subj->code)>{{ $subj->code }} — {{ $subj->name }}</option>
                    @endforeach
                </select>
            </div>
            <div>
                <label class="pf-label" for="parentRecordStatus">Status</label>
                <select name="status" id="parentRecordStatus" class="pf-select">
                    <option value="">All Statuses</option>
                    @foreach(['Present', 'Late', 'Absent', 'Escaped', 'Excused'] as $status)
                        <option value="{{ $status }}" @selected(($filters['status'] ?? '') === $status)>{{ $status }}</option>
                    @endforeach
                </select>
            </div>
            <div>
                <label class="pf-label" for="parentRecordFrom">From</label>
                <input type="date" id="parentRecordFrom" name="date_from" value="{{ $filters['date_from'] ?? '' }}" class="pf-input">
            </div>
            <div>
                <label class="pf-label" for="parentRecordTo">To</label>
                <input type="date" id="parentRecordTo" name="date_to" value="{{ $filters['date_to'] ?? '' }}" class="pf-input">
            </div>
            <div style="display:flex;gap:8px;align-items:center;">
                <button type="submit" class="pf-btn pf-btn-primary">Filter</button>
                @if(array_filter($filters))
                    <a href="{{ route('parent.calendar', ['child_id' => $child->id, 'year' => $year, 'month' => $month, 'tab' => 'records']) }}#attendance-records" class="pf-btn pf-btn-ghost" data-calendar-month-link>Clear</a>
                @endif
            </div>
        </form>
    </div>

    {{-- Attendance Records Card --}}
    <div class="pf-card is-flush">
        @if($records->count() > 0)
            <div>
                @php $lastDay = null; @endphp
                @foreach($records as $record)
                    @php
                        $st = strtolower((string) ($record->status ?? 'absent'));
                        $pillCls = ($record->excused || $record->status === 'Excused')
                            ? 'pf-pill-sky'
                            : ($st === 'present' ? 'pf-pill-emerald' : ($st === 'late' ? 'pf-pill-amber' : 'pf-pill-rose'));
                        $statusText = ($record->excused || $record->status === 'Excused') ? 'Excused' : $record->status;
                        $slug = $statusText === 'Excused' ? 'excused' : (in_array($st, ['present', 'late'], true) ? $st : 'absent');
                        $timeIn = $record->time_in
                            ? \Carbon\Carbon::parse($record->time_in)->format('g:i A')
                            : (in_array($slug, ['absent', 'excused'], true) ? 'No check-in' : '—');
                        $recordDate = \Carbon\Carbon::parse($record->date);
                        $teacherName = $record->subject?->instructor;
                    @endphp
                    @php
                        $firstOfDay = $lastDay !== $recordDate->toDateString();
                        $lastDay = $recordDate->toDateString();
                    @endphp
                    <div @class(['ac-row', 'pf-record-row', 'is-' . $slug, 'is-same-day' => !$firstOfDay])>
                        <time class="pf-record-date" datetime="{{ $lastDay }}"><b>{{ $recordDate->format('M j') }}</b> <span>{{ $recordDate->isSameDay(now('Asia/Manila')) ? 'Today' : $recordDate->format('D') }}@if($recordDate->year !== now('Asia/Manila')->year), {{ $recordDate->year }}@endif</span></time>
                        <span class="ac-row-time">{{ $timeIn }}</span>
                        <div class="ac-row-name">
                            <span>{{ $record->subject->name ?? $record->subject_code }}</span>
                            <span class="pf-subject-code">{{ $record->subject->code ?? $record->subject_code }}</span>
                        </div>
                        <span class="ac-row-meta">{{ $teacherName }}</span>
                        <div class="ac-row-actions">
                            @if($record->excuseSubmission)
                                @php
                                    $recExSt = strtolower((string) $record->excuseSubmission->status);
                                    $recExLbl = $recExSt === 'rejected' ? 'Declined' : ucfirst($recExSt);
                                @endphp
                                <a href="{{ route('parent.excuse.show', $record->excuseSubmission->id) }}" class="pf-link">Excuse {{ strtolower($recExLbl) }}</a>
                            @elseif(in_array($record->status, ['Absent', 'Late'], true) && !$record->excused)
                                <a href="{{ route('parent.child.excuse', [$child, $record]) }}" class="pf-btn pf-btn-ghost is-sm" aria-label="Submit excuse for {{ $record->subject->name ?? $record->subject_code }} on {{ $recordDate->format('M j, Y') }}">Submit excuse</a>
                            @endif
                            <span class="pf-pill ac-status {{ $pillCls }}">{{ $statusText }}</span>
                        </div>
                    </div>
                @endforeach
            </div>
        @else
            <div class="pf-empty">
                <p class="pf-empty-title">{{ $records->total() ? 'No records on this page.' : 'No records match your filters.' }}</p>
                <p class="pf-empty-text">Adjust the status, subject, or date range above to see more attendance logs.</p>
            </div>
        @endif
    </div>

    @if($records->hasPages())
        <div class="pf-pagination" data-calendar-month-pagination>{{ $records->onEachSide(1)->links() }}</div>
    @endif
</section>
