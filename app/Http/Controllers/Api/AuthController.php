<?php

namespace App\Http\Controllers\Api;

use App\Actions\Auth\ResolveAuthenticatedUserAction;
use App\Http\Controllers\Controller;
use App\Models\AuthorizedLoginDevice;
use App\Services\LoginDeviceProof;
use App\Models\User;
use App\Models\Otp;
use App\Services\AccountLockoutService;
use App\Services\Email\EmailDeliveryService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;

class AuthController extends Controller
{
    public function __construct(
        protected AccountLockoutService $lockoutService
    ) {}

    public function login(Request $request)
    {
        $candidates = [
            $request->input('identifier'),
            $request->input('student_id'),
            $request->input('student_number'),
            $request->input('studentId'),
            $request->input('email'),
            $request->input('username'),
            $request->input('employee_id'),
            $request->input('employeeId'),
            $request->input('id'),
            $request->input('login'),
            $request->input('user'),
            $request->input('user_id'),
            $request->input('userId'),
        ];
        $identifier = '';
        foreach ($candidates as $c) {
            if (is_scalar($c) && trim((string)$c) !== '') {
                $identifier = trim((string)$c);
                break;
            }
        }

        $passCandidates = [
            $request->input('password'),
            $request->input('pass'),
            $request->input('pwd'),
            $request->input('user_password'),
        ];
        $password = '';
        foreach ($passCandidates as $p) {
            if (is_scalar($p) && (string)$p !== '') {
                $password = (string)$p;
                break;
            }
        }

        $ip = $request->ip() ?: 'unknown';

        // 1. Check account lockout FIRST (both raw identifier and canonical resolved user ID)
        $candidateUser = $identifier !== '' ? User::findByIdentifierForRequest($request, $identifier, false) : null;
        if ($this->lockoutService->isAccountLocked($identifier)
            || ($candidateUser && $this->lockoutService->isUserLocked($candidateUser))) {
            $remaining = max(
                $this->lockoutService->getRemainingSeconds($identifier, $ip),
                $candidateUser ? $this->lockoutService->getRemainingSeconds($this->lockoutService->canonicalIdentifierForUser($candidateUser), $ip) : 0
            );
            $minutes = max(1, ceil($remaining / 60));

            return response()->json([
                'status' => 'error',
                'success' => false,
                'message' => "This account is temporarily locked due to repeated failed login attempts. Please try again in {$minutes} minutes.",
                'locked' => true,
                'retry_after' => $remaining,
            ], 429, ['Retry-After' => max(1, $remaining), 'Cache-Control' => 'private, no-store']);
        }

        // If IP is locked, defer blocking until after password check so valid credentials still work
        $isIpLocked = $this->lockoutService->isLocked($identifier, $ip);

        // 2. Validate presence of credentials
        if ($identifier === '' || $password === '') {
            $result = $this->lockoutService->recordFailedAttempt($identifier ?: 'unknown', $ip);
            if ($result['locked']) {
                return response()->json([
                    'status' => 'error',
                    'success' => false,
                    'message' => 'Account is temporarily locked due to repeated failed login attempts. Please try again in 15 minutes.',
                    'locked' => true,
                    'retry_after' => $result['lockout_seconds'],
                ], 429);
            }

            return response()->json([
                'status' => 'error',
                'success' => false,
                'message' => 'The identifier and password fields are required.',
                'errors' => [
                    'identifier' => ['The identifier field is required.'],
                    'password' => ['The password field is required.'],
                ],
                'remaining_attempts' => $result['remaining_attempts'],
            ], 422);
        }

        // 3. Resolve and authenticate user across identifier variants
        $resolution = app(ResolveAuthenticatedUserAction::class)->execute($identifier, $password, $candidateUser);
        $user = $resolution['user'];

        if ($resolution['status'] === 'inactive' && $user?->isTeacher() && $user->teacher_registration_pending) {
            Auth::logout();
            return response()->json([
                'status' => 'error',
                'success' => false,
                'code' => 'teacher_registration_pending',
                'message' => 'Your teacher registration is waiting for school administrator approval.',
            ], 403, ['Cache-Control' => 'private, no-store']);
        }

        if ($resolution['status'] === 'inactive') {
            Auth::logout();
            return response()->json([
                'status' => 'error',
                'success' => false,
                'message' => 'Your account has been deactivated. Please contact the school administrator.',
                'account_disabled' => true,
            ], 403);
        }

        if ($resolution['status'] === 'ok' && $user) {
            if ($user->isStudent() && $user->student_registration_pending) {
                Auth::logout();
                return response()->json([
                    'status' => 'error',
                    'success' => false,
                    'code' => 'registration_pending',
                    'message' => 'Your student registration is still pending administrator approval.',
                ], 403);
            }

            if ($user->isTeacher() && $user->teacher_registration_pending) {
                Auth::logout();
                return response()->json([
                    'status' => 'error',
                    'success' => false,
                    'code' => 'teacher_registration_pending',
                    'message' => 'Your teacher registration is waiting for school administrator approval.',
                ], 403, ['Cache-Control' => 'private, no-store']);
            }

            if ($user->ensurePasswordChangeRequired()) {
                Auth::logout();
                return response()->json([
                    'status' => 'error',
                    'code' => 'password_change_required',
                    'password_change_required' => true,
                    'message' => 'Reset your password before signing in. Use the password recovery flow to continue.',
                ], 403);
            }

            if ($user->isAdmin()) {
                if (!\App\Http\Middleware\EnsureAdminIpWhitelisted::allowsAdminRequest($request, $user)) {
                    return response()->json([
                        'status' => 'error',
                        'success' => false,
                        'message' => 'Unauthorized IP address.',
                    ], 403, ['Cache-Control' => 'private, no-store']);
                }

                $purpose = 'admin_api_login';
                $rawOtp = $request->input('otp', '');
                $otpInput = is_scalar($rawOtp) ? trim((string) $rawOtp) : '';

                if ($otpInput === '') {
                    if (Otp::hasExceededVerifyAttempts($user->id, $purpose)) {
                        return response()->json([
                            'status' => 'error',
                            'success' => false,
                            'message' => 'Too many failed verification attempts. Please wait before requesting a new code.',
                        ], 429, ['Cache-Control' => 'private, no-store']);
                    }

                    try {
                        return \Illuminate\Support\Facades\Cache::lock("admin_api_otp:{$user->id}", 25)->block(5, function () use ($user, $purpose) {
                            $existing = Otp::where('user_id', $user->id)
                                ->where('purpose', $purpose)->where('used', false)
                                ->where('expires_at', '>', now())->latest()->first();
                            if (!$existing && Otp::getCooldownRemaining($user->id, $purpose) > 0) {
                                return response()->json(['message' => 'Please wait before requesting another code.'], 429)
                                    ->header('Cache-Control', 'private, no-store');
                            }
                            if (!$existing) {
                                $otp = Otp::generate($user->id, $purpose);
                                try {
                                    $delivery = app(EmailDeliveryService::class)
                                        ->sendOtp($user->email, $otp->code, $purpose, $user->name);
                                    if (!$delivery->success) {
                                        $otp->forceFill(['used' => true])->save();
                                        return response()->json(['message' => 'Unable to deliver the admin verification code.'], 503)
                                            ->header('Cache-Control', 'private, no-store');
                                    }
                                } catch (\Throwable $e) {
                                    $otp->forceFill(['used' => true])->save();
                                    return response()->json(['message' => 'Unable to deliver the admin verification code.'], 503)
                                        ->header('Cache-Control', 'private, no-store');
                                }
                                Otp::setCooldown($user->id, $purpose);
                            }

                            return response()->json([
                                'status' => 'verification_required',
                                'message' => 'Enter the code sent to your email and submit your credentials again.',
                            ], 202)->header('Cache-Control', 'private, no-store');
                        });
                    } catch (\Illuminate\Contracts\Cache\LockTimeoutException) {
                        return response()->json([
                            'status' => 'error',
                            'success' => false,
                            'error' => 'OTP_RATE_LIMITED',
                            'message' => 'Please wait a moment before requesting another code.',
                        ], 429, ['Cache-Control' => 'private, no-store']);
                    }
                }

                if (!preg_match('/^\d{6}$/', $otpInput)) {
                    Otp::recordFailedVerify($user->id, $purpose);
                    return response()->json(['message' => 'Invalid or expired verification code.'], 422);
                }

                if (Otp::hasExceededVerifyAttempts($user->id, $purpose)) {
                    Otp::invalidatePrevious($user->id, $purpose);
                    return response()->json(['message' => 'Too many failed verification attempts. Please request a new code.'], 422);
                }

                $otpConsumed = \Illuminate\Support\Facades\DB::transaction(function () use ($user, $purpose, $otpInput): bool {
                    $candidates = Otp::where('user_id', $user->id)
                        ->where('purpose', $purpose)
                        ->where('used', false)
                        ->where('expires_at', '>', now())
                        ->orderByDesc('id')
                        ->lockForUpdate()
                        ->get();

                    foreach ($candidates as $candidate) {
                        if ($candidate->matchesCode($otpInput)) {
                            $candidate->forceFill(['used' => true])->save();
                            return true;
                        }
                    }

                    return false;
                });

                if (!$otpConsumed) {
                    if (Otp::recordFailedVerify($user->id, $purpose) >= Otp::MAX_VERIFY_ATTEMPTS) {
                        Otp::invalidatePrevious($user->id, $purpose);
                        return response()->json(['message' => 'Too many failed verification attempts. Please request a new code.'], 422);
                    }
                    return response()->json(['message' => 'Invalid or expired verification code.'], 422);
                }
                Otp::clearFailedVerify($user->id, $purpose);
            }

            $this->lockoutService->clearForUser($user, $identifier);

            $deviceBound = false;
            $tokenExpiry = now()->addHours(max(1, (int) config('device_usage.temporary_max_hours')));

            $token = $user->createToken(
                'mobile-app-temporary',
                $user->isAdmin() ? ['admin-2fa-verified'] : ['*'],
                $tokenExpiry
            )->plainTextToken;

            // Determine dashboard URL
            $dashboardUrl = url('/home');
            if ($user->isAdmin()) {
                $dashboardUrl = route('admin.dashboard');
            } elseif ($user->isTeacher()) {
                $dashboardUrl = route('teacher.dashboard');
            } elseif ($user->isParent()) {
                $dashboardUrl = route('parent.dashboard');
            }

            return response()->json([
                'status' => 'success',
                'success' => true,
                'user' => [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                    'student_number' => $user->student_number,
                    'employee_id' => $user->employee_id,
                    'role' => $user->role,
                    'course' => $user->course,
                    'year_level' => $user->year_level,
                    'semester' => $user->semester,
                    'section' => $user->section,
                    'profile_photo_url' => $user->profile_photo_url,
                    'has_custom_profile_image' => $user->has_custom_profile_image,
                    'is_active' => $user->is_active,
                ],
                'token' => $token,
                'role' => $user->role,
                'device_bound' => $deviceBound,
                'device_usage' => 'temporary',
                'device_name' => $user->deviceBinding?->device_name,
                'dashboard_url' => $dashboardUrl,
            ], 200, ['Cache-Control' => 'private, no-store, max-age=0']);
        }

        // 4. Record failed attempt against raw identifier and canonical resolved user
        $result = $this->lockoutService->recordFailedAttemptForUser($candidateUser, $identifier, $ip);

        if ($isIpLocked || $result['locked']) {
            $lockSeconds = $result['lockout_seconds'] ?? ($isIpLocked ? $this->lockoutService->getRemainingSeconds($identifier, $ip) : 900);
            return response()->json([
                'status' => 'error',
                'success' => false,
                'message' => 'Account is temporarily locked due to repeated failed login attempts. Please try again in 15 minutes.',
                'locked' => true,
                'retry_after' => $lockSeconds,
            ], 429);
        }

        return response()->json([
            'status' => 'error',
            'success' => false,
            'message' => 'Incorrect ID/email or password.',
            'remaining_attempts' => $result['remaining_attempts'],
            'errors' => [
                'identifier' => ['Incorrect ID/email or password.'],
            ],
        ], 401);
    }

