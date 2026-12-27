@extends('layouts.app')
@section('page-title', 'Add Teacher')

@section('content')
<x-back-link :href="route('admin.teachers')" label="Back to Teachers" variant="admin" style="margin-bottom:20px;" />

<div class="adm-card" style="max-width:680px;">
    <h1 data-same-title>Add Teacher</h1>
    <div style="padding:24px;">
        @if($errors->any())
        <div class="af-flash-banner is-error" role="alert" style="margin-bottom:16px;">
            <i class="bi bi-exclamation-circle-fill me-2"></i>{{ $errors->first() }}
        </div>
        @endif

        <form data-guard-unsaved method="POST" action="{{ route('admin.teacher.store') }}">
            @csrf
            <div class="row g-3">
                <div class="col-md-4">
                    <label class="adm-form-label" for="t_first">First name</label>
                    <input type="text" name="first_name" id="t_first" class="adm-input" value="{{ old('first_name') }}" maxlength="100" autocomplete="off" required style="width:100%;">
                </div>
                <div class="col-md-4">
                    <label class="adm-form-label" for="t_middle">Middle name (optional)</label>
                    <input type="text" name="middle_name" id="t_middle" class="adm-input" value="{{ old('middle_name') }}" maxlength="100" autocomplete="off" style="width:100%;">
                </div>
                <div class="col-md-4">
                    <label class="adm-form-label" for="t_surname">Surname</label>
                    <input type="text" name="surname" id="t_surname" class="adm-input" value="{{ old('surname') }}" maxlength="100" autocomplete="off" required style="width:100%;">
                </div>
                <div class="col-md-6">
                    <label class="adm-form-label" for="t_employee">Employee ID</label>
                    <input type="text" name="employee_id" id="t_employee" class="adm-input" value="{{ old('employee_id') }}" maxlength="50" autocomplete="off" required style="width:100%;">
                </div>
                <div class="col-md-6">
                    <label class="adm-form-label" for="t_email">Email</label>
                    <input type="email" name="email" id="t_email" class="adm-input" value="{{ old('email') }}" autocomplete="off" required style="width:100%;">
                </div>
                <div class="col-md-6">
                    <label class="adm-form-label" for="t_pw1">Password</label>
                    <div style="position: relative;">
                        <input type="password" name="password" id="t_pw1" class="adm-input" required minlength="12" style="width:100%; padding-right: 42px;">
                        <button type="button" class="eye-btn" onclick="togglePassword('t_pw1', this, event)" data-toggle-password="t_pw1" aria-controls="t_pw1" aria-label="Show password" title="Show password" aria-pressed="false"><i class="bi bi-eye-slash"></i></button>
                    </div>
                </div>
                <div class="col-md-6">
                    <label class="adm-form-label" for="t_pw2">Confirm Password</label>
                    <div style="position: relative;">
                        <input type="password" name="password_confirmation" id="t_pw2" class="adm-input" required style="width:100%; padding-right: 42px;">
                        <button type="button" class="eye-btn" onclick="togglePassword('t_pw2', this, event)" data-toggle-password="t_pw2" aria-controls="t_pw2" aria-label="Show password confirmation" title="Show password confirmation" aria-pressed="false"><i class="bi bi-eye-slash"></i></button>
                    </div>
                </div>
                <div class="col-12" style="margin-top:16px;">
                    <button type="submit" class="af-btn af-btn-primary"><i class="bi bi-person-plus me-2"></i>Add Teacher</button>
                    <a href="{{ route('admin.teachers') }}" class="af-btn af-btn-ghost" data-cancel>Cancel</a>
                </div>
            </div>
        </form>
    </div>
</div>
@endsection
