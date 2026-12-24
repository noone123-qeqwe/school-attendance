<?php

namespace Tests\Feature;

use App\Models\AcademicYear;
use App\Models\Attendance;
use App\Models\AttendanceSession;
use App\Models\Subject;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Spatie\Activitylog\Models\Activity;
use Tests\Concerns\BuildsClasses;
use Tests\TestCase;

/** An administrator gives many classes a term at once. */
class BulkClassTermTest extends TestCase
{
    use BuildsClasses;
    use RefreshDatabase;

    private AcademicYear $first;
    private AcademicYear $second;
    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        // A Monday, after the 10:00-11:00 class has ended.
        Carbon::setTestNow(Carbon::parse('2026-09-07 15:00:00', 'Asia/Manila'));
        $this->first = $this->makeTerm(1, true, '2026-08-01', '2026-12-20');
        $this->second = $this->makeTerm(2, false, '2027-01-04', '2027-05-28');
        $this->admin = $this->makeAdmin();
    }

    /** @param array<int, Subject> $classes */
    private function save(array $classes, ?AcademicYear $to, ?AcademicYear $from = null, ?User $as = null): TestResponse
    {
        return $this->actingAs($as ?? $this->admin)->from(route('admin.class-terms.index'))->post(route('admin.class-terms.update'), [
            'classes' => array_map(fn (Subject $class) => $class->id, $classes),
            'from' => (string) ($from->id ?? 'none'),
            'to' => (string) ($to->id ?? 'none'),
        ]);
    }

    private function openSession(Subject $class): void
    {
        AttendanceSession::forceCreate([
            'subject_code' => $class->code, 'created_by' => $this->admin->id, 'token' => 'token-' . $class->code, 'active' => true,
            'expires_at' => now()->addHour(), 'session_ends_at' => now()->addHour(),
        ]);
    }

    public function test_the_page_lists_classes_without_a_term_one_semester_at_a_time(): void
    {
        $this->makeClass('OLD-1');
        $this->makeClass('OLD-2', ['semester' => 2]);
        $this->makeClass('HAS-1', ['academic_year_id' => $this->first->id]);
        $this->makeMisClass('1404', $this->first);

        $this->actingAs($this->admin)->get(route('admin.class-terms.index'))
            ->assertOk()->assertSee('OLD-1')->assertDontSee('OLD-2')->assertDontSee('HAS-1')->assertDontSee('WPD-1404')
            ->assertSee('value="' . $this->first->id . '"', false)
            ->assertSee('Subjects & enrollment');

        $this->get(route('admin.class-terms.index', ['semester' => 2]))
            ->assertOk()->assertSee('OLD-2')->assertDontSee('OLD-1');

        $this->get(route('admin.class-terms.index', ['semester' => 1, 'term' => $this->first->id]))
            ->assertOk()->assertSee('HAS-1')->assertDontSee('OLD-1')->assertDontSee('WPD-1404');
    }

    public function test_the_page_opens_on_a_semester_that_still_has_classes_without_a_term(): void
    {
        $this->makeClass('OLD-2', ['semester' => 2]);

        $this->actingAs($this->admin)->get(route('admin.class-terms.index'))->assertOk()->assertSee('OLD-2');
    }

    public function test_only_the_chosen_classes_get_the_term_and_it_is_logged(): void
    {
        [$a, $b, $left] = [$this->makeClass('OLD-1'), $this->makeClass('OLD-2'), $this->makeClass('OLD-3')];

        $this->save([$a, $b], $this->first)->assertRedirect()->assertSessionHasNoErrors()->assertSessionHas('success');

        $this->assertSame($this->first->id, $a->fresh()->academic_year_id);
        $this->assertSame($this->first->id, $b->fresh()->academic_year_id);
        $this->assertNull($left->fresh()->academic_year_id);
        $log = Activity::where('log_name', 'academic')->latest('id')->firstOrFail();
        $this->assertSame($this->admin->id, (int) $log->causer_id);
        $this->assertSame(['OLD-1', 'OLD-2'], $log->properties['classes']);
    }

    public function test_absences_stop_after_the_semester_changes(): void
    {
        $student = $this->makeUser('student');
        $class = $this->makeClass('OLD-1', ['section' => 'X']);
        $this->enroll($student, $class);
        $this->save([$class], $this->first)->assertSessionHasNoErrors();

        $this->post(route('admin.academic-years.set-current', $this->second));
        $this->artisan('attendance:mark-absent')->assertSuccessful();

        $this->assertSame(0, Attendance::where('user_id', $student->id)->count());
    }

    public function test_classes_can_be_moved_back_to_no_term(): void
    {
        $class = $this->makeClass('HAS-1', ['academic_year_id' => $this->first->id]);

        $this->save([$class], null, $this->first)->assertSessionHasNoErrors();

        $this->assertNull($class->fresh()->academic_year_id);
    }

    public function test_a_term_of_another_semester_is_refused_for_all(): void
    {
        [$a, $b] = [$this->makeClass('OLD-1'), $this->makeClass('OLD-2', ['semester' => 2])];

        $this->save([$a, $b], $this->first)->assertSessionHasErrors('classes');

        $this->assertNull($a->fresh()->academic_year_id);
        $this->assertNull($b->fresh()->academic_year_id);
    }

    public function test_mis_classes_keep_their_term(): void
    {
        $class = $this->makeMisClass('1404', $this->first);

        $this->save([$class], null, $this->first)->assertSessionHasErrors('classes');

        $this->assertSame($this->first->id, $class->fresh()->academic_year_id);
    }

    public function test_nothing_changes_when_a_class_was_changed_meanwhile(): void
    {
        [$a, $b] = [$this->makeClass('OLD-1'), $this->makeClass('OLD-2')];
        $b->update(['academic_year_id' => $this->first->id]);

        $this->save([$a, $b], $this->first)->assertSessionHasErrors('classes');

        $this->assertNull($a->fresh()->academic_year_id);
    }

    public function test_open_attendance_blocks_only_a_change_that_would_stop_the_class(): void
    {
        $stops = $this->makeClass('OLD-2', ['semester' => 2]);
        $keeps = $this->makeClass('OLD-1');
        $this->openSession($stops);
        $this->openSession($keeps);

        $this->save([$stops], $this->second)->assertSessionHasErrors('classes');
        $this->assertNull($stops->fresh()->academic_year_id);

        $this->save([$keeps], $this->first)->assertSessionHasNoErrors();
        $this->assertSame($this->first->id, $keeps->fresh()->academic_year_id);
    }

    public function test_classes_and_a_term_must_be_chosen(): void
    {
        $class = $this->makeClass('OLD-1');

        $this->save([], $this->first)->assertSessionHasErrors('classes');
        $this->actingAs($this->admin)->post(route('admin.class-terms.update'), ['classes' => [$class->id], 'from' => 'none', 'to' => ''])->assertSessionHasErrors('to');
        $this->post(route('admin.class-terms.update'), ['classes' => [$class->id], 'from' => 'none', 'to' => '9999'])->assertSessionHasErrors('to');
    }

    public function test_auditors_can_look_but_not_change_and_others_cannot_open_it(): void
    {
        $class = $this->makeClass('OLD-1');
        $auditor = $this->makeUser('admin', ['admin_sub_role' => 'auditor']);

        $this->actingAs($auditor)->get(route('admin.class-terms.index'))->assertOk()->assertSee('OLD-1')->assertDontSee('name="to"', false);
        $this->save([$class], $this->first, null, $auditor);
        $this->assertNull($class->fresh()->academic_year_id);

        $this->flushSession();
        $this->assertNotSame(200, $this->actingAs($this->makeUser('teacher'))->get(route('admin.class-terms.index'))->status());
    }

    public function test_the_terms_page_warns_while_classes_have_no_term(): void
    {
        $class = $this->makeClass('OLD-1');

        $this->actingAs($this->admin)->get(route('admin.academic-years.index'))->assertOk()->assertSee('1 class has no term')->assertSee(route('admin.class-terms.index'));

        $class->update(['academic_year_id' => $this->first->id]);
        $this->get(route('admin.academic-years.index'))->assertOk()->assertDontSee('has no term');
    }

    public function test_page_scripts_are_allowed_by_the_security_policy(): void
    {
        $this->makeClass('OLD-1');
        $html = (string) $this->actingAs($this->admin)->get(route('admin.class-terms.index'))->getContent();

        $this->assertMatchesRegularExpression('/<script nonce="[^"]+">[^<]*classTermAll/', $html);
    }
}
