@extends('layouts.app')

@section('title', 'Subjects')

@section('content')
@php
    $isReadOnlyAuditor = !auth()->user()->canMutateAsAdmin();
    $filtered = request()->hasAny(['search', 'course', 'year_level', 'semester', 'teacher']);
    $years = [1 => '1st year', 2 => '2nd year', 3 => '3rd year', 4 => '4th year', 5 => '5th year'];
    $semesters = [1 => '1st semester', 2 => '2nd semester', 3 => 'Summer'];
@endphp
<div class="admin-page-heading">
    <div>
        <h1 data-same-title class="saas-heading saas-heading-lg">Subjects &amp; enrollment</h1>
        <p class="saas-text-muted" style="margin:0;">Choose a subject to manage its student list, assigned teacher or schedule.</p>
    </div>

    <div class="admin-page-actions">
        <a href="{{ route('admin.class-terms.index') }}" class="saas-btn saas-btn-secondary"><i class="bi bi-calendar-range" aria-hidden="true"></i> Class terms</a>
        @unless($isReadOnlyAuditor)
        <a href="{{ route('admin.subjects.create') }}" class="saas-btn saas-btn-primary"><i class="bi bi-plus-lg" aria-hidden="true"></i> Add Subject</a>
        @endunless
    </div>
</div>

