<?php

namespace Tests\Feature;

use App\Actions\Attendance\CalculateMissedAttendanceAction;
use App\Models\AcademicYear;
use App\Models\Attendance;
use App\Models\AttendanceSession;
use App\Models\Subject;
use App\Models\User;
use App\Services\SchedulePublicationService;
use App\Services\StudentScheduleService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsClasses;
use Tests\TestCase;

/** A class that belongs to a term runs only while that term is current. */
class ClassTermTest extends TestCase
{
    use BuildsClasses;
    use RefreshDatabase;

    private AcademicYear $current;
    private AcademicYear $other;

    protected function setUp(): void
    {
        parent::setUp();
        // A Monday, after the 10:00-11:00 class has ended.
        Carbon::setTestNow(Carbon::parse('2026-09-07 15:00:00', 'Asia/Manila'));
        $this->current = $this->makeTerm(1, true, '2026-08-01', '2026-12-20');
        $this->other = $this->makeTerm(2, false, '2027-01-04', '2027-05-28');
    }

    public function test_admin_and_teacher_forms_read_day_text_the_same_way(): void
    {
        $form = ['name' => 'Algorithms', 'year_level' => 2, 'semester' => 1, 'course' => 'BSCS', 'section' => 'A', 'days' => 'Tues/Thurs', 'start_time' => '09:00', 'end_time' => '10:30'];

        $this->actingAs($this->makeAdmin())->post(route('admin.subjects.store'), ['code' => 'ADMIN-1'] + $form)->assertSessionHasNoErrors();
        $this->flushSession();
        $this->actingAs($this->makeUser('teacher'))->post(route('teacher.subjects.store'), ['code' => 'TEACH-1'] + $form)->assertSessionHasNoErrors()->assertRedirect(route('teacher.classroom.index'));

        foreach (['ADMIN-1', 'TEACH-1'] as $code) {
            $this->assertSame(['Tuesday', 'Thursday'], Subject::where('code', $code)->firstOrFail()->schedules()->orderBy('id')->pluck('day')->all());
        }
    }

    private function absences(User $student): int
    {
        return Attendance::where('user_id', $student->id)->where('status', 'Absent')->count();
    }

    public function test_a_class_in_the_current_term_marks_absences(): void
    {
        $student = $this->makeUser('student');
        $this->enroll($student, $this->makeClass('NOW-1', ['section' => 'X', 'academic_year_id' => $this->current->id]));

        $this->artisan('attendance:mark-absent')->assertSuccessful();

        $this->assertSame(1, $this->absences($student));
    }

    public function test_a_class_from_another_term_marks_no_absences(): void
    {
        $student = $this->makeUser('student');
        $this->enroll($student, $this->makeClass('OLD-1', ['section' => 'X', 'academic_year_id' => $this->other->id]));

        $this->artisan('attendance:mark-absent')->assertSuccessful();

        $this->assertSame(0, $this->absences($student));
    }

    public function test_a_class_without_a_term_keeps_marking_absences(): void
    {
        $student = $this->makeUser('student');
        $this->enroll($student, $this->makeClass('LEGACY-1', ['section' => 'X', 'semester' => 2]));

        $this->artisan('attendance:mark-absent')->assertSuccessful();

        $this->assertSame(1, $this->absences($student));
    }

    public function test_no_absences_before_the_term_starts(): void
    {
        $this->current->update(['start_date' => '2026-09-14']);
        $student = $this->makeUser('student');
        $this->enroll($student, $this->makeClass('EARLY-1', ['section' => 'X', 'academic_year_id' => $this->current->id]));

        $this->artisan('attendance:mark-absent')->assertSuccessful();

        $this->assertSame(0, $this->absences($student));
    }

