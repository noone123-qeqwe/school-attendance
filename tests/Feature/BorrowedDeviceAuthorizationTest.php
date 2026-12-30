<?php

namespace Tests\Feature;

use App\Models\AuthorizedLoginDevice;
use App\Models\DeviceSecurityEvent;
use App\Models\Otp;
use App\Models\RecoveryCode;
use App\Models\User;
use App\Services\BorrowedDeviceAuthorizationService;
use App\Services\DeviceUsageService;
use App\Services\Email\EmailDeliveryResult;
use App\Services\Email\EmailDeliveryService;
use App\Services\FaceAttendanceChallenge;
use App\Services\FaceAttendanceConsent;
use App\Services\LiveProfileFaceMatcher;
use App\Services\ProfileFacePhotoService;
use App\Services\SemaphoreService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Mockery\MockInterface;
use Tests\SignsLoginDeviceChallenges;
use Tests\TestCase;

class BorrowedDeviceAuthorizationTest extends TestCase
{
    use RefreshDatabase, SignsLoginDeviceChallenges;

    protected function setUp(): void
    {
        parent::setUp();
        // The numbered tests below cover the optional code step. The default is tested on its own.
        config(['device_usage.require_code_after_face' => true]);
    }

    private const PERSONAL_COOKIE = DeviceUsageService::PERSONAL_COOKIE;

    private function createSampleJpeg(): string
    {
        $img = imagecreatetruecolor(120, 120);
        $bg = imagecolorallocate($img, 195, 175, 155);
        imagefill($img, 0, 0, $bg);
        ob_start();
        imagejpeg($img, null, 85);
        imagedestroy($img);

        return (string) ob_get_clean();
    }

    private function sampleFrames(): array
    {
        $payload = 'data:image/jpeg;base64,' . base64_encode($this->createSampleJpeg());

        return array_fill(0, FaceAttendanceChallenge::FRAME_COUNT, $payload);
    }

    private function createEnrolledStudent(
        string $name,
        string $studentNumber,
        string $email,
        string $phone,
        string $password = 'StudentPass123!'
    ): User {
        $student = User::forceCreate([
            'name' => $name,
            'email' => $email,
            'email_verified_at' => now(),
            'student_number' => $studentNumber,
            'phone' => $phone,
            'role' => 'student',
            'is_active' => true,
            'student_registration_pending' => false,
            'must_change_password' => false,
            'password' => Hash::make($password),
        ]);

        $jpeg = $this->createSampleJpeg();
        app(ProfileFacePhotoService::class)->saveCameraViews($student, [
            'front' => $jpeg,
            'left' => $jpeg,
            'right' => $jpeg,
        ]);
        app(FaceAttendanceConsent::class)->update($student, $student, 'adult_student');

        return $student;
    }

    private function freshBrowserSession(): void
    {
        Auth::forgetGuards();
        app('session')->invalidate();
        app('session')->regenerateToken();
        $this->withCredentials()->withCookie(config('session.cookie'), app('session')->getId());
    }

    private function recognize($key, string $identifier): ?string
    {
        $proof = $this->deviceProof($key, 'recognize');
        $response = $this->postJson(route('login.device.recognize'), $proof + compact('identifier'))->assertOk();

        return $response->json('ticket');
    }

    private function authorizePersonalDevice(User $user, string $password, string $label = 'Personal Phone')
    {
        $key = $this->deviceKey();
        $this->actingAs($user)->authorizeBrowser($password, $key, $label);
        $this->post(route('logout'))->assertRedirect(route('login'));
        $this->freshBrowserSession();

        return $key;
    }

    private function startBorrowedLogin(User $student, string $password = 'StudentPass123!', ?string $ticket = null): void
    {
        $payload = [
            'identifier' => $student->student_number,
            'password' => $password,
            'remember' => true,
        ];
        if ($ticket !== null) {
            $payload['device_ticket'] = $ticket;
        }

        $response = $this->post(route('login.submit'), $payload)
            ->assertRedirect(route('device.auth.show'));
        $this->withCookie(config('session.cookie'), $response->getCookie(config('session.cookie'))->getValue());
        $this->assertGuest();
    }

    private function passLiveFaceStage(User $expectedStudent): array
    {
        $this->mock(LiveProfileFaceMatcher::class, function (MockInterface $mock) use ($expectedStudent): void {
            $mock->shouldReceive('attendanceReady')->andReturn(true);
            $mock->shouldReceive('verifyAttendance')
                ->once()
                ->withArgs(function (User $actualUser) use ($expectedStudent): bool {
                    return (int) $actualUser->id === (int) $expectedStudent->id;
                })
                ->andReturn([
                    'match' => true,
                    'liveness_passed' => true,
                    'similarity' => 0.82,
                    'code' => 'MATCH',
                    'method' => 'opencv_yunet_sface',
                    'message' => 'Face samples matched your registered face profile.',
                ]);
        });

        $opt = $this->postJson(route('device.auth.face.options'))->assertOk();
        $challengeId = (string) $opt->json('face_challenge.id');
        $this->assertSame(64, strlen($challengeId));

        $this->travel(4)->seconds();

        $verify = $this->postJson(route('device.auth.face.verify'), [
            'face_challenge' => $challengeId,
            'live_frames' => $this->sampleFrames(),
        ])->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('title', 'Face Verification Successful');

        // Still guest until second factor succeeds!
        $this->assertGuest();

        return $verify->json();
    }

