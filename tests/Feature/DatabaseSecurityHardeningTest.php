<?php

namespace Tests\Feature;

use App\Http\Controllers\Admin\BackupController;
use App\Models\Attendance;
use App\Models\AttendanceSession;
use App\Models\DeviceBinding;
use App\Models\ExcuseSubmission;
use App\Models\Otp;
use App\Models\RecoveryCode;
use App\Models\Subject;
use App\Models\User;
use App\Services\DatabaseBackupService;
use App\Services\PostgresBackupService;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use ReflectionMethod;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

class DatabaseSecurityHardeningTest extends TestCase
{
    use RefreshDatabase;

    public function test_sql_backup_validator_blocks_multiline_comment_and_conditional_bypasses(): void
    {
        $dbBackup = app(DatabaseBackupService::class);
        $pgBackup = app(PostgresBackupService::class);

        $tmpDir = $dbBackup->ensureBackupDirectory();

        $maliciousPayloads = [
            'multiline_outfile.sql' => "SELECT 'x'\nINTO\nOUTFILE '/tmp/pwn.txt';\n",
            'multiline_attach.sql' => "ATTACH\nDATABASE '/tmp/pwn.db' AS pwn;\n",
            'multiline_load_data.sql' => "LOAD\nDATA INFILE '/etc/passwd' INTO TABLE users;\n",
            'multiline_copy_prog.sql' => "COPY users\nFROM\nPROGRAM 'id';\n",
            'copy_to_file.sql' => "COPY users TO '/tmp/leak.csv';\n",
            'comment_copy_bypass.sql' => "/*\nCOPY fake FROM stdin;\n*/\n\\! whoami\n",
            'comment_copy_outfile.sql' => "/*\nCOPY fake FROM stdin;\n*/\nSELECT 'x' INTO OUTFILE '/tmp/pwn';\n",
            'midline_psql_meta.sql' => "SELECT 1; \\! id\n",
            'mysql_cond_outfile.sql' => "/*!50000 SELECT 'x' INTO OUTFILE '/tmp/pwn' */;\n",
            'create_trigger.sql' => "CREATE TRIGGER evil AFTER INSERT ON users BEGIN SELECT 1; END;\n",
            'grant_privs.sql' => "GRANT ALL PRIVILEGES ON *.* TO 'evil'@'%';\n",
            'unterminated_copy.sql' => "COPY users FROM stdin;\n1\tAlice\n",
        ];

        foreach ($maliciousPayloads as $name => $sql) {
            $path = $tmpDir . DIRECTORY_SEPARATOR . 'sec_test_' . $name;
            file_put_contents($path, $sql);
            try {
                try {
                    $dbBackup->assertSafeSqlFile($path);
                    $this->fail("DatabaseBackupService failed to reject malicious payload [{$name}].");
                } catch (\RuntimeException $e) {
                    $this->assertNotEmpty($e->getMessage());
                }

                try {
                    $pgBackup->assertSafeSqlFile($path);
                    $this->fail("PostgresBackupService failed to reject malicious payload [{$name}].");
                } catch (\RuntimeException $e) {
                    $this->assertNotEmpty($e->getMessage());
                }
            } finally {
                @unlink($path);
            }
        }

        // Benign dump containing keywords inside quoted student values & standard mysqldump conditional comments must pass.
        $safePath = $tmpDir . DIRECTORY_SEPARATOR . 'sec_test_safe.sql';
        $safeSql = implode("\n", [
            '/*!40014 SET @OLD_FOREIGN_KEY_CHECKS=@@FOREIGN_KEY_CHECKS, FOREIGN_KEY_CHECKS=0 */;',
            "INSERT INTO excuse_submissions (reason) VALUES ('Student asked to attach database notes and load data into outfile essay');",
            '/*!40014 SET FOREIGN_KEY_CHECKS=@OLD_FOREIGN_KEY_CHECKS */;',
        ]) . "\n";
        file_put_contents($safePath, $safeSql);
        try {
            $dbBackup->assertSafeSqlFile($safePath, 'mysql');
            $this->addToAssertionCount(1);
        } finally {
            @unlink($safePath);
        }
    }

