@extends('layouts.app')

@section('title', 'Users')

@push('styles')
<link rel="stylesheet" href="{{ asset('css/admin-academic.css') }}?v={{ filemtime(public_path('css/admin-academic.css')) }}">
@endpush

@section('content')
@include('partials.biometric-reauth')
<div class="admin-page-heading">
    <div>
        <h1 data-same-title class="saas-heading saas-heading-lg" style="margin-bottom:4px;">Users</h1>
        <p class="saas-text-muted" style="margin:0;">Everyone with an account, and what they can open.</p>
    </div>

    <div class="admin-page-actions">
        <details class="admin-action-menu"><summary><i class="bi bi-person-plus" aria-hidden="true"></i> Add user <i class="bi bi-chevron-down" aria-hidden="true"></i></summary><div class="admin-action-menu-items">
            <a class="btn" href="{{ route('admin.student.create') }}">Student</a>
            <a class="btn" href="{{ route('admin.teacher.create') }}">Teacher</a>
            <a class="btn" href="{{ route('admin.admin.create') }}">Administrator</a>
            <a class="btn" href="{{ route('admin.parents.index') }}">Parent or guardian</a>
        </div></details>
    </div>
</div>

<div class="saas-card" style="margin-bottom:24px;">
    <form method="GET" action="{{ route('admin.roles.index') }}" class="saas-card-header" style="gap:16px; flex-wrap:wrap; display:flex;">
        <div class="saas-search" style="width:280px;">
            <i class="bi bi-search"></i>
            <input type="text" name="search" aria-label="Search users" class="saas-search-input" placeholder="Search name, email, or ID..." value="{{ request('search') }}">
        </div>

        <div style="display:flex; gap:12px; align-items:center;">
            <select name="role" aria-label="Role" class="saas-input saas-select" style="width:160px; padding:6px 30px 6px 12px;">
                <option value="">All roles</option>
                <option value="admin" {{ request('role')=='admin'?'selected':'' }}>Administrator</option>
                <option value="teacher" {{ request('role')=='teacher'?'selected':'' }}>Teacher</option>
                <option value="student" {{ request('role')=='student'?'selected':'' }}>Student</option>
                <option value="parent" {{ request('role')=='parent'?'selected':'' }}>Parent</option>
            </select>

            <button type="submit" class="saas-btn saas-btn-secondary" style="padding:6px 12px;">
                <i class="bi bi-funnel"></i> Filter
            </button>

            @if(request()->hasAny(['search','role']))
            <a href="{{ route('admin.roles.index') }}" class="saas-btn saas-btn-secondary" style="padding:6px 12px; color:var(--saas-danger);">
                Clear
            </a>
            @endif
        </div>
    </form>

    <div class="saas-table-container" style="border:none; border-radius:0;">
        <table class="saas-table ac-table">
            <thead>
                <tr>

                    <th>User</th>
                    <th>ID</th>
                    <th>Role</th>
                    <th>Status</th>
                    <th style="text-align:right;">Actions</th>
                </tr>
            </thead>
            <tbody>
                @forelse($users as $user)
                @php
                    $roleName = $user->role === 'admin' && $user->admin_sub_role === \App\Models\User::ADMIN_SUB_ROLE_AUDITOR
                        ? 'Auditor'
                        : (['admin' => 'Administrator', 'teacher' => 'Teacher', 'student' => 'Student'][$user->role] ?? 'Parent');
                @endphp
                <tr class="row-compact">

                    <td class="ac-lead">
                        <div class="ac-person">
                            <span class="af-avatar" style="width:36px;height:36px;font-size:0.75rem;">
                                @if($user->profile_image)
                                    <img loading="lazy" decoding="async" src="{{ str_starts_with($user->profile_image, 'http') ? $user->profile_image : public_storage_url($user->profile_image) }}" alt="{{ $user->name }}">
                                @else
                                    {{ mb_strtoupper(mb_substr($user->name, 0, 2)) }}
                                @endif
                            </span>
                            <div>
                                <div style="font-weight:600;font-size:0.875rem;">{{ $user->name }}</div>
                                <div class="saas-text-muted row-more" style="font-size:0.75rem;">{{ $user->email }}</div>
                                <div class="ac-sub row-brief">{{ $roleName }}</div>
                            </div>
                            <button type="button" class="row-toggle" data-row-toggle aria-expanded="false" aria-label="Details for {{ $user->name }}"><i class="bi bi-chevron-down" aria-hidden="true"></i></button>
                        </div>
                    </td>
                    <td data-label="ID">{{ $user->student_number ?: $user->employee_id }}</td>
                    <td data-label="Role">{{ $roleName }}</td>
                    <td data-label="Status">
                        @if($user->isActive())
                            Active
                        @else
                            <span class="saas-badge saas-badge-danger">Inactive</span>
                        @endif
                    </td>
                    <td class="ac-last" style="text-align:right;">
                        <button type="button"
                            class="saas-btn saas-btn-secondary js-edit-role-btn"
                            aria-label="Change role of {{ $user->name }}"
                            data-user-id="{{ $user->id }}"
                            data-user-role="{{ $user->role }}"
                            data-user-sub-role="{{ $user->admin_sub_role === \App\Models\User::ADMIN_SUB_ROLE_AUDITOR ? 'auditor' : 'admin' }}"
                            data-user-name="{{ $user->name }}">
                            Change role
                        </button>
                    </td>
                </tr>
                @empty
                <tr>
                    <td colspan="5" style="text-align:center; padding:48px 20px;">
                        <i class="bi bi-people saas-text-muted" style="font-size:3rem; margin-bottom:16px; display:block; opacity:0.5;"></i>
                        <div class="saas-heading" style="font-size:1.1rem; margin-bottom:8px;">No users found</div>
                        <p class="saas-text-muted" style="margin-bottom:20px; max-width:400px; margin-inline:auto;">There are no users matching your current filters.</p>
                    </td>
                </tr>
                @endforelse
            </tbody>
        </table>
    </div>

    @if($users->hasPages())
    <div class="ac-foot"><span>Showing {{ $users->firstItem() }}–{{ $users->lastItem() }} of {{ number_format($users->total()) }}</span>{{ $users->links('pagination::bootstrap-5') }}</div>
    @endif
