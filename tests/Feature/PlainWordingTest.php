<?php

namespace Tests\Feature;

use App\Models\AcademicYear;
use App\Models\Attendance;
use App\Models\Notification;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** The words people read must say what really happened. */
class PlainWordingTest extends TestCase
{
    use RefreshDatabase;

    public function test_semesters_have_real_names_and_a_missing_one_has_none(): void
    {
        $names = array_map(AcademicYear::semesterName(...), ['1', 2, '3', 'Summer', '2nd Semester', null, '', '9']);

        $this->assertSame(['1st Semester', '2nd Semester', 'Summer Term', 'Summer Term', '2nd Semester', null, null, null], $names);
    }

    public function test_check_in_methods_read_as_words_and_an_absence_has_none(): void
    {
        $label = fn (string $method, string $status = 'Present', ?string $time = '08:00:00') => (new Attendance)
            ->forceFill(['method' => $method, 'status' => $status, 'time_in' => $time])->methodLabel();

        $this->assertSame('Scanned QR', $label('qr'));
        $this->assertSame('Scanned QR', $label('qr_face_live'));
        $this->assertSame('Location check', $label('manual_gps'));
        $this->assertSame('Marked by teacher', $label('manual'));
        $this->assertSame('Helped by a classmate', $label('peer_biometric'));
        $this->assertNull($label('manual_gps', 'Absent', null));
        $this->assertNull($label(Attendance::METHOD_AUTOMATIC_ABSENCE, 'Absent', null));
        $this->assertSame('Marked by teacher', $label('manual', 'Absent', null));
    }

    public function test_repeated_absences_reach_parents_as_a_warning(): void
    {
        $parent = User::forceCreate([
            'name' => 'Test Parent', 'email' => 'wording.parent@example.com', 'password' => bcrypt('secret-pass-1'), 'role' => 'parent',
            'email_verified_at' => now(),
        ]);
        Notification::create(['user_id' => $parent->id, 'type' => 'chronic_absenteeism', 'message' => 'Three absences in a row in IT 101.']);

        $this->actingAs($parent)->get(route('parent.notifications', ['type' => 'warning']))
            ->assertOk()->assertSee('Three absences in a row in IT 101.')
            ->assertSee('Attendance Warning')->assertSee('pf-alert-icon is-warning', false);
    }

    public function test_opening_an_alert_marks_it_read_so_no_card_needs_its_own_button(): void
    {
        $parent = User::forceCreate([
            'name' => 'Test Parent', 'email' => 'open.parent@example.com', 'password' => bcrypt('secret-pass-1'), 'role' => 'parent',
            'email_verified_at' => now(),
        ]);
        $alert = Notification::create(['user_id' => $parent->id, 'type' => 'announcement', 'message' => 'Classes resume Monday.']);
        Notification::create(['user_id' => $parent->id, 'type' => 'announcement', 'message' => 'Old news.', 'is_read' => true]);

        $html = $this->actingAs($parent)->get(route('parent.notifications'))->assertOk()
            ->assertDontSee('>Mark read<', false)->assertSee('Mark all read')->getContent();
        $this->assertSame(1, substr_count($html, 'data-mark-alert-read='));
        $this->assertStringContainsString('class="pf-alert-open" data-mark-alert-read="' . $alert->id . '"', $html);
    }
}
