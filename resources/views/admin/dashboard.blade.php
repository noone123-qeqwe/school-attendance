@extends('layouts.app')

@section('page-title', 'School Operations')

@section('content')
@php
    $kpi = $kpi ?? [
        'students' => 0,
        'departments' => 0,
        'teachers' => 0,
        'activeTeachers' => 0,
        'teachersOut' => 0,
        'teachersPending' => 0,
        'teachersApproved' => 0,
        'teachersRejected' => 0,
        'campusRate' => null,
        'linkedParents' => 0,
        'backupLabel' => 'No backups yet',
        'backupTone' => 'amber',
    ];
    $yearLevels = $yearLevelAttendance ?? [];
    $teacherFeed = $teacherAbsenceFeed ?? collect();
    $auditFeed = $recentAuditLogs ?? collect();
    $isAuditor = !(auth()->user()?->canMutateAsAdmin() ?? false);
    $canViewAudit = auth()->user()?->canViewAdminAuditLogs() ?? false;
    $totalRecorded7d = collect($dailyAttendance)->sum('recorded');
@endphp

<div class="af-stack">
    <h1 class="visually-hidden">School Operations</h1>
    @if($expiredSessions > 0)
        <div role="status">
            <x-alert-banner class="alert-card critical" :required="true">
                <i class="bi bi-exclamation-octagon-fill" aria-hidden="true"></i>
                <span>{{ $expiredSessions }} QR session(s) have expired but are still marked active.</span>
            </x-alert-banner>
        </div>
    @endif

    {{-- ── 5-Tile KPI Strip (5 cols Desktop / 2x2 + 1 Mobile) ── --}}
    <section class="af-kpi-grid" aria-label="Campus operations overview">
        <a href="{{ route('admin.students') }}" class="af-kpi-card">
            <div class="af-kpi-top">
                <span class="af-kpi-label">Enrolled Students</span>
                <span class="af-kpi-icon" aria-hidden="true">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M22 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/></svg>
                </span>
            </div>
            <div class="af-kpi-bottom">
                <span class="af-kpi-val">{{ number_format($kpi['students']) }}</span>
                <span class="af-kpi-meta">{{ $kpi['departments'] > 0 ? $kpi['departments'] . ' colleges' : 'Active directory' }}</span>
            </div>
        </a>

        <a href="{{ route('admin.teachers') }}" class="af-kpi-card">
            <div class="af-kpi-top">
                <span class="af-kpi-label">Active Faculty</span>
                <span class="af-kpi-icon" aria-hidden="true">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><polyline points="16 11 18 13 22 9"/></svg>
                </span>
            </div>
            <div class="af-kpi-bottom">
                <span class="af-kpi-val">{{ number_format($kpi['activeTeachers']) }}<small>/{{ number_format($kpi['teachers']) }}</small></span>
                <span class="af-kpi-meta is-emerald">On campus</span>
            </div>
        </a>

        <a href="{{ route('admin.excuses') }}" class="af-kpi-card">
            <div class="af-kpi-top">
                <span class="af-kpi-label">Teachers Absent / Excused</span>
                <span class="af-kpi-icon is-amber" aria-hidden="true">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><line x1="17" x2="22" y1="8" y2="13"/><line x1="22" x2="17" y1="8" y2="13"/></svg>
                </span>
            </div>
            <div class="af-kpi-bottom">
                <span class="af-kpi-val is-amber">{{ number_format($kpi['teachersOut']) }}</span>
                <span class="af-kpi-meta af-tabular">
                    <span style="color:var(--af-danger);font-weight:600;">{{ $kpi['teachersPending'] }} Pend</span> · <span style="color:var(--af-sky);font-weight:600;">{{ $kpi['teachersApproved'] }} Exc</span>
                </span>
            </div>
        </a>

        <a href="{{ route('admin.reports') }}" class="af-kpi-card">
            <div class="af-kpi-top">
                <span class="af-kpi-label">Campus Attendance</span>
                <span class="af-kpi-icon is-emerald" aria-hidden="true">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M22 12h-2.48a2 2 0 0 0-1.93 1.46l-2.35 8.36a.25.25 0 0 1-.48 0L9.24 2.18a.25.25 0 0 0-.48 0l-2.35 8.36A2 2 0 0 1 4.49 12H2"/></svg>
                </span>
            </div>
            <div class="af-kpi-bottom">
                <span class="af-kpi-val is-emerald">{{ $kpi['campusRate'] !== null ? $kpi['campusRate'] . '%' : '—' }}</span>
                <span class="af-kpi-meta">Past 7 days</span>
            </div>
        </a>

        <a href="{{ route('admin.parents.index') }}" class="af-kpi-card af-kpi-span-mobile">
            <div class="af-kpi-top">
                <span class="af-kpi-label">Linked Parents</span>
                <span class="af-kpi-icon" aria-hidden="true">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M20 13c0 5-3.5 7.5-7.66 8.95a1 1 0 0 1-.67-.01C7.5 20.5 4 18 4 13V6a1 1 0 0 1 1-1c2 0 4.5-1.2 6.24-2.72a1.17 1.17 0 0 1 1.52 0C14.51 3.81 17 5 19 5a1 1 0 0 1 1 1z"/><path d="m9 12 2 2 4-4"/></svg>
                </span>
            </div>
            <div class="af-kpi-bottom">
                <span class="af-kpi-val">{{ number_format($kpi['linkedParents']) }}</span>
                <span class="af-kpi-meta">Verified</span>
            </div>
        </a>
    </section>

    {{-- ── Attendance by Year Level (Full-Width 4-Col Strip) ── --}}
    <section class="af-card" aria-label="Attendance by Year Level">
        <div class="af-card-head">
            <h2 class="af-card-title">Attendance by Year Level</h2>
            <a href="{{ route('admin.reports') }}" class="af-link">Full reports &rarr;</a>
        </div>
        <div class="af-year-grid">
            @foreach($yearLevels as $yl)
                @php
                    $rate = $yl['rate'];
                    $tone = $rate !== null && $rate >= 94 ? 'is-good' : ($rate !== null && $rate < 80 ? 'is-warn' : '');
                @endphp
                <div class="af-year-tile">
                    <div class="af-year-head">
                        <span class="af-year-name">{{ $yl['label'] }}</span>
                        <span class="af-year-rate {{ $tone }}">{{ $rate !== null ? $rate . '%' : '—' }}</span>
                    </div>
                    <div class="af-year-track" aria-hidden="true">
                        <div class="af-year-fill {{ $tone }}" style="width:{{ $rate ?? 0 }}%"></div>
                    </div>
                    <div class="af-year-foot">
                        <span>{{ number_format($yl['students']) }} {{ \Illuminate\Support\Str::plural('student', (int) $yl['students']) }}</span>
                        <span>{{ $yl['sections'] }} {{ $yl['sections'] === 1 ? 'section' : 'sections' }}</span>
                    </div>
                </div>
            @endforeach
        </div>
    </section>

    {{-- ── Primary Operations Bento Grid: 7-Day Attendance Trend + Live QR Sessions ── --}}
    <div class="af-bento-grid">
        <section class="af-card af-col-6" aria-labelledby="attendanceTrendTitle">
            <div class="af-card-head">
                <div>
                    <h2 class="af-card-title" id="attendanceTrendTitle">Attendance trend</h2>
                    <p class="af-card-sub">Past seven days · Present or late share of recorded check-ins</p>
                </div>
                <a href="{{ route('admin.reports') }}" class="af-link">Reports &rarr;</a>
            </div>
            @if($totalRecorded7d === 0)
                <div class="af-empty-box">No present, late, or absent records were logged in the past seven days.</div>
            @else
                <ol class="af-trend-bars" aria-label="Daily attendance rates">
                    @foreach($dailyAttendance as $day)
                        <li @class(['is-today' => $loop->last])>
                            <span class="af-trend-val" @if($day['rate'] === null) aria-label="No records" @endif>{{ $day['rate'] === null ? '—' : $day['rate'] . '%' }}</span>
                            <span class="af-trend-track" aria-hidden="true">
                                <span class="af-trend-fill {{ ($day['rate'] ?? 0) <= 0 ? 'is-empty' : '' }}" style="height:{{ $day['rate'] ?? 0 }}%"></span>
                            </span>
                            <time class="af-trend-day" datetime="{{ $day['date']->toDateString() }}" aria-label="{{ $day['date']->format('l, F j') }}">{{ $day['date']->format('D') }}</time>
                        </li>
                    @endforeach
                </ol>
            @endif
        </section>

        <section class="af-card af-col-6" aria-labelledby="adminLiveSessionsTitle">
            <div class="af-card-head">
                <div>
                    <h2 class="af-card-title" id="adminLiveSessionsTitle">
                        <span>Live QR sessions</span>
                        @if($activeSessionCount > 0)
                            <span class="af-pill af-pill-emerald">{{ $activeSessionCount }} live</span>
                        @endif
                    </h2>
                    <p class="af-card-sub">Active faculty QR classrooms open right now</p>
                </div>
                <a href="{{ route('admin.attendance') }}" class="af-link">Attendance &rarr;</a>
            </div>
            @if($activeSessions->isEmpty())
                <div class="af-empty-box">No QR sessions are open right now.</div>
            @else
                @if($activeSessionCount > 5)
                    <p class="af-card-sub" style="margin-bottom:8px;">Showing the five most recent of {{ $activeSessionCount }} active sessions.</p>
                @endif
                <div class="af-feed-list">
                    @foreach($activeSessions->take(5) as $session)
                        <div class="af-feed-row">
                            <div class="af-feed-main">
                                <div class="af-feed-title">
                                    {{ $session->subject?->name ?? $session->subject_code }}
                                    <span class="af-feed-code">{{ $session->subject_code }}</span>
                                </div>
                                <div class="af-feed-sub">{{ $session->creator?->name ?? 'Unknown teacher' }}</div>
                            </div>
                            <div class="af-feed-right">
                                <span class="af-pill {{ $session->qr_status === 'Active' ? 'af-pill-emerald' : 'af-pill-amber' }}">
                                    {{ $session->checked_in_count }} checked in · {{ $session->qr_status }}
                                </span>
                            </div>
                        </div>
                    @endforeach
                </div>
            @endif
        </section>
    </div>

    {{-- ── Secondary Operations Row: Absent & Excused Teachers + System Health & Recent Audit ── --}}
    <div class="af-bento-grid">
        <section class="af-card af-col-6" aria-label="Absent and excused teachers">
            <div class="af-card-head">
                <h2 class="af-card-title">
                    <span>Absent &amp; Excused Teachers</span>
                    <span class="af-badge">{{ $kpi['teachersOut'] }}</span>
                </h2>
                <div class="af-filter-pills" role="tablist" aria-label="Filter faculty absences">
                    <button type="button" role="tab" aria-selected="true" class="af-filter-pill active" data-af-ta-filter="all">All ({{ $kpi['teachersOut'] }})</button>
                    <button type="button" role="tab" aria-selected="false" class="af-filter-pill" data-af-ta-filter="pending">Pending ({{ $kpi['teachersPending'] }})</button>
                    <button type="button" role="tab" aria-selected="false" class="af-filter-pill" data-af-ta-filter="approved">Excused ({{ $kpi['teachersApproved'] }})</button>
                    @if(($kpi['teachersRejected'] ?? 0) > 0)
                        <button type="button" role="tab" aria-selected="false" class="af-filter-pill" data-af-ta-filter="rejected">Absent ({{ $kpi['teachersRejected'] }})</button>
                    @endif
                </div>
            </div>

            @if($teacherFeed->isEmpty())
                <div class="af-empty-box">All scheduled faculty members are clear with no active absence or excuse notices.</div>
            @else
                <div class="af-feed-list" id="afTeacherAbsenceList">
                    @foreach($teacherFeed as $item)
                        @php
                            $st = strtolower((string) $item->status);
                            $pillCls = $st === 'approved' ? 'af-pill-sky' : ($st === 'rejected' ? 'af-pill-rose' : 'af-pill-amber');
                            $label = $st === 'approved' ? 'Excused' : ($st === 'rejected' ? 'Absent' : 'Pending');
                        @endphp
                        <div class="af-feed-row" data-af-ta-status="{{ $st }}">
                            <div class="af-feed-main">
                                <div class="af-feed-title">
                                    {{ $item->user?->name ?? 'Faculty Member' }}
                                    @if($item->user?->course)
                                        <span class="af-feed-code">{{ $item->user->course }}</span>
                                    @endif
                                </div>
                                <div class="af-feed-sub">
                                    {{ $item->attendance?->subject_code ?? 'Campus' }}
                                    @if($item->attendance?->subject?->name)
                                        · {{ $item->attendance->subject->name }}
                                    @endif
                                </div>
                                <div class="af-feed-meta">{{ \Illuminate\Support\Str::limit($item->reason ?? $item->description ?? 'Submitted notice', 72) }}</div>
                            </div>
                            <div class="af-feed-right">
                                @if($st === 'pending' && !$isAuditor)
                                    <a href="{{ route('admin.excuses') }}" class="af-btn af-btn-ghost is-sm">Review</a>
                                    <form method="POST"
                                          action="{{ route('admin.excuse.approve', $item) }}"
                                          style="margin:0;"
                                          data-af-confirm="Approve this faculty excuse notice for {{ $item->user?->name ?? 'this faculty member' }}?"
                                          data-af-confirm-title="Approve faculty excuse"
                                          data-af-confirm-label="Approve"
                                          data-af-confirm-tone="emerald"
                                          data-af-single-submit>
                                        @csrf
                                        <button type="submit" class="af-btn af-btn-emerald is-sm">Approve</button>
                                    </form>
                                @else
                                    <span class="af-pill {{ $pillCls }}">{{ $label }}</span>
                                @endif
                            </div>
                        </div>
                    @endforeach
                </div>
                <div class="af-empty-box" id="afTeacherAbsenceFilterEmpty" hidden>No faculty absence notices match this filter.</div>
            @endif
        </section>

        <section class="af-card af-col-6" aria-label="System Health and Recent Audit">
            <div class="af-card-head">
                <h2 class="af-card-title">
                    <span>System Health &amp; Recent Audit</span>
                    @if(auth()->user()?->isSuperAdmin() && !empty($kpi['backupLabel']))
                        @php($backupPillClass = ($kpi['backupTone'] ?? 'amber') === 'emerald' ? 'af-pill-emerald' : 'af-pill-amber')
                        <span class="af-pill {{ $backupPillClass }}">{{ $kpi['backupLabel'] }}</span>
                    @endif
                </h2>
                @if($canViewAudit)
                    <a href="{{ route('admin.activity.log') }}" class="af-link">Full logs &rarr;</a>
                @endif
            </div>

            @if(!$canViewAudit)
                <div class="af-empty-box">Audit logs and system backup status are restricted to Super Admins and Auditors.</div>
            @elseif($auditFeed->isEmpty())
                <div class="af-empty-box">No recent system or audit activity logged yet.</div>
            @else
                <div class="af-feed-list">
                    @foreach($auditFeed as $log)
                        <div class="af-feed-row">
                            <div class="af-feed-main">
                                <div class="af-feed-title">{{ $log->description ?: 'System activity recorded' }}</div>
                                <div class="af-feed-meta">
                                    {{ $log->causer?->name ?? 'System' }}
                                    @if($log->log_name)
                                        · {{ ucfirst($log->log_name) }}
                                    @endif
                                </div>
                            </div>
                            <div class="af-feed-right">
                                <span class="af-feed-meta af-tabular">{{ $log->created_at?->diffForHumans(short: true) ?? '' }}</span>
                            </div>
                        </div>
                    @endforeach
                </div>
            @endif
        </section>
    </div>
