<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\FaceAttendanceChallenge;
use App\Services\FaceAttendanceConsent;
use App\Services\FaceMatcherProcess;
use App\Services\LiveProfileFaceMatcher;
use App\Services\LoginDeviceProof;
use App\Services\ProfileFacePhotoService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Mockery\MockInterface;
use Tests\SignsLoginDeviceChallenges;
use Tests\TestCase;

class FaceHeadTurnTest extends TestCase
{
    use RefreshDatabase, SignsLoginDeviceChallenges;

    private int $shade = 0;

    private function student(string $number = '2026-9301'): User
    {
        $student = User::forceCreate([
            'name' => 'Head Turn Student', 'email' => $number.'@example.test', 'email_verified_at' => now(),
            'student_number' => $number, 'role' => 'student', 'is_active' => true,
            'student_registration_pending' => false, 'must_change_password' => false,
            'password' => Hash::make('StudentPass123!'),
        ]);
        app(ProfileFacePhotoService::class)->saveCameraViews($student, array_fill_keys(['front', 'left', 'right'], $this->jpeg()));
        app(FaceAttendanceConsent::class)->update($student, $student, 'adult_student');

        return $student;
    }

    private function jpeg(): string
    {
        $image = imagecreatetruecolor(120, 120);
        $this->shade = ($this->shade + 7) % 250;
        imagefill($image, 0, 0, imagecolorallocate($image, $this->shade, 150, 140));
        for ($i = 0; $i < 60; $i++) {
            imageline($image, $i * 2, 0, 120 - $i, 120, imagecolorallocate($image, $i * 4, $this->shade, 90));
        }
        ob_start();
        imagejpeg($image, null, 85);
        imagedestroy($image);

        return (string) ob_get_clean();
    }

    private function frames(int $count): array
    {
        return array_map(fn (): string => 'data:image/jpeg;base64,'.base64_encode($this->jpeg()), range(1, $count));
    }

    private function turnFrames(int $perTurn = 3): array
    {
        return ['front' => $this->frames(1)[0], 'turns' => [$this->frames($perTurn), $this->frames($perTurn), $this->frames($perTurn)]];
    }

    private function enableFor(User $student): void
    {
        config([
            'face_match.turn_check_user_ids' => (string) $student->id,
            'face_match.detector_model' => __FILE__,
            'face_match.recognizer_model' => __FILE__,
            'face_match.attendance_pad_model' => __FILE__,
        ]);
    }

    private function challenge(User $student, array $extra = []): array
    {
        $challenge = $this->postJson(route('webauthn.face.options'), ['identifier' => $student->student_number] + $extra)
            ->assertOk()->json('face_challenge');
        $this->travel(4)->seconds();

        return $challenge;
    }

    private function signIn(User $student, array $challenge, array $extra = [])
    {
        return $this->postJson(route('webauthn.face.login'), $extra + [
            'identifier' => $student->student_number,
            'face_challenge' => $challenge['id'],
            'live_frames' => $this->frames(FaceAttendanceChallenge::FRAME_COUNT),
        ]);
    }

    public function test_an_unrecognized_device_gets_random_turns_with_both_sides_only_for_enabled_accounts(): void
    {
        $student = $this->student();
        $this->enableFor($student);
        $seen = [];
        for ($i = 0; $i < 40; $i++) {
            $challenge = $this->postJson(route('webauthn.face.options'), ['identifier' => $student->student_number])->json('face_challenge');
            $this->assertCount(3, $challenge['turns']);
            $this->assertEqualsCanonicalizing(['left', 'right'], array_values(array_unique($challenge['turns'])));
            $this->assertSame(FaceAttendanceChallenge::TURN_TTL_SECONDS, $challenge['expires_in']);
            $seen[implode($challenge['turns'])] = true;
        }
        $this->assertGreaterThan(3, count($seen), 'six orders are possible');

        $other = $this->student('2026-9302');
        $this->assertArrayNotHasKey('turns', $this->challenge($other));
        config(['face_match.turn_check_user_ids' => '*']);
        $this->assertCount(3, $this->challenge($other)['turns']);
    }

