<?php

namespace Tests\Feature;

use App\Events\LiveNotification;
use App\Models\Announcement;
use App\Models\Notification;
use App\Models\Subject;
use App\Models\User;
use App\Services\AnnouncementNotificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class AnnouncementNotificationDeliveryTest extends TestCase
{
    use RefreshDatabase;

    public function test_all_audience_announcement_reaches_each_active_role_once(): void
    {
        Event::fake([LiveNotification::class]);
        $author = $this->user('admin', 'all-author');
        $student = $this->user('student', 'all-student');
        $parent = $this->user('parent', 'all-parent');
        $teacher = $this->user('teacher', 'all-teacher');
        $admin = $this->user('admin', 'all-admin', ['admin_sub_role' => 'super_admin']);
        $recipients = [$student, $parent, $teacher, $admin];
        $inactive = $this->user('student', 'inactive-student', ['is_active' => false]);
        $announcement = $this->announcement($author, ['target_audience' => 'All']);

        $service = app(AnnouncementNotificationService::class);

        $this->assertTrue($service->dispatch((int) $announcement->id));
        $this->assertFalse($service->dispatch((int) $announcement->id));

        $notifications = Notification::query()->where('announcement_id', $announcement->id)->get();
        $this->assertEqualsCanonicalizing(
            collect($recipients)->pluck('id')->push($author->id)->all(),
            $notifications->pluck('user_id')->all(),
        );
        $this->assertFalse($notifications->contains('user_id', $inactive->id));
        $this->assertSame("Campus update\nClasses resume Monday.", $notifications->first()->message);
        $this->assertSame('announcement', $notifications->first()->type);

        $this->actingAs($student)
            ->get(route('notifications', ['type' => 'announcement']))
            ->assertOk()
            ->assertSee('Announcement')
            ->assertSee('Campus update');
        $this->flushSession();
        $parentInbox = $this->actingAs($parent)
            ->get(route('parent.notifications', ['type' => 'announcement']));
        $parentInbox
            ->assertOk()
            ->assertSee('Announcement')
            ->assertSee('Campus update');
        $this->flushSession();
        $this->actingAs($teacher)
            ->get(route('teacher.notifications', ['type' => 'announcement']))
            ->assertOk()
            ->assertSee('Announcement')
            ->assertSee('Campus update');
        $this->flushSession();
        $this->actingAs($admin)
            ->withSession(['admin_2fa_verified' => true])
            ->get(route('admin.notifications', ['type' => 'announcement']))
            ->assertOk()
            ->assertSee('Announcement')
            ->assertSee('Campus update');
    }

    public function test_subject_announcement_reaches_roster_teacher_and_linked_parents(): void
    {
        Event::fake([LiveNotification::class]);
        $author = $this->user('admin', 'subject-author');
        $teacher = $this->user('teacher', 'subject-teacher');
        $student = $this->user('student', 'subject-student', [
            'course' => 'BSIT', 'year_level' => '2', 'semester' => '1', 'section' => 'A',
        ]);
        $otherStudent = $this->user('student', 'other-subject-student', [
            'course' => 'BSIT', 'year_level' => '2', 'semester' => '1', 'section' => 'B',
        ]);
        $parent = $this->user('parent', 'subject-parent');
        $otherParent = $this->user('parent', 'other-subject-parent');
        $parent->children()->attach($student->id);
        $otherParent->children()->attach($otherStudent->id);

        $subject = Subject::create([
            'code' => 'IT201',
            'name' => 'Systems Integration',
            'course' => 'BSIT',
            'year_level' => 2,
            'semester' => 1,
            'section' => 'A',
            'instructor_id' => $teacher->id,
        ]);
        $announcement = $this->announcement($author, [
            'target_audience' => 'Subject',
            'target_id' => $subject->id,
        ]);

        app(AnnouncementNotificationService::class)->dispatch((int) $announcement->id);

        $notificationRows = Notification::query()->where('announcement_id', $announcement->id)->get();
        $this->assertEqualsCanonicalizing(
            [$student->id, $parent->id, $teacher->id],
            $notificationRows->pluck('user_id')->all(),
        );
        $this->assertSame(['IT201'], $notificationRows->pluck('subject_code')->unique()->values()->all());
        $this->assertFalse($notificationRows->contains('user_id', $author->id));
        $this->assertFalse($notificationRows->contains('user_id', $otherParent->id));
    }

    public function test_scheduled_announcement_is_delivered_when_due(): void
    {
        Event::fake([LiveNotification::class]);
        $author = $this->user('admin', 'scheduled-author');
        $student = $this->user('student', 'scheduled-student');
        $announcement = $this->announcement($author, [
            'target_audience' => 'Student',
            'scheduled_for' => now()->addHour(),
        ]);
        $service = app(AnnouncementNotificationService::class);

        $this->assertFalse($service->dispatch((int) $announcement->id));
        $this->assertDatabaseMissing('notifications', ['announcement_id' => $announcement->id]);

        $announcement->update(['scheduled_for' => now()->subMinute()]);

        $this->assertSame(1, $service->dispatchDueAnnouncements());
        $this->assertDatabaseHas('notifications', [
            'announcement_id' => $announcement->id,
            'user_id' => $student->id,
            'type' => 'announcement',
        ]);
    }

    public function test_edit_updates_existing_copy_and_removes_users_outside_new_audience(): void
    {
        Event::fake([LiveNotification::class]);
        $author = $this->user('admin', 'edit-author');
        $student = $this->user('student', 'edit-student');
        $teacher = $this->user('teacher', 'edit-teacher');
        $parent = $this->user('parent', 'edit-parent');
        $announcement = $this->announcement($author, ['target_audience' => 'All']);
        $service = app(AnnouncementNotificationService::class);
        $service->dispatch((int) $announcement->id);

        Notification::query()
            ->where('announcement_id', $announcement->id)
            ->where('user_id', $student->id)
            ->update(['is_read' => true]);
        $announcement->update([
            'title' => 'Updated title',
            'content' => 'New details.',
            'target_audience' => 'Student',
        ]);

        $this->assertTrue($service->syncAfterEdit((int) $announcement->id));
        $remaining = Notification::query()->where('announcement_id', $announcement->id)->get();

        $this->assertSame([$student->id], $remaining->pluck('user_id')->all());
        $this->assertSame("Updated title\nNew details.", $remaining->first()->message);
        $this->assertTrue($remaining->first()->is_read);
        $this->assertFalse($remaining->contains('user_id', $teacher->id));
        $this->assertFalse($remaining->contains('user_id', $parent->id));
    }

    private function user(string $role, string $emailPrefix, array $attributes = []): User
    {
        return User::forceCreate(array_merge([
            'name' => ucfirst($emailPrefix),
            'email' => $emailPrefix . '@example.test',
            'password' => Hash::make('StrongPass#12345'),
            'role' => $role,
            'is_active' => true,
        ], $attributes));
    }

    private function announcement(User $author, array $attributes = []): Announcement
    {
        return Announcement::create(array_merge([
            'title' => 'Campus update',
            'content' => 'Classes resume Monday.',
            'target_audience' => 'All',
            'author_id' => $author->id,
            'scheduled_for' => now()->subMinute(),
        ], $attributes));
    }
}
