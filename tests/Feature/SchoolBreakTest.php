<?php

namespace Tests\Feature;

use App\Models\Attendance;
use App\Models\AttendanceSession;
use App\Models\Holiday;
use App\Models\Setting;
use App\Models\Subject;
use App\Models\User;
use App\Services\AnalyticsService;
use App\Services\AttendanceAutoCloseService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsClasses;
use Tests\TestCase;

/** A break such as Christmas is entered once and stops attendance on every day in it. */
class SchoolBreakTest extends TestCase
{
    use BuildsClasses;
    use RefreshDatabase;

    private User $admin;
    private User $teacher;
    private User $student;
    private Subject $class;

    protected function setUp(): void
    {
        parent::setUp();
        // A Monday in the break, after the 10:00-11:00 class has ended.
        Carbon::setTestNow(Carbon::parse('2026-12-14 15:00:00', 'Asia/Manila'));
        $this->admin = $this->makeAdmin();
        $this->teacher = $this->makeUser('teacher');
        $this->student = $this->makeUser('student');
        $this->class = $this->makeClass('XMAS-1', ['section' => 'A', 'instructor_id' => $this->teacher->id]);
        $this->enroll($this->student, $this->class);
        Holiday::query()->delete();
    }

    /** Each person signs in on their own browser. */
    private function as(User $user): self
    {
        $this->flushSession();

        return $this->actingAs($user);
    }

    private function saveBreak(array $changes = [])
    {
        return $this->as($this->admin)->postJson(route('admin.calendar.store'), array_merge([
            'name' => 'Christmas break', 'type' => 'no_class', 'date' => '2026-12-13', 'end_date' => '2027-01-04',
        ], $changes));
    }

    private function start()
    {
        return $this->as($this->teacher)->postJson(route('teacher.qr.start'), ['subject_code' => 'XMAS-1', 'radius_meters' => 0]);
    }

    public function test_a_break_is_saved_once_for_every_day_and_keeps_existing_holidays(): void
    {
        Holiday::create(['date' => '2026-12-25', 'name' => 'Christmas Day', 'type' => 'national', 'is_active' => true, 'created_by' => $this->admin->id]);

        $this->saveBreak()->assertOk()->assertJsonPath('days_added', 22);

        $this->assertSame(23, Holiday::whereBetween('date', ['2026-12-13', '2027-01-04'])->count());
        $this->assertSame('Christmas Day', Holiday::getHoliday('2026-12-25')->name);
        $this->assertNull(Holiday::getHoliday('2026-12-12'));
        $this->assertNull(Holiday::getHoliday('2027-01-05'));
        $map = app(AnalyticsService::class)->getHolidayCalendarData(2026, 12)['hcalEventsMap'];
        $this->assertSame(22, $map['2026-12-14'][0]['break_days']);
        $this->assertSame(1, $map['2026-12-25'][0]['break_days']);
    }

    public function test_wrong_ranges_are_refused(): void
    {
        $this->saveBreak(['end_date' => '2026-12-01'])->assertStatus(422)->assertJsonValidationErrors('end_date');
        $this->saveBreak(['end_date' => '2028-01-04'])->assertStatus(422)->assertJsonValidationErrors('end_date');
        $this->saveBreak(['type' => 'school_event'])->assertStatus(422)->assertJsonValidationErrors('end_date');
        $this->assertSame(0, Holiday::count());

        $this->saveBreak()->assertOk();
        $this->saveBreak()->assertStatus(422)->assertJsonValidationErrors('date');
    }

    public function test_only_an_admin_can_save_a_break(): void
    {
        $this->as($this->teacher)->postJson('/admin/calendar', ['name' => 'X', 'type' => 'no_class', 'date' => '2026-12-13', 'end_date' => '2026-12-20'])->assertForbidden();
        $this->assertSame(0, Holiday::count());
    }

    public function test_a_break_stops_sessions_and_absences_until_it_ends(): void
    {
        $this->saveBreak()->assertOk();

        $this->start()->assertStatus(422)->assertJsonPath('success', false);
        $this->assertStringContainsString('Christmas break', $this->start()->json('message'));
        $this->assertSame(0, AttendanceSession::count());
        $this->as($this->teacher)->getJson(route('teacher.qr.schedule', ['subject_code' => 'XMAS-1']))
            ->assertOk()->assertJsonPath('status', 'no_classes')->assertJsonPath('can_start', false);
        $this->artisan('attendance:mark-absent')->assertSuccessful();
        $this->assertSame(0, Attendance::count());

        // The first Monday after the break is a normal class day again.
        Carbon::setTestNow(Carbon::parse('2027-01-11 10:05:00', 'Asia/Manila'));
        $this->start()->assertOk()->assertJsonPath('success', true);
    }

    public function test_a_break_added_during_a_session_marks_nobody_absent(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-14 10:30:00', 'Asia/Manila'));
        $this->start()->assertOk();
        $this->saveBreak()->assertOk();

        Carbon::setTestNow(Carbon::parse('2026-12-14 18:00:00', 'Asia/Manila'));
        app(AttendanceAutoCloseService::class)->closeExpiredSessions();
        $this->assertSame(0, AttendanceSession::where('active', true)->count());
        $this->assertSame(0, Attendance::count());
    }

    public function test_sessions_stay_open_when_holidays_do_not_stop_attendance(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-14 10:30:00', 'Asia/Manila'));
        $this->saveBreak()->assertOk();
        Setting::set('auto_holiday', '0');
        Setting::flushCache();

        $this->start()->assertOk();
    }

    public function test_a_whole_break_is_removed_together_without_other_holidays(): void
    {
        $christmas = ['name' => 'Christmas Day', 'type' => 'national', 'is_active' => true, 'created_by' => $this->admin->id];
        Holiday::create($christmas + ['date' => '2026-12-25']);
        Holiday::create($christmas + ['date' => '2027-12-25']);
        $this->saveBreak()->assertOk();

        $one = Holiday::getHoliday('2026-12-14');
        $this->as($this->admin)->deleteJson(route('admin.calendar.destroy', $one->id), ['entity_type' => 'holiday'])->assertOk();
        $this->assertSame(23, Holiday::count());

        $day = Holiday::getHoliday('2026-12-28');
        $this->as($this->admin)->deleteJson(route('admin.calendar.destroy', $day->id), ['entity_type' => 'holiday', 'whole_break' => 1])->assertOk();
        $this->assertSame(['Christmas Day', 'Christmas Day'], Holiday::orderBy('date')->pluck('name')->all());
    }
}
