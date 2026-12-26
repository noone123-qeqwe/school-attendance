@extends('layouts.app')

@section('title', 'Sections')

@section('content')
@php($isReadOnlyAuditor = auth()->user()->admin_sub_role === 'auditor')
<div class="admin-page-heading">
    <div>
        <h1 data-same-title class="saas-heading saas-heading-lg" style="margin-bottom:4px;">Class sections</h1>
        <p class="saas-text-muted" style="margin:0;">Manage student groups and class sections.</p>
    </div>

    <div class="admin-page-actions">
        @unless($isReadOnlyAuditor)<button class="saas-btn saas-btn-primary" onclick="openModal('addSectionModal')">
            <i class="bi bi-plus-lg"></i> Add Section
        </button>@endunless
    </div>
</div>


<div class="saas-card" style="margin-bottom:24px;">
    <div class="saas-card-header">
        <form class="ac-filters" data-compact-filters method="GET" action="{{ route('admin.sections.index') }}">
            <div class="is-search"><label class="saas-label" for="academicSearch">Search sections</label><input type="search" id="academicSearch" name="search" value="{{ request('search') }}" maxlength="100" class="saas-input" placeholder="Section name"></div>
            <div class="is-pick"><label class="saas-label" for="academicGroup">Course</label><select id="academicGroup" name="course_id" class="saas-input saas-select"><option value="">All courses</option>@foreach($courses as $group)<option value="{{ $group->id }}" @selected((string) request('course_id') === (string) $group->id)>{{ $group->code }}</option>@endforeach</select></div>
            <button type="submit" class="saas-btn saas-btn-secondary"><i class="bi bi-funnel" aria-hidden="true"></i> Filter</button>
            @if(request()->hasAny(['search', 'department_id', 'course_id', 'sort']))<a href="{{ route('admin.sections.index') }}" class="saas-btn saas-btn-secondary">Clear</a>@endif
        </form>
    </div>
    <div class="saas-table-container" style="border:none; border-radius:0;">
        <table class="saas-table ac-table">
            <thead>
                <tr>
                    <th>Section</th>
                    <th>Course</th>
                    <th>Year Level</th>
                    <th>Scheduled Classes</th>
                    <th class="is-actions">Actions</th>
                </tr>
            </thead>
            <tbody>
                @forelse($sections as $section)
                <tr class="row-compact">
                    <td class="ac-lead"><div class="ac-person">
                        <div>
                            <div class="ac-title">{{ $section->name }}</div>
                            <div class="ac-sub row-brief">{{ $section->course->code ?? 'No course' }} · Year {{ $section->year_level }} · {{ $section->schedules_count }} {{ Str::plural('class', $section->schedules_count) }}</div>
                        </div>
                        <button type="button" class="row-toggle" data-row-toggle aria-expanded="false" aria-label="Details for {{ $section->name }}"><i class="bi bi-chevron-down" aria-hidden="true"></i></button>
                    </div></td>
                    <td>
                        {{ $section->course->code ?? 'No course' }}
                    </td>
                    <td>
                        Year {{ $section->year_level }}
                    </td>
                    <td>
                        {{ $section->schedules_count }}
                    </td>
                    <td class="ac-last"><div class="ac-actions">
                        @unless($isReadOnlyAuditor)<form action="{{ route('admin.sections.destroy', $section) }}" method="POST" data-af-confirm="Delete section {{ $section->name }}?" data-af-confirm-title="Delete section" data-af-confirm-label="Delete" data-af-confirm-tone="danger">
                            @csrf @method('DELETE')
                            <button type="submit" class="ac-act is-danger" title="Delete"><i class="bi bi-trash" aria-hidden="true"></i><span class="ac-word" aria-hidden="true">Delete</span><span class="visually-hidden">Delete {{ $section->name }}</span></button>
                        </form>@else<span class="saas-text-muted">Read only</span>@endunless
                    </div></td>
                </tr>
                @empty
                <tr>
                    <td colspan="5" style="text-align:center; padding:48px 20px;">
                        <i class="bi bi-diagram-3 saas-text-muted" style="font-size:3rem; margin-bottom:16px; display:block; opacity:0.5;"></i>
                        <div class="saas-heading" style="font-size:1.1rem; margin-bottom:8px;">No sections found</div>
                        <p class="saas-text-muted" style="margin-bottom:20px; max-width:400px; margin-inline:auto;">Add sections to group your students into manageable blocks.</p>
                        @unless($isReadOnlyAuditor)<button class="saas-btn saas-btn-primary" onclick="openModal('addSectionModal')">
                            <i class="bi bi-plus-lg"></i> Add Section
                        </button>@endunless
                    </td>
                </tr>
                @endforelse
            </tbody>
        </table>
    </div>

    @if($sections->hasPages())
    <div class="ac-foot">
        <span>Showing {{ $sections->firstItem() ?? 0 }} to {{ $sections->lastItem() ?? 0 }} of {{ $sections->total() }} sections</span>
        {{ $sections->links('pagination::bootstrap-5') }}
    </div>
    @endif
</div>

<!-- Add Section Modal -->
<div class="saas-modal-backdrop" id="addSectionModal" style="display:none; position:fixed; inset:0; background:rgba(0,0,0,0.6); backdrop-filter:blur(4px); z-index:9999; align-items:center; justify-content:center; opacity:0; transition:opacity 0.2s;">
    <div class="saas-card" style="width:100%; max-width:400px; transform:scale(0.95); transition:transform 0.2s;" id="addSectionCard">
        <div class="saas-card-header">
            <div class="saas-heading saas-heading-sm">Add New Section</div>
            <button onclick="closeModal('addSectionModal')" style="background:none; border:none; color:var(--saas-text-muted); cursor:pointer;"><i class="bi bi-x-lg"></i></button>
        </div>
        <form data-guard-unsaved action="{{ route('admin.sections.store') }}" method="POST">
            @csrf
            <div class="saas-card-body">
                <div class="saas-form-group">
                    <label class="saas-label">Course / Program</label>
                    <select name="course_id" class="saas-input saas-select" required>
                        <option value="">Select Course...</option>
                        @foreach($courses as $course)
                            <option value="{{ $course->id }}">{{ $course->code }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="saas-form-group">
                    <label class="saas-label">Year Level</label>
                    <select name="year_level" class="saas-input saas-select" required>
                        <option value="1">Year 1</option>
                        <option value="2">Year 2</option>
                        <option value="3">Year 3</option>
                        <option value="4">Year 4</option>
                        <option value="5">Year 5</option>
                    </select>
                </div>
                <div class="saas-form-group" style="margin-bottom:0;">
                    <label class="saas-label">Section Name/Block</label>
                    <input type="text" name="name" class="saas-input" placeholder="e.g. BSCS-1A" required>
                </div>
            </div>
            <div class="saas-card-body" style="border-top:1px solid var(--saas-border); display:flex; justify-content:flex-end; gap:12px; background:rgba(0,0,0,0.2);">
                <button type="button" class="saas-btn saas-btn-secondary" onclick="closeModal('addSectionModal')">Cancel</button>
                <button type="submit" class="saas-btn saas-btn-primary">Save Section</button>
            </div>
        </form>
    </div>
</div>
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
