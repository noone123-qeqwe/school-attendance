<?php

namespace App\Http\Controllers;

use App\Models\Otp;
use App\Models\User;
use App\Services\OtpService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;

class OtpController extends Controller
{
    protected OtpService $otpService;

    public function __construct(OtpService $otpService)
    {
        $this->otpService = $otpService;
    }

    /**
     * Resolve the role-based profile redirect for the authenticated user.
     */
    private function roleRedirect(): string
    {
        $user = Auth::user();
        if ($user->isAdmin())   return 'admin.profile';
        if ($user->isTeacher()) return 'teacher.profile';
        if ($user->isParent())  return 'parent.profile';
        return 'settings'; // student
    }

    // ─────────────────────────────────────────
    // REGISTRATION — Send OTP to verify email
    // ─────────────────────────────────────────
    public function sendRegisterOtp(Request $request)
    {
        $rawEmail = is_scalar($request->input('email')) ? trim((string) $request->input('email')) : '';
        $emailClean = strtolower($rawEmail);
        $scope = is_scalar($request->input('scope')) ? (string) $request->input('scope') : 'register';
        $sessionPrefix = $scope === 'admin_student' ? 'admin_reg' : 'reg';
        $rawRequestId = $request->header('X-Request-Id') ?: $request->input('request_id');
        $requestId = is_scalar($rawRequestId) ? (string) $rawRequestId : null;

        if ($emailClean === '') {
            return response()->json([
                'success'  => false,
                'status'   => 'error',
                'category' => 'invalid',
                'error'    => 'EMAIL_INVALID',
                'message'  => 'Please enter your Gmail address.',
            ], 422);
        }

        // 1. Check valid Gmail format (invalid category)
        if (!OtpService::isValidGmailFormat($emailClean)) {
            return response()->json([
                'success'  => false,
                'status'   => 'error',
                'category' => 'invalid',
                'error'    => 'EMAIL_INVALID',
                'message'  => 'Please enter a valid Gmail address (e.g., username@gmail.com).',
            ], 422);
        }

        // 2. Check already-registered (including soft-deleted rows that hold the DB unique email constraint)
        if (User::withTrashed()->where('email', $emailClean)->exists()) {
            return response()->json([
                'success'  => false,
                'status'   => 'error',
                'category' => 'already_registered',
                'error'    => 'EMAIL_ALREADY_REGISTERED',
                'message'  => 'This Gmail address is already registered. Please sign in or use another email.',
            ], 422);
        }

        // 3. Rate-limit & Send OTP (unavailable category if sending fails)
        try {
            $result = $this->otpService->sendOtp($emailClean, 'register', null, null, $requestId);
            session([
                "{$sessionPrefix}_otp_email" => $emailClean,
            ]);

            return response()->json([
                'success'    => true,
                'status'     => 'success',
                'category'   => 'sent',
                'message'    => 'Verification code sent to ' . $emailClean,
                'cooldown'   => $result['cooldown'] ?? Otp::COOLDOWN_SECONDS,
                'retryAfter' => $result['cooldown'] ?? Otp::COOLDOWN_SECONDS,
                'retry_after'=> $result['cooldown'] ?? Otp::COOLDOWN_SECONDS,
                'request_id' => $result['request_id'] ?? $requestId,
            ]);
        } catch (\Exception $e) {
            $status = $e->getCode() === 429 ? 429 : 422;
            $cooldown = $status === 429 ? Otp::getCooldownRemaining($emailClean, 'register') : 0;
            if ($cooldown <= 0 && $status === 429) {
                $cooldown = Otp::COOLDOWN_SECONDS;
            }

            $isRateLimited = ($status === 429);
            $category = $isRateLimited ? 'rate_limited' : 'unavailable';
            $errorType = $isRateLimited ? 'OTP_RATE_LIMITED' : 'EMAIL_UNAVAILABLE';
            $message = $isRateLimited
                ? "Please wait {$cooldown} seconds before requesting another code."
                : 'Unable to verify this email address. The verification code could not be delivered to this Gmail address. Please check that the mailbox exists and can receive email.';

            return response()->json([
                'success'    => false,
                'status'     => 'error',
                'category'   => $category,
                'error'      => $errorType,
                'message'    => $message,
                'cooldown'   => $cooldown,
                'retryAfter' => $cooldown,
                'retry_after'=> $cooldown,
            ], $status);
        }
    }

    public function verifyRegisterOtp(Request $request)
    {
        $rawEmail = is_scalar($request->input('email')) ? trim((string) $request->input('email')) : '';
        $emailClean = strtolower($rawEmail);
        $otpClean   = is_scalar($request->input('otp')) ? trim((string) $request->input('otp')) : '';

        if ($emailClean === '' || !OtpService::isValidGmailFormat($emailClean)) {
            return response()->json([
                'success'  => false,
                'status'   => 'error',
                'category' => 'invalid',
                'message'  => 'Please enter a valid Gmail address (e.g., username@gmail.com).',
            ], 422);
        }

        if (strlen($otpClean) !== 6 || !ctype_digit($otpClean)) {
            return response()->json([
                'success'  => false,
                'status'   => 'error',
                'category' => 'unverified',
                'message'  => 'The verification code must be exactly 6 digits.',
            ], 422);
        }

        $scope = $request->input('scope', 'register');
        $sessionPrefix = $scope === 'admin_student' ? 'admin_reg' : 'reg';

        $result = $this->otpService->verifyOtp($emailClean, $otpClean, 'register');

        if (!$result['success']) {
            return response()->json([
                'success'  => false,
                'status'   => $result['status'],
                'category' => 'unverified',
                'message'  => $result['message'],
            ], 422);
        }

        // Store confirmed verified email in session for registration submission
        session(["{$sessionPrefix}_email_verified" => $emailClean]);

        return response()->json([
            'success'  => true,
            'status'   => 'success',
            'category' => 'verified',
            'message'  => 'Email verified successfully.',
        ]);
    }

