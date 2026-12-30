@extends('layouts.app')
@section('page-title', 'Notifications')

@section('content')
<div class="tf-page-head">
    <div>
        <h1 data-same-title>Notifications</h1>
        <p>Messages to you, and warnings sent to your students.</p>
    </div>
    @unless($nothingYet)
    <div class="d-flex flex-wrap gap-2">
        <button type="button" id="pageMarkAllReadBtn" class="tf-btn tf-btn-ghost tf-btn-sm">
            <i class="bi bi-check2-all" aria-hidden="true"></i> Mark all as read
        </button>
    </div>
    @endunless
</div>

@php
    $typeLabels = ['system_update' => 'Update', 'warning_2' => '2nd Warning', 'warning_3' => 'Final Notice', 'warning_consecutive_3' => 'OSAS Warning'];
@endphp

<div class="tf-card">
    @unless($nothingYet)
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
    @endunless

    <div class="tf-table-wrap">
        <table class="tf-table">
            <thead>
                <tr>
                    <th>Message</th>
                    <th>Sent to</th>
                    <th>Date</th>
                    <th class="text-end">Actions</th>
                </tr>
            </thead>
            <tbody>
                @forelse($notifications as $notification)
                    @php $isUnreadOwn = ((int) $notification->user_id === (int) auth()->id()) && !$notification->is_read; $typeLabel = $typeLabels[$notification->type] ?? Str::headline($notification->type ?: 'notice'); @endphp
                    <tr class="row-compact" data-notif-row="{{ $notification->id }}" data-notif-unread="{{ $isUnreadOwn ? 'true' : 'false' }}" style="{{ $notification->archived_at ? 'opacity:0.6;' : ($isUnreadOwn ? 'background:rgba(110,29,47,0.11);' : '') }}">
                        <td data-label="Message">
                            <div class="d-flex align-items-start gap-2 w-100">
                                <div class="tf-notif-cell">
                                    <div class="tf-notif-kind">
                                        @if($isUnreadOwn)<span class="tf-notif-dd-dot" data-unread-dot><span class="visually-hidden">Unread</span></span>@endif
                                        <strong>{{ $typeLabel }}</strong>
                                        <x-notification-level :type="$notification->type" />
                                        @if($notification->subject_code)<span class="tf-code-pill">{{ $notification->subject_code }}</span>@endif
                                    </div>
                                    <p class="tf-notif-text">{{ $notification->message }}</p>
                                    <div class="tf-notif-meta d-md-none">{{ $notification->created_at->format('M j, g:i A') }} · To {{ $notification->sent_to === 'You' ? 'you' : $notification->sent_to }}</div>
                                </div>
                                <button type="button" class="row-toggle" data-row-toggle aria-expanded="false" aria-label="Details for {{ $typeLabel }}, {{ $notification->created_at->format('M j, g:i A') }}"><i class="bi bi-chevron-down" aria-hidden="true"></i></button>
                            </div>
                        </td>
                        <td data-label="Sent to">
                            {{ $notification->sent_to }}
                            @if($notification->recipients === 1 && $notification->user?->student_number)
                                <div class="tf-mono" style="font-size:0.75rem;color:var(--tf-text-muted);">{{ $notification->user->student_number }}</div>
                            @endif
                        </td>
                        <td data-label="Date" style="white-space:nowrap;">
                            {{ $notification->created_at->format('M j, Y') }}
                            <div style="font-size:0.75rem;color:var(--tf-text-muted);">{{ $notification->created_at->format('g:i A') }}</div>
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
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="4" class="empty-state">
                            <i class="bi bi-bell" aria-hidden="true"></i>
                            <h3>{{ $nothingYet ? 'No notifications yet' : 'No notifications found' }}</h3>
                            <p style="font-size:0.78125rem;margin:0;">{{ $nothingYet ? 'Messages from the school show here.' : (request('status') == 'archived' ? 'No archived notifications yet.' : 'No notifications match the current filters.') }}</p>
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