    public function test_01_borrowed_device_full_authorization_with_sms_otp_keeps_owner_untouched(): void
    {
        $kevin = $this->createEnrolledStudent('Kevin Owner', '2026-1001', 'kevin@gmail.com', '09171112222', 'KevinPass123!');
        $john = $this->createEnrolledStudent('John Borrower', '2026-1002', 'john@gmail.com', '09179991234', 'JohnPass123!');

        $kevinKey = $this->authorizePersonalDevice($kevin, 'KevinPass123!', 'Kevin Phone');
        $this->assertDatabaseCount('authorized_login_devices', 1);

        // Kevin's phone is NOT recognized for John (Remember me hidden on /login).
        $this->assertNull($this->recognize($kevinKey, $john->student_number));

        // John enters credentials on Kevin's phone -> redirected to Device Authorization Required.
        $this->startBorrowedLogin($john, 'JohnPass123!');

        // Direct URL access to protected pages must remain blocked before authorization finishes.
        $this->get(route('home'))->assertRedirect(route('login'));

        // Screen 1 renders required messaging and allows MediaPipe WASM in CSP.
        $page = $this->get(route('device.auth.show'))->assertOk();
        $page->assertSee('Authorize This Device')
            ->assertSee('Temporary Device Detected')
            ->assertSee('Continue to Face Verification');
        $this->assertStringContainsString("'wasm-unsafe-eval'", (string) $page->headers->get('Content-Security-Policy'));

        // Stage 1: Mandatory live face verification against John's registered face profile.
        $capturedPhone = null;
        $capturedCode = null;
        $this->mock(SemaphoreService::class, function (MockInterface $mock) use (&$capturedPhone, &$capturedCode): void {
            $mock->shouldReceive('isConfigured')->andReturn(true);
            $mock->shouldReceive('send')->once()->andReturnUsing(function (string $phone, string $message) use (&$capturedPhone, &$capturedCode): bool {
                $capturedPhone = $phone;
                if (preg_match('/\b(\d{6})\b/', $message, $m)) {
                    $capturedCode = $m[1];
                }
                return true;
            });
        });

        $faceJson = $this->passLiveFaceStage($john);
        $this->assertSame('****1234', $faceJson['methods']['sms']['masked']);
        $this->assertSame('j***@gmail.com', $faceJson['methods']['email']['masked']);

        // Stage 2: John selects SMS OTP -> sent strictly to John's registered mobile number.
        $sendResp = $this->postJson(route('device.auth.otp.send'), ['channel' => 'sms'])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('code', 'SMS_OTP_SENT')
            ->assertJsonPath('masked_destination', '****1234');

        $this->assertSame('639179991234', $capturedPhone);
        $this->assertMatchesRegularExpression('/^\d{6}$/', (string) $capturedCode);

        // Verify valid 6-digit SMS OTP -> temporary session granted.
        $verifyResp = $this->postJson(route('device.auth.otp.verify'), [
            'channel' => 'sms',
            'otp' => $capturedCode,
        ])->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('redirect', route('device.auth.complete'));

        $this->assertAuthenticatedAs($john);
        $this->assertSame('temporary', session('device_usage.mode'));
        $this->assertFalse((bool) session('device_usage.remember'));
        $this->assertTrue((bool) session('device_usage.authorized_borrowed'));
        $verifyResp->assertCookieExpired(self::PERSONAL_COOKIE)
            ->assertCookieMissing(auth()->getRecallerName());

        // Screen 5 renders Authorization Successful & Temporary Session Active.
        $this->get(route('device.auth.complete'))
            ->assertOk()
            ->assertSee('Device Authorized Successfully')
            ->assertSee('Temporary Session Active');

        // Student portal displays Temporary Session Active banner.
        $this->get(route('home'))
            ->assertOk()
            ->assertSee('Temporary Session Active')
            ->assertSee('aria-label="Close this notice"', false);

        // Borrowed device was NOT permanently registered under John, and Kevin's device remains intact.
        $this->assertSame(0, AuthorizedLoginDevice::where('user_id', $john->id)->count());
        $this->assertSame(1, AuthorizedLoginDevice::where('user_id', $kevin->id)->count());
    }

    public function test_a_passed_face_check_opens_the_dashboard_in_a_temporary_session(): void
    {
        config(['device_usage.require_code_after_face' => (require config_path('device_usage.php'))['require_code_after_face']]);
        $john = $this->createEnrolledStudent('John Direct', '2026-1050', 'john.direct@gmail.com', '09170005050', 'JohnPass123!');
        $this->startBorrowedLogin($john, 'JohnPass123!');
        $this->get(route('device.auth.show'))->assertOk()
            ->assertSee('Your dashboard opens when it passes.')
            ->assertDontSee('One Additional Verification Method');

        $results = [
            ['match' => true, 'liveness_passed' => false, 'similarity' => 0.82, 'code' => 'LIVENESS_FAILED', 'message' => 'No'],
            ['match' => true, 'liveness_passed' => true, 'similarity' => 0.82, 'code' => 'MATCH', 'message' => 'Yes'],
        ];
        $this->mock(LiveProfileFaceMatcher::class, function (MockInterface $mock) use ($results): void {
            $mock->shouldReceive('attendanceReady')->andReturn(true);
            $mock->shouldReceive('verifyAttendance')->twice()->andReturn(...$results);
        });
        $scan = function () {
            $id = (string) $this->postJson(route('device.auth.face.options'))->assertOk()->json('face_challenge.id');
            $this->travel(4)->seconds();

            return $this->postJson(route('device.auth.face.verify'), ['face_challenge' => $id, 'live_frames' => $this->sampleFrames()]);
        };

        $scan()->assertUnauthorized()->assertJsonMissingPath('redirect');
        $this->assertGuest();

        $scan()->assertOk()->assertJsonPath('redirect', route('home'))->assertJsonMissingPath('methods')
            ->assertCookieExpired(self::PERSONAL_COOKIE)->assertCookieMissing(auth()->getRecallerName());
        $this->assertAuthenticatedAs($john);
        $this->assertSame('temporary', session('device_usage.mode'));
        $this->assertFalse((bool) session('device_usage.remember'));
        $this->assertNull(session(BorrowedDeviceAuthorizationService::SESSION_KEY));
        $this->assertSame(0, AuthorizedLoginDevice::where('user_id', $john->id)->count());
        $this->assertDatabaseHas('device_security_events', ['user_id' => $john->id, 'event_type' => 'device_auth_granted']);
        $this->get(route('home'))->assertOk()->assertSee('Temporary Session Active');
    }

