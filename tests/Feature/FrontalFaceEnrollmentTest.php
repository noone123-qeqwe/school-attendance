<?php

namespace Tests\Feature;

use App\Models\ProfileFacePhoto;
use App\Models\User;
use App\Services\FaceAttendanceConsent;
use App\Services\FaceMatcherProcess;
use App\Services\FaceReferenceEmbeddingCache;
use App\Services\ProfileFacePhotoService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

class FrontalFaceEnrollmentTest extends TestCase
{
    use RefreshDatabase;

    private const ADULT = ['consent_accepted' => true, 'adult_confirmed' => true];

    private ?string $faceAuthorization = null;

    private function account(string $role = 'student'): User
    {
        config([
            'face_match.detector_model' => __FILE__,
            'face_match.recognizer_model' => __FILE__,
            'face_match.attendance_pad_model' => __FILE__,
            'face_match.reference_cache_ttl' => 300,
        ]);
        $user = User::forceCreate([
            'name' => 'Fixture', 'email' => $role.'@example.test', 'student_number' => '6726112',
            'role' => $role, 'password' => bcrypt('Fixture!123'), 'is_active' => true, 'email_verified_at' => now(),
        ]);
        $this->actingAs($user)->withCredentials()->withCookie(config('session.cookie'), app('session')->getId());

        return $user;
    }

    private function frames(): array
    {
        return array_map(fn ($i) => UploadedFile::fake()->image("sample-$i.jpg", 240 + $i, 240), [0, 1, 2]);
    }

    private function ticket(array $data = self::ADULT): string
    {
        $this->faceAuthorization = $this->confirmBiometricAction('profile.face.start', 'Fixture!123');
        $response = $this->withHeaders(['X-Biometric-Authorization' => $this->faceAuthorization])
            ->postJson(route('profile.face.start'), $data)->assertOk()
            ->assertJsonPath('frame_count', 3)->assertJsonPath('min_elapsed_ms', 3500);
        $this->rememberSessionCookie($response);
        $ticket = $response->json('id');
        $this->travel(4)->seconds();

        return $ticket;
    }

    private function ready(): array
    {
        return [
            'valid' => true, 'code' => 'PROFILE_READY', 'frame_count' => 3,
            'liveness_passed' => true, 'reference_index' => 1,
            'computed_reference_embeddings' => [base64_encode(str_repeat(pack('g', 0.1), 128))],
        ];
    }

    public function test_registration_requires_live_consistent_samples_and_commits_only_the_selected_reference(): void
    {
        $student = $this->account();
        $ready = $this->ready();
        $selected = null;
        $this->mock(FaceMatcherProcess::class)->shouldReceive('run')->once()->andReturnUsing(
            function (array $payload) use (&$selected, $ready) {
                $this->assertSame('enroll_frontal', $payload['mode']);
                $this->assertSame((float) config('face_match.threshold'), $payload['threshold']);
                $this->assertSame((float) config('face_match.attendance_pad_threshold'), $payload['pad_threshold']);
                $this->assertCount(3, $payload['frames_b64']);
                $selected = base64_decode($payload['frames_b64'][1]);

                return $ready;
            }
        );
        $ticket = $this->ticket();
        $body = ['face_challenge' => $ticket, 'face_images' => $this->frames()] + self::ADULT;
        $this->withHeaders(['X-Biometric-Authorization' => $this->faceAuthorization])
            ->postJson(route('profile.face.enroll'), $body)->assertOk()
            ->assertJsonPath('success', true)->assertJsonMissingPath('computed_reference_embeddings');
        $this->assertTrue(app(FaceAttendanceConsent::class)->approved($student));
        $this->assertSame([$selected], app(ProfileFacePhotoService::class)->cameraReferences($student));
        $this->assertStringNotContainsString(base64_encode($selected), ProfileFacePhoto::findOrFail($student->id)->image_ciphertext);
        $cache = app(FaceReferenceEmbeddingCache::class);
        $meta = $cache->metadata($student->id, true);
        $this->assertSame($ready['computed_reference_embeddings'], $cache->get($student->id, $meta['version']));
        $this->faceAuthorization = $this->confirmBiometricAction('profile.face.start', 'Fixture!123');
        $this->withHeaders(['X-Biometric-Authorization' => $this->faceAuthorization])
            ->postJson(route('profile.face.enroll'), $body)->assertUnprocessable()->assertJsonPath('code', 'FACE_CHALLENGE_INVALID');
        $this->postJson(route('profile.face.start'), ['current_password' => 'Fixture!123'])->assertStatus(409);
        $body['face_challenge'] = $this->ticket(['replace_existing' => true]);
        $this->withHeaders(['X-Biometric-Authorization' => $this->faceAuthorization])
            ->postJson(route('profile.face.enroll'), $body)->assertUnprocessable()->assertJsonPath('code', 'LIVENESS_FAILED');
    }

