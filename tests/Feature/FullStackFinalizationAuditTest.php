<?php

namespace Tests\Feature;

use App\Http\Middleware\AdminTwoFactor;
use App\Http\Middleware\EnsureAdminIpWhitelisted;
use App\Models\AcademicYear;
use App\Models\Attendance;
use App\Models\AttendanceCorrection;
use App\Models\Course;
use App\Models\Department;
use App\Models\ExcuseSubmission;
use App\Models\Section;
use App\Models\Setting;
use App\Models\Subject;
use App\Models\User;
use App\Services\PolicyService;
use App\Support\AdminNavigation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class FullStackFinalizationAuditTest extends TestCase
{
    use RefreshDatabase;

    private function makeUser(string $role, array $overrides = []): User
    {
        $suffix = uniqid();

        return User::forceCreate(array_merge([
            'name' => ucfirst($role) . ' ' . $suffix,
            'student_number' => $role === 'student' ? '2026-' . random_int(10000, 99999) : null,
            'employee_id' => in_array($role, ['teacher', 'admin'], true) ? strtoupper($role[0]) . '-' . random_int(1000, 9999) : null,
            'course' => $role === 'student' ? 'BSCS' : 'FACULTY',
            'year_level' => '2',
            'semester' => '1',
            'section' => $role === 'student' ? 'A' : null,
            'email' => $role . '.' . $suffix . '@gmail.com',
            'password' => Hash::make('StrongPass#12345'),
            'role' => $role,
            'admin_sub_role' => $role === 'admin' ? 'super_admin' : null,
            'is_active' => true,
            'must_change_password' => false,
            'student_registration_pending' => false,
        ], $overrides));
    }

    private function actingAsVerifiedAdmin(User $admin)
    {
        return $this->withoutMiddleware([
            AdminTwoFactor::class,
            EnsureAdminIpWhitelisted::class,
        ])->actingAs($admin)->withSession(['admin_2fa_verified' => true]);
    }

    public function test_admin_student_create_renders_scripts_section_inside_admin_shell(): void
    {
        $admin = $this->makeUser('admin', ['admin_sub_role' => 'super_admin']);

        $response = $this->actingAsVerifiedAdmin($admin)
            ->get(route('admin.student.create'));

        $response->assertOk();
        $response->assertSee('sendStudentEmailOtpBtn', false);
        $response->assertSee('function validateForm()', false);
        $response->assertSee('verifyStudentEmailOtpBtn', false);
    }

    public function test_admin_subjects_index_displays_year_level_property_correctly(): void
    {
        $admin = $this->makeUser('admin', ['admin_sub_role' => 'super_admin']);
        $teacher = $this->makeUser('teacher');
        Subject::create([
            'code' => 'CS201',
            'name' => 'Data Structures',
            'course' => 'BSCS',
            'year_level' => '2',
            'semester' => '1',
            'teacher_id' => $teacher->id,
        ]);

        $response = $this->actingAsVerifiedAdmin($admin)
            ->get(route('admin.subjects'));

        $response->assertOk();
        $response->assertSee('Y2 - S1');
        $response->assertDontSee('Y - S1');
    }

    public function test_admin_excuses_and_corrections_have_no_nested_forms_and_use_form_attribute(): void
    {
        $admin = $this->makeUser('admin', ['admin_sub_role' => 'super_admin']);
        $teacher = $this->makeUser('teacher');
        $student = $this->makeUser('student');
        $subject = Subject::create([
            'code' => 'CS202',
            'name' => 'Algorithms',
            'course' => 'BSCS',
            'year_level' => '2',
            'semester' => '1',
            'teacher_id' => $teacher->id,
        ]);

        $attendance = Attendance::create([
            'user_id' => $student->id,
            'subject_id' => $subject->id,
            'subject_code' => $subject->code,
            'date' => now('Asia/Manila')->toDateString(),
            'status' => 'Absent',
        ]);

        ExcuseSubmission::create([
            'user_id' => $student->id,
            'attendance_id' => $attendance->id,
            'reason' => 'Medical',
            'description' => 'Fever and doctor rest note',
            'status' => 'pending',
        ]);

        AttendanceCorrection::create([
            'attendance_id' => $attendance->id,
            'student_id' => $student->id,
            'reason' => 'Scanner timeout',
            'status' => 'pending',
        ]);

        foreach ([route('admin.excuses'), route('admin.corrections')] as $url) {
            $html = $this->actingAsVerifiedAdmin($admin)->get($url)->assertOk()->getContent();
            $this->assertStringContainsString('id="bulkForm"', $html);
            $this->assertStringContainsString('form="bulkForm"', $html);
            $this->assertFalse(
                $this->hasNestedFormTags($html),
                "Nested <form> tag detected in rendered HTML for {$url}"
            );
        }
    }

    public function test_read_only_auditor_is_blocked_from_mutation_forms_and_sees_no_mutation_controls(): void
    {
        $auditor = $this->makeUser('admin', ['admin_sub_role' => 'auditor']);
        $teacher = $this->makeUser('teacher');
        $student = $this->makeUser('student');
        $subject = Subject::create([
            'code' => 'CS203',
            'name' => 'Operating Systems',
            'course' => 'BSCS',
            'year_level' => '2',
            'semester' => '1',
            'teacher_id' => $teacher->id,
        ]);

        // Direct GET access to create/edit forms must return 403 for auditors
        $this->actingAsVerifiedAdmin($auditor)->get(route('admin.student.create'))->assertForbidden();
        $this->actingAsVerifiedAdmin($auditor)->get(route('admin.student.edit', $student))->assertForbidden();
        $this->actingAsVerifiedAdmin($auditor)->get(route('admin.teacher.create'))->assertForbidden();
        $this->actingAsVerifiedAdmin($auditor)->get(route('admin.teacher.edit', $teacher))->assertForbidden();
        $this->actingAsVerifiedAdmin($auditor)->get(route('admin.subjects.create'))->assertForbidden();
        $this->actingAsVerifiedAdmin($auditor)->get(route('admin.subjects.edit', $subject))->assertForbidden();

        // Views must hide mutation buttons and forms from auditors
        $this->actingAsVerifiedAdmin($auditor)
            ->get(route('admin.student', $student))
            ->assertOk()
            ->assertDontSee('openWarningModal()', false)
            ->assertDontSee('openLinkParentModal()', false);

        $this->actingAsVerifiedAdmin($auditor)
            ->get(route('admin.teachers'))
            ->assertOk()
            ->assertDontSee('Add Instructor')
            ->assertDontSee('Import CSV')
            ->assertDontSee('id="teacherImportModal"', false);

        $this->actingAsVerifiedAdmin($auditor)
            ->get(route('admin.parents.index'))
            ->assertOk()
            ->assertDontSee('Add Parent Account');

        $this->actingAsVerifiedAdmin($auditor)
            ->get(route('admin.announcements.index'))
            ->assertOk()
            ->assertDontSee('New Announcement');

        $this->actingAsVerifiedAdmin($auditor)
            ->get(route('admin.enrollments.index', $subject))
            ->assertOk()
            ->assertDontSee('Enroll Selected');

        $this->actingAsVerifiedAdmin($auditor)
            ->get(route('admin.qr'))
            ->assertOk()
            ->assertDontSee('Print Selected');

        $this->actingAsVerifiedAdmin($auditor)
            ->get(route('admin.academic-years.index'))
            ->assertOk()
            ->assertDontSee('Add Term');
    }

    public function test_data_entry_and_auditor_do_not_see_super_admin_only_gps_or_academic_year_mutations(): void
    {
        $superAdmin = $this->makeUser('admin', ['admin_sub_role' => 'super_admin']);
        $dataEntry = $this->makeUser('admin', ['admin_sub_role' => 'data_entry']);
        $auditor = $this->makeUser('admin', ['admin_sub_role' => 'auditor']);

        $flattenTabRoutes = static fn (User $u): array => array_column(
            array_merge(...array_column(AdminNavigation::academicTabs($u), 'items')),
            1
        );

        $superTabRoutes = $flattenTabRoutes($superAdmin);
        $dataEntryTabRoutes = $flattenTabRoutes($dataEntry);
        $auditorTabRoutes = $flattenTabRoutes($auditor);

        $this->assertContains('admin.gps', $superTabRoutes);
        $this->assertNotContains('admin.gps', $dataEntryTabRoutes);
        $this->assertNotContains('admin.gps', $auditorTabRoutes);

        $superSearchIds = array_column(AdminNavigation::searchItems($superAdmin), 'id');
        $dataEntrySearchIds = array_column(AdminNavigation::searchItems($dataEntry), 'id');
        $auditorSearchIds = array_column(AdminNavigation::searchItems($auditor), 'id');
        $this->assertContains('admin.gps', $superSearchIds);
        $this->assertNotContains('admin.gps', $dataEntrySearchIds);
        $this->assertNotContains('admin.gps', $auditorSearchIds);

        // Data entry admin cannot mutate academic years (routes require admin.super)
        $this->actingAsVerifiedAdmin($dataEntry)
            ->get(route('admin.academic-years.index'))
            ->assertOk()
            ->assertDontSee('Add Term');
    }

    public function test_soft_deleted_students_and_subjects_do_not_crash_admin_and_teacher_views(): void
    {
        $admin = $this->makeUser('admin', ['admin_sub_role' => 'super_admin']);
        $teacher = $this->makeUser('teacher');
        $student = $this->makeUser('student');

        $department = Department::create(['name' => 'Computer Studies', 'code' => 'DCS']);
        $course = Course::create(['department_id' => $department->id, 'name' => 'BS Computer Science', 'code' => 'BSCS']);
        $section = Section::create([
            'course_id' => $course->id,
            'name' => 'BSCS-2A',
            'year_level' => '2',
        ]);

        $activeSubject = Subject::create([
            'code' => 'CS204A',
            'name' => 'Active Networks',
            'course' => 'BSCS',
            'year_level' => '2',
            'semester' => '1',
            'instructor_id' => $teacher->id,
            'section_id' => $section->id,
        ]);

        $subject = Subject::create([
            'code' => 'CS204',
            'name' => 'Archived Networks',
            'course' => 'BSCS',
            'year_level' => '2',
            'semester' => '1',
            'instructor_id' => $teacher->id,
            'section_id' => $section->id,
        ]);

        $attendance = Attendance::create([
            'user_id' => $student->id,
            'subject_id' => $activeSubject->id,
            'subject_code' => $activeSubject->code,
            'date' => now('Asia/Manila')->toDateString(),
            'status' => 'Absent',
        ]);

        Attendance::create([
            'user_id' => $student->id,
            'subject_id' => $subject->id,
            'subject_code' => $subject->code,
            'date' => now('Asia/Manila')->subDay()->toDateString(),
            'status' => 'Absent',
        ]);

        ExcuseSubmission::create([
            'user_id' => $student->id,
            'attendance_id' => $attendance->id,
            'reason' => 'Medical',
            'description' => 'Flu recovery note',
            'status' => 'pending',
        ]);

        AttendanceCorrection::create([
            'attendance_id' => $attendance->id,
            'student_id' => $student->id,
            'reason' => 'Late sync',
            'status' => 'pending',
        ]);

        // Soft-delete student & subject while historical records remain
        $student->delete();
        $subject->delete();

        $this->actingAsVerifiedAdmin($admin)->get(route('admin.academic.overview'))->assertOk();
        $this->actingAsVerifiedAdmin($admin)->get(route('admin.attendance'))->assertOk();
        $this->actingAsVerifiedAdmin($admin)->get(route('admin.reports'))->assertOk();
        $this->actingAsVerifiedAdmin($admin)->get(route('admin.excuses'))->assertOk();
        $this->actingAsVerifiedAdmin($admin)->get(route('admin.corrections'))->assertOk();

        $this->flushSession();
        $this->actingAs($teacher)->get(route('teacher.excuse.reviews'))->assertOk();
        $this->actingAs($teacher)->get(route('teacher.corrections'))->assertOk();
        $this->actingAs($teacher)->get(route('teacher.excuses'))->assertOk();
    }

    public function test_auth_and_student_creation_redirects_never_flash_plaintext_passwords(): void
    {
        // PTController::register failure redirect
        $registerResponse = $this->from(route('register'))->post(route('register.submit'), [
            'name' => 'New Student',
            'email' => 'unverified.student@gmail.com',
            'student_number' => '2026-99991',
            'course' => 'BSCS',
            'year_level' => '1',
            'semester' => '1',
            'password' => 'TopSecret#998877',
            'password_confirmation' => 'TopSecret#998877',
            'terms' => '1',
        ]);

        $registerResponse->assertRedirect();
        $oldInput = session()->get('_old_input', []);
        $this->assertArrayNotHasKey('password', $oldInput);
        $this->assertArrayNotHasKey('password_confirmation', $oldInput);

        // AdminController::storeStudent unverified email redirect
        $admin = $this->makeUser('admin', ['admin_sub_role' => 'super_admin']);
        $department = Department::create(['name' => 'Computing', 'code' => 'COMP']);
        $course = Course::create(['department_id' => $department->id, 'name' => 'BSCS', 'code' => 'BSCS']);
        $section = Section::create(['course_id' => $course->id, 'name' => 'BSCS-1A', 'year_level' => '1']);

        $storeStudentResponse = $this->actingAsVerifiedAdmin($admin)
            ->from(route('admin.student.create'))
            ->post(route('admin.student.store'), [
                'name' => 'Created Student',
                'email' => 'unverified.created@gmail.com',
                'course' => 'BSCS',
                'year_level' => '1',
                'semester' => '1',
                'section_id' => $section->id,
                'password' => 'AdminSetSecret#1234',
                'password_confirmation' => 'AdminSetSecret#1234',
            ]);

        $storeStudentResponse->assertRedirect();
        $studentOldInput = session()->get('_old_input', []);
        $this->assertArrayNotHasKey('password', $studentOldInput);
        $this->assertArrayNotHasKey('password_confirmation', $studentOldInput);
    }

    public function test_policy_service_sanitizes_legacy_unsanitized_html_on_read(): void
    {
        Setting::set(
            'privacy_policy_content',
            '<h2>Privacy</h2><script>alert(1)</script><p onclick="evil()">Body</p><img src=x onerror=alert(2)>'
        );
        Setting::set(
            'terms_conditions_content',
            '<h2>Terms</h2><iframe src="https://evil.test"></iframe><a href="javascript:alert(3)">Link</a>'
        );

        $service = app(PolicyService::class);
        $privacy = $service->getPrivacyPolicy()['content'];
        $terms = $service->getTermsAndConditions()['content'];

        $this->assertStringNotContainsString('<script', strtolower($privacy));
        $this->assertStringNotContainsString('onerror', strtolower($privacy));
        $this->assertStringNotContainsString('onclick', strtolower($privacy));
        $this->assertStringContainsString('Privacy', $privacy);

        $this->assertStringNotContainsString('<iframe', strtolower($terms));
        $this->assertStringNotContainsString('javascript:', strtolower($terms));
        $this->assertStringContainsString('Terms', $terms);
    }

    public function test_frontend_static_contracts_css_braces_mojibake_and_dom_escaping(): void
    {
        // All CSS files in public/css must have balanced curly braces
        foreach (glob(public_path('css/*.css')) ?: [] as $cssFile) {
            $css = preg_replace('#/\*.*?\*/#s', '', (string) file_get_contents($cssFile));
            $depth = substr_count($css, '{') - substr_count($css, '}');
            $this->assertSame(0, $depth, 'Unbalanced braces in ' . basename($cssFile));
        }

        // Settings search and teacher QR renderer must escape dynamic text
        $settingsJs = (string) file_get_contents(public_path('js/settings-page.js'));
        $this->assertStringContainsString('escapeSettingsHtml(query)', $settingsJs);
        $this->assertStringContainsString('escapeSettingsHtml(binding.ip_address', $settingsJs);

        $teacherQr = (string) file_get_contents(resource_path('views/teacher/qr.blade.php'));
        $this->assertStringContainsString('escapeHtml(rawName)', $teacherQr);
        $this->assertStringContainsString('js/live-attendance-monitor.js', $teacherQr);
        $monitor = (string) file_get_contents(public_path('js/live-attendance-monitor.js'));
        $this->assertStringContainsString('const safeId = escapeHtml(student.student_number);', $monitor);
        $this->assertStringContainsString("ID: ' + safeId + '</div>'", $monitor);
        $this->assertStringContainsString("ID: ' + safeId + '</span>'", $monitor);
    }

    private function hasNestedFormTags(string $html): bool
    {
        $htmlNoScripts = preg_replace('#<script\b[^>]*>.*?</script>#is', '', $html) ?? $html;
        preg_match_all('#<(/?)form\b[^>]*>#i', $htmlNoScripts, $matches);
        $depth = 0;
        foreach ($matches[1] as $closing) {
            if ($closing === '') {
                $depth++;
                if ($depth > 1) {
                    return true;
                }
            } else {
                $depth = max(0, $depth - 1);
            }
        }

        return false;
    }
}
