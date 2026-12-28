<?php

namespace Tests\Feature;

use App\Models\FaceBiometricEnrollment;
use App\Models\FaceBiometricSession;
use App\Models\User;
use App\Services\Biometric\BiometricErrorCode;
use App\Services\FaceAttendanceConsent;
use App\Services\FaceMatcherProcess;
use App\Services\ProfileFacePhotoService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class BiometricFaceUpgradeTest extends TestCase
{
    use RefreshDatabase;

    private function createStudent(string $studentNumber = '2026-7701'): User
    {
        return User::forceCreate([
            'name' => 'Biometric Student',
            'email' => strtolower($studentNumber) . '@example.test',
            'student_number' => $studentNumber,
            'role' => 'student',
            'is_active' => true,
            'email_verified_at' => now(),
            'password' => Hash::make('StudentPass123!'),
        ]);
    }

    private function enableGoFaceTec(): void
    {
        config([
            'biometric.face_provider' => 'facetec',
            'biometric.go_service.base_url' => 'http://127.0.0.1:8090',
            'biometric.go_service.shared_secret' => 'test-shared-hmac-secret-32bytes!',
            'biometric.facetec.device_key_identifier' => 'dev-key-public-123',
            'biometric.facetec.public_face_scan_encryption_key' => 'PUBLIC-KEY-ONLY',
        ]);
    }

    private function threeDistinctBase64Samples(): array
    {
        $samples = [];
        for ($i = 0; $i < 3; $i++) {
            $img = imagecreatetruecolor(240 + $i, 240);
            $color = imagecolorallocate($img, 120 + $i * 25, 130, 140);
            imagefill($img, 0, 0, $color);
            ob_start();
            imagejpeg($img, null, 88);
            imagedestroy($img);
            $bytes = (string) ob_get_clean();
            $samples[] = 'data:image/jpeg;base64,' . base64_encode($bytes);
        }
        return $samples;
    }

    public function test_full_facetec_go_enrollment_status_login_cancel_and_revocation_lifecycle(): void
    {
        $this->enableGoFaceTec();
        $student = $this->createStudent('2026-7701');
        $this->actingAs($student)->withCredentials()->withCookie(config('session.cookie'), app('session')->getId());

        $seenSignedHeaders = false;
        Http::fake([
            'http://127.0.0.1:8090/api/biometrics/face/enroll/status' => Http::response([
                'enrolled' => false,
                'status' => 'not_enrolled',
                'provider' => 'facetec',
                'provider_configured' => true,
            ], 200),
            'http://127.0.0.1:8090/api/biometrics/face/enroll/session' => function ($request) use (&$seenSignedHeaders) {
                $seenSignedHeaders = $request->hasHeader('X-Biometric-Service-Signature')
                    && $request->hasHeader('X-Biometric-Service-Timestamp')
                    && $request->hasHeader('X-Biometric-Service-Nonce');
                return Http::response([
                    'success' => true,
                    'session_id' => 'enr_go_001',
                    'provider' => 'facetec',
                    'provider_session_id' => 'ft-token-001',
                    'expires_in_seconds' => 120,
                    'client_payload' => [
                        'sdk' => 'facetec',
                        'session_token' => 'ft-token-001',
                        'device_key_identifier' => 'dev-key-public-123',
                    ],
                ], 200);
            },
            'http://127.0.0.1:8090/api/biometrics/face/enroll/complete' => Http::response([
                'success' => true,
                'enrolled' => true,
                'status' => 'enrolled',
                'provider' => 'facetec',
                'external_ref_id' => 'school_att_v1_user7701',
                'reference_format' => 'facetec-3d-facemap-v1',
                'quality' => ['sample_count' => 3, 'distinct_samples' => true, 'passed' => true],
                'liveness' => ['passed' => true, 'provider' => 'facetec', 'status' => 'LIVENESS_PROVEN'],
                'matching' => ['evaluated' => true, 'passed' => true, 'provider' => 'facetec', 'match_level' => 10],
                'scan_result_blob' => 'ft-blob-ok',
            ], 200),
            'http://127.0.0.1:8090/api/biometrics/face/verify/session' => Http::sequence()
                ->push([
                    'success' => true,
                    'session_id' => 'ver_go_001',
                    'provider' => 'facetec',
                    'provider_session_id' => 'ft-token-ver-001',
                    'purpose' => 'verify_login',
                    'expires_in_seconds' => 120,
                    'client_payload' => ['sdk' => 'facetec', 'session_token' => 'ft-token-ver-001'],
                ], 200)
                ->push([
                    'success' => true,
                    'session_id' => 'ver_go_002',
                    'provider' => 'facetec',
                    'provider_session_id' => 'ft-token-ver-002',
                    'purpose' => 'verify_attendance',
                    'expires_in_seconds' => 120,
                    'client_payload' => ['sdk' => 'facetec', 'session_token' => 'ft-token-ver-002'],
                ], 200),
            'http://127.0.0.1:8090/api/biometrics/face/verify/complete' => Http::response([
                'success' => true,
                'verified' => true,
                'provider' => 'facetec',
                'purpose' => 'verify_login',
                'liveness' => ['passed' => true, 'provider' => 'facetec'],
                'matching' => ['evaluated' => true, 'passed' => true, 'provider' => 'facetec', 'match_level' => 11],
                'scan_result_blob' => 'ft-blob-login',
            ], 200),
            'http://127.0.0.1:8090/api/biometrics/face/session/cancel' => Http::response([
                'success' => true,
                'status' => 'cancelled',
            ], 200),
            'http://127.0.0.1:8090/api/biometrics/face/enrollment' => Http::response([
                'success' => true,
                'enrolled' => false,
                'status' => 'revoked',
            ], 200),
        ]);

        // 1. Initial status is Not Enrolled
        $this->getJson(route('biometrics.face.enroll.status'))
            ->assertOk()
            ->assertJsonPath('enrolled', false)
            ->assertJsonPath('status', 'not_enrolled')
            ->assertJsonPath('active_provider', 'facetec');

        // 2. Obtain scoped password reauth grant and start enrollment session
        $authToken = $this->confirmBiometricAction('profile.face.start', 'StudentPass123!');
        $sessionResp = $this->withHeaders(['X-Biometric-Authorization' => $authToken])
            ->postJson(route('biometrics.face.enroll.session'), [
                'consent_accepted' => true,
                'adult_confirmed' => true,
            ])->assertOk()
            ->assertJsonPath('provider', 'facetec')
            ->assertJsonPath('session_id', 'enr_go_001');
        $this->rememberSessionCookie($sessionResp);
        $this->assertTrue($seenSignedHeaders, 'Go requests must carry HMAC-SHA256 service headers');

        // 3. Frontend boolean spoofing (faceVerified: true) must be rejected!
        $this->withHeaders(['X-Biometric-Authorization' => $authToken])
            ->postJson(route('biometrics.face.enroll.complete'), [
                'session_id' => 'enr_go_001',
                'faceVerified' => true,
            ])->assertUnprocessable();

        // 4. Complete genuine live 3D enrollment
        $samples = $this->threeDistinctBase64Samples();
        $completeResp = $this->withHeaders(['X-Biometric-Authorization' => $authToken])
            ->postJson(route('biometrics.face.enroll.complete'), [
                'session_id' => 'enr_go_001',
                'provider_session_id' => 'ft-token-001',
                'face_scan' => base64_encode('genuine-3d-facescan-payload'),
                'audit_trail_image' => $samples[0],
                'sample_images' => $samples,
            ])->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('enrolled', true)
            ->assertJsonPath('status', 'enrolled')
            ->assertJsonPath('liveness.passed', true)
            ->assertJsonPath('matching.passed', true);
        $this->rememberSessionCookie($completeResp);

        $this->assertDatabaseHas('face_biometric_enrollments', [
            'user_id' => $student->id,
            'status' => 'enrolled',
            'provider' => 'facetec',
            'reference_format' => 'facetec-3d-facemap-v1',
        ]);
        $this->assertTrue(app(FaceAttendanceConsent::class)->approved($student));

        // 5. Replaying consumed enrollment session fails closed
        $authToken2 = $this->confirmBiometricAction('profile.face.start', 'StudentPass123!');
        $this->withHeaders(['X-Biometric-Authorization' => $authToken2])
            ->postJson(route('biometrics.face.enroll.complete'), [
                'session_id' => 'enr_go_001',
                'face_scan' => base64_encode('replay'),
            ])->assertUnprocessable()
            ->assertJsonPath('error_code', BiometricErrorCode::LIVENESS_SESSION_EXPIRED);

        // 6. Logout and sign back in using unified Face Verification endpoints
        $this->post('/logout');
        $this->assertGuest();

        $verifySession = $this->postJson(route('biometrics.face.verify.session'), [
            'identifier' => $student->student_number,
            'purpose' => 'verify_login',
        ])->assertOk()->assertJsonPath('session_id', 'ver_go_001');
        $this->rememberSessionCookie($verifySession);

        $loginResp = $this->postJson(route('biometrics.face.verify.complete'), [
            'identifier' => $student->student_number,
            'session_id' => 'ver_go_001',
            'purpose' => 'verify_login',
            'face_scan' => base64_encode('live-login-3d-facescan'),
        ])->assertOk()
            ->assertJsonPath('verified', true)
            ->assertJsonPath('user.id', $student->id);
        $this->rememberSessionCookie($loginResp);
        $this->assertAuthenticatedAs($student);

        // 7. Cancel a fresh verification session
        $verCancelSess = $this->postJson(route('biometrics.face.verify.session'), [
            'purpose' => 'verify_attendance',
        ])->assertOk()->json('session_id');
        $this->postJson(route('biometrics.face.session.cancel'), [
            'session_id' => $verCancelSess,
        ])->assertOk()->assertJsonPath('status', 'cancelled');

        // 8. Delete / revoke enrollment cleanly
        $revokeAuth = $this->confirmBiometricAction('profile.face.withdraw', 'StudentPass123!');
        $this->withHeaders(['X-Biometric-Authorization' => $revokeAuth])
            ->deleteJson(route('biometrics.face.enrollment.delete'), ['reason' => 'user_request'])
            ->assertOk()
            ->assertJsonPath('enrolled', false);
        $this->assertDatabaseHas('face_biometric_enrollments', [
            'user_id' => $student->id,
            'status' => 'revoked',
        ]);
        $this->assertFalse(app(ProfileFacePhotoService::class)->hasCameraEnrollment($student));
    }

    public function test_failed_liveness_keeps_not_enrolled_and_allows_retry_without_reprompting_password(): void
    {
        $this->enableGoFaceTec();
        $student = $this->createStudent('2026-7702');
        $this->actingAs($student)->withCredentials()->withCookie(config('session.cookie'), app('session')->getId());

        $sessionCounter = 0;
        Http::fake([
            'http://127.0.0.1:8090/api/biometrics/face/enroll/session' => function () use (&$sessionCounter) {
                $sessionCounter++;
                return Http::response([
                    'success' => true,
                    'session_id' => 'enr_retry_' . $sessionCounter,
                    'provider' => 'facetec',
                    'provider_session_id' => 'ft-tok-' . $sessionCounter,
                    'expires_in_seconds' => 120,
                    'client_payload' => ['sdk' => 'facetec', 'session_token' => 'ft-tok-' . $sessionCounter],
                ], 200);
            },
            'http://127.0.0.1:8090/api/biometrics/face/enroll/complete' => Http::sequence()
                ->push([
                    'success' => false,
                    'code' => BiometricErrorCode::LIVENESS_VERIFICATION_FAILED,
                    'message' => 'Live human presence could not be verified.',
                    'retryable' => true,
                ], 422)
                ->push([
                    'success' => true,
                    'enrolled' => true,
                    'status' => 'enrolled',
                    'provider' => 'facetec',
                    'external_ref_id' => 'school_att_v1_user7702',
                    'reference_format' => 'facetec-3d-facemap-v1',
                    'liveness' => ['passed' => true, 'provider' => 'facetec'],
                    'matching' => ['evaluated' => true, 'passed' => true, 'provider' => 'facetec'],
                ], 200),
        ]);

        // Password verified ONCE for scope profile.face.start
        $authToken = $this->confirmBiometricAction('profile.face.start', 'StudentPass123!');

        // Attempt 1 fails liveness -> account stays Not Enrolled
        $s1 = $this->withHeaders(['X-Biometric-Authorization' => $authToken])
            ->postJson(route('biometrics.face.enroll.session'), ['consent_accepted' => true, 'adult_confirmed' => true])
            ->assertOk()->json('session_id');
        $this->withHeaders(['X-Biometric-Authorization' => $authToken])
            ->postJson(route('biometrics.face.enroll.complete'), [
                'session_id' => $s1,
                'face_scan' => base64_encode('bad-scan'),
            ])->assertUnprocessable()
            ->assertJsonPath('error_code', BiometricErrorCode::LIVENESS_VERIFICATION_FAILED);

        $this->assertDatabaseCount('face_biometric_enrollments', 0);

        // Retry with the EXACT SAME $authToken (NO second password prompt!) succeeds!
        $s2 = $this->withHeaders(['X-Biometric-Authorization' => $authToken])
            ->postJson(route('biometrics.face.enroll.session'), ['consent_accepted' => true, 'adult_confirmed' => true])
            ->assertOk()->json('session_id');
        $this->withHeaders(['X-Biometric-Authorization' => $authToken])
            ->postJson(route('biometrics.face.enroll.complete'), [
                'session_id' => $s2,
                'face_scan' => base64_encode('good-3d-scan'),
            ])->assertOk()
            ->assertJsonPath('enrolled', true);

        $this->assertDatabaseHas('face_biometric_enrollments', [
            'user_id' => $student->id,
            'status' => 'enrolled',
        ]);
    }

    public function test_provider_mismatches_suggest_an_update_but_failed_liveness_never_does(): void
    {
        $this->enableGoFaceTec();
        $student = $this->createStudent('2026-7703');
        $this->actingAs($student)->withCredentials()->withCookie(config('session.cookie'), app('session')->getId());
        \App\Models\ProfileFacePhoto::query()->create([
            'user_id' => $student->id,
            'source_path' => 'camera-face-enrollment',
            'mime_type' => 'image/jpeg',
            'image_ciphertext' => \Illuminate\Support\Facades\Crypt::encryptString('photo'),
        ]);
        \App\Models\FaceBiometricEnrollment::query()->create([
            'user_id' => $student->id, 'status' => 'enrolled', 'provider' => 'facetec',
            'external_ref_id' => 'ref-7703', 'reference_format' => 'facetec-3d-facemap-v1',
            'template_ciphertext' => 'x', 'reference_sha256' => hash('sha256', 'ref-7703'), 'sample_count' => 3,
            'consent_version' => 'v', 'consented_at' => now(), 'liveness_verified_at' => now(),
            'retention_expires_at' => now()->addYear(),
        ]);
        $orchestrator = app(\App\Services\Biometric\FaceBiometricOrchestrator::class);
        $advisor = app(\App\Services\FaceEnrollmentAdvisor::class);
        $outcome = null;
        $count = 0;
        Http::fake([
            '*/verify/session' => function () use (&$count) {
                $count++;
                return Http::response(['success' => true, 'session_id' => 'ver_' . $count, 'provider' => 'facetec',
                    'provider_session_id' => 'tok_' . $count, 'expires_in_seconds' => 120, 'client_payload' => []]);
            },
            '*/verify/complete' => function () use (&$outcome) {
                return $outcome === 'MATCH'
                    ? Http::response(['success' => true, 'verified' => true])
                    : Http::response(['success' => false, 'code' => $outcome, 'message' => 'Provider message.'], 401);
            },
        ]);
        $verify = function (string $result) use (&$outcome, $orchestrator, $student): array {
            $outcome = $result;
            $request = \Illuminate\Http\Request::create('/', 'POST');
            $request->setLaravelSession(app('session.store'));
            $session = $orchestrator->createVerificationSession($student, $request);
            $this->assertSame(200, $session['status'], json_encode($session));
            return $orchestrator->completeVerification($student, $request, [
                'session_id' => $session['body']['session_id'], 'face_scan' => 'scan']);
        };

        for ($i = 0; $i < 4; $i++) {
            $this->assertFalse($verify(BiometricErrorCode::LIVENESS_VERIFICATION_FAILED)['verified']);
        }
        $this->assertFalse($advisor->updateSuggested($student->id));

        for ($i = 1; $i <= 3; $i++) {
            $failed = $verify(BiometricErrorCode::FACE_MATCH_FAILED);
            $this->assertFalse($failed['verified']);
            $this->assertSame($i === 3, str_contains($failed['body']['message'], 'If your look has changed'));
        }
        $this->assertTrue($advisor->updateSuggested($student->id));

        $this->assertTrue($verify('MATCH')['verified']);
        $this->assertFalse($advisor->updateSuggested($student->id));
    }

    public function test_unconfigured_facetec_fails_closed_and_never_silently_downgrades(): void
    {
        config([
            'biometric.face_provider' => 'facetec',
            'biometric.go_service.base_url' => '',
            'biometric.go_service.shared_secret' => '',
        ]);
        $student = $this->createStudent('2026-7703');
        Sanctum::actingAs($student);

        $this->postJson('/api/biometrics/face/enroll/session', [
            'consent_accepted' => true,
            'adult_confirmed' => true,
        ])->assertStatus(503)
            ->assertJsonPath('error_code', BiometricErrorCode::LIVENESS_SESSION_CREATION_FAILED);
    }

    public function test_cross_user_session_substitution_is_blocked(): void
    {
        $this->enableGoFaceTec();
        $userA = $this->createStudent('2026-7704');
        $userB = $this->createStudent('2026-7705');

        FaceBiometricSession::create([
            'id' => 'enr_user_a_only',
            'user_id' => $userA->id,
            'purpose' => 'enroll',
            'provider' => 'facetec',
            'provider_session_id' => 'ft-a',
            'session_binding_hash' => str_repeat('a', 64),
            'status' => 'created',
            'expires_at' => now()->addMinutes(2),
        ]);

        Sanctum::actingAs($userB);
        $this->postJson('/api/biometrics/face/enroll/complete', [
            'session_id' => 'enr_user_a_only',
            'face_scan' => base64_encode('stolen-scan'),
        ])->assertForbidden()
            ->assertJsonPath('error_code', BiometricErrorCode::LIVENESS_SESSION_MISMATCH);
    }

    public function test_local_live_mode_rejects_repeated_copies_of_single_photograph(): void
    {
        config([
            'biometric.face_provider' => 'local_live',
            'face_match.detector_model' => __FILE__,
            'face_match.recognizer_model' => __FILE__,
            'face_match.attendance_pad_model' => __FILE__,
        ]);
        $student = $this->createStudent('2026-7706');
        $this->actingAs($student)->withCredentials()->withCookie(config('session.cookie'), app('session')->getId());
        $this->mock(FaceMatcherProcess::class)->shouldNotReceive('run');

        $authToken = $this->confirmBiometricAction('profile.face.start', 'StudentPass123!');
        $sessionId = $this->withHeaders(['X-Biometric-Authorization' => $authToken])
            ->postJson(route('biometrics.face.enroll.session'), ['consent_accepted' => true, 'adult_confirmed' => true])
            ->assertOk()->json('session_id');

        $singleCopy = UploadedFile::fake()->image('copy.jpg', 240, 240);
        $this->withHeaders(['X-Biometric-Authorization' => $authToken])
            ->postJson(route('biometrics.face.enroll.complete'), [
                'session_id' => $sessionId,
                'face_images' => [$singleCopy, $singleCopy, $singleCopy],
            ])->assertUnprocessable()
            ->assertJsonPath('error_code', BiometricErrorCode::INSUFFICIENT_SAMPLES);
    }

    public function test_all_twenty_seven_canonical_error_codes_have_safe_messages(): void
    {
        $codes = BiometricErrorCode::all();
        $this->assertCount(27, $codes);
        foreach ($codes as $code) {
            $payload = BiometricErrorCode::payload($code);
            $this->assertSame($code, $payload['error_code']);
            $this->assertNotEmpty($payload['message']);
            $this->assertFalse($payload['success']);
        }
    }

    public function test_distinct_failure_reasons_map_to_actionable_diagnostic_codes_without_collapsing(): void
    {
        $glare = BiometricErrorCode::payload('LIVE_FACE_GLARE');
        $this->assertSame(BiometricErrorCode::FACE_GLARE_DETECTED, $glare['error_code']);
        $this->assertSame(422, BiometricErrorCode::httpStatus($glare['error_code']));
        $this->assertStringContainsStringIgnoringCase('glare', $glare['message']);

        $motion = BiometricErrorCode::payload('LIVENESS_MOTION_INSUFFICIENT');
        $this->assertSame(BiometricErrorCode::LIVENESS_MOTION_REQUIRED, $motion['error_code']);
        $this->assertSame(422, BiometricErrorCode::httpStatus($motion['error_code']));
        $this->assertStringContainsStringIgnoringCase('blink', $motion['message']);

        // An unclear picture is not a request to move, and never counts as proven liveness.
        $unclear = BiometricErrorCode::payload('LIVENESS_UNCERTAIN');
        $this->assertSame(BiometricErrorCode::LIVENESS_VERIFICATION_FAILED, $unclear['error_code']);
        $matcher = app(\App\Services\LiveProfileFaceMatcher::class);
        $this->assertStringContainsString('light', $matcher->message('LIVENESS_UNCERTAIN'));
        $this->assertStringContainsString('blink', $matcher->message('LIVENESS_MOTION_INSUFFICIENT'));

        $timeout = BiometricErrorCode::payload('MATCHER_TIMEOUT');
        $this->assertSame(BiometricErrorCode::LIVENESS_NETWORK_TIMEOUT, $timeout['error_code']);
        $this->assertSame(504, BiometricErrorCode::httpStatus($timeout['error_code']));
        $this->assertStringContainsStringIgnoringCase('timed out', $timeout['message']);

        $spoof = BiometricErrorCode::payload('LIVENESS_FAILED');
        $this->assertSame(BiometricErrorCode::LIVENESS_VERIFICATION_FAILED, $spoof['error_code']);

        $rateLimit = BiometricErrorCode::payload('FACE_ATTEMPTS_EXHAUSTED');
        $this->assertSame(BiometricErrorCode::LIVENESS_RATE_LIMITED, $rateLimit['error_code']);
        $this->assertSame(429, BiometricErrorCode::httpStatus($rateLimit['error_code']));
    }

    public function test_local_live_enrollment_returns_specific_glare_and_timeout_diagnostic_codes(): void
    {
        config([
            'biometric.face_provider' => 'local_live',
            'face_match.detector_model' => __FILE__,
            'face_match.recognizer_model' => __FILE__,
            'face_match.attendance_pad_model' => __FILE__,
        ]);
        $student = $this->createStudent('2026-7707');
        $this->actingAs($student)->withCredentials()->withCookie(config('session.cookie'), app('session')->getId());

        $this->mock(FaceMatcherProcess::class)->shouldReceive('run')
            ->twice()
            ->andReturn(
                ['valid' => false, 'code' => 'LIVE_FACE_GLARE'],
                ['valid' => false, 'ok' => false, 'match' => false, 'code' => 'MATCHER_TIMEOUT']
            );

        $authToken = $this->confirmBiometricAction('profile.face.start', 'StudentPass123!');

        // Attempt 1: glare on glasses returns FACE_GLARE_DETECTED (not LIVENESS_VERIFICATION_FAILED)
        $s1 = $this->withHeaders(['X-Biometric-Authorization' => $authToken])
            ->postJson(route('biometrics.face.enroll.session'), ['consent_accepted' => true, 'adult_confirmed' => true])
            ->assertOk()->json('session_id');
        $frames1 = [
            UploadedFile::fake()->image('g1.jpg', 240, 240),
            UploadedFile::fake()->image('g2.jpg', 241, 240),
            UploadedFile::fake()->image('g3.jpg', 242, 240),
        ];
        $this->withHeaders(['X-Biometric-Authorization' => $authToken])
            ->postJson(route('biometrics.face.enroll.complete'), [
                'session_id' => $s1,
                'face_images' => $frames1,
            ])->assertUnprocessable()
            ->assertJsonPath('error_code', BiometricErrorCode::FACE_GLARE_DETECTED);

        // Attempt 2: matcher timeout returns 504 LIVENESS_NETWORK_TIMEOUT
        $s2 = $this->withHeaders(['X-Biometric-Authorization' => $authToken])
            ->postJson(route('biometrics.face.enroll.session'), ['consent_accepted' => true, 'adult_confirmed' => true])
            ->assertOk()->json('session_id');
        $frames2 = [
            UploadedFile::fake()->image('t1.jpg', 243, 240),
            UploadedFile::fake()->image('t2.jpg', 244, 240),
            UploadedFile::fake()->image('t3.jpg', 245, 240),
        ];
        $this->withHeaders(['X-Biometric-Authorization' => $authToken])
            ->postJson(route('biometrics.face.enroll.complete'), [
                'session_id' => $s2,
                'face_images' => $frames2,
            ])->assertStatus(504)
            ->assertJsonPath('error_code', BiometricErrorCode::LIVENESS_NETWORK_TIMEOUT);
    }

    public function test_replacing_a_face_needs_the_password_and_records_whether_the_person_looks_the_same(): void
    {
        config([
            'biometric.face_provider' => 'local_live',
            'face_match.detector_model' => __FILE__,
            'face_match.recognizer_model' => __FILE__,
            'face_match.attendance_pad_model' => __FILE__,
        ]);
        $student = $this->createStudent('2026-7710');
        $this->actingAs($student)->withCredentials()->withCookie(config('session.cookie'), app('session')->getId());
        $embedding = static function (int $axis): string {
            $values = array_fill(0, 128, 0.0);
            $values[$axis] = 1.0;
            return base64_encode(pack('g*', ...$values));
        };
        $ready = fn (int $axis): array => ['valid' => true, 'code' => 'PROFILE_READY', 'liveness_passed' => true,
            'frame_count' => 3, 'reference_index' => 0, 'computed_reference_embeddings' => array_fill(0, 3, $embedding($axis))];
        $this->mock(FaceMatcherProcess::class)->shouldReceive('run')->times(3)
            ->andReturn($ready(0), $ready(0), $ready(5));
        $consent = ['consent_accepted' => true, 'adult_confirmed' => true, 'replace_existing' => true];

        $this->postJson(route('biometrics.face.enroll.session'), $consent)->assertUnprocessable()
            ->assertSee('Confirm your account password');

        foreach ([null, true, false] as $round => $expected) {
            $this->travel(5)->seconds();
            $token = $this->confirmBiometricAction('profile.face.start', 'StudentPass123!');
            $session = $this->withHeaders(['X-Biometric-Authorization' => $token])
                ->postJson(route('biometrics.face.enroll.session'), $consent)->assertOk()->json('session_id');
            $frames = array_map(fn (int $i) => UploadedFile::fake()->image("r$round$i.jpg", 300 + 3 * $round + $i, 240), [0, 1, 2]);
            $this->withHeaders(['X-Biometric-Authorization' => $token])
                ->postJson(route('biometrics.face.enroll.complete'), ['session_id' => $session, 'face_images' => $frames])
                ->assertOk();
            $log = \Spatie\Activitylog\Models\Activity::where('log_name', 'biometric')->latest('id')->first();
            $this->assertSame('Updated live camera face enrollment', $log->description);
            $this->assertSame($expected, $log->properties['matches_previous_face']);
        }
    }
}
