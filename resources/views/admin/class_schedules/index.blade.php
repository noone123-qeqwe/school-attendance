@extends('layouts.app')

@section('title', 'Class Schedules & Room Assignment')

@section('content')
@php($isReadOnlyAuditor = auth()->user()->admin_sub_role === 'auditor')
<style>
    /* Modals */
    .sch-modal-backdrop {
        display: none;
        position: fixed;
        inset: 0;
        background: rgba(0, 0, 0, 0.75);
        backdrop-filter: blur(8px);
        -webkit-backdrop-filter: blur(8px);
        z-index: 1050;
        align-items: center;
        justify-content: center;
        padding: 20px;
        opacity: 0;
        transition: opacity 0.25s ease;
    }
    .sch-modal-backdrop.show {
        display: flex;
        opacity: 1;
    }
    .sch-modal-card {
        width: 100%;
        max-width: 620px;
        background: var(--af-surface);
        border: 1px solid var(--af-border-strong);
        border-radius: 18px;
        box-shadow: 0 24px 60px rgba(0, 0, 0, 0.8), 0 0 20px var(--af-border-strong);
        transform: scale(0.95);
        transition: transform 0.25s cubic-bezier(0.16, 1, 0.3, 1);
        overflow: hidden;
    }
    .sch-modal-backdrop.show .sch-modal-card {
        transform: scale(1);
    }
    .sch-modal-header {
        padding: 20px 24px;
        border-bottom: 1px solid var(--af-border-strong);
        display: flex;
        align-items: center;
        justify-content: space-between;
        background: var(--af-surface-2);
    }
    .sch-modal-title {
        font-size: 1.15rem;
        font-weight: 700;
        color: var(--af-text);
        display: flex;
        align-items: center;
        gap: 10px;
    }
    .sch-modal-close {
        background: transparent;
        border: none;
        color: var(--af-text-muted);
        font-size: 1.1rem;
        cursor: pointer;
        padding: 4px;
        border-radius: 6px;
        transition: 0.2s ease;
        transition-property: color, background-color, border-color, box-shadow, opacity, transform, scale;
    }
    .sch-modal-close:hover {
        color: var(--af-text);
        background: rgba(255, 255, 255, 0.08);
    }
    .sch-modal-body {
        padding: 24px;
    }
    .sch-modal-footer {
        padding: 16px 24px;
        border-top: 1px solid var(--af-border-strong);
        background: var(--af-surface-2);
        display: flex;
        justify-content: flex-end;
        gap: 12px;
    }
    .sch-form-label {
        display: block;
        font-size: 0.82rem;
        font-weight: 600;
        text-transform: uppercase;
        letter-spacing: 0.04em;
        color: var(--af-rose);
        margin-bottom: 8px;
    }
    .sch-form-control {
        width: 100%;
        background: var(--af-input-bg);
        border: 1px solid var(--af-border-strong);
        color: var(--af-text);
        padding: 10px 14px;
        border-radius: 10px;
        font-size: 0.9rem;
        outline: none;
        transition: 0.2s ease;
        transition-property: color, background-color, border-color, box-shadow, opacity, transform, scale;
    }
    .sch-form-control:focus {
        border-color: var(--af-rose);
        box-shadow: 0 0 0 3px var(--af-border-strong);
        background: var(--af-input-bg);
    }
    .sch-form-control option {
        background-color: var(--af-surface);
        color: var(--af-text);
    }
</style>

@if($errors->any())
<div class="af-flash-banner is-error mb-3" role="alert">
    <div>
        <div style="font-weight: 600; margin-bottom: 4px;">Please check the following errors:</div>
        <ul style="margin: 0; padding-left: 20px; font-size: 0.85rem;">
            @foreach($errors->all() as $error)
                <li>{{ $error }}</li>
            @endforeach
        </ul>
    </div>
</div>
@endif

<div class="admin-page-heading">
    <div>
        <h1 data-same-title class="saas-heading saas-heading-lg">Class schedules</h1>
        <p class="saas-text-muted" style="margin:0;">{{ $isReadOnlyAuditor ? 'See each class time, teacher, section and room.' : 'Set each class time, teacher, section and room. Publish when the timetable is ready.' }}</p>
    </div>
    @unless($isReadOnlyAuditor)
    <div class="admin-page-actions">
        <button type="button" class="saas-btn saas-btn-primary" onclick="openModal('addScheduleModal')"><i class="bi bi-plus-lg" aria-hidden="true"></i> Add schedule</button>
    </div>
    @endunless
