<?php

namespace Tests\Feature;

use App\Exceptions\FaceAlreadyRegisteredException;
use App\Models\FaceBiometricEnrollment;
use App\Models\ProfileFacePhoto;
use App\Models\User;
use App\Services\FaceMatcherProcess;
use App\Services\FaceOwnershipGuard;
use App\Services\FaceReferenceEmbeddingCache;
use App\Services\ProfileFacePhotoService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Spatie\Activitylog\Models\Activity;
use Tests\Concerns\BuildsClasses;
use Tests\TestCase;

/** One face belongs to one account. */
class FaceOwnershipTest extends TestCase
{
    use BuildsClasses;
    use RefreshDatabase;

    private const ADULT = ['consent_accepted' => true, 'adult_confirmed' => true];

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'face_match.detector_model' => __FILE__,
            'face_match.recognizer_model' => __FILE__,
            'face_match.attendance_pad_model' => __FILE__,
        ]);
    }

    /** A made-up face. The same seed is the same person; $noise makes it another picture of them. */
    private function face(int $seed, float $noise = 0.0): string
    {
        mt_srand($seed);
        $person = array_map(fn () => mt_rand(-1000, 1000) / 1000, range(1, 128));
        mt_srand($seed + 5000);

        return base64_encode(pack('g*', ...array_map(fn ($v) => $v + $noise * mt_rand(-1000, 1000) / 1000, $person)));
    }

    private function saveFace(User $user, string $face, bool $template = true): void
    {
        app(ProfileFacePhotoService::class)->saveCameraEnrollment($user, UploadedFile::fake()->image('face.jpg', 240, 240)->get());
        if (!$template) {
            return;
        }
        $cache = app(FaceReferenceEmbeddingCache::class);
        FaceBiometricEnrollment::create([
            'user_id' => $user->id, 'status' => 'enrolled', 'provider' => 'local_live', 'external_ref_id' => "local_live_{$user->id}",
            'reference_format' => 'sface-f32le-v1',
            'template_ciphertext' => $cache->encryptTemplate($cache->metadata($user->id, true)['version'], $user->id, [$face]),
        ]);
    }

    private function register(User $user, string $face)
    {
        $this->mock(FaceMatcherProcess::class)->shouldReceive('run')->andReturn([
            'valid' => true, 'code' => 'PROFILE_READY', 'frame_count' => 3, 'liveness_passed' => true,
            'reference_index' => 1, 'computed_reference_embeddings' => [$face],
        ]);
        $this->actingAs($user)->withCredentials()->withCookie(config('session.cookie'), app('session')->getId());
        $headers = ['X-Biometric-Authorization' => $this->confirmBiometricAction('profile.face.start', 'password')];
        $start = $this->withHeaders($headers)->postJson(route('profile.face.start'), self::ADULT)->assertOk();
        $this->rememberSessionCookie($start);
        $this->travel(4)->seconds();

        return $this->withHeaders($headers)->postJson(route('profile.face.enroll'), self::ADULT + [
            'face_challenge' => $start->json('id'),
            'face_images' => array_map(fn ($i) => UploadedFile::fake()->image("$i.jpg", 240 + $i, 240), [0, 1, 2]),
        ]);
    }

    public function test_a_face_on_another_account_is_refused_without_naming_its_owner(): void
    {
        $owner = $this->makeUser('student', ['name' => 'Original Owner']);
        $this->saveFace($owner, $this->face(1));
        $other = $this->makeUser('student');

        $response = $this->register($other, $this->face(1, 0.3))->assertStatus(409)
            ->assertJsonPath('success', false)->assertJsonPath('code', 'FACE_ALREADY_REGISTERED')->assertJsonPath('retryable', false);

        $this->assertStringNotContainsString('Original Owner', $response->getContent());
        $this->assertFalse(ProfileFacePhoto::whereKey($other->id)->exists());
        $this->assertFalse(FaceBiometricEnrollment::whereKey($other->id)->exists());
        $log = Activity::where('description', 'like', 'Refused face registration%')->sole();
        $this->assertSame('Original Owner', $log->properties['registered_to']);
    }

    public function test_a_different_face_is_registered(): void
    {
        $this->saveFace($this->makeUser('student'), $this->face(1));
        $other = $this->makeUser('student');

        $this->register($other, $this->face(2))->assertOk()->assertJsonPath('success', true);

        $this->assertTrue(ProfileFacePhoto::whereKey($other->id)->exists());
    }

    public function test_teachers_and_students_share_one_rule_and_a_person_can_update_their_own_face(): void
    {
        $teacher = $this->makeUser('teacher');
        $this->saveFace($teacher, $this->face(1));
        $guard = app(FaceOwnershipGuard::class);

        $this->assertSame($teacher->id, $guard->otherOwner($this->makeUser('student')->id, [$this->face(1, 0.3)])['user_id']);
        $this->assertNull($guard->otherOwner($teacher->id, [$this->face(1, 0.3)]));
    }

    public function test_a_removed_face_or_deleted_account_frees_the_face(): void
    {
        $guard = app(FaceOwnershipGuard::class);
        [$removed, $deleted, $new] = [$this->makeUser('student'), $this->makeUser('student'), $this->makeUser('student')];
        $this->saveFace($removed, $this->face(1));
        $this->saveFace($deleted, $this->face(2));
        $this->assertNotNull($guard->otherOwner($new->id, [$this->face(1)]));

        app(ProfileFacePhotoService::class)->delete($removed);
        $deleted->delete();

        $this->assertNull($guard->otherOwner($new->id, [$this->face(1)]));
        $this->assertNull($guard->otherOwner($new->id, [$this->face(2)]));
    }

    public function test_older_faces_without_a_template_are_prepared_and_keep_their_date(): void
    {
        $owner = $this->makeUser('student');
        $this->travelTo('2026-10-05 09:00:00');
        $this->saveFace($owner, '', template: false);
        $this->travelTo('2026-12-28 09:00:00');
        $guard = app(FaceOwnershipGuard::class);
        $this->assertNull($guard->otherOwner(0, [$this->face(1)]));
        $this->mock(FaceMatcherProcess::class)->shouldReceive('run')->once()->andReturn([
            'valid' => true, 'code' => 'PROFILE_READY', 'computed_reference_embeddings' => [$this->face(1)],
        ]);

        $this->assertSame(1, $guard->prepareOlderFaces());
        $this->assertSame(0, $guard->prepareOlderFaces());

        $this->assertSame($owner->id, $guard->otherOwner(0, [$this->face(1, 0.3)])['user_id']);
        $this->assertSame('2026-10-05', FaceBiometricEnrollment::find($owner->id)->updated_at->toDateString());
    }

    public function test_an_unreadable_older_face_is_not_tried_again_the_same_day(): void
    {
        $this->saveFace($this->makeUser('student'), '', template: false);
        $this->mock(FaceMatcherProcess::class)->shouldReceive('run')->once()->andReturn(['valid' => false, 'code' => 'PROFILE_FACE_NOT_FOUND']);

        $this->assertSame(0, app(FaceOwnershipGuard::class)->prepareOlderFaces());
        $this->assertSame(0, app(FaceOwnershipGuard::class)->prepareOlderFaces());
    }

    public function test_accounts_that_already_share_a_face_are_listed(): void
    {
        [$a, $b, $c] = [$this->makeUser('student'), $this->makeUser('student'), $this->makeUser('student')];
        $this->saveFace($a, $this->face(1));
        $this->saveFace($b, $this->face(2));
        $this->saveFace($c, $this->face(1, 0.3));

        $shared = app(FaceOwnershipGuard::class)->sharedFaces();

        $this->assertCount(1, $shared);
        $this->assertSame([$a->id, $c->id], [$shared[0]['first'], $shared[0]['second']]);
    }

    public function test_a_wrong_setting_never_makes_the_limit_looser_than_sign_in(): void
    {
        $this->saveFace($this->makeUser('student'), $this->face(1));
        config(['face_match.duplicate_threshold' => '0.01']);

        $this->assertNull(app(FaceOwnershipGuard::class)->otherOwner(0, [$this->face(2)]));
    }

    public function test_the_shared_face_part_is_the_same_as_in_the_matcher(): void
    {
        $python = file_get_contents(base_path('scripts/face_average.py'));
        preg_match('/_AVERAGE = \((.*?)\n\)/s', $python, $block);
        preg_match_all('/"([^"]+)"/', $block[1], $parts);

        $this->assertSame(implode('', $parts[1]), FaceOwnershipGuard::AVERAGE);
        $this->assertStringContainsString('HANDICAP = ' . FaceOwnershipGuard::HANDICAP, $python);
    }

    public function test_saving_waits_for_the_check(): void
    {
        $this->saveFace($this->makeUser('student'), $this->face(1));
        $saved = false;
        try {
            app(FaceOwnershipGuard::class)->saveIfUnused($this->makeUser('student'), [$this->face(1)], function () use (&$saved) {
                $saved = true;
            });
            $this->fail('The face should have been refused.');
        } catch (FaceAlreadyRegisteredException) {
            $this->assertFalse($saved);
        }
    }
}
