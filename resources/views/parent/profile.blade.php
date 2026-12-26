@extends('layouts.app')
@section('page-title', 'Account Settings')

@php
    $user = Auth::user();
    $linkedChildren = $linkedChildren ?? collect();
    $unusedRecoveryCodesCount = (int) ($unusedRecoveryCodesCount ?? 0);
    $lastRecoveryGeneratedAt = $lastRecoveryGeneratedAt ?? null;
    $prefs = $user->notification_preferences ?? [];
    $emailNotifs = $prefs['email_notifications'] ?? true;
    $pushNotifs = $prefs['push_notifications'] ?? true;
    $hasCustomAvatar = !empty($user->profile_image);
    $avatarUrl = $hasCustomAvatar ? $user->profile_photo_url_with_version : null;
    $uParts = preg_split('/\s+/', trim((string) $user->name)) ?: [];
    $uInitials = mb_strtoupper(mb_substr($uParts[0] ?? 'G', 0, 1))
        . (count($uParts) > 1 ? mb_strtoupper(mb_substr($uParts[count($uParts) - 1], 0, 1)) : mb_strtoupper(mb_substr($uParts[0] ?? 'D', 1, 1)));
    $uInitials = trim($uInitials) ?: 'GD';
    $hasSecurityErrors = $errors->hasAny(['otp', 'new_email', 'current_password', 'password', 'password_confirmation']);
    $hasEmailErrors = $errors->hasAny(['new_email', 'current_password']) || ($errors->has('otp') && old('new_email'));
    $hasPasswordErrors = $errors->hasAny(['password', 'password_confirmation']) || ($errors->has('otp') && !old('new_email'));
    $initialTab = $hasSecurityErrors ? 'security' : 'profile';

    $pfSettingsItems = [
        [
            'id' => 'profile',
            'label' => 'Profile & Guardian',
            'sub' => ($user->phone ?: 'Add phone number') . ' · Guardian details',
            'icon' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="8" r="5"/><path d="M20 21a8 8 0 0 0-16 0"/></svg>',
        ],
        [
            'id' => 'security',
            'label' => 'Password & Email',
            'sub' => $user->email,
            'icon' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M20 13c0 5-3.5 7.5-7.66 8.95a1 1 0 0 1-.67-.01C7.5 20.5 4 18 4 13V6a1 1 0 0 1 1-1c2 0 4.5-1.2 6.24-2.72a1.17 1.17 0 0 1 1.52 0C14.51 3.81 17 5 19 5a1 1 0 0 1 1 1z"/><path d="m9 12 2 2 4-4"/></svg>',
        ],
        [
            'id' => 'fingerprint',
            'label' => 'Fingerprint & face sign-in',
            'sub' => 'Device biometric registration',
            'icon' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 10a2 2 0 0 0-2 2c0 1.02-.1 2.51-.26 4"/><path d="M14 13.12c0 2.38 0 6.38-1 8.88"/><path d="M2 12a10 10 0 0 1 18-6"/><path d="M5 19.5C5.5 18 6 15 6 12a6 6 0 0 1 .34-2"/><path d="M9 6.8a6 6 0 0 1 9 5.2v2"/></svg>',
        ],
        [
            'id' => 'preferences',
            'label' => 'Alert Preferences',
            'sub' => 'Email and in-app alert channels',
            'icon' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M6 8a6 6 0 0 1 12 0c0 7 3 9 3 9H3s3-2 3-9"/><path d="M10.3 21a1.94 1.94 0 0 0 3.4 0"/></svg>',
        ],
        [
            'id' => 'recovery',
            'label' => 'Recovery Codes',
            'sub' => $unusedRecoveryCodesCount > 0 ? ($unusedRecoveryCodesCount . ' unused backup ' . \Illuminate\Support\Str::plural('code', $unusedRecoveryCodesCount)) : 'Single-use backup sign-in codes',
            'icon' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m21 2-2 2m-7.61 7.61a5.5 5.5 0 1 1-7.778 7.778 5.5 5.5 0 0 1 7.777-7.777zm0 0L15.5 7.5m0 0 3 3L22 7l-3-3m-3.5 3.5L19 4"/></svg>',
        ],
    ];
@endphp

@section('role-sidebar')
@php
    $pfSettingsNavItems = [];
    foreach ($pfSettingsItems as $item) {
        $isActive = $item['id'] === $initialTab;
        $pfSettingsNavItems[] = [
            'type' => 'button',
            'label' => $item['label'],
            'active' => $isActive,
            'suppressAriaCurrent' => true,
            'attrs' => [
                'id' => 'parentAccountTab-' . $item['id'],
                'role' => 'tab',
                'data-parent-profile-tab' => $item['id'],
                'aria-controls' => 'tab-' . $item['id'],
                'aria-selected' => $isActive ? 'true' : 'false',
                'tabindex' => $isActive ? '0' : '-1',
            ],
            'icon' => $item['icon'],
        ];
    }
@endphp

@include('layouts.sidebars.partials.brand-header', [
    'prefix' => 'pf',
    'homeUrl' => route('parent.dashboard'),
    'headExtraClass' => 'parent-sidebar-brand',
    'toggleId' => 'burgerBtn',
    'toggleDataAction' => 'toggle-sidebar',
])

@include('layouts.sidebars.partials.nav-items', [
    'prefix' => 'pf',
    'navClass' => 'pf-sidebar-nav',
    'navRole' => 'tablist',
    'navLabel' => 'Account sections',
    'backLink' => [
        'href' => route('parent.dashboard'),
        'id' => 'settingsBackToDashboardLink',
        'label' => 'Back to app',
        'title' => 'Back to Family Overview',
        'dataTitle' => 'Back to Family Overview',
        'ariaLabel' => 'Back to Family Overview',
    ],
    'sections' => [
        ['label' => null, 'items' => $pfSettingsNavItems],
    ],
])
@endsection

