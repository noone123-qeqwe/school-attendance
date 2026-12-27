@extends('layouts.app')
@section('page-title', 'Add Subject')

@section('content')
<div class="mb-3">
    <x-back-link :href="route('teacher.classroom.index')" label="Back to Classes" variant="teacher" />
</div>

<div class="tf-card" style="max-width:720px;">
    <div class="tf-card-head">
        <div>
            <h1 data-same-title>Add Subject</h1>
            <p class="tf-card-sub">Create a class assignment and meeting schedule for QR attendance.</p>
        </div>
    </div>
    <div class="tf-card-body">
        @if($errors->any())
            <div class="portal-banner is-error mb-3" role="alert">{{ $errors->first() }}</div>
        @endif
        <form data-guard-unsaved action="{{ route('teacher.subjects.store') }}" method="POST">
            @csrf
            <div class="row g-3">
                <div class="col-md-4">
                    <label class="tf-label" for="subjCode">Subject Code</label>
                    <input type="text" id="subjCode" name="code" class="tf-input" value="{{ old('code') }}" required placeholder="e.g. CS411">
                </div>
                <div class="col-md-8">
                    <label class="tf-label" for="subjName">Subject Name</label>
                    <input type="text" id="subjName" name="name" class="tf-input" value="{{ old('name') }}" required placeholder="e.g. Applied Artificial Intelligence">
                </div>
                <div class="col-md-4">
                    <label class="tf-label" for="subjYear">Year Level</label>
                    <select id="subjYear" name="year_level" class="tf-select" required>
                        <option value="">Select</option>
                        @foreach([1,2,3,4] as $y)
                            <option value="{{ $y }}" {{ old('year_level') == $y ? 'selected' : '' }}>Year {{ $y }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-md-4">
                    <label class="tf-label" for="subjSem">Semester</label>
                    @php($semester = old('semester', \App\Models\AcademicYear::current()?->semester))
                    <select id="subjSem" name="semester" class="tf-select" required>
                        <option value="">Select</option>
                        <option value="1" {{ $semester == '1' ? 'selected' : '' }}>1st Semester</option>
                        <option value="2" {{ $semester == '2' ? 'selected' : '' }}>2nd Semester</option>
                        <option value="3" {{ $semester == '3' ? 'selected' : '' }}>Summer</option>
                    </select>
                </div>
                <div class="col-12"><x-more label="Class time, units and section (optional)" :open="$errors->any()"><div class="row g-3">
                <div class="col-12">
                    <x-day-picker id="subjDays" label-class="tf-label" :value="old('days')" />
                </div>
                <div class="col-md-4">
                    <label class="tf-label" for="subjUnits">Units</label>
                    <input type="number" id="subjUnits" name="units" class="tf-input" value="{{ old('units') }}" min="1" max="6">
                </div>
                <div class="col-md-4">
                    <label class="tf-label" for="subjStart">Start Time</label>
                    <input type="time" id="subjStart" name="start_time" class="tf-input" value="{{ old('start_time') }}">
                </div>
                <div class="col-md-4">
                    <label class="tf-label" for="subjEnd">End Time</label>
                    <input type="time" id="subjEnd" name="end_time" class="tf-input" value="{{ old('end_time') }}">
                </div>
                <div class="col-md-6">
                    <label class="tf-label" for="subjSection">Section</label>
                    <input type="text" id="subjSection" name="section" class="tf-input" value="{{ old('section') }}" placeholder="e.g. BSCS 4-2">
                </div>
                </div></x-more></div>
                <div class="col-12 pt-2 d-flex gap-2">
                    <button type="submit" class="tf-btn tf-btn-primary">Add Subject</button>
                    <a href="{{ route('teacher.classroom.index') }}" class="tf-btn tf-btn-ghost">Cancel</a>
                </div>
            </div>
        </form>
    </div>
</div>
@endsection
