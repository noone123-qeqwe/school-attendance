<?php

namespace Tests\Feature;

use App\Models\AttendanceSession;
use App\Models\Notification;
use App\Models\Subject;
use App\Models\User;
use App\Services\AttendanceQrTokenService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** The code a student assistant shows changes every 15 seconds, like the teacher's own code. */
class AssistantQrTimingTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_the_code_changes_after_fifteen_seconds_without_filling_the_teachers_inbox(): void
    {
        $start = Carbon::parse('2026-09-07 09:00:00', 'Asia/Manila');
        Carbon::setTestNow($start);
        $teacher = User::forceCreate([
            'name' => 'Teacher', 'email' => 'teacher.timing@example.test', 'role' => 'teacher', 'employee_id' => 'T-TIME-1',
            'password' => 'unused-in-this-test', 'is_active' => true, 'must_change_password' => false,
        ]);
        $class = Subject::create(['code' => 'TIME101', 'name' => 'Timing', 'instructor_id' => $teacher->id, 'course' => 'BSCS', 'year_level' => '2', 'semester' => '1', 'section' => 'A']);
        $session = AttendanceSession::create([
            'subject_code' => 'TIME101', 'created_by' => $teacher->id, 'token' => bin2hex(random_bytes(16)), 'session_code' => '112233',
            'expires_at' => now()->addSeconds(15), 'session_ends_at' => now()->addHour(), 'active' => true, 'radius_meters' => 0,
        ]);
        $this->scheduleClassNow($class);
        $codes = app(AttendanceQrTokenService::class);

        $first = $codes->issue($session, $teacher);
        $raw = $codes->tokenFor($first);
        $alerts = Notification::count();
        $this->assertSame(15, (int) $first->issued_at->diffInSeconds($first->expires_at));

        Carbon::setTestNow($start->copy()->addSeconds(14));
        $this->assertSame($first->id, $codes->issue($session, $teacher, 'auto')->id);

        // A scan sent just before the change still counts; a few seconds later it does not.
        Carbon::setTestNow($start->copy()->addSeconds(16));
        $second = $codes->issue($session, $teacher, 'auto');
        $this->assertNotSame($first->id, $second->id);
        $this->assertSame('valid', $codes->inspect($raw)['status']);
        $this->assertSame('valid', $codes->inspect($codes->tokenFor($second))['status']);

        Carbon::setTestNow($start->copy()->addSeconds(21));
        $this->assertNotSame('valid', $codes->inspect($raw)['status']);
        $this->assertSame($alerts, Notification::count());
    }

    public function test_replacing_the_code_early_cancels_the_old_one_at_once(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-09-07 09:00:00', 'Asia/Manila'));
        $teacher = User::forceCreate([
            'name' => 'Teacher', 'email' => 'teacher.early@example.test', 'role' => 'teacher', 'employee_id' => 'T-TIME-2',
            'password' => 'unused-in-this-test', 'is_active' => true, 'must_change_password' => false,
        ]);
        $class = Subject::create(['code' => 'TIME102', 'name' => 'Timing', 'instructor_id' => $teacher->id, 'course' => 'BSCS', 'year_level' => '2', 'semester' => '1', 'section' => 'A']);
        $session = AttendanceSession::create([
            'subject_code' => 'TIME102', 'created_by' => $teacher->id, 'token' => bin2hex(random_bytes(16)), 'session_code' => '445566',
            'expires_at' => now()->addSeconds(15), 'session_ends_at' => now()->addHour(), 'active' => true, 'radius_meters' => 0,
        ]);
        $this->scheduleClassNow($class);
        $codes = app(AttendanceQrTokenService::class);
        $raw = $codes->tokenFor($codes->issue($session, $teacher));

        $codes->issue($session, $teacher, 'manual');
        $this->assertSame('replaced', $codes->inspect($raw)['status']);
    }
}
