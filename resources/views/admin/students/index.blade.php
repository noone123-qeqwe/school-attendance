@extends('layouts.app')

@section('title', 'Students')

@section('content')
@php
    $isReadOnlyAuditor = !Auth::user()?->canMutateAsAdmin();
    $courseOptions = collect();
    try {
        $courseOptions = \App\Models\Course::orderBy('code')->pluck('code')->filter()->unique()->values();
    } catch (\Throwable) {}
    if ($courseOptions->isEmpty()) {
        $courseOptions = collect(['BSCS', 'BSIT', 'BSIS']);
    }
@endphp
<div class="d-flex justify-content-between align-items-center mb-4 flex-wrap gap-3 directory-page-header">
    <div>
        <h1 data-same-title class="saas-heading saas-heading-lg mb-1">Students</h1>
        <p class="saas-text-muted m-0">{{ $isReadOnlyAuditor ? 'Review student enrollments and records.' : 'Manage student enrollments and verify new student registrations.' }}</p>
    </div>

    <div class="d-flex gap-2 flex-wrap directory-page-actions">
        <details class="admin-action-menu">
            <summary><i class="bi bi-arrow-down-up" aria-hidden="true"></i> Import &amp; export <i class="bi bi-chevron-down" aria-hidden="true"></i></summary>
            <div class="admin-action-menu-items">
                @unless($isReadOnlyAuditor)
                    <a href="{{ route('admin.students.template') }}" download class="btn btn-outline" title="Download CSV Template">
                        <i class="bi bi-download"></i> Template
                    </a>
                    <button type="button" class="btn btn-outline" onclick="openImportModal()">
                        <i class="bi bi-file-earmark-arrow-up"></i> Import CSV
                    </button>
                @endunless
                <a href="{{ route('admin.students.csv', request()->query()) }}" download class="btn btn-outline">
                    <i class="bi bi-file-earmark-spreadsheet"></i> Export CSV
                </a>
                <a href="{{ route('admin.students.preview', request()->query()) }}" class="btn btn-outline">
                    <i class="bi bi-file-earmark-pdf"></i> Export PDF
                </a>

            </div>
        </details>
        @unless($isReadOnlyAuditor)
            <a href="{{ route('admin.student.create') }}" class="btn btn-primary">
                <i class="bi bi-plus-lg"></i> Add Student
            </a>
        @endunless
    </div>
</div>

@if(session('created_student_id'))
<div class="card mb-4" style="background: var(--af-emerald-bg); border: 1px solid var(--af-emerald-border); border-radius: 14px; padding: 18px 20px;">
    <div class="d-flex align-items-center justify-content-between flex-wrap gap-3">
        <div class="d-flex align-items-center gap-3">
            <div style="width: 44px; height: 44px; border-radius: 50%; background: var(--af-emerald-bg); border: 1px solid var(--af-emerald-border); display: flex; align-items: center; justify-content: center; color: var(--af-emerald); font-size: 1.4rem;">
                <i class="bi bi-check2-circle" aria-hidden="true"></i>
            </div>
            <div>
                <div style="font-size: 1.05rem; font-weight: 700; color: var(--af-text);">
                    Student Created Successfully
                </div>
                <div style="color: var(--af-text-soft); font-size: 0.86rem; margin-top: 2px;">
                    Account successfully created for <strong>{{ session('created_student_name') }}</strong>
                </div>
            </div>
        </div>
        <div class="d-flex align-items-center gap-3 p-2 px-3" style="background: var(--af-surface); border: 1px dashed var(--af-emerald-border); border-radius: 10px;">
            <div>
                <div style="font-size: 0.75rem; text-transform: uppercase; letter-spacing: 0.08em; color: var(--af-emerald); font-weight: 700;">Student ID:</div>
                <div style="font-size: 1.3rem; font-family: var(--af-font-mono); font-weight: 800; color: var(--af-text); letter-spacing: 1px;" id="createdStudentIdVal">{{ session('created_student_id') }}</div>
            </div>
            <button type="button" class="af-btn af-btn-emerald" id="btnCopyCreatedId" onclick="copyCreatedId('{{ session('created_student_id') }}')" title="Copy to clipboard">
                <i class="bi bi-clipboard" id="copyIdIcon" aria-hidden="true"></i> <span id="copyIdText">Copy ID</span>
            </button>
        </div>
    </div>
</div>
@endif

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

