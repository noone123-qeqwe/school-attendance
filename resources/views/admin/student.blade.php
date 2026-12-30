@extends('layouts.app')
@section('page-title', $student->name)

@section('content')
@include('partials.biometric-reauth')
@php
    $canMutate = auth()->user()->canMutateAsAdmin();
@endphp


<x-back-link :href="route('admin.students')" label="Back to Students" variant="plain" class="student-back-link" />

<!-- Profile header -->
<div class="adm-card" style="margin-bottom:20px;">
    <div style="padding:24px;display:flex;align-items:center;gap:20px;flex-wrap:wrap;">
        <span class="af-avatar" style="width:72px;height:72px;font-size:1.375rem;border:2px solid var(--af-border-accent);">
            @if($student->profile_image)
                <img src="{{ str_starts_with($student->profile_image, 'http') ? $student->profile_image : public_storage_url($student->profile_image) }}" alt="{{ $student->name }}">
            @else
                {{ mb_strtoupper(mb_substr($student->name, 0, 2)) }}
            @endif
        </span>
        <div style="flex:1 1 260px;min-width:0;overflow-wrap:anywhere;">
            <h1 class="student-name" style="margin:0;font-size:1.35rem;font-weight:700;color:var(--af-text);">{{ $student->name }}</h1>
            <div class="student-email" style="color:var(--af-text-secondary);font-size:0.86rem;">{{ $student->email }}</div>
            <div style="display:flex;gap:8px;margin-top:8px;flex-wrap:wrap;">
                <span class="af-pill af-pill-sky">{{ $student->course }}</span>
                <span class="af-pill af-pill-brand">Year {{ $student->year_level }}</span>
                <span class="af-pill af-pill-muted">
                    {{ \App\Models\AcademicYear::semesterName($student->semester) ?? 'No semester yet' }}
                </span>
                <span class="af-pill af-pill-muted" style="font-family:var(--af-font-mono);">
                    {{ $student->student_number }}
                </span>
            </div>
        </div>
        <!-- Mini stats -->
        <dl class="student-stats">
            <div><dt>Total</dt><dd>{{ $total }}</dd></div>
            <div class="is-present"><dt>Present</dt><dd>{{ $totalPresent }}</dd></div>
            <div class="is-late"><dt>Late</dt><dd>{{ $totalLate }}</dd></div>
            <div class="is-absent"><dt>Absent</dt><dd>{{ $totalAbsent }}</dd></div>
            <div class="{{ \App\Support\AttendanceRate::pick($total > 0 ? $rate : null, 'is-present', 'is-late', 'is-absent') }}"><dt>Rate</dt><dd>{{ $total > 0 ? $rate . '%' : '—' }}</dd></div>
        </dl>
        @if($canMutate)
        <!-- Warning Button -->
        <button type="button" onclick="openWarningModal()"
                class="af-btn" style="background: #b91c1c; color: #fff; display: flex; align-items: center; gap: 8px;">
            <i class="bi bi-exclamation-triangle"></i> Send Warning
        </button>
        @endif
    </div>
</div>

