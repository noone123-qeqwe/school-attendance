@extends('layouts.app')

@section('title', 'MIS import #' . $batch->id)

@section('content')
@php
    $canEdit = auth()->user()->canMutateAsAdmin();
    $canMap = $canEdit && !$batch->status->isBusy() && $batch->status->canBecome(\App\Enums\MisImportStatus::NeedsReview);
    $canDiscard = $canEdit && $batch->status->canBecome(\App\Enums\MisImportStatus::Rejected);
    $canRetry = $canEdit && ($batch->status === \App\Enums\MisImportStatus::Failed || $batch->isStuck());
    $canChoose = $canEdit && $plan !== null;
    $isDone = $canEdit && in_array($batch->status, [\App\Enums\MisImportStatus::Applied, \App\Enums\MisImportStatus::RolledBack], true);
    $columns = ['student_number' => 'Student number', 'student_name' => 'Name', 'year_level' => 'Year', 'class_number' => 'Class no.', 'course' => 'Course'];
    // What the last question before applying says.
    $summary = implode(' ', array_map(fn (array $class): string => $class['code'] . ': '
            . ['new' => 'new class', 'update' => 'existing class', 'restore' => 'deleted class brought back', 'link' => 'class entered by hand follows MIS'][$class['action']]
            . ', ' . count($class['enroll']) . (count($class['enroll']) === 1 ? ' student' : ' students') . ' added'
            . ($class['remove'] ? ', ' . count($class['remove']) . ' removed' : '') . '.', $plan['classes'] ?? []));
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
        @if($canEdit && $next)<a class="saas-btn {{ $canChoose ? 'saas-btn-secondary' : 'saas-btn-primary' }}" href="{{ route('admin.mis-imports.show', $next) }}" title="{{ $next->document->original_name }}">Next file <i class="bi bi-arrow-right" aria-hidden="true"></i></a>@endif
        @if($canEdit)<a class="saas-btn saas-btn-secondary" href="{{ route('admin.mis-imports.original', $batch) }}"><i class="bi bi-download" aria-hidden="true"></i> Original</a>@endif
        @if($canMap)<a class="saas-btn {{ $batch->status === \App\Enums\MisImportStatus::NeedsMapping ? 'saas-btn-primary' : 'saas-btn-secondary' }}" href="{{ route('admin.mis-imports.mapping', $batch) }}"><i class="bi bi-signpost-split" aria-hidden="true"></i> Choose labels</a>@endif
        @if($canRetry)<form method="POST" action="{{ route('admin.mis-imports.retry', $batch) }}" style="margin:0;">@csrf<button type="submit" class="saas-btn saas-btn-primary">{{ $batch->isStuck() ? 'Read it now' : 'Try again' }}</button></form>@endif
        @if($isDone)<form method="POST" action="{{ route('admin.mis-imports.again', $batch) }}" style="margin:0;">@csrf<button type="submit" class="saas-btn saas-btn-secondary">Import again</button></form>@endif
        @if($isDone && $batch->status === \App\Enums\MisImportStatus::Applied)
        <form method="POST" action="{{ route('admin.mis-imports.undo', $batch) }}" style="margin:0;" data-af-confirm="Classes, schedules and class lists go back to how they were. Later changes by others and all attendance stay." data-af-confirm-title="Undo import" data-af-confirm-label="Undo import" data-af-confirm-tone="danger">
            @csrf<button type="submit" class="saas-btn saas-btn-secondary" style="color:var(--saas-danger);">Undo import</button>
        </form>
        @endif
        @if($canEdit && $batch->canBeDeleted())
        <form method="POST" action="{{ route('admin.mis-imports.delete', $batch) }}" style="margin:0;" data-af-confirm="Import #{{ $batch->id }}, what was read from it and its saved file are removed. No class changes. This cannot be undone." data-af-confirm-title="Delete import" data-af-confirm-label="Delete">
            @csrf<button type="submit" class="saas-btn saas-btn-secondary" style="color:var(--saas-danger);">Delete</button>
        </form>
        @endif
        @if($canDiscard)
        <form method="POST" action="{{ route('admin.mis-imports.discard', $batch) }}" style="margin:0;" data-af-confirm="The file and what was read stay in the history, but the import can no longer be used." data-af-confirm-title="Discard import" data-af-confirm-label="Discard" data-af-confirm-tone="danger">
            @csrf<button type="submit" class="saas-btn saas-btn-secondary" style="color:var(--saas-danger);">Discard, keep file</button>
        </form>
        @endif
    </div>
