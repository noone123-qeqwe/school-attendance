@extends('layouts.app')
@section('page-title', 'Notifications')

@section('content')
<div class="tf-page-head">
    <div>
        <h1>Notifications</h1>
        <p>Attendance warnings, system updates, and custom messages across your classes.</p>
    </div>
</div>

<div class="tc-stats-strip">
    <div class="tc-stat-chip">
        <span class="tc-stat-label">Total</span>
        <span class="tc-stat-value tf-mono">{{ $notifications->total() }}</span>
    </div>
    <div class="tc-stat-chip is-late">
        <span class="tc-stat-label">2nd Warnings</span>
        <span class="tc-stat-value tf-mono">{{ $notifications->where('type', 'warning_2')->count() }}</span>
    </div>
    <div class="tc-stat-chip is-absent">
        <span class="tc-stat-label">Final Notices</span>
        <span class="tc-stat-value tf-mono">{{ $notifications->where('type', 'warning_3')->count() }}</span>
    </div>
    <div class="tc-stat-chip">
        <span class="tc-stat-label">OSAS Warnings</span>
        <span class="tc-stat-value tf-mono" style="color:var(--tf-rose);">{{ $notifications->where('type', 'warning_consecutive_3')->count() }}</span>
    </div>
    <div class="tc-stat-chip is-present">
        <span class="tc-stat-label">Custom</span>
        <span class="tc-stat-value tf-mono">{{ $notifications->where('type', 'custom')->count() }}</span>
    </div>
</div>