<!-- Device Binding & Anti-Proxy Security Panel -->
<div class="adm-card" style="margin-bottom:24px;">
    <div class="adm-card-head" style="display:flex;justify-content:space-between;align-items:center;">
        <div class="adm-card-title">
            <div class="adm-card-icon"><i class="bi bi-shield-lock-fill"></i></div>
            Bound Attendance Device
        </div>
        @if($student->deviceBinding)
            <span class="badge" style="background:rgba(52,211,153,0.14);color:#34d399;border:1px solid rgba(52,211,153,0.3);font-size:0.75rem;padding:5px 10px;border-radius:8px;">
                <i class="bi bi-check-circle me-1"></i>Active &amp; Bound
            </span>
        @else
            <span class="badge" style="background:rgba(148,163,184,0.12);color:var(--af-text-muted);border:1px solid var(--af-border);font-size:0.75rem;padding:5px 10px;border-radius:8px;">
                <i class="bi bi-phone me-1"></i>Not Bound
            </span>
        @endif
    </div>
    <div style="padding:16px 24px;">
        @if($student->deviceBinding)
        <div style="display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:16px;">
            <div style="display:flex;align-items:center;gap:12px;">
                <div style="width:44px;height:44px;border-radius:10px;background:{{ $student->deviceBinding->isLocked() ? 'rgba(248,113,113,0.14)' : 'rgba(52,211,153,0.14)' }};color:{{ $student->deviceBinding->isLocked() ? '#f87171' : '#34d399' }};display:flex;align-items:center;justify-content:center;font-size:1.3rem;">
                    <i class="bi {{ $student->deviceBinding->isLocked() ? 'bi-lock-fill' : $student->deviceBinding->getDeviceIcon() }}"></i>
                </div>
                <div>
                    <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
                        <span style="font-weight:700;font-size:0.95rem;color:var(--af-text);">{{ $student->deviceBinding->device_name ?: 'Bound Mobile Device' }}</span>
                        @if($student->deviceBinding->isLocked())
                            <span class="badge" style="background:rgba(248,113,113,0.16);color:#fca5a5;border:1px solid rgba(248,113,113,0.32);font-size:0.75rem;padding:3px 7px;">Locked</span>
                        @else
                            <span class="badge" style="background:rgba(52,211,153,0.14);color:#6ee7b7;border:1px solid rgba(52,211,153,0.3);font-size:0.75rem;padding:3px 7px;">
                                {{ $student->deviceBinding->getTrustLevel() }} ({{ $student->deviceBinding->trust_score ?? 85 }}/100)
                            </span>
                        @endif
                    </div>
                    <div style="font-size:0.78rem;color:var(--af-text-secondary);margin-top:2px;">
                        Bound: {{ $student->deviceBinding->created_at?->format('M d, Y g:i A') ?? 'N/A' }} •
                        Last Active: <span style="font-weight:600;color:var(--af-text);">{{ $student->deviceBinding->last_seen_at?->diffForHumans() ?? 'Never' }}</span>
                        @if($student->deviceBinding->getGpuInfo())
                            • <span style="color:#7dd3fc;">{{ Str::limit($student->deviceBinding->getGpuInfo(), 30) }}</span>
                        @endif
                    </div>
                </div>
            </div>
            <div style="display:flex;align-items:center;gap:12px;flex-wrap:wrap;">
                <div style="text-align:right;font-size:0.78rem;color:var(--af-text-secondary);">
                    <div>IP: <span style="font-family:monospace;color:var(--af-text);">{{ $student->deviceBinding->ip_address ?: 'Unknown' }}</span></div>
                    <div>Changes: <span style="font-weight:600;color:{{ $student->deviceBinding->change_count > 2 ? '#f87171' : '#34d399' }};">{{ $student->deviceBinding->change_count ?? 0 }}</span></div>
                </div>

                @if($canMutate)
                @if($student->deviceBinding->isLocked())
                <form action="{{ route('admin.student.unlock_device', $student->id) }}" method="POST" style="margin:0;">
                    @csrf
                    <button type="submit" class="af-btn" style="background:rgba(52,211,153,0.14);color:#6ee7b7;border:1px solid rgba(52,211,153,0.32);font-size:0.8rem;padding:7px 12px;">
                        <i class="bi bi-unlock-fill me-1"></i>Unlock Device
                    </button>
                </form>
                @else
                <form action="{{ route('admin.student.lock_device', $student->id) }}" method="POST" data-af-confirm="Freeze attendance for {{ $student->name }}?" data-af-confirm-title="Lock device" data-af-confirm-label="Freeze attendance" data-af-confirm-tone="danger" style="margin:0;">
                    @csrf
                    <button type="submit" class="af-btn" style="background:rgba(245,158,11,0.14);color:#fcd34d;border:1px solid rgba(245,158,11,0.32);font-size:0.8rem;padding:7px 12px;">
                        <i class="bi bi-lock-fill me-1"></i>Lock Device
                    </button>
                </form>
                @endif

                <form action="{{ route('admin.student.reset_device', $student->id) }}" method="POST" data-af-confirm="Reset the device binding for {{ $student->name }}? The student will be prompted to bind their current device upon next sign in." data-af-confirm-title="Reset device binding" data-af-confirm-label="Reset binding" data-af-confirm-tone="primary" style="margin:0;">
                    @csrf
                    <button type="submit" class="af-btn" style="background:rgba(248,113,113,0.14);color:#fca5a5;border:1px solid rgba(248,113,113,0.32);font-size:0.8rem;padding:7px 12px;">
                        <i class="bi bi-phone-flip me-1"></i>Reset Binding
                    </button>
                </form>
                @endif
            </div>
        </div>
        @else
        <div style="display:flex;align-items:center;justify-content:space-between;gap:12px;">
            <div style="display:flex;align-items:center;gap:10px;color:var(--af-text-secondary);font-size:0.85rem;">
                <i class="bi bi-phone" style="font-size:1.3rem;"></i>
                <span>This student has not yet bound a personal device for attendance clock-ins.</span>
            </div>
        </div>
        @endif
    </div>