</div>

@if($batch->status->isBusy())
<div class="saas-card"><div class="saas-card-body" role="status" style="padding:20px;">@if($batch->isStuck())Reading takes longer than usual.@if($canRetry) Select <strong>Read it now</strong>.@endif @else The file is being read. This page updates by itself.@endif</div></div>
<script nonce="{{ csp_nonce() }}">
    // Never in the middle of a request or a question to the admin.
    let sent = false;
    document.addEventListener('submit', () => { sent = true; });
    setInterval(() => { if (!sent && !document.querySelector('dialog[open], .af-modal-backdrop.open')) location.reload(); }, {{ $batch->isStuck() ? 15000 : 4000 }});
</script>
@elseif($batch->error)
<div class="saas-card"><div class="saas-card-body" role="alert" style="padding:20px;">{{ $batch->error }}</div></div>
@elseif($batch->status === \App\Enums\MisImportStatus::NeedsMapping)
<div class="saas-card"><div class="saas-card-body" style="padding:20px;">This file does not use the labels we know. @if($canMap)Use <strong>Choose labels</strong> to show which label is which. You only need to do this once for each layout.@else An administrator needs to show which label is which.@endif</div></div>
@endif

@if($batch->issues)
<div class="saas-card" style="margin-bottom:24px;"><div class="saas-card-body" style="padding:20px;">@include('admin.mis_imports._issues', ['issues' => $batch->issues])</div></div>
@endif

@if($errors->any())
<div class="saas-card" role="alert" style="margin-bottom:24px;"><div class="saas-card-body" style="padding:20px;">
    <strong style="color:var(--saas-danger);"><i class="bi bi-exclamation-triangle" aria-hidden="true"></i> Nothing was saved</strong>
    <ul style="margin:6px 0 0; padding-left:20px;">@foreach($errors->all() as $message)<li style="overflow-wrap:anywhere;">{{ $message }}</li>@endforeach</ul>
</div></div>
@endif
@if($batch->applied_at)@include('admin.mis_imports._result')@endif

@if($classes->isNotEmpty())
<div class="mis-bar">
    <nav class="mis-filter" aria-label="Students shown">
        <a href="{{ route('admin.mis-imports.show', $batch) }}" @if(!$onlyIssues) aria-current="page" @endif>All students <b>{{ $batch->student_count }}</b></a>
        <a href="{{ route('admin.mis-imports.show', [$batch, 'show' => 'issues']) }}" @if($onlyIssues) aria-current="page" @endif>To check <b>{{ $toCheck }}</b></a>
    </nav>
    @if($batch->mappingProfile)<span class="saas-text-muted">Read with the format "{{ $batch->mappingProfile->name }}", version {{ $batch->mappingProfile->version }}.</span>@endif
</div>
@endif

