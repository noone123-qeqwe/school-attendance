@extends('layouts.app')

@section('title', 'Instructors')

@section('content')
@php
    $canMutate = auth()->user()->canMutateAsAdmin();
@endphp
<div class="d-flex justify-content-between align-items-center mb-4 flex-wrap gap-3 directory-page-header">
    <div>
        <h1 data-same-title class="saas-heading saas-heading-lg mb-1">Teachers</h1>
        <p class="saas-text-muted m-0">{{ $canMutate ? 'Manage teaching faculty and employee records.' : 'Read-only directory of teaching faculty and employee records.' }}</p>
    </div>

    <div class="d-flex gap-2 flex-wrap directory-page-actions">
        <details class="admin-action-menu">
            <summary><i class="bi bi-arrow-down-up" aria-hidden="true"></i> {{ $canMutate ? 'Import & export' : 'Export' }} <i class="bi bi-chevron-down" aria-hidden="true"></i></summary>
            <div class="admin-action-menu-items">
                @if($canMutate)
                <a href="{{ route('admin.teachers.template') }}" download class="btn btn-outline" title="Download CSV Template">
                    <i class="bi bi-download"></i> Template
                </a>
                <button type="button" class="btn btn-outline" onclick="openTeacherImportModal()">
                    <i class="bi bi-file-earmark-arrow-up"></i> Import CSV
                </button>
                @endif
                <a href="{{ route('admin.teachers.csv', request()->query()) }}" download class="btn btn-outline">
                    <i class="bi bi-file-earmark-spreadsheet"></i> Export CSV
                </a>
                <a href="{{ route('admin.teachers.pdf', request()->query()) }}" download class="btn btn-outline">
                    <i class="bi bi-file-earmark-pdf"></i> Export PDF
                </a>

            </div>
        </details>
        @if($canMutate)
        <a href="{{ route('admin.teacher.create') }}" class="btn btn-primary">
            <i class="bi bi-plus-lg"></i> Add Instructor
        </a>
        @endif
    </div>
</div>

@include('admin.partials.import-report')

@if($errors->any())
<div class="af-flash-banner is-error mb-4" role="alert">
    <ul class="mb-0 ps-3">
        @foreach($errors->all() as $error)
            <li>{{ $error }}</li>
        @endforeach
    </ul>
</div>
@endif

<!-- Teacher Account Status Filter Tabs -->
<div class="admin-view-tabs directory-status-tabs">
    <a href="{{ route('admin.teachers', array_merge(request()->except(['page']), ['status' => 'active'])) }}"
       @if(($status ?? 'active') === 'active') aria-current="page" @endif>
        Active
    </a>
    @if($canMutate)
    <a href="{{ route('admin.teachers', array_merge(request()->except(['page']), ['status' => 'pending'])) }}"
       @if(($status ?? '') === 'pending') aria-current="page" @endif>
        Waiting for approval
        <span class="ac-pill">{{ $pendingTeachersCount }}</span>
    </a>
    @endif
    <a href="{{ route('admin.teachers', array_merge(request()->except(['page']), ['status' => 'deactivated'])) }}"
       @if(($status ?? '') === 'deactivated') aria-current="page" @endif>
        Deactivated
    </a>
    <a href="{{ route('admin.teachers', array_merge(request()->except(['page']), ['status' => 'all'])) }}"
       @if(($status ?? '') === 'all') aria-current="page" @endif>
        All
    </a>
</div>