</div>

@if(auth()->user()->canMutateAsAdmin())
<x-more class="adm-card mb-4" as="h2" label="Face enrollment" :hint="$faceEnrollmentRecord ? 'Enrolled' : 'Not Enrolled'" :open="$errors->any()">
    <div style="display:flex;align-items:center;gap:16px;flex-wrap:wrap;padding:16px;">
        <div data-face-photo-frame style="position:relative;width:92px;height:108px;overflow:hidden;border:1px solid var(--af-border);border-radius:12px;background:var(--af-surface-2);display:grid;place-items:center;flex:none;">
            @if($faceEnrollmentRecord)
                <img src="{{ route('admin.student.face-photo', $student) }}" alt="Enrolled face photo for {{ $student->name }}" width="92" height="108" data-face-photo style="width:100%;height:100%;object-fit:cover;">
                <div data-face-photo-fallback hidden style="position:absolute;inset:0;flex-direction:column;align-items:center;justify-content:center;gap:5px;padding:8px;color:var(--af-text-secondary);font-size:0.75rem;text-align:center;">
                    <i class="bi bi-image" aria-hidden="true" style="font-size:1.25rem;"></i><span>Photo unavailable</span>
                </div>
            @else
                <div style="display:flex;flex-direction:column;align-items:center;gap:5px;color:var(--af-text-secondary);font-size:0.75rem;text-align:center;">
                    <i class="bi bi-person-bounding-box" aria-hidden="true" style="font-size:1.375rem;"></i><span>No face photo</span>
                </div>
            @endif
        </div>
        <div style="min-width:0;flex:1;">
            <div style="font-size:0.75rem;font-weight:700;text-transform:uppercase;letter-spacing:.07em;color:{{ $faceEnrollmentRecord ? '#6ee7b7' : 'var(--af-text-secondary)' }};">
                <i class="bi {{ $faceEnrollmentRecord ? 'bi-check-circle-fill' : 'bi-dash-circle' }} me-1" aria-hidden="true"></i>
                {{ $faceEnrollmentRecord ? 'Enrolled' : 'Not Enrolled' }}
            </div>
            <div style="margin-top:10px;font-size:0.75rem;color:var(--af-text-secondary);">Enrollment date</div>
            @if($faceEnrollmentRecord?->updated_at)
                <time datetime="{{ $faceEnrollmentRecord->updated_at->toIso8601String() }}" style="display:block;margin-top:2px;color:var(--af-text);font-weight:650;">{{ $faceEnrollmentRecord->updated_at->format('F j, Y') }}</time>
            @else
                <span style="display:block;margin-top:2px;color:var(--af-text);font-weight:650;">Not Enrolled</span>
            @endif
        </div>
    </div>
</x-more>
@endif

@if(auth()->user()->canMutateAsAdmin())
@php
    $faceTwins = app(\App\Services\FaceTwinService::class)->twins($student);
