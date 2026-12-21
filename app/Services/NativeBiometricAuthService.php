<?php

namespace App\Services;

use App\Models\NativeBiometricCredential;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Centralized challenge-response biometric authentication service for Android and iOS native apps.
 *
 * Security invariants:
 * - Never trusts frontend boolean flags ("verified", "authenticated", "fingerprint_matched").
 * - Enforces single-use, short-lived challenges bound to account, device, and purpose.
 * - Requires ECDSA-SHA256 (P-256) proof signed by a hardware/Keychain biometric-protected private key.
 * - Strictly separates genuine fingerprint-only authentication from generic device biometric,
 *   WebAuthn device passkey, and password authentication.
 */
class NativeBiometricAuthService
{
    public const PURPOSE_REGISTER = 'register';
    public const PURPOSE_REPLACE = 'replace';
    public const PURPOSE_LOGIN = 'login';
    public const PURPOSE_ATTENDANCE = 'attendance_verify';

    private const ALLOWED_PURPOSES = [
        self::PURPOSE_REGISTER,
        self::PURPOSE_REPLACE,
        self::PURPOSE_LOGIN,
        self::PURPOSE_ATTENDANCE,
    ];

    private const ALLOWED_FINGERPRINT_EVIDENCE = [
        'android' => [
            NativeBiometricCredential::EVIDENCE_ANDROID_DEDICATED_FINGERPRINT,
            NativeBiometricCredential::EVIDENCE_ANDROID_VENDOR_FINGERPRINT,
        ],
        'ios' => [
            NativeBiometricCredential::EVIDENCE_IOS_TOUCH_ID,
        ],
    ];

    private const ALLOWED_GENERIC_EVIDENCE = [
        'android' => [
            NativeBiometricCredential::EVIDENCE_ANDROID_BIOMETRIC_STRONG,
        ],
        'ios' => [
            NativeBiometricCredential::EVIDENCE_IOS_FACE_ID,
        ],
    ];