</div>

<section class="saas-card ac-notice" aria-labelledby="publishTitle">
    <div class="ac-notice-icon"><i class="bi bi-megaphone" aria-hidden="true"></i></div>
    <div class="ac-notice-body">
        <h2 id="publishTitle">{{ $isReadOnlyAuditor ? 'Schedule status' : 'Publish schedules' }}
            @if($academicYear)
                @if($isSchedulePublished)
                    <span class="saas-badge saas-badge-success">Published {{ $publication->published_at->diffForHumans() }}</span>
                @elseif($publication)
                    <span class="saas-badge saas-badge-warning">Changes not published</span>
                @else
                    <span class="saas-badge saas-badge-warning">Not published yet</span>
                @endif
            @endif
        </h2>
        @if($academicYear)
            <p>{{ $academicYear->name }}, {{ $academicYear->semester_label }}. {{ $isReadOnlyAuditor ? 'Students already see their classes.' : 'Students already see their classes. Publishing notifies students and teachers whose schedule is new or changed.' }}</p>
        @else
            <p>{{ $isReadOnlyAuditor ? 'No current academic term is set.' : 'Set a current academic term before publishing schedules.' }}</p>
        @endif
    </div>
    @if($academicYear)
        @php($canPublishSchedule = !$isSchedulePublished && (($publicationStatus['schedule_count'] ?? 0) > 0 || $publication))
        @unless($isReadOnlyAuditor)
        <form method="POST" action="{{ route('admin.class-schedules.publish') }}" style="margin:0;" data-af-confirm="Publish the current schedule and notify students and teachers whose schedules changed?" data-af-confirm-title="Publish schedule" data-af-confirm-label="Publish" data-af-confirm-tone="primary">
            @csrf
            <button type="submit" class="saas-btn saas-btn-primary" @disabled(!$canPublishSchedule)>{{ $isSchedulePublished ? 'Schedules Published' : ($publication ? 'Publish Schedule Changes' : 'Publish Schedules') }}</button>
        </form>
        @endunless
    @elseif(!$isReadOnlyAuditor)
        <a href="{{ route('admin.academic-years.index') }}" class="saas-btn saas-btn-primary">Set Current Term</a>
    @endif
</section>

<div class="af-kpi-grid ac-kpis">
    @foreach([['Time slots', 'total', 'bi-calendar2-week'], ['Classes', 'subjects', 'bi-book'], ['Sections', 'sections', 'bi-diagram-3'], ['Rooms', 'rooms', 'bi-door-closed']] as [$label, $key, $icon])
    <div class="af-kpi-card">
        <div class="af-kpi-top"><span class="af-kpi-label">{{ $label }}</span><span class="af-kpi-icon" aria-hidden="true"><i class="bi {{ $icon }}"></i></span></div>
        <div class="af-kpi-bottom"><span class="af-kpi-val">{{ number_format($stats[$key] ?? 0) }}</span></div>
    </div>
    @endforeach
</div>