@endphp
<x-more class="adm-card mb-4" as="h2" label="Identical twin" :hint="$faceTwins->isEmpty() ? 'None confirmed' : $faceTwins->pluck('name')->join(', ')" :open="$errors->hasAny(['twin_student_number', 'twins_verified'])">
    <div class="p-3">
        <p>A face can belong to one account only. Confirm identical twins here so both can register. Their face then works only on their own linked phone, and only when it is clearly closer to them than to their twin.</p>
        @foreach($faceTwins as $twin)
            <form method="POST" data-biometric-reauth="remove this twin confirmation" data-biometric-reauth-scope="admin.student.face-twins.destroy:{{ $student->getKey() }}" action="{{ route('admin.student.face-twins.destroy', [$student, $twin]) }}" class="d-flex flex-wrap align-items-center gap-3 mb-3">
                @csrf
                @method('DELETE')
                <span>{{ $twin->name }} · {{ $twin->student_number }}</span>
                <button type="submit" class="af-btn af-btn-ghost">Remove</button>
            </form>
        @endforeach
        <form method="POST" data-biometric-reauth="confirm these students as twins" data-biometric-reauth-scope="admin.student.face-twins.store:{{ $student->getKey() }}" action="{{ route('admin.student.face-twins.store', $student) }}" class="d-grid gap-3">
            @csrf
            <label>Other twin's student number
                <input type="text" name="twin_student_number" class="form-control" value="{{ old('twin_student_number') }}" autocomplete="off" maxlength="32" required @error('twin_student_number') aria-invalid="true" aria-describedby="twinNumberError" @enderror>
            </label>
            @error('twin_student_number')<p id="twinNumberError" class="ds-invalid-feedback mb-0" role="alert">{{ $message }}</p>@enderror
            <label><input type="checkbox" name="twins_verified" value="1" required> The school checked that they are two different people.</label>
            <div><button type="submit" class="af-btn af-btn-primary">Confirm twins</button></div>
        </form>
    </div>
</x-more>
@endif

@if(auth()->user()->canMutateAsAdmin() && config('face_match.attendance_enabled'))
<x-more class="adm-card mb-4" as="h2" label="Camera attendance consent" :hint="app(\App\Services\FaceAttendanceConsent::class)->approved($student) ? 'On file' : 'Not recorded'" :open="$errors->any()">
    <div class="p-3">
        @if(app(\App\Services\FaceAttendanceConsent::class)->approved($student))
            <p>Consent is on file for the five-angle attendance check.</p>
            <form method="POST" data-biometric-reauth="withdraw camera attendance consent" data-biometric-reauth-scope="admin.student.face-attendance-consent.destroy:{{ $student->getKey() }}" action="{{ route('admin.student.face-attendance-consent.destroy', $student) }}">
                @csrf
                @method('DELETE')
                <button type="submit" class="af-btn af-btn-ghost">Withdraw consent</button>
            </form>
        @else
            <p>Confirm that the student or guardian received the camera attendance notice and freely agreed to this use. For minors, record verified guardian consent.</p>
            <form method="POST" data-biometric-reauth="record camera attendance consent" data-biometric-reauth-scope="admin.student.face-attendance-consent.store:{{ $student->getKey() }}" action="{{ route('admin.student.face-attendance-consent.store', $student) }}" class="d-grid gap-3">
                @csrf
                <label>Consent given by
                    <select name="source" class="form-select" required>
                        <option value="">Choose who gave consent</option>
                        <option value="adult_student">Verified adult student</option>
                        <option value="guardian">Verified parent or legal guardian</option>
                    </select>
                </label>
                <label><input type="checkbox" name="documented" value="1" required> The school has verified and documented consent.</label>
                <div><button type="submit" class="af-btn af-btn-primary">Record consent</button></div>
            </form>
        @endif
    </div>
</x-more>
@endif

@push('scripts')
<script @cspNonce>
document.querySelectorAll('[data-face-photo]').forEach(function (photo) {
    function showUnavailablePhoto() {
        photo.hidden = true;
        photo.style.display = 'none';
        const fallback = photo.closest('[data-face-photo-frame]')?.querySelector('[data-face-photo-fallback]');
        if (fallback) {
            fallback.hidden = false;
            fallback.style.display = 'flex';
        }
    }
    photo.addEventListener('error', showUnavailablePhoto, { once: true });
    if (photo.complete && photo.naturalWidth === 0) showUnavailablePhoto();
});
</script>
@endpush

