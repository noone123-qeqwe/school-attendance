<?php

namespace Tests\Feature;

use App\Models\AcademicYear;
use App\Models\Attendance;
use App\Models\Course;
use App\Models\Department;
use App\Models\Section;
use App\Models\Subject;
use App\Models\User;
use App\Services\SubjectRosterService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * One school year from an empty system, through the real pages: the admin sets up the school, the teacher
 * marks a class, the student and guardian see it, and a closed account stays out until it is opened again.
 */
class SchoolSetupJourneyTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'Journey#Pass2026';

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function asActor(User $user): self
    {
        $this->flushSession();

        return $this->actingAs($user);
    }

    private function signIn(string $name, string $password = self::PASSWORD)
    {
        $this->app['auth']->guard('web')->logout();
        $this->flushSession();

        return $this->post(route('login.submit'), ['identifier' => $name, 'password' => $password]);
    }

    private function account(string $role, string $name, array $extra = []): User
    {
        return User::forceCreate($extra + [
            'name' => $name, 'email' => strtolower(str_replace(' ', '.', $name)) . '@example.test', 'role' => $role,
            'password' => Hash::make(self::PASSWORD), 'is_active' => true, 'must_change_password' => false, 'email_verified_at' => now(),
        ]);
    }

    public function test_a_school_year_from_setup_to_guardian_view(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-09-07 09:05', 'Asia/Manila'));
        $admin = $this->account('admin', 'Journey Admin', ['admin_sub_role' => User::ADMIN_SUB_ROLE_FULL]);

        // Admin: academic data.
        $this->asActor($admin)->post(route('admin.academic-years.store'), ['name' => '2026-2027', 'semester' => 1, 'start_date' => '2026-08-01', 'end_date' => '2026-12-31', 'is_current' => 1])->assertSessionHasNoErrors();
        $this->assertTrue((bool) AcademicYear::sole()->is_current);
        $this->post(route('admin.departments.store'), ['name' => 'Computing', 'code' => 'COMP'])->assertSessionHasNoErrors();
        $this->post(route('admin.courses.store'), ['department_id' => Department::sole()->id, 'code' => 'BSJT', 'name' => 'Journey Course'])->assertSessionHasNoErrors();
        $this->post(route('admin.sections.store'), ['course_id' => Course::where('code', 'BSJT')->sole()->id, 'year_level' => 1, 'name' => 'A'])->assertSessionHasNoErrors();
        $section = Section::sole();

        // Admin: teacher, class and students.
        $this->post(route('admin.teacher.store'), ['role' => 'teacher', 'name' => 'Journey Teacher', 'email' => 'journeyteacher@gmail.com', 'employee_id' => 'T-JRN-1', 'password' => self::PASSWORD, 'password_confirmation' => self::PASSWORD])->assertSessionHasNoErrors();
        $teacher = User::where('employee_id', 'T-JRN-1')->sole();
        $this->post(route('admin.subjects.store'), ['code' => 'JRN101', 'name' => 'Journey Class', 'year_level' => 1, 'semester' => 1, 'course' => 'BSJT', 'section' => 'A', 'days' => 'Mon', 'start_time' => '09:00', 'end_time' => '10:30', 'instructor_id' => $teacher->id])->assertSessionHasNoErrors();
        $subject = Subject::where('code', 'JRN101')->sole();
        $this->assertSame($teacher->id, (int) $subject->instructor_id);

        $form = ['role' => 'student', 'name' => 'Journey Student', 'email' => 'journeystudent@gmail.com', 'student_number' => '9912345', 'course' => 'BSJT', 'year_level' => 1, 'semester' => '1', 'section_id' => $section->id, 'password' => self::PASSWORD, 'password_confirmation' => self::PASSWORD];
        $this->post(route('admin.student.store'), $form)->assertSessionHasErrors('email'); // Email not confirmed yet.
        $this->assertSame(0, User::where('role', 'student')->count());
        $this->withSession(['admin_reg_email_verified' => 'journeystudent@gmail.com'])->post(route('admin.student.store'), $form)->assertSessionHasNoErrors();
        $student = User::where('student_number', '9912345')->sole();
        $this->post(route('admin.enrollments.store', $subject), ['student_id' => $student->id])->assertSessionHasNoErrors();
        $this->assertSame([$student->id], SubjectRosterService::studentIds(collect([$subject->refresh()])));

        // Guardian linked to one student only.
        $guardian = $this->account('parent', 'Journey Guardian');
        $stranger = $this->account('student', 'Other Student', ['student_number' => '9912346', 'course' => 'BSJT', 'year_level' => 1, 'section' => 'B']);
        $this->post(route('admin.student.link_parent', $student), ['parent_id' => $guardian->id])->assertSessionHas('success');

        // A new teacher must choose their own password before anything else.
        $this->signIn('journeyteacher@gmail.com');
        $this->assertAuthenticatedAs($teacher);
        $this->getJson(route('teacher.classroom.index'))->assertStatus(403)->assertJson(['must_change_password' => true]);
        User::whereKey([$teacher->id, $student->id])->update(['must_change_password' => false]);

        // Teacher marks the class; student and guardian see it, nobody else's record is open to them.
        $this->asActor($teacher->refresh())->get(route('teacher.classroom.index'))->assertOk()->assertSee('JRN101');
        $this->post(route('teacher.classroom.attendance.store', 'JRN101'), ['date' => '2026-09-07', 'attendance' => [$student->id => 'Late', $stranger->id => 'Present']]);
        $this->post(route('teacher.classroom.attendance.store', 'JRN101'), ['date' => '2026-09-07', 'attendance' => [$student->id => 'Late']])->assertSessionHasNoErrors();
        $this->assertSame([[$student->id, 'Late']], Attendance::get()->map(fn ($row) => [(int) $row->user_id, $row->status])->all());

        $this->asActor($student->refresh())->getJson(route('attendance.history.data'))->assertOk()->assertSee('JRN101')->assertSee('Late');
        $this->asActor($guardian)->followingRedirects()->get(route('parent.child', $student))->assertOk()->assertSee('Journey Student')->assertSee('JRN101');
        $this->asActor($guardian)->getJson(route('parent.child', $stranger))->assertForbidden();
        $this->asActor($student)->getJson(route('admin.subjects'))->assertForbidden();

        // A closed account cannot sign in, keeps its records, and works again once reopened.
        $this->asActor($admin)->patch(route('admin.student.deactivate', $student))->assertSessionHas('success');
        $this->signIn('9912345');
        $this->assertGuest();
        $this->assertSame(1, Attendance::where('user_id', $student->id)->count());
        $this->asActor($admin)->patch(route('admin.student.reactivate', $student->id))->assertSessionHas('success');
        $this->signIn('9912345');
        $this->assertAuthenticatedAs($student->refresh());
    }
}