<!-- Main Table Card -->
<div class="saas-card" style="margin-bottom:24px;">
    <div class="saas-card-header">
        <form method="GET" action="{{ route('admin.class-schedules.index') }}" class="ac-filters" data-compact-filters>
            <div class="is-search"><label class="saas-label" for="scheduleSearch">Search</label><input type="search" id="scheduleSearch" name="search" class="saas-input" placeholder="Class, room or teacher" value="{{ request('search') }}"></div>
            <div class="is-pick"><label class="saas-label" for="scheduleDay">Day</label><select id="scheduleDay" name="day" class="saas-input saas-select">
                <option value="">All days</option>
                @foreach(['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'] as $d)
                    <option value="{{ $d }}" @selected(request('day') === $d)>{{ $d }}</option>
                @endforeach
            </select></div>
            <div class="is-pick"><label class="saas-label" for="scheduleSection">Section</label><select id="scheduleSection" name="section_id" class="saas-input saas-select">
                <option value="">All sections</option>
                @foreach($sections as $sec)
                    <option value="{{ $sec->id }}" @selected(request('section_id') == $sec->id)>{{ $sec->name }}</option>
                @endforeach
            </select></div>
            <button type="submit" class="saas-btn saas-btn-secondary"><i class="bi bi-funnel" aria-hidden="true"></i> Filter</button>
            @if(request()->hasAny(['search', 'day', 'section_id', 'subject_id']))
                <a href="{{ route('admin.class-schedules.index') }}" class="saas-btn saas-btn-secondary">Clear</a>
            @endif
        </form>
    </div>

    <div class="saas-table-container" style="border:none; border-radius:0;">
        <table class="saas-table ac-table">
            <thead>
                <tr>
                    <th>Class</th>
                    <th>Section</th>
                    <th>Teacher</th>
                    <th>Time</th>
                    <th>Room</th>
                    <th class="is-actions">Actions</th>
                </tr>
            </thead>
            <tbody>
                @forelse($schedules as $schedule)
                <tr class="row-compact">
                    <td class="ac-lead">
                        <div class="ac-person"><div>
                        <div class="ac-title">{{ $schedule->subject->name ?? 'Untitled Class' }}</div>
                        <div class="ac-sub row-more"><span class="ac-code">{{ $schedule->subject->code ?? 'N/A' }}</span> · {{ $schedule->subject->course ?? 'General' }} · {{ $schedule->subject->units ?? 3 }} units</div>
                        <div class="ac-sub row-brief">{{ substr($schedule->day_of_week, 0, 3) }} {{ \Carbon\Carbon::parse($schedule->start_time)->format('g:i A') }} &ndash; {{ \Carbon\Carbon::parse($schedule->end_time)->format('g:i A') }} · {!! $schedule->teacher ? e($schedule->section->name ?? 'No section') : '<span class="is-amber">No teacher</span>' !!}</div>
                        </div><button type="button" class="row-toggle" data-row-toggle aria-expanded="false" aria-label="Details for {{ $schedule->subject->name ?? 'this class' }}, {{ $schedule->day_of_week }}"><i class="bi bi-chevron-down" aria-hidden="true"></i></button></div>
                    </td>
                    <td data-label="Section">{{ $schedule->section->name ?? 'N/A' }}</td>
                    <td data-label="Teacher">
                        @if($schedule->teacher)
                            <div>{{ $schedule->teacher->name }}<div class="ac-sub">{{ $schedule->teacher->employee_id ?? 'Teacher' }}</div></div>
                        @else
                            <span class="saas-badge saas-badge-warning">No teacher</span>
                        @endif
                    </td>
                    <td data-label="Time"><div>{{ $schedule->day_of_week }}<div class="ac-sub" style="white-space:nowrap;">{{ \Carbon\Carbon::parse($schedule->start_time)->format('g:i A') }} &ndash; {{ \Carbon\Carbon::parse($schedule->end_time)->format('g:i A') }}</div></div></td>
                    <td data-label="Room">{{ $schedule->room ?: 'TBA' }}</td>
                    <td class="ac-last">
                        @unless($isReadOnlyAuditor)
                        <div class="ac-actions">
                            <x-action-menu label="Actions for {{ $schedule->subject->code ?? 'schedule' }}, {{ $schedule->day_of_week }}">
                            <button type="button"
                                    class="ac-act"
                                    title="Edit Schedule"
                                    data-edit-schedule="1"
                                    data-id="{{ $schedule->id }}"
                                    data-subject-id="{{ $schedule->subject_id }}"
                                    data-section-id="{{ $schedule->section_id }}"
                                    data-teacher-id="{{ $schedule->teacher_id ?? '' }}"
                                    data-day="{{ $schedule->day_of_week }}"
                                    data-start="{{ \Carbon\Carbon::parse($schedule->start_time)->format('H:i') }}"
                                    data-end="{{ \Carbon\Carbon::parse($schedule->end_time)->format('H:i') }}"
                                    data-room="{{ $schedule->room }}">
                                <i class="bi bi-pencil" aria-hidden="true"></i><span class="ac-word" aria-hidden="true">Edit</span><span class="visually-hidden">Edit {{ $schedule->subject->code ?? 'schedule' }}, {{ $schedule->day_of_week }}</span>
                            </button>
                            <form action="{{ route('admin.class-schedules.destroy', $schedule) }}" method="POST" data-af-confirm="Remove this schedule slot?" data-af-confirm-title="Remove schedule slot" data-af-confirm-label="Remove" data-af-confirm-tone="danger">
                                @csrf
                                @method('DELETE')
                                <button type="submit" class="ac-act is-danger" title="Delete Schedule"><i class="bi bi-trash" aria-hidden="true"></i><span class="ac-word" aria-hidden="true">Delete</span><span class="visually-hidden">Delete {{ $schedule->subject->code ?? 'schedule' }}, {{ $schedule->day_of_week }}</span>
                                </button>
                            </form>
                            </x-action-menu>
                        </div>
                        @else
                            <span class="admin-secondary-text">View only</span>
                        @endunless
                    </td>
                </tr>
                @empty
                <tr>
                    <td colspan="6">
                        <div class="ac-empty">
                            <i class="bi bi-calendar2-week" aria-hidden="true"></i>
                            <strong>No class schedules found</strong>
                            @if(request()->hasAny(['search', 'day', 'section_id', 'subject_id']))
                                <p>No scheduled class matches your search or filters.</p>
                                <a href="{{ route('admin.class-schedules.index') }}" class="saas-btn saas-btn-secondary">Clear filters</a>
                            @else
                                <p>Give a class its section, teacher, room and time.</p>
                            @endif
                            @unless($isReadOnlyAuditor)
                            <button type="button" class="saas-btn saas-btn-primary" onclick="openModal('addScheduleModal')"><i class="bi bi-plus-lg" aria-hidden="true"></i> Add schedule</button>
                            @endunless
                        </div>
                    </td>
                </tr>
                @endforelse
            </tbody>
        </table>
    </div>

    @if($schedules->hasPages())
    <div class="ac-foot">
        <span>Showing {{ $schedules->firstItem() ?? 0 }} to {{ $schedules->lastItem() ?? 0 }} of {{ $schedules->total() }} time slots</span>
        {{ $schedules->links('pagination::bootstrap-5') }}
    </div>
    @endif
