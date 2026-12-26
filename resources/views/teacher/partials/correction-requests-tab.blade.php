<div class="tch-card">
    <div class="tch-card-head" style="flex-wrap: wrap; gap: 12px;">
        <div class="tch-card-title">
            <div class="tch-card-icon" style="background: rgba(122,26,26,0.22); color: var(--portal-gold);">
                <i class="bi bi-pencil-square" aria-hidden="true"></i>
            </div>
            <div>
                <div>Student Correction Requests</div>
                <div style="font-size: 0.78rem; font-weight: 500; color: var(--tf-text-secondary);">
                    Review and approve student requests for attendance adjustments
                </div>
            </div>
        </div>
        <form method="GET" action="{{ route('teacher.corrections') }}" class="d-flex gap-2 align-items-center m-0" id="correctionStatusFilterForm">
            <select name="status"
                    id="correctionStatusSelectFilter"
                    aria-label="Filter correction requests by status"
                    class="tch-input"
                    style="min-width: 170px; cursor: pointer;">
                <option value="">All Statuses</option>
                <option value="pending" {{ $correctionStatus === 'pending' ? 'selected' : '' }}>Pending</option>
                <option value="approved" {{ $correctionStatus === 'approved' ? 'selected' : '' }}>Approved</option>
                <option value="rejected" {{ $correctionStatus === 'rejected' ? 'selected' : '' }}>Declined</option>
            </select>
        </form>
    </div>

    <div style="overflow-x: auto;">
        <table class="adm-table">
            <thead>
                <tr>
                    <th>Student</th>
                    <th>Class / Date</th>
                    <th>Reason</th>
                    <th>Status</th>
                    <th style="text-align: right;">Action</th>
                </tr>
            </thead>
            <tbody>
                @forelse($corrections as $c)
                    <tr>
                        <td data-label="Student">
                            <div class="student-meta">
                                <div class="name">{{ $c->student->name ?? 'Unknown Student' }}</div>
                                <div class="subtext">{{ $c->student->student_number ?? 'No ID' }}</div>
                            </div>
                        </td>
                        <td data-label="Class / Date">
                            <div class="subject-meta">
                                <div class="title">{{ $c->attendance?->subject?->name ?? $c->attendance?->subject_code ?? 'Class' }}</div>
                                <div class="subtext">
                                    {{ $c->attendance?->date ? \Carbon\Carbon::parse($c->attendance->date)->format('M d, Y') : 'Date unavailable' }}{{ $c->attendance?->status ? ' (Marked ' . $c->attendance->status . ')' : '' }}
                                </div>
                            </div>
                        </td>
                        <td data-label="Reason" style="max-width: 300px;">
                            <div class="excuse-summary">
                                <div class="reason" style="font-weight: 500;">{{ $c->reason }}</div>
                                @if($c->teacher_notes)
                                    <div class="description"><em>Note: {{ $c->teacher_notes }}</em></div>
                                @endif
                            </div>
                        </td>
                        <td data-label="Status">
                            @if($c->status === 'approved')
                                <span class="status-badge status-approved">Approved</span>
                            @elseif($c->status === 'rejected')
                                <span class="status-badge status-rejected">Declined</span>
                            @else
                                <span class="status-badge status-pending">Pending</span>
                            @endif
                        </td>
                        <td data-label="Actions" style="text-align: right;">
                            @if($c->status === 'pending')
                                <div class="action-group">
                                    <form action="{{ route('teacher.corrections.update', $c) }}" method="POST" class="d-inline" data-correction-form="approve" data-student-name="{{ $c->student->name ?? 'Student' }}">
                                        @csrf
                                        <input type="hidden" name="action" value="approve">
                                        <input type="hidden" name="notes" value="">
                                        <button type="submit" class="action-approve" title="Approve">
                                            <i class="bi bi-check-lg" aria-hidden="true"></i><span class="act-word">Approve</span>
                                        </button>
                                    </form>
                                    <form action="{{ route('teacher.corrections.update', $c) }}" method="POST" class="d-inline" data-correction-form="reject" data-student-name="{{ $c->student->name ?? 'Student' }}">
                                        @csrf
                                        <input type="hidden" name="action" value="reject">
                                        <input type="hidden" name="notes" value="">
                                        <button type="submit" class="action-reject" title="Decline">
                                            <i class="bi bi-x-lg" aria-hidden="true"></i><span class="act-word">Decline</span>
                                        </button>
                                    </form>
                                </div>
                            @else
                                <span style="font-size: 0.8rem; color: var(--tf-text-secondary);">Processed</span>
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="5" class="empty-state">
                            <i class="bi bi-check2-circle"></i>
                            <div>No correction requests found</div>
                            <div style="font-size: 0.8rem; margin-top: 4px;">No attendance adjustment requests match the current filter.</div>
                        </td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>

    @if($corrections->hasPages())
        <div style="padding: 16px 22px; border-top: 1px solid var(--tf-border);">
            {{ $corrections->links() }}
        </div>
    @endif
</div>

<script @cspNonce>
(function () {
    const filterSelect = document.getElementById('correctionStatusSelectFilter');
    filterSelect?.addEventListener('change', () => filterSelect.form?.submit());

    document.querySelectorAll('[data-correction-form]').forEach((form) => {
        form.addEventListener('submit', async (e) => {
            if (form.dataset.confirmed === 'true') return;
            e.preventDefault();
            if (form.dataset.submitting === 'true') return;

            const mode = form.getAttribute('data-correction-form');
            const student = form.getAttribute('data-student-name') || 'this student';
            const btn = form.querySelector('button[type="submit"]');

            if (typeof window.tfConfirm === 'function') {
                const isReject = mode === 'reject';
                const res = await window.tfConfirm({
                    title: isReject ? 'Decline Correction Request' : 'Approve Correction Request',
                    subtitle: student,
                    message: isReject
                        ? 'Decline this attendance adjustment request and explain why to the student.'
                        : 'Approve this attendance adjustment request and update the attendance status.',
                    confirmText: isReject ? 'Decline Request' : 'Approve Request',
                    tone: isReject ? 'danger' : 'approve',
                    showNote: true,
                    requireNote: isReject,
                    noteLabel: isReject ? 'Reason for Declining *' : 'Instructor Note (Optional)',
                    notePlaceholder: isReject ? 'Provide a clear reason for declining this request...' : 'Optional verification note...',
                });
                if (!res.confirmed) return;
                const notesField = form.querySelector('input[name="notes"]');
                if (notesField) notesField.value = res.note;
            }

            form.dataset.submitting = 'true';
            form.dataset.confirmed = 'true';
            if (btn) btn.disabled = true;
            form.submit();
        });
    });
})();
</script>
