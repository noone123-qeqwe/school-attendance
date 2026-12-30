@extends('layouts.app')
@section('page-title', 'Attendance PDF Preview')

@section('content')
<x-back-link :href="route('admin.attendance', request()->query())" label="Back to Attendance Logs" variant="admin" style="margin-bottom:20px;" />

<div class="adm-card">
    <div class="adm-card-head" style="display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:10px;">
        <div class="adm-card-title">
            <div class="adm-card-icon" style="background:#eff6ff;color:#2563eb;"><i class="bi bi-file-earmark-pdf-fill" aria-hidden="true"></i></div>
            PDF Preview: Attendance Logs
        </div>
        <div style="display:flex;gap:8px;">
            <a href="{{ route('admin.attendance.pdf', request()->query()) }}" class="af-btn af-btn-primary">
                <i class="bi bi-download" aria-hidden="true"></i> Download PDF
            </a>
        </div>
    </div>

    @include('partials.attendance-pdf-page', ['records' => $logs, 'title' => 'Student Attendance Logs', 'classWord' => 'Subject'])
</div>
@endsection