</div>

@if($misSlots->isNotEmpty())
<div class="saas-card" style="margin-bottom:24px;">
    <div class="saas-card-header">
        <div>
            <h2 class="saas-heading" style="font-size:1rem;">Classes from MIS</h2>
            <p class="ac-sub" style="margin-bottom:0;">These schedules come from MIS documents and cannot be edited here.</p>
        </div>
    </div>
    <div class="saas-table-container" style="border:none; border-radius:0;">
        <table class="saas-table ac-table">
            <thead>
                <tr><th>Class</th><th>MIS section</th><th>Teacher</th><th>Time</th><th>Room</th></tr>
            </thead>
            <tbody>
                @foreach($misSlots as $slot)
                <tr class="row-compact">
                    <td class="ac-lead"><div class="ac-person"><div><div class="ac-title">{{ $slot->subject->name }}</div><div class="ac-sub ac-code row-more">{{ $slot->subject->code }}</div>
                        <div class="ac-sub row-brief">{{ substr($slot->day, 0, 3) }} {{ \Carbon\Carbon::parse($slot->start_time)->format('g:i A') }} &ndash; {{ \Carbon\Carbon::parse($slot->end_time)->format('g:i A') }} · {!! $slot->subject->instructorUser ? e($slot->subject->code) : '<span class="is-amber">No teacher</span>' !!}</div>
                        </div><button type="button" class="row-toggle" data-row-toggle aria-expanded="false" aria-label="Details for {{ $slot->subject->name }}, {{ $slot->day }}"><i class="bi bi-chevron-down" aria-hidden="true"></i></button></div></td>
                    <td data-label="MIS section"><div>{{ $slot->subject->mis_section_no }}@if($slot->subject->academicYear)<div class="ac-sub">{{ $slot->subject->academicYear->name }}, {{ $slot->subject->academicYear->semester_label }}</div>@endif</div></td>
                    <td data-label="Teacher">
                        @if($slot->subject->instructorUser)
                            {{ $slot->subject->instructorUser->name }}
                        @else
                            <span class="saas-badge saas-badge-warning">No teacher</span>
                        @endif
                    </td>
                    <td data-label="Time"><div>{{ $slot->day }}<div class="ac-sub" style="white-space:nowrap;">{{ \Carbon\Carbon::parse($slot->start_time)->format('g:i A') }} &ndash; {{ \Carbon\Carbon::parse($slot->end_time)->format('g:i A') }}</div></div></td>
                    <td data-label="Room">{{ $slot->room ?: 'TBA' }}</td>
                </tr>
                @endforeach
            </tbody>
        </table>
    </div>
    @if($misSlots->hasPages())
    <div class="ac-foot"><span>{{ $misSlots->total() }} time slots</span>{{ $misSlots->links('pagination::bootstrap-5') }}</div>
    @endif
