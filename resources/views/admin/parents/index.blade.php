@extends('layouts.app')

@section('title', 'Parents & Guardians')

@section('content')
@php
    $canMutate = auth()->user()->canMutateAsAdmin();
    $status = (string) request('status');
    $tabs = ['' => ['All', 'total'], 'active' => ['Active', 'active'], 'linked' => ['With a student', 'linked'], 'unlinked' => ['No student yet', 'unlinked'], 'inactive' => ['Deactivated', 'inactive']];
    // After a rejected form, the same dialog opens again with what was typed.
    $failed = $errors->any() && old('dialog') === 'addParentModal';
@endphp
<div class="d-flex justify-content-between align-items-center mb-4 flex-wrap gap-3 directory-page-header">
    <div>
        <h1 data-same-title class="saas-heading saas-heading-lg mb-1">Parents &amp; guardians</h1>
        <p class="saas-text-muted m-0">{{ $canMutate ? 'Parent accounts and the students they can follow.' : 'Parent accounts and the students they can follow. You can read them only.' }}</p>
    </div>
    @if($canMutate)
    <div class="d-flex gap-2 flex-wrap directory-page-actions">
        <button type="button" class="btn btn-primary" data-open-dialog="addParentModal"><i class="bi bi-plus-lg" aria-hidden="true"></i> Add parent</button>
    </div>
    @endif
</div>

@if($errors->any() && !$failed)
<div class="af-flash-banner is-error mb-4" role="alert">
    <ul class="mb-0 ps-3">@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>
</div>
@endif

<nav class="admin-view-tabs directory-status-tabs" aria-label="Which parents">
    @foreach($tabs as $key => [$label, $stat])
        <a href="{{ route('admin.parents.index', array_filter(['status' => $key, 'search' => request('search')])) }}" @if($status === (string) $key) aria-current="page" @endif>
            {{ $label }} <span class="ac-pill">{{ number_format($stats[$stat]) }}</span>
        </a>
    @endforeach
</nav>

