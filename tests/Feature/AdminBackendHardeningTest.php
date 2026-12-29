<?php

namespace Tests\Feature;

use App\Http\Controllers\Admin\BackupController;
use App\Http\Middleware\AdminTwoFactor;
use App\Http\Middleware\EnsureAdminIpWhitelisted;
use App\Models\AcademicYear;
use App\Models\Announcement;
use App\Models\Attendance;
use App\Models\AttendanceCorrection;
use App\Models\BackupLog;
use App\Models\ClassSchedule;
use App\Models\ClassStudentAssistant;
use App\Models\Course;
use App\Models\Department;
use App\Models\DeviceBinding;
use App\Models\Event;
use App\Models\ExcuseSubmission;
use App\Models\Holiday;
use App\Models\Notification;
use App\Models\Otp;
use App\Models\Section;
use App\Models\Setting;
use App\Models\Subject;
use App\Models\User;
use App\Services\PolicyService;
use App\Services\PostgresBackupService;
use App\Services\VersionService;
use App\Traits\SanitizesExport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use ReflectionMethod;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

class AdminBackendHardeningTest extends TestCase
{
    use RefreshDatabase;

    private function createUser(string $role, array $overrides = []): User
    {
        $suffix = uniqid();

        return User::forceCreate(array_merge([
            'name' => ucfirst($role) . ' User ' . $suffix,
            'student_number' => $role === 'student' ? '2026-' . random_int(10000, 99999) : null,
            'employee_id' => in_array($role, ['teacher', 'admin'], true) ? strtoupper($role[0]) . '-' . random_int(1000, 9999) : null,
            'course' => $role === 'student' ? 'BSCS' : 'FACULTY',
            'year_level' => '1',
            'semester' => '1',
            'section' => $role === 'student' ? 'A' : null,
            'email' => $role . '.' . $suffix . '@gmail.com',
            'password' => Hash::make('StrongPass#12345'),
            'role' => $role,
            'admin_sub_role' => $role === 'admin' ? 'super_admin' : null,
            'is_active' => true,
            'must_change_password' => false,
            'student_registration_pending' => false,
        ], $overrides));
    }

    public function test_pre_2fa_admin_is_blocked_from_shared_auth_routes_webauthn_and_non_forced_password_change(): void
    {
        $admin = $this->createUser('admin', ['admin_sub_role' => 'super_admin']);

        // Explicitly clear admin_2fa_verified so the admin is in the pre-2FA login state.
        $this->actingAs($admin)
            ->withSession(['admin_2fa_verified' => false])
            ->postJson(route('otp.email.change'), ['new_email' => 'hijack@gmail.com', 'otp' => '123456'])
            ->assertStatus(403);

        $this->actingAs($admin)
            ->withSession(['admin_2fa_verified' => false])
            ->postJson(route('recovery.generate'))
            ->assertStatus(403);

        $this->actingAs($admin)
            ->withSession(['admin_2fa_verified' => false])
            ->getJson('/webauthn/register-options')
            ->assertStatus(403);

        $this->actingAs($admin)
            ->withSession(['admin_2fa_verified' => false])
            ->postJson(route('password.change.submit'), [
                'password' => 'NewStrongPass#999',
                'password_confirmation' => 'NewStrongPass#999',
            ])
            ->assertStatus(403);

        // Verified admin changing password without must_change_password must supply current_password.
        $this->actingAs($admin)
            ->post(route('password.change.submit'), [
                'password' => 'NewStrongPass#999',
                'password_confirmation' => 'NewStrongPass#999',
            ])
            ->assertSessionHasErrors('current_password');
    }

    public function test_admin_middleware_returns_json_403_and_deactivated_sanctum_user_does_not_crash(): void
    {
        $student = $this->createUser('student');
        $auditor = $this->createUser('admin', ['admin_sub_role' => 'auditor']);
        $unknownRole = $this->createUser('admin', ['admin_sub_role' => null]);
        $inactiveAdmin = $this->createUser('admin', ['admin_sub_role' => 'super_admin', 'is_active' => false]);

        $this->actingAs($student)
            ->getJson(route('admin.dashboard'))
            ->assertStatus(403);

        $this->flushSession();
        $this->actingAs($auditor)
            ->getJson(route('admin.settings'))
            ->assertStatus(403);

        $this->flushSession();
        $this->actingAs($unknownRole)
            ->getJson(route('admin.activity.log'))
            ->assertStatus(403);

        $this->flushSession();
        $this->actingAs($auditor)
            ->postJson(route('admin.announcements.store'), [
                'title' => 'Blocked',
                'content' => 'Auditors are read-only',
            ])
            ->assertStatus(403);

        // Deactivated Sanctum API token user must get JSON 403 without RequestGuard::logout() 500 crash.
        $this->flushSession();
        $this->app['auth']->forgetGuards();
        $token = $inactiveAdmin->createToken('api-test', ['admin-2fa-verified'])->plainTextToken;
        $this->withToken($token)
            ->getJson('/api/user')
            ->assertStatus(403)
            ->assertJsonFragment(['account_disabled' => true]);

        $this->assertSame(0, $inactiveAdmin->tokens()->count());
    }