</div>
@endif

<!-- Add Schedule Modal -->
<div id="addScheduleModal" class="sch-modal-backdrop" onclick="if(event.target === this) closeModal('addScheduleModal')">
    <div class="sch-modal-card">
        <div class="sch-modal-header">
            <div class="sch-modal-title">
                <i class="bi bi-calendar-plus-fill"></i>
                <span>Assign Class Schedule</span>
            </div>
            <button type="button" class="sch-modal-close" onclick="closeModal('addScheduleModal')" aria-label="Close modal">
                <i class="bi bi-x-lg" aria-hidden="true"></i>
            </button>
        </div>
        <form data-guard-unsaved action="{{ route('admin.class-schedules.store') }}" method="POST">
            @csrf
            <div class="sch-modal-body">
                <div class="sch-form-pair">
                    <div>
                        <label class="sch-form-label">Class</label>
                        <select name="subject_id" class="sch-form-control" required>
                            <option value="">-- Select Class --</option>
                            @foreach($subjects as $subject)
                                <option value="{{ $subject->id }}" {{ request('subject_id') == $subject->id ? 'selected' : '' }}>
                                    {{ $subject->code }} - {{ $subject->name }} ({{ $subject->course }})
                                </option>
                            @endforeach
                        </select>
                    </div>

                    <div>
                        <label class="sch-form-label">Section</label>
                        <select name="section_id" class="sch-form-control" required>
                            <option value="">-- Select Section --</option>
                            @foreach($sections as $section)
                                <option value="{{ $section->id }}">
                                    {{ $section->name }} ({{ $section->course->code ?? 'N/A' }})
                                </option>
                            @endforeach
                        </select>
                    </div>
                </div>

                <div style="margin-bottom: 16px;">
                    <label class="sch-form-label">Teacher</label>
                    <select name="teacher_id" class="sch-form-control" required>
                        <option value="">-- Select Teacher --</option>
                        @foreach($teachers as $teacher)
                            <option value="{{ $teacher->id }}">
                                {{ $teacher->name }} ({{ $teacher->employee_id ?? 'Teacher' }})
                            </option>
                        @endforeach
                    </select>
                </div>

                <div class="sch-form-times">
                    <div>
                        <label class="sch-form-label">Day of Week</label>
                        <select name="day_of_week" class="sch-form-control" required>
                            @foreach(['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'] as $day)
                                <option value="{{ $day }}">{{ $day }}</option>
                            @endforeach
                        </select>
                    </div>

                    <div>
                        <label class="sch-form-label">Start Time</label>
                        <input type="time" name="start_time" class="sch-form-control" required>
                    </div>

                    <div>
                        <label class="sch-form-label">End Time</label>
                        <input type="time" name="end_time" class="sch-form-control" required>
                    </div>
                </div>

                <div style="margin-bottom: 0;">
                    <label class="sch-form-label">Room / Laboratory</label>
                    <input type="text" name="room" class="sch-form-control" placeholder="e.g. Rm 304, Computer Lab 2, Main Gym" required>
                </div>
            </div>
            <div class="sch-modal-footer">
                <button type="button" class="saas-btn saas-btn-secondary" onclick="closeModal('addScheduleModal')">Cancel</button>
                <button type="submit" class="saas-btn saas-btn-primary">
                    <i class="bi bi-check2-circle"></i> Save Schedule
                </button>
            </div>
        </form>
    </div>
</div>

