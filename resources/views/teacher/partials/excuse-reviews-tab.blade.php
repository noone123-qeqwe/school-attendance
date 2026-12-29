<style>
.student-info,
.subject-info {
    display: flex;
    align-items: center;
    gap: 12px;
    min-width: 0;
}
.student-avatar,
.subject-avatar {
    width: 36px;
    height: 36px;
    border-radius: 50%;
    object-fit: cover;
    border: 1px solid var(--tf-border-strong);
}
.student-meta,
.subject-meta,
.excuse-summary,
.meta-cell { min-width: 0; }
.student-meta .name,
.subject-info .title { font-weight: 700; color: var(--tf-text); }
.student-meta .subtext,
.subject-info .subtext,
.meta-cell .subtext { color: var(--tf-text-secondary); font-size: 0.8rem; line-height: 1.4; }
.excuse-summary { max-width: 260px; word-wrap: break-word; overflow-wrap: anywhere; }
.excuse-summary .reason { font-weight: 600; color: var(--tf-text); line-height: 1.5; }
.excuse-summary .description { margin-top: 4px; color: var(--tf-text-secondary); font-size: 0.82rem; }
.status-badge {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    padding: 5px 11px;
    border-radius: 999px;
    font-size: 0.75rem;
    font-weight: 700;
}
.status-pending { background: var(--tf-amber-bg); color: var(--tf-amber-text); border: 1px solid var(--tf-amber-border); }
.status-approved { background: var(--tf-emerald-bg); color: var(--tf-emerald); border: 1px solid var(--tf-emerald-border); }
.status-rejected { background: var(--tf-danger-bg); color: var(--tf-danger); border: 1px solid var(--tf-danger-border); }
.attachment-badge {
    background: var(--tf-surface-2) !important;
    color: var(--tf-text) !important;
    border: 1px solid var(--tf-border) !important;
    font-size: 0.75rem;
    padding: 5px 10px;
    border-radius: 999px;
    font-weight: 600;
}
.action-group {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
    justify-content: flex-end;
    align-items: center;
}
.action-group button,
.action-group a {
    min-width: 96px;
    padding: 8px 13px;
    border-radius: 10px;
    border: 1px solid transparent;
    font-size: 0.82rem;
    font-weight: 600;
    display: inline-flex;
    align-items: center;
    gap: 6px;
    justify-content: center;
    cursor: pointer;
}
.action-view {
    background: var(--tf-surface-2) !important;
    color: var(--tf-text) !important;
    border-color: var(--tf-border) !important;
}
.action-view:hover { border-color: var(--tf-border-strong) !important; }
.action-approve {
    background: var(--tf-emerald-bg);
    color: var(--tf-emerald);
    border-color: var(--tf-emerald-border);
}
.action-reject {
    background: var(--tf-danger-bg);
    color: var(--tf-danger);
    border-color: var(--tf-danger-border);
}
.bulk-action-bar {
    position: fixed;
    bottom: 24px;
    left: 50%;
    transform: translateX(-50%);
    max-width: calc(100vw - 24px);
    background: var(--tf-surface);
    border: 1px solid var(--tf-brand-pill-border);
    box-shadow: var(--tf-shadow-modal);
    border-radius: 16px;
    padding: 12px 18px;
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: center;
    gap: 10px 14px;
    z-index: 1060;
}
.parent-pill {
    background: var(--tf-sky-bg);
    color: var(--tf-sky);
    border: 1px solid var(--tf-sky-border);
    font-size: 0.75rem;
    padding: 2px 8px;
    border-radius: 999px;
    display: inline-flex;
    align-items: center;
    gap: 4px;
    font-weight: 600;
}
.alert-success {
    background: var(--tf-emerald-bg);
    border: 1px solid var(--tf-emerald-border);
    color: var(--tf-emerald);
    border-radius: 12px;
    padding: 12px 16px;
    font-size: .875rem;
    margin-bottom: 16px;
    display: flex;
    align-items: center;
    gap: 10px;
}
#modalImage { border-radius: 12px; max-height: calc(var(--oc-usable-h, 100svh) - 220px); }
.excuse-filters { padding: 16px 22px; border-bottom: 1px solid var(--tf-border); }
.excuse-filter-toggle { display: none; }
.image-modal-body {
    display: flex;
    align-items: center;
    justify-content: center;
    min-height: 360px;
    max-height: calc(var(--oc-usable-h, 100svh) - 190px);
    overflow-y: auto;
}
@media (max-width: 1200px) {
    .tch-stats {
        grid-template-columns: repeat(2, minmax(0, 1fr));
    }
}
@media (max-width: 767.98px) {
    /* The requests come first: one line of counters, and filters only when asked for. */
    body.tf-body .excuse-stats { grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 6px; }
    body.tf-body .excuse-stats .tch-stat { padding: 8px 4px; gap: 0; align-items: center; text-align: center; }
    body.tf-body .excuse-stats .tch-stat > :first-child { display: none !important; }
    body.tf-body .excuse-stats .tch-stat-val { font-size: 1.125rem; }
    body.tf-body .excuse-stats .tch-stat-lbl { font-size: 0.75rem; letter-spacing: 0; text-transform: none; }
    .excuse-filter-toggle { display: inline-flex; min-height: 40px; }
    .excuse-filters { padding: 14px 16px; }
    .excuse-filters:not(.is-open) { display: none; }
    .bulk-action-bar {
        bottom: calc(96px + var(--sab, env(safe-area-inset-bottom, 0px)));
        width: calc(100vw - 24px);
        padding: 10px 12px;
    }
    .action-group {
        width: 100%;
        justify-content: flex-start;
    }
    .action-group button,
    .action-group a {
        width: auto;
        flex: 1 1 calc(50% - 8px);
    }
    .tf-content .excuse-actions { display: grid; grid-template-columns: 1fr 1fr; }
    .tf-content .excuse-actions .action-view { grid-column: 1 / -1; }
}
</style>

