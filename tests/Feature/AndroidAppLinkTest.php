<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsClasses;
use Tests\TestCase;

/** Phones on the browser version can reach the Android app from Settings, even with the shortcut installed. */
class AndroidAppLinkTest extends TestCase
{
    use BuildsClasses;
    use RefreshDatabase;

    private const CHROME = 'Mozilla/5.0 (Linux; Android 10; K) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/143.0.0.0 Mobile Safari/537.36';

    private function settings(string $agent): string
    {
        $this->actingAs($this->makeUser('student'))
            ->withSession(['device_usage' => ['mode' => 'personal', 'authenticated_at' => now()->timestamp, 'last_activity' => now()->timestamp]]);

        return (string) $this->withHeader('User-Agent', $agent)->get(route('settings'))->assertOk()->getContent();
    }

    public function test_an_android_browser_gets_a_plain_download_link(): void
    {
        $html = $this->settings(self::CHROME);
        $this->assertStringContainsString('id="androidAppCard"', $html);
        $this->assertMatchesRegularExpression('#<a href="/download/apk" download#', $html);
    }

    public function test_the_installed_app_does_not_get_it(): void
    {
        $this->assertStringNotContainsString('androidAppCard', $this->settings(self::CHROME . ' SmartAttendanceApp/9.1.28 (Android Native)'));
    }

    public function test_a_computer_does_not_get_it(): void
    {
        $this->assertStringNotContainsString('androidAppCard', $this->settings('Mozilla/5.0 (Windows NT 10.0; Win64; x64) Chrome/143.0.0.0'));
    }

    public function test_new_people_can_get_the_app_before_signing_in(): void
    {
        $mobileAgents = [
            'android phone' => self::CHROME,
            'android tablet' => 'Mozilla/5.0 (Linux; Android 13; SM-X200) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/143.0.0.0 Safari/537.36',
            'iphone' => 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.0 Mobile/15E148 Safari/604.1',
        ];

        foreach (['login', 'register'] as $page) {
            foreach ($mobileAgents as $device => $agent) {
                $html = (string) $this->withHeader('User-Agent', $agent)->get(route($page))->assertOk()->getContent();
                $this->assertMatchesRegularExpression('#<a href="/download/apk" class="pwa-install-trigger" download><i class="bi bi-download" aria-hidden="true"[^>]*></i>Get the app</a>#', $html, "$page ($device)");
            }

            $app = (string) $this->withHeader('User-Agent', self::CHROME . ' SmartAttendanceApp/9.1.28 (Android Native)')->get(route($page))->assertOk()->getContent();
            $this->assertStringNotContainsString('smartAppDownloadRow', $app, $page);
        }
    }

    public function test_desktop_browsers_do_not_get_the_app_link_before_signing_in(): void
    {
        $desktopAgents = [
            'windows' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/143.0.0.0 Safari/537.36',
            'macos' => 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.0 Safari/605.1.15',
            'linux' => 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/143.0.0.0 Safari/537.36',
        ];

        foreach (['login', 'register'] as $page) {
            foreach ($desktopAgents as $platform => $agent) {
                $html = (string) $this->withHeader('User-Agent', $agent)->get(route($page))->assertOk()->getContent();
                $this->assertStringNotContainsString('smartAppDownloadRow', $html, "$page ($platform)");
                $this->assertStringNotContainsString('Get the app', $html, "$page ($platform)");
            }
        }
    }

    public function test_no_download_window_is_on_the_page(): void
    {
        foreach (['intro', 'login', 'register'] as $page) {
            $html = (string) $this->withHeader('User-Agent', self::CHROME)->get(route($page))->assertOk()->getContent();
            $this->assertStringNotContainsString('pwaInstallBanner', $html, $page);
            $this->assertStringNotContainsString('pwaIosModal', $html, $page);
        }
    }

    public function test_other_roles_get_it_from_the_shared_device_settings(): void
    {
        $this->app['request']->headers->set('User-Agent', self::CHROME);
        $html = view('partials.device-usage-settings')->render();
        $this->assertStringContainsString('Download Android app', $html);
        $this->assertStringContainsString('Manage devices', $html);
    }
}
