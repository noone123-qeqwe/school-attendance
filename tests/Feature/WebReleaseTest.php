<?php

namespace Tests\Feature;

use App\Services\VersionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

class WebReleaseTest extends TestCase
{
    use RefreshDatabase;

    public function test_publishing_a_web_release_writes_only_web_version_files(): void
    {
        $service = new class extends VersionService {
            public function publishTestFiles(): void
            {
                $this->syncVersionToDiskFiles('10.0.1', ['version' => '10.0.1']);
            }
        };

        $writes = [];
        File::shouldReceive('exists')->andReturn(true);
        File::shouldReceive('get')->andReturn('{"version":"10.0.0"}');
        File::shouldReceive('put')->andReturnUsing(function ($path, $data) use (&$writes) {
            $writes[$path] = $data;

            return strlen($data);
        });

        $service->publishTestFiles();
        $this->assertSame([
            base_path('version.json'), base_path('package.json'), public_path('manifest.json'),
        ], array_keys($writes));
        foreach ($writes as $contents) {
            $this->assertSame('10.0.1', json_decode($contents, true)['version']);
        }
    }

    public function test_cached_web_checks_do_not_offer_an_apk_but_native_checks_keep_the_release(): void
    {
        $native = $this->getJson('/pwa/version?_apk_check=1')->assertOk()->json();
        $this->assertGreaterThan(0, $native['apk_version_code']);
        $this->assertSame(url('/download/apk'), $native['apk_download_url']);
        $this->assertNotEmpty($native['apk_sha256']);
        $this->assertGreaterThan(0, $native['apk_size_bytes']);

        $this->getJson('/pwa/version?_t=2')->assertOk()
            ->assertJsonPath('installed_version', $native['installed_version'])
            ->assertJsonPath('sw_version', $native['sw_version'])
            ->assertJsonMissingPath('apk_version_code')
            ->assertJsonMissingPath('apk_version_name')
            ->assertJsonMissingPath('apk_download_url')
            ->assertJsonMissingPath('apk_sha256')
            ->assertJsonMissingPath('apk_size_bytes');

        $this->getJson('/pwa/version?_apk_check=3')->assertOk()
            ->assertJsonPath('apk_version_code', $native['apk_version_code'])
            ->assertJsonPath('apk_version_name', $native['apk_version_name'])
            ->assertJsonPath('apk_download_url', $native['apk_download_url']);
    }

    public function test_centralized_release_manifest_includes_platforms_priority_and_compatibility(): void
    {
        $androidCheck = $this->getJson('/pwa/version?_apk_check=1&platform=android&v_code=1')->assertOk()->json();

        $this->assertArrayHasKey('release_id', $androidCheck);
        $this->assertContains($androidCheck['priority'], ['minor', 'major', 'critical']);
        $this->assertArrayHasKey('platforms', $androidCheck);
        $this->assertArrayHasKey('web', $androidCheck['platforms']);
        $this->assertArrayHasKey('pwa', $androidCheck['platforms']);
        $this->assertArrayHasKey('android', $androidCheck['platforms']);
        $this->assertArrayHasKey('desktop', $androidCheck['platforms']);
        $this->assertSame('android', $androidCheck['compatibility']['platform']);
        $this->assertTrue($androidCheck['compatibility']['native_update_available']);

        $desktopCheck = $this->getJson('/pwa/version?_t=1&platform=desktop&cv=1.0.0')->assertOk()->json();
        $this->assertSame('desktop', $desktopCheck['compatibility']['platform']);
        $this->assertTrue($desktopCheck['compatibility']['native_update_available']);
    }

    public function test_version_endpoints_support_etag_and_304_not_modified(): void
    {
        $pwaResp = $this->getJson('/pwa/version?_t=1')->assertOk();
        $pwaEtag = $pwaResp->headers->get('ETag');
        $this->assertNotEmpty($pwaEtag);

        $this->withHeader('If-None-Match', $pwaEtag)
            ->get('/pwa/version?_t=1')
            ->assertStatus(304);

        $apiResp = $this->getJson('/api/version')->assertOk();
        $apiEtag = $apiResp->headers->get('ETag');
        $this->assertNotEmpty($apiEtag);
        $apiData = $apiResp->json();
        $this->assertArrayNotHasKey('environment', $apiData);
        $this->assertArrayNotHasKey('commit', $apiData);
        $this->assertArrayNotHasKey('database_version', $apiData);

        $this->withHeader('If-None-Match', $apiEtag)
            ->get('/api/version')
            ->assertStatus(304);
    }

    public function test_apk_download_supports_range_requests_and_sha256_headers(): void
    {
        $apkPath = public_path('downloads/SmartAttendance.apk');
        $this->assertFileExists($apkPath);
        $expectedSha = hash_file('sha256', $apkPath);

        $headOrFull = $this->get('/download/apk')->assertOk();
        $this->assertSame('bytes', $headOrFull->headers->get('Accept-Ranges'));
        $this->assertSame($expectedSha, $headOrFull->headers->get('X-Content-SHA256'));
        $this->assertNotEmpty($headOrFull->headers->get('ETag'));

        $partial = $this->withHeader('Range', 'bytes=0-63')->get('/download/apk');
        $partial->assertStatus(206);
        $this->assertSame(64, strlen($partial->streamedContent()));
    }

