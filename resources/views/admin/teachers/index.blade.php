@extends('layouts.app')

@section('title', 'Instructors')

@section('content')
@php
    $canMutate = auth()->user()->canMutateAsAdmin();
@endphp
<div class="d-flex justify-content-between align-items-center mb-4 flex-wrap gap-3 directory-page-header">
    <div>
        <h1 class="saas-heading saas-heading-lg mb-1">Teachers</h1>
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
        <i class="bi bi-check-circle-fill" aria-hidden="true"></i> Active Instructors
    </a>
    @if($canMutate)
    <a href="{{ route('admin.teachers', array_merge(request()->except(['page']), ['status' => 'pending'])) }}"
       @if(($status ?? '') === 'pending') aria-current="page" @endif>
        <i class="bi bi-person-check" aria-hidden="true"></i> Pending Review
        <span class="badge rounded-pill ms-1" style="background:rgba(245,158,11,0.16);color:#fbbf24;border:1px solid rgba(245,158,11,0.32);">{{ $pendingTeachersCount }}</span>
    </a>
    @endif
    <a href="{{ route('admin.teachers', array_merge(request()->except(['page']), ['status' => 'deactivated'])) }}"
       @if(($status ?? '') === 'deactivated') aria-current="page" @endif>
        <i class="bi bi-person-x-fill" aria-hidden="true"></i> Deactivated Accounts
    </a>
    <a href="{{ route('admin.teachers', array_merge(request()->except(['page']), ['status' => 'all'])) }}"
       @if(($status ?? '') === 'all') aria-current="page" @endif>
        All Records
    </a>
</div>

<x-card title="Instructor Directory" icon="bi bi-person-badge">
    <x-slot name="headerActions">
        {{-- Unified filter bar --}}
        <div class="d-flex align-items-center gap-2 flex-wrap flex-md-nowrap justify-content-end" style="width:100%;">

            {{-- Live search input with embedded icon --}}
            <div class="position-relative" style="min-width:220px; flex:1; max-width:300px;">
                <i class="bi bi-search" style="position:absolute; left:12px; top:50%; transform:translateY(-50%); color:var(--gold); font-size:0.85rem; pointer-events:none;"></i>
                <input
                    type="text"
                    id="teacherSearchInput"
                    placeholder="Name, ID or Email..."
                    value="{{ request('search') }}"
                    autocomplete="off"
                    class="form-control"
                    style="height:38px; padding-left:36px; padding-right:32px; background:rgba(0,0,0,0.35); border:1px solid rgba(207,164,111,0.3); border-radius:8px; color:#f3e7cd; font-size:0.875rem;"
                >
                {{-- Spinner --}}
                <span id="teacherSearchSpinner" style="display:none; position:absolute; right:10px; top:50%; transform:translateY(-50%); color:var(--gold);">
                    <i class="bi bi-arrow-repeat spin"></i>
                </span>
            </div>

            {{-- Department Filter (Default: All Instructors) --}}
            <select id="filterDepartment" class="form-select" style="height:38px; min-width:160px; width:auto; background-color:#1e1414; border:1px solid rgba(207,164,111,0.3); color:#f3e7cd; border-radius:8px; font-size:0.875rem; cursor:pointer;">
                <option value="" style="background:#1e1414; color:#f3e7cd;">All Instructors</option>
                <option value="Computer Science" {{ request('department')=='Computer Science'?'selected':'' }} style="background:#1e1414; color:#f3e7cd;">Computer Science</option>
                <option value="Information System" {{ (request('department')=='Information System' || request('department')=='Information Systems') ?'selected':'' }} style="background:#1e1414; color:#f3e7cd;">Information System</option>
                <option value="Information Technology" {{ request('department')=='Information Technology'?'selected':'' }} style="background:#1e1414; color:#f3e7cd;">Information Tech</option>
            </select>

            @if(request()->hasAny(['search','department']))
            <a href="{{ url('/admin/teachers') }}" id="clearTeacherFiltersBtn" class="btn btn-outline d-flex align-items-center justify-content-center" style="height:38px; color:#f87171; border-color:rgba(239,68,68,0.3); padding:0 12px; border-radius:8px;" title="Clear Filters">
                <i class="bi bi-x-lg"></i>
            </a>
            @endif
        </div>

        {{-- Result count badge --}}
        <div id="teacherSearchResultCount" class="mt-2" style="font-size:0.8rem; color:#b39b82; display:none;">
            <span id="teacherResultCountText"></span>
        </div>
    </x-slot>

    <div class="table-responsive">
        <table class="adm-table">
            <thead>
                <tr>
                    @if($canMutate)
                    <th style="width:40px;"><input type="checkbox" id="selectAllTeachers" style="accent-color:var(--gold);" onclick="document.querySelectorAll('.teacher-checkbox').forEach(c => c.checked = this.checked)"></th>
                    @endif
                    <th>Instructor</th>
                    <th>Employee ID</th>
                    <th>Department</th>
                    <th>Position / Specialization</th>
                    @if($canMutate)
                    <th>Actions</th>
                    @endif
                </tr>
            </thead>
            <tbody id="teacherTableBody">
                @include('admin.teachers._rows', ['teachers' => $teachers])
            </tbody>
        </table>
    </div>
