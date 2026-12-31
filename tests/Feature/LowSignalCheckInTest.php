<?php

namespace Tests\Feature;

use App\Models\Attendance;
use App\Models\AttendanceSession;
use App\Models\Schedule;
use App\Models\Setting;
use App\Models\Subject;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Server decisions for weak, edge, outside and stale location readings around a classroom. */
class LowSignalCheckInTest extends TestCase
{
    use RefreshDatabase;

    private const LAT = 12.371860;
    private const LNG = 123.620110;
    private const METERS_PER_DEGREE = 111194.9;

    /** @return array<string, array{0: float, 1: mixed, 2: int, 3: string, 4?: int}> */
    public static function readings(): array
    {
        return [
            // metres from teacher, reported accuracy, age in seconds, expected outcome
            'inside, precise' => [10, 5, 0, 'accepted'],
            'inside, normal indoor' => [10, 20, 0, 'accepted'],
            'inside, weak' => [10, 45, 0, 'accepted'],
            'inside, at the accuracy limit' => [10, 50, 0, 'accepted'],
            'inside, Wi-Fi only' => [10, 100, 0, 'unreliable_gps'],
            'inside, cell tower only' => [10, 500, 0, 'unreliable_gps'],
            'inside, approximate location' => [10, 2000, 0, 'unreliable_gps'],
            'just fits' => [29, 20, 0, 'accepted'],
            'edge, precise' => [48, 5, 0, 'accepted'],
            'just outside, precise' => [53, 5, 0, 'location_uncertain'],
            'just outside, normal indoor' => [55, 20, 0, 'location_uncertain'],
            'outside, claims to be weak' => [80, 45, 0, 'location_uncertain'],
            'outside, precise' => [80, 5, 0, 'outside_classroom'],
            'outside, Wi-Fi only' => [150, 100, 0, 'unreliable_gps'],
            'accuracy missing' => [10, null, 0, 'unreliable_gps'],
            'accuracy zero' => [10, 0, 0, 'unreliable_gps'],
            'accuracy negative' => [10, -5, 0, 'unreliable_gps'],
            'inside, 19 seconds old' => [10, 10, 19, 'accepted'],
            'inside, 25 seconds old' => [10, 10, 25, 'stale_location'],
            'phone clock 15 seconds ahead' => [10, 10, -15, 'stale_location'],
            '25 m: beside the teacher' => [5, 15, 0, 'accepted', 25],
            '25 m: back of the room, precise' => [15, 8, 0, 'accepted', 25],
            // From a real phone in the room on 31 December 2026: 13 m from the pin, exact to 20 m.
            '25 m: in the room, normal indoor' => [13, 20, 0, 'accepted', 25],
            '25 m: in the room, but the phone knows less than the area' => [13, 30, 0, 'location_uncertain', 25],
            '25 m: next door, normal indoor' => [30, 20, 0, 'location_uncertain', 25],
            '25 m: across the yard, normal indoor' => [50, 20, 0, 'outside_classroom', 25],
            '25 m: outside, precise' => [40, 5, 0, 'outside_classroom', 25],
        ];
    }

    private function createUser(array $attributes): User
    {
        return User::forceCreate($attributes + [
            'password' => 'unused-in-this-test', 'is_active' => true, 'must_change_password' => false,
            'student_registration_pending' => false,
        ]);
    }

    #[DataProvider('readings')]
    public function test_server_decision(float $metres, mixed $accuracy, int $ageSeconds, string $expected, int $radius = 50): void
    {
        $now = Carbon::today('Asia/Manila')->setTime(9, 10);
        Carbon::setTestNow($now);
        foreach (['require_biometric', 'enforce_device_binding', 'anti_proxy_device_check'] as $key) {
            Setting::set($key, '0');
        }
        Setting::flushCache();

        $teacher = $this->createUser(['name' => 'Teacher', 'email' => 'teacher.low@example.test', 'role' => 'teacher', 'employee_id' => 'T-LOW-1']);
        $student = $this->createUser([
            'name' => 'Student', 'email' => 'student.low@example.test', 'role' => 'student', 'student_number' => '2026001',
            'course' => 'BSCS', 'year_level' => '2', 'semester' => '1', 'section' => 'A',
        ]);
        $subject = Subject::create([
            'code' => 'LOW101', 'name' => 'Low Signal', 'instructor_id' => $teacher->id,
            'course' => 'BSCS', 'year_level' => '2', 'semester' => '1', 'section' => 'A',
        ]);
        Schedule::create(['subject_id' => $subject->id, 'day' => $now->format('l'), 'start_time' => '09:05:00', 'end_time' => '10:05:00', 'room' => 'Room 201']);
        $student->enrolledSubjects()->attach($subject->id);
        AttendanceSession::create([
            'subject_code' => $subject->code, 'created_by' => $teacher->id, 'token' => bin2hex(random_bytes(16)),
            'session_code' => '515253', 'classroom_lat' => self::LAT, 'classroom_lng' => self::LNG, 'radius_meters' => $radius,
            'grace_period_minutes' => 5, 'expires_at' => $now->copy()->addSeconds(15), 'session_ends_at' => $now->copy()->addMinutes(45), 'active' => true,
        ]);

        $response = $this->actingAs($student)->postJson(route('qr.scan.direct'), [
            'code' => '515253', 'method' => 'code', 'accuracy' => $accuracy,
            'latitude' => self::LAT + $metres / self::METERS_PER_DEGREE, 'longitude' => self::LNG,
            'location_timestamp_ms' => $now->copy()->subSeconds($ageSeconds)->getTimestampMs(),
        ]);

        if ($expected === 'accepted') {
            $response->assertOk()->assertJsonPath('success', true);
            $this->assertSame(1, Attendance::where('user_id', $student->id)->where('status', 'Present')->count());

            return;
        }
        $response->assertStatus(422)->assertJsonPath('error_type', $expected);
        $this->assertSame(0, Attendance::where('user_id', $student->id)->count());
        if ($expected === 'stale_location') {
            // Retrying cannot help a student whose phone clock is wrong, so the message must say what can.
            $this->assertStringContainsString('automatic date and time', $response->json('message'));
        }
    }
}
