@extends('layouts.app')
@section('page-title', 'Alerts')

@section('content')
@php
    $activeType = (string) request('type', '');
    $activeChild = (string) request('child_id', '');
    $onlyUnread = request()->boolean('unread');
    $unreadCountDisplay = (int) ($unreadAlertsCount ?? ($parentUnreadCount ?? 0));
@endphp

<div class="pf-stack">
    <div class="pf-filter-row">
        <div class="pf-filter-pills is-thirds" role="group" aria-label="Filter alerts by type">
            @foreach([
                ['label' => 'All', 'type' => '', 'unread' => false],
                ['label' => 'Unread' . ($unreadCountDisplay > 0 ? ' ' . $unreadCountDisplay : ''), 'type' => '', 'unread' => true],
                ['label' => 'Warnings', 'type' => 'warning', 'unread' => false],
                ['label' => 'Absences', 'type' => 'absence', 'unread' => false],
                ['label' => 'Excuses', 'type' => 'excuse', 'unread' => false],
                ['label' => 'Announcements', 'type' => 'announcement', 'unread' => false],
            ] as $pill)
                @php
                    $isPillActive = $pill['unread']
                        ? $onlyUnread
                        : (!$onlyUnread && $activeType === $pill['type']);
                    $params = array_filter([
                        'type' => $pill['type'] ?: null,
                        'unread' => $pill['unread'] ? 1 : null,
                        'child_id' => $activeChild ?: null,
                    ]);
                @endphp
                <a href="{{ route('parent.notifications', $params) }}"
                   @if($pill['unread']) data-unread-label="filter" @endif
                   class="pf-filter-pill {{ $isPillActive ? 'active' : '' }}">{{ $pill['label'] }}</a>
            @endforeach
        </div>

        <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
            @if($children->count() > 1)
                <form method="GET" action="{{ route('parent.notifications') }}" style="display:inline-flex;">
                    @if($activeType)
                        <input type="hidden" name="type" value="{{ $activeType }}">
                    @endif
                    @if($onlyUnread)
                        <input type="hidden" name="unread" value="1">
                    @endif
                    <select name="child_id" class="pf-select pf-filter-select" data-auto-submit aria-label="Filter alerts by child">
                        <option value="">All children</option>
                        @foreach($children as $childOpt)
                            <option value="{{ $childOpt->id }}" @selected((string) $childOpt->id === $activeChild)>{{ $childOpt->name }}</option>
                        @endforeach
                    </select>
                </form>
            @endif

            <button type="button"
                    id="markAllReadBtn"
                    data-read-url="{{ route('parent.notifications.read') }}"
                    class="pf-btn pf-btn-ghost is-sm"
                    style="color:var(--pf-rose);">
                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M18 6 7 17l-5-5"/><path d="m22 10-7.5 7.5L13 16"/></svg>
                <span>Mark all read</span>
            </button>
        </div>
    </div>

    <div id="parentNotificationFeedback" role="status" aria-live="polite" class="pf-card-sub" style="min-height:0;"></div>

    @if($notifications->count() > 0)
        <div class="pf-card is-flush pf-row-list">
            @foreach($notifications as $notif)
                @php
                    $t = strtolower((string) ($notif->type ?? 'info'));
                    // Every alert that asks for attention gets the warning sign, never a tick.
                    $isWarning = str_contains($t, 'warning')
                        || in_array($t, ['chronic_absenteeism', 'system_absence_threshold', 'early_warning_flag'], true);
                    $isUrgent = \App\Support\NotificationLevel::for($t) !== \App\Support\NotificationLevel::Info;
                    $isAbsence = in_array($t, ['absence', 'absence_alert', 'absent_alert'], true);
                    $isLate = in_array($t, ['late', 'late_alert'], true);
                    $isExcuseApproved = $t === 'excuse_approved';
                    $isExcuseRejected = $t === 'excuse_rejected';
                    $isExcuse = str_starts_with($t, 'excuse');
                    $isCheckin = in_array($t, ['checkin', 'attendance', 'present'], true);
                    $isSystemUpdate = $t === 'system_update';
                    $isAnnouncement = $t === 'announcement';

                    $iconTone = match (true) {
                        $isWarning => 'is-warning',
                        $isAbsence => 'is-absence',
                        $isLate => 'is-late',
                        $isExcuseApproved => 'is-excuse-ok',
                        $isExcuseRejected => 'is-excuse-no',
                        $isExcuse => 'is-excuse',
                        $isCheckin => 'is-checkin',
                        $isUrgent => 'is-warning',
                        default => 'is-info',
                    };

                    $isMirroredChild = (int) $notif->user_id !== (int) Auth::id();
                    $studentId = $notif->related_user_id ?: ($isMirroredChild ? $notif->user_id : null);
                    $studentName = $notif->relatedStudent?->name ?? ($isMirroredChild ? $notif->user?->name : null);

                    $titleLabel = match (true) {
                        $isWarning => 'Attendance Warning',
                        $isAbsence => 'Absence Alert',
                        $isLate => 'Late Arrival Alert',
                        $isExcuseApproved => 'Excuse Approved',
                        $isExcuseRejected => 'Excuse Declined',
                        $isExcuse => 'Excuse Update',
                        $isCheckin => 'Attendance Check-in',
                        $isSystemUpdate => 'System Update',
                        $isAnnouncement => 'Announcement',
                        (bool) $notif->subject?->name => 'Class Notice — ' . $notif->subject->code,
                        default => 'School Notification',
                    };

                    $displayMessage = \App\Support\ParentNavigation::formatNotificationMessage(
                        $notif->message,
                        $isMirroredChild,
                        $studentName
                    );

                    $actionHref = null;
                    $actionLabel = null;
                    if ($isExcuse) {
                        $actionHref = route('parent.excuses', $studentId ? ['child_id' => $studentId] : []);
                        $actionLabel = 'View excuses';
                    } elseif ($isWarning && $studentId) {
                        $actionHref = route('parent.child.warnings', $studentId);
                        $actionLabel = 'View warnings';
                    } elseif (($isAbsence || $isLate) && $studentId) {
                        $actionHref = route('parent.calendar', ['child_id' => $studentId, 'tab' => 'records']) . '#attendance-records';
                        $actionLabel = 'View records';
                    }
                @endphp
                <article class="pf-alert-card" data-parent-alert-unread="{{ $notif->is_read ? 'false' : 'true' }}">
                    <div class="pf-alert-body">
                        <div class="pf-alert-icon {{ $iconTone }}">
                            @if($iconTone === 'is-warning')
                                <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m21.73 18-8-14a2 2 0 0 0-3.48 0l-8 14A2 2 0 0 0 4 21h16a2 2 0 0 0 1.73-3Z"/><path d="M12 9v4"/><path d="M12 17h.01"/></svg>
                            @elseif($isAbsence)
                                <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M8 2v4"/><path d="M16 2v4"/><rect width="18" height="18" x="3" y="4" rx="2"/><path d="M3 10h18"/><path d="m14 14-4 4"/><path d="m10 14 4 4"/></svg>
                            @elseif($isLate)
                                <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg>
                            @elseif($isExcuseRejected)
                                <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="10"/><path d="m15 9-6 6"/><path d="m9 9 6 6"/></svg>
                            @elseif($isExcuse && !$isExcuseApproved)
                                <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M15 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V7Z"/><path d="M14 2v4a2 2 0 0 0 2 2h4"/><path d="M10 9H8"/><path d="M16 13H8"/><path d="M16 17H8"/></svg>
                            @elseif($isAnnouncement)
                                <i class="bi bi-megaphone-fill" aria-hidden="true"></i>
                            @else
                                <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="10"/><path d="m9 12 2 2 4-4"/></svg>
                            @endif
                        </div>

                        <div class="pf-alert-copy">
                            <div class="pf-alert-title">
                                <strong>
                                    @if($actionHref)
                                        <a href="{{ $actionHref }}" class="pf-alert-open" @if(!$notif->is_read) data-mark-alert-read="{{ $notif->id }}" @endif>{{ $titleLabel }}</a>
                                    @elseif(!$notif->is_read)
                                        <button type="button" class="pf-alert-open" data-mark-alert-read="{{ $notif->id }}">{{ $titleLabel }}<span class="visually-hidden">, mark as read</span></button>
                                    @else
                                        {{ $titleLabel }}
                                    @endif
                                </strong>
                                @if(!$notif->is_read)
                                    <span data-parent-alert-new class="pf-alert-new" title="Unread"></span>
                                @endif
                                <time datetime="{{ $notif->created_at->toIso8601String() }}">{{ $notif->created_at->diffForHumans() }}</time>
                            </div>
                            <p>{{ $displayMessage }}</p>
                            <div class="pf-alert-foot">
                                <x-notification-level :type="$notif->type" />
                                @if($studentName)
                                    <span class="pf-alert-student">{{ $studentName }}</span>
                                @endif
                                @if($actionHref)
                                    <a href="{{ $actionHref }}" class="pf-link" @if(!$notif->is_read) data-mark-alert-read="{{ $notif->id }}" @endif>{{ $actionLabel }}</a>
                                @endif
                            </div>
                        </div>
                    </div>
                </article>
            @endforeach
        </div>

        @if($notifications->hasPages())
            <div class="pf-pagination">{{ $notifications->links() }}</div>
        @endif
    @else
        <section class="pf-card">
            <div class="pf-empty">
                <div class="pf-empty-icon">
                    <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M6 8a6 6 0 0 1 12 0c0 7 3 9 3 9H3s3-2 3-9"/><path d="M10.3 21a1.94 1.94 0 0 0 3.4 0"/></svg>
                </div>
                <h2 class="pf-empty-title">You're all caught up</h2>
                <p class="pf-empty-text">There are no attendance alerts or school messages matching your filter right now.</p>
            </div>
        </section>
    @endif
</div>
@endsection