<!-- Edit Schedule Modal -->
<div id="editScheduleModal" class="sch-modal-backdrop" onclick="if(event.target === this) closeModal('editScheduleModal')">
    <div class="sch-modal-card">
        <div class="sch-modal-header">
            <div class="sch-modal-title">
                <i class="bi bi-pencil-square"></i>
                <span>Edit Class Schedule</span>
            </div>
            <button type="button" class="sch-modal-close" onclick="closeModal('editScheduleModal')" aria-label="Close modal">
                <i class="bi bi-x-lg" aria-hidden="true"></i>
            </button>
        </div>
        <form data-guard-unsaved id="editScheduleForm" method="POST" action="">
            @csrf
            @method('PUT')
            <div class="sch-modal-body">
                <div class="sch-form-pair">
                    <div>
                        <label class="sch-form-label">Class</label>
                        <select name="subject_id" id="edit_subject_id" class="sch-form-control" required>
                            @foreach($subjects as $subject)
                                <option value="{{ $subject->id }}">
                                    {{ $subject->code }} - {{ $subject->name }} ({{ $subject->course }})
                                </option>
                            @endforeach
                        </select>
                    </div>

                    <div>
                        <label class="sch-form-label">Section</label>
                        <select name="section_id" id="edit_section_id" class="sch-form-control" required>
                            @foreach($sections as $section)
                                <option value="{{ $section->id }}">
                                    {{ $section->name }} ({{ $section->course->code ?? 'N/A' }})
                                </option>
                            @endforeach
                        </select>
                    </div>
                </div>

                <div style="margin-bottom: 16px;">
                    <label class="sch-form-label">Teacher</label>
                    <select name="teacher_id" id="edit_teacher_id" class="sch-form-control" required>
                        <option value="">-- Select Teacher --</option>
                        @foreach($teachers as $teacher)
                            <option value="{{ $teacher->id }}">
                                {{ $teacher->name }} ({{ $teacher->employee_id ?? 'Teacher' }})
                            </option>
                        @endforeach
                    </select>
                </div>

                <div class="sch-form-times">
                    <div>
                        <label class="sch-form-label">Day of Week</label>
                        <select name="day_of_week" id="edit_day_of_week" class="sch-form-control" required>
                            @foreach(['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'] as $day)
                                <option value="{{ $day }}">{{ $day }}</option>
                            @endforeach
                        </select>
                    </div>

                    <div>
                        <label class="sch-form-label">Start Time</label>
                        <input type="time" name="start_time" id="edit_start_time" class="sch-form-control" required>
                    </div>

                    <div>
                        <label class="sch-form-label">End Time</label>
                        <input type="time" name="end_time" id="edit_end_time" class="sch-form-control" required>
                    </div>
                </div>

                <div style="margin-bottom: 0;">
                    <label class="sch-form-label">Room / Laboratory</label>
                    <input type="text" name="room" id="edit_room" class="sch-form-control" required>
                </div>
            </div>
            <div class="sch-modal-footer">
                <button type="button" class="saas-btn saas-btn-secondary" onclick="closeModal('editScheduleModal')">Cancel</button>
                <button type="submit" class="saas-btn saas-btn-primary">
                    <i class="bi bi-check2-circle"></i> Save Changes
                </button>
            </div>
        </form>
    </div>
</div>

@endsection

@push('scripts')
<script @cspNonce>
    function openModal(id) {
        const modal = document.getElementById(id);
        if (!modal) return;
        modal.classList.add('show');
    }

    function closeModal(id) {
        const modal = document.getElementById(id);
        if (!modal) return;
        modal.classList.remove('show');
    }

    function openEditScheduleModal(id, subjectId, sectionId, teacherId, day, startTime, endTime, room) {
        const form = document.getElementById('editScheduleForm');
        form.action = "{{ url('admin/class-schedules') }}/" + Number.parseInt(id, 10);

        document.getElementById('edit_subject_id').value = subjectId;
        document.getElementById('edit_section_id').value = sectionId;
        document.getElementById('edit_teacher_id').value = teacherId !== null && teacherId !== '' ? teacherId : '';
        document.getElementById('edit_day_of_week').value = day;
        document.getElementById('edit_start_time').value = startTime;
        document.getElementById('edit_end_time').value = endTime;
        document.getElementById('edit_room').value = room || '';

        openModal('editScheduleModal');
    }

    document.addEventListener('click', function(e) {
        const btn = e.target.closest('[data-edit-schedule]');
        if (!btn) return;
        openEditScheduleModal(
            btn.getAttribute('data-id'),
            btn.getAttribute('data-subject-id'),
            btn.getAttribute('data-section-id'),
            btn.getAttribute('data-teacher-id'),
            btn.getAttribute('data-day'),
            btn.getAttribute('data-start'),
            btn.getAttribute('data-end'),
            btn.getAttribute('data-room')
        );
    });

    document.addEventListener('keydown', function(e) {
        if (e.key === 'Escape') {
            closeModal('addScheduleModal');
            closeModal('editScheduleModal');
        }
    });
</script>
@endpush
