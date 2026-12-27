@extends('layouts.app')

@section('title', 'Courses')

@section('content')
@php($isReadOnlyAuditor = auth()->user()->admin_sub_role === 'auditor')
<div class="admin-page-heading">
    <div>
        <h1 data-same-title class="saas-heading saas-heading-lg" style="margin-bottom:4px;">Courses & programs</h1>
        <p class="saas-text-muted" style="margin:0;">Manage degree programs and course offerings.</p>
    </div>

    <div class="admin-page-actions">
        @unless($isReadOnlyAuditor)<button class="saas-btn saas-btn-primary" onclick="openModal('addCourseModal')">
            <i class="bi bi-plus-lg"></i> Add Course
        </button>@endunless
    </div>
</div>


<div class="saas-card" style="margin-bottom:24px;">
    <div class="saas-card-header">
        <form class="ac-filters" data-compact-filters method="GET" action="{{ route('admin.courses.index') }}">
            <div class="is-search"><label class="saas-label" for="academicSearch">Search courses</label><input type="search" id="academicSearch" name="search" value="{{ request('search') }}" maxlength="100" class="saas-input" placeholder="Code or name"></div>
            <div class="is-pick"><label class="saas-label" for="academicGroup">Department</label><select id="academicGroup" name="department_id" class="saas-input saas-select"><option value="">All departments</option>@foreach($departments as $group)<option value="{{ $group->id }}" @selected((string) request('department_id') === (string) $group->id)>{{ $group->code }}</option>@endforeach</select></div>
            <button type="submit" class="saas-btn saas-btn-secondary"><i class="bi bi-funnel" aria-hidden="true"></i> Filter</button>
            @if(request()->hasAny(['search', 'department_id', 'course_id', 'sort']))<a href="{{ route('admin.courses.index') }}" class="saas-btn saas-btn-secondary">Clear</a>@endif
        </form>
    </div>
    <div class="saas-table-container" style="border:none; border-radius:0;">
        <table class="saas-table ac-table">
            <thead>
                <tr>
                    <th>Program</th>
                    <th>Department</th>
                    <th>Sections</th>
                    <th class="is-actions">Actions</th>
                </tr>
            </thead>
            <tbody>
                @forelse($courses as $course)
                <tr>
                    <td class="ac-lead"><div class="ac-title">{{ $course->name }}</div><div class="ac-sub ac-code">{{ $course->code }}</div></td>
                    <td>{{ $course->department->name ?? 'Unassigned' }}</td>
                    <td>{{ $course->sections_count }}</td>
                    <td class="ac-last"><div class="ac-actions">
                        @unless($isReadOnlyAuditor)
                        <x-action-menu label="Actions for {{ $course->code }}">
                        <button type="button" class="ac-act" title="Edit course" data-admin-edit-record="{{ json_encode($course->only(['code', 'name', 'description', 'department_id'])) }}" data-edit-target="courseEditor" data-edit-url="{{ route('admin.courses.update', $course) }}"><i class="bi bi-pencil" aria-hidden="true"></i><span class="ac-word" aria-hidden="true">Edit</span><span class="visually-hidden">Edit {{ $course->code }}</span></button>
                        <form action="{{ route('admin.courses.destroy', $course) }}" method="POST" class="d-inline" data-af-confirm="Delete {{ $course->code }}, {{ $course->name }}?" data-af-confirm-title="Delete course" data-af-confirm-label="Delete" data-af-confirm-tone="danger">
                            @csrf @method('DELETE')
                            <button type="submit" class="ac-act is-danger" title="Delete course"><i class="bi bi-trash" aria-hidden="true"></i><span class="ac-word" aria-hidden="true">Delete</span><span class="visually-hidden">Delete {{ $course->code }}</span></button>
                        </form>
                        </x-action-menu>
                        @else <span class="saas-text-muted">Read only</span> @endunless
                    </div></td>
                </tr>
                @empty
                <tr>
                    <td colspan="5" style="text-align:center; padding:48px 20px;">
                        <i class="bi bi-mortarboard saas-text-muted" style="font-size:3rem; margin-bottom:16px; display:block; opacity:0.5;"></i>
                        <div class="saas-heading" style="font-size:1.1rem; margin-bottom:8px;">No courses found</div>
                        <p class="saas-text-muted" style="margin-bottom:20px; max-width:400px; margin-inline:auto;">Get started by adding your first degree program or course offering.</p>
                        @unless($isReadOnlyAuditor)<button class="saas-btn saas-btn-primary" onclick="openModal('addCourseModal')">
                            <i class="bi bi-plus-lg"></i> Add Course
                        </button>@endunless
                    </td>
                </tr>
                @endforelse
            </tbody>
        </table>
    </div>

    @if($courses->hasPages())
    <div class="ac-foot">
        <span>Showing {{ $courses->firstItem() ?? 0 }} to {{ $courses->lastItem() ?? 0 }} of {{ $courses->total() }} courses</span>
        {{ $courses->links('pagination::bootstrap-5') }}
    </div>
    @endif