    // ─────────────────────────────────────────
    // FORGOT PASSWORD — Step 1: Verify Account (Student/Account ID + Email)
    // ─────────────────────────────────────────
    // ─────────────────────────────────────────
    // FORGOT PASSWORD — Step 1: Verify Account (Student ID / Email)
    // ─────────────────────────────────────────
    public function forgotForm(Request $request)
    {
        // Never perform unauthenticated account lookups or disclose user names/existence on GET.
        $accountUser = null;
        $maskedEmail = null;
        $accountIdentifierType = null;
        $rawIdentifier = $request->input('identifier', $request->input('account_id', ''));
        $accountIdentifierValue = is_scalar($rawIdentifier) ? trim((string) $rawIdentifier) : null;
        if ($accountIdentifierValue === '') {
            $accountIdentifierValue = null;
        }
        $errorMessage = null;

        return response()->view('auth.forgot-password', compact(
            'accountUser',
            'maskedEmail',
            'accountIdentifierType',
            'accountIdentifierValue',
            'errorMessage'
        ))->header('Cache-Control', 'private, no-store');
    }

    public function sendForgotOtp(Request $request)
    {
        $rawRequestId = $request->header('X-Request-Id') ?: $request->input('request_id');
        $requestId = is_scalar($rawRequestId) ? (string) $rawRequestId : null;
        $ip        = $request->ip() ?: 'unknown';

        // 1. Handle in-session OTP resend from the verification screen
        $isResend = $request->boolean('is_resend') || 
            ($request->input('purpose') === 'forgot_password' && 
             empty($request->input('account_id')) && 
             empty($request->input('student_id')) && 
             empty($request->input('identifier')) &&
             session('otp_verified_account'));

        if ($isResend && session('otp_verified_account') && session('otp_user_id')) {
            $user = User::find((int) session('otp_user_id'));
            if ($user && $user->isActive()) {
                $registeredEmail = strtolower(trim((string) $user->email));
                $cooldown = Otp::getCooldownRemaining($registeredEmail, 'forgot_password');
                if ($cooldown > 0) {
                    return response()->json([
                        'success'    => false,
                        'status'     => 'error',
                        'error'      => 'OTP_RATE_LIMITED',
                        'message'    => "Please wait {$cooldown} seconds before requesting another code.",
                        'cooldown'   => $cooldown,
                        'retryAfter' => $cooldown,
                        'retry_after'=> $cooldown,
                    ], 429);
                }

                try {
                    $this->otpService->sendOtp($registeredEmail, 'forgot_password', $user->id, $user->name, $requestId);
                } catch (\Exception $e) {
                    Log::error("Failed to resend forgot password OTP for user [ID: {$user->id}]: " . $e->getMessage());
                    $status = $e->getCode() === 429 ? 429 : 500;
                    $cooldownRem = $status === 429 ? Otp::getCooldownRemaining($registeredEmail, 'forgot_password') : 0;
                    return response()->json([
                        'success'    => false,
                        'status'     => 'error',
                        'error'      => $status === 429 ? 'OTP_RATE_LIMITED' : 'OTP_SEND_FAILED',
                        'message'    => $status === 429 
                            ? "Please wait {$cooldownRem} seconds before requesting another code." 
                            : 'Unable to send the verification code right now. Please try again later.',
                        'cooldown'   => $cooldownRem,
                        'retryAfter' => $cooldownRem,
                    ], $status);
                }

                // Reset session verification attempt counter for the fresh OTP
                session(['otp_attempts' => 0]);

                return response()->json([
                    'success'      => true,
                    'status'       => 'success',
                    'message'      => 'A new verification code has been sent.',
                    'masked_email' => session('otp_masked_email'),
                    'cooldown'     => Otp::COOLDOWN_SECONDS,
                    'retryAfter'   => Otp::COOLDOWN_SECONDS,
                ]);
            }
        }

        $rawAccountIdInput  = $request->input('account_id', $request->input('student_id', ''));
        $rawEmailInput      = $request->input('email', $request->input('gmail', ''));
        $rawIdentifierInput = $request->input('identifier', '');
        $rawAccountId       = is_scalar($rawAccountIdInput) ? trim((string) $rawAccountIdInput) : '';
        $rawEmail           = is_scalar($rawEmailInput) ? trim((string) $rawEmailInput) : '';
        $rawIdentifier      = is_scalar($rawIdentifierInput) ? trim((string) $rawIdentifierInput) : '';

        // Determine if dual-verification mode (both Account ID and Email submitted, and no single identifier)
        $isDualVerification = ($rawAccountId !== '' && $rawEmail !== '' && $rawIdentifier === '');

        if ($isDualVerification) {
            // ─────────────────────────────────────────
            // DUAL VERIFICATION MODE (Account ID + Email Match)
            // ─────────────────────────────────────────
            $cleanEnteredEmail = strtolower($rawEmail);

            if (!OtpService::isValidGmailFormat($cleanEnteredEmail)) {
                $formatError = 'Please enter a valid Gmail address (e.g., username@gmail.com).';
                if ($request->expectsJson() || $request->ajax()) {
                    return response()->json([
                        'success'  => false,
                        'status'   => 'error',
                        'category' => 'invalid',
                        'error'    => 'EMAIL_INVALID',
                        'message'  => $formatError,
                        'errors'   => ['email' => [$formatError]],
                    ], 422);
                }
                return back()->withInput()->withErrors([
                    'email' => $formatError,
                ]);
            }

            $cooldown = max(
                Otp::getCooldownRemaining($cleanEnteredEmail, 'forgot_password'),
                Otp::getCooldownRemaining($rawAccountId, 'forgot_password')
            );

            if ($cooldown > 0) {
                if ($request->expectsJson() || $request->ajax()) {
                    return response()->json([
                        'success'    => false,
                        'status'     => 'error',
                        'error'      => 'OTP_RATE_LIMITED',
                        'message'    => "Please wait {$cooldown} seconds before requesting another code.",
                        'cooldown'   => $cooldown,
                        'retryAfter' => $cooldown,
                        'retry_after'=> $cooldown,
                    ], 429);
                }
                return back()->withInput()->withErrors([
                    'email' => "Please wait {$cooldown} seconds before requesting another code."
                ]);
            }

            $user = User::findByAccountId($rawAccountId);

            if (!$user || !$user->isActive()) {
                Otp::setCooldown($cleanEnteredEmail, 'forgot_password');
                Otp::setCooldown($rawAccountId, 'forgot_password');
                Otp::setCooldown($ip, 'forgot_password');
                Log::warning("Forgot password verification failed: Account ID [{$rawAccountId}] not found or inactive.");

                $safeError = 'Unable to verify the account. Please check your Student ID and email address.';

                if ($request->expectsJson() || $request->ajax()) {
                    return response()->json([
                        'success' => false,
                        'status'  => 'error',
                        'error'   => 'ACCOUNT_NOT_FOUND',
                        'message' => $safeError,
                    ], 422);
                }

                return back()->withInput()->withErrors([
                    'account_id' => $safeError,
                ]);
            }

            $registeredEmail = strtolower(trim((string) $user->email));

            if ($cleanEnteredEmail !== $registeredEmail) {
                Otp::setCooldown($cleanEnteredEmail, 'forgot_password');
                Otp::setCooldown($ip, 'forgot_password');
                Log::warning("Forgot password verification failed: Email mismatch for account [ID: {$user->id}, AccountID: {$rawAccountId}].");

                $mismatchError = 'The email address you entered is not the email registered to this account.';

                if ($request->expectsJson() || $request->ajax()) {
                    return response()->json([
                        'success' => false,
                        'status'  => 'error',
                        'error'   => 'EMAIL_MISMATCH',
                        'message' => $mismatchError,
                    ], 422);
                }

                return back()->withInput()
                             ->with('account_verification_failed', true)
                             ->withErrors(['email' => $mismatchError]);
            }
        } else {
            // ─────────────────────────────────────────
            // INTELLIGENT RECOVERY MODE (Reusing Login Identifier)
            // ─────────────────────────────────────────
            $effectiveIdentifier = $rawIdentifier !== '' ? $rawIdentifier : ($rawAccountId !== '' ? $rawAccountId : $rawEmail);

            if ($effectiveIdentifier === '') {
                $request->validate([
                    'identifier' => 'required|string|max:255',
                ], [
                    'identifier.required' => 'Please enter your Student ID or registered email address.',
                ]);
            }

            if (str_contains($effectiveIdentifier, '@') && !OtpService::isValidGmailFormat(strtolower($effectiveIdentifier))) {
                $formatError = 'Please enter a valid Gmail address (e.g., username@gmail.com).';
                if ($request->expectsJson() || $request->ajax()) {
                    return response()->json([
                        'success'  => false,
                        'status'   => 'error',
                        'category' => 'invalid',
                        'error'    => 'EMAIL_INVALID',
                        'message'  => $formatError,
                        'errors'   => ['identifier' => [$formatError]],
                    ], 422);
                }
                return back()->withInput()->withErrors([
                    'identifier' => $formatError,
                ]);
            }

            $cooldown = Otp::getCooldownRemaining($effectiveIdentifier, 'forgot_password');
            if ($cooldown > 0) {
                if ($request->expectsJson() || $request->ajax()) {
                    return response()->json([
                        'success'    => false,
                        'status'     => 'error',
                        'error'      => 'OTP_RATE_LIMITED',
                        'message'    => "Please wait {$cooldown} seconds before requesting another code.",
                        'cooldown'   => $cooldown,
                        'retryAfter' => $cooldown,
                        'retry_after'=> $cooldown,
                    ], 429);
                }
                return back()->withInput()->withErrors([
                    'identifier' => "Please wait {$cooldown} seconds before requesting another code."
                ]);
            }

            $user = User::findByRecoveryIdentifier($effectiveIdentifier);

            if (!$user) {
                Otp::setCooldown($effectiveIdentifier, 'forgot_password');
                Otp::setCooldown($ip, 'forgot_password');
                Log::warning("Forgot password lookup failed: Identifier [{$effectiveIdentifier}] not found.");

                $safeError = 'Unable to verify the account. Please check your Student ID or email address.';

                if ($request->expectsJson() || $request->ajax()) {
                    return response()->json([
                        'success' => false,
                        'status'  => 'error',
                        'error'   => 'ACCOUNT_NOT_FOUND',
                        'message' => $safeError,
                    ], 422);
                }

                return back()->withInput()->withErrors([
                    'identifier' => $safeError,
                ]);
            }

            if (!$user->isActive()) {
                $inactiveError = 'This account is inactive or disabled. Please contact the administrator.';
                if ($request->expectsJson() || $request->ajax()) {
                    return response()->json([
                        'success' => false,
                        'status'  => 'error',
                        'error'   => 'ACCOUNT_INACTIVE',
                        'message' => $inactiveError,
                    ], 422);
                }
                return back()->withInput()->withErrors(['identifier' => $inactiveError]);
            }

            $registeredEmail = strtolower(trim((string) $user->email));

            if ($registeredEmail === '' || !filter_var($registeredEmail, FILTER_VALIDATE_EMAIL)) {
                $noEmailError = 'No valid registered email address is found for this account. Please contact an administrator.';
                if ($request->expectsJson() || $request->ajax()) {
                    return response()->json([
                        'success' => false,
                        'status'  => 'error',
                        'error'   => 'NO_REGISTERED_EMAIL',
                        'message' => $noEmailError,
                    ], 422);
                }
                return back()->withInput()->withErrors(['identifier' => $noEmailError]);
            }

            $emailCooldown = Otp::getCooldownRemaining($registeredEmail, 'forgot_password');
            if ($emailCooldown > 0) {
                if ($request->expectsJson() || $request->ajax()) {
                    return response()->json([
                        'success'    => false,
                        'status'     => 'error',
                        'error'      => 'OTP_RATE_LIMITED',
                        'message'    => "Please wait {$emailCooldown} seconds before requesting another code.",
                        'cooldown'   => $emailCooldown,
                        'retryAfter' => $emailCooldown,
                        'retry_after'=> $emailCooldown,
                    ], 429);
                }
                return back()->withInput()->withErrors([
                    'identifier' => "Please wait {$emailCooldown} seconds before requesting another code."
                ]);
            }
        }

        // ─────────────────────────────────────────
        // Step 6: Verification Succeeded! Create secure recovery session
        // ─────────────────────────────────────────
        $maskedEmail = OtpService::maskEmail($registeredEmail);
        $flowToken   = bin2hex(random_bytes(16));

        session([
            'otp_verified_account' => true,
            'account_verified'     => true,
            'otp_user_id'          => $user->id,
            'otp_account_id'       => $user->student_number ?? $user->employee_id ?? (string) $user->id,
            'otp_email'            => $registeredEmail,
            'otp_masked_email'     => $maskedEmail,
            'otp_flow_token'       => $flowToken,
            'otp_attempts'         => 0,
            'otp_verified_at'      => now()->timestamp,
            'otp_purpose'          => 'forgot_password',
            'otp_identifier'       => $registeredEmail,
        ]);

        // ─────────────────────────────────────────
        // Step 7: Generate and send OTP strictly to the verified registered email
        // ─────────────────────────────────────────
        try {
            $this->otpService->sendOtp($registeredEmail, 'forgot_password', $user->id, $user->name, $requestId);
        } catch (\Exception $e) {
            session()->forget([
                'otp_verified_account',
                'account_verified',
                'otp_user_id',
                'otp_account_id',
                'otp_email',
                'otp_masked_email',
                'otp_flow_token',
                'otp_attempts',
                'otp_verified_at',
                'otp_purpose',
                'otp_identifier',
            ]);

            Log::error("Failed to send forgot password OTP for user [ID: {$user->id}]: " . $e->getMessage(), [
                'exception' => get_class($e),
                'code'      => $e->getCode(),
            ]);

            $errorField = $isDualVerification ? 'email' : 'identifier';

            if ($request->expectsJson() || $request->ajax()) {
                $status = $e->getCode() === 429 ? 429 : 500;
                $cooldownRem = $status === 429 ? Otp::getCooldownRemaining($registeredEmail, 'forgot_password') : 0;
                return response()->json([
                    'success'    => false,
                    'status'     => 'error',
                    'error'      => $status === 429 ? 'OTP_RATE_LIMITED' : 'OTP_SEND_FAILED',
                    'message'    => $status === 429 
                        ? "Please wait {$cooldownRem} seconds before requesting another code." 
                        : 'Unable to send the verification code right now. Please try again later.',
                    'cooldown'   => $cooldownRem,
                    'retryAfter' => $cooldownRem,
                ], $status);
            }
            return back()->withInput()->withErrors([
                $errorField => 'Unable to send the verification code right now. Please try again later.'
            ]);
        }

        if ($request->expectsJson() || $request->ajax()) {
            return response()->json([
                'success'      => true,
                'status'       => 'success',
                'message'      => "We verified your account successfully. Verification code sent to {$maskedEmail}",
                'masked_email' => $maskedEmail,
                'cooldown'     => Otp::COOLDOWN_SECONDS,
                'retryAfter'   => Otp::COOLDOWN_SECONDS,
                'retry_after'  => Otp::COOLDOWN_SECONDS,
            ]);
        }

        return redirect()->route('otp.verify.form', ['purpose' => 'forgot_password'])
                         ->with('account_verified', true)
                         ->with('success', "We verified your account successfully. Verification code sent to {$maskedEmail}");
    }

