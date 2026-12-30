@extends('layouts.app')
@section('page-title', 'Correction requests')

@section('content')
@php
    $canMutate = auth()->user()->canMutateAsAdmin();
@endphp
<div>
    <div class="admin-page-heading">
        <div>
            <h1 data-same-title class="saas-heading saas-heading-lg">Correction requests</h1>
            <p class="saas-text-muted" style="margin:0;">
                {{ $canMutate ? 'Approve or decline requests to change an attendance record.' : 'Read-only overview of student attendance correction requests' }}
            </p>
        </div>
    </div>

    <x-card title="Requests" icon="bi bi-pencil-square">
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
        @if($corrections->contains('status', 'pending'))
        <div class="ac-bulk">
            <button type="button" onclick="submitBulk('{{ route('admin.corrections.bulk.approve') }}', this)" data-bulk-action disabled class="ac-act is-emerald">
                <i class="bi bi-check2-all" aria-hidden="true"></i> Approve selected
            </button>
            <button type="button" onclick="submitBulk('{{ route('admin.corrections.bulk.reject') }}', this)" data-bulk-action disabled class="ac-act is-danger">
                <i class="bi bi-x-lg" aria-hidden="true"></i> Decline selected
            </button>
            <label>
                <input type="checkbox" id="selectAll" onchange="toggleAll(this)" style="accent-color:var(--gold);"> Select all
            </label>
        </div>
        @endif
        @endif

        <div class="ac-flush">
            <table class="adm-table ac-table is-review">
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
                    @forelse($corrections as $correction)
                    @php $compact = $correction->status !== 'pending' || !$canMutate; @endphp
                    <tr @class(['row-compact' => $compact])>
                        @if($canMutate)
                        <td class="row-skip">
                            @if($correction->status === 'pending')
                            <label class="tick-area"><input type="checkbox" name="ids[]" value="{{ $correction->id }}" aria-label="Select the request of {{ $correction->user?->name }}" form="bulkForm" class="correction-cb" style="accent-color:var(--gold);"></label>
                            @endif
                        </td>
                        @endif
                        <td class="ac-lead">
                            <div class="ac-person">
                                <div>
                                    <div class="ac-title">{{ $correction->user?->name ?? '—' }}</div>
                                    <div class="ac-sub ac-code row-more">{{ $correction->user?->student_number ?? '' }}</div>
                                    @if($compact)
                                    <div class="ac-sub row-brief">{{ $correction->attendance?->subject_code ?? '—' }}@if($correction->attendance?->date) · {{ \Carbon\Carbon::parse($correction->attendance->date)->format('M j') }}@endif · <span class="{{ $correction->status === 'pending' ? 'is-amber' : ($correction->status === 'approved' ? 'is-ok' : 'is-danger') }}">{{ $correction->status === 'rejected' ? 'Declined' : ucfirst($correction->status) }}</span></div>
                                    @endif
                                </div>
                                @if($compact)
                                <button type="button" class="row-toggle" data-row-toggle aria-expanded="false" aria-label="Details for {{ $correction->user?->name }}"><i class="bi bi-chevron-down" aria-hidden="true"></i></button>
                                @endif
                            </div>
                        </td>
                        <td data-label="Subject">
                            {{ $correction->attendance?->subject?->name ?? $correction->attendance?->subject_code ?? '—' }}
                        </td>
                        <td data-label="Date" class="ac-date">
                            {{ $correction->attendance?->date ? \Carbon\Carbon::parse($correction->attendance->date)->format('M d, Y') : '—' }}
                        </td>
                        <td data-label="Reason" class="ac-reason">
                            <span class="ac-clip">{{ $correction->reason ?: '—' }}</span>
                        </td>
                        <td data-label="Status">
                            @if($correction->status === 'pending')
                                <span class="saas-badge saas-badge-warning">Pending</span>
                            @elseif($correction->status === 'approved')
                                <span class="saas-badge saas-badge-success">Approved</span>
                            @else
                                <span class="saas-badge saas-badge-danger">Declined</span>
                            @endif
                        </td>
                        @if($canMutate)
                        <td class="ac-last">
                            @if($correction->status === 'pending')
                            <div class="ac-actions">
                                <form method="POST" action="{{ route('admin.corrections.approve', $correction) }}">
                                    @csrf
                                    <button type="submit" class="ac-act is-emerald" title="Approve Correction">
                                        Approve
                                    </button>
                                </form>
                                <form method="POST" action="{{ route('admin.corrections.reject', $correction) }}">
                                    @csrf
                                    <button type="submit" class="ac-act is-danger" title="Decline Correction">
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
                                icon="pencil-square"
                                title="No requests to show"
                                message="There are currently no attendance correction requests matching your filter."
                            />
                        </td>
                    </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        @if(method_exists($corrections, 'hasPages') && $corrections->hasPages())
        <div class="ac-foot">
            <span>{{ $corrections->total() }} requests</span>
            {{ $corrections->links('pagination::bootstrap-5') }}
        </div>
        @endif
    </x-card>
</div>

@if($canMutate)
<script @cspNonce>
function syncBulk() {
    const none = !document.querySelector('.correction-cb:checked');
    document.querySelectorAll('[data-bulk-action]').forEach(button => { button.disabled = none; });
}
function toggleAll(cb) {
    document.querySelectorAll('.correction-cb').forEach(el => el.checked = cb.checked);
    syncBulk();
}
document.addEventListener('change', event => { if (event.target.matches('.correction-cb')) syncBulk(); });
function submitBulk(url, button) {
    const checked = document.querySelectorAll('.correction-cb:checked');
    if (checked.length === 0) { window.showAfToast?.('Select at least one pending correction.', 'warning'); return; }
    const form = document.getElementById('bulkForm');
    form.action = url;
    if (window.Motion.busy(button)) form.submit();
}
</script>
@endif
@endsection
