@extends('layouts.app')
@section('page-title', 'My Children')

@section('content')
<div class="pf-stack">
    <div class="d-none d-md-block">
        <x-back-link :href="route('parent.dashboard')" label="Back to Family Overview" variant="plain" class="d-none d-md-inline-flex" />
    </div>

    <div class="pf-children-grid">
        {{-- Left Column: Linked Children List --}}
        <section class="pf-card pf-stack" style="gap:12px;">
            <div class="pf-card-head" style="margin-bottom:2px;">
                <div>
                    <h2 class="pf-card-title" style="font-size:0.9375rem;">Linked Students ({{ $linkedChildren->count() }})</h2>
                    <p class="pf-card-sub" style="margin:3px 0 0;">Connected student accounts monitored by your guardian profile.</p>
                </div>
            </div>

            @forelse($linkedChildren as $child)
                @php
                    $parts = preg_split('/\s+/', trim((string) $child->name)) ?: [];
                    $cInitials = mb_strtoupper(mb_substr($parts[0] ?? 'S', 0, 1))
                        . (count($parts) > 1 ? mb_strtoupper(mb_substr($parts[count($parts) - 1], 0, 1)) : mb_strtoupper(mb_substr($parts[0] ?? 'T', 1, 1)));
                    $hasAvatar = !empty($child->profile_image);
                    $avatarUrl = $hasAvatar
                        ? (str_starts_with($child->profile_image, 'http') ? $child->profile_image : public_storage_url($child->profile_image))
                        : null;
                    $courseInfo = trim(($child->course ?: 'Student') . ($child->section ? ' ' . $child->section : '')) . ' · Year ' . ($child->year_level ?: '1') . ' · Sem ' . ($child->semester ?: '1');
                @endphp
                <div class="pf-child-row-card" data-menu-row id="child-tile-{{ $child->id }}">
                    <div class="pf-child-row-info">
                        <div class="pf-child-avatar-sq">
                            @if($hasAvatar)
                                <img src="{{ $avatarUrl }}" alt="{{ $child->name }}">
                            @else
                                {{ trim($cInitials) ?: 'ST' }}
                            @endif
                        </div>
                        <div style="min-width:0;flex:1;">
                            <div style="font-size:0.84375rem;font-weight:600;color:var(--pf-text);overflow-wrap:anywhere;">{{ $child->name }}</div>
                            <div class="pf-card-sub" style="margin-top:2px;line-height:1.4;">
                                @if($child->student_number)
                                    <span class="pf-mono" style="color:var(--pf-rose);">{{ $child->student_number }}</span> ·
                                @endif
                                {{ $courseInfo }}
                            </div>
                        </div>
                    </div>

                    <div class="pf-child-row-actions">
                        <a href="{{ route('parent.dashboard', ['child_id' => $child->id]) }}" class="pf-btn pf-btn-ghost is-sm" style="color:var(--pf-rose);">View</a>
                        <x-action-menu label="Actions for {{ $child->name }}">
                        <a href="{{ route('parent.calendar', ['child_id' => $child->id]) }}"><i class="bi bi-calendar3" aria-hidden="true"></i> Attendance</a>
                        <button type="button"
                                class="is-danger"
                                data-unlink-child-id="{{ $child->id }}"
                                data-unlink-child-name="{{ $child->name }}"><i class="bi bi-person-dash" aria-hidden="true"></i> Unlink</button>
                        </x-action-menu>
                    </div>
                </div>
            @empty
                <div class="pf-empty" style="padding:26px 14px;border:1px dashed var(--pf-border-strong);border-radius:12px;">
                    <p class="pf-empty-title" style="font-size:0.84375rem;">No students linked yet</p>
                    <p class="pf-empty-text">Use the wizard beside this panel to connect your child's student account.</p>
                </div>
            @endforelse
        </section>

        {{-- Right Column: Link Another Student Wizard --}}
        <section class="pf-card">
            <div style="margin-bottom:14px;">
                <h2 class="pf-card-title" style="font-size:0.9375rem;">Link Another Student</h2>
                <p class="pf-card-sub" style="margin:3px 0 0;">Connect a student using their 6-digit link code (fastest) or Student ID + school email code.</p>
            </div>

            <div class="pf-seg-tabs" style="width:100%;display:grid;grid-template-columns:1fr 1fr;margin-bottom:14px;">
                <button type="button" class="pf-seg-tab active" id="tabBtnCode" data-link-method="code" aria-controls="methodCodeSection" aria-pressed="true">
                    <span>Link Code</span>
                </button>
                <button type="button" class="pf-seg-tab" id="tabBtnOtp" data-link-method="otp" aria-controls="methodOtpSection" aria-pressed="false">
                    <span>Student ID + Email</span>
                </button>
            </div>

            {{-- METHOD 1: INSTANT 6-DIGIT LINK CODE --}}
            <div id="methodCodeSection" class="pf-stack" style="gap:12px;">
                <div class="pf-note-box">
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="var(--pf-rose)" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="flex-shrink:0;margin-top:2px;" aria-hidden="true"><polygon points="13 2 3 14 12 14 11 22 21 10 12 10 13 2"/></svg>
                    <div>
                        Ask your child for their <strong style="color:var(--pf-text);">Student ID</strong> and <strong style="color:var(--pf-text);">6-digit link code</strong> from <strong style="color:var(--pf-text);">Student Portal &gt; Settings &gt; Guardians</strong>.
                    </div>
                </div>

                <div>
                    <label class="pf-label" for="instant_student_number">Child's Student ID</label>
                    <input type="text" id="instant_student_number" class="pf-input" placeholder="e.g. 1234567" maxlength="50" autocomplete="off" inputmode="text">
                </div>

                <div>
                    <label class="pf-label" for="instant_code">6-Digit Link Code</label>
                    <input type="text" id="instant_code" inputmode="numeric" class="pf-input pf-code-input" placeholder="000000" maxlength="6" autocomplete="one-time-code">
                    <div class="pf-card-sub" style="margin-top:5px;">Link codes expire 15 minutes after the student generates them.</div>
                </div>

                <button type="button" id="btn-verify-code" class="pf-btn pf-btn-primary pf-btn-full is-lg">
                    Verify &amp; Link Student
                </button>
            </div>

            {{-- METHOD 2: STUDENT NUMBER + EMAIL OTP --}}
            <div id="methodOtpSection" style="display:none;">
                <div style="display:flex;align-items:center;justify-content:center;gap:10px;margin-bottom:14px;font-size:0.75rem;font-weight:600;">
                    <span id="dot1" style="color:var(--pf-rose);">1. Student ID</span>
                    <span style="color:var(--pf-text-muted);">&rarr;</span>
                    <span id="dot2" style="color:var(--pf-text-muted);">2. Email Code</span>
                </div>

                <div id="step1" class="pf-stack" style="gap:12px;">
                    <div class="pf-note-box">
                        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="var(--pf-rose)" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="flex-shrink:0;margin-top:2px;" aria-hidden="true"><rect width="20" height="16" x="2" y="4" rx="2"/><path d="m22 7-8.97 5.7a1.94 1.94 0 0 1-2.06 0L2 7"/></svg>
                        <div>Enter your child's <strong style="color:var(--pf-text);">Student ID</strong>. We will send a 6-digit confirmation code to their registered school email.</div>
                    </div>

                    <div>
                        <label class="pf-label" for="student_number">Child's Student ID</label>
                        <input type="text" id="student_number" class="pf-input" placeholder="e.g. 1234567" maxlength="50" autocomplete="off">
                    </div>

                    <button type="button" id="btn-send-otp" class="pf-btn pf-btn-primary pf-btn-full is-lg">
                        Send Confirmation Code
                    </button>
                </div>

                <div id="step2" class="pf-stack" style="display:none;gap:12px;">
                    <div class="pf-standing-good">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect width="20" height="16" x="2" y="4" rx="2"/><path d="m22 7-8.97 5.7a1.94 1.94 0 0 1-2.06 0L2 7"/></svg>
                        <div>
                            <div class="pf-standing-good-title">Confirmation code sent</div>
                            <div class="pf-standing-good-text">Ask your child for the 6-digit code sent to their school email.</div>
                        </div>
                    </div>

                    <div>
                        <label class="pf-label" for="otp_code">6-Digit Confirmation Code</label>
                        <input type="text" id="otp_code" inputmode="numeric" class="pf-input pf-code-input" placeholder="000000" maxlength="6" autocomplete="one-time-code">
                    </div>

                    <div style="display:grid;grid-template-columns:1fr 1fr;gap:8px;">
                        <button type="button" id="btn-back" class="pf-btn pf-btn-ghost is-lg ui-step-back"><x-back-arrow /> Back</button>
                        <button type="button" id="btn-verify-otp" class="pf-btn pf-btn-primary is-lg">Link Student</button>
                    </div>
                </div>
            </div>

            <div id="status-message" role="status" aria-live="polite" style="display:none;margin-top:14px;padding:11px 14px;border-radius:10px;font-size:0.78125rem;text-align:center;"></div>
        </section>
    </div>