@php
    $excuseFiltersOn = $excuseStatus || request()->filled('subject') || request()->filled('student_id');
@endphp
<div class="tch-stats excuse-stats">
    <div class="tch-stat">
        <div style="width:38px;height:38px;border-radius:10px;background:rgba(212,175,55,0.12);display:flex;align-items:center;justify-content:center;margin-bottom:12px;">
            <i class="bi bi-file-text-fill" style="color:var(--portal-gold);font-size:1rem;"></i>
        </div>
        <div class="tch-stat-val" style="color: var(--portal-gold);">{{ $totalSubmissions }}</div>
        <div class="tch-stat-lbl">Total</div>
    </div>
    <div class="tch-stat">
        <div style="width:38px;height:38px;border-radius:10px;background:rgba(251,191,36,0.12);display:flex;align-items:center;justify-content:center;margin-bottom:12px;">
            <i class="bi bi-clock" style="color:var(--portal-amber);font-size:1rem;"></i>
        </div>
        <div class="tch-stat-val" style="color: var(--portal-amber);">{{ $pendingCount }}</div>
        <div class="tch-stat-lbl">Pending</div>
    </div>
    <div class="tch-stat">
        <div style="width:38px;height:38px;border-radius:10px;background:rgba(52,211,153,0.12);display:flex;align-items:center;justify-content:center;margin-bottom:12px;">
            <i class="bi bi-check-circle" style="color:var(--portal-emerald);font-size:1rem;"></i>
        </div>
        <div class="tch-stat-val" style="color: var(--portal-emerald);">{{ $approvedCount }}</div>
        <div class="tch-stat-lbl">Approved</div>
    </div>
    <div class="tch-stat">
        <div style="width:38px;height:38px;border-radius:10px;background:rgba(251,113,133,0.12);display:flex;align-items:center;justify-content:center;margin-bottom:12px;">
            <i class="bi bi-x-circle" style="color:var(--portal-rose);font-size:1rem;"></i>
        </div>
        <div class="tch-stat-val" style="color: var(--portal-rose);">{{ $rejectedCount }}</div>
        <div class="tch-stat-lbl">Declined</div>
    </div>
</div>