<!-- Student Account Status Filter Tabs -->
<div class="admin-view-tabs directory-status-tabs">
    @unless($isReadOnlyAuditor)
    <a href="{{ route('admin.students', array_merge(request()->except(['page']), ['status' => 'pending'])) }}"
       class="directory-status-tab"
       @if(($status ?? '') === 'pending') aria-current="page" @endif>
        Waiting for approval <span class="ac-pill">{{ $pendingCount ?? 0 }}</span>
    </a>
    @endunless
    <a href="{{ route('admin.students', array_merge(request()->except(['page']), ['status' => 'active'])) }}"
       class="directory-status-tab"
       @if(($status ?? 'active') === 'active') aria-current="page" @endif>
        Active
    </a>
    <a href="{{ route('admin.students', array_merge(request()->except(['page']), ['status' => 'deactivated'])) }}"
       class="directory-status-tab"
       @if(($status ?? '') === 'deactivated') aria-current="page" @endif>
        Deactivated
    </a>
    <a href="{{ route('admin.students', array_merge(request()->except(['page']), ['status' => 'all'])) }}"
       class="directory-status-tab"
       @if(($status ?? '') === 'all') aria-current="page" @endif>
        All
    </a>
</div>

<div class="saas-card">
    <div class="saas-card-header">
        <div class="ac-filters" data-compact-filters role="search">
            <div class="is-search">
                <label class="saas-label" for="studentSearchInput">Search <span id="searchSpinner" style="display:none;"><i class="bi bi-arrow-repeat" aria-hidden="true"></i> Searching…</span></label>
                <input type="search" id="studentSearchInput" class="saas-input" placeholder="Name, ID or email" value="{{ request('search') }}" autocomplete="off">
            </div>
            <div class="is-pick">
                <label class="saas-label" for="filterCourse">Course</label>
                <select id="filterCourse" class="saas-input saas-select">
                    <option value="">All courses</option>
                    @foreach($courseOptions as $c)
                    <option value="{{ $c }}" @selected(request('course') == $c)>{{ $c }}</option>
                    @endforeach
                </select>
            </div>
            <div class="is-pick">
                <label class="saas-label" for="filterYear">Year level</label>
                <select id="filterYear" class="saas-input saas-select">
                    <option value="">All years</option>
                    @foreach(['1' => '1st year', '2' => '2nd year', '3' => '3rd year', '4' => '4th year'] as $value => $label)
                    <option value="{{ $value }}" @selected(request('year_level') == $value)>{{ $label }}</option>
                    @endforeach
                </select>
            </div>
            @if(request()->hasAny(['search','course','year_level']))
            <a href="{{ route('admin.students', ['status' => $status ?? 'active']) }}" id="clearFiltersBtn" class="saas-btn saas-btn-secondary">Clear</a>
            @endif
        </div>
        <div id="searchResultCount" class="ac-count" role="status" style="display:none; margin-top:10px;"><span id="resultCountText"></span></div>
    </div>

    <div class="saas-table-container" style="border:none; border-radius:0;">
        <table class="saas-table ac-table">
            <thead>
                <tr>
                    <th>Student</th>
                    <th>ID</th>
                    <th>Course &amp; Year</th>
                    <th>Device</th>
                    <th>Absences</th>
                    <th class="is-actions">{{ $isReadOnlyAuditor ? 'Details' : 'Actions' }}</th>
                </tr>
            </thead>
            <tbody id="studentTableBody">
                @include('admin.students._rows', ['students' => $students])
            </tbody>
        </table>
    </div>

    <div id="paginationContainer" class="ac-foot directory-pagination" @if(!$students->hasPages()) hidden @endif>
        @if($students->hasPages())
        <span id="pageInfo">Showing {{ $students->firstItem() ?? 0 }} to {{ $students->lastItem() ?? 0 }} of {{ $students->total() }} students</span>
        {{ $students->links('pagination::bootstrap-5') }}
        @endif
    </div>
</div>