    /**
     * Validate platform capability evidence before allowing fingerprint-only registration.
     *
     * @param  array<string, mixed>  $attestation
     * @return array{ok: bool, code: string, message: string}
     */
    public function validateModalityPolicy(
        string $platform,
        string $authModality,
        string $modalityEvidence,
        bool $hardwareBacked,
        array $attestation = []
    ): array {
        $platform = strtolower(trim($platform));
        if (!in_array($platform, ['android', 'ios'], true)) {
            return [
                'ok' => false,
                'code' => 'MODALITY_PLATFORM_UNSUPPORTED',
                'message' => 'Native fingerprint-only authentication is only supported on verified Android and iOS native apps. Use Device Passkey Verification on web browsers.',
            ];
        }

        if (!in_array($authModality, [
            NativeBiometricCredential::MODALITY_FINGERPRINT_ONLY,
            NativeBiometricCredential::MODALITY_DEVICE_BIOMETRIC,
        ], true)) {
            return [
                'ok' => false,
                'code' => 'INVALID_MODALITY',
                'message' => 'Unsupported biometric modality requested.',
            ];
        }

        if ($authModality === NativeBiometricCredential::MODALITY_FINGERPRINT_ONLY) {
            if ($modalityEvidence === 'android_fingerprint_manager') {
                return [
                    'ok' => false,
                    'code' => 'DEPRECATED_API_REJECTED',
                    'message' => 'Deprecated FingerprintManager authentication is not accepted. Use modern Android BiometricPrompt with hardware-backed Keystore keys.',
                ];
            }

            $allowed = self::ALLOWED_FINGERPRINT_EVIDENCE[$platform] ?? [];
            if (!in_array($modalityEvidence, $allowed, true)) {
                return [
                    'ok' => false,
                    'code' => 'FINGERPRINT_MODALITY_NOT_GUARANTEED',
                    'message' => $platform === 'ios'
                        ? 'Fingerprint-only authentication requires an iOS Touch ID device. Face ID-only devices cannot register as fingerprint-only.'
                        : 'Fingerprint-only authentication requires dedicated fingerprint-only hardware or a verified vendor fingerprint-only provider. Multi-biometric Android BiometricPrompt cannot guarantee fingerprint-only.',
                ];
            }

            if ($platform === 'android') {
                if (!$hardwareBacked) {
                    return [
                        'ok' => false,
                        'code' => 'HARDWARE_KEYSTORE_REQUIRED',
                        'message' => 'Android fingerprint-only credentials must be backed by Android Keystore hardware.',
                    ];
                }
                if ($modalityEvidence === NativeBiometricCredential::EVIDENCE_ANDROID_DEDICATED_FINGERPRINT) {
                    if (($attestation['has_face_hardware'] ?? false) === true
                        || ($attestation['has_iris_hardware'] ?? false) === true) {
                        return [
                            'ok' => false,
                            'code' => 'MULTI_BIOMETRIC_DEVICE_CANNOT_GUARANTEE_FINGERPRINT',
                            'message' => 'This Android device also has face or iris biometric hardware, so BIOMETRIC_STRONG cannot guarantee fingerprint-only verification.',
                        ];
                    }
                    if (($attestation['device_credential_fallback'] ?? false) === true) {
                        return [
                            'ok' => false,
                            'code' => 'DEVICE_CREDENTIAL_FALLBACK_PROHIBITED',
                            'message' => 'PIN, pattern, or device password fallback must be disabled for fingerprint-only keys.',
                        ];
                    }
                }
            }

            if ($platform === 'ios') {
                if (($attestation['biometry_type'] ?? null) !== null && $attestation['biometry_type'] !== 'touch_id') {
                    return [
                        'ok' => false,
                        'code' => 'IOS_TOUCH_ID_REQUIRED',
                        'message' => 'Fingerprint-only authentication is disabled on Face ID-only or non-Touch ID iOS devices.',
                    ];
                }
                if (($attestation['passcode_fallback_enabled'] ?? false) === true) {
                    return [
                        'ok' => false,
                        'code' => 'PASSCODE_FALLBACK_PROHIBITED',
                        'message' => 'iOS deviceOwnerAuthenticationWithBiometrics without passcode fallback is required.',
                    ];
                }
            }

            return ['ok' => true, 'code' => 'OK', 'message' => ''];
        }

        // Generic device_biometric modality
        $allowedGeneric = array_merge(
            self::ALLOWED_GENERIC_EVIDENCE[$platform] ?? [],
            self::ALLOWED_FINGERPRINT_EVIDENCE[$platform] ?? []
        );
        if (!in_array($modalityEvidence, $allowedGeneric, true)) {
            return [
                'ok' => false,
                'code' => 'INVALID_MODALITY_EVIDENCE',
                'message' => 'Unrecognized platform biometric evidence.',
            ];
        }

        return ['ok' => true, 'code' => 'OK', 'message' => ''];
    }

    /**
     * Issue a unique, random, single-use challenge bound to account, device, and purpose.
     *
     * @return array{challenge: string, canonical_payload: string, purpose: string, device_id: string, expires_in: int, expires_at: int, credential_id: ?string}
     */
    public function issueChallenge(
        User $user,
        string $deviceId,
        string $purpose,
        ?string $credentialId = null,
        ?string $bindingContext = null
    ): array {
        if (!in_array($purpose, self::ALLOWED_PURPOSES, true)) {
            throw new \InvalidArgumentException('Invalid biometric challenge purpose.');
        }

        $cleanDeviceId = trim($deviceId);
        if ($cleanDeviceId === '' || strlen($cleanDeviceId) > 128) {
            throw new \InvalidArgumentException('Invalid device identifier.');
        }

        $ttl = max(30, min(180, (int) config('biometric.native_challenge_ttl_seconds', 60)));
        $challenge = bin2hex(random_bytes(32));
        $expiresAt = now()->addSeconds($ttl)->timestamp;
        $userId = (int) $user->getAuthIdentifier();

        $record = [
            'user_id' => $userId,
            'device_id' => $cleanDeviceId,
            'purpose' => $purpose,
            'credential_id' => $credentialId,
            'binding_context' => $bindingContext,
            'issued_at' => now()->timestamp,
            'expires_at' => $expiresAt,
        ];

        Cache::put($this->challengeCacheKey($challenge), $record, $ttl + 15);

        return [
            'challenge' => $challenge,
            'canonical_payload' => self::canonicalPayload($purpose, $userId, $cleanDeviceId, $challenge),
            'purpose' => $purpose,
            'device_id' => $cleanDeviceId,
            'credential_id' => $credentialId,
            'expires_in' => $ttl,
            'expires_at' => $expiresAt,
        ];
    }

