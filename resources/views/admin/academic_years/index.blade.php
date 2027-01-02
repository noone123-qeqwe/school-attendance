@extends('layouts.app')

@section('portal-title', 'Academic Terms')
@section('page-title', 'Academic terms')
@section('page-sub', 'Manage academic periods, semester terms, and active school year')

@section('content')
@php
    $canManageTerms = auth()->user()->canMutateAsAdmin();
@endphp
<div class="admin-page-heading">
    <div>
        <h1 data-same-title class="saas-heading saas-heading-lg" style="margin-bottom:4px;">Academic terms</h1>
        <p class="saas-text-muted" style="margin:0;">{{ $canManageTerms ? 'Set the dates of each semester and choose which one is active.' : 'View each semester and which one is active.' }}</p>
    </div>

    @if($canManageTerms)
    <div class="admin-page-actions">
        <button class="saas-btn saas-btn-primary" onclick="openModal('addAcademicYearModal')">
            <i class="bi bi-plus-lg"></i> Add Term
        </button>
    </div>
    @endif
</div>

@if($currentAcademicYear)
@php
    $start = $currentAcademicYear->start_date;
    $end = $currentAcademicYear->end_date;
    $today = now('Asia/Manila')->startOfDay();
    $day = fn ($date) => \Illuminate\Support\Carbon::parse($date->toDateString(), 'Asia/Manila');
    $length = $start && $end ? max(1, (int) $day($start)->diffInDays($day($end))) : null;
    $passed = $length ? min($length, max(0, (int) $day($start)->diffInDays($today, false))) : null;
    $left = $end ? (int) $today->diffInDays($day($end), false) : null;
@endphp
<section class="saas-card ac-notice" aria-label="Active term">
    <div class="ac-notice-icon"><i class="bi bi-calendar-check" aria-hidden="true"></i></div>
    <div class="ac-notice-body">
        <h2>{{ $currentAcademicYear->name }}, {{ $currentAcademicYear->semester_label }} <span class="saas-badge saas-badge-success">Active</span></h2>
        <p>
            @if($length)
                {{ $start->format('M j, Y') }} to {{ $end->format('M j, Y') }} ·
                @if($passed === 0 && $today->lt($day($start))) Not started yet
                @elseif($left < 0) Ended
                @else {{ $left }} {{ $left === 1 ? 'day' : 'days' }} left
                @endif ·
            @endif
            {{ number_format($currentAcademicYear->attendances_count) }} attendance records
        </p>
        @if($length)<div class="ac-progress" aria-hidden="true"><span style="width:{{ round(100 * $passed / $length) }}%"></span></div>@endif
    </div>
</section>
@else
<div class="saas-card ac-notice">
    <div class="ac-notice-icon" style="color:var(--af-danger);"><i class="bi bi-exclamation-triangle" aria-hidden="true"></i></div>
    <div class="ac-notice-body"><h2>No active term</h2><p>Activate a term below so attendance and schedules go to the right semester.</p></div>
</div>
@endif

@if($classesWithoutTerm > 0)
<div class="saas-card ac-notice">
    <div class="ac-notice-body"><strong>{{ $classesWithoutTerm }} {{ $classesWithoutTerm === 1 ? 'class has' : 'classes have' }} no term.</strong> They keep marking absences after you switch the active term.</div>
    <a href="{{ route('admin.class-terms.index') }}" class="saas-btn saas-btn-secondary">{{ $canManageTerms ? 'Set terms' : 'View classes' }}</a>
</div>
@endif

