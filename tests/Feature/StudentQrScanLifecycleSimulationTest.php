<?php

namespace Tests\Feature;

use App\Models\AcademicYear;
use App\Models\Attendance;
use App\Models\ClassSchedule;
use App\Models\Course;
use App\Models\Department;
use App\Models\Notification;
use App\Models\PeerFaceEnrollment;
use App\Models\Schedule;
use App\Models\Section;
use App\Models\Setting;
use App\Models\Subject;
use App\Models\User;
use App\Services\WebauthnService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * End-to-end simulation of every real-world Student QR scanning flow against a
 * Teacher's live QR attendance session:
 *
 *  1. Guest native-camera QR scan -> /login?qr_token=... -> login preserving qr_token
 *     -> /qr/scan/{token} -> /qr/verify-options -> ECDSA P-256 WebAuthn passkey signature
 *     -> /qr/verify-complete (require_biometric=1) -> Present + sign_count increment
 *     -> replay rejection -> already-clocked-in screen -> Teacher live clock-ins.
 *  2. Scanner payload matrix (/mobile/scan + /qr/scan-direct):
 *     full scan URL, JSON QR payload, formatted 6-digit PIN ("Code: 123-456"),
 *     rotated previous token within network grace window, expired rotated token (422),
 *     and recovery with latest rotated token.
 *  3. Phoneless / unregistered student graceful setup screen (require_biometric=1)
 *     + Peer Snap live 5-frame vouching (Alice vouches for Bob -> Bob marked Present
 *     with verification_channel=peer_biometric, Teacher clock-ins show voucher_student_name,
 *     and Bob survives continuous presence polls past grace period without Escaped).
 */
class StudentQrScanLifecycleSimulationTest extends TestCase
{
    use RefreshDatabase;

    private const CLASSROOM_LAT = 14.5995;
    private const CLASSROOM_LNG = 120.9842;

    private function asActor(User $user): self
    {
        $this->flushSession();

        return $this->actingAs($user)->withSession(['device_usage' => [
            'mode' => 'personal', 'authenticated_at' => now()->timestamp,
            'last_activity' => now()->timestamp, 'prompt' => false, 'remember' => false,
        ]]);
    }

    private function createEcKeyPair()
    {
        $opensslConfig = tempnam(sys_get_temp_dir(), 'sim-webauthn-');
        $this->assertNotFalse($opensslConfig);
        try {
            file_put_contents($opensslConfig, "[req]\n");
            $key = openssl_pkey_new([
                'config' => $opensslConfig,
                'private_key_bits' => 2048,
                'private_key_type' => OPENSSL_KEYTYPE_EC,
                'curve_name' => 'prime256v1',
            ]);
        } finally {
            @unlink($opensslConfig);
        }

        $this->assertNotFalse($key);

        return $key;
    }

    private function cborBytes(string $bytes): string
    {
        $len = strlen($bytes);
        if ($len < 24) {
            return chr(0x40 | $len) . $bytes;
        }
        if ($len < 256) {
            return "\x58" . chr($len) . $bytes;
        }

        return "\x59" . pack('n', $len) . $bytes;
    }

    private function buildAttestationObject($key, string $rpId, string $rawCredentialId, int $signCount = 1, int $flags = 0x45): string
    {
        $details = openssl_pkey_get_details($key);
        $x = str_pad($details['ec']['x'], 32, "\x00", STR_PAD_LEFT);
        $y = str_pad($details['ec']['y'], 32, "\x00", STR_PAD_LEFT);

        $coseKey = "\xa5"
            . "\x01\x02"
            . "\x03\x26"
            . "\x20\x01"
            . "\x21" . $this->cborBytes($x)
            . "\x22" . $this->cborBytes($y);

        $authData = hash('sha256', $rpId, true)
            . chr($flags)
            . pack('N', $signCount)
            . str_repeat("\x00", 16)
            . pack('n', strlen($rawCredentialId))
            . $rawCredentialId
            . $coseKey;

        return "\xa3"
            . "\x63fmt\x64none"
            . "\x67attStmt\xa0"
            . "\x68authData" . $this->cborBytes($authData);
    }

