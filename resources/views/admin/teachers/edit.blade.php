@extends('layouts.app')
@section('page-title', 'Edit Teacher')

@section('content')
<x-back-link :href="route('admin.teachers')" label="Back to Teachers" variant="admin" style="margin-bottom:20px;" />

<div class="adm-card" style="max-width:680px;">
    <div class="adm-card-head">
        <div class="adm-card-title">
            <div class="adm-card-icon" style="background:#eff6ff;color:#2563eb;"><i class="bi bi-pencil-fill"></i></div>
            Edit Teacher
        </div>
    </div>
    <div style="padding:24px;">
        @if($errors->any())
        <div style="background:rgba(220,38,38,0.14);border:1px solid rgba(220,38,38,0.3);color:#fca5a5;border-radius:12px;padding:12px 16px;margin-bottom:18px;font-size:0.875rem;">
            <i class="bi bi-exclamation-circle-fill me-2"></i>{{ $errors->first() }}
        </div>
        @endif

        <form data-guard-unsaved method="POST" action="{{ route('admin.teacher.update', $teacher) }}">
            @csrf @method('PUT')
            <div class="row g-3">
                <div class="col-md-6">
                    <label style="font-size:.72rem;font-weight:700;color:#64748b;text-transform:uppercase;letter-spacing:.5px;display:block;margin-bottom:5px;">Full Name</label>
                    <input type="text" name="name" class="adm-input" value="{{ old('name', $teacher->name) }}" required style="width:100%;">
                </div>
                <div class="col-md-6">
                    <label style="font-size:.72rem;font-weight:700;color:#64748b;text-transform:uppercase;letter-spacing:.5px;display:block;margin-bottom:5px;">Employee ID</label>
                    <input type="text" name="employee_id" class="adm-input" value="{{ old('employee_id', $teacher->employee_id) }}" required style="width:100%;">
                </div>
                <div class="col-md-12">
                    <label style="font-size:.72rem;font-weight:700;color:#64748b;text-transform:uppercase;letter-spacing:.5px;display:block;margin-bottom:5px;">Email</label>
                    <input type="email" name="email" class="adm-input" value="{{ old('email', $teacher->email) }}" required style="width:100%;">
                </div>
                <div class="col-md-6">
                    <label style="font-size:.72rem;font-weight:700;color:#64748b;text-transform:uppercase;letter-spacing:.5px;display:block;margin-bottom:5px;">Department</label>
                    <input type="text" name="department" class="adm-input" value="{{ old('department', $teacher->department) }}" style="width:100%;">
                </div>
                <div class="col-md-6">
                    <label style="font-size:.72rem;font-weight:700;color:#64748b;text-transform:uppercase;letter-spacing:.5px;display:block;margin-bottom:5px;">Position</label>
                    <input type="text" name="position" class="adm-input" value="{{ old('position', $teacher->position) }}" style="width:100%;">
                </div>
                <div class="col-12" style="margin-top:16px;">
                    <button type="submit" class="af-btn af-btn-primary"><i class="bi bi-save me-2"></i>Save Changes</button>
                    <a href="{{ route('admin.teachers') }}" class="af-btn af-btn-ghost" data-cancel>Cancel</a>
                </div>
            </div>
        </form>
    </div>
</div>

<div class="adm-card" style="max-width:680px; margin-top:24px;">
    <div class="adm-card-head" style="background-color:#fee2e2;">
        <div class="adm-card-title" style="color:#b91c1c;">
            <div class="adm-card-icon" style="background:#fecaca;color:#991b1b;"><i class="bi bi-key-fill"></i></div>
            Reset Password
        </div>
    </div>
    <div style="padding:24px;">
        <p style="font-size:0.875rem; color:#64748b; margin-bottom:16px;">
            Force a password reset for this user. They will be required to change this password upon their next login.
        </p>
        <form method="POST" action="{{ route('admin.user.reset_password', $teacher) }}">
            @csrf
            <div class="row g-3">
                <div class="col-md-6">
                    <label style="font-size:.72rem;font-weight:700;color:#64748b;text-transform:uppercase;letter-spacing:.5px;display:block;margin-bottom:5px;">New Password</label>
                    <div style="position: relative;">
                        <input type="password" name="password" id="te_pw1" class="adm-input" required minlength="12" style="width:100%; padding-right: 42px;">
                        <button type="button" class="eye-btn" onclick="togglePassword('te_pw1', this, event)" data-toggle-password="te_pw1" aria-controls="te_pw1" aria-label="Show password" title="Show password" aria-pressed="false"><i class="bi bi-eye-slash"></i></button>
                    </div>
                </div>
                <div class="col-md-6">
                    <label style="font-size:.72rem;font-weight:700;color:#64748b;text-transform:uppercase;letter-spacing:.5px;display:block;margin-bottom:5px;">Confirm Password</label>
                    <div style="position: relative;">
                        <input type="password" name="password_confirmation" id="te_pw2" class="adm-input" required minlength="12" style="width:100%; padding-right: 42px;">
                        <button type="button" class="eye-btn" onclick="togglePassword('te_pw2', this, event)" data-toggle-password="te_pw2" aria-controls="te_pw2" aria-label="Show password confirmation" title="Show password confirmation" aria-pressed="false"><i class="bi bi-eye-slash"></i></button>
                    </div>
                </div>
                <div class="col-12" style="margin-top:16px;">
                    <button type="submit" class="af-btn" style="background-color:#ef4444; color:white; border:none; padding:8px 16px; border-radius:6px; font-weight:600; cursor:pointer;"><i class="bi bi-exclamation-triangle me-2"></i>Reset Password</button>
                </div>
            </div>
        </form>
    </div>
</div>
@endsection