<script @cspNonce>
(function () {
    const searchInput    = document.getElementById('studentSearchInput');
    const courseSelect   = document.getElementById('filterCourse');
    const yearSelect     = document.getElementById('filterYear');
    const tableBody      = document.getElementById('studentTableBody');
    const spinner        = document.getElementById('searchSpinner');
    const resultCount    = document.getElementById('searchResultCount');
    const resultText     = document.getElementById('resultCountText');
    const pagination     = document.getElementById('paginationContainer');
    const searchUrl      = "{{ route('admin.students.search') }}";
    const statusFilter   = @json($status ?? 'active');

    let debounceTimer = null;
    let currentRequest = null;
    let lastSearchedValue = searchInput.value;

    function getParams() {
        const params = new URLSearchParams();
        const search = searchInput.value.trim();
        const course = courseSelect.value;
        const year   = yearSelect.value;

        if (search) params.append('search', search);
        if (course) params.append('course', course);
        if (year)   params.append('year_level', year);
        params.append('status', statusFilter);

        return params;
    }

    function doSearch() {
        lastSearchedValue = searchInput.value;
        const params = getParams();
        const queryString = params.toString();
        const url = searchUrl + (queryString ? '?' + queryString : '');

        // Update browser URL without reload
        const pageUrl = "{{ url('/admin/students') }}" + (queryString ? '?' + queryString : '');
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
            if (searchInput.value.trim() || courseSelect.value || yearSelect.value) {
                resultText.textContent = data.total + ' student' + (data.total !== 1 ? 's' : '') + ' found';
                resultCount.style.display = 'block';
            } else {
                resultCount.style.display = 'none';
            }

            pagination.innerHTML = data.pagination || '';
            pagination.hidden = !data.pagination;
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

    courseSelect.addEventListener('change', doSearch);
    yearSelect.addEventListener('change', doSearch);
})();

function openImportModal() {
    const modal = document.getElementById('importModal');
    if (modal) {
        modal.style.display = 'flex';
    }
}

function closeImportModal() {
    const modal = document.getElementById('importModal');
    if (modal) {
        modal.style.display = 'none';
    }
}

function copyCreatedId(id) {
    if (!navigator.clipboard) {
        const temp = document.createElement('textarea');
        temp.value = id;
        document.body.appendChild(temp);
        temp.select();
        document.execCommand('copy');
        document.body.removeChild(temp);
    } else {
        navigator.clipboard.writeText(id).catch(err => console.error('Copy failed', err));
    }
    const icon = document.getElementById('copyIdIcon');
    const txt = document.getElementById('copyIdText');
    const btn = document.getElementById('btnCopyCreatedId');
    if (icon) icon.className = 'bi bi-check2 me-1';
    if (txt) txt.textContent = 'Copied!';
    if (btn) btn.style.background = '#86efac';
    setTimeout(() => {
        if (icon) icon.className = 'bi bi-clipboard me-1';
        if (txt) txt.textContent = 'Copy ID';
        if (btn) btn.style.background = '#22c55e';
    }, 2500);
}
</script>

@unless($isReadOnlyAuditor)
<!-- Import CSV Modal -->
<div class="saas-modal-backdrop" id="importModal" style="display:none; position:fixed; inset:0; background:var(--af-overlay); backdrop-filter:blur(6px); z-index:2100; align-items:center; justify-content:center; padding:16px;">
    <div style="background:var(--af-surface); border:1px solid var(--af-border-strong); border-radius:16px; width:100%; max-width:520px; padding:24px; box-shadow:var(--af-shadow-modal); color:var(--af-text); position:relative;">
        <div class="d-flex justify-content-between align-items-center mb-3">
            <h4 style="margin:0; font-weight:700; color:var(--af-text); display:flex; align-items:center; gap:10px; font-size:1.15rem;">
                <i class="bi bi-file-earmark-arrow-up" style="color:var(--af-rose);"></i> Bulk Import Students
            </h4>
            <button type="button" onclick="closeImportModal()" class="af-modal-close" aria-label="Close">
                <i class="bi bi-x-lg" aria-hidden="true"></i>
            </button>
        </div>

        <p style="font-size:0.85rem; color:var(--af-text-secondary); margin-bottom:16px; line-height:1.5;">
            Upload an Excel or CSV file with your student records. Existing students (matched by Student Number or Email) will be updated, and new students will be created automatically.
        </p>

        <div style="background:var(--af-surface-2); border:1px dashed var(--af-border-strong); border-radius:10px; padding:14px; margin-bottom:20px; font-size:0.82rem;">
            <div class="d-flex justify-content-between align-items-center flex-wrap gap-2">
                <span><strong>Required headers:</strong> <code>Name</code>, <code>Email</code></span>
                <a href="{{ route('admin.students.template') }}" download class="af-btn af-btn-ghost is-sm">
                    <i class="bi bi-download" aria-hidden="true"></i> Get CSV Template
                </a>
            </div>
            <div style="color:var(--af-text-muted); margin-top:6px; font-size:0.775rem;">
                <strong>Optional headers:</strong> <code>Student Number</code>, <code>Course</code>, <code>Year Level</code>, <code>Semester</code>, <code>Section</code>, <code>Password</code>
                <br>Up to 500 rows. Student numbers must have 7 digits. New accounts need a Gmail address and their own strong password.
            </div>
        </div>

        <form action="{{ route('admin.students.import') }}" method="POST" enctype="multipart/form-data">
            @csrf
            <div class="mb-4">
                <label for="csv_file" class="form-label" style="font-size:0.85rem; font-weight:600; color:var(--af-text); margin-bottom:8px;">Select Excel or CSV file</label>
                <input type="file" name="csv_file" id="csv_file" accept=".xlsx,.xls,.csv" required
                       class="form-control">
            </div>

            <div class="d-flex justify-content-end gap-2">
                <button type="button" class="af-btn af-btn-ghost" onclick="closeImportModal()">
                    Cancel
                </button>
                <button type="submit" class="af-btn af-btn-primary">
                    <i class="bi bi-upload" aria-hidden="true"></i> Upload &amp; Import
                </button>
            </div>
        </form>
    </div>
</div>
@endunless
@endsection