    public static function canonicalPayload(string $purpose, int $userId, string $deviceId, string $challenge): string
    {
        return "smart-attendance-native-bio:v1|{$purpose}|{$userId}|{$deviceId}|{$challenge}";
    }

    /**
     * Atomically consume and validate a single-use challenge bound to account, device, and purpose.
     *
     * @return array{ok: bool, code: string, message: string, record?: array<string, mixed>}
     */
    public function consumeChallenge(
        string $challenge,
        int $expectedUserId,
        string $expectedDeviceId,
        string $expectedPurpose,
        ?string $expectedCredentialId = null
    ): array {
        if (!preg_match('/\A[a-f0-9]{64}\z/', $challenge)) {
            return [
                'ok' => false,
                'code' => 'CHALLENGE_INVALID',
                'message' => 'Authentication challenge format is invalid.',
            ];
        }

        $cacheKey = $this->challengeCacheKey($challenge);
        $usedKey = $cacheKey . ':used';

        if (Cache::has($usedKey)) {
            return [
                'ok' => false,
                'code' => 'CHALLENGE_REPLAYED',
                'message' => 'This authentication challenge has already been used. Request a new challenge.',
            ];
        }

        $record = Cache::get($cacheKey);
        if (!is_array($record)) {
            return [
                'ok' => false,
                'code' => 'CHALLENGE_EXPIRED',
                'message' => 'This authentication challenge has expired or does not exist. Request a new challenge.',
            ];
        }

        // Enforce single-use atomically before validating bindings so failures cannot be replayed.
        if (!Cache::add($usedKey, true, 300)) {
            return [
                'ok' => false,
                'code' => 'CHALLENGE_REPLAYED',
                'message' => 'This authentication challenge has already been used. Request a new challenge.',
            ];
        }
        Cache::forget($cacheKey);

        if ((int) ($record['expires_at'] ?? 0) <= now()->timestamp) {
            return [
                'ok' => false,
                'code' => 'CHALLENGE_EXPIRED',
                'message' => 'This authentication challenge has expired. Request a new challenge.',
            ];
        }

        if ((int) ($record['user_id'] ?? 0) !== $expectedUserId) {
            return [
                'ok' => false,
                'code' => 'CHALLENGE_ACCOUNT_MISMATCH',
                'message' => 'This challenge does not belong to the requested account.',
            ];
        }

        if (!hash_equals((string) ($record['device_id'] ?? ''), trim($expectedDeviceId))) {
            return [
                'ok' => false,
                'code' => 'CHALLENGE_DEVICE_MISMATCH',
                'message' => 'This challenge is bound to a different device.',
            ];
        }

        if (!hash_equals((string) ($record['purpose'] ?? ''), $expectedPurpose)) {
            return [
                'ok' => false,
                'code' => 'CHALLENGE_PURPOSE_MISMATCH',
                'message' => 'This challenge was issued for a different authentication purpose.',
            ];
        }

        if ($expectedCredentialId !== null && is_string($record['credential_id'] ?? null)
            && !hash_equals($record['credential_id'], $expectedCredentialId)) {
            return [
                'ok' => false,
                'code' => 'CHALLENGE_CREDENTIAL_MISMATCH',
                'message' => 'This challenge is bound to a different registered credential.',
            ];
        }

        return [
            'ok' => true,
            'code' => 'OK',
            'message' => '',
            'record' => $record,
        ];
    }

