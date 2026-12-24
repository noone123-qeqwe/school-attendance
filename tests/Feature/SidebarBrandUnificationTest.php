<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class SidebarBrandUnificationTest extends TestCase
{
    use RefreshDatabase;

    private function createSyntheticUser(string $role, array $overrides = []): User
    {
        static $sequence = 0;
        $sequence++;

        return User::forceCreate(array_merge([
            'name' => ucfirst($role) . ' Sidebar Unification User ' . $sequence,
            'student_number' => $role === 'student' ? '2026-SB-' . $sequence : null,
            'employee_id' => in_array($role, ['admin', 'teacher'], true) ? strtoupper($role) . '-SB-' . $sequence : null,
            'course' => $role === 'student' ? 'BSCS' : 'FACULTY',
            'year_level' => '1',
            'semester' => '1',
            'email' => $role . '.sidebar.' . $sequence . '.' . uniqid() . '@example.test',
            'password' => Hash::make('StrongPass#12345'),
            'role' => $role,
            'admin_sub_role' => $role === 'admin' ? 'super_admin' : null,
            'is_active' => true,
        ], $overrides));
    }

    public function test_admin_guardian_and_teacher_sidebars_match_student_brand_header(): void
    {
        $appName = e((string) config('app.name'));

        // Admin portal uses dedicated Oxblood/Porcelain shell sidebar brand & Inter + JetBrains Mono typography.
        $cases = [
            ['admin', route('admin.dashboard'), 'admin-sidebar-brand'],
            ['admin', route('admin.settings'), 'admin-sidebar-brand'],
        ];

        foreach ($cases as [$role, $url, $expectedClass]) {
            $this->flushSession();
            $user = $this->createSyntheticUser($role);
            $request = $this->actingAs($user);
            if ($role === 'admin') {
                $request = $request->withSession(['admin_2fa_verified' => true]);
            }
            $html = $request->get($url)->assertOk()->getContent();

            $this->assertMatchesRegularExpression('/<aside\b[^>]*\bid="sidebar"/', $html, "Missing sidebar on {$url}");
            preg_match('/<aside\b[^>]*\bid="sidebar"[^>]*>(.*?)<\/aside>/s', $html, $matches);
            $sidebarHtml = $matches[1] ?? '';

            $this->assertNotEmpty($sidebarHtml, "Empty sidebar content on {$url}");
            $this->assertStringContainsString($expectedClass, $sidebarHtml, "Missing {$expectedClass} on {$url}");
            $this->assertStringContainsString('af-brand', $sidebarHtml, "Missing af-brand on {$url}");
            $this->assertStringContainsString('class="af-brand-logo"', $sidebarHtml, "Missing logo on {$url}");
            $this->assertStringContainsString('<span class="af-brand-title">' . $appName . '</span>', $sidebarHtml, "Missing brand name on {$url}");
            $this->assertStringNotContainsString('sidebar-subtitle', $sidebarHtml, "Unexpected sidebar-subtitle on {$url}");
            $this->assertStringNotContainsString('admin-workspace-role', $sidebarHtml, "Unexpected admin-workspace-role on {$url}");
            $this->assertStringContainsString('family=Inter', $html, "Missing Inter font on {$url}");
            $this->assertStringContainsString('JetBrains+Mono', $html, "Missing JetBrains Mono font on {$url}");
            $this->assertStringContainsString('css/admin-frontend.css', $html, "Missing admin-frontend CSS on {$url}");
        }

        // Student & Teacher portals use dedicated Oxblood/Porcelain shell sidebar brand & Inter + JetBrains Mono typography.
        foreach ([route('home'), route('settings')] as $studentUrl) {
            $this->flushSession();
            $student = $this->createSyntheticUser('student');
            $html = $this->actingAs($student)->get($studentUrl)->assertOk()->getContent();

            $this->assertMatchesRegularExpression('/<aside\b[^>]*\bid="sidebar"/', $html, "Missing sidebar on {$studentUrl}");
            preg_match('/<aside\b[^>]*\bid="sidebar"[^>]*>(.*?)<\/aside>/s', $html, $matches);
            $sidebarHtml = $matches[1] ?? '';

            $this->assertNotEmpty($sidebarHtml, "Empty sidebar content on {$studentUrl}");
            $this->assertStringContainsString('class="sf-brand"', $sidebarHtml);
            $this->assertStringContainsString('class="sf-brand-logo"', $sidebarHtml);
            $this->assertStringContainsString('<span class="sf-brand-title">' . $appName . '</span>', $sidebarHtml);
            $this->assertStringContainsString('family=Inter', $html);
            $this->assertStringContainsString('JetBrains+Mono', $html);
            $this->assertStringContainsString('css/student-frontend.css', $html);
        }

        foreach ([
            [route('teacher.dashboard'), 'teacher-sidebar-brand'],
            [route('teacher.profile'), 'settings-sidebar-brand'],
        ] as [$teacherUrl, $teacherBrandClass]) {
            $this->flushSession();
            $teacher = $this->createSyntheticUser('teacher');
            $html = $this->actingAs($teacher)->get($teacherUrl)->assertOk()->getContent();

            $this->assertMatchesRegularExpression('/<aside\b[^>]*\bid="sidebar"/', $html, "Missing sidebar on {$teacherUrl}");
            preg_match('/<aside\b[^>]*\bid="sidebar"[^>]*>(.*?)<\/aside>/s', $html, $matches);
            $sidebarHtml = $matches[1] ?? '';

            $this->assertNotEmpty($sidebarHtml, "Empty sidebar content on {$teacherUrl}");
            $this->assertStringContainsString($teacherBrandClass, $sidebarHtml);
            $this->assertStringContainsString('class="tf-brand"', $sidebarHtml);
            $this->assertStringContainsString('class="tf-brand-logo"', $sidebarHtml);
            $this->assertStringContainsString('<span class="tf-brand-title">' . $appName . '</span>', $sidebarHtml);
            $this->assertStringContainsString('family=Inter', $html);
            $this->assertStringContainsString('JetBrains+Mono', $html);
            $this->assertStringContainsString('css/teacher-frontend.css', $html);
        }

        foreach ([
            route('parent.dashboard'),
            route('parent.profile'),
        ] as $parentUrl) {
            $this->flushSession();
            $parent = $this->createSyntheticUser('parent');
            $html = $this->actingAs($parent)->get($parentUrl)->assertOk()->getContent();

            $this->assertMatchesRegularExpression('/<aside\b[^>]*\bid="sidebar"/', $html, "Missing sidebar on {$parentUrl}");
            preg_match('/<aside\b[^>]*\bid="sidebar"[^>]*>(.*?)<\/aside>/s', $html, $matches);
            $sidebarHtml = $matches[1] ?? '';

            $this->assertNotEmpty($sidebarHtml, "Empty sidebar content on {$parentUrl}");
            $this->assertStringContainsString('parent-sidebar-brand', $sidebarHtml);
            $this->assertStringContainsString('class="pf-brand"', $sidebarHtml);
            $this->assertStringContainsString('class="pf-brand-logo"', $sidebarHtml);
            $this->assertStringContainsString('<span class="pf-brand-title">' . $appName . '</span>', $sidebarHtml);
            $this->assertStringContainsString('family=Inter', $html);
            $this->assertStringContainsString('JetBrains+Mono', $html);
            $this->assertStringContainsString('css/parent-frontend.css', $html);
        }
    }

    public function test_shared_stylesheet_applies_student_sidebar_header_geometry_and_collapsed_state(): void
    {
        $sharedCss = file_get_contents(public_path('css/portal-layout-refinements.css'));
        $adminFrontendCss = file_get_contents(public_path('css/admin-frontend.css'));
        $parentFrontendCss = file_get_contents(public_path('css/parent-frontend.css'));
        $teacherFrontendCss = file_get_contents(public_path('css/teacher-frontend.css'));

        $this->assertIsString($sharedCss);
        $this->assertStringContainsString('body:is(.admin-portal, .parent-portal, .teacher-portal) .sidebar .sidebar-head', $sharedCss);
        $this->assertStringContainsString('flex-direction: row !important;', $sharedCss);
        $this->assertStringContainsString('width: 34px !important;', $sharedCss);
        $this->assertStringContainsString('text-transform: none !important;', $sharedCss);
        $this->assertStringContainsString('body:is(.admin-portal, .parent-portal, .teacher-portal) .sidebar.collapsed .sidebar-text', $sharedCss);
        $this->assertStringContainsString('display: none !important;', $sharedCss);

        // Stale role-specific legacy stylesheets are removed; unified Dark Oxblood shells own sidebar geometry.
        $this->assertFileDoesNotExist(public_path('css/admin-portal-redesign.css'));
        $this->assertFileDoesNotExist(public_path('css/admin-simple.css'));
        $this->assertFileDoesNotExist(public_path('css/admin-saas.css'));
        $this->assertFileDoesNotExist(public_path('css/admin-theme.css'));
        $this->assertIsString($adminFrontendCss);
        $this->assertStringContainsString('.af-sidebar-head', $adminFrontendCss);
        $this->assertIsString($parentFrontendCss);
        $this->assertStringContainsString('.pf-sidebar-head', $parentFrontendCss);
        $this->assertIsString($teacherFrontendCss);
        $this->assertStringContainsString('.tf-sidebar-head', $teacherFrontendCss);
        $this->assertFileDoesNotExist(public_path('css/teacher-portal-master.css'));
    }

    public function test_all_roles_standardize_sidebar_width_and_offsets_to_student_reference(): void
    {
        $tokensCss = file_get_contents(public_path('css/design-tokens.css'));
        $premiumCss = file_get_contents(public_path('css/premium.css'));
        $sharedCss = file_get_contents(public_path('css/portal-layout-refinements.css'));

        $this->assertIsString($tokensCss);
        $this->assertStringContainsString('--ds-sidebar-width: 268px;', $tokensCss);
        $this->assertStringContainsString('--ds-sidebar-mini:  72px;', $tokensCss);

        $this->assertIsString($premiumCss);
        $this->assertStringContainsString('--sidebar-width: var(--ds-sidebar-width, 268px);', $premiumCss);
        $this->assertStringContainsString('--sidebar-mini: var(--ds-sidebar-mini, 72px);', $premiumCss);
        $this->assertStringNotContainsString('--sidebar-mini: 80px;', $premiumCss);

        $this->assertIsString($sharedCss);
        $this->assertStringContainsString('@media screen and (min-width: 768.02px)', $sharedCss);
        $this->assertStringContainsString('body:is(.admin-portal, .parent-portal, .teacher-portal) .sidebar {', $sharedCss);
        $this->assertStringContainsString('width: var(--sidebar-width, 268px) !important;', $sharedCss);
        $this->assertStringContainsString('width: var(--sidebar-mini, 72px) !important;', $sharedCss);
        $this->assertStringContainsString('left: var(--sidebar-width, 268px) !important;', $sharedCss);
        $this->assertStringContainsString('left: var(--sidebar-mini, 72px) !important;', $sharedCss);
        $this->assertStringContainsString('padding-left: var(--sidebar-width, 268px) !important;', $sharedCss);
        $this->assertStringContainsString('padding-left: var(--sidebar-mini, 72px) !important;', $sharedCss);

        $this->flushSession();
        $admin = $this->createSyntheticUser('admin');
        $adminHtml = $this->actingAs($admin)
            ->withSession(['admin_2fa_verified' => true])
            ->get(route('admin.dashboard'))
            ->assertOk()
            ->getContent();
        $this->assertStringContainsString('css/admin-frontend.css', $adminHtml);
        $this->assertStringContainsString('css/portal-sidebar.css', $adminHtml);
        $this->assertStringContainsString('js/admin-frontend.js', $adminHtml);
        $adminFrontendCss = file_get_contents(public_path('css/admin-frontend.css'));
        $this->assertIsString($adminFrontendCss);
        $this->assertStringContainsString('--af-sidebar-w: var(--oc-sidebar-w, 268px);', $adminFrontendCss);
        $this->assertStringContainsString('--af-sidebar-mini-w: var(--oc-sidebar-mini-w, 72px);', $adminFrontendCss);
        $this->assertStringContainsString('--af-topbar-h: 56px;', $adminFrontendCss);

        $portalSidebarCss = file_get_contents(public_path('css/portal-sidebar.css'));
        $this->assertIsString($portalSidebarCss);
        $this->assertStringContainsString('--oc-sidebar-w: 268px;', $portalSidebarCss);
        $this->assertSame(1, substr_count($portalSidebarCss, '--oc-sidebar-w:'), 'One width for every role and desktop size');
        $this->assertStringNotContainsString('body.af-sidebar-collapsed #sidebar.oc-sidebar .af-nav-link[data-has-badge="1"]::after', $portalSidebarCss);

        $this->flushSession();
        $student = $this->createSyntheticUser('student');
        $studentHtml = $this->actingAs($student)->get(route('home'))->assertOk()->getContent();
        $this->assertStringContainsString('css/student-frontend.css', $studentHtml);
        $this->assertStringContainsString('js/student-frontend.js', $studentHtml);
        $frontendCss = file_get_contents(public_path('css/student-frontend.css'));
        $this->assertIsString($frontendCss);
        $this->assertStringContainsString('--sf-sidebar-w: var(--oc-sidebar-w, 268px);', $frontendCss);
        $this->assertSame(1, substr_count($frontendCss, '--sf-sidebar-w:'), 'The width comes only from the shared sidebar');
        $this->assertStringContainsString('--sf-sidebar-mini-w: 72px;', $frontendCss);
        $this->assertStringContainsString('--sf-topbar-h: 56px;', $frontendCss);

        $this->flushSession();
        $teacher = $this->createSyntheticUser('teacher');
        $teacherHtml = $this->actingAs($teacher)->get(route('teacher.dashboard'))->assertOk()->getContent();
        $this->assertStringContainsString('css/teacher-frontend.css', $teacherHtml);
        $this->assertStringContainsString('js/teacher-frontend.js', $teacherHtml);
        $teacherFrontendCss = file_get_contents(public_path('css/teacher-frontend.css'));
        $this->assertIsString($teacherFrontendCss);
        $this->assertStringContainsString('--tf-sidebar-w: var(--oc-sidebar-w, 268px);', $teacherFrontendCss);
        $this->assertSame(1, substr_count($teacherFrontendCss, '--tf-sidebar-w:'), 'The width comes only from the shared sidebar');
        $this->assertStringContainsString('--tf-sidebar-mini-w: 72px;', $teacherFrontendCss);
        $this->assertStringContainsString('--tf-topbar-h: 56px;', $teacherFrontendCss);

        $this->flushSession();
        $parent = $this->createSyntheticUser('parent');
        $parentHtml = $this->actingAs($parent)->get(route('parent.dashboard'))->assertOk()->getContent();
        $this->assertStringContainsString('css/parent-frontend.css', $parentHtml);
        $this->assertStringContainsString('js/parent-frontend.js', $parentHtml);
        $parentFrontendCss = file_get_contents(public_path('css/parent-frontend.css'));
        $this->assertIsString($parentFrontendCss);
        $this->assertStringContainsString('--pf-sidebar-w: var(--oc-sidebar-w, 268px);', $parentFrontendCss);
        $this->assertSame(1, substr_count($parentFrontendCss, '--pf-sidebar-w:'), 'The width comes only from the shared sidebar');
        $this->assertStringContainsString('--pf-sidebar-mini-w: 72px;', $parentFrontendCss);
        $this->assertStringContainsString('--pf-topbar-h: 56px;', $parentFrontendCss);
    }
}