<div class="tch-card">
    <div class="tch-card-head">
        <div class="tch-card-title">
            <div class="tch-card-icon" style="background: rgba(122,26,26,0.22); color: var(--portal-gold);">
                <i class="bi bi-file-text-fill"></i>
            </div>
            Excuse Submissions
        </div>
        <button type="button" class="tf-btn tf-btn-ghost excuse-filter-toggle" data-panel-toggle aria-expanded="{{ $excuseFiltersOn ? 'true' : 'false' }}" aria-controls="excuseFilters">
            <i class="bi bi-funnel" aria-hidden="true"></i> Filters
        </button>
    </div>

    <!-- Filters -->
    <div id="excuseFilters" class="excuse-filters {{ $excuseFiltersOn ? 'is-open' : '' }}">
        <form method="GET" action="{{ route('teacher.excuse.reviews') }}" class="filter-form">
            <div class="tch-filter-grid" data-short-labels>
                <div class="tch-filter-field">
                    <label for="excuseFilterStatus" class="tch-filter-label">Status</label>
                    <select id="excuseFilterStatus" name="status" class="tch-input" style="width: 100%;">
                        <option value="">All Status</option>
                        <option value="pending" {{ $excuseStatus === 'pending' ? 'selected' : '' }}>Pending</option>
                        <option value="approved" {{ $excuseStatus === 'approved' ? 'selected' : '' }}>Approved</option>
                        <option value="rejected" {{ $excuseStatus === 'rejected' ? 'selected' : '' }}>Declined</option>
                    </select>
                </div>
                <div class="tch-filter-field">
                    <label for="excuseFilterSubject" class="tch-filter-label">Subject</label>
                    <select id="excuseFilterSubject" name="subject" class="tch-input" style="width: 100%;">
                        <option value="">All Subjects</option>
                        @foreach($teacherSubjects as $subject)
                            <option value="{{ $subject->code }}" {{ request('subject') == $subject->code ? 'selected' : '' }}>
                                {{ $subject->code }} - {{ $subject->name }}
                            </option>
                        @endforeach
                    </select>
                </div>
                <div class="tch-filter-field">
                    <label for="excuseFilterStudent" class="tch-filter-label">Student</label>
                    <select id="excuseFilterStudent" name="student_id" class="tch-input" style="width: 100%;">
                        <option value="">All Students</option>
                        @foreach($students as $student)
                            <option value="{{ $student->id }}" {{ request('student_id') == $student->id ? 'selected' : '' }}>
                                {{ $student->name }} ({{ $student->student_number }})
                            </option>
                        @endforeach
                    </select>
                </div>
                <div class="tch-filter-actions">
                    <button type="submit" class="tch-btn tch-btn-primary">
                        <i class="bi bi-funnel" aria-hidden="true"></i> Filter
                    </button>
                    <a href="{{ route('teacher.excuse.reviews') }}" class="tch-btn tch-btn-ghost">
                        <i class="bi bi-arrow-clockwise" aria-hidden="true"></i> Clear
                    </a>
                </div>
            </div>
        </form>
    </div>

    <!-- Excuse Submissions Table -->
    <div style="overflow-x: auto;">
        <table class="adm-table">
            <thead>
                <tr>
                    <th style="width: 44px; text-align: center;">
                        <input type="checkbox" id="selectAllCheckbox" class="form-check-input" style="background-color: rgba(255,255,255,0.1); border-color: rgba(255,255,255,0.3); cursor: pointer;" title="Select all pending excuses" aria-label="Select all pending excuses">
                    </th>
                    <th>Student</th>
                    <th>Subject</th>
                    <th>Absent Date</th>
                    <th>Reason</th>
                    <th>Submitted</th>
                    <th>Status</th>
                    <th>Actions</th>
                </tr>
            </thead>
            <tbody>
                @forelse($excuseSubmissions as $excuse)
                    <tr data-excuse-id="{{ $excuse->id }}" @class(['row-compact' => $excuse->status !== 'pending'])>
                        <td style="width: 44px; text-align: center;" data-label="Select" @class(['row-skip' => $excuse->status !== 'pending'])>
                            <input type="checkbox" class="excuse-row-checkbox form-check-input" value="{{ $excuse->id }}" aria-label="Select excuse from {{ $excuse->user?->name ?? 'archived student' }}" data-status="{{ $excuse->status }}" {{ $excuse->status !== 'pending' ? 'disabled' : '' }} style="background-color: rgba(255,255,255,0.1); border-color: rgba(255,255,255,0.3); cursor: pointer;">
                        </td>
                        <td data-label="Student">
                            @php
                                $exStuName = $excuse->user?->name ?? 'Archived Student';
                                $exStuParts = preg_split('/\s+/', trim((string) ($exStuName ?: 'ST'))) ?: [];
                                $exStuInit = mb_strtoupper(mb_substr($exStuParts[0] ?? 'S', 0, 1) . mb_substr($exStuParts[1] ?? ($exStuParts[0] ?? 'T'), 0, 1));
                            @endphp
                            <div class="student-info">
                                <span class="tf-avatar" style="width:36px;height:36px;border-radius:50%;">
                                    @if($excuse->user?->profile_image)
                                        <img loading="lazy" decoding="async" src="{{ str_starts_with($excuse->user->profile_image, 'http') ? $excuse->user->profile_image : public_storage_url($excuse->user->profile_image) }}" alt="{{ $exStuName }}">
                                    @else
                                        {{ $exStuInit }}
                                    @endif
                                </span>
                                <div class="student-meta">
                                    <div class="name">{{ $exStuName }}</div>
                                    <div class="subtext row-more">{{ $excuse->user?->student_number ?? 'No ID' }}</div>
                                    @if($excuse->status !== 'pending')
                                    <div class="subtext row-brief">{{ $excuse->attendance?->subject_code ?? '—' }}@if($excuse->attendance?->date) · {{ \Carbon\Carbon::parse($excuse->attendance->date)->format('M j') }}@endif · <span class="{{ $excuse->status === 'approved' ? 'is-ok' : 'is-danger' }}">{{ $excuse->status === 'approved' ? 'Approved' : 'Declined' }}</span></div>
                                    @endif
                                </div>
                                @if($excuse->status !== 'pending')
                                <button type="button" class="row-toggle" data-row-toggle aria-expanded="false" aria-label="Details for {{ $exStuName }}"><i class="bi bi-chevron-down" aria-hidden="true"></i></button>
                                @endif
                            </div>
                        </td>
                        <td data-label="Subject">
                            <div class="subject-info">
                                <div class="subject-meta">
                                    <div class="title">{{ $excuse->attendance?->subject_code ?? '—' }}</div>
                                    <div class="subtext">{{ $excuse->attendance?->subject?->name ?? 'N/A' }}</div>
                                </div>
                            </div>
                        </td>
                        <td data-label="Absent Date">{{ $excuse->attendance?->date ? \Carbon\Carbon::parse($excuse->attendance->date)->format('M j, Y') : '—' }}</td>
                        <td data-label="Reason">
                            <div class="excuse-summary">
                                <div class="reason" title="{{ $excuse->reason }}">
                                    {{ Str::limit($excuse->reason, 80) }}
                                    @if(str_contains($excuse->description ?? '', 'Parent/Guardian') || str_contains($excuse->reason ?? '', 'Parent'))
                                        <span class="parent-pill" title="Submitted by parent/guardian via verified portal">
                                            <i class="bi bi-person-heart"></i> Parent
                                        </span>
                                    @endif
                                </div>
                                @if($excuse->description)
                                <div class="description" title="{{ $excuse->description }}">{{ Str::limit($excuse->description, 60) }}</div>
                                @endif
                            </div>
                        </td>
                        <td data-label="Submitted">
                            <div class="meta-cell">
                                <div>{{ $excuse->created_at->format('M j, Y') }}</div>
                                <div class="subtext">{{ $excuse->created_at->format('g:i A') }}</div>
                            </div>
                        </td>
                        <td data-label="Status">
                            @if($excuse->status === 'pending')
                                <span class="status-badge status-pending">Pending</span>
                            @elseif($excuse->status === 'approved')
                                <span class="status-badge status-approved">Approved</span>
                            @elseif($excuse->status === 'rejected')
                                <span class="status-badge status-rejected">Declined</span>
                            @endif
                        </td>
                        <td data-label="Actions">
                            <div class="action-group excuse-actions">
                                <button type="button" onclick="viewExcuse({{ $excuse->id }})" class="action-view" title="View excuse">
                                    <i class="bi bi-eye" aria-hidden="true"></i><span class="act-word">View</span>
                                </button>
                                @if($excuse->attachments && count($excuse->attachments) > 0)
                                    <span class="attachment-badge">Attachment</span>
                                @endif
                                @if($excuse->status === 'pending')
                                    <button type="button" onclick="approveExcuse({{ $excuse->id }})" class="action-approve" title="Approve">
                                        <i class="bi bi-check-lg" aria-hidden="true"></i><span class="act-word">Approve</span>
                                    </button>
                                    <button type="button" onclick="rejectExcuse({{ $excuse->id }})" class="action-reject" title="Decline">
                                        <i class="bi bi-x-lg" aria-hidden="true"></i><span class="act-word">Decline</span>
                                    </button>
                                @endif
                            </div>
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="8" class="empty-state">
                            <i class="bi bi-file-text"></i>
                            <div>No excuse submissions found</div>
                            <div style="font-size: 0.8rem; margin-top: 4px;">Students haven't submitted any excuse letters for your subjects yet.</div>
                        </td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>

    <!-- Pagination -->
    @if($excuseSubmissions->hasPages())
        <div style="padding: 16px 22px; border-top: 1px solid rgba(255,255,255,0.08);">
            {{ $excuseSubmissions->links() }}
        </div>
    @endif
