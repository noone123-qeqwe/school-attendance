@php
    $isReadOnlyAuditor = !auth()->user()?->canMutateAsAdmin();
@endphp
@foreach($students as $student)
@php
    $absences = (int) ($student->absent_count ?? $student->attendances->where('status', 'Absent')->count());
@endphp
<tr class="row-compact">
    <td class="ac-lead">
        <div class="ac-person">
            <span class="af-avatar" style="width:38px;height:38px;font-size:0.75rem;">
                @if($student->profile_image)
                    <img loading="lazy" decoding="async" src="{{ str_starts_with($student->profile_image, 'http') ? $student->profile_image : public_storage_url($student->profile_image) }}" alt="{{ $student->name }}">
                @else
                    {{ mb_strtoupper(mb_substr($student->name, 0, 2)) }}
                @endif
            </span>
            <div>
                <div class="ac-title" style="display:flex; align-items:center; flex-wrap:wrap; gap:6px;">
                    {{ $student->name }}
                    @if($student->student_registration_pending)
                        <span class="saas-badge saas-badge-warning">Pending approval</span>
                    @endif
                    @if(!$student->isActive())
                        <span class="saas-badge saas-badge-danger">Deactivated</span>
                    @endif
                </div>
                <div class="ac-sub row-more">{{ $student->email }}</div>
                <div class="ac-sub row-brief">{{ $student->student_number ?? 'No ID' }}@if($absences > 0) · <span class="{{ $absences >= 3 ? 'is-danger' : 'is-amber' }}">{{ $absences }} {{ Str::plural('absence', $absences) }}</span>@endif</div>
            </div>
            <button type="button" class="row-toggle" data-row-toggle aria-expanded="false" aria-label="Details for {{ $student->name }}"><i class="bi bi-chevron-down" aria-hidden="true"></i></button>
        </div>
    </td>
    <td data-label="ID"><span class="ac-code">{{ $student->student_number ?? '—' }}</span></td>
    <td data-label="Course &amp; Year"><div>
        @if($student->course)
            <span class="saas-badge saas-badge-info">
                {{ $student->course }}
            </span>
        @endif
        <div class="ac-sub">Year {{ $student->year_level ?? '—' }} · Sem {{ $student->semester ?? '—' }}</div>
    </div>
    </td>
    <td data-label="Bound Device">
        @if($student->deviceBinding)
            <span class="saas-badge saas-badge-success">
                <i class="bi bi-phone me-1"></i>{{ $student->deviceBinding->device_name ?: 'Bound Device' }}
            </span>
        @else
            <span class="ac-none">None</span>
        @endif
    </td>
    <td data-label="Absences">
        @if($absences > 0)
            <span class="saas-badge saas-badge-{{ $absences >= 3 ? 'danger' : 'warning' }}">
                {{ $absences }}
            </span>
        @else
            <span class="ac-none">—</span>
        @endif
    </td>
    <td class="ac-last">
        <div class="ac-actions">
            @if($student->student_registration_pending && !$isReadOnlyAuditor)
            <form action="{{ route('admin.student.approve-registration', $student->id) }}" method="POST" data-af-confirm="Verify this student against the school roster and approve access?" data-af-confirm-title="Approve student registration" data-af-confirm-label="Approve" data-af-confirm-tone="emerald">
                @csrf @method('PATCH')
                <button type="submit" class="ac-act is-emerald" title="Approve after verifying the student's official ID and section">
                    <i class="bi bi-shield-check"></i><span>Approve</span>
                </button>
            </form>
            @endif
            <a href="{{ route('admin.student', $student->id) }}" class="ac-act" title="View Details">
                <i class="bi bi-eye" aria-hidden="true"></i><span class="ac-word" aria-hidden="true">View</span><span class="visually-hidden">View Details: {{ $student->name }}</span>
            </a>
            @unless($isReadOnlyAuditor)
            <x-action-menu label="Actions for {{ $student->name }}">
            <a href="{{ route('admin.student.edit', $student->id) }}" class="ac-act" title="Edit Student">
                <i class="bi bi-pencil" aria-hidden="true"></i><span class="ac-word" aria-hidden="true">Edit</span><span class="visually-hidden">Edit Student: {{ $student->name }}</span>
            </a>
            <form action="{{ route('admin.student.reset_device', $student->id) }}" method="POST" data-af-confirm="Reset device binding for {{ $student->name }}?" data-af-confirm-title="Reset device binding" data-af-confirm-label="Reset device" data-af-confirm-tone="primary">
                @csrf
                <button type="submit" class="ac-act is-emerald" title="Reset Device Binding">
                    <i class="bi bi-phone" aria-hidden="true"></i><span class="ac-word" aria-hidden="true">Reset device</span><span class="visually-hidden">Reset Device Binding: {{ $student->name }}</span>
                </button>
            </form>
            @if($student->isActive())
            <form action="{{ route('admin.student.deactivate', $student->id) }}" method="POST" data-af-confirm="Deactivate account for {{ $student->name }}? They will not be able to log in." data-af-confirm-title="Deactivate student" data-af-confirm-label="Deactivate" data-af-confirm-tone="danger">
                @csrf @method('PATCH')
                <button type="submit" class="ac-act is-amber" title="Deactivate Account">
                    <i class="bi bi-person-x" aria-hidden="true"></i><span class="ac-word" aria-hidden="true">Deactivate</span><span class="visually-hidden">Deactivate Account: {{ $student->name }}</span>
                </button>
            </form>
            @else
            <form action="{{ route('admin.student.reactivate', $student->id) }}" method="POST" data-af-confirm="Reactivate account for {{ $student->name }}?" data-af-confirm-title="Reactivate student" data-af-confirm-label="Reactivate" data-af-confirm-tone="emerald">
                @csrf @method('PATCH')
                <button type="submit" class="ac-act is-emerald" title="Reactivate Account">
                    <i class="bi bi-person-check" aria-hidden="true"></i><span class="ac-word" aria-hidden="true">Reactivate</span><span class="visually-hidden">Reactivate Account: {{ $student->name }}</span>
                </button>
            </form>
            @endif
            <form action="{{ route('admin.student.destroy', $student->id) }}" method="POST" data-af-confirm="Delete student {{ $student->name }}?" data-af-confirm-title="Delete student" data-af-confirm-label="Delete" data-af-confirm-tone="danger">
                @csrf @method('DELETE')
                <button type="submit" class="ac-act is-danger" title="Delete Student">
                    <i class="bi bi-trash" aria-hidden="true"></i><span class="ac-word" aria-hidden="true">Delete</span><span class="visually-hidden">Delete Student: {{ $student->name }}</span>
                </button>
            </form>
            </x-action-menu>
            @endunless
        </div>
    </td>
</tr>
@endforeach
@if($students->isEmpty())
@php $searched = request()->hasAny(['search', 'course', 'year_level']); @endphp
<tr>
    <td colspan="6" class="p-0 border-0">
        <x-empty-state
            icon="people"
            title="No students found"
            :message="$searched ? 'Check the spelling, or try fewer filters.' : 'There are no students in this list yet.'"
            :action-url="$searched ? route('admin.students', array_filter(['status' => request('status')])) : ($isReadOnlyAuditor ? null : route('admin.student.create'))"
            :action-text="$searched ? 'Clear search' : ($isReadOnlyAuditor ? null : 'Add Student')"
            :action-icon="$searched ? 'bi-x-lg' : 'bi-plus-lg'"
        />
    </td>
</tr>
@endif