<div class="saas-card">
    <div class="saas-card-header" style="justify-content:space-between; align-items:center;">
        <div>
            <h2 class="saas-heading" style="font-size:1rem;">All terms</h2>
        </div>
    </div>

    <div class="saas-table-container" style="border:none; border-radius:0;">
        <table class="saas-table ac-table">
            <thead>
                <tr>
                    <th>Term</th>
                    <th>Dates</th>
                    <th>Attendance records</th>
                    <th>Status</th>
                    @if($canManageTerms)
                    <th class="is-actions">Actions</th>
                    @endif
                </tr>
            </thead>
            <tbody>
                @forelse($academicYears as $year)
                <tr>
                    <td class="ac-lead"><div class="ac-title">{{ $year->name }}</div><div class="ac-sub">{{ $year->semester_label }}</div></td>
                    <td>
                        <span class="saas-text-muted">
                            {{ $year->start_date ? $year->start_date->format('M d, Y') : 'N/A' }} &ndash; {{ $year->end_date ? $year->end_date->format('M d, Y') : 'N/A' }}
                        </span>
                    </td>
                    <td>
                        {{ number_format($year->attendances_count) }}
                    </td>
                    <td>
                        @if($year->is_current)
                            <span class="saas-badge saas-badge-success"><i class="bi bi-check-circle-fill me-1"></i> Active</span>
                        @else
                            <span class="saas-badge saas-badge-default" style="opacity:0.7;">Inactive</span>
                        @endif
                    </td>
                    @if($canManageTerms)
                    <td class="ac-last">
                        <div class="ac-actions">
                            @if(!$year->is_current)
                            <form action="{{ route('admin.academic-years.set-current', $year->id) }}" method="POST" style="margin:0;">
                                @csrf
                                <button type="submit" class="ac-act is-emerald" title="Make this the active term">Activate
                                </button>
                            </form>
                            @endif

                            <button type="button" class="ac-act" onclick="openEditModal({{ json_encode(['start_date' => $year->start_date?->toDateString(), 'end_date' => $year->end_date?->toDateString()] + $year->only(['id', 'name', 'semester', 'is_current'])) }})">
                                <i class="bi bi-pencil"></i> Edit
                            </button>

                            @if(!$year->is_current && $year->attendances_count === 0)
                            <form action="{{ route('admin.academic-years.destroy', $year->id) }}" method="POST" style="margin:0;" data-af-confirm="Delete this academic year term?" data-af-confirm-title="Delete academic year" data-af-confirm-label="Delete" data-af-confirm-tone="danger">
                                @csrf
                                @method('DELETE')
                                <button type="submit" class="ac-act is-danger" title="Delete term"><i class="bi bi-trash" aria-hidden="true"></i><span class="ac-word" aria-hidden="true">Delete</span><span class="visually-hidden">Delete {{ $year->name }}, {{ $year->semester_label }}</span>
                                </button>
                            </form>
                            @endif
                        </div>
                    </td>
                    @endif
                </tr>
                @empty
                <tr>
                    <td colspan="{{ $canManageTerms ? 5 : 4 }}" style="text-align:center; padding:36px;">
                        <i class="bi bi-calendar-x" style="font-size:2rem; display:block; margin-bottom:8px; opacity:0.5;"></i>
                        {{ $canManageTerms ? 'No academic year terms defined yet. Click "Add Term" above to create one.' : 'No academic year terms defined yet.' }}
                    </td>
                </tr>
                @endforelse
            </tbody>
        </table>
    </div>

    @if($academicYears->hasPages())
    <div class="ac-foot">
        <span>{{ $academicYears->total() }} terms</span>
        {{ $academicYears->links('pagination::bootstrap-5') }}
    </div>
    @endif
</div>

@if($canManageTerms)
<!-- Add Term Modal -->
<div class="saas-modal-backdrop" id="addAcademicYearModal" style="display:none; position:fixed; inset:0; background:rgba(0,0,0,0.7); z-index:9999; align-items:center; justify-content:center; backdrop-filter:blur(4px);">
    <div class="saas-card" style="width:100%; max-width:500px; margin:20px; box-shadow:0 24px 60px rgba(0,0,0,0.6);">
        <div class="saas-card-header" style="justify-content:space-between; align-items:center;">
            <h3 style="margin:0; font-size:1.1rem; font-weight:700; color:var(--af-text);">Add School Year Term</h3>
            <button type="button" class="saas-btn saas-btn-secondary" style="padding:4px 8px;" onclick="closeModal('addAcademicYearModal')" aria-label="Close modal">
                <i class="bi bi-x-lg" aria-hidden="true"></i>
            </button>
        </div>
        <form data-guard-unsaved action="{{ route('admin.academic-years.store') }}" method="POST">
            @csrf
            <div style="padding:20px;">
                <div style="margin-bottom:16px;">
                    <label class="saas-label" style="font-weight:600; font-size:0.85rem; color:var(--af-text); margin-bottom:6px; display:block;">School Year Name</label>
                    <input type="text" name="name" class="saas-input" placeholder="e.g. 2026-2027" required style="width:100%;">
                    <small class="saas-text-muted">Standard format: YYYY-YYYY (e.g. 2026-2027)</small>
                </div>

                <div style="margin-bottom:16px;">
                    <label class="saas-label" style="font-weight:600; font-size:0.85rem; color:var(--af-text); margin-bottom:6px; display:block;">Semester / Term</label>
                    <select name="semester" class="saas-input saas-select" required style="width:100%;">
                        <option value="1">1st Semester</option>
                        <option value="2">2nd Semester</option>
                        <option value="3">Summer Term</option>
                    </select>
                </div>

                <div style="display:grid; grid-template-columns:repeat(2, minmax(0, 1fr)); gap:12px; margin-bottom:16px;">
                    <div>
                        <label class="saas-label" style="font-weight:600; font-size:0.85rem; color:var(--af-text); margin-bottom:6px; display:block;">Start Date</label>
                        <input type="date" name="start_date" class="saas-input" required style="width:100%;">
                    </div>
                    <div>
                        <label class="saas-label" style="font-weight:600; font-size:0.85rem; color:var(--af-text); margin-bottom:6px; display:block;">End Date</label>
                        <input type="date" name="end_date" class="saas-input" required style="width:100%;">
                    </div>
                </div>

                <div style="margin-bottom:8px; display:flex; align-items:center; gap:8px;">
                    <input type="checkbox" name="is_current" id="add_is_current" value="1" style="accent-color:var(--saas-primary); width:16px; height:16px;">
                    <label for="add_is_current" style="font-size:0.85rem; color:var(--af-text); cursor:pointer;">
                        Set as the current active school year immediately
                    </label>
                </div>
            </div>
            <div style="padding:16px 20px; background:rgba(0,0,0,0.2); border-top:1px solid var(--af-border); display:flex; justify-content:flex-end; gap:10px;">
                <button type="button" class="saas-btn saas-btn-secondary" onclick="closeModal('addAcademicYearModal')">Cancel</button>
                <button type="submit" class="saas-btn saas-btn-primary">Save Term</button>
            </div>
        </form>
    </div>