    public function test_face_enrollment_retry_reuses_the_same_authorization_after_a_failed_submission(): void
    {
        $student = $this->account();
        $this->mock(FaceMatcherProcess::class)->shouldReceive('run')->once()->andReturn($this->ready());
        $this->faceAuthorization = $this->confirmBiometricAction('profile.face.start', 'Fixture!123');
        $ticket = $this->withHeaders(['X-Biometric-Authorization' => $this->faceAuthorization])
            ->postJson(route('profile.face.start'), self::ADULT)->assertOk()->json('id');
        $this->travel(4)->seconds();

        $this->withHeaders(['X-Biometric-Authorization' => $this->faceAuthorization])
            ->postJson(route('profile.face.enroll'), [
                'face_challenge' => $ticket, 'face_images' => array_slice($this->frames(), 0, 2),
            ] + self::ADULT)->assertUnprocessable();

        $this->withHeaders(['X-Biometric-Authorization' => $this->faceAuthorization])
            ->postJson(route('profile.face.enroll'), [
                'face_challenge' => $ticket, 'face_images' => $this->frames(),
            ] + self::ADULT)->assertOk()->assertJsonPath('success', true);
        $this->assertTrue(app(ProfileFacePhotoService::class)->hasCameraEnrollment($student));
        $this->postJson(route('biometrics.verify-password'), ['scope' => 'profile.face.start'])
            ->assertForbidden()->assertJsonPath('code', 'REAUTHORIZATION_REVOKED');
    }

    public function test_single_photo_missing_adult_confirmation_and_expired_or_fast_capture_cannot_enroll(): void
    {
        $student = $this->account();
        $this->mock(FaceMatcherProcess::class)->shouldNotReceive('run');
        $this->postJson(route('profile.face.start'), ['consent_accepted' => true, 'current_password' => 'Fixture!123'])
            ->assertUnprocessable()->assertJsonPath('code', 'CONSENT_REQUIRED');
        $this->faceAuthorization = $this->confirmBiometricAction('profile.face.start', 'Fixture!123');
        $this->withHeaders(['X-Biometric-Authorization' => $this->faceAuthorization])
            ->postJson(route('profile.face.enroll'), ['face_image' => $this->frames()[0]] + self::ADULT)->assertUnprocessable();
        $ticket = $this->withHeaders(['X-Biometric-Authorization' => $this->faceAuthorization])
            ->postJson(route('profile.face.start'), self::ADULT)->assertOk()->json('id');
        $body = ['face_challenge' => $ticket, 'face_images' => $this->frames()] + self::ADULT;
        $this->withHeaders(['X-Biometric-Authorization' => $this->faceAuthorization])
            ->postJson(route('profile.face.enroll'), $body)->assertUnprocessable()->assertJsonPath('code', 'FACE_CHALLENGE_INVALID');
        $this->travel(71)->seconds();
        $this->withHeaders(['X-Biometric-Authorization' => $this->faceAuthorization])
            ->postJson(route('profile.face.enroll'), $body)->assertUnprocessable()->assertJsonPath('code', 'FACE_CHALLENGE_INVALID');
        $this->assertFalse(app(FaceAttendanceConsent::class)->approved($student));
        $this->assertDatabaseCount('profile_face_photos', 0);
    }

