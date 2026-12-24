{{-- What an applied import changed, from the saved changes. --}}
<section class="saas-card" style="margin-bottom:24px;" aria-labelledby="misResult">
    <div class="saas-card-header"><h2 class="saas-heading" id="misResult" style="font-size:1.1rem; margin:0;">What this import changed</h2></div>
    <div class="saas-card-body" style="padding:20px; display:grid; gap:16px;">
        <p style="margin:0;">Applied {{ $batch->applied_at->format('M j, Y g:i A') }} by {{ $batch->applier->name ?? 'a deleted account' }}.
            @if($batch->undone_at) Undone {{ $batch->undone_at->format('M j, Y g:i A') }} by {{ $batch->undoer->name ?? 'a deleted account' }}.@endif</p>
        @forelse($changes as $list)
        @php
            $subject = $list->first()->subject;
            $record = $list->firstWhere('kind', 'class');
            $added = $list->where('action', 'added');
            $removed = $list->where('action', 'removed');
        @endphp
        <div>
            <strong>{{ $subject->code }}</strong> {{ $subject->name }}
            @unless($subject->trashed())<a class="mis-link" href="{{ route('admin.enrollments.index', $subject) }}">Open the class list</a>@endunless
            <ul style="margin:6px 0 0; padding-left:20px;">
                @if($record)<li>{{ ['created' => 'Class created', 'restored' => 'Deleted class brought back', 'updated' => 'Class details changed'][$record->action] }}</li>@endif
                @if($list->firstWhere('kind', 'schedule'))<li>Schedule set</li>@endif
                @if($added->isNotEmpty())<li>{{ $added->count() }} {{ $added->count() === 1 ? 'student' : 'students' }} added</li>@endif
                @if($removed->isNotEmpty())<li>Removed: {{ $removed->map(fn ($change) => $change->user->name)->implode(', ') }}</li>@endif
            </ul>
        </div>
        @empty
        <p style="margin:0;">Nothing. The class was already the same as the file.</p>
        @endforelse
        @if($leftOut)
        <div class="mis-note">
            <strong>Not in the class yet: {{ count($leftOut) }} {{ count($leftOut) === 1 ? 'student' : 'students' }}</strong>
            <ul>@foreach($leftOut as $match)<li>{{ $match['row']->display('student_name') }} ({{ $match['row']->display('student_number') ?: 'no number' }}): {{ $match['message'] }}</li>@endforeach</ul>
            @if($isDone)<p>They join by themselves when their account is approved. Select <strong>Import again</strong> only to choose an account yourself or type the right number.</p>@endif
        </div>
        @endif
        @if($batch->undo_notes)
        <div>
            <strong>Not undone</strong>
            <ul style="margin:6px 0 0; padding-left:20px;">@foreach($batch->undo_notes as $note)<li>{{ $note }}</li>@endforeach</ul>
        </div>
        @endif
        @if($attendanceCount)
        <details>
            <summary>{{ $attendanceCount }} attendance {{ $attendanceCount === 1 ? 'record' : 'records' }} saved in {{ $changes->count() === 1 ? 'this class' : 'these classes' }} while the import was in use. Undo does not change attendance.</summary>
            <ul style="margin:8px 0 0; padding-left:20px;">
                @foreach($attendance as $record)<li>{{ \Illuminate\Support\Carbon::parse($record->date)->format('M j, Y') }}, {{ $record->subject_code }}: {{ $record->user->name ?? 'Deleted account' }}, {{ $record->status }}</li>@endforeach
                @if($attendanceCount > $attendance->count())<li>and {{ $attendanceCount - $attendance->count() }} more</li>@endif
            </ul>
        </details>
        @endif
    </div>
</section>