    public function test_admin_ip_whitelist_supports_cidr_and_ipv6_and_update_settings_prevents_self_lockout_and_handles_toggles(): void
    {
        $this->assertTrue(EnsureAdminIpWhitelisted::isValidEntry('10.20.0.0/16'));
        $this->assertTrue(EnsureAdminIpWhitelisted::isValidEntry('2001:db8::/32'));
        $this->assertFalse(EnsureAdminIpWhitelisted::isValidEntry('not-an-ip'));

        $this->assertTrue(EnsureAdminIpWhitelisted::isIpAllowed('10.20.5.9', ['10.20.0.0/16']));
        $this->assertFalse(EnsureAdminIpWhitelisted::isIpAllowed('10.21.5.9', ['10.20.0.0/16']));
        $this->assertTrue(EnsureAdminIpWhitelisted::isIpAllowed('2001:db8::1', ['2001:db8::/32']));

        $super = $this->createUser('admin', ['admin_sub_role' => 'super_admin']);

        // Attempt to set whitelist excluding caller's own IP (127.0.0.1) must be rejected.
        $this->actingAs($super)
            ->post(route('admin.settings.update'), [
                'admin_ip_whitelist' => '203.0.113.10',
                'current_password' => 'StrongPass#12345',
            ])
            ->assertSessionHasErrors('admin_ip_whitelist');

        // The page only offers settings that change something, and shows the real current term.
        \App\Models\AcademicYear::create([
            'name' => '2031-2032', 'semester' => 2, 'start_date' => '2031-11-01', 'end_date' => '2032-03-31', 'is_current' => true,
        ]);
        $page = $this->actingAs($super)->withSession(['admin_2fa_verified' => true])->get(route('admin.settings'))->assertOk();
        $page->assertSee('2031-2032')->assertSee('New code every 15 seconds');
        foreach (['qr_expiry', 'absent_threshold', 'academic_year', 'current_semester', 'school_short_name', 'school_subtitle'] as $unused) {
            $page->assertDontSee('name="' . $unused . '"', false);
        }

        // Explicit toggle off persists '0' when security_toggles_present=1.
        Setting::set('require_biometric', '1');
        $this->actingAs($super)
            ->post(route('admin.settings.update'), [
                'security_toggles_present' => '1',
                'require_biometric' => '0',
                'admin_ip_whitelist' => '127.0.0.0/8',
                'current_password' => 'StrongPass#12345',
            ])
            ->assertRedirect();

        Setting::flushCache();
        $this->assertSame('0', (string) Setting::get('require_biometric'));
        $this->assertSame('127.0.0.0/8', (string) Setting::get('admin_ip_whitelist'));

        // API version mutation enforces admin.ip whitelist.
        $token = $super->createToken('admin-api', ['admin-2fa-verified'])->plainTextToken;
        $this->withToken($token)
            ->withServerVariables(['REMOTE_ADDR' => '198.51.100.44'])
            ->postJson('/api/version/update', ['version' => '9.9.9'])
            ->assertStatus(403);
    }

    public function test_admin_2fa_blocks_get_lockout_bypass_and_binds_verification_to_user_and_ttl(): void
    {
        Mail::fake();
        $adminA = $this->createUser('admin', ['admin_sub_role' => 'super_admin']);
        $adminB = $this->createUser('admin', ['admin_sub_role' => 'super_admin']);

        // Exceed failed verify attempts to trigger lockout.
        for ($i = 0; $i < Otp::MAX_VERIFY_ATTEMPTS; $i++) {
            Otp::recordFailedVerify($adminA->id, 'admin_login');
        }
        $this->assertTrue(Otp::hasExceededVerifyAttempts($adminA->id, 'admin_login'));

        // Visiting GET /admin/2fa while locked out must NOT clear failed attempts or generate a fresh OTP.
        $this->actingAs($adminA)
            ->withSession(['admin_2fa_verified' => false])
            ->get(route('admin.2fa.form'))
            ->assertOk();

        $this->assertTrue(Otp::hasExceededVerifyAttempts($adminA->id, 'admin_login'));
        $this->assertSame(0, Otp::where('user_id', $adminA->id)->where('purpose', 'admin_login')->count());

        // Session bound to adminA must NOT authorize adminB; expired verified_at must be rejected.
        $reqWrongUser = \Illuminate\Http\Request::create('/admin/dashboard');
        $session = app('session.store');
        $session->put([
            'admin_2fa_verified' => true,
            'admin_2fa_user_id' => $adminA->id,
            'admin_2fa_verified_at' => now()->timestamp,
        ]);
        $reqWrongUser->setLaravelSession($session);
        $this->assertTrue(AdminTwoFactor::isVerifiedFor($reqWrongUser, $adminA));
        $this->assertFalse(AdminTwoFactor::isVerifiedFor($reqWrongUser, $adminB));

        $session->put('admin_2fa_verified_at', now()->subHours(9)->timestamp);
        $this->assertFalse(AdminTwoFactor::isVerifiedFor($reqWrongUser, $adminA));
    }

