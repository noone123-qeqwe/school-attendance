<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Otp;
use App\Models\User;
use App\Mail\OtpMail;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Cache;
use App\Services\Email\EmailDeliveryService;
class OtpApiController extends Controller
{
    private const PUBLIC_OTP_PURPOSES = [
        'verification',
        'register',
        'forgot_password',
        'reset',
        'email_verify',
    ];

    /**
     * Send or request an OTP (/api/otp, /api/otp/send).
     */
    public function sendOtp(Request $request)
    {
        $rawId = $request->input('email', $request->input('identifier', $request->input('username', $request->input('phone', ''))));
        $identifier = is_scalar($rawId) ? strtolower(trim((string) $rawId)) : '';
        $rawPurpose = $request->input('purpose', 'verification');
        $purpose = is_scalar($rawPurpose) ? strtolower(trim((string) $rawPurpose)) : 'verification';
        $ip = $request->ip() ?: 'unknown';

        if (!in_array($purpose, self::PUBLIC_OTP_PURPOSES, true)) {
            return response()->json([
                'status' => 'error',
                'success' => false,
                'message' => 'Invalid verification purpose.',
            ], 422)->header('Cache-Control', 'private, no-store');
        }

        // 1. Enforce OTP Cooldown by identifier
        $cooldown = $identifier !== '' ? Otp::getCooldownRemaining($identifier, $purpose) : 0;

        if ($cooldown > 0) {
            return response()->json([
                'status' => 'error',
                'success' => false,
                'error' => 'OTP_RATE_LIMITED',
                'message' => "Please wait {$cooldown} seconds before requesting another code.",
                'cooldown' => $cooldown,
                'retryAfter' => $cooldown,
                'retry_after' => $cooldown,
            ], 429);
        }

        // 2. Validate presence of identifier
        if (empty($identifier)) {
            return response()->json([
                'status' => 'error',
                'success' => false,
                'message' => 'The email or identifier field is required.',
                'errors' => ['email' => ['The email/identifier field is required.']],
            ], 422);
        }

        // 3. Enforce Gmail format validation for registration or email identifiers
        if (($purpose === 'register' || str_contains($identifier, '@')) && !\App\Services\OtpService::isValidGmailFormat($identifier)) {
            return response()->json([
                'status'   => 'error',
                'success'  => false,
                'category' => 'invalid',
                'error'    => 'EMAIL_INVALID',
                'message'  => 'Please enter a valid Gmail address (e.g., username@gmail.com).',
                'errors'   => ['email' => ['Please enter a valid Gmail address (e.g., username@gmail.com).']],
            ], 422);
        }

        // 4. For registration purpose, prevent sending OTP to already-registered email (including soft-deleted rows)
        if ($purpose === 'register' && User::withTrashed()->where('email', $identifier)->exists()) {
            return response()->json([
                'status'   => 'error',
                'success'  => false,
                'category' => 'already_registered',
                'error'    => 'EMAIL_ALREADY_REGISTERED',
                'message'  => 'This Gmail address is already registered. Please sign in or use another email.',
                'errors'   => ['email' => ['This Gmail address is already registered. Please sign in or use another email.']],
            ], 422);
        }

        // 5. Look up active non-deleted user if exists
        $user = User::findByIdentifier($identifier, false);
        if ($user && !$user->isActive()) {
            $user = null;
        }

        // Enforce resolved-user / registered-email cooldown so identifier aliases cannot bypass throttling
        if ($user) {
            $resolvedCooldown = max(
                Otp::getCooldownRemaining($user->id, $purpose),
                !empty($user->email) ? Otp::getCooldownRemaining((string) $user->email, $purpose) : 0
            );
            if ($resolvedCooldown > 0) {
                return response()->json([
                    'status' => 'error',
                    'success' => false,
                    'error' => 'OTP_RATE_LIMITED',
                    'message' => "Please wait {$resolvedCooldown} seconds before requesting another code.",
                    'cooldown' => $resolvedCooldown,
                    'retryAfter' => $resolvedCooldown,
                    'retry_after' => $resolvedCooldown,
                ], 429)->header('Cache-Control', 'private, no-store');
            }
        }

        // 6. For forgot password / reset, only send when an active account exists; avoid disclosing existence
        if (in_array($purpose, ['forgot_password', 'reset'], true) && (!$user || empty($user->email))) {
            Otp::setCooldown($identifier, $purpose);
            Otp::setCooldown($ip, $purpose);
            return response()->json([
                'status'           => 'success',
                'success'          => true,
                'message'          => 'If the account is registered, an OTP has been sent.',
                'cooldown_seconds' => Otp::COOLDOWN_SECONDS,
            ])->header('Cache-Control', 'private, no-store');
        }

        if ($user) {
            try {
                return Cache::lock("api_otp_send:{$user->id}:{$purpose}", 25)->block(5, function () use ($user, $identifier, $purpose) {
                    $lockedCooldown = max(
                        Otp::getCooldownRemaining($user->id, $purpose),
                        !empty($user->email) ? Otp::getCooldownRemaining((string) $user->email, $purpose) : 0,
                        Otp::getCooldownRemaining($identifier, $purpose)
                    );
                    if ($lockedCooldown > 0) {
                        return response()->json([
                            'status' => 'error',
                            'success' => false,
                            'error' => 'OTP_RATE_LIMITED',
                            'message' => "Please wait {$lockedCooldown} seconds before requesting another code.",
                            'cooldown' => $lockedCooldown,
                            'retryAfter' => $lockedCooldown,
                            'retry_after' => $lockedCooldown,
                        ], 429)->header('Cache-Control', 'private, no-store');
                    }

                    Otp::setCooldown($identifier, $purpose);
                    $otp = Otp::generateForEmail($user->email, $purpose, $user->id);

                    try {
                        $delivery = app(EmailDeliveryService::class)->sendOtp($user->email, $otp->code, $purpose, $user->name);
                        if (!$delivery->success) {
                            $otp->forceFill(['used' => true])->save();
                            Log::error("API OTP Mail rejected for [{$user->email}]: " . $delivery->error);
                            if (!in_array($purpose, ['forgot_password', 'reset'], true)) {
                                return response()->json([
                                    'status'   => 'error',
                                    'success'  => false,
                                    'category' => 'unavailable',
                                    'error'    => 'EMAIL_UNAVAILABLE',
                                    'message'  => 'Unable to verify this email address. The verification code could not be delivered. Please check that the mailbox exists and can receive email.',
                                ], 422)->header('Cache-Control', 'private, no-store');
                            }
                        }
                    } catch (\Exception $e) {
                        $otp->forceFill(['used' => true])->save();
                        Log::error("API OTP Mail failed: " . $e->getMessage());
                        if (!in_array($purpose, ['forgot_password', 'reset'], true)) {
                            return response()->json([
                                'status'   => 'error',
                                'success'  => false,
                                'category' => 'unavailable',
                                'error'    => 'EMAIL_UNAVAILABLE',
                                'message'  => 'Unable to verify this email address. The verification code could not be delivered. Please check that the mailbox exists and can receive email.',
                            ], 422)->header('Cache-Control', 'private, no-store');
                        }
                    }

                    return response()->json([
                        'status'           => 'success',
                        'success'          => true,
                        'message'          => in_array($purpose, ['forgot_password', 'reset'], true)
                            ? 'If the account is registered, an OTP has been sent.'
                            : 'OTP sent successfully.',
                        'cooldown_seconds' => Otp::COOLDOWN_SECONDS,
                    ])->header('Cache-Control', 'private, no-store');
                });
            } catch (\Illuminate\Contracts\Cache\LockTimeoutException) {
                return response()->json([
                    'status' => 'error',
                    'success' => false,
                    'error' => 'OTP_RATE_LIMITED',
                    'message' => 'Please wait a moment before requesting another code.',
                ], 429)->header('Cache-Control', 'private, no-store');
            }
        } else {
            Otp::setCooldown($identifier, $purpose);
            // Unregistered user / guest OTP (HMAC-derived using APP_KEY + purpose + identifier)
            $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
            $hash = Otp::hashCode($code, $purpose, 'e:' . $identifier);
            $cacheKey = 'guest_otp:' . sha1($identifier . ':' . $purpose);
            Cache::put($cacheKey, $hash, now()->addMinutes(10));

            try {
                if (filter_var($identifier, FILTER_VALIDATE_EMAIL)) {
                    $delivery = app(EmailDeliveryService::class)->sendOtp($identifier, $code, $purpose, 'User');
                    if (!$delivery->success) {
                        Cache::forget($cacheKey);
                        return response()->json([
                            'status'   => 'error',
                            'success'  => false,
                            'category' => 'unavailable',
                            'error'    => 'EMAIL_UNAVAILABLE',
                            'message'  => 'Unable to verify this email address. The verification code could not be delivered. Please check that the mailbox exists and can receive email.',
                        ], 422);
                    }
                }
            } catch (\Exception $e) {
                Cache::forget($cacheKey);
                Log::error("API Guest OTP Mail failed: " . $e->getMessage());
                return response()->json([
                    'status'   => 'error',
                    'success'  => false,
                    'category' => 'unavailable',
                    'error'    => 'EMAIL_UNAVAILABLE',
                    'message'  => 'Unable to verify this email address. The verification code could not be delivered. Please check that the mailbox exists and can receive email.',
                ], 422);
            }
        }

        return response()->json([
            'status'           => 'success',
            'success'          => true,
            'message'          => 'If the account is registered, an OTP has been sent.',
            'cooldown_seconds' => Otp::COOLDOWN_SECONDS,
        ])->header('Cache-Control', 'private, no-store');
    }

