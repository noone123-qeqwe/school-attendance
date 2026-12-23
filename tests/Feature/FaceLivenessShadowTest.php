<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\FaceAttendanceChallenge;
use App\Services\FaceAttendanceConsent;
use App\Services\FaceLivenessShadow;
use App\Services\FaceMatcherProcess;
use App\Services\LiveProfileFaceMatcher;
use App\Services\ProfileFacePhotoService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Mockery\MockInterface;
use Tests\TestCase;

class FaceLivenessShadowTest extends TestCase
{
    use RefreshDatabase;

    private function student(string $number = '2026-7001'): User
    {
        $student = User::forceCreate([
            'name' => 'Shadow Student', 'email' => $number . '@example.test', 'email_verified_at' => now(),
            'student_number' => $number, 'role' => 'student', 'is_active' => true,
            'password' => Hash::make('StudentPass123!'),
        ]);
        app(ProfileFacePhotoService::class)->saveCameraViews($student, array_fill_keys(['front', 'left', 'right'], $this->jpeg()));
        app(FaceAttendanceConsent::class)->update($student, $student, 'adult_student');

        return $student;
    }

    private function jpeg(): string
    {
        $image = imagecreatetruecolor(120, 120);
        ob_start();
        imagejpeg($image, null, 85);

        return (string) ob_get_clean();
    }

    private function enableFor(User $user): void
    {
        config([
            'face_match.context_pad_models' => ['v2' => __FILE__, 'v1se' => __FILE__],
            'face_match.shadow_user_ids' => (string) $user->id,
            'face_match.shadow_until' => now()->addDay()->toDateString(),
        ]);
    }

    private function refusedSignIn(User $student): array
    {
        $this->mock(LiveProfileFaceMatcher::class, function (MockInterface $mock): void {
            $mock->shouldReceive('attendanceReady')->andReturn(true);
            $mock->shouldReceive('verifyAttendance')->once()->andReturn([
                'match' => false, 'liveness_passed' => false, 'similarity' => 0.0,
                'code' => 'LIVENESS_FAILED', 'message' => 'Liveness could not be verified.',
            ]);
        });
        $options = $this->postJson(route('webauthn.face.options'), ['identifier' => $student->student_number])->assertOk();
        $this->travel(5)->seconds();
        $response = $this->postJson(route('webauthn.face.login'), [
            'identifier' => $student->student_number,
            'face_challenge' => $options->json('face_challenge.id'),
            'live_frames' => array_fill(0, FaceAttendanceChallenge::FRAME_COUNT, 'data:image/jpeg;base64,' . base64_encode($this->jpeg())),
        ]);

        $response->assertStatus(422)->assertJsonPath('code', 'LIVENESS_FAILED');

        return [$response->status(), $response->json()];
    }

    private function rows()
    {
        return DB::table('activity_log')->where('log_name', 'face-liveness-test')->get();
    }

    public function test_scores_are_recorded_for_a_listed_account_without_changing_the_answer(): void
    {
        $plain = $this->refusedSignIn($this->student());

        $student = $this->student('2026-7002');
        $this->enableFor($student);
        $this->mock(FaceMatcherProcess::class, function (MockInterface $mock): void {
            $mock->shouldReceive('run')->once()
                ->withArgs(fn (array $payload): bool => $payload['mode'] === 'shadow_liveness' && count($payload['frames_by_index']) === 5)
                ->andReturn(['ok' => true, 'match' => true, 'scores' => ['0' => ['mn3' => 0.01, 'v2' => 0.95, 'v1se' => 0.99, 'picture' => 'AAAA']]]);
        });
        $this->assertSame($plain, $this->refusedSignIn($student));
        $this->assertGuest();

        $rows = $this->rows();
        $this->assertCount(1, $rows);
        $properties = json_decode($rows[0]->properties, true);
        $this->assertSame('LIVENESS_FAILED', $properties['outcome']);
        $this->assertEquals(['mn3' => 0.01, 'v2' => 0.95, 'v1se' => 0.99], $properties['scores'][0]);
        $this->assertStringNotContainsString('AAAA', $rows[0]->properties);
    }

    public function test_scores_are_also_recorded_when_authorizing_a_device(): void
    {
        $student = $this->student();
        $this->enableFor($student);
        $this->mock(LiveProfileFaceMatcher::class, function (MockInterface $mock): void {
            $mock->shouldReceive('attendanceReady')->andReturn(true);
            $mock->shouldReceive('verifyAttendance')->once()->andReturn([
                'match' => false, 'liveness_passed' => false, 'code' => 'LIVENESS_FAILED', 'message' => 'No.',
            ]);
        });
        $this->mock(FaceMatcherProcess::class, function (MockInterface $mock): void {
            $mock->shouldReceive('run')->once()->andReturn(['scores' => ['0' => ['v2' => 0.4, 'v1se' => 0.6, 'brightness' => 92.0]]]);
        });

        $login = $this->post(route('login.submit'), ['identifier' => $student->student_number, 'password' => 'StudentPass123!'])
            ->assertRedirect(route('device.auth.show'));
        $this->withCredentials()->withCookie(config('session.cookie'), $login->getCookie(config('session.cookie'))->getValue());
        $challenge = $this->postJson(route('device.auth.face.options'))->assertOk()->json('face_challenge.id');
        $this->travel(5)->seconds();
        $this->postJson(route('device.auth.face.verify'), [
            'face_challenge' => $challenge,
            'live_frames' => array_fill(0, FaceAttendanceChallenge::FRAME_COUNT, 'data:image/jpeg;base64,' . base64_encode($this->jpeg())),
        ])->assertUnauthorized()->assertJsonPath('code', 'LIVENESS_FAILED');

        $this->assertGuest();
        $this->assertCount(1, $this->rows());
        $this->assertStringContainsString('"brightness":92', $this->rows()[0]->properties);
    }

    public function test_a_crash_in_the_test_does_not_change_the_answer(): void
    {
        $plain = $this->refusedSignIn($this->student());

        $student = $this->student('2026-7002');
        $this->enableFor($student);
        $this->mock(FaceMatcherProcess::class, function (MockInterface $mock): void {
            $mock->shouldReceive('run')->once()->andThrow(new \RuntimeException('model crashed'));
        });
        $this->assertSame($plain, $this->refusedSignIn($student));
        $this->assertCount(0, $this->rows());
    }

    public function test_it_stays_off_for_other_accounts_after_the_end_date_and_without_models(): void
    {
        $listed = $this->student();
        $other = $this->student('2026-7002');
        $shadow = app(FaceLivenessShadow::class);

        $this->enableFor($listed);
        $this->assertTrue($shadow->enabledFor($listed));
        $this->assertFalse($shadow->enabledFor($other));

        config(['face_match.shadow_until' => now()->subDay()->toDateString()]);
        $this->assertFalse($shadow->enabledFor($listed));

        $this->enableFor($listed);
        config(['face_match.context_pad_models' => ['v2' => __FILE__, 'v1se' => '/missing.onnx']]);
        $this->assertFalse($shadow->enabledFor($listed));
    }
}
