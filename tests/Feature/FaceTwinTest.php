<?php

namespace Tests\Feature;

use App\Models\FaceBiometricEnrollment;
use App\Models\PeerVouchRequest;
use App\Models\User;
use App\Services\BorrowedDeviceAuthorizationService;
use App\Services\FaceAttendanceConsent;
use App\Services\FaceMatcherProcess;
use App\Services\FaceOwnershipGuard;
use App\Services\FaceReferenceEmbeddingCache;
use App\Services\FaceTwinService;
use App\Services\LiveProfileFaceMatcher;
use App\Services\PeerFaceVerifier;
use App\Services\ProfileFacePhotoService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Spatie\Activitylog\Models\Activity;
use Tests\Concerns\BuildsClasses;
use Tests\TestCase;

/** Confirmed twins may both use their face, with extra checks. */
class FaceTwinTest extends TestCase
{
    use BuildsClasses;
    use RefreshDatabase;

    private User $ana;
    private User $bea;
    private ?User $admin = null;
    private int $shots = 0;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'face_match.detector_model' => __FILE__,
            'face_match.recognizer_model' => __FILE__,
            'face_match.attendance_pad_model' => __FILE__,
        ]);
        // The admin two-step sign-in is covered by its own tests.
        config(['app.env' => 'local']);
        $this->ana = $this->makeUser('student', ['name' => 'Ana Twin']);
        $this->bea = $this->makeUser('student', ['name' => 'Bea Twin']);
    }

    private function face(int $seed = 1): string
    {
        mt_srand($seed);

        return base64_encode(pack('g*', ...array_map(fn () => mt_rand(-1000, 1000) / 1000, range(1, 128))));
    }

    private function saveFace(User $user, string $face): void
    {
        app(ProfileFacePhotoService::class)->saveCameraEnrollment($user, UploadedFile::fake()->image('face.jpg', 240, 240)->get());
        $cache = app(FaceReferenceEmbeddingCache::class);
        FaceBiometricEnrollment::create([
            'user_id' => $user->id, 'status' => 'enrolled', 'provider' => 'local_live', 'external_ref_id' => "local_live_{$user->id}",
            'reference_format' => 'sface-f32le-v1',
            'template_ciphertext' => $cache->encryptTemplate($cache->metadata($user->id, true)['version'], $user->id, [$face]),
        ]);
    }

    private function confirmTwins(): void
    {
        app(FaceTwinService::class)->link($this->bea, $this->ana, $this->makeAdmin());
    }

    private function asAdmin(string $route, User $student): array
    {
        $this->admin ??= $this->makeAdmin();
        $this->actingAs($this->admin)->withCredentials()->withCookie(config('session.cookie'), app('session')->getId());

        return ['X-Biometric-Authorization' => $this->confirmBiometricAction("admin.student.face-twins.$route:{$student->id}", 'password')];
    }

    /** @param array<string, mixed> $matcher */
    private function verify(array $matcher): array
    {
        $this->mock(FaceMatcherProcess::class)->shouldReceive('run')->once()
            ->withArgs(function (array $payload): bool {
                $this->assertSame([$this->face(2)], $payload['rival_embeddings'] ?? null);

                return true;
            })
            ->andReturn($matcher + ['match' => true, 'code' => 'MATCH', 'similarity' => 0.8, 'liveness_passed' => true, 'frame_count' => 5, 'frame_consistent' => true]);
        $frames = array_map(fn ($i) => 'data:image/jpeg;base64,'.base64_encode(UploadedFile::fake()->image("$i.jpg", 240 + $i, 240 + ++$this->shots)->get()), range(0, 4));

        return app(LiveProfileFaceMatcher::class)->verifyAttendance($this->ana, $frames, array_fill(0, 5, 'front'));
    }

    public function test_confirmed_twins_can_both_register_and_nobody_else_can_take_their_face(): void
    {
        $this->saveFace($this->ana, $this->face());
        $guard = app(FaceOwnershipGuard::class);
        $this->assertSame($this->ana->id, $guard->otherOwner($this->bea->id, [$this->face()])['user_id']);

        $this->confirmTwins();

        $this->assertNull($guard->otherOwner($this->bea->id, [$this->face()]));
        $this->assertNotNull($guard->otherOwner($this->makeUser('student')->id, [$this->face()]));
        $this->saveFace($this->bea, $this->face());
        $this->assertSame([], $guard->sharedFaces());
    }

    public function test_a_face_must_be_clearly_closer_to_its_owner_than_to_the_twin(): void
    {
        $this->saveFace($this->ana, $this->face());
        $this->saveFace($this->bea, $this->face(2));
        $this->confirmTwins();

        $this->assertTrue($this->verify(['twin_margin' => 0.12])['match']);
        foreach ([['twin_margin' => 0.01], ['twin_margin' => -0.1], []] as $unclear) {
            $this->travel(5)->minutes();
            $result = $this->verify($unclear);
            $this->assertFalse($result['match']);
            $this->assertSame('TWIN_UNCERTAIN', $result['code']);
        }
    }

    public function test_a_twin_can_only_use_their_own_linked_phone(): void
    {
        $twins = app(FaceTwinService::class);
        $this->bindStudentDeviceFixture($this->ana, 'ana-phone-key-0123456789');
        $phone = fn (string $key) => tap(\Illuminate\Http\Request::create('/', 'POST'), fn ($r) => $r->headers->set('X-Device-Key', $key));
        $this->assertTrue($twins->mayUseThisPhone($phone('another-phone-key-0123456789'), $this->ana));

        $this->confirmTwins();

        $this->assertTrue($twins->mayUseThisPhone($phone('ana-phone-key-0123456789'), $this->ana));
        $this->assertFalse($twins->mayUseThisPhone($phone('another-phone-key-0123456789'), $this->ana));
        $this->assertFalse($twins->mayUseThisPhone($phone('ana-phone-key-0123456789'), $this->bea));
    }

    public function test_face_sign_in_on_an_unknown_phone_is_refused_for_twins(): void
    {
        $this->saveFace($this->ana, $this->face());
        app(FaceAttendanceConsent::class)->update($this->ana, $this->ana, 'adult_student');
        $body = ['identifier' => $this->ana->student_number];
        $this->postJson(route('webauthn.face.options'), $body)->assertOk();

        $this->confirmTwins();

        $this->postJson(route('webauthn.face.options'), $body)->assertUnprocessable()->assertJsonPath('code', 'TWIN_PHONE_REQUIRED');
        $this->postJson(route('webauthn.face.login'), $body + ['face_challenge' => str_repeat('a', 64), 'live_frames' => array_fill(0, 5, 'x')])
            ->assertUnprocessable()->assertJsonPath('code', 'TWIN_PHONE_REQUIRED');
    }

    public function test_a_borrowed_phone_needs_a_code_and_a_classmate_cannot_vouch_for_a_twin(): void
    {
        $borrowed = app(BorrowedDeviceAuthorizationService::class);
        $this->assertFalse($borrowed->requiresCodeAfterFace($this->ana));

        $this->confirmTwins();

        $this->assertTrue($borrowed->requiresCodeAfterFace($this->ana));
        $attempt = new PeerVouchRequest();
        $attempt->subject_student_id = $this->ana->id;
        $this->assertSame(['accepted' => false, 'reason' => 'twin'], app(PeerFaceVerifier::class)->verify($attempt, 'n', 'r', []));
    }

    public function test_an_admin_confirms_twins_with_their_password(): void
    {
        $url = route('admin.student.face-twins.store', $this->ana);
        $form = ['twin_student_number' => $this->bea->student_number, 'twins_verified' => '1'];
        $headers = $this->asAdmin('store', $this->ana);
        $this->postJson($url, $form)->assertUnprocessable()->assertJsonPath('code', 'REAUTHENTICATION_REQUIRED');

        $this->withHeaders($headers)->postJson($url, ['twin_student_number' => $this->ana->student_number] + $form)->assertJsonValidationErrors('twin_student_number');
        $this->withHeaders($headers)->postJson($url, ['twin_student_number' => '0000000'] + $form)->assertJsonValidationErrors('twin_student_number');
        $this->withHeaders($headers)->post($url, $form)->assertSessionHas('success');

        $this->assertSame([$this->ana->id], app(FaceTwinService::class)->twinIds($this->bea->id));
        $this->assertSame(['Ana Twin', 'Bea Twin'], Activity::where('description', 'Confirmed two students as identical twins')->sole()->properties['students']);
    }

    public function test_teachers_and_auditors_cannot_confirm_twins(): void
    {
        foreach ([$this->makeUser('teacher'), $this->makeUser('admin', ['admin_sub_role' => 'auditor'])] as $user) {
            $this->flushSession();
            $this->actingAs($user)
                ->post(route('admin.student.face-twins.store', $this->ana), ['twin_student_number' => $this->bea->student_number, 'twins_verified' => '1', 'current_password' => 'password']);
        }

        $this->assertSame(0, DB::table('face_twin_links')->count());
    }

    public function test_the_confirmation_stays_while_both_faces_are_registered(): void
    {
        $this->saveFace($this->ana, $this->face());
        $this->saveFace($this->bea, $this->face());
        $this->confirmTwins();
        $twins = app(FaceTwinService::class);
        $url = route('admin.student.face-twins.destroy', [$this->ana, $this->bea]);

        $this->withHeaders($this->asAdmin('destroy', $this->ana))->delete($url)->assertSessionHas('error');
        $this->assertNotSame([], $twins->twinIds($this->ana->id));

        app(ProfileFacePhotoService::class)->delete($this->bea);
        $this->withHeaders($this->asAdmin('destroy', $this->ana))->delete($url)->assertSessionHas('success');
        $this->assertSame([], $twins->twinIds($this->ana->id));
    }

    public function test_the_student_page_shows_the_confirmed_twin(): void
    {
        $this->confirmTwins();

        $this->actingAs($this->makeAdmin())->get(route('admin.student', $this->ana))
            ->assertOk()->assertSee('Identical twin')->assertSee('Bea Twin');
    }
}
