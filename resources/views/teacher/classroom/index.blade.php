@extends('layouts.app')
@php
    $attendanceMode = request('task') === 'attendance';
    $recordsMode = request('task') === 'records';
    $pageHeading = $attendanceMode ? 'Take Attendance' : ($recordsMode ? 'Class Attendance Records' : 'My Classes');
    $summary = $classSummary ?? [
        'total_classes' => $subjects->count(),
        'today_classes' => 0,
        'live_sessions' => 0,
        'unique_students' => 0,
        'overall_rate' => null,
        'today_name' => now('Asia/Manila')->format('l'),
        'years' => $subjects->pluck('year_level')->filter()->unique()->sort()->values()->all(),
        'semesters' => $subjects->pluck('semester')->filter()->unique()->sort()->values()->all(),
    ];
    $dayShort = [
        'Monday' => 'Mon',
        'Tuesday' => 'Tue',
        'Wednesday' => 'Wed',
        'Thursday' => 'Thu',
        'Friday' => 'Fri',
        'Saturday' => 'Sat',
        'Sunday' => 'Sun',
    ];
    $yearList = $summary['years'] ?? [];
    $semList = $summary['semesters'] ?? [];
    $yearRangeLabel = !empty($yearList)
        ? (count($yearList) > 1 ? 'Y' . min($yearList) . '–Y' . max($yearList) : 'Year ' . $yearList[0])
        : 'Assigned';
    $semCountLabel = count($semList) > 1
        ? count($semList) . ' semesters'
        : (!empty($semList) ? 'Semester ' . $semList[0] : 'Active term');
@endphp
@section('portal-title', $pageHeading)
@section('page-title', $pageHeading)

