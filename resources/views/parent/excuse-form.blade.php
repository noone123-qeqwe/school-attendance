@extends('layouts.app')
@section('page-title', 'Submit Excuse — ' . $child->name)

@section('content')
<div class="pf-stack">
    <div class="d-none d-md-block">
        <x-back-link :href="route('parent.calendar', ['child_id' => $child->id]) . '#attendance-records'" :label="'Back to ' . $child->name . '\'s Records'" variant="plain" class="d-none d-md-inline-flex" />
    </div>

    @if($errors->any())
        <div class="pf-warning-box is-severe" role="alert">
            <span class="pf-warning-sev">Please fix the following</span>
            <ul style="margin:4px 0 0;padding-left:18px;font-size:0.75rem;color:var(--pf-text);">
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
                    <strong style="font-size:0.78125rem;">{{ $child->name }}</strong>
                </div>
                <div class="pf-list-row">
                    <span class="pf-card-sub">Class</span>
                    <strong style="font-size:0.78125rem;text-align:right;">{{ $attendance->subject->name ?? $attendance->subject_code }}</strong>
                </div>
                <div class="pf-list-row">
                    <span class="pf-card-sub">Date</span>
                    <span class="pf-mono" style="font-size:0.75rem;">{{ \Carbon\Carbon::parse($attendance->date)->format('l, M d, Y') }}</span>
                </div>
                <div class="pf-list-row">
                    <span class="pf-card-sub">Status</span>
                    @php $attTone = strtolower((string) $attendance->status) === 'late' ? 'pf-pill-amber' : 'pf-pill-rose'; @endphp
                    <span class="pf-pill {{ $attTone }}">{{ $attendance->status }}</span>
                </div>
            </div>
        </section>

        {{-- Right: Excuse Submission Form --}}
        <section class="pf-card">
            <div class="pf-card-head">
                <h2 class="pf-card-title">Excuse Letter Details</h2>
            </div>

            <form data-guard-unsaved data-inline-errors id="excuseForm" method="POST" action="{{ route('parent.excuse.store') }}" enctype="multipart/form-data" class="pf-stack">
                @csrf
                <input type="hidden" name="attendance_id" value="{{ $attendance->id }}">

                <div>
                    <label class="pf-label" for="reasonType">Reason for Absence <span class="pf-card-sub">(optional)</span></label>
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
                    <textarea name="reason" id="descInput" class="pf-textarea" maxlength="500" placeholder="Provide details about the reason for absence or lateness..." required>{{ old('reason') }}</textarea>
                </div>

                <div>
                    <label class="pf-label" for="fileInput">Supporting Document <span class="pf-card-sub">(optional)</span></label>
                    <label for="fileInput" id="dropZone" class="pf-dropzone">
                        <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="var(--pf-rose)" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="17 8 12 3 7 8"/><line x1="12" x2="12" y1="3" y2="15"/></svg>
                        <strong style="font-size:0.8125rem;font-weight:600;color:var(--pf-text);">Tap to add a file, or drop it here</strong>
                    <span id="uploadText" style="font-size:0.75rem;color:var(--pf-text-secondary);">JPG, PNG or PDF, up to 5 MB</span>
                        <input type="file" name="document" id="fileInput" class="visually-hidden" accept=".pdf,.jpg,.jpeg,.png">
                    </label>
                    <div id="filePreviewChip" class="pf-file-chip" hidden>
                        <div class="pf-file-chip-meta">
                            <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="var(--pf-emerald)" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="flex-shrink:0;" aria-hidden="true"><path d="m21.44 11.05-9.19 9.19a6 6 0 0 1-8.49-8.49l8.57-8.57A4 4 0 1 1 18 8.84l-8.59 8.57a2 2 0 0 1-2.83-2.83l8.49-8.48"/></svg>
                            <span id="filePreviewName" class="pf-file-chip-name"></span>
                            <span id="filePreviewSize" class="pf-file-chip-size"></span>
                        </div>
                        <button type="button" id="removeFileBtn" class="pf-btn pf-btn-danger is-sm">Remove</button>
                    </div>
                </div>

                <div class="pf-form-actions form-end-actions">
                    <a href="{{ route('parent.calendar', ['child_id' => $child->id]) }}#attendance-records" class="pf-btn pf-btn-ghost">Cancel</a>
                    <button type="submit" id="submitBtn" class="pf-btn pf-btn-primary">Submit Excuse Letter</button>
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
        const files = e.dataTransfer?.files;
        if (input && files && files.length) {
            const dropped = files[0];
            if (typeof DataTransfer !== 'undefined') {
                const dt = new DataTransfer();
                dt.items.add(dropped);
                input.files = dt.files;
            } else {
                try { input.files = files; } catch (_) {}
            }
            updateFileName(input);
        }
    }, false);
}

function formatFileSize(bytes) {
    if (!bytes) return '0 B';
    const units = ['B', 'KB', 'MB'];
    const idx = Math.min(units.length - 1, Math.floor(Math.log(bytes) / Math.log(1024)));
    return (bytes / Math.pow(1024, idx)).toFixed(idx === 0 ? 0 : 1) + ' ' + units[idx];
}

function clearSelectedFile() {
    const input = document.getElementById('fileInput');
    const text = document.getElementById('uploadText');
    const chip = document.getElementById('filePreviewChip');
    if (input) input.value = '';
    if (chip) chip.hidden = true;
    if (text) {
        text.textContent = 'JPG, PNG or PDF, up to 5 MB';
        text.style.color = 'var(--pf-text-secondary)';
    }
}

function updateFileName(input) {
    const text = document.getElementById('uploadText');
    const chip = document.getElementById('filePreviewChip');
    const nameEl = document.getElementById('filePreviewName');
    const sizeEl = document.getElementById('filePreviewSize');
    if (!input.files || !input.files.length) {
        clearSelectedFile();
        return;
    }
    const file = input.files[0];
    const validExts = /\.(pdf|jpe?g|png)$/i;
    if (!validExts.test(file.name)) {
        window.showToast?.('Unsupported file type. Please upload PDF, JPG, or PNG.', 'error');
        clearSelectedFile();
        return;
    }
    if (file.size > 5 * 1024 * 1024) {
        window.showToast?.('File exceeds the 5 MB size limit.', 'error');
        clearSelectedFile();
        return;
    }
    if (nameEl) nameEl.textContent = file.name;
    if (sizeEl) sizeEl.textContent = formatFileSize(file.size);
    if (chip) chip.hidden = false;
    if (text) {
        text.textContent = 'Document attached — click to replace';
        text.style.color = 'var(--pf-emerald)';
    }
}

document.getElementById('removeFileBtn')?.addEventListener('click', clearSelectedFile);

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
