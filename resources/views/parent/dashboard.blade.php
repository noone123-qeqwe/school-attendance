@extends('layouts.app')
@section('page-title', 'Family Overview')

@push('styles')
<link rel="stylesheet" href="{{ asset('css/parent-overview.css') }}">
@endpush

@section('content')
<div class="pf-stack pf-family">
    @forelse($childrenData as $data)
        @php
            $child = $data->child;
            $hasChildAvatar = !empty($child->profile_image);
            $childAvatarUrl = $hasChildAvatar
                ? (str_starts_with($child->profile_image, 'http') ? $child->profile_image : public_storage_url($child->profile_image))
                : null;
            $nameParts = preg_split('/\s+/', trim((string) $child->name)) ?: [];
            $cInitials = mb_strtoupper(mb_substr($nameParts[0] ?? 'S', 0, 1))
                . (count($nameParts) > 1 ? mb_strtoupper(mb_substr($nameParts[count($nameParts) - 1], 0, 1)) : mb_strtoupper(mb_substr($nameParts[0] ?? 'T', 1, 1)));
            $cInitials = trim($cInitials) ?: 'ST';

            $courseCode = trim((string) ($child->course ?: 'Student'));
            $sectionText = trim((string) ($child->section ?: ''));
            $sectionLabel = $sectionText !== '' ? trim($courseCode . ' ' . $sectionText) : $courseCode;
            $termMeta = 'Year ' . ($child->year_level ?: '1') . ' · Sem ' . ($child->semester ?: '1');

            $rateVal = (int) $data->rate;
            $rateTone = $data->total === 0 ? '' : ($rateVal >= 90 ? 'is-emerald' : ($rateVal >= 75 ? 'is-amber' : 'is-danger'));
            $kpiBreakdown = $data->present . 'P · ' . $data->late . 'L'
                . ((int) ($data->excused ?? 0) > 0 ? ' · ' . (int) $data->excused . 'E' : '');
            $recordedAbsent = (int) ($data->recordedAbsent ?? $data->absent);
            $missedSessions = (int) ($data->missedSessions ?? 0);
            $subjectStats = $data->subjectStats ?? collect();
            $upcomingSchedule = $data->upcomingSchedule ?? collect();
            $presenceLabel = $data->presenceLabel ?? 'Linked · Active enrollment';
            $presenceActive = (bool) ($data->presenceActive ?? false);
        @endphp

        <div class="pf-stack"
             id="childView_{{ $child->id }}"
             data-parent-child-panel="{{ $child->id }}"
             data-parent-selected-child="{{ $selectedChild?->id }}"
             role="region"
             aria-label="Overview for {{ $child->name }}"
             @if(!$selectedChild || $selectedChild->id !== $child->id) hidden inert @endif>

            {{-- Compact Selected Child Hero Card (Desktop bar + Mobile tap-to-switch) --}}
            <section class="pf-child-hero">
                <div class="pf-child-hero-main pf-child-hero-desktop-copy">
                    <div class="pf-child-avatar-sq">
                        @if($hasChildAvatar)
                            <img src="{{ $childAvatarUrl }}" alt="{{ $child->name }}">
                        @else
                            {{ $cInitials }}
                        @endif
                    </div>
                    <div class="pf-child-hero-copy">
                        <div class="pf-child-hero-name-row">
                            <h2 class="pf-child-hero-name">{{ $child->name }}</h2>
                            @if($child->student_number)
                                <span class="pf-id-chip" title="Official Student ID">{{ $child->student_number }}</span>
                            @endif
                            <span class="pf-child-hero-meta">· {{ $sectionLabel }} · {{ $termMeta }}</span>
                        </div>
                        <div class="pf-presence-line {{ $presenceActive ? 'is-active' : '' }}">
                            <span class="pf-presence-dot" aria-hidden="true"></span>
                            <span>{{ $presenceLabel }}</span>
                        </div>
                    </div>
                </div>

                {{-- Mobile Child Switcher Hero --}}
                <button type="button" class="pf-mobile-switch-trigger" data-open-child-picker aria-label="Switch child ({{ $child->name }})">
                    <div class="pf-child-avatar-sq">
                        @if($hasChildAvatar)
                            <img src="{{ $childAvatarUrl }}" alt="{{ $child->name }}">
                        @else
                            {{ $cInitials }}
                        @endif
                    </div>
                    <div class="pf-child-hero-copy">
                        <div class="pf-child-hero-name-row" style="gap:5px;flex-wrap:nowrap;">
                            <span class="pf-child-hero-name" style="font-size:13.5px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;">{{ $child->name }}</span>
                            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="var(--pf-rose)" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" style="flex-shrink:0;" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg>
                        </div>
                        <div class="pf-child-hero-meta" style="font-size:11px;">{{ $sectionLabel }} · {{ $termMeta }}</div>
                    </div>
                </button>
                <div class="pf-presence-line d-md-none {{ $presenceActive ? 'is-active' : '' }}">
                    <span class="pf-presence-dot" aria-hidden="true"></span>
                    <span>{{ $presenceLabel }}</span>
                </div>
            </section>

            @if(isset($announcements) && $announcements->isNotEmpty())
                <a class="pf-link" href="#parentAnnouncementsSection">Family announcements ({{ $announcements->count() }}) &darr;</a>
            @endif
            <div class="pf-kpi-grid">
                <div class="pf-kpi-card">
                    <span class="pf-kpi-label">Attendance Rate</span>
                    <div class="pf-kpi-val-row">
                        <span class="pf-kpi-val {{ $rateTone }}">{{ $data->total === 0 ? '—' : $rateVal . '%' }}</span>
                        <span class="pf-kpi-sub pf-tabular" title="Present · Late{{ ((int) ($data->excused ?? 0)) > 0 ? ' · Excused' : '' }}">{{ $kpiBreakdown }}</span>
                    </div>
                </div>

                <div class="pf-kpi-card">
                    <span class="pf-kpi-label">Attendance streak</span>
                    <div class="pf-kpi-val-row">
                        <span class="pf-kpi-val">{{ $data->streak }} <span class="pf-kpi-unit">{{ $data->streak === 1 ? 'day' : 'days' }}</span></span>
                        <span class="pf-kpi-sub {{ $data->streak > 0 ? 'is-emerald' : '' }}">{{ $data->streak > 0 ? 'Consistent' : 'Starting' }}</span>
                    </div>
                </div>

                <div class="pf-kpi-card">
                    <span class="pf-kpi-label">Absences</span>
                    <div class="pf-kpi-val-row">
                        <span class="pf-kpi-val {{ $data->absent === 0 ? 'is-emerald' : 'is-amber' }}">{{ $data->absent }}</span>
                        <span class="pf-kpi-sub pf-tabular" @if($missedSessions > 0) title="{{ $recordedAbsent }} recorded absences + {{ $missedSessions }} unlogged historical class sessions" @endif>
                            @if($data->absent === 0)
                                Clear standing
                            @elseif($missedSessions > 0)
                                {{ $recordedAbsent }} logged · {{ $missedSessions }} unlogged
                            @else
                                Needs review
                            @endif
                        </span>
                    </div>
                </div>

                <a href="{{ route('parent.excuses', ['child_id' => $child->id]) }}" class="pf-kpi-card">
                    <div class="pf-kpi-label-row">
                        <span class="pf-kpi-label">Pending Excuses</span>
                        @if($data->pendingExcuses > 0)
                            <span class="pf-oc-badge" style="min-width:17px;height:17px;font-size:9.5px;">{{ $data->pendingExcuses }}</span>
                        @endif
                    </div>
                    <div class="pf-kpi-val-row">
                        <span class="pf-kpi-val">{{ $data->pendingExcuses }}</span>
                        <span class="pf-kpi-sub is-rose">Manage &rarr;</span>
                    </div>
                </a>
            </div>

            {{-- Balanced Dense 2-Column Bento Grid (7 / 5) --}}
            <div class="pf-bento-grid">
                {{-- Left Column: Subject Attendance Breakdown + Recent attendance --}}
                <div class="pf-bento-col">
                    <section class="pf-card is-tight">
                        <div class="pf-card-head">
                            <div class="pf-card-title-group">
                                <h3 class="pf-card-title">Recent attendance</h3>
                            </div>
                            <div style="display:flex;align-items:center;gap:12px;">
                                <a href="{{ route('parent.child.report', $child) }}" class="pf-link" style="color:var(--pf-text-secondary);" download>PDF Report</a>
                                <a href="{{ route('parent.calendar', ['child_id' => $child->id]) }}#attendance-records" class="pf-link">View full log</a>
                            </div>
                        </div>

                        @if($child->attendances->isNotEmpty())
                            <div class="pf-list-divide">
                                @foreach($child->attendances->take(5) as $att)
                                    @php
                                        $st = strtolower((string) ($att->status ?? 'absent'));
                                        $pillCls = $att->excused
                                            ? 'pf-pill-sky'
                                            : ($st === 'present' ? 'pf-pill-emerald' : ($st === 'late' ? 'pf-pill-amber' : 'pf-pill-rose'));
                                        $statusLabel = $att->excused ? 'Excused' : ucfirst($st);
                                        $timeFmt = $att->time_in ? \Carbon\Carbon::parse($att->time_in)->format('g:i A') : '—';
                                    @endphp
                                    <div class="pf-list-row">
                                        <div class="pf-list-row-copy">
                                            <div class="pf-list-row-title">
                                                <span class="pf-subject-code">{{ $att->subject->code ?? $att->subject_code }}</span>
                                                <span>{{ $att->subject->name ?? $att->subject_code }}</span>
                                            </div>
                                            <div class="pf-list-row-meta">
                                                {{ \Carbon\Carbon::parse($att->date)->format('M d, Y') }} · {{ $timeFmt }}
                                            </div>
                                        </div>
                                        <div class="pf-list-row-actions">
                                            @if($att->excuseSubmission)
                                                @php
                                                    $exSt = strtolower((string) $att->excuseSubmission->status);
                                                    $exLabel = $exSt === 'rejected' ? 'Declined' : ucfirst($exSt);
                                                @endphp
                                                <a href="{{ route('parent.excuse.show', $att->excuseSubmission->id) }}" class="pf-link" style="font-size:11px;">Excuse: {{ $exLabel }}</a>
                                            @elseif(in_array($st, ['absent', 'late'], true) && !$att->excused)
                                                <a href="{{ route('parent.child.excuse', [$child, $att]) }}" class="pf-btn pf-btn-ghost is-sm">Excuse</a>
                                            @endif
                                            <span class="pf-pill {{ $pillCls }}">{{ $statusLabel }}</span>
                                        </div>
                                    </div>
                                @endforeach
                            </div>
                        @else
                            <div class="pf-empty" style="padding:24px 12px;">
                                <p class="pf-empty-title" style="font-size:13px;">No attendance check-ins yet</p>
                                <p class="pf-empty-text">Attendance logs for {{ $child->name }} will appear here once recorded.</p>
                            </div>
                        @endif
                    </section>

                    <section class="pf-card is-tight">
                        <div class="pf-card-head">
                            <div class="pf-card-title-group">
                                <h3 class="pf-card-title">Subject Attendance Breakdown</h3>
                                <span class="pf-card-sub">{{ $subjectStats->count() }} enrolled {{ $subjectStats->count() === 1 ? 'subject' : 'subjects' }}</span>
                            </div>
                            <a href="{{ route('parent.calendar', ['child_id' => $child->id]) }}" class="pf-link">Open Calendar</a>
                        </div>

                        @if($subjectStats->isNotEmpty())
                            <div class="pf-subject-list">
                                @foreach($subjectStats as $sub)
                                    @php
                                        $hasLogs = (int) ($sub->total ?? 0) > 0 && $sub->rate !== null;
                                        $barTone = !$hasLogs ? '' : ($sub->rate >= 95 ? 'is-emerald' : ($sub->rate >= 85 ? 'is-rose' : 'is-amber'));
                                        $barWidth = $hasLogs ? max(0, min(100, (int) $sub->rate)) : 0;
                                        $subCounts = $sub->present . ' Present · ' . $sub->late . ' Late · ' . $sub->absent . ' Absent'
                                            . ((int) ($sub->excused ?? 0) > 0 ? ' · ' . (int) $sub->excused . ' Excused' : '');
                                    @endphp
                                    <a href="{{ route('parent.calendar', ['child_id' => $child->id, 'subject' => $sub->code]) }}#attendance-records" class="pf-subject-item">
                                        <div class="pf-subject-top">
                                            <div class="pf-subject-title-wrap">
                                                <span class="pf-subject-code">{{ $sub->code }}</span>
                                                <span class="pf-subject-name">{{ $sub->name }}</span>
                                            </div>
                                            <span class="pf-subject-rate {{ $barTone }}">{{ $hasLogs ? $sub->rate . '%' : '—' }}</span>
                                        </div>
                                        <div class="pf-progress-track">
                                            <div class="pf-progress-fill {{ $barTone }}" style="width: {{ $barWidth }}%;"></div>
                                        </div>
                                        <div class="pf-subject-foot">
                                            <span>{{ $hasLogs ? $subCounts : 'No recorded sessions yet' }}</span>
                                            <span class="pf-subject-foot-status {{ $sub->absent > 0 ? 'is-warn' : '' }}">
                                                @if(!$hasLogs)
                                                    No logs
                                                @elseif($sub->absent > 0)
                                                    {{ $sub->absent }} {{ \Illuminate\Support\Str::plural('absence', $sub->absent) }}
                                                @else
                                                    On track
                                                @endif
                                            </span>
                                        </div>
                                    </a>
                                @endforeach
                            </div>
                        @else
                            <div class="pf-empty" style="padding:24px 12px;">
                                <p class="pf-empty-title" style="font-size:13px;">No subject records yet</p>
                                <p class="pf-empty-text">Subject attendance rates will appear here once classes and sessions are recorded.</p>
                            </div>
                        @endif
                    </section>
                </div>

                {{-- Right Column: Warnings & Notices + Class Schedule --}}
                <div class="pf-bento-col">
                    <section class="pf-card is-tight {{ $data->warnings->isNotEmpty() ? 'pf-active-warnings' : '' }}">
                        <div class="pf-card-head">
                            <h3 class="pf-card-title">Warnings &amp; Notices</h3>
                            <span class="pf-card-sub">{{ $data->warningsTotal ?? $data->warnings->count() }} active</span>
                        </div>

                        @if($data->warnings->isEmpty())
                            <div class="pf-standing-good">
                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M20 13c0 5-3.5 7.5-7.66 8.95a1 1 0 0 1-.67-.01C7.5 20.5 4 18 4 13V6a1 1 0 0 1 1-1c2 0 4.5-1.2 6.24-2.72a1.17 1.17 0 0 1 1.52 0C14.51 3.81 17 5 19 5a1 1 0 0 1 1 1z"/><path d="m9 12 2 2 4-4"/></svg>
                                <div>
                                    <div class="pf-standing-good-title">Good Attendance Standing</div>
                                    <div class="pf-standing-good-text">{{ $child->name }} has no active absence warnings for Sem {{ $child->semester ?: '1' }}.</div>
                                </div>
                            </div>
                        @else
                            <div class="pf-stack" style="gap:8px;">
                                @foreach($data->warnings->take(3) as $warning)
                                    <div class="pf-warning-box {{ $warning->type === 'warning_consecutive_3' ? 'is-severe' : '' }}">
                                        <div class="pf-warning-top">
                                            <span class="pf-warning-sev">{{ $warning->type === 'warning_consecutive_3' ? 'OSAS Required' : ($warning->type === 'warning' ? 'Warning' : 'Advisory') }}</span>
                                            <span class="pf-card-sub">{{ $warning->created_at->format('M d, Y') }}</span>
                                        </div>
                                        <div class="pf-warning-subj">{{ $warning->subject->name ?? $warning->subject_code }}</div>
                                        <p class="pf-warning-msg">{{ \Illuminate\Support\Str::limit($warning->message, 120) }}</p>
                                    </div>
                                @endforeach
                            </div>
                        @endif

                        <div class="pf-card-footer-row">
                            <span>Attendance &amp; school notifications</span>
                            <div style="display:flex;align-items:center;gap:12px;">
                                @if($data->warnings->isNotEmpty())
                                    <a href="{{ route('parent.child.warnings', $child) }}" class="pf-link">All warnings</a>
                                @endif
                                <a href="{{ route('parent.notifications', ['child_id' => $child->id]) }}" class="pf-link">View alerts &rarr;</a>
                            </div>
                        </div>
                    </section>

                    <section class="pf-card is-tight">
                        <div class="pf-card-head">
                            <h3 class="pf-card-title">Class Schedule</h3>
                            <a href="{{ route('parent.schedule', ['child_id' => $child->id]) }}" class="pf-link">Full week</a>
                        </div>

                        @if($upcomingSchedule->isNotEmpty())
                            <div class="pf-sched-mini-list">
                                @foreach($upcomingSchedule->take(4) as $cls)
                                    <div class="pf-sched-mini-item">
                                        <div class="pf-sched-mini-top">
                                            <span class="pf-subject-code">{{ $cls->code }}</span>
                                            <span class="pf-subject-name">{{ $cls->name }}</span>
                                        </div>
                                        <div class="pf-sched-mini-meta">{{ $cls->day }} · {{ $cls->time }} · {{ $cls->room }}</div>
                                    </div>
                                @endforeach
                            </div>
                        @else
                            <div class="pf-empty" style="padding:22px 12px;">
                                <p class="pf-empty-title" style="font-size:13px;">No scheduled classes</p>
                                <p class="pf-empty-text">Weekly class slots will appear here once assigned to {{ $child->name }}.</p>
                            </div>
                        @endif
                    </section>
                </div>
            </div>
        </div>
    @empty
        <section class="pf-card">
            <div class="pf-empty">
                <div class="pf-empty-icon">
                    <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><line x1="19" x2="19" y1="8" y2="14"/><line x1="22" x2="16" y1="11" y2="11"/></svg>
                </div>
                <h2 class="pf-empty-title">No children linked yet</h2>
                <p class="pf-empty-text">Connect your child's student account using their official Student ID and 6-digit link code to monitor attendance, notices, and excuse letters.</p>
                <a href="{{ route('parent.link.form') }}" class="pf-btn pf-btn-primary" style="margin-top:8px;">
                    <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><line x1="19" x2="19" y1="8" y2="14"/><line x1="22" x2="16" y1="11" y2="11"/></svg>
                    <span>Link a Student</span>
                </a>
            </div>
        </section>
    @endforelse
    @if(isset($announcements) && $announcements->isNotEmpty())
        <section class="pf-card is-tight" id="parentAnnouncementsSection" aria-label="School announcements">
            <div class="pf-card-head">
                <div class="pf-card-title-group">
                    <h2 class="pf-card-title">School &amp; Class Announcements</h2>
                    <span class="pf-card-sub">{{ $announcements->count() }} latest</span>
                </div>
            </div>
            <div class="pf-announce-list">
                @foreach($announcements as $announcement)
                    <details class="pf-announce-item">
                        <summary>
                            <span class="pf-announce-title">{{ $announcement->title }}</span>
                            <span class="pf-pill pf-pill-brand">{{ $announcement->target_audience ?? 'All' }}</span>
                        </summary>
                        <p class="pf-announce-body">{{ $announcement->content }}</p>
                        <div class="pf-announce-meta">
                            <span>{{ $announcement->author->name ?? 'Administration' }}</span>
                            <span>·</span>
                            <span>{{ ($announcement->scheduled_for ?? $announcement->created_at)->diffForHumans() }}</span>
                        </div>
                    </details>
                @endforeach
            </div>
        </section>
    @endif
</div>
@endsection
