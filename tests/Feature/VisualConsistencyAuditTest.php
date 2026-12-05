<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class VisualConsistencyAuditTest extends TestCase
{
    use RefreshDatabase;

    private function createUser(string $role, array $overrides = []): User
    {
        return User::forceCreate(array_merge([
            'name' => ucfirst($role) . ' Visual Audit User',
            'student_number' => $role === 'student' ? '2026-VIS-1' : null,
            'employee_id' => $role !== 'student' ? strtoupper($role) . '-VIS-1' : null,
            'course' => $role === 'student' ? 'BSCS' : 'FACULTY',
            'year_level' => '1',
            'semester' => '1',
            'email' => $role . '.visual@example.test',
            'password' => Hash::make('StrongPass#12345'),
            'role' => $role,
            'is_active' => true,
        ], $overrides));
    }

    public function test_header_avatar_triggers_render_without_rectangular_box_wrappers(): void
    {
        $student = $this->createUser('student');

        $homeHtml = $this->actingAs($student)->get(route('home'))->assertOk()->getContent();
        $this->assertStringContainsString('id="sfMobileAvatarBtn"', $homeHtml);
        $this->assertStringContainsString('class="sf-avatar"', $homeHtml);
        $this->assertStringContainsString('class="sf-brand-logo"', $homeHtml);
        $this->assertStringNotContainsString('header-avatar-pill', $homeHtml);

        $settingsHtml = $this->actingAs($student)->get(route('settings'))->assertOk()->getContent();
        $this->assertStringContainsString('id="sfMobileAvatarBtn"', $settingsHtml);
        $this->assertStringContainsString('class="sf-brand-logo"', $settingsHtml);

        $mobileHomeHtml = $this->actingAs($student)->followingRedirects()->get(route('mobile.home'))->assertOk()->getContent();
        $this->assertStringContainsString('id="sfMobileAvatarBtn"', $mobileHomeHtml);
        $this->assertStringContainsString('class="sf-avatar"', $mobileHomeHtml);
        $this->assertStringNotContainsString('header-avatar-pill', $mobileHomeHtml);
    }

    public function test_login_page_renders_glass_logo_without_decorative_ring(): void
    {
        $loginHtml = $this->get(route('login'))->assertOk()->getContent();
        $this->assertStringContainsString('glass-logo', $loginHtml);
    }

    public function test_shared_stylesheets_strip_redundant_avatar_logo_and_icon_containers(): void
    {
        $mobileCss = file_get_contents(public_path('css/mobile-enterprise.css'));
        $modernCss = file_get_contents(public_path('css/system-ui-modern.css'));
        $premiumCss = file_get_contents(public_path('css/premium.css'));
        $adminFrontendCss = file_get_contents(public_path('css/admin-frontend.css'));
        $loginCss = file_get_contents(public_path('css/auth-login.css'));
        $settingsCss = file_get_contents(public_path('css/settings-page.css'));

        foreach ([
            $mobileCss,
            $modernCss,
            $premiumCss,
            $adminFrontendCss,
            $loginCss,
            $settingsCss,
        ] as $css) {
            $this->assertIsString($css);
        }

        // Mobile header trigger preserves 40x40 invisible circular hit target around circular avatar.
        $this->assertStringContainsString('.header-right .header-account-trigger', $mobileCss);
        $this->assertStringContainsString('.header-right .header-account-trigger:not(:focus-visible)', $mobileCss);

        // Mobile app header avoids 12px border-radius clipping on avatar trigger, and removes boxed nav/setting icon chrome.
        $this->assertStringContainsString('.header-btn-right:not(.header-avatar-pill)', $modernCss);
        $this->assertStringContainsString('.mobile-app-layout .header-btn-right.header-avatar-pill', $modernCss);
        $this->assertStringContainsString('body.student-portal .sidebar .nav-link > i', $modernCss);

        // School crests stay borderless without artificial rings or tilted hover transforms.
        $this->assertMatchesRegularExpression('/\.sidebar-logo\s*\{[^}]*border:\s*none;/s', $premiumCss);
        $this->assertDoesNotMatchRegularExpression('/\.sidebar-logo:hover\s*\{[^}]*rotate/s', $premiumCss);
        $this->assertStringContainsString('.af-brand-logo', $adminFrontendCss);
        $this->assertFileDoesNotExist(public_path('css/admin-theme.css'));
        $this->assertMatchesRegularExpression('/\.glass-logo\s*\{[^}]*border:\s*none;[^}]*box-shadow:\s*none;/s', $loginCss);

        // Student frontend stylesheet preserves borderless crest, circular avatars, and clean mobile trigger.
        $studentFrontendCss = file_get_contents(public_path('css/student-frontend.css'));
        $this->assertIsString($studentFrontendCss);
        $this->assertStringContainsString('.sf-brand-logo', $studentFrontendCss);
        $this->assertStringContainsString('.sf-avatar', $studentFrontendCss);
        $this->assertStringContainsString('.sf-mobile-avatar-btn', $studentFrontendCss);

        // Non-student settings icon containers drop nested frame/bevel boxes.
        $this->assertMatchesRegularExpression('/\.sc-icon\s*\{[^}]*border:\s*none;/s', $settingsCss);
        $this->assertMatchesRegularExpression('/\.sec-card-icon\s*\{[^}]*border:\s*none\s*!important;/s', $settingsCss);
    }
}