</div>

@push('scripts')
<script @cspNonce>
document.addEventListener('DOMContentLoaded', function () {
    const pills = document.querySelectorAll('[data-af-ta-filter]');
    const rows = document.querySelectorAll('#afTeacherAbsenceList [data-af-ta-status]');
    const emptyFilter = document.getElementById('afTeacherAbsenceFilterEmpty');
    pills.forEach((pill) => {
        pill.addEventListener('click', () => {
            const filter = pill.getAttribute('data-af-ta-filter') || 'all';
            pills.forEach((p) => {
                const active = p === pill;
                p.classList.toggle('active', active);
                p.setAttribute('aria-selected', active ? 'true' : 'false');
            });
            let visibleCount = 0;
            rows.forEach((row) => {
                const st = row.getAttribute('data-af-ta-status') || '';
                const show = filter === 'all' || st === filter;
                row.style.display = show ? '' : 'none';
                if (show) visibleCount++;
            });
            if (emptyFilter) emptyFilter.hidden = visibleCount > 0;
        });
    });

    document.querySelectorAll('form[data-af-single-submit]').forEach((form) => {
        form.addEventListener('submit', () => {
            const btn = form.querySelector('button[type="submit"]');
            if (btn) {
                btn.disabled = true;
                btn.textContent = 'Approving…';
            }
        });
    });
});
</script>
@endpush
@endsection
