@extends('layouts.app')
@section('page-title', 'Students')

@section('content')
<div class="tf-page-head">
    <div>
        <h1 data-same-title>Students</h1>
        <p>Find a student by course, year, semester or attendance.</p>
    </div>
    @if($teacherSubjects->isNotEmpty())
    <div class="d-flex flex-wrap gap-2">
        <x-action-menu label="Export the student list" text="Export">
        <a href="{{ route('teacher.students.preview', request()->query()) }}">
            <i class="bi bi-eye-fill" aria-hidden="true"></i> Preview PDF
        </a>
        <a href="{{ route('teacher.students.csv', request()->query()) }}" download>
            <i class="bi bi-download" aria-hidden="true"></i> Export CSV
        </a>
        </x-action-menu>
    </div>
    @endif
</div>

@if($teacherSubjects->isEmpty())
<x-no-classes text="Your students show here after you add a class." />
@else
<div class="tc-stats-strip">
    <div class="tc-stat-chip">
        <span class="tc-stat-label">Total Students</span>
        <span class="tc-stat-value tf-mono">{{ $students->count() }}</span>
    </div>
    <div class="tc-stat-chip">
        <span class="tc-stat-label">My Classes</span>
        <span class="tc-stat-value tf-mono">{{ $teacherSubjects->count() }}</span>
    </div>
    <div class="tc-stat-chip">
        <span class="tc-stat-label">1st Year</span>
        <span class="tc-stat-value tf-mono">{{ $students->filter(fn ($s) => in_array((string) $s->year_level, ['1', '1st Year'], true))->count() }}</span>
    </div>
    <div class="tc-stat-chip">
        <span class="tc-stat-label">4th Year</span>
        <span class="tc-stat-value tf-mono">{{ $students->filter(fn ($s) => in_array((string) $s->year_level, ['4', '4th Year'], true))->count() }}</span>
    </div>
</div>

<div class="tf-card is-flat mb-3">
    <div class="tf-card-body">
        @php
            $filterSearch = is_scalar(request('search')) ? trim((string) request('search')) : '';
            $filterCourse = is_scalar(request('course')) ? trim((string) request('course')) : '';
            $filterYearLevel = is_scalar(request('year_level')) ? trim((string) request('year_level')) : '';
            $filterSemester = is_scalar(request('semester')) ? trim((string) request('semester')) : '';
        @endphp
        <form method="GET" class="row g-2 align-items-end" data-compact-filters data-live-search>
            <div class="col-md-3">
                <label class="tf-label" for="studentSearchInput">Search</label>
                <input type="text" id="studentSearchInput" name="search" value="{{ $filterSearch }}" placeholder="Search name or ID..." class="tf-input" autocomplete="off">
            </div>
            <div class="col-md-2">
                <label class="tf-label" for="studentCourseFilter">Course</label>
                <select name="course" id="studentCourseFilter" class="tf-select">
                    <option value="">All Courses</option>
                    <option value="BSIT" {{ $filterCourse === 'BSIT' ? 'selected' : '' }}>BSIT</option>
                    <option value="BSCS" {{ $filterCourse === 'BSCS' ? 'selected' : '' }}>BSCS</option>
                    <option value="BSIS" {{ $filterCourse === 'BSIS' ? 'selected' : '' }}>BSIS</option>
                </select>
            </div>
            <div class="col-md-2">
                <label class="tf-label" for="studentYearFilter">Year</label>
                <select name="year_level" id="studentYearFilter" class="tf-select">
                    <option value="">All Years</option>
                    <option value="1" {{ in_array($filterYearLevel, ['1', '1st Year'], true) ? 'selected' : '' }}>1st Year</option>
                    <option value="2" {{ in_array($filterYearLevel, ['2', '2nd Year'], true) ? 'selected' : '' }}>2nd Year</option>
                    <option value="3" {{ in_array($filterYearLevel, ['3', '3rd Year'], true) ? 'selected' : '' }}>3rd Year</option>
                    <option value="4" {{ in_array($filterYearLevel, ['4', '4th Year'], true) ? 'selected' : '' }}>4th Year</option>
                </select>
            </div>
            <div class="col-md-2">
                <label class="tf-label" for="studentSemFilter">Semester</label>
                <select name="semester" id="studentSemFilter" class="tf-select">
                    <option value="">All Semesters</option>
                    <option value="1" {{ in_array($filterSemester, ['1', '1st', '1st Semester'], true) ? 'selected' : '' }}>1st Semester</option>
                    <option value="2" {{ in_array($filterSemester, ['2', '2nd', '2nd Semester'], true) ? 'selected' : '' }}>2nd Semester</option>
                    <option value="Summer" {{ in_array(strtolower($filterSemester), ['3', 'summer'], true) ? 'selected' : '' }}>Summer</option>
                </select>
            </div>
            <div class="col-md-3 d-flex gap-2">
                <button type="submit" class="tf-btn tf-btn-primary">Filter</button>
                <a href="{{ route('teacher.students') }}" class="tf-btn tf-btn-ghost">Clear</a>
            </div>
        </form>
    </div>
