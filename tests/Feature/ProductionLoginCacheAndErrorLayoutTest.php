<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Tests\TestCase;

class ProductionLoginCacheAndErrorLayoutTest extends TestCase
{
    use RefreshDatabase;

    private ?string $tempCacheDir = null;

    protected function tearDown(): void
    {
        if ($this->tempCacheDir !== null && File::isDirectory($this->tempCacheDir)) {
            File::deleteDirectory($this->tempCacheDir);
        }

        parent::tearDown();
    }

    /** Compiling the whole app for every scheduled task took most of the processor time of a small server. */
    public function test_background_programs_use_compiled_code_that_never_outlives_a_release(): void
    {
        $start = (string) file_get_contents(base_path('docker/start.sh'));
        $ini = parse_ini_file(base_path('docker/php-worker.ini'));
        $folder = $ini['opcache.file_cache'];

        $this->assertSame('1', $ini['opcache.enable_cli']);
        $this->assertStringContainsString('COPY docker/php-worker.ini /usr/local/etc/php/worker.d/', (string) file_get_contents(base_path('Dockerfile')));
        foreach (['schedule:work', 'queue:work'] as $program) {
            $this->assertMatchesRegularExpression('#export PHP_INI_SCAN_DIR=:/usr/local/etc/php/worker\.d; while true; do php artisan '.$program.'#', $start);
        }

        // Code does not change while the server runs, so an old copy would never be noticed.
        $this->assertStringContainsString("rm -rf {$folder}\nmkdir -m 700 {$folder}\n", $start);
        $this->assertLessThan(strpos($start, 'export PHP_INI_SCAN_DIR'), strpos($start, "rm -rf {$folder}"));
    }

    public function test_docker_entrypoint_drops_all_artisan_processes_to_www_data_and_uses_lf_endings(): void
    {
        $dockerfile = file_get_contents(base_path('Dockerfile'));
        $startScript = file_get_contents(base_path('docker/start.sh'));

        $this->assertIsString($dockerfile);
        $this->assertIsString($startScript);

        // Must use Unix LF endings so Alpine /bin/sh never fails on CRLF shebangs.
        $this->assertStringNotContainsString("\r\n", $startScript);

        // su-exec must be installed in the container image for privilege dropping.
        $this->assertMatchesRegularExpression('/apk\s+add\b[^&]*\bsu-exec\b/s', $dockerfile);

        // Runtime must set group-writable umask and drop to www-data:www-data for all Artisan workloads.
        $this->assertStringContainsString('umask 0002', $startScript);
        $this->assertStringContainsString('su-exec www-data:www-data', $startScript);
        $this->assertStringContainsString('until run_as_www_data php artisan migrate --force; do', $startScript);
        $this->assertStringContainsString('run_as_www_data php artisan optimize || true', $startScript);
        $this->assertStringContainsString('exec_as_www_data php artisan schedule:work', $startScript);
        $this->assertStringContainsString('exec_as_www_data php artisan schedule:run', $startScript);
        $this->assertStringContainsString('exec_as_www_data php artisan queue:work', $startScript);

        // Background all-in-one scheduler and queue loops must also execute under www-data
        // so root-owned file-cache shards (storage/framework/cache/data/xx/yy) are never created.
        $this->assertMatchesRegularExpression('/run_as_www_data\s+sh\s+-c\s+.*php artisan schedule:work/', $startScript);
        $this->assertMatchesRegularExpression('/run_as_www_data\s+sh\s+-c\s+.*php artisan queue:work/', $startScript);

        // No bare root invocations of schedule/queue/optimize/migrate remain.
        $this->assertDoesNotMatchRegularExpression('/^\s*(?:exec\s+)?php artisan (?:migrate|optimize|config:clear|view:clear|schedule:work|schedule:run|queue:work)\b/m', $startScript);

        // version.json commit sync runs before chown so sed -i cannot leave it root-owned.
        $sedPos = strpos($startScript, 'sed -i "s/\\"commit\\"');
        $chownVersionPos = strpos($startScript, 'chown www-data:www-data /var/www/html/version.json');
        $this->assertNotFalse($sedPos);
        $this->assertNotFalse($chownVersionPos);
        $this->assertLessThan($chownVersionPos, $sedPos);
    }

