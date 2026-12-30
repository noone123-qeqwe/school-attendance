@extends('layouts.app')

@section('page-title', 'Settings')
@section('role-sidebar')
    @include('layouts.sidebars.settings', ['settingsUser' => $teacher])
@endsection

@section('content')
@php
    $prefs = is_string($teacher->notification_preferences)
        ? json_decode($teacher->notification_preferences, true)
        : (is_array($teacher->notification_preferences) ? $teacher->notification_preferences : []);
    $emailNotif = $prefs['email'] ?? true;
    $pushNotif = $prefs['push'] ?? true;
    $mobileNavGroups = \App\Support\SettingsNavigation::groups($teacher);
    $assignedCount = $assignedClassesCount ?? 0;
    $unusedRecoveryCount = (int) ($unusedRecoveryCodesCount ?? 0);
    $lastRecoveryAt = $lastRecoveryGeneratedAt ?? null;
    $facultySubline = collect([
        $teacher->position ?: 'Faculty Member',
        $teacher->department ?: null,
    ])->filter()->implode(' · ');
    $hasEmailError = $errors->has('new_email') || $errors->has('current_password') || ($errors->has('otp') && old('new_email'));
    $hasPasswordError = $errors->has('password') || $errors->has('password_confirmation') || ($errors->has('otp') && !old('new_email'));
    $emailErrorMessage = $errors->first('new_email') ?: $errors->first('current_password') ?: $errors->first('otp');
    $passwordErrorMessage = $errors->first('password') ?: $errors->first('password_confirmation') ?: $errors->first('otp');
@endphp

