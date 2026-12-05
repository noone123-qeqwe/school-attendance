@php
    $isReadOnlyAuditor = auth()->user()?->admin_sub_role === 'auditor';
@endphp
@foreach($students as $student)
@php
    $absences = (int) ($student->absent_count ?? $student->attendances->where('status', 'Absent')->count());
@endphp
<tr>
    @unless($isReadOnlyAuditor)
        <td style="width:40px;"><input type="checkbox" class="student-checkbox" name="selected_students[]" value="{{ $student->id }}" style="accent-color:var(--gold);"></td>
    @endunless
    <td data-label="Student">
        <div class="d-flex align-items-center gap-3">
            <span class="af-avatar" style="width:38px;height:38px;font-size:12px;">
                @if($student->profile_image)
                    <img src="{{ str_starts_with($student->profile_image, 'http') ? $student->profile_image : public_storage_url($student->profile_image) }}" alt="{{ $student->name }}">
                @else
                    {{ mb_strtoupper(mb_substr($student->name, 0, 2)) }}
                @endif
            </span>
            <div>
                <div style="font-weight:600;font-size:0.875rem;color:#f3e7cd;letter-spacing:0.2px;display:flex;align-items:center;gap:6px;">
                    {{ $student->name }}
                    @if($student->student_registration_pending)
                        <span class="badge" style="background:rgba(245,158,11,0.15);color:#fbbf24;border:1px solid rgba(245,158,11,0.35);font-size:0.65rem;padding:2px 6px;">Pending approval</span>
                    @endif
                    @if(!$student->isActive())
                        <span class="badge" style="background:rgba(239,68,68,0.2);color:#f87171;border:1px solid rgba(239,68,68,0.35);font-size:0.65rem;padding:2px 6px;">Deactivated</span>
                    @endif
                </div>
                <div style="font-size:0.75rem;color:#b39b82;">{{ $student->email }}</div>
            </div>
        </div>
    </td>
    <td data-label="ID"><span style="font-family:monospace; color: var(--gold); font-weight: 600; font-size: 0.85rem;">{{ $student->student_number ?? '—' }}</span></td>
    <td data-label="Course &amp; Year">
        @if($student->course)
            <span style="background: rgba(96, 165, 250, 0.12); color: #93c5fd; border: 1px solid rgba(147, 197, 253, 0.25); font-weight: 600; padding: 3px 8px; border-radius: 6px; font-size: 0.775rem;">
                {{ $student->course }}
            </span>
        @endif
        <span style="margin-left:4px; color: #b39b82; font-size: 0.8rem;">Y{{ $student->year_level ?? '—' }} - S{{ $student->semester ?? '—' }}</span>
    </td>
    <td data-label="Bound Device">
        @if($student->deviceBinding)
            <span style="display:inline-flex; align-items:center; background:rgba(74,222,128,0.1); color:#86efac; border:1px solid rgba(134,239,172,0.25); padding:3px 8px; border-radius:6px; font-size:0.775rem; font-weight:500;">
                <i class="bi bi-phone me-1"></i>{{ $student->deviceBinding->device_name ?: 'Bound Device' }}
            </span>
        @else
            <span style="color: rgba(179,155,130,0.45); font-size: 0.8rem;">Unbound</span>
        @endif
    </td>
    <td data-label="Absences">
        @if($absences > 0)
            <span style="display:inline-block; min-width:24px; text-align:center; padding:2px 8px; border-radius:99px; font-size:0.75rem; font-weight:700; background:{{ $absences >= 3 ? 'rgba(239,68,68,0.2)' : 'rgba(234,179,8,0.2)' }}; color:{{ $absences >= 3 ? '#f87171' : '#fde047' }}; border:1px solid {{ $absences >= 3 ? 'rgba(239,68,68,0.35)' : 'rgba(234,179,8,0.35)' }};">
                {{ $absences }}
            </span>
        @else
            <span style="color: rgba(179,155,130,0.4);">—</span>
        @endif
    </td>
    <td data-label="{{ $isReadOnlyAuditor ? 'Details' : 'Actions' }}">
        <div class="d-flex gap-1 align-items-center">
            @if($student->student_registration_pending && !$isReadOnlyAuditor)
            <form action="{{ route('admin.student.approve-registration', $student->id) }}" method="POST" data-af-confirm="Verify this student against the school roster and approve access?" data-af-confirm-title="Approve student registration" data-af-confirm-label="Approve" data-af-confirm-tone="emerald" style="margin:0;">
                @csrf @method('PATCH')
                <button type="submit" class="btn btn-sm" style="height:32px;padding:0 9px;display:inline-flex;align-items:center;justify-content:center;gap:5px;border:1px solid rgba(52,211,153,0.35);background:rgba(52,211,153,0.08);color:#34d399;border-radius:6px;white-space:nowrap;" title="Approve after verifying the student's official ID and section">
                    <i class="bi bi-shield-check"></i><span>Approve</span>
                </button>
            </form>
            @endif
            <a href="{{ route('admin.student', $student->id) }}" class="btn btn-sm" style="width:32px; height:32px; padding:0; display:inline-flex; align-items:center; justify-content:center; border: 1px solid var(--af-border-accent); background:var(--af-brand-pill-bg); color: var(--af-rose); border-radius:6px; transition:all 0.2s;" title="View Details">
                <i class="bi bi-eye"></i>
            </a>
            @unless($isReadOnlyAuditor)
            <a href="{{ route('admin.student.edit', $student->id) }}" class="btn btn-sm" style="width:32px; height:32px; padding:0; display:inline-flex; align-items:center; justify-content:center; border: 1px solid var(--af-border-accent); background:var(--af-brand-pill-bg); color: var(--af-rose); border-radius:6px; transition:all 0.2s;" title="Edit Student">
                <i class="bi bi-pencil"></i>
            </a>
            <form action="{{ route('admin.student.reset_device', $student->id) }}" method="POST" data-af-confirm="Reset device binding for {{ $student->name }}?" data-af-confirm-title="Reset device binding" data-af-confirm-label="Reset device" data-af-confirm-tone="primary" style="margin:0;">
                @csrf
                <button type="submit" class="btn btn-sm" style="width:32px; height:32px; padding:0; display:inline-flex; align-items:center; justify-content:center; border: 1px solid rgba(74,222,128,0.25); background:rgba(74,222,128,0.06); color: #4ade80; border-radius:6px; transition:all 0.2s;" title="Reset Device Binding">
                    <i class="bi bi-phone"></i>
                </button>
            </form>
            @if($student->isActive())
            <form action="{{ route('admin.student.deactivate', $student->id) }}" method="POST" data-af-confirm="Deactivate account for {{ $student->name }}? They will not be able to log in." data-af-confirm-title="Deactivate student" data-af-confirm-label="Deactivate" data-af-confirm-tone="danger" style="margin:0;">
                @csrf @method('PATCH')
                <button type="submit" class="btn btn-sm" style="width:32px; height:32px; padding:0; display:inline-flex; align-items:center; justify-content:center; border: 1px solid rgba(245,158,11,0.25); background:rgba(245,158,11,0.06); color: #fbbf24; border-radius:6px; transition:all 0.2s;" title="Deactivate Account">
                    <i class="bi bi-person-x"></i>
                </button>
            </form>
            @else
            <form action="{{ route('admin.student.reactivate', $student->id) }}" method="POST" data-af-confirm="Reactivate account for {{ $student->name }}?" data-af-confirm-title="Reactivate student" data-af-confirm-label="Reactivate" data-af-confirm-tone="emerald" style="margin:0;">
                @csrf @method('PATCH')
                <button type="submit" class="btn btn-sm" style="width:32px; height:32px; padding:0; display:inline-flex; align-items:center; justify-content:center; border: 1px solid rgba(52,211,153,0.25); background:rgba(52,211,153,0.06); color: #34d399; border-radius:6px; transition:all 0.2s;" title="Reactivate Account">
                    <i class="bi bi-person-check"></i>
                </button>
            </form>
            @endif
            <form action="{{ route('admin.student.destroy', $student->id) }}" method="POST" data-af-confirm="Delete student {{ $student->name }}?" data-af-confirm-title="Delete student" data-af-confirm-label="Delete" data-af-confirm-tone="danger" style="margin:0;">
                @csrf @method('DELETE')
                <button type="submit" class="btn btn-sm" style="width:32px; height:32px; padding:0; display:inline-flex; align-items:center; justify-content:center; border: 1px solid rgba(239,68,68,0.25); background:rgba(239,68,68,0.06); color: #f87171; border-radius:6px; transition:all 0.2s;" title="Delete Student">
                    <i class="bi bi-trash"></i>
                </button>
            </form>
            @endunless
        </div>
    </td>
</tr>
@endforeach
@if($students->isEmpty())
<tr>
    <td colspan="{{ $isReadOnlyAuditor ? 6 : 7 }}" class="p-0 border-0">
        <x-empty-state
            icon="people"
            title="No students found"
            :message="$isReadOnlyAuditor ? 'No student records match your search. Try adjusting your filters.' : 'No students match your search criteria. Try adjusting your filters or add a new student.'"
            :action-url="$isReadOnlyAuditor ? null : route('admin.student.create')"
            :action-text="$isReadOnlyAuditor ? null : 'Add Student'"
        />
    </td>
</tr>
@endif
