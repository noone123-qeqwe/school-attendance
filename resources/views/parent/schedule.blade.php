@extends('layouts.app')
@section('page-title', 'Class Schedule')

@section('content')
@php
    $nowManila = now('Asia/Manila');
    $todayName = $nowManila->format('l');
    $nowMinutes = ($nowManila->hour * 60) + $nowManila->minute;
    $baseDays = ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday'];
    $visibleDays = $baseDays;
    foreach (['Saturday', 'Sunday'] as $wknd) {
        if (!empty($weeklySchedule[$wknd]) && $weeklySchedule[$wknd]->isNotEmpty()) {
            $visibleDays[] = $wknd;
        }
    }
    $totalWeeklySessions = 0;
    $uniqueSubjectCodes = [];
    foreach ($visibleDays as $d) {
        foreach (($weeklySchedule[$d] ?? collect()) as $sl) {
            $totalWeeklySessions++;
            if (!empty($sl->subject?->code)) {
                $uniqueSubjectCodes[$sl->subject->code] = true;
            }
        }
    }
    $courseCode = trim((string) ($selectedChild?->course ?: 'Student'));
    $sectionText = trim((string) ($selectedChild?->section ?: ''));
    $sectionLabel = $sectionText !== '' ? trim($courseCode . ' ' . $sectionText) : $courseCode;
    $todayInVisible = in_array($todayName, $visibleDays, true);
@endphp