</div>

<script @cspNonce>
function switchMethodTab(method) {
    const codeSection = document.getElementById('methodCodeSection');
    const otpSection = document.getElementById('methodOtpSection');
    const tabCode = document.getElementById('tabBtnCode');
    const tabOtp = document.getElementById('tabBtnOtp');
    const statusMsg = document.getElementById('status-message');
    if (statusMsg) statusMsg.style.display = 'none';

    tabCode.setAttribute('aria-pressed', String(method === 'code'));
    tabOtp.setAttribute('aria-pressed', String(method !== 'code'));
    if (method === 'code') {
        codeSection.style.display = 'flex';
        otpSection.style.display = 'none';
        tabCode.classList.add('active');
        tabOtp.classList.remove('active');
        document.getElementById('instant_student_number')?.focus();
    } else {
        codeSection.style.display = 'none';
        otpSection.style.display = 'block';
        tabCode.classList.remove('active');
        tabOtp.classList.add('active');
        document.getElementById('student_number')?.focus();
    }
}

function showStatus(message, isError) {
    const statusMsg = document.getElementById('status-message');
    if (!statusMsg) return;
    statusMsg.style.display = 'block';
    statusMsg.textContent = message;
    if (isError) {
        statusMsg.style.background = 'var(--pf-danger-bg)';
        statusMsg.style.color = 'var(--pf-danger)';
        statusMsg.style.border = '1px solid var(--pf-danger-border)';
    } else {
        statusMsg.style.background = 'var(--pf-emerald-bg)';
        statusMsg.style.color = 'var(--pf-emerald)';
        statusMsg.style.border = '1px solid var(--pf-emerald-border)';
    }
}