    public function test_teacher_csv_import_blocks_privilege_escalation_and_role_downgrade(): void
    {
        $super = $this->createUser('admin', ['admin_sub_role' => 'super_admin', 'email' => 'boss.admin@gmail.com']);
        $student = $this->createUser('student', ['email' => 'student.victim@gmail.com']);

        $csv = implode("\n", [
            'Name,Email,Employee ID,Department,Password',
            'Downgrade Attempt,boss.admin@gmail.com,FAC-9001,CCS,StrongPass#1234',
            'Promote Attempt,student.victim@gmail.com,FAC-9002,CCS,StrongPass#1234',
            'Valid Teacher,new.teacher.csv@gmail.com,FAC-9003,CCS,StrongPass#1234',
        ]);

        $file = UploadedFile::fake()->createWithContent('teachers.csv', $csv);

        $this->actingAs($super)
            ->post(route('admin.teachers.import'), ['csv_file' => $file])
            ->assertRedirect();

        $this->assertSame('admin', $super->fresh()->role);
        $this->assertSame('super_admin', $super->fresh()->admin_sub_role);
        $this->assertSame('student', $student->fresh()->role);
        $this->assertDatabaseHas('users', [
            'email' => 'new.teacher.csv@gmail.com',
            'role' => 'teacher',
            'employee_id' => 'FAC-9003',
        ]);
    }

    public function test_admin_lock_device_records_admin_role_and_reset_device_preserves_admin_session(): void
    {
        $super = $this->createUser('admin', ['admin_sub_role' => 'super_admin']);
        $student = $this->createUser('student');

        $binding = DeviceBinding::forceCreate([
            'user_id' => $student->id,
            'device_hash' => hash('sha256', 'student-device-token'),
            'device_name' => 'Student Pixel',
            'ip_address' => '127.0.0.1',
            'is_locked' => false,
        ]);

        $this->actingAs($super)
            ->post(route('admin.student.lock_device', $student), ['reason' => 'Suspected proxy scan'])
            ->assertRedirect();

        $binding->refresh();
        $this->assertTrue($binding->isLocked());
        $this->assertSame('admin', $binding->locked_by_role);
        $this->assertTrue($binding->isAdminLocked());

        // Resetting a student's device binding must NOT wipe the admin's own device_binding_token session key.
        $this->actingAs($super)
            ->withSession(['device_binding_token' => 'admin-own-token'])
            ->post(route('admin.student.reset_device', $student))
            ->assertRedirect()
            ->assertSessionHas('device_binding_token', 'admin-own-token');

        $this->assertDatabaseMissing('device_bindings', ['id' => $binding->id]);
    }

    public function test_admin_lifecycle_blocks_non_admin_idor_and_protects_own_account(): void
    {
        $super = $this->createUser('admin', ['admin_sub_role' => 'super_admin']);
        $student = $this->createUser('student');
        $otherSuper = $this->createUser('admin', ['admin_sub_role' => 'super_admin']);

        // Deactivate admin must return 404 when targeting a non-admin user (IDOR fix).
        $this->actingAs($super)
            ->patch(route('admin.admin.deactivate', $student), ['current_password' => 'StrongPass#12345'])
            ->assertStatus(404);
        $this->assertTrue((bool) $student->fresh()->is_active);

        // Revoking otherSuper's tokens on role demotion works while another administrator exists.
        $otherSuper->createToken('mobile-session');
        $this->actingAs($super)
            ->put(route('admin.roles.update', $otherSuper), [
                'role' => 'admin',
                'admin_sub_role' => 'auditor',
                'current_password' => 'StrongPass#12345',
            ])
            ->assertRedirect();
        $this->assertSame('auditor', $otherSuper->fresh()->admin_sub_role);
        $this->assertSame(0, $otherSuper->tokens()->count());

        // An administrator cannot demote self (403) and cannot delete or deactivate self.
        $this->actingAs($super)
            ->put(route('admin.roles.update', $super), [
                'role' => 'admin',
                'admin_sub_role' => 'auditor',
                'current_password' => 'StrongPass#12345',
            ])
            ->assertStatus(403);
        $this->assertSame('super_admin', $super->fresh()->admin_sub_role);

        $this->actingAs($super)
            ->patch(route('admin.admin.deactivate', $super), ['current_password' => 'StrongPass#12345'])
            ->assertStatus(400);
        $this->assertTrue((bool) $super->fresh()->is_active);
    }

    public function test_gps_controller_blocks_auditors_rejects_null_island_and_preserves_radius_on_quick_update(): void
    {
        $super = $this->createUser('admin', ['admin_sub_role' => 'super_admin']);
        $auditor = $this->createUser('admin', ['admin_sub_role' => 'auditor']);

        $this->actingAs($auditor)
            ->get(route('admin.gps'))
            ->assertStatus(403);

        $this->flushSession();

        // Reject (0, 0) Null Island coordinates.
        $this->actingAs($super)
            ->post(route('admin.gps.update'), [
                'latitude' => 0,
                'longitude' => 0,
                'radius' => 150,
            ])
            ->assertSessionHasErrors('latitude');

        // Configure radius = 250, then quickUpdate must preserve radius = 250.
        $this->actingAs($super)
            ->post(route('admin.gps.update'), [
                'latitude' => 14.5995,
                'longitude' => 120.9842,
                'radius' => 250,
            ])
            ->assertRedirect();

        $this->actingAs($super)
            ->postJson(route('admin.gps.quick'), [
                'latitude' => 14.6010,
                'longitude' => 120.9850,
            ])
            ->assertOk();

        Setting::flushCache();
        $this->assertSame('250', (string) Setting::get('gps_radius'));
    }

