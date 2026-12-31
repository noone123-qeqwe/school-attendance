<?php

namespace Tests\Feature;

use App\Models\Attendance;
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
    /** One meter north at this latitude, on the true shape of the earth. */
    private const METER = 1 / 110645;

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

    public function test_a_class_stays_in_its_room_when_the_teacher_leaves_with_the_phone(): void
    {
        $session = $this->start($this->place('device', 0, 5))->assertOk()->json('session_id');
        $center = fn (int $id) => ((float) AttendanceSession::find($id)->classroom_lat - self::LAT) / self::METER;

        // Tapping Location check from 300 m away asks first and changes nothing.
        $this->move($session, $this->place('device', 300, 5))->assertStatus(409)->assertJsonPath('error_type', 'away_from_room')->assertJsonPath('distance', 300);
        $this->assertEqualsWithDelta(0, $center($session), 0.1);
        $this->assertEqualsWithDelta(self::LAT, ClassLocation::sole()->latitude, 0.000001);

        // Starting from the office uses the room, also on a page opened before this change.
        foreach ([$this->place('device', 300, 5), $this->place('saved', 0, null)] as $place) {
            $next = $this->start($place)->assertOk()->assertJsonPath('location_source', 'saved')->json('session_id');
            $this->assertEqualsWithDelta(0, $center($next), 0.1);
        }
        $this->assertEqualsWithDelta(self::LAT, ClassLocation::sole()->latitude, 0.000001);

        // The class really moved, and the teacher said so.
        $this->move($next, ['move_class' => true] + $this->place('device', 300, 5))->assertOk();
        $this->assertEqualsWithDelta(300, $center($next), 0.1);
    }

    public function test_each_room_has_its_own_place(): void
    {
        $this->start($this->place('device', 0, 5))->assertOk();
        $this->subject->schedules()->update(['room' => 'Room 900']);
        $this->start($this->place('saved', 0, 126))->assertStatus(422)->assertJsonPath('error_type', 'no_saved_location');
    }

    public function test_a_class_in_another_room_today_keeps_the_saved_room_for_every_class(): void
    {
        $this->subject->schedules()->update(['room' => 'Room 204']);
        $second = Subject::forceCreate(['code' => 'LOC102', 'name' => 'Second', 'course' => 'BSIT', 'year_level' => 1, 'semester' => 1, 'instructor_id' => $this->teacher->id]);
        $this->scheduleClassNow($second);
        $second->schedules()->update(['room' => 'Room 204']);
        $this->register(['accuracy' => 5])->assertOk();
        $saved = fn (string $code) => $this->getJson(route('teacher.qr.room-location', $code))->assertOk()->json('rooms.0.saved.latitude');

        // The second class moves for today, once with a phone and once on the map.
        $session = $this->actingAs($this->teacher)->postJson(route('teacher.qr.start'), ['subject_code' => 'LOC102'] + $this->place('saved', 0, null))->assertOk()->json('session_id');
        $this->move($session, ['move_class' => true] + $this->place('device', 200, 8))->assertOk()->assertJsonPath('session_only', true);
        $this->assertEqualsWithDelta(self::LAT + 200 * self::METER, (float) AttendanceSession::find($session)->classroom_lat, 0.000001);
        $this->move($session, ['location_source' => 'map', 'radius_meters' => 25, 'classroom_lat' => self::LAT + 40 * self::METER, 'classroom_lng' => self::LNG])
            ->assertOk()->assertJsonPath('session_only', true);
        $this->assertSame(1, ClassLocation::count());
        $this->assertEqualsWithDelta(self::LAT, $saved('LOC101'), 0.000001);
        $this->assertEqualsWithDelta(self::LAT, $saved('LOC102'), 0.000001);

        // Starting next door does not change the saved room either.
        $this->start($this->place('device', 35, 8))->assertOk();
        $this->assertEqualsWithDelta(self::LAT, $saved('LOC101'), 0.000001);

        // Only an explicit choice replaces it, only by the teacher, and only while the class runs.
        $replace = fn () => $this->postJson(route('teacher.qr.room-location.store', 'LOC102'), ['location_source' => 'session', 'session_id' => $session]);
        $other = $this->teacher();
        $this->flushSession();
        $this->actingAs($other);
        $replace()->assertForbidden();
        $this->flushSession();
        $this->actingAs($this->teacher);
        $replace()->assertOk();
        $this->assertEqualsWithDelta(self::LAT + 40 * self::METER, $saved('LOC102'), 0.000001);
        AttendanceSession::whereKey($session)->update(['active' => false]);
        $replace()->assertStatus(422);
    }

    public function test_another_room_can_be_chosen_at_the_start_and_lasts_for_that_class_period(): void
    {
        $this->register(['room' => '', 'accuracy' => 5])->assertOk();
        $center = fn (int $id) => round(((float) AttendanceSession::find($id)->classroom_lat - self::LAT) / self::METER);
        $moved = fn () => $this->getJson(route('teacher.qr.room-location', 'LOC101'))->assertOk()->json('rooms.0.moved');
        $this->assertFalse($moved());

        // The same exactness is needed, and a map place needs the choice.
        $this->start(['other_room' => true] + $this->place('device', 200, 40))->assertStatus(422);
        $this->start($this->place('map', 200, 5))->assertStatus(422);

        $first = $this->start(['other_room' => true] + $this->place('device', 200, 8))->assertOk()->assertJsonPath('center.other_room', true)->json('session_id');
        $this->assertSame(200.0, $center($first));
        $this->assertEqualsWithDelta(self::LAT, ClassLocation::sole()->latitude, 0.000001);
        $this->assertTrue($moved());

        // A better reading in that room is not another move, and nothing is asked.
        $this->move($first, $this->place('device', 210, 6))->assertOk()->assertJsonPath('session_only', true)->assertJsonPath('ask_to_replace', false);
        // The first class page or assistant that starts it again stays there.
        $again = $this->start($this->place('saved', 0, null))->assertOk()->assertJsonPath('center.other_room', true)->json('session_id');
        $this->assertSame(210.0, $center($again));

        // Back to the usual room, and it stays there.
        $back = $this->start(['usual_room' => true] + $this->place('saved', 0, null))->assertOk()->assertJsonPath('center.other_room', false)->json('session_id');
        $this->assertSame(0.0, $center($back));
        $this->assertFalse($moved());
        $this->assertSame(0.0, $center($this->start($this->place('saved', 0, null))->json('session_id')));

        // On a laptop the room is marked on the map. The next class period is in the usual room again.
        $map = $this->start(['other_room' => true] + $this->place('map', 90, null) + ['classroom_lat' => self::LAT + 90 * self::METER, 'classroom_lng' => self::LNG])->assertOk()->json('session_id');
        $this->assertSame(90.0, $center($map));
        AttendanceSession::whereKey($map)->update(['created_at' => now()->subDay()]);
        AttendanceSession::where('id', '<', $map)->delete();
        $this->assertFalse($moved());
        $this->assertSame(0.0, $center($this->start($this->place('saved', 0, null))->json('session_id')));
        $this->assertEqualsWithDelta(self::LAT, ClassLocation::sole()->latitude, 0.000001);
    }

    public function test_going_back_to_the_usual_room_during_class_ends_the_move(): void
    {
        $this->register(['room' => '', 'accuracy' => 5])->assertOk();
        $session = $this->start(['other_room' => true] + $this->place('device', 200, 8))->assertOk()->json('session_id');
        $this->move($session, $this->place('device', 2, 6))->assertOk()->assertJsonPath('session_only', false)->assertJsonPath('center.other_room', false);
        $this->move($session, ['move_class' => true] + $this->place('device', 200, 8))->assertOk()->assertJsonPath('ask_to_replace', true);
        $this->move($session, ['location_source' => 'saved', 'radius_meters' => 25])->assertOk()->assertJsonPath('center.other_room', false);
    }

    public function test_another_room_never_becomes_the_saved_one_when_no_room_is_saved_yet(): void
    {
        $session = $this->start(['other_room' => true] + $this->place('device', 200, 8))->assertOk()->assertJsonPath('center.other_room', true)->json('session_id');
        $this->move($session, $this->place('device', 201, 6))->assertOk();
        $this->assertSame(0, ClassLocation::count());
    }

    public function test_a_class_with_two_rooms_outside_its_hours_uses_the_room_the_teacher_set_last(): void
    {
        $this->subject->schedules()->delete();
        foreach ([['1', '08:00:00', '09:00:00'], ['Lab 2', '10:00:00', '11:00:00']] as [$room, $start, $end]) {
            $this->subject->schedules()->create(['day' => now('Asia/Manila')->addDays(3)->format('l'), 'start_time' => $start, 'end_time' => $end, 'room' => $room]);
        }
        $places = app(\App\Services\ClassLocationService::class);
        $this->assertNull($places->startingPlace($this->subject));
        foreach (['1', 'LAB 2', '1'] as $n => $room) {
            $this->travel(1)->minutes();
            $this->register(['room' => $room, 'latitude' => self::LAT + $n * 10 * self::METER])->assertOk();
            $this->assertEqualsWithDelta(self::LAT + $n * 10 * self::METER, $places->startingPlace($this->subject)['latitude'], 0.000001);
            $this->assertSame([$room], array_column(array_filter($places->rooms($this->subject), fn ($item) => $item['now']), 'room'));
        }
    }

    public function test_a_phone_with_a_wrong_clock_or_a_slow_measurement_can_still_set_and_use_a_room(): void
    {
        $wrongClock = now()->subMinutes(5)->getTimestampMs();
        $this->register(['room' => '', 'timestamp_ms' => $wrongClock, 'age_ms' => 30000])->assertOk();
        $device = ['teacher_location_timestamp_ms' => $wrongClock] + $this->place('device', 200, 8);
        $this->start(['other_room' => true] + $device)->assertStatus(422);
        $session = $this->start(['other_room' => true, 'teacher_location_age_ms' => 30000] + $device)->assertOk()->json('session_id');
        $this->move($session, ['teacher_location_age_ms' => 61000] + $device)->assertStatus(422);
        $this->move($session, ['teacher_location_age_ms' => 30000] + $device)->assertOk();
    }

    public function test_a_worse_reading_keeps_the_exact_place_and_a_new_room_replaces_it_when_the_teacher_says_so(): void
    {
        $this->start($this->place('device', 0, 5))->assertOk();
        $this->start($this->place('device', 12, 20))->assertOk();
        $this->assertSame(5.0, ClassLocation::sole()->accuracy);
        $session = $this->start(['radius_meters' => 0])->json('session_id');
        $this->move($session, ['move_class' => true] + $this->place('device', 80, 10))->assertOk();
        $this->assertEqualsWithDelta(self::LAT, ClassLocation::sole()->latitude, 0.000001);
        $this->postJson(route('teacher.qr.room-location.store', 'LOC101'), ['location_source' => 'session', 'session_id' => $session, 'accuracy' => 10])->assertOk();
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

    public function test_the_page_of_a_normal_class_has_the_map(): void
    {
        $this->assertFalse(\App\Services\TestDataService::isTestClass($this->subject));
        $this->actingAs($this->teacher)->get(route('teacher.qr', $this->subject->code))->assertOk()
            ->assertSee('id="roomMapDialog"', false)->assertSee('js/school-map.js', false);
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

    private function register(array $place, ?User $as = null, ?Subject $subject = null): TestResponse
    {
        return $this->actingAs($as ?? $this->teacher)->postJson(route('teacher.qr.room-location.store', ($subject ?? $this->subject)->code), $place + [
            'room' => 'ROOM 204', 'location_source' => 'device', 'latitude' => self::LAT, 'longitude' => self::LNG, 'accuracy' => 6, 'timestamp_ms' => now()->getTimestampMs(),
        ]);
    }

    public function test_a_room_can_be_set_before_the_class_and_is_used_when_it_starts(): void
    {
        $this->subject->schedules()->update(['room' => 'Room 204']);
        $this->travel(-3)->hours();
        $this->register([])->assertOk()->assertJsonPath('rooms.0.label', 'Room 204')->assertJsonPath('rooms.0.saved.accuracy', 6)->assertJsonPath('rooms.0.saved.shared', false);
        $this->travelBack();
        $this->flushSession();
        $session = $this->start($this->place('saved', 100, 126))->assertOk()->assertJsonPath('location_source', 'saved')->assertJsonPath('radius_meters', 25)->json('session_id');
        $this->assertEqualsWithDelta(self::LAT, (float) AttendanceSession::find($session)->classroom_lat, 0.000001);
    }

    public function test_setting_a_room_early_keeps_the_same_strict_rules(): void
    {
        $this->subject->schedules()->update(['room' => 'Room 204']);
        $this->register(['accuracy' => 26])->assertStatus(422);
        $this->register(['timestamp_ms' => now()->subMinute()->getTimestampMs()])->assertStatus(422);
        $this->register(['age_ms' => 61000])->assertStatus(422);
        $this->register(['age_ms' => -1])->assertStatus(422);
        $this->register(['accuracy' => null])->assertStatus(422);
        $this->register(['room' => 'ROOM 999'])->assertStatus(422);
        $this->register(['latitude' => 0, 'longitude' => 0])->assertStatus(422);
        $this->flushSession();
        $this->register([], $this->teacher())->assertForbidden();
        $this->flushSession();
        $this->register([], $this->student(9))->assertStatus(403);
        Setting::set('feature.gps_verification', '0');
        $this->flushSession();
        $this->register([])->assertStatus(422);
        $this->assertSame(0, ClassLocation::count());
    }

    public function test_a_place_far_from_the_room_or_the_school_must_be_confirmed(): void
    {
        $this->subject->schedules()->update(['room' => 'Room 204']);
        Setting::set('gps_lat', (string) self::LAT);
        Setting::set('gps_lng', (string) self::LNG);
        $this->register(['latitude' => self::LAT + 3000 * self::METER])->assertStatus(409)->assertJsonPath('from', 'campus')->assertJsonPath('distance', 3000);
        $this->assertSame(0, ClassLocation::count());

        $this->register(['latitude' => self::LAT + 300 * self::METER])->assertOk();
        $this->register(['latitude' => self::LAT + 330 * self::METER])->assertOk();
        $this->register([])->assertStatus(409)->assertJsonPath('from', 'room')->assertJsonPath('distance', 330);
        $this->assertEqualsWithDelta(self::LAT + 330 * self::METER, ClassLocation::sole()->latitude, 0.000001);
        $this->register(['confirmed' => true])->assertOk();
        $this->assertEqualsWithDelta(self::LAT, ClassLocation::sole()->latitude, 0.000001);
        // Confirming never skips the accuracy rule.
        $this->register(['confirmed' => true, 'accuracy' => 40])->assertStatus(422);
    }

    public function test_a_place_saved_by_itself_is_not_shared_until_the_teacher_sets_it(): void
    {
        $this->subject->schedules()->update(['room' => 'Room 204']);
        $second = Subject::forceCreate(['code' => 'LOC102', 'name' => 'Second', 'course' => 'BSIT', 'year_level' => 1, 'semester' => 1, 'instructor_id' => $this->teacher->id]);
        $this->scheduleClassNow($second);
        $second->schedules()->update(['room' => 'Room 204']);
        $rooms = fn (string $code) => $this->getJson(route('teacher.qr.room-location', $code))->assertOk();

        // Started from the office, which is saved for this class only.
        $session = $this->start($this->place('device', 0, 5))->assertOk()->json('session_id');
        $rooms('LOC101')->assertJsonPath('rooms.0.saved.checked', false);
        $rooms('LOC102')->assertJsonPath('rooms.0.saved', null);

        // Tapping Location check in the room is a choice, also when the place stays the same.
        $this->move($session, $this->place('device', 1, 12))->assertOk();
        $rooms('LOC101')->assertJsonPath('rooms.0.saved.checked', true);
        $rooms('LOC102')->assertJsonPath('rooms.0.saved.shared', true);

        // A place set on purpose also wins over one the other class saved by itself.
        ClassLocation::create(['subject_id' => $second->id, 'room' => 'ROOM 204', 'latitude' => self::LAT + 300 * self::METER, 'longitude' => self::LNG, 'accuracy' => 5]);
        $rooms('LOC102')->assertJsonPath('rooms.0.saved.shared', true)->assertJsonPath('rooms.0.saved.checked', true);
    }

    public function test_my_classes_lists_each_room_without_a_place_once(): void
    {
        $this->subject->schedules()->update(['room' => '204']);
        foreach (['LOC102' => '204', 'LOC103' => 'Lab 1', 'LOC104' => 'Online'] as $code => $room) {
            $subject = Subject::forceCreate(['code' => $code, 'name' => $code, 'course' => 'BSIT', 'year_level' => 1, 'semester' => 1, 'instructor_id' => $this->teacher->id]);
            $this->scheduleClassNow($subject);
            $subject->schedules()->update(['room' => $room]);
        }
        $places = app(\App\Services\ClassLocationService::class);
        $missing = fn () => array_column($places->missing(Subject::with('schedules')->orderBy('code')->get()), 'label');
        $this->assertSame(['Room 204', 'Lab 1'], $missing());
        $this->register(['room' => '204'])->assertOk();
        $this->assertSame(['Lab 1'], $missing());

        $this->get(route('teacher.classroom.index'))->assertOk();
    }

    public function test_classes_in_the_same_room_share_its_place_until_they_set_their_own(): void
    {
        $this->subject->schedules()->update(['room' => 'Room 204']);
        $this->register(['location_source' => 'map', 'accuracy' => null, 'timestamp_ms' => null])->assertOk();

        $other = $this->teacher();
        $second = Subject::forceCreate(['code' => 'LOC102', 'name' => 'Second', 'course' => 'BSIT', 'year_level' => 1, 'semester' => 1, 'instructor_id' => $other->id]);
        $this->scheduleClassNow($second);
        $second->schedules()->update(['room' => ' room 204 ']);
        $this->flushSession();
        $this->actingAs($other)->postJson(route('teacher.qr.start'), ['subject_code' => 'LOC102'] + $this->place('saved', 0, null))
            ->assertOk()->assertJsonPath('location_source', 'saved')->assertJsonPath('center.saved.accuracy', 10);

        // Their own place never changes the one of the first class.
        $this->register(['latitude' => self::LAT + 40 * self::METER], $other, $second)->assertOk()->assertJsonPath('rooms.0.saved.shared', false);
        $this->assertEqualsWithDelta(self::LAT, ClassLocation::where('subject_id', $this->subject->id)->sole()->latitude, 0.000001);

        // "TBA" is not a room, so nothing is shared.
        foreach (['TBA', 'Online', 'Room TBA', ''] as $name) {
            $this->subject->schedules()->update(['room' => $name]);
            ClassLocation::where('subject_id', $this->subject->id)->update(['room' => mb_strtoupper($name)]);
            $second->schedules()->update(['room' => $name]);
            $this->getJson(route('teacher.qr.room-location', 'LOC102'))->assertOk()->assertJsonPath('rooms.0.saved', null);
        }
    }

    private function student(int $n): User
    {
        $student = User::forceCreate(['name' => "Student {$n}", 'student_number' => (string) (2024000 + $n), 'email' => "loc{$n}@example.test", 'password' => bcrypt('x'), 'role' => 'student', 'is_active' => true, 'email_verified_at' => now(), 'course' => 'BSIT', 'year_level' => '1', 'semester' => '1']);
        $student->enrolledSubjects()->attach($this->subject->id);

        return $student;
    }

    private function scan(User $student, int $session, float $metersNorth, float $accuracy, bool $mock = false): TestResponse
    {
        $this->flushSession();

        return $this->actingAs($student)->postJson(route('qr.scan.process'), [
            'token' => AttendanceSession::find($session)->token, 'device_key' => 'phone-'.$student->id,
            'latitude' => self::LAT + $metersNorth * self::METER, 'longitude' => self::LNG,
            'accuracy' => $accuracy, 'location_timestamp_ms' => now()->getTimestampMs(), 'location_is_mock' => $mock,
        ]);
    }

    private function refresh(int $session): TestResponse
    {
        $this->flushSession();

        return $this->actingAs($this->teacher)->postJson(route('teacher.qr.refresh'), ['session_id' => $session])->assertOk();
    }

    public function test_students_are_checked_in_the_other_room_and_in_the_usual_room_next_time(): void
    {
        // Only the place is tested here, not whose phone it is.
        foreach (['require_biometric', 'enforce_device_binding', 'anti_proxy_device_check'] as $key) {
            Setting::set($key, '0');
        }
        $this->register(['room' => '', 'accuracy' => 5])->assertOk();
        [$one, $two, $three, $four] = array_map(fn (int $n) => $this->student($n), [1, 2, 3, 4]);
        $session = $this->start(['other_room' => true] + $this->place('device', 200, 8))->assertOk()->json('session_id');

        // In the other room, in the usual room, and too close to the edge to be sure.
        $this->scan($one, $session, 205, 8)->assertOk()->assertJsonPath('success', true);
        $this->scan($two, $session, 0, 8)->assertStatus(422)->assertJsonPath('error_type', 'outside_classroom');
        $this->scan($three, $session, 230, 12)->assertStatus(422)->assertJsonPath('error_type', 'location_uncertain');

        // The next week the class is in its usual room without anyone doing anything.
        $this->travel(7)->days();
        $this->flushSession();
        $next = $this->start($this->place('saved', 0, null))->assertOk()->assertJsonPath('center.other_room', false)->json('session_id');
        $this->scan($two, $next, 5, 8)->assertOk()->assertJsonPath('success', true);
        $this->scan($four, $next, 200, 8)->assertStatus(422)->assertJsonPath('error_type', 'outside_classroom');
    }

    public function test_signs_of_a_fake_location_only_ask_the_teacher_to_look(): void
    {
        foreach (['require_biometric', 'enforce_device_binding', 'anti_proxy_device_check'] as $key) {
            Setting::set($key, '0');
        }
        $session = $this->start($this->place('device', 0, 5))->assertOk()->json('session_id');
        [$honest, $app, $still, $wifi, $jumper] = array_map(fn (int $n) => $this->student($n), [1, 2, 3, 4, 5]);
        $all = [$honest, $app, $still, $wifi, $jumper];
        foreach ($all as $student) {
            $this->scan($student, $session, 1, 4, $student->is($app))->assertOk();
            $this->refresh($session);
        }
        $check = function (User $student, float $meters, float $accuracy, array $more = []) use ($session) {
            $this->flushSession();

            return $this->actingAs($student)->postJson(route('student.presence.verify'), $more + ['session_id' => $session, 'device_key' => 'phone-'.$student->id,
                'latitude' => self::LAT + $meters * self::METER, 'longitude' => self::LNG, 'accuracy' => $accuracy, 'location_timestamp_ms' => now()->getTimestampMs()])->assertOk();
        };
        $seen = function (?User $as = null) use ($session): array {
            $this->flushSession();

            return collect($this->actingAs($as ?? $this->teacher)->getJson($as ? route('student-assistant.sessions.clockins', $session) : route('teacher.qr.clockins', ['session_id' => $session]))->assertOk()->json('clockins'))
                ->filter(fn ($row) => $row['location_warning'])->pluck('location_warning', 'name')->all();
        };
        $this->assertSame([$app->name => 'mock'], $seen());

        // One old reading sent many times is a slow phone, not a frozen one.
        $old = now()->getTimestampMs();
        foreach (range(1, 9) as $i) {
            $check($honest, 1, 4, ['location_timestamp_ms' => $old]);
        }
        foreach (range(1, 10) as $i) {
            $this->travel(45)->seconds();
            $check($honest, 1 + $i / 10, 4);
            $check($still, 1, 4);
            $check($wifi, 1, 14);
        }
        $this->assertEquals([$app->name => 'mock', $still->name => 'frozen'], $seen());

        // Nobody is refused or marked by a sign alone.
        foreach ([$app, $still] as $student) {
            $this->assertDatabaseHas('attendances', ['user_id' => $student->id, 'status' => 'Present', 'monitoring_status' => 'active']);
        }

        $check($jumper, 1, 4);
        Attendance::where('user_id', $jumper->id)->update(['last_latitude' => self::LAT + 9000 * self::METER, 'last_location_check_at' => now()]);
        $this->travel(5)->seconds();
        $check($jumper, 1, 4);
        $this->assertSame('jump', $seen()[$jumper->name]);
        $check($jumper, 1, 4, ['location_is_mock' => true]);
        $this->assertSame('mock', $seen()[$jumper->name]);

        // The teacher looked: the mark is settled.
        $this->flushSession();
        $this->actingAs($this->teacher)->postJson(route('teacher.qr.override'), ['session_id' => $session, 'student_id' => $still->id, 'status' => 'Present'])->assertOk();
        $this->assertArrayNotHasKey($still->name, $seen());

        // A student assistant is a classmate and does not see it.
        \App\Models\ClassStudentAssistant::forceCreate(['subject_id' => $this->subject->id, 'student_id' => $honest->id, 'assigned_by_teacher_id' => $this->teacher->id, 'active_slot' => 1, 'starts_at' => now()->subHour(), 'expires_at' => now()->addDay()]);
        $this->assertSame([], $seen($honest));
    }

    public function test_the_head_count_is_only_in_test_classes_and_undo_keeps_the_check_in_time(): void
    {
        $page = fn () => $this->actingAs($this->teacher)->get(route('teacher.qr', $this->subject->code))->assertOk();
        $page()->assertDontSee('id="headCount"', false)->assertDontSee('head-count.js', false);
        $session = $this->start($this->place('device', 0, 5))->assertOk()->json('session_id');
        $student = $this->student(1);
        $record = Attendance::forceCreate(['user_id' => $student->id, 'subject_id' => $this->subject->id, 'subject_code' => $this->subject->code, 'subject_name' => $this->subject->name,
            'class' => 'A', 'session_id' => $session, 'date' => now('Asia/Manila')->toDateString(), 'time_in' => now('Asia/Manila')->format('H:i:s'), 'checked_in_at' => now(), 'status' => 'Present', 'method' => 'qr']);
        $time = $record->time_in;
        $this->travel(9)->minutes();
        foreach (['Absent', 'Present'] as $status) {
            $this->actingAs($this->teacher)->postJson(route('teacher.qr.override'), ['session_id' => $session, 'student_id' => $student->id, 'status' => $status])->assertOk();
        }
        $this->assertSame((string) $time, (string) $record->fresh()->time_in);

        $this->subject->update(['code' => 'TEST-HC1', 'name' => 'Head count '.\App\Services\TestDataService::LABEL]);
        $page()->assertSee('id="headCount"', false)->assertSee('head-count.js', false);
    }

    public function test_the_teacher_is_warned_when_students_are_refused_from_one_far_place_and_moving_the_center_fixes_it(): void
    {
        foreach (['require_biometric', 'enforce_device_binding', 'anti_proxy_device_check'] as $key) {
            Setting::set($key, '0');
        }
        // The center was set 316 m away from the room, as with a campus point.
        Setting::set('gps_lat', (string) (self::LAT + 316 * self::METER));
        Setting::set('gps_lng', (string) self::LNG);
        $session = $this->start(['location_source' => 'campus_anchor', 'radius_meters' => 25])->assertOk()->assertJsonPath('center.campus', true)->json('session_id');

        $students = array_map(fn ($n) => $this->student($n), [1, 2, 3]);
        foreach ($students as $n => $student) {
            $this->assertNull($this->refresh($session)->json('center.alert'));
            $refused = $this->scan($student, $session, $n * 3, 8)->assertStatus(422)->assertJsonPath('error_type', 'outside_classroom');
            $this->assertStringContainsString('ask your teacher to check its place on the map', $refused->json('message'));
            $this->scan($student, $session, $n * 3, 8)->assertStatus(422);
        }
        $this->refresh($session)->assertJsonPath('center.alert.students', 3)->assertJsonPath('center.alert.distance', 313);

        // The teacher's phone sets the room while the class runs. The laptop shows it on its next refresh.
        $this->move($session, $this->place('device', 0, 5))->assertOk()->assertJsonPath('center.saved.accuracy', 5);
        $this->refresh($session)->assertJsonPath('center.alert', null)->assertJsonPath('center.campus', false)->assertJsonPath('center.saved.accuracy', 5);
        $this->scan($students[1], $session, 45, 8)->assertStatus(422)->assertJsonPath('error_type', 'outside_classroom');
        $this->assertNotContains($this->scan($students[0], $session, 6, 8)->json('error_type'), ['outside_classroom', 'location_uncertain']);
    }

    public function test_a_laptop_that_is_wrong_about_its_place_still_uses_the_saved_room(): void
    {
        $this->start($this->place('device', 0, 5))->assertOk();
        $this->start($this->place('saved', 316, 20))->assertOk()->assertJsonPath('location_source', 'saved');
    }

    public function test_the_page_never_picks_the_campus_point_by_itself(): void
    {
        $page = $this->actingAs($this->teacher)->get(route('teacher.qr', $this->subject->code))->assertOk()->getContent();
        $this->assertStringNotContainsString("source: 'campus_anchor'", $page);
        $this->assertStringNotContainsString("send('campus_anchor')", $page);
        $this->assertStringContainsString('TEACHER_DEVICE_HAS_GPS && ', $page);
        // The shared question box answers with "confirmed".
        $this->assertStringContainsString('answer?.confirmed', $page);
    }
}
