<?php

namespace Tests\Feature;

use App\Models\Attendance;
use App\Models\ExcuseSubmission;
use App\Models\Subject;
use App\Models\User;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Contracts\Broadcasting\ShouldRescue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Broadcast;
use Tests\TestCase;

/** Live updates are extra: when the live update server is down, the action itself must still finish. */
class LiveUpdateFailureTest extends TestCase
{
    use RefreshDatabase;

    public function test_every_live_update_is_allowed_to_fail(): void
    {
        $checked = 0;
        foreach (glob(app_path('Events/*.php')) as $file) {
            $class = 'App\\Events\\' . basename($file, '.php');
            if (is_subclass_of($class, ShouldBroadcast::class)) {
                $this->assertTrue(is_subclass_of($class, ShouldRescue::class), "{$class} must implement ShouldRescue.");
                $checked++;
            }
        }
        $this->assertGreaterThan(5, $checked);
    }

    public function test_a_student_can_send_excuses_for_two_classes_while_live_updates_are_down(): void
    {
        $person = fn (string $role, array $more) => User::forceCreate($more + [
            'name' => ucfirst($role), 'email' => "{$role}.live@example.test", 'role' => $role, 'password' => 'unused-in-this-test',
            'is_active' => true, 'must_change_password' => false, 'student_registration_pending' => false,
        ]);
        $teacher = $person('teacher', ['employee_id' => 'T-LIVE-1']);
        $student = $person('student', ['student_number' => '2026031', 'course' => 'BSCS', 'year_level' => '2', 'semester' => '1', 'section' => 'A']);
        foreach (['LIVE101', 'LIVE102'] as $code) {
            $subject = Subject::create(['code' => $code, 'name' => $code, 'instructor_id' => $teacher->id, 'course' => 'BSCS', 'year_level' => '2', 'semester' => '1', 'section' => 'A']);
            $student->enrolledSubjects()->attach($subject->id);
            Attendance::create(['user_id' => $student->id, 'subject_id' => $subject->id, 'subject_code' => $code, 'date' => now('Asia/Manila')->subDay()->toDateString(), 'status' => 'Absent']);
        }
        Broadcast::extend('broken', fn () => new class extends \Illuminate\Broadcasting\Broadcasters\NullBroadcaster
        {
            public function broadcast(array $channels, $event, array $payload = [])
            {
                throw new \RuntimeException('Live update server is down.');
            }
        });
        config(['broadcasting.connections.broken' => ['driver' => 'broken'], 'broadcasting.default' => 'broken', 'queue.default' => 'sync']);

        $this->actingAs($student)->post(route('excuses.store_general'), [
            'date' => now('Asia/Manila')->subDay()->toDateString(), 'subject_codes' => ['LIVE101', 'LIVE102'],
            'reason' => 'Medical', 'description' => 'I was sick that day.',
        ])->assertRedirect(route('excuses'))->assertSessionHas('success');

        $this->assertSame(2, ExcuseSubmission::where('user_id', $student->id)->count());
    }
}
