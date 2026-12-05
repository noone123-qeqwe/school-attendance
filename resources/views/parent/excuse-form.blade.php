@extends('layouts.app')
@section('page-title', 'Submit Excuse — ' . $child->name)

@section('content')
<div class="pf-stack">
    <div>
        <x-back-link :href="route('parent.calendar', ['child_id' => $child->id]) . '#attendance-records'" :label="'Back to ' . $child->name . '\'s Records'" variant="plain" class="d-none d-md-inline-flex" />
    </div>

    @if($errors->any())
        <div class="pf-warning-box is-severe" role="alert">
            <span class="pf-warning-sev">Please fix the following</span>
            <ul style="margin:4px 0 0;padding-left:18px;font-size:12px;color:var(--pf-text);">
                @foreach($errors->all() as $error)
                    <li>{{ $error }}</li>
                @endforeach
            </ul>
        </div>
    @endif

    <div class="pf-thread-grid">
        {{-- Left: Attendance Record Info --}}
        <section class="pf-card">
            <div class="pf-card-head">
                <h2 class="pf-card-title">Attendance Details</h2>
            </div>
            <div class="pf-list-divide">
                <div class="pf-list-row">
                    <span class="pf-card-sub">Student</span>
                    <strong style="font-size:12.5px;">{{ $child->name }}</strong>
                </div>
                <div class="pf-list-row">
                    <span class="pf-card-sub">Subject</span>
                    <strong style="font-size:12.5px;text-align:right;">{{ $attendance->subject->name ?? $attendance->subject_code }}</strong>
                </div>
                <div class="pf-list-row">
                    <span class="pf-card-sub">Date</span>
                    <span class="pf-mono" style="font-size:12px;">{{ \Carbon\Carbon::parse($attendance->date)->format('l, M d, Y') }}</span>
                </div>
                <div class="pf-list-row">
                    <span class="pf-card-sub">Status</span>
                    <span class="pf-pill pf-pill-rose">{{ $attendance->status }}</span>
                </div>
            </div>
        </section>

        {{-- Right: Excuse Submission Form --}}
        <section class="pf-card">
            <div class="pf-card-head">
                <h2 class="pf-card-title">Excuse Letter Details</h2>
            </div>

            <form id="excuseForm" method="POST" action="{{ route('parent.excuse.store') }}" enctype="multipart/form-data" class="pf-stack">
                @csrf
                <input type="hidden" name="attendance_id" value="{{ $attendance->id }}">

                <div>
                    <label class="pf-label" for="reasonType">Reason Category <span style="color:var(--pf-danger);">*</span></label>
                    <select id="reasonType" name="reason_type" class="pf-select">
                        <option value="">Select a reason...</option>
                        <option value="illness" @selected(old('reason_type') === 'illness')>Illness / Medical Condition</option>
                        <option value="medical_appointment" @selected(old('reason_type') === 'medical_appointment')>Medical / Dental Appointment</option>
                        <option value="family_emergency" @selected(old('reason_type') === 'family_emergency')>Family Emergency</option>
                        <option value="bereavement" @selected(old('reason_type') === 'bereavement')>Bereavement / Death in Family</option>
                        <option value="religious" @selected(old('reason_type') === 'religious')>Religious Observance</option>
                        <option value="official_event" @selected(old('reason_type') === 'official_event')>Official School Event / Activity</option>
                        <option value="transportation" @selected(old('reason_type') === 'transportation')>Transportation Issues</option>
                        <option value="natural_disaster" @selected(old('reason_type') === 'natural_disaster')>Natural Disaster / Calamity</option>
                        <option value="other" @selected(old('reason_type') === 'other')>Other (please specify)</option>
                    </select>
                </div>

                <div>
                    <div style="display:flex;justify-content:space-between;align-items:baseline;margin-bottom:6px;">
                        <label class="pf-label" for="descInput" style="margin:0;">Detailed Explanation <span style="color:var(--pf-danger);">*</span></label>
                        <span id="charCount" class="pf-mono pf-card-sub">0 / 500</span>
                    </div>
                    <textarea name="reason" id="descInput" class="pf-textarea" maxlength="500" placeholder="Provide details about the reason for absence..." required>{{ old('reason') }}</textarea>
                </div>

                <div>
                    <label class="pf-label" for="fileInput">Supporting Document <span class="pf-card-sub">(optional)</span></label>
                    <label for="fileInput" id="dropZone" class="pf-dropzone">
                        <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="var(--pf-rose)" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="17 8 12 3 7 8"/><line x1="12" x2="12" y1="3" y2="15"/></svg>
                        <span id="uploadText" style="font-size:12.5px;color:var(--pf-text-secondary);">Click or drag to upload — PDF, JPG, or PNG (max 5MB)</span>
                        <input type="file" name="document" id="fileInput" style="display:none;" accept=".pdf,.jpg,.jpeg,.png">
                    </label>
                </div>

                <div style="display:flex;justify-content:flex-end;gap:10px;">
                    <a href="{{ route('parent.calendar', ['child_id' => $child->id]) }}#attendance-records" class="pf-btn pf-btn-ghost">Cancel</a>
                    <button type="submit" id="submitBtn" class="pf-btn pf-btn-primary">Submit Excuse</button>
                </div>
            </form>
        </section>
    </div>
