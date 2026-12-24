{{-- What the import would change in one class, and the decisions that are still open. --}}
@php
    $name = "classes[{$row->id}]";
    $id = "mis{$row->id}";
    $choice = $row->choice ?? [];
    $labels = ['code' => 'Class code', 'name' => 'Title', 'section' => 'Section', 'year_level' => 'Year level', 'academic_year_id' => 'Term', 'instructor' => 'Teacher', 'mis_section_no' => 'MIS section number', 'mis_subject_code' => 'MIS subject code'];
    $terms = \App\Models\AcademicYear::whereIn('id', array_filter([$class['before']['academic_year_id'] ?? null, $class['after']['academic_year_id']]))->get()->keyBy('id');
    $text = fn (string $field, mixed $value): string => $field === 'academic_year_id' && $value ? $terms[$value]->semester_label . ' ' . $terms[$value]->name : (string) $value;
    $slotText = fn (array $slots): string => implode('; ', array_map(fn (array $s): string => $s['day'] . ' ' . date('g:i A', strtotime($s['start_time'])) . ' - ' . date('g:i A', strtotime($s['end_time'])) . ($s['room'] ? ", room {$s['room']}" : ''), $slots));
    $changes = [];
    foreach ($labels as $field => $label) {
        if (array_key_exists($field, $class['after']) && (string) ($class['before'][$field] ?? '') !== (string) $class['after'][$field]) {
            $changes[] = [$label, $text($field, $class['before'][$field] ?? null), $text($field, $class['after'][$field])];
        }
    }
    if ($class['slots'] !== $class['slots_before']) {
        $changes[] = ['Schedule', $slotText($class['slots_before']), $slotText($class['slots'])];
    }
    $states = array_count_values(array_column($class['students'], 'state'));
    $out = ($states['unresolved'] ?? 0) + ($states['skipped'] ?? 0);
    $fixable = array_filter($row->classFields(), fn (string $f): bool => ($row->fields[$f]['value'] ?? null) === null || isset($choice['fields'][$f]));
    $fieldNames = \App\Services\MisImport\MasterListReader::FIELD_NAMES + ['term' => 'Term'];
    $examples = ['term' => 'First Semester 2026-2027', 'time' => '10:00 - 11:00 am', 'day' => 'MWF', 'room' => '511'];