<div class="saas-card">
    <div class="saas-card-header">
        <div class="ac-filters" data-compact-filters role="search">
            <div class="is-search">
                <label class="saas-label" for="teacherSearchInput">Search <span id="teacherSearchSpinner" style="display:none;"><i class="bi bi-arrow-repeat" aria-hidden="true"></i> Searching…</span></label>
                <input type="search" id="teacherSearchInput" class="saas-input" placeholder="Name, ID or email" value="{{ request('search') }}" autocomplete="off">
            </div>
            <div class="is-pick">
                <label class="saas-label" for="filterDepartment">Department</label>
                <select id="filterDepartment" class="saas-input saas-select">
                    <option value="">All departments</option>
                    @foreach($departments as $department)
                    <option value="{{ $department }}" @selected(request('department') === $department)>{{ $department }}</option>
                    @endforeach
                </select>
            </div>
            @if(request()->hasAny(['search','department']))
            <a href="{{ route('admin.teachers', ['status' => $status ?? 'active']) }}" id="clearTeacherFiltersBtn" class="saas-btn saas-btn-secondary">Clear</a>
            @endif
        </div>
        <div id="teacherSearchResultCount" class="ac-count" role="status" style="display:none; margin-top:10px;"><span id="teacherResultCountText"></span></div>
    </div>

    <div class="saas-table-container" style="border:none; border-radius:0;">
        <table class="saas-table ac-table">
            <thead>
                <tr>
                    <th>Instructor</th>
                    <th>Employee ID</th>
                    <th>Department</th>
                    <th>Position / Specialization</th>
                    @if($canMutate)
                    <th class="is-actions">Actions</th>
                    @endif
                </tr>
            </thead>
            <tbody id="teacherTableBody">
                @include('admin.teachers._rows', ['teachers' => $teachers])
            </tbody>
        </table>
    </div>
    @if($teachers->hasPages())
    <div class="ac-foot" id="teacherPagination">
        <span>Showing {{ $teachers->firstItem() ?? 0 }} to {{ $teachers->lastItem() ?? 0 }} of {{ $teachers->total() }} teachers</span>
        {{ $teachers->links('pagination::bootstrap-5') }}
    </div>
    @endif
</div>

<script @cspNonce>
(function () {
    const searchInput    = document.getElementById('teacherSearchInput');
    const deptSelect     = document.getElementById('filterDepartment');
    const tableBody      = document.getElementById('teacherTableBody');
    const spinner        = document.getElementById('teacherSearchSpinner');
    const resultCount    = document.getElementById('teacherSearchResultCount');
    const resultText     = document.getElementById('teacherResultCountText');
    const searchUrl      = "{{ route('admin.teachers.search') }}";
    const statusFilter   = @json($status ?? 'active');

    let debounceTimer = null;
    let currentRequest = null;
    let lastSearchedValue = searchInput.value;

    function getParams() {
        const params = new URLSearchParams();
        const search = searchInput.value.trim();
        const dept   = deptSelect.value;
        if (statusFilter && statusFilter !== 'active') params.append('status', statusFilter);

        if (search) params.append('search', search);
        if (dept)   params.append('department', dept);

        return params;
    }

    function doSearch() {
        lastSearchedValue = searchInput.value;
        const params = getParams();
        const queryString = params.toString();
        const url = searchUrl + (queryString ? '?' + queryString : '');

        // Update browser URL without reload
        const pageUrl = "{{ url('/admin/teachers') }}" + (queryString ? '?' + queryString : '');
        window.history.replaceState({}, '', pageUrl);

        spinner.style.display = 'inline';

        if (currentRequest) currentRequest.abort();
        const ctrl = new AbortController();
        currentRequest = ctrl;

        fetch(url, {
            headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' },
            signal: ctrl.signal,
        })
        .then(r => {
            if (!r.ok) throw new Error('HTTP ' + r.status);
            return r.json();
        })
        .then(data => {
            if (typeof data.html !== 'string') {
                throw new Error('Invalid search payload');
            }
            tableBody.innerHTML = data.html;
            spinner.style.display = 'none';

            // Show result count
            if (searchInput.value.trim() || deptSelect.value) {
                resultText.textContent = data.total + ' instructor' + (data.total !== 1 ? 's' : '') + ' found';
                resultCount.style.display = 'block';
            } else {
                resultCount.style.display = 'none';
            }

            const pages = document.getElementById('teacherPagination');
            if (pages) pages.hidden = Boolean(searchInput.value.trim() || deptSelect.value);
        })
        .catch(err => {
            if (err.name !== 'AbortError') spinner.style.display = 'none';
        });
    }

    function scheduleSearch() {
        clearTimeout(debounceTimer);
        if (searchInput.value.trim() === '') {
            doSearch();
        } else {
            debounceTimer = setTimeout(doSearch, 300);
        }
    }

    // Prevent Enter from navigating away
    searchInput.addEventListener('keydown', function (e) {
        if (e.key === 'Enter') {
            e.preventDefault();
            clearTimeout(debounceTimer);
            doSearch();
        }
    });

    // Trigger on both input and keyup
    searchInput.addEventListener('input', scheduleSearch);

    searchInput.addEventListener('keyup', function (e) {
        if (searchInput.value !== lastSearchedValue) {
            scheduleSearch();
        }
    });

    deptSelect.addEventListener('change', doSearch);
})();

