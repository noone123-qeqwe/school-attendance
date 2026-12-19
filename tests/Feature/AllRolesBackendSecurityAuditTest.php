<?php

namespace Tests\Feature;

use App\Actions\Auth\ResolveAuthenticatedUserAction;
use App\Http\Controllers\AdminController;
use App\Http\Middleware\AdminTwoFactor;
use App\Http\Middleware\ResolveClientIpFromTrustedHeader;
use App\Models\AcademicYear;
use App\Models\Attendance;
use App\Models\AttendanceCorrection;
use App\Models\AttendanceSession;
use App\Models\Event;
use App\Models\ExcuseSubmission;
use App\Models\Notification;
use App\Models\Otp;
use App\Models\PeerFaceEnrollment;
use App\Models\PeerVouchRequest;
use App\Models\Schedule;
use App\Models\Setting;
use App\Models\Subject;
use App\Models\User;
use App\Models\Warning;
use App\Policies\PeerVouchPolicy;
use App\Policies\StudentPolicy;
use App\Services\AccountLockoutService;
use App\Services\AttendanceAutoCloseService;
use App\Services\DatabaseBackupService;
use App\Services\ParentService;
use App\Services\PeerBiometricAttendanceService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use ReflectionMethod;
use Tests\TestCase;

class AllRolesBackendSecurityAuditTest extends TestCase
{
    use RefreshDatabase;

    private function createUser(string $role, array $overrides = []): User
    {
        static $seq = 1;
        $n = $seq++;

        return User::forceCreate(array_merge([
            'name' => ucfirst($role) . " Audit {$n}",
            'student_number' => $role === 'student' ? sprintf('2026-9%04d', $n) : null,
            'employee_id' => in_array($role, ['teacher', 'admin'], true) ? strtoupper($role[0]) . "-AUD-{$n}" : null,
            'course' => $role === 'student' ? 'BSCS' : 'FACULTY',
            'year_level' => '2',
            'semester' => '1',
            'section' => $role === 'student' ? 'A' : null,
            'email' => "{$role}.audit.{$n}@gmail.com",
            'password' => Hash::make('StrongPass#12345'),
            'role' => $role,
            'admin_sub_role' => $role === 'admin' ? 'super_admin' : null,
            'is_active' => true,
            'must_change_password' => false,
            'student_registration_pending' => false,
        ], $overrides));
    }

    private function createSubject(User $teacher, array $overrides = []): Subject
    {
        static $seq = 1;
        $n = $seq++;

        return Subject::create(array_merge([
            'code' => "AUD{$n}01",
            'name' => "Audit Subject {$n}",
            'year_level' => 2,
            'semester' => 1,
            'course' => 'BSCS',
            'section' => 'A',
            'instructor' => $teacher->name,
            'instructor_id' => $teacher->id,
        ], $overrides));
    }

