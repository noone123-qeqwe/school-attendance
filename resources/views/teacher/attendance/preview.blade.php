@extends('layouts.app')
@section('page-title', 'Attendance PDF Preview')

@section('content')
@php
    $backHref = !empty($scopedSubject)
        ? route('teacher.classroom.show', array_merge(['subjectCode' => $scopedSubject->code, 'tab' => 'records'], request()->only(['date', 'date_from', 'date_to', 'status', 'student_id', 'student_name', 'session_id'])))
        : route('teacher.classroom.index', ['task' => 'records']);
    $backLabel = !empty($scopedSubject) ? 'Back to ' . $scopedSubject->code . ' Records' : 'Back to Class Records';
@endphp
<x-back-link :href="$backHref" :label="$backLabel" variant="teacher-ghost" style="margin-bottom:20px;" />

<div class="tch-card">
    <div class="tch-card-head">
        <div class="tch-card-title">
            <div class="tch-card-icon" style="background:#eff6ff;color:#2563eb;"><i class="bi bi-file-earmark-pdf-fill" aria-hidden="true"></i></div>
            PDF Preview: Attendance Records
        </div>
        <div style="display:flex;gap:8px;">
            <a href="{{ route('teacher.attendance.pdf', request()->query()) }}" class="tch-btn tch-btn-primary" style="text-decoration:none;display:inline-flex;align-items:center;gap:6px;" download>
                <i class="bi bi-download" aria-hidden="true"></i> Download PDF
            </a>
        </div>
    </div>

    @include('partials.attendance-pdf-page', ['records' => $attendanceRecords, 'title' => 'Teacher Attendance Report', 'classWord' => 'Class', 'about' => 'Teacher: ' . $teacher->name])
</div>
@endsection
