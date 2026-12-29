<?php

namespace Tests\Feature;

use App\Models\Attendance;
use App\Models\AttendanceQrToken;
use App\Models\AttendanceSession;
use App\Models\ClassStudentAssistant;
use App\Models\Holiday;
use App\Models\Notification;
use App\Models\Setting;
use App\Models\Subject;
use App\Models\User;
use App\Models\Warning;
use App\Services\AttendanceQrTokenService;
use App\Services\ConsecutiveAbsences;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Three missed classes in a row send a student to OSAS, and every attendance code lasts 15 seconds. */
class ConsecutiveAbsencesTest extends TestCase
{
    use RefreshDatabase;

    private User $teacher;
    private User $student;
    private User $parent;
    private Subject $subject;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-11-30 10:00:00', 'Asia/Manila'));
        $this->teacher = $this->person('teacher', ['employee_id' => 'T-RUN-1']);
        $this->student = $this->person('student', ['student_number' => '2026011', 'course' => 'BSCS', 'year_level' => '2', 'semester' => '1', 'section' => 'A']);
        $this->parent = $this->person('parent');
        $this->parent->children()->attach($this->student->id);
        $this->subject = Subject::create([
            'code' => 'RUN101', 'name' => 'Runs', 'instructor_id' => $this->teacher->id,
            'course' => 'BSCS', 'year_level' => '2', 'semester' => '1', 'section' => 'A',
        ]);
        $this->student->enrolledSubjects()->attach($this->subject->id);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** @param array<string, mixed> $attributes */
    private function person(string $role, array $attributes = []): User
    {
        return User::forceCreate($attributes + [
            'name' => ucfirst($role), 'email' => "{$role}.run@example.test", 'role' => $role, 'password' => 'unused-in-this-test',
            'is_active' => true, 'must_change_password' => false, 'student_registration_pending' => false,
        ]);
    }

    private function record(string $date, string $status = 'Absent', bool $excused = false): Attendance
    {
        Carbon::setTestNow(Carbon::parse("{$date} 18:00:00", 'Asia/Manila'));

        return Attendance::create([
            'user_id' => $this->student->id, 'subject_id' => $this->subject->id, 'subject_code' => 'RUN101',
            'date' => $date, 'status' => $status, 'excused' => $excused,
        ]);
    }

    private function warnings(): int
    {
        return Warning::where('user_id', $this->student->id)->where('type', ConsecutiveAbsences::TYPE)->count();
    }

    private function openClass(): AttendanceSession
    {
        return AttendanceSession::create([
            'subject_code' => 'RUN101', 'created_by' => $this->teacher->id, 'token' => bin2hex(random_bytes(16)),
            'session_code' => '313233', 'radius_meters' => 0, 'expires_at' => now()->addSeconds(15),
            'session_ends_at' => now()->addHour(), 'active' => true,
        ]);
    }

    public function test_the_third_absence_warns_the_student_and_guardian_once(): void
    {
        $this->record('2026-12-01');
        $this->record('2026-12-03');
        $this->assertSame(0, $this->warnings());
        $this->record('2026-12-08');
        $this->assertSame(1, $this->warnings());
        $this->record('2026-12-10');
        $this->assertSame(1, $this->warnings());

        $this->assertSame(1, Notification::where('user_id', $this->student->id)->where('type', ConsecutiveAbsences::TYPE)->count());
        $this->assertSame(1, Notification::where('user_id', $this->parent->id)->where('type', ConsecutiveAbsences::TYPE)->count());
    }

    public function test_a_new_run_after_coming_back_warns_again(): void
    {
        foreach (['2026-12-01', '2026-12-02', '2026-12-03'] as $date) {
            $this->record($date);
        }
        $this->record('2026-12-04', 'Present');
        $this->record('2026-12-07');
        $this->record('2026-12-08');
        $this->assertSame(1, $this->warnings());
        $this->record('2026-12-09');
        $this->assertSame(2, $this->warnings());
    }