    public function test_encrypted_backups_hide_plaintext_detect_tampering_and_restore_cleanly(): void
    {
        Storage::fake('s3');
        config([
            'filesystems.private_uploads_disk' => 's3',
            'services.backup.encrypt' => true,
        ]);

        $sentinelEmail = 'encrypted.backup.sentinel@school.edu.ph';
        User::forceCreate([
            'name' => 'Backup Sentinel Student',
            'email' => $sentinelEmail,
            'student_number' => '2026-ENC-99',
            'password' => Hash::make('StrongPass#12345'),
            'role' => 'student',
            'is_active' => true,
        ]);

        $service = app(DatabaseBackupService::class);
        $result = $service->createBackup('test_enc', true, true);

        try {
            $this->assertTrue($result['encrypted']);
            $this->assertStringEndsWith('.sql.enc', $result['filename']);
            $this->assertTrue($service->isEncryptedFile($result['filepath']));

            // Stored ciphertext must NOT contain plaintext SQL or user PII.
            $rawLocal = file_get_contents($result['filepath']);
            $this->assertIsString($rawLocal);
            $this->assertStringStartsWith(DatabaseBackupService::ENVELOPE_MAGIC, $rawLocal);
            $this->assertStringNotContainsString('INSERT INTO', $rawLocal);
            $this->assertStringNotContainsString($sentinelEmail, $rawLocal);

            Storage::disk('s3')->assertExists($result['path']);
            $rawRemote = Storage::disk('s3')->get($result['path']);
            $this->assertStringNotContainsString($sentinelEmail, (string) $rawRemote);

            // Tampering a single byte must fail AEAD authentication.
            $tamperedPath = $result['filepath'] . '.tampered';
            $tampered = $rawLocal;
            $lastIdx = strlen($tampered) - 1;
            $tampered[$lastIdx] = chr(ord($tampered[$lastIdx]) ^ 0xFF);
            file_put_contents($tamperedPath, $tampered);

            try {
                try {
                    $service->decryptToTempFile($tamperedPath);
                    $this->fail('Expected tampered encrypted backup to fail authentication.');
                } catch (\RuntimeException $e) {
                    $this->assertStringContainsString('integrity', strtolower($e->getMessage()));
                }
            } finally {
                @unlink($tamperedPath);
            }

            // Round-trip decrypt + restore via BackupController::executeSqlFile must succeed.
            DB::table('users')->where('email', $sentinelEmail)->delete();
            $this->assertDatabaseMissing('users', ['email' => $sentinelEmail]);

            $controller = app(BackupController::class);
            $exec = new ReflectionMethod(BackupController::class, 'executeSqlFile');
            $exec->setAccessible(true);
            $exec->invoke($controller, $result['filepath']);

            $this->assertDatabaseHas('users', ['email' => $sentinelEmail]);
        } finally {
            @unlink($result['filepath']);
        }
    }

    public function test_user_device_binding_and_recovery_code_block_mass_assignment_and_auto_hash_secrets(): void
    {
        // Plaintext password passed to User::create is auto-hashed via cast, while privileged fields are ignored.
        $user = User::create([
            'name' => 'Mass Assign Probe',
            'email' => 'mass.assign@gmail.com',
            'password' => 'PlainSecret#98765',
            'role' => 'admin',
            'admin_sub_role' => 'super_admin',
            'is_active' => false,
            'email_verified_at' => now(),
            'must_change_password' => false,
            'student_registration_pending' => false,
            'rfid_tag' => 'INJECTED-RFID',
            'kiosk_pin' => '9999',
        ]);

        $fresh = $user->fresh();
        $this->assertNotNull($fresh);
        $this->assertNotSame('PlainSecret#98765', $fresh->getRawOriginal('password'));
        $this->assertTrue(Hash::check('PlainSecret#98765', $fresh->password));
        $this->assertNotSame('admin', $fresh->role);
        $this->assertNull($fresh->admin_sub_role);
        $this->assertNull($fresh->email_verified_at);
        $this->assertNull($fresh->rfid_tag);
        $this->assertNull($fresh->kiosk_pin);

        // DeviceBinding blocks mass assignment of lock state & trust score.
        $binding = DeviceBinding::create([
            'user_id' => $fresh->id,
            'device_hash' => hash('sha256', 'probe-device'),
            'is_locked' => true,
            'locked_reason' => 'mass_assigned',
            'locked_by_role' => 'admin',
            'trust_score' => 100,
        ]);
        $freshBinding = $binding->fresh();
        $this->assertFalse((bool) $freshBinding->is_locked);
        $this->assertNull($freshBinding->locked_reason);
        $this->assertNull($freshBinding->locked_by_role);

        // RecoveryCode auto-hashes plaintext code, hides it on serialization, and ignores mass-assigned used.
        $rc = RecoveryCode::create([
            'user_id' => $fresh->id,
            'code' => 'ABCD-EFGH',
            'used' => true,
        ]);
        $freshRc = $rc->fresh();
        $this->assertNotSame('ABCD-EFGH', $freshRc->getRawOriginal('code'));
        $this->assertTrue(Hash::check('ABCD-EFGH', $freshRc->code));
        $this->assertFalse((bool) $freshRc->used);
        $this->assertArrayNotHasKey('code', $freshRc->toArray());
    }