</div>

<!-- Edit Role Modal -->
<div class="saas-modal-backdrop" id="editRoleModal" style="display:none; position:fixed; inset:0; background:rgba(0,0,0,0.6); backdrop-filter:blur(4px); z-index:9999; align-items:center; justify-content:center;">
    <div class="saas-card" style="width:100%; max-width:500px;">
        <div class="saas-card-header">
            <div class="saas-heading saas-heading-sm">Change role: <span id="editRoleUserName"></span></div>
            <button type="button" aria-label="Close" onclick="closeModal('editRoleModal')" style="background:none; border:none; color:var(--saas-text-muted); cursor:pointer;"><i class="bi bi-x-lg"></i></button>
        </div>
        <form data-guard-unsaved id="editRoleForm" method="POST" data-biometric-reauth="change this role" data-biometric-reauth-scope="admin.sensitive" action="">
            @csrf
            @method('PUT')
            <div class="saas-card-body" style="padding:24px;">

                <div class="saas-form-group" style="margin-bottom:16px;">
                    <label class="saas-label" for="editRoleSelect">Role</label>
                    <select name="role" id="editRoleSelect" class="saas-input saas-select" onchange="toggleSubRole(this.value)">
                        <option value="admin">Administrator</option>
                        <option value="teacher">Teacher</option>
                        <option value="student">Student</option>
                        <option value="parent">Parent</option>
                    </select>
                </div>

                <div class="saas-form-group" id="adminSubRoleGroup" style="display:none; margin-bottom:16px;">
                    <label class="saas-label" for="editSubRoleSelect">Admin access</label>
                    <select name="admin_sub_role" id="editSubRoleSelect" class="saas-input saas-select">
                        <option value="admin">Administrator (full access)</option>
                        <option value="auditor">Auditor (view only)</option>
                    </select>
                </div>

            </div>
            <div class="saas-card-body" style="border-top:1px solid var(--saas-border); display:flex; justify-content:flex-end; gap:12px; background:rgba(0,0,0,0.02);">
                <button type="button" class="saas-btn saas-btn-secondary" onclick="closeModal('editRoleModal')">Cancel</button>
                <button type="submit" class="saas-btn saas-btn-primary">Save role</button>
            </div>
        </form>
    </div>
</div>
@endsection

@push('scripts')
<script @cspNonce>
    // The movement is in css/motion.css, shared by every dialog.
    function openModal(id) {
        const modal = document.getElementById(id);
        if (modal) modal.style.display = 'flex';
    }

    function closeModal(id) {
        const modal = document.getElementById(id);
        if (modal) modal.style.display = 'none';
    }

    function openEditRoleModal(userId, role, subRole, name) {
        document.getElementById('editRoleUserName').textContent = name;

        let form = document.getElementById('editRoleForm');
        form.action = `/admin/roles/${userId}`;

        document.getElementById('editRoleSelect').value = role;

        toggleSubRole(role);

        if (role === 'admin' && subRole) {
            document.getElementById('editSubRoleSelect').value = subRole;
        } else {
            document.getElementById('editSubRoleSelect').value = 'admin';
        }

        openModal('editRoleModal');
    }

    document.addEventListener('click', function (e) {
        const btn = e.target.closest('.js-edit-role-btn');
        if (!btn) return;
        openEditRoleModal(
            btn.getAttribute('data-user-id'),
            btn.getAttribute('data-user-role'),
            btn.getAttribute('data-user-sub-role') || '',
            btn.getAttribute('data-user-name') || ''
        );
    });

    function toggleSubRole(role) {
        if (role === 'admin') {
            document.getElementById('adminSubRoleGroup').style.display = 'block';
        } else {
            document.getElementById('adminSubRoleGroup').style.display = 'none';
        }
    }
</script>
@endpush