    public function test_login_with_file_cache_store_handles_failed_and_successful_attempts_without_500(): void
    {
        $this->tempCacheDir = storage_path('framework/testing/file-cache-' . bin2hex(random_bytes(6)));
        File::ensureDirectoryExists($this->tempCacheDir);

        config([
            'cache.default' => 'file',
            'cache.stores.file.path' => $this->tempCacheDir,
            'cache.stores.file.lock_path' => $this->tempCacheDir,
        ]);
        Cache::forgetDriver('file');

        $student = User::forceCreate([
            'name' => 'Ibn Kervi J. Amatos',
            'role' => 'student',
            'student_number' => '0703250',
            'email' => 'student0703250@example.com',
            'password' => Hash::make('Str0ng!Pass2026'),
            'course' => 'BSCS',
            'year_level' => 4,
            'semester' => 1,
            'section' => 'A',
            'is_active' => true,
            'student_registration_pending' => false,
            'must_change_password' => false,
        ]);

        // 1. Wrong password exercises ThrottleRequests (FileStore::add) + AccountLockoutService (FileStore::lock + put).
        $failedResponse = $this->from(route('login'))->post(route('login.submit'), [
            'identifier' => '0703250',
            'password' => 'WrongPassword123!',
            'remember' => '1',
            'website_hp' => '',
            'device_key' => 'test-device-key-0703250',
            'device_fingerprint' => 'test-device-fp-0703250',
            'device_model' => 'Windows PC',
            'device_metadata' => json_encode(['screen_res' => '1920x1080', 'cores' => 8]),
        ]);

        $failedResponse->assertRedirect(route('login'));
        $failedResponse->assertSessionHasErrors('identifier');
        $this->assertGuest();

        // 2. Valid credentials succeed cleanly through the file-backed rate limiter and device binding service.
        $successResponse = $this->from(route('login'))->post(route('login.submit'), [
            'identifier' => '0703250',
            'password' => 'Str0ng!Pass2026',
            'remember' => '1',
            'website_hp' => '',
            'device_key' => 'test-device-key-0703250',
            'device_fingerprint' => 'test-device-fp-0703250',
            'device_model' => 'Windows PC',
            'device_metadata' => json_encode(['screen_res' => '1920x1080', 'cores' => 8]),
        ]);

        $successResponse->assertRedirect(route('home'));
        $this->assertAuthenticatedAs($student);
    }

    public function test_guest_header_styles_and_dimensions_exist_in_base_stylesheet_and_layout(): void
    {
        $premiumCss = file_get_contents(public_path('css/premium.css'));
        $appLayout = file_get_contents(resource_path('views/layouts/app.blade.php'));

        $this->assertIsString($premiumCss);
        $this->assertIsString($appLayout);

        foreach ([
            '.top-header.guest',
            '.guest-header',
            '.guest-brand-link',
            '.guest-brand-crest',
            '.guest-brand-copy',
            '.guest-header-text',
            '.guest-header-sub',
            '.guest-signin-pill',
        ] as $selector) {
            $this->assertStringContainsString($selector, $premiumCss);
        }

        $this->assertMatchesRegularExpression('/\.guest-brand-crest\s*\{[^}]*width:\s*34px;[^}]*height:\s*34px;/s', $premiumCss);
        $this->assertMatchesRegularExpression('/<img[^>]*width="34"[^>]*height="34"[^>]*class="guest-brand-crest"/', $appLayout);
    }

