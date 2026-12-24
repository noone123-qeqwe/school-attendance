@extends('layouts.app')
@section('page-title', 'Edit Student')

@section('content')
<x-back-link :href="route('admin.students')" label="Back to Students" variant="admin" style="margin-bottom:20px;" />

<div class="adm-card" style="max-width:640px;">
    <div class="adm-card-head">
        <div class="adm-card-title">
            <div class="adm-card-icon" style="background:#eff6ff;color:#2563eb;"><i class="bi bi-pencil-fill"></i></div>
            Edit — {{ $student->name }}
        </div>
    </div>
    <div style="padding:24px;">
        @if($errors->any())
        <div style="background:#fef2f2;border:1px solid #fecaca;color:#dc2626;border-radius:10px;padding:10px 14px;font-size:.85rem;margin-bottom:16px;">{{ $errors->first() }}</div>
        @endif
        <form data-guard-unsaved action="{{ route('admin.student.update', $student->id) }}" method="POST">
            @csrf @method('PUT')
            <div class="row g-3">
                <div class="col-md-6">
                    <label style="font-size:.72rem;font-weight:700;color:#64748b;text-transform:uppercase;letter-spacing:.5px;display:block;margin-bottom:5px;">Full Name</label>
                    <input type="text" name="name" class="adm-input" value="{{ old('name', $student->name) }}" required style="width:100%;">
                </div>
                <div class="col-md-6">
                    <label style="font-size:.72rem;font-weight:700;color:#64748b;text-transform:uppercase;letter-spacing:.5px;display:block;margin-bottom:5px;">Student Number</label>
                    <input type="text" class="adm-input" value="{{ $student->student_number }}" disabled style="width:100%;background:#f8fafc;color:#94a3b8;">
                </div>
                <div class="col-md-4">
                    <label style="font-size:.72rem;font-weight:700;color:#64748b;text-transform:uppercase;letter-spacing:.5px;display:block;margin-bottom:5px;">Course</label>
                    <input type="text" class="adm-input" value="{{ $student->course ?: 'BSCS' }}" readonly style="width:100%;background:#f8fafc;color:#475569;font-weight:600;cursor:not-allowed;">
                    <input type="hidden" name="course" value="{{ $student->course ?: 'BSCS' }}">
                </div>
                <div class="col-md-4">
                    <label style="font-size:.72rem;font-weight:700;color:#64748b;text-transform:uppercase;letter-spacing:.5px;display:block;margin-bottom:5px;">Year Level</label>
                    <select name="year_level" class="adm-input" required style="width:100%;">
                        @foreach([1,2,3,4] as $y)
                        <option value="{{ $y }}" {{ old('year_level',$student->year_level)==$y?'selected':'' }}>Year {{ $y }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-md-4">
                    <label style="font-size:.72rem;font-weight:700;color:#64748b;text-transform:uppercase;letter-spacing:.5px;display:block;margin-bottom:5px;">Semester</label>
                    <select name="semester" class="adm-input" required style="width:100%;">
                        <option value="1" {{ old('semester',$student->semester)=='1'?'selected':'' }}>1st Semester</option>
                        <option value="2" {{ old('semester',$student->semester)=='2'?'selected':'' }}>2nd Semester</option>
                    </select>
                </div>
                <div class="col-md-6">
                    <label style="font-size:.72rem;font-weight:700;color:#64748b;text-transform:uppercase;letter-spacing:.5px;display:block;margin-bottom:5px;">Class Section</label>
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
                    <small style="display:block;color:#64748b;margin-top:5px;">The selected section controls this student’s class schedule.</small>
                </div>
                <div class="col-12">
                    <label style="font-size:.72rem;font-weight:700;color:#64748b;text-transform:uppercase;letter-spacing:.5px;display:block;margin-bottom:5px;">Email Address</label>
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
        <div class="adm-card-title" style="color:#fca5a5;">
            <div class="adm-card-icon" style="background:rgba(248,113,113,0.16);color:#f87171;"><i class="bi bi-key-fill"></i></div>
            Reset Password
        </div>
    </div>
    <div style="padding:24px;">
        <p style="font-size:0.875rem; color:#64748b; margin-bottom:16px;">
            Force a password reset for this user. They will be required to change this password upon their next login.
        </p>
        <form method="POST" action="{{ route('admin.user.reset_password', $student) }}">
            @csrf
            <div class="row g-3">
                <div class="col-md-6">
                    <label style="font-size:.72rem;font-weight:700;color:#64748b;text-transform:uppercase;letter-spacing:.5px;display:block;margin-bottom:5px;">New Password</label>
                    <div style="position: relative;">
                        <input type="password" name="password" id="se_pw1" class="adm-input" required minlength="12" style="width:100%; padding-right: 42px;">
                        <button type="button" class="eye-btn" onclick="togglePassword('se_pw1', this, event)" data-toggle-password="se_pw1" aria-controls="se_pw1" aria-label="Show password" title="Show password" aria-pressed="false"><i class="bi bi-eye-slash"></i></button>
                    </div>
                </div>
                <div class="col-md-6">
                    <label style="font-size:.72rem;font-weight:700;color:#64748b;text-transform:uppercase;letter-spacing:.5px;display:block;margin-bottom:5px;">Confirm Password</label>
                    <div style="position: relative;">
                        <input type="password" name="password_confirmation" id="se_pw2" class="adm-input" required minlength="12" style="width:100%; padding-right: 42px;">
                        <button type="button" class="eye-btn" onclick="togglePassword('se_pw2', this, event)" data-toggle-password="se_pw2" aria-controls="se_pw2" aria-label="Show password confirmation" title="Show password confirmation" aria-pressed="false"><i class="bi bi-eye-slash"></i></button>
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