<!-- Linked Parents / Guardians Management -->
<div class="adm-card" style="margin-bottom:24px;">
    <div class="adm-card-head" style="display:flex;justify-content:space-between;align-items:center;">
        <div class="adm-card-title">
            <div class="adm-card-icon"><i class="bi bi-people-fill"></i></div>
            Linked Parents &amp; Guardians
        </div>
        <div style="display:flex;align-items:center;gap:10px;">
            <span class="badge" style="background:rgba(207,164,111,0.15);color:#cfa46f;border:1px solid rgba(207,164,111,0.3);font-size:0.75rem;padding:5px 10px;border-radius:8px;">
                {{ $student->parents->count() }} Connected
            </span>
            @if($canMutate)
            <button type="button" onclick="openLinkParentModal()" class="af-btn af-btn-primary" style="font-size:0.8rem;padding:6px 14px;">
                <i class="bi bi-person-plus-fill me-1"></i> Link Parent Account
            </button>
            @endif
        </div>
    </div>
    <div style="padding:16px 24px;">
        @if($student->parents->isNotEmpty())
        <div style="display:flex;flex-direction:column;gap:12px;">
            @foreach($student->parents as $parent)
            <div style="display:flex;align-items:center;justify-content:space-between;padding:14px 16px;background:var(--af-surface-2);border:1px solid var(--af-border);border-radius:12px;gap:12px;flex-wrap:wrap;">
                <div style="display:flex;align-items:center;gap:12px;min-width:0;flex:1 1 240px;overflow-wrap:anywhere;">
                    <img src="{{ $parent->profile_photo_url }}" alt="{{ $parent->name }}" style="width:42px;height:42px;border-radius:50%;object-fit:cover;border:2px solid var(--af-border);">
                    <div style="min-width:0;flex:1;">
                        <div style="font-weight:700;color:var(--af-text);font-size:0.95rem;">{{ $parent->name }}</div>
                        <div style="font-size:0.78rem;color:var(--af-text-secondary);display:flex;gap:10px;flex-wrap:wrap;margin-top:2px;">
                            <span><i class="bi bi-envelope me-1"></i>{{ $parent->email }}</span>
                            @if($parent->phone)
                                <span><i class="bi bi-phone me-1"></i>{{ $parent->phone }}</span>
                            @endif
                            <span class="badge" style="background:rgba(52,211,153,0.14);color:#6ee7b7;border:1px solid rgba(52,211,153,0.3);font-size:0.75rem;padding:2px 8px;border-radius:99px;">
                                <i class="bi bi-check-circle-fill me-1"></i>Authorized
                            </span>
                        </div>
                    </div>
                </div>
                @if($canMutate)
                <form action="{{ route('admin.student.unlink_parent', [$student, $parent]) }}" method="POST" data-af-confirm="Unlink parent {{ $parent->name }} from this student?" data-af-confirm-title="Unlink parent" data-af-confirm-label="Unlink" data-af-confirm-tone="danger" style="margin:0;">
                    @csrf
                    @method('DELETE')
                    <button type="submit" class="af-btn" style="background:rgba(248,113,113,0.14);color:#fca5a5;border:1px solid rgba(248,113,113,0.32);font-size:0.8rem;padding:6px 12px;">
                        <i class="bi bi-link-45deg me-1"></i>Unlink
                    </button>
                </form>
                @endif
            </div>
            @endforeach
        </div>
        @else
        <div style="text-align:center;padding:24px 16px;color:var(--af-text-secondary);font-size:0.88rem;background:var(--af-surface-2);border:1px dashed var(--af-border-strong);border-radius:12px;">
            <i class="bi bi-person-x" style="font-size:2rem;color:var(--af-text-muted);display:block;margin-bottom:6px;"></i>
            <div style="font-weight:700;color:var(--af-text);margin-bottom:4px;">No Parents / Guardians Linked</div>
            <p style="font-size:0.8rem;color:var(--af-text-secondary);margin-bottom:0;">
                {{ $canMutate ? 'Click "Link Parent Account" above to associate a registered parent account with this student.' : 'No registered parent account is currently linked to this student.' }}
            </p>
        </div>
        @endif
    </div>
</div>