    public function deviceUsage(Request $request, LoginDeviceProof $proof)
    {
        $data = $request->validate([
            'mode' => ['required', 'in:temporary,personal'],
            'password' => ['required', 'string', 'max:1024'],
        ]);
        $user = $request->user();
        $token = $user->currentAccessToken();
        if (!$token instanceof \Laravel\Sanctum\PersonalAccessToken
            || !in_array($token->name, ['mobile-app-temporary', 'mobile-app-personal'], true)
            || !Hash::check($data['password'], $user->password)) {
            return response()->json(['message' => 'Confirm your account password to change device usage.'], 403)
                ->header('Cache-Control', 'private, no-store');
        }

        $personal = $data['mode'] === 'personal';
        $device = null;
        if ($personal) {
            $pem = $proof->verify($request, 'api');
            $device = $pem ? AuthorizedLoginDevice::forAccount($user)->where('key_id', hash('sha256', $pem))->first() : null;
            if (!$device) {
                return response()->json(['message' => 'Authorize this device in Settings first.'], 403)
                    ->header('Cache-Control', 'private, no-store');
            }
        }
        $expiry = $personal
            ? now()->addDays(max(1, (int) config('device_usage.remember_days')))
            : now()->addHours(max(1, (int) config('device_usage.temporary_max_hours')));
        if (!$personal && $token->expires_at && $token->expires_at->lt($expiry)) {
            $expiry = $token->expires_at;
        }
        $replacement = \Illuminate\Support\Facades\DB::transaction(function () use ($user, $token, $device, $expiry) {
            $replacement = $user->createToken($device ? 'mobile-app-personal' : 'mobile-app-temporary', $token->abilities, $expiry);
            if ($device) {
                $row = AuthorizedLoginDevice::forAccount($user)->lockForUpdate()->findOrFail($device->id);
                $row->api_token_id = $replacement->accessToken->id;
                $row->last_used_at = now();
                $row->save();
            }
            $token->delete();
            return $replacement;
        });
        return response()->json(['token' => $replacement->plainTextToken, 'device_usage' => $data['mode']], 200)
            ->header('Cache-Control', 'private, no-store');
    }

    public function logout(Request $request)
    {
        /** @var \Laravel\Sanctum\PersonalAccessToken|\Laravel\Sanctum\TransientToken|null $token */
        $token = $request->user()?->currentAccessToken();
        if ($token instanceof \Laravel\Sanctum\TransientToken) {
            if ($request->hasSession()) {
                app(\App\Services\DeviceUsageService::class)->logout($request);
            }
            $sanctumGuard = Auth::guard('sanctum');
            if (method_exists($sanctumGuard, 'forgetUser')) {
                $sanctumGuard->forgetUser();
            }
            Auth::shouldUse(config('auth.defaults.guard', 'web'));
        } elseif ($token) {
            $token->delete();
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Logged out successfully'
        ]);
    }
}