</div>

<div class="tf-card">
    <div class="tf-table-wrap">
        <table class="tf-table">
            <thead>
                <tr>
                    <th>Student</th>
                    <th>Course &amp; Year</th>
                    <th>Semester</th>
                    <th>Attendance Rate</th>
                    <th>Total Records</th>
                    <th class="text-end">Actions</th>
                </tr>
            </thead>
            <tbody>
                @forelse($students as $student)
                    @php
                        $total = $student->attendances->count();
                        $creditable = $student->attendances->where('excused', true)->count()
                            + $student->attendances->where('excused', false)->whereIn('status', ['Present', 'Late'])->count();
                        $rate = \App\Support\AttendanceRate::of($creditable, $total);
                        $rateColor = \App\Support\AttendanceRate::pick($rate, 'var(--tf-emerald)', 'var(--tf-amber-text)', 'var(--tf-danger)', 'var(--tf-text-muted)');
                        $semesterValue = $student->semester;
                        if (is_numeric($semesterValue)) {
                            $semesterLabel = (int) $semesterValue === 1 ? '1st' : ((int) $semesterValue === 2 ? '2nd' : ((int) $semesterValue === 3 ? 'Summer' : $semesterValue . 'th'));
                        } else {
                            $semesterLabel = $semesterValue ?: '—';
                        }
                        $parts = preg_split('/\s+/', trim((string) $student->name)) ?: [];
                        $stuInit = mb_strtoupper(mb_substr($parts[0] ?? 'S', 0, 1) . mb_substr($parts[1] ?? ($parts[0] ?? 'T'), 0, 1));
                    @endphp
                    <tr class="row-compact">
                        <td data-label="Student">
                            <div class="d-flex align-items-center gap-2 w-100">
                                <span class="tf-avatar">{{ $stuInit }}</span>
                                <div>
                                    <div style="font-weight:650;color:var(--tf-text);">{{ $student->name }}</div>
                                    <div class="tf-mono" style="font-size:0.75rem;color:var(--tf-text-muted);">{{ $student->student_number ?: '—' }}</div>
                                </div>
                                <span class="row-brief tf-mono" style="font-size:0.8125rem;font-weight:700;color:{{ $rateColor }};">@if($rate === null)No records yet@else<span class="visually-hidden">Attendance rate </span>{{ $rate }}%@endif</span>
                                <button type="button" class="row-toggle" data-row-toggle aria-expanded="false" aria-label="Details for {{ $student->name }}"><i class="bi bi-chevron-down" aria-hidden="true"></i></button>
                            </div>
                        </td>
                        <td data-label="Course & Year">
                            <div class="d-flex flex-wrap gap-1">
                                @if($student->course)<span class="tf-code-pill">{{ $student->course }}</span>@endif
                                @if($student->year_level)<span class="tf-pill tf-pill-muted">{{ $student->year_level }}</span>@endif
                            </div>
                        </td>
                        <td data-label="Semester" style="color:var(--tf-text-secondary);">{{ $semesterLabel }}</td>
                        <td data-label="Attendance Rate" style="min-width:130px;">
                            @if($rate === null)
                            <span style="font-size:0.75rem;color:var(--tf-text-muted);">No records yet</span>
                            @else
                            <div class="d-flex align-items-center gap-2">
                                <div style="flex:1;height:6px;background:var(--tf-surface-2);border-radius:999px;overflow:hidden;max-width:78px;">
                                    <div style="width:{{ $rate }}%;height:100%;background:{{ $rateColor }};border-radius:999px;"></div>
                                </div>
                                <span class="tf-mono" style="font-size:0.75rem;font-weight:700;color:{{ $rateColor }};">{{ $rate }}%</span>
                            </div>
                            @endif
                        </td>
                        <td data-label="Total Records" class="tf-mono">{{ $total }} <span style="font-family:var(--tf-font-sans);font-size:0.75rem;color:var(--tf-text-muted);">records</span></td>
                        <td data-label="Actions" class="text-end">
                            <div class="row-tools">
                                <a href="{{ route('teacher.student', $student) }}" class="tf-btn tf-btn-ghost tf-btn-sm">View</a>
                                <x-action-menu label="Actions for {{ $student->name }}">
                                    <button type="button" class="is-danger" data-open-warning-id="{{ $student->id }}" data-open-warning-name="{{ $student->name }}">
                                        <i class="bi bi-exclamation-triangle" aria-hidden="true"></i> Send warning
                                    </button>
                                </x-action-menu>
                            </div>
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="6" class="empty-state">
                            <i class="bi bi-people" aria-hidden="true"></i>
                            <h3>No students found</h3>
                            <p style="font-size:0.78125rem;margin:0;">No enrolled students match the selected filters.</p>
                        </td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>