    public function test_backup_service_blocks_psql_rce_path_traversal_and_splits_sqlite_statements_safely(): void
    {
        $service = app(PostgresBackupService::class);
        $assertSafe = new ReflectionMethod(PostgresBackupService::class, 'assertSafeSqlFile');
        $assertSafe->setAccessible(true);

        $tmpDir = storage_path('app/backups');
        if (!is_dir($tmpDir)) {
            mkdir($tmpDir, 0700, true);
        }

        $maliciousFiles = [
            'rce_bang.sql' => "SELECT 1;\n\\! id\n",
            'rce_copy.sql' => "COPY users FROM PROGRAM 'whoami';\n",
            'rce_attach.sql' => "ATTACH DATABASE '/tmp/pwn.db' AS pwn;\n",
            'rce_outfile.sql' => "SELECT 'x' INTO OUTFILE '/tmp/x';\n",
        ];

        try {
            foreach ($maliciousFiles as $name => $content) {
                $path = $tmpDir . DIRECTORY_SEPARATOR . $name;
                file_put_contents($path, $content);
                try {
                    $assertSafe->invoke($service, $path);
                    $this->fail("Expected dangerous SQL file {$name} to be rejected.");
                } catch (\RuntimeException $e) {
                    $this->assertNotEmpty($e->getMessage());
                } finally {
                    @unlink($path);
                }
            }

            // Verify quote-aware SQLite restore preserves semicolons and COMMIT inside string literals.
            $controller = app(BackupController::class);
            $execMethod = new ReflectionMethod(BackupController::class, 'executeSqlFile');
            $execMethod->setAccessible(true);

            $safeSqlPath = $tmpDir . DIRECTORY_SEPARATOR . 'quote_test_restore.sql';
            $sql = "BEGIN TRANSACTION;\nINSERT INTO settings (\"key\", \"value\", \"created_at\", \"updated_at\") VALUES ('backup_quote_test', 'line1; COMMIT;\nline2', '2026-01-01 00:00:00', '2026-01-01 00:00:00');\n/* comment; */\nCOMMIT;\n";
            file_put_contents($safeSqlPath, $sql);
            try {
                $execMethod->invoke($controller, $safeSqlPath);
            } finally {
                @unlink($safeSqlPath);
            }
            $this->assertSame("line1; COMMIT;\nline2", DB::table('settings')->where('key', 'backup_quote_test')->value('value'));
        } finally {
            // Ensure no stray files remain.
        }

        // BackupController must reject tampered BackupLog paths (path traversal).
        $super = $this->createUser('admin', ['admin_sub_role' => 'super_admin']);
        $tampered = BackupLog::create([
            'filename' => '../../.env',
            'path' => base_path('.env'),
            'size' => 100,
        ]);

        $this->actingAs($super)
            ->post(route('admin.backups.download', $tampered), ['current_password' => 'StrongPass#12345'])
            ->assertRedirect()
            ->assertSessionHas('error', 'Invalid backup filename.');
    }

    public function test_version_service_blocks_script_injection_clear_caches_preserves_lockouts_and_api_version_hides_internals(): void
    {
        $service = app(VersionService::class);

        try {
            $service->assertValidVersion("1.0.0'; alert(1); //");
            $this->fail('Expected invalid version string to be rejected.');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('semantic version', $e->getMessage());
        }

        // Public /api/version must NOT leak internal environment/commit/database_version.
        $publicRes = $this->getJson('/api/version')->assertOk()->json();
        $this->assertArrayHasKey('version', $publicRes);
        $this->assertArrayNotHasKey('environment', $publicRes);
        $this->assertArrayNotHasKey('commit', $publicRes);
        $this->assertArrayNotHasKey('database_version', $publicRes);

        // clearCaches() must preserve OTP lockout keys in Cache.
        $super = $this->createUser('admin', ['admin_sub_role' => 'super_admin']);
        Cache::put('otp_verify_fails:999:admin_login', 5, 600);
        $this->actingAs($super)
            ->postJson(route('admin.system-update.cache-clear'))
            ->assertOk()
            ->assertJson(['success' => true]);
        $this->assertSame(5, Cache::get('otp_verify_fails:999:admin_login'));

        // toggleMaintenance must generate a random 48-char hex secret, never 'admin-access-portal'.
        try {
            $maintRes = $this->actingAs($super)
                ->postJson(route('admin.system-update.maintenance-toggle'))
                ->assertOk()
                ->json();
            $this->assertTrue((bool) ($maintRes['is_down'] ?? false));
            $this->assertNotSame('admin-access-portal', $maintRes['secret'] ?? '');
            $this->assertMatchesRegularExpression('/^[a-f0-9]{48}$/', (string) ($maintRes['secret'] ?? ''));
        } finally {
            Artisan::call('up');
        }
    }

    public function test_policy_sanitizer_blocks_nested_tag_bypass_and_reset_rejects_invalid_type(): void
    {
        $policyService = app(PolicyService::class);

        $xssPayload = '<article><script>alert(1)</script><div onmouseover="evil()"><a href="//evil.example/phish">Click</a><p>Safe text</p></div></article>';
        $clean = $policyService->sanitizePolicyHtml($xssPayload);

        $this->assertStringNotContainsString('<script', strtolower($clean));
        $this->assertStringNotContainsString('alert(1)', $clean);
        $this->assertStringNotContainsString('onmouseover', strtolower($clean));
        $this->assertStringNotContainsString('//evil.example', $clean);
        $this->assertStringContainsString('Safe text', $clean);

        $super = $this->createUser('admin', ['admin_sub_role' => 'super_admin']);
        $this->actingAs($super)
            ->post(route('admin.policies.reset'), ['type' => 'all'])
            ->assertSessionHasErrors('type');
    }