    /**
     * Verify an OTP (/api/otp/verify).
     */
    public function verifyOtp(Request $request)
    {
        $request->validate([
            'email'   => 'required|string|max:255',
            'otp'     => 'required|digits:6',
            'purpose' => 'nullable|string',
        ]);

        $identifier = strtolower(trim((string) $request->input('email')));
        $purpose    = strtolower(trim((string) $request->input('purpose', 'verification')));
        $code       = trim((string) $request->input('otp'));

        if (!in_array($purpose, self::PUBLIC_OTP_PURPOSES, true)) {
            return response()->json([
                'status' => 'error',
                'success' => false,
                'message' => 'Invalid verification purpose.',
            ], 422)->header('Cache-Control', 'private, no-store');
        }

        // Resolve user by email, student_number, or employee_id
        $user   = User::findByIdentifier($identifier);
        $userId = $user->id ?? $identifier;

        if (Otp::hasExceededVerifyAttempts($userId, $purpose)) {
            if ($user) {
                Otp::invalidatePrevious($user->id, $purpose);
                Otp::invalidatePrevious($user->email, $purpose);
            } else {
                Cache::forget('guest_otp:' . sha1($identifier . ':' . $purpose));
            }
            return response()->json([
                'status' => 'error',
                'success' => false,
                'message' => 'Too many failed verification attempts. This OTP has been invalidated. Please request a new one.',
            ], 422)->header('Cache-Control', 'private, no-store');
        }

        $otpRecord = null;
        if ($user) {
            $otpRecord = Otp::where('purpose', $purpose)
                ->whereCode($code, $purpose, $user->id, $identifier, $user->email)
                ->where('used', false)
                ->where(function ($query) use ($user, $identifier) {
                    $query->where('user_id', $user->id)
                          ->orWhere('email', $identifier)
                          ->orWhere('email', $user->email);
                })
                ->where('expires_at', '>', now())
                ->latest()
                ->first();
        } else {
            $cacheKey = 'guest_otp:' . sha1($identifier . ':' . $purpose);
            $expectedGuestHash = Otp::hashCode($code, $purpose, 'e:' . $identifier);
            try {
                $consumedGuest = Cache::lock($cacheKey . ':lock', 5)->block(3, static function () use ($cacheKey, $expectedGuestHash): bool {
                    $hashedCode = Cache::get($cacheKey);
                    if (is_string($hashedCode) && hash_equals($hashedCode, $expectedGuestHash)) {
                        Cache::forget($cacheKey);
                        return true;
                    }
                    return false;
                });
            } catch (\Illuminate\Contracts\Cache\LockTimeoutException) {
                return response()->json([
                    'status' => 'error',
                    'success' => false,
                    'error' => 'OTP_RATE_LIMITED',
                    'message' => 'Please wait a moment before trying again.',
                ], 429)->header('Cache-Control', 'private, no-store');
            }
            if ($consumedGuest) {
                $otpRecord = (object) ['is_guest' => true, 'cacheKey' => $cacheKey];
            }
        }

        if (!$otpRecord) {
            $fails = Otp::recordFailedVerify($userId, $purpose);
            if ($fails >= Otp::MAX_VERIFY_ATTEMPTS) {
                if ($user) {
                    Otp::where('user_id', $user->id)
                        ->where('purpose', $purpose)
                        ->update(['used' => true]);
                } else {
                    Cache::forget('guest_otp:' . sha1($identifier . ':' . $purpose));
                }

                return response()->json([
                    'status' => 'error',
                    'success' => false,
                    'message' => 'Too many failed verification attempts. This OTP has been invalidated. Please request a new one.',
                ], 422)->header('Cache-Control', 'private, no-store');
            }

            return response()->json([
                'status' => 'error',
                'success' => false,
                'message' => 'Invalid or expired OTP. (' . (Otp::MAX_VERIFY_ATTEMPTS - $fails) . ' attempts remaining)',
                'remaining_attempts' => max(0, Otp::MAX_VERIFY_ATTEMPTS - $fails),
            ], 422)->header('Cache-Control', 'private, no-store');
        }

        if (isset($otpRecord->is_guest)) {
            Cache::forget($otpRecord->cacheKey);
        } elseif ($purpose !== 'forgot_password') {
            $consumed = Otp::whereKey($otpRecord->id)->where('used', false)->update(['used' => true]);
            if ($consumed !== 1) {
                return response()->json([
                    'status' => 'error',
                    'success' => false,
                    'message' => 'Invalid or expired OTP.',
                ], 422)->header('Cache-Control', 'private, no-store');
            }
        }
        Otp::clearFailedVerify($userId, $purpose);

        return response()->json([
            'status' => 'success',
            'success' => true,
            'message' => 'OTP verified successfully.',
        ])->header('Cache-Control', 'private, no-store');
    }