<div class="pf-stack">
    @if($children->isEmpty())
        <section class="pf-card">
            <div class="pf-empty">
                <h2 class="pf-empty-title">Connect your student</h2>
                <p class="pf-empty-text">Link a student account to view their weekly class timetable, rooms, and assigned instructors.</p>
                <a class="pf-btn pf-btn-primary" href="{{ route('parent.link.form') }}">Link Student</a>
            </div>
        </section>
    @elseif($totalWeeklySessions === 0)
        <div class="pf-filter-row">
            <p class="pf-card-sub" style="margin:0;font-size:0.78125rem;">
                Weekly timetable for <strong style="color:var(--pf-text);">{{ $selectedChild->name }}</strong> ({{ $sectionLabel }}).
            </p>
            @if($children->count() > 1)
                <button type="button" class="pf-btn pf-btn-ghost is-sm d-md-none" data-open-child-picker>
                    Switch Child
                </button>
            @endif
        </div>
        <section class="pf-card">
            <div class="pf-empty">
                <div class="pf-empty-icon">
                    <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg>
                </div>
                <h2 class="pf-empty-title">No scheduled classes yet</h2>
                <p class="pf-empty-text">{{ $selectedChild->name }} has no assigned weekly class sessions for the current semester.</p>
            </div>
        </section>
    @else
        <div class="pf-filter-row">
            <div style="display:flex;align-items:center;gap:10px;flex-wrap:wrap;">
                <p class="pf-card-sub" style="margin:0;font-size:0.78125rem;">
                    Weekly timetable for <strong style="color:var(--pf-text);">{{ $selectedChild->name }}</strong> ({{ $sectionLabel }})
                </p>
                <span class="pf-pill pf-pill-brand pf-tabular">{{ count($uniqueSubjectCodes) }} {{ \Illuminate\Support\Str::plural('subject', count($uniqueSubjectCodes)) }} · {{ $totalWeeklySessions }} {{ \Illuminate\Support\Str::plural('session', $totalWeeklySessions) }}</span>
            </div>
            @if($children->count() > 1)
                <button type="button" class="pf-btn pf-btn-ghost is-sm d-md-none" data-open-child-picker>
                    Switch Child
                </button>
            @endif
        </div>

        <div class="pf-day-jump-pills" role="group" aria-label="Filter schedule by day">
            <button type="button" class="pf-filter-pill active" data-sched-day="all">All Days</button>
            @if($todayInVisible)
                <button type="button" class="pf-filter-pill" data-sched-day="{{ $todayName }}">Today ({{ substr($todayName, 0, 3) }})</button>
            @endif
            @foreach($visibleDays as $d)
                @if(!$todayInVisible || $d !== $todayName)
                    <button type="button" class="pf-filter-pill" data-sched-day="{{ $d }}">{{ substr($d, 0, 3) }}</button>
                @endif
            @endforeach
        </div>

        <div class="pf-schedule-grid" id="pfScheduleGrid">
            @foreach($visibleDays as $day)
                @php
                    $items = $weeklySchedule[$day] ?? collect();
                    $isToday = strcasecmp($day, $todayName) === 0;
                    $nextMarked = false;
                @endphp
                <section class="pf-day-card {{ $isToday ? 'is-today' : '' }}" data-sched-card="{{ $day }}">
                    <div class="pf-day-card-head">
                        <div class="pf-day-title-wrap">
                            <h3 class="pf-day-title">{{ $day }}</h3>
                            @if($isToday)
                                <span class="pf-pill pf-pill-brand">Today</span>
                            @endif
                        </div>
                        <span class="pf-card-sub">{{ $items->count() }} {{ \Illuminate\Support\Str::plural('class', $items->count()) }}</span>
                    </div>

                    @if($items->isEmpty())
                        <p class="pf-card-sub" style="margin:0;">No scheduled classes.</p>
                    @else
                        <div class="pf-day-slot-list">
                            @foreach($items as $slot)
                                @php
                                    $subj = $slot->subject ?? null;
                                    $startCarbon = !empty($slot->start_time) ? \Carbon\Carbon::parse($slot->start_time, 'Asia/Manila') : null;
                                    $endCarbon = !empty($slot->end_time) ? \Carbon\Carbon::parse($slot->end_time, 'Asia/Manila') : null;
                                    $startStr = $startCarbon ? $startCarbon->format('g:i A') : 'TBA';
                                    $endStr = $endCarbon ? $endCarbon->format('g:i A') : '';
                                    $timeLabel = $endStr ? ($startStr . ' – ' . $endStr) : $startStr;
                                    $roomLabel = trim((string) ($slot->room ?? $subj?->room ?? '')) ?: 'Room TBA';
                                    $instructor = $subj?->instructorUser?->name ?? $subj?->instructor ?? 'Faculty TBA';

                                    $slotState = '';
                                    if ($isToday && $startCarbon && $endCarbon) {
                                        $sMin = ($startCarbon->hour * 60) + $startCarbon->minute;
                                        $eMin = ($endCarbon->hour * 60) + $endCarbon->minute;
                                        if ($nowMinutes >= $sMin && $nowMinutes <= $eMin) {
                                            $slotState = 'live';
                                        } elseif (!$nextMarked && $sMin > $nowMinutes) {
                                            $slotState = 'next';
                                            $nextMarked = true;
                                        }
                                    }
                                @endphp
                                <div class="pf-day-slot {{ $slotState === 'live' ? 'is-live' : ($slotState === 'next' ? 'is-next' : '') }}">
                                    <div class="pf-day-slot-top">
                                        <div style="display:flex;align-items:center;gap:6px;">
                                            <span class="pf-subject-code">{{ $subj?->code ?? 'SUBJ' }}</span>
                                            @if($slotState === 'live')
                                                <span class="pf-pill pf-pill-emerald" style="padding:1px 7px;font-size:0.75rem;">In progress</span>
                                            @elseif($slotState === 'next')
                                                <span class="pf-pill pf-pill-brand" style="padding:1px 7px;font-size:0.75rem;">Up next</span>
                                            @endif
                                        </div>
                                        <span class="pf-card-sub">{{ $roomLabel }}</span>
                                    </div>
                                    <div class="pf-day-slot-name">{{ $subj?->name ?? 'Assigned Subject' }}</div>
                                    <div class="pf-day-slot-meta">{{ $timeLabel }} · {{ $instructor }}</div>
                                </div>
                            @endforeach
                        </div>
                    @endif
                </section>
            @endforeach
        </div>
    @endif
</div>
<script @cspNonce>
document.addEventListener('DOMContentLoaded', () => {
    const pills = document.querySelectorAll('[data-sched-day]');
    const cards = document.querySelectorAll('[data-sched-card]');
    if (!pills.length || !cards.length) return;
    pills.forEach(btn => {
        btn.addEventListener('click', () => {
            const target = btn.dataset.schedDay;
            pills.forEach(p => p.classList.toggle('active', p === btn));
            cards.forEach(c => {
                c.hidden = target !== 'all' && c.dataset.schedCard !== target;
            });
        });
    });
});
</script>
@endsection
