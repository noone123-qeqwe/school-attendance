<?php

namespace Tests\Feature;

use App\Jobs\SendNewPhoneAlerts;
use App\Models\Attendance;
use App\Models\AttendanceSession;
use App\Models\Notification;
use App\Models\Setting;
use App\Models\Subject;
use App\Models\User;
use App\Services\AttendanceOpenAlert;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Students hear about it when their teacher opens attendance. */
class AttendanceOpenAlertTest extends TestCase
{
    use RefreshDatabase;

    private User $teacher;
    private Subject $subject;
    /** @var array<int, User> */
    private array $students = [];

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-10-05 09:05:00', 'Asia/Manila'));
        $this->teacher = $this->person('teacher', 'teacher');
        $this->subject = Subject::forceCreate(['code' => 'IT112', 'name' => 'Computer Programming 1', 'instructor_id' => $this->teacher->id, 'year_level' => 1, 'semester' => 1, 'course' => 'BSIT', 'section' => '1-B']);
        $this->subject->schedules()->create(['day' => 'Monday', 'start_time' => '09:00', 'end_time' => '10:30']);
        foreach (['ana', 'ben', 'carl'] as $name) {
            $this->students[] = $student = $this->person('student', $name);
            $this->subject->enrolledStudents()->attach($student->id);
        }
        $this->person('student', 'outsider');
        Setting::set('feature.gps_verification', '0');
        Setting::flushCache();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function person(string $role, string $name): User
    {
        return User::forceCreate([
            'name' => ucfirst($name), 'email' => $name.'@gmail.com', 'password' => Hash::make('Secret-pass-1'), 'role' => $role,
            'is_active' => true, 'must_change_password' => false, 'email_verified_at' => now(),
        ]);
    }

    private function start(): \Illuminate\Testing\TestResponse
    {
        $this->flushSession();

        return $this->actingAs($this->teacher)->postJson(route('teacher.qr.start'), [
            'subject_code' => 'IT112', 'classroom_lat' => 14.5995, 'classroom_lng' => 120.9842,
            'teacher_accuracy' => 8, 'teacher_location_timestamp_ms' => now()->getTimestampMs(), 'radius_meters' => 50,
        ]);
    }

    public function test_only_the_students_of_the_class_are_told_and_the_code_stays_secret(): void
    {
        Queue::fake([SendNewPhoneAlerts::class]);
        config(['phone_notifications.service_account' => json_encode(['project_id' => 'x', 'client_email' => 'x', 'private_key' => 'x'])]);

        $this->start()->assertOk();

        $alerts = Notification::where('type', AttendanceOpenAlert::TYPE)->get();
        $this->assertEqualsCanonicalizing(array_column($this->students, 'id'), $alerts->pluck('user_id')->all());
        $this->assertSame('Attendance is open for Computer Programming 1. Check in before 10:30 AM.', $alerts[0]->message);
        $session = AttendanceSession::firstOrFail();
        $this->assertStringNotContainsString((string) $session->session_code, $alerts[0]->message);
        $this->assertStringNotContainsString((string) $session->token, $alerts[0]->message);
        // Phones ignore the quiet types, so this one must not be among them.
        $this->assertFalse(Str::is(config('phone_notifications.quiet_types'), AttendanceOpenAlert::TYPE));

        $this->flushSession();
        $this->actingAs($this->students[0])->get(route('notifications'))->assertOk()->assertSee('Attendance open')->assertSee($alerts[0]->message);
    }

    public function test_a_quick_restart_does_not_alert_twice_but_a_later_one_does(): void
    {
        $this->start()->assertOk();
        Carbon::setTestNow(now()->addMinutes(3));
        $this->start()->assertOk();
        $this->assertSame(3, Notification::where('type', AttendanceOpenAlert::TYPE)->count());

        Carbon::setTestNow(now()->addMinutes(20));
        $this->start()->assertOk();
        $this->assertSame(6, Notification::where('type', AttendanceOpenAlert::TYPE)->count());
    }

    public function test_a_student_who_already_has_a_mark_today_is_left_alone(): void
    {
        [$present, $absent, $none] = $this->students;
        foreach ([[$present, 'Present'], [$absent, 'Absent']] as [$student, $status]) {
            Attendance::create(['user_id' => $student->id, 'subject_id' => $this->subject->id, 'subject_code' => 'IT112',
                'subject_name' => 'Computer Programming 1', 'date' => '2026-10-05', 'status' => $status]);
        }

        $this->start()->assertOk();

        $this->assertEqualsCanonicalizing([$absent->id, $none->id], Notification::where('type', AttendanceOpenAlert::TYPE)->pluck('user_id')->all());
    }

    public function test_the_session_starts_even_if_the_alert_fails(): void
    {
        $this->mock(AttendanceOpenAlert::class)->shouldReceive('send')->andThrow(new \RuntimeException('no'));

        $this->start()->assertOk()->assertJsonPath('success', true);
    }
}
