<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class AdminPortalRedesignTest extends TestCase
{
    use RefreshDatabase;

    private function createAdmin(string $subRole = 'super_admin'): User
    {
        return User::create([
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

    public function test_admin_shell_renders_equalized_oxblood_porcelain_workspace_and_dashboard_sections(): void
    {
        $admin = $this->createAdmin('super_admin');

        $html = $this->actingAs($admin)
            ->withSession(['admin_2fa_verified' => true])
            ->get(route('admin.dashboard'))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('data-admin-theme="dark"', $html);
        $this->assertStringContainsString('css/admin-frontend.css', $html);
        $this->assertStringContainsString('js/admin-frontend.js', $html);
        $this->assertStringContainsString('id="sidebar"', $html);
        $this->assertStringContainsString('id="adminSidebarLinks"', $html);
        $this->assertStringContainsString('id="mobileBottomNav"', $html);
        $this->assertStringContainsString('id="moreSheet"', $html);
        $this->assertStringContainsString('id="afMobileAccountModal"', $html);
        $this->assertStringContainsString('School Operations', $html);
        $this->assertStringContainsString('Attendance by Year Level', $html);
        $this->assertStringContainsString('Attendance trend', $html);
        $this->assertStringContainsString('Live QR sessions', $html);
        $this->assertStringContainsString('Absent &amp; Excused Teachers', $html);
        $this->assertStringContainsString('System Health &amp; Recent Audit', $html);
    }

    public function test_admin_profile_settings_and_calendar_support_theme_switching_and_modern_ui(): void
    {
        $admin = $this->createAdmin('super_admin');

        $profileHtml = $this->actingAs($admin)
            ->withSession(['admin_2fa_verified' => true])
            ->get(route('admin.profile'))
            ->assertOk()
            ->getContent();
        $this->assertStringContainsString('data-theme-choice="dark"', $profileHtml);
        $this->assertStringContainsString('data-theme-choice="light"', $profileHtml);
        $this->assertStringContainsString('Dark Oxblood', $profileHtml);
        $this->assertStringContainsString('Light Porcelain', $profileHtml);

        $settingsHtml = $this->actingAs($admin)
            ->withSession(['admin_2fa_verified' => true])
            ->get(route('admin.settings'))
            ->assertOk()
            ->getContent();
        $this->assertStringContainsString('Portal Appearance', $settingsHtml);
        $this->assertStringContainsString('data-theme-choice="light"', $settingsHtml);

        $calendarHtml = $this->actingAs($admin)
            ->withSession(['admin_2fa_verified' => true])
            ->get(route('admin.calendar'))
            ->assertOk()
            ->getContent();
        $this->assertStringContainsString('af-cal-board', $calendarHtml);
        $this->assertStringContainsString('id="hcalModalOverlay"', $calendarHtml);
        $this->assertStringContainsString('id="hcalDetailsModalOverlay"', $calendarHtml);
    }

    public function test_admin_2fa_gate_stays_isolated_outside_admin_workspace_shell(): void
    {
        $admin = $this->createAdmin('super_admin');

        $response = $this->actingAs($admin)
            ->get(route('admin.2fa.form'))
            ->assertOk();

        $html = $response->getContent();
        $this->assertStringNotContainsString('data-admin-theme', $html);
        $this->assertStringNotContainsString('css/admin-frontend.css', $html);
    }
}
