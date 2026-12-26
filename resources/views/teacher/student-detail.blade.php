@extends('layouts.app')
@section('page-title', 'Student Details')

@section('content')
<div class="mb-3">
    <x-back-link :href="route('teacher.students')" label="Back to Students" variant="teacher-ghost" />
</div>

<div class="tf-card mb-3">
    <div class="tf-card-head">
        <div class="tf-card-title">
            <i class="bi bi-person-fill" style="color:var(--tf-rose);" aria-hidden="true"></i>
            <span>Student Information</span>
        </div>
        <button type="button" id="openDetailWarningBtn" class="tf-btn tf-btn-danger tf-btn-sm">
            <i class="bi bi-exclamation-triangle" aria-hidden="true"></i> Send Warning
        </button>
    </div>
    <div class="tf-card-body">
        <div class="row g-3 align-items-center">
            <div class="col-md-7 d-flex align-items-center gap-3">
                @php
                    $parts = preg_split('/\s+/', trim((string) $student->name)) ?: [];
                    $stuInit = mb_strtoupper(mb_substr($parts[0] ?? 'S', 0, 1) . mb_substr($parts[1] ?? ($parts[0] ?? 'T'), 0, 1));
                @endphp
                <span class="tf-avatar is-lg" style="width:64px;height:64px;font-size:1.125rem;">
                    @if($student->profile_image)
                        <img src="{{ str_starts_with($student->profile_image, 'http') ? $student->profile_image : public_storage_url($student->profile_image) }}" alt="{{ $student->name }}">
                    @else
                        {{ $stuInit }}
                    @endif
                </span>
                <div style="min-width:0;">
                    <h1 style="margin:0;font-size:1.1875rem;font-weight:700;color:var(--tf-text);">{{ $student->name }}</h1>
                    <div class="tf-mono" style="font-size:0.75rem;color:var(--tf-rose);margin-top:2px;">{{ $student->student_number }}</div>
                    <div style="font-size:0.78125rem;color:var(--tf-text-secondary);margin-top:2px;overflow-wrap:anywhere;">{{ $student->email }}</div>
                    <div class="d-flex flex-wrap gap-1 mt-2">
                        @if($student->course)<span class="tf-code-pill">{{ $student->course }}</span>@endif
                        @if($student->year_level)<span class="tf-pill tf-pill-muted">{{ $student->year_level }}</span>@endif
                    </div>
                </div>
            </div>
            <div class="col-md-5">
                <div class="tc-stats-strip mb-0" style="display:flex;flex-wrap:wrap;">
                    <div style="flex:1 1 80px;" class="tc-stat-chip is-present">
                        <span class="tc-stat-label">Present</span>
                        <span class="tc-stat-value tf-mono">{{ $totalPresent }}</span>
                    </div>
                    <div style="flex:1 1 80px;" class="tc-stat-chip is-late">
                        <span class="tc-stat-label">Late</span>
                        <span class="tc-stat-value tf-mono">{{ $totalLate }}</span>
                    </div>
                    <div style="flex:1 1 80px;" class="tc-stat-chip is-absent">
                        <span class="tc-stat-label">Absent</span>
                        <span class="tc-stat-value tf-mono">{{ $totalAbsent }}</span>
                    </div>
                    <div style="flex:1 1 80px;" class="tc-stat-chip is-excused">
                        <span class="tc-stat-label">Excused</span>
                        <span class="tc-stat-value tf-mono">{{ $totalExcused ?? 0 }}</span>
                    </div>
                    <div style="flex:1 1 80px;" class="tc-stat-chip">
                        <span class="tc-stat-label">Rate</span>
                        <span class="tc-stat-value tf-mono" style="color:var(--tf-rose);">{{ $rate }}%</span>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<div class="tf-card mb-3">
    <div class="tf-card-head">
        <div class="tf-card-title">
            <i class="bi bi-journal-text" style="color:var(--tf-rose);" aria-hidden="true"></i>
            <span>My Notes on {{ $student->name }}</span>
        </div>
    </div>
    <div class="tf-card-body">
        <form data-guard-unsaved action="{{ route('teacher.notes.store') }}" method="POST" class="mb-3">
            @csrf
            <input type="hidden" name="student_id" value="{{ $student->id }}">
            <div class="mb-2">
                <textarea name="note" aria-label="Private note" class="tf-textarea" rows="3" placeholder="Add a private note about this student..." required></textarea>
            </div>
            <button type="submit" class="tf-btn tf-btn-primary tf-btn-sm">Save Note</button>
        </form>

        @if(isset($notes) && $notes->count() > 0)
            <div class="d-flex flex-column gap-2">
                @foreach($notes as $note)
                    <div style="background:var(--tf-surface-2);border:1px solid var(--tf-border);border-radius:12px;padding:12px 14px;">
                        <p style="margin:0 0 8px;font-size:0.8125rem;color:var(--tf-text);white-space:pre-wrap;">{{ $note->note }}</p>
                        <div class="d-flex justify-content-between align-items-center">
                            <small class="tf-mono" style="color:var(--tf-text-muted);font-size:0.75rem;">{{ $note->created_at->format('M j, Y h:i A') }}</small>
                            <form action="{{ route('teacher.notes.destroy', $note->id) }}" method="POST" data-delete-note-form>
                                @csrf
                                @method('DELETE')
                                <button type="submit" class="tf-btn tf-btn-danger tf-btn-sm">Delete</button>
                            </form>
                        </div>
                    </div>
                @endforeach
            </div>
        @else
            <div style="text-align:center;color:var(--tf-text-muted);font-size:0.78125rem;padding:12px 0;">
                No notes yet. Add one above.
            </div>
        @endif
    </div>