    public function test_auth_otp_blocks_cross_purpose_account_takeover_and_enforces_reset_token_and_active_status(): void
    {
        $victim = $this->createUser('student', ['email' => 'victim.student@gmail.com']);
        $attackerEmail = 'attacker.register@gmail.com';

        // Plant a register OTP for attacker's email while victim's otp_user_id is in session
        $registerCode = '654321';
        Cache::put('register_otp_' . md5($attackerEmail), [
            'hash' => Otp::hashCode($registerCode, 'register', 'e:' . $attackerEmail),
            'expires_at' => now()->addMinutes(5)->timestamp,
            'email' => $attackerEmail,
        ], now()->addMinutes(5));

        // Cross-purpose fallback MUST NOT accept register OTP on /verify-otp to verify victim
        $this->withSession([
            'otp_user_id' => $victim->id,
            'otp_purpose' => 'register',
            'otp_email' => $attackerEmail,
        ])->post(route('otp.verify'), ['otp' => $registerCode, 'purpose' => 'register'])
            ->assertSessionHasErrors('purpose');

        $this->assertNull(session('password_reset_user_id'));

        // Reset password MUST reject missing or invalid reset_token
        $validResetToken = str_repeat('a', 64);
        $this->withSession([
            'password_reset_user_id' => $victim->id,
            'password_reset_token' => $validResetToken,
            'password_reset_expires' => now()->addMinutes(10)->timestamp,
            'otp_purpose' => 'forgot_password',
        ])->post(route('otp.reset'), [
            'reset_token' => str_repeat('b', 64),
            'password' => 'NewStrong#Pass99',
            'password_confirmation' => 'NewStrong#Pass99',
        ])->assertRedirect(route('otp.forgot.form'));

        $this->assertTrue(Hash::check('StrongPass#12345', $victim->fresh()->password));

        // Expired reset window MUST be rejected
        $this->withSession([
            'password_reset_user_id' => $victim->id,
            'password_reset_token' => $validResetToken,
            'password_reset_expires' => now()->subMinute()->timestamp,
            'otp_purpose' => 'forgot_password',
        ])->post(route('otp.reset'), [
            'reset_token' => $validResetToken,
            'password' => 'NewStrong#Pass99',
            'password_confirmation' => 'NewStrong#Pass99',
        ])->assertRedirect(route('otp.forgot.form'));

        // Deactivated user MUST NOT be able to reset password
        $victim->forceFill(['is_active' => false])->save();
        $this->withSession([
            'password_reset_user_id' => $victim->id,
            'password_reset_token' => $validResetToken,
            'password_reset_expires' => now()->addMinutes(10)->timestamp,
            'otp_purpose' => 'forgot_password',
        ])->post(route('otp.reset'), [
            'reset_token' => $validResetToken,
            'password' => 'NewStrong#Pass99',
            'password_confirmation' => 'NewStrong#Pass99',
        ])->assertRedirect(route('otp.forgot.form'));

        // Active user with valid token succeeds and rotates remember_token
        Cache::flush();
        $victim->forceFill(['is_active' => true, 'remember_token' => 'old-remember-token'])->save();
        $this->withSession([
            'password_reset_user_id' => $victim->id,
            'password_reset_token' => $validResetToken,
            'password_reset_expires' => now()->addMinutes(10)->timestamp,
            'otp_purpose' => 'forgot_password',
        ])->post(route('otp.reset'), [
            'reset_token' => $validResetToken,
            'password' => 'NewStrong#Pass99',
            'password_confirmation' => 'NewStrong#Pass99',
        ])->assertRedirect(route('login'));

        $freshVictim = $victim->fresh();
        $this->assertTrue(Hash::check('NewStrong#Pass99', $freshVictim->password));
        $this->assertNotSame('old-remember-token', $freshVictim->remember_token);

        // Public unauthenticated /api/email/verify with missing email must return 422 (never 500)
        $this->postJson('/api/email/verify', [])->assertStatus(422);

        // API OTP endpoint responses carry private, no-store cache headers
        $apiRes = $this->postJson('/api/otp/verify', [
            'email' => 'nobody.audit@gmail.com',
            'otp' => '000000',
            'purpose' => 'register',
        ]);
        $apiRes->assertStatus(422);
        $this->assertStringContainsString('no-store', (string) $apiRes->headers->get('Cache-Control'));
    }

    public function test_canonical_lockout_prevents_alias_bypass_and_successful_login_does_not_clear_ip_counter(): void
    {
        Cache::flush();

        $victim = $this->createUser('student', [
            'email' => 'alias.victim@gmail.com',
            'student_number' => '2026-88001',
        ]);
        $attacker = $this->createUser('student', [
            'email' => 'alias.attacker@gmail.com',
            'student_number' => '2026-88002',
        ]);

        $lockout = app(AccountLockoutService::class);
        $ip = '198.51.100.42';

        // 3 failures via email + 2 failures via student_number must lock canonical user account
        for ($i = 0; $i < 3; $i++) {
            $lockout->recordFailedAttemptForUser($victim, $victim->email, $ip);
        }
        for ($i = 0; $i < 2; $i++) {
            $lockout->recordFailedAttemptForUser($victim, $victim->student_number, $ip);
        }

        $this->assertTrue($lockout->isUserLocked($victim));

        // Clearing attacker's own lockout on login must NOT clear IP brute-force counter or victim's lock
        $lockout->clearForUser($attacker, $ip);
        $this->assertTrue($lockout->isUserLocked($victim));

        // Recording enough more failures from the same IP hits IP_MAX_ATTEMPTS without having been reset by clearForUser
        for ($i = 0; $i < AccountLockoutService::IP_MAX_ATTEMPTS - 5; $i++) {
            $lockout->recordFailedAttempt("probe{$i}@gmail.com", $ip);
        }
        $this->assertTrue($lockout->isLocked('fresh@gmail.com', $ip));

        // ResolveAuthenticatedUserAction must NOT resolve by raw numeric primary key `users.id`
        $resolver = app(ResolveAuthenticatedUserAction::class);
        $byIdResult = $resolver->execute((string) $victim->id, 'StrongPass#12345');
        $this->assertSame('invalid', $byIdResult['status']);
        $this->assertNull($byIdResult['user']);

        $byNumberResult = $resolver->execute($victim->student_number, 'StrongPass#12345');
        $this->assertSame('ok', $byNumberResult['status']);
        $this->assertSame($victim->id, $byNumberResult['user']?->id);
    }

