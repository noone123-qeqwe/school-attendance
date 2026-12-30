@extends('layouts.app')
@section('page-title', 'Notifications')

@section('content')
<div class="tf-page-head">
    <div>
        <h1 data-same-title>Notifications</h1>
        <p>Attendance warnings, system updates, and custom messages across your classes.</p>
    </div>
    <div class="d-flex flex-wrap gap-2">
        <button type="button" id="pageMarkAllReadBtn" class="tf-btn tf-btn-ghost tf-btn-sm">
            <i class="bi bi-check2-all" aria-hidden="true"></i> Mark All Read
        </button>
    </div>
</div>

@php
    $counts = $notifCounts ?? [
        'warning_2' => $notifications->where('type', 'warning_2')->count(),
        'warning_3' => $notifications->where('type', 'warning_3')->count(),
        'warning_consecutive_3' => $notifications->where('type', 'warning_consecutive_3')->count(),
        'absence_alert' => $notifications->where('type', 'absence_alert')->count(),
        'custom' => $notifications->where('type', 'custom')->count(),
    ];
    $typeLabels = ['system_update' => 'Update', 'warning_2' => '2nd Warning', 'warning_3' => 'Final Notice', 'warning_consecutive_3' => 'OSAS Warning'];
@endphp

<div class="tc-stats-strip">
    <div class="tc-stat-chip">
        <span class="tc-stat-label">Total</span>
        <span class="tc-stat-value tf-mono">{{ $notifications->total() }}</span>
    </div>
    <div class="tc-stat-chip is-late">
        <span class="tc-stat-label">2nd Warnings</span>
        <span class="tc-stat-value tf-mono">{{ $counts['warning_2'] }}</span>
    </div>
    <div class="tc-stat-chip is-absent">
        <span class="tc-stat-label">Final Notices</span>
        <span class="tc-stat-value tf-mono">{{ $counts['warning_3'] }}</span>
    </div>
    <div class="tc-stat-chip">
        <span class="tc-stat-label">OSAS Warnings</span>
        <span class="tc-stat-value tf-mono" style="color:var(--tf-rose);">{{ $counts['warning_consecutive_3'] }}</span>
    </div>
    <div class="tc-stat-chip is-absent">
        <span class="tc-stat-label">Absence Alerts</span>
        <span class="tc-stat-value tf-mono">{{ $counts['absence_alert'] }}</span>
    </div>
    <div class="tc-stat-chip is-present">
        <span class="tc-stat-label">Custom</span>
        <span class="tc-stat-value tf-mono">{{ $counts['custom'] }}</span>
    </div>
</div>