<div class="saas-card">
    <div class="saas-card-header">
        <form method="GET" action="{{ route('admin.parents.index') }}" class="ac-filters" data-compact-filters role="search">
            @if($status !== '')<input type="hidden" name="status" value="{{ $status }}">@endif
            <div class="is-search">
                <label class="saas-label" for="parentSearch">Search</label>
                <input type="search" id="parentSearch" name="search" class="saas-input" maxlength="100" placeholder="Parent, email, phone or student" value="{{ request('search') }}">
            </div>
            <button type="submit" class="saas-btn saas-btn-secondary"><i class="bi bi-search" aria-hidden="true"></i> Search</button>
            @if(request()->filled('search'))<a href="{{ route('admin.parents.index', array_filter(['status' => $status])) }}" class="saas-btn saas-btn-secondary">Clear</a>@endif
        </form>
    </div>

    @if($parents->isEmpty())
        <div class="ac-empty">
            <i class="bi bi-people" aria-hidden="true"></i>
            @if(request()->hasAny(['search', 'status']))
                <strong>No parents found</strong>
                <p>Try another name or another tab.</p>
                <a href="{{ route('admin.parents.index') }}" class="saas-btn saas-btn-secondary">Show all</a>
            @else
                <strong>No parent accounts yet</strong>
                <p>Parents with an account can follow the attendance of their child.</p>
                @if($canMutate)<button type="button" class="saas-btn saas-btn-primary" data-open-dialog="addParentModal"><i class="bi bi-plus-lg" aria-hidden="true"></i> Add parent</button>@endif
            @endif
        </div>
    @else
    <div class="saas-table-container ac-flush">
        <table class="saas-table ac-table">
            <thead><tr><th>Parent</th><th>Phone</th><th>Students</th><th>Joined</th>@if($canMutate)<th class="is-actions">Actions</th>@endif</tr></thead>
            <tbody>
                @foreach($parents as $parent)
                @php $isActive = $parent->is_active ?? true; @endphp
                <tr class="row-compact">
                    <td class="ac-lead">
                        <div class="ac-person">
                            <span class="af-avatar" style="width:38px;height:38px;font-size:0.75rem;">{{ mb_strtoupper(mb_substr($parent->name, 0, 2)) }}</span>
                            <div>
                                <div class="ac-title">{{ $parent->name }} @unless($isActive)<span class="saas-badge saas-badge-danger">Deactivated</span>@endunless</div>
                                <div class="ac-sub pg-email row-more">{{ $parent->email }}</div>
                                <div class="ac-sub row-brief">{{ $parent->children->pluck('name')->join(', ') ?: 'No student yet' }}</div>
                            </div>
                            <button type="button" class="row-toggle" data-row-toggle aria-expanded="false" aria-label="Details for {{ $parent->name }}"><i class="bi bi-chevron-down" aria-hidden="true"></i></button>
                        </div>
                    </td>
                    <td data-label="Phone" class="pg-nowrap">@if($parent->phone){{ $parent->phone }}@else<span class="ac-none">None</span>@endif</td>
                    <td data-label="Students">
                        <div class="pg-chips">
                            @forelse($parent->children as $child)
                                <span class="pg-chip">{{ $child->name }}
                                    @if($canMutate)
                                    <form action="{{ route('admin.parents.unlink_student', ['parent' => $parent->id, 'student' => $child->id]) }}" method="POST" data-af-confirm="{{ $parent->name }} will no longer see the attendance of {{ $child->name }}." data-af-confirm-title="Unlink student" data-af-confirm-label="Unlink" data-af-confirm-tone="danger">
                                        @csrf @method('DELETE')
                                        <button type="submit" title="Unlink {{ $child->name }}"><i class="bi bi-x-lg" aria-hidden="true"></i><span class="visually-hidden">Unlink {{ $child->name }}</span></button>
                                    </form>
                                    @endif
                                </span>
                            @empty
                                <span class="saas-badge saas-badge-warning">No student yet</span>
                            @endforelse
                        </div>
                    </td>
                    <td data-label="Joined" class="pg-nowrap">{{ $parent->created_at->format('M j, Y') }}</td>
                    @if($canMutate)
                    <td class="ac-last"><div class="ac-actions">
                        <button type="button" class="ac-act" title="Link a student" data-link-parent data-url="{{ route('admin.parents.link_student', $parent) }}" data-name="{{ $parent->name }}">
                            <i class="bi bi-person-plus" aria-hidden="true"></i><span>Link</span><span class="visually-hidden"> a student to {{ $parent->name }}</span>
                        </button>
                        <x-action-menu label="Actions for {{ $parent->name }}">
                        <button type="button" class="ac-act" title="Edit" data-edit-parent data-url="{{ route('admin.parents.update', $parent) }}" data-name="{{ $parent->name }}" data-email="{{ $parent->email }}" data-phone="{{ $parent->phone }}">
                            <i class="bi bi-pencil" aria-hidden="true"></i><span class="ac-word" aria-hidden="true">Edit</span><span class="visually-hidden">Edit {{ $parent->name }}</span>
                        </button>
                        @if($isActive)
                        <form action="{{ route('admin.parents.deactivate', $parent) }}" method="POST" data-af-confirm="{{ $parent->name }} will not be able to sign in until you reactivate the account." data-af-confirm-title="Deactivate account" data-af-confirm-label="Deactivate" data-af-confirm-tone="danger">
                            @csrf @method('PATCH')
                            <button type="submit" class="ac-act is-amber" title="Deactivate"><i class="bi bi-person-x" aria-hidden="true"></i><span class="ac-word" aria-hidden="true">Deactivate</span><span class="visually-hidden">Deactivate {{ $parent->name }}</span></button>
                        </form>
                        @else
                        <form action="{{ route('admin.parents.reactivate', $parent->id) }}" method="POST" data-af-confirm="{{ $parent->name }} will be able to sign in again." data-af-confirm-title="Reactivate account" data-af-confirm-label="Reactivate" data-af-confirm-tone="emerald">
                            @csrf @method('PATCH')
                            <button type="submit" class="ac-act is-emerald" title="Reactivate"><i class="bi bi-person-check" aria-hidden="true"></i><span class="ac-word" aria-hidden="true">Reactivate</span><span class="visually-hidden">Reactivate {{ $parent->name }}</span></button>
                        </form>
                        @endif
                        <form action="{{ route('admin.parents.destroy', $parent) }}" method="POST" data-af-confirm="Permanently delete {{ $parent->name }}? This action cannot be undone." data-af-confirm-title="Delete parent account" data-af-confirm-label="Delete" data-af-confirm-tone="danger">
                            @csrf @method('DELETE')
                            <button type="submit" class="ac-act is-danger" title="Delete"><i class="bi bi-trash3" aria-hidden="true"></i><span class="ac-word" aria-hidden="true">Delete</span><span class="visually-hidden">Delete {{ $parent->name }}</span></button>
                        </form>
                        </x-action-menu>
                    </div></td>
                    @endif
                </tr>
                @endforeach
            </tbody>
        </table>
    </div>
    @if($parents->hasPages())
        <div class="ac-foot"><span>Showing {{ $parents->firstItem() }}–{{ $parents->lastItem() }} of {{ number_format($parents->total()) }}</span>{{ $parents->links() }}</div>
    @endif
    @endif
