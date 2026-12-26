<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class NotificationDropdownUiTest extends TestCase
{
    use RefreshDatabase;

    public function test_notifications_dropdown_renders_clean_classes_and_base_styles(): void
    {
        $student = User::forceCreate([
            'name' => 'Notif Audit Student',
            'student_number' => '2026-NOTIF-1',
            'course' => 'BSCS',
            'year_level' => '1',
            'semester' => '1',
            'email' => 'student.notif@example.test',
            'password' => Hash::make('StrongPass#12345'),
            'role' => 'student',
            'is_active' => true,
        ]);

        $html = $this->actingAs($student)->get(route('home'))->assertOk()->getContent();

        $this->assertStringContainsString('id="topNavNotifBtn"', $html);
        $this->assertStringContainsString('class="sf-notif-dropdown"', $html);
        $this->assertStringContainsString('id="sfNotifDropdown"', $html);
        $this->assertStringContainsString('id="topNavNotifList"', $html);
        $this->assertStringContainsString('class="loading-rows is-notice" role="status"', $html);
        $this->assertStringContainsString('js/loading-rows.js', $html);
        $this->assertStringContainsString('class="sf-notif-dd-foot"', $html);
        $this->assertStringNotContainsString('style="width:340px;', $html);

        $studentFrontendCss = file_get_contents(public_path('css/student-frontend.css'));
        $this->assertIsString($studentFrontendCss);
        $this->assertStringContainsString('.sf-notif-dropdown', $studentFrontendCss);
        $this->assertStringContainsString('.sf-notif-dd-foot', $studentFrontendCss);

        // Teacher portal uses dedicated Oxblood/Porcelain notification dropdown matching Student parity.
        $this->flushSession();
        $teacher = User::forceCreate([
            'name' => 'Notif Audit Teacher',
            'employee_id' => 'TCH-NOTIF-1',
            'course' => 'FACULTY',
            'year_level' => '1',
            'semester' => '1',
            'email' => 'teacher.notif@example.test',
            'password' => Hash::make('StrongPass#12345'),
            'role' => 'teacher',
            'is_active' => true,
        ]);

        $teacherHtml = $this->actingAs($teacher)->get(route('teacher.dashboard'))->assertOk()->getContent();
        $this->assertStringContainsString('id="topNavNotifBtn"', $teacherHtml);
        $this->assertStringContainsString('class="tf-notif-dropdown"', $teacherHtml);
        $this->assertStringContainsString('id="tfNotifDropdown"', $teacherHtml);
        $this->assertStringContainsString('id="topNavNotifList"', $teacherHtml);
        $this->assertStringContainsString('class="tf-notif-dd-foot"', $teacherHtml);

        $teacherFrontendCss = file_get_contents(public_path('css/teacher-frontend.css'));
        $this->assertIsString($teacherFrontendCss);
        $this->assertStringContainsString('.tf-notif-dropdown', $teacherFrontendCss);
        $this->assertStringContainsString('.tf-notif-dd-foot', $teacherFrontendCss);

        // Parent portal uses dedicated Oxblood/Porcelain notification dropdown matching Student & Teacher parity.
        $this->flushSession();
        $parent = User::forceCreate([
            'name' => 'Notif Audit Parent',
            'employee_id' => 'PRN-NOTIF-1',
            'course' => 'PARENT',
            'year_level' => '1',
            'semester' => '1',
            'email' => 'parent.notif@example.test',
            'password' => Hash::make('StrongPass#12345'),
            'role' => 'parent',
            'is_active' => true,
        ]);

        $parentHtml = $this->actingAs($parent)->get(route('parent.dashboard'))->assertOk()->getContent();
        $this->assertStringContainsString('id="topNavNotifBtn"', $parentHtml);
        $this->assertStringContainsString('class="pf-notif-dropdown"', $parentHtml);
        $this->assertStringContainsString('id="pfNotifDropdown"', $parentHtml);
        $this->assertStringContainsString('id="topNavNotifList"', $parentHtml);
        $this->assertStringContainsString('class="pf-notif-dd-foot"', $parentHtml);

        $parentFrontendCss = file_get_contents(public_path('css/parent-frontend.css'));
        $this->assertIsString($parentFrontendCss);
        $this->assertStringContainsString('.pf-notif-dropdown', $parentFrontendCss);
        $this->assertStringContainsString('.pf-notif-dd-foot', $parentFrontendCss);

        // Admin portal uses dedicated Oxblood/Porcelain notification dropdown matching Student, Teacher & Parent parity.
        $this->flushSession();
        $admin = User::forceCreate([
            'name' => 'Notif Audit Admin',
            'employee_id' => 'ADM-NOTIF-1',
            'course' => 'ADMIN',
            'year_level' => '1',
            'semester' => '1',
            'email' => 'admin.notif@example.test',
            'password' => Hash::make('StrongPass#12345'),
            'role' => 'admin',
            'admin_sub_role' => 'super_admin',
            'is_active' => true,
        ]);

        $adminHtml = $this->actingAs($admin)
            ->withSession(['admin_2fa_verified' => true])
            ->get(route('admin.dashboard'))
            ->assertOk()
            ->getContent();
        $this->assertStringContainsString('id="topNavNotifBtn"', $adminHtml);
        $this->assertStringContainsString('class="af-notif-dropdown"', $adminHtml);
        $this->assertStringContainsString('id="afNotifDropdown"', $adminHtml);
        $this->assertStringContainsString('id="topNavNotifList"', $adminHtml);
        $this->assertStringContainsString('class="af-notif-dd-foot"', $adminHtml);

        $adminFrontendCss = file_get_contents(public_path('css/admin-frontend.css'));
        $this->assertIsString($adminFrontendCss);
        $this->assertStringContainsString('.af-notif-dropdown', $adminFrontendCss);
        $this->assertStringContainsString('.af-notif-dd-foot', $adminFrontendCss);

        $modernCss = file_get_contents(public_path('css/system-ui-modern.css'));
        $mobileCss = file_get_contents(public_path('css/mobile-enterprise.css'));
        $this->assertIsString($modernCss);
        $this->assertIsString($mobileCss);

        $this->assertStringContainsString('.notif-view-all {', $modernCss);
        $this->assertStringContainsString('text-decoration: none !important;', $modernCss);
        $this->assertStringContainsString('display: flex;', $modernCss);
        $this->assertStringContainsString('.top-header .top-notif-dropdown {', $mobileCss);
        $this->assertStringContainsString('inset: calc(100% + 8px) 12px auto 12px !important;', $mobileCss);
    }
}
