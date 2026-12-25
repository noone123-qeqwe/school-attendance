<?php

namespace Tests\Feature;

use App\Http\Middleware\AdminTwoFactor;
use App\Models\Attendance;
use App\Models\AttendanceSession;
use App\Models\Schedule;
use App\Models\Setting;
use App\Models\Subject;
use App\Models\User;
use App\Services\FeatureFlagService;
use App\Services\LocationIntegrityService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class GpsGeofencingHardeningTest extends TestCase
{
    use RefreshDatabase;

    private const CLASSROOM_LAT = 12.371860;
    private const CLASSROOM_LNG = 123.620110;

    private function createUser(string $role, array $overrides = []): User
    {
        static $seq = 1;
        $n = $seq++;

        return User::forceCreate(array_merge([
            'name' => ucfirst($role) . " GPS {$n}",
            'student_number' => $role === 'student' ? sprintf('2026-8%04d', $n) : null,
            'employee_id' => in_array($role, ['teacher', 'admin'], true) ? strtoupper($role[0]) . "-GPS-{$n}" : null,
            'course' => $role === 'student' ? 'BSCS' : 'FACULTY',
            'year_level' => '2',
            'semester' => '1',
            'section' => $role === 'student' ? 'A' : null,
            'email' => "{$role}.gps{$n}@example.test",
            'password' => Hash::make('Password123!'),
            'role' => $role,
            'admin_sub_role' => $role === 'admin' ? 'super_admin' : null,
            'is_active' => true,
            'must_change_password' => false,
            'student_registration_pending' => false,
        ], $overrides));
    }

    private function createSubjectWithSchedule(User $teacher, string $code, Carbon $now): Subject
    {
        $subject = Subject::create([
            'code' => $code,
            'name' => "Subject {$code}",
            'instructor_id' => $teacher->id,
            'course' => 'BSCS',
            'year_level' => '2',
            'semester' => '1',
            'section' => 'A',
        ]);

        Schedule::create([
            'subject_id' => $subject->id,
            'day' => $now->format('l'),
            'start_time' => $now->copy()->subMinutes(5)->format('H:i:s'),
            'end_time' => $now->copy()->addMinutes(55)->format('H:i:s'),
            'room' => 'Room 201',
        ]);

        return $subject;
    }

    public function test_location_integrity_service_helpers_and_fast_jump_detection(): void
    {
        $service = app(LocationIntegrityService::class);

        // Null Island detection
        $this->assertTrue(LocationIntegrityService::isNullIsland(0.0, 0.0));
        $this->assertTrue(LocationIntegrityService::isNullIsland(0.00005, -0.00005));
        $this->assertTrue(LocationIntegrityService::isNullIsland(NAN, 123.6));
        $this->assertTrue(LocationIntegrityService::isNullIsland(INF, 123.6));
        $this->assertFalse(LocationIntegrityService::isNullIsland(self::CLASSROOM_LAT, self::CLASSROOM_LNG));

        // PostgreSQL DECIMAL(8,2) overflow clamping
        $this->assertSame(999999.99, LocationIntegrityService::clampMetricMeters(10750000.12));
        $this->assertSame(0.0, LocationIntegrityService::clampMetricMeters(-14.5));
        $this->assertSame(42.35, LocationIntegrityService::clampMetricMeters(42.349));
        $this->assertNull(LocationIntegrityService::clampMetricMeters(null));
        $this->assertNull(LocationIntegrityService::clampMetricMeters(NAN));
        $this->assertNull(LocationIntegrityService::clampMetricMeters(INF));

        // Valid session radius bounds (0 or 10..1000)
        $this->assertTrue(LocationIntegrityService::isValidSessionRadius(0));
        $this->assertTrue(LocationIntegrityService::isValidSessionRadius(10));
        $this->assertTrue(LocationIntegrityService::isValidSessionRadius(50));
        $this->assertTrue(LocationIntegrityService::isValidSessionRadius(1000));
        $this->assertFalse(LocationIntegrityService::isValidSessionRadius(-5));
        $this->assertFalse(LocationIntegrityService::isValidSessionRadius(1));
        $this->assertFalse(LocationIntegrityService::isValidSessionRadius(9));
        $this->assertFalse(LocationIntegrityService::isValidSessionRadius(1001));

        // Boundary uncertainty partitioning
        $this->assertFalse($service->isUncertainBoundary(10.0, 0, 5.0));
        $this->assertFalse($service->isUncertainBoundary(20.0, 50, 10.0)); // 20 + 10 <= 50 (provably inside)
        $this->assertTrue($service->isUncertainBoundary(45.0, 50, 12.0));  // straddles 50m
        $this->assertTrue($service->isUncertainBoundary(55.0, 50, 12.0));  // straddles 50m
        $this->assertFalse($service->isUncertainBoundary(70.0, 50, 10.0)); // 70 - 10 > 50 (provably outside)

        // Haversine accuracy (1 degree lat ≈ 111,195m)
        $dist = $service->distanceMeters(12.0, 123.0, 13.0, 123.0);
        $this->assertGreaterThan(111190.0, $dist);
        $this->assertLessThan(111200.0, $dist);

        // impossibleRecentJump catches <5s teleportation AND NULL session_id AND prior Escaped rows
        $student = $this->createUser('student');
        $teacher = $this->createUser('teacher');
        $now = Carbon::today('Asia/Manila')->setTime(9, 10, 0);
        Carbon::setTestNow($now);

        try {
            $subject = $this->createSubjectWithSchedule($teacher, 'JMP101', $now);

            // Prior attendance with NULL session_id and status Escaped 2 seconds ago, 5.5 km north
            Attendance::create([
                'user_id' => $student->id,
                'subject_id' => $subject->id,
                'subject_code' => $subject->code,
                'session_id' => null,
                'date' => $now->toDateString(),
                'status' => 'Escaped',
                'last_latitude' => self::CLASSROOM_LAT + 0.05,
                'last_longitude' => self::CLASSROOM_LNG,
                'last_accuracy' => 10.0,
                'last_location_check_at' => $now->copy()->subSeconds(2),
            ]);

            $jump = $service->impossibleRecentJump(
                $student->id,
                999,
                self::CLASSROOM_LAT,
                self::CLASSROOM_LNG,
                10.0
            );
            $this->assertNotNull($jump);
            $this->assertGreaterThan(5000, $jump['distance_meters']);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_teacher_session_start_and_update_enforce_radius_bounds_default_setting_null_island_and_auditor_block(): void
    {
        Cache::flush();
        $now = Carbon::today('Asia/Manila')->setTime(10, 0, 0);
        Carbon::setTestNow($now);

        try {
            $teacher = $this->createUser('teacher');
            $auditor = $this->createUser('admin', ['admin_sub_role' => 'auditor']);
            $subject = $this->createSubjectWithSchedule($teacher, 'GEO201', $now);

            Setting::set('gps_radius', '120');
            Setting::flushCache();

            // 1. Read-only auditor cannot start a QR session
            $this->actingAs($auditor)->postJson(route('teacher.qr.start'), [
                'subject_code' => $subject->code,
                'classroom_lat' => self::CLASSROOM_LAT,
                'classroom_lng' => self::CLASSROOM_LNG,
                'teacher_accuracy' => 10,
                'teacher_location_timestamp_ms' => now()->getTimestampMs(),
                'radius_meters' => 50,
            ])->assertStatus(403);
            $this->flushSession();

            // 2. Physically impossible radius (1..9m) rejected on start
            $this->actingAs($teacher)->postJson(route('teacher.qr.start'), [
                'subject_code' => $subject->code,
                'classroom_lat' => self::CLASSROOM_LAT,
                'classroom_lng' => self::CLASSROOM_LNG,
                'teacher_accuracy' => 10,
                'teacher_location_timestamp_ms' => now()->getTimestampMs(),
                'radius_meters' => 5,
            ])->assertStatus(422);

            // 3. Near-Null Island rejected on start
            $this->actingAs($teacher)->postJson(route('teacher.qr.start'), [
                'subject_code' => $subject->code,
                'classroom_lat' => 0.00005,
                'classroom_lng' => -0.00005,
                'teacher_accuracy' => 10,
                'teacher_location_timestamp_ms' => now()->getTimestampMs(),
                'radius_meters' => 50,
            ])->assertStatus(422);

            // 4. Omitting radius_meters inherits configured Setting::get('gps_radius') = 120m (not hardcoded 50)
            $startRes = $this->actingAs($teacher)->postJson(route('teacher.qr.start'), [
                'subject_code' => $subject->code,
                'classroom_lat' => self::CLASSROOM_LAT,
                'classroom_lng' => self::CLASSROOM_LNG,
                'teacher_accuracy' => 10,
                'teacher_location_timestamp_ms' => now()->getTimestampMs(),
            ])->assertOk()
                ->assertHeader('Cache-Control', 'max-age=0, no-store, private')
                ->assertJsonPath('radius_meters', 120);

            $sessionId = (int) $startRes->json('session_id');

            // 5. Physically impossible radius (1..9m) rejected on updateSessionLocation
            $this->actingAs($teacher)->postJson(route('teacher.qr.update-location'), [
                'session_id' => $sessionId,
                'radius_meters' => 4,
            ])->assertStatus(422);

            // 6. Disabling GPS verification globally blocks enabling radius_meters > 0 via updateSessionLocation
            $superAdmin = $this->createUser('admin', ['admin_sub_role' => 'super_admin']);
            app(FeatureFlagService::class)->set('feature.gps_verification', false, $superAdmin);
            $this->actingAs($teacher)->postJson(route('teacher.qr.update-location'), [
                'session_id' => $sessionId,
                'radius_meters' => 75,
            ])->assertStatus(422);
            app(FeatureFlagService::class)->set('feature.gps_verification', true, $superAdmin);

            // 7. Updating radius to 0 on a session with null coordinates preserves null (never returns 0.0)
            AttendanceSession::whereKey($sessionId)->update([
                'classroom_lat' => null,
                'classroom_lng' => null,
            ]);
            $this->actingAs($teacher)->postJson(route('teacher.qr.update-location'), [
                'session_id' => $sessionId,
                'radius_meters' => 0,
            ])->assertOk()
                ->assertJsonPath('classroom_lat', null)
                ->assertJsonPath('classroom_lng', null)
                ->assertJsonPath('radius_meters', 0);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_active_presence_session_guards_disabled_geofence_active_lookup_and_zero_distance(): void
    {
        Cache::flush();
        $now = Carbon::today('Asia/Manila')->setTime(11, 0, 0);
        Carbon::setTestNow($now);

        try {
            $teacher = $this->createUser('teacher');
            $student = $this->createUser('student');
            $subjA = $this->createSubjectWithSchedule($teacher, 'PRSA101', $now);
            $subjB = $this->createSubjectWithSchedule($teacher, 'PRSB102', $now);
            $student->enrolledSubjects()->attach([$subjA->id, $subjB->id]);

            // 1. Active session with geofence disabled (radius_meters = 0) MUST NOT mark student Escaped after 20 minutes
            $disabledSession = AttendanceSession::create([
                'subject_code' => $subjA->code,
                'created_by' => $teacher->id,
                'token' => bin2hex(random_bytes(16)),
                'session_code' => '111222',
                'classroom_lat' => null,
                'classroom_lng' => null,
                'radius_meters' => 0,
                'grace_period_minutes' => 5,
                'expires_at' => $now->copy()->addMinutes(5),
                'session_ends_at' => $now->copy()->addMinutes(45),
                'active' => true,
            ]);

            $disabledAtt = Attendance::create([
                'user_id' => $student->id,
                'subject_id' => $subjA->id,
                'subject_code' => $subjA->code,
                'session_id' => $disabledSession->id,
                'date' => $now->toDateString(),
                'status' => 'Present',
                'method' => 'qr',
                'monitoring_status' => 'active',
                'last_location_check_at' => $now->copy()->subMinutes(20),
            ]);

            $this->actingAs($student)->getJson(route('student.presence.active'))
                ->assertOk()
                ->assertHeader('Cache-Control', 'max-age=0, no-store, private')
                ->assertJsonPath('has_active_session', true)
                ->assertJsonPath('status', 'Present')
                ->assertJsonPath('monitoring_status', 'disabled')
                ->assertJsonPath('radius', 0);

            $this->assertSame('Present', $disabledAtt->fresh()->status);

            // 2. Active earlier session with 0.0m distance is STILL returned even if a newer row belongs to an ended session
            $disabledSession->update(['active' => false]);
            $activeSession = AttendanceSession::create([
                'subject_code' => $subjA->code,
                'created_by' => $teacher->id,
                'token' => bin2hex(random_bytes(16)),
                'session_code' => '333444',
                'classroom_lat' => self::CLASSROOM_LAT,
                'classroom_lng' => self::CLASSROOM_LNG,
                'radius_meters' => 50,
                'grace_period_minutes' => 5,
                'expires_at' => $now->copy()->addMinutes(5),
                'session_ends_at' => $now->copy()->addMinutes(45),
                'active' => true,
            ]);

            $disabledAtt->refresh()->update([
                'session_id' => $activeSession->id,
                'monitoring_status' => 'active',
                'last_distance_meters' => 0.0,
                'last_location_check_at' => $now,
            ]);

            $endedSession = AttendanceSession::create([
                'subject_code' => $subjB->code,
                'created_by' => $teacher->id,
                'token' => bin2hex(random_bytes(16)),
                'session_code' => '555666',
                'classroom_lat' => self::CLASSROOM_LAT,
                'classroom_lng' => self::CLASSROOM_LNG,
                'radius_meters' => 50,
                'grace_period_minutes' => 5,
                'expires_at' => $now->copy()->subMinutes(10),
                'session_ends_at' => $now->copy()->subMinutes(5),
                'active' => false,
            ]);

            Attendance::create([
                'user_id' => $student->id,
                'subject_id' => $subjB->id,
                'subject_code' => $subjB->code,
                'session_id' => $endedSession->id,
                'date' => $now->toDateString(),
                'status' => 'Present',
                'method' => 'qr',
                'monitoring_status' => 'completed',
                'last_location_check_at' => $now->copy()->subMinutes(5),
            ]);

            $this->actingAs($student)->getJson(route('student.presence.active'))
                ->assertOk()
                ->assertJsonPath('has_active_session', true)
                ->assertJsonPath('session_id', $activeSession->id)
                ->assertJsonPath('last_distance', 0);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_verify_presence_blocks_fast_teleportation_null_island_and_clamps_overflow_metrics(): void
    {
        Cache::flush();
        $now = Carbon::today('Asia/Manila')->setTime(13, 0, 0);
        Carbon::setTestNow($now);

        try {
            $teacher = $this->createUser('teacher');
            $student = $this->createUser('student');
            $subject = $this->createSubjectWithSchedule($teacher, 'VPR301', $now);
            $student->enrolledSubjects()->attach($subject->id);

            $session = AttendanceSession::create([
                'subject_code' => $subject->code,
                'created_by' => $teacher->id,
                'token' => bin2hex(random_bytes(16)),
                'session_code' => '777888',
                'classroom_lat' => self::CLASSROOM_LAT,
                'classroom_lng' => self::CLASSROOM_LNG,
                'radius_meters' => 50,
                'grace_period_minutes' => 5,
                'expires_at' => $now->copy()->addMinutes(5),
                'session_ends_at' => $now->copy()->addMinutes(45),
                'active' => true,
            ]);

            $attendance = Attendance::create([
                'user_id' => $student->id,
                'subject_id' => $subject->id,
                'subject_code' => $subject->code,
                'session_id' => $session->id,
                'date' => $now->toDateString(),
                'status' => 'Present',
                'method' => 'qr',
                'monitoring_status' => 'warning',
                'outside_since' => $now->copy()->subMinute(),
                'consecutive_outside_count' => 1,
                'last_latitude' => self::CLASSROOM_LAT + 0.05, // ~5.5 km away
                'last_longitude' => self::CLASSROOM_LNG,
                'last_accuracy' => 10.0,
                'last_location_check_at' => $now->copy()->subSeconds(2),
            ]);

            // 1. Teleporting back into classroom only 2 seconds later MUST NOT bypass velocity check
            $this->bindStudentDeviceFixture($student, 'attendance-fixture-'.$student->id);
            $this->actingAs($student)->postJson(route('student.presence.verify'), [
                'session_id' => $session->id,
                'latitude' => self::CLASSROOM_LAT,
                'longitude' => self::CLASSROOM_LNG,
                'accuracy' => 8,
                'location_timestamp_ms' => now()->getTimestampMs(),
            ])->assertOk()
                ->assertHeader('Cache-Control', 'max-age=0, no-store, private')
                ->assertJsonPath('monitoring_status', 'warning')
                ->assertJsonPath('distance', 0);

            $attendance->refresh();
            $this->assertSame('warning', $attendance->monitoring_status);
            $this->assertNotNull($attendance->outside_since);

            // 2. Null Island (0, 0) ping MUST NOT clear warning or refresh last_location_check_at
            $previousCheckAt = $attendance->last_location_check_at->copy();
            Carbon::setTestNow($now->copy()->addSeconds(30));
            $this->actingAs($student)->postJson(route('student.presence.verify'), [
                'session_id' => $session->id,
                'latitude' => 0.0,
                'longitude' => 0.0,
                'accuracy' => 10,
                'location_timestamp_ms' => now()->getTimestampMs(),
            ])->assertOk()
                ->assertJsonPath('monitoring_status', 'warning');

            $this->assertTrue($attendance->fresh()->last_location_check_at->equalTo($previousCheckAt));

            // 3. Overseas distance (> 1,000,000m, London) clamps cleanly to DECIMAL(8,2) max (999999.99)
            $this->actingAs($student)->postJson(route('student.presence.verify'), [
                'session_id' => $session->id,
                'latitude' => 51.5074,
                'longitude' => -0.1278,
                'accuracy' => 12,
                'location_timestamp_ms' => now()->getTimestampMs(),
            ])->assertOk()
                ->assertJsonPath('monitoring_status', 'warning');

            $this->assertEquals(999999.99, (float) $attendance->fresh()->last_distance_meters);

            // 4. Disabled-geofence session accepts verifyPresence without coordinates and sets monitoring_status = disabled
            $session->update(['radius_meters' => 0]);
            $this->actingAs($student)->postJson(route('student.presence.verify'), [
                'session_id' => $session->id,
            ])->assertOk()
                ->assertJsonPath('monitoring_status', 'disabled')
                ->assertJsonPath('distance', null)
                ->assertJsonPath('radius', 0);

            $this->assertSame('disabled', $attendance->fresh()->monitoring_status);
            $this->assertNull($attendance->fresh()->last_distance_meters);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_pass2_coarse_ping_cannot_poison_last_accuracy_to_bypass_velocity_or_jump(): void
    {
        Cache::flush();
        $now = Carbon::today('Asia/Manila')->setTime(15, 0, 0);
        Carbon::setTestNow($now);

        try {
            $teacher = $this->createUser('teacher');
            $student = $this->createUser('student');
            $subject = $this->createSubjectWithSchedule($teacher, 'POIS501', $now);
            $student->enrolledSubjects()->attach($subject->id);

            $session = AttendanceSession::create([
                'subject_code' => $subject->code,
                'created_by' => $teacher->id,
                'token' => bin2hex(random_bytes(16)),
                'session_code' => '456789',
                'classroom_lat' => self::CLASSROOM_LAT,
                'classroom_lng' => self::CLASSROOM_LNG,
                'radius_meters' => 50,
                'grace_period_minutes' => 5,
                'expires_at' => $now->copy()->addMinutes(5),
                'session_ends_at' => $now->copy()->addMinutes(45),
                'active' => true,
            ]);

            $attendance = Attendance::create([
                'user_id' => $student->id,
                'subject_id' => $subject->id,
                'subject_code' => $subject->code,
                'session_id' => $session->id,
                'date' => $now->toDateString(),
                'status' => 'Present',
                'method' => 'qr',
                'monitoring_status' => 'warning',
                'outside_since' => $now->copy()->subMinute(),
                'consecutive_outside_count' => 1,
                'last_latitude' => self::CLASSROOM_LAT + 0.05, // ~5.5 km away
                'last_longitude' => self::CLASSROOM_LNG,
                'last_accuracy' => 10.0,
                'last_location_check_at' => $now->copy()->subSeconds(5),
            ]);

            // Attacker sends coarse 10,000m ping attempting to poison last_accuracy
            $this->bindStudentDeviceFixture($student, 'attendance-fixture-'.$student->id);
            $this->actingAs($student)->postJson(route('student.presence.verify'), [
                'session_id' => $session->id,
                'latitude' => self::CLASSROOM_LAT,
                'longitude' => self::CLASSROOM_LNG,
                'accuracy' => 10000,
                'location_timestamp_ms' => now()->getTimestampMs(),
            ])->assertOk()->assertJsonPath('monitoring_status', 'warning');

            // last_accuracy MUST remain 10.0 (unpoisoned)
            $this->assertEquals(10.0, (float) $attendance->fresh()->last_accuracy);

            // 1 second later attacker spoofs classroom coords -> STILL caught by 40 m/s velocity check!
            Carbon::setTestNow($now->copy()->addSecond());
            $this->actingAs($student)->postJson(route('student.presence.verify'), [
                'session_id' => $session->id,
                'latitude' => self::CLASSROOM_LAT,
                'longitude' => self::CLASSROOM_LNG,
                'accuracy' => 8,
                'location_timestamp_ms' => now()->getTimestampMs(),
            ])->assertOk()->assertJsonPath('monitoring_status', 'warning');

            // Cross-session impossibleRecentJump MUST still see the unpoisoned 10m row
            $jump = app(LocationIntegrityService::class)->impossibleRecentJump(
                $student->id,
                $session->id + 99,
                self::CLASSROOM_LAT,
                self::CLASSROOM_LNG,
                8.0
            );
            $this->assertNotNull($jump);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_pass2_peer_vouch_respects_global_flag_mid_session_enable_does_not_mass_escape_and_admin_fallbacks(): void
    {
        Cache::flush();
        $now = Carbon::today('Asia/Manila')->setTime(16, 0, 0);
        Carbon::setTestNow($now);

        try {
            $superAdmin = $this->createUser('admin', ['admin_sub_role' => 'super_admin']);
            $teacher = $this->createUser('teacher');
            $student = $this->createUser('student');
            $subjectA = $this->createSubjectWithSchedule($teacher, 'PASS601', $now);
            $subjectB = $this->createSubjectWithSchedule($teacher, 'PASS602', $now);
            $student->enrolledSubjects()->attach([$subjectA->id, $subjectB->id]);

            // 1. Mid-session geofence enable (0 -> 50) resets heartbeat baseline instead of instant Escaped
            $sessionA = AttendanceSession::create([
                'subject_code' => $subjectA->code,
                'created_by' => $teacher->id,
                'token' => bin2hex(random_bytes(16)),
                'session_code' => '601602',
                'classroom_lat' => self::CLASSROOM_LAT,
                'classroom_lng' => self::CLASSROOM_LNG,
                'radius_meters' => 0,
                'grace_period_minutes' => 5,
                'expires_at' => $now->copy()->addMinutes(5),
                'session_ends_at' => $now->copy()->addMinutes(45),
                'active' => true,
            ]);

            $attA = Attendance::create([
                'user_id' => $student->id,
                'subject_id' => $subjectA->id,
                'subject_code' => $subjectA->code,
                'session_id' => $sessionA->id,
                'date' => $now->toDateString(),
                'status' => 'Present',
                'method' => 'qr',
                'monitoring_status' => 'disabled',
                'last_location_check_at' => $now->copy()->subMinutes(20),
            ]);

            $this->actingAs($teacher)->postJson(route('teacher.qr.update-location'), [
                'session_id' => $sessionA->id,
                'radius_meters' => 50,
            ])->assertOk()->assertJsonPath('radius_meters', 50);

            $this->actingAs($teacher)->getJson(route('teacher.qr.clockins', ['session_id' => $sessionA->id]))
                ->assertOk()
                ->assertHeader('Cache-Control', 'max-age=0, no-store, private');

            $attA->refresh();
            $this->assertSame('Present', $attA->status);
            $this->assertSame('active', $attA->monitoring_status);

            // 2. PeerVouchPolicy returns false when global feature.gps_verification is disabled
            $attA->update(['last_distance_meters' => 5.0, 'last_accuracy' => 8.0, 'last_location_check_at' => $now]);
            $policy = app(\App\Policies\PeerVouchPolicy::class);
            $this->assertTrue($policy->create($student, $sessionA->fresh()));

            app(FeatureFlagService::class)->set('feature.gps_verification', false, $superAdmin);
            $this->assertFalse($policy->create($student, $sessionA->fresh()));
            app(FeatureFlagService::class)->set('feature.gps_verification', true, $superAdmin);

            // 3. Newer Excused row on Session B does NOT mask active geofenced Session A
            $sessionB = AttendanceSession::create([
                'subject_code' => $subjectB->code,
                'created_by' => $teacher->id,
                'token' => bin2hex(random_bytes(16)),
                'session_code' => '603604',
                'classroom_lat' => self::CLASSROOM_LAT,
                'classroom_lng' => self::CLASSROOM_LNG,
                'radius_meters' => 50,
                'grace_period_minutes' => 5,
                'expires_at' => $now->copy()->addMinutes(5),
                'session_ends_at' => $now->copy()->addMinutes(45),
                'active' => true,
            ]);
            Attendance::create([
                'user_id' => $student->id,
                'subject_id' => $subjectB->id,
                'subject_code' => $subjectB->code,
                'session_id' => $sessionB->id,
                'date' => $now->toDateString(),
                'status' => 'Absent',
                'excused' => true,
                'method' => 'qr',
                'monitoring_status' => 'inactive',
            ]);

            $this->flushSession();
            $this->actingAs($student)->getJson(route('student.presence.active'))
                ->assertOk()
                ->assertJsonPath('has_active_session', true)
                ->assertJsonPath('session_id', $sessionA->id);

            // 4. Clearing only gps_lng fails validation; blank gps_radius does not disable default geofencing
            Setting::set('gps_lat', '12.371860');
            Setting::set('gps_lng', '123.620110');
            Setting::set('gps_radius', '85');
            Setting::flushCache();

            $this->flushSession();
            $this->actingAs($superAdmin)
                ->withoutMiddleware(AdminTwoFactor::class)
                ->post(route('admin.settings.update'), [
                    'gps_lat' => '12.371860',
                    'gps_lng' => '',
                ])->assertSessionHasErrors('gps_lat');

            $this->actingAs($superAdmin)
                ->withoutMiddleware(AdminTwoFactor::class)
                ->post(route('admin.settings.update'), [
                    'gps_radius' => '',
                ])->assertSessionHasNoErrors();
            Setting::flushCache();
            $this->assertSame('85', (string) Setting::get('gps_radius'));

            // Blank gps_lat/gps_lng/gps_radius in DB never crash /admin/gps or return 0 radius
            Setting::set('gps_lat', '');
            Setting::set('gps_lng', '');
            Setting::set('gps_radius', '');
            Setting::flushCache();
            $this->assertSame(50, LocationIntegrityService::defaultCampusRadius());

            $this->actingAs($superAdmin)
                ->withoutMiddleware(AdminTwoFactor::class)
                ->get(route('admin.gps'))
                ->assertOk()
                ->assertSee('12.37186');
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_pass3_ended_session_cannot_complete_live_session_expired_grace_cannot_self_recover_and_disable_clears_warning(): void
    {
        Cache::flush();
        $now = Carbon::today('Asia/Manila')->setTime(17, 0, 0);
        Carbon::setTestNow($now);

        try {
            $teacher = $this->createUser('teacher');
            $student = $this->createUser('student');
            $subject = $this->createSubjectWithSchedule($teacher, 'PASS701', $now);
            $student->enrolledSubjects()->attach($subject->id);

            $endedSession = AttendanceSession::create([
                'subject_code' => $subject->code,
                'created_by' => $teacher->id,
                'token' => bin2hex(random_bytes(16)),
                'session_code' => '701702',
                'classroom_lat' => self::CLASSROOM_LAT,
                'classroom_lng' => self::CLASSROOM_LNG,
                'radius_meters' => 50,
                'grace_period_minutes' => 5,
                'expires_at' => $now->copy()->subHours(2),
                'session_ends_at' => $now->copy()->subHour(),
                'active' => false,
            ]);

            $liveSession = AttendanceSession::create([
                'subject_code' => $subject->code,
                'created_by' => $teacher->id,
                'token' => bin2hex(random_bytes(16)),
                'session_code' => '703704',
                'classroom_lat' => self::CLASSROOM_LAT,
                'classroom_lng' => self::CLASSROOM_LNG,
                'radius_meters' => 50,
                'grace_period_minutes' => 5,
                'expires_at' => $now->copy()->addMinutes(5),
                'session_ends_at' => $now->copy()->addMinutes(45),
                'active' => true,
            ]);

            $liveAtt = Attendance::create([
                'user_id' => $student->id,
                'subject_id' => $subject->id,
                'subject_code' => $subject->code,
                'session_id' => $liveSession->id,
                'date' => $now->toDateString(),
                'status' => 'Present',
                'method' => 'qr',
                'monitoring_status' => 'warning',
                'outside_since' => $now->copy()->subMinutes(2),
                'consecutive_outside_count' => 1,
                'last_latitude' => self::CLASSROOM_LAT + 0.002,
                'last_longitude' => self::CLASSROOM_LNG,
                'last_accuracy' => 10.0,
                'last_location_check_at' => $now->copy()->subMinute(),
            ]);

            // 1. Submitting an OLD ended session_id for the same subject MUST NOT flip live session to completed!
            $studentHeaders = ['X-Device-Key' => 'pass3-student-dev-key'];
            $this->bindStudentDeviceFixture($student, 'pass3-student-dev-key');
            $this->actingAs($student)->withHeaders($studentHeaders)->postJson(route('student.presence.verify'), [
                'session_id' => $endedSession->id,
            ])->assertOk();
            $this->assertSame('warning', $liveAtt->fresh()->monitoring_status);

            // 2. Discarded coarse ping while in warning MUST include remaining_grace_seconds & outside_since
            $this->actingAs($student)->withHeaders($studentHeaders)->postJson(route('student.presence.verify'), [
                'session_id' => $liveSession->id,
                'latitude' => self::CLASSROOM_LAT,
                'longitude' => self::CLASSROOM_LNG,
                'accuracy' => 120,
                'location_timestamp_ms' => now()->getTimestampMs(),
            ])->assertOk()
                ->assertJsonPath('monitoring_status', 'warning')
                ->assertJsonStructure(['outside_since', 'remaining_grace_seconds', 'grace_period_minutes']);

            // 3. Disabling geofencing mid-session (>0 -> 0) clears warning so teacher roster stops showing "Outside Area"
            $this->flushSession();
            $this->actingAs($teacher)->postJson(route('teacher.qr.update-location'), [
                'session_id' => $liveSession->id,
                'radius_meters' => 0,
            ])->assertOk()->assertJsonPath('radius_meters', 0);

            $this->assertSame('disabled', $liveAtt->fresh()->monitoring_status);
            $this->assertNull($liveAtt->fresh()->outside_since);

            $clockins = $this->actingAs($teacher)->getJson(route('teacher.qr.clockins', ['session_id' => $liveSession->id]))
                ->assertOk()
                ->assertJsonPath('stats.outside_area', 0)
                ->assertJsonPath('stats.present', 1);
            $this->assertSame('Present', $clockins->json('clockins.0.status'));

            // 4. After a confirmed exit outlasts the grace period, an inside ping CANNOT self-recover to active -> Escaped!
            $this->actingAs($teacher)->postJson(route('teacher.qr.update-location'), [
                'session_id' => $liveSession->id,
                'radius_meters' => 50,
            ])->assertOk();

            auth()->logout();
            $this->flushSession();
            $this->actingAs($student)->withHeaders($studentHeaders)->postJson(route('student.presence.verify'), [
                'session_id' => $liveSession->id,
                'latitude' => self::CLASSROOM_LAT + 0.002,
                'longitude' => self::CLASSROOM_LNG,
                'accuracy' => 8,
                'location_timestamp_ms' => now()->getTimestampMs(),
            ])->assertOk()->assertJsonPath('monitoring_status', 'warning');

            Carbon::setTestNow($now->copy()->addMinutes(12));
            $this->actingAs($student)->withHeaders($studentHeaders)->postJson(route('student.presence.verify'), [
                'session_id' => $liveSession->id,
                'latitude' => self::CLASSROOM_LAT,
                'longitude' => self::CLASSROOM_LNG,
                'accuracy' => 8,
                'location_timestamp_ms' => now()->getTimestampMs(),
            ])->assertOk()
                ->assertJsonPath('status', 'Escaped')
                ->assertJsonPath('monitoring_status', 'escaped');
            $this->assertSame('Escaped', $liveAtt->fresh()->status);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_qr_and_code_scan_gps_accuracy_scaling_error_order_and_biometric_scan_admission(): void
    {
        Cache::flush();
        $now = Carbon::today('Asia/Manila')->setTime(9, 10, 0);
        Carbon::setTestNow($now);

        try {
            Setting::set('require_biometric', '0');
            Setting::set('enforce_device_binding', '0');
            Setting::set('anti_proxy_device_check', '0');
            Setting::flushCache();

            $teacher = $this->createUser('teacher');
            $studentA = $this->createUser('student');
            $studentB = $this->createUser('student');
            $studentC = $this->createUser('student');
            $subject = $this->createSubjectWithSchedule($teacher, 'ACC801', $now);
            $subject->enrolledStudents()->attach([$studentA->id, $studentB->id, $studentC->id]);

            // Radius-scaled accuracy ceiling helper
            $this->assertSame(50.0, LocationIntegrityService::maxAcceptableAccuracyForRadius(20));
            $this->assertSame(50.0, LocationIntegrityService::maxAcceptableAccuracyForRadius(50));
            $this->assertSame(65.0, LocationIntegrityService::maxAcceptableAccuracyForRadius(100));
            $this->assertSame(100.0, LocationIntegrityService::maxAcceptableAccuracyForRadius(200));
            $this->assertSame(100.0, LocationIntegrityService::maxAcceptableAccuracyForRadius(1000));

            // Client fix freshness bounds (allows 18s mobile upload / 8s clock skew; rejects 30s stale or 15s future)
            $integrity = app(LocationIntegrityService::class);
            $this->assertTrue($integrity->isStaleClientFix(null));
            $this->assertFalse($integrity->isStaleClientFix($now->copy()->subSeconds(18)->getTimestampMs()));
            $this->assertFalse($integrity->isStaleClientFix($now->copy()->addSeconds(8)->getTimestampMs()));
            $this->assertTrue($integrity->isStaleClientFix($now->copy()->subSeconds(30)->getTimestampMs()));
            $this->assertTrue($integrity->isStaleClientFix($now->copy()->addSeconds(15)->getTimestampMs()));

            // 1. Missing teacher center returns teacher_location_unavailable BEFORE blaming student stale GPS
            $noCenterSession = AttendanceSession::create([
                'subject_code' => $subject->code,
                'created_by' => $teacher->id,
                'token' => bin2hex(random_bytes(16)),
                'session_code' => '801802',
                'classroom_lat' => null,
                'classroom_lng' => null,
                'radius_meters' => 50,
                'grace_period_minutes' => 5,
                'expires_at' => $now->copy()->addSeconds(15),
                'session_ends_at' => $now->copy()->addMinutes(45),
                'active' => true,
            ]);

            $this->actingAs($studentA)->postJson(route('qr.scan.direct'), [
                'code' => '801802',
                'method' => 'code',
                'latitude' => self::CLASSROOM_LAT,
                'longitude' => self::CLASSROOM_LNG,
                'accuracy' => 10,
                'location_timestamp_ms' => $now->copy()->subSeconds(30)->getTimestampMs(),
            ])->assertStatus(422)
                ->assertHeader('Cache-Control', 'max-age=0, no-store, private')
                ->assertJsonPath('error_type', 'teacher_location_unavailable');

            // 2. 100m geofence allows ±62m indoor GPS when provably inside (10 + 62 <= 100),
            //    rejects boundary overlap with accuracy included in JSON, and rejects >65m as unreliable_gps
            $noCenterSession->update([
                'classroom_lat' => self::CLASSROOM_LAT,
                'classroom_lng' => self::CLASSROOM_LNG,
                'radius_meters' => 100,
            ]);

            // Too weak (> 65m for 100m radius)
            $this->actingAs($studentA)->postJson(route('qr.scan.direct'), [
                'code' => '801802',
                'method' => 'code',
                'latitude' => self::CLASSROOM_LAT,
                'longitude' => self::CLASSROOM_LNG,
                'accuracy' => 70,
                'location_timestamp_ms' => now()->getTimestampMs(),
            ])->assertStatus(422)
                ->assertHeader('Cache-Control', 'max-age=0, no-store, private')
                ->assertJsonPath('error_type', 'unreliable_gps')
                ->assertJsonPath('max_accuracy', 65);

            // Uncertain boundary (~50m north + ±62m = 112m > 100m) includes accuracy in JSON
            $this->actingAs($studentA)->postJson(route('qr.scan.direct'), [
                'code' => '801802',
                'method' => 'code',
                'latitude' => self::CLASSROOM_LAT + 0.00045, // ~50m north
                'longitude' => self::CLASSROOM_LNG,
                'accuracy' => 62,
                'location_timestamp_ms' => now()->getTimestampMs(),
            ])->assertStatus(422)
                ->assertJsonPath('error_type', 'location_uncertain')
                ->assertJsonPath('accuracy', 62);

            // Provably inside (~10m north + ±62m = 72m <= 100m) succeeds via 6-digit PIN!
            $this->actingAs($studentA)->postJson(route('qr.scan.direct'), [
                'code' => '801802',
                'method' => 'code',
                'latitude' => self::CLASSROOM_LAT + 0.00009, // ~10m north
                'longitude' => self::CLASSROOM_LNG,
                'accuracy' => 62,
                'location_timestamp_ms' => now()->getTimestampMs(),
            ])->assertOk()->assertJsonPath('success', true);

            // 3. 50m default geofence STILL strictly rejects ±62m as unreliable_gps
            $noCenterSession->update(['radius_meters' => 50]);
            $this->flushSession();
            $this->flushSession();
            $this->actingAs($studentB)->postJson(route('qr.scan.direct'), [
                'token' => $noCenterSession->token,
                'latitude' => self::CLASSROOM_LAT,
                'longitude' => self::CLASSROOM_LNG,
                'accuracy' => 62,
                'location_timestamp_ms' => now()->getTimestampMs(),
            ])->assertStatus(422)
                ->assertJsonPath('error_type', 'unreliable_gps')
                ->assertJsonPath('max_accuracy', 50);

            // 4. Fingerprint student entering 6-digit PIN with require_biometric=1 is admitted so
            //    acquiring GPS #2 on /qr/scan/{token} (>20s later) does not expire /qr/verify-options
            Setting::set('require_biometric', '1');
            Setting::flushCache();

            \App\Models\WebauthnCredential::forceCreate([
                'user_id' => $studentC->id,
                'credential_id' => 'cred-fp-' . bin2hex(random_bytes(8)),
                'public_key' => "-----BEGIN PUBLIC KEY-----\nMFkwEwYHKoZIzj0CAQYIKoZIzj0DAQcDQgAEtestkeydata\n-----END PUBLIC KEY-----",
                'sign_count' => 1,
                'device_name' => 'Student Phone',
                'transports' => ['internal'],
            ]);

            $this->flushSession();
            $this->actingAs($studentC);
            $scanRes = $this->postJson(route('qr.scan.direct'), [
                'code' => '801802',
                'method' => 'code',
                'latitude' => self::CLASSROOM_LAT,
                'longitude' => self::CLASSROOM_LNG,
                'accuracy' => 10,
                'location_timestamp_ms' => now()->getTimestampMs(),
            ])->assertOk()
                ->assertJsonPath('verification_required', true);

            $this->assertNotEmpty($scanRes->json('verification_url'));
            $sessionId = $scanRes->getCookie(config('session.cookie'))?->getValue();
            $this->assertNotEmpty($sessionId);

            // Simulate 25 seconds spent acquiring GPS #2 on /qr/scan/{token} (> 15s + 5s token rotation)
            Carbon::setTestNow($now->copy()->addSeconds(25));

            $this->withCredentials()
                ->withCookie(config('session.cookie'), $sessionId)
                ->postJson(route('qr.verify.options'), [
                    'token' => $noCenterSession->token,
                    'biometric_method' => 'fingerprint',
                ])->assertOk()
                ->assertJsonPath('success', true);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_direct_scan_and_manual_gps_store_enforce_null_island_disabled_radius_and_jump_guards(): void
    {
        Cache::flush();
        $now = Carbon::today('Asia/Manila')->setTime(14, 5, 0);
        Carbon::setTestNow($now);

        try {
            Setting::set('require_biometric', '0');
            Setting::set('enforce_device_binding', '0');
            Setting::set('anti_proxy_device_check', '0');
            Setting::flushCache();

            $teacher = $this->createUser('teacher');
            $student = $this->createUser('student');
            $subjA = $this->createSubjectWithSchedule($teacher, 'SCN401', $now);
            $subjB = $this->createSubjectWithSchedule($teacher, 'SCN402', $now);
            $student->enrolledSubjects()->attach([$subjA->id, $subjB->id]);

            $sessionA = AttendanceSession::create([
                'subject_code' => $subjA->code,
                'created_by' => $teacher->id,
                'token' => bin2hex(random_bytes(16)),
                'session_code' => '901234',
                'classroom_lat' => self::CLASSROOM_LAT,
                'classroom_lng' => self::CLASSROOM_LNG,
                'radius_meters' => 50,
                'grace_period_minutes' => 5,
                'expires_at' => $now->copy()->addMinutes(5),
                'session_ends_at' => $now->copy()->addMinutes(45),
                'active' => true,
            ]);

            // 1. processScan rejects Null Island (0, 0)
            $this->actingAs($student)->postJson(route('qr.scan.direct'), [
                'token' => $sessionA->token,
                'latitude' => 0.0,
                'longitude' => 0.0,
                'accuracy' => 10,
                'location_timestamp_ms' => now()->getTimestampMs(),
            ])->assertStatus(422)->assertJsonPath('error_type', 'unreliable_gps');

            // 2. AttendanceController::store rejects Null Island (0, 0)
            $this->actingAs($student)->postJson(route('attendance.store'), [
                'subject_code' => $subjA->code,
                'latitude' => 0.0,
                'longitude' => 0.0,
                'accuracy' => 10,
                'location_timestamp_ms' => now()->getTimestampMs(),
            ])->assertStatus(422);

            // 3. AttendanceController::store blocks impossible recent jump from another session
            Attendance::create([
                'user_id' => $student->id,
                'subject_id' => $subjB->id,
                'subject_code' => $subjB->code,
                'session_id' => null,
                'date' => $now->toDateString(),
                'status' => 'Present',
                'last_latitude' => self::CLASSROOM_LAT + 0.06, // ~6.6 km away
                'last_longitude' => self::CLASSROOM_LNG,
                'last_accuracy' => 10.0,
                'last_location_check_at' => $now->copy()->subSeconds(3),
            ]);

            $this->actingAs($student)->postJson(route('attendance.store'), [
                'subject_code' => $subjA->code,
                'latitude' => self::CLASSROOM_LAT,
                'longitude' => self::CLASSROOM_LNG,
                'accuracy' => 10,
                'location_timestamp_ms' => now()->getTimestampMs(),
            ])->assertStatus(422);

            // 4. Disabled-geofence session (radius_meters = 0) allows direct check-in without GPS even when feature flag is ON
            $sessionA->update(['radius_meters' => 0]);
            $this->actingAs($student)->postJson(route('qr.scan.direct'), [
                'token' => $sessionA->token,
            ])->assertOk()
                ->assertJsonPath('success', true)
                ->assertJsonPath('monitoring_active', false)
                ->assertJsonPath('radius', 0);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_admin_settings_rejects_null_island_and_half_coordinate_pairs(): void
    {
        $superAdmin = $this->createUser('admin', ['admin_sub_role' => 'super_admin']);

        // Rejects Null Island (0, 0)
        $this->actingAs($superAdmin)
            ->withoutMiddleware(AdminTwoFactor::class)
            ->post(route('admin.settings.update'), [
                'gps_lat' => '0',
                'gps_lng' => '0',
            ])->assertSessionHasErrors('gps_lat');

        // Rejects half-pair when longitude is missing
        Setting::set('gps_lat', '');
        Setting::set('gps_lng', '');
        Setting::flushCache();

        $this->actingAs($superAdmin)
            ->withoutMiddleware(AdminTwoFactor::class)
            ->post(route('admin.settings.update'), [
                'gps_lat' => '12.371860',
            ])->assertSessionHasErrors('gps_lat');

        // Accepts valid formatted pair
        $this->actingAs($superAdmin)
            ->withoutMiddleware(AdminTwoFactor::class)
            ->post(route('admin.settings.update'), [
                'gps_lat' => '12.37186',
                'gps_lng' => '123.62011',
                'gps_radius' => '80',
            ])->assertSessionHasNoErrors();

        Setting::flushCache();
        $this->assertSame('12.371860', (string) Setting::get('gps_lat'));
        $this->assertSame('123.620110', (string) Setting::get('gps_lng'));
        $this->assertSame('80', (string) Setting::get('gps_radius'));
    }

    public function test_strict_audit_error_code_escape_soft_delete_hex_token_overnight_anti_proxy_and_throttle_isolation(): void
    {
        Cache::flush();
        $now = Carbon::today('Asia/Manila')->setTime(23, 35, 0);
        Carbon::setTestNow($now);

        try {
            Setting::set('require_biometric', '0');
            Setting::set('enforce_device_binding', '0');
            Setting::set('anti_proxy_device_check', '1');
            Setting::flushCache();

            $teacher = $this->createUser('teacher');
            $studentA = $this->createUser('student');
            $studentB = $this->createUser('student');
            $studentC = $this->createUser('student');

            $subj1 = Subject::create([
                'code' => 'OVN901',
                'name' => 'Overnight Lab',
                'year_level' => 2,
                'semester' => 1,
                'course' => 'BSIT',
                'section' => 'A',
                'instructor_id' => $teacher->id,
            ]);
            \App\Models\Schedule::create([
                'subject_id' => $subj1->id,
                'day' => $now->format('l'),
                'start_time' => '23:25:00',
                'end_time' => '00:45:00',
                'room' => 'Night Lab',
            ]);
            $subj2 = $this->createSubjectWithSchedule($teacher, 'HEX902', $now);
            $subj1->enrolledStudents()->attach([$studentA->id, $studentB->id, $studentC->id]);
            $subj2->enrolledStudents()->attach([$studentA->id, $studentB->id]);

            // 1. startTeacherSession with radius=0 must NOT persist unvalidated coordinates
            $this->actingAs($teacher)->postJson(route('teacher.qr.start'), [
                'subject_code' => $subj2->code,
                'classroom_lat' => self::CLASSROOM_LAT,
                'classroom_lng' => self::CLASSROOM_LNG,
                'teacher_accuracy' => 9000,
                'teacher_location_timestamp_ms' => $now->copy()->subMinutes(5)->getTimestampMs(),
                'radius_meters' => 0,
            ])->assertOk()->assertJsonPath('radius_meters', 0);

            $disabledSess = AttendanceSession::where('subject_code', $subj2->code)->latest('id')->firstOrFail();
            $this->assertNull($disabledSess->classroom_lat);
            $this->assertNull($disabledSess->classroom_lng);

            // Attempting to enable geofencing without providing a fresh center fails
            $this->actingAs($teacher)->postJson(route('teacher.qr.update-location'), [
                'session_id' => $disabledSess->id,
                'radius_meters' => 50,
            ])->assertStatus(422);

            // 2. Hex QR token containing a 6-digit substring matching ANOTHER active session's PIN
            //    must NEVER resolve to the wrong session, even when submitted in `code` with method='code'
            $hexTokenWithEmbeddedPin = 'abcdef123456fedcba9876543210abcdef123456fedcba9876543210abcdef01';
            $overnightSession = AttendanceSession::create([
                'subject_code' => $subj1->code,
                'created_by' => $teacher->id,
                'token' => $hexTokenWithEmbeddedPin,
                'session_code' => '999888',
                'classroom_lat' => self::CLASSROOM_LAT,
                'classroom_lng' => self::CLASSROOM_LNG,
                'radius_meters' => 50,
                'grace_period_minutes' => 5,
                'expires_at' => $now->copy()->addMinutes(5),
                'session_ends_at' => $now->copy()->addMinutes(70),
                'active' => true,
            ]);
            $disabledSess->update([
                'session_code' => '123456',
                'expires_at' => $now->copy()->addMinutes(5),
                'session_ends_at' => $now->copy()->addMinutes(70),
                'active' => true,
            ]);

            // Also verify fractional JS timestamp is accepted cleanly
            $this->flushSession();
            $this->actingAs($studentA)->postJson(route('qr.scan.direct'), [
                'code' => $hexTokenWithEmbeddedPin,
                'method' => 'code',
                'latitude' => self::CLASSROOM_LAT,
                'longitude' => self::CLASSROOM_LNG,
                'accuracy' => 10,
                'location_timestamp_ms' => $now->getTimestampMs() + 0.6,
            ])->assertOk()
                ->assertJsonPath('subject_code', $subj1->code)
                ->assertJsonPath('session_id', (string) $overnightSession->id);

            // 3. Soft-deleted Escaped / peer_biometric row must restore cleanly and clear verification_channel
            $softDeleted = Attendance::create([
                'user_id' => $studentB->id,
                'subject_id' => $subj1->id,
                'subject_code' => $subj1->code,
                'session_id' => $overnightSession->id,
                'date' => $now->toDateString(),
                'status' => 'Escaped',
                'verification_channel' => 'peer_biometric',
                'is_provisional' => true,
            ]);
            $softDeleted->delete();

            $this->flushSession();
            $this->actingAs($studentB)->postJson(route('qr.scan.direct'), [
                'token' => $hexTokenWithEmbeddedPin,
                'latitude' => self::CLASSROOM_LAT,
                'longitude' => self::CLASSROOM_LNG,
                'accuracy' => 10,
                'location_timestamp_ms' => $now->getTimestampMs(),
            ])->assertOk()->assertJsonPath('already_clocked_in', false);

            $restored = Attendance::where('user_id', $studentB->id)->where('subject_code', $subj1->code)->first();
            $this->assertNotNull($restored);
            $this->assertFalse($restored->trashed());
            $this->assertContains($restored->status, ['Present', 'Late']);
            $this->assertNull($restored->verification_channel);
            $this->assertFalse((bool) $restored->is_provisional);

            // 4. Overnight midnight rollover (00:10 Day 2): verifyPresence & getActivePresenceSession STILL work
            $afterMidnight = $now->copy()->addMinutes(35); // 00:10 next day
            Carbon::setTestNow($afterMidnight);
            $studentAAtt = Attendance::where('user_id', $studentA->id)->where('session_id', $overnightSession->id)->firstOrFail();
            $studentAAtt->update(['last_location_check_at' => $afterMidnight->copy()->subMinutes(1)]);

            $this->flushSession();
            $this->actingAs($studentA)->getJson(route('student.presence.active'))
                ->assertOk()
                ->assertJsonPath('has_active_session', true)
                ->assertJsonPath('session_id', $overnightSession->id);

            $this->actingAs($studentA)->postJson(route('student.presence.verify'), [
                'session_id' => $overnightSession->id,
                'latitude' => self::CLASSROOM_LAT,
                'longitude' => self::CLASSROOM_LNG,
                'accuracy' => 10,
                'location_timestamp_ms' => $afterMidnight->getTimestampMs(),
            ])->assertOk()->assertJsonPath('monitoring_status', 'active');

            // 5. error_code branch within grace does NOT advance last_location_check_at,
            //    and error_code AFTER grace expires transitions to Escaped (closing the silence-reset bypass!)
            $checkBaseline = $afterMidnight->copy();
            $studentAAtt->refresh();
            $this->assertEquals($checkBaseline->timestamp, $studentAAtt->last_location_check_at->timestamp);

            Carbon::setTestNow($checkBaseline->copy()->addMinutes(2));
            $this->actingAs($studentA)->postJson(route('student.presence.verify'), [
                'session_id' => $overnightSession->id,
                'error_code' => 'position_unavailable',
            ])->assertOk()->assertJsonPath('monitoring_status', 'warning');
            $this->assertEquals($checkBaseline->timestamp, $studentAAtt->fresh()->last_location_check_at->timestamp);

            Carbon::setTestNow($checkBaseline->copy()->addMinutes(8));
            $this->actingAs($studentA)->postJson(route('student.presence.verify'), [
                'session_id' => $overnightSession->id,
                'error_code' => 'position_unavailable',
            ])->assertOk()->assertJsonPath('status', 'Escaped');
            $this->assertSame('Escaped', $studentAAtt->fresh()->status);

            // 6. Anti-proxy union check: Student C has own bound device C, borrows Student B's device key -> blocked!
            $overnightSession->update(['expires_at' => now()->addMinutes(5)]);
            $bindingSvc = app(\App\Services\DeviceBindingService::class);
            \App\Models\DeviceBinding::create([
                'user_id' => $studentB->id,
                'device_hash' => $bindingSvc->hashDeviceKey('student-b-device-key-999'),
                'device_name' => 'Phone B',
            ]);
            \App\Models\DeviceBinding::create([
                'user_id' => $studentC->id,
                'device_hash' => $bindingSvc->hashDeviceKey('student-c-device-key-999'),
                'device_name' => 'Phone C',
            ]);
            $this->flushSession();
            $this->actingAs($studentC)
                ->withHeader('X-Device-Key', 'student-b-device-key-999')
                ->postJson(route('qr.scan.direct'), [
                    'token' => $hexTokenWithEmbeddedPin,
                    'latitude' => self::CLASSROOM_LAT,
                    'longitude' => self::CLASSROOM_LNG,
                    'accuracy' => 10,
                    'location_timestamp_ms' => now()->getTimestampMs(),
                ])->assertStatus(422)
                ->assertJsonPath('error_type', 'proxy_device_detected');

            // 7. PeerVouchPolicy immediately rejects host when teacher moves classroom center 2km away
            $policy = app(\App\Policies\PeerVouchPolicy::class);
            $restored->refresh()->update([
                'last_location_check_at' => now(),
                'last_latitude' => self::CLASSROOM_LAT,
                'last_longitude' => self::CLASSROOM_LNG,
                'last_accuracy' => 8.0,
                'last_distance_meters' => 2.0,
                'monitoring_status' => 'active',
            ]);
            $this->assertTrue($policy->create($studentB, $overnightSession));
            $overnightSession->update(['classroom_lat' => self::CLASSROOM_LAT + 0.02]); // ~2.2km north
            $this->assertFalse($policy->create($studentB, $overnightSession->fresh()));

            // 8. Near-session-end previous token rotation grace works via cached rotated_at
            $nearEndTime = now('Asia/Manila');
            $nearEndSession = AttendanceSession::create([
                'subject_code' => $subj2->code,
                'created_by' => $teacher->id,
                'token' => 'new-token-' . bin2hex(random_bytes(16)),
                'previous_token' => 'prev-token-' . bin2hex(random_bytes(16)),
                'session_code' => '777666',
                'previous_session_code' => '666555',
                'expires_at' => $nearEndTime->copy()->addSeconds(6), // clamped to session_ends_at (<15s)
                'session_ends_at' => $nearEndTime->copy()->addSeconds(6),
                'active' => true,
            ]);
            // Without cachedRotatedAt, expires_at - 15s looks 9s old (>5s grace); with cachedRotatedAt = now - 2s, valid!
            $this->assertFalse($nearEndSession->validateCodeOrToken($nearEndSession->previous_token, null, 15, 5)['valid']);
            $this->assertTrue($nearEndSession->validateCodeOrToken($nearEndSession->previous_token, null, 15, 5, $nearEndTime->timestamp - 2)['valid']);

            // 9. Dedicated throttle bucket isolation: 6 presence-active requests do NOT trip 429 on peer-snap.confirm (5/min)
            $this->flushSession();
            $this->actingAs($studentB);
            for ($i = 0; $i < 6; $i++) {
                $this->getJson(route('student.presence.active'))->assertOk();
            }
            $peerStatus = $this->postJson(route('peer-snap.confirm'), [])->getStatusCode();
            $this->assertNotSame(429, $peerStatus);

            // 10. Compact JSON PIN payloads ('{"code":"123456"}') and spaceless prefixed PINs ('AttendanceCode:123456')
            //     must parse as 6-digit PINs, never overwritten as raw QR tokens!
            $disabledSess->update([
                'radius_meters' => 0,
                'expires_at' => now()->addMinutes(5),
                'session_ends_at' => now()->addMinutes(30),
                'active' => true,
            ]);
            $this->withoutHeader('X-Device-Key');
            $this->flushSession();
            $this->actingAs($studentA)->postJson(route('qr.scan.direct'), [
                'token' => '{"code":"123456"}',
            ])->assertOk()->assertJsonPath('session_id', (string) $disabledSess->id);

            $this->flushSession();
            $this->actingAs($studentB)->postJson(route('qr.scan.direct'), [
                'token' => 'AttendanceCode:123456',
            ])->assertOk()->assertJsonPath('session_id', (string) $disabledSess->id);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_teacher_geofence_scales_indoor_wifi_accuracy_with_clean_silent_ui(): void
    {
        Cache::flush();
        $now = Carbon::today('Asia/Manila')->setTime(10, 0, 0);
        Carbon::setTestNow($now);

        try {
            $teacher = $this->createUser('teacher');
            $subject = $this->createSubjectWithSchedule($teacher, 'AUTO301', $now);

            // 1. Radius-scaled teacher accuracy helper keeps 50m strict and allows indoor Wi-Fi up to 250m at 200m+ (never needing 300m)
            $this->assertSame(50.0, LocationIntegrityService::maxAcceptableTeacherAccuracyForRadius(20));
            $this->assertSame(50.0, LocationIntegrityService::maxAcceptableTeacherAccuracyForRadius(50));
            $this->assertSame(75.0, LocationIntegrityService::maxAcceptableTeacherAccuracyForRadius(100));
            $this->assertSame(112.5, LocationIntegrityService::maxAcceptableTeacherAccuracyForRadius(150));
            $this->assertSame(250.0, LocationIntegrityService::maxAcceptableTeacherAccuracyForRadius(200));
            $this->assertSame(250.0, LocationIntegrityService::maxAcceptableTeacherAccuracyForRadius(300));
            $this->assertSame(250.0, LocationIntegrityService::maxAcceptableTeacherAccuracyForRadius(500));
            $this->assertSame(250.0, LocationIntegrityService::maxAcceptableTeacherAccuracyForRadius(1000));

            // 2. ±132m laptop Wi-Fi accuracy is still strictly rejected for 50m classroom radius
            $this->actingAs($teacher)->postJson(route('teacher.qr.start'), [
                'subject_code' => $subject->code,
                'classroom_lat' => self::CLASSROOM_LAT,
                'classroom_lng' => self::CLASSROOM_LNG,
                'teacher_accuracy' => 132,
                'teacher_location_timestamp_ms' => now()->getTimestampMs(),
                'radius_meters' => 50,
            ])->assertStatus(422);

            // 3. ±195m indoor laptop Wi-Fi accuracy succeeds cleanly inside capped 200m radius (without inflating to 300m)
            $startRes = $this->actingAs($teacher)->postJson(route('teacher.qr.start'), [
                'subject_code' => $subject->code,
                'classroom_lat' => self::CLASSROOM_LAT,
                'classroom_lng' => self::CLASSROOM_LNG,
                'teacher_accuracy' => 195,
                'teacher_location_timestamp_ms' => now()->getTimestampMs(),
                'radius_meters' => 200,
            ])->assertOk()
                ->assertJsonPath('success', true)
                ->assertJsonPath('radius_meters', 200)
                ->assertJsonPath('location_source', 'device');

            $sessionId = (int) $startRes->json('session_id');

            // 4. Coarse IP-level accuracy (>250m) is still strictly rejected even for 500m radius
            $this->actingAs($teacher)->postJson(route('teacher.qr.update-location'), [
                'session_id' => $sessionId,
                'classroom_lat' => self::CLASSROOM_LAT,
                'classroom_lng' => self::CLASSROOM_LNG,
                'teacher_accuracy' => 300,
                'teacher_location_timestamp_ms' => now()->getTimestampMs(),
                'radius_meters' => 500,
            ])->assertStatus(422);

            // 5. Updating active session location scales accuracy ceiling against target radius atomically
            $this->actingAs($teacher)->postJson(route('teacher.qr.update-location'), [
                'session_id' => $sessionId,
                'classroom_lat' => self::CLASSROOM_LAT,
                'classroom_lng' => self::CLASSROOM_LNG,
                'teacher_accuracy' => 132,
                'teacher_location_timestamp_ms' => now()->getTimestampMs(),
                'radius_meters' => 50,
            ])->assertStatus(422);

            $this->actingAs($teacher)->postJson(route('teacher.qr.update-location'), [
                'session_id' => $sessionId,
                'classroom_lat' => self::CLASSROOM_LAT,
                'classroom_lng' => self::CLASSROOM_LNG,
                'teacher_accuracy' => 195,
                'teacher_location_timestamp_ms' => now()->getTimestampMs(),
                'radius_meters' => 200,
            ])->assertOk()->assertJsonPath('radius_meters', 200);

            // 6. Teacher QR page omits both the 300m Auto top-bar badge and the manual #locationStatus card, using silent 200m-capped geofencing
            $qrHtml = $this->actingAs($teacher)->get(route('teacher.qr', $subject->code))
                ->assertOk()
                ->getContent();
            $this->assertStringNotContainsString('id="headerGeofenceBadge"', $qrHtml);
            $this->assertStringNotContainsString('id="locationStatus"', $qrHtml);
            $this->assertStringNotContainsString('Retry Device GPS', $qrHtml);
            $this->assertStringNotContainsString('Disable Geofence', $qrHtml);
            $this->assertStringNotContainsString('computeAutoRadiusForAccuracy', $qrHtml);
            $this->assertStringContainsString('resolveSessionGeofence', $qrHtml);
            $this->assertStringContainsString('computeIndoorRadiusForAccuracy', $qrHtml);
        } finally {
            Carbon::setTestNow();
        }
    }
}