</div>

<!-- Edit Term Modal -->
<div class="saas-modal-backdrop" id="editAcademicYearModal" style="display:none; position:fixed; inset:0; background:rgba(0,0,0,0.7); z-index:9999; align-items:center; justify-content:center; backdrop-filter:blur(4px);">
    <div class="saas-card" style="width:100%; max-width:500px; margin:20px; box-shadow:0 24px 60px rgba(0,0,0,0.6);">
        <div class="saas-card-header" style="justify-content:space-between; align-items:center;">
            <h3 style="margin:0; font-size:1.1rem; font-weight:700; color:var(--af-text);">Edit School Year Term</h3>
            <button type="button" class="saas-btn saas-btn-secondary" style="padding:4px 8px;" onclick="closeModal('editAcademicYearModal')" aria-label="Close modal">
                <i class="bi bi-x-lg" aria-hidden="true"></i>
            </button>
        </div>
        <form data-guard-unsaved id="editAcademicYearForm" method="POST">
            @csrf
            @method('PUT')
            <div style="padding:20px;">
                <div style="margin-bottom:16px;">
                    <label class="saas-label" style="font-weight:600; font-size:0.85rem; color:var(--af-text); margin-bottom:6px; display:block;">School Year Name</label>
                    <input type="text" id="edit_name" name="name" class="saas-input" required style="width:100%;">
                </div>

                <div style="margin-bottom:16px;">
                    <label class="saas-label" style="font-weight:600; font-size:0.85rem; color:var(--af-text); margin-bottom:6px; display:block;">Semester / Term</label>
                    <select id="edit_semester" name="semester" class="saas-input saas-select" required style="width:100%;">
                        <option value="1">1st Semester</option>
                        <option value="2">2nd Semester</option>
                        <option value="3">Summer Term</option>
                    </select>
                </div>

                <div style="display:grid; grid-template-columns:repeat(2, minmax(0, 1fr)); gap:12px; margin-bottom:16px;">
                    <div>
                        <label class="saas-label" style="font-weight:600; font-size:0.85rem; color:var(--af-text); margin-bottom:6px; display:block;">Start Date</label>
                        <input type="date" id="edit_start_date" name="start_date" class="saas-input" required style="width:100%;">
                    </div>
                    <div>
                        <label class="saas-label" style="font-weight:600; font-size:0.85rem; color:var(--af-text); margin-bottom:6px; display:block;">End Date</label>
                        <input type="date" id="edit_end_date" name="end_date" class="saas-input" required style="width:100%;">
                    </div>
                </div>

                <div style="margin-bottom:8px; display:flex; align-items:center; gap:8px;">
                    <input type="checkbox" name="is_current" id="edit_is_current" value="1" style="accent-color:var(--saas-primary); width:16px; height:16px;">
                    <label for="edit_is_current" style="font-size:0.85rem; color:var(--af-text); cursor:pointer;">
                        Set as the current active school year
                    </label>
                </div>
            </div>
            <div style="padding:16px 20px; background:rgba(0,0,0,0.2); border-top:1px solid var(--af-border); display:flex; justify-content:flex-end; gap:10px;">
                <button type="button" class="saas-btn saas-btn-secondary" onclick="closeModal('editAcademicYearModal')">Cancel</button>
                <button type="submit" class="saas-btn saas-btn-primary">Update Term</button>
            </div>
        </form>
    </div>
</div>

<script @cspNonce>
function openModal(id) {
    const el = document.getElementById(id);
    if (el) el.style.display = 'flex';
}

function closeModal(id) {
    const el = document.getElementById(id);
    if (el) el.style.display = 'none';
}

function openEditModal(year) {
    const form = document.getElementById('editAcademicYearForm');
    form.action = `/admin/academic-years/${year.id}`;
    document.getElementById('edit_name').value = year.name || '';
    document.getElementById('edit_semester').value = year.semester || 1;
    document.getElementById('edit_start_date').value = year.start_date || '';
    document.getElementById('edit_end_date').value = year.end_date || '';
    document.getElementById('edit_is_current').checked = !!year.is_current;
    openModal('editAcademicYearModal');
}
</script>
@endif
@endsection