    /**
     * Parse and normalize an EC P-256 (secp256r1 / prime256v1) SubjectPublicKeyInfo public key into PEM.
     */
    public function normalizeEcP256PublicKey(string $input): ?string
    {
        $trimmed = trim($input);
        if ($trimmed === '' || strlen($trimmed) > 2048) {
            return null;
        }

        if (str_contains($trimmed, 'BEGIN PUBLIC KEY')) {
            $pem = $trimmed;
        } else {
            $normalized = str_replace(['-', '_'], ['+', '/'], preg_replace('/\s+/', '', $trimmed) ?? '');
            $pad = strlen($normalized) % 4;
            if ($pad > 0) {
                $normalized .= str_repeat('=', 4 - $pad);
            }
            $der = base64_decode($normalized, true);
            if (!is_string($der) || strlen($der) < 32 || strlen($der) > 512) {
                return null;
            }
            $pem = "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END PUBLIC KEY-----\n";
        }

        $key = @openssl_pkey_get_public($pem);
        if ($key === false) {
            return null;
        }

        $details = openssl_pkey_get_details($key);
        if (!is_array($details)
            || ($details['type'] ?? null) !== OPENSSL_KEYTYPE_EC
            || ($details['ec']['curve_name'] ?? null) !== 'prime256v1'
            || !is_string($details['key'] ?? null)) {
            return null;
        }

        return $details['key'];
    }