    public function test_frames_checked_early_are_used_by_the_final_face_check(): void
    {
        config(['device_usage.require_code_after_face' => false]);
        $student = $this->createEnrolledStudent('Early Frames', '2026-1099', 'early.frames@gmail.com', '09170001199', 'EarlyPass123!');
        $this->startBorrowedLogin($student, 'EarlyPass123!');
        $cached = null;
        $this->mock(LiveProfileFaceMatcher::class, function (MockInterface $mock) use (&$cached): void {
            $mock->shouldReceive('attendanceReady')->andReturn(true);
            $mock->shouldReceive('extractAttendanceChunk')->once()->andReturn([
                'ok' => true,
                'samples' => ['0' => ['score' => 0.9], '1' => ['score' => 0.8]],
                'hashes' => [0 => str_repeat('a', 64), 1 => str_repeat('b', 64)],
            ]);
            $mock->shouldReceive('verifyAttendanceChunked')->once()
                ->andReturnUsing(function (User $user, array $frames, array $samples) use (&$cached): array {
                    $cached = $samples;

                    return ['match' => true, 'liveness_passed' => true, 'similarity' => 0.82, 'code' => 'MATCH', 'message' => 'Yes'];
                });
        });
        $frames = $this->sampleFrames();
        $id = (string) $this->postJson(route('device.auth.face.options'))->assertOk()->json('face_challenge.id');
        $this->postJson(route('device.auth.face.chunk'), [
            'face_challenge' => $id, 'frames_by_index' => array_slice($frames, 0, 2, true),
        ])->assertOk()->assertJsonPath('stored', [0, 1]);
        $this->travel(4)->seconds();

        $this->postJson(route('device.auth.face.verify'), [
            'face_challenge' => $id, 'frames_by_index' => array_slice($frames, 2, null, true),
        ])->assertOk()->assertJsonPath('redirect', route('home'));

        $this->assertSame([0, 1], array_keys($cached));
        $this->assertSame(0.9, $cached[0]['sample']['score']);
        $this->assertAuthenticatedAs($student);
    }

    public function test_a_slow_or_unavailable_server_does_not_use_up_a_try(): void
    {
        $student = $this->createEnrolledStudent('Slow Server', '2026-1097', 'slow.server@gmail.com', '09170001197', 'SlowPass123!');
        $this->startBorrowedLogin($student, 'SlowPass123!');
        $limiter = app(\App\Services\FaceVerificationAttemptLimiter::class);

        foreach (['MATCHER_TIMEOUT' => 0, 'MATCHER_UNAVAILABLE' => 0, 'LIVENESS_FAILED' => 1] as $code => $used) {
            $this->travelBack();
            $this->mock(LiveProfileFaceMatcher::class, function ($mock) use ($code): void {
                $mock->shouldReceive('attendanceReady')->andReturn(true);
                $mock->shouldReceive('verifyAttendance')->once()
                    ->andReturn(['match' => false, 'liveness_passed' => false, 'code' => $code, 'message' => 'Try again.']);
            });
            $id = $this->postJson(route('device.auth.face.options'))->assertOk()->json('face_challenge.id');
            $this->travel(4)->seconds();
            $this->postJson(route('device.auth.face.verify'), ['face_challenge' => $id, 'live_frames' => $this->sampleFrames()])
                ->assertJsonPath('code', $code);
            // Reading the count through a new failure keeps the limiter's key private.
            $this->assertSame($used + 1, $limiter->recordFailure($student, 0), $code);
            $limiter->clear($student, 0);
        }
    }

    public function test_too_many_failed_face_checks_show_how_long_to_wait(): void
    {
        $student = $this->createEnrolledStudent('Locked Face', '2026-1098', 'locked.face@gmail.com', '09170001198', 'LockedPass123!');
        $this->startBorrowedLogin($student, 'LockedPass123!');
        $this->mock(LiveProfileFaceMatcher::class)->shouldReceive('attendanceReady')->andReturn(true);
        $limiter = app(\App\Services\FaceVerificationAttemptLimiter::class);
        for ($i = 0; $i < $limiter::MAX_ATTEMPTS; $i++) {
            $limiter->recordFailure($student, 0);
        }

        $options = $this->postJson(route('device.auth.face.options'));
        $verify = $this->postJson(route('device.auth.face.verify'), [
            'face_challenge' => str_repeat('a', 64), 'live_frames' => $this->sampleFrames(),
        ]);
        foreach ([$options, $verify] as $response) {
            $response->assertStatus(429)->assertJsonPath('code', 'TOO_MANY_ATTEMPTS')
                ->assertJsonPath('message', 'Too many verification attempts. Please wait 15 minute(s) before trying again.');
            $this->assertGreaterThan(800, $response->json('retry_after'));
        }
        $this->assertGuest();
    }

    public function test_01b_borrowed_device_full_authorization_with_email_otp(): void
    {
        $john = $this->createEnrolledStudent('John Email', '2026-1003', 'john.email@gmail.com', '09170001111', 'JohnPass123!');

        $capturedEmail = null;
        $capturedCode = null;
        $this->mock(EmailDeliveryService::class, function (MockInterface $mock) use (&$capturedEmail, &$capturedCode): void {
            $mock->shouldReceive('isOutboundDeliveryConfigured')->andReturn(true);
            $mock->shouldReceive('sendOtp')->once()->andReturnUsing(function (
                string $toEmail,
                string $otpCode,
                string $purpose
            ) use (&$capturedEmail, &$capturedCode): EmailDeliveryResult {
                $capturedEmail = $toEmail;
                $capturedCode = $otpCode;
                $this->assertSame(BorrowedDeviceAuthorizationService::PURPOSE_EMAIL, $purpose);
                return EmailDeliveryResult::accepted('brevo_api');
            });
        });

        $this->startBorrowedLogin($john, 'JohnPass123!');
        $this->passLiveFaceStage($john);

        $this->postJson(route('device.auth.otp.send'), ['channel' => 'email'])
            ->assertOk()
            ->assertJsonPath('code', 'EMAIL_OTP_SENT')
            ->assertJsonPath('masked_destination', 'j***@gmail.com');

        $this->assertSame('john.email@gmail.com', $capturedEmail);
        $this->assertMatchesRegularExpression('/^\d{6}$/', (string) $capturedCode);

        $this->postJson(route('device.auth.otp.verify'), [
            'channel' => 'email',
            'otp' => $capturedCode,
        ])->assertOk()
            ->assertJsonPath('redirect', route('device.auth.complete'));

        $this->assertAuthenticatedAs($john);
        $this->assertSame('temporary', session('device_usage.mode'));
        $this->assertSame(0, Otp::where('user_id', $john->id)->where('used', false)->count());
    }

