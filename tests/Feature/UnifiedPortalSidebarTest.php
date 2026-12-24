<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class UnifiedPortalSidebarTest extends TestCase
{
    use RefreshDatabase;

    private function createUser(string $role, array $overrides = []): User
    {
        static $seq = 0;
        $seq++;

        return User::forceCreate(array_merge([
            'name' => ucfirst($role) . ' Unified Sidebar User ' . $seq,
            'student_number' => $role === 'student' ? '2026-US-' . $seq : null,
            'employee_id' => in_array($role, ['admin', 'teacher'], true) ? strtoupper($role) . '-US-' . $seq : null,
            'course' => $role === 'student' ? 'BSCS' : 'FACULTY',
            'year_level' => '1',
            'semester' => '1',
            'department' => $role === 'teacher' ? 'Information Technology' : null,
            'email' => $role . '.unified.' . $seq . '.' . uniqid() . '@example.test',
            'password' => Hash::make('StrongPass#12345'),
            'role' => $role,
            'admin_sub_role' => $role === 'admin' ? 'super_admin' : null,
            'is_active' => true,
        ], $overrides));
    }

    private function extractSidebar(string $html): array
    {
        $dom = new \DOMDocument();
        libxml_use_internal_errors(true);
        $dom->loadHTML($html);
        libxml_clear_errors();
        $xpath = new \DOMXPath($dom);

        $sidebars = $xpath->query('//aside[@id="sidebar"]');
        $this->assertSame(1, $sidebars->length, 'Expected exactly one primary <aside id="sidebar"> element.');

        $sidebar = $sidebars->item(0);

        return [
            'dom' => $dom,
            'xpath' => $xpath,
            'node' => $sidebar,
            'html' => $dom->saveHTML($sidebar),
            'text' => preg_replace('/\s+/', ' ', $sidebar->textContent ?? ''),
        ];
    }

    public function test_all_four_roles_share_the_student_sidebar_chrome_and_stylesheet(): void
    {
        $appName = e((string) config('app.name'));
        $studentToggleChevronPath = 'm16 15-3-3 3-3';

        $roles = [
            [
                'role' => 'student',
                'route' => 'home',
                'prefix' => 'sf',
                'roleCss' => 'css/student-frontend.css',
                'popoverId' => 'sfAccountPopover',
                'triggerId' => 'sfSidebarAccountBtn',
                'expectedLinks' => ['Dashboard', 'Classes & Schedule', 'Attendance & Calendar', 'Excuse Submissions'],
                'forbiddenLinks' => ['School Operations', 'My Classes', 'Family Overview'],
            ],
            [
                'role' => 'admin',
                'route' => 'admin.dashboard',
                'prefix' => 'af',
                'roleCss' => 'css/admin-frontend.css',
                'popoverId' => 'afAccountPopover',
                'triggerId' => 'afAccountTriggerBtn',
                'expectedLinks' => ['School Operations', 'Academic Management', 'Reports & Analytics', 'School Calendar', 'Announcements', 'Parents & Guardians', 'Audit Logs'],
                'forbiddenLinks' => ['Classes & Schedule', 'Excuse Submissions', 'Family Overview'],
            ],
            [
                'role' => 'teacher',
                'route' => 'teacher.dashboard',
                'prefix' => 'tf',
                'roleCss' => 'css/teacher-frontend.css',
                'popoverId' => 'tfAccountPopover',
                'triggerId' => 'tfSidebarAccountBtn',
                'expectedLinks' => ['Dashboard', 'My Classes', 'School Calendar', 'Excuses & Corrections', 'Attendance Reports'],
                'forbiddenLinks' => ['School Operations', 'Excuse Submissions', 'Family Overview'],
            ],
            [
                'role' => 'parent',
                'route' => 'parent.dashboard',
                'prefix' => 'pf',
                'roleCss' => 'css/parent-frontend.css',
                'popoverId' => 'pfAccountPopover',
                'triggerId' => 'pfSidebarAccountBtn',
                'expectedLinks' => ['Family Overview', 'Attendance & Calendar', 'Class Schedule', 'Excuse Requests', 'Alerts', 'My Children'],
                'forbiddenLinks' => ['School Operations', 'My Classes', 'Excuse Submissions'],
            ],
        ];

        foreach ($roles as $spec) {
            $this->flushSession();
            $user = $this->createUser($spec['role']);
            $req = $this->actingAs($user);
            if ($spec['role'] === 'admin') {
                $req = $req->withSession(['admin_2fa_verified' => true]);
            }

            $html = $req->get(route($spec['route']))->assertOk()->getContent();
            $prefix = $spec['prefix'];

            // Shared master sidebar stylesheet loads AFTER the role stylesheet.
            $roleCssPos = strpos($html, $spec['roleCss']);
            $sharedCssPos = strpos($html, 'css/portal-sidebar.css');
            $this->assertNotFalse($roleCssPos, "Missing {$spec['roleCss']} for {$spec['role']}");
            $this->assertNotFalse($sharedCssPos, "Missing css/portal-sidebar.css for {$spec['role']}");
            $this->assertGreaterThan($roleCssPos, $sharedCssPos, "portal-sidebar.css must load after {$spec['roleCss']}");

            $sb = $this->extractSidebar($html);
            $asideClass = $sb['node']->getAttribute('class');
            $this->assertStringContainsString("{$prefix}-sidebar", $asideClass);
            $this->assertStringContainsString('oc-sidebar', $asideClass);

            // Unified 64px brand header: crest + app name, no extra portal subtitle on main nav, exact Student toggle SVG.
            $this->assertStringContainsString("class=\"{$prefix}-brand-logo\"", $sb['html']);
            $this->assertStringContainsString("<span class=\"{$prefix}-brand-title\">{$appName}</span>", $sb['html']);
            $this->assertStringNotContainsString("{$prefix}-brand-sub", $sb['html'], "Main nav header must not render subtitle for {$spec['role']}");
            $this->assertStringContainsString($studentToggleChevronPath, $sb['html'], "Collapse toggle must use Student chevron SVG for {$spec['role']}");

            // Unified account footer & popover: popover head, uniform currentColor icons, consistent "Log out" danger button.
            $this->assertStringContainsString("id=\"{$spec['popoverId']}\"", $sb['html']);
            $this->assertStringContainsString("id=\"{$spec['triggerId']}\"", $sb['html']);
            $this->assertStringContainsString("class=\"{$prefix}-popover-head\"", $sb['html']);
            $this->assertStringContainsString(e($user->name), $sb['html']);
            $this->assertStringContainsString('<span>Log out</span>', $sb['html']);
            $this->assertStringNotContainsString('<span>Sign out</span>', $sb['html']);
            $this->assertStringNotContainsString('stroke="var(--af-emerald)"', $sb['html']);
            $this->assertStringNotContainsString('stroke="var(--af-rose)"', $sb['html']);

            // Role-specific navigation preserved & isolated.
            foreach ($spec['expectedLinks'] as $expectedLink) {
                $this->assertStringContainsString($expectedLink, $sb['text'], "Missing {$expectedLink} in {$spec['role']} sidebar");
            }
            foreach ($spec['forbiddenLinks'] as $forbiddenLink) {
                $this->assertStringNotContainsString($forbiddenLink, $sb['text'], "Unexpected {$forbiddenLink} in {$spec['role']} sidebar");
            }
        }
    }

    public function test_settings_sidebars_and_admin_rbac_permissions_remain_consistent_and_enforced(): void
    {
        $studentToggleChevronPath = 'm16 15-3-3 3-3';

        // Student, Teacher, Parent, and Admin settings modes all use the unified sidebar. Admin has no Settings subtitle.
        $settingsCases = [
            ['student', 'settings', 'sf', true],
            ['teacher', 'teacher.profile', 'tf', false],
            ['parent', 'parent.profile', 'pf', true],
            ['admin', 'admin.profile', 'af', true],
        ];

        foreach ($settingsCases as [$role, $routeName, $prefix, $expectBackLink]) {
            $this->flushSession();
            $user = $this->createUser($role);
            $req = $this->actingAs($user);
            if ($role === 'admin') {
                $req = $req->withSession(['admin_2fa_verified' => true]);
            }

            $html = $req->get(route($routeName))->assertOk()->getContent();
            $this->assertStringContainsString('css/portal-sidebar.css', $html);

            $sb = $this->extractSidebar($html);
            $this->assertStringContainsString('oc-sidebar', $sb['node']->getAttribute('class'));
            $subtitle = "<span class=\"{$prefix}-brand-sub\">Settings</span>";
            $role === 'admin'
                ? $this->assertStringNotContainsString($subtitle, $sb['html'])
                : $this->assertStringContainsString($subtitle, $sb['html']);
            $this->assertStringContainsString($studentToggleChevronPath, $sb['html']);
            $this->assertStringContainsString('<span>Log out</span>', $sb['html']);

            if ($expectBackLink) {
                $this->assertStringContainsString("{$prefix}-sidebar-back-wrap", $sb['html']);
            } else {
                $this->assertStringNotContainsString("{$prefix}-sidebar-back-wrap", $sb['html']);
            }
        }

        // Auditors see Audit Logs, but not the links that need full administrator access.
        $this->flushSession();
        $auditor = $this->createUser('admin', ['admin_sub_role' => 'auditor']);
        $dashHtml = $this->actingAs($auditor)
            ->withSession(['admin_2fa_verified' => true])
            ->get(route('admin.dashboard'))
            ->assertOk()
            ->getContent();
        $dashSidebar = $this->extractSidebar($dashHtml);
        $this->assertStringContainsString('School Operations', $dashSidebar['text']);
        $this->assertStringContainsString('Audit Logs', $dashSidebar['text']);
        $this->assertStringNotContainsString('System Settings', $dashSidebar['text']);
        $this->assertStringNotContainsString('Health & Backups', $dashSidebar['text']);

        $profileHtml = $this->actingAs($auditor)
            ->withSession(['admin_2fa_verified' => true])
            ->get(route('admin.profile'))
            ->assertOk()
            ->getContent();
        $profileSidebar = $this->extractSidebar($profileHtml);
        $this->assertStringContainsString('Back to Operations', $profileSidebar['text']);
        $this->assertStringContainsString('Account & 2FA', $profileSidebar['text']);
        $this->assertStringNotContainsString('Administrators', $profileSidebar['text']);
        $this->assertStringNotContainsString('Permissions', $profileSidebar['text']);
    }

    public function test_shared_portal_sidebar_stylesheet_enforces_student_design_tokens_and_balanced_syntax(): void
    {
        $css = file_get_contents(public_path('css/portal-sidebar.css'));
        $this->assertIsString($css);

        // Balanced braces check.
        $this->assertSame(substr_count($css, '{'), substr_count($css, '}'), 'Unbalanced CSS braces in portal-sidebar.css');

        // Single-source-of-truth Student dimensions & visual tokens.
        foreach ([
            '--oc-sidebar-w: 240px;',
            '--oc-sidebar-w: 232px;',
            '--oc-sidebar-mini-w: 72px;',
            '--oc-sidebar-head-h: 64px;',
            'width: 38px;',
            'height: 38px;',
            'font-size: 14.5px;',
            'height: 42px;',
            'font-size: 14px;',
            '--oc-nav-active-bg',
            'box-shadow: inset 2px 0 0 var(--oc-accent, #D8BEC4);',
            '@media (pointer: coarse)',
            '.sf-sidebar-toggle, .af-sidebar-collapse-btn, .tf-sidebar-toggle, .pf-sidebar-toggle',
            '@media (max-width: 767.98px)',
        ] as $needle) {
            $this->assertStringContainsString($needle, $css);
        }

        $this->assertStringNotContainsString('body.af-sidebar-collapsed #sidebar.oc-sidebar .af-nav-link[data-has-badge="1"]::after', $css);
    }
}