    /**
     * Password reset request with strict Account ID + Email verification (/api/reset, /api/forgot-password).
     */
    public function requestPasswordReset(Request $request)
    {
        $rawAccountIdInput = $request->input('account_id', $request->input('student_id', ''));
        $rawEmailInput     = $request->input('email', $request->input('gmail', $request->input('identifier', '')));
        $rawAccountId = is_scalar($rawAccountIdInput) ? trim((string) $rawAccountIdInput) : '';
        $rawEmail     = is_scalar($rawEmailInput) ? trim((string) $rawEmailInput) : '';
        $ip           = $request->ip() ?: 'unknown';

        // For forgot-password routes, both account_id and email are strictly required
        $isForgotPasswordEndpoint = $request->is('api/forgot-password') || $request->is('forgot-password');

        if ($isForgotPasswordEndpoint && (empty($rawAccountId) || empty($rawEmail))) {
            return response()->json([
                'status'  => 'error',
                'success' => false,
                'message' => 'Both your Account ID / Student ID and registered email address are required.',
                'errors'  => [
                    'account_id' => empty($rawAccountId) ? ['The Account ID / Student ID field is required.'] : [],
                    'email'      => empty($rawEmail) ? ['The email field is required.'] : [],
                ],
            ], 422);
        }

        if (empty($rawAccountId) && empty($rawEmail)) {
            return response()->json([
                'status'  => 'error',
                'success' => false,
                'message' => 'The email or account identifier field is required.',
            ], 422);
        }

        $cleanEmail = strtolower($rawEmail);

        if ($cleanEmail !== '' && str_contains($cleanEmail, '@') && !\App\Services\OtpService::isValidGmailFormat($cleanEmail)) {
            return response()->json([
                'status'   => 'error',
                'success'  => false,
                'category' => 'invalid',
                'error'    => 'EMAIL_INVALID',
                'message'  => 'Please enter a valid Gmail address (e.g., username@gmail.com).',
                'errors'   => ['email' => ['Please enter a valid Gmail address (e.g., username@gmail.com).']],
            ], 422);
        }

        // 2. Enforce cooldown per email/identifier/IP
        $cooldown = max(
            $cleanEmail !== '' ? Otp::getCooldownRemaining($cleanEmail, 'forgot_password') : 0,
            $rawAccountId !== '' ? Otp::getCooldownRemaining($rawAccountId, 'forgot_password') : 0
        );

        if ($cooldown > 0) {
            return response()->json([
                'status'      => 'error',
                'success'     => false,
                'error'       => 'OTP_RATE_LIMITED',
                'message'     => "Please wait {$cooldown} seconds before requesting another password reset.",
                'cooldown'    => $cooldown,
                'retryAfter'  => $cooldown,
                'retry_after' => $cooldown,
            ], 429);
        }

        // 3. Look up account
        if (!empty($rawAccountId)) {
            $user = User::findByAccountId($rawAccountId);
            if (!$user || !$user->isActive()) {
                if ($cleanEmail !== '') Otp::setCooldown($cleanEmail, 'forgot_password');
                Otp::setCooldown($rawAccountId, 'forgot_password');
                Otp::setCooldown($ip, 'forgot_password');

                return response()->json([
                    'status'  => 'error',
                    'success' => false,
                    'error'   => 'ACCOUNT_NOT_FOUND',
                    'message' => 'Unable to verify the account. Please check your Student ID and email address.',
                ], 422)->header('Cache-Control', 'private, no-store');
            }

            // 4. Retrieve registered email and compare against entered email
            $registeredEmail = strtolower(trim((string) $user->email));

            $resolvedCooldown = max(
                Otp::getCooldownRemaining($user->id, 'forgot_password'),
                $registeredEmail !== '' ? Otp::getCooldownRemaining($registeredEmail, 'forgot_password') : 0
            );
            if ($resolvedCooldown > 0) {
                return response()->json([
                    'status'      => 'error',
                    'success'     => false,
                    'error'       => 'OTP_RATE_LIMITED',
                    'message'     => "Please wait {$resolvedCooldown} seconds before requesting another password reset.",
                    'cooldown'    => $resolvedCooldown,
                    'retryAfter'  => $resolvedCooldown,
                    'retry_after' => $resolvedCooldown,
                ], 429);
            }

            if ($cleanEmail !== '' && $cleanEmail !== $registeredEmail) {
                Otp::setCooldown($user->id, 'forgot_password');
                Otp::setCooldown($rawAccountId, 'forgot_password');
                Otp::setCooldown($cleanEmail, 'forgot_password');
                Otp::setCooldown($ip, 'forgot_password');

                return response()->json([
                    'status'  => 'error',
                    'success' => false,
                    'error'   => 'EMAIL_MISMATCH',
                    'message' => 'The email address you entered is not the email registered to this account.',
                ], 422);
            }
        } else {
            // Legacy /api/reset lookup by email/identifier
            $user = User::findByIdentifier($cleanEmail, false);
            if ($user && !$user->isActive()) {
                $user = null;
            }
            $registeredEmail = $user ? strtolower(trim((string) $user->email)) : $cleanEmail;
            if ($user) {
                $resolvedCooldown = max(
                    Otp::getCooldownRemaining($user->id, 'forgot_password'),
                    $registeredEmail !== '' ? Otp::getCooldownRemaining($registeredEmail, 'forgot_password') : 0
                );
                if ($resolvedCooldown > 0) {
                    return response()->json([
                        'status'      => 'error',
                        'success'     => false,
                        'error'       => 'OTP_RATE_LIMITED',
                        'message'     => "Please wait {$resolvedCooldown} seconds before requesting another password reset.",
                        'cooldown'    => $resolvedCooldown,
                        'retryAfter'  => $resolvedCooldown,
                        'retry_after' => $resolvedCooldown,
                    ], 429);
                }
            }
        }

        // Set cooldown timers
        if (!empty($cleanEmail)) Otp::setCooldown($cleanEmail, 'forgot_password');
        if (!empty($rawAccountId)) Otp::setCooldown($rawAccountId, 'forgot_password');
        Otp::setCooldown($ip, 'forgot_password');

        if ($user && $user->isActive() && !empty($registeredEmail) && filter_var($registeredEmail, FILTER_VALIDATE_EMAIL)) {
            $otp = Otp::generateForEmail($registeredEmail, 'forgot_password', $user->id);
            $maskedEmail = \App\Services\OtpService::maskEmail($registeredEmail);

            try {
                $delivery = app(EmailDeliveryService::class)->sendOtp($registeredEmail, $otp->code, 'forgot_password', $user->name);
                if (!$delivery->success) {
                    $otp->forceFill(['used' => true])->save();
                    Log::error("API Password Reset Mail rejected by provider for [{$registeredEmail}]: " . $delivery->error);
                }
            } catch (\Exception $e) {
                $otp->forceFill(['used' => true])->save();
                Log::error("API Password Reset Mail failed: " . $e->getMessage());
            }
        } else {
            $maskedEmail = \App\Services\OtpService::maskEmail($cleanEmail);
        }

        return response()->json([
            'status'           => 'success',
            'success'          => true,
            'message'          => "If your account is registered, a password reset code has been sent.",
            'masked_email'     => $maskedEmail,
            'cooldown_seconds' => Otp::COOLDOWN_SECONDS,
        ])->header('Cache-Control', 'private, no-store');
    }

