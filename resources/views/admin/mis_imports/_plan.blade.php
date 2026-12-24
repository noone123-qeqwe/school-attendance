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
    $open = $states['unresolved'] ?? 0;
    $skipped = $states['skipped'] ?? 0;
    $look = ($states['by_digits'] ?? 0) + ($states['similar'] ?? 0);
    $ready = count($class['students']) - $open - $skipped;
    // What was typed stays on the page when it could not be saved.
    $was = fn (string $field, mixed $saved): string => (string) old("classes.{$row->id}.{$field}", $saved);
    $linkable = $class['term'] && $class['duplicates'] ? \App\Services\MisImport\ImportPlanner::linkable($class['term'])->pluck('id')->all() : [];
    $fixable = array_filter($row->classFields(), fn (string $f): bool => ($row->fields[$f]['value'] ?? null) === null || isset($choice['fields'][$f]));
    $fieldNames = \App\Services\MisImport\MasterListReader::FIELD_NAMES + ['term' => 'Term'];
    $examples = ['term' => 'First Semester 2026-2027', 'time' => '10:00 - 11:00 am', 'day' => 'MWF', 'room' => '511'];
@endphp
<div class="mis-plan">
    <div>
        <h3 class="saas-heading" style="font-size:1rem; margin:0 0 8px;">
            {{ ['new' => 'New class', 'update' => 'Existing class', 'restore' => 'Deleted class, will be brought back', 'link' => 'Class entered by hand, will follow MIS'][$class['action']] }}{{ $class['term'] ? ': ' . $class['code'] : '' }}
        </h3>
        <dl class="mis-tally">
            <div class="is-ready" data-count-ready="{{ $ready }}"><dt>Ready</dt><dd>{{ $ready }}</dd><small>{{ $look ? "{$look} worth a look" : 'Account found' }}</small></div>
            <div @class(['is-open' => $open > 0]) data-count-open="{{ $open }}"><dt>No account found</dt><dd>{{ $open }}</dd><small>{{ $open ? 'Choose one, or add them later' : 'Nothing to do' }}</small></div>
            <div><dt>Left out by you</dt><dd>{{ $skipped }}</dd><small>Will not be added</small></div>
        </dl>
        @if($class['action'] !== 'new' && !$changes && !$class['enroll'] && !$class['remove'] && !$class['blocks'])<p style="margin:0 0 6px;"><strong>This class already matches the file. There is nothing to apply.</strong></p>@endif
        <p style="margin:0;">
            {{ count($class['enroll']) }} {{ count($class['enroll']) === 1 ? 'student' : 'students' }} will be added.
            @if($class['remove']){{ count($class['remove']) }} will be removed.@endif
            @if($class['enrolled']){{ $class['enrolled'] - count($class['remove']) }} already in the class {{ $class['enrolled'] - count($class['remove']) === 1 ? 'stays' : 'stay' }}.@endif
            @if($open){{ $open === 1 ? 'The student' : "The {$open} students" }} without an account {{ $open === 1 ? 'does' : 'do' }} not stop the import. They join by themselves when their account is approved.@endif
        </p>
    </div>

    {{-- Not role="alert": the layout gives alerts a close button, and these must stay visible. --}}
    @if($class['blocks'])
    <div class="mis-note is-stop">
        <strong style="color:var(--saas-danger);"><i class="bi bi-exclamation-triangle" aria-hidden="true"></i> To settle first</strong>
        <ul style="margin:6px 0 0; padding-left:20px;">@foreach($class['blocks'] as $message)<li style="overflow-wrap:anywhere;">{{ $message }}</li>@endforeach</ul>
        @if($canChoose && !$class['term'] && !empty($choice['fields']['term']['value'] ?? $row->fields['term']['value'] ?? null))<p><a href="{{ route('admin.academic-years.index') }}">Open Academic terms</a></p>@endif
    </div>
    @endif
    @if($canChoose)
    <div style="display:grid; grid-template-columns:repeat(auto-fit, minmax(240px, 1fr)); gap:16px;">
        <div class="saas-form-group" style="margin:0;">
            <label class="saas-label" for="{{ $id }}teacher">{{ $class['teacher_name'] !== '' ? "Teacher account for \"{$class['teacher_name']}\"" : 'Teacher (the file names none)' }}</label>
            <select class="saas-input" id="{{ $id }}teacher" name="{{ $name }}[teacher]">
                <option value="">Choose a teacher</option>
                <option value="none" @selected($was('teacher', $choice['teacher'] ?? '') === 'none')>No teacher from this file</option>
                @foreach($teachers->sortByDesc(fn ($teacher) => in_array($teacher->id, $class['teacher_hints'], true)) as $teacher)
                <option value="{{ $teacher->id }}" @selected($was('teacher', $class['teacher']?->id) === (string) $teacher->id)>{{ $teacher->name }}{{ in_array($teacher->id, $class['teacher_hints'], true) ? ' (similar name)' : '' }}</option>
                @endforeach
            </select>
            @if($class['teacher_name'] !== '')
            <p class="saas-text-muted" style="font-size:0.8rem; margin:6px 0 0;">
                @if(!$class['teacher'] && ($choice['teacher'] ?? '') !== 'none')
                @php($similar = $teachers->whereIn('id', $class['teacher_hints'])->pluck('name'))
                @if($similar->isNotEmpty())<strong>Similar name found: {{ $similar->implode(', ') }}.</strong> Choose it only if it is the same person.
                @else<strong>No teacher account has a similar name.</strong> Choose another one, or <a href="{{ route('admin.teachers') }}">add the teacher</a> first.@endif
                @endif
                You choose once. Later imports use the same account for this name.
            </p>
            @endif
        </div>
        <div class="saas-form-group" style="margin:0;">
            <label class="saas-label" for="{{ $id }}year">Year level</label>
            <select class="saas-input" id="{{ $id }}year" name="{{ $name }}[year_level]">
                <option value="">{{ $class['after']['year_level'] && !isset($choice['year_level']) ? "From the file: {$class['after']['year_level']}" : 'From the file' }}</option>
                @for($year = 1; $year <= 5; $year++)<option value="{{ $year }}" @selected($was('year_level', $choice['year_level'] ?? '') === (string) $year)>{{ $year }}</option>@endfor
            </select>
        </div>
        @if($class['duplicates'] || isset($choice['link']))
        <div class="saas-form-group" style="margin:0;">
            <label class="saas-label" for="{{ $id }}link">Class entered by hand</label>
            <select class="saas-input" id="{{ $id }}link" name="{{ $name }}[link]">
                <option value="">Choose what to do</option>
                <option value="new" @selected($was('link', $choice['link'] ?? '') === 'new')>Keep both, make a new class</option>
                @foreach($class['duplicates'] as $other)<option value="{{ $other->id }}" @disabled(!in_array($other->id, $linkable, true)) @selected($was('link', $choice['link'] ?? '') === (string) $other->id)>Use {{ $other->code }} ({{ $other->name }}) for this list{{ in_array($other->id, $linkable, true) ? '' : ': not possible, it has a block schedule' }}</option>@endforeach
            </select>
        </div>
        @endif
        @foreach($fixable as $field)@include('admin.mis_imports._field')@endforeach
    </div>
    <details class="mis-more" @if(collect(old("classes.{$row->id}.fields", []))->filter()->isNotEmpty()) open @endif>
        <summary>Correct something the file got wrong</summary>
        <p class="saas-text-muted" style="margin:8px 0;">Fill in only what is wrong. The text from the file is kept beside your correction.</p>
        <div style="display:grid; grid-template-columns:repeat(auto-fit, minmax(240px, 1fr)); gap:16px;">
            @foreach(array_diff($row->classFields(), $fixable) as $field)@include('admin.mis_imports._field')@endforeach
        </div>
    </details>
    @if($class['overlaps'] || isset($choice['allow_overlap']))
    <div>
        <input type="hidden" name="{{ $name }}[allow_overlap]" value="0">
        <label><input type="checkbox" name="{{ $name }}[allow_overlap]" value="1" @checked($was('allow_overlap', ($choice['allow_overlap'] ?? false) ? '1' : '0') === '1')> The double booking is right. Apply it anyway.</label>
    </div>
    @endif
    @endif

    @if($class['warnings'])
    <div class="mis-note">
        <strong><i class="bi bi-info-circle" aria-hidden="true"></i> Good to know</strong>
        <ul style="margin:6px 0 0; padding-left:20px;">@foreach($class['warnings'] as $message)<li style="overflow-wrap:anywhere;">{{ $message }}</li>@endforeach</ul>
    </div>
    @endif

    @if($changes)
    <details class="mis-more" @if($class['action'] !== 'new') open @endif>
    <summary>{{ $class['action'] === 'new' ? 'See the class that will be made' : 'See what changes' }}</summary>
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
    </details>
    @endif

    @if($class['missing'])
    <fieldset style="border:none; padding:0; margin:0;" @disabled(!$canChoose)>
        <legend style="font-weight:600; padding:0;">In the class now, but not in this file</legend>
        <p class="saas-text-muted" style="margin:4px 0 8px;">They stay in the class. Tick a student only if MIS confirmed that the list is complete and the student left.</p>
        <input type="hidden" name="{{ $name }}[remove][]" value="">
        <div style="display:grid; gap:6px;">
            @foreach($class['missing'] as $student)
            <label><input type="checkbox" name="{{ $name }}[remove][]" value="{{ $student->id }}" @checked(in_array((string) $student->id, array_map(strval(...), array_filter((array) old("classes.{$row->id}.remove", $class['remove']))), true))> Remove {{ $student->name }} ({{ $student->student_number }})</label>
            @endforeach
        </div>
    </fieldset>
    @endif
</div>
