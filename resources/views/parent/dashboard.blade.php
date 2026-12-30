@extends('layouts.app')
@section('page-title', 'Family Overview')

@push('styles')
<link rel="stylesheet" href="{{ asset('css/dashboard-content.css') }}?v={{ filemtime(public_path('css/dashboard-content.css')) }}">
<link rel="stylesheet" href="{{ asset('css/parent-overview.css') }}?v={{ filemtime(public_path('css/parent-overview.css')) }}">
@endpush

@section('content')
<div class="pf-stack pf-family dashboard-content">
    @if($childrenData->count() > 1)
    <section aria-label="All children">
        <div class="pf-children" role="tablist" aria-label="Choose a child">
            @foreach($childrenData as $summary)
            @php
                $summaryRate = (int) $summary->rate;
                $summaryTone = \App\Support\AttendanceRate::pick($summary->total === 0 ? null : $summaryRate, 'is-emerald', 'is-amber', 'is-danger');
                $summarySelected = $selectedChild?->id === $summary->child->id;
            @endphp
            <button type="button" role="tab" id="childTab_{{ $summary->child->id }}" class="pf-child-tab {{ $summarySelected ? 'active' : '' }}"
                    data-parent-child-tab="{{ $summary->child->id }}" aria-controls="childView_{{ $summary->child->id }}"
                    aria-selected="{{ $summarySelected ? 'true' : 'false' }}" tabindex="{{ $summarySelected ? '0' : '-1' }}">
                <span class="pf-child-tab-name">{{ $summary->child->name }}</span>
                <span class="pf-child-tab-note">@if($summary->warningsTotal > 0)<span class="is-warn">{{ $summary->warningsTotal }} {{ Str::plural('warning', $summary->warningsTotal) }}</span> · @endif{{ $summary->classDay->summary }}</span>
                <span class="pf-child-tab-rate pf-kpi-val {{ $summaryTone }}"><span class="visually-hidden">Attendance rate </span>{{ $summary->total === 0 ? '—' : $summaryRate . '%' }}</span>
            </button>
            @endforeach
        </div>
    </section>
    @endif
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
            $termMeta = collect([
                $sectionLabel,
                $child->year_level ? 'Year ' . $child->year_level : null,
                $child->semester ? 'Sem ' . $child->semester : null,
            ])->filter()->implode(' · ');
            $rateVal = (int) $data->rate;
            $rateTone = \App\Support\AttendanceRate::pick($data->total === 0 ? null : $rateVal, 'is-emerald', 'is-amber', 'is-danger');
            $counts = ['present' => $data->present, 'late' => $data->late, 'excused' => $data->excused, 'absent' => $data->absent];
            $missedSessions = (int) ($data->missedSessions ?? 0);
            $subjectStats = $data->subjectStats ?? collect();
            $classDay = $data->classDay;
            $subjectNames = $subjectStats->pluck('name', 'code');
            $recentRecords = $child->attendances->take(5);
            $eligible = $child->attendances->filter(fn ($record) => in_array($record->status, ['Absent', 'Late'], true)
                && !$record->excused && !$record->excuseSubmission && $record->date->lte(today('Asia/Manila')));
            $needsAction = $eligible->isNotEmpty() || $data->pendingExcuses > 0 || $announcements->isNotEmpty();
        @endphp

        <div class="pf-stack"
             id="childView_{{ $child->id }}"
             data-parent-child-panel="{{ $child->id }}"
             data-parent-selected-child="{{ $selectedChild?->id }}"
             role="{{ $childrenData->count() > 1 ? 'tabpanel' : 'region' }}"
             aria-label="Overview for {{ $child->name }}"
             @if(!$selectedChild || $selectedChild->id !== $child->id) hidden inert @endif>

            <section class="pf-card pf-family-summary" aria-label="Student attendance overview">
                <div class="pf-student-head">
                    <div class="pf-child-hero-main">
                        <div class="pf-child-avatar-sq" aria-hidden="true">
                            @if($hasChildAvatar)
                                <img src="{{ $childAvatarUrl }}" alt="">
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
                            </div>
                            <div class="pf-child-hero-meta">{{ $termMeta }}</div>
                        </div>
                    </div>
                    @if($childrenData->count() === 1)
                        <a href="{{ route('parent.link.form') }}" class="pf-btn pf-btn-ghost is-sm pf-link-student">
                            <i class="bi bi-person-plus" aria-hidden="true"></i> <span>Link another child</span>
                        </a>
                    @endif
                </div>

                <div class="pf-summary-grid">
                    <div class="pf-today">
                        <div class="pf-today-head">
                            <h3>Today</h3>
                            <span>{{ $classDay->date->format('l, M j') }}</span>
                        </div>
                        @if($classDay->today->isNotEmpty())
                            <ul class="pf-today-list">
                                @foreach($classDay->today as $class)
                                    @php
                                        $classTone = [
                                            'present' => 'pf-pill-emerald', 'late' => 'pf-pill-amber', 'absent' => 'pf-pill-rose',
                                            'excused' => 'pf-pill-sky', 'now' => 'pf-pill-brand',
                                        ][$class->state] ?? null;
                                    @endphp
                                    <li @class(['is-now' => $class->state === 'now'])>
                                        <span class="pf-today-time">
                                            @if($class->start)
                                                {{ $class->start->format('g:i A') }}
                                                @if($class->end)<small>to {{ $class->end->format('g:i A') }}</small>@endif
                                            @else
                                                —
                                            @endif
                                        </span>
                                        <span class="pf-today-class">
                                            <strong>{{ $class->name }}</strong>
                                            <small>{{ $class->code }}@if($class->room) · {{ $class->room }}@endif</small>
                                        </span>
                                        <span class="{{ $classTone ? 'pf-pill ' . $classTone : 'pf-today-plain' }}">{{ $class->label }}</span>
                                    </li>
                                @endforeach
                            </ul>
                        @else
                            <p class="pf-today-none">{{ $classDay->closedFor ? 'No classes today: ' . $classDay->closedFor . '.' : 'No classes today.' }}</p>
                            @if($nextDay = $classDay->upcoming->first())
                                <p class="pf-today-next">Next class: {{ $nextDay->label }}@if($nextDay->classes->first()->start) at {{ $nextDay->classes->first()->start->format('g:i A') }}@endif, {{ $nextDay->classes->first()->name }}</p>
                            @endif
                        @endif
                    </div>

                    <div class="pf-rate">
                        <a class="pf-attendance-link" href="{{ route('parent.calendar', ['child_id' => $child->id]) }}#attendance-records">
                            <div class="pf-rate-line">
                                <h3>Attendance rate</h3>
                                <strong class="pf-kpi-val {{ $rateTone }}">{{ $data->total === 0 ? '—' : $rateVal . '%' }}</strong>
                            </div>
                            <x-attendance-distribution :counts="$counts" />
                        </a>
                        @if($data->streak > 0 || $missedSessions > 0)
                            <p class="pf-rate-note">
                                @if($data->streak > 0){{ $data->streak }} {{ Str::plural('day', $data->streak) }} in a row without an absence.@endif
                                @if($missedSessions > 0){{ $missedSessions }} of the absences {{ $missedSessions === 1 ? 'is a class' : 'are classes' }} with no check-in.@endif
                            </p>
                        @endif
                    </div>
                </div>
            </section>

            @if($needsAction)
                <section class="pf-card is-tight pf-attention" aria-labelledby="attentionTitle_{{ $child->id }}">
                    <h3 class="pf-card-title" id="attentionTitle_{{ $child->id }}">{{ $eligible->isNotEmpty() || $data->pendingExcuses > 0 ? 'Needs your attention' : 'For you' }}</h3>
                    <ul>
                        @foreach($eligible->take(3) as $att)
                            @php
                                $code = $att->subject_code ?: $att->subject?->code;
                                $name = $att->subject?->name ?? $subjectNames->get($code) ?? $att->subject_name ?? $code;
                            @endphp
                            <li>
                                <span class="pf-attention-mark {{ $att->status === 'Late' ? 'is-late' : 'is-absent' }}" aria-hidden="true"></span>
                                <span class="pf-attention-copy">
                                    <strong>{{ $att->status === 'Late' ? 'Late for' : 'Absent from' }} {{ $name }}</strong>
                                    <small>{{ $att->date->format('l, M j') }} · No excuse sent</small>
                                </span>
                                <a href="{{ route('parent.child.excuse', [$child, $att]) }}" class="pf-btn {{ $loop->first ? 'pf-btn-primary' : 'pf-btn-ghost' }} is-sm"
                                   aria-label="Submit excuse for {{ $code }} on {{ $att->date->format('M j, Y') }}">Submit excuse</a>
                            </li>
                        @endforeach
                        @if($eligible->count() > 3)
                            <li>
                                <span class="pf-attention-mark" aria-hidden="true"></span>
                                <span class="pf-attention-copy"><strong>{{ $eligible->count() - 3 }} more without an excuse</strong></span>
                                <a href="{{ route('parent.calendar', ['child_id' => $child->id]) }}#attendance-records" class="pf-link">See records</a>
                            </li>
                        @endif
                        @if($data->pendingExcuses > 0)
                            <li>
                                <span class="pf-attention-mark is-pending" aria-hidden="true"></span>
                                <span class="pf-attention-copy">
                                    <strong>{{ $data->pendingExcuses }} excuse {{ Str::plural('request', $data->pendingExcuses) }} pending</strong>
                                    <small>Waiting for the teacher's answer</small>
                                </span>
                                <a href="{{ route('parent.excuses', ['child_id' => $child->id, 'status' => 'pending']) }}" class="pf-link">View {{ Str::plural('request', $data->pendingExcuses) }}</a>
                            </li>
                        @endif
                        @if($announcements->isNotEmpty())
                            <li>
                                <span class="pf-attention-mark is-news" aria-hidden="true"></span>
                                <span class="pf-attention-copy">
                                    <strong>{{ $announcements->count() }} school {{ Str::plural('announcement', $announcements->count()) }}</strong>
                                    <small>{{ Str::limit($announcements->first()->title, 60) }}</small>
                                </span>
                                <a href="#parentAnnouncementsSection" class="pf-link">Read</a>
                            </li>
                        @endif
                    </ul>
                </section>
            @elseif($data->warnings->isEmpty() && $data->total > 0)
                <p class="pf-all-clear"><i class="bi bi-check-circle" aria-hidden="true"></i> Nothing needs your action right now.</p>
            @endif

            <div class="pf-bento-grid">
                <div class="pf-bento-col">
                    <section class="pf-card is-tight">
                        <div class="pf-card-head">
                            <div class="pf-card-title-group">
                                <h3 class="pf-card-title">Recent attendance</h3>
                            </div>
                            <div class="pf-record-links">
                                <a href="{{ route('parent.child.report', $child) }}" class="pf-link" download>PDF Report</a>
                                <a href="{{ route('parent.calendar', ['child_id' => $child->id]) }}#attendance-records" class="pf-link">All records</a>
                            </div>
                        </div>

                        @if($recentRecords->isNotEmpty())
                            <div class="pf-log">
                                @foreach($recentRecords as $att)
                                    @php
                                        $status = $att->excused ? 'Excused' : ucfirst(strtolower((string) $att->status));
                                        $pillCls = match ($status) {
                                            'Excused' => 'pf-pill-sky',
                                            'Present' => 'pf-pill-emerald',
                                            'Late' => 'pf-pill-amber',
                                            default => 'pf-pill-rose',
                                        };
                                        $code = $att->subject_code ?: $att->subject?->code;
                                        $name = $att->subject?->name ?? $subjectNames->get($code) ?? $att->subject_name;
                                        $exSt = strtolower((string) $att->excuseSubmission?->status);
                                        $recordDate = $att->date->toDateString();
                                        $recordUrl = route('parent.calendar', [
                                            'child_id' => $child->id, 'subject' => $code,
                                            'date_from' => $recordDate, 'date_to' => $recordDate,
                                        ]) . '#attendance-records';
                                    @endphp
                                    <div class="pf-log-row">
                                        <span class="pf-log-date"><b>{{ $att->date->format('M j') }}</b> {{ $att->date->format('D') }}</span>
                                        <a href="{{ $recordUrl }}" class="pf-log-copy">
                                            <span class="pf-log-name">{{ $name ?: $code }}</span>
                                            <span class="pf-log-meta">{{ $code }}@if($att->time_in) · {{ \Carbon\Carbon::parse($att->time_in)->format('g:i A') }}@endif</span>
                                        </a>
                                        <span class="pf-log-status">
                                            @if($att->excuseSubmission)
                                                <a href="{{ route('parent.excuse.show', $att->excuseSubmission->id) }}" class="pf-link">Excuse {{ $exSt === 'rejected' ? 'declined' : $exSt }}</a>
                                            @endif
                                            <span class="pf-pill {{ $pillCls }}">{{ $status }}</span>
                                        </span>
                                    </div>
                                @endforeach
                            </div>
                        @else
                            <div class="pf-empty" style="padding:24px 12px;">
                                <p class="pf-empty-title" style="font-size:0.8125rem;">No attendance records yet</p>
                                <p class="pf-empty-text">Attendance logs for {{ $child->name }} will appear here once recorded.</p>
                            </div>
                        @endif
                    </section>

                    <section class="pf-card is-tight">
                        <div class="pf-card-head">
                            <div class="pf-card-title-group">
                                <h3 class="pf-card-title">Attendance by class</h3>
                                <span class="pf-card-sub">Recorded classes only</span>
                            </div>
                        </div>

                        @if($subjectStats->isNotEmpty())
                            <div class="pf-subject-list" data-show-first="3" data-show-always=":has(.is-amber, .is-danger)">
                                @foreach($subjectStats as $sub)
                                    @php
                                        $hasLogs = (int) ($sub->total ?? 0) > 0 && $sub->rate !== null;
                                        $barTone = \App\Support\AttendanceRate::pick($hasLogs ? $sub->rate : null, 'is-emerald', 'is-amber', 'is-danger');
                                        $barWidth = $hasLogs ? max(0, min(100, (int) $sub->rate)) : 0;
                                        $subCounts = collect(['present', 'late', 'absent', 'excused'])
                                            ->filter(fn ($key) => (int) $sub->{$key} > 0)
                                            ->map(fn ($key) => (int) $sub->{$key} . ' ' . $key)->implode(', ');
                                    @endphp
                                    <a href="{{ route('parent.calendar', ['child_id' => $child->id, 'subject' => $sub->code]) }}#attendance-records" class="pf-subject-item">
                                        <span class="pf-subject-title-wrap">
                                            <span class="pf-subject-name">{{ $sub->name ?: $sub->code }}</span>
                                            <span class="pf-subject-foot">{{ $sub->code }} · {{ $hasLogs ? $subCounts : 'No recorded sessions yet' }}</span>
                                        </span>
                                        <span class="pf-progress-track"><span class="pf-progress-fill {{ $barTone }}" style="width: {{ $barWidth }}%;"></span></span>
                                        <span class="pf-subject-rate {{ $barTone }}">{{ $hasLogs ? $sub->rate . '%' : '—' }}</span>
                                    </a>
                                @endforeach
                            </div>
                        @else
                            <div class="pf-empty" style="padding:24px 12px;">
                                <p class="pf-empty-title" style="font-size:0.8125rem;">No class records yet</p>
                                <p class="pf-empty-text">Class attendance rates will appear here once classes and sessions are recorded.</p>
                            </div>
                        @endif
                    </section>
                </div>

                {{-- Right Column: Warnings & Notices + Class schedule --}}
                <div class="pf-bento-col">
                    <section class="pf-card is-tight {{ $data->warnings->isNotEmpty() ? 'pf-active-warnings' : '' }}">
                        <div class="pf-card-head">
                            <h3 class="pf-card-title">Warnings &amp; notices</h3>
                            <div class="pf-record-links">
                                @if($data->warnings->isNotEmpty())
                                    <a href="{{ route('parent.child.warnings', $child) }}" class="pf-link">All warnings ({{ $data->warningsTotal }})</a>
                                @endif
                                <a href="{{ route('parent.notifications', ['child_id' => $child->id]) }}" class="pf-link">Alerts</a>
                            </div>
                        </div>

                        @if($data->warnings->isEmpty())
                            <div class="pf-standing-good">
                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M20 13c0 5-3.5 7.5-7.66 8.95a1 1 0 0 1-.67-.01C7.5 20.5 4 18 4 13V6a1 1 0 0 1 1-1c2 0 4.5-1.2 6.24-2.72a1.17 1.17 0 0 1 1.52 0C14.51 3.81 17 5 19 5a1 1 0 0 1 1 1z"/><path d="m9 12 2 2 4-4"/></svg>
                                <div>
                                    <div class="pf-standing-good-title">No attendance warnings</div>
                                    <div class="pf-standing-good-text">Any new warnings for {{ $child->name }} will appear here.</div>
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
                                        <p class="pf-warning-msg"><strong>Sent to {{ $child->name }}:</strong> {{ $warning->message }}</p>
                                    </div>
                                @endforeach
                            </div>
                        @endif

                    </section>

                    <section class="pf-card is-tight">
                        <div class="pf-card-head">
                            <h3 class="pf-card-title">Next classes</h3>
                            <a href="{{ route('parent.schedule', ['child_id' => $child->id]) }}" class="pf-link">Full week</a>
                        </div>

                        @if($classDay->upcoming->isNotEmpty())
                            <div class="pf-next-list">
                                @foreach($classDay->upcoming as $day)
                                    <h4>{{ $day->label }}</h4>
                                    @foreach($day->classes as $class)
                                        <div class="pf-next-item">
                                            <span class="pf-next-time">{{ $class->start?->format('g:i A') ?? 'TBA' }}</span>
                                            <span class="pf-next-copy">
                                                <strong>{{ $class->name }}</strong>
                                                <small>{{ $class->room }} · {{ $class->instructor }}</small>
                                            </span>
                                        </div>
                                    @endforeach
                                @endforeach
                            </div>
                        @else
                            <div class="pf-empty" style="padding:22px 12px;">
                                <p class="pf-empty-title" style="font-size:0.8125rem;">No upcoming classes</p>
                                <p class="pf-empty-text">Classes will appear here once they are on {{ $child->name }}'s schedule.</p>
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
        <section class="pf-card is-tight" id="parentAnnouncementsSection" tabindex="-1" aria-label="School announcements">
            <div class="pf-card-head">
                <div class="pf-card-title-group">
                    <h2 class="pf-card-title">School &amp; class announcements</h2>
                    <span class="pf-card-sub">Latest {{ $announcements->count() }}</span>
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
