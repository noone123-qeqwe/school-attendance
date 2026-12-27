@extends('layouts.app')
@section('page-title', 'Edit Teacher')

@section('content')
<x-back-link :href="route('admin.teachers')" label="Back to Teachers" variant="admin" style="margin-bottom:20px;" />

<div class="adm-card" style="max-width:680px;">
    <h1 data-same-title>Edit Teacher</h1>
    <div style="padding:24px;">
        @if($errors->any())
        <div class="af-flash-banner is-error" role="alert" style="margin-bottom:16px;">
            <i class="bi bi-exclamation-circle-fill me-2"></i>{{ $errors->first() }}
        </div>
        @endif

        <form data-guard-unsaved method="POST" action="{{ route('admin.teacher.update', $teacher) }}">
            @csrf @method('PUT')
            <div class="row g-3">
                <div class="col-md-6">
                    <label class="adm-form-label">Full Name</label>
                    <input type="text" name="name" class="adm-input" value="{{ old('name', $teacher->name) }}" required style="width:100%;">
                </div>
                <div class="col-md-6">
                    <label class="adm-form-label">Employee ID</label>
                    <input type="text" name="employee_id" class="adm-input" value="{{ old('employee_id', $teacher->employee_id) }}" required style="width:100%;">
                </div>
                <div class="col-md-12">
                    <label class="adm-form-label">Email</label>
                    <input type="email" name="email" class="adm-input" value="{{ old('email', $teacher->email) }}" required style="width:100%;">
                </div>
                <div class="col-12"><x-more label="Department and position" :hint="collect([$teacher->department, $teacher->position])->filter()->implode(' · ') ?: 'Not set'" :open="$errors->any()"><div class="row g-3">
                <div class="col-md-6">
                    <label class="adm-form-label">Department</label>
                    <input type="text" name="department" class="adm-input" value="{{ old('department', $teacher->department) }}" style="width:100%;">
                </div>
                <div class="col-md-6">
                    <label class="adm-form-label">Position</label>
                    <input type="text" name="position" class="adm-input" value="{{ old('position', $teacher->position) }}" style="width:100%;">
                </div>
                </div></x-more></div>
                <div class="col-12" style="margin-top:16px;">
                    <button type="submit" class="af-btn af-btn-primary"><i class="bi bi-save me-2"></i>Save Changes</button>
                    <a href="{{ route('admin.teachers') }}" class="af-btn af-btn-ghost" data-cancel>Cancel</a>
                </div>
            </div>
        </form>
    </div>
</div>

<div class="adm-card" style="max-width:680px; margin-top:24px;">
    <div class="adm-card-head">
        <h2 class="adm-card-title is-danger">
            <span class="adm-card-icon"><i class="bi bi-key-fill"></i></span>
            Reset Password
        </h2>
    </div>
    <div style="padding:24px;">
        <p style="font-size:0.875rem; color:var(--af-text-secondary); margin-bottom:16px;">
            Force a password reset for this user. They will be required to change this password upon their next login.
        </p>
        <form method="POST" action="{{ route('admin.user.reset_password', $teacher) }}">
            @csrf
            <div class="row g-3">
                <div class="col-md-6">
                    <label class="adm-form-label" for="te_pw1">New Password</label>
                    <div style="position: relative;">
                        <input type="password" name="password" id="te_pw1" class="adm-input" required minlength="12" style="width:100%; padding-right: 42px;">
                        <button type="button" class="eye-btn" onclick="togglePassword('te_pw1', this, event)" data-toggle-password="te_pw1" aria-controls="te_pw1" aria-label="Show password" title="Show password" aria-pressed="false"><i class="bi bi-eye-slash"></i></button>
                    </div>
                </div>
                <div class="col-md-6">
                    <label class="adm-form-label" for="te_pw2">Confirm Password</label>
                    <div style="position: relative;">
                        <input type="password" name="password_confirmation" id="te_pw2" class="adm-input" required minlength="12" style="width:100%; padding-right: 42px;">
                        <button type="button" class="eye-btn" onclick="togglePassword('te_pw2', this, event)" data-toggle-password="te_pw2" aria-controls="te_pw2" aria-label="Show password confirmation" title="Show password confirmation" aria-pressed="false"><i class="bi bi-eye-slash"></i></button>
                    </div>
                </div>
                <div class="col-12" style="margin-top:16px;">
                    <button type="submit" class="af-btn af-btn-danger"><i class="bi bi-exclamation-triangle me-2"></i>Reset Password</button>
                </div>
            </div>
        </form>
    </div>
</div>
@endsection
