<?php

namespace Tests\Feature;

use App\Models\NativeBiometricCredential;
use App\Models\User;
use App\Models\WebauthnCredential;
use App\Services\NativeBiometricAuthService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class NativeBiometricAuthTest extends TestCase
{
    use RefreshDatabase;

    private function createStudent(array $overrides = []): User
    {
        $suffix = (string) random_int(10000, 99999);
        return User::forceCreate(array_merge([
            'name' => 'Biometric Test Student ' . $suffix,
            'student_number' => '2026-' . $suffix,
            'course' => 'BSIT',
            'year_level' => '2',
            'email' => "bio-student-{$suffix}@example.test",
            'password' => Hash::make('StudentPass123!'),
            'role' => 'student',
            'is_active' => true,
            'must_change_password' => false,
        ], $overrides));
    }

    /** @return array{private: \OpenSSLAsymmetricKey, public_pem: string} */
    private function generateEcP256KeyPair(): array
    {
        $opensslConfig = tempnam(sys_get_temp_dir(), 'attendance-native-bio-');
        $this->assertNotFalse($opensslConfig);
        try {
            file_put_contents($opensslConfig, "[req]\n");
            $private = openssl_pkey_new([
                'config' => $opensslConfig,
                'private_key_bits' => 2048,
                'private_key_type' => OPENSSL_KEYTYPE_EC,
                'curve_name' => 'prime256v1',
            ]);
        } finally {
            @unlink($opensslConfig);
        }
        $this->assertNotFalse($private, 'OpenSSL must support EC P-256 (prime256v1).');
        $details = openssl_pkey_get_details($private);
        $this->assertIsArray($details);

        return [
            'private' => $private,
            'public_pem' => (string) $details['key'],
        ];
    }

    private function signPayload(\OpenSSLAsymmetricKey $privateKey, string $payload): string
    {
        $signature = '';
        $ok = openssl_sign($payload, $signature, $privateKey, OPENSSL_ALGO_SHA256);
        $this->assertTrue($ok);

        return base64_encode($signature);
    }

    private function registerNativeDevice(
        User $user,
        string $deviceId,
        string $platform,
        string $authModality,
        string $modalityEvidence,
        array $keyPair,
        array $attestation = [],
        bool $hardwareBacked = true,
        string $endpoint = '/api/biometric/native/register',
        string $challengeEndpoint = '/api/biometric/native/register/challenge'
    ): \Illuminate\Testing\TestResponse {
        Sanctum::actingAs($user);

        $challengeRes = $this->postJson($challengeEndpoint, [
            'device_id' => $deviceId,
        ])->assertOk();

        $challenge = $challengeRes->json('challenge');
        $canonical = $challengeRes->json('canonical_payload');

        return $this->postJson($endpoint, [
            'device_id' => $deviceId,
            'device_name' => strtoupper($platform) . ' Test Device',
            'platform' => $platform,
            'auth_modality' => $authModality,
            'modality_evidence' => $modalityEvidence,
            'hardware_backed' => $hardwareBacked,
            'public_key' => $keyPair['public_pem'],
            'challenge' => $challenge,
            'signature' => $this->signPayload($keyPair['private'], $canonical),
            'attestation' => $attestation,
        ]);
    }

    public function test_android_dedicated_fingerprint_only_registers_and_authenticates_for_login_and_attendance(): void
    {
        $student = $this->createStudent();
        $keyPair = $this->generateEcP256KeyPair();

        $reg = $this->registerNativeDevice(
            $student,
            'and_pixel_fp_001',
            'android',
            NativeBiometricCredential::MODALITY_FINGERPRINT_ONLY,
            NativeBiometricCredential::EVIDENCE_ANDROID_DEDICATED_FINGERPRINT,
            $keyPair,
            [
                'has_face_hardware' => false,
                'has_iris_hardware' => false,
                'device_credential_fallback' => false,
            ]
        );

        $reg->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('credential.auth_modality', 'fingerprint_only')
            ->assertJsonPath('credential.modality_evidence', 'android_dedicated_fingerprint_hardware')
            ->assertJsonPath('credential.hardware_backed', true)
            ->assertJsonMissingPath('credential.public_key_pem');

        $credentialId = $reg->json('credential.id');

        // Login challenge-response (API Sanctum token)
        $loginChal = $this->postJson('/api/biometric/native/login/challenge', [
            'identifier' => $student->student_number,
            'device_id' => 'and_pixel_fp_001',
            'require_fingerprint_only' => true,
        ])->assertOk()
            ->assertJsonPath('auth_modality', 'fingerprint_only');

        $loginRes = $this->postJson('/api/biometric/native/login', [
            'identifier' => $student->student_number,
            'device_id' => 'and_pixel_fp_001',
            'credential_id' => $credentialId,
            'challenge' => $loginChal->json('challenge'),
            'signature' => $this->signPayload($keyPair['private'], $loginChal->json('canonical_payload')),
            'require_fingerprint_only' => true,
        ]);

        $loginRes->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('auth_modality', 'fingerprint_only')
            ->assertJsonPath('modality_label', 'Fingerprint Verification')
            ->assertJsonPath('guarantees_fingerprint', true)
            ->assertJsonStructure(['token', 'user' => ['id', 'student_number']]);

        // Attendance verification challenge-response
        Sanctum::actingAs($student);
        $attChal = $this->postJson('/api/biometric/native/attendance/challenge', [
            'device_id' => 'and_pixel_fp_001',
            'require_fingerprint_only' => true,
        ])->assertOk();

        $this->postJson('/api/biometric/native/attendance/verify', [
            'device_id' => 'and_pixel_fp_001',
            'credential_id' => $credentialId,
            'challenge' => $attChal->json('challenge'),
            'signature' => $this->signPayload($keyPair['private'], $attChal->json('canonical_payload')),
            'require_fingerprint_only' => true,
        ])->assertOk()
            ->assertJsonPath('code', 'ATTENDANCE_BIOMETRIC_VERIFIED')
            ->assertJsonPath('auth_modality', 'fingerprint_only');
    }

    public function test_android_dual_biometric_device_cannot_register_as_fingerprint_only_and_is_rejected_when_strict_required(): void
    {
        $student = $this->createStudent();
        $keyPair = $this->generateEcP256KeyPair();

        // Android phone with both fingerprint AND face unlock must NOT claim fingerprint_only via dedicated hardware
        $this->registerNativeDevice(
            $student,
            'and_dual_001',
            'android',
            NativeBiometricCredential::MODALITY_FINGERPRINT_ONLY,
            NativeBiometricCredential::EVIDENCE_ANDROID_DEDICATED_FINGERPRINT,
            $keyPair,
            ['has_face_hardware' => true, 'has_iris_hardware' => false]
        )->assertStatus(422)
            ->assertJsonPath('code', 'MULTI_BIOMETRIC_DEVICE_CANNOT_GUARANTEE_FINGERPRINT');

        // Android phone with fingerprint + iris also rejected
        $this->registerNativeDevice(
            $student,
            'and_dual_002',
            'android',
            NativeBiometricCredential::MODALITY_FINGERPRINT_ONLY,
            NativeBiometricCredential::EVIDENCE_ANDROID_DEDICATED_FINGERPRINT,
            $keyPair,
            ['has_face_hardware' => false, 'has_iris_hardware' => true]
        )->assertStatus(422)
            ->assertJsonPath('code', 'MULTI_BIOMETRIC_DEVICE_CANNOT_GUARANTEE_FINGERPRINT');

        // Generic BIOMETRIC_STRONG evidence cannot register as fingerprint_only
        $this->registerNativeDevice(
            $student,
            'and_dual_003',
            'android',
            NativeBiometricCredential::MODALITY_FINGERPRINT_ONLY,
            NativeBiometricCredential::EVIDENCE_ANDROID_BIOMETRIC_STRONG,
            $keyPair
        )->assertStatus(422)
            ->assertJsonPath('code', 'FINGERPRINT_MODALITY_NOT_GUARANTEED');

        // Deprecated FingerprintManager is explicitly rejected
        $this->registerNativeDevice(
            $student,
            'and_legacy_001',
            'android',
            NativeBiometricCredential::MODALITY_FINGERPRINT_ONLY,
            'android_fingerprint_manager',
            $keyPair
        )->assertStatus(422)
            ->assertJsonPath('code', 'DEPRECATED_API_REJECTED');

        // Non-hardware-backed key rejected
        $this->registerNativeDevice(
            $student,
            'and_sw_001',
            'android',
            NativeBiometricCredential::MODALITY_FINGERPRINT_ONLY,
            NativeBiometricCredential::EVIDENCE_ANDROID_DEDICATED_FINGERPRINT,
            $keyPair,
            ['has_face_hardware' => false, 'has_iris_hardware' => false],
            false
        )->assertStatus(422)
            ->assertJsonPath('code', 'HARDWARE_KEYSTORE_REQUIRED');

        // Device credential (PIN/pattern/password) fallback prohibited
        $this->registerNativeDevice(
            $student,
            'and_pin_001',
            'android',
            NativeBiometricCredential::MODALITY_FINGERPRINT_ONLY,
            NativeBiometricCredential::EVIDENCE_ANDROID_DEDICATED_FINGERPRINT,
            $keyPair,
            ['has_face_hardware' => false, 'has_iris_hardware' => false, 'device_credential_fallback' => true]
        )->assertStatus(422)
            ->assertJsonPath('code', 'DEVICE_CREDENTIAL_FALLBACK_PROHIBITED');

        // Dual-biometric device registered honestly as generic device_biometric CANNOT satisfy require_fingerprint_only
        $genericReg = $this->registerNativeDevice(
            $student,
            'and_dual_generic',
            'android',
            NativeBiometricCredential::MODALITY_DEVICE_BIOMETRIC,
            NativeBiometricCredential::EVIDENCE_ANDROID_BIOMETRIC_STRONG,
            $keyPair
        )->assertOk()
            ->assertJsonPath('credential.auth_modality', 'device_biometric');

        $this->postJson('/api/biometric/native/login/challenge', [
            'identifier' => $student->student_number,
            'device_id' => 'and_dual_generic',
            'require_fingerprint_only' => true,
        ])->assertStatus(404)
            ->assertJsonPath('code', 'BIOMETRIC_CREDENTIAL_UNAVAILABLE');

        // Even if challenge was issued without require_fingerprint_only, verifying with require_fingerprint_only fails closed
        $chal = $this->postJson('/api/biometric/native/login/challenge', [
            'identifier' => $student->student_number,
            'device_id' => 'and_dual_generic',
            'require_fingerprint_only' => false,
        ])->assertOk();

        $this->postJson('/api/biometric/native/login', [
            'identifier' => $student->student_number,
            'device_id' => 'and_dual_generic',
            'credential_id' => $genericReg->json('credential.id'),
            'challenge' => $chal->json('challenge'),
            'signature' => $this->signPayload($keyPair['private'], $chal->json('canonical_payload')),
            'require_fingerprint_only' => true,
        ])->assertStatus(403)
            ->assertJsonPath('code', 'FINGERPRINT_ONLY_REQUIRED');
    }

    public function test_ios_touch_id_succeeds_while_ios_face_id_and_passcode_fallback_are_rejected(): void
    {
        $student = $this->createStudent();
        $keyPair = $this->generateEcP256KeyPair();

        // Face ID-only iOS device MUST be rejected for fingerprint_only
        $this->registerNativeDevice(
            $student,
            'ios_faceid_001',
            'ios',
            NativeBiometricCredential::MODALITY_FINGERPRINT_ONLY,
            NativeBiometricCredential::EVIDENCE_IOS_FACE_ID,
            $keyPair,
            ['biometry_type' => 'face_id', 'passcode_fallback_enabled' => false]
        )->assertStatus(422)
            ->assertJsonPath('code', 'FINGERPRINT_MODALITY_NOT_GUARANTEED');

        // Touch ID evidence with mismatched biometry_type = face_id rejected
        $this->registerNativeDevice(
            $student,
            'ios_faceid_002',
            'ios',
            NativeBiometricCredential::MODALITY_FINGERPRINT_ONLY,
            NativeBiometricCredential::EVIDENCE_IOS_TOUCH_ID,
            $keyPair,
            ['biometry_type' => 'face_id', 'passcode_fallback_enabled' => false]
        )->assertStatus(422)
            ->assertJsonPath('code', 'IOS_TOUCH_ID_REQUIRED');

        // Passcode fallback enabled on iOS Touch ID rejected
        $this->registerNativeDevice(
            $student,
            'ios_passcode_001',
            'ios',
            NativeBiometricCredential::MODALITY_FINGERPRINT_ONLY,
            NativeBiometricCredential::EVIDENCE_IOS_TOUCH_ID,
            $keyPair,
            ['biometry_type' => 'touch_id', 'passcode_fallback_enabled' => true]
        )->assertStatus(422)
            ->assertJsonPath('code', 'PASSCODE_FALLBACK_PROHIBITED');

        // Genuine iOS Touch ID without passcode fallback registers and authenticates cleanly
        $touchReg = $this->registerNativeDevice(
            $student,
            'ios_touchid_001',
            'ios',
            NativeBiometricCredential::MODALITY_FINGERPRINT_ONLY,
            NativeBiometricCredential::EVIDENCE_IOS_TOUCH_ID,
            $keyPair,
            ['biometry_type' => 'touch_id', 'passcode_fallback_enabled' => false]
        )->assertOk()
            ->assertJsonPath('credential.platform', 'ios')
            ->assertJsonPath('credential.auth_modality', 'fingerprint_only')
            ->assertJsonPath('credential.modality_evidence', NativeBiometricCredential::EVIDENCE_IOS_TOUCH_ID);

        // Switch back from Sanctum API guard to web session guard for web login test
        Auth::shouldUse('web');
        auth()->forgetGuards();

        // Web session login with Touch ID key
        $loginChal = $this->postJson(route('biometric.native.login.challenge'), [
            'identifier' => $student->student_number,
            'device_id' => 'ios_touchid_001',
            'require_fingerprint_only' => true,
        ])->assertOk();

        $this->postJson(route('biometric.native.login'), [
            'identifier' => $student->student_number,
            'device_id' => 'ios_touchid_001',
            'credential_id' => $touchReg->json('credential.id'),
            'challenge' => $loginChal->json('challenge'),
            'signature' => $this->signPayload($keyPair['private'], $loginChal->json('canonical_payload')),
            'require_fingerprint_only' => true,
        ])->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('auth_modality', 'fingerprint_only')
            ->assertJsonPath('guarantees_fingerprint', true);

        $this->assertAuthenticatedAs($student);
    }

    public function test_web_platform_cannot_claim_native_fingerprint_only_and_webauthn_reports_device_passkey(): void
    {
        $student = $this->createStudent();
        $keyPair = $this->generateEcP256KeyPair();

        // Web platform rejected on native fingerprint-only endpoint
        $this->registerNativeDevice(
            $student,
            'web_browser_001',
            'web',
            NativeBiometricCredential::MODALITY_FINGERPRINT_ONLY,
            'webauthn',
            $keyPair
        )->assertStatus(422)
            ->assertJsonPath('code', 'MODALITY_PLATFORM_UNSUPPORTED');

        // Switch back from Sanctum API guard to web session guard
        Auth::shouldUse('web');
        auth()->forgetGuards();

        // WebAuthn available-methods explicitly distinguishes Device Passkey Verification
        $this->postJson(route('webauthn.available.methods'))
            ->assertOk()
            ->assertJsonPath('webauthn_modality', 'device_passkey')
            ->assertJsonPath('webauthn_label', 'Device Passkey Verification')
            ->assertJsonPath('webauthn_guarantees_fingerprint', false);

        // Even legacy WebAuthn DB rows serialized via /webauthn/devices explicitly report device_passkey & guarantees_fingerprint=false
        WebauthnCredential::create([
            'user_id' => $student->id,
            'credential_id' => 'cred_web_legacy_01',
            'public_key' => $keyPair['public_pem'],
            'sign_count' => 0,
            'device_name' => 'Chrome on Windows PC',
            'biometric_type' => 'device_lock',
            'status' => 'active',
        ]);

        $this->actingAs($student)
            ->getJson(route('webauthn.devices'))
            ->assertOk()
            ->assertJsonPath('0.auth_modality', 'device_passkey')
            ->assertJsonPath('0.modality_label', 'Device Passkey Verification')
            ->assertJsonPath('0.guarantees_fingerprint', false);
    }

    public function test_boolean_flag_spoofing_replay_expiration_wrong_signature_scope_mismatch_and_revocation_are_rejected(): void
    {
        $alice = $this->createStudent();
        $bob = $this->createStudent();
        $keyA = $this->generateEcP256KeyPair();
        $keyB = $this->generateEcP256KeyPair();

        // 1. Frontend boolean-flag bypass without cryptographic signature rejected
        Sanctum::actingAs($alice);
        $this->postJson('/api/biometric/native/register', [
            'device_id' => 'and_spoof',
            'verified' => true,
            'fingerprint_matched' => true,
        ])->assertStatus(422)->assertJsonPath('code', 'CRYPTOGRAPHIC_PROOF_REQUIRED');

        $this->postJson('/api/biometric/native/login', [
            'identifier' => $alice->student_number,
            'device_id' => 'and_spoof',
            'verified' => true,
        ])->assertStatus(422)->assertJsonPath('code', 'CRYPTOGRAPHIC_PROOF_REQUIRED');

        // Register valid Android fingerprint-only key for Alice
        $reg = $this->registerNativeDevice(
            $alice,
            'and_alice_01',
            'android',
            NativeBiometricCredential::MODALITY_FINGERPRINT_ONLY,
            NativeBiometricCredential::EVIDENCE_ANDROID_DEDICATED_FINGERPRINT,
            $keyA,
            ['has_face_hardware' => false, 'has_iris_hardware' => false]
        )->assertOk();
        $credId = $reg->json('credential.id');

        // 2. Cross-account key reuse rejected
        $this->registerNativeDevice(
            $bob,
            'and_bob_01',
            'android',
            NativeBiometricCredential::MODALITY_FINGERPRINT_ONLY,
            NativeBiometricCredential::EVIDENCE_ANDROID_DEDICATED_FINGERPRINT,
            $keyA,
            ['has_face_hardware' => false, 'has_iris_hardware' => false]
        )->assertStatus(409)
            ->assertJsonPath('code', 'KEY_ALREADY_BOUND_TO_OTHER_ACCOUNT');

        // 3. Wrong private key signature rejected (401 INVALID_SIGNATURE)
        $chal1 = $this->postJson('/api/biometric/native/login/challenge', [
            'identifier' => $alice->student_number,
            'device_id' => 'and_alice_01',
            'require_fingerprint_only' => true,
        ])->assertOk();

        $this->postJson('/api/biometric/native/login', [
            'identifier' => $alice->student_number,
            'device_id' => 'and_alice_01',
            'credential_id' => $credId,
            'challenge' => $chal1->json('challenge'),
            'signature' => $this->signPayload($keyB['private'], $chal1->json('canonical_payload')),
        ])->assertStatus(401)->assertJsonPath('code', 'INVALID_SIGNATURE');

        // 4. Replaying the exact same challenge (even with valid keyA!) rejected (CHALLENGE_REPLAYED)
        $this->postJson('/api/biometric/native/login', [
            'identifier' => $alice->student_number,
            'device_id' => 'and_alice_01',
            'credential_id' => $credId,
            'challenge' => $chal1->json('challenge'),
            'signature' => $this->signPayload($keyA['private'], $chal1->json('canonical_payload')),
        ])->assertStatus(422)->assertJsonPath('code', 'CHALLENGE_REPLAYED');

        // 5. Cross-purpose replay (login challenge submitted to attendance verify) rejected
        $loginChal = $this->postJson('/api/biometric/native/login/challenge', [
            'identifier' => $alice->student_number,
            'device_id' => 'and_alice_01',
        ])->assertOk();

        Sanctum::actingAs($alice);
        $this->postJson('/api/biometric/native/attendance/verify', [
            'device_id' => 'and_alice_01',
            'credential_id' => $credId,
            'challenge' => $loginChal->json('challenge'),
            'signature' => $this->signPayload($keyA['private'], $loginChal->json('canonical_payload')),
        ])->assertStatus(422)->assertJsonPath('code', 'CHALLENGE_PURPOSE_MISMATCH');

        // 6. Cross-device challenge binding rejected
        $devChal = $this->postJson('/api/biometric/native/login/challenge', [
            'identifier' => $alice->student_number,
            'device_id' => 'and_alice_01',
        ])->assertOk();

        $this->postJson('/api/biometric/native/login', [
            'identifier' => $alice->student_number,
            'device_id' => 'and_other_device',
            'credential_id' => $credId,
            'challenge' => $devChal->json('challenge'),
            'signature' => $this->signPayload($keyA['private'], $devChal->json('canonical_payload')),
        ])->assertStatus(422)->assertJsonPath('code', 'CHALLENGE_DEVICE_MISMATCH');

        // 7. Expired challenge rejected
        $expChal = $this->postJson('/api/biometric/native/login/challenge', [
            'identifier' => $alice->student_number,
            'device_id' => 'and_alice_01',
        ])->assertOk();
        $this->travel(120)->seconds();

        $this->postJson('/api/biometric/native/login', [
            'identifier' => $alice->student_number,
            'device_id' => 'and_alice_01',
            'credential_id' => $credId,
            'challenge' => $expChal->json('challenge'),
            'signature' => $this->signPayload($keyA['private'], $expChal->json('canonical_payload')),
        ])->assertStatus(422)->assertJsonPath('code', 'CHALLENGE_EXPIRED');
        $this->travelBack();

        // 8. Atomic credential replacement revokes old key and activates new key
        $replaceRes = $this->registerNativeDevice(
            $alice,
            'and_alice_01',
            'android',
            NativeBiometricCredential::MODALITY_FINGERPRINT_ONLY,
            NativeBiometricCredential::EVIDENCE_ANDROID_DEDICATED_FINGERPRINT,
            $keyB,
            ['has_face_hardware' => false, 'has_iris_hardware' => false],
            true,
            '/api/biometric/native/replace',
            '/api/biometric/native/replace/challenge'
        )->assertOk();
        $newCredId = $replaceRes->json('credential.id');
        $this->assertNotSame($credId, $newCredId);
        $this->assertNotNull(NativeBiometricCredential::find($credId)->revoked_at);

        // 9. Explicit device revocation immediately invalidates login
        Sanctum::actingAs($alice);
        $this->deleteJson("/api/biometric/native/devices/{$newCredId}")
            ->assertOk()
            ->assertJsonPath('code', 'CREDENTIAL_REVOKED');

        $this->postJson('/api/biometric/native/login/challenge', [
            'identifier' => $alice->student_number,
            'device_id' => 'and_alice_01',
        ])->assertStatus(404);
    }

    public function test_repeated_invalid_native_biometric_attempts_trigger_account_lockout(): void
    {
        $student = $this->createStudent();
        $goodKey = $this->generateEcP256KeyPair();
        $badKey = $this->generateEcP256KeyPair();

        $reg = $this->registerNativeDevice(
            $student,
            'and_lockout_01',
            'android',
            NativeBiometricCredential::MODALITY_FINGERPRINT_ONLY,
            NativeBiometricCredential::EVIDENCE_ANDROID_DEDICATED_FINGERPRINT,
            $goodKey,
            ['has_face_hardware' => false, 'has_iris_hardware' => false]
        )->assertOk();
        $credId = $reg->json('credential.id');

        for ($i = 0; $i < 5; $i++) {
            $chal = $this->postJson('/api/biometric/native/login/challenge', [
                'identifier' => $student->student_number,
                'device_id' => 'and_lockout_01',
            ])->assertOk();

            $this->postJson('/api/biometric/native/login', [
                'identifier' => $student->student_number,
                'device_id' => 'and_lockout_01',
                'credential_id' => $credId,
                'challenge' => $chal->json('challenge'),
                'signature' => $this->signPayload($badKey['private'], $chal->json('canonical_payload')),
            ])->assertStatus(401);
        }

        // 6th attempt must be blocked with 429 ACCOUNT_LOCKED
        $this->postJson('/api/biometric/native/login/challenge', [
            'identifier' => $student->student_number,
            'device_id' => 'and_lockout_01',
        ])->assertStatus(429)
            ->assertJsonPath('code', 'ACCOUNT_LOCKED');
    }

    public function test_web_native_registration_requires_scoped_password_reauth_grant_and_reuses_it_from_challenge_to_register(): void
    {
        $student = $this->createStudent();
        $keyPair = $this->generateEcP256KeyPair();

        // Establish persistent web session cookie for scoped password reauth grant
        $this->withCredentials()->withSession(['device_usage' => [
            'mode' => 'personal',
            'authenticated_at' => now()->timestamp,
            'last_activity' => now()->timestamp,
            'prompt' => false,
            'remember' => false,
        ]])->actingAs($student);

        // Without password reauth grant, challenge endpoint rejects
        $this->postJson(route('biometric.native.register.challenge'), ['device_id' => 'and_web_reauth_01'])
            ->assertStatus(422);

        // Obtain scoped reauth grant for native_biometric.register
        $token = $this->confirmBiometricAction('native_biometric.register', 'StudentPass123!');

        // Step 1: Challenge succeeds and does NOT revoke the grant prematurely
        $chalRes = $this->withHeaders(['X-Biometric-Authorization' => $token])
            ->postJson(route('biometric.native.register.challenge'), [
                'device_id' => 'and_web_reauth_01',
            ])->assertOk();

        // Step 2: Terminal registration reuses the same scoped grant cleanly
        $this->withHeaders(['X-Biometric-Authorization' => $token])
            ->postJson(route('biometric.native.register'), [
                'device_id' => 'and_web_reauth_01',
                'device_name' => 'Android Dedicated FP',
                'platform' => 'android',
                'auth_modality' => NativeBiometricCredential::MODALITY_FINGERPRINT_ONLY,
                'modality_evidence' => NativeBiometricCredential::EVIDENCE_ANDROID_DEDICATED_FINGERPRINT,
                'hardware_backed' => true,
                'public_key' => $keyPair['public_pem'],
                'challenge' => $chalRes->json('challenge'),
                'signature' => $this->signPayload($keyPair['private'], $chalRes->json('canonical_payload')),
                'attestation' => ['has_face_hardware' => false, 'has_iris_hardware' => false],
            ])->assertOk()
            ->assertJsonPath('credential.auth_modality', 'fingerprint_only');
    }
}