    public function test_absences_are_marked_on_the_last_day_of_the_term_but_not_after(): void
    {
        $student = $this->makeUser('student');
        $this->enroll($student, $this->makeClass('LAST-1', ['section' => 'X', 'academic_year_id' => $this->current->id]));

        $this->current->update(['end_date' => '2026-09-06']);
        $this->artisan('attendance:mark-absent')->assertSuccessful();
        $this->assertSame(0, $this->absences($student));

        $this->current->update(['end_date' => '2026-09-07']);
        $this->artisan('attendance:mark-absent')->assertSuccessful();
        $this->assertSame(1, $this->absences($student));
    }

    public function test_missed_class_totals_stop_at_the_end_of_the_term(): void
    {
        $this->current->update(['end_date' => '2026-08-31']);
        $student = $this->makeUser('student');
        $this->enroll($student, $this->makeClass('MISS-1', ['section' => 'X', 'academic_year_id' => $this->current->id]));

        // Enrolled 10 Aug at 08:00, so Mondays 10, 17, 24 and 31 Aug count and 7 Sep does not.
        $this->assertSame(4, app(CalculateMissedAttendanceAction::class)->execute($student));
    }

    public function test_students_see_only_classes_of_the_current_term(): void
    {
        $student = $this->makeUser('student');
        $this->enroll($student, $this->makeClass('NOW-1', ['section' => 'X', 'academic_year_id' => $this->current->id]));
        $this->enroll($student, $this->makeClass('NEXT-1', ['section' => 'X', 'academic_year_id' => $this->other->id]));
        $this->enroll($student, $this->makeClass('LEGACY-1', ['section' => 'X', 'semester' => 2]));

        $codes = app(StudentScheduleService::class)->subjectsFor($student)->pluck('code')->sort()->values()->all();

        $this->assertSame(['LEGACY-1', 'NOW-1'], $codes);
    }

    public function test_teacher_class_lists_show_only_classes_of_the_current_term(): void
    {
        $teacher = $this->makeUser('teacher');
        $this->makeClass('NOW-1', ['section' => 'X', 'academic_year_id' => $this->current->id, 'instructor_id' => $teacher->id]);
        $this->makeClass('NEXT-1', ['section' => 'X', 'academic_year_id' => $this->other->id, 'instructor_id' => $teacher->id]);

        foreach (['teacher.classroom.index', 'teacher.dashboard', 'teacher.offline.roster'] as $route) {
            $this->actingAs($teacher)->get(route($route))
                ->assertOk()
                ->assertSee('NOW-1')
                ->assertDontSee('NEXT-1');
        }
    }

    public function test_attendance_cannot_start_for_a_class_from_another_term(): void
    {
        $teacher = $this->makeUser('teacher');
        $this->makeClass('NEXT-1', ['section' => 'X', 'academic_year_id' => $this->other->id, 'instructor_id' => $teacher->id]);

        $this->actingAs($teacher)
            ->postJson(route('teacher.qr.start'), ['subject_code' => 'NEXT-1', 'radius_meters' => 0])
            ->assertStatus(422)
            ->assertJsonPath('message', 'This class belongs to a term that is not current. Attendance cannot be started.');

        $this->assertSame(0, AttendanceSession::count());
    }

    public function test_publishing_a_term_leaves_out_the_same_semester_of_another_year(): void
    {
        $nextYear = AcademicYear::create([
            'name' => '2027-2028', 'semester' => 1, 'start_date' => '2027-08-01', 'end_date' => '2027-12-20', 'is_current' => false,
        ]);
        $this->makeClass('NOW-1', ['section' => 'X', 'academic_year_id' => $this->current->id]);
        $this->makeClass('LATER-1', ['section' => 'X', 'academic_year_id' => $nextYear->id]);
        $this->makeClass('LEGACY-1', ['section' => 'X']);

        $this->assertSame(2, app(SchedulePublicationService::class)->status($this->current)['subject_count']);
    }

    public function test_a_term_with_classes_cannot_be_deleted(): void
    {
        $this->makeClass('NEXT-1', ['section' => 'X', 'academic_year_id' => $this->other->id]);

        $this->actingAs($this->makeAdmin())
            ->delete(route('admin.academic-years.destroy', $this->other))
            ->assertSessionHas('error');

        $this->assertModelExists($this->other);
    }
}