    // ─────────────────────────────────────────
    // FORGOT PASSWORD — Step 2 & 3: Enter OTP
    // ─────────────────────────────────────────
    public function verifyForm(Request $request)
    {
        $purpose = $request->get('purpose', 'forgot_password');

        // Enforce account verification before accessing OTP form for forgot_password
        if ($purpose === 'forgot_password') {
            if (!session('otp_verified_account') || !session('otp_user_id')) {
                return redirect()->route('otp.forgot.form')
                                 ->withErrors(['account_id' => 'Please verify your account before entering a verification code.']);
            }
        }

        $identifier  = session('otp_identifier') ?? $request->get('identifier', '');
        $maskedEmail = session('otp_masked_email') ?? '';
        return view('auth.otp-verify', compact('purpose', 'identifier', 'maskedEmail'));
    }

    public function verifyOtp(Request $request)
    {
        // Support fallback if otp_digits array was submitted
        if (empty($request->otp) && $request->has('otp_digits')) {
            $digitsInput = $request->input('otp_digits');
            if (is_array($digitsInput)) {
                $flatDigits = array_map(static fn ($d): string => is_scalar($d) ? (string) $d : '', $digitsInput);
                $request->merge(['otp' => implode('', $flatDigits)]);
            } elseif (is_string($digitsInput)) {
                $request->merge(['otp' => $digitsInput]);
            }
        }

        $rawPurpose = $request->input('purpose', session('otp_purpose', 'forgot_password'));
        $purpose = is_scalar($rawPurpose) ? (string) $rawPurpose : 'forgot_password';

        $request->validate([
            'otp'     => 'required|digits:6',
            'purpose' => 'required|in:forgot_password',
        ], [
            'otp.required' => 'The verification code is required.',
            'otp.digits'   => 'The verification code must be exactly 6 digits.',
        ]);

        $rawOtpInput = $request->input('otp', '');
        $otpClean = is_scalar($rawOtpInput) ? trim((string) $rawOtpInput) : '';

        $userId        = session('otp_user_id');
        $verifiedEmail = session('otp_email');

        if (!session('otp_verified_account') || !$userId || !$verifiedEmail) {
            if ($request->expectsJson() || $request->ajax()) {
                return response()->json([
                    'success' => false,
                    'status'  => 'SESSION_EXPIRED',
                    'message' => 'Your session has expired. Please verify your account again.',
                ], 422)->header('Cache-Control', 'private, no-store');
            }

            return redirect()->route('otp.forgot.form')
                             ->withErrors(['account_id' => 'Your session has expired. Please verify your account again.']);
        }

        // Track verify attempts on session to prevent brute force
        $attempts = (int) session('otp_attempts', 0) + 1;
        session(['otp_attempts' => $attempts]);

        if ($attempts > Otp::MAX_VERIFY_ATTEMPTS) {
            Otp::invalidatePrevious($verifiedEmail, 'forgot_password');
            Otp::invalidatePrevious($userId, 'forgot_password');
            session()->forget([
                'otp_verified_account', 'otp_user_id', 'otp_account_id',
                'otp_email', 'otp_masked_email', 'otp_flow_token', 'otp_attempts'
            ]);

            if ($request->expectsJson() || $request->ajax()) {
                return response()->json([
                    'success' => false,
                    'status'  => 'LOCKED',
                    'message' => 'Too many failed verification attempts. Please verify your account again and request a new code.',
                ], 422)->header('Cache-Control', 'private, no-store');
            }

            return redirect()->route('otp.forgot.form')->withErrors([
                'account_id' => 'Too many failed verification attempts. Please verify your account again and request a new code.'
            ]);
        }

        $result = $this->otpService->verifyOtp($verifiedEmail, $otpClean, 'forgot_password', $userId);

        if (!$result['success']) {
            if (($result['status'] ?? null) === 'locked') {
                session()->forget([
                    'otp_verified_account', 'otp_user_id', 'otp_account_id',
                    'otp_email', 'otp_masked_email', 'otp_flow_token', 'otp_attempts'
                ]);
            }

            $remaining = max(0, Otp::MAX_VERIFY_ATTEMPTS - $attempts);
            $msg = $result['message'] . ($remaining > 0 ? " ({$remaining} attempts remaining)" : '');

            if ($request->expectsJson() || $request->ajax()) {
                return response()->json([
                    'success'            => false,
                    'status'             => $result['status'] ?? 'INVALID_OTP',
                    'message'            => $msg,
                    'remaining_attempts' => $remaining,
                ], 422)->header('Cache-Control', 'private, no-store');
            }

            return back()->with('maskedEmail', session('otp_masked_email'))
                         ->withErrors(['otp' => $msg])
                         ->withInput();
        }

        // Verification successful: create secure, single-use, 15-minute reset session bound strictly to verified forgot_password user
        $resetToken = bin2hex(random_bytes(32));
        $expiresAt  = now()->addMinutes(15)->timestamp;

        session([
            'password_reset_token'   => $resetToken,
            'password_reset_user_id' => (int) $userId,
            'password_reset_expires' => $expiresAt,
            'otp_verified_user'      => (int) $userId,
            'otp_purpose'            => 'forgot_password',
        ]);

        // Clean up OTP flow variables so OTP cannot be reused
        session()->forget([
            'otp_verified_account',
            'otp_flow_token',
            'otp_attempts',
        ]);

        if ($request->expectsJson() || $request->ajax()) {
            return response()->json([
                'success'     => true,
                'status'      => 'success',
                'message'     => 'OTP verified successfully.',
                'reset_token' => $resetToken,
            ])->header('Cache-Control', 'private, no-store');
        }

        return redirect()->route('otp.reset.form');
    }

