@extends('layouts.app')
@section('page-title', 'Submit Excuse Letter')

@section('content')
<div class="pf-stack pf-form-page">
    <div class="d-none d-md-block">
        <x-back-link :href="route('parent.excuses')" label="Back to Excuse Requests" variant="plain" class="d-none d-md-inline-flex" />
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

    <section class="pf-card">
        <div class="pf-card-head">
            <div>
                <p class="pf-card-sub" style="margin:2px 0 0;">The teacher reads this and answers here. Attach a document if you have one.</p>
            </div>
        </div>

        @if($children->isEmpty())
            <div class="pf-empty">
                <h3 class="pf-empty-title">Link a student first</h3>
                <p class="pf-empty-text">Connect your child's student account before submitting an excuse letter.</p>
                <a class="pf-btn pf-btn-primary" href="{{ route('parent.link.form') }}">Link Student</a>
            </div>
        @endif

        <form data-guard-unsaved data-inline-errors @if($children->isEmpty()) hidden @endif method="POST" action="{{ route('parent.excuses.store_general') }}" enctype="multipart/form-data" class="pf-stack" id="generalExcuseForm">
            @csrf

            @php
                $preselectedChildId = (string) old(
                    'child_id',
                    request('child_id')
                        ?: ($children->count() === 1 ? $children->first()->id : ($parentShellData['selectedChildId'] ?? ''))
                );
            @endphp
            <div>
                <label class="pf-label" for="childSelect">Select Child <span style="color:var(--pf-danger);">*</span></label>
                <select id="childSelect" name="child_id" class="pf-select" required>
                    <option value="">Select a child...</option>
                    @foreach($children as $child)
                        <option value="{{ $child->id }}"
                                @selected($preselectedChildId === (string) $child->id)
                                data-attendances="{{ json_encode($child->attendances->map(function($a) {
                                    return [
                                        'id' => $a->id,
                                        'date' => \Carbon\Carbon::parse($a->date)->format('M d, Y'),
                                        'subject' => $a->subject->name ?? $a->subject_code,
                                        'status' => $a->status,
                                    ];
                                })) }}">
                            {{ $child->name }}
                        </option>
                    @endforeach
                </select>
            </div>

            <div>
                <label class="pf-label" for="attendanceSelect">Absence or Lateness to Excuse <span style="color:var(--pf-danger);">*</span></label>
                <select id="attendanceSelect" data-selected="{{ old('attendance_id') }}" name="attendance_id" class="pf-select" required disabled>
                    <option value="">First select a child...</option>
                </select>
                <div id="noEligibleNotice" class="pf-note-box" style="margin-top:8px;" hidden>
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="var(--pf-emerald)" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="flex-shrink:0;margin-top:2px;" aria-hidden="true"><circle cx="12" cy="12" r="10"/><path d="m9 12 2 2 4-4"/></svg>
                    <div>
                        No unexcused absences or late arrivals need an excuse for this student right now.
                        <a href="{{ route('parent.calendar') }}#attendance-records" class="pf-link" style="margin-left:4px;">View attendance log &rarr;</a>
                    </div>
                </div>
            </div>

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
                <textarea name="reason" id="descInput" class="pf-textarea" maxlength="500" placeholder="Briefly explain the reason for absence..." required>{{ old('reason') }}</textarea>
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
                <a href="{{ route('parent.excuses') }}" class="pf-btn pf-btn-ghost">Cancel</a>
                <button type="submit" id="submitBtn" class="pf-btn pf-btn-primary">Submit Excuse Letter</button>
            </div>
        </form>
    </section>
</div>

<script @cspNonce>
function updateAttendanceOptions(preferred = '') {
    const childSelect = document.getElementById('childSelect');
    const attendanceSelect = document.getElementById('attendanceSelect');
    const submitBtn = document.getElementById('submitBtn');
    const noEligibleNotice = document.getElementById('noEligibleNotice');
    if (!childSelect || !attendanceSelect) return;

    if (childSelect.selectedIndex <= 0) {
        attendanceSelect.innerHTML = '<option value="">First select a child...</option>';
        attendanceSelect.disabled = true;
        if (submitBtn) submitBtn.disabled = true;
        if (noEligibleNotice) noEligibleNotice.hidden = true;
        return;
    }

    const selectedOption = childSelect.options[childSelect.selectedIndex];
    const attendancesDataStr = selectedOption.getAttribute('data-attendances');
    if (!attendancesDataStr) return;

    const attendances = JSON.parse(attendancesDataStr);
    attendanceSelect.disabled = false;
    attendanceSelect.innerHTML = '<option value="">Select the date &amp; subject...</option>';

    if (!attendances.length) {
        attendanceSelect.innerHTML = '<option value="">No unexcused absences found for this child.</option>';
        attendanceSelect.disabled = true;
        if (submitBtn) submitBtn.disabled = true;
        if (noEligibleNotice) noEligibleNotice.hidden = false;
        return;
    }

    if (noEligibleNotice) noEligibleNotice.hidden = true;
    attendances.forEach(function (att) {
        const option = document.createElement('option');
        option.value = att.id;
        option.textContent = att.date + ' — ' + att.subject + ' (' + att.status + ')';
        attendanceSelect.appendChild(option);
    });
    // With one absence there is nothing to choose.
    attendanceSelect.value = String(preferred || (attendances.length === 1 ? attendances[0].id : ''));
    if (submitBtn) submitBtn.disabled = false;
}

const childSelectEl = document.getElementById('childSelect');
childSelectEl?.addEventListener('change', () => updateAttendanceOptions());

const attSel = document.getElementById('attendanceSelect');
if (attSel) updateAttendanceOptions(attSel.dataset.selected);

const reasonTypeSel = document.getElementById('reasonType');
reasonTypeSel?.addEventListener('change', () => toggleCustomReason(reasonTypeSel));

const fileInputEl = document.getElementById('fileInput');
fileInputEl?.addEventListener('change', () => updateFileName(fileInputEl));

const generalForm = document.getElementById('generalExcuseForm');
generalForm?.addEventListener('submit', function (e) {
    if (attSel && (attSel.disabled || !attSel.value)) {
        e.preventDefault();
        window.showToast?.('Please select an eligible absence or late record first.', 'warning');
        return;
    }
    const btn = document.getElementById('submitBtn');
    if (btn) {
        btn.disabled = true;
        btn.textContent = 'Submitting...';
    }
});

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
</script>
@endsection
