@extends('layouts.app')

@section('title', 'Class terms')
@section('page-title', 'Class terms')

@section('content')
@php
    $canEdit = auth()->user()->canMutateAsAdmin();
    $semesters = [1 => '1st Semester', 2 => '2nd Semester', 3 => 'Summer Term'];
    $targets = $terms->where('semester', $semester)->where('id', '!=', $from?->id);
@endphp
<div class="admin-page-heading">
    <div>
        <h1 data-same-title class="saas-heading saas-heading-lg" style="margin-bottom:4px;">Class terms</h1>
        <p class="saas-text-muted" style="margin:0;">A class without a term never stops: it keeps marking absences after the semester changes. Give each class its term so it stops with that term.</p>
    </div>
    <div class="admin-page-actions">
        <a href="{{ route('admin.subjects') }}" class="saas-btn saas-btn-secondary"><i class="bi bi-arrow-left" aria-hidden="true"></i> Subjects</a>
    </div>
</div>

<div class="saas-card" style="margin-bottom:24px;">
    <form method="GET" action="{{ route('admin.class-terms.index') }}" class="saas-card-body" style="padding:20px; display:flex; gap:12px; align-items:flex-end; flex-wrap:wrap;">
        <div style="flex:1 1 220px;">
            <label class="saas-label" for="classTermFrom">Show classes in</label>
            <select id="classTermFrom" name="term" class="saas-input saas-select">
                <option value="">No term</option>
                @foreach($terms as $term)
                <option value="{{ $term->id }}" @selected($from?->id === $term->id)>{{ $term->semester_label }} {{ $term->name }}{{ $term->is_current ? ' (current)' : '' }}</option>
                @endforeach
            </select>
        </div>
        <div style="flex:1 1 180px;">
            <label class="saas-label" for="classTermSemester">Semester of the class</label>
            <select id="classTermSemester" name="semester" class="saas-input saas-select">
                @foreach($semesters as $number => $name)
                <option value="{{ $number }}" @selected($semester === $number)>{{ $name }} ({{ $counts[$number] ?? 0 }})</option>
                @endforeach
            </select>
        </div>
        <button type="submit" class="saas-btn saas-btn-secondary">Filter</button>
    </form>
</div>

@if($errors->any())
<div class="saas-card" role="alert" style="margin-bottom:24px; padding:16px 20px;">
    @foreach($errors->all() as $message)<div style="color:var(--saas-danger); overflow-wrap:anywhere;">{{ $message }}</div>@endforeach
</div>
@endif

<form method="POST" action="{{ route('admin.class-terms.update') }}" class="saas-card"
    data-af-confirm="Classes in a term that is not current stop right away. Teachers and students no longer see them, and no absences are marked. You can move them back here." data-af-confirm-title="Change term" data-af-confirm-label="Change term" data-af-confirm-tone="primary">
    @csrf
    <input type="hidden" name="from" value="{{ $from->id ?? 'none' }}">
    @if($canEdit && $classes->isNotEmpty())
    <div class="saas-card-body" style="padding:20px; border-bottom:1px solid var(--saas-border); display:flex; gap:16px; align-items:flex-end; flex-wrap:wrap;">
        <label style="display:flex; gap:8px; align-items:center; margin:0; min-height:40px;">
            <input type="checkbox" id="classTermAll" style="width:18px; height:18px;"> <span id="classTermCount" aria-live="polite">Choose all {{ $classes->count() }}</span>
        </label>
        <div style="flex:1 1 220px; max-width:360px;">
            <label class="saas-label" for="classTermTo">Move to</label>
            <select id="classTermTo" name="to" class="saas-input saas-select" required>
                <option value="">Choose a term</option>
                @foreach($targets as $term)
                <option value="{{ $term->id }}" @selected((string) old('to') === (string) $term->id)>{{ $term->semester_label }} {{ $term->name }}{{ $term->is_current ? ' (current)' : ' (not current)' }}</option>
                @endforeach
                @if($from)<option value="none">No term (never stops)</option>@endif
            </select>
        </div>
        <button type="submit" class="saas-btn saas-btn-primary">Change term</button>
    </div>
    @if($targets->isEmpty())
    <p class="saas-card-body saas-text-muted" style="padding:0 20px 20px; margin:0;">There is no {{ $semesters[$semester] }} term to move to. <a href="{{ route('admin.academic-years.index') }}">Add it under School Years & Semesters</a>.</p>
    @endif
    @if($classes->count() === $limit)
    <p class="saas-card-body saas-text-muted" style="padding:0 20px 20px; margin:0;">Only the first {{ $limit }} classes are shown. After you change these, the rest will appear.</p>
    @endif
    @endif
    <div class="saas-table-container" style="border:none; border-radius:0;">
        <table class="saas-table class-term-table">
            <thead><tr>
                @if($canEdit)<th style="width:48px;" aria-label="Choose"></th>@endif
                <th>Class</th><th>Year and section</th><th>Teacher</th><th>Schedule</th>
            </tr></thead>
            <tbody>
                @forelse($classes as $class)
                <tr>
                    @if($canEdit)<td data-label="Choose"><input type="checkbox" class="class-term-box" id="class{{ $class->id }}" name="classes[]" value="{{ $class->id }}" @checked(in_array((string) $class->id, (array) old('classes', []), true)) style="width:18px; height:18px;"></td>@endif
                    <td><label @if($canEdit) for="class{{ $class->id }}" @endif style="margin:0; overflow-wrap:anywhere;"><strong>{{ $class->code }}</strong><span class="saas-text-muted" style="display:block; font-size:0.85rem;">{{ $class->name }}</span></label></td>
                    <td>{{ trim("{$class->course} Year {$class->year_level} {$class->section}") }}</td>
                    <td>{{ $class->instructorUser->name ?? 'No teacher' }}</td>
                    <td>{{ $class->days ? $class->days . ' ' . substr((string) $class->start_time, 0, 5) . '–' . substr((string) $class->end_time, 0, 5) : 'No schedule' }}</td>
                </tr>
                @empty
                <tr><td colspan="{{ $canEdit ? 5 : 4 }}" style="text-align:center; padding:40px 20px;">{{ $from ? 'No classes here.' : 'Every ' . $semesters[$semester] . ' class has a term.' }}</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</form>

@if($canEdit && $classes->isNotEmpty())
<script nonce="{{ csp_nonce() }}">
(() => {
    const all = document.getElementById('classTermAll');
    const boxes = [...document.querySelectorAll('.class-term-box')];
    const show = () => {
        const chosen = boxes.filter((box) => box.checked).length;
        all.checked = chosen === boxes.length;
        all.indeterminate = chosen > 0 && chosen !== boxes.length;
        document.getElementById('classTermCount').textContent = chosen ? `${chosen} of ${boxes.length} chosen` : `Choose all ${boxes.length}`;
        boxes[0].setCustomValidity(chosen ? '' : 'Choose at least one class.');
    };
    all.addEventListener('change', () => { boxes.forEach((box) => { box.checked = all.checked; }); show(); });
    boxes.forEach((box) => box.addEventListener('change', show));
    show();
})();
</script>
@endif
@endsection
