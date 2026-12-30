<?php

namespace Tests\Feature;

use App\Models\Notification;
use App\Support\AttendanceRate;
use App\Support\NotificationGroups;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsClasses;
use Tests\TestCase;

class GroupedNotificationsTest extends TestCase
{
    use BuildsClasses, RefreshDatabase;

    private function send(array $people, string $type, string $message, int $from): void
    {
        foreach ($people as $person) {
            Notification::create(['user_id' => $person->id, 'sent_by' => $from, 'type' => $type, 'message' => $message, 'is_read' => false]);
        }
    }

    public function test_one_message_to_many_people_is_one_row_that_says_who_got_it(): void
    {
        $admin = $this->makeAdmin();
        [$ana, $ben, $cara] = [$this->makeUser('student', ['name' => 'Ana']), $this->makeUser('student', ['name' => 'Ben']), $this->makeUser('student', ['name' => 'Cara'])];
        $this->send([$ana, $ben, $cara], 'announcement', 'No classes on Friday', $admin->id);
        $this->send([$ana, $admin], 'announcement', 'Exam week starts', $admin->id);
        $this->send([$ana, $ben], 'warning_2', 'You missed 2 classes', $admin->id);

        $rows = NotificationGroups::paginate(Notification::query(), $admin->id);

        $this->assertSame(4, $rows->total());
        $this->assertSame('3 people', $rows->firstWhere('message', 'No classes on Friday')->sent_to);
        $shared = $rows->firstWhere('message', 'Exam week starts');
        $this->assertStringContainsString('You', $shared->sent_to);
        $this->assertStringContainsString('Ana', $shared->sent_to);
        $this->assertSame($admin->id, $shared->user_id, 'The reader must get their own copy, so "mark as read" works on it.');
        $this->assertEqualsCanonicalizing(['Ana', 'Ben'], $rows->where('type', 'warning_2')->pluck('sent_to')->all());
    }

    public function test_the_second_page_continues_the_list(): void
    {
        $admin = $this->makeAdmin();
        foreach (range(1, 3) as $n) {
            $this->send([$admin], 'announcement', "Message {$n}", $admin->id);
        }
        request()->merge(['page' => 2]);

        $rows = NotificationGroups::paginate(Notification::query(), $admin->id, 2);

        $this->assertSame([3, 2, 1], [$rows->total(), $rows->lastPage(), $rows->count()]);
    }

    public function test_a_rate_has_one_colour_rule_and_no_records_is_not_zero(): void
    {
        $this->assertNull(AttendanceRate::of(0, 0));
        $this->assertSame(67, AttendanceRate::of(2, 3));
        $tones = array_map(fn ($rate) => AttendanceRate::pick($rate, 'good', 'low', 'bad', 'none'), [null, 0, 74, 75, 79, 80, 100]);
        $this->assertSame(['none', 'bad', 'bad', 'low', 'low', 'good', 'good'], $tones);
    }
}
