{{-- The account found for one student in the file. --}}
@php
    $badge = ['matched' => ['success', 'Matched'], 'similar' => ['info', 'Same number, name differs a little'], 'by_digits' => ['info', 'Matched by last 3 digits + name'], 'chosen' => ['success', 'Confirmed'], 'skipped' => ['default', 'Left out'], 'unresolved' => ['warning', 'Not matched']][$match['state']];
@endphp
{{-- One block, because the phone layout puts the parts of a cell side by side. --}}
<div style="min-width:0;">
<span class="saas-badge saas-badge-{{ $badge[0] }}">{{ $badge[1] }}</span>
@if($match['user'])<div>{{ $match['user']->name }} ({{ $match['user']->student_number }})</div>
@elseif($match['state'] === 'unresolved')<div class="saas-text-muted" style="font-size:0.85rem;">{{ $match['message'] }}</div>
@php($maybe = array_filter($match['candidates'], fn ($account) => $account->student_number !== $student->display('student_number') && \App\Services\MisImport\StudentMatcher::problem($account) === null))
@if($maybe && count($maybe) <= 3)<div>Maybe {{ implode(', ', array_map(fn ($account) => "{$account->name} ({$account->student_number})", $maybe)) }}</div>@endif
@endif
@if($canChoose && $match['state'] !== 'matched')
<div class="mis-pick">
    {{-- Without any possible account there is nothing to pick. The student is left out by itself. --}}
    @if($match['user'] || $match['candidates'] || $match['state'] === 'skipped')
    <select class="saas-input" name="students[{{ $student->id }}][pick]" aria-label="Account for {{ $student->display('student_name') }}">
        <option value="">{{ $match['state'] === 'unresolved' ? 'Choose an account' : 'Use the account found' }}</option>
        @php($picked = (string) old("students.{$student->id}.pick", $match['state'] === 'skipped' ? 'skip' : ($student->choice['user_id'] ?? '')))
        <option value="skip" @selected($picked === 'skip')>Leave out</option>
        @php($options = $match['candidates'])
        @if($match['user'])@php(array_unshift($options, $match['user']))@endif
        @foreach($options as $account)
        <option value="{{ $account->id }}" @selected($picked === (string) $account->id) @disabled(\App\Services\MisImport\StudentMatcher::problem($account) !== null)>{{ $account->name }} ({{ $account->student_number }}){{ \App\Services\MisImport\StudentMatcher::problem($account) !== null ? ', cannot be used' : '' }}</option>
        @endforeach
    </select>
    @endif
    <input class="saas-input" name="students[{{ $student->id }}][number]" inputmode="numeric" maxlength="7" placeholder="Type the right number" aria-label="Right student number for {{ $student->display('student_name') }}" value="{{ old("students.{$student->id}.number") }}">
</div>
@endif
</div>