    public function test_search_controller_excludes_soft_deleted_records_hides_admins_and_handles_array_query(): void
    {
        $super = $this->createUser('admin', ['admin_sub_role' => 'super_admin', 'name' => 'Secret Boss Target']);
        $auditor = $this->createUser('admin', ['admin_sub_role' => 'auditor']);
        $activeStudent = $this->createUser('student', ['name' => 'Visible Student Target']);
        $deletedStudent = $this->createUser('student', ['name' => 'Ghost Student Target']);
        $deletedStudent->delete();

        // Array ?q[]= must not cause a 500 error.
        $this->actingAs($super)
            ->getJson(route('admin.search', ['q' => ['bad']]))
            ->assertOk()
            ->assertJson(['users' => [], 'subjects' => [], 'announcements' => []]);

        // Soft-deleted student must NOT appear in search results.
        $superRes = $this->actingAs($super)
            ->getJson(route('admin.search', ['q' => 'Target']))
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private');
        $names = collect($superRes->json('users'))->pluck('name')->all();
        $this->assertContains('Visible Student Target', $names);
        $this->assertNotContains('Ghost Student Target', $names);
        $this->assertContains('Secret Boss Target', $names);

        // Auditors must NOT see admin accounts in omni-search.
        $this->flushSession();
        $auditorRes = $this->actingAs($auditor)
            ->getJson(route('admin.search', ['q' => 'Target']))
            ->assertOk();
        $auditorNames = collect($auditorRes->json('users'))->pluck('name')->all();
        $this->assertContains('Visible Student Target', $auditorNames);
        $this->assertNotContains('Secret Boss Target', $auditorNames);
    }

    public function test_activity_log_redacts_sensitive_properties_and_sanitizes_csv_formulas(): void
    {
        $super = $this->createUser('admin', ['admin_sub_role' => 'super_admin']);

        activity('security')
            ->causedBy($super)
            ->withProperties([
                'attributes' => [
                    'name' => '=HYPERLINK("http://evil.test","click")',
                    'password' => 'SuperSecretHash123',
                    'remember_token' => 'tok_secret_999',
                    'two_factor_secret' => 'TOTPSECRET',
                ],
            ])
            ->log('=CMD|calc');

        // UI redacts sensitive keys and handles malformed ?date= gracefully.
        $html = $this->actingAs($super)
            ->get(route('admin.activity.log', ['date' => 'not-a-date']))
            ->assertOk()
            ->getContent();
        $this->assertStringNotContainsString('SuperSecretHash123', $html);
        $this->assertStringNotContainsString('tok_secret_999', $html);
        $this->assertStringNotContainsString('TOTPSECRET', $html);

        // SanitizesExport handles leading \t, \r, \n, |, =, +, -, @.
        $helper = new class {
            use SanitizesExport;

            public function clean(mixed $v): string
            {
                return $this->sanitizeField($v);
            }
        };
        $this->assertSame("'\t=1+1", $helper->clean("\t=1+1"));
        $this->assertSame("'|cmd", $helper->clean('|cmd'));
        $this->assertSame("'=SUM(A1)", $helper->clean('=SUM(A1)'));
        $this->assertSame("'\n=evil", $helper->clean("\n=evil"));
    }

    public function test_admin_corrections_and_excuses_bulk_and_single_enforce_pending_status_and_clear_stale_fields(): void
    {
        $super = $this->createUser('admin', ['admin_sub_role' => 'super_admin']);
        $student = $this->createUser('student');
        $teacher = $this->createUser('teacher');
        $subject = Subject::create([
            'code' => 'CS-CORR',
            'name' => 'Correction Test',
            'year_level' => 1,
            'semester' => 1,
            'instructor_id' => $teacher->id,
            'instructor' => $teacher->name,
        ]);

        $att = Attendance::create([
            'user_id' => $student->id,
            'subject_id' => $subject->id,
            'subject_code' => $subject->code,
            'date' => now()->toDateString(),
            'status' => 'Absent',
            'excused' => true,
            'excuse_note' => 'Old excuse',
        ]);

        $correction = AttendanceCorrection::create([
            'attendance_id' => $att->id,
            'student_id' => $student->id,
            'reason' => 'Scanner missed tap',
            'status' => 'pending',
        ]);

        // Bulk approve accepts ids[] and clears stale excused flag when status becomes Present.
        $this->actingAs($super)
            ->post(route('admin.corrections.bulk.approve'), ['ids' => [$correction->id]])
            ->assertRedirect();

        $this->assertSame('approved', $correction->fresh()->status);
        $this->assertSame('Present', $att->fresh()->status);
        $this->assertFalse((bool) $att->fresh()->excused);

        // Re-rejecting an already approved correction must be blocked.
        $this->actingAs($super)
            ->post(route('admin.corrections.reject', $correction))
            ->assertRedirect()
            ->assertSessionHas('error');
        $this->assertSame('approved', $correction->fresh()->status);

        // Excuse single approve & double-review protection.
        $att2 = Attendance::create([
            'user_id' => $student->id,
            'subject_id' => $subject->id,
            'subject_code' => $subject->code,
            'date' => now()->subDay()->toDateString(),
            'status' => 'Absent',
            'excused' => false,
        ]);
        $excuse = ExcuseSubmission::create([
            'attendance_id' => $att2->id,
            'user_id' => $student->id,
            'reason' => 'Medical certificate',
            'description' => 'Doctor advised rest for 1 day.',
            'status' => 'pending',
        ]);

        $this->actingAs($super)
            ->post(route('admin.excuse.approve', $excuse))
            ->assertRedirect();
        $this->assertSame('approved', $excuse->fresh()->status);
        $this->assertTrue((bool) $att2->fresh()->excused);

        $this->actingAs($super)
            ->post(route('admin.excuse.reject', $excuse))
            ->assertRedirect()
            ->assertSessionHas('error');
        $this->assertSame('approved', $excuse->fresh()->status);
    }

