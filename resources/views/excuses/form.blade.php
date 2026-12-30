@extends('layouts.app')
@section('page-title', 'Submit excuse')

{{-- The only excuse form for students: tick one absence or several. $absences are the ones that can still be excused. --}}
@section('content')
@php
    $chosenIds = array_map('intval', (array) old('attendance_ids', $chosenId ? [$chosenId] : []));
    $absences = $absences->sortByDesc(fn ($absence) => in_array($absence->id, $chosenIds, true))->values();
    [$recent, $older] = [$absences->take(6), $absences->slice(6)];
@endphp
<div class="sf-excuse-form">
    <x-back-link :href="route('excuses')" label="Back to Excuses" variant="plain" />
    <header class="sf-page-head">
        <div>
            <h1 data-same-title>Submit excuse</h1>
            @if($absences->isNotEmpty())
                <p>Pick the classes you missed, then tell your teacher why.</p>
            @endif
        </div>
    </header>

    @if($errors->any())
        <div class="sf-flash is-error" role="alert">{{ $errors->first() }}</div>
    @endif

    <section class="sf-card">
        @if($absences->isEmpty())
            <div class="sf-empty-state">
                <h3>No absences to excuse</h3>
                <p>When a teacher marks you absent, the class shows here and you can send an excuse for it.</p>
                <a href="{{ route('excuses') }}" class="sf-btn sf-btn-secondary">See my excuses</a>
            </div>
        @else
            <form data-guard-unsaved data-inline-errors action="{{ route('excuses.store') }}" method="POST" enctype="multipart/form-data" id="excuseForm">
                @csrf
                <div class="sf-card-body sf-excuse-fields">
                    <fieldset id="excuseAbsences" aria-describedby="absenceError">
                        <legend class="sf-label">Classes you missed <span class="sf-required" aria-hidden="true">*</span></legend>
                        <div class="sf-absence-picks">
                            @foreach($recent as $absence)
                                @include('partials.student-absence-pick')
                            @endforeach
                        </div>
                        @if($older->isNotEmpty())
                            <details class="sf-absence-older" @if($older->pluck('id')->intersect($chosenIds)->isNotEmpty()) open @endif>
                                <summary>Show {{ $older->count() }} more</summary>
                                <div class="sf-absence-picks">
                                    @foreach($older as $absence)
                                        @include('partials.student-absence-pick')
                                    @endforeach
                                </div>
                            </details>
                        @endif
                        <p id="absenceError" class="sf-absence-error" role="alert" data-alert-required hidden>Pick at least one class.</p>
                    </fieldset>

                    <div>
                        <label for="excuseReason" class="sf-label">Reason <span class="sf-required" aria-hidden="true">*</span></label>
                        <select name="reason" id="excuseReason" class="sf-select" required>
                            <option value="">Select a reason</option>
                            @foreach([
                                'Medical/Health Issues' => 'Sick or medical', 'Family Emergency' => 'Family emergency', 'Personal Emergency' => 'Personal emergency',
                                'Transportation Issues' => 'Transportation problem', 'Weather Conditions' => 'Bad weather', 'Official School Activity / Event' => 'School activity or event',
                                'Academic Activity' => 'Academic activity', 'Other' => 'Other',
                            ] as $value => $label)
                                <option value="{{ $value }}" @selected(old('reason') === $value)>{{ $label }}</option>
                            @endforeach
                        </select>
                    </div>

                    <div>
                        <div class="sf-label-row">
                            <label for="descInput" class="sf-label">Explanation <span class="sf-required" aria-hidden="true">*</span></label>
                            <span id="charCount" class="sf-mono">0 / 500</span>
                        </div>
                        <textarea name="description" id="descInput" rows="4" maxlength="500" class="sf-textarea" placeholder="What happened?" required>{{ old('description') }}</textarea>
                    </div>

                    <div>
                        <label for="attachments" class="sf-label">Files (optional)</label>
                        <div class="sf-dropzone">
                            <input type="file" name="attachments[]" id="attachments" multiple accept=".jpg,.jpeg,.png,.pdf,.doc,.docx" aria-describedby="attachmentInfo">
                            <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><path d="m17 8-5-5-5 5"/><path d="M12 3v12"/></svg>
                            <strong>Add a letter or medical certificate</strong>
                            <span id="attachmentInfo" aria-live="polite">JPG, PNG, PDF, DOC or DOCX. Up to 5 files, 5 MB each</span>
                        </div>
                    </div>
                </div>

                <div class="form-end-actions sf-excuse-actions">
                    <a href="{{ route('excuses') }}" class="sf-btn sf-btn-ghost">Cancel</a>
                    <button type="submit" id="submitBtn" class="sf-btn sf-btn-primary">Submit excuse</button>
                </div>
            </form>
        @endif
    </section>
</div>

@if($absences->isNotEmpty())
@push('scripts')
<script @cspNonce>
(() => {
    const form = document.getElementById('excuseForm');
    const boxes = [...form.querySelectorAll('[name="attendance_ids[]"]')];
    const pickError = document.getElementById('absenceError');
    form.querySelector('#excuseAbsences').addEventListener('change', () => {
        if (boxes.some((box) => box.checked)) pickError.hidden = true;
    });

    // The browser checks the other fields first, so say this together with them.
    form.addEventListener('invalid', () => { pickError.hidden = boxes.some((box) => box.checked); }, true);

    const text = document.getElementById('descInput');
    const showCount = () => { document.getElementById('charCount').textContent = text.value.length + ' / 500'; };
    text.addEventListener('input', showCount);
    showCount();

    const info = document.getElementById('attachmentInfo');
    const help = info.textContent;
    document.getElementById('attachments').addEventListener('change', function () {
        const files = [...this.files];
        const tooBig = files.find((file) => file.size > 5 * 1024 * 1024);
        const problem = files.length > 5 ? 'Please add at most 5 files.' : (tooBig ? tooBig.name + ' is larger than 5 MB.' : '');
        if (problem) { this.value = ''; window.showToast?.(problem, 'error'); }
        info.style.color = problem ? 'var(--sf-danger)' : '';
        info.textContent = problem || (files.length ? files.map((file) => file.name).join(', ') : help);
    });

    form.addEventListener('submit', (event) => {
        if (!boxes.some((box) => box.checked)) {
            event.preventDefault();
            pickError.hidden = false;
            boxes[0].focus();
            return;
        }
        const button = document.getElementById('submitBtn');
        button.disabled = true;
        button.textContent = 'Submitting…';
    });
})();
</script>
@endpush
@endif
@endsection