    // ─────────────────────────────────────────
    // FORGOT PASSWORD — Step 4: Set New Password
    // ─────────────────────────────────────────
    public function resetForm()
    {
        $userId     = session('password_reset_user_id');
        $resetToken = session('password_reset_token');
        $expires    = (int) session('password_reset_expires', 0);
        $purpose    = session('otp_purpose');

        if (!$userId || !is_string($resetToken) || $resetToken === '' || $purpose !== 'forgot_password' || $expires <= now()->timestamp) {
            session()->forget(['password_reset_token', 'password_reset_user_id', 'password_reset_expires', 'otp_verified_user', 'otp_purpose']);
            return redirect()->route('otp.forgot.form')
                             ->withErrors(['account_id' => 'Password reset session has expired or is invalid. Please verify your account again.']);
        }

        return response()
            ->view('auth.reset-password', compact('resetToken'))
            ->header('Cache-Control', 'private, no-store, max-age=0');
    }

    public function resetPassword(Request $request)
    {
        $userId       = session('password_reset_user_id');
        $sessionToken = session('password_reset_token');
        $expires      = (int) session('password_reset_expires', 0);
        $purpose      = session('otp_purpose');

        if (!$userId || !is_string($sessionToken) || $sessionToken === '' || $purpose !== 'forgot_password' || $expires <= now()->timestamp) {
            session()->forget(['password_reset_token', 'password_reset_user_id', 'password_reset_expires', 'otp_verified_user', 'otp_purpose']);
            return redirect()->route('otp.forgot.form')
                             ->withErrors(['account_id' => 'Password reset session has expired. Please verify your account again.']);
        }

        // Enforce strict token binding against the single-use reset session
        $rawResetToken = $request->input('reset_token', '');
        $submittedToken = is_scalar($rawResetToken) ? (string) $rawResetToken : '';
        if ($submittedToken === '' || !hash_equals($sessionToken, $submittedToken)) {
            session()->forget(['password_reset_token', 'password_reset_user_id', 'password_reset_expires', 'otp_verified_user', 'otp_purpose']);
            return redirect()->route('otp.forgot.form')
                             ->withErrors(['account_id' => 'Invalid password reset token. Please verify your account again.']);
        }

        $request->validate([
            'password'              => ['required', strong_password_rule(), 'confirmed'],
            'password_confirmation' => 'required',
        ]);

        $user = User::find($userId);
        if (!$user || !$user->isActive()) {
            session()->forget([
                'password_reset_token', 'password_reset_user_id', 'password_reset_expires',
                'otp_verified_user', 'otp_purpose', 'otp_identifier', 'otp_user_id',
                'otp_email', 'otp_masked_email', 'otp_account_id',
            ]);
            return redirect()->route('otp.forgot.form')
                             ->withErrors(['account_id' => 'This account is inactive or unavailable. Please contact an administrator.']);
        }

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

        // Invalidate any remaining unused forgot_password OTPs for this user
        Otp::invalidatePrevious($user->email, 'forgot_password');
        Otp::invalidatePrevious($user->id, 'forgot_password');

        session()->forget([
            'password_reset_token',
            'password_reset_user_id',
            'password_reset_expires',
            'otp_verified_user',
            'otp_purpose',
            'otp_identifier',
            'otp_user_id',
            'otp_email',
            'otp_masked_email',
            'otp_account_id',
        ]);

        $request->session()->regenerate();

        return redirect()->route('login')->with('success', 'Password reset successfully! You can now log in.');
    }