    public function test_02_face_verification_failure_blocks_additional_verification_and_creates_no_session(): void
    {
        $john = $this->createEnrolledStudent('John Target', '2026-1004', 'john4@gmail.com', '09172223333', 'JohnPass123!');

        $this->mock(LiveProfileFaceMatcher::class, function (MockInterface $mock): void {
            $mock->shouldReceive('attendanceReady')->andReturn(true);
            $mock->shouldReceive('verifyAttendance')->once()->andReturn([
                'match' => false,
                'liveness_passed' => true,
                'similarity' => 0.14,
                'code' => 'BIOMETRIC_MISMATCH',
                'method' => 'opencv_yunet_sface',
                'message' => 'Face did not match registered profile.',
            ]);
        });

        $this->startBorrowedLogin($john, 'JohnPass123!');

        $opt = $this->postJson(route('device.auth.face.options'))->assertOk();
        $challengeId = (string) $opt->json('face_challenge.id');
        $this->travel(4)->seconds();

        $this->postJson(route('device.auth.face.verify'), [
            'face_challenge' => $challengeId,
            'live_frames' => $this->sampleFrames(),
        ])->assertUnauthorized()
            ->assertJsonPath('success', false)
            ->assertJsonPath('code', 'BIOMETRIC_MISMATCH');

        // Additional verification stage MUST remain completely inaccessible.
        $this->postJson(route('device.auth.otp.send'), ['channel' => 'sms'])
            ->assertForbidden()
            ->assertJsonPath('code', 'FACE_VERIFICATION_REQUIRED');

        $this->postJson(route('device.auth.otp.verify'), ['channel' => 'sms', 'otp' => '123456'])
            ->assertForbidden()
            ->assertJsonPath('code', 'FACE_VERIFICATION_REQUIRED');

        $this->postJson(route('device.auth.recovery.verify'), ['recovery_code' => 'ABCD-EFGH'])
            ->assertForbidden()
            ->assertJsonPath('code', 'FACE_VERIFICATION_REQUIRED');

        $this->assertGuest();
        $this->get(route('home'))->assertRedirect(route('login'));
    }

    public function test_03_invalid_and_expired_otp_rejected_and_rate_limited(): void
    {
        $john = $this->createEnrolledStudent('John Otp', '2026-1005', 'john5@gmail.com', '09173334444', 'JohnPass123!');

        $sentCode = null;
        $this->mock(SemaphoreService::class, function (MockInterface $mock) use (&$sentCode): void {
            $mock->shouldReceive('isConfigured')->andReturn(true);
            $mock->shouldReceive('send')->andReturnUsing(function (string $phone, string $message) use (&$sentCode): bool {
                if (preg_match('/\b(\d{6})\b/', $message, $m)) {
                    $sentCode = $m[1];
                }
                return true;
            });
        });

        $this->startBorrowedLogin($john, 'JohnPass123!');
        $this->passLiveFaceStage($john);

        $this->postJson(route('device.auth.otp.send'), ['channel' => 'sms'])->assertOk();
        $wrongCode = $sentCode === '000000' ? '999999' : '000000';

        // Incorrect code rejected.
        $this->postJson(route('device.auth.otp.verify'), ['channel' => 'sms', 'otp' => $wrongCode])
            ->assertUnprocessable()
            ->assertJsonPath('code', 'OTP_INVALID')
            ->assertJsonPath('message', 'Invalid OTP.');
        $this->assertGuest();

        // Advance past default 5-minute OTP expiration (within 15-min auth window).
        $this->travel(6)->minutes();
        $this->postJson(route('device.auth.otp.verify'), ['channel' => 'sms', 'otp' => $sentCode])
            ->assertUnprocessable()
            ->assertJsonPath('code', 'OTP_EXPIRED')
            ->assertJsonPath('message', 'Expired OTP.');
        $this->assertGuest();

        // Repeated wrong attempts on the fresh OTP hit 429 rate limit on the 5th failure
        // and also block further OTP sends until the lockout window clears.
        $this->postJson(route('device.auth.otp.send'), ['channel' => 'sms'])->assertOk();
        for ($i = 0; $i < 4; $i++) {
            $this->postJson(route('device.auth.otp.verify'), ['channel' => 'sms', 'otp' => '111111'])
                ->assertUnprocessable();
        }
        $this->postJson(route('device.auth.otp.verify'), ['channel' => 'sms', 'otp' => '111111'])
            ->assertStatus(429)
            ->assertJsonPath('code', 'TOO_MANY_ATTEMPTS');
        $this->postJson(route('device.auth.otp.send'), ['channel' => 'sms'])
            ->assertStatus(429)
            ->assertJsonPath('code', 'TOO_MANY_ATTEMPTS');
        $this->assertGuest();
    }

