@extends('layouts.app')
@section('portal-title', 'Classes & Schedule')
@section('page-title', 'Classes & Schedule')

@push('styles')
    <link rel="stylesheet" href="{{ asset('css/student-classes.css') }}?v={{ filemtime(public_path('css/student-classes.css')) }}">
@endpush

@section('content')
@php
    $user = $user ?? auth()->user();
    $todayName = now()->format('l');
    $shortDayMap = [
        'Monday' => 'Mon', 'Tuesday' => 'Tue', 'Wednesday' => 'Wed',
        'Thursday' => 'Thu', 'Friday' => 'Fri', 'Saturday' => 'Sat', 'Sunday' => 'Sun',
    ];
    $dayOrder = ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'];

    $toMinutes = function ($time): ?int {
        if (!$time) {
            return null;
        }
        $at = \Carbon\Carbon::parse($time);

        return $at->hour * 60 + $at->minute;
    };

    $coursesData = [];
    $hasWeekend = false;

    foreach ($subjects as $subject) {
        $slots = collect($subject->schedules ?? []);
        $rawDays = array_values(array_intersect($dayOrder, $slots->pluck('day')->filter()->unique()->values()->all()));
        if (array_intersect(['Saturday', 'Sunday'], $rawDays)) {
            $hasWeekend = true;
        }
        $instructor = $subject->instructorUser?->name ?? $subject->instructor ?? 'No teacher yet';
        $units = (float) ($subject->units ?: 3.0);
        $unitsText = fmod($units, 1.0) === 0.0 ? (string) (int) $units : number_format($units, 1);
        $attInfo = ($subjectAttendanceMap ?? [])[$subject->code] ?? ['count' => 0, 'total' => 0, 'recent' => []];

        $slotList = $slots->sortBy(function ($s) use ($dayOrder) {
            $dayIndex = array_search((string) $s->day, $dayOrder, true);
            return sprintf('%02d-%s', $dayIndex === false ? 99 : $dayIndex, (string) ($s->start_time ?? '99:99:99'));
        })->map(function ($s) use ($shortDayMap, $toMinutes) {
            $day = trim((string) ($s->day ?? ''));
            $startTime = $s->start_time ? \Carbon\Carbon::parse($s->start_time)->format('g:i A') : '';
            $endTime = $s->end_time ? \Carbon\Carbon::parse($s->end_time)->format('g:i A') : '';
            $r = trim((string) ($s->room ?? ''));
            return [
                'day' => $day,
                'short_day' => $day !== '' ? ($shortDayMap[$day] ?? substr($day, 0, 3)) : 'Day TBA',
                'start_time' => $startTime !== '' ? $startTime : 'TBA',
                'end_time' => $endTime,
                'time_range' => $startTime !== '' && $endTime !== ''
                    ? $startTime . ' – ' . $endTime
                    : ($startTime !== '' ? 'Starts ' . $startTime : ($endTime !== '' ? 'Ends ' . $endTime : 'Time TBA')),
                'sort_time' => (string) ($s->start_time ?? '99:99:99'),
                'room' => ($r !== '' && strtoupper($r) !== 'TBA') ? $r : 'Room TBA',
                'start_min' => $toMinutes($s->start_time),
                'end_min' => $toMinutes($s->end_time),
            ];
        })->values()->all();

        // Days with the same time and room become one line: "Mon, Wed" or "Mon – Fri".
        $slotGroups = collect($slotList)
            ->groupBy(fn ($slot) => $slot['time_range'] . '|' . $slot['room'])
            ->map(function ($same) use ($dayOrder, $shortDayMap) {
                $days = array_values(array_intersect($dayOrder, $same->pluck('day')->all()));
                $indexes = array_map(fn ($day) => array_search($day, $dayOrder, true), $days);
                $inARow = count($days) >= 3 && end($indexes) - $indexes[0] === count($days) - 1;
                $names = array_map(fn ($day) => $shortDayMap[$day], $days);

                return [
                    'days' => match (true) {
                        $names === [] => 'Day TBA',
                        count($names) === 7 => 'Every day',
                        $inARow => $names[0] . ' – ' . end($names),
                        default => implode(', ', $names),
                    },
                    'time_range' => $same[0]['time_range'],
                    'room' => $same[0]['room'],
                ];
            })->values()->all();

        $section = (string) ($subject->section ?: ($user->section ?: 'Unassigned'));
        $searchText = strtolower(implode(' ', array_filter([
            (string) $subject->code,
            (string) $subject->name,
            (string) $instructor,
            'section ' . $section,
            implode(' ', array_column($slotList, 'room')),
        ])));

        $coursesData[] = [
            'id' => $subject->id,
            'code' => (string) $subject->code,
            'name' => (string) $subject->name,
            'instructor' => $instructor,
            'section' => $section,
            'units' => $unitsText,
            'raw_days' => $rawDays,
            'is_today' => in_array($todayName, $rawDays, true),
            'search_text' => $searchText,
            'slots' => $slotList,
            'slot_groups' => $slotGroups,
            'credited_count' => (int) ($attInfo['count'] ?? 0),
            'attendance_record_count' => (int) ($attInfo['total'] ?? 0),
            'recent_records' => $attInfo['recent'] ?? [],
        ];
    }

    $weekColumns = $hasWeekend
        ? ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday']
        : ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday'];

    $meetings = collect($coursesData)->flatMap(fn ($c) => collect($c['slots'])->map(fn ($slot) => $c + ['slot' => $slot]));
    $todayClasses = $meetings->where('slot.day', $todayName)->sortBy('slot.sort_time')->values();
    $nextClass = null;
    if ($todayClasses->isEmpty()) {
        for ($ahead = 1; $ahead <= 6 && !$nextClass; $ahead++) {
            $nextClass = $meetings->where('slot.day', now()->addDays($ahead)->format('l'))->sortBy('slot.sort_time')->first();
        }
    }

    // The timetable covers whole hours, from the first class to the last one.
    $timed = $meetings->filter(fn ($m) => $m['slot']['start_min'] !== null && $m['slot']['end_min'] !== null && $m['slot']['end_min'] > $m['slot']['start_min']);
    $firstHour = $timed->isNotEmpty() ? intdiv((int) $timed->min('slot.start_min'), 60) : 7;
    $lastHour = $timed->isNotEmpty() ? (int) ceil($timed->max('slot.end_min') / 60) : 17;

    $subtitleMeta = collect([
        $user->course,
        $user->year_level ? 'Year ' . $user->year_level : null,
        $user->semester ? 'Semester ' . $user->semester : null,
    ])->filter()->implode(' · ');