    public function test_attended_excused_and_old_classes_do_not_count(): void
    {
        $this->record('2026-12-01');
        $this->record('2026-12-02', 'Late');
        $this->record('2026-12-03');
        $this->record('2026-12-04', 'Absent', true);
        $this->record('2026-12-07');
        $this->record('2026-12-08');
        $this->assertSame(0, $this->warnings());

        Attendance::query()->forceDelete();
        Carbon::setTestNow(Carbon::parse('2027-03-01 10:00:00', 'Asia/Manila'));
        foreach (['2026-12-01', '2026-12-02', '2026-12-03'] as $date) {
            Attendance::create(['user_id' => $this->student->id, 'subject_id' => $this->subject->id, 'subject_code' => 'RUN101', 'date' => $date, 'status' => 'Absent']);
        }
        $this->assertSame(0, $this->warnings());
    }

    public function test_a_school_break_does_not_end_the_run(): void
    {
        $this->record('2026-12-08');
        $this->record('2026-12-10');
        for ($day = Carbon::parse('2026-12-13'); $day->lte('2027-01-04'); $day->addDay()) {
            Holiday::create(['date' => $day->toDateString(), 'name' => 'Christmas break', 'type' => 'no_class', 'is_active' => true, 'created_by' => $this->teacher->id]);
        }
        $this->record('2027-01-05');
        $this->assertSame(1, $this->warnings());
    }

    public function test_ending_a_class_by_hand_also_sends_the_warning_and_one_absence_alert(): void
    {
        $this->record('2026-12-01');
        $this->record('2026-12-03');
        Notification::query()->delete();
        Carbon::setTestNow(Carbon::parse('2026-12-08 10:00:00', 'Asia/Manila'));
        $session = $this->openClass();

        $this->actingAs($this->teacher)->postJson(route('teacher.qr.stop'), ['session_id' => $session->id])->assertOk();

        $this->assertSame('Absent', Attendance::where('session_id', $session->id)->value('status'));
        $this->assertSame(1, $this->warnings());
        $this->assertSame(1, Notification::where('user_id', $this->student->id)->where('type', 'absence_alert')->count());
        $this->assertSame(1, Notification::where('user_id', $this->parent->id)->where('type', 'absence_alert')->count());
    }

    public function test_an_assistant_code_lasts_15_seconds_and_changes_without_messages(): void
    {
        Setting::set('feature.student_assistant_qr', '1');
        ClassStudentAssistant::create([
            'subject_id' => $this->subject->id, 'student_id' => $this->student->id, 'assigned_by_teacher_id' => $this->teacher->id,
            'active_slot' => 1, 'starts_at' => now()->subDay(), 'expires_at' => now()->addMonth(),
        ]);
        $this->scheduleClassNow($this->subject);
        $session = $this->openClass();
        $tokens = app(AttendanceQrTokenService::class);

        $first = $tokens->issue($session, $this->student);
        $raw = $tokens->tokenFor($first);
        $this->assertSame(15, (int) $first->issued_at->diffInSeconds($first->expires_at));
        $sent = fn (): int => Notification::where('user_id', $this->teacher->id)->count();
        $afterFirst = $sent();

        // A scan that was on its way when the code changed still counts for 5 seconds.
        Carbon::setTestNow($first->expires_at->copy()->addSeconds(3));
        $second = $tokens->issue($session, $this->student, 'auto');
        $this->assertNotSame($first->id, $second->id);
        $this->assertSame('valid', $tokens->inspect($raw)['status']);
        Carbon::setTestNow($first->expires_at->copy()->addSeconds(6));
        $this->assertNotSame('valid', $tokens->inspect($raw)['status']);

        for ($i = 0; $i < 4; $i++) {
            Carbon::setTestNow(now()->addSeconds(16));
            $tokens->issue($session, $this->student, 'auto');
        }
        $this->assertSame(6, AttendanceQrToken::count());
        $this->assertSame($afterFirst, $sent());

        // Replacing a code early ends the old one at once and tells the teacher.
        $current = $tokens->tokenFor(AttendanceQrToken::latest('id')->first());
        $tokens->issue($session, $this->student, 'manual');
        $this->assertSame('replaced', $tokens->inspect($current)['status']);
        $this->assertSame($afterFirst + 1, $sent());
    }
}
