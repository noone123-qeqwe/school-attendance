<!DOCTYPE html>
<html lang="en" class="oc-scroll-page">
<head>
    @include('partials.alert-banner-assets')
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <title>Create Account — {{ config('app.name') }}</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&family=JetBrains+Mono:wght@600;700&display=swap" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet" integrity="sha384-9ndCyUaIbzAi2FUVXJi0CjmCapSmO7SnpJef0486qhLnuZ2cdeRhO02iuK6FUUVM" crossorigin="anonymous">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.1/font/bootstrap-icons.css" integrity="sha384-4LISF5TTJX/fLmGSxO53rV4miRxdg84mZsxmO8Rx5jGtp/LbrixFETvWa5a6sESd" crossorigin="anonymous">
    <link rel="stylesheet" href="{{ asset('css/osmena-tokens.css') }}?v={{ filemtime(public_path('css/osmena-tokens.css')) }}">
    <link rel="stylesheet" href="{{ asset('css/auth-register.css') }}?v={{ filemtime(public_path('css/auth-register.css')) }}">
    @include('partials.pwa-tags')
</head>
<body>

    <header class="top-bar">
        <div class="top-bar-inner">
            <a href="{{ url('/') }}" class="brand-logo">
                <img src="{{ asset('images/logo.png') }}" alt="Osmeña Colleges 1948" class="brand-crest">
                <span class="brand-copy">
                    <span class="brand-title">Smart Classroom Attendance</span>
                    <span class="brand-sub">Osmeña Colleges · Est. 1948</span>
                </span>
            </a>
            <a href="{{ route('login') }}" class="topbar-signin-pill">Sign in</a>
        </div>
    </header>

    <main class="auth-container">
        <div class="glass-card registration-shell">
            <aside class="registration-rail" aria-label="Registration progress and guidance">
              <div class="card-header-premium">
                <div class="reg-hero-medallion" aria-hidden="true">
                    <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><line x1="19" y1="8" x2="19" y2="14"/><line x1="22" y1="11" x2="16" y2="11"/></svg>
                </div>
                <h1>Create Account</h1>
                <p id="step-desc">Step 1 of 3 · Profile</p>
              </div>

              <div class="stepper" role="group" aria-label="Registration progress">
                <div class="step active" id="indicator-1" aria-current="step">
                    <span class="step-icon">1</span>
                    <span class="step-copy"><span class="step-title">Profile</span><span class="step-caption">Your name and school role</span></span>
                </div>
                <div class="step-divider" id="div-1"></div>
                <div class="step" id="indicator-2">
                    <span class="step-icon">2</span>
                    <span class="step-copy"><span class="step-title">Security</span><span class="step-caption">Email and password</span></span>
                </div>
                <div class="step-divider" id="div-2"></div>
                <div class="step" id="indicator-3">
                    <span class="step-icon">3</span>
                    <span class="step-copy"><span class="step-title">Verify</span><span class="step-caption">Confirm your email</span></span>
                </div>
              </div>

              <div class="registration-promise">
                  <span class="registration-eyebrow">YOUR SCHOOL PORTAL</span>
                  <h2>One sign-up, tailored to your role.</h2>
                  <p>Choose Student, Parent, or Teacher and only enter the details needed for that account.</p>
                  <div class="registration-trust-card">
                      <span class="registration-trust-icon" aria-hidden="true"><i class="bi bi-shield-lock"></i></span>
                      <span><strong>Email verification</strong><small>We’ll confirm your address before finishing account setup.</small></span>
                  </div>
              </div>
            </aside>

            <section class="registration-main" aria-labelledby="registration-step-title">
              <div class="registration-step-heading" aria-live="polite">
                  <span class="registration-step-kicker" id="registration-step-kicker">STEP 1 OF 3</span>
                  <h2 id="registration-step-title">Tell us about yourself</h2>
                  <p id="registration-step-intro">Start with your name, then choose the school account that fits you.</p>
              </div>

              <div class="card-body-premium">
                @if($errors->any())
                    <div class="alert-modern" id="server-validation-alert" data-field="{{ $errors->keys()[0] ?? '' }}" role="alert">
                        <i class="bi bi-exclamation-triangle-fill mt-1"></i>
                        <div>{{ $errors->first() }}</div>
                    </div>
                @endif
                <div id="js-alert" class="alert-modern" style="display:none;" role="alert"></div>
                <div id="js-success" class="alert-modern is-success" style="display:none;" role="status"></div>

                <form id="regForm" method="POST" action="{{ route('register.submit') }}" novalidate>
                    @csrf
                    <input type="hidden" name="device_key" id="regDeviceKey">
                    <input type="hidden" name="device_fingerprint" id="regDeviceFingerprint">

                    <!-- STEP 1: Profile & Role -->
                    <div id="step-1" class="form-step active">
                        <input type="hidden" name="name" id="name" value="{{ old('name') }}">

                        <div class="reg-grid-2">
                            <div class="reg-field-block">
                                <div class="form-floating-custom" id="wrap-first_name">
                                    <label for="first_name" class="reg-field-label">First Name <span class="reg-required-tag">Required</span></label>
                                    <input type="text" name="first_name" id="first_name" placeholder="e.g. Juan" value="{{ old('first_name') }}" required autocomplete="given-name">
                                </div>
                                <div class="field-feedback" id="feedback-first_name"></div>
                            </div>

                            <div class="reg-field-block">
                                <div class="form-floating-custom" id="wrap-surname">
                                    <label for="surname" class="reg-field-label">Surname <span class="reg-required-tag">Required</span></label>
                                    <input type="text" name="surname" id="surname" placeholder="e.g. Dela Cruz" value="{{ old('surname') }}" required autocomplete="family-name">
                                </div>
                                <div class="field-feedback" id="feedback-surname"></div>
                            </div>
                        </div>

                        <div class="reg-field-block is-compact">
                            <div class="form-floating-custom" id="wrap-middle_name">
                                <label for="middle_name" class="reg-field-label">
                                    <span>Middle Name</span>
                                    <span class="reg-optional-tag">Optional</span>
                                </label>
                                <input type="text" name="middle_name" id="middle_name" placeholder="e.g. Santos" value="{{ old('middle_name') }}" autocomplete="additional-name">
                            </div>
                            <div class="field-feedback" id="feedback-middle_name"></div>
                        </div>

                        <div class="reg-checkbox-row">
                            <input type="checkbox" id="no_middle_name" name="no_middle_name" value="1" {{ old('no_middle_name') ? 'checked' : '' }}>
                            <label for="no_middle_name">I do not have a middle name</label>
                        </div>

                        <fieldset class="role-choice-fieldset" id="wrap-role" aria-describedby="feedback-role">
                          <legend class="role-section-label">Choose your account type <span class="reg-required-tag">Required</span></legend>
                          <div class="role-selector">
                            <input type="radio" name="role" id="role_student" value="student" class="role-radio" {{ old('role') == 'student' ? 'checked' : '' }} required>
                            <label for="role_student" class="role-card" id="role-card-student">
                                <div class="role-card-top">
                                    <span class="role-card-icon" aria-hidden="true">
                                        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M22 10v6M2 10l10-5 10 5-10 5z"/><path d="M6 12v5c3 3 9 3 12 0v-5"/></svg>
                                    </span>
                                    <span class="role-card-check" aria-hidden="true"><i class="bi bi-check-lg"></i></span>
                                </div>
                                <span class="role-card-title">Student</span>
                                <span class="role-card-sub">Verify with your school ID</span>
                            </label>

                            <input type="radio" name="role" id="role_parent" value="parent" class="role-radio" {{ old('role') == 'parent' ? 'checked' : '' }}>
                            <label for="role_parent" class="role-card" id="role-card-parent">
                                <div class="role-card-top">
                                    <span class="role-card-icon" aria-hidden="true">
                                        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M22 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/></svg>
                                    </span>
                                    <span class="role-card-check" aria-hidden="true"><i class="bi bi-check-lg"></i></span>
                                </div>
                                <span class="role-card-title">Parent</span>
                                <span class="role-card-sub">Link a student after sign-up</span>
                            </label>

                            <input type="radio" name="role" id="role_teacher" value="teacher" class="role-radio" {{ old('role') == 'teacher' ? 'checked' : '' }}>
                            <label for="role_teacher" class="role-card" id="role-card-teacher">
                                <div class="role-card-top">
                                    <span class="role-card-icon" aria-hidden="true">
                                        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 3v4"/><path d="M5 7h14"/><path d="M7 7v5a5 5 0 0 0 10 0V7"/><path d="M4 21h16"/><path d="M8 17v4"/><path d="M16 17v4"/></svg>
                                    </span>
                                    <span class="role-card-check" aria-hidden="true"><i class="bi bi-check-lg"></i></span>
                                </div>
                                <span class="role-card-title">Teacher</span>
                                <span class="role-card-sub">Submit your school details</span>
                            </label>
                          </div>
                        </fieldset>
                        <div class="field-feedback" id="feedback-role"></div>

                        <!-- Dynamic Role Fields -->
                        <div id="dynamic-fields" style="{{ in_array(old('role'), ['parent', 'student', 'teacher'], true) ? 'display:block;' : 'display:none;' }}">
                            <!-- Student Specific -->
                            <div id="student-fields" style="{{ old('role') == 'student' ? 'display:block;' : 'display:none;' }}">
                                <input type="hidden" name="course" id="course" value="BSCS">
                                <div class="field-feedback" id="feedback-course" style="display:none;"></div>

                                <div class="reg-field-block">
                                    <div class="form-floating-custom" id="wrap-student_number">
                                        <label for="student_number" class="reg-field-label">Student ID Number <span class="reg-required-tag">Required</span></label>
                                        <input type="text" name="student_number" id="student_number" placeholder="e.g. 2311969" value="{{ old('student_number') }}" autocomplete="off" inputmode="numeric" maxlength="7" required aria-describedby="student-id-help feedback-student_number">
                                    </div>
                                    <div class="field-feedback" id="feedback-student_number"></div>
                                    <div class="reg-helper-text" id="student-id-help">
                                        <i class="bi bi-info-circle" style="margin-top:1px;"></i>
                                        <span>Enter the official 7-digit Student ID issued by your school. The system will not generate one.</span>
                                    </div>
                                </div>

                                <div class="reg-grid-2 keep-2col">
                                    <div class="reg-field-block">
                                        <div class="form-floating-custom" id="wrap-year_level">
                                            <label for="year_level" class="reg-field-label">Year Level <span class="reg-required-tag">Required</span></label>
                                            <div class="reg-input-wrap">
                                                <select name="year_level" id="year_level">
                                                    @foreach([1,2,3,4] as $y)
                                                    <option value="{{ $y }}" {{ old('year_level', '1')==$y?'selected':'' }}>{{ $y }}{{ $y==1?'st':($y==2?'nd':($y==3?'rd':'th')) }} Year</option>
                                                    @endforeach
                                                </select>
                                                <i class="bi bi-chevron-down select-arrow"></i>
                                            </div>
                                        </div>
                                        <div class="field-feedback" id="feedback-year_level"></div>
                                    </div>

                                    <div class="reg-field-block">
                                        <div class="form-floating-custom" id="wrap-semester">
                                            <label for="semester" class="reg-field-label">Semester <span class="reg-required-tag">Required</span></label>
                                            <div class="reg-input-wrap">
                                                <select name="semester" id="semester">
                                                    <option value="1" {{ old('semester', '1')=='1'?'selected':'' }}>1st Semester</option>
                                                    <option value="2" {{ old('semester')=='2'?'selected':'' }}>2nd Semester</option>
                                                    <option value="Summer" {{ old('semester')=='Summer'?'selected':'' }}>Summer</option>
                                                </select>
                                                <i class="bi bi-chevron-down select-arrow"></i>
                                            </div>
                                        </div>
                                        <div class="field-feedback" id="feedback-semester"></div>
                                    </div>
                                </div>
                            </div>

                            <!-- Parent-specific link guidance -->
                            <div id="parent-fields" style="{{ old('role') == 'parent' ? 'display:block;' : 'display:none;' }}">
                                <div class="parent-callout">
                                    <div class="parent-callout-head">
                                        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M10 13a5 5 0 0 0 7.54.54l3-3a5 5 0 0 0-7.07-7.07l-1.72 1.71"/><path d="M14 11a5 5 0 0 0-7.54-.54l-3 3a5 5 0 0 0 7.07 7.07l1.71-1.71"/></svg>
                                        <span>Link a Student Securely</span>
                                    </div>
                                    <div class="parent-callout-body">
                                        After creating your account, open <strong>Link Child</strong> in the parent portal. The student must approve the connection with a verification code.
                                    </div>
                                </div>
                            </div>

                            <!-- Teacher-specific professional information -->
                            <div id="teacher-fields" style="{{ old('role') == 'teacher' ? 'display:block;' : 'display:none;' }}">
                                <div class="teacher-callout">
                                    <div class="teacher-callout-head">
                                        <i class="bi bi-shield-check" aria-hidden="true"></i>
                                        <span>Teacher account review</span>
                                    </div>
                                    <div class="teacher-callout-body">
                                        Enter your official school details. An administrator must approve the account before teacher tools are available.
                                    </div>
                                </div>

                                <div class="reg-grid-2">
                                    <div class="reg-field-block">
                                        <div class="form-floating-custom" id="wrap-employee_id">
                                            <label for="employee_id" class="reg-field-label">Employee ID <span class="reg-required-tag">Required</span></label>
                                            <input type="text" name="employee_id" id="employee_id" placeholder="Your official employee ID" value="{{ old('employee_id') }}" maxlength="50" autocomplete="off">
                                        </div>
                                        <div class="field-feedback" id="feedback-employee_id"></div>
                                    </div>
                                    <div class="reg-field-block">
                                        <div class="form-floating-custom" id="wrap-department">
                                            <label for="department" class="reg-field-label">Department <span class="reg-optional-tag">Optional</span></label>
                                            <input type="text" name="department" id="department" placeholder="e.g. Computer Science" value="{{ old('department') }}" maxlength="255" autocomplete="organization-title">
                                        </div>
                                        <div class="field-feedback" id="feedback-department"></div>
                                    </div>
                                    <div class="reg-field-block">
                                        <div class="form-floating-custom" id="wrap-position">
                                            <label for="position" class="reg-field-label">Position <span class="reg-optional-tag">Optional</span></label>
                                            <input type="text" name="position" id="position" placeholder="e.g. Instructor" value="{{ old('position') }}" maxlength="255" autocomplete="organization-title">
                                        </div>
                                        <div class="field-feedback" id="feedback-position"></div>
                                    </div>
                                    <div class="reg-field-block">
                                        <div class="form-floating-custom" id="wrap-specialization">
                                            <label for="specialization" class="reg-field-label">Subject Area <span class="reg-optional-tag">Optional</span></label>
                                            <input type="text" name="specialization" id="specialization" placeholder="e.g. Network Security" value="{{ old('specialization') }}" maxlength="500" autocomplete="off">
                                        </div>
                                        <div class="field-feedback" id="feedback-specialization"></div>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <button type="button" class="btn-premium btn-primary mt-3" id="btn-continue-step1" aria-label="Continue to next registration step">
                            <span class="btn-text">Continue</span>
                            <i class="bi bi-arrow-right btn-icon"></i>
                        </button>
                    </div>

                    <!-- STEP 2: Account Details -->
                    <div id="step-2" class="form-step">
                        <div class="reg-field-block">
                            <div class="form-floating-custom" id="wrap-email">
                                <label for="email" class="reg-field-label">Gmail Address <span class="reg-required-tag">Required</span></label>
                                <input type="email" name="email" id="email" placeholder="username@gmail.com" value="{{ old('email') }}" required autocomplete="email" aria-describedby="email-help feedback-email">
                            </div>
                            <div class="field-feedback" id="feedback-email"></div>
                            <div class="reg-helper-text" id="email-help"><i class="bi bi-envelope-check" aria-hidden="true"></i><span>Use an inbox you can access. We’ll send a one-time verification code.</span></div>
                        </div>

                        <div class="reg-field-block">
                            <div class="form-floating-custom" id="wrap-password">
                                <label for="password" class="reg-field-label">Password <span class="reg-required-tag">Required</span></label>
                                <div class="reg-input-wrap">
                                    <input type="password" name="password" id="password" class="has-trailing-action" placeholder="Create a strong password" required minlength="12" autocomplete="new-password" autocapitalize="none" autocorrect="off" spellcheck="false" aria-describedby="password-help password-criteria password-criteria-summary feedback-password">
                                    <button type="button" class="eye-btn" id="btn-toggle-password" data-toggle-password="password" aria-controls="password" aria-label="Show password" title="Show password" aria-pressed="false"><i class="bi bi-eye-slash"></i></button>
                                </div>
                            </div>
                            <div class="reg-helper-text" id="password-help">
                                <i class="bi bi-shield-lock" style="margin-top:1px;"></i>
                                <span>Include all four requirements below.</span>
                            </div>
                            <ul class="password-criteria" id="password-criteria" aria-label="Password requirements">
                                <li data-password-rule="length"><i class="bi bi-circle password-criteria-icon" aria-hidden="true"></i><span>12 or more characters</span></li>
                                <li data-password-rule="case"><i class="bi bi-circle password-criteria-icon" aria-hidden="true"></i><span>Uppercase and lowercase</span></li>
                                <li data-password-rule="number"><i class="bi bi-circle password-criteria-icon" aria-hidden="true"></i><span>At least one number</span></li>
                                <li data-password-rule="symbol"><i class="bi bi-circle password-criteria-icon" aria-hidden="true"></i><span>At least one symbol</span></li>
                            </ul>
                            <p class="password-criteria-summary" id="password-criteria-summary" aria-live="polite" aria-atomic="true">All four requirements are needed.</p>
                            <div class="field-feedback" id="feedback-password"></div>
                        </div>

                        <div class="reg-field-block">
                            <div class="form-floating-custom" id="wrap-password_confirmation">
                                <label for="password_confirmation" class="reg-field-label">Confirm Password <span class="reg-required-tag">Required</span></label>
                                <div class="reg-input-wrap">
                                    <input type="password" name="password_confirmation" id="password_confirmation" class="has-trailing-action" placeholder="Re-enter your password" required minlength="12" autocomplete="new-password" autocapitalize="none" autocorrect="off" spellcheck="false" aria-describedby="feedback-password_confirmation">
                                    <button type="button" class="eye-btn" id="btn-toggle-password-conf" data-toggle-password="password_confirmation" aria-controls="password_confirmation" aria-label="Show password confirmation" title="Show password confirmation" aria-pressed="false"><i class="bi bi-eye-slash"></i></button>
                                </div>
                            </div>
                            <div class="field-feedback" id="feedback-password_confirmation"></div>
                        </div>

                        <!-- Terms & Privacy Policy Checkbox (Unchecked by default) -->
                        <div class="reg-checkbox-row is-terms">
                            <input type="checkbox" name="terms" id="terms" value="1" {{ old('terms') ? 'checked' : '' }} required>
                            <label for="terms">
                                I have read and understood the <a href="{{ route('privacy') }}" target="_blank" rel="noopener noreferrer">Privacy Notice</a> and agree to the <a href="{{ route('terms') }}" target="_blank" rel="noopener noreferrer">Terms &amp; Conditions</a>.
                            </label>
                        </div>

                        <div class="btn-group-row">
                            <button type="button" class="btn-premium btn-secondary" id="btn-back-step2" aria-label="Back to Step 1">
                                <i class="bi bi-arrow-left"></i>
                                <span>Back</span>
                            </button>
                            <button type="button" class="btn-premium btn-primary" id="btn-verify" aria-label="Send email verification code">
                                <span class="btn-text">Verify Email</span>
                                <i class="bi bi-envelope-check btn-icon"></i>
                            </button>
                        </div>
                    </div>

                    <!-- STEP 3: OTP Verification -->
                    <div id="step-3" class="form-step">
                        <div class="otp-verify-head">
                            <div class="reg-hero-medallion" aria-hidden="true">
                                <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/><path d="m9 12 2 2 4-4"/></svg>
                            </div>
                            <h2 class="otp-verify-title" id="otp-title">Verify your email</h2>
                            <p class="otp-verify-sub" id="otp-description">
                                We sent a 6-digit verification code to<br>
                                <span id="display-email" class="otp-verify-email"></span>
                            </p>
                            <div class="otp-spam-pill">
                                <i class="bi bi-info-circle-fill"></i>
                                <span>Check your <strong>Spam / Junk folder</strong> if the code does not appear in your inbox.</span>
                            </div>
                        </div>

                        <div class="otp-container" role="group" aria-labelledby="otp-title" aria-describedby="otp-description">
                            @for($i=1; $i<=6; $i++)
                                <input type="text" class="otp-box" maxlength="{{ $i === 1 ? 6 : 1 }}" inputmode="numeric" pattern="[0-9]*" id="otp-{{$i}}" autocomplete="{{ $i === 1 ? 'one-time-code' : 'off' }}" aria-label="Verification code digit {{$i}} of 6">
                            @endfor
                        </div>
                        <input type="hidden" name="email_otp" id="hidden_otp">

                        <div class="otp-timer-row">
                            Code expires in <span id="timer" class="otp-timer-val">10:00</span>
                        </div>

                        <p class="otp-legal-note">
                            By completing registration, you acknowledge the <a href="{{ route('privacy') }}" target="_blank" rel="noopener noreferrer">Privacy Notice</a> and agree to the <a href="{{ route('terms') }}" target="_blank" rel="noopener noreferrer">Terms &amp; Conditions</a>.
                        </p>

                        @include('partials.bot-protection', ['honeypotId' => 'register_website_hp', 'withTurnstile' => true])

                        <div class="btn-group-row">
                            <button type="button" class="btn-premium btn-secondary" id="btn-back-step3" aria-label="Back to Step 2">
                                <i class="bi bi-arrow-left"></i>
                                <span>Back</span>
                            </button>
                            <button type="button" class="btn-premium btn-primary" id="btn-submit" aria-label="Verify OTP and complete registration">
                                <span class="btn-text">Create Account</span>
                                <i class="bi bi-check-circle btn-icon"></i>
                            </button>
                        </div>

                        <div class="otp-resend-block">
                            <p class="otp-resend-note">Didn't receive the code?</p>
                            <button type="button" class="btn-premium btn-secondary otp-resend-btn" id="btn-resend-otp" aria-label="Resend verification code">
                                <i class="bi bi-arrow-clockwise"></i>
                                <span>Resend Code</span>
                            </button>
                            <div id="resend-cooldown-text" class="otp-cooldown-note">
                                Resend available in <span id="resend-seconds" style="font-weight:700;">30</span> seconds
                            </div>
                        </div>
                    </div>

                    <!-- SUCCESS STATE -->
                    <div id="step-success" class="form-step text-center py-4">
                        <div class="reg-success-badge" aria-hidden="true">
                            <i class="bi bi-check-lg" style="font-size:2.2rem; line-height:1;"></i>
                        </div>
                        <h2 class="otp-verify-title" id="registration-success-title">Email verified</h2>
                        <p class="otp-verify-sub mt-2" id="registration-success-message">Finishing your account setup…</p>
                    </div>
                </form>

                <div class="auth-links" id="auth-links">
                    Already have an account? <a href="{{ route('login') }}">Sign in</a>
                </div>

                <div class="reg-legal-footer">
                    <a href="{{ route('privacy') }}">Privacy Policy</a>
                    <span class="reg-legal-sep" aria-hidden="true">·</span>
                    <a href="{{ route('terms') }}">Terms &amp; Conditions</a>
                </div>
              </div>
            </section>
        </div>
    </main>

    <script @cspNonce>
        // CSRF Token Expiration Handler for Mobile WebView
        // Automatically refreshes page on 419 errors to get fresh token
        let csrfRetryCount = 0;
        const MAX_CSRF_RETRIES = 1;
        
        // Intercept all fetch requests to handle CSRF errors globally
        const originalFetch = window.fetch;
        window.fetch = async function(...args) {
            try {
                const response = await originalFetch(...args);
                
                // Handle CSRF token expiration (419)
                if (response.status === 419 && csrfRetryCount < MAX_CSRF_RETRIES) {
                    console.warn('CSRF token expired. Refreshing page once to get fresh token...');
                    csrfRetryCount++;
                    
                    // Save current form state if on registration
                    const emailInput = document.getElementById('email');
                    const passwordInput = document.getElementById('password');
                    const passwordConfInput = document.getElementById('password_confirmation');
                    
                    if (emailInput && passwordInput && passwordConfInput) {
                        sessionStorage.setItem('regFormData', JSON.stringify({
                            email: emailInput.value,
                            password: passwordInput.value,
                            password_confirmation: passwordConfInput.value,
                            timestamp: Date.now()
                        }));
                    }
                    
                    // Reload page
                    setTimeout(() => window.location.reload(), 300);
                    
                    // Return a fake pending response to prevent error handling
                    return new Response(JSON.stringify({ message: 'Refreshing session...' }), {
                        status: 200,
                        headers: { 'Content-Type': 'application/json' }
                    });
                }
                
                return response;
            } catch (error) {
                throw error;
            }
        };
        
        // Restore form data after page reload (if exists)
        window.addEventListener('load', function() {
            const savedData = sessionStorage.getItem('regFormData');
            if (savedData) {
                try {
                    const data = JSON.parse(savedData);
                    // Only restore if less than 30 seconds old
                    if (Date.now() - data.timestamp < 30000) {
                        setTimeout(() => {
                            const emailInput = document.getElementById('email');
                            const passwordInput = document.getElementById('password');
                            const passwordConfInput = document.getElementById('password_confirmation');
                            
                            if (emailInput) emailInput.value = data.email || '';
                            if (passwordInput) passwordInput.value = data.password || '';
                            if (passwordConfInput) passwordConfInput.value = data.password_confirmation || '';
                            updatePasswordCriteria();
                            if (passwordConfInput?.value) validatePasswordConfirmationLive();
                            
                            console.log('Form data restored after CSRF refresh');
                        }, 100);
                    }
                    // Clear the saved data
                    sessionStorage.removeItem('regFormData');
                } catch (e) {
                    console.error('Failed to restore form data:', e);
                }
            }
        });
        
        // Alert helpers
        function showAlert(msg) {
            const alertEl = document.getElementById('js-alert');
            const successEl = document.getElementById('js-success');
            if (successEl) successEl.style.display = 'none';
            if (!alertEl) return;
            alertEl.replaceChildren();
            const icon = document.createElement('i');
            icon.className = 'bi bi-exclamation-triangle-fill mt-1';
            const textDiv = document.createElement('div');
            textDiv.textContent = String(msg ?? '');
            alertEl.append(icon, textDiv);
            alertEl.style.display = 'flex';
            alertEl.scrollIntoView({ behavior: 'smooth', block: 'center' });
        }
        function hideAlert() { 
            const alertEl = document.getElementById('js-alert');
            const successEl = document.getElementById('js-success');
            if (alertEl) alertEl.style.display = 'none';
            if (successEl) successEl.style.display = 'none';
        }
        function showSuccessAlert(msg) {
            const alertEl = document.getElementById('js-alert');
            const successEl = document.getElementById('js-success');
            if (alertEl) alertEl.style.display = 'none';
            if (!successEl) return;
            successEl.replaceChildren();
            const icon = document.createElement('i');
            icon.className = 'bi bi-check-circle-fill mt-1';
            const textDiv = document.createElement('div');
            textDiv.textContent = String(msg ?? '');
            successEl.append(icon, textDiv);
            successEl.style.display = 'flex';
            successEl.scrollIntoView({ behavior: 'smooth', block: 'center' });
        }

        // Field-level inline feedback
        function setFieldFeedback(fieldId, isValid, message) {
            const wrap = document.getElementById('wrap-' + fieldId) || document.getElementById(fieldId)?.closest('.form-floating-custom');
            const feedback = document.getElementById('feedback-' + fieldId);
            const control = fieldId === 'role'
                ? wrap
                : (wrap?.matches('input, select, textarea') ? wrap : wrap?.querySelector('input:not([type="hidden"]), select, textarea'));

            if (wrap) {
                wrap.classList.remove('is-invalid', 'is-valid', 'has-feedback');
                if (isValid === false) {
                    wrap.classList.add('is-invalid', 'has-feedback');
                } else if (isValid === true) {
                    wrap.classList.add('is-valid');
                }
            }

            if (control && typeof isValid === 'boolean') {
                control.setAttribute('aria-invalid', isValid ? 'false' : 'true');
            }

            if (control && feedback?.id) {
                const describedBy = new Set((control.getAttribute('aria-describedby') || '').split(/\s+/).filter(Boolean));
                describedBy.add(feedback.id);
                control.setAttribute('aria-describedby', Array.from(describedBy).join(' '));
            }

            if (feedback) {
                feedback.setAttribute('aria-live', 'polite');
                feedback.setAttribute('aria-atomic', 'true');
                feedback.className = 'field-feedback';
                feedback.replaceChildren();
                if (isValid === false) {
                    feedback.classList.add('error');
                    const icon = document.createElement('i');
                    icon.className = 'bi bi-x-circle-fill';
                    const span = document.createElement('span');
                    span.textContent = String(message || 'Invalid value.');
                    feedback.append(icon, document.createTextNode(' '), span);
                } else if (isValid === true) {
                    feedback.classList.add('valid');
                    const icon = document.createElement('i');
                    icon.className = 'bi bi-check-circle-fill';
                    const span = document.createElement('span');
                    span.textContent = String(message || 'Valid');
                    feedback.append(icon, document.createTextNode(' '), span);
                }
            }
        }

        function clearFieldFeedback(fieldId) {
            const wrap = document.getElementById('wrap-' + fieldId) || document.getElementById(fieldId)?.closest('.form-floating-custom');
            const feedback = document.getElementById('feedback-' + fieldId);
            const control = fieldId === 'role'
                ? wrap
                : (wrap?.matches('input, select, textarea') ? wrap : wrap?.querySelector('input:not([type="hidden"]), select, textarea'));
            if (wrap) wrap.classList.remove('is-invalid', 'is-valid', 'has-feedback');
            control?.removeAttribute('aria-invalid');
            if (feedback) {
                feedback.className = 'field-feedback';
                feedback.innerHTML = '';
            }
        }

        // Role Selection
        function selectRole(role) {
            const radio = document.querySelector(`input[name="role"][value="${role}"]`);
            if (radio) {
                radio.checked = true;
            }
            toggleFields(role);
            clearFieldFeedback('role');
        }

        function updateRoleGuidance(role) {
            const guidance = {
                student: {
                    label: 'Student',
                    title: 'Student account details',
                    intro: 'Use your official 7-digit Student ID, then choose your year level and semester.'
                },
                parent: {
                    label: 'Parent',
                    title: 'Parent account details',
                    intro: 'Create your own portal login first. You can securely link a student after sign-up.'
                },
                teacher: {
                    label: 'Teacher',
                    title: 'Teacher account details',
                    intro: 'Enter your required employee ID. An administrator reviews teacher accounts before access.'
                }
            };
            const selected = guidance[role] || {
                title: 'Tell us about yourself',
                intro: 'Add your name, choose an account type, and see the details you’ll need.'
            };
            const stepTitle = document.getElementById('registration-step-title');
            const stepIntro = document.getElementById('registration-step-intro');
            const continueButton = document.getElementById('btn-continue-step1');
            const continueLabel = continueButton?.querySelector('.btn-text');
            const actionLabel = selected.label ? `Continue as ${selected.label}` : 'Continue';

            if (document.getElementById('step-1')?.classList.contains('active')) {
                if (stepTitle) stepTitle.textContent = selected.title;
                if (stepIntro) stepIntro.textContent = selected.intro;
            }
            if (continueLabel) continueLabel.textContent = actionLabel;
            if (continueButton) continueButton.setAttribute('aria-label', actionLabel);
        }

        function toggleFields(explicitRole) {
            const roleRadio = document.querySelector('input[name="role"]:checked');
            const role = explicitRole || (roleRadio ? roleRadio.value : null);
            const dynamicFields = document.getElementById('dynamic-fields');
            const studentFields = document.getElementById('student-fields');
            const parentFields = document.getElementById('parent-fields');
            const teacherFields = document.getElementById('teacher-fields');

            const crs = document.getElementById('course');
            const yLvl = document.getElementById('year_level');
            const sem = document.getElementById('semester');
            const snInput = document.getElementById('student_number');
            const employeeId = document.getElementById('employee_id');
            const isStudent = role === 'student';
            const isParent = role === 'parent';
            const isTeacher = role === 'teacher';
            const hasRole = isStudent || isParent || isTeacher;

            if (dynamicFields) dynamicFields.style.display = hasRole ? 'block' : 'none';
            if (studentFields) studentFields.style.display = isStudent ? 'block' : 'none';
            if (parentFields) parentFields.style.display = isParent ? 'block' : 'none';
            if (teacherFields) teacherFields.style.display = isTeacher ? 'block' : 'none';

            studentFields?.querySelectorAll('input, select, textarea').forEach((input) => {
                input.disabled = !isStudent;
            });
            if (snInput) {
                snInput.disabled = !isStudent;
                snInput.required = isStudent;
            }
            if (crs) crs.required = isStudent && crs.tagName === 'SELECT';
            if (yLvl) yLvl.required = isStudent;
            if (sem) sem.required = isStudent;

            teacherFields?.querySelectorAll('input').forEach((input) => {
                input.disabled = !isTeacher;
            });
            if (employeeId) employeeId.required = isTeacher;

            if (!isStudent) {
                clearFieldFeedback('course');
                clearFieldFeedback('year_level');
                clearFieldFeedback('semester');
                clearFieldFeedback('student_number');
            }
            if (!isTeacher) clearFieldFeedback('employee_id');

            updateRoleGuidance(role);
        }

        function updatePasswordCriteria() {
            const password = document.getElementById('password')?.value || '';
            const checks = {
                length: password.length >= 12,
                case: /[a-z]/.test(password) && /[A-Z]/.test(password),
                number: /[0-9]/.test(password),
                symbol: /[^A-Za-z0-9]/.test(password)
            };
            let metCount = 0;

            Object.entries(checks).forEach(([name, isMet]) => {
                const rule = document.querySelector(`[data-password-rule="${name}"]`);
                if (!rule) return;
                rule.classList.toggle('is-met', isMet);
                const icon = rule.querySelector('.password-criteria-icon');
                if (icon) icon.className = `bi ${isMet ? 'bi-check-circle-fill' : 'bi-circle'} password-criteria-icon`;
                if (isMet) metCount++;
            });

            const summary = document.getElementById('password-criteria-summary');
            if (summary) {
                const message = !password
                    ? 'All four requirements are needed.'
                    : metCount === 4
                        ? 'All password requirements met.'
                        : `${metCount} of 4 requirements met.`;
                if (summary.textContent !== message) summary.textContent = message;
            }
            return metCount === 4;
        }

        function validatePasswordConfirmationLive() {
            const password = document.getElementById('password')?.value || '';
            const confirmation = document.getElementById('password_confirmation')?.value || '';
            if (!confirmation) {
                clearFieldFeedback('password_confirmation');
                return false;
            }
            const matches = password === confirmation;
            setFieldFeedback('password_confirmation', matches, matches ? 'Passwords match.' : 'Passwords do not match.');
            return matches;
        }

        // Full Name Auto-composition
        function updateFullName() {
            let fn = document.getElementById('first_name')?.value.trim() || '';
            let noMn = document.getElementById('no_middle_name')?.checked;
            let mn = noMn ? '' : (document.getElementById('middle_name')?.value.trim() || '');
            if (mn.toUpperCase() === 'N/A') mn = '';
            let sn = document.getElementById('surname')?.value.trim() || '';
            let fullName = fn;
            if (mn) fullName += ' ' + mn;
            if (sn) fullName += ' ' + sn;
            const nameEl = document.getElementById('name');
            if (nameEl) nameEl.value = fullName;
        }

        function toggleNoMiddleName(checkbox) {
            const mnInput = document.getElementById('middle_name');
            if (!mnInput) return;
            if (checkbox && checkbox.checked) {
                mnInput.value = '';
                mnInput.disabled = true;
                clearFieldFeedback('middle_name');
            } else {
                mnInput.disabled = false;
                mnInput.focus();
            }
            updateFullName();
        }

        // Gmail format validator matching Google requirements
        function isValidGmailFormat(email) {
            if (!email || typeof email !== 'string') return false;
            const clean = email.trim().toLowerCase();

            const parts = clean.split('@');
            if (parts.length !== 2) return false;

            const username = parts[0];
            const domain = parts[1];

            if (domain !== 'gmail.com' && domain !== 'googlemail.com') {
                return false;
            }

            // Google requires username length between 6 and 30 characters
            const unmasked = username.replace(/\./g, '');
            if (unmasked.length < 6 || unmasked.length > 30) {
                return false;
            }

            // Cannot start or end with a dot
            if (username.startsWith('.') || username.endsWith('.')) {
                return false;
            }

            // Cannot have consecutive dots
            if (username.includes('..')) {
                return false;
            }

            // Only letters, numbers, and periods are permitted
            return /^[a-z0-9.]+$/.test(username);
        }

        // Live Single-Field Validation
        function validateSingleField(fieldId, showValidState = false) {
            const el = document.getElementById(fieldId);
            if (!el) return true;

            if (fieldId === 'email') {
                const val = el.value.trim();
                if (!val) {
                    setFieldFeedback('email', false, 'Please enter your Gmail address.');
                    return false;
                }
                if (!isValidGmailFormat(val)) {
                    setFieldFeedback('email', false, 'Please enter a valid Gmail address (e.g., username@gmail.com).');
                    return false;
                }
                if (showValidState) setFieldFeedback('email', true, 'Valid Gmail address format');
                else clearFieldFeedback('email');
                return true;
            }

            if (fieldId === 'first_name') {
                const val = el.value.trim();
                if (!val) {
                    setFieldFeedback('first_name', false, 'Please enter your first name.');
                    return false;
                }
                if (showValidState) setFieldFeedback('first_name', true, 'Valid');
                else clearFieldFeedback('first_name');
                return true;
            }

            if (fieldId === 'surname') {
                const val = el.value.trim();
                if (!val) {
                    setFieldFeedback('surname', false, 'Please enter your surname.');
                    return false;
                }
                if (showValidState) setFieldFeedback('surname', true, 'Valid');
                else clearFieldFeedback('surname');
                return true;
            }


            if (fieldId === 'course') {
                return true;
            }

            if (fieldId === 'student_number') {
                const val = el.value.trim();
                if (!val) {
                    setFieldFeedback('student_number', false, 'Please enter your official Student ID.');
                    return false;
                }

                if (!/^\d{7}$/.test(val) || Number(val.slice(2)) === 0) {
                    setFieldFeedback('student_number', false, 'Enter a valid 7-digit Student ID issued by your school.');
                    return false;
                }

                if (showValidState) setFieldFeedback('student_number', true, 'Valid Student ID format');
                else clearFieldFeedback('student_number');
                return true;
            }

            if (fieldId === 'year_level') {
                if (!el.value) {
                    setFieldFeedback('year_level', false, 'Please select your year level.');
                    return false;
                }
                setFieldFeedback('year_level', true, 'Valid');
                return true;
            }

            if (fieldId === 'semester') {
                if (!el.value) {
                    setFieldFeedback('semester', false, 'Please select your semester.');
                    return false;
                }
                setFieldFeedback('semester', true, 'Valid');
                return true;
            }

            return true;
        }

        // Complete Step 1 Validation
        function validateStep1Full(showInlineErrors = true) {
            updateFullName();
            let isValid = true;
            let firstErrorMsg = null;

            const fn = document.getElementById('first_name');
            const mn = document.getElementById('middle_name');
            const noMn = document.getElementById('no_middle_name');
            const sn = document.getElementById('surname');
            const roleChecked = document.querySelector('input[name="role"]:checked');

            // 1. First Name
            const fnVal = fn ? fn.value.trim() : '';
            if (!fnVal) {
                if (showInlineErrors) setFieldFeedback('first_name', false, 'Please enter your first name.');
                isValid = false;
                if (!firstErrorMsg) firstErrorMsg = 'Please enter your first name.';
            } else {
                if (showInlineErrors) setFieldFeedback('first_name', true, 'Valid');
            }

            // 2. Middle Name (Optional)
            if (noMn && noMn.checked) {
                clearFieldFeedback('middle_name');
            } else if (mn && mn.value.trim()) {
                if (showInlineErrors) setFieldFeedback('middle_name', true, 'Valid');
            } else {
                clearFieldFeedback('middle_name');
            }

            // 3. Surname
            const snVal = sn ? sn.value.trim() : '';
            if (!snVal) {
                if (showInlineErrors) setFieldFeedback('surname', false, 'Please enter your surname.');
                isValid = false;
                if (!firstErrorMsg) firstErrorMsg = 'Please enter your surname.';
            } else {
                if (showInlineErrors) setFieldFeedback('surname', true, 'Valid');
            }

            // 4. Role
            if (!roleChecked) {
                const wrapRole = document.getElementById('wrap-role');
                if (wrapRole) wrapRole.classList.add('is-invalid');
                if (showInlineErrors) setFieldFeedback('role', false, 'Please select whether you are registering as a Student, Parent, or Teacher.');
                isValid = false;
                if (!firstErrorMsg) firstErrorMsg = 'Please select whether you are registering as a Student, Parent, or Teacher.';
            } else {
                const wrapRole = document.getElementById('wrap-role');
                if (wrapRole) wrapRole.classList.remove('is-invalid');
                clearFieldFeedback('role');

                // 5. Dynamic fields if Student
                if (roleChecked.value === 'student') {
                    const crs = document.getElementById('course');
                    const yLvl = document.getElementById('year_level');
                    const sem = document.getElementById('semester');

                    // Course (Automatically set to BSCS)
                    if (crs && !crs.value) {
                        crs.value = 'BSCS';
                    }

                    // Year Level
                    const yLvlVal = yLvl ? yLvl.value : '';
                    if (!yLvlVal) {
                        if (showInlineErrors) setFieldFeedback('year_level', false, 'Please select your year level.');
                        isValid = false;
                        if (!firstErrorMsg) firstErrorMsg = 'Please select your year level.';
                    } else {
                        if (showInlineErrors) setFieldFeedback('year_level', true, 'Valid');
                    }

                    // Semester
                    const semVal = sem ? sem.value : '';
                    if (!semVal) {
                        if (showInlineErrors) setFieldFeedback('semester', false, 'Please select your semester.');
                        isValid = false;
                        if (!firstErrorMsg) firstErrorMsg = 'Please select your semester.';
                    } else {
                        if (showInlineErrors) setFieldFeedback('semester', true, 'Valid');
                    }

                    // Student registration requires the student's official ID.
                    const snField = document.getElementById('student_number');
                    if (snField && !snField.disabled) {
                        const snVal = snField.value.trim();
                        if (!snVal) {
                            if (showInlineErrors) setFieldFeedback('student_number', false, 'Please enter your official Student ID.');
                            isValid = false;
                            if (!firstErrorMsg) firstErrorMsg = 'Please enter your official Student ID.';
                        } else if (!/^\d{7}$/.test(snVal) || Number(snVal.slice(2)) === 0) {
                            if (showInlineErrors) setFieldFeedback('student_number', false, 'Enter a valid 7-digit Student ID issued by your school.');
                            isValid = false;
                            if (!firstErrorMsg) firstErrorMsg = 'Enter a valid 7-digit Student ID issued by your school.';
                        } else {
                            if (showInlineErrors) setFieldFeedback('student_number', true, 'Valid Student ID format');
                        }
                    } else {
                        clearFieldFeedback('student_number');
                    }
                } else if (roleChecked.value === 'teacher') {
                    const employeeId = document.getElementById('employee_id');
                    const employeeIdValue = employeeId ? employeeId.value.trim() : '';
                    if (!employeeIdValue) {
                        if (showInlineErrors) setFieldFeedback('employee_id', false, 'Please enter your official Employee ID.');
                        isValid = false;
                        if (!firstErrorMsg) firstErrorMsg = 'Please enter your official Employee ID.';
                    } else {
                        if (showInlineErrors) setFieldFeedback('employee_id', true, 'Valid');
                    }
                }
            }

            if (!isValid && firstErrorMsg && showInlineErrors) {
                showAlert(firstErrorMsg);
            } else if (isValid) {
                hideAlert();
            }

            return isValid;
        }

        // Double-tap guarded Continue Handler
        let isStep1Processing = false;

        function handleContinueStep1(e) {
            if (e) {
                e.preventDefault();
                e.stopPropagation();
            }

            // Double-tap protection
            if (isStep1Processing) {
                console.warn('Step 1 continue action already processing. Ignoring duplicate tap.');
                return;
            }

            const btn = document.getElementById('btn-continue-step1');
            const originalHtml = btn ? btn.innerHTML : '<span class="btn-text">Continue</span> <i class="bi bi-arrow-right ms-1 btn-icon"></i>';

            // Show immediate loading state
            if (btn) {
                btn.classList.add('btn-loading');
                btn.disabled = true;
                btn.innerHTML = '<span class="spinner-border spinner-border-sm me-2" role="status" aria-hidden="true"></span> Processing...';
            }
            isStep1Processing = true;

            setTimeout(() => {
                const isValid = validateStep1Full(true);

                if (!isValid) {
                    // Restore button on validation failure
                    if (btn) {
                        btn.classList.remove('btn-loading');
                        btn.disabled = false;
                        btn.innerHTML = originalHtml;
                    }
                    isStep1Processing = false;

                    // Scroll to first invalid field
                    const firstInvalid = document.querySelector('#step-1 .is-invalid, #step-1 .field-feedback.error');
                    if (firstInvalid) {
                        firstInvalid.scrollIntoView({ behavior: 'smooth', block: 'center' });
                        const input = firstInvalid.matches('input, select') ? firstInvalid : firstInvalid.querySelector('input, select');
                        if (input) input.focus();
                    }
                    return;
                }

                // Proceed to Step 2
                goToStep(2);

                // Restore button for when user navigates back
                if (btn) {
                    btn.classList.remove('btn-loading');
                    btn.disabled = false;
                    btn.innerHTML = originalHtml;
                }
                isStep1Processing = false;
            }, 80);
        }

        // Stepper Navigation
        function goToStep(step) {
            hideAlert();
            const ind1 = document.getElementById('indicator-1');
            const ind2 = document.getElementById('indicator-2');
            const ind3 = document.getElementById('indicator-3');
            const div1 = document.getElementById('div-1');
            const div2 = document.getElementById('div-2');
            const authLinks = document.getElementById('auth-links');
            const stepTitle = document.getElementById('registration-step-title');
            const stepIntro = document.getElementById('registration-step-intro');
            const stepKicker = document.getElementById('registration-step-kicker');

            if (step === 2) {
                ind1?.classList.add('completed');
                ind1?.classList.remove('active');
                div1?.classList.add('active');
                ind2?.classList.remove('completed');
                ind2?.classList.add('active');
                div2?.classList.remove('active');
                ind3?.classList.remove('active', 'completed');
                document.getElementById('step-desc').textContent = "Step 2 of 3 · Security";
                if (stepKicker) stepKicker.textContent = 'STEP 2 OF 3';
                if (stepTitle) stepTitle.textContent = 'Secure your account';
                if (stepIntro) stepIntro.textContent = 'Add your email and create a password for your school portal.';
                if (authLinks) authLinks.style.display = '';
            } else if (step === 1) {
                ind1?.classList.remove('completed');
                ind1?.classList.add('active');
                div1?.classList.remove('active');
                ind2?.classList.remove('active', 'completed');
                div2?.classList.remove('active');
                ind3?.classList.remove('active', 'completed');
                document.getElementById('step-desc').textContent = "Step 1 of 3 · Profile";
                if (stepKicker) stepKicker.textContent = 'STEP 1 OF 3';
                if (stepTitle) stepTitle.textContent = 'Tell us about yourself';
                if (stepIntro) stepIntro.textContent = 'Start with your name, then choose the school account that fits you.';
                if (authLinks) authLinks.style.display = '';
            } else if (step === 3) {
                ind1?.classList.add('completed');
                ind1?.classList.remove('active');
                div1?.classList.add('active');
                ind2?.classList.add('completed');
                ind2?.classList.remove('active');
                div2?.classList.add('active');
                ind3?.classList.add('active');
                document.getElementById('step-desc').textContent = "Step 3 of 3 · Verification";
                if (stepKicker) stepKicker.textContent = 'STEP 3 OF 3';
                if (stepTitle) stepTitle.textContent = 'Verify your email';
                if (stepIntro) stepIntro.textContent = 'Enter the one-time code we sent to your Gmail address.';
                if (authLinks) authLinks.style.display = 'none';
            }

            [ind1, ind2, ind3].forEach((indicator, index) => {
                if (!indicator) return;
                if (index + 1 === step) indicator.setAttribute('aria-current', 'step');
                else indicator.removeAttribute('aria-current');
            });

            document.querySelectorAll('.form-step').forEach(el => el.classList.remove('active'));
            const nextStepEl = document.getElementById('step-' + step);
            if (nextStepEl) {
                nextStepEl.classList.add('active');
            }
            if (step === 1) {
                const selectedRole = document.querySelector('input[name="role"]:checked')?.value;
                updateRoleGuidance(selectedRole);
            }

            // Smooth scroll to top of page so the card header clears the fixed top bar
            const scroller = document.documentElement.classList.contains('oc-vh-locked') ? document.body : window;
            scroller.scrollTo({ top: 0, behavior: 'smooth' });
        }

        // Password visibility toggle
        function togglePassword(id, btn, e) {
            if (e) {
                if (e._pwToggled) return;
                e._pwToggled = true;
                if (e.preventDefault) e.preventDefault();
                if (e.stopPropagation) e.stopPropagation();
            }

            let button = btn;
            if (!button && e && e.target) {
                button = e.target.closest('.eye-btn, .eye-toggle, [data-toggle-password], [id^="btn-toggle-password"]');
            }

            // Debounce protection per button (300ms)
            const now = Date.now();
            if (button) {
                if (button._lastToggleTime && (now - button._lastToggleTime < 300)) {
                    return;
                }
                button._lastToggleTime = now;
            }

            if (!id && button) {
                id = button.getAttribute('data-toggle-password') || button.getAttribute('aria-controls');
            }

            let input = null;
            if (typeof id === 'string') {
                input = document.getElementById(id);
            } else if (id && id.nodeType === 1) {
                input = id;
            }
            if (!input && button && button.parentElement) {
                input = button.parentElement.querySelector('input[type="password"], input[type="text"]');
            }
            if (!input) return;

            if (!button) {
                const inputId = input.id;
                if (inputId) {
                    button = document.querySelector(`button[data-toggle-password="${inputId}"], button[aria-controls="${inputId}"], button[onclick*="${inputId}"]`);
                }
                if (!button && input.parentElement) {
                    button = input.parentElement.querySelector('.eye-btn, .eye-toggle, [data-toggle-password], [id^="btn-toggle-password"]');
                }
            }

            const isCurrentlyFocused = (document.activeElement === input);
            let start = null;
            let end = null;
            try {
                start = input.selectionStart;
                end = input.selectionEnd;
            } catch (err) {}

            const isPassword = input.type === 'password';
            input.type = isPassword ? 'text' : 'password';

            if (button) {
                const icon = button.querySelector('i');
                if (icon) {
                    icon.className = isPassword ? 'bi bi-eye' : 'bi bi-eye-slash';
                }
                const isConf = input.id === 'password_confirmation' || input.name === 'password_confirmation';
                const label = isPassword 
                    ? (isConf ? 'Hide password confirmation' : 'Hide password')
                    : (isConf ? 'Show password confirmation' : 'Show password');
                button.setAttribute('aria-label', label);
                button.setAttribute('title', label);
                button.setAttribute('aria-pressed', isPassword ? 'true' : 'false');
            }

            if (isCurrentlyFocused) {
                try {
                    input.focus({ preventScroll: true });
                    if (start !== null && end !== null) {
                        input.setSelectionRange(start, end);
                    }
                } catch (err) {}
            }
        }
        window.togglePassword = togglePassword;
        window.togglePw = togglePassword;
        window.toggleEye = togglePassword;


        // OTP Boxes & Countdown
        const otpBoxes = document.querySelectorAll('.otp-box');
        otpBoxes.forEach((box, i) => {
            box.addEventListener('input', function() {
                const digits = this.value.replace(/\D/g, '');
                if (digits.length > 1) {
                    const availableSlots = otpBoxes.length - i;
                    digits.slice(0, availableSlots).split('').forEach((digit, offset) => {
                        otpBoxes[i + offset].value = digit;
                    });
                    const nextIndex = Math.min(i + digits.length, otpBoxes.length - 1);
                    otpBoxes[nextIndex]?.focus();
                    return;
                }
                this.value = digits.slice(0, 1);
                if (this.value && i < otpBoxes.length - 1) otpBoxes[i + 1].focus();
            });
            box.addEventListener('keydown', function(e) {
                if (e.key === 'Backspace' && !this.value && i > 0) otpBoxes[i - 1].focus();
                if (e.key === 'Enter') {
                    e.preventDefault();
                    verifyOtpAndSubmit();
                }
            });
            box.addEventListener('paste', function(e) {
                e.preventDefault();
                const raw = (e.clipboardData || window.clipboardData).getData('text') || '';
                const pinMatch = raw.match(/(?:code|pin|otp)[:\s#\-_]*([0-9]{6})\b/i) ||
                                 raw.match(/\b([0-9]{6})\b/) ||
                                 raw.match(/([0-9]{3})[\s\-_]+([0-9]{3})/);
                let clean = '';
                if (pinMatch) {
                    clean = pinMatch[1] ? (pinMatch[2] ? pinMatch[1] + pinMatch[2] : pinMatch[1]) : pinMatch[0].replace(/\D/g, '');
                } else {
                    clean = raw.replace(/\D/g, '').slice(0, 6);
                }
                clean.split('').forEach((char, index) => {
                    if(otpBoxes[index]) otpBoxes[index].value = char;
                });
                if (clean.length === 6) {
                    if (otpBoxes[5]) otpBoxes[5].focus();
                    setTimeout(verifyOtpAndSubmit, 250);
                }
            });
        });

        let timerInterval;
        function startTimer(duration = 600) {
            clearInterval(timerInterval);
            let time = duration;
            const display = document.getElementById('timer');
            if (!display) return;
            display.style.color = 'var(--oc-accent, #D8BEC4)';
            const updateDisplay = () => {
                const m = Math.floor(time / 60);
                const s = time % 60;
                display.textContent = m + ':' + (s < 10 ? '0' : '') + s;
            };
            updateDisplay();
            timerInterval = setInterval(() => {
                time--;
                if (time < 0) {
                    clearInterval(timerInterval);
                    display.textContent = 'Expired';
                    display.style.color = 'var(--oc-danger, #F07184)';
                } else {
                    updateDisplay();
                }
            }, 1000);
        }

        let resendCooldownInterval;
        function startResendCooldown(seconds = 30) {
            clearInterval(resendCooldownInterval);
            const resendBtn = document.getElementById('btn-resend-otp');
            const cooldownText = document.getElementById('resend-cooldown-text');
            const cooldownSecondsSpan = document.getElementById('resend-seconds');

            if (!resendBtn || !cooldownText || !cooldownSecondsSpan) return;

            resendBtn.disabled = true;
            cooldownText.style.display = 'block';
            let remaining = seconds;
            cooldownSecondsSpan.textContent = remaining;

            resendCooldownInterval = setInterval(() => {
                remaining--;
                if (remaining <= 0) {
                    clearInterval(resendCooldownInterval);
                    resendBtn.disabled = false;
                    cooldownText.style.display = 'none';
                } else {
                    cooldownSecondsSpan.textContent = remaining;
                }
            }, 1000);
        }

        let isSendingOtp = false;

        function sendOtp() {
            if (isSendingOtp) {
                console.warn('OTP send already in progress. Ignoring duplicate click.');
                return;
            }

            hideAlert();
            clearFieldFeedback('email');
            clearFieldFeedback('password');
            clearFieldFeedback('password_confirmation');

            const email = document.getElementById('email')?.value.trim() || '';
            const pass = document.getElementById('password')?.value || '';
            const passConf = document.getElementById('password_confirmation')?.value || '';

            let hasStep2Error = false;
            if (!email) {
                setFieldFeedback('email', false, 'Please enter your Gmail address.');
                hasStep2Error = true;
            } else if (!isValidGmailFormat(email)) {
                setFieldFeedback('email', false, 'Please enter a valid Gmail address (e.g., username@gmail.com).');
                hasStep2Error = true;
            } else {
                setFieldFeedback('email', true, 'Valid Gmail address format');
            }

            if (!pass) {
                setFieldFeedback('password', false, 'Please enter a password.');
                hasStep2Error = true;
            } else if (pass.length < 12 || !/[a-z]/.test(pass) || !/[A-Z]/.test(pass) || !/[0-9]/.test(pass) || !/[^A-Za-z0-9]/.test(pass)) {
                setFieldFeedback('password', false, 'Use at least 12 characters with uppercase and lowercase letters, a number, and a symbol.');
                hasStep2Error = true;
            } else {
                setFieldFeedback('password', true, 'Valid');
            }

            if (!passConf) {
                setFieldFeedback('password_confirmation', false, 'Please confirm your password.');
                hasStep2Error = true;
            } else if (pass !== passConf) {
                setFieldFeedback('password_confirmation', false, 'Passwords do not match.');
                hasStep2Error = true;
            } else {
                setFieldFeedback('password_confirmation', true, 'Valid');
            }

            if (hasStep2Error) {
                showAlert('Please correct the highlighted errors before continuing.');
                return;
            }

            const termsCheckbox = document.getElementById('terms');
            if (termsCheckbox && !termsCheckbox.checked) {
                showAlert('You must read and agree to the Privacy Notice and Terms & Conditions to create an account.');
                termsCheckbox.focus();
                return;
            }

            const requestId = (typeof crypto !== 'undefined' && crypto.randomUUID)
                ? crypto.randomUUID()
                : 'req_' + Date.now() + '_' + Math.random().toString(36).substring(2, 9);

            isSendingOtp = true;
            const btn = document.getElementById('btn-verify');
            const originalBtnHtml = btn ? btn.innerHTML : 'Verify Email';
            if (btn) {
                btn.disabled = true; 
                btn.innerHTML = '<span class="spinner-border spinner-border-sm me-2"></span> Sending verification code...';
            }

            fetch('{{ route("otp.register.send") }}', {
                method: 'POST',
                headers: { 
                    'X-CSRF-TOKEN': '{{ csrf_token() }}', 
                    'X-Request-Id': requestId,
                    'Content-Type': 'application/json',
                    'Accept': 'application/json'
                },
                body: JSON.stringify({ email: email, request_id: requestId })
            }).then(async r => {
                const isJson = r.headers.get('content-type')?.includes('application/json');
                const data = isJson ? await r.json() : null;
                if (!r.ok || (data && data.success === false)) {
                    const retrySecs = data ? (data.retryAfter || data.retry_after || data.cooldown) : null;
                    let errorMsg = data && data.message ? data.message : 'Unable to verify email address. Please try again.';
                    if (r.status === 429 && retrySecs) {
                        errorMsg = `Please wait ${retrySecs} seconds before requesting another code.`;
                    }
                    const err = new Error(errorMsg);
                    err.status = r.status;
                    err.category = data?.category || (r.status === 429 ? 'rate_limited' : 'unavailable');
                    err.cooldown = retrySecs;
                    throw err;
                }
                return data;
            }).then(data => {
                isSendingOtp = false;
                if (btn) {
                    btn.disabled = false; 
                    btn.innerHTML = originalBtnHtml;
                }
                if (data.success) {
                    document.getElementById('display-email').textContent = email;
                    goToStep(3);
                    startTimer(600);
                    startResendCooldown(data.cooldown || data.retryAfter || 30);
                    otpBoxes.forEach(b => b.value = '');
                    if (otpBoxes[0]) otpBoxes[0].focus();
                } else {
                    showAlert(data.message || 'Unable to send verification code. Please try again.');
                }
            }).catch((err) => {
                isSendingOtp = false;
                if (btn) {
                    btn.disabled = false; 
                    btn.innerHTML = originalBtnHtml;
                }
                console.error('OTP send error:', err);

                // Distinct field highlighting for invalid, already_registered, and unavailable
                if (err.category === 'invalid' || err.category === 'already_registered' || err.category === 'unavailable') {
                    setFieldFeedback('email', false, err.message);
                    const emailInput = document.getElementById('email');
                    if (emailInput) {
                        emailInput.scrollIntoView({ behavior: 'smooth', block: 'center' });
                        emailInput.focus();
                    }
                }
                showAlert(err.message || "Unable to send verification code. Please try again.");
                if (err.cooldown) {
                    startResendCooldown(err.cooldown);
                }
            });
        }

        function resendOtp() {
            if (isSendingOtp) {
                console.warn('OTP send already in progress. Ignoring duplicate click.');
                return;
            }

            hideAlert();
            const email = document.getElementById('email')?.value.trim();
            if (!email || !isValidGmailFormat(email)) {
                showAlert("Please enter a valid Gmail address (e.g., username@gmail.com).");
                return;
            }

            const requestId = (typeof crypto !== 'undefined' && crypto.randomUUID)
                ? crypto.randomUUID()
                : 'req_' + Date.now() + '_' + Math.random().toString(36).substring(2, 9);

            isSendingOtp = true;
            const resendBtn = document.getElementById('btn-resend-otp');
            const originalHtml = resendBtn ? resendBtn.innerHTML : 'RESEND OTP';
            if (resendBtn) {
                resendBtn.disabled = true;
                resendBtn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span> Sending new code...';
            }

            fetch('{{ route("otp.register.send") }}', {
                method: 'POST',
                headers: { 
                    'X-CSRF-TOKEN': '{{ csrf_token() }}', 
                    'X-Request-Id': requestId,
                    'Content-Type': 'application/json',
                    'Accept': 'application/json'
                },
                body: JSON.stringify({ email: email, request_id: requestId })
            }).then(async r => {
                const isJson = r.headers.get('content-type')?.includes('application/json');
                const data = isJson ? await r.json() : null;
                if (!r.ok || (data && data.success === false)) {
                    const retrySecs = data ? (data.retryAfter || data.retry_after || data.cooldown) : null;
                    let errorMsg = data && data.message ? data.message : 'Unable to send verification code. Please try again.';
                    if (r.status === 429 && retrySecs) {
                        errorMsg = `Please wait ${retrySecs} seconds before requesting another code.`;
                    }
                    const err = new Error(errorMsg);
                    err.status = r.status;
                    err.category = data?.category || (r.status === 429 ? 'rate_limited' : 'unavailable');
                    err.cooldown = retrySecs;
                    throw err;
                }
                return data;
            }).then(data => {
                isSendingOtp = false;
                if (resendBtn) resendBtn.innerHTML = originalHtml;
                if (data.success) {
                    showSuccessAlert("A new verification code has been sent.");
                    startTimer(600);
                    startResendCooldown(data.cooldown || data.retryAfter || 30);
                    otpBoxes.forEach(b => b.value = '');
                    if (otpBoxes[0]) otpBoxes[0].focus();
                } else {
                    if (resendBtn) resendBtn.disabled = false;
                    showAlert(data.message || 'Unable to send verification code. Please try again.');
                }
            }).catch((err) => {
                isSendingOtp = false;
                if (resendBtn) resendBtn.innerHTML = originalHtml;
                console.error('Resend OTP error:', err);
                if (err.category === 'invalid' || err.category === 'already_registered' || err.category === 'unavailable') {
                    setFieldFeedback('email', false, err.message);
                }
                showAlert(err.message || 'Unable to send verification code. Please try again.');
                if (err.cooldown) {
                    startResendCooldown(err.cooldown);
                } else if (resendBtn) {
                    resendBtn.disabled = false;
                }
            });
        }

        function verifyOtpAndSubmit() {
            hideAlert();

            const termsCheckbox = document.getElementById('terms');
            if (termsCheckbox && !termsCheckbox.checked) {
                showAlert('You must read and agree to the Privacy Notice and Terms & Conditions to create an account.');
                return;
            }

            const otp = Array.from(otpBoxes).map(b => b.value).join('');
            if (otp.length !== 6) { showAlert("Please enter the full 6-digit verification code."); return; }

            const email = document.getElementById('email')?.value.trim();
            const btn = document.getElementById('btn-submit');
            const originalBtnHtml = btn ? btn.innerHTML : 'VERIFY';
            if (btn) {
                btn.disabled = true; 
                btn.innerHTML = '<span class="spinner-border spinner-border-sm me-2"></span> Verifying...';
            }

            fetch('{{ route("otp.register.verify") }}', {
                method: 'POST',
                headers: { 
                    'X-CSRF-TOKEN': '{{ csrf_token() }}', 
                    'Content-Type': 'application/json',
                    'Accept': 'application/json'
                },
                body: JSON.stringify({ email: email, otp: otp })
            }).then(async r => {
                const isJson = r.headers.get('content-type')?.includes('application/json');
                const data = isJson ? await r.json() : null;
                if (!r.ok) {
                    const errorMsg = data && data.message ? data.message : 'Invalid verification code.';
                    throw new Error(errorMsg);
                }
                return data;
            }).then(data => {
                if (data.success) {
                    document.getElementById('hidden_otp').value = otp;
                    clearInterval(timerInterval);
                    clearInterval(resendCooldownInterval);
                    const selectedRole = document.querySelector('input[name="role"]:checked')?.value;
                    const completionCopy = selectedRole === 'teacher'
                        ? { title: 'Teacher request submitted', message: 'Your school administrator must approve your employee details before you can sign in.', progress: 'Submitting your teacher details for school review…' }
                        : selectedRole === 'student'
                            ? { title: 'Student details submitted', message: 'Your school will review your Student ID before you can access the student portal.', progress: 'Submitting your student details for school review…' }
                            : { title: 'Parent account ready', message: 'Your parent portal is ready. You can link a student after signing in.', progress: 'Opening your parent portal…' };
                    document.getElementById('registration-success-title').textContent = completionCopy.title;
                    document.getElementById('registration-success-message').textContent = completionCopy.message;
                    document.getElementById('registration-step-kicker').textContent = 'COMPLETE';
                    document.getElementById('registration-step-title').textContent = completionCopy.title;
                    document.getElementById('registration-step-intro').textContent = completionCopy.message;
                    document.getElementById('step-desc').textContent = 'Account setup complete';
                    showSuccessAlert(completionCopy.progress);
                    document.getElementById('indicator-3').classList.add('completed');
                    document.getElementById('indicator-3').classList.remove('active');
                    document.getElementById('indicator-3').removeAttribute('aria-current');
                    
                    document.querySelectorAll('.form-step').forEach(el => el.classList.remove('active'));
                    document.getElementById('step-success').classList.add('active');
                    document.getElementById('step-desc').textContent = 'Registration complete';
                    
                    setTimeout(() => {
                        updateFullName();
                        const form = document.getElementById('regForm');
                        if (form) {
                            try {
                                var devKey = (typeof window.getOrCreateDeviceKey === 'function')
                                    ? window.getOrCreateDeviceKey()
                                    : (localStorage.getItem('student_device_key') || localStorage.getItem('attendance_device_uuid') || '');
                                var rKey = document.getElementById('regDeviceKey');
                                var rFp = document.getElementById('regDeviceFingerprint');
                                if (rKey && devKey) rKey.value = devKey;
                                if (rFp && devKey) rFp.value = devKey;
                            } catch(e) {}
                            form.dataset.submitting = 'true';
                            form.submit();
                        }
                    }, 1500);
                } else {
                    if (btn) {
                        btn.disabled = false; 
                        btn.innerHTML = originalBtnHtml;
                    }
                    showAlert(data.message || 'Invalid verification code.');
                }
            }).catch((err) => {
                if (btn) {
                    btn.disabled = false; 
                    btn.innerHTML = originalBtnHtml;
                }
                console.error('OTP verify error:', err);
                showAlert(err.message || "Invalid verification code.");
            });
        }

        // Attach Event Listeners securely via JavaScript
        function initRegisterPage() {
            // Role radios and cards
            const roleStudent = document.getElementById('role_student');
            const roleParent = document.getElementById('role_parent');
            const roleTeacher = document.getElementById('role_teacher');
            const cardStudent = document.getElementById('role-card-student');
            const cardParent = document.getElementById('role-card-parent');
            const cardTeacher = document.getElementById('role-card-teacher');

            if (roleStudent) {
                roleStudent.addEventListener('change', () => toggleFields('student'));
            }
            if (roleParent) {
                roleParent.addEventListener('change', () => toggleFields('parent'));
            }
            if (roleTeacher) {
                roleTeacher.addEventListener('change', () => toggleFields('teacher'));
            }
            if (cardStudent) {
                cardStudent.addEventListener('click', (e) => {
                    selectRole('student');
                });
            }
            if (cardParent) {
                cardParent.addEventListener('click', (e) => {
                    selectRole('parent');
                });
            }
            if (cardTeacher) {
                cardTeacher.addEventListener('click', (e) => {
                    selectRole('teacher');
                });
            }

            // Middle name checkbox
            const noMnCheckbox = document.getElementById('no_middle_name');
            if (noMnCheckbox) {
                noMnCheckbox.addEventListener('change', function() {
                    toggleNoMiddleName(this);
                });
                if (noMnCheckbox.checked) {
                    toggleNoMiddleName(noMnCheckbox);
                }
            }

            // Live field input validation & full name composition
            const fnInput = document.getElementById('first_name');
            if (fnInput) {
                fnInput.addEventListener('input', () => {
                    updateFullName();
                    if (document.getElementById('wrap-first_name')?.classList.contains('is-invalid')) {
                        validateSingleField('first_name', true);
                    }
                });
                fnInput.addEventListener('blur', () => {
                    if (fnInput.value.trim()) validateSingleField('first_name', true);
                });
            }

            const mnInput = document.getElementById('middle_name');
            if (mnInput) {
                mnInput.addEventListener('input', updateFullName);
            }

            const snInput = document.getElementById('surname');
            if (snInput) {
                snInput.addEventListener('input', () => {
                    updateFullName();
                    if (document.getElementById('wrap-surname')?.classList.contains('is-invalid')) {
                        validateSingleField('surname', true);
                    }
                });
                snInput.addEventListener('blur', () => {
                    if (snInput.value.trim()) validateSingleField('surname', true);
                });
            }


            const crsSelect = document.getElementById('course');
            if (crsSelect && crsSelect.tagName === 'SELECT') {
                crsSelect.addEventListener('change', () => validateSingleField('course', true));
            }

            const snInputField = document.getElementById('student_number');
            if (snInputField) {
                snInputField.addEventListener('input', () => {
                    const serverAlert = document.getElementById('server-validation-alert');
                    const hasStaleStudentIdError = serverAlert?.dataset.field === 'student_number';
                    if (hasStaleStudentIdError) {
                        serverAlert.style.display = 'none';
                    }
                    if (hasStaleStudentIdError || document.getElementById('wrap-student_number')?.classList.contains('is-invalid')) {
                        validateSingleField('student_number', true);
                    }
                });
                snInputField.addEventListener('blur', () => {
                    if (!snInputField.disabled) validateSingleField('student_number', true);
                });
            }

            const yLvlSelect = document.getElementById('year_level');
            if (yLvlSelect) {
                yLvlSelect.addEventListener('change', () => validateSingleField('year_level', true));
            }

            const semSelect = document.getElementById('semester');
            if (semSelect) {
                semSelect.addEventListener('change', () => validateSingleField('semester', true));
            }

            // Step 1: Continue Button
            const btnContinueStep1 = document.getElementById('btn-continue-step1');
            if (btnContinueStep1) {
                btnContinueStep1.addEventListener('click', handleContinueStep1);
            }

            // Step 1: Enter Key submission
            document.querySelectorAll('#step-1 input, #step-1 select').forEach(el => {
                el.addEventListener('keydown', (e) => {
                    if (e.key === 'Enter') {
                        e.preventDefault();
                        handleContinueStep1(e);
                    }
                });
            });

            // Step 2: Email input live validation
            const emailInput = document.getElementById('email');
            if (emailInput) {
                emailInput.addEventListener('input', () => {
                    const hiddenOtp = document.getElementById('hidden_otp');
                    if (hiddenOtp) hiddenOtp.value = '';
                    if (document.getElementById('wrap-email')?.classList.contains('is-invalid')) {
                        validateSingleField('email', true);
                    }
                });
                emailInput.addEventListener('blur', () => {
                    if (emailInput.value.trim()) {
                        validateSingleField('email', true);
                    }
                });
            }

            const passwordInput = document.getElementById('password');
            const passwordConfirmationInput = document.getElementById('password_confirmation');
            if (passwordInput) {
                passwordInput.addEventListener('input', () => {
                    updatePasswordCriteria();
                    if (passwordConfirmationInput?.value) validatePasswordConfirmationLive();
                });
            }
            if (passwordConfirmationInput) {
                passwordConfirmationInput.addEventListener('input', validatePasswordConfirmationLive);
            }
            updatePasswordCriteria();

            // Step 2 Buttons
            const btnBackStep2 = document.getElementById('btn-back-step2');
            if (btnBackStep2) {
                btnBackStep2.addEventListener('click', (e) => {
                    e.preventDefault();
                    goToStep(1);
                });
            }

            const btnVerify = document.getElementById('btn-verify');
            if (btnVerify) {
                btnVerify.addEventListener('click', (e) => {
                    e.preventDefault();
                    sendOtp();
                });
            }

            document.querySelectorAll('#step-2 input').forEach(el => {
                el.addEventListener('keydown', (e) => {
                    if (e.key === 'Enter') {
                        e.preventDefault();
                        sendOtp();
                    }
                });
            });

            // Password eye toggle buttons
            const togglePassBtn = document.getElementById('btn-toggle-password');
            if (togglePassBtn) {
                togglePassBtn.addEventListener('click', (e) => {
                    togglePassword('password', togglePassBtn, e);
                });
                togglePassBtn.addEventListener('mousedown', (e) => {
                    e.preventDefault();
                });
            }

            const togglePassConfBtn = document.getElementById('btn-toggle-password-conf');
            if (togglePassConfBtn) {
                togglePassConfBtn.addEventListener('click', (e) => {
                    togglePassword('password_confirmation', togglePassConfBtn, e);
                });
                togglePassConfBtn.addEventListener('mousedown', (e) => {
                    e.preventDefault();
                });
            }

            // Step 3 Buttons
            const btnBackStep3 = document.getElementById('btn-back-step3');
            if (btnBackStep3) {
                btnBackStep3.addEventListener('click', (e) => {
                    e.preventDefault();
                    goToStep(2);
                });
            }

            const btnSubmit = document.getElementById('btn-submit');
            if (btnSubmit) {
                btnSubmit.addEventListener('click', (e) => {
                    e.preventDefault();
                    verifyOtpAndSubmit();
                });
            }

            const btnResendOtp = document.getElementById('btn-resend-otp');
            if (btnResendOtp) {
                btnResendOtp.addEventListener('click', (e) => {
                    e.preventDefault();
                    resendOtp();
                });
            }

            // Form Submit guard
            const regForm = document.getElementById('regForm');
            if (regForm) {
                regForm.addEventListener('submit', function(e) {
                    if (!this.dataset.submitting) {
                        e.preventDefault();
                        return false;
                    }
                });
            }

            // Initialize dynamic fields display
            toggleFields();
        }

        // Global functions exposed on window
        window.showAlert = showAlert;
        window.hideAlert = hideAlert;
        window.showSuccessAlert = showSuccessAlert;
        window.setFieldFeedback = setFieldFeedback;
        window.clearFieldFeedback = clearFieldFeedback;
        window.selectRole = selectRole;
        window.toggleFields = toggleFields;
        window.updateFullName = updateFullName;
        window.toggleNoMiddleName = toggleNoMiddleName;
        window.validateSingleField = validateSingleField;
        window.validateStep1Full = validateStep1Full;
        window.handleContinueStep1 = handleContinueStep1;
        window.goToStep = goToStep;
        window.togglePassword = togglePassword;
        window.sendOtp = sendOtp;
        window.resendOtp = resendOtp;
        window.verifyOtpAndSubmit = verifyOtpAndSubmit;

        if (document.readyState === 'loading') {
            document.addEventListener('DOMContentLoaded', initRegisterPage);
        } else {
            initRegisterPage();
        }

    </script>
    @include('partials.pwa-body')
</body>
</html>