<!-- Attendance Records -->
<div class="adm-card">
    <div class="adm-card-head">
        <div class="adm-card-title">
            <div class="adm-card-icon"><i class="bi bi-clock-history"></i></div>
            Attendance History
        </div>
        <span style="font-size:.78rem;color:#94a3b8;">{{ $total }} total records</span>
    </div>
    <div style="overflow-x:auto;-webkit-overflow-scrolling:touch;">
        <table class="adm-table history-table">
            <thead>
                <tr>
                    <th>#</th>
                    <th>Date</th>
                    <th>Subject</th>
                    <th>Status</th>
                    <th>Time In</th>
                </tr>
            </thead>
            <tbody id="attendanceHistoryRows">
                @forelse($records as $i => $record)
                <tr @if($i >= 10) hidden @endif>
                    <td data-label="#" style="color:#cbd5e1;font-size:.78rem;">{{ $i + 1 }}</td>
                    <td data-label="Date">
                        <div class="attendance-date" style="white-space:nowrap;">{{ \Carbon\Carbon::parse($record->date)->format('M d, Y') }}</div>
                        <div class="attendance-day">{{ \Carbon\Carbon::parse($record->date)->format('l') }}</div>
                    </td>
                    <td data-label="Subject" class="attendance-subject">{{ $record->subject->name ?? $record->subject_code }}</td>
                    <td data-label="Status">
                        @if($record->excused || $record->status === 'Excused')
                            <span class="badge-excused">Excused</span>
                        @elseif($record->status === 'Present')
                            <span class="badge-present">Present</span>
                        @elseif($record->status === 'Late')
                            <span class="badge-late">Late</span>
                        @else
                            <span class="badge-absent">Absent</span>
                        @endif
                    </td>
                    <td data-label="Time In" class="attendance-time">{{ $record->time_in ? \Carbon\Carbon::parse($record->time_in)->format('h:i A') : '—' }}</td>
                </tr>
                @empty
                <tr>
                    <td colspan="5">
                        <div class="empty-state">
                            <i class="bi bi-inbox"></i>
                            <p>No attendance records for this student.</p>
                        </div>
                    </td>
                </tr>
                @endforelse
            </tbody>
        </table>
    </div>
    @if($total > 10)
        <div class="history-more"><button type="button" class="af-btn af-btn-ghost" data-show-more="attendanceHistoryRows">Show more</button></div>
    @endif
</div>

