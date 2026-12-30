@extends('layouts.app')
@section('page-title', 'Students PDF Preview')

@section('content')
<x-back-link :href="route('teacher.students', request()->query())" label="Back to Students" variant="teacher-ghost" style="margin-bottom:20px;" />

<div class="tch-card">
    <div class="tch-card-head">
        <div class="tch-card-title">
            <div class="tch-card-icon" style="background:#eff6ff;color:#2563eb;"><i class="bi bi-file-earmark-pdf-fill" aria-hidden="true"></i></div>
            PDF Preview: My Students List
        </div>
        <div style="display:flex;gap:8px;">
            <a href="{{ route('teacher.students.pdf', request()->query()) }}" class="tch-btn tch-btn-primary" style="text-decoration:none;display:inline-flex;align-items:center;gap:6px;">
                <i class="bi bi-download"></i> Download PDF
            </a>
        </div>
    </div>

    @include('teacher.students._report')
</div>
@endsection