    public function test_trusted_proxy_ip_header_fails_closed_for_untrusted_peers_and_version_api_requires_admin_2fa(): void
    {
        // With no trusted_proxies configured, public internet peer must NOT be trusted for forwarded headers
        config([
            'app.trusted_proxies' => '',
            'app.client_ip_header' => 'CF-Connecting-IP',
        ]);
        $req = Request::create('/admin/dashboard', 'GET', [], [], [], [
            'REMOTE_ADDR' => '203.0.113.50',
            'HTTP_CF_CONNECTING_IP' => '10.0.0.1',
        ]);
        $this->assertFalse(ResolveClientIpFromTrustedHeader::isPeerTrusted($req, '203.0.113.50'));

        // Explicit CIDR in config('app.trusted_proxies') authorizes the proxy peer
        config(['app.trusted_proxies' => '203.0.113.0/24']);
        $this->assertTrue(ResolveClientIpFromTrustedHeader::isPeerTrusted($req, '203.0.113.50'));

        // Pre-2FA super admin token (without admin-2fa-verified ability) must NOT see internal metadata on /api/version
        $super = $this->createUser('admin', ['admin_sub_role' => 'super_admin']);
        $unverifiedToken = $super->createToken('pre-2fa', ['*'])->plainTextToken;
        $pre2faResp = $this->withHeader('Authorization', 'Bearer ' . $unverifiedToken)
            ->getJson('/api/version')
            ->assertOk();
        $this->assertArrayNotHasKey('commit', $pre2faResp->json());
        $this->assertArrayNotHasKey('database_version', $pre2faResp->json());

        // Verified 2FA super admin token receives full version metadata
        app('auth')->forgetGuards();
        $verifiedToken = $super->createToken('verified-2fa', ['admin-2fa-verified'])->plainTextToken;
        $verifiedResp = $this->withHeader('Authorization', 'Bearer ' . $verifiedToken)
            ->getJson('/api/version')
            ->assertOk();
        $this->assertArrayHasKey('commit', $verifiedResp->json());
        $this->assertArrayHasKey('database_version', $verifiedResp->json());
    }

    public function test_storage_fallback_blocks_normalized_private_paths_and_sandboxes_non_raster_files(): void
    {
        $excuseFile = storage_path('app/public/excuses/audit_secret_note.txt');
        $svgFile = storage_path('app/public/profile_images/audit_test_vector.svg');
        @mkdir(dirname($excuseFile), 0755, true);
        @mkdir(dirname($svgFile), 0755, true);
        file_put_contents($excuseFile, 'CONFIDENTIAL MEDICAL NOTE');
        file_put_contents($svgFile, '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>');

        try {
            $this->get('/storage/excuses/audit_secret_note.txt')->assertNotFound();
            $this->get('/storage/./excuses/audit_secret_note.txt')->assertNotFound();
            $this->get('/storage/profile_images/../excuses/audit_secret_note.txt')->assertNotFound();

            $svgResp = $this->get('/storage/profile_images/audit_test_vector.svg');
            $svgResp->assertOk();
            $this->assertStringContainsString('attachment', (string) $svgResp->headers->get('Content-Disposition'));
            $this->assertSame('sandbox', (string) $svgResp->headers->get('Content-Security-Policy'));
        } finally {
            @unlink($excuseFile);
            @unlink($svgFile);
        }
    }

    public function test_database_backup_sql_validator_blocks_all_four_lexer_differential_bypasses(): void
    {
        $service = app(DatabaseBackupService::class);
        $cases = [
            'pgsql_backslash_quote' => [
                'driver' => 'pgsql',
                'sql' => "INSERT INTO notes VALUES ('escaped \\' ); COPY users TO PROGRAM ''id''; --');",
            ],
            'sqlite_backslash_quote' => [
                'driver' => 'sqlite',
                'sql' => "INSERT INTO notes VALUES ('escaped \\' ); ATTACH DATABASE ''/tmp/pwn.db'' AS pwn; --');",
            ],
            'pgsql_nested_block_comment' => [
                'driver' => 'pgsql',
                // Non-nesting parser exits comment at first */, enters string on ', and misses COPY;
                // PostgreSQL tracks nested /* depth and executes COPY users FROM stdin;
                'sql' => "/* /* */ ' */ COPY users FROM stdin; -- '",
            ],
            'mysql_dollar_quote_poison' => [
                'driver' => 'mysql',
                'sql' => "SELECT '$$'; SELECT LOAD_FILE('/etc/passwd'); SELECT '$$';",
            ],
            'pgsql_hash_comment_poison' => [
                'driver' => 'pgsql',
                'sql' => "# not a comment in pgsql\nCOPY users TO PROGRAM 'id';",
            ],
        ];

        foreach ($cases as $label => $case) {
            $tmp = tempnam(sys_get_temp_dir(), 'sql_audit_');
            file_put_contents($tmp, $case['sql']);
            try {
                $threw = false;
                try {
                    $service->assertSafeSqlFile($tmp, $case['driver']);
                } catch (\RuntimeException) {
                    $threw = true;
                }
                $this->assertTrue($threw, "Expected SQL validator to reject bypass case: {$label}");
            } finally {
                @unlink($tmp);
            }
        }

        // Verify chunk-boundary lookahead ($i vs $limit) never replays multi-char tokens across 64KB chunk boundaries
        $padding = str_repeat('a', 65536 - 65 - strlen("INSERT INTO notes VALUES ('"));
        $boundarySql = "INSERT INTO notes VALUES ('" . $padding . "''still_inside');\nSELECT 1;\n";
        $tmpBoundary = tempnam(sys_get_temp_dir(), 'sql_boundary_');
        file_put_contents($tmpBoundary, $boundarySql);
        try {
            $service->assertSafeSqlFile($tmpBoundary, 'pgsql');
            $this->assertTrue(true);
        } finally {
            @unlink($tmpBoundary);
        }

        // Verify sensitive token/hash attributes are hidden from model serialization
        $sessionModel = new AttendanceSession([
            'subject_code' => 'CS101',
            'token' => 'secret-qr-token',
            'session_code' => '123456',
            'webauthn_challenge' => 'challenge-bytes',
        ]);
        $serializedSession = $sessionModel->toArray();
        $this->assertArrayNotHasKey('token', $serializedSession);
        $this->assertArrayNotHasKey('session_code', $serializedSession);
        $this->assertArrayNotHasKey('webauthn_challenge', $serializedSession);

        $bindingModel = new \App\Models\DeviceBinding([
            'device_hash' => 'secret-hash',
            'session_id' => 'secret-session',
            'device_name' => 'Test Phone',
        ]);
        $serializedBinding = $bindingModel->toArray();
        $this->assertArrayNotHasKey('device_hash', $serializedBinding);
        $this->assertArrayNotHasKey('session_id', $serializedBinding);
    }