</div>

@if($canMutate)
{{-- Three boxes offer the same students. The list is sent once and copied into a box when it opens. --}}
<template id="studentList">@foreach($students as $student)<option value="{{ $student->id }}">{{ $student->name }} ({{ $student->student_number ?? 'no ID' }}, {{ trim(($student->course ?? '') . ' ' . ($student->section ?? '')) ?: 'no section' }})</option>@endforeach</template>
@foreach(['add' => 'Add parent', 'edit' => 'Edit parent'] as $mode => $heading)
@php $isAdd = $mode === 'add'; $keep = fn (string $key) => $isAdd && $failed && is_scalar(old($key)) ? old($key) : ''; @endphp
<dialog class="pg-dialog" id="{{ $mode }}ParentModal" aria-labelledby="{{ $mode }}ParentTitle" @if($isAdd && $failed) data-open-on-load @endif>
    <form data-guard-unsaved method="POST" action="{{ $isAdd ? route('admin.parents.store') : '' }}" id="{{ $mode }}ParentForm">
        @csrf
        @unless($isAdd) @method('PUT') @endunless
        <input type="hidden" name="dialog" value="{{ $mode }}ParentModal">
        <header><h2 id="{{ $mode }}ParentTitle">{{ $heading }}</h2><button type="button" class="ac-act" data-close-dialog aria-label="Close"><i class="bi bi-x-lg" aria-hidden="true"></i></button></header>
        <div class="pg-dialog-body">
            @if($isAdd && $failed)
                <div class="pg-dialog-error" role="alert">@foreach($errors->all() as $error)<div>{{ $error }}</div>@endforeach</div>
            @endif
            <div>
                <label class="saas-label" for="{{ $mode }}_name">Full name</label>
                <input type="text" name="name" id="{{ $mode }}_name" class="saas-input" maxlength="255" value="{{ $keep('name') }}" required>
            </div>
            <div>
                <label class="saas-label" for="{{ $mode }}_email">Gmail address</label>
                <input type="email" name="email" id="{{ $mode }}_email" class="saas-input" maxlength="255" value="{{ $keep('email') }}" required>
                @if($isAdd)<small>The parent sets a password with “Forgot password” and a code sent to this email.</small>@endif
            </div>
            <x-more :label="$isAdd ? 'Phone and student (optional)' : 'Phone, password and student'" :open="$isAdd && $failed">
            <div>
                <label class="saas-label" for="{{ $mode }}_phone">Phone (optional)</label>
                <input type="tel" name="phone" id="{{ $mode }}_phone" class="saas-input" maxlength="20" value="{{ $keep('phone') }}">
            </div>
            @unless($isAdd)
            <div>
                <label class="saas-label" for="edit_password">New password (optional)</label>
                <input type="password" name="password" id="edit_password" class="saas-input" autocomplete="new-password" placeholder="Leave empty to keep the current one">
            </div>
            @endunless
            <div>
                <label class="saas-label" for="{{ $mode }}_student">{{ $isAdd ? 'Student (optional)' : 'Link another student (optional)' }}</label>
                <select name="student_id" id="{{ $mode }}_student" class="saas-input saas-select" data-student-list><option value="">Choose a student</option></select>
            </div>
            @if($isAdd)
            <div>
                <label class="saas-label" for="add_student_number">Or type student IDs</label>
                <input type="text" name="student_number" id="add_student_number" class="saas-input" value="{{ $keep('student_number') }}" placeholder="Example: 2311969, 2311970">
                <small>Separate more than one with a comma.</small>
            </div>
            @endif
            </x-more>
        </div>
        <footer>
            <button type="button" class="saas-btn saas-btn-secondary" data-close-dialog>Cancel</button>
            <button type="submit" class="saas-btn saas-btn-primary">{{ $isAdd ? 'Add parent' : 'Save changes' }}</button>
        </footer>
    </form>