</div>

<!-- View Excuse Modal -->
<div class="modal fade" id="viewExcuseModal" tabindex="-1">
    <div class="modal-dialog modal-lg modal-dialog-scrollable">
        <div class="modal-content" style="display: flex; flex-direction: column; max-height: calc(var(--oc-usable-h, 100svh) - 30px); min-height: 0;">
            <div class="modal-header">
                <h5 class="modal-title" style="font-weight: 700; color: var(--tf-text);">
                    <i class="bi bi-file-text" style="color: var(--tf-rose);" aria-hidden="true"></i>
                    Excuse Letter Details
                </h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body" style="padding: 20px; color: var(--tf-text-soft); overflow-y: auto; flex: 1 1 auto; min-height: 0;" id="excuseDetails">
                <!-- Content will be loaded here -->
            </div>
            <div class="modal-footer" style="padding: 16px 20px;">
                <button type="button" class="tch-btn tch-btn-ghost" data-bs-dismiss="modal">Close</button>
            </div>
        </div>
    </div>
</div>

<!-- Approve Excuse Modal -->
<div class="modal fade" id="approveExcuseModal" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" style="font-weight: 700; color: var(--tf-text);">
                    <i class="bi bi-check-circle" style="color: var(--tf-emerald);" aria-hidden="true"></i>
                    Approve Excuse Letter
                </h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <form id="approveExcuseForm" method="POST">
                @csrf
                <div class="modal-body" style="padding: 20px; color: var(--tf-text-secondary);">
                    <p style="color: var(--tf-text-secondary); margin-bottom: 16px;">Are you sure you want to approve this excuse? This will update the attendance record.</p>
                    
                    <div class="mb-3">
                        <label class="form-label" style="font-weight: 600; color: var(--tf-text);">Attendance Status Action</label>
                        <select name="status_override" class="form-select tch-input">
                            <option value="keep" selected>Keep current status &amp; mark as Excused</option>
                            <option value="Excused">Change status to "Excused"</option>
                            <option value="Present">Override status to "Present"</option>
                        </select>
                    </div>

                    <div class="mb-3">
                        <label class="form-label" style="font-weight: 600; color: var(--tf-text);">Approval Note (Optional)</label>
                        <textarea name="admin_notes" class="tch-input" rows="3" placeholder="Add approval remarks or audit trail note..."></textarea>
                    </div>
                </div>
                <div class="modal-footer" style="padding: 16px 20px;">
                    <button type="button" class="tch-btn tch-btn-ghost" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="tf-btn tf-btn-approve">
                        <i class="bi bi-check-lg" aria-hidden="true"></i> Approve Excuse
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- Bulk Approve Modal -->
<div class="modal fade" id="bulkApproveModal" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" style="font-weight: 700; color: var(--tf-text);">
                    <i class="bi bi-check2-all" style="color: var(--tf-emerald);" aria-hidden="true"></i> Bulk Approve Excuses
                </h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <form id="bulkApproveForm">
                @csrf
                <div class="modal-body" style="padding: 20px; color: var(--tf-text-secondary);">
                    <p style="color: var(--tf-text-secondary); margin-bottom: 16px;">You are about to approve <strong id="bulkApproveCountText" style="color: var(--tf-text);">0</strong> pending excuse letters.</p>
                    <div class="mb-3">
                        <label class="form-label" style="font-weight: 600; color: var(--tf-text);">Attendance Status Action</label>
                        <select name="status_override" class="form-select tch-input">
                            <option value="keep" selected>Keep current status &amp; mark as Excused</option>
                            <option value="Excused">Change status to "Excused"</option>
                            <option value="Present">Override status to "Present"</option>
                        </select>
                    </div>
                    <div class="mb-3">
                        <label class="form-label" style="font-weight: 600; color: var(--tf-text);">Approval Note (Optional)</label>
                        <textarea name="admin_notes" class="tch-input" rows="3" placeholder="Add approval remarks or audit trail note..."></textarea>
                    </div>
                </div>
                <div class="modal-footer" style="padding: 16px 20px;">
                    <button type="button" class="tch-btn tch-btn-ghost" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="tf-btn tf-btn-approve">
                        <i class="bi bi-check-lg" aria-hidden="true"></i> Confirm Bulk Approval
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- Bulk Reject Modal -->
<div class="modal fade" id="bulkRejectModal" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" style="font-weight: 700; color: var(--tf-text);">
                    <i class="bi bi-x-circle" style="color: var(--tf-danger);" aria-hidden="true"></i> Bulk Decline Excuses
                </h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <form data-guard-unsaved id="bulkRejectForm">
                @csrf
                <div class="modal-body" style="padding: 20px; color: var(--tf-text-secondary);">
                    <p style="color: var(--tf-text-secondary); margin-bottom: 16px;">You are declining <strong id="bulkRejectCountText" style="color: var(--tf-text);">0</strong> pending excuse letters.</p>
                    <div class="mb-3">
                        <label class="form-label" style="font-weight: 600; color: var(--tf-text);">Reason for Declining *</label>
                        <textarea name="admin_notes" class="tch-input" rows="4" placeholder="Please provide specific justification for declining these excuses..." required></textarea>
                    </div>
                </div>
                <div class="modal-footer" style="padding: 16px 20px;">
                    <button type="button" class="tch-btn tch-btn-ghost" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="tf-btn tf-btn-danger">
                        <i class="bi bi-x-lg" aria-hidden="true"></i> Decline Excuses
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- Floating Bulk Action Bar -->
<div id="bulkActionBar" class="bulk-action-bar d-none">
    <div class="d-flex align-items-center gap-2">
        <span class="tf-oc-badge" id="selectedCountBadge" style="font-size: 0.8rem; padding: 4px 10px;">0 selected</span>
        <span style="font-weight: 600; font-size: 0.85rem; color: var(--tf-text);">Excuses Selected</span>
    </div>
    <div class="d-flex align-items-center flex-wrap gap-2">
        <button type="button" id="openBulkApproveModalBtn" class="tf-btn tf-btn-approve tf-btn-sm">
            <i class="bi bi-check2-all" aria-hidden="true"></i> Bulk Approve
        </button>
        <button type="button" id="openBulkRejectModalBtn" class="tf-btn tf-btn-danger tf-btn-sm">
            <i class="bi bi-x-circle" aria-hidden="true"></i> Bulk Decline
        </button>
        <button type="button" id="clearSelectionBtn" class="tf-btn tf-btn-ghost tf-btn-sm">
            Clear
        </button>
    </div>