    public function test_auditors_cannot_change_notifications_and_reset_password_blocks_self_and_auditors(): void
    {
        $super = $this->createUser('admin', ['admin_sub_role' => 'super_admin']);
        $auditor = $this->createUser('admin', ['admin_sub_role' => 'auditor']);
        $student = $this->createUser('student');

        $superNotif = Notification::create([
            'user_id' => $super->id,
            'type' => 'system',
            'message' => 'Confidential admin alert',
            'is_read' => false,
        ]);

        // An auditor must NOT mutate or delete another user's notification.
        $this->actingAs($auditor)
            ->postJson(route('admin.notifications.markRead', $superNotif))
            ->assertStatus(403);
        $this->actingAs($auditor)
            ->deleteJson(route('admin.notifications.delete', $superNotif))
            ->assertStatus(403);
        $this->assertFalse((bool) $superNotif->fresh()->is_read);

        // resetPassword blocks self-reset AND blocks auditors from resetting an administrator.
        $this->flushSession();
        $this->actingAs($super)
            ->post(route('admin.user.reset_password', $super), ['current_password' => 'StrongPass#12345'])
            ->assertStatus(403);
        $this->flushSession();
        $this->actingAs($auditor)
            ->postJson(route('admin.user.reset_password', $super), ['current_password' => 'StrongPass#12345'])
            ->assertStatus(403);

        // An administrator resetting a student revokes student's Sanctum tokens.
        $this->flushSession();
        $student->createToken('student-mobile');
        $this->actingAs($super)
            ->post(route('admin.user.reset_password', $student), [
                'password' => 'ResetStrong#9876',
                'password_confirmation' => 'ResetStrong#9876',
            ])
            ->assertRedirect();
        $this->assertSame(0, $student->tokens()->count());
        $this->assertTrue((bool) $student->fresh()->must_change_password);
    }

    public function test_admin_reports_pdf_and_dashboard_stats_and_schedule_day_parser_behave_accurately(): void
    {
        $super = $this->createUser('admin', ['admin_sub_role' => 'super_admin']);
        $student = $this->createUser('student', ['course' => 'BSCS', 'year_level' => '2', 'section' => 'A']);

        Attendance::create([
            'user_id' => $student->id,
            'subject_code' => 'CS201',
            'date' => now('Asia/Manila')->toDateString(),
            'status' => 'Present',
            'excused' => false,
        ]);

        // dashboardStats rejects >366-day custom range (DoS guard).
        $this->actingAs($super)
            ->getJson(route('admin.dashboard.stats', [
                'range' => 'custom',
                'start_date' => '2020-01-01',
                'end_date' => '2026-01-01',
            ]))
            ->assertStatus(422);

        $this->actingAs($super)
            ->getJson(route('admin.dashboard.stats', ['range' => 'last_7_days']))
            ->assertOk()
            ->assertJsonPath('present', 1)
            ->assertJsonPath('rate', 100)
            ->assertJsonPath('period.end_date', now('Asia/Manila')->toDateString())
            ->assertJsonPath('chart.recorded.6', 1)
            ->assertJsonPath('chart.dates.6', now('Asia/Manila')->toDateString());

        // exportReportsPdf renders class_summary and subject_summary cleanly with no-store.
        $this->actingAs($super)
            ->get(route('admin.reports.pdf', ['type' => 'class_summary']))
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private');

        $this->actingAs($super)
            ->get(route('admin.reports.pdf', ['type' => 'subject_summary']))
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private');

        // 'SUN' must map to ['Sunday'] only (not Saturday).
        $this->assertSame(['Sunday'], \App\Support\ScheduleDays::parse('SUN'));
        $this->assertSame(['Monday', 'Wednesday', 'Friday'], \App\Support\ScheduleDays::parse('MWF'));
    }