</dialog>
@endforeach

<dialog class="pg-dialog" id="linkStudentModal" aria-labelledby="linkStudentTitle">
    <form id="linkStudentForm" method="POST" action="">
        @csrf
        <header><h2 id="linkStudentTitle">Link a student</h2><button type="button" class="ac-act" data-close-dialog aria-label="Close"><i class="bi bi-x-lg" aria-hidden="true"></i></button></header>
        <div class="pg-dialog-body">
            <p><strong id="linkParentName"></strong> will see the attendance, schedule and excuses of this student.</p>
            <div>
                <label class="saas-label" for="link_student">Student</label>
                <select name="student_id" id="link_student" class="saas-input saas-select" data-student-list required><option value="">Choose a student</option></select>
            </div>
        </div>
        <footer>
            <button type="button" class="saas-btn saas-btn-secondary" data-close-dialog>Cancel</button>
            <button type="submit" class="saas-btn saas-btn-primary">Link student</button>
        </footer>
    </form>
</dialog>
@endif
@endsection

@push('scripts')
@if($canMutate)
@include('partials.admin-dialogs')
<script @cspNonce>
    const fillStudentList = (dialog) => dialog?.querySelectorAll('[data-student-list]').forEach((select) => {
        if (select.options.length < 2) select.append(document.getElementById('studentList').content.cloneNode(true));
    });
    fillStudentList(document.querySelector('dialog[data-open-on-load]'));
    document.addEventListener('click', (event) => {
        fillStudentList(document.getElementById(event.target.closest('[data-open-dialog]')?.dataset.openDialog));
        const edit = event.target.closest('[data-edit-parent]');
        if (edit) {
            const form = document.getElementById('editParentForm');
            fillStudentList(form);
            form.reset();
            form.action = edit.dataset.url;
            for (const field of ['name', 'email', 'phone']) document.getElementById('edit_' + field).value = edit.dataset[field];
            document.getElementById('editParentModal').showModal();
        }
        const link = event.target.closest('[data-link-parent]');
        if (link) {
            fillStudentList(document.getElementById('linkStudentForm'));
            document.getElementById('linkStudentForm').action = link.dataset.url;
            document.getElementById('linkParentName').textContent = link.dataset.name;
            document.getElementById('linkStudentModal').showModal();
        }
    });
</script>
@endif
@endpush