<div class="saas-card">
    <div class="saas-card-header">
        <form class="ac-filters" data-compact-filters method="GET" action="{{ route('admin.subjects') }}">
            <div class="is-search"><label class="saas-label" for="subjectSearch">Search</label><input type="search" id="subjectSearch" name="search" class="saas-input" placeholder="Code, subject or teacher" maxlength="100" value="{{ request('search') }}"></div>
            <div class="is-pick"><label class="saas-label" for="subjectCourse">Course</label><select id="subjectCourse" name="course" class="saas-input saas-select"><option value="">All courses</option>@foreach($courses as $code)<option value="{{ $code }}" @selected(request('course') === $code)>{{ $code }}</option>@endforeach</select></div>
            <div class="is-pick"><label class="saas-label" for="subjectYear">Year level</label><select id="subjectYear" name="year_level" class="saas-input saas-select"><option value="">All years</option>@foreach($years as $value => $label)<option value="{{ $value }}" @selected((string) request('year_level') === (string) $value)>{{ $label }}</option>@endforeach</select></div>
            <div class="is-pick"><label class="saas-label" for="subjectSemester">Semester</label><select id="subjectSemester" name="semester" class="saas-input saas-select"><option value="">All semesters</option>@foreach($semesters as $value => $label)<option value="{{ $value }}" @selected((string) request('semester') === (string) $value)>{{ $label }}</option>@endforeach</select></div>
            <div class="is-pick"><label class="saas-label" for="subjectTeacher">Teacher</label><select id="subjectTeacher" name="teacher" class="saas-input saas-select"><option value="">Any teacher</option><option value="none" @selected(request('teacher') === 'none')>No teacher this term</option></select></div>
            <button type="submit" class="saas-btn saas-btn-secondary"><i class="bi bi-funnel" aria-hidden="true"></i> Filter</button>
            @if($filtered)<a href="{{ route('admin.subjects') }}" class="saas-btn saas-btn-secondary">Clear</a>@endif
        </form>
    </div>

    <div class="saas-table-container" style="border:none; border-radius:0;">
        <table class="saas-table ac-table">
            <thead>
                <tr>
                    <th>Subject</th>
                    <th>Course</th>
                    <th>Term</th>
                    <th>Teacher</th>
                    <th class="is-actions">Actions</th>
                </tr>
            </thead>
            <tbody>
                @forelse($subjects as $subject)
                <tr class="row-compact">
                    <td class="ac-lead">
                        <div class="ac-person"><div>
                        <div class="ac-title">{{ $subject->name }}</div>
                        <div class="ac-sub"><span class="ac-code">{{ $subject->code }}</span>@if($subject->section) · Section {{ $subject->section }}@endif</div>
                        </div><button type="button" class="row-toggle" data-row-toggle aria-expanded="false" aria-label="Details for {{ $subject->code }}, {{ $subject->name }}"><i class="bi bi-chevron-down" aria-hidden="true"></i></button></div>
                    </td>
                    <td data-label="Course">
                        <div>
                            <span class="saas-badge saas-badge-info">{{ $subject->course ?: 'No course' }}</span>
                            <div class="ac-sub">{{ $years[$subject->year_level] ?? 'No year level' }}</div>
                        </div>
                    </td>
                    <td data-label="Term">
                        <div>
                            {{ $subject->academicYear->name ?? 'No term' }}
                            <div class="ac-sub">{{ $semesters[$subject->semester] ?? 'No semester' }}</div>
                        </div>
                    </td>
                    <td data-label="Teacher">
                        @if($subject->instructorUser)
                            <span>{{ $subject->instructorUser->name }}</span>
                        @else
                            <span class="saas-badge saas-badge-warning">No teacher</span>
                        @endif
                    </td>
                    <td class="ac-last">
                        <div class="ac-actions">
                            <a href="{{ route('admin.enrollments.index', $subject) }}" class="ac-act" title="Student List"><i class="bi bi-people" aria-hidden="true"></i> Student List</a>
                            <x-action-menu label="Actions for {{ $subject->code }}">
                            <a href="{{ route('admin.class-schedules.index', ['subject_id' => $subject->id]) }}" class="ac-act" title="Schedule"><i class="bi bi-clock" aria-hidden="true"></i><span class="ac-word" aria-hidden="true">Schedule</span><span class="visually-hidden">Schedule of {{ $subject->code }}</span></a>
                            @can('administer', \App\Models\ClassStudentAssistant::class)
                            <a href="{{ route('admin.subjects.assistants.index', $subject) }}" class="ac-act" title="Student assistants"><i class="bi bi-person-badge" aria-hidden="true"></i><span class="ac-word" aria-hidden="true">Assistants</span><span class="visually-hidden">Student assistants of {{ $subject->code }}</span></a>
                            @endcan
                            @unless($isReadOnlyAuditor)
                            <a href="{{ route('admin.subjects.edit', $subject) }}" class="ac-act" title="Edit"><i class="bi bi-pencil" aria-hidden="true"></i><span class="ac-word" aria-hidden="true">Edit</span><span class="visually-hidden">Edit {{ $subject->code }}</span></a>
                            <form action="{{ route('admin.subjects.destroy', $subject->id) }}" method="POST" data-af-confirm="Delete {{ $subject->code }}, {{ $subject->name }}?" data-af-confirm-title="Delete subject" data-af-confirm-label="Delete" data-af-confirm-tone="danger">
                                @csrf @method('DELETE')
                                <button type="submit" class="ac-act is-danger" title="Delete"><i class="bi bi-trash" aria-hidden="true"></i><span class="ac-word" aria-hidden="true">Delete</span><span class="visually-hidden">Delete {{ $subject->code }}</span></button>
                            </form>
                            @endunless
                            </x-action-menu>
                        </div>
                    </td>
                </tr>
                @empty
                <tr>
                    <td colspan="5">
                        <div class="ac-empty">
                            <i class="bi bi-journal-bookmark" aria-hidden="true"></i>
                            <strong>No subjects found</strong>
                            <p>{{ $filtered ? 'No subject matches these filters.' : 'Subjects you add or import appear here.' }}</p>
                            @if($filtered)
                                <a href="{{ route('admin.subjects') }}" class="saas-btn saas-btn-secondary">Clear filters</a>
                            @elseif(!$isReadOnlyAuditor)
                                <a href="{{ route('admin.subjects.create') }}" class="saas-btn saas-btn-primary"><i class="bi bi-plus-lg" aria-hidden="true"></i> Add Subject</a>
                            @endif
                        </div>
                    </td>
                </tr>
                @endforelse
            </tbody>
        </table>
    </div>

    @if($subjects->hasPages())
    <div class="ac-foot">
        <span>Showing {{ $subjects->firstItem() ?? 0 }} to {{ $subjects->lastItem() ?? 0 }} of {{ $subjects->total() }} subjects</span>
        {{ $subjects->links('pagination::bootstrap-5') }}
    </div>
    @endif
</div>
@endsection