    public function test_calendar_entity_type_prevents_holiday_event_pk_collision_and_validates_time_range(): void
    {
        $super = $this->createUser('admin', ['admin_sub_role' => 'super_admin']);

        $event = Event::create([
            'name' => 'Faculty Assembly',
            'type' => 'meeting',
            'date' => '2026-08-15',
            'start_time' => '09:00:00',
            'end_time' => '11:00:00',
            'status' => 'scheduled',
            'created_by' => $super->id,
        ]);
        $holiday = Holiday::create([
            'name' => 'Founding Day',
            'type' => 'school',
            'date' => '2026-08-20',
            'is_active' => true,
            'created_by' => $super->id,
        ]);
        // Both tables start at id=1 in a fresh DB!
        $this->assertSame($event->id, $holiday->id);

        // Updating event with end_time <= existing start_time must fail with 422.
        $this->actingAs($super)
            ->putJson(route('admin.calendar.update', $event->id), [
                'entity_type' => 'event',
                'end_time' => '08:30',
            ])
            ->assertStatus(422);

        // Deleting holiday with entity_type=holiday must delete ONLY the holiday and NOT cancel the colliding Event!
        $this->actingAs($super)
            ->deleteJson(route('admin.calendar.destroy', $holiday->id), [
                'entity_type' => 'holiday',
            ])
            ->assertOk();

        $this->assertDatabaseMissing('holidays', ['id' => $holiday->id]);
        $this->assertSame('scheduled', $event->fresh()->status);
    }

    public function test_department_course_and_section_block_orphaning_deletions_and_normalize_codes(): void
    {
        $super = $this->createUser('admin', ['admin_sub_role' => 'super_admin']);

        $this->actingAs($super)
            ->post(route('admin.departments.store'), ['name' => '  Computing  ', 'code' => '  ccs  '])
            ->assertRedirect();
        $dept = Department::where('code', 'CCS')->firstOrFail();

        // Duplicate code with different case/spacing caught at validation time.
        $this->actingAs($super)
            ->post(route('admin.departments.store'), ['name' => 'Other Dept', 'code' => 'ccs'])
            ->assertSessionHasErrors('code');

        $course = Course::create(['department_id' => $dept->id, 'code' => 'BSCS', 'name' => 'Computer Science']);
        $section = Section::create(['course_id' => $course->id, 'year_level' => 1, 'name' => 'A']);

        // Cannot delete department with courses.
        $this->actingAs($super)
            ->delete(route('admin.departments.destroy', $dept))
            ->assertRedirect()
            ->assertSessionHas('error');
        $this->assertNull($dept->fresh()->deleted_at);

        // Cannot delete course with sections.
        $this->actingAs($super)
            ->delete(route('admin.courses.destroy', $course))
            ->assertRedirect()
            ->assertSessionHas('error');
        $this->assertNull($course->fresh()->deleted_at);

        // Cannot delete section that has active students.
        $this->createUser('student', ['course' => 'BSCS', 'year_level' => '1', 'section' => 'A']);
        $this->actingAs($super)
            ->delete(route('admin.sections.destroy', $section))
            ->assertRedirect()
            ->assertSessionHas('error');
        $this->assertNull($section->fresh()->deleted_at);
    }

