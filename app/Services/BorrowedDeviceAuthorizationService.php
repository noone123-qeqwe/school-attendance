<?php

namespace App\Services;

use App\Models\Otp;
use App\Models\RecoveryCode;
use App\Models\User;
use App\Rules\ValidPhoneNumber;
use App\Services\Email\EmailDeliveryService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

class BorrowedDeviceAuthorizationService
{
    public const SESSION_KEY = 'device_authorization';
    public const COMPLETED_SESSION_KEY = 'device_auth_completed';
    public const PURPOSE_SMS = 'device_auth_sms';
    public const PURPOSE_EMAIL = 'device_auth_email';
    public const PURPOSE_RECOVERY = 'device_auth_recovery';

    public function requiresAuthorization(User $user): bool
    {
        if (!config('device_usage.require_borrowed_device_mfa', true)) {
            return false;
        }

        if (!$user->isStudent() || !$user->isActive()
            || $user->student_registration_pending
            || $user->must_change_password) {
            return false;
        }

        return app(ProfileFacePhotoService::class)->hasCameraEnrollment($user);
    }

    /**
     * Begin pre-authentication borrowed-device authorization without logging the student in.
     */
    public function begin(Request $request, User $user, string $targetUrl, bool $starterPassword = false): array
    {
        // Clear any pre-existing authentication or personal-device cookie before starting guest authorization.
        app(DeviceUsageService::class)->forgetRememberedLogin($request);
        Auth::guard('web')->logoutCurrentDevice();
        $request->session()->forget([
            'webauthn',
            'device_usage',
            self::COMPLETED_SESSION_KEY,
        ]);
        $request->session()->regenerate();

        $ttlMinutes = max(5, (int) config('device_usage.authorization_ttl_minutes', 15));
        $state = [
            'id' => bin2hex(random_bytes(16)),
            'user_id' => (int) $user->getKey(),
            'face_verified' => false,
            'face_verified_at' => null,
            'created_at' => now()->timestamp,
            'expires_at' => now()->addMinutes($ttlMinutes)->timestamp,
            'target_url' => $targetUrl,
            'starter_password' => $starterPassword,
        ];
        $request->session()->put(self::SESSION_KEY, $state);

        app(DeviceSecurityAuditService::class)->record(
            $user,
            'device_auth_required',
            'info',
            'Unrecognized device detected during sign-in. Multi-factor authorization required.',
            'temporary',
            null,
            $request
        );

        return $state;
    }

    public function pending(Request $request): ?array
    {
        $state = $request->session()->get(self::SESSION_KEY);
        if (!is_array($state) || !isset($state['user_id'], $state['expires_at'], $state['id'])) {
            return null;
        }

        if (now()->timestamp >= (int) $state['expires_at']) {
            $this->cancel($request);
            return null;
        }

        return $state;
    }

    public function pendingUser(Request $request): ?User
    {
        $state = $this->pending($request);
        if (!$state) {
            return null;
        }

        $user = User::find((int) $state['user_id']);
        if (!$user || !$user->isActive() || !$user->isStudent()) {
            $this->cancel($request);
            return null;
        }

        return $user;
    }

    public function isFaceVerified(Request $request): bool
    {
        $state = $this->pending($request);
        return $state !== null && ($state['face_verified'] ?? false) === true;
    }

    public function markFaceVerified(Request $request, User $user): array
    {
        $state = $this->pending($request);
        if (!$state || (int) $state['user_id'] !== (int) $user->getKey()) {
            throw new \RuntimeException('No active authorization session for this user.');
        }

        $state['face_verified'] = true;
        $state['face_verified_at'] = now()->timestamp;
        $request->session()->put(self::SESSION_KEY, $state);

        app(DeviceSecurityAuditService::class)->record(
            $user,
            'device_auth_face_verified',
            'success',
            'Live face verification succeeded for temporary device authorization.',
            'face',
            null,
            $request
        );

        return $this->methodSummary($user);
    }