@section('content')
<div class="pf-settings-shell pf-stack" id="pfSettingsShell" data-mobile-view="{{ $errors->any() ? 'detail' : 'hub' }}">
    @if($errors->any())
        <div class="pf-warning-box is-severe" role="alert">
            <span class="pf-warning-sev">Action Needed</span>
            <p class="pf-warning-msg" style="color:var(--pf-text);">{{ $errors->first() }}</p>
        </div>
    @endif

    {{-- MOBILE DRILL-DOWN SETTINGS HUB --}}
    <div class="pf-mobile-settings-hub" id="pfMobileSettingsHub">
        <div class="pf-card" style="display:flex;align-items:center;gap:14px;">
            <span class="pf-avatar is-lg">
                @if($hasCustomAvatar)
                    <img src="{{ $avatarUrl }}" class="user-avatar-img" alt="{{ $user->name }}">
                @else
                    {{ $uInitials }}
                @endif
            </span>
            <div style="min-width:0;">
                <div style="font-size:0.90625rem;font-weight:600;color:var(--pf-text);white-space:nowrap;overflow:hidden;text-overflow:ellipsis;">{{ $user->name }}</div>
                <div style="font-size:0.75rem;color:var(--pf-rose);font-weight:500;">Parent / Guardian</div>
                <div class="pf-card-sub" style="white-space:nowrap;overflow:hidden;text-overflow:ellipsis;">{{ $user->email }}</div>
            </div>
        </div>

        <div class="pf-hub-list">
            @foreach($pfSettingsItems as $item)
                <button type="button" class="pf-hub-row" data-open-settings-section="{{ $item['id'] }}">
                    <div class="pf-hub-row-left">
                        <span class="pf-hub-icon">{!! $item['icon'] !!}</span>
                        <div class="pf-hub-copy">
                            <div class="pf-hub-title">{{ $item['label'] }}</div>
                            <div class="pf-hub-sub">{{ $item['sub'] }}</div>
                        </div>
                    </div>
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="var(--pf-text-muted)" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="flex-shrink:0;" aria-hidden="true"><path d="m9 18 6-6-6-6"/></svg>
                </button>
            @endforeach

            <a href="{{ route('parent.link.form') }}" class="pf-hub-row">
                <div class="pf-hub-row-left">
                    <span class="pf-hub-icon">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M22 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/></svg>
                    </span>
                    <div class="pf-hub-copy">
                        <div class="pf-hub-title">My Children</div>
                        <div class="pf-hub-sub">{{ $linkedChildren->count() }} linked {{ \Illuminate\Support\Str::plural('student', $linkedChildren->count()) }}</div>
                    </div>
                </div>
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="var(--pf-text-muted)" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="flex-shrink:0;" aria-hidden="true"><path d="m9 18 6-6-6-6"/></svg>
            </a>
        </div>

        <button type="button" class="pf-btn pf-btn-danger pf-btn-full is-lg" data-trigger-logout>
            <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><polyline points="16 17 21 12 16 7"/><line x1="21" x2="9" y1="12" y2="12"/></svg>
            <span>Sign Out</span>
        </button>
    </div>

    {{-- MOBILE DETAIL BACK BAR (fallback if topbar back button is hidden) --}}
    <div class="pf-mobile-settings-back-bar">
        <button type="button" class="pf-btn pf-btn-ghost is-sm" id="pfMobileSettingsBackBtn">
            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m12 19-7-7 7-7"/><path d="M19 12H5"/></svg>
            <span>Back to Settings</span>
        </button>
    </div>

    {{-- SETTINGS PANELS --}}
    <div class="pf-settings-panels">

        {{-- ── TAB 1: PROFILE & GUARDIAN ── --}}
        <section id="tab-profile" role="tabpanel" aria-labelledby="parentAccountTab-profile" aria-hidden="{{ $initialTab === 'profile' ? 'false' : 'true' }}" class="pf-settings-panel {{ $initialTab === 'profile' ? 'active' : '' }}">
            <div style="margin-bottom:14px;">
                <h2 class="pf-card-title" style="font-size:1rem;">Profile &amp; Guardian Details</h2>
                <p class="pf-card-sub" style="margin:3px 0 0;">Keep your contact details current so the school can reach you for urgent attendance notices.</p>
            </div>

            <div class="pf-settings-grid">
                <div class="pf-card pf-stack">
                    <div class="pf-profile-identity-row">
                        <x-profile-photo-manager :user="$user" :size="76" avatar-id="profilePreview" />
                        <div class="pf-profile-identity-copy">
                            <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
                                <span class="pf-profile-identity-name">{{ $user->name }}</span>
                                <span class="pf-pill pf-pill-brand">Parent / Guardian</span>
                            </div>
                            <span class="pf-profile-identity-email">{{ $user->email }}</span>
                            <span class="pf-profile-identity-hint">Tap the camera badge to update your photo (JPG, PNG, or WEBP · max 5 MB).</span>
                        </div>
                    </div>

                    <form action="{{ route('parent.profile.update') }}" method="POST" class="pf-stack">
                        @csrf
                        <input type="hidden" name="update_scope" value="profile">

                        <div style="display:grid;grid-template-columns:repeat(auto-fit, minmax(210px, 1fr));gap:12px;">
                            <div>
                                <label class="pf-label" for="pfGuardName">Full Name</label>
                                <input type="text" id="pfGuardName" name="name" class="pf-input" value="{{ old('name', $user->name) }}" autocomplete="name" required>
                            </div>
                            <div>
                                <label class="pf-label" for="pfGuardPhone">Phone Number</label>
                                <input type="tel" id="pfGuardPhone" name="phone" class="pf-input pf-mono" value="{{ old('phone', $user->phone) }}" placeholder="+63 900 000 0000" autocomplete="tel" inputmode="tel">
                            </div>
                        </div>

                        <div style="display:flex;justify-content:flex-end;padding-top:4px;">
                            <button type="submit" class="pf-btn pf-btn-primary">Save Changes</button>
                        </div>
                    </form>
                </div>

                <div class="pf-stack" style="gap:12px;">
                    <div class="pf-card is-tight">
                        <div class="pf-card-head">
                            <h3 class="pf-card-title">Connected Students ({{ $linkedChildren->count() }})</h3>
                            <a href="{{ route('parent.link.form') }}" class="pf-link">Manage &rarr;</a>
                        </div>
                        @if($linkedChildren->isNotEmpty())
                            <div class="pf-stack" style="gap:8px;">
                                @foreach($linkedChildren as $lc)
                                    @php
                                        $lcExcused = (int) ($lc->excused_count ?? 0);
                                        $lcTotal = (int) $lc->present_count + (int) $lc->late_count + (int) $lc->absent_count + $lcExcused;
                                        $lcRate = $lcTotal > 0 ? round((($lc->present_count + $lc->late_count + $lcExcused) / $lcTotal) * 100) : null;
                                        $lcParts = preg_split('/\s+/', trim((string) $lc->name)) ?: [];
                                        $lcInit = mb_strtoupper(mb_substr($lcParts[0] ?? 'S', 0, 1)) . mb_strtoupper(mb_substr($lcParts[count($lcParts) - 1] ?? '', 0, 1));
                                    @endphp
                                    <div style="padding:9px 11px;border-radius:10px;background:var(--pf-surface-2);border:1px solid var(--pf-border);display:flex;align-items:center;justify-content:space-between;gap:10px;">
                                        <div style="display:flex;align-items:center;gap:9px;min-width:0;">
                                            <span class="pf-child-mini-avatar" style="width:32px;height:32px;font-size:0.75rem;">{{ trim($lcInit) ?: 'ST' }}</span>
                                            <div style="min-width:0;">
                                                <div style="font-size:0.78125rem;font-weight:600;color:var(--pf-text);white-space:nowrap;overflow:hidden;text-overflow:ellipsis;">{{ $lc->name }}</div>
                                                <div class="pf-mono pf-card-sub" style="font-size:0.75rem;">{{ $lc->student_number ?: 'Student' }}@if($lc->course) · {{ $lc->course }}@endif</div>
                                            </div>
                                        </div>
                                        <span class="pf-mono" style="font-size:0.75rem;font-weight:600;color:{{ $lcRate === null ? 'var(--pf-text-muted)' : ($lcRate >= 90 ? 'var(--pf-emerald)' : ($lcRate >= 75 ? 'var(--pf-amber-text)' : 'var(--pf-danger)')) }};">
                                            {{ $lcRate === null ? '—' : $lcRate . '%' }}
                                        </span>
                                    </div>
                                @endforeach
                            </div>
                        @else
                            <p class="pf-card-sub" style="margin:0;">No linked students yet.</p>
                        @endif
                    </div>

                    <div class="pf-card is-tight">
                        <div class="pf-list-divide">
                            <div class="pf-list-row">
                                <span class="pf-card-sub">Guardian Status</span>
                                <span class="pf-pill pf-pill-emerald">Verified Account</span>
                            </div>
                            <div class="pf-list-row">
                                <span class="pf-card-sub">Campus</span>
                                <span style="font-size:0.75rem;font-weight:500;">Osmeña Colleges Mobo</span>
                            </div>
                            <div class="pf-list-row">
                                <span class="pf-card-sub">Email</span>
                                <span style="font-size:0.75rem;font-weight:500;">{{ $user->email }}</span>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </section>

        {{-- ── TAB 2: PASSWORD & EMAIL ── --}}
        <section id="tab-security" role="tabpanel" aria-labelledby="parentAccountTab-security" aria-hidden="{{ $initialTab === 'security' ? 'false' : 'true' }}" class="pf-settings-panel {{ $initialTab === 'security' ? 'active' : '' }}">
            @include('partials.device-usage-settings')
            <div style="margin-bottom:14px;">
                <h2 class="pf-card-title" style="font-size:1rem;">Password &amp; Email</h2>
                <p class="pf-card-sub" style="margin:3px 0 0;">Verify with a one-time email code before updating your sign-in email or password.</p>
            </div>

            <div class="pf-settings-grid">
                <div class="pf-card pf-stack">
                    {{-- Change Email via OTP --}}
                    <div style="padding-bottom:16px;border-bottom:1px solid var(--pf-border);">
                        <div style="display:flex;align-items:center;gap:8px;margin-bottom:8px;">
                            <span class="pf-card-title">Linked Email Address</span>
                            <span class="pf-pill pf-pill-emerald">Verified</span>
                        </div>

                        <div id="emailStep1" style="{{ $hasEmailErrors ? 'display:none;' : '' }}">
                            <div style="padding:10px 12px;border-radius:10px;background:var(--pf-surface-2);border:1px solid var(--pf-border);font-size:0.8125rem;font-weight:500;margin-bottom:10px;">
                                {{ $user->email }}
                            </div>
                            <p class="pf-card-sub" style="margin:0 0 12px;">An OTP will be sent to your current email to verify it's you before changing.</p>
                            <button type="button" id="sendEmailOtpBtn" class="pf-btn pf-btn-primary is-sm">Send OTP to Current Email</button>
                        </div>

                        <div id="emailStep2" style="{{ $hasEmailErrors ? 'display:block;' : 'display:none;' }}">
                            <div class="pf-standing-good" style="margin-bottom:12px;">
                                <div class="pf-standing-good-title">OTP sent to {{ $user->email }}. Check your inbox.</div>
                            </div>
                            <form id="emailChangeForm" action="{{ route('otp.email.change') }}" method="POST" class="pf-stack" style="gap:10px;">
                                @csrf
                                <div>
                                    <label class="pf-label" for="ed1">Enter 6-Digit OTP</label>
                                    <div class="pf-otp-row">
                                        @for($j = 1; $j <= 6; $j++)
                                            <input type="text" class="pf-otp-box email-otp-digit" maxlength="1" inputmode="numeric" autocomplete="{{ $j === 1 ? 'one-time-code' : 'off' }}" id="ed{{ $j }}" aria-label="Email OTP digit {{ $j }}">
                                        @endfor
                                    </div>
                                    <input type="hidden" name="otp" id="emailOtpHidden">
                                </div>
                                <div>
                                    <label class="pf-label" for="pfNewEmailInput">New Email Address</label>
                                    <input type="email" id="pfNewEmailInput" name="new_email" class="pf-input" value="{{ old('new_email') }}" placeholder="newemail@gmail.com" autocomplete="email" required>
                                </div>
                                <div>
                                    <label class="pf-label" for="pfEmailCurrentPassword">Current Password</label>
                                    <div class="pf-pw-wrap">
                                        <input type="password" id="pfEmailCurrentPassword" name="current_password" class="pf-input" placeholder="Enter your current password to confirm" autocomplete="current-password" required>
                                        <button type="button" class="pf-eye-btn" data-pf-toggle-pw="pfEmailCurrentPassword" aria-controls="pfEmailCurrentPassword" aria-label="Show current password" aria-pressed="false"><i class="bi bi-eye-slash" aria-hidden="true"></i></button>
                                    </div>
                                </div>
                                <div style="display:flex;gap:8px;">
                                    <button type="button" id="cancelEmailOtpBtn" class="pf-btn pf-btn-ghost">Cancel</button>
                                    <button type="submit" id="submitEmailOtpBtn" class="pf-btn pf-btn-primary">Change Email</button>
                                </div>
                            </form>
                        </div>
                    </div>

                    {{-- Change Password via OTP --}}
                    <div>
                        <div class="pf-card-title" style="margin-bottom:8px;">Account Password</div>

                        <div id="otpStep1" style="{{ $hasPasswordErrors ? 'display:none;' : '' }}">
                            <p class="pf-card-sub" style="margin:0 0 12px;">An OTP will be sent to <strong style="color:var(--pf-text);">{{ $user->email }}</strong> before you can update your password.</p>
                            <button type="button" id="sendOtpBtn" class="pf-btn pf-btn-ghost is-sm" style="color:var(--pf-rose);">Send OTP to Change Password</button>
                        </div>

                        <div id="otpStep2" style="{{ $hasPasswordErrors ? 'display:block;' : 'display:none;' }}">
                            <div class="pf-standing-good" style="margin-bottom:12px;">
                                <div class="pf-standing-good-title">OTP sent to {{ $user->email }}. Check your inbox.</div>
                            </div>
                            <form id="passwordChangeForm" action="{{ route('otp.change') }}" method="POST" class="pf-stack" style="gap:10px;">
                                @csrf
                                <div>
                                    <label class="pf-label" for="sd1">Enter 6-Digit OTP</label>
                                    <div class="pf-otp-row">
                                        @for($i = 1; $i <= 6; $i++)
                                            <input type="text" class="pf-otp-box otp-digit-s" maxlength="1" inputmode="numeric" autocomplete="{{ $i === 1 ? 'one-time-code' : 'off' }}" id="sd{{ $i }}" aria-label="Password OTP digit {{ $i }}">
                                        @endfor
                                    </div>
                                    <input type="hidden" name="otp" id="settingsOtpHidden">
                                </div>
                                <div>
                                    <label class="pf-label" for="spw1">New Password</label>
                                    <div class="pf-pw-wrap">
                                        <input type="password" name="password" id="spw1" class="pf-input" placeholder="12+ chars, mixed case, number, symbol" autocomplete="new-password" minlength="12" required>
                                        <button type="button" class="pf-eye-btn" data-pf-toggle-pw="spw1" aria-controls="spw1" aria-label="Show password" aria-pressed="false"><i class="bi bi-eye-slash" aria-hidden="true"></i></button>
                                    </div>
                                    <div class="pf-pw-strength" aria-live="polite">
                                        <div class="pf-pw-strength-head">
                                            <span>Password strength</span>
                                            <span id="pfPwStrengthLabel" class="pf-mono">Not entered</span>
                                        </div>
                                        <div class="pf-pw-bar" aria-hidden="true">
                                            <div class="pf-pw-bar-fill" id="pfPwStrengthFill"></div>
                                        </div>
                                        <ul class="pf-pw-checks">
                                            <li class="pf-pw-check" data-pw-check="len"><span aria-hidden="true">&#8226;</span> 12+ characters</li>
                                            <li class="pf-pw-check" data-pw-check="case"><span aria-hidden="true">&#8226;</span> Upper &amp; lowercase</li>
                                            <li class="pf-pw-check" data-pw-check="num"><span aria-hidden="true">&#8226;</span> At least one number</li>
                                            <li class="pf-pw-check" data-pw-check="sym"><span aria-hidden="true">&#8226;</span> Special symbol</li>
                                            <li class="pf-pw-check" data-pw-check="match"><span aria-hidden="true">&#8226;</span> Passwords match</li>
                                        </ul>
                                    </div>
                                </div>
                                <div>
                                    <label class="pf-label" for="spw2">Confirm Password</label>
                                    <div class="pf-pw-wrap">
                                        <input type="password" name="password_confirmation" id="spw2" class="pf-input" placeholder="Repeat new password" autocomplete="new-password" minlength="12" required>
                                        <button type="button" class="pf-eye-btn" data-pf-toggle-pw="spw2" aria-controls="spw2" aria-label="Show password confirmation" aria-pressed="false"><i class="bi bi-eye-slash" aria-hidden="true"></i></button>
                                    </div>
                                </div>
                                <div style="display:flex;gap:8px;">
                                    <button type="button" id="cancelOtpBtn" class="pf-btn pf-btn-ghost">Cancel</button>
                                    <button type="submit" id="submitOtpBtn" class="pf-btn pf-btn-primary">Update Password</button>
                                </div>
                            </form>
                        </div>
                    </div>
                </div>

                <div class="pf-card is-tight">
                    <h3 class="pf-card-title" style="margin-bottom:8px;">Security Checklist</h3>
                    <div class="pf-stack" style="gap:8px;font-size:0.75rem;color:var(--pf-text-secondary);">
                        <p style="margin:0;">Use a strong passphrase with at least 12 characters, mixed uppercase/lowercase letters, digits, and a symbol.</p>
                        <p style="margin:0;">Every email or password update requires fresh OTP confirmation to protect your linked children's attendance records.</p>
                    </div>
                </div>
            </div>
        </section>

        {{-- ── TAB 3: DEVICE BIOMETRICS ── --}}
        <section id="tab-fingerprint" role="tabpanel" aria-labelledby="parentAccountTab-fingerprint" aria-hidden="{{ $initialTab === 'fingerprint' ? 'false' : 'true' }}" class="pf-settings-panel {{ $initialTab === 'fingerprint' ? 'active' : '' }}">
            <div style="margin-bottom:14px;">
                <h2 class="pf-card-title" style="font-size:1rem;">Fingerprint &amp; face registration</h2>
                <p class="pf-card-sub" style="margin:3px 0 0;">Register this device to sign in with its fingerprint or face recognition. Your device keeps biometric data private.</p>
            </div>

            <div class="pf-settings-grid">
                <section class="pf-card pf-stack">
                    <div id="webauthnUnsupported" role="status" class="pf-warning-box is-severe" style="display:none;">
                        <span class="pf-warning-sev">Biometric Registration Unavailable</span>
                        <p id="webauthnUnsupportedMsg" class="pf-warning-msg" style="color:var(--pf-text);">Fingerprint or face sign-in is unavailable on this device.</p>
                    </div>

                    <div>
                        <div class="pf-label">Registered Devices</div>
                        <div id="deviceList">
                            <div class="pf-empty" id="noDevices" style="padding:24px 12px;border:1px dashed var(--pf-border-strong);border-radius:12px;">
                                <p class="pf-empty-title" style="font-size:0.8125rem;">No biometric sign-in registered yet</p>
                                <p class="pf-empty-text">Register this device to sign in with its fingerprint or face recognition.</p>
                            </div>
                        </div>
                    </div>

                    <div style="display:flex;align-items:center;gap:12px;flex-wrap:wrap;">
                        <button type="button" id="registerFpBtn" disabled class="pf-btn pf-btn-primary">
                            Register device biometrics
                        </button>
                        <span class="pf-card-sub">Device-managed biometric security</span>
                    </div>
                    <div id="fpMessage" style="display:none;font-size:0.78125rem;"></div>
                </section>

                <div class="pf-card is-tight">
                    <h3 class="pf-card-title" style="margin-bottom:8px;">How device biometrics work</h3>
                    <div class="pf-stack" style="gap:8px;font-size:0.75rem;color:var(--pf-text-secondary);">
                        <p style="margin:0;">Your device verifies you with its enrolled fingerprint or face recognition when you sign in.</p>
                        <p style="margin:0;">Your biometric data never leaves your device. Osmeña Colleges stores only a protected verification key and device details.</p>
                    </div>
                </div>
            </div>
        </section>

        {{-- ── TAB 4: ALERT PREFERENCES ── --}}
        <section id="tab-preferences" role="tabpanel" aria-labelledby="parentAccountTab-preferences" aria-hidden="{{ $initialTab === 'preferences' ? 'false' : 'true' }}" class="pf-settings-panel {{ $initialTab === 'preferences' ? 'active' : '' }}">
            <div style="margin-bottom:14px;">
                <h2 class="pf-card-title" style="font-size:1rem;">Alert Preferences</h2>
                <p class="pf-card-sub" style="margin:3px 0 0;">Choose how Osmeña Colleges notifies you about attendance, absences, and school notices.</p>
            </div>

            <div class="pf-settings-grid">
                <form action="{{ route('parent.profile.update') }}" method="POST" class="pf-card pf-stack">
                    @csrf
                    <input type="hidden" name="update_scope" value="preferences">

                    <div>
                        <h3 class="pf-card-title" style="margin-bottom:10px;">Notification Channels</h3>
                        <div class="pf-setting-row">
                            <div style="min-width:0;">
                                <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
                                    <span style="font-size:0.8125rem;font-weight:600;color:var(--pf-text);">Email Notifications</span>
                                    <span id="pfEmailChannelPill" class="pf-pill {{ $emailNotifs ? 'pf-pill-emerald' : 'pf-pill-amber' }}">{{ $emailNotifs ? 'Active' : 'Paused' }}</span>
                                </div>
                                <div class="pf-card-sub" style="margin-top:2px;">Receive absence alerts, daily digests, and excuse links at {{ $user->email }}</div>
                            </div>
                            <label class="pf-switch" aria-label="Toggle Email Notifications">
                                <input type="checkbox" id="pfEmailPrefToggle" name="email_notifications" {{ $emailNotifs ? 'checked' : '' }}>
                                <span class="pf-switch-thumb"></span>
                            </label>
                        </div>

                        <div class="pf-setting-row">
                            <div style="min-width:0;">
                                <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
                                    <span style="font-size:0.8125rem;font-weight:600;color:var(--pf-text);">In-App &amp; Push Alerts</span>
                                    <span id="pfPushChannelPill" class="pf-pill {{ $pushNotifs ? 'pf-pill-emerald' : 'pf-pill-amber' }}">{{ $pushNotifs ? 'Active' : 'Paused' }}</span>
                                </div>
                                <div class="pf-card-sub" style="margin-top:2px;">Receive real-time attendance notifications inside the Parent Portal</div>
                            </div>
                            <label class="pf-switch" aria-label="Toggle In-App Notifications">
                                <input type="checkbox" id="pfPushPrefToggle" name="push_notifications" {{ $pushNotifs ? 'checked' : '' }}>
                                <span class="pf-switch-thumb"></span>
                            </label>
                        </div>
                    </div>

                    <div style="display:flex;justify-content:flex-end;">
                        <button type="submit" class="pf-btn pf-btn-primary">Save Preferences</button>
                    </div>
                </form>

                <div class="pf-card is-tight">
                    <h3 class="pf-card-title" style="margin-bottom:8px;">How Guardian Alerts Work</h3>
                    <div class="pf-stack" style="gap:8px;font-size:0.75rem;color:var(--pf-text-secondary);">
                        <p style="margin:0;">Absence notifications and consecutive-absence warnings are delivered automatically when instructors finalize attendance.</p>
                        <p style="margin:0;">Keep email notifications enabled to receive daily digests and instant excuse submission links.</p>
                    </div>
                </div>

                <div class="pf-card is-tight">
                    @include('partials.app-updates-card', ['variant' => 'parent'])
                </div>
            </div>
        </section>

        {{-- ── TAB 5: RECOVERY CODES ── --}}
        <section id="tab-recovery" role="tabpanel" aria-labelledby="parentAccountTab-recovery" aria-hidden="{{ $initialTab === 'recovery' ? 'false' : 'true' }}" class="pf-settings-panel {{ $initialTab === 'recovery' ? 'active' : '' }}">
            <div style="margin-bottom:14px;">
                <h2 class="pf-card-title" style="font-size:1rem;">Recovery Codes</h2>
                <p class="pf-card-sub" style="margin:3px 0 0;">Single-use backup codes let you sign in if you lose access to your email or device biometrics.</p>
            </div>

            <div class="pf-settings-grid">
                <div class="pf-card pf-stack">
                    @php
                        $vaultTone = $unusedRecoveryCodesCount >= 3 ? 'pf-pill-emerald' : ($unusedRecoveryCodesCount > 0 ? 'pf-pill-amber' : 'pf-pill-rose');
                        $vaultBadge = $unusedRecoveryCodesCount >= 3 ? 'Protected' : ($unusedRecoveryCodesCount > 0 ? 'Running low' : 'Not set');
                        $lastGenFormatted = $lastRecoveryGeneratedAt
                            ? \Carbon\Carbon::parse($lastRecoveryGeneratedAt)->timezone('Asia/Manila')->format('M d, Y')
                            : null;
                    @endphp
                    <div class="pf-vault-status">
                        <div class="pf-vault-meta">
                            <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
                                <span class="pf-vault-count" id="pfVaultCountText">
                                    {{ $unusedRecoveryCodesCount > 0 ? ($unusedRecoveryCodesCount . ' unused backup ' . \Illuminate\Support\Str::plural('code', $unusedRecoveryCodesCount) . ' remaining') : 'No backup codes active yet' }}
                                </span>
                                <span class="pf-pill {{ $vaultTone }}" id="pfVaultStatusPill">{{ $vaultBadge }}</span>
                            </div>
                            <span class="pf-card-sub" id="pfVaultLastGen">
                                @if($lastGenFormatted)
                                    Last generated on {{ $lastGenFormatted }} · Generating fresh codes replaces any earlier batch.
                                @else
                                    Generate a fresh batch of single-use codes and store them offline.
                                @endif
                            </span>
                        </div>
                        <button type="button" id="generateCodesBtn" class="pf-btn pf-btn-primary is-sm">
                            {{ $unusedRecoveryCodesCount > 0 ? 'Regenerate Codes' : 'Generate Recovery Codes' }}
                        </button>
                    </div>

                    <div id="recoveryCodesList" style="display:none;" class="pf-stack">
                        <div class="pf-warning-box is-severe">
                            <span class="pf-warning-sev">Save These Codes Now</span>
                            <p class="pf-warning-msg" style="color:var(--pf-text);">Store these codes in a safe place. For your security, they will not be displayed again after leaving this page.</p>
                        </div>
                        <div id="codesContainer" class="pf-recovery-grid"></div>
                        <div style="display:flex;gap:8px;flex-wrap:wrap;">
                            <button type="button" class="pf-btn pf-btn-ghost is-sm" id="copyRecoveryCodesBtn">Copy All</button>
                            <button type="button" class="pf-btn pf-btn-ghost is-sm" id="downloadRecoveryCodesBtn">Download .txt</button>
                            <button type="button" class="pf-btn pf-btn-ghost is-sm" id="printRecoveryCodesBtn">Print</button>
                        </div>
                    </div>
                </div>

                <div class="pf-card is-tight">
                    <h3 class="pf-card-title" style="margin-bottom:8px;">How Backup Codes Work</h3>
                    <div class="pf-stack" style="gap:8px;font-size:0.75rem;color:var(--pf-text-secondary);">
                        <p style="margin:0;">Each recovery code works once. Keep a printed or offline copy stored safely outside your phone.</p>
                        <p style="margin:0;">Generating new codes immediately invalidates all unused codes from any previous batch.</p>
                    </div>
                </div>
            </div>
        </section>

    </div>