</div>

<script @cspNonce>
const descInput = document.getElementById('descInput');
const charCount = document.getElementById('charCount');
if (descInput && charCount) {
    const updateCount = () => {
        const len = descInput.value.length;
        charCount.textContent = len + ' / 500';
        charCount.style.color = len >= 490 ? 'var(--pf-danger)' : '';
    };
    descInput.addEventListener('input', updateCount);
    updateCount();
}

function toggleCustomReason(select) {
    const textarea = document.getElementById('descInput');
    if (textarea && select.value && select.value !== 'other') {
        const selectedText = select.options[select.selectedIndex].text;
        if (!textarea.value || textarea.value === textarea.getAttribute('data-auto')) {
            textarea.value = selectedText + ': ';
            textarea.setAttribute('data-auto', selectedText + ': ');
            textarea.dispatchEvent(new Event('input'));
        }
    }
}

const dropZone = document.getElementById('dropZone');
if (dropZone) {
    ['dragenter', 'dragover', 'dragleave', 'drop'].forEach(ev => {
        dropZone.addEventListener(ev, e => { e.preventDefault(); e.stopPropagation(); }, false);
    });
    ['dragenter', 'dragover'].forEach(ev => dropZone.addEventListener(ev, () => dropZone.classList.add('is-dragover'), false));
    ['dragleave', 'drop'].forEach(ev => dropZone.addEventListener(ev, () => dropZone.classList.remove('is-dragover'), false));
    dropZone.addEventListener('drop', e => {
        const input = document.getElementById('fileInput');
        if (input && e.dataTransfer.files.length) {
            input.files = e.dataTransfer.files;
            updateFileName(input);
        }
    }, false);
}

function updateFileName(input) {
    const text = document.getElementById('uploadText');
    if (!text) return;
    if (input.files.length > 0) {
        text.textContent = 'Selected file: ' + input.files[0].name;
        text.style.color = 'var(--pf-emerald)';
    } else {
        text.textContent = 'Click or drag to upload — PDF, JPG, or PNG (max 5MB)';
        text.style.color = 'var(--pf-text-secondary)';
    }
}

const reasonTypeSel = document.getElementById('reasonType');
reasonTypeSel?.addEventListener('change', () => toggleCustomReason(reasonTypeSel));

const fileInputEl = document.getElementById('fileInput');
fileInputEl?.addEventListener('change', () => updateFileName(fileInputEl));

const form = document.getElementById('excuseForm');
if (form) {
    form.addEventListener('submit', function () {
        const btn = document.getElementById('submitBtn');
        if (btn) {
            btn.disabled = true;
            btn.textContent = 'Submitting...';
        }
    });
}
</script>
@endsection