    // ─────────────────────────────────────────
    // CHANGE EMAIL — Send OTP to ANY specified email or current email
    // ─────────────────────────────────────────
    public function sendEmailChangeOtp(Request $request)
    {
        $user = Auth::user();

        // Allow sending OTP directly to any new email address specified by the user, or current email
        $targetEmail = $user->email;
        if ($request->filled('new_email')) {
            $rawNew = is_scalar($request->input('new_email')) ? strtolower(trim((string) $request->input('new_email'))) : '';
            if (!OtpService::isValidGmailFormat($rawNew)) {
                return response()->json([
                    'success'  => false,
                    'status'   => 'error',
                    'category' => 'invalid',
                    'message'  => 'Please enter a valid Gmail address (e.g., username@gmail.com).',
                ], 422);
            }

            if (User::withTrashed()->where('email', $rawNew)->where('id', '!=', $user->id)->exists()) {
                return response()->json([
                    'success'  => false,
                    'status'   => 'error',
                    'category' => 'already_registered',
                    'message'  => 'This Gmail address is already registered. Please sign in or use another email.',
                ], 422);
            }

            $targetEmail = $rawNew;
            session([
                'pending_new_email' => $targetEmail,
                'pending_email_otp_target' => 'new',
            ]);
        } else {
            session()->forget('pending_new_email');
            session(['pending_email_otp_target' => 'current']);
        }

        try {
            $res = $this->otpService->sendOtp($targetEmail, 'change_email', $user->id, $user->name);
            return response()->json([
                'success'      => true,
                'status'       => 'success',
                'category'     => 'sent',
                'message'      => 'Verification code sent to ' . $targetEmail . '.',
                'target_email' => $targetEmail,
                'cooldown'     => $res['cooldown'],
            ]);
        } catch (\Exception $e) {
            $status = $e->getCode() === 429 ? 429 : 422;
            $cooldown = $status === 429 ? Otp::getCooldownRemaining($targetEmail, 'change_email') : 0;
            $category = $status === 429 ? 'rate_limited' : 'unavailable';
            return response()->json([
                'success'  => false,
                'status'   => 'error',
                'category' => $category,
                'message'  => $status === 429
                    ? "Please wait {$cooldown} seconds before requesting another code."
                    : 'Unable to verify this email address. The verification code could not be delivered. Please check that the mailbox exists and can receive email.',
                'cooldown' => $cooldown,
            ], $status);
        }
    }

