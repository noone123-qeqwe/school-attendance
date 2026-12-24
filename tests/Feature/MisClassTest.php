<?php

namespace Tests\Feature;

use App\Models\AcademicYear;
use App\Models\Course;
use App\Models\Department;
use App\Models\Section;
use App\Models\Subject;
use App\Services\AnalyticsService;
use App\Services\FeatureFlagService;
use App\Services\SchedulePublicationService;
use App\Services\SubjectRosterService;
use Carbon\Carbon;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsClasses;
use Tests\TestCase;

/** Rules for classes that come from an MIS document. */
class MisClassTest extends TestCase
{
    use BuildsClasses;
    use RefreshDatabase;

    private AcademicYear $current;
    private AcademicYear $other;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-09-07 15:00:00', 'Asia/Manila'));
        $this->current = $this->makeTerm(1, true, '2026-08-01', '2026-12-20');
        $this->other = $this->makeTerm(2, false, '2027-01-04', '2027-05-28');
    }

    public function test_the_import_switch_is_off_by_default(): void
    {
        $this->assertFalse(app(FeatureFlagService::class)->enabled('feature.mis_import'));
        $this->assertArrayHasKey('feature.mis_import', FeatureFlagService::DEFAULTS);
    }

    public function test_a_section_number_is_unique_within_a_term(): void
    {
        $this->makeMisClass('1404', $this->current);

        $this->expectException(UniqueConstraintViolationException::class);
        $this->makeMisClass('1404', $this->current, ['code' => 'OTHER-1404']);
    }

    public function test_a_section_number_can_be_used_again_in_another_term(): void
    {
        $this->makeMisClass('1404', $this->current);
        $this->makeMisClass('1404', $this->other, ['code' => 'WPD-1404-B']);

        $this->assertSame(2, Subject::where('mis_section_no', '1404')->count());
    }

    public function test_only_enrolled_students_are_on_the_class_list(): void
    {
        $class = $this->makeMisClass('1404', $this->current, ['course' => 'BSCS']);
        $enrolled = $this->makeUser('student');
        $this->enroll($enrolled, $class);
        // Same course, year and semester, and a profile section that equals the MIS number.
        $lookalike = $this->makeUser('student', ['section' => '1404']);

        $this->assertSame([$enrolled->id], $class->getAllStudents()->modelKeys());
        $this->assertTrue($class->hasStudent($enrolled));
        $this->assertFalse($class->hasStudent($lookalike));
        $this->assertSame([], $lookalike->getAllSubjects()->modelKeys());
        $this->assertSame([$enrolled->id], SubjectRosterService::studentIds(collect([$class])));
        $this->assertSame(1, SubjectRosterService::rosterSummary(collect([$class]))['unique_total']);
    }

    public function test_the_enrollment_backfill_skips_imported_classes(): void
    {
        $class = $this->makeMisClass('1404', $this->current);
        $this->makeUser('student', ['section' => '1404']);

        $this->artisan('enrollments:backfill')->assertSuccessful();

        $this->assertDatabaseMissing('enrollments', ['subject_id' => $class->id]);
    }

    public function test_a_teacher_cannot_change_or_delete_an_imported_class(): void
    {
        $teacher = $this->makeUser('teacher');
        $class = $this->makeMisClass('1404', $this->current, ['instructor_id' => $teacher->id]);

        $this->actingAs($teacher)->get(route('teacher.subjects.edit', $class))->assertRedirect()->assertSessionHas('error');
        $this->actingAs($teacher)->put(route('teacher.subjects.update', $class), [
            'code' => 'WPD-1404', 'name' => 'Renamed', 'year_level' => 3, 'semester' => 1, 'section' => '1404',
            'days' => 'T', 'start_time' => '13:00', 'end_time' => '14:00',
        ])->assertSessionHas('error');
        $this->actingAs($teacher)->delete(route('teacher.subjects.destroy', $class))->assertSessionHas('error');

        $this->assertSame('Class WPD-1404', $class->fresh()->name);
        $this->assertSame(['Monday'], $class->schedules()->pluck('day')->all());
    }

    public function test_teacher_pages_do_not_offer_to_edit_an_imported_class(): void
    {
        $teacher = $this->makeUser('teacher');
        $imported = $this->makeMisClass('1404', $this->current, ['instructor_id' => $teacher->id]);
        $own = $this->makeClass('OWN-1', ['section' => 'A', 'instructor_id' => $teacher->id]);

        $this->actingAs($teacher)->get(route('teacher.classroom.index'))->assertOk()
            ->assertSee(route('teacher.subjects.edit', $own))
            ->assertDontSee(route('teacher.subjects.edit', $imported));
        $this->actingAs($teacher)->get(route('teacher.classroom.show', $imported->code))->assertOk()
            ->assertDontSee(route('teacher.subjects.edit', $imported));
    }

    public function test_an_admin_edit_keeps_the_imported_schedule_and_identity(): void
    {
        $admin = $this->makeAdmin();
        $class = $this->makeMisClass('1404', $this->current, ['course' => 'BSCS']);
        $form = ['code' => 'WPD-1404', 'name' => 'Better title', 'year_level' => 3, 'semester' => 1, 'course' => 'BSCS', 'section' => '1404'];

        $this->actingAs($admin)->put(route('admin.subjects.update', $class), $form)->assertSessionHasNoErrors();
        $this->assertSame('Better title', $class->fresh()->name);
        $this->assertSame(['511'], $class->schedules()->pluck('room')->all());

        foreach (['code' => 'WPD-9', 'semester' => 2, 'section' => 'A'] as $field => $value) {
            $this->actingAs($admin)
                ->put(route('admin.subjects.update', $class), array_merge($form, [$field => $value]))
                ->assertSessionHasErrors($field);
        }
    }

    public function test_the_admin_schedule_page_lists_imported_classes(): void
    {
        $this->makeMisClass('1404', $this->current, ['instructor_id' => $this->makeUser('teacher', ['name' => 'Rosa Reyes'])->id]);
        $this->makeClass('LEGACY-1', ['section' => 'A']);
        $admin = $this->makeAdmin();

        $this->actingAs($admin)->get(route('admin.class-schedules.index'))->assertOk()
            ->assertViewHas('misSlots', fn ($slots) => $slots->pluck('subject.code')->all() === ['WPD-1404'])
            ->assertSee('Classes from MIS')
            ->assertSee('Rosa Reyes');

        $this->actingAs($admin)->get(route('admin.class-schedules.index', ['day' => 'Friday']))->assertOk()
            ->assertViewHas('misSlots', fn ($slots) => $slots->isEmpty());
        $this->actingAs($admin)->get(route('admin.class-schedules.index', ['search' => 'reyes']))->assertOk()
            ->assertViewHas('misSlots', fn ($slots) => $slots->count() === 1);
    }

    public function test_the_admin_schedule_page_is_unchanged_without_imported_classes(): void
    {
        $this->makeClass('LEGACY-1', ['section' => 'A']);

        $this->actingAs($this->makeAdmin())->get(route('admin.class-schedules.index'))->assertOk()
            ->assertDontSee('Classes from MIS');
    }

    public function test_the_overview_counts_imported_classes_of_the_current_term(): void
    {
        $this->makeMisClass('1404', $this->current);
        $this->makeMisClass('1500', $this->other);
        $this->makeClass('LEGACY-1', ['section' => 'A']);

        $this->assertSame(1, app(AnalyticsService::class)->getAcademicOverviewData()['activeClassCount']);
    }

    public function test_renaming_a_student_block_does_not_rename_an_imported_class(): void
    {
        $department = Department::create(['name' => 'Computing', 'code' => 'CCS']);
        $course = Course::create(['name' => 'Computer Science', 'code' => 'BSCS', 'department_id' => $department->id]);
        $block = Section::create(['name' => '1404', 'course_id' => $course->id, 'year_level' => 3]);
        $class = $this->makeMisClass('1404', $this->current, ['course' => 'BSCS']);

        $this->actingAs($this->makeAdmin())
            ->put(route('admin.sections.update', $block), ['name' => 'B', 'course_id' => $course->id, 'year_level' => 3])
            ->assertSessionHasNoErrors();

        $this->assertSame('B', $block->fresh()->name);
        $this->assertSame('1404', $class->fresh()->section);
    }

    public function test_the_publish_summary_counts_imported_schedules_next_to_block_schedules(): void
    {
        $teacher = $this->makeUser('teacher');
        $this->makeMisClass('1404', $this->current);
        $slot = array_merge($this->newSlot($teacher->id, '700'), ['day_of_week' => 'Tuesday']);
        $this->actingAs($this->makeAdmin())->post(route('admin.class-schedules.store'), $slot)->assertSessionHasNoErrors();

        $this->assertSame(2, app(SchedulePublicationService::class)->status($this->current)['schedule_count']);
    }

    /** @return array{subject_id: int, teacher_id: int, section_id: int, day_of_week: string, start_time: string, end_time: string, room: string} */
    private function newSlot(int $teacherId, string $room): array
    {
        $department = Department::create(['name' => 'Computing', 'code' => 'CCS']);
        $course = Course::create(['name' => 'Computer Science', 'code' => 'BSCS', 'department_id' => $department->id]);
        $section = Section::create(['name' => 'A', 'course_id' => $course->id, 'year_level' => 3]);
        $subject = Subject::create(['code' => 'NEW-1', 'name' => 'New', 'year_level' => 3, 'semester' => 1, 'course' => 'BSCS', 'section' => 'A']);

        return [
            'subject_id' => $subject->id, 'teacher_id' => $teacherId, 'section_id' => $section->id,
            'day_of_week' => 'Monday', 'start_time' => '10:30', 'end_time' => '11:30', 'room' => $room,
        ];
    }

    public function test_a_new_schedule_cannot_use_a_teacher_busy_with_an_imported_class(): void
    {
        $teacher = $this->makeUser('teacher');
        $this->makeMisClass('1404', $this->current, ['instructor_id' => $teacher->id]);

        $this->actingAs($this->makeAdmin())
            ->post(route('admin.class-schedules.store'), $this->newSlot($teacher->id, '700'))
            ->assertSessionHasErrors(['room' => 'This teacher already has a class scheduled during this time slot on Monday.']);
    }

    public function test_a_new_schedule_cannot_use_a_room_booked_by_an_imported_class(): void
    {
        $this->makeMisClass('1404', $this->current);

        $this->actingAs($this->makeAdmin())
            ->post(route('admin.class-schedules.store'), $this->newSlot($this->makeUser('teacher')->id, ' 511 '))
            ->assertSessionHasErrors(['room' => 'This room is already booked during this time slot on Monday.']);
    }

    public function test_an_imported_class_from_another_term_does_not_block_a_new_schedule(): void
    {
        $teacher = $this->makeUser('teacher');
        $this->makeMisClass('1500', $this->other, ['instructor_id' => $teacher->id]);

        $this->actingAs($this->makeAdmin())
            ->post(route('admin.class-schedules.store'), $this->newSlot($teacher->id, '511'))
            ->assertSessionHasNoErrors();
    }
}
