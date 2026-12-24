<?php

namespace Tests\Feature;

use App\Http\Middleware\CheckAccountStatus;
use App\Models\Attendance;
use App\Models\AttendanceQrToken;
use App\Models\AttendanceSession;
use App\Models\ClassSchedule;
use App\Models\ClassStudentAssistant;
use App\Models\Course;
use App\Models\Department;
use App\Models\DeviceBinding;
use App\Models\Notification;
use App\Models\Otp;
use App\Models\Section;
use App\Models\Setting;
use App\Models\Subject;
use App\Models\User;
use App\Models\Warning;
use App\Services\DatabaseBackupService;
use App\Services\DeviceBindingService;
use App\Services\ParentService;
use App\Services\StudentScheduleService;
use App\Services\SubjectRosterService;
use App\Support\ParentNavigation;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class FullBackendAuditRegressionTest extends TestCase
{
    use RefreshDatabase;

    private function makeUser(string $role, array $overrides = []): User
    {
        static $seq = 1;
        $n = $seq++;

        return User::forceCreate(array_merge([
            'name' => ucfirst($role) . " AuditReg {$n}",
            'student_number' => $role === 'student' ? sprintf('2026%03d', $n) : null,
            'employee_id' => in_array($role, ['teacher', 'admin'], true) ? strtoupper($role[0]) . "-REG-{$n}" : null,
            'course' => $role === 'student' ? 'BSCS' : 'FACULTY',
            'year_level' => '2',
            'semester' => '1',
            'section' => $role === 'student' ? 'A' : null,
            'email' => "{$role}.reg.{$n}@gmail.com",
            'password' => Hash::make('StrongPass#12345'),
            'role' => $role,
            'admin_sub_role' => $role === 'admin' ? 'super_admin' : null,
            'is_active' => true,
            'must_change_password' => false,
            'student_registration_pending' => false,
        ], $overrides));
    }

    private function makeSubject(User $teacher, array $overrides = []): Subject
    {
        static $seq = 1;
        $n = $seq++;

        return Subject::create(array_merge([
            'code' => "REG{$n}01",
            'name' => "Regression Subject {$n}",
            'year_level' => 2,
            'semester' => 1,
            'course' => 'BSCS',
            'section' => 'A',
            'units' => 3,
            'instructor' => $teacher->name,
            'instructor_id' => $teacher->id,
        ], $overrides));
    }

    public function test_sql_backup_validator_blocks_dollar_quotes_mysql_escapes_brackets_and_quoted_functions(): void
    {
        $service = app(DatabaseBackupService::class);
        $dir = $service->ensureBackupDirectory();

        $malicious = [
            ['pg_dollar_tag.sql', "SELECT \$tag\$'; SELECT 1\$tag\$;\n\\! whoami\n", 'pgsql'],
            ['pg_dollar_empty.sql', "SELECT \$\$hello\$\$;\n", 'pgsql'],
            ['pg_dollar_empty_null_driver.sql', "SELECT \$\$hello\$\$;\n", null],
            ['pg_dollar_utf8.sql', "SELECT \$é\$payload\$é\$;\n", 'pgsql'],
            ['pg_copy_trailing_cmd.sql', "COPY public.users (id) FROM stdin; \\! id\n\\.\n", 'pgsql'],
            ['pg_scs_off.sql', "SET standard_conforming_strings = off;\n", 'pgsql'],
            ['pg_set_config_evil.sql', "SELECT pg_catalog.set_config('standard_conforming_strings', 'off', false);\n", 'pgsql'],
            ['pg_set_config_padded_truncation.sql', "SELECT pg_catalog.set_config('search_path', '', false)" . str_repeat(' ', 220) . ", pg_catalog.set_config('standard_conforming_strings', 'off', false);\n", 'pgsql'],
            ['pg_unicode_ident_set_config.sql', "SELECT pg_catalog.U&\"\\0073et_config\"('standard_conforming_strings', 'off', false);\n", 'pgsql'],
            ['pg_unicode_ident_read_file.sql', "SELECT pg_catalog.U&\"\\0070g_read_file\"('/etc/passwd');\n", 'pgsql'],
            ['pg_unicode_string.sql', "SELECT U&'\\0027';\n", 'pgsql'],
            ['pg_backtick_meta_desync.sql', "SELECT `;\n\\! id\n`;\n", 'pgsql'],
            ['pg_escape_multiline_continue.sql', "SELECT E'a'\n'\\'';\n\\! id\n--'\n", 'pgsql'],
            ['pg_cr_comment_meta.sql', "-- header\r\\! echo test\n", 'pgsql'],
            ['pg_cr_comment_copy.sql', "-- header\rCOPY (SELECT 1) TO PROGRAM 'echo test';\n", 'pgsql'],
            ['pg_escape_block_comment_break.sql', "SELECT E'a' /*\n*/ '\\'\n\\! echo test\n--'\n", 'pgsql'],
            ['pg_utf8_ident_before_e.sql', "SELECT \xC3\xA0E'\\'\n\\! echo test\n--'\n", 'pgsql'],
            ['pg_digit_before_e.sql', "SELECT 1E'\\''\n\\! echo test\n--'\n", 'pgsql'],
            ['pg_client_encoding_sjis.sql', "SET client_encoding = 'SJIS';\n", 'pgsql'],
            ['pg_load_so.sql', "LOAD '/tmp/evil.so';\n", 'pgsql'],
            ['pg_procedural_lang.sql', "CREATE TRUSTED PROCEDURAL LANGUAGE evil HANDLER evil_h;\n", 'pgsql'],
            ['mysql_future_cond_quote_desync.sql', "SELECT /*!99999 ' */ INTO OUTFILE '/tmp/pwn' /*!99999 ' */;\n", 'mysql'],
            ['mysql_mid_cond_outfile.sql', "SELECT 'x' INTO /*!99999 x */ OUTFILE '/tmp/out.txt';\n", 'mysql'],
            ['mysql_prefix_cond_prepare.sql', "/*!99999 x */ PREPARE s FROM @q;\n", 'mysql'],
            ['mysql_mid_sandbox_outfile.sql', "SELECT 'x' INTO/*!999999\\- enable the sandbox mode */OUTFILE '/tmp/out.txt';\n", 'mysql'],
            ['mysql_del_dash_comment_desync.sql', "SELECT 1--\x7F'\nINTO OUTFILE \"/tmp/out.txt\"; -- '\n", 'mysql'],
            ['mariadb_cond_outfile.sql', "/*M!50000 SELECT 'x' INTO OUTFILE '/tmp/pwn' */;\n", 'mariadb'],
            ['mysql_names_gbk.sql', "SET NAMES gbk;\n", 'mysql'],
            ['mysql_charset_client_big5.sql', "SET character_set_client = big5;\n", 'mysql'],
            ['mysql_multi_set_global.sql', "SET SESSION autocommit = 1, GLOBAL general_log = 1;\n", 'mysql'],
            ['mysql_dash_no_space_outfile.sql', "SELECT 1--1 INTO OUTFILE '/tmp/pwn';\n", 'mysql'],
            ['mysql_install_plugin.sql', "INSTALL PLUGIN evil SONAME 'evil.so';\n", 'mysql'],
            ['mysql_definer_trigger.sql', "CREATE DEFINER='root'@'localhost' TRIGGER evil AFTER INSERT ON users FOR EACH ROW SET @a=1;\n", 'mysql'],
            ['mysql_definer_backtick_trigger.sql', "CREATE DEFINER=`root`@`localhost` TRIGGER evil AFTER INSERT ON users FOR EACH ROW SET @a=1;\n", 'mysql'],
            ['mysql_definer_current_user.sql', "CREATE DEFINER=CURRENT_USER () TRIGGER evil AFTER INSERT ON users FOR EACH ROW SET @a=1;\n", 'mysql'],
            ['mysql_aggregate_udf.sql', "CREATE AGGREGATE FUNCTION evil RETURNS STRING SONAME 'evil.so';\n", 'mysql'],
            ['mysql_sql_mode.sql', "SET SESSION sql_mode = 'NO_BACKSLASH_ESCAPES';\n", 'mysql'],
            ['sqlite_bom_pragma.sql', "\xEF\xBB\xBFPRAGMA writable_schema = 1;\n", 'sqlite'],
            ['mysql_dq_escape.sql', "SELECT \"foo\\\"\"; SELECT 'x' INTO OUTFILE '/tmp/pwn.txt'; --\";\n", 'mysql'],
            ['sqlite_bracket_desync.sql', "SELECT [a']; ATTACH DATABASE '/tmp/pwn.db' AS pwn; --;\n", 'sqlite'],
            ['quoted_pg_read_file.sql', "SELECT \"pg_read_file\"('/etc/passwd');\n", 'pgsql'],
            ['backtick_load_file.sql', "SELECT `load_file`('/etc/passwd');\n", 'mysql'],
            ['bracket_load_extension.sql', "SELECT [load_extension]('evil.so');\n", 'sqlite'],
        ];

        foreach ($malicious as [$name, $sql, $driver]) {
            $path = $dir . DIRECTORY_SEPARATOR . 'reg_test_' . $name;
            file_put_contents($path, $sql);
            try {
                $rejected = false;
                try {
                    $service->assertSafeSqlFile($path, $driver);
                } catch (\RuntimeException $e) {
                    $rejected = true;
                    $this->assertNotEmpty($e->getMessage());
                }
                $this->assertTrue($rejected, "DatabaseBackupService failed to reject malicious SQL payload [{$name}].");
            } finally {
                @unlink($path);
            }
        }

        // Valid modern pg_dump (PG 17/18 \restrict/\unrestrict, client_encoding UTF8, standard_conforming_strings = on, search_path set_config, COPY stdin)
        $safePgPath = $dir . DIRECTORY_SEPARATOR . 'reg_test_safe_pgsql.sql';
        file_put_contents($safePgPath, implode("\n", [
            '\\restrict AbCdEf1234567890',
            "SET client_encoding = 'UTF8';",
            'SET standard_conforming_strings = on;',
            "SELECT pg_catalog.set_config('search_path', '', false);",
            'COPY public.sample_items (id, note) FROM stdin;',
            "1\tNormal row",
            '\.',
            '\\unrestrict AbCdEf1234567890',
        ]) . "\n");
        try {
            $service->assertSafeSqlFile($safePgPath, 'pgsql');
            $this->addToAssertionCount(1);
        } finally {
            @unlink($safePgPath);
        }

        // Valid modern mysqldump / mariadb-dump header + per-table @saved_cs_client + footer directives must pass
        $safeMysqlPath = $dir . DIRECTORY_SEPARATOR . 'reg_test_safe_mysql.sql';
        file_put_contents($safeMysqlPath, implode("\n", [
            '/*!999999\\- enable the sandbox mode */',
            '/*!40101 SET @OLD_CHARACTER_SET_CLIENT=@@CHARACTER_SET_CLIENT */;',
            '/*!40101 SET NAMES utf8mb4 */;',
            "/*!40101 SET @OLD_SQL_MODE=@@SQL_MODE, SQL_MODE='NO_AUTO_VALUE_ON_ZERO' */;",
            '/*!40101 SET @saved_cs_client     = @@character_set_client */;',
            '/*!50503 SET character_set_client = utf8mb4 */;',
            'CREATE TABLE `sample_items` (`id` bigint unsigned NOT NULL AUTO_INCREMENT, `note` text, PRIMARY KEY (`id`));',
            '/*!40101 SET character_set_client = @saved_cs_client */;',
            "INSERT INTO `sample_items` (`note`) VALUES ('Benign note');",
            '/*!40101 SET SQL_MODE=@OLD_SQL_MODE */;',
            '/*!40101 SET CHARACTER_SET_CLIENT=@OLD_CHARACTER_SET_CLIENT */;',
        ]) . "\n");
        try {
            $service->assertSafeSqlFile($safeMysqlPath, 'mysql');
            $this->addToAssertionCount(1);
        } finally {
            @unlink($safeMysqlPath);
        }

        // Valid SQLite dump with CREATE INDEX and benign quoted strings must pass
        $safePath = $dir . DIRECTORY_SEPARATOR . 'reg_test_safe_sqlite.sql';
        file_put_contents($safePath, implode("\n", [
            'CREATE TABLE "sample_items" ("id" integer primary key autoincrement, "note" text);',
            'CREATE INDEX "idx_sample_note" ON "sample_items" ("note");',
            'INSERT INTO "sample_items" ("note") VALUES (\'Regular class note with [brackets] and normal text\');',
        ]) . "\n");
        try {
            $service->assertSafeSqlFile($safePath, 'sqlite');
            $this->addToAssertionCount(1);
        } finally {
            @unlink($safePath);
        }
    }

    public function test_forgot_password_get_does_not_disclose_user_name_or_account_existence(): void
    {
        $student = $this->makeUser('student', [
            'name' => 'Secret Fullname Student',
            'student_number' => '2026991',
            'email' => 'secret.fullname@gmail.com',
        ]);

        $this->get(route('otp.forgot.form', ['identifier' => $student->student_number]))
            ->assertOk()
            ->assertDontSee('Secret Fullname Student')
            ->assertDontSee('secret.fullname@gmail.com');

        // Non-scalar array identifier on GET /forgot-password must never crash Blade with HTTP 500 TypeError
        $this->get(route('otp.forgot.form', ['identifier' => ['array-probe']]))
            ->assertOk();
    }

    public function test_webauthn_setup_options_blocks_admins_and_works_when_turnstile_is_configured(): void
    {
        config([
            'services.turnstile.site_key' => 'test-site-key',
            'services.turnstile.secret_key' => 'test-secret-key',
        ]);

        $admin = $this->makeUser('admin', ['admin_sub_role' => 'super_admin']);
        $student = $this->makeUser('student');

        // Guest enrollment is unavailable for every role.
        $this->postJson(route('webauthn.setup.options'), [
            'identifier' => $admin->email,
            'password' => 'StrongPass#12345',
            'consent_accepted' => true,
        ])->assertStatus(403);

        $this->postJson(route('webauthn.setup.options'), [
            'identifier' => $student->student_number,
            'password' => 'StrongPass#12345',
            'consent_accepted' => true,
            'biometric_type' => 'fingerprint',
        ])->assertForbidden();

        $this->actingAs($student)->withSession(['device_usage' => ['mode' => 'personal',
            'authenticated_at' => now()->timestamp, 'last_activity' => now()->timestamp]])
            ->authorizedBiometricOptions()->assertOk()->assertJsonStructure(['challenge']);
    }

    public function test_change_email_requires_session_target_rejects_soft_deleted_duplicate_and_revokes_other_sessions(): void
    {
        $student = $this->makeUser('student', ['email' => 'student.old@gmail.com']);
        $deletedUser = $this->makeUser('student', ['email' => 'deleted.owner@gmail.com']);
        $deletedUser->delete();

        $otp = Otp::generate($student->id, 'change_email');

        // Missing session target fails closed
        $this->actingAs($student)
            ->post(route('otp.email.change'), [
                'otp' => $otp->code,
                'new_email' => 'student.brandnew@gmail.com',
                'current_password' => 'StrongPass#12345',
            ])
            ->assertRedirect();
        $this->assertSame('student.old@gmail.com', $student->fresh()->email);

        // Soft-deleted email fails validation cleanly (never HTTP 500)
        $this->actingAs($student)
            ->withSession([
                'pending_email_otp_target' => 'current',
                'pending_new_email' => 'deleted.owner@gmail.com',
            ])
            ->post(route('otp.email.change'), [
                'otp' => $otp->code,
                'new_email' => 'deleted.owner@gmail.com',
                'current_password' => 'StrongPass#12345',
            ])
            ->assertRedirect()
            ->assertSessionHasErrors('new_email');
        $this->assertSame('student.old@gmail.com', $student->fresh()->email);

        // Valid change succeeds, rotates remember_token, sets user_session_invalidated_at, and preserves active session
        $oldRemember = $student->remember_token;
        $response = $this->actingAs($student)
            ->withSession([
                'pending_email_otp_target' => 'current',
                'pending_new_email' => 'student.fresh@gmail.com',
            ])
            ->post(route('otp.email.change'), [
                'otp' => $otp->code,
                'new_email' => 'student.fresh@gmail.com',
                'current_password' => 'StrongPass#12345',
            ]);
        $response->assertRedirect();

        $student->refresh();
        $this->assertSame('student.fresh@gmail.com', $student->email);
        $this->assertNotSame($oldRemember, $student->remember_token);
        $invalidatedAt = Cache::get("user_session_invalidated_at:{$student->id}");
        $this->assertNotNull($invalidatedAt);

        // A pre-change persisted browser session (carrying login_web_* without a newer auth_session_established_at) must be logged out
        $loginKey = Auth::guard('web')->getName();
        $this->actingAs($student)
            ->withSession([
                $loginKey => $student->id,
                'auth_session_established_at' => ((float) $invalidatedAt) - 10.0,
            ])
            ->get(route('home'))
            ->assertRedirect(route('login'));
    }

    public function test_device_binding_allows_teacher_self_unlock_and_blocks_student_admin_lock_unlock(): void
    {
        $teacher = $this->makeUser('teacher');
        $student = $this->makeUser('student');

        DeviceBinding::create([
            'user_id' => $teacher->id,
            'device_hash' => hash('sha256', 'teacher-key'),
            'device_name' => 'Teacher Laptop',
            'ip_address' => '127.0.0.1',
            'last_seen_at' => now(),
            'last_verified_at' => now(),
        ]);
        DeviceBinding::create([
            'user_id' => $student->id,
            'device_hash' => hash('sha256', 'student-key'),
            'device_name' => 'Student Phone',
            'ip_address' => '127.0.0.1',
            'last_seen_at' => now(),
            'last_verified_at' => now(),
        ]);

        // Teacher self-lock -> locked_by='self' -> self-unlock succeeds
        $this->actingAs($teacher)
            ->postJson(route('device.lock'), ['reason' => 'Lost temporarily'])
            ->assertOk()
            ->assertJson(['success' => true, 'is_locked' => true]);

        $this->assertFalse($teacher->deviceBinding()->first()->isAdminLocked());

        $this->actingAs($teacher)
            ->postJson(route('device.unlock'), ['password' => 'StrongPass#12345'])
            ->assertOk()
            ->assertJson(['success' => true, 'is_locked' => false]);

        // Admin-locked student device cannot be self-unlocked by student
        app(DeviceBindingService::class)->lockBinding($student, 'Admin hold', 'admin');
        $this->assertTrue($student->deviceBinding()->first()->isAdminLocked());

        $this->flushSession();
        $this->actingAs($student)
            ->postJson(route('device.unlock'), ['password' => 'StrongPass#12345'])
            ->assertStatus(403)
            ->assertJson(['success' => false]);
    }

    public function test_qr_scan_accepts_summer_semester_students_and_blocks_anti_proxy_device_reuse(): void
    {
        Setting::set('enforce_device_binding', 0);
        Setting::set('require_biometric', 0);
        Setting::set('anti_proxy_device_check', 1);
        Setting::set('feature.gps_verification', 0);
        Setting::set('gps_lat', '');
        Setting::set('gps_lng', '');
        Setting::flushCache();
        Cache::forget('application_feature_flags');

        $teacher = $this->makeUser('teacher');
        $subject = $this->makeSubject($teacher, [
            'code' => 'SUM301',
            'year_level' => 2,
            'semester' => 3,
            'course' => 'BSCS',
            'section' => 'A',
        ]);

        $student1 = $this->makeUser('student', ['year_level' => '2', 'semester' => 'Summer', 'course' => 'BSCS', 'section' => 'A']);
        $student2 = $this->makeUser('student', ['year_level' => '2', 'semester' => 'Summer', 'course' => 'BSCS', 'section' => 'A']);

        $sessionToken = Str::random(40);
        $manilaNow = now('Asia/Manila');
        $session = AttendanceSession::create([
            'subject_code' => $subject->code,
            'date' => $manilaNow->toDateString(),
            'token' => $sessionToken,
            'active' => true,
            'expires_at' => $manilaNow->copy()->addMinutes(30),
            'session_ends_at' => $manilaNow->copy()->addMinutes(30),
            'created_by' => $teacher->id,
            'section_id' => null,
            'is_geofenced' => false,
        ]);

        $sharedDeviceKey = 'shared-phone-device-key-abcdef123456';

        // Student 1 with semester='Summer' checks in to semester=3 subject
        $this->actingAs($student1)
            ->withHeader('X-Device-Key', $sharedDeviceKey)
            ->postJson(route('qr.scan.direct'), ['token' => $sessionToken])
            ->assertOk()
            ->assertJson(['success' => true]);

        $this->assertTrue(Attendance::where('user_id', $student1->id)->where('subject_code', 'SUM301')->exists());

        // Student 2 attempting check-in with the same physical device key must be blocked by anti-proxy check
        $this->flushSession();
        $this->actingAs($student2)
            ->withHeader('X-Device-Key', $sharedDeviceKey)
            ->postJson(route('qr.scan.direct'), ['token' => $sessionToken])
            ->assertStatus(422)
            ->assertJson(['success' => false, 'error_type' => 'proxy_device_detected']);

        $this->assertFalse(Attendance::where('user_id', $student2->id)->where('subject_code', 'SUM301')->exists());
    }

    public function test_peer_snap_rejects_associative_frame_keys(): void
    {
        Setting::set('enforce_device_binding', 0);
        config(['peer_snap.enabled' => true]);
        $student = $this->makeUser('student');

        $this->actingAs($student)
            ->postJson(route('peer-snap.confirm'), [
                'verification_id' => (string) Str::uuid(),
                'nonce' => str_repeat('a', 64),
                'frames' => [
                    '../evil0' => UploadedFile::fake()->image('f0.jpg', 100, 100),
                    '../evil1' => UploadedFile::fake()->image('f1.jpg', 100, 100),
                    '../evil2' => UploadedFile::fake()->image('f2.jpg', 100, 100),
                    '../evil3' => UploadedFile::fake()->image('f3.jpg', 100, 100),
                    '../evil4' => UploadedFile::fake()->image('f4.jpg', 100, 100),
                ],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['frames']);
    }

    public function test_admin_subject_destroy_revokes_assistants_and_update_preserves_instructor_when_scheduled(): void
    {
        $admin = $this->makeUser('admin', ['admin_sub_role' => 'super_admin']);
        $teacher = $this->makeUser('teacher', ['name' => 'Prof Retained']);
        $student = $this->makeUser('student');

        // 1. Destroy subject with active student assistant succeeds (no attendance_sessions.subject_id 500)
        $subjectToDelete = $this->makeSubject($teacher, ['code' => 'DEL401']);
        $assignment = ClassStudentAssistant::create([
            'subject_id' => $subjectToDelete->id,
            'student_id' => $student->id,
            'assigned_by_teacher_id' => $teacher->id,
            'assigned_by_admin_id' => $admin->id,
            'active_slot' => 1,
            'starts_at' => now()->subHour(),
            'expires_at' => now()->addDays(5),
            'can_submit_attendance' => true,
        ]);
        Cache::put("student:assistant_codes:{$student->id}", ['DEL401'], 300);

        $this->actingAs($admin)
            ->withSession(['admin_2fa_verified' => true])
            ->delete(route('admin.subjects.destroy', $subjectToDelete))
            ->assertRedirect(route('admin.subjects'))
            ->assertSessionHas('success');

        $this->assertSoftDeleted('subjects', ['id' => $subjectToDelete->id]);
        $assignment->refresh();
        $this->assertNull($assignment->active_slot);
        $this->assertNotNull($assignment->revoked_at);
        $this->assertNull(Cache::get("student:assistant_codes:{$student->id}"));

        // 2. Updating a scheduled subject without instructor_id preserves subjects.instructor
        $dept = Department::create(['name' => 'Computing', 'code' => 'CCS']);
        $course = Course::create(['department_id' => $dept->id, 'name' => 'BS Computer Science', 'code' => 'BSCS']);
        $section = Section::create(['course_id' => $course->id, 'name' => 'A', 'year_level' => 2]);
        $scheduledSubject = $this->makeSubject($teacher, ['code' => 'SCH402', 'instructor' => 'Prof Retained', 'instructor_id' => $teacher->id]);

        ClassSchedule::create([
            'subject_id' => $scheduledSubject->id,
            'teacher_id' => $teacher->id,
            'section_id' => $section->id,
            'day_of_week' => 'Monday',
            'start_time' => '09:00:00',
            'end_time' => '10:30:00',
            'room' => 'Room 201',
        ]);

        $this->actingAs($admin)
            ->withSession(['admin_2fa_verified' => true])
            ->put(route('admin.subjects.update', $scheduledSubject), [
                'code' => 'SCH402',
                'name' => 'Updated Scheduled Subject Name',
                'year_level' => 2,
                'semester' => 1,
                'course' => 'BSCS',
                'section' => 'A',
                'units' => 3,
                // instructor_id intentionally omitted (form select is @disabled when scheduled)
            ])
            ->assertRedirect(route('admin.subjects'))
            ->assertSessionHas('success');

        $scheduledSubject->refresh();
        $this->assertSame('Updated Scheduled Subject Name', $scheduledSubject->name);
        $this->assertSame('Prof Retained', $scheduledSubject->instructor);
        $this->assertSame($teacher->id, (int) $scheduledSubject->instructor_id);
    }

    public function test_teacher_student_filters_normalize_year_and_semester_and_exclude_inactive_students(): void
    {
        $teacher = $this->makeUser('teacher');
        $subject = $this->makeSubject($teacher, [
            'code' => 'FLT101',
            'year_level' => 1,
            'semester' => 3,
            'course' => 'BSCS',
            'section' => 'A',
        ]);

        $activeStudent = $this->makeUser('student', [
            'name' => 'Active Summer Freshman',
            'year_level' => '1',
            'semester' => 'Summer',
            'course' => 'BSCS',
            'section' => 'A',
            'is_active' => true,
        ]);
        $inactiveStudent = $this->makeUser('student', [
            'name' => 'Deactivated Summer Freshman',
            'year_level' => '1',
            'semester' => 'Summer',
            'course' => 'BSCS',
            'section' => 'A',
            'is_active' => false,
        ]);

        $rosterIds = SubjectRosterService::studentIds(collect([$subject]));
        $this->assertContains($activeStudent->id, $rosterIds);
        $this->assertNotContains($inactiveStudent->id, $rosterIds);

        $this->actingAs($teacher)
            ->get(route('teacher.students', ['year_level' => '1st Year', 'semester' => 'Summer']))
            ->assertOk()
            ->assertSee('Active Summer Freshman')
            ->assertDontSee('Deactivated Summer Freshman');

        // Array query parameters on teacher filter views must not crash Blade with HTTP 500
        $this->actingAs($teacher)
            ->get(route('teacher.students', ['year_level' => ['1'], 'semester' => ['1'], 'search' => ['foo']]))
            ->assertOk();
        $this->actingAs($teacher)
            ->get(route('teacher.absent', ['year_level' => ['1'], 'semester' => ['1']]))
            ->assertOk();
    }

    public function test_admin_warning_escalation_and_check_attendance_rate_credits_excused(): void
    {
        $admin = $this->makeUser('admin', ['admin_sub_role' => 'super_admin']);
        $teacher = $this->makeUser('teacher');
        $subject = $this->makeSubject($teacher, ['code' => 'WRN201']);
        $student = $this->makeUser('student');

        // Pre-existing automated chronic_absenteeism warning must NOT block admin manual warning_2
        Warning::create([
            'user_id' => $student->id,
            'subject_code' => 'WRN201',
            'type' => 'chronic_absenteeism',
            'message' => 'Automated threshold warning',
            'sent_by' => null,
        ]);

        $this->actingAs($admin)
            ->withSession(['admin_2fa_verified' => true])
            ->post(route('admin.student.warn', $student), [
                'subject_code' => 'WRN201',
                'type' => 'warning_2',
            ])
            ->assertRedirect()
            ->assertSessionHas('success');

        // Duplicate same-level warning_2 is blocked
        $this->actingAs($admin)
            ->withSession(['admin_2fa_verified' => true])
            ->post(route('admin.student.warn', $student), [
                'subject_code' => 'WRN201',
                'type' => 'warning_2',
            ])
            ->assertRedirect()
            ->assertSessionHas('error');

        // Escalating from warning_2 -> warning_consecutive_3 succeeds
        $this->actingAs($admin)
            ->withSession(['admin_2fa_verified' => true])
            ->post(route('admin.student.warn', $student), [
                'subject_code' => 'WRN201',
                'type' => 'warning_consecutive_3',
            ])
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->assertTrue(Warning::where('user_id', $student->id)->where('type', 'warning_consecutive_3')->exists());

        // CheckAttendanceRate must credit approved excused records (1 Present + 3 Excused = 100% -> no warning)
        $excusedStudent = $this->makeUser('student');
        Attendance::create(['user_id' => $excusedStudent->id, 'subject_id' => $subject->id, 'subject_code' => 'WRN201', 'date' => '2026-11-01', 'status' => 'Present', 'excused' => false]);
        Attendance::create(['user_id' => $excusedStudent->id, 'subject_id' => $subject->id, 'subject_code' => 'WRN201', 'date' => '2026-11-02', 'status' => 'Absent', 'excused' => true]);
        Attendance::create(['user_id' => $excusedStudent->id, 'subject_id' => $subject->id, 'subject_code' => 'WRN201', 'date' => '2026-11-03', 'status' => 'Absent', 'excused' => true]);
        Attendance::create(['user_id' => $excusedStudent->id, 'subject_id' => $subject->id, 'subject_code' => 'WRN201', 'date' => '2026-11-04', 'status' => 'Excused', 'excused' => true]);

        Artisan::call('attendance:check-rate');
        $this->assertFalse(Warning::where('user_id', $excusedStudent->id)->where('type', 'Low Attendance Rate')->exists());
    }

    public function test_parent_notifications_deduplicate_sibling_alerts_honor_opt_out_and_bind_link_otps(): void
    {
        Mail::fake();

        $parentA = $this->makeUser('parent', ['notification_preferences' => ['push_notifications' => true]]);
        $parentB = $this->makeUser('parent', ['notification_preferences' => ['push_notifications' => false]]);
        $child = $this->makeUser('student');
        $parentA->children()->attach($child->id);
        $parentB->children()->attach($child->id);

        // Create matching child + parentA warning pair in the same window
        Notification::create([
            'user_id' => $child->id,
            'type' => 'warning_2',
            'subject_code' => 'CS101',
            'message' => 'Child copy of warning_2',
            'is_read' => false,
        ]);
        Notification::create([
            'user_id' => $parentA->id,
            'related_user_id' => $child->id,
            'type' => 'warning_2',
            'subject_code' => 'CS101',
            'message' => 'Parent copy of warning_2',
            'is_read' => false,
        ]);

        // ParentA sees ONLY 1 unread (deduplicated) instead of 2
        $this->assertSame(1, ParentNavigation::unreadCount($parentA));
        $this->actingAs($parentA)
            ->get(route('parent.notifications'))
            ->assertOk()
            ->assertSee('Parent copy of warning_2')
            ->assertDontSee('Child copy of warning_2');

        // ParentB opted out of in-app notifications -> child alerts must NOT be mirrored
        $this->assertSame(0, ParentNavigation::unreadCount($parentB));

        // Parent-link OTP initiated by parentA cannot be redeemed by parentC
        $parentC = $this->makeUser('parent');
        $unlinkedStudent = $this->makeUser('student', ['student_number' => '2026888']);
        $parentService = app(ParentService::class);
        $parentService->initiateLink($parentA, $unlinkedStudent->student_number);

        $latestOtp = Otp::where('user_id', $unlinkedStudent->id)->where('purpose', 'parent_link')->latest('id')->firstOrFail();
        // Verify cache owner binding is enforced against parentC
        $this->assertSame((int) $parentA->id, (int) Cache::get("parent_link_otp_owner:{$unlinkedStudent->id}:{$latestOtp->id}"));

        // 5 failed attempts from different parents invalidate the student's parent_link OTP
        for ($i = 0; $i < 5; $i++) {
            try {
                $parentService->verifyAndLink($parentC, $unlinkedStudent->student_number, '000000');
                $this->fail('Expected DomainException on invalid OTP.');
            } catch (DomainException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertTrue((bool) $latestOtp->fresh()->used);
    }

    public function test_role_demotion_detaches_parent_links_and_section_destroy_blocks_active_subjects(): void
    {
        $superAdmin = $this->makeUser('admin', ['admin_sub_role' => 'super_admin']);
        $parent = $this->makeUser('parent', ['email' => 'demoted.parent@gmail.com']);
        $child = $this->makeUser('student', ['guardian_email' => 'demoted.parent@gmail.com']);
        $parent->children()->attach($child->id);

        $this->actingAs($superAdmin)
            ->withSession(['admin_2fa_verified' => true])
            ->put(route('admin.roles.update', $parent), [
                'role' => 'teacher',
                'current_password' => 'StrongPass#12345',
            ])
            ->assertRedirect(route('admin.roles.index'))
            ->assertSessionHas('success');

        $this->assertSame(0, DB::table('parent_student')->where('parent_id', $parent->id)->count());
        $this->assertNull($child->fresh()->guardian_email);
        $this->assertNotNull(Cache::get("user_session_invalidated_at:{$parent->id}"));

        // Section with active subject referencing (course, year_level, section) cannot be deleted
        $dept = Department::create(['name' => 'IT Dept', 'code' => 'CIT']);
        $course = Course::create(['department_id' => $dept->id, 'name' => 'BS Information Tech', 'code' => 'BSIT']);
        $section = Section::create(['course_id' => $course->id, 'name' => 'Z1', 'year_level' => 3]);
        $teacher = $this->makeUser('teacher');
        $this->makeSubject($teacher, ['code' => 'IT399', 'course' => 'BSIT', 'year_level' => 3, 'section' => 'Z1']);

        $this->actingAs($superAdmin)
            ->withSession(['admin_2fa_verified' => true])
            ->delete(route('admin.sections.destroy', $section))
            ->assertRedirect(route('admin.sections.index'))
            ->assertSessionHas('error');

        $this->assertDatabaseHas('sections', ['id' => $section->id, 'deleted_at' => null]);
    }

    public function test_csv_import_preserves_existing_course_escaped_counts_absent_irregular_schedule_and_version_bounds(): void
    {
        $admin = $this->makeUser('admin', ['admin_sub_role' => 'super_admin']);
        $teacher = $this->makeUser('teacher');

        // 1. Existing BSIT student updated by CSV with blank course keeps BSIT
        $bsitStudent = $this->makeUser('student', [
            'name' => 'Original BSIT Name',
            'student_number' => '2026777',
            'email' => 'bsit.keep@gmail.com',
            'course' => 'BSIT',
            'year_level' => '2',
            'semester' => '1',
            'section' => 'A',
        ]);

        $csvContent = "Name,Email,Student Number,Year Level,Semester,Course,Section\n"
            . "Updated Student Name,bsit.keep@gmail.com,2026777,2,1,,A\n";
        $csvFile = UploadedFile::fake()->createWithContent('students.csv', $csvContent);

        $this->actingAs($admin)
            ->withSession(['admin_2fa_verified' => true])
            ->post(route('admin.students.import'), ['csv_file' => $csvFile])
            ->assertRedirect();

        $bsitStudent->refresh();
        $this->assertSame('Updated Student Name', $bsitStudent->name);
        $this->assertSame('BSIT', $bsitStudent->course);

        // 2. Admin studentDetail includes 'Escaped' in totalAbsent
        $subject = $this->makeSubject($teacher, ['code' => 'ESC202']);
        Attendance::create([
            'user_id' => $bsitStudent->id,
            'subject_id' => $subject->id,
            'subject_code' => 'ESC202',
            'date' => '2026-11-10',
            'status' => 'Escaped',
            'excused' => false,
        ]);

        $detailResponse = $this->actingAs($admin)
            ->withSession(['admin_2fa_verified' => true])
            ->get(route('admin.student', $bsitStudent))
            ->assertOk();
        $this->assertSame(1, $detailResponse->viewData('totalAbsent'));

        // 3. Irregular student explicitly enrolled in single-section subject gets its ClassSchedule slots
        $dept = Department::create(['name' => 'CS Dept', 'code' => 'CSD']);
        $course = Course::create(['department_id' => $dept->id, 'name' => 'BSCS', 'code' => 'BSCS']);
        $sectionA = Section::create(['course_id' => $course->id, 'name' => 'A', 'year_level' => 1]);
        $singleSectionSubject = $this->makeSubject($teacher, ['code' => 'IRR101', 'course' => 'BSCS', 'year_level' => 1, 'section' => 'A']);
        ClassSchedule::create([
            'subject_id' => $singleSectionSubject->id,
            'teacher_id' => $teacher->id,
            'section_id' => $sectionA->id,
            'day_of_week' => 'Wednesday',
            'start_time' => '10:00:00',
            'end_time' => '11:30:00',
            'room' => 'Lab 1',
        ]);
        $irregularStudent = $this->makeUser('student', ['course' => 'BSCS', 'year_level' => '3', 'semester' => '1', 'section' => 'C']);
        DB::table('enrollments')->insert([
            'user_id' => $irregularStudent->id,
            'subject_id' => $singleSectionSubject->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $resolvedSubjects = app(StudentScheduleService::class)->subjectsFor($irregularStudent);
        $irr = $resolvedSubjects->firstWhere('code', 'IRR101');
        $this->assertNotNull($irr);
        $this->assertCount(1, $irr->schedules);
        $this->assertSame('Wednesday', $irr->schedules->first()->day);

        // 4. API /api/version/update rejects future versions above latest_version with 422
        auth()->logout();
        $this->flushSession();
        $apiToken = $admin->createToken('test-admin-api', ['admin-2fa-verified'])->plainTextToken;
        $this->withToken($apiToken)
            ->postJson('/api/version/update', ['version' => '999.0.0'])
            ->assertStatus(422)
            ->assertJson(['success' => false]);
    }

    public function test_api_otp_send_does_not_self_throttle_existing_active_users_and_handles_non_scalar_inputs(): void
    {
        Mail::fake();
        config(['mail.default' => 'array']);

        $student = $this->makeUser('student', ['email' => 'active.api.otp@gmail.com']);

        // First request for an active user's email must succeed (NOT self-throttle with 429)
        $this->postJson('/api/otp/send', [
            'email' => 'active.api.otp@gmail.com',
            'purpose' => 'forgot_password',
        ])->assertOk()
            ->assertJson(['success' => true]);

        // Immediate second request via student_number alias MUST be rate-limited (429)
        $this->postJson('/api/otp/send', [
            'email' => $student->student_number,
            'purpose' => 'forgot_password',
        ])->assertStatus(429)
            ->assertJson(['error' => 'OTP_RATE_LIMITED']);

        // Non-scalar email on /api/otp/verify must return 422 validation error (never 500)
        $this->postJson('/api/otp/verify', [
            'email' => ['active.api.otp@gmail.com'],
            'otp' => '123456',
        ])->assertStatus(422);

        // Non-scalar token on QR scan endpoint must not crash AuditAttendanceQrScan into 500
        $this->bindStudentDeviceFixture($student, 'audit-qr-device');
        $this->actingAs($student)
            ->postJson(route('qr.scan.direct'), ['token' => ['bad-array']])
            ->assertStatus(422);
    }

    public function test_pass3_manual_store_anti_proxy_role_guardian_preservation_and_student_section_scoping(): void
    {
        // 1. AttendanceController::store shares session anti-proxy cache with QrAttendanceController when enforce_device_binding=0
        Setting::set('enforce_device_binding', 0);
        Setting::set('require_biometric', 0);
        Setting::set('anti_proxy_device_check', 1);
        Setting::set('feature.gps_verification', 0);
        Setting::flushCache();
        Cache::forget('application_feature_flags');

        $teacher = $this->makeUser('teacher');
        $subject = $this->makeSubject($teacher, ['code' => 'PXY501']);
        $student1 = $this->makeUser('student');
        $student2 = $this->makeUser('student');

        $manilaNow = now('Asia/Manila');
        $sessionToken = Str::random(40);
        AttendanceSession::create([
            'subject_code' => $subject->code,
            'date' => $manilaNow->toDateString(),
            'token' => $sessionToken,
            'active' => true,
            'expires_at' => $manilaNow->copy()->addMinutes(30),
            'session_ends_at' => $manilaNow->copy()->addMinutes(30),
            'created_by' => $teacher->id,
            'section_id' => null,
            'is_geofenced' => false,
        ]);

        $sharedKey = 'shared-cross-path-device-key-987654';
        $this->actingAs($student1)
            ->withHeader('X-Device-Key', $sharedKey)
            ->postJson(route('qr.scan.direct'), ['token' => $sessionToken])
            ->assertOk()
            ->assertJson(['success' => true]);

        // Student 2 trying manual POST /attendance/store from the same physical device must be blocked
        $this->flushSession();
        $this->actingAs($student2)
            ->withHeader('X-Device-Key', $sharedKey)
            ->postJson(route('attendance.store'), [
                'subject' => $subject->code,
                'status' => 'Present',
            ])
            ->assertStatus(422);
        $this->assertFalse(Attendance::where('user_id', $student2->id)->where('subject_code', 'PXY501')->exists());

        // 2. RoleController::update preserves unrelated guardian_email on linked children when demoting another parent
        $superAdmin = $this->makeUser('admin', ['admin_sub_role' => 'super_admin']);
        $parentDemoted = $this->makeUser('parent', ['email' => 'dad.demoted@gmail.com']);
        $childWithOtherGuardian = $this->makeUser('student', ['guardian_email' => 'grandma.custom@gmail.com']);
        $parentDemoted->children()->attach($childWithOtherGuardian->id);

        $this->flushSession();
        $this->actingAs($superAdmin)
            ->withSession(['admin_2fa_verified' => true])
            ->put(route('admin.roles.update', $parentDemoted), ['role' => 'teacher', 'current_password' => 'StrongPass#12345'])
            ->assertRedirect(route('admin.roles.index'));

        $this->assertSame('grandma.custom@gmail.com', $childWithOtherGuardian->fresh()->guardian_email);

        // 3. AdminController::editStudent scopes sections to the student's course only
        $dept = Department::create(['name' => 'Computing', 'code' => 'COMP']);
        $bsit = Course::create(['department_id' => $dept->id, 'name' => 'BSIT', 'code' => 'BSIT']);
        $bscs = Course::create(['department_id' => $dept->id, 'name' => 'BSCS', 'code' => 'BSCS']);
        $bsitSec = Section::create(['course_id' => $bsit->id, 'name' => 'A', 'year_level' => 2]);
        $bscsSec = Section::create(['course_id' => $bscs->id, 'name' => 'A', 'year_level' => 2]);

        $editRes = $this->actingAs($superAdmin)
            ->withSession(['admin_2fa_verified' => true])
            ->get(route('admin.student.edit', $student1))
            ->assertOk();
        $sectionIds = $editRes->viewData('sections')->pluck('id')->all();
        $this->assertContains($bscsSec->id, $sectionIds);
        $this->assertNotContains($bsitSec->id, $sectionIds);
    }
}