function openTeacherImportModal() {
    const modal = document.getElementById('teacherImportModal');
    if (modal) {
        modal.style.display = 'flex';
    }
}

function closeTeacherImportModal() {
    const modal = document.getElementById('teacherImportModal');
    if (modal) {
        modal.style.display = 'none';
    }
}

document.addEventListener('keydown', function(e) {
    if (e.key === 'Escape') {
        closeTeacherImportModal();
    }
});
</script>

@if($canMutate)
<!-- Import CSV Modal -->
<div class="saas-modal-backdrop" id="teacherImportModal" style="display:none; position:fixed; inset:0; background:var(--af-overlay); backdrop-filter:blur(6px); z-index:2100; align-items:center; justify-content:center; padding:16px;">
    <div class="mo-dialog-card" style="background:var(--af-surface); border:1px solid var(--af-border-strong); border-radius:16px; width:100%; max-width:520px; padding:24px; box-shadow:var(--af-shadow-modal); color:var(--af-text); position:relative;">
        <div class="d-flex justify-content-between align-items-center mb-3">
            <h4 style="margin:0; font-weight:700; color:var(--af-text); display:flex; align-items:center; gap:10px; font-size:1.15rem;">
                <i class="bi bi-file-earmark-arrow-up" style="color:var(--af-rose);"></i> Bulk Import Instructors
            </h4>
            <button type="button" onclick="closeTeacherImportModal()" class="af-modal-close" aria-label="Close">
                <i class="bi bi-x-lg" aria-hidden="true"></i>
            </button>
        </div>

        <p style="font-size:0.85rem; color:var(--af-text-secondary); margin-bottom:16px; line-height:1.5;">
            Upload an Excel or CSV file with instructor records. Existing instructors (matched by Employee ID or Email) will be updated, and new instructors will be registered automatically.
        </p>

        <div style="background:var(--af-surface-2); border:1px dashed var(--af-border-strong); border-radius:10px; padding:14px; margin-bottom:20px; font-size:0.82rem;">
            <div class="d-flex justify-content-between align-items-center flex-wrap gap-2">
                <span><strong>Required headers:</strong> <code>Name</code>, <code>Email</code></span>
                <a href="{{ route('admin.teachers.template') }}" class="af-btn af-btn-ghost is-sm">
                    <i class="bi bi-download" aria-hidden="true"></i> Get CSV Template
                </a>
            </div>
            <div style="color:var(--af-text-muted); margin-top:6px; font-size:0.775rem;">
                <strong>Optional headers:</strong> <code>Employee ID</code>, <code>Department</code>, <code>Position</code>, <code>Specialization</code>, <code>Password</code>
                <br>Up to 500 rows. New accounts need a Gmail address and their own strong password.
            </div>
        </div>

        <form action="{{ route('admin.teachers.import') }}" method="POST" enctype="multipart/form-data">
            @csrf
            <div class="mb-4">
                <label for="teacher_csv_file" class="form-label" style="font-size:0.85rem; font-weight:600; color:var(--af-text); margin-bottom:8px;">Select Excel or CSV file</label>
                <input type="file" name="csv_file" id="teacher_csv_file" accept=".xlsx,.xls,.csv" required
                       class="form-control">
            </div>

            <div class="d-flex justify-content-end gap-2">
                <button type="button" class="af-btn af-btn-ghost" onclick="closeTeacherImportModal()">
                    Cancel
                </button>
                <button type="submit" class="af-btn af-btn-primary">
                    <i class="bi bi-upload" aria-hidden="true"></i> Upload &amp; Import
                </button>
            </div>
        </form>
    </div>
</div>
@endif
@endsection