</div>

<!-- Add Course Modal -->
<div class="saas-modal-backdrop" id="addCourseModal" style="display:none; position:fixed; inset:0; background:rgba(0,0,0,0.6); backdrop-filter:blur(4px); z-index:9999; align-items:center; justify-content:center; opacity:0; transition:opacity 0.2s;">
    <div class="saas-card" style="width:100%; max-width:500px; transform:scale(0.95); transition:transform 0.2s;" id="addCourseCard">
        <div class="saas-card-header">
            <div class="saas-heading saas-heading-sm">Add New Course</div>
            <button onclick="closeModal('addCourseModal')" style="background:none; border:none; color:var(--saas-text-muted); cursor:pointer;"><i class="bi bi-x-lg"></i></button>
        </div>
        <form data-guard-unsaved action="{{ route('admin.courses.store') }}" method="POST">
            @csrf
            <div class="saas-card-body">
                <div class="saas-form-group">
                    <label class="saas-label">Department</label>
                    <select name="department_id" class="saas-input saas-select" required>
                        <option value="">Select Department...</option>
                        @foreach($departments as $dept)
                            <option value="{{ $dept->id }}">{{ $dept->name }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="saas-form-group">
                    <label class="saas-label">Course Code</label>
                    <input type="text" name="code" class="saas-input" placeholder="e.g. BSCS" required>
                </div>
                <div class="saas-form-group">
                    <label class="saas-label">Program Name</label>
                    <input type="text" name="name" class="saas-input" placeholder="e.g. Bachelor of Science in Computer Science" required>
                </div>
                <x-more label="Add a description (optional)">
                <div class="saas-form-group" style="margin-bottom:0;">
                    <label class="saas-label">Description (Optional)</label>
                    <textarea name="description" class="saas-input" rows="3" placeholder="Brief description..."></textarea>
                </div>
                </x-more>
            </div>
            <div class="saas-card-body" style="border-top:1px solid var(--saas-border); display:flex; justify-content:flex-end; gap:12px; background:rgba(0,0,0,0.2);">
                <button type="button" class="saas-btn saas-btn-secondary" onclick="closeModal('addCourseModal')">Cancel</button>
                <button type="submit" class="saas-btn saas-btn-primary">Save Course</button>
            </div>
        </form>
    </div>
</div>
@unless($isReadOnlyAuditor)
    @include('partials.admin-record-editor', ['editorId' => 'courseEditor', 'recordType' => 'course', 'editorDepartments' => $departments])
@endunless
@endsection

@push('scripts')
<script @cspNonce>
    function openModal(id) {
        const modal = document.getElementById(id);
        const card = modal.querySelector('.saas-card');
        modal.style.display = 'flex';
        void modal.offsetWidth;
        modal.style.opacity = '1';
        card.style.transform = 'scale(1)';
    }

    function closeModal(id) {
        const modal = document.getElementById(id);
        const card = modal.querySelector('.saas-card');
        modal.style.opacity = '0';
        card.style.transform = 'scale(0.95)';
        setTimeout(() => {
            modal.style.display = 'none';
        }, 200);
    }
</script>
@endpush