</div>

<!-- Reject Excuse Modal -->
<div class="modal fade" id="rejectExcuseModal" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" style="font-weight: 700; color: var(--tf-text);">
                    <i class="bi bi-x-circle" style="color: var(--tf-danger);" aria-hidden="true"></i>
                    Decline Excuse
                </h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <form data-guard-unsaved id="rejectExcuseForm" method="POST">
                @csrf
                <div class="modal-body" style="padding: 20px; color: var(--tf-text-secondary);">
                    <div class="mb-3">
                        <label class="form-label" style="font-weight: 600; color: var(--tf-text);">Reason for Declining *</label>
                        <textarea name="admin_notes" class="tch-input" rows="4" placeholder="Please provide a reason for declining this excuse..." required></textarea>
                        <div style="font-size: 0.75rem; color: var(--tf-text-muted); margin-top: 4px;">The student will see this feedback.</div>
                    </div>
                </div>
                <div class="modal-footer" style="padding: 16px 20px;">
                    <button type="button" class="tch-btn tch-btn-ghost" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="tf-btn tf-btn-danger">
                        <i class="bi bi-x" aria-hidden="true"></i> Decline Excuse
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- Image Viewer Modal -->
<div class="modal fade" id="imageViewerModal" tabindex="-1">
    <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" style="font-weight: 700; color: var(--tf-text);">
                    <i class="bi bi-image" style="color: var(--tf-emerald);" aria-hidden="true"></i>
                    <span id="imageTitle">Attachment Preview</span>
                </h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body image-modal-body" style="padding: 12px; background: var(--tf-bg); text-align: center;">
                <img id="modalImage" src="" alt="Attachment" style="max-width: 100%; max-height: calc(var(--oc-usable-h, 100svh) - 240px); object-fit: contain;">
            </div>
            <div class="modal-footer" style="justify-content: center; flex-shrink: 0;">
                <button type="button" class="tf-btn tf-btn-ghost" data-bs-dismiss="modal">
                    <i class="bi bi-x" aria-hidden="true"></i> Close
                </button>
                <a id="downloadLink" href="" download class="tf-btn tf-btn-approve">
                    <i class="bi bi-download" aria-hidden="true"></i> Download
                </a>
            </div>
        </div>
    </div>
</div>

<script @cspNonce>
const teacherExcuseBaseUrl = "{{ url('teacher/excuse') }}";
let currentExcuseId = null;

function escapeExcuseHtml(value) {
    return String(value ?? '').replace(/[&<>"']/g, character => ({
        '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#039;'
    })[character]);
}