    public function test_error_pages_render_self_contained_layout_with_constrained_crest_and_translucent_bar_meta(): void
    {
        $views = [
            ['view' => 'errors.500', 'data' => [], 'heading' => 'Something Went Wrong'],
            ['view' => 'errors.503', 'data' => [], 'heading' => 'Service Unavailable'],
            ['view' => 'errors.419', 'data' => [], 'heading' => 'Session Expired'],
            ['view' => 'errors.405', 'data' => [], 'heading' => 'Method Not Allowed'],
            ['view' => 'errors.404', 'data' => [], 'heading' => 'Page Not Found'],
            ['view' => 'errors.403', 'data' => ['exception' => new AccessDeniedHttpException('')], 'heading' => "You don't have access to this page"],
        ];

        foreach ($views as $case) {
            $html = view($case['view'], $case['data'])->render();

            $this->assertStringContainsString($case['heading'], $html);
            $this->assertStringContainsString('width="42" height="42"', $html);
            $this->assertStringContainsString('apple-mobile-web-app-status-bar-style" content="black-translucent"', $html);
            $this->assertStringContainsString('backdrop-filter:', $html);
            $this->assertStringNotContainsString('guest-brand-crest', $html);
        }

        $domainHtml = view('errors.domain', [
            'message' => 'This action could not be completed.',
            'errorCode' => 'ERR-TEST-01',
        ])->render();
        $this->assertStringContainsString('color-scheme: dark', $domainHtml);
        $this->assertStringContainsString('#130d0f', $domainHtml);
        $this->assertStringContainsString('apple-mobile-web-app-status-bar-style" content="black-translucent"', $domainHtml);
        $this->assertStringNotContainsString('color-scheme: light', $domainHtml);
        $this->assertStringContainsString('ERR-TEST-01', $domainHtml);
    }

    public function test_method_not_allowed_renders_branded_page_redirects_get_logout_and_blocks_non_get_intended_redirects(): void
    {
        config(['app.debug' => false]);

        $webResponse = $this->get('/settings/update');
        $webResponse->assertStatus(405);
        $this->assertStringContainsString('POST', (string) $webResponse->headers->get('Allow'));
        $webResponse->assertSee('Method Not Allowed', false);
        $webResponse->assertSee('Return to App', false);
        $webResponse->assertSee(route('home'), false);
        $webResponse->assertDontSee('Oops! An Error Occurred', false);

        $jsonResponse = $this->getJson('/settings/update');
        $jsonResponse->assertStatus(405);
        $this->assertStringContainsString('POST', (string) $jsonResponse->headers->get('Allow'));
        $jsonResponse->assertJsonStructure(['message']);

        $student = User::forceCreate([
            'name' => 'Test Student',
            'role' => 'student',
            'student_number' => '0703251',
            'email' => 'student0703251@example.com',
            'password' => Hash::make('Str0ng!Pass2026'),
            'course' => 'BSCS',
            'year_level' => 4,
            'semester' => 1,
            'section' => 'A',
            'is_active' => true,
            'student_registration_pending' => false,
            'must_change_password' => false,
        ]);

        $intendedLoginResponse = $this->withSession(['url.intended' => url('/settings/update')])
            ->post(route('login.submit'), [
                'identifier' => '0703251',
                'password' => 'Str0ng!Pass2026',
                'remember' => '1',
                'website_hp' => '',
                'device_key' => 'test-device-key-0703251',
                'device_fingerprint' => 'test-device-fp-0703251',
                'device_model' => 'Windows PC',
                'device_metadata' => json_encode(['screen_res' => '1920x1080', 'cores' => 8]),
            ]);

        $intendedLoginResponse->assertRedirect(route('home'));
        $this->assertAuthenticatedAs($student);

        $logoutGetResponse = $this->actingAs($student)->get('/logout');
        $logoutGetResponse->assertRedirect(route('home'));
        $this->assertAuthenticatedAs($student);

        $originalRequest = $this->app->make('request');
        try {
            $postRequest = \Illuminate\Http\Request::create(url('/settings/update'), 'POST');
            $this->app->instance('request', $postRequest);

            $html500 = view('errors.500')->render();
            $this->assertStringContainsString('Return to App', $html500);
            $this->assertStringContainsString('href="' . route('home') . '"', $html500);
            $this->assertStringNotContainsString('href=""', $html500);
        } finally {
            $this->app->instance('request', $originalRequest);
        }
    }
}
