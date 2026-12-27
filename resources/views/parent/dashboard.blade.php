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
                $summaryTone = $summary->total === 0 ? '' : ($summaryRate >= 90 ? 'is-emerald' : ($summaryRate >= 75 ? 'is-amber' : 'is-danger'));
                $summarySelected = $selectedChild?->id === $summary->child->id;
            @endphp
            <button type="button" role="tab" id="childTab_{{ $summary->child->id }}" class="pf-child-tab {{ $summarySelected ? 'active' : '' }}"
                    data-parent-child-tab="{{ $summary->child->id }}" aria-controls="childView_{{ $summary->child->id }}"
                    aria-selected="{{ $summarySelected ? 'true' : 'false' }}" tabindex="{{ $summarySelected ? '0' : '-1' }}">
                <span class="pf-child-tab-name">{{ $summary->child->name }}</span>
                <span class="pf-child-tab-note"><span class="{{ $summary->warningsTotal > 0 ? 'is-warn' : '' }}">{{ $summary->warningsTotal > 0 ? $summary->warningsTotal . ' ' . Str::plural('warning', $summary->warningsTotal) : 'No warnings' }}</span> · {{ $summary->presenceLabel }}</span>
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
            $rateTone = $data->total === 0 ? '' : ($rateVal >= 90 ? 'is-emerald' : ($rateVal >= 75 ? 'is-amber' : 'is-danger'));
            $counts = ['present' => $data->present, 'late' => $data->late, 'excused' => $data->excused, 'absent' => $data->absent];
            $recordedAbsent = (int) ($data->recordedAbsent ?? $data->absent);
            $missedSessions = (int) ($data->missedSessions ?? 0);
            $subjectStats = $data->subjectStats ?? collect();
            $upcomingSchedule = $data->upcomingSchedule ?? collect();
            $subjectNames = $subjectStats->pluck('name', 'code');
            $recentRecords = $child->attendances->take(5);
            $eligible = $recentRecords->filter(fn ($record) => in_array($record->status, ['Absent', 'Late'], true)
                && !$record->excused && !$record->excuseSubmission && $record->date->lte(today('Asia/Manila')));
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
                    <div class="pf-presence-line {{ $data->presenceActive ? 'is-active' : '' }}">
                        <span class="pf-presence-dot" aria-hidden="true"></span>
                        <span>{{ $data->presenceLabel }}</span>
                    </div>
                    @if($childrenData->count() > 1)
                        <button type="button" class="pf-btn pf-btn-ghost pf-switch-student" data-open-child-picker
                                aria-haspopup="dialog" aria-controls="pfChildPickerModal" aria-label="Switch child ({{ $child->name }})">
                            <i class="bi bi-people" aria-hidden="true"></i> Switch child
                        </button>
                    @else
                        <a href="{{ route('parent.link.form') }}" class="pf-btn pf-btn-ghost pf-switch-student">
                            <i class="bi bi-person-plus" aria-hidden="true"></i> Link student
                        </a>
                    @endif
                </div>

                <div class="pf-summary-grid">
                    <a class="pf-attendance-link" href="{{ route('parent.calendar', ['child_id' => $child->id]) }}#attendance-records">
                        <div class="pf-rate-line">
                            <h3>Attendance rate</h3>
                            <strong class="pf-kpi-val {{ $rateTone }}">{{ $data->total === 0 ? '—' : $rateVal . '%' }}</strong>
                        </div>
                        <x-attendance-distribution :counts="$counts" />
                    </a>
                    <div class="pf-family-metrics">
                        <div>
                            <h3>Attendance streak</h3>
                            <strong>{{ $data->streak }} {{ Str::plural('day', $data->streak) }}</strong>
                            <small>Excused days included</small>
                        </div>
                        <div>
                            <h3>Absences</h3>
                            <strong>{{ $data->absent }}</strong>
                            <small>{{ $recordedAbsent }} logged · {{ $missedSessions }} unlogged</small>
                        </div>
                    </div>
                    <div class="pf-family-actions">
                        <a href="{{ route('parent.excuses', ['child_id' => $child->id, 'status' => 'pending']) }}">
                            <i class="bi bi-hourglass-split" aria-hidden="true"></i> Pending excuses
                            <b>{{ $data->pendingExcuses }}</b>
                        </a>
                        <a href="{{ route('parent.excuses', ['child_id' => $child->id]) }}">
                            <i class="bi bi-file-earmark-text" aria-hidden="true"></i> All requests
                            <i class="bi bi-chevron-right" aria-hidden="true"></i>
                        </a>
                        @if($announcements->isNotEmpty())
                            <a href="#parentAnnouncementsSection">
                                <i class="bi bi-megaphone" aria-hidden="true"></i> Family announcements
                                <b>{{ $announcements->count() }}</b>
                            </a>
                        @endif
                    </div>
                </div>
            </section>

            <div class="pf-bento-grid">
                <div class="pf-bento-col">
                    <section class="pf-card is-tight">
                        <div class="pf-card-head">
                            <div class="pf-card-title-group">
                                <h3 class="pf-card-title">Recent attendance</h3>
                            </div>
                            <div class="pf-record-links">
                                <a href="{{ route('parent.child.report', $child) }}" class="pf-link" download>PDF Report</a>
                                <a href="{{ route('parent.calendar', ['child_id' => $child->id]) }}#attendance-records" class="pf-link">View full log</a>
                            </div>
                        </div>

                        @if($recentRecords->isNotEmpty())
                            @if($eligible->isNotEmpty() && $eligible->count() < $recentRecords->count())
                                <label class="pf-excuse-filter">
                                    <input type="checkbox" aria-controls="familyRecords_{{ $child->id }}">
                                    Eligible for an excuse request ({{ $eligible->count() }} of {{ $recentRecords->count() }})
                                </label>
                            @endif
                            <div id="familyRecords_{{ $child->id }}" class="pf-list-divide" data-show-first="3" data-show-always=".can-submit">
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
                                        $canSubmit = $eligible->contains($att);
                                        $exSt = strtolower((string) $att->excuseSubmission?->status);
                                        $recordDate = $att->date->toDateString();
                                        $recordUrl = route('parent.calendar', [
                                            'child_id' => $child->id, 'subject' => $code,
                                            'date_from' => $recordDate, 'date_to' => $recordDate,
                                        ]) . '#attendance-records';
                                    @endphp
                                    <div @class(['pf-list-row', 'can-submit' => $canSubmit])>
                                        <a href="{{ $recordUrl }}" class="pf-list-row-copy">
                                            <div class="pf-list-row-title">
                                                <span class="pf-subject-code">{{ $code }}</span>
                                                @if($name && $name !== $code)
                                                    <span>{{ $name }}</span>
                                                @endif
                                            </div>
                                            <div class="pf-list-row-meta">
                                                {{ $att->date->format('M j, Y') }}
                                                @if($att->time_in)
                                                    · {{ \Carbon\Carbon::parse($att->time_in)->format('g:i A') }}
                                                @endif
                                            </div>
                                        </a>
                                        <div class="pf-list-row-actions">
                                            <span class="pf-pill {{ $pillCls }}">{{ $status }}</span>
                                            @if($att->excuseSubmission)
                                                <a href="{{ route('parent.excuse.show', $att->excuseSubmission->id) }}" class="pf-link">
                                                    Excuse · {{ $exSt === 'rejected' ? 'Declined' : ucfirst($exSt) }} &rarr;
                                                </a>
                                            @elseif($canSubmit)
                                                <a href="{{ route('parent.child.excuse', [$child, $att]) }}" class="pf-btn pf-btn-ghost is-sm"
                                                   aria-label="Submit excuse for {{ $code }} on {{ $att->date->format('M j, Y') }}">Submit excuse</a>
                                            @endif
                                        </div>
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
                                <h3 class="pf-card-title">Attendance by subject</h3>
                                <span class="pf-card-sub">{{ $subjectStats->count() }} {{ Str::plural('subject', $subjectStats->count()) }} · logged records only</span>
                            </div>
                            <a href="{{ route('parent.calendar', ['child_id' => $child->id]) }}" class="pf-link">Open calendar</a>
                        </div>

                        @if($subjectStats->isNotEmpty())
                            <div class="pf-subject-list" data-show-first="3" data-show-always=":has(.is-amber, .is-rose)">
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
                                                @if($sub->name && $sub->name !== $sub->code)
                                                    <span class="pf-subject-name">{{ $sub->name }}</span>
                                                @endif
                                            </div>
                                            <span class="pf-subject-rate {{ $barTone }}">{{ $hasLogs ? $sub->rate . '%' : '—' }}</span>
                                        </div>
                                        <div class="pf-progress-track">
                                            <div class="pf-progress-fill {{ $barTone }}" style="width: {{ $barWidth }}%;"></div>
                                        </div>
                                        <div class="pf-subject-foot">
                                            <span>{{ $hasLogs ? $subCounts : 'No recorded sessions yet' }}</span>
                                            <i class="bi bi-chevron-right" aria-hidden="true"></i>
                                        </div>
                                    </a>
                                @endforeach
                            </div>
                        @else
                            <div class="pf-empty" style="padding:24px 12px;">
                                <p class="pf-empty-title" style="font-size:0.8125rem;">No subject records yet</p>
                                <p class="pf-empty-text">Subject attendance rates will appear here once classes and sessions are recorded.</p>
                            </div>
                        @endif
                    </section>
                </div>

                {{-- Right Column: Warnings & Notices + Class schedule --}}
                <div class="pf-bento-col">
                    <section class="pf-card is-tight {{ $data->warnings->isNotEmpty() ? 'pf-active-warnings' : '' }}">
                        <div class="pf-card-head">
                            <h3 class="pf-card-title">Warnings &amp; notices</h3>
                            <span class="pf-card-sub">{{ $data->warningsTotal }} total</span>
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

                        <div class="pf-card-footer-row">
                            <div class="pf-record-links">
                                @if($data->warnings->isNotEmpty())
                                    <a href="{{ route('parent.child.warnings', $child) }}" class="pf-link">All warnings</a>
                                @endif
                                <a href="{{ route('parent.notifications', ['child_id' => $child->id]) }}" class="pf-link">View alerts &rarr;</a>
                            </div>
                        </div>
                    </section>

                    <section class="pf-card is-tight">
                        <div class="pf-card-head">
                            <h3 class="pf-card-title">Class schedule</h3>
                            <a href="{{ route('parent.schedule', ['child_id' => $child->id]) }}" class="pf-link">Full week</a>
                        </div>

                        @if($upcomingSchedule->isNotEmpty())
                            <div class="pf-sched-mini-list">
                                @foreach($upcomingSchedule->take(4)->groupBy('day') as $day => $classes)
                                    @if($loop->iteration === 2)<details class="more"><summary><span class="more-label">Next days</span></summary><div class="more-body">@endif
                                    <h4>{{ $day }}</h4>
                                    @foreach($classes as $cls)
                                        <div class="pf-sched-mini-item">
                                            <div class="pf-sched-mini-top">
                                                <span class="pf-subject-code">{{ $cls->code }}</span>
                                                <span class="pf-subject-name">{{ $cls->name }}</span>
                                            </div>
                                            <div class="pf-sched-mini-meta">{{ $cls->time }} · {{ $cls->room }}</div>
                                            <div class="pf-sched-mini-meta">{{ $cls->instructor }}</div>
                                        </div>
                                    @endforeach
                                    @if($loop->last && $loop->count > 1)</div></details>@endif
                                @endforeach
                            </div>
                        @else
                            <div class="pf-empty" style="padding:22px 12px;">
                                <p class="pf-empty-title" style="font-size:0.8125rem;">No scheduled classes</p>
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