    /**
     * Verify an ECDSA-SHA256 signature (DER or raw 64-byte IEEE P1363 r||s) over canonical payload.
     */
    public function verifyEcSignature(string $publicKeyPem, string $canonicalPayload, string $signatureB64): bool
    {
        $clean = str_replace(['-', '_'], ['+', '/'], preg_replace('/\s+/', '', trim($signatureB64)) ?? '');
        $pad = strlen($clean) % 4;
        if ($pad > 0) {
            $clean .= str_repeat('=', 4 - $pad);
        }
        $rawSig = base64_decode($clean, true);
        if (!is_string($rawSig) || $rawSig === '' || strlen($rawSig) > 256) {
            return false;
        }

        $key = @openssl_pkey_get_public($publicKeyPem);
        if ($key === false) {
            return false;
        }

        // Accept ASN.1 DER signatures natively (Android Signature "SHA256withECDSA" & iOS SecKeyCreateSignature X962).
        if (@openssl_verify($canonicalPayload, $rawSig, $key, OPENSSL_ALGO_SHA256) === 1) {
            return true;
        }

        // Also support raw 64-byte IEEE P1363 (r || s) converted to ASN.1 DER.
        if (strlen($rawSig) === 64) {
            $der = $this->p1363ToDer($rawSig);
            if ($der !== null && @openssl_verify($canonicalPayload, $der, $key, OPENSSL_ALGO_SHA256) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * Register or atomically replace a native biometric device credential after verifying proof of possession.
     *
     * @param  array<string, mixed>  $data
     * @return array{ok: bool, status: int, code: string, message: string, credential?: NativeBiometricCredential}
     */
    public function registerOrReplaceCredential(User $user, array $data, string $purpose = self::PURPOSE_REGISTER): array
    {
        $deviceId = trim((string) ($data['device_id'] ?? ''));
        $deviceName = mb_substr(trim((string) ($data['device_name'] ?? 'Mobile Device')) ?: 'Mobile Device', 0, 100);
        $platform = strtolower(trim((string) ($data['platform'] ?? '')));
        $authModality = (string) ($data['auth_modality'] ?? '');
        $modalityEvidence = (string) ($data['modality_evidence'] ?? '');
        $hardwareBacked = (bool) ($data['hardware_backed'] ?? false);
        $challenge = (string) ($data['challenge'] ?? '');
        $signature = (string) ($data['signature'] ?? '');
        $publicKeyRaw = (string) ($data['public_key'] ?? '');
        $attestation = is_array($data['attestation'] ?? null) ? $data['attestation'] : [];

        $policy = $this->validateModalityPolicy($platform, $authModality, $modalityEvidence, $hardwareBacked, $attestation);
        if (!$policy['ok']) {
            return [
                'ok' => false,
                'status' => 422,
                'code' => $policy['code'],
                'message' => $policy['message'],
            ];
        }

        $publicKeyPem = $this->normalizeEcP256PublicKey($publicKeyRaw);
        if ($publicKeyPem === null) {
            return [
                'ok' => false,
                'status' => 422,
                'code' => 'INVALID_PUBLIC_KEY',
                'message' => 'A valid hardware EC P-256 (secp256r1) public key is required.',
            ];
        }

        $consumed = $this->consumeChallenge($challenge, (int) $user->getAuthIdentifier(), $deviceId, $purpose);
        if (!$consumed['ok']) {
            return [
                'ok' => false,
                'status' => 422,
                'code' => $consumed['code'],
                'message' => $consumed['message'],
            ];
        }

        $canonical = self::canonicalPayload($purpose, (int) $user->getAuthIdentifier(), $deviceId, $challenge);
        if (!$this->verifyEcSignature($publicKeyPem, $canonical, $signature)) {
            return [
                'ok' => false,
                'status' => 422,
                'code' => 'INVALID_SIGNATURE',
                'message' => 'Cryptographic proof of biometric key possession failed.',
            ];
        }

        $fingerprint = hash('sha256', $publicKeyPem);

        // Prevent cross-account key reuse.
        $foreign = NativeBiometricCredential::active()
            ->where('public_key_fingerprint', $fingerprint)
            ->where('user_id', '!=', $user->getAuthIdentifier())
            ->exists();
        if ($foreign) {
            return [
                'ok' => false,
                'status' => 409,
                'code' => 'KEY_ALREADY_BOUND_TO_OTHER_ACCOUNT',
                'message' => 'This cryptographic key is already registered to another account.',
            ];
        }

        $credential = DB::transaction(function () use (
            $user,
            $deviceId,
            $deviceName,
            $platform,
            $authModality,
            $modalityEvidence,
            $publicKeyPem,
            $fingerprint,
            $hardwareBacked,
            $purpose
        ): NativeBiometricCredential {
            // Atomically revoke any prior active credential for this user + device on replace or re-registration.
            $existing = NativeBiometricCredential::active()
                ->where('user_id', $user->getAuthIdentifier())
                ->where('device_id', $deviceId)
                ->lockForUpdate()
                ->get();

            foreach ($existing as $prior) {
                $prior->revoke($purpose === self::PURPOSE_REPLACE ? 'replaced' : 're_registered');
            }

            return NativeBiometricCredential::create([
                'user_id' => $user->getAuthIdentifier(),
                'device_id' => $deviceId,
                'device_name' => $deviceName,
                'platform' => $platform,
                'auth_modality' => $authModality,
                'modality_evidence' => $modalityEvidence,
                'key_algorithm' => 'ES256',
                'public_key_pem' => $publicKeyPem,
                'public_key_fingerprint' => $fingerprint,
                'hardware_backed' => $hardwareBacked,
                'sign_count' => 0,
            ]);
        });

        app(BiometricAuthenticationLogService::class)->record(
            $user,
            $credential->id,
            $purpose === self::PURPOSE_REPLACE ? 'replacement' : 'registration',
            'success',
            $authModality
        );

        return [
            'ok' => true,
            'status' => 200,
            'code' => 'CREDENTIAL_REGISTERED',
            'message' => $credential->isFingerprintOnly()
                ? 'Fingerprint-only device key registered securely.'
                : 'Device biometric key registered securely.',
            'credential' => $credential,
        ];
    }

    /**
     * Verify a signed native biometric challenge for login or attendance verification.
     *
     * @return array{ok: bool, status: int, code: string, message: string, user?: User, credential?: NativeBiometricCredential}
     */
    public function verifySignedChallenge(
        User $user,
        string $deviceId,
        string $credentialId,
        string $challenge,
        string $signature,
        string $purpose,
        bool $requireFingerprintOnly = false
    ): array {
        if (!$user->isActive()) {
            return [
                'ok' => false,
                'status' => 403,
                'code' => 'ACCOUNT_INACTIVE',
                'message' => 'Your account is inactive. Contact your school administrator.',
            ];
        }

        $consumed = $this->consumeChallenge(
            $challenge,
            (int) $user->getAuthIdentifier(),
            $deviceId,
            $purpose,
            $credentialId
        );
        if (!$consumed['ok']) {
            app(BiometricAuthenticationLogService::class)->record(
                $user,
                $credentialId,
                $purpose,
                'failure',
                'native_biometric',
                $consumed['code']
            );

            return [
                'ok' => false,
                'status' => 422,
                'code' => $consumed['code'],
                'message' => $consumed['message'],
            ];
        }

        $credential = NativeBiometricCredential::where('id', $credentialId)
            ->where('user_id', $user->getAuthIdentifier())
            ->where('device_id', trim($deviceId))
            ->first();

        if (!$credential) {
            return [
                'ok' => false,
                'status' => 404,
                'code' => 'CREDENTIAL_NOT_FOUND',
                'message' => 'No registered biometric credential found for this account and device.',
            ];
        }

        if ($credential->revoked_at !== null) {
            app(BiometricAuthenticationLogService::class)->record(
                $user,
                $credential->id,
                $purpose,
                'failure',
                $credential->auth_modality,
                'CREDENTIAL_REVOKED'
            );

            return [
                'ok' => false,
                'status' => 403,
                'code' => 'CREDENTIAL_REVOKED',
                'message' => 'This device credential has been revoked. Please sign in with your password or re-register.',
            ];
        }

        if ($requireFingerprintOnly && !$credential->isFingerprintOnly()) {
            app(BiometricAuthenticationLogService::class)->record(
                $user,
                $credential->id,
                $purpose,
                'failure',
                $credential->auth_modality,
                'FINGERPRINT_ONLY_REQUIRED'
            );

            return [
                'ok' => false,
                'status' => 403,
                'code' => 'FINGERPRINT_ONLY_REQUIRED',
                'message' => 'This credential cannot guarantee fingerprint-only authentication. Use your password instead.',
            ];
        }

        $canonical = self::canonicalPayload($purpose, (int) $user->getAuthIdentifier(), trim($deviceId), $challenge);
        if (!$this->verifyEcSignature($credential->public_key_pem, $canonical, $signature)) {
            app(BiometricAuthenticationLogService::class)->record(
                $user,
                $credential->id,
                $purpose,
                'failure',
                $credential->auth_modality,
                'INVALID_SIGNATURE'
            );

            return [
                'ok' => false,
                'status' => 401,
                'code' => 'INVALID_SIGNATURE',
                'message' => 'Biometric cryptographic signature verification failed.',
            ];
        }

        $credential->increment('sign_count');
        $credential->forceFill(['last_used_at' => now()])->save();

        app(BiometricAuthenticationLogService::class)->record(
            $user,
            $credential->id,
            $purpose,
            'success',
            $credential->auth_modality
        );

        return [
            'ok' => true,
            'status' => 200,
            'code' => 'VERIFIED',
            'message' => 'Biometric signature verified.',
            'user' => $user,
            'credential' => $credential->fresh(),
        ];
    }

    public function revokeCredential(User $user, string $credentialId, string $reason = 'user_revoked'): bool
    {
        $credential = NativeBiometricCredential::active()
            ->where('id', $credentialId)
            ->where('user_id', $user->getAuthIdentifier())
            ->first();

        if (!$credential) {
            return false;
        }

        $revoked = $credential->revoke($reason);
        if ($revoked) {
            app(BiometricAuthenticationLogService::class)->record(
                $user,
                $credential->id,
                'revocation',
                'success',
                $credential->auth_modality
            );
        }

        return $revoked;
    }

    private function challengeCacheKey(string $challenge): string
    {
        return 'native-bio-challenge:' . hash('sha256', $challenge);
    }

    private function p1363ToDer(string $raw64): ?string
    {
        $r = ltrim(substr($raw64, 0, 32), "\x00");
        $s = ltrim(substr($raw64, 32, 32), "\x00");
        if ($r === '') {
            $r = "\x00";
        }
        if ($s === '') {
            $s = "\x00";
        }
        if ((ord($r[0]) & 0x80) !== 0) {
            $r = "\x00" . $r;
        }
        if ((ord($s[0]) & 0x80) !== 0) {
            $s = "\x00" . $s;
        }
        $seq = "\x02" . chr(strlen($r)) . $r . "\x02" . chr(strlen($s)) . $s;

        return "\x30" . chr(strlen($seq)) . $seq;
    }
}
