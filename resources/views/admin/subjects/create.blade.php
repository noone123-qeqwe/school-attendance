@extends('layouts.app')
@section('page-title', 'Add Subject')

@section('content')
<x-back-link :href="route('admin.subjects')" label="Back to Subjects" variant="admin" style="margin-bottom:20px;" />

<div class="adm-card" style="max-width:680px;">
    <h1 data-same-title>Add Subject</h1>
    <div style="padding:24px;">
        @if($errors->any())
        <div class="af-flash-banner is-error" role="alert" style="margin-bottom:16px;">{{ $errors->first() }}</div>
        @endif
        <form data-guard-unsaved action="{{ route('admin.subjects.store') }}" method="POST">
            @csrf
            <div class="row g-3">
                <div class="col-md-4">
                    <label class="adm-form-label">Subject Code</label>
                    <input type="text" name="code" class="adm-input" value="{{ old('code') }}" required style="width:100%;" placeholder="e.g. CC101">
                </div>
                <div class="col-md-8">
                    <label class="adm-form-label">Subject Name</label>
                    <input type="text" name="name" class="adm-input" value="{{ old('name') }}" required style="width:100%;">
                </div>
                <div class="col-md-4">
                    <label class="adm-form-label">Year Level</label>
                    <select name="year_level" class="adm-input" required style="width:100%;">
                        <option value="">Select</option>
                        @foreach([1,2,3,4,5] as $y)<option value="{{ $y }}" {{ old('year_level')==$y?'selected':'' }}>Year {{ $y }}</option>@endforeach
                    </select>
                </div>
                <div class="col-md-4">
                    <label class="adm-form-label">Semester</label>
                    @php($semester = old('semester', \App\Models\AcademicYear::current()?->semester))
                    <select name="semester" class="adm-input" required style="width:100%;">
                        <option value="">Select</option>
                        <option value="1" {{ $semester=='1'?'selected':'' }}>1st Semester</option>
                        <option value="2" {{ $semester=='2'?'selected':'' }}>2nd Semester</option>
                        <option value="3" {{ $semester=='3'?'selected':'' }}>Summer</option>
                    </select>
                </div>
                <div class="col-md-4">
                    <label class="adm-form-label">Course</label>
                    <select name="course" class="adm-input" required style="width:100%;">
                        <option value="">Select Course</option>
                        @foreach(($courses ?? collect(['BSCS','BSIT','BSIS'])) as $c)
                        <option value="{{ $c }}" {{ old('course')==$c?'selected':'' }}>{{ $c }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-12"><x-more label="Class time, teacher and section (optional)" :open="$errors->any()"><div class="row g-3">
                <div class="col-12">
                    <x-day-picker id="days-field" label-class="adm-form-label" :value="old('days')" />
                </div>
                <div class="col-md-4">
                    <label class="adm-form-label">Units</label>
                    <input type="number" name="units" class="adm-input" value="{{ old('units') }}" min="1" max="6" style="width:100%;">
                </div>
                <div class="col-md-4">
                    <label class="adm-form-label">Start Time</label>
                    <input type="time" name="start_time" class="adm-input" value="{{ old('start_time') }}" style="width:100%;">
                </div>
                <div class="col-md-4">
                    <label class="adm-form-label">End Time</label>
                    <input type="time" name="end_time" class="adm-input" value="{{ old('end_time') }}" style="width:100%;">
                </div>
                <div class="col-md-6">
                    <label class="adm-form-label">Instructor</label>
                    <select name="instructor_id" class="adm-input" style="width:100%;">
                        <option value="">Select Instructor</option>
                        @foreach($teachers as $teacher)
                            <option value="{{ $teacher->id }}" {{ old('instructor_id') == $teacher->id ? 'selected' : '' }}>
                                {{ $teacher->name }}
                            </option>
                        @endforeach
                    </select>
                </div>
                <div class="col-md-6">
                    <label class="adm-form-label">Section</label>
                    <input type="text" name="section" class="adm-input" value="{{ old('section') }}" style="width:100%;" placeholder="e.g. A, B, 1001, CS-1A">
                </div>
                </div></x-more></div>
                <div class="col-12" style="margin-top:8px;">
                    <button type="submit" class="af-btn af-btn-primary"><i class="bi bi-check2 me-2"></i>Add Subject</button>
                    <a href="{{ route('admin.subjects') }}" class="af-btn af-btn-ghost" data-cancel>Cancel</a>
                </div>
            </div>
        </form>
    </div>
</div>

@endsection