    public function test_04_recovery_code_single_use_and_reuse_rejected_and_regeneration_invalidates_old(): void
    {
        $john = $this->createEnrolledStudent('John Recovery', '2026-1006', 'john6@gmail.com', '09174445555', 'JohnPass123!');

        // Generate 8 single-use recovery codes via settings endpoint.
        $gen = $this->actingAs($john)->postJson(route('recovery.generate'), ['current_password' => 'JohnPass123!'])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('remaining_count', 8);
        $codes = $gen->json('codes');
        $this->assertCount(8, $codes);
        $firstCode = $codes[0];
        $secondCode = $codes[1];

        // Log out and sign in on a borrowed device.
        $this->post(route('logout'));
        $this->freshBrowserSession();

        $this->startBorrowedLogin($john, 'JohnPass123!');
        $this->passLiveFaceStage($john);

        // First use succeeds.
        $this->postJson(route('device.auth.recovery.verify'), ['recovery_code' => $firstCode])
            ->assertOk()
            ->assertJsonPath('code', 'AUTHORIZATION_SUCCESSFUL')
            ->assertJsonPath('redirect', route('device.auth.complete'));
        $this->assertAuthenticatedAs($john);
        $this->assertSame('temporary', session('device_usage.mode'));

        // Log out and attempt to reuse the SAME recovery code -> must be rejected as already used!
        $this->post(route('logout'));
        $this->freshBrowserSession();

        $this->startBorrowedLogin($john, 'JohnPass123!');
        $this->passLiveFaceStage($john);

        $this->postJson(route('device.auth.recovery.verify'), ['recovery_code' => $firstCode])
            ->assertUnprocessable()
            ->assertJsonPath('code', 'RECOVERY_CODE_USED')
            ->assertJsonPath('message', 'Recovery code already used.');
        $this->assertGuest();

        // Now use second code to sign in, regenerate replacement codes, and verify old unused codes are invalidated.
        $this->postJson(route('device.auth.recovery.verify'), ['recovery_code' => $secondCode])->assertOk();
        $thirdOldCode = $codes[2];

        $this->postJson(route('recovery.generate'), ['current_password' => 'JohnPass123!'])->assertOk()->assertJsonPath('remaining_count', 8);
        $this->post(route('logout'));
        $this->freshBrowserSession();

        $this->startBorrowedLogin($john, 'JohnPass123!');
        $this->passLiveFaceStage($john);

        $this->postJson(route('device.auth.recovery.verify'), ['recovery_code' => $thirdOldCode])
            ->assertUnprocessable()
            ->assertJsonPath('code', 'RECOVERY_CODE_INVALID');
        $this->assertGuest();
    }

    public function test_05_logout_invalidates_temporary_session_and_preserves_owners_account(): void
    {
        $kevin = $this->createEnrolledStudent('Kevin Owner', '2026-1007', 'kevin7@gmail.com', '09175556666', 'KevinPass123!');
        $john = $this->createEnrolledStudent('John Borrower', '2026-1008', 'john8@gmail.com', '09176667777', 'JohnPass123!');
        $kevinKey = $this->authorizePersonalDevice($kevin, 'KevinPass123!', 'Kevin Galaxy');

        $gen = $this->actingAs($john)->postJson(route('recovery.generate'), ['current_password' => 'JohnPass123!'])->assertOk();
        $johnCode = $gen->json('codes.0');
        $this->post(route('logout'));
        $this->freshBrowserSession();

        // John completes borrowed-device authorization on Kevin's phone.
        $this->startBorrowedLogin($john, 'JohnPass123!');
        $this->passLiveFaceStage($john);
        $verifyResp = $this->postJson(route('device.auth.recovery.verify'), ['recovery_code' => $johnCode])->assertOk();
        $this->withCookie(config('session.cookie'), $verifyResp->getCookie(config('session.cookie'))->getValue());
        $this->assertAuthenticatedAs($john);

        // Snapshot John's session ID and handler payload to test replay after logout.
        $oldSessionId = app('session')->getId();
        $handler = app('session')->getHandler();
        $snapshot = $handler->read($oldSessionId);

        // John logs out.
        $this->post(route('logout'))
            ->assertRedirect(route('login'))
            ->assertCookieExpired(self::PERSONAL_COOKIE);
        $this->assertGuest();

        // Replay of John's prior session fails closed.
        $handler->write($oldSessionId, $snapshot);
        Auth::forgetGuards();
        $this->withCookie(config('session.cookie'), $oldSessionId)
            ->getJson(route('device.usage.status'))
            ->assertUnauthorized();

        // Audit log records temporary logout.
        $this->assertDatabaseHas('device_security_events', [
            'user_id' => $john->id,
            'event_type' => 'logout_temporary',
        ]);

        // Kevin can still sign into Kevin's own authorized device directly (Remember me works, no borrowed MFA).
        $this->freshBrowserSession();
        $kevinTicket = $this->recognize($kevinKey, $kevin->student_number);
        $this->assertNotNull($kevinTicket);

        $this->post(route('login.submit'), [
            'identifier' => $kevin->student_number,
            'password' => 'KevinPass123!',
            'device_ticket' => $kevinTicket,
            'remember' => true,
        ])->assertRedirect(route('home'));

        $this->assertAuthenticatedAs($kevin);
        $this->assertSame('personal', session('device_usage.mode'));
    }

    public function test_06_device_ownership_separation_on_shared_phone_blocks_cross_account_ticket(): void
    {
        $kevin = $this->createEnrolledStudent('Kevin Owner', '2026-1009', 'kevin9@gmail.com', '09177778888', 'KevinPass123!');
        $john = $this->createEnrolledStudent('John Borrower', '2026-1010', 'john10@gmail.com', '09178889999', 'JohnPass123!');

        $kevinKey = $this->authorizePersonalDevice($kevin, 'KevinPass123!', 'Kevin iPhone');

        // Recognize returns null for John, valid ticket only for Kevin.
        $this->assertNull($this->recognize($kevinKey, $john->student_number));
        $kevinTicket = $this->recognize($kevinKey, $kevin->student_number);
        $this->assertNotNull($kevinTicket);

        // Even if someone tampers and submits Kevin's valid device_ticket for John's login,
        // the backend rejects the cross-account ticket and requires John's borrowed-device authorization.
        $this->startBorrowedLogin($john, 'JohnPass123!', $kevinTicket);
        $this->assertGuest();
    }