@endphp

<div class="sf-classes-page">
    @include('partials.missing-section-notice')

    <header class="sf-page-head">
        <div>
            <h1 data-same-title>Classes &amp; Schedule</h1>
            @if($subtitleMeta !== '')<p>{{ $subtitleMeta }}</p>@endif
        </div>
        @if(!empty($hasActiveAssistantAssignment))
            <div class="sf-page-actions">
                <a href="{{ route('student-assistant.classes') }}" class="sf-btn sf-btn-secondary sf-mobile-only">Student Assistant</a>
            </div>
        @endif
    </header>

    {{-- Today --}}
    @if(count($coursesData) > 0)
        <section class="sf-card sf-today" aria-labelledby="sfTodayTitle">
            <div class="sf-today-head">
                <h2 id="sfTodayTitle">Today</h2>
                <span>{{ now()->format('l, F j') }}</span>
            </div>
            @if($todayClasses->isNotEmpty())
                <ol class="sf-today-list" id="sfTodayList" data-now-minutes="{{ now()->hour * 60 + now()->minute }}">
                    @foreach($todayClasses as $item)
                        <li data-start="{{ $item['slot']['start_min'] }}" data-end="{{ $item['slot']['end_min'] }}">
                            <button type="button" data-course-code="{{ $item['code'] }}">
                                <span class="sf-today-time">{{ $item['slot']['start_time'] ?: 'Time TBA' }}@if($item['slot']['end_time'])<small>to {{ $item['slot']['end_time'] }}</small>@endif</span>
                                <span class="sf-today-copy"><strong>{{ $item['name'] }}</strong><small>{{ $item['code'] }} · {{ $item['slot']['room'] }}</small></span>
                                <span class="sf-today-state"></span>
                            </button>
                        </li>
                    @endforeach
                </ol>
            @else
                <p class="sf-today-none">No classes today.@if($nextClass) Next is <strong>{{ $nextClass['name'] }}</strong> on {{ $nextClass['slot']['day'] }}{{ $nextClass['slot']['start_time'] ? ' at ' . $nextClass['slot']['start_time'] : '' }}.@endif</p>
            @endif
        </section>
    @endif

    {{-- View, day and search --}}
    <div class="sf-toolbar sf-classes-toolbar">
        <div class="sf-segmented" role="group" aria-label="Classes layout mode">
            <button type="button" class="sf-segmented-btn active" id="sfClassesViewListBtn" data-classes-view="list" aria-pressed="true">Classes</button>
            <button type="button" class="sf-segmented-btn" id="sfClassesViewGridBtn" data-classes-view="weekly" aria-pressed="false">Weekly</button>
        </div>
        <div class="sf-filter-pills" role="group" aria-label="Filter by day">
            <button type="button" class="sf-filter-pill active" data-day-filter="all" aria-pressed="true">All</button>
            @foreach($weekColumns as $dayName)
                <button type="button" class="sf-filter-pill {{ $dayName === $todayName ? 'is-today' : '' }}" data-day-filter="{{ $dayName }}" aria-pressed="false" aria-label="{{ $dayName }}{{ $dayName === $todayName ? ', today' : '' }}">{{ $shortDayMap[$dayName] }}</button>
            @endforeach
        </div>
        <div class="sf-search-wrap">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="11" cy="11" r="8"/><path d="m21 21-4.3-4.3"/></svg>
            <input type="search" id="scheduleSearchInput" class="sf-input" placeholder="Search class, teacher or room" aria-label="Search class, teacher or room">
        </div>
    </div>

    <div class="sf-classes-section-head">
        <h2>My classes</h2>
        <span class="sf-classes-result-count" id="sfClassesResultCount" role="status" aria-live="polite" aria-atomic="true">
            {{ count($coursesData) }} {{ count($coursesData) === 1 ? 'class' : 'classes' }}
        </span>
    </div>

    {{-- Course cards: the same on phones and computers --}}
    <section class="sf-course-cards" id="sfClassesListPanel" aria-label="Enrolled classes list">
        @forelse($coursesData as $course)
            @php
                $attTotal = $course['attendance_record_count'];
                $attShare = $attTotal > 0 ? (int) round(min($course['credited_count'], $attTotal) / $attTotal * 100) : 0;
            @endphp
            <button type="button"
                 class="sf-course-row"
                 data-course-code="{{ $course['code'] }}"
                 data-days="{{ implode(',', $course['raw_days']) }}"
                 data-search="{{ $course['search_text'] }}">
                <span class="sf-course-card-top">
                    <span class="sf-code-chip is-rose">{{ $course['code'] }}</span>
                    <span class="sf-course-units">{{ $course['units'] }} {{ $course['units'] === '1' ? 'unit' : 'units' }}</span>
                    @if($course['is_today'])<span class="sf-pill is-emerald">Today</span>@endif
                </span>
                <strong class="sf-course-card-title">{{ $course['name'] }}</strong>
                <span class="sf-course-card-meta">{{ $course['instructor'] }} · {{ $course['section'] === 'Unassigned' ? 'Section TBA' : 'Section ' . $course['section'] }}</span>
                <span class="sf-course-meetings">
                    @forelse($course['slot_groups'] as $group)
                        <span class="sf-course-meeting-line">
                            <span class="sf-course-meeting-day">{{ $group['days'] }}</span>
                            <span>{{ $group['time_range'] }}</span>
                            <span class="sf-course-meeting-room">{{ $group['room'] }}</span>
                        </span>
                    @empty
                        <span class="sf-course-meeting-tba">Schedule to be announced</span>
                    @endforelse
                </span>
                <span class="sf-course-attendance">
                    @if($attTotal > 0)
                        <span class="sf-course-attendance-bar" aria-hidden="true"><span class="{{ \App\Support\AttendanceRate::pick($attShare, '', 'is-warn', 'is-bad') }}" style="width:{{ $attShare }}%"></span></span>
                        <span>{{ $course['credited_count'] }} of {{ $attTotal }} attended or excused</span>
                    @else
                        <span>No attendance yet</span>
                    @endif
                </span>
            </button>
        @empty
            <div class="sf-card sf-empty-state">
                <h3>No enrolled classes</h3>
                <p>You are currently not registered for any classes this semester.</p>
            </div>
        @endforelse
        <div class="sf-card sf-empty-state" id="sfListFilterEmpty" hidden>
            <h3>No matching classes</h3>
            <p>Try another day, or search for another code, room, or teacher.</p>
        </div>
    </section>

    {{-- Weekly timetable: by the hour on computers, day by day on smaller screens --}}
    <section class="sf-weekly-grid" id="sfClassesWeeklyPanel" aria-label="Weekly schedule grid" style="--hours:{{ $lastHour - $firstHour }}" hidden>
        <div class="sf-week-hours" aria-hidden="true">
            @for($hour = $firstHour; $hour < $lastHour; $hour++)
                <span>{{ \Carbon\Carbon::createFromTime($hour)->format('g A') }}</span>
            @endfor
        </div>
        @foreach($weekColumns as $dayCol)
            @php
                $dayItems = $meetings->where('slot.day', $dayCol)->sortBy('slot.sort_time')->values();
                // Classes at the same time sit side by side.
                $lanes = [];
                $placed = [];
                foreach ($dayItems as $i => $item) {
                    $start = $item['slot']['start_min'];
                    if ($start === null || !$item['slot']['end_min'] || $item['slot']['end_min'] <= $start) {
                        $placed[$i] = null;
                        continue;
                    }
                    $lane = 0;
                    while (isset($lanes[$lane]) && $lanes[$lane] > $start) {
                        $lane++;
                    }
                    $lanes[$lane] = $item['slot']['end_min'];
                    $placed[$i] = $lane;
                }
                $laneCount = max(1, count($lanes));
            @endphp
            <div class="sf-week-col {{ $dayCol === $todayName ? 'is-today' : '' }} {{ $dayItems->isEmpty() ? 'is-free' : '' }}" data-week-col="{{ $dayCol }}">
                <div class="sf-week-col-head">
                    <strong>{{ $dayCol }}</strong>
                    @if($dayCol === $todayName)<span>Today</span>@endif
                </div>
                <div class="sf-week-col-body">
                    @forelse($dayItems as $i => $item)
                        <button type="button"
                                class="sf-week-card {{ $placed[$i] === null ? 'is-untimed' : '' }}"
                                data-course-code="{{ $item['code'] }}"
                                data-days="{{ $dayCol }}"
                                data-search="{{ strtolower($item['code'] . ' ' . $item['name'] . ' ' . $item['instructor'] . ' ' . $item['slot']['room']) }}"
                                @if($placed[$i] !== null) style="--from:{{ round($item['slot']['start_min'] / 60 - $firstHour, 3) }};--long:{{ round(($item['slot']['end_min'] - $item['slot']['start_min']) / 60, 3) }};--lane:{{ $placed[$i] }};--lanes:{{ $laneCount }}" @endif>
                            <span class="sf-week-card-meta">{{ $item['slot']['time_range'] }}</span>
                            <span class="sf-week-card-title">{{ $item['name'] }}</span>
                            <span class="sf-week-card-code">{{ $item['code'] }} · {{ $item['slot']['room'] }}</span>
                        </button>
                    @empty
                        <p class="sf-week-free">No classes</p>
                    @endforelse
                </div>
            </div>
        @endforeach
        <div class="sf-card sf-empty-state" id="sfWeeklyFilterEmpty" hidden>
            <h3>No matching classes in weekly grid</h3>
            <p>Try another day, or search for another code, room, or teacher.</p>
        </div>
        <div class="sf-card sf-empty-state" id="sfWeeklyNoSchedule" hidden>
            <h3>No scheduled meeting times yet</h3>
            <p>Classes with a confirmed timetable will appear here.</p>
        </div>
    </section>
