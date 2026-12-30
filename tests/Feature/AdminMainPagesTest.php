<?php

namespace Tests\Feature;

use App\Models\Announcement;
use App\Models\Attendance;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Activitylog\Models\Activity;
use Tests\Concerns\BuildsClasses;
use Tests\TestCase;

/** What the pages behind the admin sidebar items show. */
class AdminMainPagesTest extends TestCase
{
    use BuildsClasses;
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = $this->makeUser('admin', ['admin_sub_role' => 'admin', 'section' => null]);
        $this->signIn($this->admin);
    }

    private function signIn(User $admin): void
    {
        $this->flushSession();
        $this->actingAs($admin)->withSession([
            'admin_2fa_verified' => true,
            'admin_2fa_user_id' => $admin->id,
            'admin_2fa_verified_at' => now()->timestamp,
        ]);
    }

    public function test_audit_entries_say_what_was_changed_and_never_invent_an_address(): void
    {
        Activity::query()->delete();
        $student = $this->makeUser('student');
        Activity::query()->delete();
        activity()->causedBy($this->admin)->performedOn($student)->log('updated');
        activity()->causedBy($this->admin)->log('session_extended');

        $this->get(route('admin.activity.log'))->assertOk()
            ->assertSee('Updated account of ' . $student->name)->assertSee('Session extended')
            ->assertDontSee('127.0.0.1');
        $this->get(route('admin.dashboard'))->assertOk()->assertSee('Updated account of ' . $student->name);

        activity()->causedBy($this->admin)->withProperties(['ip' => '10.1.2.3'])->log('Signed in');
        $this->get(route('admin.activity.log'))->assertOk()->assertSee('10.1.2.3');
    }

    public function test_announcement_tabs_count_every_audience(): void
    {
        foreach (['All' => 2, 'Parent' => 3, 'Subject' => 1] as $audience => $count) {
            for ($i = 1; $i <= $count; $i++) {
                Announcement::create(['title' => "$audience notice $i", 'content' => 'Text', 'target_audience' => $audience, 'author_id' => $this->admin->id, 'scheduled_for' => now()->subDay()]);
            }
        }
        Announcement::create(['title' => 'Later notice', 'content' => 'Text', 'target_audience' => 'Student', 'author_id' => $this->admin->id, 'scheduled_for' => now()->addWeek()]);

        $response = $this->get(route('admin.announcements.index'))->assertOk()->assertSee('Scheduled');
        $this->assertSame(['total' => 7, 'all' => 2, 'student' => 1, 'teacher' => 0, 'parent' => 3, 'class' => 1], $response->viewData('stats'));

        $this->get(route('admin.announcements.index', ['audience' => 'class']))->assertOk()
            ->assertSee('Subject notice 1')->assertDontSee('Parent notice 1');
    }

    public function test_a_rejected_announcement_keeps_its_text_and_says_why(): void
    {
        $this->from(route('admin.announcements.index'))->followingRedirects()
            ->post(route('admin.announcements.store'), ['title' => '', 'content' => 'My long text', 'target_role' => 'student', 'dialog' => 'addAnnouncementModal'])
            ->assertOk()->assertSee('The title field is required.')->assertSee('My long text')
            ->assertSee('data-open-on-load', false);
    }

    public function test_auditors_can_read_announcements_but_not_change_them(): void
    {
        $text = str_repeat('Read every word of this. ', 20).'The very end.';
        Announcement::create(['title' => 'Long notice', 'content' => $text, 'target_audience' => 'All', 'author_id' => $this->admin->id, 'scheduled_for' => now()->subDay()]);
        $this->signIn($this->makeUser('admin', ['admin_sub_role' => 'auditor', 'section' => null]));

        $this->get(route('admin.announcements.index'))->assertOk()
            ->assertSee('The very end.')->assertDontSee('New announcement')->assertDontSee('data-edit-announcement', false);
    }

    public function test_parent_tabs_count_and_filter_the_accounts(): void
    {
        $linked = $this->makeUser('parent', ['name' => 'Linked Parent']);
        $linked->children()->attach($this->makeUser('student')->id);
        $this->makeUser('parent', ['name' => 'Alone Parent']);
        $this->makeUser('parent', ['name' => 'Closed Parent', 'is_active' => false]);

        $response = $this->get(route('admin.parents.index'))->assertOk();
        $this->assertSame(['total' => 3, 'active' => 2, 'linked' => 1, 'unlinked' => 2, 'inactive' => 1], $response->viewData('stats'));
        $this->get(route('admin.parents.index', ['status' => 'inactive']))->assertOk()
            ->assertSee('Closed Parent')->assertDontSee('Alone Parent');
    }

    public function test_report_types_keep_the_chosen_filters_and_times_are_readable(): void
    {
        $student = $this->makeUser('student', ['course' => 'BSIT']);
        $this->makeClass('REP-1');
        Attendance::create(['user_id' => $student->id, 'subject_code' => 'REP-1', 'date' => '2026-12-10', 'time_in' => '08:15:00', 'status' => 'Present']);

        $html = (string) $this->get(route('admin.reports', ['type' => 'daily', 'date' => '2026-12-10', 'course' => 'BSIT']))->assertOk()
            ->assertSee('8:15 AM')->assertSee('Daily Attendance Report - December 10, 2026')->getContent();
        $this->assertStringContainsString(e(route('admin.reports', ['type' => 'weekly', 'course' => 'BSIT', 'date' => '2026-12-10'])), $html);
        $this->assertStringContainsString(e(route('admin.reports', ['type' => 'daily', 'course' => 'BSIT', 'date' => '2026-12-09'])), $html);
    }

    public function test_reports_survive_broken_dates(): void
    {
        foreach (['daily', 'weekly', 'monthly', 'range', 'percentage'] as $type) {
            $this->get(route('admin.reports', ['type' => $type, 'date' => 'nonsense', 'month' => 'nonsense', 'start_date' => 'nonsense']))->assertOk();
        }
    }

    public function test_the_audit_log_names_people_instead_of_numbers(): void
    {
        $student = $this->makeUser('student', ['name' => 'Ana Cruz']);
        $this->makeClass('IT111');
        $record = Attendance::create(['user_id' => $student->id, 'subject_code' => 'IT111', 'date' => '2026-12-10', 'time_in' => '08:15:00', 'status' => 'Late']);
        $record->update(['status' => 'Excused']);

        $this->get(route('admin.activity.log'))->assertOk()
            ->assertSee('Marked Ana Cruz late, IT111')
            ->assertSee('Changed Ana Cruz from late to excused, IT111')
            ->assertSee('Class on Dec 10, 2026');
        // A search for the student also finds what others did to their records.
        $this->get(route('admin.activity.log', ['search' => 'Ana Cruz']))->assertOk()->assertSee('Marked Ana Cruz late, IT111');
        $this->get(route('admin.activity.log', ['search' => 'Nobody Here']))->assertOk()->assertDontSee('Marked Ana Cruz');
    }

    public function test_administrators_show_their_role_and_leave_unknown_details_empty(): void
    {
        $this->makeUser('admin', ['name' => 'Only Looking', 'admin_sub_role' => 'auditor', 'section' => null]);

        $this->get(route('admin.admins'))->assertOk()
            ->assertSeeInOrder(['Only Looking', 'Auditor'])->assertDontSee('N/A');
    }

    public function test_a_student_search_without_results_offers_to_clear_it(): void
    {
        $clear = 'href="'.e(route('admin.students', ['status' => 'active'])).'"';
        $this->get(route('admin.students', ['search' => 'zzzz', 'status' => 'active']))->assertOk()
            ->assertSee('No students found')->assertSee('<span>Clear search</span>', false)->assertSee($clear, false);
        $this->get(route('admin.students', ['status' => 'active']))->assertOk()->assertDontSee('<span>Clear search</span>', false);
    }

    public function test_settings_and_location_have_one_save_button_each(): void
    {
        $settings = (string) $this->get(route('admin.settings'))->assertOk()->assertSee('System name')->getContent();
        $this->assertSame(1, substr_count($settings, 'Save changes</button>'));

        $location = (string) $this->get(route('admin.gps'))->assertOk()->getContent();
        $this->assertSame(1, substr_count($location, 'Save location</button>'));
        $this->assertStringNotContainsString('Test GPS', $location);
    }

    public function test_the_policy_editor_keeps_a_plain_text_box_behind_it(): void
    {
        $this->get(route('admin.policies.edit'))->assertOk()
            ->assertSee('data-policy-page', false)->assertSee('js/policy-editor.js', false)
            ->assertSee('<textarea name="privacy_content"', false)->assertSee('<textarea name="terms_content"', false);
    }

    public function test_announce_shows_on_the_dashboard_only(): void
    {
        $this->get(route('admin.dashboard'))->assertOk()->assertSee('Announce</span>', false);
        $this->get(route('admin.students'))->assertOk()->assertDontSee('Announce</span>', false);
    }
}