    /**
     * In-session forgot-password OTP resend from /verify-otp (session already passed step-1 Turnstile).
     */
    public function resendForgotOtp(Request $request)
    {
        if (!session('otp_verified_account') || !session('otp_user_id')) {
            return response()->json([
                'success' => false,
                'status'  => 'error',
                'message' => 'Your password reset session has expired. Please start again.',
            ], 422);
        }

        $user = User::find((int) session('otp_user_id'));
        if (!$user || !$user->isActive() || empty($user->email)) {
            return response()->json([
                'success' => false,
                'status'  => 'error',
                'message' => 'Unable to resend verification code for this account.',
            ], 422);
        }

        $registeredEmail = strtolower(trim((string) $user->email));
        $cooldown = Otp::getCooldownRemaining($registeredEmail, 'forgot_password');
        if ($cooldown > 0) {
            return response()->json([
                'success'     => false,
                'status'      => 'error',
                'error'       => 'OTP_RATE_LIMITED',
                'message'     => "Please wait {$cooldown} seconds before requesting another code.",
                'cooldown'    => $cooldown,
                'retryAfter'  => $cooldown,
                'retry_after' => $cooldown,
            ], 429);
        }

        $requestId = $request->header('X-Request-Id') ?: $request->input('request_id');
        try {
            $this->otpService->sendOtp($registeredEmail, 'forgot_password', $user->id, $user->name, is_string($requestId) ? $requestId : null);
        } catch (\Exception $e) {
            Log::error("Failed to resend forgot password OTP for user [ID: {$user->id}]: " . $e->getMessage());
            $status = $e->getCode() === 429 ? 429 : 500;
            $cooldownRem = $status === 429 ? Otp::getCooldownRemaining($registeredEmail, 'forgot_password') : 0;
            return response()->json([
                'success'    => false,
                'status'     => 'error',
                'error'      => $status === 429 ? 'OTP_RATE_LIMITED' : 'OTP_SEND_FAILED',
                'message'    => $status === 429
                    ? "Please wait {$cooldownRem} seconds before requesting another code."
                    : 'Unable to send the verification code right now. Please try again later.',
                'cooldown'   => $cooldownRem,
                'retryAfter' => $cooldownRem,
            ], $status);
        }

        session(['otp_attempts' => 0]);

        return response()->json([
            'success'      => true,
            'status'       => 'success',
            'message'      => 'A new verification code has been sent.',
            'masked_email' => session('otp_masked_email'),
            'cooldown'     => Otp::COOLDOWN_SECONDS,
            'retryAfter'   => Otp::COOLDOWN_SECONDS,
        ]);
    }