function safeExcuseUrl(rawUrl) {
    const str = String(rawUrl ?? '').trim();
    if (!str) return '';
    if (str.startsWith('/') || /^https?:\/\//i.test(str)) return str;
    return '';
}

function getStudentInitials(name) {
    const parts = String(name || 'ST').trim().split(/\s+/).filter(Boolean);
    return ((parts[0]?.[0] || 'S') + (parts[1]?.[0] || parts[0]?.[1] || 'T')).toUpperCase();
}

function viewImage(imageUrl, imageName) {
    const safeUrl = safeExcuseUrl(imageUrl);
    if (!safeUrl) return;
    document.getElementById('modalImage').src = safeUrl;
    document.getElementById('imageTitle').textContent = imageName || 'Attachment Preview';
    document.getElementById('downloadLink').href = safeUrl;
    document.getElementById('downloadLink').download = imageName || 'attachment';
    bootstrap.Modal.getOrCreateInstance(document.getElementById('imageViewerModal')).show();
}

function viewExcuse(excuseId) {
    fetch(`${teacherExcuseBaseUrl}/${excuseId}/detail`, {
        headers: {
            'Accept': 'application/json'
        }
    })
        .then(response => {
            if (!response.ok) throw new Error('Unable to load excuse details.');
            return response.json();
        })
        .then(data => {
            if (!data.success || !data.excuse) {
                window.showToast?.(data.message || 'Unable to load excuse details.', 'error');
                return;
            }
            const raw = data.excuse;
            const stuName = escapeExcuseHtml(raw.user?.name || 'Student');
            const stuNum = escapeExcuseHtml(raw.user?.student_number || '');
            const photoUrl = safeExcuseUrl(raw.user?.profile_photo_url);
            const avatarMarkup = photoUrl
                ? `<img src="${escapeExcuseHtml(photoUrl)}" style="width: 40px; height: 40px; border-radius: 50%; object-fit: cover;" alt="${stuName}">`
                : `<span class="tf-avatar" style="width:40px;height:40px;border-radius:50%;">${escapeExcuseHtml(getStudentInitials(raw.user?.name))}</span>`;
            const subjCode = escapeExcuseHtml(raw.attendance?.subject_code || '');
            const subjName = escapeExcuseHtml(raw.attendance?.subject?.name || '');
            const absentDate = raw.attendance?.date ? new Date(raw.attendance.date).toLocaleDateString() : '—';
            const reason = escapeExcuseHtml(raw.reason || '');
            const description = escapeExcuseHtml(raw.description || 'No additional details provided.');
            const statusKey = ['approved', 'rejected', 'pending'].includes(raw.status) ? raw.status : 'pending';
            const statusClass = statusKey === 'approved' ? 'status-approved' : (statusKey === 'rejected' ? 'status-rejected' : 'status-pending');
            const attachments = Array.isArray(raw.attachments) ? raw.attachments : [];
            const comments = Array.isArray(raw.comments) ? raw.comments : [];

            const detailsEl = document.getElementById('excuseDetails');
            detailsEl.innerHTML = `
                <div style="display: grid; gap: 18px;">
                    <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 16px;">
                        <div>
                            <h6 style="font-weight: 600; color: var(--tf-text); margin-bottom: 8px;">Student</h6>
                            <div style="display: flex; align-items: center; gap: 10px;">
                                ${avatarMarkup}
                                <div>
                                    <div style="font-weight: 600; color: var(--tf-text);">${stuName}</div>
                                    <div style="font-size: 0.8rem; color: var(--tf-text-secondary);">${stuNum}</div>
                                </div>
                            </div>
                        </div>
                        <div>
                            <h6 style="font-weight: 600; color: var(--tf-text); margin-bottom: 8px;">Subject &amp; Date</h6>
                            <div style="font-weight: 600; color: var(--tf-text);">${subjCode}</div>
                            <div style="font-size: 0.88rem; color: var(--tf-text-secondary);">${subjName}</div>
                            <div style="font-size: 0.84rem; color: var(--tf-rose); margin-top: 4px;">Absent: ${escapeExcuseHtml(absentDate)}</div>
                        </div>
                    </div>

                    <div>
                        <h6 style="font-weight: 600; color: var(--tf-text); margin-bottom: 8px;">Excuse Reason</h6>
                        <div style="padding: 12px; background: var(--tf-surface-2); border-radius: 10px; border: 1px solid var(--tf-border); color: var(--tf-text);">
                            ${reason}
                        </div>
                    </div>

                    <div>
                        <h6 style="font-weight: 600; color: var(--tf-text); margin-bottom: 8px;">Detailed Description</h6>
                        <div style="padding: 12px; background: var(--tf-surface-2); border-radius: 10px; border: 1px solid var(--tf-border); white-space: pre-wrap; line-height: 1.6; min-height: 60px; color: var(--tf-text-soft);">${description}</div>
                    </div>

                    ${attachments.length > 0 ? `
                        <div>
                            <h6 style="font-weight: 600; color: var(--tf-text); margin-bottom: 8px;">
                                Attachments <span class="tf-pill tf-pill-sky">${attachments.length}</span>
                            </h6>
                            <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 8px;">
                                ${attachments.map(attachment => {
                                    const rawName = typeof attachment === 'string' ? attachment.split('/').pop() : (attachment?.name || 'Attachment');
                                    const rawUrl = safeExcuseUrl(typeof attachment === 'string' ? attachment : attachment?.url);
                                    const safeName = escapeExcuseHtml(rawName);
                                    const safeHref = escapeExcuseHtml(rawUrl);
                                    const isImage = /\.(jpg|jpeg|png|gif|bmp|webp)$/i.test(rawName || '');
                                    return `
                                        <div class="attachment-item" style="display: flex; align-items: center; gap: 8px; padding: 8px 12px; background: var(--tf-surface-2); border: 1px solid var(--tf-border); border-radius: 10px; font-size: 0.8rem;">
                                            <div style="width: 32px; height: 32px; border-radius: 8px; background: ${isImage ? 'var(--tf-emerald-bg)' : 'var(--tf-brand-pill-bg)'}; color: ${isImage ? 'var(--tf-emerald)' : 'var(--tf-rose)'}; display: flex; align-items: center; justify-content: center; flex-shrink: 0;">
                                                <i class="bi ${isImage ? 'bi-image' : 'bi-paperclip'}" aria-hidden="true"></i>
                                            </div>
                                            <div style="flex: 1; min-width: 0;">
                                                <div style="font-weight: 600; color: var(--tf-text); white-space: nowrap; overflow: hidden; text-overflow: ellipsis;" title="${safeName}">${safeName}</div>
                                                <div style="font-size: 0.75rem; color: var(--tf-text-muted); margin-top: 1px;">${isImage ? 'Image File' : 'Document'}</div>
                                            </div>
                                            <div style="display: flex; gap: 4px;">
                                                ${isImage && rawUrl ? `
                                                    <button type="button" data-view-image-url="${safeHref}" data-view-image-name="${safeName}" class="tf-btn tf-btn-approve tf-btn-sm" title="View Image">
                                                        <i class="bi bi-eye-fill" aria-hidden="true"></i> View
                                                    </button>
                                                ` : ''}
                                                ${rawUrl ? `
                                                    <a href="${safeHref}" target="_blank" rel="noopener noreferrer" download class="tf-btn tf-btn-ghost tf-btn-sm" title="Download File">
                                                        <i class="bi bi-download" aria-hidden="true"></i> Get
                                                    </a>
                                                ` : ''}
                                            </div>
                                        </div>
                                    `;
                                }).join('')}
                            </div>
                        </div>
                    ` : ''}

                    <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(160px, 1fr)); gap: 16px;">
                        <div>
                            <h6 style="font-weight: 600; color: var(--tf-text); margin-bottom: 8px;">Status</h6>
                            <span class="status-badge ${statusClass}">
                                ${statusKey.charAt(0).toUpperCase() + statusKey.slice(1)}
                            </span>
                        </div>
                        <div>
                            <h6 style="font-weight: 600; color: var(--tf-text); margin-bottom: 8px;">Submitted</h6>
                            <div style="font-size: 0.88rem; color: var(--tf-text-secondary);">${escapeExcuseHtml(new Date(raw.created_at).toLocaleString())}</div>
                        </div>
                    </div>

                    ${raw.reviewed_at ? `
                        <div>
                            <h6 style="font-weight: 600; color: var(--tf-text); margin-bottom: 8px;">Review Information</h6>
                            <div style="padding: 12px; background: var(--tf-surface-2); border-radius: 10px; border: 1px solid var(--tf-border); color: var(--tf-text-soft);">
                                <div style="margin-bottom: 6px;"><strong>Reviewed by:</strong> ${escapeExcuseHtml(raw.reviewer?.name || 'Unknown')}</div>
                                <div style="margin-bottom: 6px;"><strong>Reviewed at:</strong> ${escapeExcuseHtml(new Date(raw.reviewed_at).toLocaleString())}</div>
                                ${raw.admin_notes ? `<div><strong>Notes:</strong> ${escapeExcuseHtml(raw.admin_notes)}</div>` : ''}
                            </div>
                        </div>
                    ` : ''}

                    <div>
                        <h6 style="font-weight: 600; color: var(--tf-text); margin-bottom: 8px;">Communication Thread</h6>
                        <div style="padding: 12px; background: var(--tf-surface-2); border-radius: 10px; border: 1px solid var(--tf-border); color: var(--tf-text-soft); max-height: 250px; overflow-y: auto;">
                            ${comments.length > 0 ? comments.map(comment => `
                                <div style="margin-bottom: 10px; padding: 8px 10px; background: var(--tf-surface); border: 1px solid var(--tf-border); border-radius: 8px;">
                                    <div style="display: flex; justify-content: space-between; font-size: 0.78rem; color: var(--tf-text-secondary);">
                                        <strong>${escapeExcuseHtml(comment.user?.name || 'User')}</strong>
                                        <span>${escapeExcuseHtml(new Date(comment.created_at).toLocaleString())}</span>
                                    </div>
                                    <div style="margin-top: 4px; font-size: 0.88rem; color: var(--tf-text);">${escapeExcuseHtml(comment.body || '')}</div>
                                </div>
                            `).join('') : '<div style="color: var(--tf-text-muted); font-size: 0.86rem;">No comments yet.</div>'}
                        </div>
                        <form action="${escapeExcuseHtml(teacherExcuseBaseUrl)}/${Number(raw.id)}/comment" method="POST" style="margin-top: 12px; display: flex; gap: 8px;">
                            <input type="hidden" name="_token" value="${escapeExcuseHtml(document.querySelector('meta[name="csrf-token"]')?.content || '')}">
                            <input type="text" name="body" class="tch-input" aria-label="Comment" style="flex: 1;" placeholder="Type a comment..." required>
                            <button type="submit" class="tch-btn tch-btn-primary">Send</button>
                        </form>
                    </div>
                </div>
            `;

            detailsEl.querySelectorAll('[data-view-image-url]').forEach((btn) => {
                btn.addEventListener('click', () => {
                    viewImage(btn.getAttribute('data-view-image-url'), btn.getAttribute('data-view-image-name'));
                });
            });

            bootstrap.Modal.getOrCreateInstance(document.getElementById('viewExcuseModal')).show();
        })
        .catch(() => {
            window.showToast?.('Unable to load excuse details. Please retry.', 'error');
        });
}

function approveExcuse(excuseId) {
    currentExcuseId = excuseId;
    document.getElementById('approveExcuseForm').action = `${teacherExcuseBaseUrl}/${excuseId}/approve`;
    bootstrap.Modal.getOrCreateInstance(document.getElementById('approveExcuseModal')).show();
}

function rejectExcuse(excuseId) {
    currentExcuseId = excuseId;
    document.getElementById('rejectExcuseForm').action = `${teacherExcuseBaseUrl}/${excuseId}/reject`;
    bootstrap.Modal.getOrCreateInstance(document.getElementById('rejectExcuseModal')).show();
}

function markRowApprovedUi(excuseId) {
    const row = document.querySelector(`[data-excuse-id="${excuseId}"]`);
    if (!row) return;
    const badge = row.querySelector('.status-badge');
    if (badge) {
        badge.textContent = 'Approved';
        badge.className = 'status-badge status-approved';
        badge.removeAttribute('style');
    }
    const actions = row.querySelector('.excuse-actions');
    if (actions) {
        actions.querySelectorAll('.action-approve, .action-reject').forEach((el) => el.remove());
    }
    const cb = row.querySelector('.excuse-row-checkbox');
    if (cb) {
        cb.checked = false;
        cb.disabled = true;
    }
}

// Bulk Selection Management
const selectAllCheckbox = document.getElementById('selectAllCheckbox');
const bulkActionBar = document.getElementById('bulkActionBar');
const selectedCountBadge = document.getElementById('selectedCountBadge');
const openBulkApproveModalBtn = document.getElementById('openBulkApproveModalBtn');
const openBulkRejectModalBtn = document.getElementById('openBulkRejectModalBtn');
const clearSelectionBtn = document.getElementById('clearSelectionBtn');
const bulkApproveCountText = document.getElementById('bulkApproveCountText');
const bulkRejectCountText = document.getElementById('bulkRejectCountText');
const bulkApproveForm = document.getElementById('bulkApproveForm');
const bulkRejectForm = document.getElementById('bulkRejectForm');

function getSelectedExcuseIds() {
    return Array.from(document.querySelectorAll('.excuse-row-checkbox:checked')).map(cb => parseInt(cb.value, 10));
}

function updateBulkActionBar() {
    const selected = getSelectedExcuseIds();
    const count = selected.length;
    if (count > 0) {
        if (selectedCountBadge) selectedCountBadge.textContent = `${count} selected`;
        if (bulkActionBar) bulkActionBar.classList.remove('d-none');
        if (bulkApproveCountText) bulkApproveCountText.textContent = count;
        if (bulkRejectCountText) bulkRejectCountText.textContent = count;
    } else {
        if (bulkActionBar) bulkActionBar.classList.add('d-none');
    }
}
window.updateBulkActionBar = updateBulkActionBar;

if (selectAllCheckbox) {
    selectAllCheckbox.addEventListener('change', function() {
        const isChecked = this.checked;
        document.querySelectorAll('.excuse-row-checkbox:not(:disabled)').forEach(cb => {
            cb.checked = isChecked;
        });
        updateBulkActionBar();
    });
}

document.querySelectorAll('.excuse-row-checkbox').forEach(cb => {
    cb.addEventListener('change', function() {
        const allEnabled = document.querySelectorAll('.excuse-row-checkbox:not(:disabled)');
        const checkedEnabled = document.querySelectorAll('.excuse-row-checkbox:not(:disabled):checked');
        if (selectAllCheckbox) {
            selectAllCheckbox.checked = allEnabled.length > 0 && allEnabled.length === checkedEnabled.length;
        }
        updateBulkActionBar();
    });
});

if (clearSelectionBtn) {
    clearSelectionBtn.addEventListener('click', function() {
        if (selectAllCheckbox) selectAllCheckbox.checked = false;
        document.querySelectorAll('.excuse-row-checkbox').forEach(cb => cb.checked = false);
        updateBulkActionBar();
    });
}

if (openBulkApproveModalBtn) {
    openBulkApproveModalBtn.addEventListener('click', function() {
        if (getSelectedExcuseIds().length === 0) return;
        bootstrap.Modal.getOrCreateInstance(document.getElementById('bulkApproveModal')).show();
    });
}

if (openBulkRejectModalBtn) {
    openBulkRejectModalBtn.addEventListener('click', function() {
        if (getSelectedExcuseIds().length === 0) return;
        bootstrap.Modal.getOrCreateInstance(document.getElementById('bulkRejectModal')).show();
    });
}

async function parseExcuseJson(response) {
    const data = await response.json().catch(() => ({}));
    if (!response.ok || !data.success) {
        throw new Error(data.message || `Request failed (HTTP ${response.status}).`);
    }
    return data;
}

// Bulk Approve Form Submission
if (bulkApproveForm) {
    bulkApproveForm.addEventListener('submit', async function(e) {
        e.preventDefault();
        const ids = getSelectedExcuseIds();
        if (ids.length === 0) return;
        const submitBtn = this.querySelector('button[type="submit"]');
        if (submitBtn?.disabled) return;
        if (submitBtn) submitBtn.disabled = true;

        try {
            const formData = new FormData(this);
            ids.forEach(id => formData.append('ids[]', id));

            const res = await fetch('{{ route('teacher.excuse.bulk.approve') }}', {
                method: 'POST',
                body: formData,
                headers: {
                    'Accept': 'application/json',
                    'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content || ''
                }
            });
            const data = await parseExcuseJson(res);
            bootstrap.Modal.getOrCreateInstance(document.getElementById('bulkApproveModal')).hide();
            ids.forEach(markRowApprovedUi);
            updateBulkActionBar();
            window.showToast?.(data.message || 'Selected excuses approved.', 'success');
        } catch (err) {
            window.showToast?.(err.message || 'Failed to execute bulk approval.', 'error');
        } finally {
            if (submitBtn) submitBtn.disabled = false;
        }
    });
}

// Bulk Reject Form Submission
if (bulkRejectForm) {
    bulkRejectForm.addEventListener('submit', async function(e) {
        e.preventDefault();
        const ids = getSelectedExcuseIds();
        if (ids.length === 0) return;
        const submitBtn = this.querySelector('button[type="submit"]');
        if (submitBtn?.disabled) return;
        if (submitBtn) submitBtn.disabled = true;

        try {
            const formData = new FormData(this);
            ids.forEach(id => formData.append('ids[]', id));

            const res = await fetch('{{ route('teacher.excuse.bulk.reject') }}', {
                method: 'POST',
                body: formData,
                headers: {
                    'Accept': 'application/json',
                    'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content || ''
                }
            });
            await parseExcuseJson(res);
            bootstrap.Modal.getOrCreateInstance(document.getElementById('bulkRejectModal')).hide();
            location.reload();
        } catch (err) {
            window.showToast?.(err.message || 'Could not decline the selected excuses.', 'error');
        } finally {
            if (submitBtn) submitBtn.disabled = false;
        }
    });
}

// Handle single approve form submission
document.getElementById('approveExcuseForm')?.addEventListener('submit', async function(e) {
    e.preventDefault();
    const submitBtn = this.querySelector('button[type="submit"]');
    if (submitBtn?.disabled) return;
    if (submitBtn) submitBtn.disabled = true;

    try {
        const formData = new FormData(this);
        const res = await fetch(this.action, {
            method: 'POST',
            body: formData,
            headers: {
                'Accept': 'application/json',
                'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content || ''
            }
        });
        const data = await parseExcuseJson(res);
        bootstrap.Modal.getOrCreateInstance(document.getElementById('approveExcuseModal')).hide();
        markRowApprovedUi(currentExcuseId);
        updateBulkActionBar();
        window.showToast?.(data.message || 'Excuse approved.', 'success');
    } catch (error) {
        window.showToast?.(error.message || 'An error occurred while approving the excuse.', 'error');
    } finally {
        if (submitBtn) submitBtn.disabled = false;
    }
});

// Handle single reject form submission
document.getElementById('rejectExcuseForm')?.addEventListener('submit', async function(e) {
    e.preventDefault();
    const submitBtn = this.querySelector('button[type="submit"]');
    if (submitBtn?.disabled) return;
    if (submitBtn) submitBtn.disabled = true;

    try {
        const formData = new FormData(this);
        const res = await fetch(this.action, {
            method: 'POST',
            body: formData,
            headers: {
                'Accept': 'application/json',
                'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content || ''
            }
        });
        await parseExcuseJson(res);
        bootstrap.Modal.getOrCreateInstance(document.getElementById('rejectExcuseModal')).hide();
        location.reload();
    } catch (error) {
        window.showToast?.(error.message || 'Could not decline the excuse.', 'error');
    } finally {
        if (submitBtn) submitBtn.disabled = false;
    }
});
</script>
