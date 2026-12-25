<?php

namespace App\Http\Controllers;

use App\Models\NativeBiometricCredential;
use App\Models\User;
use App\Services\AccountLockoutService;
use App\Services\DeviceUsageService;
use App\Services\NativeBiometricAuthService;
use App\Support\SettingsNavigation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class NativeBiometricAuthController extends Controller
{
    public function __construct(private NativeBiometricAuthService $service)
    {
    }

    public function registerChallenge(Request $request): JsonResponse
    {
        $data = $request->validate([
            'device_id' => ['required', 'string', 'min:4', 'max:128'],
            'purpose' => ['nullable', 'in:register,replace'],
        ]);

        $defaultPurpose = $request->routeIs('*.replace.challenge')
            ? NativeBiometricAuthService::PURPOSE_REPLACE
            : NativeBiometricAuthService::PURPOSE_REGISTER;
        $purpose = $data['purpose'] ?? $defaultPurpose;
        $challenge = $this->service->issueChallenge(
            $request->user(),
            $data['device_id'],
            $purpose
        );

        return $this->json(['success' => true] + $challenge);
    }

    public function register(Request $request): JsonResponse
    {
        return $this->handleRegistration($request, NativeBiometricAuthService::PURPOSE_REGISTER);
    }

    public function replace(Request $request): JsonResponse
    {
        return $this->handleRegistration($request, NativeBiometricAuthService::PURPOSE_REPLACE);
    }

    private function handleRegistration(Request $request, string $purpose): JsonResponse
    {
        // Reject boolean-flag spoofing attempts that omit cryptographic proof.
        if (!$request->filled('signature') || !$request->filled('public_key') || !$request->filled('challenge')) {
            return $this->json([
                'success' => false,
                'code' => 'CRYPTOGRAPHIC_PROOF_REQUIRED',
                'message' => 'A hardware-signed challenge and EC P-256 public key are required. Boolean biometric flags are never trusted.',
            ], 422);
        }

        $data = $request->validate([
            'device_id' => ['required', 'string', 'min:4', 'max:128'],
            'device_name' => ['required', 'string', 'min:1', 'max:100'],
            'platform' => ['required', 'string', 'max:24'],
            'auth_modality' => ['required', 'string', 'max:32'],
            'modality_evidence' => ['required', 'string', 'max:80'],
            'hardware_backed' => ['required', 'boolean'],
            'public_key' => ['required', 'string', 'max:2048'],
            'challenge' => ['required', 'string', 'size:64'],
            'signature' => ['required', 'string', 'max:512'],
            'attestation' => ['nullable', 'array'],
        ]);

        $result = $this->service->registerOrReplaceCredential($request->user(), $data, $purpose);
        if (!$result['ok']) {
            return $this->json([
                'success' => false,
                'code' => $result['code'],
                'message' => $result['message'],
            ], $result['status']);
        }

        return $this->json([
            'success' => true,
            'code' => $result['code'],
            'message' => $result['message'],
            'credential' => $result['credential']->toSafeArray(),
        ]);
    }

    public function devices(Request $request): JsonResponse
    {
        $devices = NativeBiometricCredential::active()
            ->where('user_id', $request->user()->getAuthIdentifier())
            ->orderByDesc('last_used_at')
            ->orderByDesc('created_at')
            ->get()
            ->map(fn (NativeBiometricCredential $c): array => $c->toSafeArray())
            ->values();

        return $this->json(['success' => true, 'devices' => $devices]);
    }

    public function revoke(Request $request, string $credential): JsonResponse
    {
        $reason = is_string($request->input('reason')) && $request->input('reason') !== '' ? $request->input('reason') : 'user_revoked';
        if (!$this->service->revokeCredential($request->user(), $credential, $reason)) {
            return $this->json([
                'success' => false,
                'code' => 'CREDENTIAL_NOT_FOUND',
                'message' => 'Registered biometric device credential not found.',
            ], 404);
        }

        return $this->json([
            'success' => true,
            'code' => 'CREDENTIAL_REVOKED',
            'message' => 'Device biometric credential revoked successfully.',
        ]);
    }

    public function loginChallenge(Request $request, AccountLockoutService $lockout): JsonResponse
    {
        $data = $request->validate([
            'identifier' => ['required', 'string', 'max:255'],
            'device_id' => ['required', 'string', 'min:4', 'max:128'],
            'require_fingerprint_only' => ['nullable', 'boolean'],
        ]);

        $identifier = trim($data['identifier']);
        $user = User::findByIdentifierForRequest($request, $identifier, false);

        if ($lockout->isAccountLocked($identifier)
            || ($user && $lockout->isUserLocked($user))) {
            return $this->json([
                'success' => false,
                'code' => 'ACCOUNT_LOCKED',
                'message' => 'Too many failed sign-in attempts. Please wait before trying again.',
            ], 429);
        }

        $requireFp = (bool) ($data['require_fingerprint_only'] ?? false);
        $credential = ($user && $user->isActive())
            ? NativeBiometricCredential::active()
                ->where('user_id', $user->getAuthIdentifier())
                ->where('device_id', trim($data['device_id']))
                ->when($requireFp, fn ($q) => $q->where('auth_modality', NativeBiometricCredential::MODALITY_FINGERPRINT_ONLY))
                ->latest('created_at')
                ->first()
            : null;

        // Avoid enumerating accounts vs unregistered devices.
        if (!$user || !$user->isActive() || !$credential) {
            return $this->json([
                'success' => false,
                'code' => 'BIOMETRIC_CREDENTIAL_UNAVAILABLE',
                'message' => $requireFp
                    ? 'Fingerprint-only authentication is not registered for this account on this device. Sign in with your password instead.'
                    : 'No registered biometric credential is available for this account on this device. Sign in with your password instead.',
            ], 404);
        }

        $challenge = $this->service->issueChallenge(
            $user,
            $data['device_id'],
            NativeBiometricAuthService::PURPOSE_LOGIN,
            $credential->id
        );

        return $this->json([
            'success' => true,
            'auth_modality' => $credential->auth_modality,
            'platform' => $credential->platform,
        ] + $challenge);
    }

    public function login(Request $request, AccountLockoutService $lockout): JsonResponse
    {
        // Strictly reject boolean-flag login bypasses.
        if (!$request->filled('signature') || !$request->filled('challenge') || !$request->filled('credential_id')) {
            return $this->json([
                'success' => false,
                'code' => 'CRYPTOGRAPHIC_PROOF_REQUIRED',
                'message' => 'Cryptographic signature over a server-issued challenge is required. Frontend verification flags are not accepted.',
            ], 422);
        }

        $data = $request->validate([
            'identifier' => ['required', 'string', 'max:255'],
            'device_id' => ['required', 'string', 'min:4', 'max:128'],
            'credential_id' => ['required', 'uuid'],
            'challenge' => ['required', 'string', 'size:64'],
            'signature' => ['required', 'string', 'max:512'],
            'require_fingerprint_only' => ['nullable', 'boolean'],
        ]);

        $identifier = trim($data['identifier']);
        $user = User::findByIdentifierForRequest($request, $identifier, false);
        if (!$user) {
            $lockout->recordFailedAttempt($identifier, (string) $request->ip());
            return $this->json([
                'success' => false,
                'code' => 'INVALID_CREDENTIALS',
                'message' => 'Biometric authentication could not be verified.',
            ], 401);
        }

        if ($lockout->isAccountLocked($identifier) || $lockout->isUserLocked($user)) {
            return $this->json([
                'success' => false,
                'code' => 'ACCOUNT_LOCKED',
                'message' => 'Too many failed sign-in attempts. Please wait before trying again.',
            ], 429);
        }

        $verified = $this->service->verifySignedChallenge(
            $user,
            $data['device_id'],
            $data['credential_id'],
            $data['challenge'],
            $data['signature'],
            NativeBiometricAuthService::PURPOSE_LOGIN,
            (bool) ($data['require_fingerprint_only'] ?? false)
        );

        if (!$verified['ok']) {
            $lockout->recordFailedAttemptForUser($user, $identifier, (string) $request->ip());
            return $this->json([
                'success' => false,
                'code' => $verified['code'],
                'message' => $verified['message'],
            ], $verified['status']);
        }

        $lockout->clearForUser($user, $identifier);
        $credential = $verified['credential'];

        // API login issues a scoped Sanctum token; web login issues a regenerated Laravel session.
        if ($request->is('api/*')) {
            $token = $user->createToken(
                'native-biometric-' . $credential->platform,
                ['mobile-app', 'biometric:' . $credential->auth_modality]
            )->plainTextToken;

            return $this->json([
                'success' => true,
                'token' => $token,
                'auth_modality' => $credential->auth_modality,
                'modality_label' => $credential->isFingerprintOnly()
                    ? 'Fingerprint Verification'
                    : 'Device Biometric Verification',
                'guarantees_fingerprint' => $credential->isFingerprintOnly(),
                'credential_id' => $credential->id,
                'user' => [
                    'id' => $user->id,
                    'name' => $user->name,
                    'role' => $user->role,
                    'student_number' => $user->student_number,
                ],
            ]);
        }

        app(DeviceUsageService::class)->login($request, $user);
        $request->session()->regenerate();
        $request->session()->put('user_role', $user->role);
        $request->session()->put('login_timestamp', now());
        $request->session()->put('auth_modality', $credential->auth_modality);

        $redirect = $user->ensurePasswordChangeRequired()
            ? route('password.change.form')
            : ($user->isAdmin()
                ? route('admin.2fa.form')
                : SettingsNavigation::dashboardUrl($user));

        return $this->json([
            'success' => true,
            'auth_modality' => $credential->auth_modality,
            'modality_label' => $credential->isFingerprintOnly()
                ? 'Fingerprint Verification'
                : 'Device Biometric Verification',
            'guarantees_fingerprint' => $credential->isFingerprintOnly(),
            'credential_id' => $credential->id,
            'redirect' => $redirect,
            'dashboard_url' => $redirect,
        ]);
    }

    public function attendanceChallenge(Request $request): JsonResponse
    {
        $data = $request->validate([
            'device_id' => ['required', 'string', 'min:4', 'max:128'],
            'require_fingerprint_only' => ['nullable', 'boolean'],
        ]);

        $user = $request->user();
        $requireFp = (bool) ($data['require_fingerprint_only'] ?? false);

        $credential = NativeBiometricCredential::active()
            ->where('user_id', $user->getAuthIdentifier())
            ->where('device_id', trim($data['device_id']))
            ->when($requireFp, fn ($q) => $q->where('auth_modality', NativeBiometricCredential::MODALITY_FINGERPRINT_ONLY))
            ->latest('created_at')
            ->first();

        if (!$credential) {
            return $this->json([
                'success' => false,
                'code' => 'BIOMETRIC_CREDENTIAL_UNAVAILABLE',
                'message' => $requireFp
                    ? 'No verified fingerprint-only credential is registered on this device.'
                    : 'No native biometric credential is registered on this device.',
            ], 404);
        }

        $challenge = $this->service->issueChallenge(
            $user,
            $data['device_id'],
            NativeBiometricAuthService::PURPOSE_ATTENDANCE,
            $credential->id
        );

        return $this->json([
            'success' => true,
            'auth_modality' => $credential->auth_modality,
        ] + $challenge);
    }

    public function attendanceVerify(Request $request): JsonResponse
    {
        if (!$request->filled('signature') || !$request->filled('challenge') || !$request->filled('credential_id')) {
            return $this->json([
                'success' => false,
                'code' => 'CRYPTOGRAPHIC_PROOF_REQUIRED',
                'message' => 'Cryptographic signature over a server-issued attendance challenge is required.',
            ], 422);
        }

        $data = $request->validate([
            'device_id' => ['required', 'string', 'min:4', 'max:128'],
            'credential_id' => ['required', 'uuid'],
            'challenge' => ['required', 'string', 'size:64'],
            'signature' => ['required', 'string', 'max:512'],
            'require_fingerprint_only' => ['nullable', 'boolean'],
        ]);

        $verified = $this->service->verifySignedChallenge(
            $request->user(),
            $data['device_id'],
            $data['credential_id'],
            $data['challenge'],
            $data['signature'],
            NativeBiometricAuthService::PURPOSE_ATTENDANCE,
            (bool) ($data['require_fingerprint_only'] ?? false)
        );

        if (!$verified['ok']) {
            return $this->json([
                'success' => false,
                'code' => $verified['code'],
                'message' => $verified['message'],
            ], $verified['status']);
        }

        return $this->json([
            'success' => true,
            'code' => 'ATTENDANCE_BIOMETRIC_VERIFIED',
            'auth_modality' => $verified['credential']->auth_modality,
            'credential_id' => $verified['credential']->id,
        ]);
    }

    private function json(array $payload, int $status = 200): JsonResponse
    {
        return response()->json($payload, $status)->header('Cache-Control', 'private, no-store, max-age=0');
    }
}