    public function test_create_release_preserves_native_platforms_and_sets_priority(): void
    {
        $filesToBackup = [
            base_path('version.json'),
            base_path('package.json'),
            public_path('manifest.json'),
            public_path('sw.js'),
        ];
        $backups = [];
        foreach ($filesToBackup as $path) {
            $backups[$path] = file_get_contents($path);
        }

        try {
            $service = app(VersionService::class);
            $before = json_decode($backups[base_path('version.json')], true);

            $release = $service->createRelease(
                'minor',
                null,
                true,
                'announcement',
                'major',
                null,
                'Major attendance workflow enhancement',
                ['Faster offline sync']
            );

            $this->assertSame('major', $release['update']['priority']);
            $this->assertSame('announcement', $release['update']['mode']);
            $this->assertSame(['Faster offline sync'], $release['update']['notes']);
            $this->assertSame($before['platforms']['android'], $release['platforms']['android']);
            $this->assertSame($before['platforms']['desktop'], $release['platforms']['desktop']);
        } finally {
            foreach ($backups as $path => $content) {
                file_put_contents($path, $content);
            }
            app(VersionService::class)->refresh();
        }
    }

    public function test_settings_views_include_unified_app_updates_widget_without_legacy_duplicates(): void
    {
        $loginBlade = file_get_contents(resource_path('views/auth/login.blade.php')) ?: '';
        $adminSettingsBlade = file_get_contents(resource_path('views/admin/settings.blade.php')) ?: '';
        $teacherProfileBlade = file_get_contents(resource_path('views/teacher/profile.blade.php')) ?: '';
        $parentProfileBlade = file_get_contents(resource_path('views/parent/profile.blade.php')) ?: '';
        $studentSettingsBlade = file_get_contents(resource_path('views/student/settings-content.blade.php')) ?: '';
        $settingsBlade = file_get_contents(resource_path('views/settings.blade.php')) ?: '';
        $updatesCardBlade = file_get_contents(resource_path('views/partials/app-updates-card.blade.php')) ?: '';

        $this->assertStringNotContainsString('smart_attendance_pwa', $loginBlade);
        $this->assertStringNotContainsString('checkAdminUpdates', $adminSettingsBlade);
        $this->assertStringContainsString('data-app-updates-widget', $updatesCardBlade);
        $this->assertStringContainsString("partials.app-updates-card", $adminSettingsBlade);
        $this->assertStringContainsString("partials.app-updates-card", $teacherProfileBlade);
        $this->assertStringContainsString("partials.app-updates-card", $parentProfileBlade);
        $this->assertStringContainsString("partials.app-updates-card", $studentSettingsBlade);
        $this->assertStringContainsString("partials.app-updates-card", $settingsBlade);
    }

    public function test_the_updates_card_shows_only_the_two_versions_with_their_dates(): void
    {
        config(['version.release_date' => '2026-12-29', 'changelog.installed_version' => '9.1.301', 'changelog.default_version' => '9.1.301']);
        $card = fn (): string => trim((string) preg_replace('/\s+/', ' ', strip_tags(view('partials.app-updates-card')->render())));

        $this->assertStringContainsString('App version v9.1.301 · Dec 29, 2026 New version v9.1.301 · Dec 29, 2026', $card());
        $this->assertStringNotContainsString('Last Update Check', $card());
        $this->assertStringNotContainsString('Last Successful Update', $card());

        // The stored date belongs to the newest version only.
        config(['changelog.installed_version' => '9.1.300']);
        $this->assertStringContainsString('App version v9.1.300 New version v9.1.301 · Dec 29, 2026', $card());
    }

    public function test_the_last_part_of_the_version_stays_short(): void
    {
        $folder = storage_path('framework/testing/version-' . uniqid());
        File::ensureDirectoryExists($folder . '/scripts');
        File::copy(base_path('scripts/version-bump.php'), $folder . '/scripts/version-bump.php');

        try {
            foreach (['9.1.356' => '9.2.0', '9.2.0' => '9.2.1', '9.2.98' => '9.2.99', '9.2.99' => '9.3.0'] as $from => $to) {
                $this->assertSame($to, app(VersionService::class)->incrementVersion($from));
                $this->assertTrue(version_compare($to, $from, '>'));

                File::put($folder . '/version.json', json_encode(['version' => $from]));
                exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($folder . '/scripts/version-bump.php'), $output, $code);
                $this->assertSame(0, $code);
                $this->assertSame($to, json_decode(File::get($folder . '/version.json'), true)['version']);
            }
        } finally {
            File::deleteDirectory($folder);
        }
    }

    public function test_a_release_is_dated_with_the_day_at_the_school(): void
    {
        $script = file_get_contents(base_path('scripts/version-bump.php')) ?: '';

        $this->assertLessThan(strpos($script, "date('Y"), strpos($script, "date_default_timezone_set('Asia/Manila')"));
    }
}
