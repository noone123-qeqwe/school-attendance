<?php

namespace Tests\Feature;

use App\Events\LiveNotification;
use App\Models\Notification;
use App\Models\User;
use App\Services\ReleaseNotificationService;
use App\Services\VersionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Auth;
use Tests\TestCase;

class ReleaseNotificationDeliveryTest extends TestCase
{
    use RefreshDatabase;

    public function test_new_release_is_delivered_once_to_each_active_role_and_visible_in_their_bell(): void
    {
        Event::fake([LiveNotification::class]);

        $users = collect(['student', 'parent', 'teacher', 'admin'])
            ->mapWithKeys(fn (string $role, int $index): array => [$role => $this->makeUser($role, $index)])
            ->all();
        $inactive = $this->makeUser('student', 10, false);

        $service = app(ReleaseNotificationService::class);
        $this->assertTrue($service->announce('test-release-delivery', '9.1.189', ['Improved release alerts.']));
        $this->assertFalse($service->announce('test-release-delivery', '9.1.189', ['Improved release alerts.']));

        $this->assertSame(4, Notification::query()->where('type', 'system_update')->count());
        $this->assertSame(0, Notification::query()->where('user_id', $inactive->id)->count());
        $this->assertSame(4, DB::table('app_release_announcements')->where('release_id', 'test-release-delivery')->value('recipient_count'));

        foreach ($users as $user) {
            Auth::logout();
            $this->flushSession();
            $response = $this->actingAs($user)->getJson(route('notifications.poll'));
            $this->assertSame(200, $response->getStatusCode(), $user->role . ' poll failed: ' . $response->getContent());
            $response
                ->assertJsonPath('unread_count', 1)
                ->assertJsonPath('notifications.0.type', 'system_update')
                ->assertJsonPath('notifications.0.is_read', false)
                ->assertJsonPath('notifications.0.message', 'The Smart Classroom Attendance System has been updated to version 9.1.189. What’s new: Improved release alerts.');

            Event::assertDispatched(LiveNotification::class, fn (LiveNotification $event): bool => (int) $event->userId === (int) $user->id);
        }
    }

    public function test_parent_receives_one_direct_release_notice_instead_of_a_child_duplicate(): void
    {
        Event::fake([LiveNotification::class]);

        $parent = $this->makeUser('parent', 20);
        $child = $this->makeUser('student', 21);
        DB::table('parent_student')->insert([
            'parent_id' => $parent->id,
            'student_id' => $child->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        app(ReleaseNotificationService::class)->announce('test-release-parent', '9.1.190');

        $poll = $this->actingAs($parent)->getJson(route('notifications.poll'))->assertOk();
        $poll->assertJsonCount(1, 'notifications')
            ->assertJsonPath('notifications.0.type', 'system_update');

        $inbox = $this->get(route('parent.notifications'))->assertOk();
        $this->assertStringContainsString('System Update', $inbox->getContent());
    }

    public function test_current_baseline_release_does_not_create_a_false_announcement(): void
    {
        Event::fake([LiveNotification::class]);

        $versions = app(VersionService::class);
        $this->assertFalse(app(ReleaseNotificationService::class)->announce(
            $versions->getReleaseId(),
            $versions->getLatestVersion(),
        ));

        $this->assertSame(0, Notification::query()->where('type', 'system_update')->count());
        Event::assertNotDispatched(LiveNotification::class);
    }

    private function makeUser(string $role, int $index, bool $active = true): User
    {
        return User::forceCreate([
            'name' => ucfirst($role) . ' Release Recipient ' . $index,
            'employee_id' => strtoupper(substr($role, 0, 3)) . '-REL-' . $index,
            'course' => strtoupper($role),
            'year_level' => '1',
            'semester' => '1',
            'email' => $role . '.release.' . $index . '@example.test',
            'password' => Hash::make('StrongPass#12345'),
            'role' => $role,
            'is_active' => $active,
            'admin_sub_role' => $role === 'admin' ? 'super_admin' : null,
        ]);
    }
}
