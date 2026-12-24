@extends('layouts.app')
@section('page-title', 'Edit Student')

@section('content')
<x-back-link :href="route('admin.students')" label="Back to Students" variant="admin" style="margin-bottom:20px;" />

<div class="adm-card" style="max-width:680px;">
    <div class="adm-card-head">
        <h1 class="adm-card-title">
            <span class="adm-card-icon"><i class="bi bi-pencil-fill"></i></span>
            Edit — {{ $student->name }}
        </h1>
    </div>
    <div style="padding:24px;">
        @if($errors->any())
        <div class="af-flash-banner is-error" role="alert" style="margin-bottom:16px;">{{ $errors->first() }}</div>
        @endif
        <form data-guard-unsaved action="{{ route('admin.student.update', $student->id) }}" method="POST">
            @csrf @method('PUT')
            <div class="row g-3">
                <div class="col-md-6">
                    <label class="adm-form-label">Full Name</label>
                    <input type="text" name="name" class="adm-input" value="{{ old('name', $student->name) }}" required style="width:100%;">
                </div>
                <div class="col-md-6">
                    <label class="adm-form-label">Student Number</label>
                    <input type="text" class="adm-input" value="{{ $student->student_number }}" disabled style="width:100%;">
                </div>
                <div class="col-md-4">
                    <label class="adm-form-label">Course</label>
                    <input type="text" class="adm-input" value="{{ $student->course ?: 'BSCS' }}" readonly style="width:100%;">
                    <input type="hidden" name="course" value="{{ $student->course ?: 'BSCS' }}">
                </div>
                <div class="col-md-4">
                    <label class="adm-form-label">Year Level</label>
                    <select name="year_level" class="adm-input" required style="width:100%;">
                        @foreach([1,2,3,4] as $y)
                        <option value="{{ $y }}" {{ old('year_level',$student->year_level)==$y?'selected':'' }}>Year {{ $y }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-md-4">
                    <label class="adm-form-label">Semester</label>
                    <select name="semester" class="adm-input" required style="width:100%;">
                        <option value="1" {{ old('semester',$student->semester)=='1'?'selected':'' }}>1st Semester</option>
                        <option value="2" {{ old('semester',$student->semester)=='2'?'selected':'' }}>2nd Semester</option>
                    </select>
                </div>
                <div class="col-md-6">
                    <label class="adm-form-label">Class Section</label>
                    @php
                        $selectedSectionId = old('section_id', $sections->first(fn ($sectionOption) =>
                            (string) $sectionOption->year_level === (string) old('year_level', $student->year_level)
                            && strcasecmp(trim((string) $sectionOption->name), trim((string) $student->section)) === 0
                        )?->id);
                    @endphp
                    <select name="section_id" id="edit_student_section" class="adm-input" required style="width:100%;">
                        <option value="">Select a section</option>
                        @foreach($sections as $sectionOption)
                        <option value="{{ $sectionOption->id }}"
                                data-year="{{ $sectionOption->year_level }}"
                                {{ (string) $selectedSectionId === (string) $sectionOption->id ? 'selected' : '' }}>
                            Year {{ $sectionOption->year_level }} · {{ $sectionOption->name }}
                        </option>
                        @endforeach
                    </select>
                    <small style="display:block;color:var(--af-text-secondary);margin-top:5px;">The selected section controls this student’s class schedule.</small>
                </div>
                <div class="col-12">
                    <label class="adm-form-label">Email Address</label>
                    <input type="email" name="email" class="adm-input" value="{{ old('email', $student->email) }}" required style="width:100%;">
                </div>
                <div class="col-12" style="margin-top:8px;">
                    <button type="submit" class="af-btn af-btn-primary"><i class="bi bi-save me-2"></i>Save Changes</button>
                    <a href="{{ route('admin.students') }}" class="af-btn af-btn-ghost" data-cancel>Cancel</a>
                </div>
            </div>
        </form>
    </div>
</div>

<script @cspNonce>
    (() => {
        const yearSelect = document.querySelector('select[name="year_level"]');
        const sectionSelect = document.getElementById('edit_student_section');
        if (!yearSelect || !sectionSelect) return;

        const filterSections = () => {
            const year = yearSelect.value;
            let selectedIsVisible = false;
            Array.from(sectionSelect.options).forEach((option, index) => {
                if (index === 0) return;
                const matchesYear = Boolean(year) && option.dataset.year === year;
                option.hidden = !matchesYear;
                option.disabled = !matchesYear;
                if (matchesYear && option.value === sectionSelect.value) selectedIsVisible = true;
            });
            if (!selectedIsVisible) sectionSelect.value = '';
            sectionSelect.disabled = !year;
        };

        yearSelect.addEventListener('change', filterSections);
        filterSections();
    })();
</script>

<div class="adm-card" style="max-width:680px; margin-top:24px;">
    <div class="adm-card-head" style="background-color:rgba(248,113,113,0.1);border-bottom:1px solid rgba(248,113,113,0.22);">
        <h2 class="adm-card-title is-danger">
            <span class="adm-card-icon"><i class="bi bi-key-fill"></i></span>
            Reset Password
        </h2>
    </div>
    <div style="padding:24px;">
        <p style="font-size:0.875rem; color:var(--af-text-secondary); margin-bottom:16px;">
            Force a password reset for this user. They will be required to change this password upon their next login.
        </p>
        <form method="POST" action="{{ route('admin.user.reset_password', $student) }}">
            @csrf
            <div class="row g-3">
                <div class="col-md-6">
                    <label class="adm-form-label" for="se_pw1">New Password</label>
                    <div style="position: relative;">
                        <input type="password" name="password" id="se_pw1" class="adm-input" required minlength="12" style="width:100%; padding-right: 42px;">
                        <button type="button" class="eye-btn" onclick="togglePassword('se_pw1', this, event)" data-toggle-password="se_pw1" aria-controls="se_pw1" aria-label="Show password" title="Show password" aria-pressed="false"><i class="bi bi-eye-slash"></i></button>
                    </div>
                </div>
                <div class="col-md-6">
                    <label class="adm-form-label" for="se_pw2">Confirm Password</label>
                    <div style="position: relative;">
                        <input type="password" name="password_confirmation" id="se_pw2" class="adm-input" required minlength="12" style="width:100%; padding-right: 42px;">
                        <button type="button" class="eye-btn" onclick="togglePassword('se_pw2', this, event)" data-toggle-password="se_pw2" aria-controls="se_pw2" aria-label="Show password confirmation" title="Show password confirmation" aria-pressed="false"><i class="bi bi-eye-slash"></i></button>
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