@if($canMutate)
<div class="modal fade" id="warningModal" tabindex="-1" role="dialog" aria-modal="true" aria-labelledby="warningModalTitle">
    <div class="modal-dialog">
        <div class="modal-content" style="border-radius: 14px; border: 1px solid rgba(255,255,255,0.1); background: rgba(26,14,11,0.95); box-shadow: 0 10px 40px rgba(0,0,0,0.5);">
            <div class="modal-header" style="border-bottom: 1px solid rgba(255,255,255,0.05);">
                <h5 class="modal-title" id="warningModalTitle" style="color: var(--af-text);">
                    <i class="bi bi-exclamation-triangle" style="color: #dc2626;"></i>
                    Send Warning to {{ $student->name }}
                </h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <form data-guard-unsaved id="warningForm" method="POST" action="{{ route('admin.student.warn', $student) }}">
                @csrf
                <div class="modal-body" style="padding: 20px;">
                    <div class="mb-3">
                        <label class="adm-form-label">Subject</label>
                        <select name="subject_code" class="adm-input" required>
                            <option value="">Select Subject</option>
                            @php
                                $subjects = \App\Models\Subject::orderBy('name')->get();
                            @endphp
                            @foreach($subjects as $subject)
                                <option value="{{ $subject->code }}">{{ $subject->code }} - {{ $subject->name }}</option>
                            @endforeach
                        </select>
                    </div>
                    
                    <div class="mb-3">
                        <label class="adm-form-label">Warning Type</label>
                        <select name="type" class="adm-input" required onchange="toggleCustomMessage()">
                            <option value="warning_2">2 Consecutive Absences</option>
                            <option value="warning_3">3+ Absences (Final Notice)</option>
                            <option value="warning_consecutive_3">3 Consecutive Absences (OSAS Readmission Required)</option>
                            <option value="custom">Custom Message</option>
                        </select>
                    </div>
                    
                    <div class="mb-3" id="customMessageDiv" style="display: none;">
                        <label class="adm-form-label">Custom Message</label>
                        <textarea name="message" class="adm-input" rows="3" placeholder="Enter your custom warning message..."></textarea>
                    </div>
                </div>
                <div class="modal-footer" style="border-top: 1px solid rgba(255,255,255,0.05); padding: 16px 20px;">
                    <button type="button" class="af-btn af-btn-ghost" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="af-btn af-btn-primary" style="background: linear-gradient(135deg, #dc2626 0%, #991b1b 100%); border-color: #b91c1c;">
                        <i class="bi bi-send"></i> Send Warning
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- Link Parent Account Modal -->
<div class="modal fade" id="linkParentModal" tabindex="-1" role="dialog" aria-modal="true" aria-labelledby="linkParentModalTitle">
    <div class="modal-dialog">
        <div class="modal-content" style="border-radius: 14px; border: 1px solid rgba(255,255,255,0.1); background: rgba(26,14,11,0.95); box-shadow: 0 10px 40px rgba(0,0,0,0.5);">
            <div class="modal-header" style="border-bottom: 1px solid rgba(255,255,255,0.05);">
                <h5 class="modal-title" id="linkParentModalTitle" style="color: var(--af-text);">
                    <i class="bi bi-person-plus-fill text-gold me-2"></i>
                    Link Parent to {{ $student->name }}
                </h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <form id="linkParentForm" method="POST" action="{{ route('admin.student.link_parent', $student) }}">
                @csrf
                <div class="modal-body" style="padding: 20px;">
                    <div class="mb-3">
                        <label class="adm-form-label">
                            Select Parent / Guardian Account
                        </label>
                        @if(isset($availableParents) && $availableParents->isNotEmpty())
                            <select name="parent_id" class="adm-input" required style="width:100%;">
                                <option value="">-- Choose Registered Parent --</option>
                                @foreach($availableParents as $p)
                                    <option value="{{ $p->id }}">{{ $p->name }} ({{ $p->email }}{{ $p->phone ? ' • ' . $p->phone : '' }})</option>
                                @endforeach
                            </select>
                        @else
                            <div style="padding:14px;background:rgba(239,68,68,0.1);border:1px solid rgba(239,68,68,0.25);border-radius:10px;color:#fca5a5;font-size:0.85rem;">
                                No other active parent accounts found to link. Create a parent account first if needed.
                            </div>
                        @endif
                    </div>
                    <div style="background:rgba(207,164,111,0.06);border:1px solid rgba(207,164,111,0.15);border-radius:10px;padding:12px;font-size:0.78rem;color:#e6dbce;line-height:1.45;">
                        <i class="bi bi-info-circle me-1 text-gold"></i>
                        Linking directly as an Administrator binds the accounts immediately and updates the student's primary guardian email address for automated attendance notifications.
                    </div>
                </div>
                <div class="modal-footer" style="border-top: 1px solid rgba(255,255,255,0.05); padding: 16px 20px;">
                    <button type="button" class="af-btn af-btn-ghost" data-bs-dismiss="modal">Cancel</button>
                    @if(isset($availableParents) && $availableParents->isNotEmpty())
                    <button type="submit" class="af-btn af-btn-primary">
                        <i class="bi bi-link-45deg me-1"></i> Confirm &amp; Link Parent
                    </button>
                    @endif
                </div>
            </form>
        </div>
    </div>
</div>

<script @cspNonce>
function openWarningModal(studentId, studentName) {
    bootstrap.Modal.getOrCreateInstance(document.getElementById('warningModal')).show();
}

function openLinkParentModal() {
    bootstrap.Modal.getOrCreateInstance(document.getElementById('linkParentModal')).show();
}

function toggleCustomMessage() {
    const type = document.querySelector('select[name="type"]').value;
    const customDiv = document.getElementById('customMessageDiv');
    customDiv.style.display = type === 'custom' ? 'block' : 'none';
}
</script>
@endif

@endsection
