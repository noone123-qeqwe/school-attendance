<?php

namespace Tests\Feature;

use App\Jobs\SendTeacherAttendanceNotification;
use App\Models\Notification;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TeacherAttendanceNotificationTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_alert_shows_a_readable_local_time_and_each_day_gets_its_own(): void
    {
        $teacher = User::forceCreate(['name' => 'Teacher', 'email' => 't@example.test', 'password' => 'x', 'role' => 'teacher', 'is_active' => true]);

        // The same moment written in school time and in UTC, a retry, and the same time a day later.
        foreach (['2026-12-30T09:00:00+08:00', '2026-12-30T01:00:00+00:00', '2026-12-31T09:00:00+08:00'] as $time) {
            (new SendTeacherAttendanceNotification($teacher->id, 'GEO1', 'Ana Cruz', 'Present', $time))->handle();
        }

        $this->assertSame([
            'Ana Cruz marked Present in GEO1 at 9:00 AM on Dec 30, 2026.',
            'Ana Cruz marked Present in GEO1 at 9:00 AM on Dec 31, 2026.',
        ], Notification::where('type', 'attendance_recorded')->orderBy('id')->pluck('message')->all());
    }
}
