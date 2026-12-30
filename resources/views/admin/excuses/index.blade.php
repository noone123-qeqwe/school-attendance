@extends('layouts.app')
@section('page-title', 'Excuse reviews')

@section('content')
@php
    $canMutate = auth()->user()->canMutateAsAdmin();
@endphp
<div>
    <div class="admin-page-heading">
        <div>
            <h1 data-same-title class="saas-heading saas-heading-lg">Excuse reviews</h1>
            <p class="saas-text-muted" style="margin:0;">
                {{ $canMutate ? 'Approve or decline the excuses students sent.' : 'Read-only overview of student excuse submissions' }}
            </p>
        </div>
    </div>

    <x-card title="Requests" icon="bi bi-file-earmark-check-fill">
        <x-slot name="headerActions">
            <form method="GET" class="d-flex gap-2 align-items-center m-0">
                <select name="status" class="saas-input saas-select" aria-label="Status" onchange="this.form.requestSubmit()">
                    <option value="">All statuses</option>
                    <option value="pending"  {{ request('status')=='pending'  ? 'selected' : '' }}>Pending</option>
                    <option value="approved" {{ request('status')=='approved' ? 'selected' : '' }}>Approved</option>
                    <option value="rejected" {{ request('status')=='rejected' ? 'selected' : '' }}>Declined</option>
                </select>
            </form>
        </x-slot>

        @if($canMutate)
        <!-- Bulk Actions Form (no nested forms inside!) -->
        <form method="POST" id="bulkForm">
            @csrf
        </form>
        @if($excuses->contains('status', 'pending'))
        <div class="ac-bulk">
            <button type="button" onclick="submitBulk('{{ route('admin.excuses.bulk.approve') }}', this)" data-bulk-action disabled class="ac-act is-emerald">
                <i class="bi bi-check2-all" aria-hidden="true"></i> Approve selected
            </button>
            <button type="button" onclick="submitBulk('{{ route('admin.excuses.bulk.reject') }}', this)" data-bulk-action disabled class="ac-act is-danger">
                <i class="bi bi-x-lg" aria-hidden="true"></i> Decline selected
            </button>
            <label>
                <input type="checkbox" id="selectAll" onchange="toggleAll(this)" style="accent-color:var(--gold);"> Select all
            </label>
        </div>
        @endif
        @endif

        <div class="ac-flush">
            <table class="adm-table ac-table">
                <thead>
                    <tr>
                        @if($canMutate)
                        <th style="width:40px;"><span class="visually-hidden">Select</span></th>
                        @endif
                        <th>Student</th>
                        <th>Subject</th>
                        <th>Date</th>
                        <th>Reason</th>
                        <th>Status</th>
                        @if($canMutate)
                        <th class="is-actions">Actions</th>
                        @endif
                    </tr>
                </thead>
                <tbody>
                    @forelse($excuses as $excuse)
                    @php $compact = $excuse->status !== 'pending' || !$canMutate; @endphp
                    <tr @class(['row-compact' => $compact])>
                        @if($canMutate)
                        <td class="row-skip">
                            @if($excuse->status === 'pending')
                            <label class="tick-area"><input type="checkbox" name="ids[]" value="{{ $excuse->id }}" aria-label="Select the request of {{ $excuse->user?->name }}" form="bulkForm" class="excuse-cb" style="accent-color:var(--gold);"></label>
                            @endif
                        </td>
                        @endif
                        <td class="ac-lead">
                            <div class="ac-person">
                                <div>
                                    <div class="ac-title">{{ $excuse->user?->name ?? '—' }}</div>
                                    <div class="ac-sub ac-code row-more">{{ $excuse->user?->student_number ?? '' }}</div>
                                    @if($compact)
                                    <div class="ac-sub row-brief">{{ $excuse->attendance?->subject_code ?? '—' }}@if($excuse->attendance?->date) · {{ \Carbon\Carbon::parse($excuse->attendance->date)->format('M j') }}@endif · <span class="{{ $excuse->status === 'pending' ? 'is-amber' : ($excuse->status === 'approved' ? 'is-ok' : 'is-danger') }}">{{ $excuse->status === 'rejected' ? 'Declined' : ucfirst($excuse->status) }}</span></div>
                                    @endif
                                </div>
                                @if($compact)
                                <button type="button" class="row-toggle" data-row-toggle aria-expanded="false" aria-label="Details for {{ $excuse->user?->name }}"><i class="bi bi-chevron-down" aria-hidden="true"></i></button>
                                @endif
                            </div>
                        </td>
                        <td data-label="Subject">
                            {{ $excuse->attendance?->subject?->name ?? $excuse->attendance?->subject_code ?? '—' }}
                        </td>
                        <td data-label="Date">
                            {{ $excuse->attendance?->date ? \Carbon\Carbon::parse($excuse->attendance->date)->format('M d, Y') : '—' }}
                        </td>
                        <td data-label="Reason" class="ac-reason">
                            <div class="ac-clip" title="{{ $excuse->reason }}">
                                {{ $excuse->reason }}
                            </div>
                        </td>
                        <td data-label="Status">
                            @if($excuse->status === 'pending')
                                <span class="saas-badge saas-badge-warning">Pending</span>
                            @elseif($excuse->status === 'approved')
                                <span class="saas-badge saas-badge-success">Approved</span>
                            @else
                                <span class="saas-badge saas-badge-danger">Declined</span>
                            @endif
                        </td>
                        @if($canMutate)
                        <td class="ac-last">
                            @if($excuse->status === 'pending')
                            <div class="ac-actions">
                                <form method="POST" action="{{ route('admin.excuse.approve', $excuse) }}">
                                    @csrf
                                    <button type="submit" class="ac-act is-emerald" title="Approve Excuse">
                                        Approve
                                    </button>
                                </form>
                                <form method="POST" action="{{ route('admin.excuse.reject', $excuse) }}">
                                    @csrf
                                    <button type="submit" class="ac-act is-danger" title="Decline Excuse">
                                        Decline
                                    </button>
                                </form>
                            </div>
                            @else
                                <div class="ac-actions"><span class="ac-none">Reviewed</span></div>
                            @endif
                        </td>
                        @endif
                    </tr>
                    @empty
                    <tr>
                        <td colspan="{{ $canMutate ? 7 : 5 }}" class="p-0 border-0">
                            <x-empty-state 
                                icon="file-earmark-check"
                                title="No excuses to show"
                                message="There are currently no excuse letters matching your selected filter."
                            />
                        </td>
                    </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        @if(method_exists($excuses, 'hasPages') && $excuses->hasPages())
        <div class="ac-foot">
            <span>{{ $excuses->total() }} requests</span>
            {{ $excuses->links('pagination::bootstrap-5') }}
        </div>
        @endif
    </x-card>
</div>

@if($canMutate)
<script @cspNonce>
function syncBulk() {
    const none = !document.querySelector('.excuse-cb:checked');
    document.querySelectorAll('[data-bulk-action]').forEach(button => { button.disabled = none; });
}
function toggleAll(cb) {
    document.querySelectorAll('.excuse-cb').forEach(el => el.checked = cb.checked);
    syncBulk();
}
document.addEventListener('change', event => { if (event.target.matches('.excuse-cb')) syncBulk(); });
// The browser may bring the ticks back when returning to this page.
window.addEventListener('pageshow', syncBulk);
function submitBulk(url, button) {
    const checked = document.querySelectorAll('.excuse-cb:checked');
    if (checked.length === 0) { window.showAfToast?.('Select at least one pending excuse.', 'warning'); return; }
    const form = document.getElementById('bulkForm');
    form.action = url;
    if (window.Motion.busy(button)) form.submit();
}
</script>
@endif
@endsection
