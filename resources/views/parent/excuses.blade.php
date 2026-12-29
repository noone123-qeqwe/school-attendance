@extends('layouts.app')
@section('page-title', 'Excuse Requests')

@section('content')
@php
    $activeStatus = (string) request('status', '');
    $activeChild = (string) request('child_id', '');
    $counts = $statusCounts ?? ['all' => $excuses->total(), 'pending' => null, 'approved' => null, 'rejected' => null];
@endphp

<div class="pf-stack">
    <div class="pf-filter-row">
        <div class="pf-filter-pills is-fit" role="group" aria-label="Filter excuse requests by status">
            @foreach(['' => ['All', $counts['all'] ?? null], 'pending' => ['Pending', $counts['pending'] ?? null], 'approved' => ['Approved', $counts['approved'] ?? null], 'rejected' => ['Declined', $counts['rejected'] ?? null]] as $val => [$lbl, $cnt])
                @php
                    $params = array_filter([
                        'status' => $val ?: null,
                        'child_id' => $activeChild ?: null,
                    ]);
                @endphp
                <a href="{{ route('parent.excuses', $params) }}"
                   class="pf-filter-pill {{ $activeStatus === $val ? 'active' : '' }}">
                    <span>{{ $lbl }}</span>
                    @if($cnt !== null)
                        <span class="pf-pill-count">{{ $cnt }}</span>
                    @endif
                </a>
            @endforeach
        </div>

        @if($children->count() > 1)
            <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
                <form method="GET" action="{{ route('parent.excuses') }}" style="display:inline-flex;align-items:center;gap:6px;">
                    @if($activeStatus)
                        <input type="hidden" name="status" value="{{ $activeStatus }}">
                    @endif
                    <select name="child_id" class="pf-select pf-filter-select" data-auto-submit aria-label="Filter by student">
                        <option value="">All Children</option>
                        @foreach($children as $childOpt)
                            <option value="{{ $childOpt->id }}" @selected((string) $childOpt->id === $activeChild)>{{ $childOpt->name }}</option>
                        @endforeach
                    </select>
                </form>
            </div>
        @endif
    </div>

    @if($excuses->count() > 0)
        <div class="pf-card is-flush pf-row-list">
            @foreach($excuses as $excuse)
                @php
                    $status = strtolower((string) $excuse->status);
                    $pillCls = $status === 'approved' ? 'pf-pill-emerald' : ($status === 'rejected' ? 'pf-pill-rose' : 'pf-pill-amber');
                    $statusLabel = $status === 'rejected' ? 'Declined' : ucfirst($status);
                    $subjectCode = $excuse->attendance->subject->code ?? $excuse->attendance->subject_code ?? 'CLASS';
                    $subjectName = $excuse->attendance->subject->name ?? $excuse->attendance->subject_code ?? 'Subject';
                    $dateStr = $excuse->attendance?->date ? \Carbon\Carbon::parse($excuse->attendance->date)->format('M d, Y') : $excuse->created_at->format('M d, Y');
                @endphp
                <a href="{{ route('parent.excuse.show', $excuse->id) }}" class="pf-excuse-row">
                    <span class="pf-excuse-copy">
                        <strong>{{ $subjectName }}</strong>
                        <small>{{ $excuse->user->name ?? 'Student' }} · {{ $subjectCode }} · {{ $dateStr }}</small>
                    </span>
                    <span class="pf-excuse-reason">
                        {{ \Illuminate\Support\Str::limit($excuse->reason, 160) }}
                        <small>Sent {{ $excuse->created_at->diffForHumans() }}@if(!empty($excuse->attachments) && count($excuse->attachments) > 0) · <i class="bi bi-paperclip" aria-hidden="true"></i> <span>File attached</span>@endif</small>
                    </span>
                    <span class="pf-pill {{ $pillCls }}">{{ $statusLabel }}</span>
                    <i class="bi bi-chevron-right" aria-hidden="true"></i>
                </a>
            @endforeach
        </div>

        @if($excuses->hasPages())
            <div class="pf-pagination">{{ $excuses->links() }}</div>
        @endif
    @else
        <section class="pf-card">
            <div class="pf-empty">
                <div class="pf-empty-icon">
                    <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M15 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V7Z"/><path d="M14 2v4a2 2 0 0 0 2 2h4"/><path d="M10 9H8"/><path d="M16 13H8"/><path d="M16 17H8"/></svg>
                </div>
                <h2 class="pf-empty-title">No excuse letters found</h2>
                <p class="pf-empty-text">There are no excuse submissions matching this filter yet. Submit a new excuse letter whenever your child misses class.</p>
                <a href="{{ route('parent.excuses.create_general') }}" class="pf-btn pf-btn-primary" style="margin-top:6px;">Submit Excuse Letter</a>
            </div>
        </section>
    @endif
</div>
@endsection