    public function test_leaving_out_the_turns_is_refused_before_the_face_is_checked(): void
    {
        $student = $this->student();
        $this->enableFor($student);
        $this->mock(FaceMatcherProcess::class)->shouldNotReceive('run');

        $this->signIn($student, $this->challenge($student))->assertUnprocessable()->assertJsonPath('code', 'HEAD_TURN_REQUIRED');
        $good = $this->turnFrames();
        foreach ([
            $this->frames(4), ['front' => $good['front']], ['turns' => $good['turns']],
            ['front' => $good['front'], 'turns' => [$good['turns'][0]]], ['front' => $good['front'], 'turns' => [$good['turns'][0], $good['turns'][1], []]],
        ] as $incomplete) {
            $this->assertSame('HEAD_TURN_REQUIRED',
                app(LiveProfileFaceMatcher::class)->rejectHeadTurns($student, $incomplete, ['left', 'right', 'left'])['code']);
        }
        $same = $this->frames(1)[0];
        $this->signIn($student, $this->challenge($student), ['turn_frames' => ['front' => $same, 'turns' => [[$same], [$same], [$same]]]])
            ->assertUnprocessable()->assertJsonPath('code', 'LIVENESS_FAILED');
        $this->assertGuest();
    }

    public function test_the_server_checks_its_own_turns_and_a_failed_turn_blocks_sign_in(): void
    {
        $student = $this->student();
        $this->enableFor($student);
        $sent = [];
        $this->mock(FaceMatcherProcess::class)->shouldReceive('run')->once()
            ->andReturnUsing(function (array $payload) use (&$sent): array {
                $sent = $payload;

                return ['ok' => false, 'code' => 'HEAD_TURN_FAILED', 'shifts' => [[0.05], [0.04]]];
            });
        $challenge = $this->challenge($student);

        $this->signIn($student, $challenge, ['turn_frames' => $this->turnFrames(), 'turns' => ['left', 'left', 'left']])
            ->assertUnprocessable()->assertJsonPath('code', 'HEAD_TURN_FAILED');
        $this->assertSame('head_turns', $sent['mode']);
        $this->assertSame($challenge['turns'], $sent['turns']);
        $this->assertIsString($sent['front_b64']);
        $this->assertSame([3, 3, 3], array_map('count', $sent['turns_b64']));
        $this->assertDatabaseHas('activity_log', ['log_name' => 'face-head-turn', 'causer_id' => $student->id]);
        $this->assertSame(0.363, $sent['threshold']);
        $this->assertGuest();
    }

    public function test_passed_turns_still_need_the_normal_face_check(): void
    {
        $student = $this->student();
        $this->enableFor($student);
        $this->partialMock(LiveProfileFaceMatcher::class, function (MockInterface $mock): void {
            $mock->shouldReceive('rejectHeadTurns')->twice()->andReturnNull();
            $mock->shouldReceive('verifyAttendance')->twice()->andReturn(
                ['match' => false, 'liveness_passed' => false, 'code' => 'LIVENESS_FAILED', 'message' => 'No'],
                ['match' => true, 'liveness_passed' => true, 'code' => 'MATCH', 'message' => 'Yes'],
            );
        });

        $this->signIn($student, $this->challenge($student), ['turn_frames' => $this->turnFrames()])->assertUnprocessable();
        $this->assertGuest();
        $this->signIn($student, $this->challenge($student), ['turn_frames' => $this->turnFrames()])->assertOk();
        $this->assertAuthenticatedAs($student);
    }