    public function test_failed_replacement_preserves_prior_enrollment_and_guardian_consent(): void
    {
        $student = $this->account();
        $admin = User::forceCreate([
            'name' => 'School', 'email' => 'school@example.test', 'student_number' => 'AD001',
            'password' => bcrypt('Fixture!123'), 'role' => 'admin', 'admin_sub_role' => 'super_admin', 'is_active' => true,
        ]);
        app(FaceAttendanceConsent::class)->update($student, $admin, 'guardian');
        $photos = app(ProfileFacePhotoService::class);
        $original = $this->frames()[0]->get();
        $photos->saveCameraEnrollment($student, $original);
        $this->mock(FaceMatcherProcess::class)->shouldReceive('run')->once()
            ->andReturn(['valid' => false, 'code' => 'LIVE_IMAGE_BLURRY']);
        $ticket = $this->ticket(['replace_existing' => true]);
        $this->withHeaders(['X-Biometric-Authorization' => $this->faceAuthorization])->postJson(route('profile.face.enroll'), [
            'face_challenge' => $ticket, 'face_images' => $this->frames(),
        ])->assertUnprocessable()->assertJsonPath('code', 'LIVE_IMAGE_BLURRY');
        $this->assertSame([$original], $photos->cameraReferences($student));
        $this->assertDatabaseHas('face_attendance_consents', ['student_id' => $student->id, 'source' => 'guardian']);
    }

    public function test_invalid_success_response_fails_closed_before_consent_or_storage(): void
    {
        $student = $this->account();
        $this->mock(FaceMatcherProcess::class)->shouldReceive('run')->once()
            ->andReturn(['liveness_passed' => false] + $this->ready());
        $ticket = $this->ticket();
        $this->withHeaders(['X-Biometric-Authorization' => $this->faceAuthorization])->postJson(route('profile.face.enroll'), [
            'face_challenge' => $ticket, 'face_images' => $this->frames(),
        ] + self::ADULT)->assertStatus(503);
        $this->assertFalse(app(FaceAttendanceConsent::class)->approved($student));
        $this->assertDatabaseCount('profile_face_photos', 0);
    }

    public function test_teacher_face_enrollment_requires_password_and_consent(): void
    {
        $teacher = $this->account('teacher');
        $this->postJson(route('profile.face.start'), ['consent_accepted' => true, 'current_password' => 'wrong'])->assertUnprocessable();
        $this->postJson(route('profile.face.start'), ['current_password' => 'Fixture!123'])
            ->assertUnprocessable()->assertJsonPath('code', 'CONSENT_REQUIRED');
        $this->mock(FaceMatcherProcess::class)->shouldReceive('run')->once()->andReturn($this->ready());
        $this->faceAuthorization = $this->confirmBiometricAction('profile.face.start', 'Fixture!123');
        $ticket = $this->withHeaders(['X-Biometric-Authorization' => $this->faceAuthorization])
            ->postJson(route('profile.face.start'), ['consent_accepted' => true])->assertOk()->json('id');
        $this->travel(4)->seconds();
        $enrollment = $this->withHeaders(['X-Biometric-Authorization' => $this->faceAuthorization])
            ->postJson(route('profile.face.enroll'), [
                'face_challenge' => $ticket, 'face_images' => $this->frames(), 'consent_accepted' => true,
            ]);
        $enrollment->assertOk();
        $this->rememberSessionCookie($enrollment);
        $this->assertTrue(app(ProfileFacePhotoService::class)->hasCameraEnrollment($teacher));
        $this->deleteJson(route('profile.face.withdraw'), ['current_password' => 'wrong'])->assertUnprocessable();
        $this->deleteJson(route('profile.face.withdraw'), ['current_password' => 'Fixture!123'])->assertRedirect();
        $this->assertFalse(app(ProfileFacePhotoService::class)->hasCameraEnrollment($teacher));
    }

    public function test_parent_cannot_enroll_a_face(): void
    {
        $this->account('parent');
        $authorization = $this->confirmBiometricAction('profile.face.start', 'Fixture!123');
        $this->withHeaders(['X-Biometric-Authorization' => $authorization])
            ->postJson(route('profile.face.start'), self::ADULT)->assertForbidden();
        $this->withHeaders(['X-Biometric-Authorization' => $authorization])
            ->postJson(route('profile.face.enroll'), self::ADULT)->assertForbidden();
    }
}
