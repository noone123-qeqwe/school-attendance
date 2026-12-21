<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\WebauthnCredential;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class BiometricReauthGrantTest extends TestCase
{
    use RefreshDatabase;

    private function student(string $number = '2026-7741'): User
    {
        return User::forceCreate([
            'name' => 'Reauth Test Student',
            'student_number' => $number,
            'course' => 'BSIT',
            'year_level' => '2',
            'email' => $number.'@example.test',
            'password' => Hash::make('CorrectPassword!123'),
            'role' => 'student',
            'is_active' => true,
        ]);
    }

    private function credential(User $user, string $id = 'cmVhdXRoLWNyZWQ'): WebauthnCredential
    {
        return WebauthnCredential::create([
            'user_id' => $user->id,
            'credential_id' => $id,
            'public_key' => '-----BEGIN PUBLIC KEY----- test',
            'device_name' => 'Original device',
            'biometric_type' => 'device_lock',
            'sign_count' => 0,
        ]);
    }

    private function issue(User $user, string $scope = 'webauthn.rename'): string
    {
        $this->withCredentials()->withSession(['device_usage' => [
            'mode' => 'personal', 'authenticated_at' => now()->timestamp,
            'last_activity' => now()->timestamp, 'prompt' => false, 'remember' => false,
        ]])->actingAs($user);
        return $this->confirmBiometricAction($scope, 'CorrectPassword!123');
    }

    public function test_a_scoped_grant_survives_operation_failures_and_can_be_retrieved_for_a_retry(): void
    {
        $user = $this->student();
        $credential = $this->credential($user);
        $token = $this->issue($user);
        $this->postJson(route('biometrics.verify-password'), ['scope' => 'webauthn.rename'])
            ->assertOk()->assertJsonPath('token', $token);

        // A failed action (such as an outdated credential identifier) must not consume the grant.
        $this->withHeaders(['X-Biometric-Authorization' => $token])
            ->patchJson(route('webauthn.rename'), [
                'credential_id' => 'missing-credential', 'device_name' => 'Renamed device',
            ])->assertNotFound()->assertJsonPath('code', 'CREDENTIAL_NOT_FOUND');

        $this->postJson(route('biometrics.verify-password'), ['scope' => 'webauthn.rename'])
            ->assertOk()->assertJsonPath('token', $token);

        // The same grant can retry the same operation without sending or rechecking a password.
        $this->withHeaders(['X-Biometric-Authorization' => $token])
            ->patchJson(route('webauthn.rename'), [
                'credential_id' => $credential->credential_id, 'device_name' => 'Renamed device',
            ])->assertOk()->assertJsonPath('device.device_name', 'Renamed device');
        $this->assertSame('Renamed device', $credential->fresh()->device_name);

        $this->postJson(route('biometrics.verify-password'), ['scope' => 'webauthn.rename'])
            ->assertForbidden()->assertJsonPath('code', 'REAUTHORIZATION_REVOKED');
        $this->withHeaders(['X-Biometric-Authorization' => $token])
            ->patchJson(route('webauthn.rename'), [
                'credential_id' => $credential->credential_id, 'device_name' => 'Replay must fail',
            ])->assertForbidden()->assertJsonPath('code', 'REAUTHORIZATION_REVOKED');
        $this->assertSame('Renamed device', $credential->fresh()->device_name);
    }

    public function test_a_grant_cannot_be_reused_for_a_different_sensitive_action(): void
    {
        $user = $this->student();
        $credential = $this->credential($user);
        $token = $this->issue($user, 'webauthn.rename');

        $this->withHeaders(['X-Biometric-Authorization' => $token])
            ->deleteJson(route('webauthn.remove'), ['credential_id' => $credential->credential_id])
            ->assertUnprocessable()->assertJsonPath('code', 'REAUTHENTICATION_REQUIRED');
        $this->assertNull($credential->fresh()->revoked_at);
    }

    public function test_expired_grants_are_rejected_and_reported_as_expired(): void
    {
        $user = $this->student();
        $token = $this->issue($user);

        $this->travel(301)->seconds();
        $this->postJson(route('biometrics.verify-password'), ['scope' => 'webauthn.rename'])
            ->assertForbidden()->assertJsonPath('code', 'REAUTHORIZATION_EXPIRED');
        $this->withHeaders(['X-Biometric-Authorization' => $token])
            ->patchJson(route('webauthn.rename'), ['credential_id' => 'missing', 'device_name' => 'Retry'])
            ->assertForbidden()->assertJsonPath('code', 'REAUTHORIZATION_EXPIRED');
        $this->travelBack();
    }

    public function test_grants_can_be_revoked_and_cannot_be_replayed_after_revocation(): void
    {
        $user = $this->student();
        $credential = $this->credential($user);
        $token = $this->issue($user);

        $this->withHeaders(['X-Biometric-Authorization' => $token])
            ->postJson(route('biometrics.revoke-authorization'), ['scope' => 'webauthn.rename'])
            ->assertOk()->assertJsonPath('success', true);
        $this->withHeaders(['X-Biometric-Authorization' => $token])
            ->patchJson(route('webauthn.rename'), [
                'credential_id' => $credential->credential_id, 'device_name' => 'Must not save',
            ])->assertForbidden()->assertJsonPath('code', 'REAUTHORIZATION_REVOKED');
        $this->assertSame('Original device', $credential->fresh()->device_name);
    }

    public function test_removing_a_device_uses_its_own_grant_and_revokes_it_after_success(): void
    {
        $user = $this->student();
        $credential = $this->credential($user);
        $token = $this->issue($user, 'webauthn.remove');

        $this->withHeaders(['X-Biometric-Authorization' => $token])
            ->deleteJson(route('webauthn.remove'), ['credential_id' => $credential->credential_id])
            ->assertOk()->assertJsonPath('success', true);
        $this->assertNotNull($credential->fresh()->revoked_at);
        $this->withHeaders(['X-Biometric-Authorization' => $token])
            ->deleteJson(route('webauthn.remove'), ['credential_id' => $credential->credential_id])
            ->assertForbidden()->assertJsonPath('code', 'REAUTHORIZATION_REVOKED');
    }

    public function test_profile_picture_removal_uses_its_scoped_grant(): void
    {
        $user = $this->student();
        $token = $this->issue($user, 'profile.image.delete');

        $this->withHeaders(['X-Biometric-Authorization' => $token])
            ->deleteJson(route('profile.image.delete'))->assertOk()
            ->assertJsonPath('success', true)->assertJsonPath('has_custom', false);
        $this->postJson(route('biometrics.verify-password'), ['scope' => 'profile.image.delete'])
            ->assertForbidden()->assertJsonPath('code', 'REAUTHORIZATION_REVOKED');
    }

    public function test_logout_ends_the_session_that_holds_a_grant(): void
    {
        $user = $this->student();
        $this->issue($user);
        $logout = $this->post(route('logout'));
        $logout->assertRedirect(route('login'));
        $this->rememberSessionCookie($logout);

        $this->postJson(route('biometrics.verify-password'), ['scope' => 'webauthn.rename'])
            ->assertUnauthorized();
    }

    public function test_password_change_revokes_previously_issued_grants(): void
    {
        $user = $this->student();
        $credential = $this->credential($user);
        $token = $this->issue($user);
        $user->forceFill(['password' => Hash::make('NewPassword!456')])->save();

        $this->withHeaders(['X-Biometric-Authorization' => $token])
            ->patchJson(route('webauthn.rename'), [
                'credential_id' => $credential->credential_id, 'device_name' => 'Must not save',
            ])->assertUnauthorized();
        $this->assertSame('Original device', $credential->fresh()->device_name);
    }

    public function test_grant_cannot_be_transferred_to_another_authenticated_account(): void
    {
        $owner = $this->student();
        $other = $this->student('2026-7742');
        $otherCredential = $this->credential($other, 'b3RoZXItY3JlZA');
        $token = $this->issue($owner);

        $this->actingAs($other)->withHeaders(['X-Biometric-Authorization' => $token])
            ->patchJson(route('webauthn.rename'), [
                'credential_id' => $otherCredential->credential_id, 'device_name' => 'Must not save',
            ])->assertUnauthorized();
        $this->assertSame('Original device', $otherCredential->fresh()->device_name);
    }

    public function test_grant_scope_is_allowlisted_and_wrong_password_never_issues_a_token(): void
    {
        $this->actingAs($this->student());

        $this->postJson(route('biometrics.verify-password'), [
            'scope' => 'webauthn.remove', 'current_password' => 'wrong',
        ])->assertUnprocessable()->assertJsonPath('code', 'REAUTHENTICATION_FAILED')->assertJsonMissingPath('token');
        $this->postJson(route('biometrics.verify-password'), [
            'scope' => 'account.delete', 'current_password' => 'CorrectPassword!123',
        ])->assertUnprocessable()->assertJsonPath('code', 'INVALID_REAUTHORIZATION_SCOPE');
    }

    public function test_administrator_consent_grants_are_bound_to_one_student_and_action(): void
    {
        $service = app(\App\Services\BiometricReauthGrantService::class);

        $this->assertFalse($service->isAllowedScope('admin.student.face-attendance-consent.store'));
        $this->assertTrue($service->isAllowedScope('admin.student.face-attendance-consent.store:42'));
        $this->assertSame('admin.student.face-attendance-consent.store:42',
            $service->scopeForRouteName('admin.student.face-attendance-consent.store', '42'));
        $this->assertSame('admin.student.face-attendance-consent.destroy:42',
            $service->scopeForRouteName('admin.student.face-attendance-consent.destroy', '42'));
        $this->assertNull($service->scopeForRouteName('admin.student.face-attendance-consent.destroy'));

        config(['app.env' => 'local']);
        $admin = User::forceCreate([
            'name' => 'Super Admin', 'email' => 'reauth-admin@example.test',
            'password' => Hash::make('CorrectPassword!123'), 'role' => 'admin',
            'admin_sub_role' => 'super_admin', 'is_active' => true,
        ]);
        $first = $this->student('2026-7743');
        $second = $this->student('2026-7744');
        $scope = 'admin.student.face-attendance-consent.destroy:'.$first->getKey();
        $token = $this->issue($admin, $scope);

        $this->withHeaders(['X-Biometric-Authorization' => $token])
            ->deleteJson(route('admin.student.face-attendance-consent.destroy', $first))
            ->assertRedirect();
        $this->withHeaders(['X-Biometric-Authorization' => $token])
            ->deleteJson(route('admin.student.face-attendance-consent.destroy', $second))
            ->assertUnprocessable()->assertJsonPath('code', 'REAUTHENTICATION_REQUIRED');
    }

    public function test_face_registration_grant_persists_across_failed_capture_retries_and_revokes_on_cancel_or_success(): void
    {
        config([
            'face_match.detector_model' => __FILE__,
            'face_match.recognizer_model' => __FILE__,
            'face_match.attendance_pad_model' => __FILE__,
            'face_match.reference_cache_ttl' => 300,
        ]);

        $student = $this->student('2026-7745');
        $token = $this->issue($student, 'profile.face.start');

        $attempt = 0;
        $this->mock(\App\Services\FaceMatcherProcess::class, function ($mock) use (&$attempt): void {
            $mock->shouldReceive('run')->andReturnUsing(function (array $payload) use (&$attempt): array {
                if (($payload['mode'] ?? null) === 'health') {
                    return ['ok' => true, 'detector_ready' => true, 'recognizer_ready' => true, 'liveness_ready' => true];
                }
                $attempt++;
                if ($attempt === 1) {
                    return ['valid' => false, 'code' => 'LIVE_IMAGE_BLURRY', 'message' => "We couldn't capture your face clearly. Please try again."];
                }
                return [
                    'valid' => true,
                    'code' => 'PROFILE_READY',
                    'frame_count' => 3,
                    'liveness_passed' => true,
                    'reference_index' => 1,
                    'computed_reference_embeddings' => [base64_encode(str_repeat(pack('g', 0.1), 128))],
                ];
            });
        });

        $consent = ['consent_accepted' => true, 'adult_confirmed' => true];
        $makeFrames = fn (int $offset) => array_map(fn ($i) => \Illuminate\Http\UploadedFile::fake()->image("face-{$offset}-{$i}.jpg", 240 + $offset + $i, 240 + $offset), [0, 1, 2]);

        // Attempt 1: Challenge + failed blurry capture -> grant MUST stay valid for Retake/Retry!
        $c1 = $this->withHeaders(['X-Biometric-Authorization' => $token])
            ->postJson(route('profile.face.start'), $consent)
            ->assertOk()->json('id');
        $this->travel(4)->seconds();

        $this->withHeaders(['X-Biometric-Authorization' => $token])
            ->postJson(route('profile.face.enroll'), $consent + ['face_challenge' => $c1, 'face_images' => $makeFrames(0)])
            ->assertUnprocessable()->assertJsonPath('code', 'LIVE_IMAGE_BLURRY');

        // Confirming session grant returns the SAME token without requiring password again.
        $this->postJson(route('biometrics.verify-password'), ['scope' => 'profile.face.start'])
            ->assertOk()->assertJsonPath('token', $token);

        // Attempt 2 (Retake): Reuses same grant immediately -> succeeds -> grant is revoked.
        $c2 = $this->withHeaders(['X-Biometric-Authorization' => $token])
            ->postJson(route('profile.face.start'), $consent)
            ->assertOk()->json('id');
        $this->travel(4)->seconds();

        $this->withHeaders(['X-Biometric-Authorization' => $token])
            ->postJson(route('profile.face.enroll'), $consent + ['face_challenge' => $c2, 'face_images' => $makeFrames(10)])
            ->assertOk()->assertJsonPath('success', true);

        // Replay after success MUST fail as revoked.
        $this->postJson(route('biometrics.verify-password'), ['scope' => 'profile.face.start'])
            ->assertForbidden()->assertJsonPath('code', 'REAUTHORIZATION_REVOKED');

        // Cancellation also immediately revokes the grant.
        $cancelToken = $this->issue($student, 'profile.face.start');
        $this->withHeaders(['X-Biometric-Authorization' => $cancelToken])
            ->postJson(route('biometrics.revoke-authorization'), ['scope' => 'profile.face.start'])
            ->assertOk()->assertJsonPath('success', true);
        $this->withHeaders(['X-Biometric-Authorization' => $cancelToken])
            ->postJson(route('profile.face.start'), $consent + ['replace_existing' => true])
            ->assertForbidden()->assertJsonPath('code', 'REAUTHORIZATION_REVOKED');
        $this->travelBack();
    }

    public function test_device_binding_operations_support_scoped_grants_and_friendly_error_messages(): void
    {
        $student = $this->student('2026-7746');
        $this->actingAs($student);

        // Incorrect password returns exact friendly Section 6 message.
        $this->postJson(route('biometrics.verify-password'), [
            'scope' => 'device.bind',
            'current_password' => 'wrong-pass',
        ])->assertUnprocessable()
            ->assertJsonPath('code', 'REAUTHENTICATION_FAILED')
            ->assertJsonPath('message', 'The password you entered is incorrect. Please try again.');

        // Bind a device and lock it so the next bind attempt fails (423 Locked).
        $initialBindToken = $this->issue($student, 'device.bind');
        $this->withHeaders(['X-Biometric-Authorization' => $initialBindToken])
            ->postJson(route('device.bind'), ['device_key' => 'scoped-device-key-000'])
            ->assertOk();
        $this->postJson(route('device.lock'), ['reason' => 'test lock'])->assertOk();

        // Scoped device.bind grant survives a failed attempt (423 locked) and succeeds on retry after unlock!
        $token = $this->issue($student, 'device.bind');
        $this->withHeaders(['X-Biometric-Authorization' => $token])
            ->postJson(route('device.bind'), ['device_key' => 'scoped-device-key-001'])
            ->assertStatus(423);

        // Grant still valid after failure!
        $this->postJson(route('biometrics.verify-password'), ['scope' => 'device.bind'])
            ->assertOk()->assertJsonPath('token', $token);

        // Unlock using a separate device.unlock grant, then retry device.bind with the SAME original grant.
        $unlockOnce = $this->issue($student, 'device.unlock');
        $this->withHeaders(['X-Biometric-Authorization' => $unlockOnce])
            ->postJson(route('device.unlock'))
            ->assertOk();

        $this->withHeaders(['X-Biometric-Authorization' => $token])
            ->postJson(route('device.bind'), ['device_key' => 'scoped-device-key-001'])
            ->assertOk()->assertJsonPath('success', true);

        $this->postJson(route('biometrics.verify-password'), ['scope' => 'device.bind'])
            ->assertForbidden()->assertJsonPath('code', 'REAUTHORIZATION_REVOKED');

        // Expired grant returns exact friendly Section 6 expired message.
        $unlockToken = $this->issue($student, 'device.unlock');
        $this->travel(301)->seconds();
        $this->withHeaders(['X-Biometric-Authorization' => $unlockToken])
            ->postJson(route('device.unlock'))
            ->assertForbidden()
            ->assertJsonPath('code', 'REAUTHORIZATION_EXPIRED')
            ->assertJsonPath('message', 'Your verification session has expired. Please verify your identity again.');
        $this->travelBack();
    }
}
