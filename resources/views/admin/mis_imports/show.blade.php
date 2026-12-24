@extends('layouts.app')

@section('title', 'MIS import #' . $batch->id)

@section('content')
@php
    $canEdit = auth()->user()->canMutateAsAdmin();
    $canMap = $canEdit && !$batch->status->isBusy() && $batch->status->canBecome(\App\Enums\MisImportStatus::NeedsReview);
    $canDiscard = $canEdit && $batch->status->canBecome(\App\Enums\MisImportStatus::Rejected);
    $canRetry = $canEdit && $batch->status === \App\Enums\MisImportStatus::Failed;
    $columns = ['student_number' => 'Student number', 'student_name' => 'Name', 'year_level' => 'Year', 'class_number' => 'Class no.', 'course' => 'Course'];
@endphp
<div class="admin-page-heading">
    <div>
        <h1 class="saas-heading saas-heading-lg" style="margin-bottom:4px; overflow-wrap:anywhere;">{{ $batch->document->original_name }}</h1>
        <p class="saas-text-muted" style="margin:0;">
            <span class="saas-badge saas-badge-{{ $batch->status->badge() }}">{{ $batch->status->label() }}</span>
            Import #{{ $batch->id }}, uploaded {{ $batch->created_at->format('M j, Y g:i A') }} by {{ $batch->document->uploader->name ?? 'a deleted account' }}
        </p>
    </div>
    <div class="admin-page-actions" style="display:flex; flex-wrap:wrap; gap:8px;">
        <a class="saas-btn saas-btn-secondary" href="{{ route('admin.mis-imports.index') }}"><i class="bi bi-arrow-left" aria-hidden="true"></i> All imports</a>
        @if($canEdit)<a class="saas-btn saas-btn-secondary" href="{{ route('admin.mis-imports.original', $batch) }}"><i class="bi bi-download" aria-hidden="true"></i> Original</a>@endif
        @if($canMap)<a class="saas-btn {{ $batch->status === \App\Enums\MisImportStatus::NeedsMapping ? 'saas-btn-primary' : 'saas-btn-secondary' }}" href="{{ route('admin.mis-imports.mapping', $batch) }}"><i class="bi bi-signpost-split" aria-hidden="true"></i> Choose labels</a>@endif
        @if($canRetry)<form method="POST" action="{{ route('admin.mis-imports.retry', $batch) }}" style="margin:0;">@csrf<button type="submit" class="saas-btn saas-btn-primary">Try again</button></form>@endif
        @if($canDiscard)
        <form method="POST" action="{{ route('admin.mis-imports.discard', $batch) }}" style="margin:0;" data-af-confirm="The file and what was read stay in the history, but the import can no longer be used." data-af-confirm-title="Discard import" data-af-confirm-label="Discard" data-af-confirm-tone="danger">
            @csrf<button type="submit" class="saas-btn saas-btn-secondary" style="color:var(--saas-danger);">Discard</button>
        </form>
        @endif
    </div>
</div>

@if($batch->status->isBusy())
<div class="saas-card"><div class="saas-card-body" role="status" style="padding:20px;">The file is being read. This page updates by itself.</div></div>
<script>setTimeout(() => location.reload(), 4000);</script>
@elseif($batch->error)
<div class="saas-card"><div class="saas-card-body" role="alert" style="padding:20px;">{{ $batch->error }}</div></div>
@elseif($batch->status === \App\Enums\MisImportStatus::NeedsMapping)
<div class="saas-card"><div class="saas-card-body" style="padding:20px;">This file does not use the labels we know. @if($canMap)Use <strong>Choose labels</strong> to show which label is which. You only need to do this once for each layout.@else An administrator needs to show which label is which.@endif</div></div>
@endif

@if($batch->issues)
<div class="saas-card" style="margin-bottom:24px;"><div class="saas-card-body" style="padding:20px;">@include('admin.mis_imports._issues', ['issues' => $batch->issues])</div></div>
@endif

@if($classes->isNotEmpty())
<p class="saas-text-muted">
    {{ $batch->student_count }} students read, {{ $batch->issue_count }} {{ $batch->issue_count === 1 ? "thing" : "things" }} to check.
    @if($onlyIssues)<a style="text-decoration:underline;" href="{{ route('admin.mis-imports.show', $batch) }}">Show all students</a>
    @elseif($batch->issue_count)<a style="text-decoration:underline;" href="{{ route('admin.mis-imports.show', [$batch, 'show' => 'issues']) }}">Show only students to check</a>@endif
    @if($batch->mappingProfile) Read with the format "{{ $batch->mappingProfile->name }}", version {{ $batch->mappingProfile->version }}.@endif
</p>
@endif

@foreach($classes as $class)
<section class="saas-card" style="margin-bottom:24px;" aria-labelledby="misClass{{ $class->id }}">
    <div class="saas-card-header"><h2 class="saas-heading" id="misClass{{ $class->id }}" style="font-size:1.1rem; margin:0;">{{ $class->display('subject_code') ?: 'No subject code' }}, section {{ $class->display('section') ?: 'missing' }}</h2></div>
    <div class="saas-card-body" style="padding:20px;">
        <dl style="display:grid; grid-template-columns:repeat(auto-fit, minmax(180px, 1fr)); gap:16px; margin:0;">
            @foreach($class->classFields() as $name)
            @php($field = $class->fields[$name])
            @php(preg_match('/^(\D+)(\d*)$/', $name, $part))
            <div>
                <dt class="saas-text-muted" style="font-size:0.8rem; font-weight:500;">{{ $name === 'term' ? 'Term' : (\App\Services\MisImport\MasterListReader::FIELD_NAMES[$part[1]] ?? $name) }}{{ (int) $part[2] > 1 ? ' ' . $part[2] : '' }}</dt>
                <dd style="margin:2px 0 0; overflow-wrap:anywhere;">{{ $class->display($name) !== '' ? $class->display($name) : 'Missing or unclear' }}
                    @if($field['cell'])<div class="saas-text-muted" style="font-size:0.75rem;">{{ $field['cell'] }}: {{ $field['raw'] }}</div>@endif
                </dd>
            </div>
            @endforeach
        </dl>
        @if($class->issues)<div style="margin-top:16px;">@include('admin.mis_imports._issues', ['issues' => $class->issues])</div>@endif
    </div>
    <div class="saas-table-container" style="border:none; border-radius:0;">
        <table class="saas-table">
            <thead><tr><th>Row</th>@foreach($columns as $label)<th>{{ $label }}</th>@endforeach<th>To check</th></tr></thead>
            <tbody>
                @forelse($students->get($class->group_no, collect()) as $student)
                <tr>
                    <td class="saas-text-muted">{{ $student->row_no }}</td>
                    @foreach($columns as $name => $label)<td>{{ $student->display($name) }}</td>@endforeach
                    <td>@if($student->issues)@include('admin.mis_imports._issues', ['issues' => $student->issues])@else<span class="saas-text-muted">Nothing</span>@endif</td>
                </tr>
                @empty
                <tr><td colspan="7" class="saas-text-muted" style="text-align:center; padding:24px;">{{ $onlyIssues ? 'No students to check.' : 'No students were read.' }}</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</section>
@endforeach
@endsection