    // ─────────────────────────────────────────
    // CHANGE EMAIL — Verify OTP + save new email
    // ─────────────────────────────────────────
    public function changeEmail(Request $request)
    {
        $newEmail = is_scalar($request->input('new_email')) ? strtolower(trim((string) $request->input('new_email'))) : '';
        $otpClean = is_scalar($request->input('otp')) ? trim((string) $request->input('otp')) : '';
        $currentPassword = is_scalar($request->input('current_password')) ? (string) $request->input('current_password') : '';

        if ($currentPassword === '') {
            return back()->withErrors(['current_password' => 'Please enter your current password to confirm the email change.'])->withInput($request->except('current_password'));
        }

        $user = Auth::user();
        if (!Hash::check($currentPassword, $user->password)) {
            return back()->withErrors(['current_password' => 'Current password is incorrect.'])->withInput($request->except('current_password'));
        }

        if (!OtpService::isValidGmailFormat($newEmail)) {
            return back()->withErrors(['new_email' => 'Please enter a valid Gmail address (e.g., username@gmail.com).'])->withInput($request->except('current_password'));
        }

        if (User::withTrashed()->where('email', $newEmail)->where('id', '!=', $user->id)->exists()) {
            return back()->withErrors(['new_email' => 'This Gmail address is already registered. Please sign in or use another email.'])->withInput($request->except('current_password'));
        }

        if (strlen($otpClean) !== 6 || !ctype_digit($otpClean)) {
            return back()->withErrors(['otp' => 'The verification code must be exactly 6 digits.'])->withInput($request->except('current_password'));
        }

        $pendingTarget = session('pending_email_otp_target');
        $pendingNewEmail = session('pending_new_email');

        // Fail closed: require an active email-change OTP session initiated in this browser session
        // and strictly bind verification to the exact recipient address that received the OTP.
        if (!in_array($pendingTarget, ['current', 'new'], true)) {
            return back()->withErrors(['otp' => 'Please request a verification code first before confirming your email change.'])->withInput($request->except('current_password'));
        }

        if ($pendingTarget === 'current') {
            $currentEmail = strtolower(trim((string) $user->email));
            if ($currentEmail === '') {
                return back()->withErrors(['otp' => 'No current email address is configured. Request a code for your new email address instead.'])->withInput($request->except('current_password'));
            }
            $result = $this->otpService->verifyOtp($currentEmail, $otpClean, 'change_email', $user->id);
        } else {
            if (!is_string($pendingNewEmail) || $pendingNewEmail === '' || !hash_equals($pendingNewEmail, $newEmail)) {
                return back()->withErrors(['new_email' => 'The submitted email does not match the email address that received the verification code.'])->withInput($request->except('current_password'));
            }
            $result = $this->otpService->verifyOtp($newEmail, $otpClean, 'change_email', $user->id);
        }

        if (!$result['success']) {
            return back()->withErrors(['otp' => 'This email address is unverified. ' . $result['message']])->withInput($request->except('current_password'));
        }

        $oldEmail = strtolower(trim((string) $user->email));
        $oldMasked = OtpService::maskEmail($oldEmail);
        try {
            $user->forceFill([
                'email' => $newEmail,
                'email_verified_at' => $pendingTarget === 'current' ? null : now(),
                'remember_token' => \Illuminate\Support\Str::random(60),
            ])->save();
        } catch (\Illuminate\Database\QueryException $e) {
            $sqlState = (string) ($e->errorInfo[0] ?? $e->getCode());
            if (in_array($sqlState, ['23000', '23505'], true)) {
                return back()->withErrors(['new_email' => 'This Gmail address is already registered. Please sign in or use another email.'])->withInput($request->except('current_password'));
            }
            throw $e;
        }

        if ($user->isParent() && $oldEmail !== '') {
            $childIds = $user->children()->pluck('users.id');
            if ($childIds->isNotEmpty()) {
                User::whereIn('id', $childIds)
                    ->where('guardian_email', $oldEmail)
                    ->update(['guardian_email' => $newEmail]);
            }
        }
        $user->tokens()->delete();
        $revokedAt = microtime(true);
        try {
            \Illuminate\Support\Facades\Cache::put("user_session_invalidated_at:{$user->id}", $revokedAt, now()->addDays(7));
            if (config('session.driver') === 'database') {
                $currentSessionId = $request->session()->getId();
                \Illuminate\Support\Facades\DB::table(config('session.table', 'sessions'))
                    ->where('user_id', $user->id)
                    ->where('id', '!=', $currentSessionId)
                    ->delete();
            }
        } catch (\Throwable) {
        }
        session()->forget(['pending_new_email', 'pending_email_otp_target']);
        if ($user->isAdmin()) {
            \App\Http\Middleware\AdminTwoFactor::clear($request);
        }
        $request->session()->regenerate();
        $request->session()->put('auth_session_established_at', $revokedAt + 0.001);

        Log::info('User email address updated', [
            'user_id' => $user->id,
            'old_email_masked' => $oldMasked,
            'new_email_masked' => OtpService::maskEmail($newEmail),
        ]);

        return redirect()->route($this->roleRedirect())->with('success', 'Email address updated successfully!');
    }