</div>

<div class="tf-card">
    <div class="tf-card-head">
        <div class="tf-card-title">
            <i class="bi bi-calendar-check-fill" style="color:var(--tf-rose);" aria-hidden="true"></i>
            <span>Attendance Records (My Subjects Only)</span>
        </div>
        <span class="tf-pill tf-pill-muted tf-mono">{{ $total }} records</span>
    </div>
    <div class="tf-table-wrap">
        <table class="tf-table history-table">
            <thead>
                <tr>
                    <th>Date</th>
                    <th>Subject</th>
                    <th>Status</th>
                    <th>Time</th>
                    <th>Excused</th>
                </tr>
            </thead>
            <tbody id="attendanceHistoryRows">
                @forelse($records as $record)
                    <tr @if($loop->index >= 10) hidden @endif>
                        <td data-label="Date" style="font-weight:650;">{{ $record->date->format('M j, Y') }}</td>
                        <td data-label="Subject">
                            <span class="tf-code-pill">{{ $record->subject_code }}</span>
                            <div style="font-size:0.75rem;color:var(--tf-text-secondary);margin-top:2px;">{{ $record->subject->name ?? 'N/A' }}</div>
                        </td>
                        <td data-label="Status">
                            @if($record->excused)
                                <span class="tf-pill tf-pill-sky">Excused</span>
                            @elseif($record->status === 'Present')
                                <span class="tf-pill tf-pill-live">Present</span>
                            @elseif($record->status === 'Late')
                                <span class="tf-pill tf-pill-amber">Late</span>
                            @else
                                <span class="tf-pill tf-pill-danger">Absent</span>
                            @endif
                        </td>
                        <td data-label="Time In" class="tf-mono" style="color:var(--tf-text-secondary);">{{ $record->time_in ? \Carbon\Carbon::parse($record->time_in)->format('g:i A') : '—' }}</td>
                        <td data-label="Excused" @class(['has-note' => $record->excused && $record->excuse_note])>
                            @if($record->excused)
                                <span class="tf-pill tf-pill-sky">Yes</span>
                                @if($record->excuse_note)
                                    <div style="font-size:0.75rem;color:var(--tf-text-secondary);margin-top:3px;">{{ $record->excuse_note }}</div>
                                @endif
                            @else
                                <span style="color:var(--tf-text-muted);">No</span>
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="5" class="empty-state">
                            <i class="bi bi-calendar-x" aria-hidden="true"></i>
                            <div>No attendance records found for your subjects</div>
                        </td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>
    @if($total > 10)
        <div class="history-more"><button type="button" class="tf-btn tf-btn-ghost" data-show-more="attendanceHistoryRows">Show more</button></div>
    @endif
