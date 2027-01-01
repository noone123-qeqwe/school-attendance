<?php

namespace Tests\Feature;

use App\Models\AttendanceSession;
use App\Models\Setting;
use App\Models\Subject;
use App\Models\User;
use App\Services\AttendanceQrTokenService;
use App\Services\FaceAttendanceConsent;
use App\Services\LiveProfileFaceMatcher;
use App\Services\ProfileFacePhotoService;
use App\Services\QrSessionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Mockery\MockInterface;
use Tests\TestCase;

/** Students get time to position their face, so nothing the check needs may run out before the check does. */
class FaceCheckInTimeLimitsTest extends TestCase
{
    use RefreshDatabase;

    private AttendanceSession $session;
    private User $student;
    private User $teacher;
    private string $token;
    private int $shade = 0;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['require_biometric' => '1', 'feature.face_verification' => '1', 'enforce_device_binding' => '0', 'anti_proxy_device_check' => '0'] as $key => $value) {
            Setting::set($key, $value);
        }
        config(['face_match.turn_check_user_ids' => '', 'face_match.attendance_strict_user_ids' => '', 'face_match.attendance_enabled' => true,
            'face_match.detector_model' => __FILE__, 'face_match.recognizer_model' => __FILE__, 'face_match.attendance_pad_model' => __FILE__]);
        $this->student = User::forceCreate(['name' => 'Student', 'email' => 'limits@example.test', 'email_verified_at' => now(), 'student_number' => '2026-9391',
            'role' => 'student', 'is_active' => true, 'student_registration_pending' => false, 'must_change_password' => false, 'password' => 'x']);
        app(ProfileFacePhotoService::class)->saveCameraViews($this->student, array_fill_keys(['front', 'left', 'right'], $this->jpeg()));
        app(FaceAttendanceConsent::class)->update($this->student, $this->student, 'adult_student');
        $this->student->webauthnCredentials()->create(['credential_id' => 'finger', 'public_key' => '-----BEGIN PUBLIC KEY-----', 'sign_count' => 0, 'device_name' => 'Phone']);
        $this->teacher = User::forceCreate(['name' => 'Teacher', 'email' => 'limits-teacher@example.test', 'password' => 'x', 'role' => 'teacher', 'is_active' => true, 'email_verified_at' => now()]);
        $subject = Subject::create(['name' => 'Limits', 'code' => 'LIM1', 'instructor_id' => $this->teacher->id, 'course' => 'BSIT', 'year_level' => 1, 'semester' => 1]);
        $this->scheduleClassNow($subject);
        $subject->enrolledStudents()->attach($this->student->id);
        $this->session = app(QrSessionService::class)->startSession($this->teacher->id, 'LIM1', radiusMeters: 0);
        $this->partialMock(LiveProfileFaceMatcher::class, function (MockInterface $mock): void {
            $mock->shouldReceive('verifyAttendance')->andReturn(['match' => true, 'liveness_passed' => true, 'code' => 'MATCH', 'message' => 'Yes']);
        });
        $this->actingAs($this->student)->withSession(['device_usage' => ['mode' => 'personal', 'authenticated_at' => now()->timestamp,
            'last_activity' => now()->timestamp, 'prompt' => false, 'remember' => false]]);
    }

    private function jpeg(): string
    {
        $image = imagecreatetruecolor(120, 120);
        $this->shade = ($this->shade + 7) % 250;
        imagefill($image, 0, 0, imagecolorallocate($image, $this->shade, 150, 140));
        ob_start();
        imagejpeg($image, null, 85);

        return (string) ob_get_clean();
    }

    private function scan(?string $token = null): void
    {
        $this->token = $token ?? $this->session->fresh()->token;
        $this->get(route('qr.scan', ['token' => $this->token]))->assertOk()->assertViewIs('qr.verify');
        $this->withCredentials()->withCookie((string) config('session.cookie'), app('session')->getId());
    }

    private function changeCode(): void
    {
        // Twice, so that the scanned code is not the previous one either.
        app(QrSessionService::class)->refreshToken($this->session->fresh());
        app(QrSessionService::class)->refreshToken($this->session->fresh());
    }

    private function start(string $method = 'face'): TestResponse
    {
        return $this->postJson(route('qr.verify.options'), ['token' => $this->token, 'biometric_method' => $method]);
    }

    private function finish(string $challenge): TestResponse
    {
        return $this->postJson(route('qr.verify.complete'), ['token' => $this->token, 'biometric_method' => 'face', 'face_challenge' => $challenge,
            'live_frames' => array_map(fn () => 'data:image/jpeg;base64,'.base64_encode($this->jpeg()), range(1, 5))]);
    }

    public function test_trying_the_fingerprint_first_does_not_take_time_from_the_face_check(): void
    {
        $this->scan();
        $this->travel(5)->seconds();
        $this->start('fingerprint')->assertOk();
        $this->changeCode();
        $this->travel(120)->seconds();
        $challenge = $this->start()->assertOk()->json('face_challenge');
        $this->travel(60)->seconds();
        $this->finish($challenge['id'])->assertOk();
    }

    public function test_a_check_that_ends_at_the_last_moment_still_has_time_to_be_sent(): void
    {
        $this->scan();
        $challenge = $this->start()->assertOk()->json('face_challenge');
        $this->assertSame(150, $challenge['expires_in'], 'the page is told the time for the camera only');
        $this->changeCode();
        $this->travel(150 + 40)->seconds();
        $this->finish($challenge['id'])->assertOk();
    }

    public function test_a_check_sent_far_too_late_is_refused(): void
    {
        $this->scan();
        $challenge = $this->start()->assertOk()->json('face_challenge');
        $this->travel(150 + 46)->seconds();
        for ($i = 0; $i < 6; $i++) {
            $this->finish($challenge['id'])->assertUnprocessable();
        }
        $this->assertFalse(app(\App\Services\FaceVerificationAttemptLimiter::class)->isLocked($this->student, (int) $this->session->id),
            'running out of time is not a wrong face');
    }

    public function test_the_page_learns_when_a_new_scan_cannot_help(): void
    {
        $this->scan();
        $this->changeCode();
        $this->travel(200)->seconds();
        $this->start()->assertUnprocessable()->assertJsonPath('code', 'SCAN_EXPIRED');
        $this->changeCode();
        $this->scan();
        $this->session->fresh()->update(['session_ends_at' => now()->subSecond()]);
        $this->start()->assertUnprocessable()->assertJsonPath('code', 'CLASS_ENDED');
    }

    public function test_a_retry_that_was_allowed_to_start_may_finish_with_a_signed_code(): void
    {
        $codes = app(AttendanceQrTokenService::class);
        $this->scan($codes->tokenFor($codes->issue($this->session->fresh(), $this->teacher)));
        $this->travel(30)->seconds();
        $codes->issue($this->session->fresh(), $this->teacher, 'auto');
        $this->travel(140)->seconds();
        $this->start()->assertOk();
        $this->travel(160)->seconds();
        $challenge = $this->start()->assertOk()->json('face_challenge');
        $this->travel(100)->seconds();
        $this->start()->assertUnprocessable();
        $this->finish($challenge['id'])->assertOk();
    }

    public function test_a_signed_code_replaced_by_hand_stops_a_running_check(): void
    {
        $codes = app(AttendanceQrTokenService::class);
        $this->scan($codes->tokenFor($codes->issue($this->session->fresh(), $this->teacher)));
        $challenge = $this->start()->assertOk()->json('face_challenge');
        $this->travel(10)->seconds();
        $codes->issue($this->session->fresh(), $this->teacher, 'manual');
        $this->finish($challenge['id'])->assertUnprocessable();
    }
}