</div>

{{-- Desktop Slide-Over Course Detail Drawer --}}
<div class="sf-drawer-backdrop" id="sfCourseDrawerBackdrop"></div>
<div class="sf-drawer" id="sfCourseDrawer" role="dialog" aria-modal="true" aria-hidden="true" aria-labelledby="sfDrawerTitle">
    <div class="sf-drawer-head">
        <div style="display:flex;align-items:center;gap:8px;">
            <span class="sf-code-chip is-rose" id="sfDrawerCode">CODE</span>
            <span class="sf-pill" id="sfDrawerUnits">3 units</span>
        </div>
        <button type="button" class="sf-modal-close" id="sfDrawerCloseBtn" aria-label="Close class details">
            <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M18 6 6 18"/><path d="m6 6 12 12"/></svg>
        </button>
    </div>
    <div class="sf-drawer-body">
        <div>
            <h2 id="sfDrawerTitle" style="margin:0 0 4px;font-size:1.125rem;font-weight:700;color:var(--sf-text);">Class Title</h2>
            <div id="sfDrawerInstructor" style="font-size:0.78125rem;color:var(--sf-text-secondary);">Teacher</div>
        </div>

        <div class="sf-drawer-info-grid">
            <div class="sf-info-tile sf-course-detail-schedule">
                <small>Schedule</small>
                <div class="sf-course-meetings" id="sfDrawerSchedule"></div>
            </div>
            <div class="sf-info-tile">
                <small>Section</small>
                <strong id="sfDrawerSection">Section TBA</strong>
                <span id="sfDrawerAttendance">No attendance yet</span>
            </div>
        </div>

        <div style="display:grid;grid-template-columns:1fr 1fr;gap:8px;">
            <a data-course-checkin {{ app(\App\Services\AttendanceWindow::class)->link('*', route('mobile.scan', ['open_scanner' => 1])) }} class="sf-btn sf-btn-primary">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect width="5" height="5" x="3" y="3" rx="1"/><rect width="5" height="5" x="16" y="3" rx="1"/><rect width="5" height="5" x="3" y="16" rx="1"/><path d="M21 16h-3a2 2 0 0 0-2 2v3"/></svg>
                <span>Scan QR</span>
            </a>
            <a data-course-checkin {{ app(\App\Services\AttendanceWindow::class)->link('*', route('mobile.scan', ['open_code' => 1])) }} class="sf-btn sf-btn-secondary">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><line x1="4" x2="20" y1="9" y2="9"/><line x1="4" x2="20" y1="15" y2="15"/><line x1="10" x2="8" y1="3" y2="21"/><line x1="16" x2="14" y1="3" y2="21"/></svg>
                <span>Enter code</span>
            </a>
        </div>
        <p class="aw-reason" data-course-checkin data-aw-reason="*"></p>

        <div>
            <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:8px;">
                <span style="font-size:0.75rem;font-weight:600;color:var(--sf-text-secondary);" id="sfDrawerLogsHeading">Recent attendance</span>
                <a href="{{ route('student.calendar') }}" id="sfDrawerAllLogsLink" class="sf-link">View in calendar →</a>
            </div>
            <div id="sfDrawerLogsList" style="display:flex;flex-direction:column;gap:7px;"></div>
        </div>
    </div>
