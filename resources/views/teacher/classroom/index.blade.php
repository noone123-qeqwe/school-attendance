@extends('layouts.app')
@php
    $attendanceMode = request('task') === 'attendance';
    $recordsMode = request('task') === 'records';
    $pageHeading = $attendanceMode ? 'Take Attendance' : ($recordsMode ? 'Class Attendance Records' : 'My Classes');
@endphp
@section('portal-title', $pageHeading)
@section('page-title', $pageHeading)

@section('content')
<div class="tf-page-head">
    <div>
        <h1>{{ $attendanceMode ? 'Take attendance' : ($recordsMode ? 'Class attendance records' : 'My Classes') }}</h1>
        <p>{{ $attendanceMode ? 'Choose a class, then open its live QR attendance session.' : ($recordsMode ? 'Choose a class to view, filter, correct, and export its attendance records.' : 'Manage assigned subjects, view student lists, and launch live QR attendance sessions.') }}</p>
    </div>
    <div class="d-flex flex-wrap gap-2">
        <a href="{{ route('teacher.subjects.create') }}" class="tf-btn tf-btn-primary">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 12h14"/><path d="M12 5v14"/></svg>
            <span>Add Subject</span>
        </a>
    </div>
</div>

<form method="GET" action="{{ route('teacher.classroom.index') }}" class="tf-classes-toolbar" role="search" aria-label="Find one of my classes">
    @if($attendanceMode || $recordsMode)<input type="hidden" name="task" value="{{ request('task') }}">@endif
    <div class="tf-classes-search">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="11" cy="11" r="8"/><path d="m21 21-4.3-4.3"/></svg>
        <input type="search" id="teacherClassSearch" name="search" value="{{ request('search') }}" placeholder="Search class name or subject code..." class="tf-input" aria-label="Find a class" autocomplete="off">
    </div>
    <button type="submit" class="tf-btn tf-btn-ghost">Search</button>
    @if(request()->filled('search'))
        <a href="{{ route('teacher.classroom.index', ($attendanceMode || $recordsMode) ? ['task' => request('task')] : []) }}" class="tf-btn tf-btn-ghost">Clear</a>
    @endif
</form>

@if($subjects->isEmpty())
    <div class="tf-card">
        <div class="empty-state">
            <i class="bi bi-journal-x" aria-hidden="true"></i>
            <h3>{{ request()->filled('search') ? 'No classes match your search' : 'No Classes Assigned' }}</h3>
            <p style="font-size:12.5px;max-width:440px;margin:0 auto;">{{ request()->filled('search') ? 'Try another class name or subject code, or clear the search to see all your classes.' : 'Your assigned classes will appear here. Add a subject or contact your school administrator.' }}</p>
        </div>
    </div>
@else
    <div class="tf-classes-grid" id="classesGrid">
        @foreach($subjects as $subject)
            @php
                $activeDays = $subject->schedules->pluck('day')->unique()->toArray();
                $firstSched = $subject->schedules->first();
                $dayShort = ['Monday' => 'Mon', 'Tuesday' => 'Tue', 'Wednesday' => 'Wed', 'Thursday' => 'Thu', 'Friday' => 'Fri', 'Saturday' => 'Sat', 'Sunday' => 'Sun'];
                $dayLabels = array_map(fn ($d) => $dayShort[$d] ?? $d, $activeDays);
                $roomName = trim((string) ($firstSched?->room ?? $subject->room ?? ''));
                $roomDisplay = ($roomName !== '' && strtoupper($roomName) !== 'TBA') ? $roomName : 'Room TBA';
                $timeDisplay = ($firstSched && $firstSched->start_time)
                    ? \Carbon\Carbon::parse($firstSched->start_time)->format('g:i A') . ($firstSched->end_time ? ' – ' . \Carbon\Carbon::parse($firstSched->end_time)->format('g:i A') : '')
                    : 'Time TBA';
            @endphp
            <article class="tf-class-card">
                <div>
                    <div class="tf-class-card-top">
                        <span class="tf-code-pill">{{ $subject->code }}</span>
                        <span class="tf-pill tf-pill-muted tf-mono">Y{{ $subject->year_level }} &middot; Sem {{ $subject->semester }}</span>
                    </div>
                    <h3 class="tf-class-card-title">{{ $subject->name }}</h3>
                    <p class="tf-class-card-meta">
                        {{ $subject->section ? 'Sec ' . $subject->section : 'All Sections' }} &middot; {{ $roomDisplay }}
                    </p>
                    <p class="tf-class-card-sched">
                        {{ !empty($dayLabels) ? implode('/', $dayLabels) : 'Days TBA' }} &middot; {{ $timeDisplay }}
                    </p>
                </div>

                {{-- Progressive Disclosure: Attendance Report & Quick Tools --}}
                <details class="tf-class-disclosure">
                    <summary>
                        <span class="d-inline-flex align-items-center gap-2">
                            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="color:var(--tf-rose);" aria-hidden="true"><path d="M3 3v18h18"/><path d="M18 17V9"/><path d="M13 17V5"/><path d="M8 17v-3"/></svg>
                            <span>Attendance Report &amp; Tools</span>
                        </span>
                        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg>
                    </summary>
                    <div class="tf-class-disclosure-body">
                        <a href="{{ route('teacher.classroom.show', ['subjectCode' => $subject->code, 'tab' => 'records']) }}" class="tf-btn tf-btn-ghost tf-btn-sm">Records</a>
                        <a href="{{ route('teacher.classroom.show', ['subjectCode' => $subject->code, 'tab' => 'roster']) }}" class="tf-btn tf-btn-ghost tf-btn-sm">Student List</a>
                        <a href="{{ route('teacher.attendance.csv', ['subject' => $subject->code, 'subject_id' => $subject->id]) }}" class="tf-btn tf-btn-ghost tf-btn-sm" download>Export CSV</a>
                        <a href="{{ route('teacher.subjects.edit', $subject->id) }}" class="tf-btn tf-btn-ghost tf-btn-sm">Edit</a>
                    </div>
                </details>

                <div class="tf-class-card-foot">
                    @if($attendanceMode)
                        <a href="{{ route('teacher.qr', $subject->code) }}" class="tf-btn tf-btn-primary" aria-label="Take attendance for {{ $subject->name }}">
                            Launch Live QR
                        </a>
                        <a href="{{ route('teacher.classroom.show', $subject->code) }}" class="tf-btn tf-btn-ghost" aria-label="Open class {{ $subject->name }}">
                            Open class
                        </a>
                    @elseif($recordsMode)
                        <a href="{{ route('teacher.classroom.show', ['subjectCode' => $subject->code, 'tab' => 'records']) }}" class="tf-btn tf-btn-primary" aria-label="Open attendance records for {{ $subject->name }}">
                            Open attendance records
                        </a>
                        <a href="{{ route('teacher.qr', $subject->code) }}" class="tf-btn tf-btn-ghost" aria-label="Take attendance for {{ $subject->name }}">
                            Take attendance
                        </a>
                    @else
                        <a href="{{ route('teacher.qr', $subject->code) }}" class="tf-btn tf-btn-primary" aria-label="Take attendance for {{ $subject->name }}">
                            Take attendance
                        </a>
                        <a href="{{ route('teacher.classroom.show', $subject->code) }}" class="tf-btn tf-btn-ghost" aria-label="Open class {{ $subject->name }}">
                            Open class
                        </a>
                    @endif
                </div>
            </article>
        @endforeach
    </div>
@endif
@endsection
