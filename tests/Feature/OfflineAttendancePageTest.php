<?php

namespace Tests\Feature;

use App\Models\Setting;
use App\Models\Subject;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** The class page must load offline attendance before it hands its form over, or marking students without internet is lost. */
class OfflineAttendancePageTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_class_page_starts_offline_attendance_before_using_it(): void
    {
        $teacher = User::forceCreate([
            'name' => 'Teacher', 'email' => 'teacher.offline@example.test', 'role' => 'teacher', 'employee_id' => 'T-OFF-1',
            'password' => 'unused-in-this-test', 'is_active' => true, 'must_change_password' => false,
        ]);
        Subject::create(['code' => 'OFF101', 'name' => 'Offline', 'instructor_id' => $teacher->id, 'course' => 'BSCS', 'year_level' => '2', 'semester' => '1', 'section' => 'A']);

        $this->actingAs($teacher)->get(route('teacher.classroom.show', 'OFF101'))->assertOk()
            ->assertSeeInOrder(['js/offline-attendance.js', 'OfflineAttendance?.init(', 'teacherId: ' . $teacher->id, 'OfflineAttendance.interceptClassroomForm('], false);

        Setting::set('feature.offline_attendance', '0');
        $this->actingAs($teacher)->get(route('teacher.classroom.show', 'OFF101'))->assertOk()
            ->assertDontSee('js/offline-attendance.js', false);
    }
}