</div>

{{-- Mobile Centered Course Detail Modal + Signature Circular Bottom Close Button --}}
<div class="sf-modal-backdrop" id="sfMobileCourseModal" role="dialog" aria-modal="true" aria-hidden="true" aria-labelledby="sfMobCourseTitle">
    <div class="sf-modal-card">
        <div class="sf-modal-head">
            <div style="min-width:0;">
                <div style="display:flex;align-items:center;gap:6px;margin-bottom:5px;">
                    <span class="sf-code-chip is-rose" id="sfMobCourseCode">CODE</span>
                    <span class="sf-pill" id="sfMobCourseUnits">3 units</span>
                </div>
                <h3 id="sfMobCourseTitle">Class Title</h3>
                <p id="sfMobCourseInstructor">Teacher</p>
            </div>
        </div>
        <div class="sf-modal-body" style="display:flex;flex-direction:column;gap:12px;">
            <div class="sf-drawer-info-grid">
                <div class="sf-info-tile">
                    <small>Schedule</small>
                    <div class="sf-course-meetings" id="sfMobCourseSchedule"></div>
                </div>
                <div class="sf-info-tile">
                    <small>Section</small>
                    <strong id="sfMobCourseSection">Section TBA</strong>
                    <span id="sfMobCourseAttendance">No attendance yet</span>
                </div>
            </div>
            <div style="display:grid;grid-template-columns:1fr 1fr;gap:8px;">
                <a data-course-checkin {{ app(\App\Services\AttendanceWindow::class)->link('*', route('mobile.scan', ['open_scanner' => 1])) }} class="sf-btn sf-btn-primary">Scan QR</a>
                <a data-course-checkin {{ app(\App\Services\AttendanceWindow::class)->link('*', route('mobile.scan', ['open_code' => 1])) }} class="sf-btn sf-btn-secondary">Enter code</a>
            </div>
            <p class="aw-reason" data-course-checkin data-aw-reason="*"></p>
            <div style="display:flex;align-items:center;justify-content:space-between;">
                <span style="font-size:0.75rem;font-weight:600;color:var(--sf-text-secondary);">Recent attendance</span>
                <a href="{{ route('student.calendar') }}" id="sfMobCourseAllLogsLink" class="sf-link">View in calendar →</a>
            </div>
            <div id="sfMobCourseLogs" style="display:flex;flex-direction:column;gap:6px;"></div>
        </div>
    </div>
    <button type="button" class="sf-modal-circle-close" data-close-modal="sfMobileCourseModal" aria-label="Close class details">
        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M18 6 6 18"/><path d="m6 6 12 12"/></svg>
    </button>
