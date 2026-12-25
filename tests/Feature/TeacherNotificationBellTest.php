<?php

namespace Tests\Feature;

use App\Models\Notification;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TeacherNotificationBellTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_bell_marks_a_teachers_notifications_as_read(): void
    {
        $teacher = User::forceCreate([
            'name' => 'Test Teacher', 'email' => 'bell@gmail.com', 'password' => bcrypt('Secret-pass-1'),
            'role' => 'teacher', 'is_active' => true, 'must_change_password' => false, 'email_verified_at' => now(),
        ]);
        $alert = Notification::create(['user_id' => $teacher->id, 'type' => 'system', 'message' => 'Hello', 'is_read' => false]);

        $page = $this->actingAs($teacher)->get('/teacher/notifications')->assertOk()->getContent();
        $this->assertSame(1, preg_match('/data-notif-read-url="([^"]+)"/', $page, $found));

        $this->postJson($found[1])->assertOk()->assertJson(['success' => true]);
        $this->assertTrue((bool) $alert->refresh()->is_read);
    }
}
