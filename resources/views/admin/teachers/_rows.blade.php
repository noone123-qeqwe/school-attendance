@php
    $canMutate = auth()->user()?->canMutateAsAdmin() ?? false;
@endphp
@forelse($teachers as $teacher)
<tr>
    @if($canMutate)
    <td style="width:40px;"><input type="checkbox" class="teacher-checkbox" name="selected_teachers[]" value="{{ $teacher->id }}" style="accent-color:var(--gold);"></td>
    @endif
    <td data-label="Instructor">
        <div class="d-flex align-items-center gap-3">
            <span class="af-avatar" style="width:38px;height:38px;font-size:12px;">
                @if($teacher->profile_image)
                    <img src="{{ str_starts_with($teacher->profile_image, 'http') ? $teacher->profile_image : public_storage_url($teacher->profile_image) }}" alt="{{ $teacher->name }}">
                @else
                    {{ mb_strtoupper(mb_substr($teacher->name, 0, 2)) }}
                @endif
            </span>
            <div>
                <div style="font-weight:600;font-size:0.875rem;color:#f3e7cd;letter-spacing:0.2px;display:flex;align-items:center;gap:6px;">
                    {{ $teacher->name }}
                    @if($teacher->trashed())
                        <span class="badge" style="background:rgba(239,68,68,0.16);color:#f87171;border:1px solid rgba(239,68,68,0.3);font-size:0.65rem;padding:2px 6px;">Deleted</span>
                    @elseif($teacher->teacher_registration_pending)
                        <span class="badge" style="background:rgba(245,158,11,0.16);color:#fbbf24;border:1px solid rgba(245,158,11,0.35);font-size:0.65rem;padding:2px 6px;">Pending review</span>
                    @elseif(!$teacher->isActive())
                        <span class="badge" style="background:rgba(239,68,68,0.2);color:#f87171;border:1px solid rgba(239,68,68,0.35);font-size:0.65rem;padding:2px 6px;">Deactivated</span>
                    @endif
                </div>
                <div style="font-size:0.75rem;color:#b39b82;">{{ $teacher->email }}</div>
            </div>
        </div>
    </td>
    <td data-label="Employee ID"><span style="font-family:monospace; color: var(--gold); font-weight: 600; font-size: 0.85rem;">{{ $teacher->employee_id ?? '—' }}</span></td>
    <td data-label="Department">
        <span style="background: rgba(96, 165, 250, 0.12); color: #93c5fd; border: 1px solid rgba(147, 197, 253, 0.25); font-weight: 600; padding: 3px 8px; border-radius: 6px; font-size: 0.775rem;">
            {{ $teacher->department ?? 'General' }}
        </span>
    </td>
    <td data-label="Position / Specialization">
        <div style="font-size:0.85rem; color:#f3e7cd; font-weight:500;">{{ $teacher->position ?? 'Instructor' }}</div>
        @if($teacher->specialization)
            <div style="font-size:0.75rem; color:#b39b82;">{{ $teacher->specialization }}</div>
        @endif
    </td>
    @if($canMutate)
    <td data-label="Actions">
        <div class="d-flex gap-1 align-items-center">
            @if($teacher->teacher_registration_pending && !$teacher->trashed())
            <form action="{{ route('admin.teacher.approve-registration', $teacher) }}" method="POST" data-af-confirm="Verify {{ $teacher->name }}'s employee details before approving this teacher account." data-af-confirm-title="Approve teacher account" data-af-confirm-label="Approve" data-af-confirm-tone="emerald" style="margin:0;">
                @csrf @method('PATCH')
                <button type="submit" class="btn btn-sm" style="height:32px;padding:0 9px;display:inline-flex;align-items:center;justify-content:center;gap:5px;border:1px solid rgba(52,211,153,0.25);background:rgba(52,211,153,0.06);color:#34d399;border-radius:6px;transition:all 0.2s;white-space:nowrap;" title="Approve teacher account">
                    <i class="bi bi-check-lg"></i> Approve
                </button>
            </form>
            @endif
            <a href="{{ route('admin.teacher.edit', $teacher) }}" class="btn btn-sm" style="width:32px; height:32px; padding:0; display:inline-flex; align-items:center; justify-content:center; border: 1px solid var(--af-border-accent); background:var(--af-brand-pill-bg); color: var(--af-rose); border-radius:6px; transition:all 0.2s;" title="Edit Instructor">
                <i class="bi bi-pencil"></i>
            </a>
            @if($teacher->teacher_registration_pending)
                {{-- Pending registrations can only be approved or deleted, not reactivated. --}}
            @elseif($teacher->isActive())
            <form action="{{ route('admin.teacher.deactivate', $teacher) }}" method="POST" data-af-confirm="Deactivate instructor {{ $teacher->name }}? They will not be able to log in or create attendance sessions." data-af-confirm-title="Deactivate instructor" data-af-confirm-label="Deactivate" data-af-confirm-tone="danger" style="margin:0;">
                @csrf @method('PATCH')
                <button type="submit" class="btn btn-sm" style="width:32px; height:32px; padding:0; display:inline-flex; align-items:center; justify-content:center; border: 1px solid rgba(245,158,11,0.25); background:rgba(245,158,11,0.06); color: #fbbf24; border-radius:6px; transition:all 0.2s;" title="Deactivate Account">
                    <i class="bi bi-person-x"></i>
                </button>
            </form>
            @else
            <form action="{{ route('admin.teacher.reactivate', $teacher) }}" method="POST" data-af-confirm="Reactivate instructor account for {{ $teacher->name }}?" data-af-confirm-title="Reactivate instructor" data-af-confirm-label="Reactivate" data-af-confirm-tone="emerald" style="margin:0;">
                @csrf @method('PATCH')
                <button type="submit" class="btn btn-sm" style="width:32px; height:32px; padding:0; display:inline-flex; align-items:center; justify-content:center; border: 1px solid rgba(52,211,153,0.25); background:rgba(52,211,153,0.06); color: #34d399; border-radius:6px; transition:all 0.2s;" title="Reactivate Account">
                    <i class="bi bi-person-check"></i>
                </button>
            </form>
            @endif
            <form action="{{ route('admin.teacher.destroy', $teacher) }}" method="POST" data-af-confirm="Delete instructor {{ $teacher->name }}?" data-af-confirm-title="Delete instructor" data-af-confirm-label="Delete" data-af-confirm-tone="danger" style="margin:0;">
                @csrf @method('DELETE')
                <button type="submit" class="btn btn-sm" style="width:32px; height:32px; padding:0; display:inline-flex; align-items:center; justify-content:center; border: 1px solid rgba(239,68,68,0.25); background:rgba(239,68,68,0.06); color: #f87171; border-radius:6px; transition:all 0.2s;" title="Delete Instructor">
                    <i class="bi bi-trash"></i>
                </button>
            </form>
        </div>
    </td>
    @endif
</tr>
@empty
<tr>
    <td colspan="{{ $canMutate ? 6 : 4 }}" class="text-center" style="padding: 48px 20px;">
        <i class="bi bi-person-workspace" style="font-size:3rem; margin-bottom:16px; display:block; opacity:0.5; color:#b39b82;"></i>
        <div style="font-size:1.1rem; margin-bottom:8px; color:#f3e7cd; font-weight: 600;">No instructors found</div>
        <p style="margin-bottom:20px; color:#b39b82;">There are no instructors matching your criteria.</p>
    </td>
</tr>
@endforelse