    /**
     * Complete password reset (/api/reset-password).
     */
    public function resetPassword(Request $request)
    {
        $request->validate([
            'email'                 => 'required_without:identifier|nullable|string|max:255',
            'identifier'            => 'required_without:email|nullable|string|max:255',
            'account_id'            => 'nullable|string|max:100',
            'student_id'            => 'nullable|string|max:100',
            'otp'                   => 'required|digits:6',
            'password'              => ['required', strong_password_rule(), 'confirmed'],
            'password_confirmation' => 'required',
        ]);

        $rawIdentifier = trim((string) $request->input('identifier', $request->input('email', $request->input('account_id', ''))));
        $cleanEmail    = strtolower(trim((string) $request->input('email', '')));
        $rawAccountId  = trim((string) $request->input('account_id', $request->input('student_id', '')));

        if (!empty($rawAccountId) && !empty($cleanEmail)) {
            $user = User::findByAccountId($rawAccountId);
            if (!$user || strtolower(trim((string) $user->email)) !== $cleanEmail) {
                return response()->json([
                    'status'  => 'error',
                    'message' => 'Account verification failed. Account ID and email do not match.',
                ], 422);
            }
        } elseif (!empty($rawAccountId)) {
            $user = User::findByAccountId($rawAccountId);
        } elseif (!empty($cleanEmail)) {
            $user = User::where('email', $cleanEmail)->first();
        } else {
            $user = User::findByIdentifier($rawIdentifier);
        }

        if (!$user || !$user->isActive()) {
            Otp::recordFailedVerify($rawIdentifier ?: 'unknown', 'forgot_password');
            return response()->json([
                'status'  => 'error',
                'message' => 'Invalid or expired reset code.',
            ], 422)->header('Cache-Control', 'private, no-store');
        }

        if (Otp::hasExceededVerifyAttempts($user->id, 'forgot_password')) {
            Otp::invalidatePrevious($user->email, 'forgot_password');
            Otp::invalidatePrevious($user->id, 'forgot_password');
            return response()->json([
                'status'  => 'error',
                'message' => 'Too many failed attempts. Reset code invalidated.',
            ], 422);
        }

        $otpRecord = Otp::where('purpose', 'forgot_password')
            ->whereCode((string) $request->otp, 'forgot_password', $user->id, $cleanEmail ?: $rawIdentifier, $user->email)
            ->where('used', false)
            ->where(function ($query) use ($user, $cleanEmail, $rawIdentifier) {
                $query->where('user_id', $user->id)
                      ->orWhere('email', $user->email);
                if (!empty($cleanEmail)) {
                    $query->orWhere('email', $cleanEmail);
                }
                if (!empty($rawIdentifier) && str_contains($rawIdentifier, '@')) {
                    $query->orWhere('email', strtolower($rawIdentifier));
                }
            })
            ->where('expires_at', '>', now())
            ->latest()
            ->first();

        if (!$otpRecord) {
            $fails = Otp::recordFailedVerify($user->id, 'forgot_password');
            if ($fails >= Otp::MAX_VERIFY_ATTEMPTS) {
                Otp::invalidatePrevious($user->email, 'forgot_password');
                Otp::invalidatePrevious($user->id, 'forgot_password');

                return response()->json([
                    'status'  => 'error',
                    'message' => 'Too many failed attempts. Reset code invalidated.',
                ], 422);
            }

            return response()->json([
                'status'  => 'error',
                'message' => 'Invalid or expired reset code.',
            ], 422);
        }

        $consumed = Otp::whereKey($otpRecord->id)
            ->where('used', false)
            ->update(['used' => true]);

        if ($consumed !== 1) {
            return response()->json([
                'status'  => 'error',
                'message' => 'Invalid or expired reset code.',
            ], 422)->header('Cache-Control', 'private, no-store');
        }

        Otp::clearFailedVerify($user->id, 'forgot_password');
        $user->forceFill([
            'password' => Hash::make($request->password),
            'email_verified_at' => $user->email_verified_at ?? now(),
            'must_change_password' => false,
            'remember_token' => \Illuminate\Support\Str::random(60),
        ])->save();
        $user->rememberStarterPasswordStatus(User::isSharedStarterPlaintext((string) $request->password));
        $user->tokens()->delete();
        try {
            \Illuminate\Support\Facades\Cache::put("user_session_invalidated_at:{$user->id}", microtime(true), now()->addDays(7));
            if (config('session.driver') === 'database') {
                \Illuminate\Support\Facades\DB::table(config('session.table', 'sessions'))
                    ->where('user_id', $user->id)
                    ->delete();
            }
        } catch (\Throwable) {
        }
        app(\App\Services\AccountLockoutService::class)->clearForUser($user);

        // Invalidate any remaining forgot_password OTPs for this user
        Otp::invalidatePrevious($user->email, 'forgot_password');
        Otp::invalidatePrevious($user->id, 'forgot_password');

        return response()->json([
            'status'  => 'success',
            'message' => 'Password reset successfully.',
        ])->header('Cache-Control', 'private, no-store');
    }