</x-card>

<style>
@keyframes spin { to { transform: translateY(-50%) rotate(360deg); } }
.spin { animation: spin 0.7s linear infinite; }
#teacherSearchInput:focus, #filterDepartment:focus {
    border-color: var(--gold) !important;
    box-shadow: 0 0 0 2px rgba(207, 164, 111, 0.25) !important;
    outline: none !important;
}
</style>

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

            // Re-attach select-all handler
            const selectAll = document.getElementById('selectAllTeachers');
            if (selectAll) {
                selectAll.onclick = () => document.querySelectorAll('.teacher-checkbox').forEach(c => c.checked = selectAll.checked);
            }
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
<div class="saas-modal-backdrop" id="teacherImportModal" style="display:none; position:fixed; inset:0; background:rgba(0,0,0,0.75); backdrop-filter:blur(6px); z-index:9999; align-items:center; justify-content:center; padding:16px;">
    <div style="background:#1e1414; border:1px solid rgba(207,164,111,0.35); border-radius:16px; width:100%; max-width:520px; padding:28px; box-shadow:0 25px 50px -12px rgba(0,0,0,0.7); color:#f3e7cd; position:relative;">
        <div class="d-flex justify-content-between align-items-center mb-3">
            <h4 style="margin:0; font-weight:700; color:var(--gold); display:flex; align-items:center; gap:10px; font-size:1.25rem;">
                <i class="bi bi-file-earmark-arrow-up"></i> Bulk Import Instructors
            </h4>
            <button type="button" onclick="closeTeacherImportModal()" style="background:none; border:none; color:#b39b82; font-size:1.3rem; cursor:pointer; line-height:1;">
                <i class="bi bi-x-lg"></i>
            </button>
        </div>

        <p style="font-size:0.875rem; color:#b39b82; margin-bottom:18px; line-height:1.5;">
            Upload a CSV file containing instructor records. Existing instructors (matched by Employee ID or Email) will be updated, and new instructors will be registered automatically.
        </p>

        <div style="background:rgba(207,164,111,0.08); border:1px dashed rgba(207,164,111,0.35); border-radius:10px; padding:14px; margin-bottom:22px; font-size:0.825rem;">
            <div class="d-flex justify-content-between align-items-center flex-wrap gap-2">
                <span><strong>Required headers:</strong> <code>Name</code>, <code>Email</code></span>
                <a href="{{ route('admin.teachers.template') }}" class="btn btn-sm btn-outline" style="border-color:rgba(207,164,111,0.4); color:var(--gold); font-size:0.75rem; padding:2px 8px;">
                    <i class="bi bi-download me-1"></i> Get CSV Template
                </a>
            </div>
            <div style="color:#b39b82; margin-top:6px; font-size:0.775rem;">
                <strong>Optional headers:</strong> <code>Employee ID</code>, <code>Department</code>, <code>Position</code>, <code>Specialization</code>, <code>Password</code>
            </div>
        </div>

        <form action="{{ route('admin.teachers.import') }}" method="POST" enctype="multipart/form-data">
            @csrf
            <div class="mb-4">
                <label for="teacher_csv_file" class="form-label" style="font-size:0.875rem; font-weight:600; color:#f3e7cd; margin-bottom:8px;">Select CSV File</label>
                <input type="file" name="csv_file" id="teacher_csv_file" accept=".csv,text/csv,text/plain" required
                       class="form-control"
                       style="background:rgba(0,0,0,0.35); border:1px solid rgba(207,164,111,0.3); color:#f3e7cd; padding:10px 12px; border-radius:8px;">
            </div>

            <div class="d-flex justify-content-end gap-2">
                <button type="button" class="btn btn-outline" style="border-color:rgba(255,255,255,0.2); color:#b39b82; padding:8px 16px;" onclick="closeTeacherImportModal()">
                    Cancel
                </button>
                <button type="submit" class="btn btn-primary" style="background:var(--gold); color:#1a0808; font-weight:700; border:none; padding:8px 20px;">
                    <i class="bi bi-upload me-1"></i> Upload &amp; Import
                </button>
            </div>
        </form>
    </div>
</div>
@endif
@endsection