</div>
@endsection

@section('scripts')
<script @cspNonce>
(function () {
    'use strict';
    const courses = @json($coursesData);
    const byCode = Object.fromEntries(courses.map((c) => [c.code, c]));
    const calendarBaseUrl = @json(route('student.calendar'));

    let activeDay = 'all';
    const searchInput = document.getElementById('scheduleSearchInput');
    const dayBtns = document.querySelectorAll('[data-day-filter]');
    const listRows = Array.from(document.querySelectorAll('.sf-course-row'));
    const weekCards = Array.from(document.querySelectorAll('.sf-week-card'));
    const resultCount = document.getElementById('sfClassesResultCount');

    // View mode switcher (List | Weekly Grid)
    const listPanel = document.getElementById('sfClassesListPanel');
    const weeklyPanel = document.getElementById('sfClassesWeeklyPanel');
    const listBtn = document.getElementById('sfClassesViewListBtn');
    const gridBtn = document.getElementById('sfClassesViewGridBtn');

    function setClassesView(mode) {
        const isWeekly = mode === 'weekly';
        if (listPanel) listPanel.hidden = isWeekly;
        if (weeklyPanel) weeklyPanel.hidden = !isWeekly;
        if (listBtn) {
            listBtn.classList.toggle('active', !isWeekly);
            listBtn.setAttribute('aria-pressed', !isWeekly ? 'true' : 'false');
        }
        if (gridBtn) {
            gridBtn.classList.toggle('active', isWeekly);
            gridBtn.setAttribute('aria-pressed', isWeekly ? 'true' : 'false');
        }
        try { localStorage.setItem('sfClassesView', isWeekly ? 'weekly' : 'list'); } catch (e) {}
        applyFilter();
    }

    listBtn?.addEventListener('click', () => setClassesView('list'));
    gridBtn?.addEventListener('click', () => setClassesView('weekly'));

    const urlParams = new URLSearchParams(window.location.search);
    const urlView = urlParams.get('view');
    try {
        const saved = localStorage.getItem('sfClassesView');
        if (urlView === 'weekly' || urlView === 'list') setClassesView(urlView);
        else if (saved === 'weekly') setClassesView('weekly');
    } catch (e) {}

    // Filter engine
    function applyFilter() {
        const q = (searchInput?.value || '').trim().toLowerCase();
        let listVisible = 0;

        listRows.forEach((row) => {
            const days = (row.dataset.days || '').split(',');
            const matchDay = activeDay === 'all' || days.includes(activeDay);
            const matchQ = !q || (row.dataset.search || '').includes(q);
            const ok = matchDay && matchQ;
            row.hidden = !ok;
            if (ok) listVisible++;
        });

        let weekVisible = 0;
        weekCards.forEach((card) => {
            const days = (card.dataset.days || '').split(',');
            const matchDay = activeDay === 'all' || days.includes(activeDay);
            const matchQ = !q || (card.dataset.search || '').includes(q);
            const ok = matchDay && matchQ;
            card.hidden = !ok;
            if (ok) weekVisible++;
        });

        const listEmpty = document.getElementById('sfListFilterEmpty');
        if (listEmpty) listEmpty.hidden = listRows.length === 0 || listVisible > 0;
        const weeklyEmpty = document.getElementById('sfWeeklyFilterEmpty');
        const weeklyNoSchedule = document.getElementById('sfWeeklyNoSchedule');
        if (weeklyEmpty) {
            const showWeeklyEmpty = weekCards.length > 0 && weekVisible === 0;
            weeklyEmpty.hidden = !showWeeklyEmpty;
            if (weeklyNoSchedule) weeklyNoSchedule.hidden = courses.length === 0 || weekCards.length > 0;
            const noColumns = showWeeklyEmpty || (courses.length > 0 && weekCards.length === 0);
            document.querySelectorAll('[data-week-col]').forEach((col) => {
                col.hidden = noColumns || (activeDay !== 'all' && col.dataset.weekCol !== activeDay);
            });
            const hours = document.querySelector('.sf-week-hours');
            if (hours) hours.hidden = noColumns;
        }

        const useWeeklyCount = weeklyPanel && !weeklyPanel.hidden;
        const visibleCount = useWeeklyCount ? weekVisible : listVisible;
        const noun = useWeeklyCount ? ['meeting', 'meetings'] : ['class', 'classes'];
        if (resultCount) resultCount.textContent = visibleCount + ' ' + noun[visibleCount === 1 ? 0 : 1];
    }

    dayBtns.forEach((btn) => {
        btn.addEventListener('click', () => {
            activeDay = btn.getAttribute('data-day-filter') || 'all';
            dayBtns.forEach((b) => {
                const isActive = b === btn;
                b.classList.toggle('active', isActive);
                b.setAttribute('aria-pressed', isActive ? 'true' : 'false');
            });
            applyFilter();
        });
    });
    searchInput?.addEventListener('input', applyFilter);

    // Mark which of today's classes is on now, next, or done. The school's clock is used, not the device's.
    const todayList = document.getElementById('sfTodayList');
    if (todayList) {
        const openedAt = Date.now();
        const minutesAtOpen = Number(todayList.dataset.nowMinutes);
        const updateToday = () => {
            const now = minutesAtOpen + (Date.now() - openedAt) / 60000;
            let nextFound = false;
            todayList.querySelectorAll('[data-start]').forEach((item) => {
                const start = item.dataset.start === '' ? null : Number(item.dataset.start);
                const end = item.dataset.end === '' ? null : Number(item.dataset.end);
                const label = item.querySelector('.sf-today-state');
                let state = '';
                if (start !== null && now < start) { state = nextFound ? 'later' : 'next'; nextFound = true; }
                else if (start !== null && end !== null && end > start) state = now < end ? 'now' : 'done';
                item.dataset.state = state;
                if (label) label.textContent = { now: 'Now', next: 'Next', later: 'Later', done: 'Done' }[state] || '';
            });
        };
        updateToday();
        setInterval(updateToday, 30000);
    }

    // Course Detail Drawer / Mobile Modal
    const drawer = document.getElementById('sfCourseDrawer');
    const drawerBackdrop = document.getElementById('sfCourseDrawerBackdrop');
    let drawerPrevFocus = null;

    function renderLogNodes(container, records) {
        container.replaceChildren();
        if (!records || !records.length) {
            const empty = document.createElement('div');
            empty.style.cssText = 'padding:14px;border-radius:10px;border:1px dashed var(--sf-border-strong);color:var(--sf-text-muted);font-size:0.75rem;text-align:center;';
            empty.textContent = 'No check-ins recorded for this class yet.';
            container.appendChild(empty);
            return;
        }
        records.forEach((rec) => {
            const row = document.createElement('div');
            row.style.cssText = 'display:flex;align-items:center;justify-content:space-between;gap:8px;padding:9px 11px;border-radius:9px;background:var(--sf-surface-2);border:1px solid var(--sf-border);font-size:0.75rem;';
            const left = document.createElement('div');
            left.className = 'sf-mono';
            left.style.color = 'var(--sf-text-soft)';
            const recordTime = rec.time || rec.time_in || '';
            left.textContent = rec.date + (recordTime && recordTime !== '—' ? ' · ' + recordTime : '');
            const pill = document.createElement('span');
            const tone = rec.status === 'Present' ? 'is-emerald' : (rec.status === 'Late' ? 'is-amber' : (rec.status === 'Excused' ? 'is-sky' : 'is-danger'));
            pill.className = 'sf-pill ' + tone;
            pill.textContent = rec.status;
            row.append(left, pill);
            container.appendChild(row);
        });
    }

    function renderScheduleNodes(container, slots) {
        if (!container) return;
        container.replaceChildren();
        if (!slots || !slots.length) {
            const empty = document.createElement('span');
            empty.className = 'sf-course-meeting-tba';
            empty.textContent = 'Schedule to be announced';
            container.appendChild(empty);
            return;
        }

        slots.forEach((slot) => {
            const line = document.createElement('span');
            line.className = 'sf-course-meeting-line';
            const day = document.createElement('span');
            day.className = 'sf-course-meeting-day';
            day.textContent = slot.days || 'Day TBA';
            const time = document.createElement('span');
            time.textContent = slot.time_range || 'Time TBA';
            const room = document.createElement('span');
            room.className = 'sf-course-meeting-room';
            room.textContent = slot.room || 'Room TBA';
            line.append(day, time, room);
            container.appendChild(line);
        });
    }

    function attendanceSummary(course) {
        const credited = Number(course.credited_count) || 0;
        const total = Number(course.attendance_record_count) || 0;
        return total ? credited + ' of ' + total + ' attended or excused' : 'No attendance yet';
    }

    // The pressed class grows into its details, and the details shrink back to it.
    let openedFrom = null;
    const details = () => window.matchMedia('(max-width: 767.98px)').matches
        ? document.querySelector('#sfMobileCourseModal .sf-modal-card') : drawer;
    function openFrom(card) {
        openedFrom = card;
        window.Motion.grow(card, details, () => openCourseDetail(card.getAttribute('data-course-code')));
    }

    function openCourseDetail(code) {
        const course = byCode[code];
        if (!course) return;
        // The check-in buttons follow the schedule of the class that is shown.
        const checkInCode = window.AttendanceWindow?.get(course.code) ? course.code : '*';
        document.querySelectorAll('[data-course-checkin]').forEach((el) => {
            el.dataset[el.dataset.awReason === undefined ? 'aw' : 'awReason'] = checkInCode;
        });
        window.AttendanceWindow?.apply();
        const isMobile = window.matchMedia('(max-width: 767.98px)').matches;

        if (isMobile) {
            document.getElementById('sfMobCourseCode').textContent = course.code;
            document.getElementById('sfMobCourseUnits').textContent = course.units + ' units';
            document.getElementById('sfMobCourseTitle').textContent = course.name;
            document.getElementById('sfMobCourseInstructor').textContent = course.instructor;
            document.getElementById('sfMobCourseSection').textContent = course.section === 'Unassigned' ? 'Section TBA' : ('Section ' + course.section);
            document.getElementById('sfMobCourseAttendance').textContent = attendanceSummary(course);
            renderScheduleNodes(document.getElementById('sfMobCourseSchedule'), course.slot_groups);
            const mobLogsLink = document.getElementById('sfMobCourseAllLogsLink');
            if (mobLogsLink) mobLogsLink.href = calendarBaseUrl + '?q=' + encodeURIComponent(course.code) + '#attendance-records';
            renderLogNodes(document.getElementById('sfMobCourseLogs'), course.recent_records);
            window.openSfModal?.('sfMobileCourseModal');
            return;
        }

        drawerPrevFocus = document.activeElement;
        document.getElementById('sfDrawerCode').textContent = course.code;
        document.getElementById('sfDrawerUnits').textContent = course.units + ' units';
        document.getElementById('sfDrawerTitle').textContent = course.name;
        document.getElementById('sfDrawerInstructor').textContent = course.instructor;
        document.getElementById('sfDrawerSection').textContent = course.section === 'Unassigned' ? 'Section TBA' : ('Section ' + course.section);
        document.getElementById('sfDrawerAttendance').textContent = attendanceSummary(course);
        renderScheduleNodes(document.getElementById('sfDrawerSchedule'), course.slot_groups);
        document.getElementById('sfDrawerLogsHeading').textContent = 'Recent attendance (' + course.attendance_record_count + (course.attendance_record_count === 1 ? ' record)' : ' records)');
        const logsLink = document.getElementById('sfDrawerAllLogsLink');
        if (logsLink) logsLink.href = calendarBaseUrl + '?q=' + encodeURIComponent(course.code) + '#attendance-records';
        renderLogNodes(document.getElementById('sfDrawerLogsList'), course.recent_records);

        drawer?.classList.add('open');
        drawer?.setAttribute('aria-hidden', 'false');
        drawerBackdrop?.classList.add('open');
        document.body.style.overflow = 'hidden';
        document.body.classList.add('sf-modal-open');
        window.sfTrapFocus?.(drawer);
        setTimeout(() => document.getElementById('sfDrawerCloseBtn')?.focus({ preventScroll: true }), 40);
    }

    const shrinkBack = (from, close) => {
        const card = openedFrom;
        openedFrom = null;
        window.Motion.grow(card && from, () => card, close);
    };
    // student-frontend.js opens and closes every dialog; this one also shrinks back.
    document.addEventListener('DOMContentLoaded', () => {
        const closeModal = window.closeSfModal;
        window.closeSfModal = (id) => {
            const card = id === 'sfMobileCourseModal' && document.querySelector('#sfMobileCourseModal.open .sf-modal-card');
            if (card) shrinkBack(card, () => closeModal(id));
            else closeModal(id);
        };
    });
    window.closeCourseDrawer = () => {
        if (drawer?.classList.contains('open')) shrinkBack(drawer, closeDrawer);
        else closeDrawer();
    };

    function closeDrawer() {
        const wasOpen = drawer?.classList.contains('open');
        drawer?.classList.remove('open');
        drawer?.setAttribute('aria-hidden', 'true');
        drawerBackdrop?.classList.remove('open');
        window.sfReleaseFocusTrap?.(drawer);
        if (!document.querySelector('.sf-modal-backdrop.open')) {
            document.body.style.overflow = '';
            document.body.classList.remove('sf-modal-open');
        }
        if (wasOpen && drawerPrevFocus && typeof drawerPrevFocus.focus === 'function' && document.contains(drawerPrevFocus)) {
            const prev = drawerPrevFocus;
            setTimeout(() => prev.focus({ preventScroll: true }), 20);
        }
        drawerPrevFocus = null;
    }

    document.getElementById('sfDrawerCloseBtn')?.addEventListener('click', window.closeCourseDrawer);
    drawerBackdrop?.addEventListener('click', window.closeCourseDrawer);

    document.querySelectorAll('[data-course-code]').forEach((el) => {
        el.addEventListener('click', () => openFrom(el));
    });

    // Deep-link from Command Palette (?course=CODE)
    const deepCourse = urlParams.get('course');
    if (deepCourse && byCode[deepCourse]) {
        setTimeout(() => openCourseDetail(deepCourse), 120);
    }
})();
</script>
@endsection