<div class="tf-card">
    <div class="tf-card-body" style="border-bottom:1px solid var(--tf-border);background:var(--tf-surface-2);">
        <form method="GET" class="row g-2 align-items-end" data-compact-filters>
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
                    <option value="absence_alert" {{ request('type') == 'absence_alert' ? 'selected' : '' }}>Absence Alert</option>
                    <option value="custom" {{ request('type') == 'custom' ? 'selected' : '' }}>Custom</option>
                    <option value="announcement" {{ request('type') == 'announcement' ? 'selected' : '' }}>Announcement</option>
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
                    @php $isUnreadOwn = ((int) $notification->user_id === (int) auth()->id()) && !$notification->is_read; $typeLabel = $typeLabels[$notification->type] ?? Str::headline($notification->type ?: 'notice'); @endphp
                    <tr class="row-compact" data-notif-row="{{ $notification->id }}" data-notif-unread="{{ $isUnreadOwn ? 'true' : 'false' }}" style="{{ $notification->archived_at ? 'opacity:0.6;' : ($isUnreadOwn ? 'background:rgba(110,29,47,0.11);' : '') }}">
                        <td data-label="Recipient">
                            <div class="d-flex align-items-center gap-2 w-100"><div>
                            <div style="font-weight:650;display:flex;align-items:center;gap:6px;">
                                @if($isUnreadOwn)
                                    <span class="tf-notif-dd-dot" data-unread-dot style="margin-top:0;" title="Unread"></span>
                                @endif
                                <span>{{ $notification->user->name ?? 'User' }}</span>
                            </div>
                            <div class="tf-mono row-more" style="font-size:0.75rem;color:var(--tf-text-muted);">{{ $notification->user->student_number ?? '' }}</div>
                            <div class="row-brief" style="font-size:0.75rem;color:var(--tf-text-muted);"><x-notification-level :type="$notification->type" /> · {{ $typeLabel }} · {{ $notification->subject_code ?: 'General' }} · {{ $notification->created_at->format('M j') }}</div>
                            </div>
                            <button type="button" class="row-toggle" data-row-toggle aria-expanded="false" aria-label="Details for {{ $notification->user->name ?? 'User' }}, {{ $typeLabel }}, {{ $notification->created_at->format('M j, g:i A') }}"><i class="bi bi-chevron-down" aria-hidden="true"></i></button>
                            </div>
                        </td>
                        <td data-label="Type">
                            <div style="margin-bottom:5px;"><x-notification-level :type="$notification->type" /></div>
                            @if($notification->type === 'system_update')
                                <span class="tf-pill tf-pill-live">Update</span>
                            @elseif($notification->type === 'warning_2')
                                <span class="tf-pill tf-pill-amber">2nd Warning</span>
                            @elseif($notification->type === 'warning_3')
                                <span class="tf-pill tf-pill-danger">Final Notice</span>
                            @elseif($notification->type === 'warning_consecutive_3')
                                <span class="tf-pill tf-pill-danger">OSAS Warning</span>
                            @elseif($notification->type === 'announcement')
                                <span class="tf-pill tf-pill-sky">Announcement</span>
                            @else
                                <span class="tf-pill tf-pill-sky">{{ $typeLabel }}</span>
                            @endif
                        </td>
                        <td data-label="Subject">
                            <span class="tf-code-pill">{{ $notification->subject_code ?: 'General' }}</span>
                            @if($notification->subject?->name)
                                <div style="font-size:0.75rem;color:var(--tf-text-secondary);margin-top:2px;">{{ $notification->subject->name }}</div>
                            @endif
                        </td>
                        <td data-label="Message" style="max-width:320px;color:var(--tf-text-soft);">{{ $notification->message }}</td>
                        <td data-label="Sent">
                            <div style="font-size:0.78125rem;">{{ $notification->created_at->format('M j, Y') }}</div>
                            <div class="tf-mono" style="font-size:0.75rem;color:var(--tf-text-muted);">{{ $notification->created_at->format('g:i A') }}</div>
                        </td>
                        <td data-label="Actions" class="text-end">
                            @if((int) $notification->user_id === (int) auth()->id())
                                <x-action-menu label="Notification actions">
                                    @if($notification->archived_at)
                                        <button type="button" data-notif-action="unarchive" data-notif-id="{{ $notification->id }}" ><i class="bi bi-arrow-counterclockwise" aria-hidden="true"></i> Unarchive</button>
                                    @else
                                        <button type="button" data-notif-action="archive" data-notif-id="{{ $notification->id }}" ><i class="bi bi-archive" aria-hidden="true"></i> Archive</button>
                                    @endif
                                    <button type="button" data-notif-action="delete" data-notif-id="{{ $notification->id }}" class="is-danger"><i class="bi bi-trash3" aria-hidden="true"></i> Delete</button>
                                </x-action-menu>
                            @else
                                <span style="font-size:0.75rem;color:var(--tf-text-muted);">Recipient only</span>
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="6" class="empty-state">
                            <i class="bi bi-bell" aria-hidden="true"></i>
                            <h3>No notifications found</h3>
                            <p style="font-size:0.78125rem;margin:0;">{{ request('status') == 'archived' ? 'No archived notifications yet.' : 'No notifications match the current filters.' }}</p>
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
(function () {
    const csrf = () => document.querySelector('meta[name="csrf-token"]')?.content || '';

    document.getElementById('pageMarkAllReadBtn')?.addEventListener('click', () => {
        window.markAllRead?.();
    });

    window.addEventListener('teacher:notifications-read', () => {
        document.querySelectorAll('[data-notif-unread="true"]').forEach((row) => {
            row.setAttribute('data-notif-unread', 'false');
            row.style.background = '';
            row.querySelector('[data-unread-dot]')?.remove();
        });
    });

    document.addEventListener('click', async (e) => {
        const btn = e.target.closest('[data-notif-action]');
        if (!btn) return;
        const action = btn.getAttribute('data-notif-action');
        const id = btn.getAttribute('data-notif-id');
        if (!id) return;

        const configMap = {
            archive: {
                title: 'Archive Notification',
                message: 'Move this notification to your archived list?',
                confirmText: 'Archive',
                tone: 'primary',
                url: `/teacher/notifications/${id}/archive`,
                method: 'POST',
            },
            unarchive: {
                title: 'Restore Notification',
                message: 'Move this notification back to your active inbox?',
                confirmText: 'Unarchive',
                tone: 'approve',
                url: `/teacher/notifications/${id}/unarchive`,
                method: 'POST',
            },
            delete: {
                title: 'Delete Notification',
                message: 'Permanently delete this notification? This action cannot be undone.',
                confirmText: 'Delete',
                tone: 'danger',
                url: `/teacher/notifications/${id}`,
                method: 'DELETE',
            },
        };
        const cfg = configMap[action];
        if (!cfg) return;

        if (typeof window.tfConfirm === 'function') {
            const res = await window.tfConfirm(cfg);
            if (!res.confirmed) return;
        }

        if (!window.Motion.busy(btn)) return;
        try {
            const res = await fetch(cfg.url, {
                method: cfg.method,
                headers: {
                    'X-CSRF-TOKEN': csrf(),
                    'Accept': 'application/json',
                    'Content-Type': 'application/json',
                },
            });
            const data = await res.json().catch(() => ({}));
            if (!res.ok || !data.success) {
                throw new Error(data.message || 'Unable to update notification.');
            }
            window.Motion.reload(data.message);
        } catch (err) {
            window.Motion.idle(btn);
            window.showToast?.(err.message || 'Could not complete notification action.', 'error');
        }
    });
})();
</script>
@endsection
