@extends('layouts.app')

@section('page-title', 'Academic Overview')

@section('content')
<div class="af-stack">
    <header class="admin-section-masthead">
        <div>
            <h1>Academic overview</h1>
            <p>Enrollment, scheduled classes, and 30-day campus attendance at a glance.</p>
        </div>
        @if($term)
            <a class="af-pill af-pill-brand" href="{{ route('admin.academic-years.index') }}" style="padding:7px 13px;font-size:12px;">
                <i class="bi bi-calendar3" aria-hidden="true"></i>
                <span>{{ $term->name }} · {{ $term->semester_label }}</span>
            </a>
        @else
            <a class="af-btn af-btn-ghost" href="{{ route('admin.academic-years.index') }}">View academic terms</a>
        @endif
    </header>

    <section class="af-kpi-grid" style="grid-template-columns:repeat(4, minmax(0, 1fr));" aria-label="Academic totals">
        <a href="{{ route('admin.students') }}" class="af-kpi-card">
            <div class="af-kpi-top">
                <span class="af-kpi-label">Students</span>
                <span class="af-kpi-icon" aria-hidden="true"><i class="bi bi-people"></i></span>
            </div>
            <div class="af-kpi-bottom">
                <span class="af-kpi-val">{{ number_format($directoryCounts['students']) }}</span>
                <span class="af-kpi-meta">Directory &rarr;</span>
            </div>
        </a>
        <a href="{{ route('admin.teachers') }}" class="af-kpi-card">
            <div class="af-kpi-top">
                <span class="af-kpi-label">Teachers</span>
                <span class="af-kpi-icon" aria-hidden="true"><i class="bi bi-person-badge"></i></span>
            </div>
            <div class="af-kpi-bottom">
                <span class="af-kpi-val">{{ number_format($directoryCounts['teachers']) }}</span>
                <span class="af-kpi-meta">Faculty &rarr;</span>
            </div>
        </a>
        <a href="{{ route('admin.class-schedules.index') }}" class="af-kpi-card">
            <div class="af-kpi-top">
                <span class="af-kpi-label">Scheduled classes</span>
                <span class="af-kpi-icon is-emerald" aria-hidden="true"><i class="bi bi-clock"></i></span>
            </div>
            <div class="af-kpi-bottom">
                <span class="af-kpi-val">{{ number_format($activeClassCount) }}</span>
                <span class="af-kpi-meta">Timetable &rarr;</span>
            </div>
        </a>
        <a href="{{ route('admin.sections.index') }}" class="af-kpi-card">
            <div class="af-kpi-top">
                <span class="af-kpi-label">Class sections</span>
                <span class="af-kpi-icon" aria-hidden="true"><i class="bi bi-diagram-3"></i></span>
            </div>
            <div class="af-kpi-bottom">
                <span class="af-kpi-val">{{ number_format($sectionCount) }}</span>
                <span class="af-kpi-meta">Sections &rarr;</span>
            </div>
        </a>
    </section>

    <div class="af-bento-grid">
        <section class="af-card af-col-6" aria-labelledby="academicAttendanceTitle">
            <div class="af-card-head">
                <div>
                    <h2 class="af-card-title" id="academicAttendanceTitle">Attendance summary</h2>
                    <p class="af-card-sub">Past 30 days</p>
                </div>
                <a class="af-link" href="{{ route('admin.attendance') }}">Open attendance records &rarr;</a>
            </div>
            @if($attendanceSummary['recorded'])
                <div class="af-year-grid" style="grid-template-columns:repeat(3, minmax(0, 1fr));margin-bottom:10px;">
                    <div class="af-year-tile">
                        <div class="af-kpi-label">Attendance rate</div>
                        <div class="af-kpi-val is-emerald" style="margin-top:6px;">{{ $attendanceSummary['rate'] }}%</div>
                    </div>
                    <div class="af-year-tile">
                        <div class="af-kpi-label">Recorded results</div>
                        <div class="af-kpi-val" style="margin-top:6px;">{{ number_format($attendanceSummary['recorded']) }}</div>
                    </div>
                    <div class="af-year-tile">
                        <div class="af-kpi-label">Absences</div>
                        <div class="af-kpi-val" style="margin-top:6px;color:var(--af-danger);">{{ number_format($attendanceSummary['absent']) }}</div>
                    </div>
                </div>
                <p class="af-card-sub">Attendance rate includes present and late records among present, late, and absent results.</p>
            @else
                <div class="af-empty-box">There are no present, late, or absent records in this period.</div>
            @endif
        </section>

        <section class="af-card af-col-6" aria-labelledby="academicScheduleTitle">
            <div class="af-card-head">
                <div>
                    <h2 class="af-card-title" id="academicScheduleTitle">Recent schedule changes</h2>
                    <p class="af-card-sub">Last five updated timetable entries</p>
                </div>
                <a class="af-link" href="{{ route('admin.class-schedules.index') }}">Schedules &rarr;</a>
            </div>
            @if($recentSchedules->isEmpty())
                <div class="af-empty-box">Updated class schedules will appear here.</div>
            @else
                <div class="af-feed-list">
                    @foreach($recentSchedules as $schedule)
                        <div class="af-feed-row">
                            <div class="af-feed-main">
                                <div class="af-feed-title">
                                    {{ $schedule->subject?->name ?? 'Archived Subject' }}
                                    <span class="af-feed-code">{{ $schedule->subject?->code ?? '—' }}</span>
                                </div>
                                <div class="af-feed-sub">{{ $schedule->section?->name ?? 'Unassigned Section' }}</div>
                            </div>
                            @if($schedule->updated_at)
                                <div class="af-feed-right">
                                    <time class="af-feed-meta af-tabular" datetime="{{ $schedule->updated_at->toAtomString() }}">{{ $schedule->updated_at->format('M j') }}</time>
                                </div>
                            @endif
                        </div>
                    @endforeach
                </div>
            @endif
        </section>
    </div>
</div>
@endsection
