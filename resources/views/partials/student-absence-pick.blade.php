<label class="sf-absence-pick">
    <input type="checkbox" name="attendance_ids[]" value="{{ $absence->id }}" @checked(in_array($absence->id, $chosenIds, true))>
    <span>
        <strong>{{ $absence->subject->name ?? $absence->subject_name ?? $absence->subject_code }}</strong>
        <small>{{ \Carbon\Carbon::parse($absence->date)->format('l, F j, Y') }} · <span class="sf-nowrap">{{ $absence->subject_code }}</span></small>
    </span>
</label>