    private function seedClassroom(int $studentCount = 5): array
    {
        $ay = AcademicYear::create([
            'name' => now('Asia/Manila')->year . '-' . (now('Asia/Manila')->year + 1),
            'semester' => 1,
            'start_date' => now('Asia/Manila')->subMonths(2)->toDateString(),
            'end_date' => now('Asia/Manila')->addMonths(3)->toDateString(),
            'is_current' => true,
        ]);

        $dept = Department::create(['name' => 'Computing', 'code' => 'CCS']);
        $course = Course::create(['department_id' => $dept->id, 'name' => 'BSIT', 'code' => 'BSIT']);
        $section = Section::create([
            'course_id' => $course->id,
            'academic_year_id' => $ay->id,
            'name' => 'BSIT-3A',
            'year_level' => 3,
        ]);

        $teacher = User::forceCreate([
            'name' => 'Prof. Elena Cruz',
            'email' => 'qr.teacher@gmail.com',
            'employee_id' => 'TCH-QR-01',
            'password' => Hash::make('TeacherPass#2026'),
            'role' => 'teacher',
            'is_active' => true,
            'must_change_password' => false,
        ]);

        $subject = Subject::create([
            'code' => 'QR-301',
            'name' => 'Mobile & Biometric Security',
            'year_level' => 3,
            'semester' => 1,
            'course' => 'BSIT',
            'units' => 3,
            'instructor' => $teacher->name,
            'instructor_id' => $teacher->id,
            'section' => $section->name,
        ]);

        $todayName = now('Asia/Manila')->format('l');
        Schedule::create([
            'subject_id' => $subject->id,
            'day' => $todayName,
            'start_time' => '09:00:00',
            'end_time' => '11:00:00',
            'room' => 'CCS-Lab-301',
        ]);
        ClassSchedule::create([
            'subject_id' => $subject->id,
            'teacher_id' => $teacher->id,
            'section_id' => $section->id,
            'day_of_week' => $todayName,
            'start_time' => '09:00:00',
            'end_time' => '11:00:00',
            'room' => 'CCS-Lab-301',
        ]);

        $students = [];
        for ($i = 1; $i <= $studentCount; $i++) {
            $student = User::forceCreate([
                'name' => "Student {$i} Mendoza",
                'email' => "qr.student{$i}@gmail.com",
                'student_number' => sprintf('2026-QR%02d', $i),
                'course' => 'BSIT',
                'year_level' => '3',
                'section' => $section->name,
                'password' => Hash::make('StudentPass#2026'),
                'role' => 'student',
                'is_active' => true,
                'must_change_password' => false,
                'student_registration_pending' => false,
            ]);
            $subject->enrolledStudents()->attach($student->id);
            $students[] = $student;
        }

        Setting::set('feature.gps_verification', '1');
        Setting::set('anti_proxy_device_check', '1');
        Setting::set('gps_radius', '50');
        Setting::set('late_threshold', '15');
        Setting::set('presence_grace_minutes', '5');
        Setting::flushCache();

        return compact('teacher', 'subject', 'students');
    }

