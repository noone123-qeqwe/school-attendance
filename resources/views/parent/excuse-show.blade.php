@extends('layouts.app')
@section('page-title', 'Excuse Letter Details')

@section('content')
@php
    $status = strtolower((string) $excuseSubmission->status);
    $pillCls = $status === 'approved' ? 'pf-pill-emerald' : ($status === 'rejected' ? 'pf-pill-rose' : 'pf-pill-amber');
    $statusLabel = $status === 'rejected' ? 'Declined' : ucfirst($status);
@endphp

<div class="pf-stack">
    <div class="d-none d-md-block">
        <x-back-link :href="route('parent.excuses')" label="Back to Excuse Requests" variant="plain" class="d-none d-md-inline-flex" />
    </div>

    @if($errors->any())
        <div class="pf-warning-box is-severe" role="alert">
            <span class="pf-warning-sev">Please fix the following</span>
            <ul style="margin:4px 0 0;padding-left:18px;font-size:0.75rem;color:var(--pf-text);">
                @foreach($errors->all() as $error)
                    <li>{{ $error }}</li>
                @endforeach
            </ul>
        </div>
    @endif

    <div class="pf-thread-grid">
        {{-- Left: Submission Info --}}
        <section class="pf-card">
            <div class="pf-card-head">
                <h2 class="pf-card-title">Submission Info</h2>
                <span class="pf-pill {{ $pillCls }}">{{ $statusLabel }}</span>
            </div>

            <div class="pf-lifecycle" aria-label="Excuse request progress">
                <div class="pf-lifecycle-step is-done">
                    <span class="pf-lifecycle-dot" aria-hidden="true"></span>
                    <span>Submitted</span>
                </div>
                <div class="pf-lifecycle-step {{ $status === 'pending' ? 'is-current' : 'is-done' }}">
                    <span class="pf-lifecycle-dot" aria-hidden="true"></span>
                    <span>Review</span>
                </div>
                <div class="pf-lifecycle-step {{ $status === 'approved' ? 'is-done' : ($status === 'rejected' ? 'is-rejected' : '') }}">
                    <span class="pf-lifecycle-dot" aria-hidden="true"></span>
                    <span>{{ $status === 'approved' ? 'Approved' : ($status === 'rejected' ? 'Declined' : 'Decision') }}</span>
                </div>
            </div>

            <div class="pf-list-divide">
                <div class="pf-list-row">
                    <span class="pf-card-sub">Student</span>
                    <strong style="font-size:0.78125rem;">{{ $excuseSubmission->user?->name ?? 'Student' }}</strong>
                </div>
                <div class="pf-list-row">
                    <span class="pf-card-sub">Subject</span>
                    <span style="font-size:0.78125rem;text-align:right;font-weight:500;">{{ $excuseSubmission->attendance?->subject?->name ?? $excuseSubmission->attendance?->subject_code ?? 'Unavailable' }}</span>
                </div>
                <div class="pf-list-row">
                    <span class="pf-card-sub">Date of Absence</span>
                    <span class="pf-mono" style="font-size:0.75rem;">{{ $excuseSubmission->attendance?->date ? \Carbon\Carbon::parse($excuseSubmission->attendance->date)->format('l, M d, Y') : 'Unavailable' }}</span>
                </div>
                @if($excuseSubmission->reviewer || $excuseSubmission->reviewed_at)
                    <div class="pf-list-row">
                        <span class="pf-card-sub">Reviewed By</span>
                        <span style="font-size:0.75rem;text-align:right;font-weight:500;">
                            {{ $excuseSubmission->reviewer?->name ?? 'Instructor' }}
                            @if($excuseSubmission->reviewed_at)
                                · <span class="pf-card-sub">{{ $excuseSubmission->reviewed_at->format('M d, Y') }}</span>
                            @endif
                        </span>
                    </div>
                @endif
            </div>

            <div style="margin-top:14px;padding-top:12px;border-top:1px solid var(--pf-border);">
                <div class="pf-label">Reason Provided</div>
                <div style="padding:11px 12px;border-radius:10px;background:var(--pf-surface-2);border:1px solid var(--pf-border);font-size:0.78125rem;color:var(--pf-text-soft);line-height:1.55;white-space:pre-line;">{{ $excuseSubmission->description ?: $excuseSubmission->reason }}</div>
            </div>

            @if(filled($excuseSubmission->admin_notes))
                <div style="margin-top:12px;">
                    <div class="pf-label">Instructor / Review Note</div>
                    <div class="pf-note-box" style="white-space:pre-line;">{{ $excuseSubmission->admin_notes }}</div>
                </div>
            @endif

            @if(!empty($excuseSubmission->attachments) && count($excuseSubmission->attachments) > 0)
                <div style="margin-top:14px;">
                    <div class="pf-label">{{ count($excuseSubmission->attachments) === 1 ? 'Attached Document' : 'Attached Documents (' . count($excuseSubmission->attachments) . ')' }}</div>
                    <div style="display:flex;flex-wrap:wrap;gap:8px;">
                        @foreach($excuseSubmission->attachments as $attIndex => $attPath)
                            <a href="{{ route('excuse-attachments.show', [$excuseSubmission->id, $attIndex]) }}" target="_blank" rel="noopener noreferrer" class="pf-btn pf-btn-primary is-sm">
                                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m21.44 11.05-9.19 9.19a6 6 0 0 1-8.49-8.49l8.57-8.57A4 4 0 1 1 18 8.84l-8.59 8.57a2 2 0 0 1-2.83-2.83l8.49-8.48"/></svg>
                                <span>View Document{{ count($excuseSubmission->attachments) > 1 ? ' #' . ($attIndex + 1) : '' }}</span>
                            </a>
                        @endforeach
                    </div>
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
                        $commentAuthor = $comment->user?->name ?? 'Account User';
                        $isMine = (int) $comment->user_id === (int) Auth::id();
                        $cParts = preg_split('/\s+/', trim((string) $commentAuthor)) ?: [];
                        $cInit = count($cParts) > 1
                            ? mb_strtoupper(mb_substr($cParts[0], 0, 1) . mb_substr($cParts[count($cParts) - 1], 0, 1))
                            : mb_strtoupper(mb_substr($cParts[0] ?? 'US', 0, 2));
                    @endphp
                    <div class="pf-chat-msg {{ $isMine ? 'is-mine' : '' }}">
                        <span class="pf-avatar" style="width:30px;height:30px;font-size:0.75rem;">
                            @if(!empty($comment->user?->profile_image))
                                <img loading="lazy" decoding="async" src="{{ str_starts_with($comment->user->profile_image, 'http') ? $comment->user->profile_image : public_storage_url($comment->user->profile_image) }}" alt="{{ $commentAuthor }}">
                            @else
                                {{ trim($cInit) ?: 'US' }}
                            @endif
                        </span>
                        <div class="pf-chat-bubble">
                            <div style="display:flex;justify-content:space-between;align-items:baseline;gap:10px;margin-bottom:4px;">
                                <strong style="font-size:0.75rem;color:var(--pf-text);">{{ $commentAuthor }}</strong>
                                <span style="font-size:0.75rem;color:var(--pf-text-muted);">{{ $comment->created_at->diffForHumans() }}</span>
                            </div>
                            <div style="font-size:0.78125rem;color:var(--pf-text-soft);line-height:1.45;">{{ $comment->body }}</div>
                        </div>
                    </div>
                @empty
                    <div class="pf-empty" style="padding:26px 12px;">
                        <p class="pf-empty-title" style="font-size:0.8125rem;">No comments yet</p>
                        <p class="pf-empty-text">
                            @if($status === 'pending')
                                Use this thread to communicate directly with the teacher while this request is under review.
                            @else
                                No messages were exchanged on this excuse submission.
                            @endif
                        </p>
                    </div>
                @endforelse
            </div>

            @if($status === 'pending')
                <form data-guard-unsaved id="excuseCommentForm" action="{{ route('parent.excuse.comment', $excuseSubmission->id) }}" method="POST" style="margin-top:14px;padding-top:12px;border-top:1px solid var(--pf-border);display:flex;gap:8px;">
                    @csrf
                    <input type="text" name="body" aria-label="Message to the teacher" class="pf-input" value="{{ old('body') }}" placeholder="Type a message to the instructor..." maxlength="1000" required>
                    <button type="submit" id="excuseCommentSubmitBtn" class="pf-btn pf-btn-primary">Send</button>
                </form>
            @else
                <div class="pf-note-box" style="margin-top:14px;" role="status">
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="{{ $status === 'approved' ? 'var(--pf-emerald)' : 'var(--pf-rose)' }}" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="flex-shrink:0;margin-top:2px;" aria-hidden="true"><rect width="18" height="11" x="3" y="11" rx="2" ry="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/></svg>
                    <span>This excuse request has been <strong style="color:var(--pf-text);">{{ strtolower($statusLabel) }}</strong>. Comments are closed for finalized submissions.</span>
                </div>
            @endif
        </section>
    </div>
</div>
<script @cspNonce>
document.getElementById('excuseCommentForm')?.addEventListener('submit', function () {
    const btn = document.getElementById('excuseCommentSubmitBtn');
    if (btn) {
        btn.disabled = true;
        btn.textContent = 'Sending...';
    }
});
</script>
@endsection
