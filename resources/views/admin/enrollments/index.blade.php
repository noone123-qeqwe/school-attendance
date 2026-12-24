@extends('layouts.app')

@section('title', 'Manage Roster - ' . $subject->code)

@section('content')
@php
    $canMutate = auth()->user()->canMutateAsAdmin();
@endphp
<div class="saas-container">
    <x-back-link :href="route('admin.subjects')" label="Back to Subjects" variant="entity" />
    <div class="admin-page-heading">
        <div>
            <h1 class="saas-heading saas-heading-lg" style="margin-bottom:4px;">Class list: {{ $subject->code }}</h1>
            <p class="saas-text-muted" style="margin:0;">{{ $subject->name }} · Year {{ $subject->year_level }} · {{ [1 => '1st Semester', 2 => '2nd Semester', 3 => 'Summer Term'][(int) $subject->semester] ?? 'No semester' }}</p>
        </div>
    </div>

    @if($canMutate)
    <div class="saas-card" style="margin-bottom:24px;">
        <form action="{{ route('admin.enrollments.store', $subject) }}" method="POST" class="mis-add">
            @csrf
            <div>
                <label class="saas-label" for="rosterStudent">Add a student</label>
                <select id="rosterStudent" name="student_id" class="saas-input" required>
                    <option value="">Choose a student</option>
                    @foreach($availableStudents as $student)
                        <option value="{{ $student->id }}">{{ $student->name }} ({{ $student->student_number ?? 'No ID' }})</option>
                    @endforeach
                </select>
            </div>
            <button type="submit" class="saas-btn saas-btn-primary"><i class="bi bi-plus-lg" aria-hidden="true"></i> Add to class</button>
        </form>
    </div>
    @endif

    <section class="saas-card" aria-labelledby="rosterTitle">
        <div class="saas-card-header mis-head"><h2 id="rosterTitle">Enrolled students</h2><span class="ac-count">{{ $subject->enrolledStudents->count() }}</span></div>
        <div class="saas-table-container" style="border:none; border-radius:0;">
            <table class="saas-table ac-table">
                <thead><tr><th>Student</th><th>Student number</th><th>Course</th>@if($canMutate)<th class="ac-last" style="text-align:right;">Actions</th>@endif</tr></thead>
                <tbody>
                    @forelse($subject->enrolledStudents as $student)
                    <tr>
                        <td class="ac-lead"><div class="ac-title">{{ $student->name }}</div></td>
                        <td data-label="Student number">{{ $student->student_number ?? '—' }}</td>
                        <td data-label="Course">{{ $student->course ?? '—' }}</td>
                        @if($canMutate)
                        <td class="ac-last">
                            <div class="ac-actions">
                                <form action="{{ route('admin.enrollments.destroy', [$subject, $student]) }}" method="POST" data-af-confirm="Remove {{ $student->name }} from this class? Attendance already recorded stays." data-af-confirm-title="Remove student" data-af-confirm-label="Remove" data-af-confirm-tone="danger">
                                    @csrf @method('DELETE')
                                    <button type="submit" class="ac-act is-danger" title="Remove"><i class="bi bi-person-dash" aria-hidden="true"></i> Remove</button>
                                </form>
                            </div>
                        </td>
                        @endif
                    </tr>
                    @empty
                    <tr><td colspan="{{ $canMutate ? 4 : 3 }}"><div class="ac-empty"><strong>No students in this class yet</strong></div></td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>
</div>
@endsection
