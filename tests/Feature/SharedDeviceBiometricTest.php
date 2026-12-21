<?php

namespace Tests\Feature;

use App\Models\AttendanceSession;
use App\Models\User;
use App\Services\FaceAttendanceChallenge;
use App\Services\FaceAttendanceConsent;
use App\Services\FaceChallengeChunkStore;
use App\Services\FaceReferenceEmbeddingCache;
use App\Services\ProfileFacePhotoService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Tests\TestCase;

class SharedDeviceBiometricTest extends TestCase
{
    use RefreshDatabase;
    use \Tests\SignsLoginDeviceChallenges;

    private function student(int $number): User
    {
        return User::forceCreate([
            'name' => 'Fixture '.$number, 'email' => "fixture-{$number}@example.test",
            'student_number' => '672611'.$number, 'role' => 'student',
            'password' => bcrypt("Fixture!123{$number}"), 'email_verified_at' => now(), 'is_active' => true,
        ]);
    }

    private function browser(User $user): Request
    {
        $request = Request::create('/', 'POST', ['token' => 'test-qr']);
        $request->setLaravelSession(new Store('test', new ArraySessionHandler(120)));
        $request->session()->start();
        $request->setUserResolver(fn () => $user);

        return $request;
    }

    public function test_two_browsers_can_check_the_same_account_without_overwriting_or_exchanging_tickets(): void
    {
        $one = $this->student(1);
        $two = $this->student(2);
        $a = $this->browser($one);
        $b = $this->browser($one);
        $service = app(FaceAttendanceChallenge::class);
        $first = $service->issueForLogin($a, $one)['id'];
        $second = $service->issueForLogin($b, $one)['id'];
        $this->travel(4)->seconds();
        $a->merge(['face_challenge' => $second]);
        $b->merge(['face_challenge' => $first]);
        $this->assertNull($service->inspectForLogin($a, $one));
        $this->assertNull($service->inspectForLogin($b, $one));
        foreach ([[$a, $first], [$b, $second]] as [$request, $id]) {
            $request->merge(['face_challenge' => $id]);
            $this->assertNull($service->inspectForLogin($request, $two));
            $this->assertNotNull($service->inspectForLogin($request, $one));
            $this->assertCount(5, $service->consumeForLogin($request, $one));
            $this->assertNull($service->consumeForLogin($request, $one));
        }
    }

    public function test_cached_samples_templates_and_qr_tickets_cannot_cross_account_or_browser_boundaries(): void
    {
        $one = $this->student(1);
        $two = $this->student(2);
        $a = $this->browser($one);
        $b = $this->browser($one);
        $service = app(FaceAttendanceChallenge::class);
        $session = new AttendanceSession();
        $session->forceFill(['id' => 72, 'session_ends_at' => now()->addMinutes(10)]);
        $first = $service->issue($a, $session)['id'];
        $second = $service->issue($b, $session)['id'];
        $a->merge(['face_challenge' => $first]);
        $b->merge(['face_challenge' => $first]);
        $this->assertNull($service->inspect($b, $session));
        $this->assertNotNull($service->inspect($a, $session));

        $chunks = app(FaceChallengeChunkStore::class);
        $binding = $service->bindingForAttendance($a);
        $this->assertTrue($chunks->put($one->id, $binding, $first, 0, ['fixture' => 1], hash('sha256', 'fixture'), 60));
        $this->assertCount(1, $chunks->peekAll($one->id, $binding, $first));
        $this->assertSame([], $chunks->peekAll($two->id, $binding, $first));
        $this->assertSame([], $chunks->peekAll($one->id, $service->bindingForAttendance($b), $first));
        $this->assertSame([], $chunks->peekAll($one->id, $binding, $second));

        config(['face_match.reference_cache_ttl' => 300]);
        $cache = app(FaceReferenceEmbeddingCache::class);
        $sample = [base64_encode(str_repeat(pack('g', 0.1), 128))];
        $cache->put($one->id, 'version-1', $sample);
        $this->assertSame($sample, $cache->get($one->id, 'version-1'));
        $this->assertNull($cache->get($two->id, 'version-1'));
        $this->assertNull($cache->get($one->id, 'version-2'));
        $this->travel(4)->seconds();
        $b->merge(['face_challenge' => $second]);
        $this->assertCount(5, $service->consume($a, $session));
        $this->assertCount(5, $service->consume($b, $session));
        $this->assertNull($service->consume($a, $session));
    }

    public function test_new_sign_in_attempt_and_password_login_discard_previous_account_state(): void
    {
        $one = $this->student(1);
        $two = $this->student(2);
        $this->postJson(route('webauthn.setup.options'), [
            'identifier' => $one->email, 'password' => 'Fixture!1231', 'consent_accepted' => true,
        ])->assertForbidden()->assertSessionMissing('webauthn.setup_user_id');
        $this->postJson(route('webauthn.login.options'), ['identifier' => $two->email])
            ->assertSessionMissing('webauthn.setup_user_id')->assertSessionMissing('webauthn.register_challenge');

        $this->withSession(['webauthn' => ['face_binding' => 'old', 'login' => ['user_id' => $one->id]],
            'bound_device_hash' => 'previous-device']);
        $login = $this->post(route('login.submit'), ['identifier' => $two->email, 'password' => 'Fixture!1232', 'device_key' => 'fixture-2'])
            ->assertRedirect()->assertSessionMissing('webauthn')->assertCookieMissing(auth()->getRecallerName());
        $this->assertAuthenticatedAs($two);
        $this->assertNotSame('previous-device', session('bound_device_hash'));

        $this->postJson(route('webauthn.setup.options'), [
            'identifier' => $one->email, 'password' => 'Fixture!1231', 'consent_accepted' => true,
        ])->assertForbidden()->assertSessionMissing('webauthn.setup_user_id');
        $this->assertAuthenticatedAs($two);
        $this->getJson(route('webauthn.register.options'))->assertForbidden();
        $this->authorizeBrowser('Fixture!1232');
        $this->authorizedBiometricOptions()->assertOk()->assertSessionHas('webauthn.register_challenge');
        $this->post(route('logout'))->assertRedirect(route('login'))->assertSessionMissing('webauthn')
            ->assertSessionMissing('bound_device_hash');
        $this->assertGuest();
    }

