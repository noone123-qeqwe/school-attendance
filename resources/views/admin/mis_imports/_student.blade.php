{{-- The account found for one student in the file. --}}
@php
    $badge = ['matched' => ['success', 'Matched'], 'by_digits' => ['info', 'Matched by last 3 digits + name'], 'chosen' => ['success', 'Confirmed'], 'skipped' => ['default', 'Left out'], 'unresolved' => ['warning', 'Not matched']][$match['state']];
@endphp
{{-- One block, because the phone layout puts the parts of a cell side by side. --}}
<div style="min-width:0;">
<span class="saas-badge saas-badge-{{ $badge[0] }}">{{ $badge[1] }}</span>
@if($match['user'])<div>{{ $match['user']->name }} ({{ $match['user']->student_number }})</div>
@elseif($match['state'] === 'unresolved')<div class="saas-text-muted" style="font-size:0.85rem;">{{ $match['message'] }}</div>@endif
@if($canChoose && $match['state'] !== 'matched')
<div style="display:grid; gap:6px; margin-top:6px; min-width:200px;">
    <select class="saas-input" name="students[{{ $student->id }}][pick]" aria-label="Account for {{ $student->display('student_name') }}">
        <option value="">Automatic</option>
        <option value="skip" @selected($match['state'] === 'skipped')>Leave out</option>
        @php($options = $match['candidates'])
        @if($match['user'])@php(array_unshift($options, $match['user']))@endif
        @foreach($options as $account)
        <option value="{{ $account->id }}" @selected((int) ($student->choice['user_id'] ?? 0) === (int) $account->id) @disabled(\App\Services\MisImport\StudentMatcher::problem($account) !== null)>{{ $account->name }} ({{ $account->student_number }})</option>
        @endforeach
    </select>
    <input class="saas-input" name="students[{{ $student->id }}][number]" inputmode="numeric" maxlength="7" placeholder="Or type the right number" aria-label="Right student number for {{ $student->display('student_name') }}" value="{{ old("students.{$student->id}.number") }}">
</div>
@endif
</div>