    public function test_enrollment_blocks_non_student_and_revokes_assistant_and_schedule_rejects_seconds_and_allows_adjacent_slots(): void
    {
        $super = $this->createUser('admin', ['admin_sub_role' => 'super_admin']);
        $teacher = $this->createUser('teacher');
        $student = $this->createUser('student', ['course' => 'BSCS', 'year_level' => '3', 'section' => 'B']);

        $dept = Department::create(['name' => 'CCS', 'code' => 'CCS']);
        $course = Course::create(['department_id' => $dept->id, 'code' => 'BSCS', 'name' => 'CS']);
        $section = Section::create(['course_id' => $course->id, 'year_level' => 1, 'name' => 'A']);

        $subject = Subject::create([
            'code' => 'CS101',
            'name' => 'Intro to CS',
            'course' => 'BSCS',
            'year_level' => 1,
            'semester' => 1,
            'section' => 'A',
            'instructor_id' => $teacher->id,
            'instructor' => $teacher->name,
        ]);

        // Enroll student (different profile cohort) & appoint as student assistant.
        $this->actingAs($super)
            ->post(route('admin.enrollments.store', $subject), ['student_id' => $student->id])
            ->assertRedirect();

        $assignment = ClassStudentAssistant::create([
            'subject_id' => $subject->id,
            'student_id' => $student->id,
            'assigned_by_teacher_id' => $teacher->id,
            'assigned_by_admin_id' => $super->id,
            'active_slot' => 1,
            'starts_at' => now()->subMinute(),
            'expires_at' => now()->addDays(7),
            'can_submit_attendance' => true,
        ]);

        // Non-student target on enrollment destroy must return 404.
        $this->actingAs($super)
            ->delete(route('admin.enrollments.destroy', [$subject, $teacher]))
            ->assertStatus(404);

        // Unenrolling the student revokes their active Student Assistant slot.
        $this->actingAs($super)
            ->delete(route('admin.enrollments.destroy', [$subject, $student]))
            ->assertRedirect();
        $this->assertNull($assignment->fresh()->active_slot);
        $this->assertNotNull($assignment->fresh()->revoked_at);

        // ClassSchedule rejects seconds in end_time (09:00:30 would truncate to 09:00 zero-duration).
        $this->actingAs($super)
            ->post(route('admin.class-schedules.store'), [
                'subject_id' => $subject->id,
                'teacher_id' => $teacher->id,
                'section_id' => $section->id,
                'day_of_week' => 'Monday',
                'start_time' => '09:00',
                'end_time' => '09:00:30',
                'room' => 'Room 101',
            ])
            ->assertSessionHasErrors('end_time');

        // Create 10:00-11:00 first, then adjacent 09:00-10:00 MUST succeed (SQLite '10:00' < '10:00:00' bug fix).
        $this->actingAs($super)
            ->post(route('admin.class-schedules.store'), [
                'subject_id' => $subject->id,
                'teacher_id' => $teacher->id,
                'section_id' => $section->id,
                'day_of_week' => 'Monday',
                'start_time' => '10:00',
                'end_time' => '11:00',
                'room' => 'Room 101',
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->actingAs($super)
            ->post(route('admin.class-schedules.store'), [
                'subject_id' => $subject->id,
                'teacher_id' => $teacher->id,
                'section_id' => $section->id,
                'day_of_week' => 'Monday',
                'start_time' => '09:00',
                'end_time' => '10:00',
                'room' => 'Room 101',
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();
    }

    public function test_parent_announcement_academic_year_and_qr_management_enforce_integrity_and_bounds(): void
    {
        $super = $this->createUser('admin', ['admin_sub_role' => 'super_admin']);
        $student = $this->createUser('student');
        $inactiveStudent = $this->createUser('student', ['is_active' => false]);

        // Parent email update syncs guardian_email; parent destroy clears guardian_email & revokes tokens.
        $parent = $this->createUser('parent', ['email' => 'parent.old@gmail.com']);
        DB::table('parent_student')->insert([
            'parent_id' => $parent->id,
            'student_id' => $student->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $student->update(['guardian_email' => 'parent.old@gmail.com']);

        $this->actingAs($super)
            ->put(route('admin.parents.update', $parent), [
                'name' => 'Updated Parent',
                'email' => 'PARENT.NEW@gmail.com',
            ])
            ->assertRedirect();
        $this->assertSame('parent.new@gmail.com', $student->fresh()->guardian_email);

        $parent->createToken('parent-mobile');
        $this->actingAs($super)
            ->delete(route('admin.parents.destroy', $parent))
            ->assertRedirect();
        $this->assertNull($student->fresh()->guardian_email);
        $this->assertSame(0, $parent->tokens()->count());

        // Announcement audience=all filters 'All' only, and editing scoped announcement preserves scope or clears target_id.
        Announcement::create([
            'title' => 'Campus Notice Alpha',
            'content' => 'Everyone read this',
            'target_audience' => 'All',
            'author_id' => $super->id,
        ]);
        Announcement::create([
            'title' => 'Student Only Beta',
            'content' => 'Students read this',
            'target_audience' => 'Student',
            'author_id' => $super->id,
        ]);
        $scoped = Announcement::create([
            'title' => 'Class Notice Gamma',
            'content' => 'Scoped to subject 99',
            'target_audience' => 'Subject',
            'target_id' => 99,
            'author_id' => $super->id,
        ]);

        $indexHtml = $this->actingAs($super)
            ->get(route('admin.announcements.index', ['audience' => 'all']))
            ->assertOk()
            ->getContent();
        $this->assertStringContainsString('Campus Notice Alpha', $indexHtml);
        $this->assertStringNotContainsString('Student Only Beta', $indexHtml);

        $this->actingAs($super)
            ->put(route('admin.announcements.update', $scoped), [
                'title' => 'Class Notice Gamma Updated',
                'content' => 'Still scoped',
                'target_role' => 'keep_scoped',
            ])
            ->assertRedirect();
        $this->assertSame('Subject', $scoped->fresh()->target_audience);
        $this->assertSame(99, (int) $scoped->fresh()->target_id);

        $this->actingAs($super)
            ->put(route('admin.announcements.update', $scoped), [
                'title' => 'Now Campus Wide',
                'content' => 'Promoted',
                'target_role' => 'all',
            ])
            ->assertRedirect();
        $this->assertSame('All', $scoped->fresh()->target_audience);
        $this->assertNull($scoped->fresh()->target_id);

        // AcademicYearController prevents unchecking the only active term and rejects invalid semester safely.
        $ay = AcademicYear::create([
            'name' => '2026-2027',
            'semester' => 1,
            'start_date' => '2026-08-01',
            'end_date' => '2026-12-20',
            'is_current' => true,
        ]);
        $this->actingAs($super)
            ->post(route('admin.academic-years.store'), [
                'name' => '2026-2027',
                'semester' => 'not-an-int',
                'start_date' => '2026-08-01',
                'end_date' => '2026-12-20',
            ])
            ->assertSessionHasErrors('semester');

        $this->actingAs($super)
            ->put(route('admin.academic-years.update', $ay), [
                'name' => '2026-2027',
                'semester' => 1,
                'start_date' => '2026-08-01',
                'end_date' => '2026-12-20',
                'is_current' => false,
            ])
            ->assertSessionHasErrors('is_current');

        // QrManagementController rejects >30 student IDs and inactive students.
        $this->actingAs($super)
            ->post(route('admin.qr.bulk-print'), [
                'student_ids' => range(1, 31),
            ])
            ->assertSessionHasErrors('student_ids');

        $this->actingAs($super)
            ->post(route('admin.qr.bulk-print'), [
                'student_ids' => [$inactiveStudent->id],
            ])
            ->assertSessionHasErrors('student_ids.0');
    }
}
