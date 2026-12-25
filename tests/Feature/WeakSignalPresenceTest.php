<?php

namespace Tests\Feature;

use App\Models\Attendance;
use App\Models\AttendanceSession;
use App\Models\Schedule;
use App\Models\Subject;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Weak signal or a silent phone asks the teacher to check a student; only blocked location and confirmed exits mark Escaped. */
class WeakSignalPresenceTest extends TestCase
{
    use RefreshDatabase;

    private const LAT = 12.371860;
    private const LNG = 123.620110;
    private const METERS_PER_DEGREE = 111194.9;

    private Carbon $start;
    private User $teacher;
    private User $student;
    private AttendanceSession $session;
    private Attendance $attendance;

    protected function setUp(): void
    {
        parent::setUp();
        $this->start = Carbon::today('Asia/Manila')->setTime(9, 10);
        Carbon::setTestNow($this->start);
        $this->teacher = $this->createUser(['name' => 'Teacher', 'email' => 'teacher.weak@example.test', 'role' => 'teacher', 'employee_id' => 'T-WEAK-1']);
        $this->student = $this->createUser([
            'name' => 'Student', 'email' => 'student.weak@example.test', 'role' => 'student', 'student_number' => '2026002',
            'course' => 'BSCS', 'year_level' => '2', 'semester' => '1', 'section' => 'A',
        ]);
        $subject = Subject::create([
            'code' => 'WEAK101', 'name' => 'Weak Signal', 'instructor_id' => $this->teacher->id,
            'course' => 'BSCS', 'year_level' => '2', 'semester' => '1', 'section' => 'A',
        ]);
        Schedule::create(['subject_id' => $subject->id, 'day' => $this->start->format('l'), 'start_time' => '09:05:00', 'end_time' => '10:05:00', 'room' => 'Room 201']);
        $this->student->enrolledSubjects()->attach($subject->id);
        $this->session = AttendanceSession::create([
            'subject_code' => $subject->code, 'created_by' => $this->teacher->id, 'token' => bin2hex(random_bytes(16)),
            'session_code' => '616263', 'classroom_lat' => self::LAT, 'classroom_lng' => self::LNG, 'radius_meters' => 50,
            'grace_period_minutes' => 5, 'expires_at' => $this->start->copy()->addMinutes(45),
            'session_ends_at' => $this->start->copy()->addMinutes(45), 'active' => true,
        ]);
        $this->attendance = Attendance::create([
            'user_id' => $this->student->id, 'subject_id' => $subject->id, 'subject_code' => $subject->code,
            'session_id' => $this->session->id, 'date' => $this->start->toDateString(), 'status' => 'Present', 'method' => 'qr',
            'time_in' => '09:10:00', 'checked_in_at' => $this->start, 'last_location_check_at' => $this->start,
            'last_latitude' => self::LAT, 'last_longitude' => self::LNG, 'last_accuracy' => 10, 'monitoring_status' => 'active',
        ]);
        $this->bindStudentDeviceFixture($this->student, 'weak-signal-phone');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** @param array<string, mixed> $attributes */
    private function createUser(array $attributes): User
    {
        return User::forceCreate($attributes + [
            'password' => 'unused-in-this-test', 'is_active' => true, 'must_change_password' => false,
            'student_registration_pending' => false,
        ]);
    }

    private function at(int $seconds): void
    {
        Carbon::setTestNow($this->start->copy()->addSeconds($seconds));
    }

    /** @param array<string, mixed> $payload */
    private function ping(array $payload): TestResponse
    {
        $this->flushSession();

        return $this->actingAs($this->student)->withHeader('X-Device-Key', 'weak-signal-phone')
            ->postJson(route('student.presence.verify'), $payload + ['session_id' => $this->session->id])->assertOk();
    }

    /** @return array<string, mixed> */
    private function reading(float $metres, float $accuracy): array
    {
        return [
            'latitude' => self::LAT + $metres / self::METERS_PER_DEGREE, 'longitude' => self::LNG,
            'accuracy' => $accuracy, 'location_timestamp_ms' => now()->getTimestampMs(),
        ];
    }

    private function roster(): TestResponse
    {
        $this->flushSession();

        return $this->actingAs($this->teacher)
            ->getJson(route('teacher.qr.clockins', ['session_id' => $this->session->id]))->assertOk();
    }

    /** @param array<string, mixed>|null $payload null means a normal reading built from metres and accuracy */
    private function weakFrom(int $from, int $to, ?array $payload = null, float $metres = 10, float $accuracy = 80): void
    {
        for ($second = $from; $second <= $to; $second += 45) {
            $this->at($second);
            $this->ping($payload ?? $this->reading($metres, $accuracy));
            $this->roster();
        }
    }

    /** @return array<string, array{0: array<string, mixed>|null, 1: float, 2: float}> */
    public static function weakSignals(): array
    {
        return [
            'inside, too imprecise' => [null, 10, 80],
            'inside, error crosses the boundary' => [null, 25, 30],
            'phone never settles on a position' => [['error_code' => 'weak_signal'], 0, 0],
        ];
    }

    /** @param array<string, mixed>|null $payload */
    #[DataProvider('weakSignals')]
    public function test_weak_signal_asks_the_teacher_to_check_and_never_marks_escaped(?array $payload, float $metres, float $accuracy): void
    {
        $this->weakFrom(45, 270, $payload, $metres, $accuracy);
        $this->roster()->assertJsonPath('clockins.0.needs_check', false)->assertJsonPath('stats.needs_check', 0);

        $this->weakFrom(315, 1800, $payload, $metres, $accuracy);
        $this->roster()
            ->assertJsonPath('clockins.0.status', 'Present')
            ->assertJsonPath('clockins.0.needs_check', true)
            ->assertJsonPath('clockins.0.last_verified', '09:10 AM')
            ->assertJsonPath('stats.needs_check', 1)
            ->assertJsonPath('stats.present', 1)
            ->assertJsonPath('stats.escaped', 0);
        $this->assertSame($this->start->timestamp, $this->attendance->fresh()->last_location_check_at->timestamp);

        $this->flushSession();
        $this->actingAs($this->student)->getJson(route('student.presence.active'))
            ->assertOk()->assertJsonPath('status', 'Present')->assertJsonPath('monitoring_status', 'unreliable_gps');
    }

    public function test_a_clear_reading_inside_or_a_teacher_confirmation_removes_the_flag(): void
    {
        $this->weakFrom(45, 405);
        $this->ping($this->reading(5, 10))->assertJsonPath('monitoring_status', 'active');
        $this->roster()->assertJsonPath('clockins.0.needs_check', false);

        $this->weakFrom(450, 900);
        $this->roster()->assertJsonPath('clockins.0.needs_check', true);
        $this->attendance->fresh()->update(['method' => 'manual', 'monitoring_status' => 'manual_verified']);
        $this->roster()->assertJsonPath('clockins.0.needs_check', false);
    }

    public function test_a_silent_phone_asks_the_teacher_to_check_and_never_marks_escaped(): void
    {
        $this->at(290);
        $this->roster()->assertJsonPath('clockins.0.status', 'Present')->assertJsonPath('clockins.0.needs_check', false);
        foreach ([301, 1200] as $second) {
            $this->at($second);
            $this->roster()
                ->assertJsonPath('clockins.0.status', 'Present')->assertJsonPath('clockins.0.needs_check', true)
                ->assertJsonPath('stats.needs_check', 1)->assertJsonPath('stats.outside_area', 0)->assertJsonPath('stats.escaped', 0);
        }

        // Unlocking the phone: the page asks for its state, then sends a clear reading.
        $this->flushSession();
        $this->actingAs($this->student)->getJson(route('student.presence.active'))
            ->assertOk()->assertJsonPath('status', 'Present')->assertJsonPath('monitoring_status', 'active');
        $this->ping($this->reading(5, 10))->assertJsonPath('status', 'Present')->assertJsonPath('monitoring_status', 'active');
        $this->roster()->assertJsonPath('clockins.0.needs_check', false);
    }

    public function test_silence_after_weak_signal_stays_flagged(): void
    {
        $this->weakFrom(45, 900);
        $this->at(2000);
        $this->roster()->assertJsonPath('clockins.0.status', 'Present')->assertJsonPath('clockins.0.needs_check', true);
    }

    public function test_closing_the_page_cannot_hide_a_confirmed_exit(): void
    {
        $this->at(600);
        $this->ping($this->reading(120, 10))->assertJsonPath('monitoring_status', 'warning');
        $this->at(890);
        $this->roster()->assertJsonPath('clockins.0.status', 'Outside Area')->assertJsonPath('clockins.0.needs_check', false);
        $this->at(901);
        $this->roster()->assertJsonPath('clockins.0.status', 'Escaped');
    }

    public function test_weak_signal_cannot_hide_a_confirmed_exit(): void
    {
        $this->weakFrom(45, 405);
        $this->at(450);
        $this->ping($this->reading(120, 10))->assertJsonPath('monitoring_status', 'warning');
        $this->weakFrom(495, 720);
        $this->assertSame('warning', $this->attendance->fresh()->monitoring_status);
        $this->at(755);
        $this->ping($this->reading(120, 80))->assertJsonPath('status', 'Escaped');
    }

    public function test_blocked_location_after_a_silent_phone_gets_one_full_grace_period_then_escapes(): void
    {
        $this->at(945);
        $this->ping(['error_code' => 'permission_denied'])->assertJsonPath('monitoring_status', 'warning');
        $this->at(945 + 290);
        $this->ping(['error_code' => 'permission_denied'])->assertJsonPath('status', 'Present');
        $this->at(945 + 301);
        $this->ping(['error_code' => 'permission_denied'])->assertJsonPath('status', 'Escaped');
    }
}