    private function checkIn(User $student, \App\Models\AttendanceSession $session, array $extra = []): array
    {
        $this->flushSession();
        $this->actingAs($student)->withSession(['device_usage' => ['mode' => 'personal', 'authenticated_at' => now()->timestamp, 'last_activity' => now()->timestamp, 'prompt' => false, 'remember' => false]]);
        app(\App\Services\QrSessionService::class)->refreshToken($session->fresh());
        $token = $session->fresh()->token;
        $this->get(route('qr.scan', ['token' => $token]))->assertOk();
        $cookie = [(string) config('session.cookie'), app('session')->getId()];
        $challenge = $this->withCredentials()->withCookie(...$cookie)->postJson(route('qr.verify.options'), ['token' => $token, 'biometric_method' => 'face'])->assertOk()->json('face_challenge');
        // Students get time to position their face, so a slow check-in still counts.
        $this->assertSame(isset($challenge['turns']) ? 180 : 150, $challenge['expires_in']);
        $this->travel($challenge['expires_in'] - 10)->seconds();

        return [$challenge, $this->withCredentials()->withCookie(...$cookie)->postJson(route('qr.verify.complete'), $extra + [
            'token' => $token, 'biometric_method' => 'face', 'face_challenge' => $challenge['id'], 'live_frames' => $this->frames(FaceAttendanceChallenge::FRAME_COUNT),
        ])];
    }

    public function test_a_photo_that_cannot_turn_its_head_is_refused_at_face_check_in(): void
    {
        foreach (['require_biometric' => '1', 'feature.face_verification' => '1', 'enforce_device_binding' => '0', 'anti_proxy_device_check' => '0'] as $key => $value) {
            \App\Models\Setting::set($key, $value);
        }
        $student = $this->student();
        $this->enableFor($student);
        config(['face_match.turn_check_user_ids' => '', 'face_match.attendance_strict_user_ids' => '', 'face_match.attendance_enabled' => true]);
        $teacher = User::forceCreate(['name' => 'Teacher', 'email' => 'turns@example.test', 'password' => 'x', 'role' => 'teacher', 'is_active' => true, 'email_verified_at' => now()]);
        $subject = \App\Models\Subject::create(['name' => 'Turns', 'code' => 'TURN1', 'instructor_id' => $teacher->id, 'course' => 'BSIT', 'year_level' => 1, 'semester' => 1]);
        $this->scheduleClassNow($subject);
        $subject->enrolledStudents()->attach($student->id);
        $session = app(\App\Services\QrSessionService::class)->startSession($teacher->id, 'TURN1', radiusMeters: 0);

        $this->partialMock(LiveProfileFaceMatcher::class, function (MockInterface $mock): void {
            $mock->shouldReceive('verifyAttendance')->times(2)->andReturn(
                ['match' => false, 'liveness_passed' => false, 'code' => 'LIVENESS_FAILED', 'message' => 'No'],
                ['match' => true, 'liveness_passed' => true, 'code' => 'MATCH', 'message' => 'Yes'],
            );
        });
        $worker = $this->mock(FaceMatcherProcess::class);
        $worker->shouldReceive('run')->twice()->andReturn(['ok' => false, 'code' => 'HEAD_TURN_FAILED'], ['ok' => true, 'code' => 'HEAD_TURNS_PASSED']);

        // Real classes stay as they are.
        [$challenge, $answer] = $this->checkIn($student, $session);
        $this->assertArrayNotHasKey('turns', $challenge);
        $answer->assertUnprocessable()->assertJsonPath('code', 'LIVENESS_FAILED');

        config(['face_match.attendance_strict_user_ids' => (string) $student->id]);
        [$challenge, $answer] = $this->checkIn($student, $session);
        $this->assertCount(3, $challenge['turns']);
        $answer->assertUnprocessable()->assertJsonPath('code', 'HEAD_TURN_REQUIRED');
        $this->checkIn($student, $session, ['turn_frames' => $this->turnFrames()])[1]->assertUnprocessable()->assertJsonPath('code', 'HEAD_TURN_FAILED');
        $this->assertDatabaseMissing('attendances', ['user_id' => $student->id, 'status' => 'Present']);

        // A test class asks everyone.
        config(['face_match.attendance_strict_user_ids' => '']);
        $subject->update(['name' => 'Turns '.\App\Services\TestDataService::LABEL, 'code' => 'TEST-TURN1']);
        $session->update(['subject_code' => 'TEST-TURN1']);
        app(\App\Services\FaceVerificationAttemptLimiter::class)->clear($student, (int) $session->id);
        $last = $this->checkIn($student, $session->fresh(), ['turn_frames' => $this->turnFrames()])[1];
        $last->assertOk()->assertJsonPath('success', true);
        $this->assertDatabaseHas('attendances', ['user_id' => $student->id, 'session_id' => $session->id]);
    }

