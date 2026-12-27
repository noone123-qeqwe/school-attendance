@extends('layouts.app')

@section('page-title', 'My Profile')
@section('content')
@php
    $authUser = Auth::user();
    $academicTokens = array_values(array_filter([
        $authUser->course,
        filled($authUser->year_level) ? 'Year ' . $authUser->year_level : null,
        filled($authUser->semester) ? 'Sem ' . $authUser->semester : null,
        filled($authUser->section) ? 'Sec ' . $authUser->section : null,
    ]));
    $allRecords   = $authUser->attendances ?? collect();
    $totalPresent = $allRecords->where('status', 'Present')->where('excused', false)->count();
    $totalLate    = $allRecords->where('status', 'Late')->where('excused', false)->count();
    $totalAbsent  = $allRecords->where('status', 'Absent')->where('excused', false)->count();
    $totalExcused = $allRecords->where('excused', true)->count();
    $totalAll     = $allRecords->count();
    $onTimeShare  = $totalAll > 0 ? round(($totalPresent / $totalAll) * 100) : 0;
    $presentPct   = $totalAll > 0 ? round(($totalPresent / $totalAll) * 100, 1) : 0;
    $latePct      = $totalAll > 0 ? round(($totalLate / $totalAll) * 100, 1) : 0;
    $absentPct    = $totalAll > 0 ? round(($totalAbsent / $totalAll) * 100, 1) : 0;
    $excusedPct   = $totalAll > 0 ? round(($totalExcused / $totalAll) * 100, 1) : 0;
    $binding      = $user->deviceBinding;
    $hasFaceEnrollment = app(\App\Services\ProfileFacePhotoService::class)->hasCameraEnrollment($authUser);
@endphp

