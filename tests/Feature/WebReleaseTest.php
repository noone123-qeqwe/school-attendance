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

        $this->getJson('/pwa/version?_t=2')->assertOk()
            ->assertJsonPath('installed_version', $native['installed_version'])
            ->assertJsonPath('sw_version', $native['sw_version'])
            ->assertJsonMissingPath('apk_version_code')
            ->assertJsonMissingPath('apk_version_name')
            ->assertJsonMissingPath('apk_download_url');

        $this->getJson('/pwa/version?_apk_check=3')->assertOk()
            ->assertJsonPath('apk_version_code', $native['apk_version_code'])
            ->assertJsonPath('apk_version_name', $native['apk_version_name'])
            ->assertJsonPath('apk_download_url', $native['apk_download_url']);
    }
}