    public function test_a_student_chooses_face_or_fingerprint_and_the_teacher_sees_a_fingerprint(): void
    {
        foreach (['require_biometric' => '1', 'feature.face_verification' => '1', 'enforce_device_binding' => '0', 'anti_proxy_device_check' => '0'] as $key => $value) {
            \App\Models\Setting::set($key, $value);
        }
        $owner = $this->student();
        $this->enableFor($owner);
        config(['face_match.attendance_strict_user_ids' => '', 'face_match.attendance_enabled' => true]);
        $noFace = User::forceCreate(['name' => 'No Face', 'email' => 'noface@example.test', 'email_verified_at' => now(), 'student_number' => '2026-9309', 'role' => 'student',
            'is_active' => true, 'student_registration_pending' => false, 'must_change_password' => false, 'password' => 'x']);
        $teacher = User::forceCreate(['name' => 'Teacher', 'email' => 'lent@example.test', 'password' => 'x', 'role' => 'teacher', 'is_active' => true, 'email_verified_at' => now()]);
        $subject = \App\Models\Subject::create(['name' => 'Lent', 'code' => 'LENT1', 'instructor_id' => $teacher->id, 'course' => 'BSIT', 'year_level' => 1, 'semester' => 1]);
        $this->scheduleClassNow($subject);
        foreach ([$owner, $noFace] as $student) {
            $subject->enrolledStudents()->attach($student->id);
            $student->webauthnCredentials()->create(['credential_id' => 'finger-'.$student->id, 'public_key' => '-----BEGIN PUBLIC KEY-----', 'sign_count' => 0, 'device_name' => 'Phone']);
        }
        $session = app(\App\Services\QrSessionService::class)->startSession($teacher->id, 'LENT1', radiusMeters: 0);
        $as = function (User $user): self {
            $this->withCredentials = false;
            $this->defaultCookies = [];
            $this->flushSession();

            return $this->actingAs($user)->withSession(['device_usage' => ['mode' => 'personal', 'authenticated_at' => now()->timestamp, 'last_activity' => now()->timestamp, 'prompt' => false, 'remember' => false]]);
        };
        $options = fn (User $student) => $as($student)->postJson(route('qr.verify.options'), ['token' => $session->fresh()->token, 'biometric_method' => 'fingerprint']);
        $page = fn (User $student) => $as($student)->get(route('qr.scan', ['token' => $session->fresh()->token]))->assertOk();

        // Real classes stay as they are.
        $options($owner)->assertOk()->assertJsonPath('available_methods', ['face', 'fingerprint']);
        $page($owner)->assertViewHas('defaultMethod', 'fingerprint');

        // A strict check-in opens on face, and the student may still choose the fingerprint.
        config(['face_match.attendance_strict_user_ids' => (string) $owner->id, 'face_match.fingerprint_spot_check' => 0]);
        $page($owner)->assertViewHas('hasFingerprint', true)->assertViewHas('defaultMethod', 'face')->assertViewHas('fingerprintAppOnly', true)
            ->assertSee('id="btnMethodFp"', false)->assertSee('id="btnMethodFace"', false)->assertDontSee('id="fingerprintSetupOption"', false);

        // A newly saved fingerprint needs one face check-in first, also after it is saved again.
        $rules = \App\Services\FingerprintCheckIn::class;
        $opensslConfig = (string) tempnam(sys_get_temp_dir(), 'attendance-lent-');
        file_put_contents($opensslConfig, "[req]\n");
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1', 'config' => $opensslConfig]);
        unlink($opensslConfig);
        $this->assertNotFalse($key);
        $finger = $owner->webauthnCredentials()->firstOrFail();
        $finger->update(['credential_id' => 'ZmluZ2Vy', 'public_key' => openssl_pkey_get_details($key)['key'], 'consent_given_at' => now()->subDays(3)]);
        $page($owner)->assertViewHas('fingerprintFaceReason', $rules::NEW_KEY);
        $options($owner)->assertUnprocessable()->assertJsonPath('code', 'FACE_REQUIRED');
        \App\Models\Attendance::forceCreate(['user_id' => $owner->id, 'subject_id' => $subject->id, 'subject_code' => 'LENT1', 'subject_name' => 'Lent', 'class' => 'A',
            'date' => now('Asia/Manila')->subDays(2)->toDateString(), 'time_in' => '08:00:00', 'checked_in_at' => now()->subDays(2), 'status' => 'Present', 'method' => 'qr_face']);
        $page($owner)->assertViewHas('fingerprintFaceReason', null);
        // Marked Absent by the teacher, the row no longer says "face". The log of the face check still does.
        \App\Models\Attendance::where('user_id', $owner->id)->update(['method' => 'manual', 'status' => 'Absent']);
        $audit = fn (bool $passed) => app(\App\Services\BiometricVerificationAuditService::class)->record($owner, request(), (int) $session->id, $passed, 'LIVENESS_FAILED');
        $audit(false);
        $page($owner)->assertViewHas('fingerprintFaceReason', $rules::NEW_KEY);
        $audit(true);
        \Spatie\Activitylog\Models\Activity::inLog('face-attendance')->update(['created_at' => now()->subDays(2)]);
        $page($owner)->assertViewHas('fingerprintFaceReason', null);
        $options($owner)->assertOk()->assertJsonPath('available_methods', ['face', 'fingerprint']);
        $finger->update(['consent_given_at' => now()->subDay()]);
        $options($owner)->assertUnprocessable()->assertJsonPath('message', $rules::NEW_KEY);
        $finger->update(['consent_given_at' => now()->subDays(3)]);

        // A surprise check stays the same for the whole class.
        config(['face_match.fingerprint_spot_check' => 1]);
        $page($owner)->assertViewHas('fingerprintFaceReason', $rules::SPOT_CHECK);
        $options($owner)->assertUnprocessable()->assertJsonPath('message', $rules::SPOT_CHECK);
        config(['face_match.fingerprint_spot_check' => 3]);
        $asked = collect(range(1, 300))->filter(function (int $id) use ($owner, $rules): bool {
            $class = (new \App\Models\AttendanceSession)->forceFill(['id' => $id]);
            $first = app($rules)->faceReason($owner, $class, $owner->webauthnCredentials()->get());
            $this->assertSame($first, app($rules)->faceReason($owner, $class, $owner->webauthnCredentials()->get()));

            return $first === $rules::SPOT_CHECK;
        })->count();
        $this->assertGreaterThan(60, $asked);
        $this->assertLessThan(140, $asked);
        config(['face_match.fingerprint_spot_check' => 0]);

        // A browser passkey may open with the phone's PIN, so only the app's fingerprint counts.
        $webauthn = app(\App\Services\WebauthnService::class);
        $app = 'android:apk-key-hash:dGVzdA';
        config(['webauthn.allowed_android_origins' => [$app]]);
        $send = function (string $origin, ?string $claimed = null, ?\Closure $between = null) use ($as, $owner, $session, $webauthn, $key): \Illuminate\Testing\TestResponse {
            $token = $session->fresh()->token;
            $as($owner)->get(route('qr.scan', ['token' => $token]))->assertOk();
            $cookie = [(string) config('session.cookie'), app('session')->getId()];
            $opts = $this->withCredentials()->withCookie(...$cookie)->postJson(route('qr.verify.options'), ['token' => $token])->assertOk()->json();
            $between && $between();
            $client = fn (string $from): string => json_encode(['type' => 'webauthn.get', 'challenge' => $opts['challenge'], 'origin' => $from]);
            $data = hash('sha256', $opts['rpId'], true).chr(5).pack('N', 1);
            openssl_sign($data.hash('sha256', $client($origin), true), $signature, $key, OPENSSL_ALGO_SHA256);

            return $this->withCredentials()->withCookie(...$cookie)->postJson(route('qr.verify.complete'), ['token' => $token, 'credential' => ['id' => 'ZmluZ2Vy', 'type' => 'public-key', 'response' => [
                'authenticatorData' => $webauthn->base64UrlEncode($data), 'clientDataJSON' => $webauthn->base64UrlEncode($client($claimed ?? $origin)), 'signature' => $webauthn->base64UrlEncode($signature),
            ]]]);
        };
        $web = 'http://localhost';
        $today = ['user_id' => $owner->id, 'session_id' => $session->id];
        $send($web)->assertUnprocessable()->assertJsonPath('code', 'FINGERPRINT_APP_ONLY');
        $this->assertFalse($send($web, $app)->assertUnprocessable()->json('success'));
        // A page that was open before the rule applied is refused as well.
        $send($app, null, fn () => config(['face_match.fingerprint_spot_check' => 1]))->assertUnprocessable()->assertJsonPath('code', 'FACE_REQUIRED');
        config(['face_match.fingerprint_spot_check' => 0]);
        $this->assertDatabaseMissing('attendances', $today);
        $send($app)->assertOk()->assertJsonPath('success', true);
        $this->assertDatabaseHas('attendances', $today + ['method' => 'qr']);
        \App\Models\Attendance::where($today)->forceDelete();

        $owner->webauthnCredentials()->delete();
        $page($owner)->assertViewHas('hasFingerprint', false)
            ->assertSee('id="btnMethodFp"', false)->assertSee('id="fingerprintSetupOption"', false)->assertSee(route('settings.biometrics.fingerprint'), false);

        // The teacher of a test class sees who used a fingerprint, with or without a saved face.
        config(['face_match.attendance_strict_user_ids' => '*']);
        $options($noFace)->assertOk()->assertJsonPath('available_methods', ['fingerprint']);
        \App\Models\Attendance::forceCreate(['user_id' => $noFace->id, 'subject_id' => $subject->id, 'subject_code' => 'LENT1', 'subject_name' => 'Lent', 'class' => 'A', 'session_id' => $session->id,
            'date' => now('Asia/Manila')->toDateString(), 'time_in' => '08:00:00', 'checked_in_at' => now(), 'status' => 'Present', 'method' => 'qr']);
        $seen = fn () => collect($as($teacher)->getJson(route('teacher.qr.clockins', ['session_id' => $session->id]))->assertOk()->json('clockins'))->where('fingerprint_only', true)->pluck('name')->all();
        $this->assertSame([], $seen());
        $subject->update(['name' => 'Lent '.\App\Services\TestDataService::LABEL, 'code' => 'TEST-LENT1']);
        \App\Models\AttendanceSession::query()->update(['subject_code' => 'TEST-LENT1']);
        \App\Models\Attendance::query()->update(['subject_code' => 'TEST-LENT1']);
        $this->assertSame(['No Face'], $seen());
        \App\Models\Attendance::forceCreate(['user_id' => $owner->id, 'subject_id' => $subject->id, 'subject_code' => 'TEST-LENT1', 'subject_name' => 'Lent', 'class' => 'A', 'session_id' => $session->id,
            'date' => now('Asia/Manila')->toDateString(), 'time_in' => '08:01:00', 'checked_in_at' => now(), 'status' => 'Present', 'method' => 'qr']);
        $this->assertEqualsCanonicalizing(['No Face', $owner->name], $seen());
    }