@if($canChoose)<form method="POST" data-guard-unsaved action="{{ route('admin.mis-imports.choices', [$batch] + ($onlyIssues ? ['show' => 'issues'] : [])) }}" id="misChoices">@csrf @endif
@foreach($classes as $class)
<section class="saas-card" style="margin-bottom:24px;" aria-labelledby="misClass{{ $class->id }}">
    <div class="saas-card-header mis-head"><div>
        <h2 id="misClass{{ $class->id }}">{{ $class->display('subject_code') ?: 'No subject code' }}, section {{ $class->display('section') ?: 'missing' }}</h2>
        <p>{{ collect(['title', 'term', 'teacher'])->map(fn ($name) => $class->display($name))->filter()->implode(' · ') }}</p>
    </div></div>
    @if($plan)@include('admin.mis_imports._plan', ['row' => $class, 'class' => $plan['classes'][$class->group_no]])@endif
    <details class="mis-more mis-source" @if(!$plan || $class->issues) open @endif>
        <summary>What the file says</summary>
        <dl class="mis-fields">
            @foreach($class->classFields() as $name)
            @php($field = $class->fields[$name])
            @php(preg_match('/^(\D+)(\d*)$/', $name, $part))
            <div>
                <dt>{{ $name === 'term' ? 'Term' : (\App\Services\MisImport\MasterListReader::FIELD_NAMES[$part[1]] ?? $name) }}{{ (int) $part[2] > 1 ? ' ' . $part[2] : '' }}</dt>
                <dd>{{ $class->display($name) !== '' ? $class->display($name) : 'Missing or unclear' }}
                    @if($field['cell'])<small>{{ $field['cell'] }}: {{ $field['raw'] }}</small>@endif
                </dd>
            </div>
            @endforeach
        </dl>
        @if($class->issues)@include('admin.mis_imports._issues', ['issues' => $class->issues])@endif
    </details>
    <div class="saas-table-container" style="border:none; border-radius:0;">
        <table class="saas-table ac-table mis-students">
            <thead><tr><th>Student in the file</th><th>Year and course</th>@if($plan)<th>Account in the system</th>@else<th>To check</th>@endif</tr></thead>
            <tbody>
                @forelse($students->get($class->group_no, collect()) as $student)
                @php($match = $plan ? $plan['classes'][$class->group_no]['students'][$student->id] : null)
                {{-- A wrong number is settled once its account was found. --}}
                @php($issues = array_values(array_filter($student->issues, fn ($issue) => !($match && $match['user'] && $issue['type'] === 'invalid'))))
                <tr @class(['is-open' => $match && $match['state'] === 'unresolved'])>
                    <td class="ac-lead"><div class="ac-title">{{ $student->display('student_name') ?: 'No name' }}</div><div class="ac-sub">{{ $student->display('student_number') ?: 'No number' }} · row {{ $student->row_no }}</div></td>
                    <td data-label="Year and course"><div>{{ $student->display('year_level') ? 'Year ' . $student->display('year_level') : 'No year' }}<div class="ac-sub">{{ $student->display('course') }}</div></div></td>
                    <td data-label="{{ $plan ? 'Account' : 'To check' }}">
                        <div class="mis-match">
                            @if($match)@include('admin.mis_imports._student')@endif
                            @if($issues)@include('admin.mis_imports._issues', ['issues' => $issues])@elseif(!$match)<span class="saas-text-muted">Nothing</span>@endif
                        </div>
                    </td>
                </tr>
                @empty
                <tr><td colspan="3"><div class="ac-empty"><strong>{{ $onlyIssues ? 'No students to check' : 'No students were read' }}</strong></div></td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</section>
@endforeach
@if($canChoose)
</form>
<div class="mis-finish">
    <p id="misState" role="status">
        @if($errors->any())Not saved yet. Correct the points at the top of the page.
        @elseif($plan['blocked'])Settle the points marked "To settle first", then save. No class changes until you approve.
        @else Everything is settled. Check the plan, then approve it. You can undo it later.@endif
    </p>
    <button type="submit" form="misChoices" class="saas-btn {{ $plan['blocked'] || $errors->any() ? 'saas-btn-primary' : 'saas-btn-secondary' }}">Save choices</button>
    @unless($plan['blocked'])
    <form method="POST" action="{{ route('admin.mis-imports.apply', $batch) }}" data-af-confirm="{{ $summary }} Teachers and students see it right away, and added students get a notification. You can undo this later." data-af-confirm-title="Approve and apply" data-af-confirm-label="Apply">
        @csrf<input type="hidden" name="plan" value="{{ $plan['hash'] }}">
        <button type="submit" class="saas-btn saas-btn-primary" id="misApply" @disabled($errors->any())>Approve and apply</button>
    </form>
    @endunless
</div>
<script nonce="{{ csp_nonce() }}">
@if(!$errors->any())
    // Sends only the students that were changed. A very long list would pass the limit of the server.
    document.getElementById('misChoices').addEventListener('formdata', event => {
        event.target.querySelectorAll('[name^="students["]').forEach(field => {
            const saved = field.matches('select') ? ([...field.options].find(option => option.defaultSelected)?.value ?? '') : field.defaultValue;
            if (field.value === saved) event.formData.delete(field.name);
        });
    });
@endif
    document.getElementById('misChoices').addEventListener('input', () => {
        const apply = document.getElementById('misApply');
        if (apply) apply.disabled = true;
        document.getElementById('misState').textContent = 'You have changes that are not saved. Save your choices first.';
    });
</script>
@endif
@endsection