@section('content')
<div class="tf-mc-shell" id="teacherMyClassesRoot">
    {{-- 1. Executive Page Header --}}
    <header class="tf-mc-head">
        <div class="tf-mc-head-copy">
            <h1>{{ $attendanceMode ? 'Take Attendance' : ($recordsMode ? 'Class Attendance Records' : 'My Classes') }}</h1>
            <p>
                {{ $attendanceMode
                    ? 'Select a class below to launch or resume its live QR attendance monitor.'
                    : ($recordsMode
                        ? 'Select a class to inspect, filter, correct, or export attendance logs.'
                        : 'Manage your assigned subjects, monitor student lists, and launch live QR attendance sessions.') }}
            </p>
        </div>
        <div class="tf-mc-head-actions">
            <a href="{{ route('teacher.subjects.create') }}" class="tf-btn tf-btn-primary tf-mc-add-btn">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 12h14"/><path d="M12 5v14"/></svg>
                <span>Add Subject</span>
            </a>
        </div>
    </header>

    {{-- 2. Compact 4-Card Operational Telemetry Strip --}}
    @if($subjects->isNotEmpty() || request()->filled('search'))
        <section class="tf-mc-kpi-strip" aria-label="Classes summary metrics">
            <button type="button" class="tf-mc-kpi is-interactive" data-mc-kpi-scope="all" title="Show all assigned classes">
                <span class="tf-mc-kpi-top">
                    <span class="tf-mc-kpi-label">Assigned Classes</span>
                    <span class="tf-mc-kpi-ico">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M2 3h6a4 4 0 0 1 4 4v14a3 3 0 0 0-3-3H2z"/><path d="M22 3h-6a4 4 0 0 0-4 4v14a3 3 0 0 1 3-3h7z"/></svg>
                    </span>
                </span>
                <span class="tf-mc-kpi-val tf-mono">{{ $summary['total_classes'] }}</span>
                <span class="tf-mc-kpi-sub">{{ $yearRangeLabel }} &middot; {{ $semCountLabel }}</span>
            </button>

            <button type="button" class="tf-mc-kpi is-interactive" data-mc-kpi-scope="today" title="Filter classes scheduled today">
                <span class="tf-mc-kpi-top">
                    <span class="tf-mc-kpi-label">Scheduled Today</span>
                    <span class="tf-mc-kpi-ico is-rose">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect width="18" height="18" x="3" y="4" rx="2"/><path d="M16 2v4"/><path d="M8 2v4"/><path d="M3 10h18"/></svg>
                    </span>
                </span>
                <span class="tf-mc-kpi-val tf-mono">{{ $summary['today_classes'] }}</span>
                <span class="tf-mc-kpi-sub">{{ $summary['today_name'] }} schedule</span>
            </button>

            <div class="tf-mc-kpi">
                <span class="tf-mc-kpi-top">
                    <span class="tf-mc-kpi-label">Enrolled Students</span>
                    <span class="tf-mc-kpi-ico">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M22 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/></svg>
                    </span>
                </span>
                <span class="tf-mc-kpi-val tf-mono">{{ $summary['unique_students'] }}</span>
                <span class="tf-mc-kpi-sub">Across active student lists</span>
            </div>

            @if(($summary['live_sessions'] ?? 0) > 0)
                <button type="button" class="tf-mc-kpi is-interactive is-live-kpi" data-mc-kpi-scope="live" title="Filter classes with an active live QR session">
                    <span class="tf-mc-kpi-top">
                        <span class="tf-mc-kpi-label">Live QR Sessions</span>
                        <span class="tf-mc-kpi-ico is-emerald">
                            <span class="tf-mc-live-dot" aria-hidden="true"></span>
                        </span>
                    </span>
                    <span class="tf-mc-kpi-val tf-mono is-emerald">{{ $summary['live_sessions'] }}</span>
                    <span class="tf-mc-kpi-sub is-emerald">Active right now</span>
                </button>
            @else
                <div class="tf-mc-kpi">
                    <span class="tf-mc-kpi-top">
                        <span class="tf-mc-kpi-label">Overall Attendance</span>
                        <span class="tf-mc-kpi-ico {{ $summary['overall_rate'] !== null ? ($summary['overall_rate'] >= 85 ? 'is-emerald' : ($summary['overall_rate'] >= 75 ? 'is-amber' : 'is-danger')) : '' }}">
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 3v18h18"/><path d="m19 9-5 5-4-4-3 3"/></svg>
                        </span>
                    </span>
                    <span class="tf-mc-kpi-val tf-mono {{ $summary['overall_rate'] !== null ? ($summary['overall_rate'] >= 85 ? 'is-emerald' : ($summary['overall_rate'] >= 75 ? 'is-amber' : 'is-danger')) : '' }}">
                        {{ $summary['overall_rate'] !== null ? $summary['overall_rate'] . '%' : '—' }}
                    </span>
                    <span class="tf-mc-kpi-sub">
                        {{ $summary['overall_rate'] !== null ? 'Across logged classes' : 'No attendance logged yet' }}
                    </span>
                </div>
            @endif
        </section>
    @endif

    {{-- 3. Unified Command Filter, Search, Sort & Layout Bar --}}
    <div class="tf-mc-toolbar-card">
        <div class="tf-mc-toolbar-left">
            {{-- Scope Filter Pills --}}
            <div class="tf-mc-pill-group" role="group" aria-label="Filter classes by schedule">
                <button type="button" class="tf-mc-pill active" data-mc-scope="all" aria-pressed="true">
                    <span>All</span>
                    <span class="tf-mc-pill-count tf-mono">{{ $summary['total_classes'] }}</span>
                </button>
                <button type="button" class="tf-mc-pill" data-mc-scope="today" aria-pressed="false">
                    <span>Today</span>
                    <span class="tf-mc-pill-count tf-mono">{{ $summary['today_classes'] }}</span>
                </button>
                @if(($summary['live_sessions'] ?? 0) > 0)
                    <button type="button" class="tf-mc-pill is-live-pill" data-mc-scope="live" aria-pressed="false">
                        <span class="tf-mc-live-dot" aria-hidden="true"></span>
                        <span>Live</span>
                        <span class="tf-mc-pill-count tf-mono">{{ $summary['live_sessions'] }}</span>
                    </button>
                @endif
            </div>

            {{-- Year Level Filter Pills --}}
            @if(count($yearList) > 1)
                <span class="tf-mc-divider" aria-hidden="true"></span>
                <div class="tf-mc-pill-group" role="group" aria-label="Filter by year level">
                    <button type="button" class="tf-mc-pill is-compact active" data-mc-year="all" aria-pressed="true">All Yrs</button>
                    @foreach($yearList as $yr)
                        <button type="button" class="tf-mc-pill is-compact tf-mono" data-mc-year="{{ $yr }}" aria-pressed="false">Y{{ $yr }}</button>
                    @endforeach
                </div>
            @endif

            {{-- Semester Select --}}
            @if(count($semList) > 1)
                <select id="teacherClassSemFilter" class="tf-mc-select" aria-label="Filter by semester">
                    <option value="all">All Semesters</option>
                    @foreach($semList as $sem)
                        <option value="{{ $sem }}">Semester {{ $sem }}</option>
                    @endforeach
                </select>
            @endif
        </div>

        <div class="tf-mc-toolbar-right">
            <form method="GET" action="{{ route('teacher.classroom.index') }}" class="tf-mc-search-form" id="teacherClassSearchForm" role="search" aria-label="Find one of my classes">
                @if($attendanceMode || $recordsMode)<input type="hidden" name="task" value="{{ request('task') }}">@endif
                <div class="tf-mc-search-wrap">
                    <svg class="tf-mc-search-ico" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="11" cy="11" r="8"/><path d="m21 21-4.3-4.3"/></svg>
                    <input type="search"
                           id="teacherClassSearch"
                           name="search"
                           value="{{ request('search') }}"
                           placeholder="Search code, name, day, room..."
                           class="tf-mc-search-input"
                           aria-label="Filter classes"
                           autocomplete="off">
                    <button type="button" id="teacherClassSearchClear" class="tf-mc-search-clear" aria-label="Clear search" @if(!request()->filled('search')) hidden @endif>&times;</button>
                </div>
            </form>

            <select id="teacherClassSort" class="tf-mc-select" aria-label="Sort classes">
                <option value="smart">Sort: Smart</option>
                <option value="code">Sort: Code (A–Z)</option>
                <option value="year">Sort: Year Level</option>
                <option value="students">Sort: Most Students</option>
                <option value="rate">Sort: Attendance</option>
            </select>

            <div class="tf-mc-view-toggle" role="group" aria-label="Switch layout view">
                <button type="button" class="tf-mc-view-btn active" id="mcViewGridBtn" data-mc-view="grid" aria-pressed="true" title="Card grid view">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect width="7" height="7" x="3" y="3" rx="1"/><rect width="7" height="7" x="14" y="3" rx="1"/><rect width="7" height="7" x="14" y="14" rx="1"/><rect width="7" height="7" x="3" y="14" rx="1"/></svg>
                    <span>Grid</span>
                </button>
                <button type="button" class="tf-mc-view-btn" id="mcViewTableBtn" data-mc-view="table" aria-pressed="false" title="Compact table view">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><line x1="8" x2="21" y1="6" y2="6"/><line x1="8" x2="21" y1="12" y2="12"/><line x1="8" x2="21" y1="18" y2="18"/><line x1="3" x2="3.01" y1="6" y2="6"/><line x1="3" x2="3.01" y1="12" y2="12"/><line x1="3" x2="3.01" y1="18" y2="18"/></svg>
                    <span>Table</span>
                </button>
            </div>
        </div>
    </div>

    {{-- Live Filter Status Bar (shown only when actively filtered) --}}
    <div class="tf-mc-active-bar" id="mcActiveFilterBar" hidden>
        <span id="mcFilterSummaryText">Showing 0 of {{ $summary['total_classes'] }} classes</span>
        <button type="button" class="tf-mc-reset-link" id="mcResetFiltersBtn">Reset filters</button>
    </div>

    @if($subjects->isEmpty())
        <div class="tf-card tf-mc-empty-card">
            <div class="empty-state">
                <i class="bi bi-journal-x" aria-hidden="true"></i>
                <h3>{{ request()->filled('search') ? 'No classes match your search' : 'No Classes Assigned' }}</h3>
                <p style="font-size:13px;max-width:440px;margin:0 auto 14px;">{{ request()->filled('search') ? 'Try another class name or subject code, or clear the search to see all your classes.' : 'Your assigned classes will appear here. Add a subject or contact your school administrator.' }}</p>
                @if(request()->filled('search'))
                    <a href="{{ route('teacher.classroom.index', ($attendanceMode || $recordsMode) ? ['task' => request('task')] : []) }}" class="tf-btn tf-btn-ghost">Clear search</a>
                @else
                    <a href="{{ route('teacher.subjects.create') }}" class="tf-btn tf-btn-primary">Add Subject</a>
                @endif
            </div>
        </div>
    @else
        @php
            $preparedSubjects = $subjects->values()->map(function ($subject, $idx) use ($dayShort, $summary) {
                $activeDays = $subject->schedules->pluck('day')->unique()->values()->all();
                $todaySched = $subject->schedules->first(fn ($sc) => strcasecmp((string) $sc->day, $summary['today_name'] ?? '') === 0);
                $firstSched = $todaySched ?? $subject->schedules->first();
                $dayLabels = array_map(fn ($d) => $dayShort[$d] ?? $d, $activeDays);
                $daysText = !empty($dayLabels) ? implode('/', $dayLabels) : 'Days TBA';

                $roomName = trim((string) ($firstSched?->room ?? $subject->room ?? ''));
                $hasRoom = $roomName !== '' && strtoupper($roomName) !== 'TBA';
                $roomDisplay = $hasRoom ? $roomName : 'Room TBA';

                $timeDisplay = ($firstSched && $firstSched->start_time)
                    ? \Carbon\Carbon::parse($firstSched->start_time)->format('g:i A') . ($firstSched->end_time ? ' – ' . \Carbon\Carbon::parse($firstSched->end_time)->format('g:i A') : '')
                    : 'Schedule TBA';

                $sectionText = $subject->section ? 'Sec ' . $subject->section : 'All Sections';
                $rosterCount = (int) ($subject->roster_count ?? 0);
                $overallRate = $subject->overall_rate;
                $rateTone = $overallRate === null
                    ? 'is-muted'
                    : ($overallRate >= 85 ? 'is-emerald' : ($overallRate >= 75 ? 'is-amber' : 'is-danger'));
                $searchHaystack = strtolower(trim(
                    $subject->code . ' ' . $subject->name . ' ' . $sectionText . ' ' . $roomDisplay . ' ' . $daysText . ' ' . implode(' ', $activeDays) . ' y' . $subject->year_level . ' sem ' . $subject->semester
                ));

                return (object) [
                    'subject' => $subject,
                    'order' => $idx,
                    'daysText' => $daysText,
                    'timeDisplay' => $timeDisplay,
                    'hasRoom' => $hasRoom,
                    'roomDisplay' => $roomDisplay,
                    'sectionText' => $sectionText,
                    'rosterCount' => $rosterCount,
                    'overallRate' => $overallRate,
                    'rateTone' => $rateTone,
                    'isLive' => (bool) ($subject->is_live_session ?? false),
                    'isToday' => (bool) ($subject->is_scheduled_today ?? false),
                    'todayCheckedIn' => (int) ($subject->today_checked_in ?? 0),
                    'searchHaystack' => $searchHaystack,
                ];
            });
        @endphp

        {{-- 4A. Refined 3-Column Desktop Class Card Grid --}}
        <div class="tf-mc-grid" id="classesGrid">
            @foreach($preparedSubjects as $item)
                @php $subject = $item->subject; @endphp
                <article class="tf-mc-card {{ $item->isLive ? 'is-live' : ($item->isToday ? 'is-today' : '') }}"
                         data-mc-item
                         data-order="{{ $item->order }}"
                         data-code="{{ strtolower($subject->code) }}"
                         data-year="{{ (int) $subject->year_level }}"
                         data-sem="{{ (int) $subject->semester }}"
                         data-students="{{ $item->rosterCount }}"
                         data-rate="{{ $item->overallRate !== null ? $item->overallRate : -1 }}"
                         data-today="{{ $item->isToday ? '1' : '0' }}"
                         data-live="{{ $item->isLive ? '1' : '0' }}"
                         data-search="{{ $item->searchHaystack }}">
                    <div class="tf-mc-card-top">
                        <div class="tf-mc-card-badges">
                            <span class="tf-code-pill">{{ $subject->code }}</span>
                            @if($item->isLive)
                                <span class="tf-mc-status-badge is-live">
                                    <span class="tf-mc-live-dot" aria-hidden="true"></span>
                                    <span>Live Now</span>
                                </span>
                            @elseif($item->isToday)
                                <span class="tf-mc-status-badge is-today">Today</span>
                            @endif
                        </div>

                        <div class="tf-mc-card-top-right">
                            <span class="tf-mc-term-tag tf-mono">Y{{ $subject->year_level }} &middot; S{{ $subject->semester }}</span>
                            <div class="tf-mc-menu-wrap">
                                <button type="button"
                                        class="tf-mc-more-btn"
                                        data-mc-menu-btn
                                        aria-haspopup="menu"
                                        aria-expanded="false"
                                        aria-label="More tools for {{ $subject->name }}"
                                        title="Records, student list, CSV export, edit">
                                    <svg viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><circle cx="12" cy="5" r="1.75"/><circle cx="12" cy="12" r="1.75"/><circle cx="12" cy="19" r="1.75"/></svg>
                                </button>
                                <div class="tf-mc-menu" role="menu" hidden>
                                    <a href="{{ route('teacher.classroom.show', ['subjectCode' => $subject->code, 'tab' => 'records']) }}" class="tf-mc-menu-item" role="menuitem">
                                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 3v18h18"/><path d="M18 17V9"/><path d="M13 17V5"/><path d="M8 17v-3"/></svg>
                                        <span>Attendance Records</span>
                                    </a>
                                    <a href="{{ route('teacher.classroom.show', ['subjectCode' => $subject->code, 'tab' => 'roster']) }}" class="tf-mc-menu-item" role="menuitem">
                                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M22 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/></svg>
                                        <span>Student List</span>
                                    </a>
                                    <a href="{{ route('teacher.attendance.csv', ['subject' => $subject->code, 'subject_id' => $subject->id]) }}" class="tf-mc-menu-item" role="menuitem" download>
                                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" x2="12" y1="15" y2="3"/></svg>
                                        <span>Export CSV</span>
                                    </a>
                                    @unless($subject->isFromMis())
                                    <div class="tf-mc-menu-sep" role="separator"></div>
                                    <a href="{{ route('teacher.subjects.edit', $subject->id) }}" class="tf-mc-menu-item" role="menuitem">
                                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 20h9"/><path d="M16.5 3.5a2.12 2.12 0 0 1 3 3L7 19l-4 1 1-4Z"/></svg>
                                        <span>Edit Subject</span>
                                    </a>
                                    @endunless
                                </div>
                            </div>
                        </div>
                    </div>

                    <div class="tf-mc-card-body">
                        <h2 class="tf-mc-title">
                            <a href="{{ route('teacher.classroom.show', $subject->code) }}" class="tf-mc-title-link">{{ $subject->name }}</a>
                        </h2>

                        <div class="tf-mc-meta-list">
                            <div class="tf-mc-meta-row">
                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg>
                                <span class="tf-mono">{{ $item->daysText }} &middot; {{ $item->timeDisplay }}</span>
                            </div>
                            <div class="tf-mc-meta-row">
                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M20 10c0 6-8 12-8 12s-8-6-8-12a8 8 0 0 1 16 0Z"/><circle cx="12" cy="10" r="3"/></svg>
                                <span>{{ $item->sectionText }}@if($item->hasRoom) &middot; {{ $item->roomDisplay }}@else <span class="tf-mc-muted-inline">&middot; Room TBA</span>@endif</span>
                            </div>
                        </div>

                        <div class="tf-mc-metrics">
                            <div class="tf-mc-metric-cell">
                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/></svg>
                                <span class="tf-mono">{{ $item->rosterCount }}</span>
                                <span class="tf-mc-metric-lbl">{{ $item->rosterCount === 1 ? 'student' : 'students' }}</span>
                            </div>
                            <span class="tf-mc-metric-sep" aria-hidden="true"></span>
                            <div class="tf-mc-metric-cell {{ $item->rateTone }}">
                                <span class="tf-mc-metric-dot" aria-hidden="true"></span>
                                @if($item->overallRate !== null)
                                    <span class="tf-mono">{{ $item->overallRate }}%</span>
                                    <span class="tf-mc-metric-lbl">avg</span>
                                @else
                                    <span class="tf-mc-metric-lbl">No logs yet</span>
                                @endif
                            </div>
                        </div>
                    </div>

                    <div class="tf-mc-foot">
                        @if($recordsMode)
                            <a href="{{ route('teacher.classroom.show', ['subjectCode' => $subject->code, 'tab' => 'records']) }}"
                               class="tf-mc-btn tf-mc-btn-claret"
                               aria-label="Open attendance records for {{ $subject->name }}">
                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 3v18h18"/><path d="M18 17V9"/><path d="M13 17V5"/><path d="M8 17v-3"/></svg>
                                <span>Open Records</span>
                            </a>
                            <a href="{{ route('teacher.qr', $subject->code) }}"
                               class="tf-mc-btn tf-mc-btn-ghost"
                               aria-label="Take attendance for {{ $subject->name }}">
                                <span>Live QR</span>
                            </a>
                        @else
                            <a href="{{ route('teacher.qr', $subject->code) }}"
                               class="tf-mc-btn {{ $item->isLive ? 'tf-mc-btn-live' : 'tf-mc-btn-claret' }}"
                               aria-label="Take attendance for {{ $subject->name }}">
                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect width="5" height="5" x="3" y="3" rx="1"/><rect width="5" height="5" x="16" y="3" rx="1"/><rect width="5" height="5" x="3" y="16" rx="1"/><path d="M21 16h-3a2 2 0 0 0-2 2v3"/><path d="M21 21v.01"/><path d="M12 7v3a2 2 0 0 1-2 2H7"/></svg>
                                <span>{{ $item->isLive ? 'Resume Live QR' : ($attendanceMode ? 'Launch Live QR' : 'Take Attendance') }}</span>
                            </a>
                            <a href="{{ route('teacher.classroom.show', $subject->code) }}"
                               class="tf-mc-btn tf-mc-btn-ghost"
                               aria-label="Open class {{ $subject->name }}">
                                <span>Open Class</span>
                            </a>
                        @endif
                    </div>
                </article>
            @endforeach
        </div>

        {{-- 4B. Compact Executive Desktop Table View --}}
        <div class="tf-mc-table-card" id="classesTablePanel" hidden>
            <div class="tf-mc-table-wrap">
                <table class="tf-mc-table">
                    <thead>
                        <tr>
                            <th>Class</th>
                            <th>Term &amp; Section</th>
                            <th>Schedule &amp; Room</th>
                            <th>Student List</th>
                            <th>Attendance</th>
                            <th class="text-end">Actions</th>
                        </tr>
                    </thead>
                    <tbody id="classesTableBody">
                        @foreach($preparedSubjects as $item)
                            @php $subject = $item->subject; @endphp
                            <tr class="tf-mc-row {{ $item->isLive ? 'is-live' : '' }}"
                                data-mc-row
                                data-order="{{ $item->order }}"
                                data-code="{{ strtolower($subject->code) }}"
                                data-year="{{ (int) $subject->year_level }}"
                                data-sem="{{ (int) $subject->semester }}"
                                data-students="{{ $item->rosterCount }}"
                                data-rate="{{ $item->overallRate !== null ? $item->overallRate : -1 }}"
                                data-today="{{ $item->isToday ? '1' : '0' }}"
                                data-live="{{ $item->isLive ? '1' : '0' }}"
                                data-search="{{ $item->searchHaystack }}">
                                <td>
                                    <div class="tf-mc-row-class">
                                        <span class="tf-code-pill">{{ $subject->code }}</span>
                                        <div class="tf-mc-row-title-wrap">
                                            <a href="{{ route('teacher.classroom.show', $subject->code) }}" class="tf-mc-row-title">{{ $subject->name }}</a>
                                            @if($item->isLive)
                                                <span class="tf-mc-status-badge is-live"><span class="tf-mc-live-dot" aria-hidden="true"></span>Live</span>
                                            @elseif($item->isToday)
                                                <span class="tf-mc-status-badge is-today">Today</span>
                                            @endif
                                        </div>
                                    </div>
                                </td>
                                <td>
                                    <span class="tf-mono tf-mc-row-term">Y{{ $subject->year_level }} &middot; Sem {{ $subject->semester }}</span>
                                    <span class="tf-mc-row-sub">{{ $item->sectionText }}</span>
                                </td>
                                <td>
                                    <span class="tf-mono tf-mc-row-sched">{{ $item->daysText }} &middot; {{ $item->timeDisplay }}</span>
                                    <span class="tf-mc-row-sub">{{ $item->roomDisplay }}</span>
                                </td>
                                <td>
                                    <div class="tf-mc-row-roster">
                                        <span class="tf-mono tf-mc-row-num">{{ $item->rosterCount }}</span>
                                        <span class="tf-mc-row-roster-lbl">{{ $item->rosterCount === 1 ? 'student' : 'students' }}</span>
                                    </div>
                                </td>
                                <td>
                                    @if($item->overallRate !== null)
                                        <span class="tf-mc-rate-pill {{ $item->rateTone }} tf-mono">{{ $item->overallRate }}%</span>
                                    @else
                                        <span class="tf-mc-muted-inline">No logs</span>
                                    @endif
                                </td>
                                <td>
                                    <div class="tf-mc-row-actions">
                                        <a href="{{ route('teacher.qr', $subject->code) }}"
                                           class="tf-mc-btn tf-mc-btn-sm {{ $item->isLive ? 'tf-mc-btn-live' : 'tf-mc-btn-claret' }}">
                                            <span>{{ $item->isLive ? 'Resume QR' : 'Live QR' }}</span>
                                        </a>
                                        <a href="{{ route('teacher.classroom.show', $subject->code) }}"
                                           class="tf-mc-btn tf-mc-btn-sm tf-mc-btn-ghost">
                                            <span>Open</span>
                                        </a>
                                        <div class="tf-mc-menu-wrap">
                                            <button type="button"
                                                    class="tf-mc-more-btn"
                                                    data-mc-menu-btn
                                                    aria-haspopup="menu"
                                                    aria-expanded="false"
                                                    aria-label="More tools for {{ $subject->name }}">
                                                <svg viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><circle cx="12" cy="5" r="1.75"/><circle cx="12" cy="12" r="1.75"/><circle cx="12" cy="19" r="1.75"/></svg>
                                            </button>
                                            <div class="tf-mc-menu" role="menu" hidden>
                                                <a href="{{ route('teacher.classroom.show', ['subjectCode' => $subject->code, 'tab' => 'records']) }}" class="tf-mc-menu-item" role="menuitem">
                                                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 3v18h18"/><path d="M18 17V9"/><path d="M13 17V5"/><path d="M8 17v-3"/></svg>
                                                    <span>Attendance Records</span>
                                                </a>
                                                <a href="{{ route('teacher.classroom.show', ['subjectCode' => $subject->code, 'tab' => 'roster']) }}" class="tf-mc-menu-item" role="menuitem">
                                                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M22 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/></svg>
                                                    <span>Student List</span>
                                                </a>
                                                <a href="{{ route('teacher.attendance.csv', ['subject' => $subject->code, 'subject_id' => $subject->id]) }}" class="tf-mc-menu-item" role="menuitem" download>
                                                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" x2="12" y1="15" y2="3"/></svg>
                                                    <span>Export CSV</span>
                                                </a>
                                                @unless($subject->isFromMis())
                                                <div class="tf-mc-menu-sep" role="separator"></div>
                                                <a href="{{ route('teacher.subjects.edit', $subject->id) }}" class="tf-mc-menu-item" role="menuitem">
                                                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 20h9"/><path d="M16.5 3.5a2.12 2.12 0 0 1 3 3L7 19l-4 1 1-4Z"/></svg>
                                                    <span>Edit Subject</span>
                                                </a>
                                                @endunless
                                            </div>
                                        </div>
                                    </div>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>

        {{-- Zero-match client filter empty state --}}
        <div class="tf-card tf-mc-empty-card" id="mcFilterEmptyState" hidden>
            <div class="empty-state">
                <i class="bi bi-funnel" aria-hidden="true"></i>
                <h3>No classes match your current filters</h3>
                <p style="font-size:13px;max-width:420px;margin:0 auto 14px;">Try another search term, year level, or schedule filter to view your assigned classes.</p>
                <button type="button" class="tf-btn tf-btn-ghost" id="mcEmptyResetBtn">Reset all filters</button>
            </div>
        </div>
    @endif