@endphp
<div style="padding:20px; border-top:1px solid var(--saas-border); display:grid; gap:20px;">
    <div>
        <h3 class="saas-heading" style="font-size:1rem; margin:0 0 8px;">
            {{ ['new' => 'New class', 'update' => 'Existing class', 'restore' => 'Deleted class, will be brought back', 'link' => 'Class entered by hand, will follow MIS'][$class['action']] }}{{ $class['term'] ? ': ' . $class['code'] : '' }}
        </h3>
        <p style="margin:0;">
            {{ count($class['enroll']) }} {{ count($class['enroll']) === 1 ? 'student' : 'students' }} will be added.
            @if($class['remove']){{ count($class['remove']) }} will be removed.@endif
            @if($class['enrolled']){{ $class['enrolled'] - count($class['remove']) }} already in the class {{ $class['enrolled'] - count($class['remove']) === 1 ? 'stays' : 'stay' }}.@endif
            @if($out)<strong>{{ $out }} in the file {{ $out === 1 ? 'is' : 'are' }} left out for now.</strong>@endif
        </p>
    </div>

    {{-- Not role="alert": the layout gives alerts a close button, and these must stay visible. --}}
    @if($class['blocks'])
    <div>
        <strong style="color:var(--saas-danger);"><i class="bi bi-exclamation-triangle" aria-hidden="true"></i> To settle first</strong>
        <ul style="margin:6px 0 0; padding-left:20px;">@foreach($class['blocks'] as $message)<li style="overflow-wrap:anywhere;">{{ $message }}</li>@endforeach</ul>
    </div>
    @endif
    @if($class['warnings'])
    <div>
        <strong><i class="bi bi-info-circle" aria-hidden="true"></i> Good to know</strong>
        <ul style="margin:6px 0 0; padding-left:20px;">@foreach($class['warnings'] as $message)<li style="overflow-wrap:anywhere;">{{ $message }}</li>@endforeach</ul>
    </div>
    @endif

    @if($changes)
    <div class="saas-table-container">
        <table class="saas-table">
            <thead><tr><th>What changes</th>@unless($class['action'] === 'new')<th>Now</th>@endunless<th>After</th></tr></thead>
            <tbody>
                @foreach($changes as [$label, $old, $new])
                <tr><td>{{ $label }}</td>@unless($class['action'] === 'new')<td class="saas-text-muted">{{ $old !== '' ? $old : 'Nothing' }}</td>@endunless<td>{{ $new !== '' ? $new : 'Nothing' }}</td></tr>
                @endforeach
            </tbody>
        </table>
    </div>
    @endif

    @if($canChoose)
    <div style="display:grid; grid-template-columns:repeat(auto-fit, minmax(240px, 1fr)); gap:16px;">
        <div class="saas-form-group" style="margin:0;">
            <label class="saas-label" for="{{ $id }}teacher">Teacher account for "{{ $class['teacher_name'] ?: 'no name' }}"</label>
            <select class="saas-input" id="{{ $id }}teacher" name="{{ $name }}[teacher]">
                <option value="">Choose a teacher</option>
                <option value="none" @selected(($choice['teacher'] ?? null) === 'none')>No teacher from this file</option>
                @foreach($teachers->sortByDesc(fn ($teacher) => in_array($teacher->id, $class['teacher_hints'], true)) as $teacher)
                <option value="{{ $teacher->id }}" @selected($class['teacher']?->id === $teacher->id)>{{ $teacher->name }}{{ in_array($teacher->id, $class['teacher_hints'], true) ? ' (similar name)' : '' }}</option>
                @endforeach
            </select>
            <p class="saas-text-muted" style="font-size:0.8rem; margin:6px 0 0;">You choose once. Later imports use the same account for this name.</p>
        </div>
        <div class="saas-form-group" style="margin:0;">
            <label class="saas-label" for="{{ $id }}year">Year level</label>
            <select class="saas-input" id="{{ $id }}year" name="{{ $name }}[year_level]">
                <option value="">{{ $class['after']['year_level'] && !isset($choice['year_level']) ? "From the file: {$class['after']['year_level']}" : 'From the file' }}</option>
                @for($year = 1; $year <= 5; $year++)<option value="{{ $year }}" @selected(($choice['year_level'] ?? null) === $year)>{{ $year }}</option>@endfor
            </select>
        </div>
        @if($class['duplicates'] || isset($choice['link']))
        <div class="saas-form-group" style="margin:0;">
            <label class="saas-label" for="{{ $id }}link">Class entered by hand</label>
            <select class="saas-input" id="{{ $id }}link" name="{{ $name }}[link]">
                <option value="">Choose what to do</option>
                <option value="new" @selected(($choice['link'] ?? null) === 'new')>Keep both, make a new class</option>
                @foreach($class['duplicates'] as $other)<option value="{{ $other->id }}" @selected(($choice['link'] ?? null) === $other->id)>Use {{ $other->code }} ({{ $other->name }}) for this list</option>@endforeach
            </select>
        </div>
        @endif
        @foreach($fixable as $field)@include('admin.mis_imports._field')@endforeach
    </div>
    <details>
        <summary>Correct something the file got wrong</summary>
        <p class="saas-text-muted" style="margin:8px 0;">Fill in only what is wrong. The text from the file is kept beside your correction.</p>
        <div style="display:grid; grid-template-columns:repeat(auto-fit, minmax(240px, 1fr)); gap:16px;">
            @foreach(array_diff($row->classFields(), $fixable) as $field)@include('admin.mis_imports._field')@endforeach
        </div>
    </details>
    @if($class['overlaps'] || isset($choice['allow_overlap']))
    <div>
        <input type="hidden" name="{{ $name }}[allow_overlap]" value="0">
        <label><input type="checkbox" name="{{ $name }}[allow_overlap]" value="1" @checked($choice['allow_overlap'] ?? false)> The double booking is right. Apply it anyway.</label>
    </div>
    @endif
    @endif

    @if($class['missing'])
    <fieldset style="border:none; padding:0; margin:0;" @disabled(!$canChoose)>
        <legend style="font-weight:600; padding:0;">In the class now, but not in this file</legend>
        <p class="saas-text-muted" style="margin:4px 0 8px;">They stay in the class. Tick a student only if MIS confirmed that the list is complete and the student left.</p>
        <input type="hidden" name="{{ $name }}[remove][]" value="">
        <div style="display:grid; gap:6px;">
            @foreach($class['missing'] as $student)
            <label><input type="checkbox" name="{{ $name }}[remove][]" value="{{ $student->id }}" @checked(in_array($student->id, $class['remove'], true))> Remove {{ $student->name }} ({{ $student->student_number }})</label>
            @endforeach
        </div>
    </fieldset>
    @endif
</div>
