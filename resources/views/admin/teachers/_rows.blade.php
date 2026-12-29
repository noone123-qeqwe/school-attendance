@php
    $canMutate = auth()->user()?->canMutateAsAdmin() ?? false;
@endphp
@forelse($teachers as $teacher)
<tr class="row-compact">
    <td class="ac-lead">
        <div class="ac-person">
            <span class="af-avatar" style="width:38px;height:38px;font-size:0.75rem;">
                @if($teacher->profile_image)
                    <img loading="lazy" decoding="async" src="{{ str_starts_with($teacher->profile_image, 'http') ? $teacher->profile_image : public_storage_url($teacher->profile_image) }}" alt="{{ $teacher->name }}">
                @else
                    {{ mb_strtoupper(mb_substr($teacher->name, 0, 2)) }}
                @endif
            </span>
            <div>
                <div class="ac-title" style="display:flex; align-items:center; flex-wrap:wrap; gap:6px;">
                    {{ $teacher->name }}
                    @if($teacher->trashed())
                        <span class="saas-badge saas-badge-danger">Deleted</span>
                    @elseif($teacher->teacher_registration_pending)
                        <span class="saas-badge saas-badge-warning">Pending review</span>
                    @elseif(!$teacher->isActive())
                        <span class="saas-badge saas-badge-danger">Deactivated</span>
                    @endif
                </div>
                <div class="ac-sub row-more">{{ $teacher->email }}</div>
                <div class="ac-sub row-brief">{{ $teacher->employee_id ?? 'No ID' }} · {{ $teacher->department ?? 'General' }}</div>
            </div>
            <button type="button" class="row-toggle" data-row-toggle aria-expanded="false" aria-label="Details for {{ $teacher->name }}"><i class="bi bi-chevron-down" aria-hidden="true"></i></button>
        </div>
    </td>
    <td data-label="Employee ID"><span class="ac-code">{{ $teacher->employee_id ?? '—' }}</span></td>
    <td data-label="Department">
        <span class="saas-badge saas-badge-info">
            {{ $teacher->department ?? 'General' }}
        </span>
    </td>
    <td data-label="Position / Specialization"><div>
        <div>{{ $teacher->position ?? 'Instructor' }}</div>
        @if($teacher->specialization)
            <div class="ac-sub">{{ $teacher->specialization }}</div>
        @endif
    </div>
    </td>
    @if($canMutate)
    <td class="ac-last">
        <div class="ac-actions">
            @if($teacher->teacher_registration_pending && !$teacher->trashed())
            <form action="{{ route('admin.teacher.approve-registration', $teacher) }}" method="POST" data-af-confirm="Verify {{ $teacher->name }}'s employee details before approving this teacher account." data-af-confirm-title="Approve teacher account" data-af-confirm-label="Approve" data-af-confirm-tone="emerald">
                @csrf @method('PATCH')
                <button type="submit" class="ac-act is-emerald" title="Approve teacher account">
                    <i class="bi bi-check-lg"></i> Approve
                </button>
            </form>
            @endif
            <a href="{{ route('admin.teacher.edit', $teacher) }}" class="ac-act" title="Edit Instructor">
                <i class="bi bi-pencil" aria-hidden="true"></i><span class="ac-word" aria-hidden="true">Edit</span><span class="visually-hidden">Edit Instructor: {{ $teacher->name }}</span>
            </a>
            <x-action-menu label="Actions for {{ $teacher->name }}">
            @if($teacher->teacher_registration_pending)
                {{-- Pending registrations can only be approved or deleted, not reactivated. --}}
            @elseif($teacher->isActive())
            <form action="{{ route('admin.teacher.deactivate', $teacher) }}" method="POST" data-af-confirm="Deactivate instructor {{ $teacher->name }}? They will not be able to log in or create attendance sessions." data-af-confirm-title="Deactivate instructor" data-af-confirm-label="Deactivate" data-af-confirm-tone="danger">
                @csrf @method('PATCH')
                <button type="submit" class="ac-act is-amber" title="Deactivate Account">
                    <i class="bi bi-person-x" aria-hidden="true"></i><span class="ac-word" aria-hidden="true">Deactivate</span><span class="visually-hidden">Deactivate Account: {{ $teacher->name }}</span>
                </button>
            </form>
            @else
            <form action="{{ route('admin.teacher.reactivate', $teacher) }}" method="POST" data-af-confirm="Reactivate instructor account for {{ $teacher->name }}?" data-af-confirm-title="Reactivate instructor" data-af-confirm-label="Reactivate" data-af-confirm-tone="emerald">
                @csrf @method('PATCH')
                <button type="submit" class="ac-act is-emerald" title="Reactivate Account">
                    <i class="bi bi-person-check" aria-hidden="true"></i><span class="ac-word" aria-hidden="true">Reactivate</span><span class="visually-hidden">Reactivate Account: {{ $teacher->name }}</span>
                </button>
            </form>
            @endif
            <form action="{{ route('admin.teacher.destroy', $teacher) }}" method="POST" data-af-confirm="Delete instructor {{ $teacher->name }}?" data-af-confirm-title="Delete instructor" data-af-confirm-label="Delete" data-af-confirm-tone="danger">
                @csrf @method('DELETE')
                <button type="submit" class="ac-act is-danger" title="Delete Instructor">
                    <i class="bi bi-trash" aria-hidden="true"></i><span class="ac-word" aria-hidden="true">Delete</span><span class="visually-hidden">Delete Instructor: {{ $teacher->name }}</span>
                </button>
            </form>
            </x-action-menu>
        </div>
    </td>
    @endif
</tr>
@empty
<tr>
    <td colspan="{{ $canMutate ? 5 : 4 }}" class="text-center" style="padding: 48px 20px;">
        <i class="bi bi-person-workspace" style="font-size:3rem; margin-bottom:16px; display:block; opacity:0.5; color:#b39b82;"></i>
        <div style="font-size:1.1rem; margin-bottom:8px; color:#f3e7cd; font-weight: 600;">No instructors found</div>
        <p style="margin-bottom:20px; color:#b39b82;">There are no instructors matching your criteria.</p>
    </td>
</tr>
@endforelse