    public function test_guest_qr_scan_login_redirect_and_real_ecdsa_passkey_biometric_checkin(): void
    {
        Cache::flush();
        $clock = Carbon::today('Asia/Manila')->setTime(9, 2, 0);
        Carbon::setTestNow($clock);

        $rpId = 'attendance.example';
        $origin = 'https://attendance.example';
        config([
            'webauthn.rp_id' => $rpId,
            'webauthn.allowed_origins' => [$origin],
        ]);

        try {
            $env = $this->seedClassroom(2);
            /** @var User $teacher */
            $teacher = $env['teacher'];
            /** @var Subject $subject */
            $subject = $env['subject'];
            /** @var User $alice */
            $alice = $env['students'][0];
            $aliceParent = User::forceCreate([
                'name' => 'Guardian for Alice',
                'email' => 'guardian.alice@example.test',
                'password' => Hash::make('GuardianPass#2026'),
                'role' => 'parent',
                'is_active' => true,
            ]);
            $alice->parents()->attach($aliceParent->id);

            // Production default: biometric verification required!
            Setting::set('require_biometric', '1');
            Setting::flushCache();

            // 1. Alice registers a real ECDSA P-256 WebAuthn passkey and binds her device
            $webauthn = app(WebauthnService::class);
            $key = $this->createEcKeyPair();
            $rawCredId = random_bytes(32);
            $credIdB64Url = $webauthn->base64UrlEncode($rawCredId);
            $aliceDeviceKey = 'dev-bio-alice-' . bin2hex(random_bytes(8));

            $setupOpts = $this->asActor($alice)->authorizedBiometricOptions()->assertOk()->json();

            $registerClientData = json_encode([
                'type' => 'webauthn.create',
                'challenge' => $setupOpts['challenge'],
                'origin' => $origin,
            ], JSON_THROW_ON_ERROR);
            $attestation = $this->buildAttestationObject($key, $rpId, $rawCredId, 1);

            $this->postJson(route('webauthn.register'), [
                'current_password' => 'StudentPass#2026',
                'consent_accepted' => true,
                'credential_id' => $credIdB64Url,
                'transports' => ['internal'],
                'credential' => [
                    'id' => $credIdB64Url,
                    'type' => 'public-key',
                    'transports' => ['internal'],
                    'response' => [
                        'attestationObject' => $webauthn->base64UrlEncode($attestation),
                        'clientDataJSON' => $webauthn->base64UrlEncode($registerClientData),
                    ],
                ],
            ])->assertOk()->assertJsonPath('success', true);

            $this->asActor($alice)
                ->withHeaders(['X-Device-Key' => $aliceDeviceKey])
                ->postJson(route('device.bind'), [
                    'device_key' => $aliceDeviceKey,
                    'password' => 'StudentPass#2026',
                ])
                ->assertOk()
                ->assertJsonPath('is_bound', true);

            // 2. Teacher starts a live geofenced QR attendance session
            $startRes = $this->asActor($teacher)->postJson(route('teacher.qr.start'), [
                'subject_code' => $subject->code,
                'classroom_lat' => self::CLASSROOM_LAT,
                'classroom_lng' => self::CLASSROOM_LNG,
                'teacher_accuracy' => 8,
                'teacher_location_timestamp_ms' => now()->getTimestampMs(),
                'location_source' => 'device',
                'radius_meters' => 50,
                'grace_period_minutes' => 5,
            ])->assertOk()->assertJsonPath('success', true);

            $sessionId = (int) $startRes->json('session_id');
            $token = (string) $startRes->json('token');

            // 3. Alice scans Teacher's QR with native phone camera while logged OUT (guest)
            auth()->logout();
            $this->flushSession();

            $this->get(route('qr.scan', ['token' => $token]))
                ->assertRedirect(route('login', ['qr_token' => $token]));

            // 4. Alice logs in from the redirected login page preserving qr_token + her bound device_key
            $this->withHeaders(['X-Device-Key' => $aliceDeviceKey])
                ->post(route('login.submit'), [
                    'identifier' => $alice->email,
                    'password' => 'StudentPass#2026',
                    'qr_token' => $token,
                    'device_key' => $aliceDeviceKey,
                ])
                ->assertRedirect(route('qr.scan', ['token' => $token]));

            // 5. Alice lands on /qr/scan/{token} -> ready for WebAuthn biometric verification
            $this->withHeaders(['X-Device-Key' => $aliceDeviceKey])
                ->get(route('qr.scan', ['token' => $token]))
                ->assertOk()
                ->assertSee($subject->code);

            // The page offers face beside the fingerprint, or a way to set it up. Switched off, it shows neither.
            foreach (['attendance_pad_model', 'detector_model', 'recognizer_model'] as $model) {
                config()->set('face_match.'.$model, __FILE__);
            }
            $page = fn () => $this->withHeaders(['X-Device-Key' => $aliceDeviceKey])->get(route('qr.scan', ['token' => $token]))->assertOk();
            config()->set('face_match.attendance_enabled', false);
            $page()->assertDontSee('id="btnMethodFace"', false)->assertDontSee('id="faceSetupOption"', false);
            config()->set('face_match.attendance_enabled', true);
            $page()->assertSee('id="btnMethodFace"', false)->assertSee('id="faceSetupOption"', false)
                ->assertDontSee('id="fingerprintSetupOption"', false)->assertSee(route('settings.biometrics.face'), false);
            ob_start();
            imagejpeg(imagecreatetruecolor(200, 200));
            $jpeg = (string) ob_get_clean();
            app(\App\Services\ProfileFacePhotoService::class)->saveCameraViews($alice, ['front' => $jpeg, 'left' => $jpeg, 'right' => $jpeg]);
            app(\App\Services\FaceAttendanceConsent::class)->update($alice, $alice, 'adult_student');
            $page()->assertSee('id="btnMethodFace"', false)->assertDontSee('id="faceSetupOption"', false)
                ->assertSee('"activeMethod":"fingerprint"', false);

            // 6. Browser fetches WebAuthn QR verification challenge via POST /qr/verify-options
            // Preserve the signed-in browser session across the JSON options and completion requests.
            $this->withCredentials()->withCookie(config('session.cookie'), app('session')->getId());
            $verifyOpts = $this->withHeaders(['X-Device-Key' => $aliceDeviceKey])
                ->postJson(route('qr.verify.options'), [
                    'token' => $token,
                    'biometric_method' => 'fingerprint',
                ])
                ->assertOk()
                ->assertJsonPath('success', true)
                ->assertJsonPath('userVerification', 'required')
                ->assertJsonPath('allowCredentials.0.id', $credIdB64Url)
                ->json();

            // 7. Device signs the challenge with Alice's real ECDSA P-256 private key (sign_count = 2)
            $clientDataJson = json_encode([
                'type' => 'webauthn.get',
                'challenge' => $verifyOpts['challenge'],
                'origin' => $origin,
            ], JSON_THROW_ON_ERROR);
            $authData = hash('sha256', $rpId, true) . chr(0x05) . pack('N', 2);
            $this->assertTrue(openssl_sign(
                $authData . hash('sha256', $clientDataJson, true),
                $signature,
                $key,
                OPENSSL_ALGO_SHA256
            ));

            $signedPayload = [
                'token' => $token,
                'biometric_method' => 'fingerprint',
                'latitude' => self::CLASSROOM_LAT,
                'longitude' => self::CLASSROOM_LNG,
                'accuracy' => 9,
                'location_timestamp_ms' => now()->getTimestampMs(),
                'credential' => [
                    'id' => $credIdB64Url,
                    'type' => 'public-key',
                    'response' => [
                        'authenticatorData' => $webauthn->base64UrlEncode($authData),
                        'clientDataJSON' => $webauthn->base64UrlEncode($clientDataJson),
                        'signature' => $webauthn->base64UrlEncode($signature),
                    ],
                ],
            ];

            // 8. POST /qr/verify-complete records Present attendance and increments WebAuthn sign_count!
            $this->withHeaders(['X-Device-Key' => $aliceDeviceKey])
                ->postJson(route('qr.verify.complete'), $signedPayload)
                ->assertOk()
                ->assertJsonPath('success', true)
                ->assertJsonPath('status', 'Present');

            $this->assertSame(2, (int) $alice->webauthnCredentials()->firstOrFail()->sign_count);
            $this->assertDatabaseHas('authentication_logs', [
                'user_id' => $alice->id,
                'credential_id' => $credIdB64Url,
                'event_type' => 'authentication',
                'authentication_status' => 'success',
                'authentication_method' => 'webauthn_attendance',
            ]);
            $this->assertDatabaseHas('attendances', [
                'user_id' => $alice->id,
                'subject_code' => $subject->code,
                'date' => now('Asia/Manila')->toDateString(),
                'status' => 'Present',
            ]);
            $this->assertDatabaseHas('notifications', [
                'user_id' => $aliceParent->id,
                'related_user_id' => $alice->id,
                'type' => 'checkin',
                'subject_code' => $subject->code,
            ]);

            // 9. Replaying the exact same WebAuthn assertion fails (challenge consumed & sign_count not incremented)
            $this->withHeaders(['X-Device-Key' => $aliceDeviceKey])
                ->postJson(route('qr.verify.complete'), $signedPayload)
                ->assertStatus(422)
                ->assertJsonPath('success', false);

            // 10. Re-opening /qr/scan/{token} cleanly renders the "already clocked in" screen
            $this->withHeaders(['X-Device-Key' => $aliceDeviceKey])
                ->get(route('qr.scan', ['token' => $token]))
                ->assertOk()
                ->assertSee('already clocked in', false);

            // The teacher opens a separate session after the student's scan.
            $this->post(route('logout'))->assertRedirect(route('login'));
            $this->withCookie(config('session.cookie'), app('session')->getId());

            // 11. Teacher's live QR cockpit shows Alice Present (1/2 clocked in, 50% progress)
            $clockins = $this->asActor($teacher)
                ->getJson(route('teacher.qr.clockins', ['session_id' => $sessionId]))
                ->assertOk();
            $this->assertSame(1, (int) $clockins->json('stats.present'));
            $this->assertSame(1, (int) $clockins->json('stats.clocked_in'));
            $this->assertSame(50, (int) $clockins->json('stats.progress'));
            $this->assertStringContainsString($alice->name, json_encode($clockins->json('clockins')));
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_scanner_payload_formats_and_token_rotation_grace_window_and_expiry(): void
    {
        Cache::flush();
        $clock = Carbon::today('Asia/Manila')->setTime(9, 2, 0);
        Carbon::setTestNow($clock);

        try {
            $env = $this->seedClassroom(5);
            /** @var User $teacher */
            $teacher = $env['teacher'];
            /** @var Subject $subject */
            $subject = $env['subject'];
            [$s1, $s2, $s3, $s4, $s5] = $env['students'];

            $qrParent = User::forceCreate([
                'name' => 'Guardian QR',
                'email' => 'guardian.qr@example.test',
                'password' => Hash::make('GuardianPass#2026'),
                'role' => 'parent',
                'is_active' => true,
            ]);
            $codeParent = User::forceCreate([
                'name' => 'Guardian Code',
                'email' => 'guardian.code@example.test',
                'password' => Hash::make('GuardianPass#2026'),
                'role' => 'parent',
                'is_active' => true,
            ]);
            $s1->parents()->attach($qrParent->id);
            $s3->parents()->attach($codeParent->id);

            Setting::set('require_biometric', '0');
            Setting::flushCache();

            // Bind distinct devices for all 5 students & verify /mobile/scan renders cleanly
            $devices = [];
            foreach ($env['students'] as $idx => $student) {
                $devKey = "dev-fmt-{$idx}-" . bin2hex(random_bytes(6));
                $devices[$student->id] = $devKey;
                $this->asActor($student)
                    ->withHeaders(['X-Device-Key' => $devKey])
                    ->postJson(route('device.bind'), ['password' => 'StudentPass#2026', 'device_key' => $devKey])
                    ->assertOk();
            }
            $this->asActor($s1)->get(route('mobile.scan'))->assertOk();

            // Teacher starts live QR session
            $startRes = $this->asActor($teacher)->postJson(route('teacher.qr.start'), [
                'subject_code' => $subject->code,
                'classroom_lat' => self::CLASSROOM_LAT,
                'classroom_lng' => self::CLASSROOM_LNG,
                'teacher_accuracy' => 8,
                'teacher_location_timestamp_ms' => now()->getTimestampMs(),
                'radius_meters' => 50,
            ])->assertOk();

            $sessionId = (int) $startRes->json('session_id');
            $token1 = (string) $startRes->json('token');
            $scanUrl1 = (string) $startRes->json('scan_url');
            $code1 = (string) $startRes->json('session_code');

            // Format 1: Student 1 scans the full scan_url (as read from QR camera)
            $this->asActor($s1)->withHeaders(['X-Device-Key' => $devices[$s1->id]])->postJson(route('qr.scan.direct'), [
                'token' => $scanUrl1,
                'latitude' => self::CLASSROOM_LAT,
                'longitude' => self::CLASSROOM_LNG,
                'accuracy' => 9,
                'location_timestamp_ms' => now()->getTimestampMs(),
            ])->assertOk()->assertJsonPath('status', 'Present');
            $this->assertDatabaseHas('notifications', [
                'user_id' => $qrParent->id,
                'related_user_id' => $s1->id,
                'type' => 'checkin',
                'subject_code' => $subject->code,
            ]);

            // Format 2: Student 2 scans a JSON QR payload
            $this->asActor($s2)->withHeaders(['X-Device-Key' => $devices[$s2->id]])->postJson(route('qr.scan.direct'), [
                'token' => json_encode(['token' => $token1, 'subject_code' => $subject->code]),
                'latitude' => self::CLASSROOM_LAT,
                'longitude' => self::CLASSROOM_LNG,
                'accuracy' => 9,
                'location_timestamp_ms' => now()->getTimestampMs(),
            ])->assertOk()->assertJsonPath('status', 'Present');

            // Format 3: Student 3 types formatted 6-digit attendance PIN with prefix and dash ("Code: 123-456")
            $formattedPin = 'Code: ' . substr($code1, 0, 3) . '-' . substr($code1, 3, 3);
            $this->asActor($s3)->withHeaders(['X-Device-Key' => $devices[$s3->id]])->postJson(route('qr.scan.direct'), [
                'code' => $formattedPin,
                'latitude' => self::CLASSROOM_LAT,
                'longitude' => self::CLASSROOM_LNG,
                'accuracy' => 9,
                'location_timestamp_ms' => now()->getTimestampMs(),
            ])->assertOk()->assertJsonPath('status', 'Present');
            $this->assertSame('code', Attendance::where('user_id', $s3->id)->value('method'));
            $codeAlert = Notification::where('user_id', $codeParent->id)
                ->where('related_user_id', $s3->id)
                ->where('type', 'checkin')
                ->first();
            $this->assertNotNull($codeAlert);
            $this->assertStringContainsString('checked in to ' . $subject->name, $codeAlert->message);

            // Teacher rotates token after 15 seconds
            Carbon::setTestNow($clock->copy()->addSeconds(15));
            $refresh1 = $this->asActor($teacher)
                ->postJson(route('teacher.qr.refresh'), ['session_id' => $sessionId])
                ->assertOk();
            $token2 = (string) $refresh1->json('token');
            $this->assertNotSame($token1, $token2);

            // Format 4: Student 4 scans rotated previous token1 within 5 seconds (network latency grace window) -> Accepted!
            Carbon::setTestNow($clock->copy()->addSeconds(20));
            $this->asActor($s4)->withHeaders(['X-Device-Key' => $devices[$s4->id]])->postJson(route('qr.scan.direct'), [
                'token' => $token1,
                'latitude' => self::CLASSROOM_LAT,
                'longitude' => self::CLASSROOM_LNG,
                'accuracy' => 9,
                'location_timestamp_ms' => now()->getTimestampMs(),
            ])->assertOk()->assertJsonPath('status', 'Present');

            // Format 5: Advance +40 seconds past rotation -> old token1 is EXPIRED (422), latest fresh token succeeds!
            Carbon::setTestNow($clock->copy()->addSeconds(60));
            $refresh2 = $this->asActor($teacher)
                ->postJson(route('teacher.qr.refresh'), ['session_id' => $sessionId])
                ->assertOk();
            $token3 = (string) $refresh2->json('token');

            $this->asActor($s5)->withHeaders(['X-Device-Key' => $devices[$s5->id]])->postJson(route('qr.scan.direct'), [
                'token' => $token1,
                'latitude' => self::CLASSROOM_LAT,
                'longitude' => self::CLASSROOM_LNG,
                'accuracy' => 9,
                'location_timestamp_ms' => now()->getTimestampMs(),
            ])->assertStatus(422)->assertJsonPath('success', false);

            $this->asActor($s5)->withHeaders(['X-Device-Key' => $devices[$s5->id]])->postJson(route('qr.scan.direct'), [
                'token' => $token3,
                'latitude' => self::CLASSROOM_LAT,
                'longitude' => self::CLASSROOM_LNG,
                'accuracy' => 9,
                'location_timestamp_ms' => now()->getTimestampMs(),
            ])->assertOk()->assertJsonPath('status', 'Present');

            // All 5 enrolled students are now Present on Teacher's live dashboard (100% progress!)
            $clockins = $this->asActor($teacher)
                ->getJson(route('teacher.qr.clockins', ['session_id' => $sessionId]))
                ->assertOk();
            $this->assertSame(5, (int) $clockins->json('stats.present'));
            $this->assertSame(100, (int) $clockins->json('stats.progress'));
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_unregistered_student_qr_setup_screen_and_peer_snap_live_vouching_flow(): void
    {
        Cache::flush();
        $clock = Carbon::today('Asia/Manila')->setTime(9, 2, 0);
        Carbon::setTestNow($clock);

        try {
            $env = $this->seedClassroom(2);
            /** @var User $teacher */
            $teacher = $env['teacher'];
            /** @var Subject $subject */
            $subject = $env['subject'];
            [$alice, $bob] = $env['students'];

            Setting::set('require_biometric', '1');
            Setting::set('feature.peer_biometric', '1');
            Setting::flushCache();

            config([
                'peer_snap.enabled' => true,
                'peer_snap.verifier_url' => 'https://peer-verifier.example.test/verify',
                'peer_snap.verifier_token' => 'sim-peer-secret-token',
                'peer_snap.model_version' => 'arcface_v2',
                'peer_snap.match_threshold' => 0.75,
                'peer_snap.pad_threshold' => 0.90,
                'peer_snap.session_ttl_seconds' => 120,
                'peer_snap.lockout_minutes' => 15,
                'peer_snap.max_vouches' => 5,
                'peer_snap.presence_fresh_seconds' => 180,
            ]);

            $startRes = $this->asActor($teacher)->postJson(route('teacher.qr.start'), [
                'subject_code' => $subject->code,
                'classroom_lat' => self::CLASSROOM_LAT,
                'classroom_lng' => self::CLASSROOM_LNG,
                'teacher_accuracy' => 8,
                'teacher_location_timestamp_ms' => now()->getTimestampMs(),
                'radius_meters' => 50,
                'grace_period_minutes' => 5,
            ])->assertOk();
            $sessionId = (int) $startRes->json('session_id');
            $token = (string) $startRes->json('token');

            // 1. Phoneless/unregistered Bob opens /qr/scan/{token} with require_biometric=1 -> graceful setup screen (200)
            $this->asActor($bob)
                ->get(route('qr.scan', ['token' => $token]))
                ->assertOk()
                ->assertSee('Register a device sign-in method', false);

            // 2. Alice (bound device, already Present in this session) vouches for Bob via Peer Snap!
            $aliceDev = 'dev-peer-alice-' . bin2hex(random_bytes(6));
            $this->asActor($alice)->withHeaders(['X-Device-Key' => $aliceDev])->postJson(route('device.bind'), ['password' => 'StudentPass#2026', 'device_key' => $aliceDev])->assertOk();

            Attendance::create([
                'user_id' => $alice->id,
                'subject_id' => $subject->id,
                'subject_code' => $subject->code,
                'subject_name' => $subject->name,
                'session_id' => $sessionId,
                'date' => now('Asia/Manila')->toDateString(),
                'status' => 'Present',
                'time_in' => '09:02:00',
                'checked_in_at' => now(),
                'last_location_check_at' => now(),
                'last_latitude' => self::CLASSROOM_LAT,
                'last_longitude' => self::CLASSROOM_LNG,
                'last_accuracy' => 8,
                'last_distance_meters' => 4.2,
                'method' => 'qr',
                'monitoring_status' => 'active',
            ]);

            // Enroll Bob's active face reference for Peer Snap
            PeerFaceEnrollment::create([
                'user_id' => $bob->id,
                'verifier_subject_ref' => 'subj_bob_' . $bob->id,
                'model_version' => 'arcface_v2',
                'consented_at' => now()->subDay(),
                'enrolled_at' => now()->subDay(),
            ]);

            // Alice opens Peer Snap UI and lists eligible active sessions
            $this->asActor($alice)->get(route('peer-snap.index'))->assertOk();
            $peerSessions = $this->asActor($alice)
                ->withHeaders(['X-Device-Key' => $aliceDev])
                ->getJson(route('peer-snap.sessions'))
                ->assertOk()
                ->assertJsonPath('available', true)
                ->json('sessions');
            $this->assertNotEmpty($peerSessions);

            // Alice initiates Peer Snap vouch for Bob
            $ticket = $this->asActor($alice)
                ->withHeaders(['X-Device-Key' => $aliceDev])
                ->postJson(route('peer-snap.start'), [
                    'session_id' => $sessionId,
                    'student_number' => $bob->student_number,
                ])
                ->assertCreated()
                ->json();

            $verificationId = (string) $ticket['verification_id'];
            $nonce = (string) $ticket['nonce'];
            $challenge = (string) $ticket['challenge'];

            // Mock external HTTPS face verifier returning verified match + 5 live frames
            Http::fake([
                'https://peer-verifier.example.test/verify' => Http::response([
                    'verification_id' => $verificationId,
                    'nonce' => $nonce,
                    'challenge' => $challenge,
                    'subject_ref' => 'subj_bob_' . $bob->id,
                    'model_version' => 'arcface_v2',
                    'challenge_passed' => true,
                    'similarity' => 0.91,
                    'frames' => array_fill(0, 5, [
                        'face_count' => 1,
                        'quality_passed' => true,
                        'pad_score' => 0.97,
                    ]),
                ], 200),
            ]);

            $frames = [];
            for ($f = 0; $f < 5; $f++) {
                $frames[] = UploadedFile::fake()->image("live-frame-{$f}.jpg", 200, 200);
            }

            // Alice submits 5 live frames to confirm Bob's physical presence
            $this->asActor($alice)
                ->withHeaders(['X-Device-Key' => $aliceDev])
                ->post(route('peer-snap.confirm'), [
                    'verification_id' => $verificationId,
                    'nonce' => $nonce,
                    'frames' => $frames,
                ], ['Accept' => 'application/json'])
                ->assertOk();

            $bobAtt = Attendance::where('user_id', $bob->id)
                ->where('subject_code', $subject->code)
                ->where('date', now('Asia/Manila')->toDateString())
                ->firstOrFail();
            $this->assertSame('Present', $bobAtt->status);
            $this->assertSame('peer_biometric', $bobAtt->verification_channel);

            // Advance 10 minutes (> 5-min grace) -> Teacher clock-ins show Bob Present with voucher_student_name = Alice
            // and Bob is NEVER auto-flipped to Escaped!
            Carbon::setTestNow($clock->copy()->addMinutes(10));
            $clockins = $this->asActor($teacher)
                ->getJson(route('teacher.qr.clockins', ['session_id' => $sessionId]))
                ->assertOk()
                ->json('clockins');

            $bobRow = collect($clockins)->firstWhere('id', $bob->id);
            $this->assertNotNull($bobRow);
            $this->assertSame('Present', $bobRow['status']);
            $this->assertSame('peer_biometric', $bobRow['verification_channel']);
            $this->assertSame($alice->name, $bobRow['voucher_student_name']);

            // Bob's own active presence check preserves peer_verified and never flags Escaped
            $this->asActor($bob)
                ->getJson(route('student.presence.active'))
                ->assertOk()
                ->assertJsonPath('status', 'Present')
                ->assertJsonPath('monitoring_status', 'peer_verified');
        } finally {
            Carbon::setTestNow();
        }
    }
}
