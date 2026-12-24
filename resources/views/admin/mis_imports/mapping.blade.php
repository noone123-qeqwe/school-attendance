@extends('layouts.app')

@section('title', 'Choose labels')

@section('content')
<div class="admin-page-heading">
    <div>
        <h1 class="saas-heading saas-heading-lg" style="margin-bottom:4px;">Choose labels</h1>
        <p class="saas-text-muted" style="margin:0; overflow-wrap:anywhere;">For {{ $batch->document->original_name }}. Pick the text in the file that marks each value. New files with the same labels are then read the same way.@if($batch->status === \App\Enums\MisImportStatus::NeedsReview) The file is read again, so choices you already saved for this import are cleared.@endif</p>
    </div>
    <div class="admin-page-actions"><a class="saas-btn saas-btn-secondary" href="{{ route('admin.mis-imports.original', $batch) }}"><i class="bi bi-download" aria-hidden="true"></i> Original</a></div>
</div>

<form data-guard-unsaved class="saas-card" method="POST" action="{{ route('admin.mis-imports.map', $batch) }}">
    @csrf
    <div class="saas-card-body" style="padding:20px;">
        @if($errors->any())
        <div role="alert" style="margin-bottom:16px;">
            <strong style="color:var(--saas-danger);"><i class="bi bi-exclamation-triangle" aria-hidden="true"></i> Not saved</strong>
            <ul style="margin:6px 0 0; padding-left:20px;">@foreach($errors->all() as $message)<li>{{ $message }}</li>@endforeach</ul>
        </div>
        @endif
        <div style="display:grid; grid-template-columns:repeat(auto-fit, minmax(240px, 1fr)); gap:16px;">
            @foreach($fields as $field => $name)
            <div class="saas-form-group" style="margin:0;">
                <label class="saas-label" for="label_{{ $field }}">{{ $name }}{{ in_array($field, $required, true) ? ' (required)' : '' }}</label>
                <select class="saas-input saas-select" id="label_{{ $field }}" name="labels[{{ $field }}]" @required(in_array($field, $required, true))>
                    <option value="">{{ in_array($field, $required, true) ? 'Choose a label' : 'Not in this file' }}</option>
                    @foreach($batch->labels ?? [] as $label)
                    @php($key = \App\Services\MisImport\MisValues::key($label))
                    <option value="{{ $label }}" @selected(old("labels.$field") !== null ? old("labels.$field") === $label : in_array($rules[$field] ?? null, [$key, preg_replace('/1$/', '', $key)], true))>{{ $label }}</option>
                    @endforeach
                </select>
            </div>
            @endforeach
        </div>
        <div class="saas-form-group" style="margin:24px 0 0; max-width:420px;">
            <label class="saas-label" for="misFormatName">Name of this format</label>
            <input class="saas-input" id="misFormatName" name="name" maxlength="100" required value="{{ old('name', $batch->mappingProfile->name ?? '') }}" placeholder="Example: MIS class list 2027">
            <p class="saas-text-muted" style="font-size:0.8rem; margin:6px 0 0;">Using an existing name saves a new version of it.</p>
        </div>
        <div style="display:flex; gap:8px; margin-top:24px;">
            <button type="submit" class="saas-btn saas-btn-primary">Save and read file</button>
            <a class="saas-btn saas-btn-secondary" href="{{ route('admin.mis-imports.show', $batch) }}">Cancel</a>
        </div>
    </div>
</form>
@endsection