</div>

<!-- Warning Modal -->
<div class="modal fade" id="warningModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title fw-bold">
                    <i class="bi bi-exclamation-triangle me-2" style="color:var(--tf-danger);" aria-hidden="true"></i>
                    Send Warning to {{ $student->name }}
                </h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <form data-guard-unsaved id="warningForm" method="POST" action="{{ route('teacher.student.warn', $student) }}">
                @csrf
                <div class="modal-body p-4">
                    <div class="mb-3">
                        <label class="tf-label" for="detailWarnSubject">Subject</label>
                        <select name="subject_code" id="detailWarnSubject" class="tf-select" required>
                            <option value="">Select Subject</option>
                            @foreach($teacherSubjects as $subject)
                                <option value="{{ $subject->code }}">{{ $subject->code }} — {{ $subject->name }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="mb-3">
                        <label class="tf-label" for="detailWarnType">Warning Type</label>
                        <select name="type" id="detailWarnType" class="tf-select" required>
                            <option value="warning_2">2 Consecutive Absences</option>
                            <option value="warning_3">3+ Absences (Final Notice)</option>
                            <option value="warning_consecutive_3">3 Consecutive Absences (OSAS Readmission Required)</option>
                            <option value="custom">Custom Message</option>
                        </select>
                    </div>
                    <div class="mb-3" id="customMessageDiv" style="display:none;">
                        <label class="tf-label" for="detailWarnMsg">Custom Message</label>
                        <textarea name="message" id="detailWarnMsg" class="tf-textarea" rows="3" placeholder="Enter your custom warning message..."></textarea>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="tf-btn tf-btn-ghost" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="tf-btn tf-btn-maroon">
                        <i class="bi bi-send" aria-hidden="true"></i> Send Warning
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

<script @cspNonce>
(function () {
    const warnModalEl = document.getElementById('warningModal');
    const warnType = document.getElementById('detailWarnType');
    const customWrap = document.getElementById('customMessageDiv');
    const customInput = document.getElementById('detailWarnMsg');
    const warnForm = document.getElementById('warningForm');

    function syncCustomMessage() {
        const isCustom = warnType?.value === 'custom';
        if (customWrap) customWrap.style.display = isCustom ? 'block' : 'none';
        if (customInput) customInput.required = Boolean(isCustom);
    }

    warnType?.addEventListener('change', syncCustomMessage);

    document.getElementById('openDetailWarningBtn')?.addEventListener('click', () => {
        syncCustomMessage();
        if (warnModalEl) bootstrap.Modal.getOrCreateInstance(warnModalEl).show();
    });

    warnForm?.addEventListener('submit', () => {
        const btn = warnForm.querySelector('button[type="submit"]');
        if (btn) btn.disabled = true;
    });

    document.querySelectorAll('[data-delete-note-form]').forEach((form) => {
        form.addEventListener('submit', async (e) => {
            if (form.dataset.confirmed === 'true') return;
            e.preventDefault();
            if (typeof window.tfConfirm === 'function') {
                const res = await window.tfConfirm({
                    title: 'Delete Private Note',
                    message: 'Permanently delete this note? This action cannot be undone.',
                    confirmText: 'Delete Note',
                    tone: 'danger',
                });
                if (!res.confirmed) return;
            }
            form.dataset.confirmed = 'true';
            form.submit();
        });
    });
})();
</script>
@endsection
