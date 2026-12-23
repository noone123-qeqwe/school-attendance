<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\AccountLockoutService;
use App\Services\FaceAttendanceChallenge;
use App\Services\FaceAttendanceConsent;
use App\Services\FaceVerificationAttemptLimiter;
use App\Services\LiveProfileFaceMatcher;
use App\Services\ProfileFacePhotoService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Mockery\MockInterface;
use Tests\TestCase;

class FaceLimitTestAccountTest extends TestCase
{
    use RefreshDatabase;

    private const MANY = 100;

    private function student(string $number): User
    {
        return User::forceCreate([
            'name' => 'Limit Student', 'email' => $number . '@example.test', 'email_verified_at' => now(),
            'student_number' => $number, 'role' => 'student', 'is_active' => true,
            'password' => Hash::make('StudentPass123!'),
        ]);
    }

    private function raiseFor(User $user, string $until): void
    {
        config(['face_match.limit_test_user_ids' => (string) $user->id, 'face_match.limit_test_until' => $until]);
    }

    private function failuresUntilLocked(User $user, int $session = 0): int
    {
        $limiter = app(FaceVerificationAttemptLimiter::class);
        for ($count = 0; $count < self::MANY && !$limiter->isLocked($user, $session); $count++) {
            $limiter->recordFailure($user, $session);
        }
        $limiter->clear($user, $session);

        return $count;
    }

    public function test_only_the_listed_account_has_no_sign_in_limit_and_only_until_the_end_time(): void
    {
        $listed = $this->student('2026-6001');
        $other = $this->student('2026-6002');
        $this->raiseFor($listed, now()->addHour()->toDateTimeString());

        $this->assertSame(self::MANY, $this->failuresUntilLocked($listed));
        $this->assertSame(5, $this->failuresUntilLocked($listed, 7), 'Class check-in keeps the normal limit.');
        $this->assertSame(5, $this->failuresUntilLocked($other));

        $this->travel(61)->minutes();
        $this->assertSame(5, $this->failuresUntilLocked($listed));

        foreach (['', 'not a date'] as $unclear) {
            $this->raiseFor($listed, $unclear);
            $this->assertSame(5, $this->failuresUntilLocked($listed));
        }
    }

    public function test_refused_faces_lock_other_accounts_but_not_the_test_account_and_passwords_stay_limited(): void
    {
        $this->mock(LiveProfileFaceMatcher::class, function (MockInterface $mock): void {
            $mock->shouldReceive('attendanceReady')->andReturn(true);
            $mock->shouldReceive('verifyAttendance')->andReturn([
                'match' => false, 'liveness_passed' => false, 'code' => 'LIVENESS_FAILED', 'message' => 'Refused.',
            ]);
        });
        $listed = $this->student('2026-6001');
        $other = $this->student('2026-6002');
        $this->raiseFor($listed, now()->addDay()->toDateTimeString());
        $lockout = app(AccountLockoutService::class);

        foreach ([$listed, $other] as $user) {
            $this->enroll($user);
            for ($i = 0; $i < 5; $i++) {
                $this->refusedFace($user);
                $this->travel(61)->seconds();
            }
        }
        $this->assertFalse($lockout->isUserLocked($listed));
        $this->assertTrue($lockout->isUserLocked($other));

        for ($i = 0; $i < 5; $i++) {
            $lockout->recordFailedAttemptForUser($listed, $listed->student_number, '203.0.113.9');
        }
        $this->assertTrue($lockout->isUserLocked($listed), 'Wrong passwords must still lock the test account.');
    }

    public function test_the_listed_account_can_scan_quickly_but_its_password_and_other_accounts_cannot(): void
    {
        $listed = $this->student('2026-6001');
        $other = $this->student('2026-6002');
        $this->raiseFor($listed, now()->addHour()->toDateTimeString());
        $statuses = function (string $route, User $user, array $data = []): array {
            $seen = [];
            for ($i = 0; $i < 12; $i++) {
                $seen[] = $this->postJson(route($route), ['identifier' => $user->student_number] + $data)->status();
            }

            return $seen;
        };

        $this->assertNotContains(429, $statuses('webauthn.face.login', $listed));
        $this->assertSame(429, $statuses('webauthn.face.login', $other)[5]);
        // The device sign-in shares the password sign-in's limit.
        $this->assertSame(429, $statuses('webauthn.login', $listed)[5]);

        $this->travel(61)->minutes();
        $this->assertSame(429, $statuses('webauthn.face.login', $listed)[5]);
    }

    private function enroll(User $user): void
    {
        app(ProfileFacePhotoService::class)->saveCameraViews($user, array_fill_keys(['front', 'left', 'right'], $this->jpeg()));
        app(FaceAttendanceConsent::class)->update($user, $user, 'adult_student');
    }

    private function refusedFace(User $user): void
    {
        $options = $this->postJson(route('webauthn.face.options'), ['identifier' => $user->student_number])->assertOk();
        $this->travel(5)->seconds();
        $response = $this->postJson(route('webauthn.face.login'), [
            'identifier' => $user->student_number,
            'face_challenge' => $options->json('face_challenge.id'),
            'live_frames' => array_fill(0, FaceAttendanceChallenge::FRAME_COUNT, 'data:image/jpeg;base64,' . base64_encode($this->jpeg())),
        ]);
        $this->assertContains($response->status(), [422, 423, 429]);
    }

    private function jpeg(): string
    {
        $image = imagecreatetruecolor(120, 120);
        ob_start();
        imagejpeg($image, null, 85);

        return (string) ob_get_clean();
    }
}