<div class="sf-profile-page">
    <header class="sf-page-head sf-profile-page-head">
        <div class="sf-profile-head-copy">
            <h1 data-same-title>My Profile</h1>
            <p>Your details, attendance, and sign-in methods</p>
        </div>
        <div class="sf-page-actions sf-profile-head-actions">
            <a href="{{ route('settings') }}" class="sf-btn sf-btn-secondary">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <circle cx="12" cy="12" r="3"></circle>
                    <path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 1 1-2.83 2.83l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 1 1-4 0v-.09A1.65 1.65 0 0 0 9 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 1 1-2.83-2.83l.06-.06a1.65 1.65 0 0 0 .33-1.82 1.65 1.65 0 0 0-1.51-1H3a2 2 0 1 1 0-4h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 1 1 2.83-2.83l.06.06a1.65 1.65 0 0 0 1.82.33H9a1.65 1.65 0 0 0 1-1.51V3a2 2 0 1 1 4 0v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 1 1 2.83 2.83l-.06.06a1.65 1.65 0 0 0-.33 1.82V9c.26.6.85 1 1.51 1H21a2 2 0 1 1 0 4h-.09a1.65 1.65 0 0 0-1.51 1z"></path>
                </svg>
                <span>Account Settings</span>
            </a>
        </div>
    </header>

    <div class="sf-profile-layout">
        <div class="sf-profile-side">
    {{-- Identity Hero Card --}}
    <section class="sf-card sf-profile-hero sf-profile-hero--card" aria-label="Student profile summary">
        <x-profile-photo-manager :user="$authUser" :size="104" avatar-id="studentAvatarDisplay" :show-overlay-trigger="false" />

        <div class="sf-profile-identity">
            <h2 class="sf-profile-name">{{ $authUser->name }}</h2>

            @if(count($academicTokens) > 0)
                <div class="sf-profile-chips" aria-label="Academic enrollment details">
                    @foreach($academicTokens as $token)
                        <span class="sf-profile-chip">{{ $token }}</span>
                    @endforeach
                </div>
            @endif

            @if($authUser->student_number)
                <button type="button"
                        class="sf-profile-id-pill sf-mono"
                        data-copy-id="{{ $authUser->student_number }}"
                        onclick="navigator.clipboard?.writeText(this.dataset.copyId); window.showToast?.('Student ID copied!', 'info');"
                        title="Copy Student ID">
                    <span>ID {{ $authUser->student_number }}</span>
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <rect x="9" y="9" width="13" height="13" rx="2" ry="2"></rect>
                        <path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"></path>
                    </svg>
                </button>
            @endif
        </div>

        <label for="ppmFileInput"
               class="sf-btn sf-btn-secondary sf-profile-action-btn"
               tabindex="0"
               role="button"
               onkeydown="if(event.key==='Enter'||event.key===' '){event.preventDefault();this.click();}">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                <path d="M23 19a2 2 0 0 1-2 2H3a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h4l2-3h6l2 3h4a2 2 0 0 1 2 2z"></path>
                <circle cx="12" cy="13" r="4"></circle>
            </svg>
            <span>Change photo</span>
        </label>
    </section>

    {{-- Contact Details --}}
    <section class="sf-card">
        <div class="sf-card-head">
            <h2 class="sf-card-title">Contact details</h2>
            <a href="{{ route('settings') }}#tab-credentials" class="sf-link sf-profile-edit">Edit</a>
        </div>
        <dl class="sf-contact-list">
            <div class="sf-contact-row">
                <span class="sf-contact-icon" aria-hidden="true">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                        <path d="M4 4h16c1.1 0 2 .9 2 2v12c0 1.1-.9 2-2 2H4c-1.1 0-2-.9-2-2V6c0-1.1.9-2 2-2z"></path>
                        <polyline points="22,6 12,13 2,6"></polyline>
                    </svg>
                </span>
                <dt class="sf-label sf-contact-label">Email address</dt>
                <dd class="sf-contact-value">{{ $authUser->email ?: 'Not provided' }}</dd>
            </div>
            <div class="sf-contact-row">
                <span class="sf-contact-icon" aria-hidden="true">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                        <rect x="5" y="2" width="14" height="20" rx="2" ry="2"></rect>
                        <line x1="12" y1="18" x2="12.01" y2="18"></line>
                    </svg>
                </span>
                <dt class="sf-label sf-contact-label">Mobile phone number</dt>
                <dd class="sf-contact-value {{ $authUser->phone ? '' : 'is-empty' }}">
                    <span>{{ $authUser->phone ?: 'Not provided' }}</span>
                    @if(!$authUser->phone)
                        <a href="{{ route('settings') }}#tab-credentials" class="sf-link sf-contact-add-link">Add in Settings →</a>
                    @endif
                </dd>
            </div>
        </dl>
    </section>
        </div>

        <div class="sf-profile-main">
        {{-- Attendance Summary --}}
        <section class="sf-card">
            <div class="sf-card-head">
                <h2 class="sf-card-title">Attendance Summary</h2>
                <a href="{{ route('student.calendar') }}#attendance-records" class="sf-link">View records →</a>
            </div>
            <div class="sf-card-body sf-profile-att-body">
                <p class="sf-profile-att-lead">
                    @if($totalAll > 0)
                        <strong>{{ $onTimeShare }}%</strong> on time across {{ $totalAll }} {{ $totalAll === 1 ? 'class' : 'classes' }}
                    @else
                        No attendance recorded yet. Your first check-in will show here.
                    @endif
                </p>
                @if($totalAll > 0)
                    <div class="sf-att-bar" aria-label="Attendance distribution: {{ $totalPresent }} present, {{ $totalLate }} late, {{ $totalAbsent }} absent, {{ $totalExcused }} excused">
                        @if($totalPresent > 0)<span class="sf-att-bar-seg is-present" style="width: {{ $presentPct }}%;"></span>@endif
                        @if($totalLate > 0)<span class="sf-att-bar-seg is-late" style="width: {{ $latePct }}%;"></span>@endif
                        @if($totalAbsent > 0)<span class="sf-att-bar-seg is-absent" style="width: {{ $absentPct }}%;"></span>@endif
                        @if($totalExcused > 0)<span class="sf-att-bar-seg is-excused" style="width: {{ $excusedPct }}%;"></span>@endif
                    </div>
                @endif
                <div class="sf-stat-grid-4">
                    <div class="sf-info-tile"><small>Present</small><strong style="color:var(--sf-emerald);">{{ $totalPresent }}</strong></div>
                    <div class="sf-info-tile"><small>Late</small><strong style="color:var(--sf-amber-text);">{{ $totalLate }}</strong></div>
                    <div class="sf-info-tile"><small>Absent</small><strong style="color:var(--sf-danger);">{{ $totalAbsent }}</strong></div>
                    <div class="sf-info-tile"><small>Excused</small><strong style="color:var(--sf-sky);">{{ $totalExcused }}</strong></div>
                </div>
                <div class="sf-profile-att-foot">
                    <span class="sf-profile-device-status {{ $binding ? 'is-bound' : '' }}">
                        <span class="sf-profile-status-dot" aria-hidden="true"></span>
                        <span>{{ $binding ? 'Device bound: ' . ($binding->device_name ?: 'Authorized') : 'No attendance device bound yet' }}</span>
                    </span>
                </div>
            </div>
        </section>

        {{-- Academic Record --}}
        <section class="sf-card">
            <div class="sf-card-head">
                <h2 class="sf-card-title">Academic Record</h2>
                <span class="sf-pill">Managed by Registrar</span>
            </div>
            <div class="sf-academic-grid sf-form-grid-2">
                <div class="sf-academic-cell">
                    <small>Student ID</small>
                    <strong class="sf-mono">{{ $authUser->student_number ?: 'Not Assigned' }}</strong>
                </div>
                <div class="sf-academic-cell">
                    <small>Program</small>
                    <strong>{{ $authUser->course ?: '—' }}</strong>
                </div>
                <div class="sf-academic-cell">
                    <small>Year Level</small>
                    <strong>{{ $authUser->year_level ? 'Year ' . $authUser->year_level : '—' }}</strong>
                </div>
                <div class="sf-academic-cell">
                    <small>Semester</small>
                    <strong>{{ $authUser->semester ? 'Semester ' . $authUser->semester : '—' }}</strong>
                </div>
            </div>
        </section>

    {{-- Device Biometrics Card (preserves partials.profile-device-passkey-capability) --}}
    <section class="sf-card">
        <div class="sf-card-head">
            <div class="sf-profile-bio-head">
                <h2 class="sf-card-title">Fingerprint &amp; face sign-in</h2>
                <span class="sf-pill {{ $hasFaceEnrollment ? 'is-emerald' : '' }}">
                    {{ $hasFaceEnrollment ? 'Face enrolled' : 'Face not set up' }}
                </span>
            </div>
            <a href="{{ route('settings') }}#tab-biometrics" class="sf-link">Manage in Settings →</a>
        </div>
        <div class="sf-card-body">
            <div id="webauthnUnsupported" role="status" class="sf-flash is-warning" style="display:none;">
                <span id="webauthnUnsupportedMsg">Fingerprint or face sign-in is unavailable on this device.</span>
            </div>
            <div id="deviceList" style="margin-bottom:12px;">
                <div id="noDevices" style="font-size:0.78125rem;color:var(--sf-text-muted);">No biometric sign-in registered yet.</div>
            </div>
            <div class="sf-profile-bio-actions">
                <button type="button" onclick="registerDevicePasskey()" id="registerFpBtn" disabled class="sf-btn sf-btn-primary">
                    Register device biometrics
                </button>
                <a href="{{ route('settings.biometrics.face') }}" class="sf-btn sf-btn-secondary">
                    {{ $hasFaceEnrollment ? 'Update Face Recognition' : 'Face Recognition Setup' }}
                </a>
            </div>
            <div id="fpMessage" style="display:none;margin-top:10px;font-size:0.78125rem;"></div>
        </div>
    </section>
        </div>
    </div>
</div>

@include('partials.profile-device-passkey-capability')
@endsection
