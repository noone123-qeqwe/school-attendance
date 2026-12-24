@extends('layouts.app')

@section('title', 'Student List - ' . $subject->code)

@section('content')
@php
    $canMutate = auth()->user()->canMutateAsAdmin();
    $waiting = $misList['students'] ?? [];
@endphp
<div class="saas-container">
    <x-back-link :href="route('admin.subjects')" label="Back to Subjects" variant="entity" />
    <div class="admin-page-heading">
        <div>
            <h1 class="saas-heading saas-heading-lg" style="margin-bottom:4px;">Class list: {{ $subject->code }}</h1>
            <p class="saas-text-muted" style="margin:0;">{{ $subject->name }} · Year {{ $subject->year_level }} · {{ [1 => '1st Semester', 2 => '2nd Semester', 3 => 'Summer Term'][(int) $subject->semester] ?? 'No semester' }}</p>
        </div>
    </div>

    @if($misList)
    <div class="mis-note" style="margin-bottom:24px;">
        <strong><i class="bi bi-magic" aria-hidden="true"></i> Students join by themselves</strong>
        <p>This class follows its MIS list. A student on the list joins as soon as the account is approved. <a class="mis-link" style="margin-left:0;" href="{{ route('admin.mis-imports.show', $misList['batch']) }}">Open import #{{ $misList['batch']->id }}</a></p>
    </div>
    @elseif(!$subject->isFromMis())
    <div class="mis-note" style="margin-bottom:24px;">
        <strong><i class="bi bi-magic" aria-hidden="true"></i> Students join by themselves</strong>
        <p>Every approved student with the same year level, semester{{ $subject->course ? ', course' : '' }}{{ $subject->section ? ', section' : '' }} belongs to this class: {{ $byProfile }} now. Add a student below only when the profile is different.</p>
    </div>
    @endif

    @if($canMutate)
    <details class="saas-card mis-hand" style="margin-bottom:24px;">
        <summary>Add a student by hand</summary>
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
    </details>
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
                    <tr><td colspan="{{ $canMutate ? 4 : 3 }}"><div class="ac-empty"><strong>No students {{ $byProfile ? 'were added by hand' : 'in this class yet' }}</strong></div></td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>

    @if($waiting)
    <section class="saas-card" style="margin-top:24px;" aria-labelledby="waitingTitle">
        <div class="saas-card-header mis-head"><div><h2 id="waitingTitle">On the MIS list, not in the class yet</h2></div><span class="ac-count">{{ count($waiting) }}</span></div>
        <div class="saas-table-container" style="border:none; border-radius:0;">
            <table class="saas-table ac-table">
                <thead><tr><th>Student in the file</th><th>Student number</th><th>Why</th></tr></thead>
                <tbody>
                    @foreach($waiting as $match)
                    @php($noAccount = $match['state'] === 'unresolved' && !$match['candidates'] && \App\Rules\ValidStudentId::isValid($match['row']->display('student_number')))
                    <tr>
                        <td class="ac-lead"><div class="ac-title">{{ $match['row']->display('student_name') ?: 'No name' }}</div></td>
                        <td data-label="Student number">{{ $match['row']->display('student_number') ?: 'No number' }}</td>
                        <td data-label="Why">{{ $match['user'] ? 'Joins in a few minutes.' : ($noAccount ? 'No account yet.' : $match['message']) }}</td>
                    </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </section>
    @endif
</div>
@endsection