    /** A confirmed twin always needs the code, because a borrowed phone cannot show which twin it is. */
    public function requiresCodeAfterFace(User $user): bool
    {
        return (bool) config('device_usage.require_code_after_face', false)
            || app(FaceTwinService::class)->twinIds((int) $user->id) !== [];
    }

    /**
     * Sign the student in after the live face check alone. Returns the page they were going to.
     */
    public function completeWithFace(Request $request, User $user): string
    {
        $this->completeAuthorization($request, $user, 'face');

        return (string) $request->session()->get(self::COMPLETED_SESSION_KEY.'.target_url', route('home'));
    }

    public function cancel(Request $request): void
    {
        $request->session()->forget([self::SESSION_KEY, 'webauthn']);
    }

    public function methodSummary(User $user): array
    {
        $normalizedPhone = ValidPhoneNumber::normalize((string) ($user->phone ?? ''));
        $email = trim((string) ($user->email ?? ''));
        $hasValidEmail = $email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) !== false;
        $unusedRecovery = RecoveryCode::where('user_id', $user->getKey())->where('used', false)->count();
        $otpExpireMinutes = max(1, (int) config('device_usage.otp_expire_minutes', 5));
        $cooldownSeconds = max(10, (int) config('device_usage.otp_cooldown_seconds', 30));