<!-- Warning Modal -->
<div class="modal fade" id="warningModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title fw-bold">
                    <i class="bi bi-exclamation-triangle me-2" style="color:var(--tf-danger);" aria-hidden="true"></i>
                    Send Warning
                </h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <form data-guard-unsaved id="warningForm" method="POST">
                @csrf
                <div class="modal-body p-4">
                    <div class="mb-3">
                        <label class="tf-label">Student</label>
                        <div id="studentName" class="tf-input" style="background:var(--tf-surface-2);"></div>
                    </div>
                    <div class="mb-3">
                        <label class="tf-label" for="warnSubjectSelect">Class</label>
                        <select name="subject_code" id="warnSubjectSelect" class="tf-select" required>
                            <option value="">Select Class</option>
                            @foreach($teacherSubjects as $subject)
                                <option value="{{ $subject->code }}">{{ $subject->code }} — {{ $subject->name }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="mb-3">
                        <label class="tf-label" for="warnTypeSelect">Warning Type</label>
                        <select name="type" id="warnTypeSelect" class="tf-select" required>
                            <option value="warning_2">2 Consecutive Absences</option>
                            <option value="warning_3">3+ Absences (Final Notice)</option>
                            <option value="warning_consecutive_3">3 Consecutive Absences (OSAS Readmission Required)</option>
                            <option value="custom">Custom Message</option>
                        </select>
                    </div>
                    <div class="mb-3" id="customMessageDiv" style="display:none;">
                        <label class="tf-label" for="warnCustomMsg">Custom Message</label>
                        <textarea name="message" id="warnCustomMsg" class="tf-textarea" rows="3" placeholder="Enter your custom warning message..."></textarea>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="tf-btn tf-btn-ghost" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="tf-btn tf-btn-maroon">
                        <i class="bi bi-send" aria-hidden="true"></i> Send Warning
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

<script @cspNonce>
document.addEventListener('DOMContentLoaded', function () {
    const debounce = (fn, delay = 450) => {
        let timer;
        return (...args) => {
            clearTimeout(timer);
            timer = setTimeout(() => fn(...args), delay);
        };
    };
    document.querySelectorAll('form[data-live-search] input[name="search"]').forEach(input => {
        const form = input.closest('form');
        if (!form) return;
        input.addEventListener('input', debounce(() => form.requestSubmit(), 450));
    });
    const warnModalEl = document.getElementById('warningModal');
    const warnForm = document.getElementById('warningForm');
    const warnTypeSelect = document.getElementById('warnTypeSelect');
    const customMsgDiv = document.getElementById('customMessageDiv');
    const customMsgInput = document.getElementById('warnCustomMsg');

    function syncCustomMsg() {
        const isCustom = warnTypeSelect?.value === 'custom';
        if (customMsgDiv) customMsgDiv.style.display = isCustom ? 'block' : 'none';
        if (customMsgInput) customMsgInput.required = Boolean(isCustom);
    }

    warnTypeSelect?.addEventListener('change', syncCustomMsg);

    document.querySelectorAll('[data-open-warning-id]').forEach((btn) => {
        btn.addEventListener('click', () => {
            const id = btn.getAttribute('data-open-warning-id');
            const name = btn.getAttribute('data-open-warning-name') || 'Student';
            document.getElementById('studentName').textContent = name;
            if (warnForm) warnForm.action = `/teacher/student/${id}/warn`;
            syncCustomMsg();
            if (warnModalEl) bootstrap.Modal.getOrCreateInstance(warnModalEl).show();
        });
    });
});
</script>
@endif
@endsection