    public function test_enrollment_needs_account_password_and_rejects_foreign_id_or_ticket(): void
    {
        config(['face_match.detector_model' => __FILE__, 'face_match.recognizer_model' => __FILE__,
            'face_match.attendance_pad_model' => __FILE__]);
        $one = $this->student(1);
        $two = $this->student(2);
        $consent = ['consent_accepted' => true, 'adult_confirmed' => true];
        $this->actingAs($one)->withCredentials()->withCookie(config('session.cookie'), app('session')->getId());
        $this->postJson(route('profile.face.start'), $consent + ['current_password' => 'Fixture!1232'])
            ->assertUnprocessable()->assertJsonValidationErrors('current_password');
        $proof = ['current_password' => 'Fixture!1231'] + $consent;
        $this->postJson(route('profile.face.start'), $proof + ['student_id' => $two->id])
            ->assertUnprocessable()->assertJsonValidationErrors('student_id');
        $this->authorizeBrowser('Fixture!1231');
        $this->withCookie(config('session.cookie'), app('session')->getId());
        $this->postJson(route('webauthn.register'), $proof + ['user_id' => $two->id])
            ->assertUnprocessable()->assertJsonValidationErrors('user_id');
        $this->postJson(route('webauthn.register'), $consent + ['current_password' => 'Fixture!1232'])
            ->assertUnprocessable()->assertJsonValidationErrors('current_password');
        $faceAuthorization = $this->confirmBiometricAction('profile.face.start', 'Fixture!1231');
        $ticket = $this->withHeaders(['X-Biometric-Authorization' => $faceAuthorization])
            ->postJson(route('profile.face.start'), $consent)->assertOk()->json('id');
        $this->travel(4)->seconds();
        $logout = $this->post(route('logout'));
        $logout->assertRedirect(route('login'));
        $this->rememberSessionCookie($logout);
        $this->actingAs($two);
        $otherAuthorization = $this->confirmBiometricAction('profile.face.start', 'Fixture!1232');
        $this->withHeaders(['X-Biometric-Authorization' => $otherAuthorization])
            ->postJson(route('profile.face.enroll'), $consent + [
                'face_challenge' => $ticket,
                'face_images' => array_map(fn ($i) => UploadedFile::fake()->image("$i.jpg", 240 + $i, 240), [0, 1, 2]),
            ])->assertUnprocessable()->assertJsonPath('code', 'FACE_CHALLENGE_INVALID');
        foreach ([$one, $two] as $student) {
            $this->assertFalse(app(ProfileFacePhotoService::class)->hasCameraEnrollment($student));
            $this->assertSame(0, $student->webauthnCredentials()->count());
        }
    }

    public function test_switching_accounts_keeps_both_private_references_and_rejects_stale_face_login(): void
    {
        config(['face_match.detector_model' => __FILE__, 'face_match.recognizer_model' => __FILE__,
            'face_match.attendance_pad_model' => __FILE__, 'face_match.reference_cache_ttl' => 300]);
        $one = $this->student(1);
        $two = $this->student(2);
        $photos = app(ProfileFacePhotoService::class);
        $refs = [];
        foreach ([$one, $two] as $student) {
            $refs[$student->id] = UploadedFile::fake()->image('sample.jpg', 240 + $student->id, 240)->get();
            $photos->saveCameraEnrollment($student, $refs[$student->id]);
            app(FaceAttendanceConsent::class)->update($student, $student, 'adult_student');
        }
        $this->assertNotSame($refs[$one->id], $refs[$two->id]);
        foreach ([[$one, $two], [$two, $one]] as [$owner, $other]) {
            $ticket = $this->postJson(route('webauthn.face.options'), ['identifier' => $owner->email])
                ->assertOk()->json('face_challenge.id');
            $this->travel(4)->seconds();
            $this->postJson(route('webauthn.face.login'), [
                'identifier' => $other->email, 'face_challenge' => $ticket,
                'live_frames' => array_fill(0, 5, 'data:image/jpeg;base64,'.base64_encode($refs[$owner->id])),
            ])->assertUnprocessable()->assertJsonPath('code', 'FACE_CHALLENGE_INVALID');
            $this->assertGuest();

            $this->actingAs($other);
            $this->postJson(route('webauthn.face.options'), ['identifier' => $owner->email])
                ->assertStatus(409)->assertSessionMissing('webauthn.face_login');
            $this->assertSame([$refs[$other->id]], $photos->cameraReferences($other));
            $preview = $this->get(route('profile.face.enrollment.photo', ['student_id' => $owner->id]))
                ->assertOk()->assertHeader('Content-Type', 'image/jpeg');
            $this->assertSame(hash('sha256', $refs[$other->id]), hash('sha256', $preview->getContent()));
            $this->assertStringContainsString('no-store', $preview->headers->get('Cache-Control'));
            $this->post(route('logout'))->assertSessionMissing('webauthn');
        }
        $this->assertSame([$refs[$one->id]], $photos->cameraReferences($one));
        $this->assertSame([$refs[$two->id]], $photos->cameraReferences($two));
    }
}