    // ─────────────────────────────────────────
    // CHANGE PASSWORD — Send OTP to email
    // ─────────────────────────────────────────
    public function sendChangeOtp(Request $request)
    {
        $user = Auth::user();

        try {
            $res = $this->otpService->sendOtp($user->email, 'change_password', $user->id, $user->name);
            return response()->json([
                'success'  => true,
                'message'  => 'Verification code sent to your registered email.',
                'cooldown' => $res['cooldown'],
            ]);
        } catch (\Exception $e) {
            $status = $e->getCode() === 429 ? 429 : 500;
            $cooldown = $status === 429 ? Otp::getCooldownRemaining($user->email, 'change_password') : 0;
            if ($status !== 429) {
                Log::error('Failed to send change-password OTP', [
                    'user_id' => $user->id,
                    'exception' => get_class($e),
                    'message' => $e->getMessage(),
                ]);
            }
            return response()->json([
                'success'  => false,
                'message'  => $status === 429
                    ? "Please wait {$cooldown} seconds before requesting another code."
                    : 'Unable to send verification code. Please try again.',
                'cooldown' => $cooldown,
            ], $status);
        }
    }

    // ─────────────────────────────────────────
    // CHANGE PASSWORD — Verify OTP + save
    // ─────────────────────────────────────────
    public function changePassword(Request $request)
    {
        $request->validate([
            'otp'                   => 'required|digits:6',
            'password'              => ['required', strong_password_rule(), 'confirmed'],
            'password_confirmation' => 'required',
        ]);

        $user = Auth::user();
        $otpClean = trim((string) $request->otp);

        $result = $this->otpService->verifyOtp($user->email, $otpClean, 'change_password', $user->id);

        if (!$result['success']) {
            return back()->withErrors(['otp' => $result['message']])->withInput($request->except('password', 'password_confirmation'));
        }

        $user->forceFill([
            'password' => Hash::make($request->password),
            'must_change_password' => false,
            'remember_token' => \Illuminate\Support\Str::random(60),
        ])->save();
        $user->tokens()->delete();
        if ($user->isAdmin()) {
            \App\Http\Middleware\AdminTwoFactor::clear($request);
        }
        $request->session()->regenerate();
        $revokedAt = microtime(true);
        try {
            \Illuminate\Support\Facades\Cache::put("user_session_invalidated_at:{$user->id}", $revokedAt, now()->addDays(7));
            if (config('session.driver') === 'database') {
                \Illuminate\Support\Facades\DB::table(config('session.table', 'sessions'))
                    ->where('user_id', $user->id)
                    ->where('id', '!=', $request->session()->getId())
                    ->delete();
            }
        } catch (\Throwable) {
        }
        $request->session()->put('auth_session_established_at', $revokedAt + 0.001);
        $user->rememberStarterPasswordStatus(User::isSharedStarterPlaintext((string) $request->password), $request);

        return redirect()->route($this->roleRedirect())->with('success', 'Password changed successfully!');
    }

    // ─────────────────────────────────────────
    // TEACHER CHANGE PASSWORD — Send OTP to email
    // (delegates to sendChangeOtp after role check)
    // ─────────────────────────────────────────
    public function sendTeacherChangeOtp(Request $request)
    {
        $user = Auth::user();

        if ($user->role !== 'teacher') {
            return response()->json(['success' => false, 'message' => 'Unauthorized.'], 403);
        }

        return $this->sendChangeOtp($request);
    }

    // ─────────────────────────────────────────
    // TEACHER CHANGE PASSWORD — Verify OTP + save
    // ─────────────────────────────────────────
    public function changeTeacherPassword(Request $request)
    {
        $request->validate([
            'otp'                   => 'required|digits:6',
            'password'              => ['required', strong_password_rule(), 'confirmed'],
            'password_confirmation' => 'required',
        ]);

        $user = Auth::user();

        if ($user->role !== 'teacher') {
            return back()->withErrors(['error' => 'Unauthorized.'])->withInput($request->except('password', 'password_confirmation'));
        }

        $result = $this->otpService->verifyOtp($user->email, $request->otp, 'change_password', $user->id);

        if (!$result['success']) {
            return back()->withErrors(['otp' => $result['message']])->withInput($request->except('password', 'password_confirmation'));
        }

        $user->forceFill([
            'password' => Hash::make($request->password),
            'must_change_password' => false,
            'remember_token' => \Illuminate\Support\Str::random(60),
        ])->save();
        $user->tokens()->delete();
        if ($user->isAdmin()) {
            \App\Http\Middleware\AdminTwoFactor::clear($request);
        }
        $request->session()->regenerate();
        $revokedAt = microtime(true);
        try {
            \Illuminate\Support\Facades\Cache::put("user_session_invalidated_at:{$user->id}", $revokedAt, now()->addDays(7));
            if (config('session.driver') === 'database') {
                \Illuminate\Support\Facades\DB::table(config('session.table', 'sessions'))
                    ->where('user_id', $user->id)
                    ->where('id', '!=', $request->session()->getId())
                    ->delete();
            }
        } catch (\Throwable) {
        }
        $request->session()->put('auth_session_established_at', $revokedAt + 0.001);
        $user->rememberStarterPasswordStatus(User::isSharedStarterPlaintext((string) $request->password), $request);

        return redirect()->route('teacher.profile')->with('success', 'Password changed successfully!');
    }
}
