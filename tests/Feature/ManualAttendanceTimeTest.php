<?php

namespace Tests\Feature;

use App\Models\Attendance;
use App\Models\AttendanceCorrection;
use App\Models\Subject;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Marking attendance by hand must never invent an arrival time or record a class that has not happened. */
class ManualAttendanceTimeTest extends TestCase
{
    use RefreshDatabase;

    private User $teacher;
    private User $admin;
    private User $student;
    private Subject $subject;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-10 20:15:00', 'Asia/Manila'));
        $this->teacher = $this->person('teacher');
        $this->admin = $this->person('admin');
        $this->student = $this->person('student');
        $this->subject = Subject::forceCreate(['code' => 'CS101', 'name' => 'Programming', 'instructor_id' => $this->teacher->id, 'year_level' => 1, 'semester' => 1, 'course' => 'BSCS']);
        $this->subject->enrolledStudents()->attach($this->student->id);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function person(string $role): User
    {
        return User::forceCreate([
            'name' => 'Test ' . $role, 'email' => $role . '@gmail.com', 'password' => bcrypt('Secret-pass-1'),
            'role' => $role, 'admin_sub_role' => $role === 'admin' ? User::ADMIN_SUB_ROLE_FULL : null,
            'is_active' => true, 'must_change_password' => false, 'email_verified_at' => now(),
        ]);
    }

    private function absence(string $date): Attendance
    {
        return Attendance::create([
            'user_id' => $this->student->id, 'subject_id' => $this->subject->id, 'subject_code' => 'CS101',
            'subject_name' => 'Programming', 'date' => $date, 'status' => 'Absent', 'method' => Attendance::METHOD_AUTOMATIC_ABSENCE,
        ]);
    }

    private function correction(Attendance $attendance): AttendanceCorrection
    {
        return AttendanceCorrection::create([
            'attendance_id' => $attendance->id, 'student_id' => $this->student->id, 'reason' => 'I was there', 'status' => 'pending',
        ]);
    }

    private function asTeacher(): self
    {
        $this->flushSession();

        return $this->actingAs($this->teacher);
    }

    private function asAdmin(): self
    {
        $this->flushSession();

        return $this->actingAs($this->admin)->withSession(['admin_2fa_verified' => true]);
    }

    public function test_a_correction_for_an_earlier_day_leaves_the_arrival_time_blank(): void
    {
        $first = $this->absence('2026-12-07');
        $this->asTeacher()
            ->postJson(route('teacher.corrections.update', $this->correction($first)), ['action' => 'approve', 'target_status' => 'Present'])
            ->assertOk();

        $second = $this->absence('2026-12-08');
        $this->asAdmin()->post(route('admin.corrections.approve', $this->correction($second)));

        $third = $this->absence('2026-12-09');
        $this->asAdmin()->post(route('admin.corrections.bulk.approve'), ['ids' => [$this->correction($third)->id]]);

        foreach ([$first, $second, $third] as $row) {
            $row->refresh();
            $this->assertSame('Present', $row->status);
            $this->assertNull($row->time_in);
            $this->assertTrue($row->isPresenceMonitoringExempt(), 'Location monitoring must not undo an approved correction.');
        }
    }

    public function test_an_admin_override_records_the_time_only_for_today(): void
    {
        $past = $this->absence('2026-12-08');
        $today = $this->absence('2026-12-10');
        foreach ([$past, $today] as $row) {
            $this->asAdmin()->post(route('admin.attendance.override', $row), ['status' => 'Present', 'reason' => 'Seen in class']);
            $this->assertSame('Present', $row->refresh()->status);
            $this->assertTrue($row->isPresenceMonitoringExempt());
        }
        $this->assertNull($past->time_in);
        $this->assertSame('20:15:00', $today->time_in);
    }

    public function test_roll_call_leaves_past_times_blank_and_refuses_future_classes(): void
    {
        $this->actingAs($this->teacher);
        $store = route('teacher.classroom.attendance.store', 'CS101');
        $all = route('teacher.classroom.markAllPresent', 'CS101');
        $this->scheduleClassNow($this->subject);

        $this->post($store, ['date' => '2026-12-07', 'attendance' => [$this->student->id => 'Present']]);
        $this->post($all, ['date' => '2026-12-08']);
        $this->post($all, ['date' => '2026-12-10']);
        $this->assertSame([null, null, '20:15:00'], Attendance::orderBy('date')->pluck('time_in')->all());

        $this->post($store, ['date' => '2026-12-11', 'attendance' => [$this->student->id => 'Absent']])->assertSessionHasErrors('date');
        $this->post($all, ['date' => '2026-12-11'])->assertSessionHasErrors('date');
        $this->postJson('/teacher/offline-attendance/sync', ['records' => [
            ['subject_code' => 'CS101', 'user_id' => $this->student->id, 'status' => 'Absent', 'date' => '2026-12-11'],
        ]])->assertOk();
        $this->assertSame(3, Attendance::count());
    }

    public function test_a_late_offline_sync_does_not_undo_an_approved_correction(): void
    {
        $row = $this->absence('2026-12-08');
        $this->asAdmin()->post(route('admin.corrections.approve', $this->correction($row)));
        $this->asTeacher()->postJson('/teacher/offline-attendance/sync', ['records' => [
            ['subject_code' => 'CS101', 'user_id' => $this->student->id, 'status' => 'Absent', 'date' => '2026-12-08'],
        ]])->assertOk();
        $this->assertSame('Present', $row->refresh()->status);
    }
}