    public function test_student_presence_verification_blocks_escape_evasion_and_correction_guards(): void
    {
        $teacher = $this->createUser('teacher');
        $student = $this->createUser('student');
        $subject = $this->createSubject($teacher);

        $session = AttendanceSession::create([
            'subject_code' => $subject->code,
            'created_by' => $teacher->id,
            'token' => AttendanceSession::generateToken($subject->code),
            'session_code' => '123456',
            'expires_at' => now()->addMinutes(30),
            'session_ends_at' => now()->addMinutes(45),
            'active' => true,
            'classroom_lat' => 12.37186,
            'classroom_lng' => 123.62011,
            'radius_meters' => 50,
            'grace_period_minutes' => 5,
        ]);

        $initialCheckAt = now('Asia/Manila')->subMinutes(3);
        $attendance = Attendance::create([
            'user_id' => $student->id,
            'subject_id' => $subject->id,
            'subject_code' => $subject->code,
            'subject_name' => $subject->name,
            'session_id' => $session->id,
            'date' => now('Asia/Manila')->toDateString(),
            'status' => 'Present',
            'time_in' => now('Asia/Manila')->subMinutes(10)->format('H:i:s'),
            'method' => 'qr',
            'monitoring_status' => 'warning',
            'outside_since' => now('Asia/Manila')->subMinutes(4),
            'last_location_check_at' => $initialCheckAt,
            'last_latitude' => 12.37186,
            'last_longitude' => 123.62011,
        ]);

        // 1. Accuracy = 0 must NOT refresh last_location_check_at or clear 'warning'
        $this->bindStudentDeviceFixture($student, 'attendance-fixture-'.$student->id);
        $this->actingAs($student)
            ->postJson(route('student.presence.verify'), [
                'session_id' => $session->id,
                'latitude' => 12.37186,
                'longitude' => 123.62011,
                'accuracy' => 0,
            ])
            ->assertOk()
            ->assertJsonPath('monitoring_status', 'warning');

        $attendance->refresh();
        $this->assertSame('warning', $attendance->monitoring_status);
        $this->assertSame($initialCheckAt->timestamp, Carbon::parse($attendance->last_location_check_at)->timestamp);

        // 2. Low accuracy (500m) must NOT clear 'warning' to 'unreliable_gps' and must NOT advance last_location_check_at
        $this->actingAs($student)
            ->postJson(route('student.presence.verify'), [
                'session_id' => $session->id,
                'latitude' => 12.37186,
                'longitude' => 123.62011,
                'accuracy' => 500,
            ])
            ->assertOk();

        $attendance->refresh();
        $this->assertSame('warning', $attendance->monitoring_status);
        $this->assertSame($initialCheckAt->timestamp, Carbon::parse($attendance->last_location_check_at)->timestamp);

        // 3. Absent/Excused rows cannot be mutated via presence verify
        $attendance->update(['status' => 'Absent']);
        $this->actingAs($student)
            ->postJson(route('student.presence.verify'), [
                'session_id' => $session->id,
                'latitude' => 12.37186,
                'longitude' => 123.62011,
                'accuracy' => 10,
            ])
            ->assertStatus(422);

        // 4. Student invitee search blocks wildcard-only roster dump (q=%%)
        $this->actingAs($student)
            ->getJson(route('student.calendar.search-invitees', ['q' => '%%']))
            ->assertOk()
            ->assertJsonPath('data', [])
            ->assertJsonPath('total', 0);

        // 5. AttendanceCorrectionController::store rejects Present, Excused, and future records
        $presentRec = Attendance::create([
            'user_id' => $student->id,
            'subject_id' => $subject->id,
            'subject_code' => $subject->code,
            'subject_name' => $subject->name,
            'date' => now('Asia/Manila')->subDays(2)->toDateString(),
            'status' => 'Present',
            'method' => 'qr',
        ]);
        $this->actingAs($student)
            ->post(route('corrections.store'), [
                'attendance_id' => $presentRec->id,
                'reason' => 'Testing correction on Present record',
            ])
            ->assertSessionHas('error');
        $this->assertDatabaseMissing('attendance_corrections', ['attendance_id' => $presentRec->id]);
    }