        return [
            'otp_expire_minutes' => $otpExpireMinutes,
            'otp_cooldown_seconds' => $cooldownSeconds,
            'sms' => [
                'has_contact' => $normalizedPhone !== null,
                'service_ready' => app(SemaphoreService::class)->isConfigured(),
                'available' => $normalizedPhone !== null && app(SemaphoreService::class)->isConfigured(),
                'masked' => $normalizedPhone !== null ? self::maskPhone($normalizedPhone) : null,
                'cooldown_remaining' => Otp::getCooldownRemaining((int) $user->getKey(), self::PURPOSE_SMS, $cooldownSeconds),
            ],
            'email' => [
                'has_contact' => $hasValidEmail,
                'service_ready' => app(EmailDeliveryService::class)->isOutboundDeliveryConfigured(),
                'available' => $hasValidEmail && app(EmailDeliveryService::class)->isOutboundDeliveryConfigured(),
                'masked' => $hasValidEmail ? self::maskEmail($email) : null,
                'cooldown_remaining' => Otp::getCooldownRemaining((int) $user->getKey(), self::PURPOSE_EMAIL, $cooldownSeconds),
            ],
            'recovery_code' => [
                'available' => $unusedRecovery > 0,
                'remaining_count' => $unusedRecovery,
            ],
        ];
    }

    /**
     * Send an OTP strictly to the pending account owner's registered phone or email.
     *
     * @return array{ok: bool, status: int, code: string, message: string, data?: array<string, mixed>}
     */
    public function sendOtp(Request $request, User $user, string $channel): array
    {
        if (!$this->isFaceVerified($request)) {
            return [
                'ok' => false,
                'status' => 403,
                'code' => 'FACE_VERIFICATION_REQUIRED',
                'message' => 'Complete live face verification before requesting an additional verification code.',
            ];
        }

        if (!in_array($channel, ['sms', 'email'], true)) {
            return [
                'ok' => false,
                'status' => 422,
                'code' => 'INVALID_CHANNEL',
                'message' => 'Choose a valid verification method.',
            ];
        }

        $purpose = $channel === 'sms' ? self::PURPOSE_SMS : self::PURPOSE_EMAIL;
        $userId = (int) $user->getKey();
        $cooldownSeconds = max(10, (int) config('device_usage.otp_cooldown_seconds', 30));
        $expireMinutes = max(1, (int) config('device_usage.otp_expire_minutes', 5));

        if (Otp::hasExceededVerifyAttempts($userId, $purpose)) {
            return [
                'ok' => false,
                'status' => 429,
                'code' => 'TOO_MANY_ATTEMPTS',
                'message' => 'Too many verification attempts. Wait a few minutes or choose another verification method.',
            ];
        }

        $cooldownRemaining = Otp::getCooldownRemaining($userId, $purpose, $cooldownSeconds);
        if ($cooldownRemaining > 0) {
            return [
                'ok' => false,
                'status' => 429,
                'code' => 'OTP_COOLDOWN',
                'message' => "Please wait {$cooldownRemaining} seconds before requesting another verification code.",
                'data' => ['cooldown_remaining' => $cooldownRemaining],
            ];
        }

        if ($channel === 'sms') {
            $normalizedPhone = ValidPhoneNumber::normalize((string) ($user->phone ?? ''));
            if ($normalizedPhone === null) {
                return [
                    'ok' => false,
                    'status' => 422,
                    'code' => 'NO_REGISTERED_PHONE',
                    'message' => 'No registered mobile number is saved on your account. Please choose Email Verification or Recovery Code.',
                ];
            }

            $sms = app(SemaphoreService::class);
            if (!$sms->isConfigured()) {
                return [
                    'ok' => false,
                    'status' => 503,
                    'code' => 'SMS_SERVICE_UNAVAILABLE',
                    'message' => 'Verification service unavailable. SMS delivery is not configured on this server. Please choose Email Verification or Recovery Code.',
                ];
            }

            $otp = Otp::generateWithExpiry($userId, $purpose, $expireMinutes, null, $cooldownSeconds);
            $plainCode = (string) $otp->plainCode();
            $smsText = "Smart Classroom Attendance System: Your device authorization code is {$plainCode}. Expires in {$expireMinutes} minutes. Never share this code.";

            $delivered = $sms->send($normalizedPhone, $smsText);
            if (!$delivered) {
                $otp->forceFill(['used' => true])->save();
                app(DeviceSecurityAuditService::class)->record(
                    $user,
                    'device_auth_otp_failed',
                    'failed',
                    'SMS verification code delivery failed.',
                    'sms',
                    null,
                    $request
                );

                return [
                    'ok' => false,
                    'status' => 503,
                    'code' => 'SMS_DELIVERY_FAILED',
                    'message' => 'Verification service unavailable. Could not deliver SMS code. Please try again or choose another method.',
                ];
            }

            $masked = self::maskPhone($normalizedPhone);
            app(DeviceSecurityAuditService::class)->record(
                $user,
                'device_auth_otp_sent',
                'info',
                "SMS verification code sent to {$masked}.",
                'sms',
                null,
                $request
            );

            return [
                'ok' => true,
                'status' => 200,
                'code' => 'SMS_OTP_SENT',
                'message' => 'SMS OTP sent successfully.',
                'data' => [
                    'channel' => 'sms',
                    'masked_destination' => $masked,
                    'expires_in' => $expireMinutes * 60,
                    'cooldown_seconds' => $cooldownSeconds,
                ],
            ];
        }

        // Email OTP
        $email = trim((string) ($user->email ?? ''));
        if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return [
                'ok' => false,
                'status' => 422,
                'code' => 'NO_REGISTERED_EMAIL',
                'message' => 'No registered email address is saved on your account. Please choose SMS Verification or Recovery Code.',
            ];
        }

        $mail = app(EmailDeliveryService::class);
        if (!$mail->isOutboundDeliveryConfigured()) {
            return [
                'ok' => false,
                'status' => 503,
                'code' => 'EMAIL_SERVICE_UNAVAILABLE',
                'message' => 'Verification service unavailable. Outbound email delivery is not configured on this server. Please choose SMS Verification or Recovery Code.',
            ];
        }

        $otp = Otp::generateWithExpiry($userId, $purpose, $expireMinutes, $email, $cooldownSeconds);
        $plainCode = (string) $otp->plainCode();
        $delivery = $mail->sendOtp($email, $plainCode, $purpose, (string) $user->name, null, $expireMinutes);

        if (!$delivery->success) {
            $otp->forceFill(['used' => true])->save();
            app(DeviceSecurityAuditService::class)->record(
                $user,
                'device_auth_otp_failed',
                'failed',
                'Email verification code delivery failed.',
                'email',
                null,
                $request
            );

            return [
                'ok' => false,
                'status' => 503,
                'code' => 'EMAIL_DELIVERY_FAILED',
                'message' => 'Verification service unavailable. Could not deliver email code. Please try again or choose another method.',
            ];
        }

        $masked = self::maskEmail($email);
        app(DeviceSecurityAuditService::class)->record(
            $user,
            'device_auth_otp_sent',
            'info',
            "Email verification code sent to {$masked}.",
            'email',
            null,
            $request
        );

        return [
            'ok' => true,
            'status' => 200,
            'code' => 'EMAIL_OTP_SENT',
            'message' => 'Email OTP sent successfully.',
            'data' => [
                'channel' => 'email',
                'masked_destination' => $masked,
                'expires_in' => $expireMinutes * 60,
                'cooldown_seconds' => $cooldownSeconds,
            ],
        ];
    }

    /**
     * Validate a single-use 6-digit SMS or Email OTP and grant temporary session on success.
     *
     * @return array{ok: bool, status: int, code: string, message: string, data?: array<string, mixed>}
     */
    public function verifyOtp(Request $request, User $user, string $channel, string $rawCode): array
    {
        if (!$this->isFaceVerified($request)) {
            return [
                'ok' => false,
                'status' => 403,
                'code' => 'FACE_VERIFICATION_REQUIRED',
                'message' => 'Complete live face verification first.',
            ];
        }

        if (!in_array($channel, ['sms', 'email'], true)) {
            return [
                'ok' => false,
                'status' => 422,
                'code' => 'INVALID_CHANNEL',
                'message' => 'Invalid verification method.',
            ];
        }

        $purpose = $channel === 'sms' ? self::PURPOSE_SMS : self::PURPOSE_EMAIL;
        $userId = (int) $user->getKey();
        $code = trim($rawCode);

        if (Otp::hasExceededVerifyAttempts($userId, $purpose)) {
            Otp::invalidatePrevious($userId, $purpose);
            return [
                'ok' => false,
                'status' => 429,
                'code' => 'TOO_MANY_ATTEMPTS',
                'message' => 'Too many verification attempts. Request a new code later or choose another verification method.',
            ];
        }

        if (!preg_match('/^\d{6}$/', $code)) {
            $attempts = Otp::recordFailedVerify($userId, $purpose);
            if ($attempts >= Otp::MAX_VERIFY_ATTEMPTS) {
                Otp::invalidatePrevious($userId, $purpose);
                return [
                    'ok' => false,
                    'status' => 429,
                    'code' => 'TOO_MANY_ATTEMPTS',
                    'message' => 'Too many verification attempts. Request a new code later or choose another verification method.',
                ];
            }

            return [
                'ok' => false,
                'status' => 422,
                'code' => 'OTP_INVALID',
                'message' => 'Invalid OTP.',
            ];
        }

        $outcome = DB::transaction(function () use ($userId, $purpose, $code): string {
            $candidates = Otp::where('user_id', $userId)
                ->where('purpose', $purpose)
                ->where('used', false)
                ->latest('id')
                ->lockForUpdate()
                ->get();

            $matchedExpired = false;
            foreach ($candidates as $candidate) {
                if (!$candidate->matchesCode($code)) {
                    continue;
                }
                if ($candidate->expires_at->isFuture()) {
                    $candidate->forceFill(['used' => true])->save();
                    return 'valid';
                }
                $candidate->forceFill(['used' => true])->save();
                $matchedExpired = true;
            }

            return $matchedExpired ? 'expired' : 'invalid';
        });

        if ($outcome !== 'valid') {
            $attempts = Otp::recordFailedVerify($userId, $purpose);
            app(DeviceSecurityAuditService::class)->record(
                $user,
                'device_auth_otp_failed',
                'failed',
                $outcome === 'expired'
                    ? 'Expired OTP submitted during borrowed-device authorization.'
                    : 'Invalid OTP submitted during borrowed-device authorization.',
                $channel,
                null,
                $request
            );

            if ($attempts >= Otp::MAX_VERIFY_ATTEMPTS) {
                Otp::invalidatePrevious($userId, $purpose);
                return [
                    'ok' => false,
                    'status' => 429,
                    'code' => 'TOO_MANY_ATTEMPTS',
                    'message' => 'Too many verification attempts. Please request a new code or choose another method.',
                ];
            }

            return [
                'ok' => false,
                'status' => 422,
                'code' => $outcome === 'expired' ? 'OTP_EXPIRED' : 'OTP_INVALID',
                'message' => $outcome === 'expired' ? 'Expired OTP.' : 'Invalid OTP.',
            ];
        }

        Otp::clearFailedVerify($userId, $purpose);
        $redirect = $this->completeAuthorization($request, $user, $channel);

        return [
            'ok' => true,
            'status' => 200,
            'code' => 'AUTHORIZATION_SUCCESSFUL',
            'message' => 'Authorization successful. Temporary session activated.',
            'data' => [
                'redirect' => $redirect,
                'method' => $channel,
            ],
        ];
    }

    /**
     * Validate a single-use recovery code belonging strictly to the pending account owner.
     *
     * @return array{ok: bool, status: int, code: string, message: string, data?: array<string, mixed>}
     */
    public function verifyRecoveryCode(Request $request, User $user, string $rawCode): array
    {
        if (!$this->isFaceVerified($request)) {
            return [
                'ok' => false,
                'status' => 403,
                'code' => 'FACE_VERIFICATION_REQUIRED',
                'message' => 'Complete live face verification first.',
            ];
        }

        $userId = (int) $user->getKey();
        if (Otp::hasExceededVerifyAttempts($userId, self::PURPOSE_RECOVERY)) {
            return [
                'ok' => false,
                'status' => 429,
                'code' => 'TOO_MANY_ATTEMPTS',
                'message' => 'Too many verification attempts. Wait a few minutes or choose SMS or Email verification.',
            ];
        }

        $clean = strtoupper(trim($rawCode));
        $compact = preg_replace('/[^A-Z0-9]/', '', $clean) ?? '';
        $variants = array_values(array_unique(array_filter([
            $clean,
            strlen($compact) === 8 ? substr($compact, 0, 4) . '-' . substr($compact, 4, 4) : null,
        ])));

        if ($variants === []) {
            Otp::recordFailedVerify($userId, self::PURPOSE_RECOVERY);
            return [
                'ok' => false,
                'status' => 422,
                'code' => 'RECOVERY_CODE_INVALID',
                'message' => 'Recovery code invalid.',
            ];
        }

        $outcome = DB::transaction(function () use ($userId, $variants): string {
            $codes = RecoveryCode::where('user_id', $userId)
                ->lockForUpdate()
                ->get();

            foreach ($codes as $rc) {
                if ($rc->used) {
                    continue;
                }
                foreach ($variants as $candidate) {
                    if (Hash::check($candidate, $rc->code)) {
                        $rc->forceFill([
                            'used' => true,
                            'used_at' => now(),
                        ])->save();
                        return 'valid';
                    }
                }
            }

            foreach ($codes as $rc) {
                if (!$rc->used) {
                    continue;
                }
                foreach ($variants as $candidate) {
                    if (Hash::check($candidate, $rc->code)) {
                        return 'used';
                    }
                }
            }

            return 'invalid';
        });

        if ($outcome !== 'valid') {
            $attempts = Otp::recordFailedVerify($userId, self::PURPOSE_RECOVERY);
            app(DeviceSecurityAuditService::class)->record(
                $user,
                'device_auth_recovery_failed',
                'failed',
                $outcome === 'used'
                    ? 'Previously used recovery code rejected during borrowed-device authorization.'
                    : 'Invalid recovery code rejected during borrowed-device authorization.',
                'recovery_code',
                null,
                $request
            );

            if ($attempts >= Otp::MAX_VERIFY_ATTEMPTS) {
                return [
                    'ok' => false,
                    'status' => 429,
                    'code' => 'TOO_MANY_ATTEMPTS',
                    'message' => 'Too many verification attempts. Please wait a few minutes or choose another verification method.',
                ];
            }

            return [
                'ok' => false,
                'status' => 422,
                'code' => $outcome === 'used' ? 'RECOVERY_CODE_USED' : 'RECOVERY_CODE_INVALID',
                'message' => $outcome === 'used' ? 'Recovery code already used.' : 'Recovery code invalid.',
            ];
        }

        Otp::clearFailedVerify($userId, self::PURPOSE_RECOVERY);
        $redirect = $this->completeAuthorization($request, $user, 'recovery_code');

        return [
            'ok' => true,
            'status' => 200,
            'code' => 'AUTHORIZATION_SUCCESSFUL',
            'message' => 'Recovery code successfully accepted. Temporary session activated.',
            'data' => [
                'redirect' => $redirect,
                'method' => 'recovery_code',
            ],
        ];
    }

    /**
     * Grant a server-managed temporary session ONLY after both face and second-factor stages pass.
     */
    private function completeAuthorization(Request $request, User $user, string $method): string
    {
        $state = $this->pending($request);
        if (!$state || (int) $state['user_id'] !== (int) $user->getKey() || ($state['face_verified'] ?? false) !== true) {
            throw new \RuntimeException('The live face check must succeed before granting temporary access.');
        }

        $targetUrl = is_string($state['target_url'] ?? null) && $state['target_url'] !== ''
            ? $state['target_url']
            : route('home');
        $starterPassword = (bool) ($state['starter_password'] ?? false);

        // Invalidate any unused borrowed-device OTPs for this account.
        Otp::invalidatePrevious((int) $user->getKey(), self::PURPOSE_SMS);
        Otp::invalidatePrevious((int) $user->getKey(), self::PURPOSE_EMAIL);

        // Authenticate WITHOUT Remember Me and regenerate session to block fixation.
        Auth::guard('web')->login($user, false);
        $request->session()->regenerate();
        $request->session()->forget([self::SESSION_KEY, 'webauthn', 'url.intended']);

        app(DeviceUsageService::class)->startTemporary($request, [
            'authorized_borrowed' => true,
            'verification_method' => $method,
        ]);

        $user->rememberStarterPasswordStatus($starterPassword, $request);
        $request->session()->put('user_role', $user->role);
        $request->session()->put('login_timestamp', now());
        $request->session()->put(self::COMPLETED_SESSION_KEY, [
            'target_url' => $targetUrl,
            'method' => $method,
            'at' => now()->timestamp,
        ]);

        app(AccountLockoutService::class)->clearForUser($user, (string) ($user->email ?: $user->student_number));

        $methodLabel = match ($method) {
            'sms' => 'SMS OTP',
            'email' => 'Email OTP',
            'recovery_code' => 'Recovery Code',
            default => $method,
        };
        app(DeviceSecurityAuditService::class)->record(
            $user,
            'device_auth_granted',
            'success',
            $method === 'face'
                ? 'Temporary access granted on unrecognized device after Live Face Verification.'
                : "Temporary access granted on unrecognized device after Live Face Verification + {$methodLabel}.",
            $method,
            null,
            $request
        );

        return route('device.auth.complete');
    }

    public static function maskPhone(?string $phone): ?string
    {
        $digits = preg_replace('/\D+/', '', (string) $phone) ?? '';
        if (strlen($digits) < 4) {
            return null;
        }

        return '****' . substr($digits, -4);
    }

    public static function maskEmail(?string $email): ?string
    {
        $clean = trim((string) $email);
        if ($clean === '' || !str_contains($clean, '@')) {
            return null;
        }

        [$local, $domain] = explode('@', $clean, 2);
        if ($local === '' || $domain === '') {
            return null;
        }

        return mb_substr($local, 0, 1) . '***@' . $domain;
    }
}
