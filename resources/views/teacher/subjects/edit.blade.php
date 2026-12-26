@extends('layouts.app')
@section('page-title', 'Edit Subject')

@section('content')
<div class="mb-3">
    <x-back-link :href="route('teacher.classroom.index')" variant="teacher-ghost" data-back-previous />
</div>

<div class="tf-card" style="max-width:720px;">
    <div class="tf-card-head">
        <div>
            <h1 class="tf-card-title">Edit &mdash; {{ $subject->code }}</h1>
            <p class="tf-card-sub">Update subject details, section, and meeting schedule.</p>
        </div>
    </div>
    <div class="tf-card-body">
        @if($errors->any())
            <div class="portal-banner is-error mb-3" role="alert">
                <ul style="margin:0;padding-left:16px;">
                    @foreach($errors->all() as $error)
                        <li>{{ $error }}</li>
                    @endforeach
                </ul>
            </div>
        @endif

        <form data-guard-unsaved action="{{ route('teacher.subjects.update', $subject->id) }}" method="POST">
            @csrf @method('PUT')
            @php
                $schedules = $subject->schedules;
                $firstSched = $schedules->first();
                $dayCodeMap = ['Monday' => 'M', 'Tuesday' => 'T', 'Wednesday' => 'W', 'Thursday' => 'TH', 'Friday' => 'F', 'Saturday' => 'S', 'Sunday' => 'U'];
                $existingDays = $schedules->map(fn ($s) => $dayCodeMap[$s->day] ?? '')->filter()->implode('');
                $existingStart = $firstSched ? \Carbon\Carbon::parse($firstSched->start_time)->format('H:i') : '';
                $existingEnd = $firstSched ? \Carbon\Carbon::parse($firstSched->end_time)->format('H:i') : '';
            @endphp
            <div class="row g-3">
                <div class="col-md-4">
                    <label class="tf-label" for="editSubjCode">Subject Code</label>
                    <input type="text" id="editSubjCode" name="code" class="tf-input" value="{{ old('code', $subject->code) }}" required>
                </div>
                <div class="col-md-8">
                    <label class="tf-label" for="editSubjName">Subject Name</label>
                    <input type="text" id="editSubjName" name="name" class="tf-input" value="{{ old('name', $subject->name) }}" required>
                </div>
                <div class="col-md-4">
                    <label class="tf-label" for="editSubjYear">Year Level</label>
                    <select id="editSubjYear" name="year_level" class="tf-select" required>
                        @foreach([1,2,3,4] as $y)
                            <option value="{{ $y }}" {{ old('year_level', $subject->year_level) == $y ? 'selected' : '' }}>Year {{ $y }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-md-4">
                    <label class="tf-label" for="editSubjSem">Semester</label>
                    <select id="editSubjSem" name="semester" class="tf-select" required>
                        <option value="1" {{ old('semester', $subject->semester) == '1' ? 'selected' : '' }}>1st Semester</option>
                        <option value="2" {{ old('semester', $subject->semester) == '2' ? 'selected' : '' }}>2nd Semester</option>
                        <option value="3" {{ old('semester', $subject->semester) == '3' ? 'selected' : '' }}>Summer</option>
                    </select>
                </div>
                <div class="col-md-4">
                    <label class="tf-label" for="editSubjUnits">Units</label>
                    <input type="number" id="editSubjUnits" name="units" class="tf-input" value="{{ old('units', $subject->units) }}" min="1" max="6">
                </div>
                <div class="col-md-4">
                    <label class="tf-label" for="editSubjDays">Days (MWF, TTH)</label>
                    <input type="text" id="editSubjDays" name="days" class="tf-input" @disabled($hasClassSchedules) value="{{ old('days', $existingDays) }}" placeholder="e.g. MWF">
                </div>
                <div class="col-md-4">
                    <label class="tf-label" for="editSubjStart">Start Time</label>
                    <input type="time" id="editSubjStart" name="start_time" class="tf-input" @disabled($hasClassSchedules) value="{{ old('start_time', $existingStart) }}">
                </div>
                <div class="col-md-4">
                    <label class="tf-label" for="editSubjEnd">End Time</label>
                    <input type="time" id="editSubjEnd" name="end_time" class="tf-input" @disabled($hasClassSchedules) value="{{ old('end_time', $existingEnd) }}">
                </div>
                <div class="col-md-6">
                    <label class="tf-label" for="editSubjSection">Section</label>
                    <input type="text" id="editSubjSection" name="section" class="tf-input" value="{{ old('section', $subject->section) }}">
                </div>
                @if($hasClassSchedules)
                    <div class="col-12" style="color:var(--tf-text-secondary);font-size:0.78125rem;">
                        The subject code, cohort, and meeting times are fixed while class schedules exist. Ask an administrator to update those schedules before changing these details.
                    </div>
                @endif
                <div class="col-12 pt-2 d-flex gap-2">
                    <button type="submit" class="tf-btn tf-btn-primary">Save Changes</button>
                    <a href="{{ route('teacher.classroom.index') }}" class="tf-btn tf-btn-ghost" data-back-previous>Cancel</a>
                </div>
            </div>
        </form>
    </div>
</div>
@endsection
