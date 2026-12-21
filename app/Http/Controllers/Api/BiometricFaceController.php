<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\AccountLockoutService;
use App\Services\Biometric\BiometricErrorCode;
use App\Services\Biometric\FaceBiometricOrchestrator;
use App\Services\DeviceUsageService;
use App\Services\FaceAttendanceConsent;
use App\Services\FaceVerificationAttemptLimiter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Centralized Face Biometric API controller implementing the unified endpoints:
 *   POST   /api/biometrics/face/enroll/session
 *   POST   /api/biometrics/face/enroll/complete
 *   GET    /api/biometrics/face/enroll/status
 *   POST   /api/biometrics/face/verify/session
 *   POST   /api/biometrics/face/verify/complete
 *   POST   /api/biometrics/face/session/cancel
 *   DELETE /api/biometrics/face/enrollment
 */
class BiometricFaceController extends Controller
{
    public function __construct(private FaceBiometricOrchestrator $orchestrator)
    {
    }

    public function createEnrollSession(Request $request): JsonResponse
    {
        $user = $request->user();
        if (!$user || !($user->isStudent() || $user->isTeacher()) || !$user->isActive()) {
            return $this->json(BiometricErrorCode::payload(BiometricErrorCode::LIVENESS_SESSION_MISMATCH, 'Face registration is restricted to active student and teacher accounts.'), 403);
        }

        $validated = $request->validate([
            'user_id' => ['prohibited'],
            'student_id' => ['prohibited'],
            'faceVerified' => ['prohibited'],
            'face_verified' => ['prohibited'],
            'consent_accepted' => ['nullable', 'boolean'],
            'adult_confirmed' => ['nullable', 'boolean'],
            'replace_existing' => ['nullable', 'boolean'],
            'sample_hashes' => ['nullable', 'array', 'max:3'],
            'sample_hashes.*' => ['string', 'size:64', 'regex:/^[a-fA-F0-9]{64}$/'],
        ]);

        $outcome = $this->orchestrator->createEnrollmentSession($user, $request, $validated);

        return $this->json($outcome['body'], $outcome['status']);
    }

    public function completeEnroll(Request $request): JsonResponse
    {
        $user = $request->user();
        if (!$user || !($user->isStudent() || $user->isTeacher()) || !$user->isActive()) {
            return $this->json(BiometricErrorCode::payload(BiometricErrorCode::LIVENESS_SESSION_MISMATCH, 'Unauthorized enrollment request.'), 403);
        }

        // Explicitly forbid frontend trust booleans or client-supplied similarity percentages.
        $validated = $request->validate([
            'user_id' => ['prohibited'],
            'student_id' => ['prohibited'],
            'faceVerified' => ['prohibited'],
            'face_verified' => ['prohibited'],
            'liveness_passed' => ['prohibited'],
            'similarity' => ['prohibited'],
            'session_id' => ['required', 'string', 'max:64'],
            'provider_session_id' => ['nullable', 'string', 'max:191'],
            'face_scan' => ['nullable', 'string', 'max:6000000'],
            'audit_trail_image' => ['nullable', 'string', 'max:3000000'],
            'low_quality_audit_trail_image' => ['nullable', 'string', 'max:1000000'],
            'client_user_agent' => ['nullable', 'string', 'max:512'],
            'sample_images' => ['nullable', 'array', 'max:3'],
            'sample_images.*' => ['string', 'max:3000000'],
            'face_images' => ['nullable', 'array', 'size:3'],
            'face_images.*' => ['image', 'mimes:jpeg,jpg', 'max:2048'],
        ]);

        $outcome = $this->orchestrator->completeEnrollment($user, $request, $validated);

        return $this->json($outcome['body'], $outcome['status']);
    }

    public function enrollStatus(Request $request): JsonResponse
    {
        $user = $request->user();
        if (!$user || !$user->isActive()) {
            return $this->json(BiometricErrorCode::payload(BiometricErrorCode::LIVENESS_SESSION_MISMATCH, 'Unauthorized.'), 401);
        }

        return $this->json($this->orchestrator->enrollmentStatus($user, $request), 200);
    }

    public function createVerifySession(Request $request, AccountLockoutService $lockout): JsonResponse
    {
        $validated = $request->validate([
            'faceVerified' => ['prohibited'],
            'face_verified' => ['prohibited'],
            'identifier' => ['nullable', 'string', 'max:255'],
            'student_number' => ['nullable', 'string', 'max:255'],
            'email' => ['nullable', 'string', 'max:255'],
            'purpose' => ['nullable', 'string', 'in:verify_login,verify_attendance,verify_device_auth'],
        ]);

        $purpose = (string) ($validated['purpose'] ?? 'verify_login');
        [$user, $errorResponse] = $this->resolveVerificationUser($request, $lockout, $purpose);
        if ($errorResponse !== null) {
            return $errorResponse;
        }

        $limiter = app(FaceVerificationAttemptLimiter::class);
        if ($limiter->isLocked($user, 0)) {
            return $this->json([
                'success' => false,
                'code' => 'FACE_ATTEMPTS_EXHAUSTED',
                'error_code' => BiometricErrorCode::LIVENESS_VERIFICATION_FAILED,
                'retryable' => false,
                'message' => 'Too many unsuccessful face checks. Wait before retrying or sign in with your password.',
            ], 429)->header('Retry-After', (string) max(1, $limiter->secondsUntilRetry($user, 0)));
        }

        $outcome = $this->orchestrator->createVerificationSession($user, $request, $purpose);

        return $this->json($outcome['body'], $outcome['status']);
    }