    public function test_profile_photo_cannot_unrevoke_external_face_enrollment_and_peer_snap_isolates_lockout(): void
    {
        Storage::fake('public');
        $student = $this->createUser('student');
        $otherTeacher = $this->createUser('teacher');
        $otherSubject = $this->createSubject($otherTeacher, ['section' => 'Z']);

        // External admin-revoked face enrollment must NOT be reactivated by uploading a profile photo
        $externalEnrollment = PeerFaceEnrollment::forceCreate([
            'user_id' => $student->id,
            'verifier_subject_ref' => 'ext-admin-subject-99',
            'model_version' => 'external-v1',
            'consented_at' => now()->subDays(5),
            'revoked_at' => now()->subDay(),
        ]);

        $this->actingAs($student)
            ->post(route('profile.image.update'), [
                'profile_image' => UploadedFile::fake()->image('avatar.jpg', 200, 200),
            ])
            ->assertRedirect();

        $this->assertNotNull($externalEnrollment->fresh()->revoked_at);

        // PeerVouchPolicy allows additional-factor QR face methods
        $policy = new PeerVouchPolicy();
        $session = AttendanceSession::create([
            'subject_code' => $otherSubject->code,
            'created_by' => $otherTeacher->id,
            'token' => AttendanceSession::generateToken($otherSubject->code),
            'session_code' => '777888',
            'expires_at' => now()->addMinutes(20),
            'session_ends_at' => now()->addMinutes(30),
            'active' => true,
            'classroom_lat' => 12.37186,
            'classroom_lng' => 123.62011,
            'radius_meters' => 50,
        ]);
        $voucher = $this->createUser('student', ['section' => 'Z']);
        Attendance::create([
            'user_id' => $voucher->id,
            'subject_id' => $otherSubject->id,
            'subject_code' => $otherSubject->code,
            'subject_name' => $otherSubject->name,
            'session_id' => $session->id,
            'date' => now('Asia/Manila')->toDateString(),
            'status' => 'Present',
            'method' => 'qr_face_device',
            'monitoring_status' => 'active',
            'last_location_check_at' => now()->subSeconds(5),
            'last_distance_meters' => 5,
        ]);
        $this->assertTrue($policy->create($voucher, $session));

        // Cross-class Peer Snap attempt must NOT charge target student's lockout counter
        $service = app(PeerBiometricAttendanceService::class);
        $beforeCount = PeerVouchRequest::where('subject_student_id', $student->id)->count();
        try {
            $service->start($voucher, $session->id, $student->student_number);
        } catch (\Throwable) {
            // Expected validation error because $student is not in section Z
        }
        $this->assertSame($beforeCount, PeerVouchRequest::where('subject_student_id', $student->id)->count());
    }

