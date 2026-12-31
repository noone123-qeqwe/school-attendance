<?php

namespace Tests\Feature;

use App\Models\AcademicYear;
use App\Models\Course;
use App\Models\Department;
use App\Models\Section;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsClasses;
use Tests\TestCase;

/** What the pages behind the Academic Management tabs show. */
class AcademicPagesTest extends TestCase
{
    use BuildsClasses;
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = $this->makeUser('admin', ['admin_sub_role' => 'admin', 'section' => null]);
        $this->signIn($this->admin);
    }

    private function signIn(User $admin): void
    {
        $this->flushSession();
        $this->actingAs($admin)->withSession([
            'admin_2fa_verified' => true,
            'admin_2fa_user_id' => $admin->id,
            'admin_2fa_verified_at' => now()->timestamp,
        ]);
    }

    public function test_the_year_filter_on_the_subjects_page_filters(): void
    {
        $this->makeClass('YEAR-1', ['year_level' => 1]);
        $this->makeClass('YEAR-2', ['year_level' => 2]);

        $html = (string) $this->get(route('admin.subjects'))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/<select[^>]*name="year_level"/', $html);

        $this->get(route('admin.subjects', ['year_level' => 2]))->assertOk()->assertSee('YEAR-2')->assertDontSee('YEAR-1');
    }

    public function test_classes_without_a_teacher_can_be_listed(): void
    {
        $teacher = $this->makeUser('teacher');
        $old = AcademicYear::create(['name' => '2025-2026', 'semester' => 1, 'start_date' => '2025-08-01', 'end_date' => '2025-12-20', 'is_current' => false]);
        AcademicYear::create(['name' => '2026-2027', 'semester' => 1, 'start_date' => '2026-08-01', 'end_date' => '2027-01-31', 'is_current' => true]);
        $this->makeClass('TAUGHT-1', ['instructor_id' => $teacher->id]);
        $this->makeClass('OPEN-1', ['instructor_id' => null]);
        $this->makeClass('PAST-1', ['instructor_id' => null, 'academic_year_id' => $old->id]);

        $this->get(route('admin.subjects', ['teacher' => 'none']))->assertOk()
            ->assertSee('OPEN-1')->assertDontSee('TAUGHT-1')->assertDontSee('PAST-1');
    }

    public function test_the_overview_lists_what_needs_attention_and_links_to_it(): void
    {
        $this->get(route('admin.academic.overview'))->assertOk()->assertSee('Nothing needs attention');

        $teacher = $this->makeUser('teacher');
        $this->makeClass('OPEN-1', ['instructor_id' => null]);
        $this->makeClass('TAUGHT-1', ['instructor_id' => $teacher->id]);
        $this->makeUser('student', ['student_registration_pending' => true]);

        $this->get(route('admin.academic.overview'))->assertOk()
            ->assertDontSee('Nothing needs attention')
            ->assertSeeInOrder([route('admin.students', ['status' => 'pending']), 'Students waiting for approval', '1'], false)
            ->assertSeeInOrder([route('admin.subjects', ['teacher' => 'none']), 'Classes without a teacher', '1'], false)
            ->assertSeeInOrder([route('admin.class-terms.index'), 'Classes without a term', '2'], false);
    }

    public function test_auditors_do_not_get_links_to_approvals(): void
    {
        $this->makeUser('student', ['student_registration_pending' => true]);
        $this->signIn($this->makeUser('admin', ['admin_sub_role' => 'auditor', 'section' => null]));

        $this->get(route('admin.academic.overview'))->assertOk()->assertDontSee('Students waiting for approval');
    }

    public function test_lists_have_no_checkboxes_that_do_nothing(): void
    {
        $course = Course::create(['code' => 'BSCS', 'name' => 'Computer Science', 'department_id' => Department::create(['code' => 'CCS', 'name' => 'Computer Studies'])->id]);
        Section::create(['course_id' => $course->id, 'name' => 'BSCS-1A', 'year_level' => 1]);
        $this->makeUser('student');
        $this->makeUser('teacher');
        $this->makeClass('ANY-1');

        foreach (['admin.students', 'admin.teachers', 'admin.subjects', 'admin.sections.index'] as $page) {
            $this->get(route($page))->assertOk()->assertDontSee('type="checkbox"', false);
        }
    }

    public function test_the_map_style_comes_from_a_source_the_security_policy_allows(): void
    {
        $response = $this->get(route('admin.gps'))->assertOk();
        preg_match('/href="(https:\/\/[^\/"]+)[^"]*leaflet\.css"/', (string) $response->getContent(), $found);
        preg_match('/style-src([^;]*)/', (string) $response->headers->get('Content-Security-Policy'), $policy);

        $this->assertStringContainsString($found[1], $policy[1]);
    }

    public function test_the_map_pictures_come_from_sources_the_security_policy_allows(): void
    {
        $response = $this->get(route('admin.gps'))->assertOk()->assertSee('js/school-map.js', false);
        preg_match('/img-src([^;]*)/', (string) $response->headers->get('Content-Security-Policy'), $policy);
        $script = (string) file_get_contents(public_path('js/school-map.js'));

        foreach (['https://server.arcgisonline.com' => 'https://server.arcgisonline.com', 'https://{s}.tile.openstreetmap.org' => 'https://*.tile.openstreetmap.org'] as $used => $allowed) {
            $this->assertStringContainsString($used, $script);
            $this->assertStringContainsString($allowed, $policy[1]);
        }
    }

    public function test_page_links_after_a_live_student_search_open_the_students_page(): void
    {
        $password = bcrypt('password');
        for ($i = 0; $i < 101; $i++) {
            $this->makeUser('student', ['password' => $password, 'student_number' => sprintf('24%05d', $i)]);
        }

        $data = $this->getJson(route('admin.students.search', ['search' => 'Student']))->assertOk()->json();

        $this->assertSame(101, $data['total']);
        $this->assertStringContainsString(route('admin.students') . '?', $data['pagination']);
        $this->assertStringContainsString('page=2', $data['pagination']);
        $this->assertStringNotContainsString(route('admin.students.search'), $data['pagination']);
    }

    public function test_editing_a_term_starts_from_its_saved_dates(): void
    {
        AcademicYear::create(['name' => '2026-2027', 'semester' => 1, 'start_date' => '2026-08-01', 'end_date' => '2027-01-31', 'is_current' => true]);

        $html = html_entity_decode((string) $this->get(route('admin.academic-years.index'))->assertOk()->getContent());
        preg_match('/openEditModal\((\{.*?\})\)/', $html, $found);
        $term = json_decode($found[1], true);

        $this->assertSame(['2026-08-01', '2027-01-31'], [$term['start_date'], $term['end_date']]);
    }

    public function test_auditors_read_view_only_wording_on_schedules_and_imports(): void
    {
        app(\App\Services\FeatureFlagService::class)->set('feature.mis_import', true, $this->admin);
        $this->get(route('admin.class-schedules.index'))->assertOk()->assertSee('Set each class time');
        $this->get(route('admin.mis-imports.index'))->assertOk()->assertSee('Bring class lists from MIS');

        $this->flushSession();
        $this->signIn($this->makeUser('admin', ['admin_sub_role' => 'auditor', 'section' => null]));
        $this->get(route('admin.class-schedules.index'))->assertOk()
            ->assertSee('See each class time')->assertDontSee('Set each class time')->assertDontSee('Set Current Term')
            ->assertDontSee('<span>Announce</span>', false);
        $this->get(route('admin.mis-imports.index'))->assertOk()
            ->assertSee('See the class lists')->assertDontSee('Bring class lists from MIS');
    }

    public function test_only_reviewed_excuses_fold_up_so_pending_ones_keep_their_buttons(): void
    {
        $student = $this->makeUser('student', ['student_number' => '2411999']);
        foreach (['pending', 'rejected'] as $i => $status) {
            $attendance = \App\Models\Attendance::create(['user_id' => $student->id, 'subject_code' => 'FOLD1', 'date' => now()->subDays($i)->toDateString(), 'status' => 'Absent']);
            \App\Models\ExcuseSubmission::create(['user_id' => $student->id, 'attendance_id' => $attendance->id, 'reason' => 'Sick', 'description' => 'Fever', 'status' => $status]);
        }

        $this->get(route('admin.excuses', ['status' => 'pending']))->assertOk()
            ->assertDontSee('data-row-toggle', false)->assertSee('title="Approve Excuse"', false);
        $this->get(route('admin.excuses', ['status' => 'rejected']))->assertOk()
            ->assertSee('data-row-toggle', false)->assertSee('<span class="is-danger">Declined</span>', false);
    }
}
