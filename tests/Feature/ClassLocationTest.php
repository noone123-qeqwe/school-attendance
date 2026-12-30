<?php

namespace Tests\Feature;

use App\Models\AttendanceSession;
use App\Models\ClassLocation;
use App\Models\Setting;
use App\Models\Subject;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** A laptop that cannot find its place uses the exact place a phone saved for the class. */
class ClassLocationTest extends TestCase
{
    use RefreshDatabase;

    private const LAT = 14.5995;
    private const LNG = 120.9842;
    private const METER = 1 / 111195;

    private User $teacher;
    private Subject $subject;

    protected function setUp(): void
    {
        parent::setUp();
        Setting::set('feature.gps_verification', '1');
        Setting::set('gps_radius', '25');
        $this->teacher = $this->teacher();
        $this->subject = Subject::forceCreate(['code' => 'LOC101', 'name' => 'Location', 'course' => 'BSIT', 'year_level' => 1, 'semester' => 1, 'instructor_id' => $this->teacher->id]);
        $this->scheduleClassNow($this->subject);
    }

    private function teacher(): User
    {
        return User::forceCreate(['name' => 'Teacher', 'email' => Str::random(8).'@example.test', 'password' => bcrypt('x'), 'role' => 'teacher', 'is_active' => true, 'email_verified_at' => now()]);
    }

    private function place(string $source, float $metersNorth, ?float $accuracy): array
    {
        return ['location_source' => $source, 'radius_meters' => 25] + ($accuracy === null ? [] : [
            'classroom_lat' => self::LAT + $metersNorth * self::METER, 'classroom_lng' => self::LNG,
            'teacher_accuracy' => $accuracy, 'teacher_location_timestamp_ms' => now()->getTimestampMs(),
        ]);
    }

    private function start(array $place): TestResponse
    {
        return $this->actingAs($this->teacher)->postJson(route('teacher.qr.start'), ['subject_code' => $this->subject->code] + $place);
    }

    private function move(int $session, array $place, ?User $as = null): TestResponse
    {
        return $this->actingAs($as ?? $this->teacher)->postJson(route('teacher.qr.update-location'), ['session_id' => $session] + $place);
    }

    public function test_a_center_less_exact_than_the_area_is_refused(): void
    {
        $this->start($this->place('device', 0, 26))->assertStatus(422);
        $this->start($this->place('device', 0, 126))->assertStatus(422);
        $this->assertSame(0, ClassLocation::count());
        $this->start($this->place('device', 0, 25))->assertOk()->assertJsonPath('radius_meters', 25);
    }

    public function test_a_laptop_uses_the_place_a_phone_saved(): void
    {
        $this->start($this->place('saved', 40, 126))->assertStatus(422)->assertJsonPath('error_type', 'no_saved_location');

        // The laptop starts without the check, then the phone turns it on in the room.
        $session = $this->start(['radius_meters' => 0])->assertOk()->json('session_id');
        $this->move($session, $this->place('saved', 40, 126))->assertStatus(422)->assertJsonPath('error_type', 'no_saved_location');
        $this->move($session, $this->place('device', 0, 5))->assertOk()->assertJsonPath('radius_meters', 25);
        $this->postJson(route('teacher.qr.refresh'), ['session_id' => $session])->assertOk()->assertJsonPath('radius_meters', 25);

        // From now on the laptop needs no phone, with or without a rough reading.
        foreach ([$this->place('saved', 100, 126), $this->place('saved', 0, null)] as $place) {
            $next = $this->start($place)->assertOk()->assertJsonPath('location_source', 'saved')->assertJsonPath('radius_meters', 25);
            $this->assertEqualsWithDelta(self::LAT, (float) AttendanceSession::find($next->json('session_id'))->classroom_lat, 0.000001);
        }
        $again = $this->start(['radius_meters' => 0])->json('session_id');
        $this->move($again, $this->place('saved', 100, 126))->assertOk()->assertJsonPath('location_source', 'saved')->assertJsonPath('radius_meters', 25);
    }

    public function test_the_saved_place_is_not_used_from_somewhere_else(): void
    {
        $this->start($this->place('device', 0, 5))->assertOk();
        $this->start($this->place('saved', 1000, 126))->assertStatus(422)->assertJsonPath('error_type', 'no_saved_location');
        $this->subject->schedules()->update(['room' => 'Room 900']);
        $this->start($this->place('saved', 0, 126))->assertStatus(422)->assertJsonPath('error_type', 'no_saved_location');
    }

    public function test_a_worse_reading_keeps_the_exact_place_and_a_new_room_replaces_it(): void
    {
        $this->start($this->place('device', 0, 5))->assertOk();
        $this->start($this->place('device', 12, 20))->assertOk();
        $this->assertSame(5.0, ClassLocation::sole()->accuracy);
        $this->start($this->place('device', 80, 10))->assertOk();
        $this->assertEqualsWithDelta(self::LAT + 80 * self::METER, ClassLocation::sole()->latitude, 0.000001);
    }

    public function test_a_laptop_can_mark_the_room_on_the_map_without_a_phone(): void
    {
        $this->start($this->place('device', 0, 5))->assertOk();
        $session = $this->start(['radius_meters' => 0])->assertOk()->json('session_id');
        $this->move($session, ['location_source' => 'map', 'radius_meters' => 25])->assertStatus(422);

        // The mark is close to the saved place and less exact, but the teacher chose it, so it wins.
        $mark = ['location_source' => 'map', 'radius_meters' => 25, 'classroom_lat' => self::LAT + 12 * self::METER, 'classroom_lng' => self::LNG];
        $this->move($session, $mark)->assertOk()->assertJsonPath('location_source', 'map')->assertJsonPath('radius_meters', 25);
        $this->assertEqualsWithDelta(self::LAT + 12 * self::METER, (float) AttendanceSession::find($session)->classroom_lat, 0.000001);
        $this->assertEqualsWithDelta(self::LAT + 12 * self::METER, ClassLocation::sole()->latitude, 0.000001);

        $this->start($this->place('saved', 100, 135))->assertOk()->assertJsonPath('location_source', 'saved')->assertJsonPath('radius_meters', 25);
        $other = $this->teacher();
        $this->flushSession();
        $this->move($session, $mark, $other)->assertForbidden();
    }

    public function test_another_teacher_cannot_use_or_change_it(): void
    {
        $session = $this->start($this->place('device', 0, 5))->json('session_id');
        $other = $this->teacher();
        $this->flushSession();
        $this->move($session, $this->place('saved', 0, null), $other)->assertForbidden();
        $this->move($session, $this->place('device', 60, 5), $other)->assertForbidden();
        $this->assertEqualsWithDelta(self::LAT, ClassLocation::sole()->latitude, 0.000001);
    }
}
