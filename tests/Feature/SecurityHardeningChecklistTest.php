<?php

namespace Tests\Feature;

use App\Http\Middleware\VerifyBotProtection;
use App\Models\BackupLog;
use App\Models\Notification;
use App\Models\Otp;
use App\Models\Setting;
use App\Models\User;
use App\Services\AccountLockoutService;
use App\Services\OtpService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class SecurityHardeningChecklistTest extends TestCase
{
    use RefreshDatabase;

    private function createUser(array $overrides = []): User
    {
        return User::forceCreate(array_merge([
            'name' => 'Security Test User',
            'student_number' => 'SEC-' . uniqid(),
            'course' => 'BSIT',
            'year_level' => '1',
            'email' => 'sec' . uniqid() . '@gmail.com',
            'password' => Hash::make('StrongPass#12345'),
            'role' => 'teacher',
            'is_active' => true,
            'must_change_password' => false,
        ], $overrides));
    }

    public function test_otp_codes_are_hashed_at_rest_and_verified_via_constant_time_hash_matching(): void
    {
        $user = $this->createUser();
        $otp = Otp::generate($user->id, 'forgot_password');

        $plainCode = $otp->plainCode();
        $this->assertNotNull($plainCode);
        $this->assertMatchesRegularExpression('/^\d{6}$/', $plainCode);
        $this->assertSame($plainCode, $otp->code);

        $rawStored = DB::table('otps')->where('id', $otp->id)->value('code');
        $this->assertIsString($rawStored);
        $this->assertTrue(Otp::isHashed($rawStored));
        $this->assertStringStartsWith(Otp::HASH_PREFIX, $rawStored);
        $this->assertSame(66, strlen($rawStored));
        $this->assertNotSame($plainCode, $rawStored);

        $reloaded = $otp->fresh();
        $this->assertNotNull($reloaded);
        $this->assertSame($rawStored, $reloaded->code);
        $this->assertNull($reloaded->plainCode());
        $this->assertTrue($reloaded->matchesCode($plainCode));

        $wrongCode = $plainCode === '000000' ? '999999' : '000000';
        $this->assertFalse($reloaded->matchesCode($wrongCode));

        $this->assertTrue(Otp::whereCode($plainCode, 'forgot_password', $user->id)->where('id', $otp->id)->exists());
        $this->assertFalse(Otp::whereCode($wrongCode, 'forgot_password', $user->id)->where('id', $otp->id)->exists());

        $otpService = app(OtpService::class);
        $this->assertFalse($otpService->verifyOtp($user->email, $wrongCode, 'forgot_password', $user->id)['success']);
        $this->assertTrue($otpService->verifyOtp($user->email, $plainCode, 'forgot_password', $user->id)['success']);
        $this->assertTrue((bool) $otp->fresh()->used);
    }

    public function test_admin_web_2fa_verification_works_with_hashed_otp_without_leaking_digest(): void
    {
        $admin = $this->createUser([
            'role' => 'admin',
            'admin_sub_role' => 'super_admin',
            'student_number' => null,
        ]);

        $otp = Otp::generate($admin->id, 'admin_login');
        $plainCode = $otp->plainCode();
        $rawStored = DB::table('otps')->where('id', $otp->id)->value('code');

        $this->assertTrue(Otp::isHashed($rawStored));

        $this->actingAs($admin)
            ->post(route('admin.2fa.verify'), ['otp' => $plainCode])
            ->assertRedirect(route('admin.dashboard'))
            ->assertSessionHas('admin_2fa_verified', true);

        $this->assertTrue((bool) $otp->fresh()->used);
    }

    public function test_scheduled_backup_verifies_replicates_to_private_s3_and_prunes_local_and_remote(): void
    {
        Storage::fake('s3');
        config(['filesystems.private_uploads_disk' => 's3']);

        $backupDir = storage_path('app/backups');
        if (!is_dir($backupDir)) {
            mkdir($backupDir, 0700, true);
        }

        $staleFilename = 'test_sec_stale_' . bin2hex(random_bytes(4)) . '.sql';
        $staleLocalPath = $backupDir . DIRECTORY_SEPARATOR . $staleFilename;
        $staleRemotePath = 'backups/' . $staleFilename;
        file_put_contents($staleLocalPath, "-- stale test snapshot\nSELECT 1;\n");
        Storage::disk('s3')->put($staleRemotePath, "-- stale remote snapshot\nSELECT 1;\n");

        $staleLog = BackupLog::create([
            'filename' => $staleFilename,
            'path' => $staleRemotePath,
            'size' => filesize($staleLocalPath),
        ]);
        DB::table('backup_logs')
            ->where('id', $staleLog->id)
            ->update(['created_at' => now()->subDays(20), 'updated_at' => now()->subDays(20)]);

        $createdLocalPath = null;
        try {
            $this->artisan('app:backup-database', [
                '--prune' => true,
                '--days' => 14,
                '--verify' => true,
                '--prefix' => 'test_sec_auto',
            ])->assertExitCode(0);

            $freshLog = BackupLog::where('filename', 'like', 'test_sec_auto_%')->latest('id')->first();
            $this->assertNotNull($freshLog);

            $createdLocalPath = $backupDir . DIRECTORY_SEPARATOR . $freshLog->filename;
            $this->assertFileExists($createdLocalPath);
            $this->assertGreaterThan(0, filesize($createdLocalPath));

            Storage::disk('s3')->assertExists('backups/' . $freshLog->filename);

            // Stale backup must be pruned from DB, local filesystem, and remote S3 disk.
            $this->assertDatabaseMissing('backup_logs', ['id' => $staleLog->id]);
            $this->assertFileDoesNotExist($staleLocalPath);
            Storage::disk('s3')->assertMissing($staleRemotePath);
        } finally {
            if ($createdLocalPath && file_exists($createdLocalPath)) {
                @unlink($createdLocalPath);
            }
            if (file_exists($staleLocalPath)) {
                @unlink($staleLocalPath);
            }
        }
    }

    public function test_scheduled_backup_failure_triggers_security_alert_to_super_admin_and_slack_webhook(): void
    {
        Cache::flush();
        Http::fake([
            'https://hooks.slack.com/*' => Http::response('ok', 200),
        ]);
        config(['security.alert_slack_webhook' => 'https://hooks.slack.com/services/T000/B000/SECURITYTEST']);

        $superAdmin = $this->createUser([
            'role' => 'admin',
            'admin_sub_role' => 'super_admin',
            'student_number' => null,
        ]);

        $this->artisan('app:backup-database', ['--prefix' => '../invalid'])
            ->assertExitCode(1);

        $this->assertDatabaseHas('notifications', [
            'user_id' => $superAdmin->id,
            'type' => 'security_alert',
        ]);

        Http::assertSent(function ($request) {
            return $request->url() === 'https://hooks.slack.com/services/T000/B000/SECURITYTEST'
                && str_contains((string) ($request->data()['text'] ?? ''), 'backup_failed');
        });
    }

    public function test_bot_protection_honeypot_blocks_automated_login_register_and_forgot_password_submissions(): void
    {
        $teacher = $this->createUser([
            'email' => 'bot.teacher@gmail.com',
            'password' => Hash::make('StrongPass#12345'),
        ]);

        // Honeypot filled via JSON POST to /login
        $this->postJson(route('login.submit'), [
            'identifier' => $teacher->email,
            'password' => 'StrongPass#12345',
            'website_hp' => 'https://spam-bot.example',
        ])->assertStatus(422)
            ->assertJsonPath('success', false)
            ->assertJsonValidationErrors('bot_verification');
        $this->assertGuest();

        // Honeypot filled via standard form POST to /login
        $this->from(route('login'))
            ->post(route('login.submit'), [
                'identifier' => $teacher->email,
                'password' => 'StrongPass#12345',
                'website_hp' => 'bot-value',
            ])->assertRedirect(route('login'))
            ->assertSessionHasErrors('bot_verification');
        $this->assertGuest();

        // Honeypot filled on /register and /forgot-password
        $this->postJson(route('register.submit'), [
            'website_hp' => 'automated-bot',
        ])->assertStatus(422)
            ->assertJsonValidationErrors('bot_verification');

        $this->postJson(route('otp.forgot.send'), [
            'identifier' => $teacher->email,
            'company_website' => 'automated-bot',
        ])->assertStatus(422)
            ->assertJsonValidationErrors('bot_verification');

        // Empty honeypot allows legitimate login through
        $this->post(route('login.submit'), [
            'identifier' => $teacher->email,
            'password' => 'StrongPass#12345',
            'website_hp' => '',
        ])->assertRedirect();
        $this->assertAuthenticatedAs($teacher);
    }

    public function test_bot_protection_turnstile_enforced_when_configured_and_csp_allows_turnstile(): void
    {
        config([
            'security.turnstile_site_key' => '1x00000000000000000000AA',
            'security.turnstile_secret_key' => '1x0000000000000000000000000000000AA',
        ]);

        $loginPage = $this->get(route('login'))->assertOk();
        $loginPage->assertSee('cf-turnstile', false);
        $loginPage->assertSee('https://challenges.cloudflare.com/turnstile/v0/api.js', false);

        $csp = (string) $loginPage->headers->get('Content-Security-Policy', '');
        $this->assertStringContainsString('https://challenges.cloudflare.com', $csp);
        $this->assertStringContainsString("frame-src 'self' https://challenges.cloudflare.com;", $csp);

        $teacher = $this->createUser([
            'email' => 'turnstile.teacher@gmail.com',
            'password' => Hash::make('StrongPass#12345'),
        ]);

        // Missing Turnstile token is rejected
        $this->postJson(route('login.submit'), [
            'identifier' => $teacher->email,
            'password' => 'StrongPass#12345',
        ])->assertStatus(422)
            ->assertJsonValidationErrors('bot_verification');
        $this->assertGuest();

        // First Turnstile verify call fails, second succeeds
        Http::fake([
            VerifyBotProtection::TURNSTILE_VERIFY_URL => Http::sequence()
                ->push(['success' => false], 200)
                ->push(['success' => true], 200),
        ]);

        // Failed Cloudflare verification is rejected
        $this->postJson(route('login.submit'), [
            'identifier' => $teacher->email,
            'password' => 'StrongPass#12345',
            'cf-turnstile-response' => 'invalid-token',
        ])->assertStatus(422)
            ->assertJsonValidationErrors('bot_verification');
        $this->assertGuest();

        // Successful Cloudflare verification allows login through
        $this->post(route('login.submit'), [
            'identifier' => $teacher->email,
            'password' => 'StrongPass#12345',
            'cf-turnstile-response' => 'valid-human-token',
        ])->assertRedirect();
        $this->assertAuthenticatedAs($teacher);
    }

    public function test_security_anomaly_alerts_fire_on_lockout_and_blocked_admin_ip_with_deduplication(): void
    {
        Cache::flush();

        $superAdmin = $this->createUser([
            'role' => 'admin',
            'admin_sub_role' => 'super_admin',
            'student_number' => null,
        ]);

        $lockout = app(AccountLockoutService::class);
        for ($i = 0; $i < AccountLockoutService::MAX_ATTEMPTS + 2; $i++) {
            $lockout->recordFailedAttempt('victim@gmail.com', '198.51.100.55');
        }

        // Deduplicated: only 1 alert persisted for this lockout scope within 15 minutes
        $lockoutAlerts = Notification::where('user_id', $superAdmin->id)
            ->where('type', 'security_alert')
            ->get();
        $this->assertCount(1, $lockoutAlerts);
        $this->assertStringContainsString('Lockout', $lockoutAlerts->first()->message);

        // Blocked admin IP also triggers a dedicated security alert
        Setting::set('admin_ip_whitelist', '203.0.113.10');
        Setting::flushCache();
        config(['app.client_ip_header' => 'CF-Connecting-IP']);

        $this->actingAs($superAdmin)
            ->withSession(['admin_2fa_verified' => true, 'admin_2fa_verified_at' => now()->timestamp])
            ->withHeaders(['CF-Connecting-IP' => '198.51.100.77'])
            ->getJson(route('admin.dashboard'))
            ->assertStatus(403);

        $ipAlert = Notification::where('user_id', $superAdmin->id)
            ->where('type', 'security_alert')
            ->where('message', 'like', '%198.51.100.77%')
            ->first();
        $this->assertNotNull($ipAlert);
    }

    public function test_cdn_assets_include_sri_hashes_and_production_configs_enforce_tls_and_encrypted_sessions(): void
    {
        $loginResponse = $this->get(route('login'))->assertOk();
        $loginHtml = $loginResponse->getContent();
        $this->assertStringContainsString('bootstrap@5.3.0/dist/css/bootstrap.min.css', $loginHtml);
        $this->assertStringContainsString('integrity="sha384-9ndCyUaIbzAi2FUVXJi0CjmCapSmO7SnpJef0486qhLnuZ2cdeRhO02iuK6FUUVM"', $loginHtml);
        $this->assertStringContainsString('crossorigin="anonymous"', $loginHtml);

        // Verify every jsDelivr stylesheet/script across all Blade views includes SHA-384 SRI + crossorigin
        $missingSri = [];
        foreach (File::allFiles(resource_path('views')) as $file) {
            if (!str_ends_with($file->getFilename(), '.blade.php')) {
                continue;
            }
            $contents = File::get($file->getPathname());
            if (preg_match_all('/<(?:link|script)\b[^>]*cdn\.jsdelivr\.net[^>]*>/i', $contents, $matches)) {
                foreach ($matches[0] as $tag) {
                    if (preg_match('/rel=["\']preconnect["\']/i', $tag)) {
                        continue;
                    }
                    if (!str_contains($tag, 'integrity="sha384-') || !str_contains($tag, 'crossorigin="anonymous"')) {
                        $missingSri[] = $file->getRelativePathname() . ': ' . $tag;
                    }
                }
            }
        }
        $this->assertSame([], $missingSri, 'Found jsDelivr tags without SHA-384 SRI: ' . implode("\n", $missingSri));

        // Verify production Render manifests enforce encrypted sessions and PostgreSQL TLS
        foreach (['render.yaml', 'render-blueprint.yaml'] as $manifest) {
            $yaml = File::get(base_path($manifest));
            $this->assertStringContainsString('SESSION_ENCRYPT', $yaml);
            $this->assertStringContainsString('DB_SSLMODE', $yaml);
            $this->assertStringContainsString('require', $yaml);
        }
    }
}