    /**
     * Email verification request (/api/email/verify, /api/email/resend).
     */
    public function sendEmailVerification(Request $request)
    {
        $authUser = $request->user('sanctum') ?? $request->user();
        $rawEmail = $request->input('email', $authUser?->email ?? '');
        $email = is_scalar($rawEmail) ? strtolower(trim((string) $rawEmail)) : '';
        $ip = $request->ip() ?: 'unknown';

        // Enforce cooldown per email
        $cooldown = $email !== '' ? Otp::getCooldownRemaining($email, 'email_verify') : 0;

        if ($cooldown > 0) {
            return response()->json([
                'status' => 'error',
                'success' => false,
                'error' => 'OTP_RATE_LIMITED',
                'message' => "Please wait {$cooldown} seconds before requesting another verification email.",
                'cooldown' => $cooldown,
                'retryAfter' => $cooldown,
                'retry_after' => $cooldown,
            ], 429);
        }

        if (empty($email)) {
            return response()->json([
                'status' => 'error',
                'success' => false,
                'message' => 'The email field is required.',
                'errors' => ['email' => ['The email field is required.']],
            ], 422);
        }

        // Validate valid Gmail format
        if (!\App\Services\OtpService::isValidGmailFormat($email)) {
            return response()->json([
                'status'   => 'error',
                'success'  => false,
                'category' => 'invalid',
                'error'    => 'EMAIL_INVALID',
                'message'  => 'Please enter a valid Gmail address (e.g., username@gmail.com).',
                'errors'   => ['email' => ['Please enter a valid Gmail address (e.g., username@gmail.com).']],
            ], 422);
        }

        // Check if already registered by someone else (including soft-deleted rows)
        $existing = User::withTrashed()->where('email', $email)->first();
        if ($existing && (!$authUser || (int) $existing->id !== (int) $authUser->id)) {
            return response()->json([
                'status'   => 'error',
                'success'  => false,
                'category' => 'already_registered',
                'error'    => 'EMAIL_ALREADY_REGISTERED',
                'message'  => 'This Gmail address is already registered. Please sign in or use another email.',
                'errors'   => ['email' => ['This Gmail address is already registered. Please sign in or use another email.']],
            ], 422);
        }

        // Set cooldown timer for this email
        Otp::setCooldown($email, 'email_verify');

        $user = User::where('email', $email)->first();

        $otpModel = null;
        if ($user) {
            $otpModel = Otp::generate($user->id, 'email_verify');
            $code = $otpModel->code;
        } else {
            $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
            $hash = Otp::hashCode($code, 'email_verify', 'e:' . $email);
            Cache::put('guest_otp:' . sha1($email . ':email_verify'), $hash, now()->addMinutes(10));
        }

        try {
            $delivery = app(EmailDeliveryService::class)->sendOtp($email, $code, 'email_verify', $user ? $user->name : 'User');
            if (!$delivery->success) {
                if ($otpModel) {
                    $otpModel->forceFill(['used' => true])->save();
                } else {
                    Cache::forget('guest_otp:' . sha1($email . ':email_verify'));
                }
                return response()->json([
                    'status'   => 'error',
                    'success'  => false,
                    'category' => 'unavailable',
                    'error'    => 'EMAIL_UNAVAILABLE',
                    'message'  => 'Unable to verify this email address. The verification code could not be delivered. Please check that the mailbox exists and can receive email.',
                ], 422)->header('Cache-Control', 'private, no-store');
            }
        } catch (\Exception $e) {
            Log::error("Email verify mail failed: " . $e->getMessage());
            if ($otpModel) {
                $otpModel->forceFill(['used' => true])->save();
            } else {
                Cache::forget('guest_otp:' . sha1($email . ':email_verify'));
            }
            return response()->json([
                'status'   => 'error',
                'success'  => false,
                'category' => 'unavailable',
                'error'    => 'EMAIL_UNAVAILABLE',
                'message'  => 'Unable to verify this email address. The verification code could not be delivered. Please check that the mailbox exists and can receive email.',
            ], 422)->header('Cache-Control', 'private, no-store');
        }

        return response()->json([
            'status' => 'success',
            'success' => true,
            'message' => 'Verification email sent successfully.',
            'cooldown_seconds' => Otp::COOLDOWN_SECONDS,
        ])->header('Cache-Control', 'private, no-store');
    }
}