    public function completeVerify(Request $request, AccountLockoutService $lockout): JsonResponse
    {
        $validated = $request->validate([
            'faceVerified' => ['prohibited'],
            'face_verified' => ['prohibited'],
            'liveness_passed' => ['prohibited'],
            'similarity' => ['prohibited'],
            'session_id' => ['required', 'string', 'max:64'],
            'provider_session_id' => ['nullable', 'string', 'max:191'],
            'purpose' => ['nullable', 'string', 'in:verify_login,verify_attendance,verify_device_auth'],
            'identifier' => ['nullable', 'string', 'max:255'],
            'student_number' => ['nullable', 'string', 'max:255'],
            'email' => ['nullable', 'string', 'max:255'],
            'face_scan' => ['nullable', 'string', 'max:6000000'],
            'audit_trail_image' => ['nullable', 'string', 'max:3000000'],
            'low_quality_audit_trail_image' => ['nullable', 'string', 'max:1000000'],
            'client_user_agent' => ['nullable', 'string', 'max:512'],
            'live_frames' => ['nullable', 'array', 'max:5'],
            'live_frames.*' => ['string', 'max:300000'],
            'qr_token' => ['nullable', 'string', 'max:512'],
        ]);

        $purpose = (string) ($validated['purpose'] ?? 'verify_login');
        [$user, $errorResponse, $identifier] = $this->resolveVerificationUser($request, $lockout, $purpose);
        if ($errorResponse !== null) {
            return $errorResponse;
        }

        $limiter = app(FaceVerificationAttemptLimiter::class);
        if ($limiter->isLocked($user, 0)) {
            return $this->json([
                'success' => false,
                'code' => 'FACE_ATTEMPTS_EXHAUSTED',
                'error_code' => BiometricErrorCode::LIVENESS_VERIFICATION_FAILED,
                'retryable' => false,
                'message' => 'Too many unsuccessful face checks. Wait before retrying or sign in with your password.',
            ], 429)->header('Retry-After', (string) max(1, $limiter->secondsUntilRetry($user, 0)));
        }

        $outcome = $this->orchestrator->completeVerification($user, $request, $validated, $purpose);

        if (!$outcome['verified']) {
            $errCode = (string) ($outcome['body']['error_code'] ?? BiometricErrorCode::LIVENESS_VERIFICATION_FAILED);
            if (!in_array($errCode, [BiometricErrorCode::LIVENESS_SESSION_CREATION_FAILED, BiometricErrorCode::LIVENESS_NETWORK_TIMEOUT], true)) {
                $limiter->recordFailure($user, 0);
                if ($purpose === 'verify_login') {
                    $attempt = $lockout->recordFailedAttemptForUser($user, $identifier, (string) $request->ip());
                    if ($attempt['locked']) {
                        return $this->json([
                            'success' => false,
                            'code' => 'ACCOUNT_LOCKED',
                            'error_code' => BiometricErrorCode::LIVENESS_VERIFICATION_FAILED,
                            'retryable' => false,
                            'message' => 'Too many unsuccessful attempts. Please wait before trying again.',
                        ], 429)->header('Retry-After', (string) max(1, $attempt['lockout_seconds']));
                    }
                }
            }

            return $this->json($outcome['body'], $outcome['status']);
        }

        $limiter->clear($user, 0);
        $body = $outcome['body'];

        // Complete authenticated login only AFTER all backend liveness + matching checks pass.
        if ($purpose === 'verify_login' && $request->hasSession()) {
            $lockout->clearForUser($user, $identifier);
            app(DeviceUsageService::class)->login($request, $user);
            $request->session()->put('user_role', $user->role);
            $request->session()->put('login_timestamp', now()->toString());
            $redirectUrl = $this->redirectTarget($user, $validated['qr_token'] ?? null);
            $body['user'] = [
                'id' => $user->id,
                'name' => $user->name,
                'role' => $user->role,
                'identifier' => $user->student_number ?? $user->email,
            ];
            $body['role'] = $user->role;
            $body['redirect'] = $redirectUrl;
            $body['dashboard_url'] = $redirectUrl;
        }

        return $this->json($body, 200);
    }