    public function test_parent_backend_counts_escaped_hides_coguardian_notifications_and_locks_finalized_excuses(): void
    {
        $teacher = $this->createUser('teacher');
        $subject = $this->createSubject($teacher);
        $student = $this->createUser('student', ['student_number' => '2026-77123']);
        $parentA = $this->createUser('parent');
        $parentB = $this->createUser('parent');

        DB::table('parent_student')->insert([
            'parent_id' => $parentA->id,
            'student_id' => $student->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Create 1 Present + 1 unexcused Escaped attendance record
        Attendance::create([
            'user_id' => $student->id,
            'subject_id' => $subject->id,
            'subject_code' => $subject->code,
            'subject_name' => $subject->name,
            'date' => now('Asia/Manila')->subDays(2)->toDateString(),
            'status' => 'Present',
            'method' => 'qr',
        ]);
        $escapedAtt = Attendance::create([
            'user_id' => $student->id,
            'subject_id' => $subject->id,
            'subject_code' => $subject->code,
            'subject_name' => $subject->name,
            'date' => now('Asia/Manila')->subDay()->toDateString(),
            'status' => 'Escaped',
            'method' => 'qr',
            'excused' => false,
        ]);

        // Parent API dashboard counts Escaped as unexcused absence (total = 2, present = 1, absent = 1, rate = 50%)
        $token = $parentA->createToken('parent-api')->plainTextToken;
        $apiDash = $this->withHeader('Authorization', 'Bearer ' . $token)
            ->getJson('/api/parent/dashboard')
            ->assertOk();
        $this->assertSame(1, $apiDash->json('data.0.stats.absent'));
        $this->assertSame(2, $apiDash->json('data.0.stats.total'));

        // Parent API childDetail accepts status=Escaped filter
        $apiChild = $this->withHeader('Authorization', 'Bearer ' . $token)
            ->getJson("/api/parent/child/{$student->id}?status=Escaped")
            ->assertOk();
        $this->assertSame(1, $apiChild->json('data.total'));

        // Co-guardian security notification on child must NOT leak to parentA in notifications page or poll
        Notification::create([
            'user_id' => $student->id,
            'related_user_id' => $student->id,
            'type' => 'parent_linked',
            'message' => 'Co-guardian secret.coguardian@gmail.com linked to your profile.',
            'is_read' => false,
        ]);
        $this->actingAs($parentA, 'web')
            ->get(route('parent.notifications'))
            ->assertOk()
            ->assertDontSee('secret.coguardian@gmail.com');

        $pollResp = $this->actingAs($parentA, 'web')
            ->getJson(route('notifications.poll'))
            ->assertOk();
        $this->assertStringNotContainsString('secret.coguardian@gmail.com', $pollResp->getContent());

        // ParentService::findStudent must NOT resolve raw numeric users.id (only student_number)
        $parentService = app(ParentService::class);
        $rejectedRawId = false;
        try {
            $parentService->findStudent((string) $student->id);
        } catch (\Exception) {
            $rejectedRawId = true;
        }
        $this->assertTrue($rejectedRawId, 'ParentService::findStudent must reject raw numeric users.id.');
        $this->assertSame($student->id, $parentService->findStudent($student->student_number)?->id);

        // Finalized excuse must reject new comments from parent
        $excuse = ExcuseSubmission::create([
            'user_id' => $student->id,
            'attendance_id' => $escapedAtt->id,
            'reason' => 'Medical visit',
            'description' => 'Clinic receipt attached',
            'status' => 'approved',
        ]);
        $this->actingAs($parentA, 'web')
            ->post(route('parent.excuse.comment', $excuse), ['body' => 'Late comment'])
            ->assertRedirect()
            ->assertSessionHas('error');

        // GuestExcuseController sets private, no-store cache headers
        $signedUrl = URL::temporarySignedRoute('guest.excuse', now()->addHour(), ['attendance' => $escapedAtt->id]);
        $guestRes = $this->get($signedUrl)->assertOk();
        $this->assertStringContainsString('no-store', (string) $guestRes->headers->get('Cache-Control'));
    }

    public function test_teacher_qr_ownership_subject_scoping_faculty_excuse_isolation_and_correction_defaults(): void
    {
        $teacherA = $this->createUser('teacher');
        $teacherB = $this->createUser('teacher');
        $student = $this->createUser('student');

        $subject = $this->createSubject($teacherA);
        $session = AttendanceSession::create([
            'subject_code' => $subject->code,
            'created_by' => $teacherA->id,
            'token' => AttendanceSession::generateToken($subject->code),
            'session_code' => '334455',
            'expires_at' => now()->addMinutes(20),
            'session_ends_at' => now()->addMinutes(30),
            'active' => true,
        ]);

        // Reassign subject to Teacher B: former teacher A must immediately lose QR session controls
        $subject->update(['instructor_id' => $teacherB->id, 'instructor' => $teacherB->name]);

        $this->actingAs($teacherA)
            ->postJson(route('teacher.qr.override'), [
                'session_id' => $session->id,
                'student_id' => $student->id,
                'status' => 'Present',
            ])
            ->assertStatus(403);

        $this->actingAs($teacherA)
            ->postJson(route('teacher.qr.stop'), ['session_id' => $session->id])
            ->assertStatus(403);

        // Closed session must reject qr.override even by current owner Teacher B
        $session->update(['active' => false]);
        $this->flushSession();
        $this->actingAs($teacherB)
            ->postJson(route('teacher.qr.override'), [
                'session_id' => $session->id,
                'student_id' => $student->id,
                'status' => 'Present',
            ])
            ->assertStatus(422);

        // Teacher cannot create blank-section wildcard subject
        $this->actingAs($teacherB)
            ->post(route('teacher.subjects.store'), [
                'code' => 'WILD999',
                'name' => 'Wildcard Class',
                'year_level' => 2,
                'semester' => 1,
                'section' => '',
            ])
            ->assertSessionHasErrors(['section']);

        // Faculty excuse from Teacher A on reassigned subject must NOT be reviewable by Teacher B
        $facultyAtt = Attendance::create([
            'user_id' => $teacherA->id,
            'subject_id' => $subject->id,
            'subject_code' => $subject->code,
            'subject_name' => $subject->name,
            'date' => now('Asia/Manila')->toDateString(),
            'status' => 'Absent',
            'method' => 'faculty_excuse',
        ]);
        $facultyExcuse = ExcuseSubmission::create([
            'user_id' => $teacherA->id,
            'attendance_id' => $facultyAtt->id,
            'reason' => 'Faculty medical leave',
            'description' => 'Doctor advised rest',
            'status' => 'pending',
        ]);
        $this->actingAs($teacherB)
            ->post(route('teacher.excuse.approve', $facultyExcuse))
            ->assertStatus(403);
        $this->assertSame('pending', $facultyExcuse->fresh()->status);

        // AttendanceCorrectionController::update with empty target_status approves as Present (not Absent!)
        $absentAtt = Attendance::create([
            'user_id' => $student->id,
            'subject_id' => $subject->id,
            'subject_code' => $subject->code,
            'subject_name' => $subject->name,
            'date' => now('Asia/Manila')->subDay()->toDateString(),
            'status' => 'Absent',
            'method' => 'manual',
        ]);
        $correction = AttendanceCorrection::create([
            'student_id' => $student->id,
            'attendance_id' => $absentAtt->id,
            'reason' => 'Was in class',
            'status' => 'pending',
        ]);
        $this->actingAs($teacherB)
            ->postJson(route('teacher.corrections.update', $correction), [
                'action' => 'approve',
                'target_status' => '',
            ])
            ->assertOk();
        $this->assertSame('Present', $absentAtt->fresh()->status);

        // Teacher markAllPresent must preserve Escaped rows
        $escapedToday = Attendance::create([
            'user_id' => $student->id,
            'subject_id' => $subject->id,
            'subject_code' => $subject->code,
            'subject_name' => $subject->name,
            'date' => now('Asia/Manila')->toDateString(),
            'status' => 'Escaped',
            'method' => 'qr',
        ]);
        $this->actingAs($teacherB)
            ->post(route('teacher.classroom.markAllPresent', $subject->code), [
                'date' => now('Asia/Manila')->toDateString(),
            ])
            ->assertRedirect();
        $this->assertSame('Escaped', $escapedToday->fresh()->status);

        // Cancelled event cannot be rescheduled by teacher
        $cancelledEvent = Event::create([
            'name' => 'Cancelled Review',
            'type' => 'meeting',
            'date' => now('Asia/Manila')->addDays(2)->toDateString(),
            'start_time' => '10:00:00',
            'end_time' => '11:00:00',
            'status' => 'cancelled',
            'created_by' => $teacherB->id,
            'organizer_id' => $teacherB->id,
        ]);
        $this->actingAs($teacherB)
            ->putJson(route('teacher.calendar.reschedule', $cancelledEvent), [
                'date' => now('Asia/Manila')->addDays(3)->toDateString(),
                'start_time' => '13:00',
                'end_time' => '14:00',
            ])
            ->assertStatus(422);
    }

    public function test_admin_backend_parent_password_persistence_rbac_policies_schedule_parser_and_summer_semester(): void
    {
        $super = $this->createUser('admin', ['admin_sub_role' => 'super_admin']);
        $dataEntry = $this->createUser('admin', ['admin_sub_role' => 'data_entry']);
        $auditor = $this->createUser('admin', ['admin_sub_role' => 'auditor']);
        $parent = $this->createUser('parent', ['must_change_password' => false, 'remember_token' => 'init-tok']);
        $student = $this->createUser('student', ['semester' => 'Summer', 'year_level' => '2']);
        $teacher = $this->createUser('teacher');

        // 1. Admin ParentManagementController::update persists must_change_password & rotates remember_token
        $this->actingAs($super)
            ->put(route('admin.parents.update', $parent), [
                'name' => $parent->name,
                'email' => $parent->email,
                'password' => 'ResetParent#9988',
            ])
            ->assertRedirect(route('admin.parents.index'));

        $parent->refresh();
        $this->assertTrue((bool) $parent->must_change_password);
        $this->assertNotSame('init-tok', $parent->remember_token);

        // 2. data_entry is blocked (403) from academic-years mutations, super_admin succeeds & clears current_id cache
        $this->flushSession();
        $this->actingAs($dataEntry)
            ->withSession([
                'admin_2fa_verified' => true,
                'admin_2fa_user_id' => $dataEntry->id,
                'admin_2fa_verified_at' => now()->timestamp,
            ])
            ->post(route('admin.academic-years.store'), [
                'name' => '2027-2028',
                'semester' => 1,
                'start_date' => '2027-08-01',
                'end_date' => '2027-12-20',
                'is_current' => 1,
            ])
            ->assertStatus(403);

        Cache::put('academic_year:current_id:v1', 999999, 60);
        $this->flushSession();
        $this->actingAs($super)
            ->withSession([
                'admin_2fa_verified' => true,
                'admin_2fa_user_id' => $super->id,
                'admin_2fa_verified_at' => now()->timestamp,
            ])
            ->post(route('admin.academic-years.store'), [
                'name' => '2027-2028',
                'semester' => 1,
                'start_date' => '2027-08-01',
                'end_date' => '2027-12-20',
                'is_current' => 1,
            ])
            ->assertRedirect(route('admin.academic-years.index'));
        $this->assertNull(Cache::get('academic_year:current_id:v1'));

        // 3. StudentPolicy blocks auditor from update/delete; deactivated super admin fails isSuperAdmin()
        $studentPolicy = new StudentPolicy();
        $this->assertFalse($studentPolicy->update($auditor, $student));
        $this->assertFalse($studentPolicy->delete($auditor, $student));
        $this->assertTrue($studentPolicy->update($dataEntry, $student));

        $inactiveSuper = $this->createUser('admin', ['admin_sub_role' => 'super_admin', 'is_active' => false]);
        $this->assertFalse($inactiveSuper->isSuperAdmin());

        // 4. AdminController::parseScheduleDays parses TUE/THU/TUESDAY/WEDNESDAY accurately
        $method = new ReflectionMethod(AdminController::class, 'parseScheduleDays');
        $method->setAccessible(true);
        $controller = app(AdminController::class);
        $this->assertSame(['Tuesday', 'Thursday'], $method->invoke($controller, 'TUE/THU'));
        $this->assertSame(['Tuesday', 'Wednesday', 'Thursday'], $method->invoke($controller, 'TUESDAY, WEDNESDAY, THURSDAY'));

        // 5. Summer semester normalization matches subject.semester=3 with user.semester='Summer'
        $summerSubject = $this->createSubject($teacher, ['semester' => 3, 'year_level' => 2]);
        $this->assertTrue($summerSubject->hasStudent($student));
        $this->assertTrue($student->getAllSubjects()->contains('id', $summerSubject->id));

        // 6. Admin overrideAttendanceRecord rejects faculty attendance rows with 404
        $facultyAtt = Attendance::create([
            'user_id' => $teacher->id,
            'subject_id' => $summerSubject->id,
            'subject_code' => $summerSubject->code,
            'subject_name' => $summerSubject->name,
            'date' => now('Asia/Manila')->toDateString(),
            'status' => 'Absent',
            'method' => 'faculty_excuse',
        ]);
        $this->actingAs($super)
            ->post(route('admin.attendance.override', $facultyAtt), [
                'status' => 'Present',
                'reason' => 'Should fail on faculty record',
            ])
            ->assertNotFound();
    }

    public function test_scheduled_commands_handle_carbon3_signed_diff_and_postgres_safe_queries(): void
    {
        $teacher = $this->createUser('teacher');
        $student = $this->createUser('student', ['created_at' => now()->subYear()]);
        $subject = $this->createSubject($teacher);

        // Two old absences 45 days apart, then an expired session today (another 45 days later):
        // Carbon 3 signed diffInDays bug previously treated -45 <= 7 as consecutive!
        Attendance::create([
            'user_id' => $student->id,
            'subject_id' => $subject->id,
            'subject_code' => $subject->code,
            'subject_name' => $subject->name,
            'date' => now('Asia/Manila')->subDays(90)->toDateString(),
            'status' => 'Absent',
            'excused' => false,
        ]);
        Attendance::create([
            'user_id' => $student->id,
            'subject_id' => $subject->id,
            'subject_code' => $subject->code,
            'subject_name' => $subject->name,
            'date' => now('Asia/Manila')->subDays(45)->toDateString(),
            'status' => 'Absent',
            'excused' => false,
        ]);

        AttendanceSession::create([
            'subject_code' => $subject->code,
            'created_by' => $teacher->id,
            'token' => AttendanceSession::generateToken($subject->code),
            'session_code' => '998877',
            'expires_at' => now()->subMinutes(20),
            'session_ends_at' => now()->subMinutes(10),
            'active' => true,
        ]);

        app(AttendanceAutoCloseService::class)->closeExpiredSessions();

        // Must NOT trigger consecutive-3 OSAS warning because absences were 45 days apart
        $this->assertDatabaseMissing('warnings', [
            'user_id' => $student->id,
            'subject_code' => $subject->code,
            'type' => 'warning_consecutive_3',
        ]);

        // TeacherController::checkConsecutiveAbsences must also reject absences 45 days apart (Carbon 3 abs diff)
        app(\App\Http\Controllers\TeacherController::class)->checkConsecutiveAbsences($student->id, $subject->code);
        $this->assertDatabaseMissing('warnings', [
            'user_id' => $student->id,
            'subject_code' => $subject->code,
            'type' => 'warning_consecutive_3',
        ]);

        // All 3 warning commands run cleanly with Postgres-safe queries & integer-safe sent_by=null
        $this->assertSame(0, Artisan::call('attendance:check-rate'));
        $this->assertSame(0, Artisan::call('attendance:warnings'));
        $this->assertSame(0, Artisan::call('attendance:check-warnings'));

        $rateWarning = Warning::where('user_id', $student->id)->where('type', 'Low Attendance Rate')->first();
        $this->assertNotNull($rateWarning);
        $this->assertNull($rateWarning->sent_by);
    }
}