    public function test_07_personal_device_login_recognizes_device_enables_remember_me_and_skips_borrowed_mfa(): void
    {
        $john = $this->createEnrolledStudent('John Personal', '2026-1011', 'john11@gmail.com', '09171110000', 'JohnPass123!');
        $johnKey = $this->authorizePersonalDevice($john, 'JohnPass123!', 'John Pixel');

        $ticket = $this->recognize($johnKey, $john->student_number);
        $this->assertNotNull($ticket);

        $resp = $this->post(route('login.submit'), [
            'identifier' => $john->student_number,
            'password' => 'JohnPass123!',
            'device_ticket' => $ticket,
            'remember' => true,
        ])->assertRedirect(route('home'));

        $this->assertAuthenticatedAs($john);
        $this->assertSame('personal', session('device_usage.mode'));
        $this->assertTrue((bool) session('device_usage.remember'));

        $cookie = $resp->getCookie(self::PERSONAL_COOKIE);
        $this->assertNotNull($cookie);
        $this->assertTrue($cookie->isHttpOnly());

        // Resumes across fresh browser restart within configured expiration policy.
        $this->freshBrowserSession();
        $this->withCookie(self::PERSONAL_COOKIE, $cookie->getValue());
        $this->travel(1)->day();

        $this->postJson(route('login.device.resume'), $this->deviceProof($johnKey, 'resume'))
            ->assertOk()
            ->assertJsonPath('resumed', true);
        $this->assertAuthenticatedAs($john);
    }

    public function test_08_temporary_session_expiration_revokes_access_automatically(): void
    {
        $john = $this->createEnrolledStudent('John Expiry', '2026-1012', 'john12@gmail.com', '09172220000', 'JohnPass123!');
        $gen = $this->actingAs($john)->postJson(route('recovery.generate'), ['current_password' => 'JohnPass123!'])->assertOk();
        $johnCode = $gen->json('codes.0');
        $this->post(route('logout'));
        $this->freshBrowserSession();

        $this->startBorrowedLogin($john, 'JohnPass123!');
        $this->passLiveFaceStage($john);
        $this->postJson(route('device.auth.recovery.verify'), ['recovery_code' => $johnCode])->assertOk();
        $this->assertAuthenticatedAs($john);

        // Travel past configured temporary idle expiration (default 15 minutes).
        $this->travel((int) config('device_usage.temporary_idle_minutes', 15) + 1)->minutes();

        $this->get(route('home'))
            ->assertRedirect(route('login'))
            ->assertSessionHas('error', 'Temporary session expired. Please sign in again.');
        $this->assertGuest();

        $this->assertDatabaseHas('device_security_events', [
            'user_id' => $john->id,
            'event_type' => 'temporary_session_expired',
        ]);
    }

    public function test_09_device_revocation_invalidates_active_session_and_requires_borrowed_auth_next_login(): void
    {
        $john = $this->createEnrolledStudent('John Revoke', '2026-1013', 'john13@gmail.com', '09173330000', 'JohnPass123!');
        $johnKey = $this->authorizePersonalDevice($john, 'JohnPass123!', 'John Old Phone');
        $device = AuthorizedLoginDevice::where('user_id', $john->id)->firstOrFail();

        // Log in on authorized personal device.
        $ticket = $this->recognize($johnKey, $john->student_number);
        $resp = $this->post(route('login.submit'), [
            'identifier' => $john->student_number,
            'password' => 'JohnPass123!',
            'device_ticket' => $ticket,
            'remember' => true,
        ])->assertRedirect(route('home'));
        $sessionCookie = $resp->getCookie(config('session.cookie'))->getValue();
        $this->withCookie(config('session.cookie'), $sessionCookie);

        // Revoke the device -> active session signed out + cookie cleared + audit logged.
        $this->deleteJson(route('device.usage.revoke', $device->id), ['password' => 'JohnPass123!'])
            ->assertOk()
            ->assertJsonPath('signed_out', true)
            ->assertJsonPath('message', 'Device access revoked.')
            ->assertCookieExpired(self::PERSONAL_COOKIE);
        $this->assertGuest();

        $this->assertDatabaseHas('device_security_events', [
            'user_id' => $john->id,
            'event_type' => 'device_revoked',
        ]);

        // Next login on that revoked device is treated as unrecognized and requires borrowed-device authorization.
        $this->freshBrowserSession();
        $this->assertNull($this->recognize($johnKey, $john->student_number));
        $this->startBorrowedLogin($john, 'JohnPass123!');
    }