async function confirmUnlinkChild(studentId, studentName) {
    const confirmed = typeof window.pfConfirmAction === 'function'
        ? await window.pfConfirmAction({
            title: 'Disconnect Student',
            message: 'Are you sure you want to disconnect ' + studentName + ' from your account? You will no longer receive attendance alerts or access their records.',
            confirmLabel: 'Disconnect',
            danger: true,
        })
        : window.confirm('Are you sure you want to disconnect ' + studentName + ' from your account? You will no longer receive attendance alerts or access their records.');
    if (!confirmed) {
        return;
    }

    try {
        const response = await fetch('{{ route("parent.link.unlink") }}', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'Accept': 'application/json',
                'X-CSRF-TOKEN': '{{ csrf_token() }}'
            },
            body: JSON.stringify({ student_id: studentId })
        });
        const data = await response.json();
        if (data.success) {
            const tile = document.getElementById('child-tile-' + studentId);
            if (tile) tile.style.opacity = '0.35';
            showStatus(data.message || 'Student unlinked successfully.', false);
            setTimeout(() => window.location.reload(), 900);
        } else {
            showStatus(data.message || 'Failed to unlink student.', true);
        }
    } catch (e) {
        showStatus('Network error while unlinking student.', true);
    }
}

document.addEventListener('DOMContentLoaded', function () {
    document.querySelectorAll('[data-link-method]').forEach((btn) => {
        btn.addEventListener('click', () => switchMethodTab(btn.dataset.linkMethod));
    });

    document.querySelectorAll('[data-unlink-child-id]').forEach((btn) => {
        btn.addEventListener('click', () => {
            confirmUnlinkChild(Number(btn.dataset.unlinkChildId), btn.dataset.unlinkChildName || 'this student');
        });
    });

    const btnVerifyCode = document.getElementById('btn-verify-code');
    const instantCodeInput = document.getElementById('instant_code');
    const instantStudentNumberInput = document.getElementById('instant_student_number');
    const otpCodeInput = document.getElementById('otp_code');
    [instantCodeInput, otpCodeInput].forEach((input) => {
        input?.addEventListener('input', () => {
            input.value = input.value.replace(/\D/g, '').slice(0, 6);
        });
    });
    const step1 = document.getElementById('step1');
    const step2 = document.getElementById('step2');
    const dot1 = document.getElementById('dot1');
    const dot2 = document.getElementById('dot2');
    const btnSendOtp = document.getElementById('btn-send-otp');
    const btnVerifyOtp = document.getElementById('btn-verify-otp');
    const btnBack = document.getElementById('btn-back');

    const urlParams = new URLSearchParams(window.location.search);
    const codeParam = urlParams.get('code');
    const studentNumberParam = urlParams.get('student_number');
    if (codeParam && codeParam.length === 6 && instantCodeInput) {
        instantCodeInput.value = codeParam;
        switchMethodTab('code');
    }
    if (studentNumberParam && instantStudentNumberInput) {
        instantStudentNumberInput.value = studentNumberParam;
    }

    btnVerifyCode?.addEventListener('click', async () => {
        const code = instantCodeInput.value.trim();
        const studentNumber = instantStudentNumberInput.value.trim();
        if (code.length !== 6 || !/^\d+$/.test(code)) {
            showStatus('Please enter the 6-digit Link Code provided by the student.', true);
            instantCodeInput.focus();
            return;
        }
        if (!studentNumber) {
            showStatus('Please enter your child\'s Student ID as well as the Link Code.', true);
            instantStudentNumberInput.focus();
            return;
        }
        btnVerifyCode.disabled = true;
        btnVerifyCode.textContent = 'Verifying...';
        try {
            const response = await fetch('{{ route("parent.link.code") }}', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    'X-CSRF-TOKEN': '{{ csrf_token() }}'
                },
                body: JSON.stringify({ code: code, student_number: studentNumber })
            });
            const data = await response.json();
            if (data.success) {
                showStatus(data.message + ' Redirecting to overview...', false);
                setTimeout(() => { window.location.href = '{{ route("parent.dashboard") }}'; }, 1000);
            } else {
                showStatus(data.message || 'Invalid or expired code.', true);
                btnVerifyCode.disabled = false;
                btnVerifyCode.textContent = 'Verify & Link Student';
            }
        } catch (err) {
            showStatus('Network error while connecting. Please try again.', true);
            btnVerifyCode.disabled = false;
            btnVerifyCode.textContent = 'Verify & Link Student';
        }
    });

    btnSendOtp?.addEventListener('click', async () => {
        const studentNumber = document.getElementById('student_number').value.trim();
        if (!studentNumber || studentNumber.length < 3) {
            showStatus('Please enter a valid student ID.', true);
            return;
        }
        btnSendOtp.disabled = true;
        btnSendOtp.textContent = 'Sending...';
        try {
            const response = await fetch('{{ route("parent.link.send-otp") }}', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    'X-CSRF-TOKEN': '{{ csrf_token() }}'
                },
                body: JSON.stringify({ student_number: studentNumber })
            });
            const data = await response.json();
            if (data.success) {
                showStatus(data.message, false);
                step1.style.display = 'none';
                step2.style.display = 'flex';
                if (dot1 && dot2) {
                    dot1.style.color = 'var(--pf-text-muted)';
                    dot2.style.color = 'var(--pf-rose)';
                }
                document.getElementById('otp_code')?.focus();
            } else {
                showStatus(data.message || 'Unable to send the confirmation code.', true);
            }
        } catch (error) {
            showStatus('An unexpected error occurred.', true);
        }
        btnSendOtp.disabled = false;
        btnSendOtp.textContent = 'Send Confirmation Code';
    });

    btnBack?.addEventListener('click', () => {
        step2.style.display = 'none';
        step1.style.display = 'flex';
        if (dot1 && dot2) {
            dot1.style.color = 'var(--pf-rose)';
            dot2.style.color = 'var(--pf-text-muted)';
        }
    });

    btnVerifyOtp?.addEventListener('click', async () => {
        const studentNumber = document.getElementById('student_number').value.trim();
        const otp = document.getElementById('otp_code').value.trim();
        if (otp.length !== 6) {
            showStatus('Please enter the complete 6-digit confirmation code.', true);
            return;
        }
        btnVerifyOtp.disabled = true;
        btnVerifyOtp.textContent = 'Verifying...';
        try {
            const response = await fetch('{{ route("parent.link.verify-otp") }}', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    'X-CSRF-TOKEN': '{{ csrf_token() }}'
                },
                body: JSON.stringify({ student_number: studentNumber, otp: otp })
            });
            const data = await response.json();
            if (data.success) {
                showStatus(data.message + ' Redirecting to overview...', false);
                setTimeout(() => { window.location.href = '{{ route("parent.dashboard") }}'; }, 1000);
            } else {
                showStatus(data.message || 'That confirmation code is invalid or has expired.', true);
                btnVerifyOtp.disabled = false;
                btnVerifyOtp.textContent = 'Link Student';
            }
        } catch (error) {
            showStatus('An unexpected error occurred.', true);
            btnVerifyOtp.disabled = false;
            btnVerifyOtp.textContent = 'Link Student';
        }
    });
});
</script>
@endsection
