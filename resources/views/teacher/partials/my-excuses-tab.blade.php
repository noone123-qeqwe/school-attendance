<div class="tch-card">
    <div class="tch-card-head" style="flex-wrap: wrap; gap: 12px;">
        <div class="tch-card-title">
            <div class="tch-card-icon" style="background: rgba(122,26,26,0.22); color: var(--portal-gold);">
                <i class="bi bi-file-earmark-person-fill" aria-hidden="true"></i>
            </div>
            <div>
                <div>Submission History</div>
                <div style="font-size: 0.78rem; font-weight: 500; color: var(--tf-text-secondary);">
                    Submit and track your absence excuses for your classes
                </div>
            </div>
        </div>
        <a href="{{ route('teacher.excuses.create') }}" class="tch-btn tch-btn-primary">
            <i class="bi bi-plus-circle-fill" aria-hidden="true"></i> Submit New Excuse
        </a>
    </div>

    <div>
        @forelse($myExcuseSubmissions as $excuse)
            <div style="padding: 20px 22px; border-bottom: 1px solid var(--tf-border);">
                <div style="display: flex; justify-content: space-between; align-items: flex-start; margin-bottom: 12px; flex-wrap: wrap; gap: 8px;">
                    <div>
                        <h3 style="font-size: 1rem; font-weight: 700; color: var(--tf-text); margin-bottom: 4px;">
                            {{ $excuse->attendance?->subject?->name ?? $excuse->attendance?->subject_code ?? 'General Excuse' }}
                        </h3>
                        <div style="font-size: 0.82rem; color: var(--tf-text-secondary);">
                            <span style="color: var(--tf-danger); font-weight: 600;">Absent:</span> {{ $excuse->attendance?->date ? \Carbon\Carbon::parse($excuse->attendance->date)->format('M d, Y') : 'Date unavailable' }}
                            <span style="margin: 0 6px; opacity: 0.5;">&middot;</span>
                            Submitted {{ $excuse->created_at->diffForHumans() }}
                        </div>
                    </div>

                    @if($excuse->status === 'pending')
                        <span class="status-badge status-pending">Pending</span>
                    @elseif($excuse->status === 'approved')
                        <span class="status-badge status-approved">Approved</span>
                    @else
                        <span class="status-badge status-rejected">Declined</span>
                    @endif
                </div>

                <div style="background: var(--tf-surface-2); border-radius: 10px; padding: 12px 14px; border: 1px solid var(--tf-border);">
                    <div style="font-size: 0.85rem; font-weight: 700; color: var(--tf-rose); margin-bottom: 4px;">
                        Reason: {{ $excuse->reason }}
                    </div>
                    <div style="font-size: 0.9rem; color: var(--tf-text-soft); line-height: 1.5;">
                        {{ $excuse->description }}
                    </div>
                </div>

                @if($excuse->attachments)
                    <div style="margin-top: 12px; display: flex; gap: 8px; flex-wrap: wrap;">
                        @foreach($excuse->attachments ?? [] as $index => $attachment)
                            <a href="{{ route('excuse-attachments.show', [$excuse->id, $index]) }}"
                               target="_blank"
                               rel="noopener noreferrer"
                               class="tch-btn tch-btn-ghost"
                               style="padding: 6px 12px; font-size: 0.78rem;">
                                <i class="bi bi-paperclip" aria-hidden="true"></i> View Attachment
                            </a>
                        @endforeach
                    </div>
                @endif

                @if($excuse->status === 'rejected' && $excuse->admin_notes)
                    <div style="margin-top: 12px; padding: 10px 12px; background: var(--tf-danger-bg); border-left: 3px solid var(--tf-danger); border-radius: 0 8px 8px 0;">
                        <div style="font-size: 0.75rem; font-weight: 700; color: var(--tf-danger); text-transform: uppercase; letter-spacing: 0.05em; margin-bottom: 4px;">
                            Reviewer Note
                        </div>
                        <p style="font-size: 0.84rem; color: var(--tf-text); margin: 0;">{{ $excuse->admin_notes }}</p>
                    </div>
                @endif
            </div>
        @empty
            <div style="padding: 48px 24px; text-align: center;">
                <x-empty-state
                    icon="bi-inbox"
                    title="No Submissions Yet"
                    subtitle="You haven't submitted any excuses."
                />
            </div>
        @endforelse
    </div>
</div>
