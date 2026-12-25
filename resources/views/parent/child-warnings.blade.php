@extends('layouts.app')
@section('page-title', 'Warnings & Notices')

@section('content')
@php
    $nameParts = preg_split('/\s+/', trim((string) $child->name)) ?: [];
    $cInitials = mb_strtoupper(mb_substr($nameParts[0] ?? 'S', 0, 1))
        . (count($nameParts) > 1 ? mb_strtoupper(mb_substr($nameParts[count($nameParts) - 1], 0, 1)) : mb_strtoupper(mb_substr($nameParts[0] ?? 'T', 1, 1)));
@endphp

<div class="pf-stack">
    <div>
        <x-back-link :href="route('parent.calendar', ['child_id' => $child->id])" label="Back to Calendar & Records" variant="plain" class="d-none d-md-inline-flex" />
    </div>

    <section class="pf-child-hero">
        <div class="pf-child-hero-main">
            <div class="pf-child-avatar-sq">{{ trim($cInitials) ?: 'ST' }}</div>
            <div class="pf-child-hero-copy">
                <div class="pf-child-hero-name-row">
                    <h2 class="pf-child-hero-name">{{ $child->name }}</h2>
                    @if($child->student_number)
                        <span class="pf-id-chip">{{ $child->student_number }}</span>
                    @endif
                </div>
                <div class="pf-child-hero-meta" style="margin-top:2px;">Official attendance warnings &amp; notices ({{ $warnings->count() }} total)</div>
            </div>
        </div>
        <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
            @if(isset($children) && $children->count() > 1)
                <button type="button" class="pf-btn pf-btn-ghost is-sm d-md-none" data-open-child-picker>Switch Child</button>
            @endif
            <a href="{{ route('parent.excuses.create_general', ['child_id' => $child->id]) }}" class="pf-btn pf-btn-primary is-sm d-md-none">Submit Excuse</a>
        </div>
    </section>

    <section class="pf-card">
        <div class="pf-card-head">
            <h3 class="pf-card-title">All Warnings &amp; Advisories</h3>
            <span class="pf-card-sub">{{ $warnings->count() }} {{ \Illuminate\Support\Str::plural('notice', $warnings->count()) }}</span>
        </div>

        @if($warnings->isNotEmpty())
            <div class="pf-stack" style="gap:10px;">
                @foreach($warnings as $warning)
                    <article class="pf-warning-box {{ $warning->type === 'warning_consecutive_3' ? 'is-severe' : '' }}">
                        <div class="pf-warning-top">
                            <span class="pf-warning-sev">
                                @if($warning->type === 'warning_consecutive_3')
                                    OSAS Required
                                @elseif($warning->type === 'warning')
                                    Warning
                                @else
                                    Advisory
                                @endif
                            </span>
                            <span class="pf-card-sub">{{ $warning->created_at->format('M d, Y · g:i A') }}</span>
                        </div>
                        <div class="pf-warning-subj">{{ $warning->subject->name ?? $warning->subject_code }}</div>
                        <p class="pf-warning-msg"><strong>Sent to {{ $child->name }}:</strong> {{ $warning->message }}</p>
                        @if($warning->sender)
                            <div class="pf-card-sub" style="margin-top:4px;">Issued by {{ $warning->sender->name }}</div>
                        @endif
                    </article>
                @endforeach
            </div>
        @else
            <div class="pf-standing-good">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M20 13c0 5-3.5 7.5-7.66 8.95a1 1 0 0 1-.67-.01C7.5 20.5 4 18 4 13V6a1 1 0 0 1 1-1c2 0 4.5-1.2 6.24-2.72a1.17 1.17 0 0 1 1.52 0C14.51 3.81 17 5 19 5a1 1 0 0 1 1 1z"/><path d="m9 12 2 2 4-4"/></svg>
                <div>
                    <div class="pf-standing-good-title">No warnings on record</div>
                    <div class="pf-standing-good-text">{{ $child->name }} has no active attendance warnings.</div>
                </div>
            </div>
        @endif
    </section>
</div>
@endsection
