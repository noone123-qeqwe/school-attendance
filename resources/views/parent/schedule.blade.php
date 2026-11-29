@extends('layouts.app')
@section('page-title', 'Class Schedule')

@section('content')
@php
    $todayName = now('Asia/Manila')->format('l');
    $baseDays = ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday'];
    $visibleDays = $baseDays;
    foreach (['Saturday', 'Sunday'] as $wknd) {
        if (!empty($weeklySchedule[$wknd]) && $weeklySchedule[$wknd]->isNotEmpty()) {
            $visibleDays[] = $wknd;
        }
    }
    $courseCode = trim((string) ($selectedChild?->course ?: 'Student'));
    $sectionText = trim((string) ($selectedChild?->section ?: ''));
    $sectionLabel = $sectionText !== '' ? trim($courseCode . ' ' . $sectionText) : $courseCode;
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
    @else
        <div class="pf-filter-row">
            <p class="pf-card-sub" style="margin:0;font-size:12.5px;">
                Weekly timetable for <strong style="color:var(--pf-text);">{{ $selectedChild->name }}</strong> ({{ $sectionLabel }}).
            </p>
            @if($children->count() > 1)
                <button type="button" class="pf-btn pf-btn-ghost is-sm d-md-none" data-open-child-picker>
                    Switch Child
                </button>
            @endif
        </div>

        <div class="pf-schedule-grid">
            @foreach($visibleDays as $day)
                @php
                    $items = $weeklySchedule[$day] ?? collect();
                    $isToday = strcasecmp($day, $todayName) === 0;
                @endphp
                <section class="pf-day-card {{ $isToday ? 'is-today' : '' }}">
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
                                    $startStr = !empty($slot->start_time) ? \Carbon\Carbon::parse($slot->start_time)->format('g:i A') : 'TBA';
                                    $endStr = !empty($slot->end_time) ? \Carbon\Carbon::parse($slot->end_time)->format('g:i A') : '';
                                    $timeLabel = $endStr ? ($startStr . ' – ' . $endStr) : $startStr;
                                    $roomLabel = trim((string) ($slot->room ?? $subj?->room ?? '')) ?: 'Room TBA';
                                    $instructor = $subj?->instructorUser?->name ?? $subj?->instructor ?? 'Faculty TBA';
                                @endphp
                                <div class="pf-day-slot">
                                    <div class="pf-day-slot-top">
                                        <span class="pf-subject-code">{{ $subj?->code ?? 'SUBJ' }}</span>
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
@endsection
