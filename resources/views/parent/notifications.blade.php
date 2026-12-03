@extends('layouts.app')
@section('page-title', 'Attendance Alerts')

@section('content')
@php
    $activeType = (string) request('type', '');
    $activeChild = (string) request('child_id', '');
@endphp

<div class="pf-stack">
    <div class="pf-filter-row">
        <div class="pf-filter-pills" role="group" aria-label="Filter alerts by type">
            @foreach(['' => 'All Alerts', 'warning' => 'Warnings', 'absence' => 'Absences'] as $val => $lbl)
                @php
                    $params = array_filter([
                        'type' => $val ?: null,
                        'child_id' => $activeChild ?: null,
                    ]);
                @endphp
                <a href="{{ route('parent.notifications', $params) }}"
                   class="pf-filter-pill {{ $activeType === $val ? 'active' : '' }}">{{ $lbl }}</a>
            @endforeach
        </div>

        <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
            @if($children->count() > 1)
                <form method="GET" action="{{ route('parent.notifications') }}" style="display:inline-flex;">
                    @if($activeType)
                        <input type="hidden" name="type" value="{{ $activeType }}">
                    @endif
                    <select name="child_id" class="pf-select" style="height:34px;min-height:34px;padding:0 10px;font-size:12px;width:auto;" onchange="this.form.submit()" aria-label="Filter alerts by child">
                        <option value="">All Children</option>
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
        <div class="pf-stack" style="gap:10px;">
            @foreach($notifications as $notif)
                @php
                    $t = strtolower((string) ($notif->type ?? 'info'));
                    $isWarning = str_starts_with($t, 'warning');
                    $isAbsence = in_array($t, ['absence', 'absence_alert', 'absent_alert'], true);
                    $isCheckin = in_array($t, ['checkin', 'attendance', 'present'], true);
                    $iconTone = $isWarning ? 'is-warning' : ($isAbsence ? 'is-absence' : ($isCheckin ? 'is-checkin' : 'is-info'));
                    $studentName = $notif->relatedStudent?->name ?? ($notif->user && (int) $notif->user_id !== (int) Auth::id() ? $notif->user->name : null);
                    $titleLabel = $isWarning
                        ? 'Attendance Warning'
                        : ($isAbsence ? 'Absence Alert' : ($notif->subject?->name ? 'Class Notice — ' . $notif->subject->code : 'School Notification'));
                @endphp
                <article class="pf-alert-card" data-parent-alert-unread="{{ $notif->is_read ? 'false' : 'true' }}">
                    <div style="display:flex;align-items:flex-start;gap:12px;min-width:0;flex:1;">
                        <div class="pf-alert-icon {{ $iconTone }}">
                            @if($isWarning)
                                <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m21.73 18-8-14a2 2 0 0 0-3.48 0l-8 14A2 2 0 0 0 4 21h16a2 2 0 0 0 1.73-3Z"/><path d="M12 9v4"/><path d="M12 17h.01"/></svg>
                            @elseif($isAbsence)
                                <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M8 2v4"/><path d="M16 2v4"/><rect width="18" height="18" x="3" y="4" rx="2"/><path d="M3 10h18"/><path d="m14 14-4 4"/><path d="m10 14 4 4"/></svg>
                            @else
                                <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="10"/><path d="m9 12 2 2 4-4"/></svg>
                            @endif
                        </div>

                        <div style="min-width:0;flex:1;">
                            <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
                                <strong style="font-size:13px;color:var(--pf-text);">{{ $titleLabel }}</strong>
                                @if(!$notif->is_read)
                                    <span data-parent-alert-new style="width:7px;height:7px;border-radius:50%;background:var(--pf-rose);display:inline-block;" title="Unread"></span>
                                @endif
                            </div>
                            @if($studentName)
                                <div style="font-size:11.5px;color:var(--pf-rose);font-weight:500;margin-top:2px;">{{ $studentName }}</div>
                            @endif
                            <p style="margin:4px 0 0;font-size:12.5px;color:var(--pf-text-secondary);line-height:1.5;">{{ $notif->message }}</p>
                        </div>
                    </div>

                    <span class="pf-card-sub" style="flex-shrink:0;white-space:nowrap;">{{ $notif->created_at->diffForHumans() }}</span>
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
