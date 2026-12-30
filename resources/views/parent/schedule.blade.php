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
                <p class="pf-empty-text">Link a student account to view their weekly class timetable, rooms, and assigned teachers.</p>
                <a class="pf-btn pf-btn-primary" href="{{ route('parent.link.form') }}">Link Student</a>
            </div>
        </section>
    @elseif($totalWeeklySessions === 0)
        @include('parent.partials.child-bar', ['child' => $selectedChild])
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
        @include('parent.partials.child-bar', ['child' => $selectedChild])
        @if($closedToday)
            <p class="pf-note-box" role="note"><i class="bi bi-calendar-x" aria-hidden="true"></i> <span>No classes today: {{ $closedToday->name }}.</span></p>
        @endif

        <div class="pf-filter-row">
            <p class="pf-schedule-sum">
                <span class="d-none d-md-inline"><strong>{{ $selectedChild->name }}</strong> · {{ $sectionLabel }} · </span>{{ count($uniqueSubjectCodes) }} {{ \Illuminate\Support\Str::plural('subject', count($uniqueSubjectCodes)) }}, {{ $totalWeeklySessions }} {{ \Illuminate\Support\Str::plural('class', $totalWeeklySessions) }} a week
            </p>
            <div class="pf-day-jump-pills" role="group" aria-label="Filter schedule by day">
                <button type="button" class="pf-filter-pill active" data-sched-day="all" aria-pressed="true">All</button>
                @foreach($visibleDays as $d)
                    <button type="button" class="pf-filter-pill" data-sched-day="{{ $d }}" aria-pressed="false" aria-label="{{ $d }}{{ $d === $todayName ? ', today' : '' }}">{{ substr($d, 0, 3) }}</button>
                @endforeach
            </div>
        </div>

        <div class="pf-schedule-grid" id="pfScheduleGrid" style="--pf-days: {{ count($visibleDays) }};">
            @foreach($visibleDays as $day)
                @php
                    $items = $weeklySchedule[$day] ?? collect();
                    $isToday = strcasecmp($day, $todayName) === 0;
                    $nextMarked = false;
                @endphp
                <section class="pf-day-card {{ $isToday ? 'is-today' : '' }} {{ $items->isEmpty() ? 'is-free' : '' }}" data-sched-card="{{ $day }}">
                    <div class="pf-day-card-head">
                        <div class="pf-day-title-wrap">
                            <h3 class="pf-day-title">{{ $day }}</h3>
                            @if($isToday)
                                <span class="pf-pill pf-pill-brand">Today</span>
                            @endif
                        </div>
                        <span class="pf-card-sub">{{ $items->isEmpty() ? 'No classes' : $items->count() . ' ' . \Illuminate\Support\Str::plural('class', $items->count()) }}</span>
                    </div>

                    @if($items->isNotEmpty())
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
                                    $instructor = $subj?->instructorUser?->name ?? $subj?->instructor ?? 'No teacher yet';

                                    $slotState = '';
                                    if ($isToday && !$closedToday && $startCarbon && $endCarbon) {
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
                                    <div class="pf-day-slot-time">
                                        <span>{{ $timeLabel }}</span>
                                        @if($slotState === 'live')
                                            <span class="pf-pill pf-pill-emerald">In progress</span>
                                        @elseif($slotState === 'next')
                                            <span class="pf-pill pf-pill-brand">Up next</span>
                                        @endif
                                    </div>
                                    <div class="pf-day-slot-name">{{ $subj?->name ?? 'Assigned Subject' }}</div>
                                    <div class="pf-day-slot-meta"><span>{{ $subj?->code ?? 'SUBJ' }} · {{ $roomLabel }}</span> <span>{{ $instructor }}</span></div>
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
            pills.forEach(p => {
                p.classList.toggle('active', p === btn);
                p.setAttribute('aria-pressed', String(p === btn));
            });
            cards.forEach(c => {
                c.hidden = target !== 'all' && c.dataset.schedCard !== target;
            });
        });
    });
});
</script>
@endsection