</div>
@endsection

@section('scripts')
<script @cspNonce>
(function () {
    'use strict';

    const root = document.getElementById('teacherMyClassesRoot');
    if (!root) return;

    const gridEl = document.getElementById('classesGrid');
    const tablePanel = document.getElementById('classesTablePanel');
    const tableBody = document.getElementById('classesTableBody');
    const emptyEl = document.getElementById('mcFilterEmptyState');
    const activeBar = document.getElementById('mcActiveFilterBar');
    const summaryText = document.getElementById('mcFilterSummaryText');
    const searchForm = document.getElementById('teacherClassSearchForm');
    const searchInput = document.getElementById('teacherClassSearch');
    const searchClear = document.getElementById('teacherClassSearchClear');
    const semSelect = document.getElementById('teacherClassSemFilter');
    const sortSelect = document.getElementById('teacherClassSort');
    const gridBtn = document.getElementById('mcViewGridBtn');
    const tableBtn = document.getElementById('mcViewTableBtn');

    const scopeBtns = Array.from(root.querySelectorAll('[data-mc-scope]'));
    const kpiScopeBtns = Array.from(root.querySelectorAll('[data-mc-kpi-scope]'));
    const yearBtns = Array.from(root.querySelectorAll('[data-mc-year]'));
    const cards = gridEl ? Array.from(gridEl.querySelectorAll('[data-mc-item]')) : [];
    const rows = tableBody ? Array.from(tableBody.querySelectorAll('[data-mc-row]')) : [];
    const totalCount = cards.length;

    let activeScope = 'all';
    let activeYear = 'all';
    let activeSem = 'all';
    let activeSort = 'smart';
    let activeView = 'grid';

    function setViewMode(mode) {
        const isTable = mode === 'table' && window.innerWidth >= 900;
        const isEmpty = Boolean(emptyEl && !emptyEl.hidden);
        activeView = mode === 'table' ? 'table' : 'grid';
        closeAllMenus();
        if (gridEl) gridEl.hidden = isEmpty || isTable;
        if (tablePanel) tablePanel.hidden = isEmpty || !isTable;
        if (gridBtn) {
            gridBtn.classList.toggle('active', activeView === 'grid');
            gridBtn.setAttribute('aria-pressed', activeView === 'grid' ? 'true' : 'false');
        }
        if (tableBtn) {
            tableBtn.classList.toggle('active', activeView === 'table');
            tableBtn.setAttribute('aria-pressed', activeView === 'table' ? 'true' : 'false');
        }
        try { localStorage.setItem('tfMyClassesView', activeView); } catch (_) {}
    }

    function setScope(scope) {
        activeScope = scope || 'all';
        scopeBtns.forEach((btn) => {
            const on = btn.getAttribute('data-mc-scope') === activeScope;
            btn.classList.toggle('active', on);
            btn.setAttribute('aria-pressed', on ? 'true' : 'false');
        });
        kpiScopeBtns.forEach((btn) => {
            const kScope = btn.getAttribute('data-mc-kpi-scope');
            btn.classList.toggle('is-selected', kScope === activeScope && activeScope !== 'all');
        });
        applyFiltersAndSort();
    }

    function compareNodes(a, b) {
        if (activeSort === 'code') {
            return (a.dataset.code || '').localeCompare(b.dataset.code || '');
        }
        if (activeSort === 'year') {
            const yDiff = Number(a.dataset.year || 0) - Number(b.dataset.year || 0);
            if (yDiff !== 0) return yDiff;
            const sDiff = Number(a.dataset.sem || 0) - Number(b.dataset.sem || 0);
            if (sDiff !== 0) return sDiff;
            return (a.dataset.code || '').localeCompare(b.dataset.code || '');
        }
        if (activeSort === 'students') {
            const diff = Number(b.dataset.students || 0) - Number(a.dataset.students || 0);
            return diff !== 0 ? diff : (a.dataset.code || '').localeCompare(b.dataset.code || '');
        }
        if (activeSort === 'rate') {
            const diff = Number(b.dataset.rate || -1) - Number(a.dataset.rate || -1);
            return diff !== 0 ? diff : (a.dataset.code || '').localeCompare(b.dataset.code || '');
        }
        return Number(a.dataset.order || 0) - Number(b.dataset.order || 0);
    }

    function applyFiltersAndSort() {
        const q = (searchInput?.value || '').trim().toLowerCase();
        if (searchClear) searchClear.hidden = q === '';

        let visibleCount = 0;

        const filterNode = (el) => {
            const matchScope = activeScope === 'all'
                || (activeScope === 'today' && el.dataset.today === '1')
                || (activeScope === 'live' && el.dataset.live === '1');
            const matchYear = activeYear === 'all' || el.dataset.year === activeYear;
            const matchSem = activeSem === 'all' || el.dataset.sem === activeSem;
            const matchSearch = !q || (el.dataset.search || '').includes(q);
            return matchScope && matchYear && matchSem && matchSearch;
        };

        cards.sort(compareNodes).forEach((card) => {
            const ok = filterNode(card);
            card.hidden = !ok;
            if (ok) visibleCount++;
            gridEl?.appendChild(card);
        });

        rows.sort(compareNodes).forEach((row) => {
            row.hidden = !filterNode(row);
            tableBody?.appendChild(row);
        });

        const hasActiveFilters = activeScope !== 'all' || activeYear !== 'all' || activeSem !== 'all' || q !== '';
        if (activeBar && summaryText) {
            activeBar.hidden = !hasActiveFilters;
            summaryText.textContent = `Showing ${visibleCount} of ${totalCount} ${totalCount === 1 ? 'class' : 'classes'}`;
        }

        const isEmpty = totalCount > 0 && visibleCount === 0;
        if (emptyEl) emptyEl.hidden = !isEmpty;
        if (gridEl && activeView === 'grid') gridEl.hidden = isEmpty;
        if (tablePanel && activeView === 'table' && window.innerWidth >= 900) tablePanel.hidden = isEmpty;
    }

    function resetAllFilters() {
        activeYear = 'all';
        activeSem = 'all';
        if (searchInput) searchInput.value = '';
        if (semSelect) semSelect.value = 'all';
        yearBtns.forEach((btn) => {
            const on = btn.getAttribute('data-mc-year') === 'all';
            btn.classList.toggle('active', on);
            btn.setAttribute('aria-pressed', on ? 'true' : 'false');
        });
        setScope('all');
    }

    scopeBtns.forEach((btn) => {
        btn.addEventListener('click', () => setScope(btn.getAttribute('data-mc-scope') || 'all'));
    });

    kpiScopeBtns.forEach((btn) => {
        btn.addEventListener('click', () => {
            const target = btn.getAttribute('data-mc-kpi-scope') || 'all';
            setScope(activeScope === target && target !== 'all' ? 'all' : target);
        });
    });

    yearBtns.forEach((btn) => {
        btn.addEventListener('click', () => {
            activeYear = btn.getAttribute('data-mc-year') || 'all';
            yearBtns.forEach((b) => {
                const on = b === btn;
                b.classList.toggle('active', on);
                b.setAttribute('aria-pressed', on ? 'true' : 'false');
            });
            applyFiltersAndSort();
        });
    });

    semSelect?.addEventListener('change', () => {
        activeSem = semSelect.value || 'all';
        applyFiltersAndSort();
    });

    sortSelect?.addEventListener('change', () => {
        activeSort = sortSelect.value || 'smart';
        applyFiltersAndSort();
    });

    searchInput?.addEventListener('input', applyFiltersAndSort);
    searchClear?.addEventListener('click', () => {
        if (searchInput) {
            searchInput.value = '';
            searchInput.focus();
        }
        applyFiltersAndSort();
    });

    searchForm?.addEventListener('submit', (e) => {
        if (totalCount > 0) {
            e.preventDefault();
            applyFiltersAndSort();
        }
    });

    document.getElementById('mcResetFiltersBtn')?.addEventListener('click', resetAllFilters);
    document.getElementById('mcEmptyResetBtn')?.addEventListener('click', resetAllFilters);

    gridBtn?.addEventListener('click', () => setViewMode('grid'));
    tableBtn?.addEventListener('click', () => setViewMode('table'));

    window.addEventListener('resize', () => {
        if (activeView === 'table') setViewMode('table');
    }, { passive: true });

    // Overflow tools popover menus (zero sibling-card stretch!)
    function closeAllMenus(exceptMenu = null) {
        root.querySelectorAll('.tf-mc-menu').forEach((menu) => {
            if (menu === exceptMenu) return;
            menu.hidden = true;
            menu.classList.remove('is-up');
            const btn = menu.parentElement?.querySelector('[data-mc-menu-btn]');
            if (btn) btn.setAttribute('aria-expanded', 'false');
            const host = menu.closest('.tf-mc-card, .tf-mc-row');
            if (host) host.classList.remove('is-menu-open');
        });
    }

    root.addEventListener('click', (e) => {
        const trigger = e.target.closest('[data-mc-menu-btn]');
        if (trigger) {
            e.preventDefault();
            e.stopPropagation();
            const menu = trigger.parentElement?.querySelector('.tf-mc-menu');
            if (!menu) return;
            const willOpen = menu.hidden;
            closeAllMenus(willOpen ? menu : null);
            menu.hidden = !willOpen;
            trigger.setAttribute('aria-expanded', willOpen ? 'true' : 'false');
            const host = menu.closest('.tf-mc-card, .tf-mc-row');
            if (host) host.classList.toggle('is-menu-open', willOpen);
            if (willOpen) {
                const rect = trigger.getBoundingClientRect();
                menu.classList.toggle('is-up', rect.bottom + 195 > window.innerHeight);
            } else {
                menu.classList.remove('is-up');
            }
            return;
        }
        if (!e.target.closest('.tf-mc-menu')) {
            closeAllMenus();
        }
    });

    document.addEventListener('keydown', (e) => {
        if (e.key === 'Escape') closeAllMenus();
    });

    // Restore persisted layout preference
    try {
        const savedView = localStorage.getItem('tfMyClassesView');
        if (savedView === 'table' || savedView === 'grid') {
            setViewMode(savedView);
        }
    } catch (_) {}

    if ((searchInput?.value || '').trim() !== '') {
        applyFiltersAndSort();
    }
})();
</script>
@endsection