</div>

@include('partials.profile-device-passkey-capability', ['reloadAfterRegistration' => true])

<script @cspNonce>
(function () {
    'use strict';

    const SECTION_TITLES = {
        profile: 'Profile & Guardian',
        security: 'Password & Email',
        fingerprint: 'Device Sign-in',
        preferences: 'Alert Preferences',
        recovery: 'Recovery Codes',
    };

    function syncMobileHeader(view, tabId) {
        const backBtn = document.getElementById('pfMobileBackBtn');
        const titleEl = document.getElementById('pfTopbarTitle');
        if (backBtn) {
            backBtn.setAttribute('aria-label', view === 'detail' ? 'Back to Settings' : 'Go back');
        }
        if (titleEl && window.matchMedia('(max-width: 767.98px)').matches) {
            titleEl.textContent = view === 'detail' ? (SECTION_TITLES[tabId] || 'Account Settings') : 'Account Settings';
        }
    }

    function switchTab(id) {
        document.querySelectorAll('.pf-settings-panel').forEach(p => {
            const match = p.id === 'tab-' + id;
            p.classList.toggle('active', match);
            p.setAttribute('aria-hidden', String(!match));
        });
        document.querySelectorAll('[data-parent-profile-tab]').forEach(tab => {
            const selected = tab.dataset.parentProfileTab === id;
            tab.classList.toggle('active', selected);
            tab.setAttribute('aria-selected', String(selected));
            tab.tabIndex = selected ? 0 : -1;
        });
        if (id === 'fingerprint' && typeof loadDevices === 'function') {
            loadDevices();
        }
    }

    function openMobileSettingsSection(id) {
        switchTab(id);
        const shell = document.getElementById('pfSettingsShell');
        if (shell) shell.dataset.mobileView = 'detail';
        syncMobileHeader('detail', id);
        document.getElementById('mainContent')?.scrollTo({ top: 0, behavior: 'smooth' });
        window.scrollTo({ top: 0, behavior: 'smooth' });
    }

    function closeMobileSettingsSection() {
        const shell = document.getElementById('pfSettingsShell');
        if (shell) shell.dataset.mobileView = 'hub';
        syncMobileHeader('hub', '');
        document.getElementById('mainContent')?.scrollTo({ top: 0, behavior: 'smooth' });
        window.scrollTo({ top: 0, behavior: 'smooth' });
    }

    window.switchTab = switchTab;
    window.openMobileSettingsSection = openMobileSettingsSection;
    window.closeMobileSettingsSection = closeMobileSettingsSection;

    function wireOtpInputs(selector) {
        const digits = document.querySelectorAll(selector);
        digits.forEach((input, idx) => {
            input.addEventListener('input', (e) => {
                e.target.value = e.target.value.replace(/\D/g, '').slice(0, 1);
                if (e.target.value && idx < digits.length - 1) digits[idx + 1].focus();
            });
            input.addEventListener('keydown', (e) => {
                if (e.key === 'Backspace' && !e.target.value && idx > 0) digits[idx - 1].focus();
            });
            input.addEventListener('paste', (e) => {
                const paste = (e.clipboardData || window.clipboardData).getData('text').replace(/\D/g, '').slice(0, 6);
                paste.split('').forEach((ch, i) => { if (digits[i]) digits[i].value = ch; });
                e.preventDefault();
            });
        });
        return digits;
    }

    const sDigits = wireOtpInputs('.otp-digit-s');
    const eDigits = wireOtpInputs('.email-otp-digit');

    const SEND_PW_LABEL = 'Send OTP to Change Password';
    const SEND_EMAIL_LABEL = 'Send OTP to Current Email';

    function resetSendOtpBtn() {
        const btn = document.getElementById('sendOtpBtn');
        if (btn) {
            btn.disabled = false;
            btn.textContent = SEND_PW_LABEL;
        }
    }

    function resetSendEmailOtpBtn() {
        const btn = document.getElementById('sendEmailOtpBtn');
        if (btn) {
            btn.disabled = false;
            btn.textContent = SEND_EMAIL_LABEL;
        }
    }

    function requestOtp() {
        const btn = document.getElementById('sendOtpBtn');
        if (!btn || btn.disabled) return;
        btn.disabled = true;
        btn.textContent = 'Sending...';
        fetch('{{ route("otp.change.send") }}', {
            method: 'POST',
            headers: { 'X-CSRF-TOKEN': '{{ csrf_token() }}', 'Content-Type': 'application/json', 'Accept': 'application/json' }
        }).then(r => r.json()).then(data => {
            resetSendOtpBtn();
            if (data.success) {
                document.getElementById('otpStep1').style.display = 'none';
                document.getElementById('otpStep2').style.display = 'block';
                if (data.dev_otp && sDigits.length) {
                    const str = String(data.dev_otp).trim();
                    sDigits.forEach((d, i) => { if (str[i]) d.value = str[i]; });
                    document.getElementById('settingsOtpHidden').value = str;
                }
                sDigits[0]?.focus();
            } else {
                window.showToast?.(data.message || 'Failed to send OTP.', 'error');
            }
        }).catch(() => {
            resetSendOtpBtn();
            window.showToast?.('Network error. Please try again.', 'error');
        });
    }

    function cancelOtp() {
        resetSendOtpBtn();
        document.getElementById('otpStep1').style.display = 'block';
        document.getElementById('otpStep2').style.display = 'none';
        sDigits.forEach(d => { d.value = ''; });
    }

    function requestEmailOtp() {
        const btn = document.getElementById('sendEmailOtpBtn');
        if (!btn || btn.disabled) return;
        btn.disabled = true;
        btn.textContent = 'Sending...';
        fetch('{{ route("otp.email.send") }}', {
            method: 'POST',
            headers: { 'X-CSRF-TOKEN': '{{ csrf_token() }}', 'Content-Type': 'application/json', 'Accept': 'application/json' }
        }).then(r => r.json()).then(data => {
            resetSendEmailOtpBtn();
            if (data.success) {
                document.getElementById('emailStep1').style.display = 'none';
                document.getElementById('emailStep2').style.display = 'block';
                if (data.dev_otp && eDigits.length) {
                    const str = String(data.dev_otp).trim();
                    eDigits.forEach((d, i) => { if (str[i]) d.value = str[i]; });
                    document.getElementById('emailOtpHidden').value = str;
                }
                eDigits[0]?.focus();
            } else {
                window.showToast?.(data.message || 'Failed to send OTP.', 'error');
            }
        }).catch(() => {
            resetSendEmailOtpBtn();
            window.showToast?.('Network error. Please try again.', 'error');
        });
    }

    function cancelEmailOtp() {
        resetSendEmailOtpBtn();
        document.getElementById('emailStep1').style.display = 'block';
        document.getElementById('emailStep2').style.display = 'none';
        eDigits.forEach(d => { d.value = ''; });
    }

    let generatedRecoveryCodes = [];

    async function generateRecoveryCodes() {
        const confirmed = typeof window.pfConfirmAction === 'function'
            ? await window.pfConfirmAction({
                title: 'Generate New Recovery Codes',
                message: 'Generating fresh recovery codes will immediately invalidate all previously generated codes. Continue?',
                confirmLabel: 'Generate Codes',
                danger: true,
            })
            : window.confirm('Are you sure? Generating new recovery codes will invalidate all old codes.');
        if (!confirmed) return;
        const authorization = await window.requestBiometricAuthorization('create new recovery codes', 'recovery.generate');
        if (!authorization) return;

        const btn = document.getElementById('generateCodesBtn');
        const orig = btn.textContent;
        btn.disabled = true;
        btn.textContent = 'Generating...';

        fetch('{{ route("recovery.generate") }}', {
            method: 'POST',
            headers: {
                'X-Biometric-Authorization': authorization,
                'X-CSRF-TOKEN': '{{ csrf_token() }}',
                'Content-Type': 'application/json',
                'Accept': 'application/json'
            }
        }).then(r => r.json()).then(data => {
            btn.disabled = false;
            btn.textContent = orig;
            if (data.success && Array.isArray(data.codes)) {
                window.invalidateBiometricAuthorization('recovery.generate', authorization);
                generatedRecoveryCodes = data.codes;
                const container = document.getElementById('codesContainer');
                container.replaceChildren();
                data.codes.forEach((code, idx) => {
                    const el = document.createElement('div');
                    el.className = 'pf-recovery-code';
                    const num = document.createElement('span');
                    num.className = 'pf-recovery-idx';
                    num.textContent = String(idx + 1).padStart(2, '0');
                    const val = document.createElement('span');
                    val.textContent = code;
                    el.append(num, val);
                    container.appendChild(el);
                });
                const countText = document.getElementById('pfVaultCountText');
                const pill = document.getElementById('pfVaultStatusPill');
                const lastGen = document.getElementById('pfVaultLastGen');
                if (countText) countText.textContent = data.codes.length + ' unused backup codes remaining';
                if (pill) {
                    pill.textContent = 'Protected';
                    pill.className = 'pf-pill pf-pill-emerald';
                }
                if (lastGen) lastGen.textContent = 'Generated just now · Previous codes have been invalidated.';
                btn.textContent = 'Regenerate Codes';
                document.getElementById('recoveryCodesList').style.display = 'flex';
                window.showToast?.('Fresh recovery codes generated. Save them now.', 'success');
            } else {
                window.showToast?.(data.message || 'Failed to generate recovery codes.', 'error');
            }
        }).catch(() => {
            btn.disabled = false;
            btn.textContent = orig;
            window.showToast?.('Network error. Please try again.', 'error');
        });
    }

    document.addEventListener('DOMContentLoaded', () => {
        // Sidebar tab switching
        document.querySelectorAll('[data-parent-profile-tab]').forEach(tab => {
            tab.addEventListener('click', () => switchTab(tab.dataset.parentProfileTab));
        });

        // Mobile hub drill-down
        document.querySelectorAll('[data-open-settings-section]').forEach(btn => {
            btn.addEventListener('click', () => openMobileSettingsSection(btn.dataset.openSettingsSection));
        });
        document.getElementById('pfMobileSettingsBackBtn')?.addEventListener('click', closeMobileSettingsSection);

        // Unified mobile topbar back button: returns from detail panel to Settings Hub first
        const topBackBtn = document.getElementById('pfMobileBackBtn');
        if (topBackBtn) {
            topBackBtn.addEventListener('click', (e) => {
                const shell = document.getElementById('pfSettingsShell');
                if (shell && shell.dataset.mobileView === 'detail' && window.matchMedia('(max-width: 767.98px)').matches) {
                    e.preventDefault();
                    closeMobileSettingsSection();
                }
            });
        }

        // Password visibility toggles (isolated from external password-toggle.js)
        document.querySelectorAll('[data-pf-toggle-pw]').forEach(btn => {
            btn.addEventListener('click', () => {
                const input = document.getElementById(btn.getAttribute('data-pf-toggle-pw'));
                if (!input) return;
                const show = input.type === 'password';
                input.type = show ? 'text' : 'password';
                btn.setAttribute('aria-pressed', show ? 'true' : 'false');
                btn.setAttribute('aria-label', show ? 'Hide password' : 'Show password');
                const ic = btn.querySelector('i');
                if (ic) {
                    ic.classList.toggle('bi-eye', show);
                    ic.classList.toggle('bi-eye-slash', !show);
                }
            });
        });

        // Email & Password OTP controls
        document.getElementById('sendEmailOtpBtn')?.addEventListener('click', requestEmailOtp);
        document.getElementById('cancelEmailOtpBtn')?.addEventListener('click', cancelEmailOtp);
        document.getElementById('sendOtpBtn')?.addEventListener('click', requestOtp);
        document.getElementById('cancelOtpBtn')?.addEventListener('click', cancelOtp);
        document.getElementById('registerFpBtn')?.addEventListener('click', () => {
            if (typeof registerDevicePasskey === 'function') registerDevicePasskey();
        });
        document.getElementById('generateCodesBtn')?.addEventListener('click', generateRecoveryCodes);

        // Validate OTP + native constraints on submit (supports Enter key properly)
        const emailForm = document.getElementById('emailChangeForm');
        emailForm?.addEventListener('submit', (e) => {
            const otp = Array.from(eDigits).map(d => d.value.trim()).join('');
            document.getElementById('emailOtpHidden').value = otp;
            if (otp.length !== 6) {
                e.preventDefault();
                window.showToast?.('Please enter the complete 6-digit OTP code.', 'warning');
                const firstEmpty = Array.from(eDigits).find(d => !d.value.trim()) || eDigits[0];
                firstEmpty?.focus();
                return;
            }
            const btn = document.getElementById('submitEmailOtpBtn');
            if (btn) {
                btn.disabled = true;
                btn.textContent = 'Processing...';
            }
        });

        const pwForm = document.getElementById('passwordChangeForm');
        pwForm?.addEventListener('submit', (e) => {
            const otp = Array.from(sDigits).map(d => d.value.trim()).join('');
            document.getElementById('settingsOtpHidden').value = otp;
            if (otp.length !== 6) {
                e.preventDefault();
                window.showToast?.('Please enter the complete 6-digit OTP code.', 'warning');
                const firstEmpty = Array.from(sDigits).find(d => !d.value.trim()) || sDigits[0];
                firstEmpty?.focus();
                return;
            }
            const p1 = document.getElementById('spw1');
            const p2 = document.getElementById('spw2');
            if (p1 && p2 && p1.value !== p2.value) {
                e.preventDefault();
                window.showToast?.('Password confirmation does not match.', 'error');
                p2.focus();
                return;
            }
            const btn = document.getElementById('submitOtpBtn');
            if (btn) {
                btn.disabled = true;
                btn.textContent = 'Processing...';
            }
        });

        // Live password strength & requirements feedback
        const spw1 = document.getElementById('spw1');
        const spw2 = document.getElementById('spw2');
        const updatePwStrength = () => {
            if (!spw1) return;
            const val = spw1.value || '';
            const conf = spw2?.value || '';
            const checks = {
                len: val.length >= 12,
                case: /[a-z]/.test(val) && /[A-Z]/.test(val),
                num: /\d/.test(val),
                sym: /[^A-Za-z0-9]/.test(val),
                match: val.length > 0 && val === conf,
            };
            Object.entries(checks).forEach(([k, met]) => {
                document.querySelector('[data-pw-check="' + k + '"]')?.classList.toggle('is-met', met);
            });
            const score = ['len', 'case', 'num', 'sym'].filter(k => checks[k]).length;
            const fill = document.getElementById('pfPwStrengthFill');
            const label = document.getElementById('pfPwStrengthLabel');
            if (fill && label) {
                if (!val.length) {
                    fill.style.width = '0%';
                    label.textContent = 'Not entered';
                } else if (score <= 1) {
                    fill.style.width = '25%';
                    fill.style.backgroundColor = 'var(--pf-danger)';
                    label.textContent = 'Weak';
                } else if (score === 2) {
                    fill.style.width = '50%';
                    fill.style.backgroundColor = 'var(--pf-amber)';
                    label.textContent = 'Fair';
                } else if (score === 3) {
                    fill.style.width = '75%';
                    fill.style.backgroundColor = 'var(--pf-sky)';
                    label.textContent = 'Good';
                } else {
                    fill.style.width = '100%';
                    fill.style.backgroundColor = 'var(--pf-emerald)';
                    label.textContent = 'Strong';
                }
            }
        };
        spw1?.addEventListener('input', updatePwStrength);
        spw2?.addEventListener('input', updatePwStrength);

        // Live status pill updates on Alert Preferences toggles
        const syncChannelPill = (inputId, pillId) => {
            const input = document.getElementById(inputId);
            const pill = document.getElementById(pillId);
            if (!input || !pill) return;
            input.addEventListener('change', () => {
                pill.textContent = input.checked ? 'Active' : 'Paused';
                pill.className = 'pf-pill ' + (input.checked ? 'pf-pill-emerald' : 'pf-pill-amber');
            });
        };
        syncChannelPill('pfEmailPrefToggle', 'pfEmailChannelPill');
        syncChannelPill('pfPushPrefToggle', 'pfPushChannelPill');

        document.getElementById('copyRecoveryCodesBtn')?.addEventListener('click', (e) => {
            if (!generatedRecoveryCodes.length) return;
            const btn = e.currentTarget;
            navigator.clipboard?.writeText(generatedRecoveryCodes.join('\n'))
                .then(() => {
                    const prev = btn.textContent;
                    btn.textContent = 'Copied!';
                    setTimeout(() => { btn.textContent = prev; }, 1800);
                    window.showToast?.('Recovery codes copied', 'success');
                })
                .catch(() => window.showToast?.('Copy failed', 'error'));
        });

        document.getElementById('printRecoveryCodesBtn')?.addEventListener('click', () => {
            if (!generatedRecoveryCodes.length) return;
            const w = window.open('', '_blank', 'width=560,height=640');
            if (!w) {
                window.showToast?.('Allow pop-ups to print your recovery codes.', 'warning');
                return;
            }
            const items = generatedRecoveryCodes.map((c, i) => '<li style="padding:6px 0;font-family:monospace;font-size:0.9375rem;">' + String(i + 1).padStart(2, '0') + '. ' + c + '</li>').join('');
            w.document.write('<!doctype html><html><head><title>Recovery Codes</title></head><body style="font-family:sans-serif;padding:28px;color:#180C10;">'
                + '<h2 style="margin:0 0 6px;color:#4E1C28;">Osmeña Colleges Mobo — Guardian Recovery Codes</h2>'
                + '<p style="margin:0 0 18px;font-size:0.8125rem;color:#555;">Account: {{ e($user->email) }} · Each code works once.</p>'
                + '<ul style="list-style:none;padding:0;columns:2;">' + items + '</ul>'
                + '</body></html>');
            w.document.close();
            w.focus();
            w.print();
        });

        document.getElementById('downloadRecoveryCodesBtn')?.addEventListener('click', () => {
            if (!generatedRecoveryCodes.length) return;
            const blob = new Blob([
                'Osmeña Colleges Mobo — Guardian Recovery Codes\nAccount: {{ $user->email }}\n\n' + generatedRecoveryCodes.join('\n')
            ], { type: 'text/plain;charset=utf-8;' });
            const url = URL.createObjectURL(blob);
            const a = document.createElement('a');
            a.href = url;
            a.download = 'osmena_guardian_recovery_codes.txt';
            document.body.appendChild(a);
            a.click();
            a.remove();
            setTimeout(() => URL.revokeObjectURL(url), 1000);
            window.showToast?.('Downloaded recovery codes', 'success');
        });

        const rawHash = window.location.hash.replace('#tab-', '').replace('#', '');
        if (rawHash && document.getElementById('tab-' + rawHash)) {
            switchTab(rawHash);
            const shell = document.getElementById('pfSettingsShell');
            if (shell) shell.dataset.mobileView = 'detail';
            syncMobileHeader('detail', rawHash);
        } else if (document.getElementById('pfSettingsShell')?.dataset.mobileView === 'detail') {
            syncMobileHeader('detail', '{{ $initialTab }}');
        }
    });
})();
</script>
@endsection