    public function test_10_verification_method_separation_uses_only_johns_contacts_and_codes_never_kevins(): void
    {
        $kevin = $this->createEnrolledStudent('Kevin Owner', '2026-1014', 'kevin.owner@gmail.com', '09171119999', 'KevinPass123!');
        $john = $this->createEnrolledStudent('John Borrower', '2026-1015', 'john.borrower@gmail.com', '09178884321', 'JohnPass123!');

        // Generate recovery codes for BOTH Kevin and John.
        $kevinCode = $this->actingAs($kevin)->postJson(route('recovery.generate'), ['current_password' => 'KevinPass123!'])->assertOk()->json('codes.0');
        $this->post(route('logout'));
        $this->freshBrowserSession();

        $johnCode = $this->actingAs($john)->postJson(route('recovery.generate'), ['current_password' => 'JohnPass123!'])->assertOk()->json('codes.0');
        $this->post(route('logout'));
        $this->freshBrowserSession();

        $smsTo = null;
        $this->mock(SemaphoreService::class, function (MockInterface $mock) use (&$smsTo): void {
            $mock->shouldReceive('isConfigured')->andReturn(true);
            $mock->shouldReceive('send')->once()->andReturnUsing(function (string $phone) use (&$smsTo): bool {
                $smsTo = $phone;
                return true;
            });
        });

        $emailTo = null;
        $this->mock(EmailDeliveryService::class, function (MockInterface $mock) use (&$emailTo): void {
            $mock->shouldReceive('isOutboundDeliveryConfigured')->andReturn(true);
            $mock->shouldReceive('sendOtp')->once()->andReturnUsing(function (string $email) use (&$emailTo): EmailDeliveryResult {
                $emailTo = $email;
                return EmailDeliveryResult::accepted('brevo_api');
            });
        });

        $this->startBorrowedLogin($john, 'JohnPass123!');
        $this->passLiveFaceStage($john);

        // Even if a tampered request tries to override phone or email with Kevin's contact info,
        // backend ignores request contact params and delivers ONLY to John's registered phone/email.
        $this->postJson(route('device.auth.otp.send'), [
            'channel' => 'sms',
            'phone' => '09171119999',
        ])->assertOk()->assertJsonPath('masked_destination', '****4321');
        $this->assertSame('639178884321', $smsTo);

        $this->postJson(route('device.auth.otp.send'), [
            'channel' => 'email',
            'email' => 'kevin.owner@gmail.com',
        ])->assertOk()->assertJsonPath('masked_destination', 'j***@gmail.com');
        $this->assertSame('john.borrower@gmail.com', $emailTo);

        // Kevin's valid recovery code MUST be rejected for John's account.
        $this->postJson(route('device.auth.recovery.verify'), ['recovery_code' => $kevinCode])
            ->assertUnprocessable()
            ->assertJsonPath('code', 'RECOVERY_CODE_INVALID');
        $this->assertGuest();

        // Kevin's recovery code must remain unused for Kevin.
        $this->assertSame(8, RecoveryCode::where('user_id', $kevin->id)->where('used', false)->count());

        // John's own recovery code succeeds.
        $this->postJson(route('device.auth.recovery.verify'), ['recovery_code' => $johnCode])
            ->assertOk()
            ->assertJsonPath('code', 'AUTHORIZATION_SUCCESSFUL');
        $this->assertAuthenticatedAs($john);
    }

