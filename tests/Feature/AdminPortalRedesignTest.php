<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\Holiday;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class AdminPortalRedesignTest extends TestCase
{
    use RefreshDatabase;

    private function createAdmin(string $subRole = 'super_admin'): User
    {
        return User::forceCreate([
            'name' => 'Admin Redesign ' . ucfirst($subRole),
            'employee_id' => 'ADM-RD-' . uniqid(),
            'course' => 'ADMIN',
            'year_level' => '1',
            'semester' => '1',
            'email' => 'admin.redesign.' . uniqid() . '@example.test',
            'password' => Hash::make('StrongPass#12345'),
            'role' => 'admin',
            'admin_sub_role' => $subRole,
            'is_active' => true,
        ]);
    }

    public function test_admin_shell_renders_hardened_dark_oxblood_workspace_and_dashboard_sections(): void
    {
        $admin = $this->createAdmin('super_admin');

        $html = $this->actingAs($admin)
            ->withSession(['admin_2fa_verified' => true])
            ->get(route('admin.dashboard'))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('data-admin-theme="dark"', $html);
        $this->assertStringNotContainsString('Light Porcelain', $html);
        $this->assertStringNotContainsString('data-theme-choice="light"', $html);
        $this->assertStringContainsString('css/admin-frontend.css', $html);
        $this->assertStringContainsString('js/admin-frontend.js', $html);
        $this->assertStringContainsString('js/gps-sampler.js', $html);
        $this->assertStringContainsString('class="af-skip-link"', $html);
        $this->assertStringContainsString('bootstrap@5.3.0', $html);
        $this->assertStringContainsString('bootstrap-icons@1.11.1', $html);
        $this->assertSame(1, substr_count($html, 'name="csrf-token"'), 'CSRF meta tag must not be duplicated.');
        $this->assertStringContainsString('id="sidebar"', $html);
        $this->assertStringContainsString('id="adminSidebarLinks"', $html);
        $this->assertStringContainsString('id="mobileBottomNav"', $html);
        $this->assertStringContainsString('id="moreSheet"', $html);
        $this->assertStringContainsString('id="afMobileAccountModal"', $html);
        $this->assertStringContainsString('id="afConfirmModal"', $html);
        $this->assertStringContainsString('af-mobile-search-btn', $html);
        $this->assertStringContainsString('>Dashboard</h1>', $html);
        $this->assertStringContainsString('Active students', $html);
        $this->assertStringContainsString('Today\'s attendance', $html);
        $this->assertStringContainsString('Pending reviews', $html);
        $this->assertStringContainsString('Quick admin actions', $html);
        $this->assertStringContainsString('Attendance by Year Level', $html);
        $this->assertStringContainsString('Attendance trend', $html);
        $this->assertStringContainsString('afAttendanceRange', $html);
        $this->assertStringContainsString('Live QR sessions', $html);
        $this->assertStringContainsString('Recent teacher excuses', $html);
        $this->assertStringContainsString('Audit log and backup status', $html);

        // Notification dropdown must be mounted outside .af-topbar to prevent backdrop-filter trapping on mobile.
        $headerClosePos = strpos($html, '</header>');
        $notifDropdownPos = strpos($html, 'id="afNotifDropdown"');
        $this->assertNotFalse($headerClosePos);
        $this->assertNotFalse($notifDropdownPos);
        $this->assertGreaterThan($headerClosePos, $notifDropdownPos);

        // Verify Dark Oxblood-only CSS tokens, mobile stacked tables, touch targets, keyboard & reduced-motion support.
        $css = file_get_contents(public_path('css/admin-frontend.css'));
        $this->assertIsString($css);
        $this->assertStringNotContainsString('[data-admin-theme="light"]', $css);
        $this->assertStringContainsString('table.admin-record-table', $css);
        $this->assertStringContainsString('attr(data-label)', $css);
        $this->assertStringContainsString('@media (pointer: coarse)', $css);
        $this->assertStringContainsString('@media (prefers-reduced-motion: reduce)', $css);
        $this->assertStringContainsString('env(safe-area-inset-top', $css);
        $this->assertStringContainsString('body.af-keyboard-open .af-bottom-nav', $css);
        $this->assertStringContainsString('#cmdPaletteOverlay .cmd-palette', $css);
    }

    public function test_admin_profile_settings_calendar_and_maintenance_drop_light_theme_and_duplicates(): void
    {
        $admin = $this->createAdmin('super_admin');
        Holiday::create([
            'date' => now()->addMonth()->startOfMonth()->addDays(4)->toDateString(),
            'name' => 'Faculty Planning Day',
            'description' => 'School offices remain open.',
            'type' => 'school',
            'is_active' => true,
            'created_by' => $admin->id,
        ]);

        $profileHtml = $this->actingAs($admin)
            ->withSession(['admin_2fa_verified' => true])
            ->get(route('admin.profile'))
            ->assertOk()
            ->getContent();
        $this->assertStringNotContainsString('Light Porcelain', $profileHtml);
        $this->assertStringNotContainsString('data-theme-choice="light"', $profileHtml);
        $this->assertStringContainsString('Administrator', $profileHtml);
        $this->assertStringNotContainsString('Super Admin', $profileHtml);
        $this->assertStringContainsString('css/profile-photo-manager.css', $profileHtml);
        $this->assertSame(1, preg_match_all('/<h1\b/', $profileHtml), 'Profile should have exactly one <h1>.');

        $settingsHtml = $this->actingAs($admin)
            ->withSession(['admin_2fa_verified' => true])
            ->get(route('admin.settings'))
            ->assertOk()
            ->getContent();
        $this->assertStringNotContainsString('Portal Appearance', $settingsHtml);
        $this->assertStringNotContainsString('Light Porcelain', $settingsHtml);
        $this->assertStringNotContainsString('data-theme-choice="light"', $settingsHtml);
        $this->assertSame(1, preg_match_all('/<h1\b/', $settingsHtml), 'Settings should have exactly one <h1>.');

        $calendarHtml = $this->actingAs($admin)
            ->withSession(['admin_2fa_verified' => true])
            ->get(route('admin.calendar'))
            ->assertOk()
            ->getContent();
        $this->assertStringContainsString('School Calendar', $calendarHtml);
        // The stat boxes only repeated the numbers in the filters, so they are gone.
        $this->assertStringNotContainsString('af-cal-overview', $calendarHtml);
        $this->assertStringContainsString('af-cal-board', $calendarHtml);
        $this->assertStringContainsString('af-cal-agenda', $calendarHtml);
        $this->assertStringContainsString('af-cal-filterbar', $calendarHtml);
        $this->assertStringContainsString('data-hcal-filter="holiday"', $calendarHtml);
        $this->assertStringContainsString('data-hcal-filter="school_event"', $calendarHtml);
        $this->assertStringContainsString('data-hcal-filter="announcement"', $calendarHtml);
        $this->assertStringContainsString('function applyHcalFilter(category)', $calendarHtml);
        $this->assertStringContainsString('aria-live="polite">Showing all', $calendarHtml);
        $this->assertStringContainsString('Faculty Planning Day', $calendarHtml);
        $this->assertStringContainsString('hcal_year=', $calendarHtml);
        $this->assertStringContainsString('aria-label="Monthly calendar"', $calendarHtml);
        $this->assertStringContainsString('id="hcalModalOverlay"', $calendarHtml);
        $this->assertStringContainsString('id="hcalDetailsModalOverlay"', $calendarHtml);
        $this->assertStringContainsString('aria-current="date"', $calendarHtml);
        $this->assertStringContainsString('class="af-cal-today-pill"', $calendarHtml);
        $this->assertMatchesRegularExpression('/class="af-cal-nav-today ac-today"[^>]*aria-disabled="true">Today</', $calendarHtml);
        $this->assertSame(1, preg_match_all('/<h1\b/', $calendarHtml), 'Calendar should have exactly one <h1>.');

        $holidayDate = now()->addMonth()->startOfMonth()->addDays(4);
        $holidayMonthHtml = $this->actingAs($admin)
            ->withSession(['admin_2fa_verified' => true])
            ->get(route('admin.calendar', ['hcal_year' => $holidayDate->year, 'hcal_month' => $holidayDate->month]))
            ->assertOk()
            ->getContent();
        $this->assertStringContainsString('data-hcal-item-category="holiday"', $holidayMonthHtml);
        $this->assertStringContainsString('data-hcal-category-counts=', $holidayMonthHtml);
        $this->assertStringContainsString('aria-label="Filter calendar by item type"', $holidayMonthHtml);

        $maintenanceHtml = $this->actingAs($admin)
            ->withSession(['admin_2fa_verified' => true])
            ->get(route('admin.system-update.index'))
            ->assertOk()
            ->getContent();
        $this->assertStringContainsString('css/admin-system-update.css', $maintenanceHtml);
        $this->assertSame(1, preg_match_all('/<h1\b/', $maintenanceHtml), 'System maintenance should have exactly one <h1>.');

        // Legacy dead CSS files are removed; Admin sidebar now delegates to shared Student-spec partials.
        $this->assertFileDoesNotExist(public_path('css/admin-theme.css'));
        $this->assertFileDoesNotExist(public_path('css/admin-simple.css'));
        $this->assertFileDoesNotExist(public_path('css/admin-portal-redesign.css'));
        $this->assertFileDoesNotExist(public_path('css/admin-saas.css'));
        $adminSidebarSource = file_get_contents(resource_path('views/layouts/sidebars/admin.blade.php'));
        $this->assertIsString($adminSidebarSource);
        $this->assertStringContainsString('layouts.sidebars.partials.brand-header', $adminSidebarSource);
        $this->assertStringContainsString('layouts.sidebars.partials.nav-items', $adminSidebarSource);
        $this->assertStringNotContainsString('sidebar-subtitle', $adminSidebarSource);
    }

    public function test_admin_2fa_and_password_gates_render_in_isolated_dark_oxblood_gate_mode(): void
    {
        $admin = $this->createAdmin('super_admin');

        $html = $this->actingAs($admin)
            ->get(route('admin.2fa.form'))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('data-admin-theme="dark"', $html);
        $this->assertStringContainsString('af-gate-mode', $html);
        $this->assertStringContainsString('css/admin-frontend.css', $html);
        $this->assertStringNotContainsString('id="sidebar"', $html);
        $this->assertStringNotContainsString('id="adminSidebarLinks"', $html);
        $this->assertStringNotContainsString('id="topHeader"', $html);
        $this->assertStringNotContainsString('id="mobileBottomNav"', $html);

        $admin->forceFill(['must_change_password' => true])->save();
        $pwHtml = $this->actingAs($admin)
            ->withSession(['admin_2fa_verified' => true])
            ->get(route('password.change.form'))
            ->assertOk()
            ->getContent();
        $this->assertStringContainsString('af-gate-card', $pwHtml);
        $this->assertStringNotContainsString('id="sidebar"', $pwHtml);
    }

    public function test_admin_frontend_link_reset_preserves_skip_link_contrast_and_2fa_never_flashes_hashed_otp(): void
    {
        $adminCss = file_get_contents(public_path('css/admin-frontend.css'));
        $this->assertIsString($adminCss);
        $this->assertStringContainsString(':where(body.af-body) a {', $adminCss);
        $this->assertDoesNotMatchRegularExpression('/(?<!:where\()body\.af-body\s+a\s*\{/', $adminCss);
        $this->assertMatchesRegularExpression('/\.af-gate-dev-code\s*\{[^}]*overflow-wrap:\s*anywhere;/s', $adminCss);

        $studentCss = file_get_contents(public_path('css/student-frontend.css'));
        $this->assertIsString($studentCss);
        $this->assertStringContainsString('--sf-hover:', $studentCss);

        $admin = $this->createAdmin('super_admin');
        \App\Models\Otp::create([
            'user_id' => $admin->id,
            'email' => $admin->email,
            'code' => '654321',
            'purpose' => 'admin_login',
            'expires_at' => now()->addMinutes(10),
        ]);

        $html = $this->actingAs($admin)
            ->get(route('admin.2fa.form'))
            ->assertOk()
            ->getContent();

        $this->assertDoesNotMatchRegularExpression('/adminDevOtpCode[^>]*>\s*h:[0-9a-f]{64}/i', $html);
        $this->assertDoesNotMatchRegularExpression('/data-autofill-otp="h:[0-9a-f]{64}"/i', $html);
    }
}