    public function test_a_worker_result_counts_only_when_it_clearly_passed(): void
    {
        $student = $this->student();
        $this->enableFor($student);
        $matcher = app(LiveProfileFaceMatcher::class);
        $turns = ['left', 'right', 'left'];
        foreach ([
            [['ok' => true, 'code' => 'HEAD_TURNS_PASSED'], null],
            [['ok' => true], 'MATCHER_UNAVAILABLE'],
            [null, 'MATCHER_UNAVAILABLE'],
            [['ok' => false, 'code' => 'LIVE_FACE_NOT_FOUND'], 'HEAD_TURN_FAILED'],
            [['ok' => false, 'code' => 'BIOMETRIC_MISMATCH'], 'BIOMETRIC_MISMATCH'],
        ] as [$answer, $expected]) {
            $this->mock(FaceMatcherProcess::class)->shouldReceive('run')->once()->andReturn($answer);
            $this->assertSame($expected, $matcher->rejectHeadTurns($student, $this->turnFrames(), $turns)['code'] ?? null);
        }
    }

    public function test_a_recognized_device_skips_the_turns_without_using_up_its_ticket(): void
    {
        $student = $this->student();
        $this->enableFor($student);
        $other = $this->student('2026-9303');
        $key = $this->deviceKey();
        $this->actingAs($student)->authorizeBrowser('StudentPass123!', $key, 'My Phone');
        $this->post(route('logout'));
        $ticket = $this->postJson(route('login.device.recognize'),
            $this->deviceProof($key, 'recognize') + ['identifier' => $student->student_number])->assertOk()->json('ticket');
        $this->assertNotNull($ticket);

        $this->assertArrayNotHasKey('turns', $this->challenge($student, ['device_ticket' => $ticket]));
        $this->assertArrayNotHasKey('turns', $this->challenge($student, ['device_ticket' => $ticket]));
        $this->assertCount(3, $this->challenge($student, ['device_ticket' => str_repeat('a', 64)])['turns']);
        config(['face_match.turn_check_user_ids' => '*']);
        $this->assertCount(3, $this->challenge($other, ['device_ticket' => $ticket])['turns']);
        $request = request();
        $request->setLaravelSession(app('session.store'));
        $request->merge(['device_ticket' => $ticket]);
        $this->assertNotNull(app(LoginDeviceProof::class)->forLogin($request, $student));
        $this->assertFalse(app(LoginDeviceProof::class)->isRecognized($request, $student));
    }

