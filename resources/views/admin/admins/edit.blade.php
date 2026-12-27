@extends('layouts.app')
@section('page-title', 'Edit Admin')

@section('content')
@include('partials.biometric-reauth')
<x-back-link :href="route('admin.admins')" label="Back to Administrators" variant="admin" style="margin-bottom:20px;" />

<div class="adm-card" style="max-width:680px;">
    <div class="adm-card-head">
        <h1 class="adm-card-title">
            <span class="adm-card-icon"><i class="bi bi-pencil-fill"></i></span>
            Edit Admin
        </h1>
    </div>
    <div style="padding:24px;">
        @if($errors->any())
        <div class="af-flash-banner is-error" role="alert" style="margin-bottom:16px;">
            <i class="bi bi-exclamation-circle-fill me-2"></i>{{ $errors->first() }}
        </div>
        @endif

        <form data-guard-unsaved method="POST" data-biometric-reauth="change this administrator" data-biometric-reauth-scope="admin.sensitive" action="{{ route('admin.admin.update', $admin) }}">
            @csrf @method('PUT')
            <div class="row g-3">
                <div class="col-md-6">
                    <label class="adm-form-label">Full Name</label>
                    <input type="text" name="name" class="adm-input" value="{{ old('name', $admin->name) }}" required style="width:100%;">
                </div>
                <div class="col-md-6">
                    <label class="adm-form-label">Employee ID</label>
                    <input type="text" name="employee_id" class="adm-input" value="{{ old('employee_id', $admin->employee_id) }}" required style="width:100%;">
                </div>
                <div class="col-md-12">
                    <label class="adm-form-label">Email</label>
                    <input type="email" name="email" class="adm-input" value="{{ old('email', $admin->email) }}" required style="width:100%;">
                </div>
                <div class="col-12"><x-more label="Department and position" :hint="collect([$admin->department, $admin->position])->filter()->implode(' · ') ?: 'Not set'" :open="$errors->any()"><div class="row g-3">
                <div class="col-md-6">
                    <label class="adm-form-label">Department</label>
                    <input type="text" name="department" class="adm-input" value="{{ old('department', $admin->department) }}" style="width:100%;">
                </div>
                <div class="col-md-6">
                    <label class="adm-form-label">Position</label>
                    <input type="text" name="position" class="adm-input" value="{{ old('position', $admin->position) }}" style="width:100%;">
                </div>
                </div></x-more></div>
                <div class="col-12" style="margin-top:16px;">
                    <button type="submit" class="af-btn af-btn-primary"><i class="bi bi-save me-2"></i>Save Changes</button>
                    <a href="{{ route('admin.admins') }}" class="af-btn af-btn-ghost" data-cancel>Cancel</a>
                </div>
            </div>
        </form>
    </div>
</div>
@endsection