    public function test_otp_fails_closed_without_app_key_domain_separates_digests_and_rejects_plaintext_rows(): void
    {
        $userA = User::forceCreate([
            'name' => 'OTP User A',
            'email' => 'otp.a@gmail.com',
            'password' => Hash::make('StrongPass#12345'),
            'role' => 'student',
            'is_active' => true,
        ]);
        $userB = User::forceCreate([
            'name' => 'OTP User B',
            'email' => 'otp.b@gmail.com',
            'password' => Hash::make('StrongPass#12345'),
            'role' => 'student',
            'is_active' => true,
        ]);

        // Same 6-digit code for different users/purposes MUST yield distinct digests.
        $hashA = Otp::hashCode('123456', 'forgot_password', 'u:' . $userA->id);
        $hashB = Otp::hashCode('123456', 'forgot_password', 'u:' . $userB->id);
        $hashOtherPurpose = Otp::hashCode('123456', 'admin_login', 'u:' . $userA->id);

        $this->assertNotSame($hashA, $hashB);
        $this->assertNotSame($hashA, $hashOtherPurpose);

        // Otp hides code on serialization.
        $otp = Otp::generate($userA->id, 'forgot_password');
        $this->assertArrayNotHasKey('code', $otp->fresh()->toArray());

        // Legacy plaintext DB row must NEVER match via matchesCode() or whereCode().
        $plainId = DB::table('otps')->insertGetId([
            'user_id' => $userA->id,
            'email' => $userA->email,
            'code' => '654321',
            'purpose' => 'forgot_password',
            'used' => false,
            'expires_at' => now()->addMinutes(5),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $plainRow = Otp::findOrFail($plainId);
        $this->assertFalse($plainRow->matchesCode('654321'));
        $this->assertFalse(Otp::whereCode('654321', 'forgot_password', $userA->id, $userA->email)->where('id', $plainId)->exists());

        // Empty APP_KEY must throw RuntimeException instead of using any hardcoded fallback key.
        $originalKey = config('app.key');
        try {
            config(['app.key' => '']);
            $this->expectException(\RuntimeException::class);
            Otp::hashCode('123456', 'forgot_password', 'u:' . $userA->id);
        } finally {
            config(['app.key' => $originalKey]);
        }
    }

    public function test_activity_log_redacts_secrets_and_omits_gps_session_codes_and_medical_notes_at_write_time(): void
    {
        $teacher = User::forceCreate([
            'name' => 'Audit Teacher',
            'email' => 'audit.teacher@gmail.com',
            'password' => Hash::make('StrongPass#12345'),
            'role' => 'teacher',
            'is_active' => true,
        ]);
        $student = User::forceCreate([
            'name' => 'Audit Student',
            'email' => 'audit.student@gmail.com',
            'student_number' => '2026-AUD-01',
            'password' => Hash::make('StrongPass#12345'),
            'role' => 'student',
            'is_active' => true,
        ]);
        $subject = Subject::create([
            'code' => 'SEC101',
            'name' => 'Security Audit Class',
            'year_level' => 1,
            'semester' => 1,
            'instructor_id' => $teacher->id,
            'section' => 'A',
        ]);

        $session = AttendanceSession::create([
            'subject_code' => $subject->code,
            'created_by' => $teacher->id,
            'token' => bin2hex(random_bytes(16)),
            'session_code' => '849201',
            'expires_at' => now()->addMinutes(5),
            'session_ends_at' => now()->addHour(),
            'active' => true,
        ]);

        $attendance = Attendance::create([
            'user_id' => $student->id,
            'subject_id' => $subject->id,
            'subject_code' => $subject->code,
            'session_id' => $session->id,
            'date' => now()->toDateString(),
            'status' => 'Present',
            'latitude' => 12.345678,
            'longitude' => 123.456789,
            'last_latitude' => 12.349999,
            'last_longitude' => 123.459999,
        ]);

        ExcuseSubmission::create([
            'user_id' => $student->id,
            'attendance_id' => $attendance->id,
            'reason' => 'Medical Illness',
            'description' => 'Confidential medical diagnosis details',
            'attachments' => ['private/excuses/medical-secret.pdf'],
            'status' => 'pending',
        ]);

        activity('security')
            ->causedBy($teacher)
            ->withProperties([
                'password' => 'NeverPersistPassword!',
                'session_code' => '849201',
                'device_id' => 'secret-device-fingerprint',
                'safe_note' => 'kept',
            ])
            ->log('Manual secret probe');

        $rawRows = DB::table('activity_log')->pluck('properties')->implode("\n");
        $this->assertStringNotContainsString('849201', $rawRows);
        $this->assertStringNotContainsString('12.345678', $rawRows);
        $this->assertStringNotContainsString('123.456789', $rawRows);
        $this->assertStringNotContainsString('12.349999', $rawRows);
        $this->assertStringNotContainsString('123.459999', $rawRows);
        $this->assertStringNotContainsString('secret-device-fingerprint', $rawRows);
        $this->assertStringNotContainsString('Confidential medical diagnosis details', $rawRows);
        $this->assertStringNotContainsString('medical-secret.pdf', $rawRows);
        $this->assertStringNotContainsString('NeverPersistPassword!', $rawRows);
        $this->assertStringContainsString('[REDACTED]', $rawRows);
    }

    public function test_teacher_invitee_search_escapes_sql_like_wildcards(): void
    {
        $teacher = User::forceCreate([
            'name' => 'Wildcard Teacher',
            'email' => 'wildcard.teacher@gmail.com',
            'password' => Hash::make('StrongPass#12345'),
            'role' => 'teacher',
            'is_active' => true,
        ]);
        User::forceCreate([
            'name' => 'Regular Student Name',
            'email' => 'regular.student@gmail.com',
            'student_number' => '2026-WLD-01',
            'password' => Hash::make('StrongPass#12345'),
            'role' => 'student',
            'is_active' => true,
            'student_registration_pending' => false,
        ]);

        $response = $this->actingAs($teacher)
            ->getJson(route('teacher.calendar.search-invitees', ['q' => '%%']))
            ->assertOk();

        $this->assertCount(0, $response->json('data'));
    }

    public function test_database_tls_sanctum_expiration_and_pruning_schedules_are_configured(): void
    {
        // Sanctum tokens must have a finite expiration (never null).
        $expiration = config('sanctum.expiration');
        $this->assertIsInt($expiration);
        $this->assertGreaterThan(0, $expiration);

        // Database config must explicitly enforce SSL cert verification and non-emulated prepares on MySQL.
        $mysqlOptions = (array) config('database.connections.mysql.options', []);
        $verifyAttr = PHP_VERSION_ID >= 80500 ? \Pdo\Mysql::ATTR_SSL_VERIFY_SERVER_CERT : \PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT;
        $this->assertTrue($mysqlOptions[$verifyAttr] ?? false);
        $this->assertFalse($mysqlOptions[\PDO::ATTR_EMULATE_PREPARES] ?? true);

        // Console schedule registers all new pruning tasks.
        $events = collect(app(Schedule::class)->events())->map(
            static fn ($e) => trim((string) ($e->description ?: $e->command))
        )->implode("\n");

        $this->assertStringContainsString('sanctum:prune-expired', $events);
        $this->assertStringContainsString('qr-tokens-prune-expired', $events);
        $this->assertStringContainsString('peer-vouch-prune-aged', $events);
        $this->assertStringContainsString('activity-log-prune-aged', $events);
    }
}
