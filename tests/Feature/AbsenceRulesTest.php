<?php

namespace Tests\Feature;

use App\Actions\Attendance\CalculateMissedAttendanceAction;
use App\Models\Attendance;
use App\Models\AttendanceSession;
use App\Models\ClassSchedule;
use App\Models\Course;
use App\Models\Department;
use App\Models\Section;
use App\Models\Subject;
use App\Models\User;
use App\Services\AttendanceAutoCloseService;
use Carbon\Carbon;
use Illuminate\Broadcasting\BroadcastEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\BuildsClasses;
use Tests\TestCase;

/** Nobody is Present or Absent in a class that they did not attend or do not have. */
class AbsenceRulesTest extends TestCase
{
    use BuildsClasses;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // A Monday, after the 10:00-11:00 class has ended.
        Carbon::setTestNow(Carbon::parse('2026-09-07 15:00:00', 'Asia/Manila'));
    }

    private function absences(User $student): int
    {
        return Attendance::where('user_id', $student->id)->where('status', 'Absent')->count();
    }

    private function record(User $student, string $status, Subject $subject): Attendance
    {
        return Attendance::forceCreate(['user_id' => $student->id, 'subject_id' => $subject->id, 'subject_code' => $subject->code, 'date' => '2026-09-07', 'status' => $status, 'excused' => false]);
    }

    private function closeSessionFor(Subject $subject): void
    {
        $session = AttendanceSession::create([
            'subject_code' => $subject->code, 'active' => true, 'session_code' => '123456',
            'token' => AttendanceSession::generateToken($subject->code),
            'created_by' => $this->makeUser('teacher')->id,
            'session_ends_at' => now()->subMinutes(5), 'expires_at' => now()->subMinutes(5),
        ]);
        DB::table('attendance_sessions')->where('id', $session->id)->update(['created_at' => now()->subHour()]);
        app(AttendanceAutoCloseService::class)->closeExpiredSessions();
        $this->assertFalse((bool) $session->fresh()->active);
    }

    private function sectionSlot(Subject $subject, string $section): void
    {
        $course = Course::firstOrCreate(['code' => 'BSCS'], ['name' => 'Computer Science', 'department_id' => Department::create(['code' => 'CCS', 'name' => 'Computer Studies'])->id]);
        $row = Section::forceCreate(['course_id' => $course->id, 'name' => $section, 'year_level' => 3]);
        ClassSchedule::create(['subject_id' => $subject->id, 'teacher_id' => $this->makeUser('teacher')->id, 'section_id' => $row->id, 'room' => '1', 'day_of_week' => 'Monday', 'start_time' => '10:00', 'end_time' => '11:00']);
    }

    public function test_closing_a_session_skips_students_who_do_not_have_the_class(): void
    {
        $subject = $this->makeClass('SECT-1');
        $this->sectionSlot($subject, 'A');
        $inClass = $this->makeUser('student', ['section' => 'A']);
        $otherSection = $this->makeUser('student', ['section' => 'B']);
        $noSection = $this->makeUser('student', ['section' => null]);

        $this->closeSessionFor($subject);

        $this->assertSame([1, 0, 0], [$this->absences($inClass), $this->absences($otherSection), $this->absences($noSection)]);
    }

    public function test_a_class_without_any_time_marks_only_students_placed_in_it(): void
    {
        $subject = $this->makeClass('NOTIME-1');
        $subject->schedules()->delete();
        $placed = $this->makeUser('student');
        $this->enroll($placed, $subject);
        $newAccount = $this->makeUser('student');

        $this->closeSessionFor($subject);

        $this->assertSame([1, 0], [$this->absences($placed), $this->absences($newAccount)]);
    }

    public function test_a_class_added_in_the_afternoon_marks_nobody_absent_that_morning(): void
    {
        $student = $this->makeUser('student');
        $subject = $this->makeClass('NEW-1');
        DB::table('schedules')->where('subject_id', $subject->id)->update(['created_at' => now()->subMinutes(30)]);

        $this->artisan('attendance:mark-absent')->assertSuccessful();

        $this->assertSame(0, $this->absences($student));
    }

    /** It runs every half hour over all classes of the day, so students who are done must not be asked about again. */
    public function test_a_later_sweep_does_not_ask_the_database_about_every_student_again(): void
    {
        $subject = $this->makeClass('BIG-1');
        $students = collect(range(1, 12))->map(fn () => $this->makeUser('student'));
        $came = $students->shift();
        $this->record($came, 'Present', $subject);
        $removed = $students->shift();
        $this->record($removed, 'Late', $subject)->delete();

        $this->artisan('attendance:mark-absent')->assertSuccessful();
        $this->assertSame(10, Attendance::where('status', 'Absent')->count());
        $this->assertSame([0, 0], [$this->absences($came), $this->absences($removed)]);

        DB::enableQueryLog();
        $this->artisan('attendance:mark-absent')->assertSuccessful();
        $perStudent = collect(DB::getQueryLog())->filter(fn (array $q) => preg_match('/attendances.*user_id. = \?/s', $q['query']))->count();
        DB::disableQueryLog();

        $this->assertSame(0, $perStudent);
        $this->assertSame(10, Attendance::where('status', 'Absent')->count());
    }

    /** Without a live connection nobody can receive these, and every one would still be a job for the server. */
    public function test_live_updates_are_only_queued_when_there_is_a_live_connection(): void
    {
        $this->makeClass('LIVE-1');
        $this->makeUser('student');
        $sent = fn (): int => Queue::pushed(BroadcastEvent::class)->count();
        Queue::fake();

        $this->artisan('attendance:mark-absent')->assertSuccessful();
        $this->assertSame(1, Attendance::where('status', 'Absent')->count());
        $this->assertSame(0, $sent());

        config(['broadcasting.default' => 'reverb']);
        Attendance::query()->forceDelete();
        $this->artisan('attendance:mark-absent')->assertSuccessful();
        $this->assertSame(1, $sent());
    }

    public function test_a_class_was_not_missed_before_it_was_added(): void
    {
        $student = $this->makeUser('student');
        $subject = $this->makeClass('NEW-2');
        DB::table('subjects')->where('id', $subject->id)->update(['created_at' => '2026-09-05 08:00:00']);

        $this->assertSame(['NEW-2' => 1], app(CalculateMissedAttendanceAction::class)->executePerSubject($student));
    }

    public function test_the_teacher_form_starts_with_nobody_marked_and_saves_only_marked_students(): void
    {
        $form = File::get(resource_path('views/teacher/classroom/partials/attendance-sessions-tab.blade.php'));
        $this->assertDoesNotMatchRegularExpression('/type="radio"[^>]*\schecked/', $form);

        $teacher = $this->makeUser('teacher');
        $subject = $this->makeClass('FORM-1', ['instructor_id' => $teacher->id]);
        $marked = $this->makeUser('student');
        $untouched = $this->makeUser('student');
        $url = route('teacher.classroom.attendance.store', $subject->code);

        $this->actingAs($teacher)->post($url, ['date' => '2026-09-07'])->assertSessionHasErrors(['attendance' => 'Mark at least one student before you save.']);
        $this->actingAs($teacher)->post($url, ['date' => '2026-09-07', 'attendance' => [$marked->id => 'Present']])->assertSessionHasNoErrors();

        $this->assertSame(1, Attendance::where('user_id', $marked->id)->count());
        $this->assertSame(0, Attendance::where('user_id', $untouched->id)->count());
    }
}