    public function test_the_older_face_sign_in_route_cannot_be_used_to_skip_the_turns(): void
    {
        $student = $this->student();
        $this->enableFor($student);
        config(['biometric.face_provider' => 'local_live']);
        $this->mock(FaceMatcherProcess::class)->shouldNotReceive('run');
        $this->withCredentials()->withCookie(config('session.cookie'), app('session')->getId());
        $body = ['identifier' => $student->student_number, 'purpose' => 'verify_login'];
        $session = $this->postJson(route('biometrics.face.verify.session'), $body)->assertOk()->json('session_id');
        $this->travel(4)->seconds();

        $response = $this->postJson(route('biometrics.face.verify.complete'), $body + [
            'session_id' => $session, 'live_frames' => $this->frames(5),
        ]);
        $this->assertNotTrue($response->json('success'));
        $this->assertStringContainsString('head turn', (string) $response->json('message'));
        $this->assertGuest();
    }

    public function test_device_authorization_always_asks_for_the_turns(): void
    {
        $student = $this->student();
        $this->enableFor($student);
        $this->mock(FaceMatcherProcess::class)->shouldNotReceive('run');
        $this->post(route('login.submit'), ['identifier' => $student->student_number, 'password' => 'StudentPass123!'])
            ->assertRedirect(route('device.auth.show'));

        $challenge = $this->postJson(route('device.auth.face.options'))->assertOk()->json('face_challenge');
        $this->assertCount(3, $challenge['turns']);
        $this->travel(4)->seconds();
        $this->postJson(route('device.auth.face.verify'), ['face_challenge' => $challenge['id'], 'live_frames' => $this->frames(5)])
            ->assertUnprocessable()->assertJsonPath('code', 'HEAD_TURN_REQUIRED')
            ->assertJsonPath('message', 'This device also needs a short head turn check. Refresh the page and try again.');
        $this->assertGuest();
    }
}