    public function cancelSession(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'session_id' => ['required', 'string', 'max:64'],
            'identifier' => ['nullable', 'string', 'max:255'],
        ]);

        $user = $request->user();
        if (!$user && !empty($validated['identifier'])) {
            $user = User::findByIdentifier(trim((string) $validated['identifier']));
        }
        if (!$user) {
            return $this->json(['success' => true, 'session_id' => $validated['session_id'], 'status' => 'cancelled'], 200);
        }

        $outcome = $this->orchestrator->cancelSession($user, $request, (string) $validated['session_id']);

        return $this->json($outcome['body'], $outcome['status']);
    }

    public function deleteEnrollment(Request $request): JsonResponse
    {
        $user = $request->user();
        if (!$user || !($user->isStudent() || $user->isTeacher()) || !$user->isActive()) {
            return $this->json(BiometricErrorCode::payload(BiometricErrorCode::LIVENESS_SESSION_MISMATCH, 'Unauthorized.'), 403);
        }

        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:120'],
        ]);

        $outcome = $this->orchestrator->revokeEnrollment($user, $request, (string) ($validated['reason'] ?? 'user_revoked'));

        return $this->json($outcome['body'], $outcome['status']);
    }

    /** @return array{0: ?User, 1: ?JsonResponse, 2: string} */
    private function resolveVerificationUser(Request $request, AccountLockoutService $lockout, string $purpose): array
    {
        $ip = (string) $request->ip();
        if ($request->user()) {
            $authUser = $request->user();
            if (!$authUser->isActive()) {
                return [null, $this->json(BiometricErrorCode::payload(BiometricErrorCode::LIVENESS_SESSION_MISMATCH, 'Account is inactive.'), 403), ''];
            }
            return [$authUser, null, (string) ($authUser->student_number ?? $authUser->email ?? '')];
        }

        if ($purpose !== 'verify_login') {
            return [null, $this->json(BiometricErrorCode::payload(BiometricErrorCode::LIVENESS_SESSION_MISMATCH, 'Authentication required.'), 401), ''];
        }

        $identifier = '';
        foreach (['identifier', 'student_number', 'email'] as $field) {
            $val = $request->input($field);
            if (is_scalar($val) && trim((string) $val) !== '') {
                $identifier = trim((string) $val);
                break;
            }
        }
        if ($identifier === '') {
            return [null, $this->json([
                'success' => false,
                'code' => 'IDENTIFIER_REQUIRED',
                'error_code' => BiometricErrorCode::LIVENESS_SESSION_MISMATCH,
                'retryable' => true,
                'message' => 'Enter your student number or email first to verify your face.',
            ], 422), ''];
        }

        if ($lockout->isLocked($identifier, $ip)) {
            return [null, $this->json([
                'success' => false,
                'code' => 'ACCOUNT_LOCKED',
                'error_code' => BiometricErrorCode::LIVENESS_VERIFICATION_FAILED,
                'retryable' => false,
                'message' => 'Too many unsuccessful attempts. Please wait before trying again.',
            ], 429)->header('Retry-After', (string) max(1, $lockout->getRemainingSeconds($identifier, $ip))), $identifier];
        }

        $user = User::findByIdentifier($identifier);
        if (!$user || !$user->isActive() || ($user->isStudent() && !app(FaceAttendanceConsent::class)->approved($user))) {
            return [null, $this->json([
                'success' => false,
                'code' => 'FACE_LOGIN_UNAVAILABLE',
                'error_code' => BiometricErrorCode::FACE_MATCH_FAILED,
                'retryable' => false,
                'message' => 'No registered face profile was found for those sign-in details. Sign in with your password and register your face in Settings.',
            ], 404), $identifier];
        }

        if ($lockout->isUserLocked($user)) {
            return [null, $this->json([
                'success' => false,
                'code' => 'ACCOUNT_LOCKED',
                'error_code' => BiometricErrorCode::LIVENESS_VERIFICATION_FAILED,
                'retryable' => false,
                'message' => 'Too many unsuccessful attempts. Please wait before trying again.',
            ], 429), $identifier];
        }

        return [$user, null, $identifier];
    }

    private function redirectTarget(User $user, ?string $qrToken): string
    {
        if ($user->ensurePasswordChangeRequired()) {
            return route('password.change.form');
        }
        if ($user->isAdmin()) {
            return route('admin.2fa.form');
        }
        if ($user->isTeacher()) {
            return route('teacher.dashboard');
        }
        if ($user->isParent()) {
            return route('parent.dashboard');
        }
        $clean = is_string($qrToken) ? trim($qrToken) : '';
        if ($user->isStudent() && $clean !== '') {
            return route('qr.scan', ['token' => $clean]);
        }

        return route('home');
    }

    private function json(array $payload, int $status): JsonResponse
    {
        return response()->json($payload, $status)->header('Cache-Control', 'private, no-store, max-age=0');
    }
}