<div class="sp teacher-settings"
     data-teacher-settings="{{ $teacher->id }}"
     data-settings-view="profile"
     data-settings-feedback="{{ $errors->any() || session('success') ? 'true' : 'false' }}"
     data-settings-email-error="{{ $hasEmailError ? 'true' : 'false' }}"
     data-settings-email-address-error="{{ $errors->has('new_email') ? 'true' : 'false' }}"
     data-settings-email-password-error="{{ $errors->has('current_password') ? 'true' : 'false' }}"
     data-settings-email-error-message="{{ $emailErrorMessage }}"
     data-settings-password-error="{{ $hasPasswordError ? 'true' : 'false' }}"
     data-settings-password-error-message="{{ $passwordErrorMessage }}">

    <header class="teacher-settings-heading">
        <button type="button" class="teacher-settings-back" data-account-back hidden>
            <x-back-arrow />
            <span data-account-back-label>Back to Email, phone &amp; password</span>
        </button>
        <h1 id="teacherSettingsPageTitle" tabindex="-1">Settings</h1>
        <p id="teacherSettingsPageDescription">Manage your faculty profile, account security, and notification preferences.</p>
    </header>

    @if($errors->any())
        <div class="ts-flash ts-flash-err" role="alert">
            <i class="bi bi-exclamation-circle-fill" aria-hidden="true"></i>
            <span>{{ $errors->first() }}</span>
        </div>
    @endif

    <section class="settings-main-content" id="teacherSettingsContent" aria-labelledby="teacherSettingsPageTitle">
        <nav class="settings-mobile-nav d-md-none" aria-label="Settings sections">
            @foreach($mobileNavGroups as $groupItems)
                @foreach($groupItems as $item)
                    <button type="button"
                            class="settings-mobile-pill {{ $item['destination'] === 'profile' ? 'active' : '' }}"
                            data-settings-page="{{ $item['destination'] }}"
                            aria-controls="teacherSettingsContent"
                            @if($item['destination'] === 'profile') aria-current="page" @endif>
                        <i class="bi {{ $item['icon'] }}" aria-hidden="true"></i>
                        <span>{{ $item['label'] }}</span>
                    </button>
                @endforeach
            @endforeach
        </nav>

        <!-- ── PANEL 1: PROFILE & FACULTY DETAILS ── -->
        <div id="tab-profile" class="spanel active ts-profile-panel">
            <section class="ts-profile-hero" aria-label="Faculty profile">
                <div class="ts-profile-hero-main">
                    <div class="ts-profile-hero-avatar">
                        <x-profile-photo-manager :user="$teacher" :size="76" avatar-id="teacherAvatarDisplay" />
                    </div>
                    <div class="ts-profile-hero-copy">
                        <div class="ts-profile-hero-title-row">
                            <h2 class="ts-profile-hero-name">{{ $teacher->name }}</h2>
                            <span class="ts-role-pill">Faculty</span>
                        </div>
                        @if($facultySubline !== '')
                            <p class="ts-profile-hero-meta">{{ $facultySubline }}</p>
                        @endif
                    </div>
                </div>
                <div class="ts-profile-hero-aside">
                    <span class="ts-status-pill is-emerald">
                        <span class="ts-status-dot" aria-hidden="true"></span>
                        <span>Active account</span>
                    </span>
                </div>
            </section>

            <section class="ts-card ts-faculty-details ts-user-information" aria-labelledby="teacherUserInformationTitle">
                <div class="ts-card-head">
                    <div class="ts-card-head-main">
                        <div class="ts-card-icon"><i class="bi bi-shield-check" aria-hidden="true"></i></div>
                        <div class="ts-card-head-copy">
                            <h2 class="ts-card-title" id="teacherUserInformationTitle">User Information</h2>
                            <p class="ts-card-sub">Verified institutional faculty record</p>
                        </div>
                    </div>
                    <span class="ts-status-pill">Registrar-managed</span>
                </div>
                <div class="ts-card-body">
                    <div class="ts-spec-grid ts-user-information-grid">
                        <div class="ts-spec-tile">
                            <div class="ts-spec-label">
                                <i class="bi bi-person-badge" aria-hidden="true"></i>
                                <span>Employee ID</span>
                            </div>
                            <div class="ts-spec-value">
                                <span class="ts-spec-value-text tf-mono">{{ $teacher->employee_id ?: 'Not Assigned' }}</span>
                                @if($teacher->employee_id)
                                    <button type="button"
                                            class="ts-copy-btn"
                                            data-copy="{{ $teacher->employee_id }}"
                                            data-copy-done="Employee ID copied."
                                            title="Copy Employee ID"
                                            aria-label="Copy Employee ID">
                                        <i class="bi bi-clipboard" aria-hidden="true"></i>
                                    </button>
                                @endif
                            </div>
                        </div>

                        <div class="ts-spec-tile">
                            <div class="ts-spec-label">
                                <i class="bi bi-envelope" aria-hidden="true"></i>
                                <span>Primary Email</span>
                            </div>
                            <div class="ts-spec-value">
                                <span class="ts-spec-value-text">{{ $teacher->email }}</span>
                                <button type="button"
                                        class="ts-copy-btn"
                                        data-copy="{{ $teacher->email }}"
                                        data-copy-done="Email address copied."
                                        title="Copy Email Address"
                                        aria-label="Copy Email Address">
                                    <i class="bi bi-clipboard" aria-hidden="true"></i>
                                </button>
                            </div>
                        </div>

                        <div class="ts-spec-tile">
                            <div class="ts-spec-label">
                                <i class="bi bi-building" aria-hidden="true"></i>
                                <span>Department</span>
                            </div>
                            <div class="ts-spec-value"><span class="ts-spec-value-text">{{ $teacher->department ?: 'Not Assigned' }}</span></div>
                        </div>

                        <div class="ts-spec-tile">
                            <div class="ts-spec-label">
                                <i class="bi bi-briefcase" aria-hidden="true"></i>
                                <span>Position</span>
                            </div>
                            <div class="ts-spec-value"><span class="ts-spec-value-text">{{ $teacher->position ?: 'Faculty Member' }}</span></div>
                        </div>

                        <div class="ts-spec-tile">
                            <div class="ts-spec-label">
                                <i class="bi bi-journal-bookmark" aria-hidden="true"></i>
                                <span>Assigned Classes</span>
                            </div>
                            <div class="ts-spec-value"><span class="ts-spec-value-text">{{ $assignedCount }} {{ \Illuminate\Support\Str::plural('class', $assignedCount) }}</span></div>
                        </div>

                        <div class="ts-spec-tile">
                            <div class="ts-spec-label">
                                <i class="bi bi-calendar3" aria-hidden="true"></i>
                                <span>Member Since</span>
                            </div>
                            <div class="ts-spec-value"><span class="ts-spec-value-text">{{ $teacher->created_at?->format('F j, Y') ?: '—' }}</span></div>
                        </div>
                    </div>
                </div>
            </section>
        </div>

        <!-- ── PANEL 2: EMAIL, PHONE & PASSWORD ── -->
        <div id="tab-credentials" class="spanel">
            <div class="ts-account-shortcuts" id="teacherCredentialShortcuts" hidden>
                <article class="ts-account-shortcut">
                    <span class="ts-account-shortcut-icon"><i class="bi bi-envelope-at" aria-hidden="true"></i></span>
                    <div class="ts-account-shortcut-copy">
                        <div class="ts-shortcut-head">
                            <strong>Email address</strong>
                            <span class="ts-status-pill is-emerald">Verified</span>
                        </div>
                        <div class="ts-shortcut-value">{{ $teacher->email }}</div>
                        <span class="ts-shortcut-desc">Used for sign-in, security codes, and faculty alerts.</span>
                    </div>
                    <button type="button" class="ts-shortcut-action" data-account-page="change-email">Change</button>
                </article>

                <article class="ts-account-shortcut">
                    <span class="ts-account-shortcut-icon"><i class="bi bi-key" aria-hidden="true"></i></span>
                    <div class="ts-account-shortcut-copy">
                        <div class="ts-shortcut-head">
                            <strong>Password</strong>
                            <span class="ts-status-pill">OTP protected</span>
                        </div>
                        <div class="ts-shortcut-value ts-password-dots" aria-hidden="true">&bull;&bull;&bull;&bull;&bull;&bull;&bull;&bull;&bull;&bull;&bull;&bull;</div>
                        <span class="ts-shortcut-desc">Verify a one-time code sent to your email before updating.</span>
                    </div>
                    <button type="button" class="ts-shortcut-action" data-account-page="change-password">Change</button>
                </article>

                <div class="ts-footnote-bar">
                    <i class="bi bi-shield-check" aria-hidden="true"></i>
                    <span>Updating your email or password automatically signs out other active sessions for account safety.</span>
                </div>
            </div>

            <div id="teacherCredentialFormGrid">
                <!-- Change Email Card -->
                <div class="ts-card" data-account-edit-source="email">
                    <div class="ts-card-head">
                        <div class="ts-card-head-main">
                            <div class="ts-card-icon"><i class="bi bi-envelope-check-fill" aria-hidden="true"></i></div>
                            <div class="ts-card-head-copy">
                                <div class="ts-card-title">Email address</div>
                                <div class="ts-card-sub">Used for account recovery, security codes, and notifications.</div>
                            </div>
                        </div>
                        <span class="ts-status-pill is-emerald">Verified</span>
                    </div>
                    <div class="ts-card-body">
                        <ol class="ts-edit-progress" id="emailEditProgress" aria-label="Email change steps">
                            <li aria-current="step" data-account-step="1">
                                <span class="ts-step-number">1</span>
                                <span>New email</span>
                            </li>
                            <li class="ts-step-divider" aria-hidden="true"></li>
                            <li data-account-step="2">
                                <span class="ts-step-number">2</span>
                                <span>Verify code</span>
                            </li>
                        </ol>
                        <div id="emailFormStatus" class="ts-edit-status" role="status" aria-live="polite" aria-atomic="true" hidden></div>

                        <div id="emailStep1">
                            <div class="ts-field-group">
                                <span class="ts-label">Current email address</span>
                                <div class="ts-input-display">
                                    <i class="bi bi-envelope-at-fill ts-input-display-icon" aria-hidden="true"></i>
                                    <span class="ts-input-val">{{ $teacher->email }}</span>
                                    <button type="button"
                                            class="ts-copy-btn"
                                            data-copy="{{ $teacher->email }}"
                                            data-copy-done="Email address copied."
                                            title="Copy email"
                                            aria-label="Copy current email address">
                                        <i class="bi bi-clipboard" aria-hidden="true"></i>
                                    </button>
                                </div>
                            </div>

                            <div class="ts-field-group">
                                <label class="ts-label" for="inputNewEmail">New Gmail address</label>
                                <input type="email"
                                       id="inputNewEmail"
                                       class="ts-input"
                                       placeholder="name@gmail.com"
                                       value="{{ old('new_email') }}"
                                       autocomplete="email"
                                       inputmode="email"
                                       maxlength="254"
                                       required>
                                <p class="ts-help">Enter a Gmail address you can open. We&rsquo;ll send a 6-digit verification code there before applying the change.</p>
                            </div>

                            <div class="ts-form-actions">
                                <button type="button" id="sendEmailOtpBtn" class="ts-btn ts-btn-gold">
                                    <i class="bi bi-send-fill" aria-hidden="true"></i>
                                    <span>Send verification code</span>
                                </button>
                            </div>
                        </div>

                        <div id="emailStep2" style="display:none;">
                            <div class="ts-status-tile is-emerald ts-otp-sent-bar" role="status">
                                <div class="ts-status-tile-main">
                                    <i class="bi bi-envelope-check-fill" aria-hidden="true"></i>
                                    <span>Code sent to <strong id="emailSentDestination">{{ old('new_email', $teacher->email) }}</strong></span>
                                </div>
                                <button type="button" id="resendEmailOtpBtn" class="ts-inline-resend-btn">Resend code</button>
                            </div>

                            <form action="{{ route('otp.email.change') }}" method="POST">
                                @csrf
                                <input type="text" name="username" value="{{ $teacher->email }}" autocomplete="username" tabindex="-1" aria-hidden="true" hidden>

                                <div class="ts-field-group">
                                    <label class="ts-label" for="ed1">6-digit verification code</label>
                                    <div class="ts-otp-grid" role="group" aria-label="Email verification code">
                                        @for($j = 1; $j <= 6; $j++)
                                            <input type="text"
                                                   class="email-otp-digit ts-otp-input"
                                                   maxlength="1"
                                                   inputmode="numeric"
                                                   pattern="[0-9]"
                                                   id="ed{{ $j }}"
                                                   aria-label="Digit {{ $j }} of 6"
                                                   autocomplete="{{ $j === 1 ? 'one-time-code' : 'off' }}"
                                                   required>
                                        @endfor
                                    </div>
                                    <p class="ts-help">Enter the 6-digit code sent to your new email. You can paste all six digits into the first box.</p>
                                    <input type="hidden" name="otp" id="emailOtpHidden">
                                </div>

                                <div class="ts-field-group">
                                    <label class="ts-label" for="confirmNewEmailInput">New email address</label>
                                    <input type="email"
                                           name="new_email"
                                           id="confirmNewEmailInput"
                                           class="ts-input is-readonly"
                                           placeholder="name@gmail.com"
                                           value="{{ old('new_email') }}"
                                           autocomplete="email"
                                           readonly
                                           required>
                                </div>

                                <div class="ts-field-group">
                                    <label class="ts-label" for="teacherEmailCurrentPassword">Current password</label>
                                    <div class="ts-pw-wrap">
                                        <input type="password"
                                               name="current_password"
                                               id="teacherEmailCurrentPassword"
                                               class="ts-input"
                                               placeholder="Enter your current password to confirm"
                                               autocomplete="current-password"
                                               required>
                                        <button type="button"
                                                class="ts-eye-btn"
                                                data-toggle-password="teacherEmailCurrentPassword"
                                                aria-controls="teacherEmailCurrentPassword"
                                                aria-label="Show current password"
                                                title="Show current password"
                                                aria-pressed="false">
                                            <i class="bi bi-eye-slash" aria-hidden="true"></i>
                                        </button>
                                    </div>
                                </div>

                                <div class="ts-form-actions">
                                    <button type="button" id="cancelEmailOtpBtn" class="ts-btn ts-btn-ghost ui-step-back"><x-back-arrow /> Back</button>
                                    <button type="button" id="verifyEmailOtpBtn" class="ts-btn ts-btn-gold">
                                        <i class="bi bi-check2-circle" aria-hidden="true"></i>
                                        <span>Verify and update email</span>
                                    </button>
                                </div>
                            </form>
                        </div>
                    </div>
                </div>

                <!-- Change Password Card -->
                <div class="ts-card" data-account-edit-source="password">
                    <div class="ts-card-head">
                        <div class="ts-card-head-main">
                            <div class="ts-card-icon"><i class="bi bi-key-fill" aria-hidden="true"></i></div>
                            <div class="ts-card-head-copy">
                                <div class="ts-card-title">Password</div>
                                <div class="ts-card-sub">Use a strong, unique password to protect your faculty account.</div>
                            </div>
                        </div>
                        <span class="ts-status-pill">OTP protected</span>
                    </div>
                    <div class="ts-card-body">
                        <ol class="ts-edit-progress" id="passwordEditProgress" aria-label="Password change steps">
                            <li aria-current="step" data-account-step="1">
                                <span class="ts-step-number">1</span>
                                <span>Request code</span>
                            </li>
                            <li class="ts-step-divider" aria-hidden="true"></li>
                            <li data-account-step="2">
                                <span class="ts-step-number">2</span>
                                <span>Verify &amp; update</span>
                            </li>
                        </ol>
                        <div id="passwordFormStatus" class="ts-edit-status" role="status" aria-live="polite" aria-atomic="true" hidden></div>

                        <div id="otpStep1">
                            <div class="ts-status-tile">
                                <i class="bi bi-shield-check" aria-hidden="true"></i>
                                <span>Your current password stays private. We&rsquo;ll send a 6-digit code to <strong>{{ $teacher->email }}</strong> before saving a new password.</span>
                            </div>
                            <div class="ts-form-actions">
                                <button type="button" id="sendPasswordOtpBtn" class="ts-btn ts-btn-gold">
                                    <i class="bi bi-shield-lock-fill" aria-hidden="true"></i>
                                    <span>Send verification code</span>
                                </button>
                            </div>
                        </div>

                        <div id="otpStep2" style="display:none;">
                            <div class="ts-status-tile is-emerald ts-otp-sent-bar" role="status">
                                <div class="ts-status-tile-main">
                                    <i class="bi bi-envelope-check-fill" aria-hidden="true"></i>
                                    <span>Code sent to <strong>{{ $teacher->email }}</strong></span>
                                </div>
                                <button type="button" id="resendPasswordOtpBtn" class="ts-inline-resend-btn">Resend code</button>
                            </div>

                            <form action="{{ route('otp.change') }}" method="POST">
                                @csrf
                                <input type="text" name="username" value="{{ $teacher->email }}" autocomplete="username" tabindex="-1" aria-hidden="true" hidden>

                                <div class="ts-field-group">
                                    <label class="ts-label" for="sd1">6-digit verification code</label>
                                    <div class="ts-otp-grid" role="group" aria-label="Password verification code">
                                        @for($i = 1; $i <= 6; $i++)
                                            <input type="text"
                                                   class="otp-digit-s ts-otp-input"
                                                   maxlength="1"
                                                   inputmode="numeric"
                                                   pattern="[0-9]"
                                                   id="sd{{ $i }}"
                                                   aria-label="Digit {{ $i }} of 6"
                                                   autocomplete="{{ $i === 1 ? 'one-time-code' : 'off' }}"
                                                   required>
                                        @endfor
                                    </div>
                                    <input type="hidden" name="otp" id="settingsOtpHidden">
                                </div>

                                <div class="ts-field-group">
                                    <label class="ts-label" for="tpw1">New password</label>
                                    <div class="ts-pw-wrap">
                                        <input type="password"
                                               name="password"
                                               id="tpw1"
                                               class="ts-input"
                                               placeholder="12+ characters with mixed case, number, and symbol"
                                               minlength="12"
                                               autocomplete="new-password"
                                               aria-describedby="teacherPwChecklist"
                                               required>
                                        <button type="button"
                                                class="ts-eye-btn"
                                                data-toggle-password="tpw1"
                                                aria-controls="tpw1"
                                                aria-label="Show password"
                                                title="Show password"
                                                aria-pressed="false">
                                            <i class="bi bi-eye-slash" aria-hidden="true"></i>
                                        </button>
                                    </div>

                                    <div class="ts-pw-strength" id="teacherPwStrength" aria-hidden="true">
                                        <span data-pw-bar="1"></span>
                                        <span data-pw-bar="2"></span>
                                        <span data-pw-bar="3"></span>
                                        <span data-pw-bar="4"></span>
                                    </div>

                                    <ul class="ts-pw-checklist" id="teacherPwChecklist" aria-label="Password requirements">
                                        <li data-pw-rule="len"><i class="bi bi-circle" aria-hidden="true"></i><span>12+ characters</span></li>
                                        <li data-pw-rule="case"><i class="bi bi-circle" aria-hidden="true"></i><span>Upper &amp; lowercase</span></li>
                                        <li data-pw-rule="num"><i class="bi bi-circle" aria-hidden="true"></i><span>At least one number</span></li>
                                        <li data-pw-rule="sym"><i class="bi bi-circle" aria-hidden="true"></i><span>At least one symbol</span></li>
                                    </ul>
                                </div>

                                <div class="ts-field-group">
                                    <label class="ts-label" for="tpw2">Confirm new password</label>
                                    <div class="ts-pw-wrap">
                                        <input type="password"
                                               name="password_confirmation"
                                               id="tpw2"
                                               class="ts-input"
                                               placeholder="Repeat new password"
                                               minlength="12"
                                               autocomplete="new-password"
                                               required>
                                        <button type="button"
                                                class="ts-eye-btn"
                                                data-toggle-password="tpw2"
                                                aria-controls="tpw2"
                                                aria-label="Show password confirmation"
                                                title="Show password confirmation"
                                                aria-pressed="false">
                                            <i class="bi bi-eye-slash" aria-hidden="true"></i>
                                        </button>
                                    </div>
                                    <div id="teacherPwMatchHint" class="ts-field-hint" aria-live="polite" hidden></div>
                                </div>

                                <div class="ts-form-actions">
                                    <button type="button" id="cancelPasswordOtpBtn" class="ts-btn ts-btn-ghost ui-step-back"><x-back-arrow /> Back</button>
                                    <button type="button" id="verifyPasswordOtpBtn" class="ts-btn ts-btn-gold">
                                        <i class="bi bi-check2-circle" aria-hidden="true"></i>
                                        <span>Verify and update password</span>
                                    </button>
                                </div>
                            </form>
                        </div>
                    </div>
                </div>
            </div>

            <div class="ts-card">
                <div class="ts-card-body">
                    @include('partials.phone-number-form', ['user' => $teacher, 'labelClass' => 'ts-label', 'inputClass' => 'ts-input', 'buttonClass' => 'tf-btn tf-btn-primary'])
                </div>
            </div>
            @include('partials.device-usage-settings')
        </div>

        <!-- ── SUB-PANELS FOR PROGRESSIVE CREDENTIAL FLOWS ── -->
        <div id="tab-account-email" class="spanel ts-account-edit-panel" aria-label="Change email address">
            <div id="teacherAccountEmailSlot"></div>
        </div>

        <div id="tab-account-password" class="spanel ts-account-edit-panel" aria-label="Change password">
            <div id="teacherAccountPasswordSlot"></div>
        </div>

        <!-- ── PANEL 3: DEVICE BIOMETRICS ── -->
        <div id="tab-biometrics" class="spanel">
            <div class="ts-card">
                <div class="ts-card-head">
                    <div class="ts-card-head-main">
                        <div class="ts-card-icon"><i class="bi bi-fingerprint" aria-hidden="true"></i></div>
                        <div class="ts-card-head-copy">
                            <div class="ts-card-title">Fingerprint &amp; Face Registration</div>
                            <div class="ts-card-sub">Register this device to sign in with its fingerprint or face recognition. Your device keeps biometric data private.</div>
                        </div>
                    </div>
                    <span class="ts-status-pill" id="passkeyCountBadge">Checking&hellip;</span>
                </div>
                <div class="ts-card-body">
                    <div id="webauthnUnsupported" role="status" class="ts-flash ts-flash-err" style="display:none;" data-alert-required>
                        <i class="bi bi-exclamation-triangle-fill" aria-hidden="true"></i>
                        <div id="webauthnUnsupportedMsg">Fingerprint or face sign-in is unavailable on this device.</div>
                    </div>

                    <div id="deviceList" class="ts-passkey-list-wrap">
                        <div id="noDevices" class="pk-empty">
                            <span class="pk-empty-icon"><i class="bi bi-fingerprint" aria-hidden="true"></i></span>
                            <div class="pk-empty-title">No biometric sign-in registered yet</div>
                            <div class="pk-empty-sub">Register this device to use its fingerprint or face recognition when signing in.</div>
                        </div>
                    </div>

                    <div class="ts-passkey-setup" id="passkeySetupSection">
                        <div class="ts-pref-section-lbl">Add this device</div>

                        <div class="ts-field-group">
                            <label class="ts-label" for="passkeyDeviceNameInput">Device name (optional)</label>
                            <input type="text"
                                   id="passkeyDeviceNameInput"
                                   class="ts-input"
                                   maxlength="80"
                                   autocomplete="off"
                                   placeholder="e.g., Faculty Laptop or Office Phone">
                        </div>

                        <div id="passkeyConsentMount"></div>

                        <div class="ts-passkey-cta-row">
                            <button type="button" id="registerFpBtn" disabled class="ts-btn ts-btn-gold">
                                <i class="bi bi-shield-lock" aria-hidden="true"></i>
                                <span>Register device biometrics</span>
                            </button>
                            <span id="passkeyConsentHint" class="ts-passkey-cta-hint">Confirm the consent box above to enable biometric registration.</span>
                        </div>
                    </div>

                    <div id="fpMessage" class="ts-passkey-feedback" style="display:none;" role="status" aria-live="polite"></div>

                    <div class="ts-footnote-bar">
                        <i class="bi bi-lock" aria-hidden="true"></i>
                        <span>Protected by WebAuthn / FIDO2. Biometric templates never leave your device.</span>
                    </div>
                </div>
            </div>
        </div>

        <!-- ── PANEL 4: RECOVERY CODES ── -->
        <div id="tab-recovery" class="spanel">
            <div class="ts-card">
                <div class="ts-card-head">
                    <div class="ts-card-head-main">
                        <div class="ts-card-icon"><i class="bi bi-key-fill" aria-hidden="true"></i></div>
                        <div class="ts-card-head-copy">
                            <div class="ts-card-title">Backup Recovery Codes</div>
                            <div class="ts-card-sub">One-time offline keys to restore access if credentials or devices are lost</div>
                        </div>
                    </div>
                    <span class="ts-status-pill {{ $unusedRecoveryCount > 0 ? 'is-emerald' : 'is-amber' }}" id="recoveryCountBadge">
                        @if($unusedRecoveryCount > 0)
                            {{ $unusedRecoveryCount }} unused {{ \Illuminate\Support\Str::plural('code', $unusedRecoveryCount) }}
                        @else
                            Not generated
                        @endif
                    </span>
                </div>
                <div class="ts-card-body">
                    <div class="ts-callout-amber">
                        <i class="bi bi-exclamation-triangle-fill" aria-hidden="true"></i>
                        <div>
                            <strong>Invalidates previous codes immediately</strong>
                            <span>Generating a new set replaces any unused recovery codes from an earlier batch.</span>
                        </div>
                    </div>

                    <div class="ts-recovery-status-row">
                        <p class="ts-help mb-0" id="recoveryStatusSummary">
                            @if($unusedRecoveryCount > 0)
                                You currently have <strong class="tf-mono" id="recoveryUnusedCountText">{{ $unusedRecoveryCount }}</strong> unused {{ \Illuminate\Support\Str::plural('code', $unusedRecoveryCount) }}@if($lastRecoveryAt) (created {{ $lastRecoveryAt->format('M j, Y') }})@endif. Store copies safely in a password manager or offline notes.
                            @else
                                <span id="recoveryUnusedCountText">No unused recovery codes stored yet.</span> Generate a backup set and keep it in a password manager or printed offline copy.
                            @endif
                        </p>
                        <button type="button" id="generateCodesBtn" class="ts-btn ts-btn-gold">
                            <i class="bi bi-key-fill" aria-hidden="true"></i>
                            <span>{{ $unusedRecoveryCount > 0 ? 'Regenerate Recovery Codes' : 'Generate Recovery Codes' }}</span>
                        </button>
                    </div>

                    <div id="recoveryCodesList" class="ts-recovery-vault" style="display:none;">
                        <div class="ts-recovery-vault-head">
                            <div class="ts-recovery-warning">
                                <i class="bi bi-exclamation-triangle-fill" aria-hidden="true"></i>
                                <span>Save these codes in a safe place. They will only be shown once.</span>
                            </div>
                            <span class="ts-recovery-vault-tip">Click any code to copy</span>
                        </div>

                        <div id="codesContainer" class="ts-recovery-grid"></div>

                        <div class="ts-recovery-actions">
                            <button type="button" id="copyAllRecoveryBtn" class="ts-btn ts-btn-gold">
                                <i class="bi bi-clipboard-check" aria-hidden="true"></i>
                                <span>Copy All</span>
                            </button>
                            <button type="button" id="downloadRecoveryBtn" class="ts-btn ts-btn-ghost">
                                <i class="bi bi-download" aria-hidden="true"></i>
                                <span>Download TXT</span>
                            </button>
                            <button type="button" id="printRecoveryBtn" class="ts-btn ts-btn-ghost">
                                <i class="bi bi-printer" aria-hidden="true"></i>
                                <span>Print</span>
                            </button>
                        </div>

                        <div class="ts-recovery-ack">
                            <label class="ts-recovery-ack-label" for="recoverySavedAck">
                                <input type="checkbox" id="recoverySavedAck" class="pk-consent-checkbox">
                                <span>I have saved these recovery codes in a secure location.</span>
                            </label>
                            <button type="button" id="hideRecoveryVaultBtn" class="ts-btn ts-btn-ghost" disabled>Done</button>
                        </div>
                    </div>

                    <div class="ts-footnote-bar">
                        <i class="bi bi-info-circle" aria-hidden="true"></i>
                        <span>Each recovery code works once. Never share codes over chat or email.</span>
                    </div>
                </div>
            </div>
        </div>

        <!-- ── PANEL 5: NOTIFICATION PREFERENCES ── -->
        <div id="tab-preferences" class="spanel">
            <div class="ts-card">
                <div class="ts-card-head">
                    <div class="ts-card-head-main">
                        <div class="ts-card-icon"><i class="bi bi-sliders" aria-hidden="true"></i></div>
                        <div class="ts-card-head-copy">
                            <div class="ts-card-title">Notification Preferences</div>
                            <div class="ts-card-sub">Toggle delivery channels for excuse notices, attendance summaries, and live alerts</div>
                        </div>
                    </div>
                </div>
                <form action="{{ route('teacher.profile.update') }}" method="POST" id="teacherPreferencesForm">
                    @csrf
                    <div class="ts-card-body">
                        <div class="ts-pref-section-lbl">Alert Channels</div>

                        <label class="ts-pref-tile is-interactive" for="notifEmailToggle">
                            <div class="ts-pref-left">
                                <div class="ts-pref-icon"><i class="bi bi-envelope" aria-hidden="true"></i></div>
                                <div class="ts-pref-copy">
                                    <span class="ts-pref-title">Email Notifications</span>
                                    <div class="ts-pref-sub">Receive excuse submission notices, attendance summaries, and security updates via email</div>
                                </div>
                            </div>
                            <span class="ts-switch">
                                <input type="checkbox" id="notifEmailToggle" name="notif_email" value="1" {{ $emailNotif ? 'checked' : '' }}>
                                <span class="ts-switch-track" aria-hidden="true"></span>
                            </span>
                        </label>

                        <label class="ts-pref-tile is-interactive" for="notifPushToggle">
                            <div class="ts-pref-left">
                                <div class="ts-pref-icon"><i class="bi bi-bell" aria-hidden="true"></i></div>
                                <div class="ts-pref-copy">
                                    <span class="ts-pref-title">Push Notifications</span>
                                    <div class="ts-pref-sub">Receive real-time portal alerts for student requests and live sessions</div>
                                </div>
                            </div>
                            <span class="ts-switch">
                                <input type="checkbox" id="notifPushToggle" name="notif_push" value="1" {{ $pushNotif ? 'checked' : '' }}>
                                <span class="ts-switch-track" aria-hidden="true"></span>
                            </span>
                        </label>

                        <div class="ts-pref-tile is-locked">
                            <div class="ts-pref-left">
                                <div class="ts-pref-icon"><i class="bi bi-shield-lock" aria-hidden="true"></i></div>
                                <div class="ts-pref-copy">
                                    <span class="ts-pref-title">Security &amp; Sign-in Alerts</span>
                                    <div class="ts-pref-sub">One-time verification codes, email or password changes, and biometric sign-in updates</div>
                                </div>
                            </div>
                            <span class="ts-status-pill is-emerald">Always on</span>
                        </div>
                    </div>

                    <div class="ts-card-foot">
                        <span class="ts-dirty-hint" id="prefsDirtyHint" role="status" aria-live="polite">All changes saved</span>
                        <button type="submit" class="ts-btn ts-btn-gold" id="savePrefsBtn">
                            <i class="bi bi-check2" aria-hidden="true"></i>
                            <span>Save Preferences</span>
                        </button>
                    </div>
                </form>
            </div>

            <div class="ts-card tf-desktop-only">
                <div class="ts-card-head">
                    <div class="ts-card-head-main">
                        <div class="ts-card-icon"><i class="bi bi-layout-sidebar" aria-hidden="true"></i></div>
                        <div class="ts-card-head-copy">
                            <div class="ts-card-title">Workspace Layout</div>
                            <div class="ts-card-sub">Personalize your desktop sidebar width on this browser</div>
                        </div>
                    </div>
                    <span class="ts-status-pill">Applies immediately</span>
                </div>
                <div class="ts-card-body">
                    <label class="ts-pref-tile tf-desktop-only is-interactive mb-0" for="compactToggle">
                        <div class="ts-pref-left">
                            <div class="ts-pref-icon"><i class="bi bi-layout-sidebar-inset" aria-hidden="true"></i></div>
                            <div class="ts-pref-copy">
                                <span class="ts-pref-title">Compact Sidebar</span>
                                <div class="ts-pref-sub">Keep sidebar collapsed on desktop for extra workspace width</div>
                            </div>
                        </div>
                        <span class="ts-switch">
                            <input type="checkbox" id="compactToggle">
                            <span class="ts-switch-track" aria-hidden="true"></span>
                        </span>
                    </label>
                </div>
            </div>

            <div class="ts-card">
                <div class="ts-card-head">
                    <div class="ts-card-head-main">
                        <div class="ts-card-icon"><i class="bi bi-cloud-arrow-down" aria-hidden="true"></i></div>
                        <div class="ts-card-head-copy">
                            <div class="ts-card-title">Software &amp; Platform Updates</div>
                            <div class="ts-card-sub">Updates download quietly and apply at a safe time</div>
                        </div>
                    </div>
                </div>
                <div class="ts-card-body">
                    @include('partials.app-updates-card', ['variant' => 'teacher'])
                </div>
            </div>
        </div>
    </section>
</div>

@php
    $teacherSettingsConfig = [
        'csrfToken' => csrf_token(),
        'userEmail' => $teacher->email,
        'routes' => [
            'otpChangeSend' => route('otp.change.send'),
            'otpEmailSend' => route('otp.email.send'),
            'recoveryGenerate' => route('recovery.generate'),
        ],
    ];
@endphp
<script @cspNonce>
window.__TEACHER_SETTINGS_CONFIG__ = @json($teacherSettingsConfig);
</script>
@include('partials.profile-device-passkey-capability')
<script src="{{ asset('js/teacher-settings.js') }}?v={{ filemtime(public_path('js/teacher-settings.js')) }}" @cspNonce></script>
@endsection
