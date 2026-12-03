@extends('layouts.app')
@section('page-title', 'Excuse Letter Details')

@section('content')
@php
    $status = strtolower((string) $excuseSubmission->status);
    $pillCls = $status === 'approved' ? 'pf-pill-emerald' : ($status === 'rejected' ? 'pf-pill-rose' : 'pf-pill-amber');
    $statusLabel = $status === 'rejected' ? 'Declined' : ucfirst($status);
@endphp

<div class="pf-stack">
    <div>
        <x-back-link :href="route('parent.excuses')" label="Back to Excuse Requests" variant="plain" class="d-none d-md-inline-flex" />
    </div>

    <div class="pf-thread-grid">
        {{-- Left: Submission Info --}}
        <section class="pf-card">
            <div class="pf-card-head">
                <h2 class="pf-card-title">Submission Info</h2>
                <span class="pf-pill {{ $pillCls }}">{{ $statusLabel }}</span>
            </div>

            <div class="pf-list-divide">
                <div class="pf-list-row">
                    <span class="pf-card-sub">Student</span>
                    <strong style="font-size:12.5px;">{{ $excuseSubmission->user->name }}</strong>
                </div>
                <div class="pf-list-row">
                    <span class="pf-card-sub">Subject</span>
                    <span style="font-size:12.5px;text-align:right;font-weight:500;">{{ $excuseSubmission->attendance?->subject?->name ?? $excuseSubmission->attendance?->subject_code ?? 'Unavailable' }}</span>
                </div>
                <div class="pf-list-row">
                    <span class="pf-card-sub">Date of Absence</span>
                    <span class="pf-mono" style="font-size:12px;">{{ $excuseSubmission->attendance?->date ? \Carbon\Carbon::parse($excuseSubmission->attendance->date)->format('l, M d, Y') : 'Unavailable' }}</span>
                </div>
            </div>

            <div style="margin-top:14px;padding-top:12px;border-top:1px solid var(--pf-border);">
                <div class="pf-label">Reason Provided</div>
                <div style="padding:11px 12px;border-radius:10px;background:var(--pf-surface-2);border:1px solid var(--pf-border);font-size:12.5px;color:var(--pf-text-soft);line-height:1.55;">
                    {{ $excuseSubmission->reason }}
                </div>
            </div>

            @if(!empty($excuseSubmission->attachments) && count($excuseSubmission->attachments) > 0)
                <div style="margin-top:14px;">
                    <div class="pf-label">Attached Document</div>
                    <a href="{{ route('excuse-attachments.show', [$excuseSubmission->id, 0]) }}" target="_blank" rel="noopener noreferrer" class="pf-btn pf-btn-primary is-sm">
                        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m21.44 11.05-9.19 9.19a6 6 0 0 1-8.49-8.49l8.57-8.57A4 4 0 1 1 18 8.84l-8.59 8.57a2 2 0 0 1-2.83-2.83l8.49-8.48"/></svg>
                        <span>View Document</span>
                    </a>
                </div>
            @endif
        </section>

        {{-- Right: Communication Thread --}}
        <section class="pf-card">
            <div class="pf-card-head">
                <h2 class="pf-card-title">Communication Thread</h2>
                <span class="pf-card-sub">{{ $excuseSubmission->comments->count() }} {{ \Illuminate\Support\Str::plural('message', $excuseSubmission->comments->count()) }}</span>
            </div>

            <div class="pf-chat-list">
                @forelse($excuseSubmission->comments as $comment)
                    @php
                        $isMine = (int) $comment->user_id === (int) Auth::id();
                        $cParts = preg_split('/\s+/', trim((string) ($comment->user->name ?? 'U'))) ?: [];
                        $cInit = mb_strtoupper(mb_substr($cParts[0] ?? 'U', 0, 1)) . mb_strtoupper(mb_substr($cParts[count($cParts) - 1] ?? '', 0, 1));
                    @endphp
                    <div class="pf-chat-msg {{ $isMine ? 'is-mine' : '' }}">
                        <span class="pf-avatar" style="width:30px;height:30px;font-size:10px;">
                            @if(!empty($comment->user->profile_image))
                                <img src="{{ str_starts_with($comment->user->profile_image, 'http') ? $comment->user->profile_image : public_storage_url($comment->user->profile_image) }}" alt="{{ $comment->user->name }}">
                            @else
                                {{ trim($cInit) ?: 'US' }}
                            @endif
                        </span>
                        <div class="pf-chat-bubble">
                            <div style="display:flex;justify-content:space-between;align-items:baseline;gap:10px;margin-bottom:4px;">
                                <strong style="font-size:12px;color:var(--pf-text);">{{ $comment->user->name }}</strong>
                                <span style="font-size:10.5px;color:var(--pf-text-muted);">{{ $comment->created_at->diffForHumans() }}</span>
                            </div>
                            <div style="font-size:12.5px;color:var(--pf-text-soft);line-height:1.45;">{{ $comment->body }}</div>
                        </div>
                    </div>
                @empty
                    <div class="pf-empty" style="padding:26px 12px;">
                        <p class="pf-empty-title" style="font-size:13px;">No comments yet</p>
                        <p class="pf-empty-text">Use this thread to communicate directly with the teacher about this excuse submission.</p>
                    </div>
                @endforelse
            </div>

            <form action="{{ route('parent.excuse.comment', $excuseSubmission->id) }}" method="POST" style="margin-top:14px;padding-top:12px;border-top:1px solid var(--pf-border);display:flex;gap:8px;">
                @csrf
                <input type="text" name="body" aria-label="Message to the teacher" class="pf-input" placeholder="Type a message to the instructor..." required>
                <button type="submit" class="pf-btn pf-btn-primary">Send</button>
            </form>
        </section>
    </div>
</div>
@endsection