    public function test_11_unconfigured_sms_and_email_fail_closed_without_simulating_delivery(): void
    {
        $john = $this->createEnrolledStudent('John Unconfigured', '2026-1016', 'john16@gmail.com', '09175551234', 'JohnPass123!');

        $this->mock(SemaphoreService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('isConfigured')->andReturn(false);
            $mock->shouldNotReceive('send');
        });
        $this->mock(EmailDeliveryService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('isOutboundDeliveryConfigured')->andReturn(false);
            $mock->shouldNotReceive('sendOtp');
        });

        $this->startBorrowedLogin($john, 'JohnPass123!');
        $this->passLiveFaceStage($john);

        $this->postJson(route('device.auth.otp.send'), ['channel' => 'sms'])
            ->assertStatus(503)
            ->assertJsonPath('code', 'SMS_SERVICE_UNAVAILABLE');

        $this->postJson(route('device.auth.otp.send'), ['channel' => 'email'])
            ->assertStatus(503)
            ->assertJsonPath('code', 'EMAIL_SERVICE_UNAVAILABLE');

        $this->assertSame(0, Otp::where('user_id', $john->id)->where('used', false)->count());
        $this->assertGuest();
    }

    public function test_12_security_settings_displays_devices_contacts_recovery_and_audit_without_leaking_secrets(): void
    {
        $john = $this->createEnrolledStudent('John Settings', '2026-1017', 'john17@gmail.com', '09176664567', 'JohnPass123!');
        $gen = $this->actingAs($john)->postJson(route('recovery.generate'), ['current_password' => 'JohnPass123!'])->assertOk();
        $secretCode = $gen->json('codes.0');

        // Verify student settings page renders all required Account Security sections.
        $page = $this->actingAs($john)->get(route('settings'))->assertOk();
        $page->assertSee('Devices that stay signed in')
            ->assertSee('Where we send codes')
            ->assertSee('09176664567')
            ->assertSee('john17@gmail.com')
            ->assertSee('Security activity')
            ->assertSee('Remaining unused codes');

        // Verify security audit log endpoint & database never contain raw secrets.
        $activityResp = $this->actingAs($john)->getJson(route('device.usage.activity-log'))
            ->assertOk();
        $activityResp->assertDontSee($secretCode)
            ->assertDontSee('JohnPass123!');

        $summaries = DeviceSecurityEvent::where('user_id', $john->id)->pluck('summary')->implode(' ');
        $this->assertStringNotContainsString($secretCode, $summaries);
        $this->assertStringNotContainsString('JohnPass123!', $summaries);
    }

    public function test_13_john_logs_out_and_logs_in_again_on_kevins_phone_requires_fresh_mfa_while_kevin_stays_recognized(): void
    {
        $kevin = $this->createEnrolledStudent('Kevin Owner', '2026-1018', 'kevin18@gmail.com', '09171118888', 'KevinPass123!');
        $john = $this->createEnrolledStudent('John Borrower', '2026-1019', 'john19@gmail.com', '09172228888', 'JohnPass123!');

        // Generate recovery codes for John before simulating Kevin's active laptop session.
        $johnCodes = $this->actingAs($john)->postJson(route('recovery.generate'), ['current_password' => 'JohnPass123!'])->assertOk()->json('codes');
        $this->post(route('logout'));
        $this->freshBrowserSession();

        // Kevin authorizes both his phone and a separate laptop (active session on laptop).
        $kevinPhoneKey = $this->authorizePersonalDevice($kevin, 'KevinPass123!', 'Kevin Phone');
        $kevinLaptopKey = $this->authorizePersonalDevice($kevin, 'KevinPass123!', 'Kevin Laptop');

        $laptopTicket = $this->recognize($kevinLaptopKey, $kevin->student_number);
        $laptopLogin = $this->post(route('login.submit'), [
            'identifier' => $kevin->student_number,
            'password' => 'KevinPass123!',
            'device_ticket' => $laptopTicket,
            'remember' => true,
        ])->assertRedirect(route('home'));
        $kevinLaptopSessionId = $laptopLogin->getCookie(config('session.cookie'))->getValue();
        $handler = app('session')->getHandler();
        $kevinLaptopPayload = $handler->read($kevinLaptopSessionId);

        // Switch test client to a fresh browser session (Kevin's phone).
        $this->freshBrowserSession();
        // Restore Kevin's separate laptop session in the store (simulating an independent browser).
        $handler->write($kevinLaptopSessionId, $kevinLaptopPayload);

        // First borrowed login: John borrows Kevin's phone -> unrecognized -> Face + Recovery Code 1 -> Temporary session.
        $this->assertNull($this->recognize($kevinPhoneKey, $john->student_number));
        $this->startBorrowedLogin($john, 'JohnPass123!');
        $this->passLiveFaceStage($john);
        $auth1 = $this->postJson(route('device.auth.recovery.verify'), ['recovery_code' => $johnCodes[0]])->assertOk();
        $this->withCookie(config('session.cookie'), $auth1->getCookie(config('session.cookie'))->getValue());
        $this->assertAuthenticatedAs($john);
        $this->assertSame('temporary', session('device_usage.mode'));

        // John logs out -> temporary authorization completely revoked.
        $this->post(route('logout'))->assertRedirect(route('login'));
        $this->assertGuest();

        // Kevin's separate laptop session MUST remain completely unaffected!
        Auth::forgetGuards();
        $this->withCookie(config('session.cookie'), $kevinLaptopSessionId)
            ->getJson(route('device.usage.status'))
            ->assertOk()
            ->assertJsonPath('user_id', $kevin->id)
            ->assertJsonPath('mode', 'personal');

        // John returns to Kevin's phone and logs in AGAIN -> STILL unrecognized, MUST complete fresh face + fresh code!
        $this->freshBrowserSession();
        $this->assertNull($this->recognize($kevinPhoneKey, $john->student_number));
        $this->startBorrowedLogin($john, 'JohnPass123!');

        // Skipping face on second login is blocked (fresh face verification required!).
        $this->postJson(route('device.auth.recovery.verify'), ['recovery_code' => $johnCodes[1]])
            ->assertForbidden()
            ->assertJsonPath('code', 'FACE_VERIFICATION_REQUIRED');

        $this->passLiveFaceStage($john);
        $this->postJson(route('device.auth.recovery.verify'), ['recovery_code' => $johnCodes[1]])
            ->assertOk()
            ->assertJsonPath('code', 'AUTHORIZATION_SUCCESSFUL');
        $this->assertAuthenticatedAs($john);
        $this->assertSame('temporary', session('device_usage.mode'));
        $this->assertSame(0, AuthorizedLoginDevice::where('user_id', $john->id)->count());

        // John logs out; Kevin logs back in on Kevin's phone -> still recognized as Personal / Authorized!
        $this->post(route('logout'));
        $this->freshBrowserSession();
        $kevinPhoneTicket = $this->recognize($kevinPhoneKey, $kevin->student_number);
        $this->assertNotNull($kevinPhoneTicket);

        $this->post(route('login.submit'), [
            'identifier' => $kevin->student_number,
            'password' => 'KevinPass123!',
            'device_ticket' => $kevinPhoneTicket,
            'remember' => true,
        ])->assertRedirect(route('home'));
        $this->assertAuthenticatedAs($kevin);
        $this->assertSame('personal', session('device_usage.mode'));
        $this->assertTrue((bool) session('device_usage.remember'));
    }

    public function test_14_frontend_remember_me_tampering_rejected_by_backend_for_enrolled_and_unenrolled_students(): void
    {
        $enrolled = $this->createEnrolledStudent('Tamper Enrolled', '2026-1020', 'tamper20@gmail.com', '09173338888', 'TamperPass123!');
        $unenrolled = User::forceCreate([
            'name' => 'Tamper Unenrolled',
            'email' => 'tamper21@gmail.com',
            'email_verified_at' => now(),
            'student_number' => '2026-1021',
            'phone' => '09174448888',
            'role' => 'student',
            'is_active' => true,
            'student_registration_pending' => false,
            'must_change_password' => false,
            'password' => Hash::make('TamperPass123!'),
        ]);

        // 1. Enrolled student tampers with remember=1 and fake ticket -> forced to borrowed-device authorization, no persistent cookie.
        $resp1 = $this->post(route('login.submit'), [
            'identifier' => $enrolled->student_number,
            'password' => 'TamperPass123!',
            'remember' => '1',
            'device_ticket' => str_repeat('a', 64),
        ])->assertRedirect(route('device.auth.show'))
            ->assertCookieExpired(self::PERSONAL_COOKIE)
            ->assertCookieMissing(auth()->getRecallerName());
        $this->assertGuest();

        // 2. Unenrolled student tampers with remember=1 on unrecognized device -> backend forces temporary mode with remember=false.
        $this->freshBrowserSession();
        $resp2 = $this->post(route('login.submit'), [
            'identifier' => $unenrolled->student_number,
            'password' => 'TamperPass123!',
            'remember' => '1',
            'device_ticket' => str_repeat('b', 64),
        ])->assertRedirect(route('home'))
            ->assertSessionHas('device_usage.mode', 'temporary')
            ->assertSessionHas('device_usage.remember', false)
            ->assertCookieExpired(self::PERSONAL_COOKIE)
            ->assertCookieMissing(auth()->getRecallerName());
        $this->assertSame(0, AuthorizedLoginDevice::where('user_id', $unenrolled->id)->count());
    }

    public function test_15_login_page_renders_dynamic_device_status_container_with_safe_defaults(): void
    {
        $response = $this->get(route('login'))->assertOk();
        $response->assertSee('id="loginDeviceStatus"', false)
            ->assertSee('data-device-state="idle"', false)
            ->assertSee('id="loginDeviceStatusTitle"', false)
            ->assertSee('id="loginDeviceStatusDesc"', false)
            ->assertSee('id="rememberChoice">', false)
            ->assertDontSee('id="temporarySession"', false);

        $css = (string) file_get_contents(public_path('css/auth-login.css'));
        $this->assertStringContainsString('[data-device-state="checking"]', $css);
        $this->assertStringContainsString('[data-device-state="personal"]', $css);
    }
}