<div class="tf-card">
    <div class="tf-card-body" style="border-bottom:1px solid var(--tf-border);background:var(--tf-surface-2);">
        <form method="GET" class="row g-2 align-items-end">
            <div class="col-md-3">
                <label class="tf-label" for="notifStatusFilter">Status</label>
                <select name="status" id="notifStatusFilter" class="tf-select">
                    <option value="">Active Notifications</option>
                    <option value="archived" {{ request('status') == 'archived' ? 'selected' : '' }}>Archived</option>
                </select>
            </div>
            <div class="col-md-3">
                <label class="tf-label" for="notifTypeFilter">Type</label>
                <select name="type" id="notifTypeFilter" class="tf-select">
                    <option value="">All Types</option>
                    <option value="warning_2" {{ request('type') == 'warning_2' ? 'selected' : '' }}>2nd Warning</option>
                    <option value="warning_3" {{ request('type') == 'warning_3' ? 'selected' : '' }}>Final Notice</option>
                    <option value="warning_consecutive_3" {{ request('type') == 'warning_consecutive_3' ? 'selected' : '' }}>OSAS Warning</option>
                    <option value="custom" {{ request('type') == 'custom' ? 'selected' : '' }}>Custom</option>
                </select>
            </div>
            <div class="col-md-4">
                <label class="tf-label" for="notifUserFilter">Student</label>
                <select name="user_id" id="notifUserFilter" class="tf-select">
                    <option value="">All Students</option>
                    @foreach($users as $user)
                        <option value="{{ $user->id }}" {{ request('user_id') == $user->id ? 'selected' : '' }}>
                            {{ $user->name }} ({{ $user->student_number }})
                        </option>
                    @endforeach
                </select>
            </div>
            <div class="col-md-2 d-flex gap-2">
                <button type="submit" class="tf-btn tf-btn-primary">Filter</button>
                <a href="{{ route('teacher.notifications') }}" class="tf-btn tf-btn-ghost">Clear</a>
            </div>
        </form>
    </div>

    <div class="tf-table-wrap">
        <table class="tf-table">
            <thead>
                <tr>
                    <th>Recipient</th>
                    <th>Type</th>
                    <th>Subject</th>
                    <th>Message</th>
                    <th>Sent</th>
                    <th class="text-end">Actions</th>
                </tr>
            </thead>
            <tbody>
                @forelse($notifications as $notification)
                    <tr style="{{ $notification->archived_at ? 'opacity:0.6;' : '' }}">
                        <td>
                            <div style="font-weight:650;">{{ $notification->user->name ?? 'User' }}</div>
                            <div class="tf-mono" style="font-size:11px;color:var(--tf-text-muted);">{{ $notification->user->student_number ?? '' }}</div>
                        </td>
                        <td>
                            @if($notification->type === 'system_update')
                                <span class="tf-pill tf-pill-live">Update</span>
                            @elseif($notification->type === 'warning_2')
                                <span class="tf-pill tf-pill-amber">2nd Warning</span>
                            @elseif($notification->type === 'warning_3')
                                <span class="tf-pill tf-pill-danger">Final Notice</span>
                            @else
                                <span class="tf-pill tf-pill-sky">Custom</span>
                            @endif
                        </td>
                        <td>
                            <span class="tf-code-pill">{{ $notification->subject_code ?: 'General' }}</span>
                            @if($notification->subject?->name)
                                <div style="font-size:11.5px;color:var(--tf-text-secondary);margin-top:2px;">{{ $notification->subject->name }}</div>
                            @endif
                        </td>
                        <td style="max-width:320px;color:var(--tf-text-soft);">{{ $notification->message }}</td>
                        <td>
                            <div style="font-size:12.5px;">{{ $notification->created_at->format('M j, Y') }}</div>
                            <div class="tf-mono" style="font-size:11px;color:var(--tf-text-muted);">{{ $notification->created_at->format('g:i A') }}</div>
                        </td>
                        <td class="text-end">
                            @if((int) $notification->user_id === (int) auth()->id())
                                <div class="d-inline-flex gap-1">
                                    @if($notification->archived_at)
                                        <button type="button" onclick="unarchiveNotification({{ $notification->id }})" class="tf-btn tf-btn-approve tf-btn-sm">Unarchive</button>
                                    @else
                                        <button type="button" onclick="archiveNotification({{ $notification->id }})" class="tf-btn tf-btn-ghost tf-btn-sm">Archive</button>
                                    @endif
                                    <button type="button" onclick="deleteNotification({{ $notification->id }})" class="tf-btn tf-btn-danger tf-btn-sm">Delete</button>
                                </div>
                            @else
                                <span style="font-size:11.5px;color:var(--tf-text-muted);">Recipient only</span>
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="6" class="empty-state">
                            <i class="bi bi-bell" aria-hidden="true"></i>
                            <h3>No notifications found</h3>
                            <p style="font-size:12.5px;margin:0;">{{ request('status') == 'archived' ? 'No archived notifications yet.' : 'No notifications match the current filters.' }}</p>
                        </td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>

    @if($notifications->hasPages())
        <div class="tf-card-body" style="border-top:1px solid var(--tf-border);">
            {{ $notifications->links() }}
        </div>
    @endif
</div>

<script @cspNonce>
function archiveNotification(id) {
    if (!confirm('Archive this notification?')) return;
    fetch(`/teacher/notifications/${id}/archive`, {
        method: 'POST',
        headers: { 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content, 'Content-Type': 'application/json' }
    }).then(r => r.json()).then(d => { if (d.success) location.reload(); });
}
function unarchiveNotification(id) {
    if (!confirm('Unarchive this notification?')) return;
    fetch(`/teacher/notifications/${id}/unarchive`, {
        method: 'POST',
        headers: { 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content, 'Content-Type': 'application/json' }
    }).then(r => r.json()).then(d => { if (d.success) location.reload(); });
}
function deleteNotification(id) {
    if (!confirm('Permanently delete this notification? This action cannot be undone.')) return;
    fetch(`/teacher/notifications/${id}`, {
        method: 'DELETE',
        headers: { 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content, 'Content-Type': 'application/json' }
    }).then(r => r.json()).then(d => { if (d.success) location.reload(); });
}
</script>
@endsection
