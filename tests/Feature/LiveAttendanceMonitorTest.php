<?php

namespace Tests\Feature;

use App\Events\TeacherAttendanceUpdated;
use App\Models\Attendance;
use App\Models\AttendanceSession;
use App\Models\ClassStudentAssistant;
use App\Models\Setting;
use App\Models\Subject;
use App\Models\User;
use App\Services\FaceAttendanceChallenge;
use App\Services\FaceAttendanceConsent;
use App\Services\LiveProfileFaceMatcher;
use App\Services\ProfileFacePhotoService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Mockery\MockInterface;
use Tests\TestCase;

class LiveAttendanceMonitorTest extends TestCase
{
    use RefreshDatabase;

    private const CLASSROOM_LAT = 12.37145;
    private const CLASSROOM_LNG = 123.62135;

    private function createSyntheticJpeg(int $r = 180, int $g = 120, int $b = 110): string
    {
        $img = imagecreatetruecolor(120, 120);
        $color = imagecolorallocate($img, $r, $g, $b);
        imagefill($img, 0, 0, $color);
        ob_start();
        imagejpeg($img, null, 85);
        imagedestroy($img);

        return (string) ob_get_clean();
    }

    private function createSampleFrames(int $r = 180, int $g = 120, int $b = 110): array
    {
        $payload = 'data:image/jpeg;base64,' . base64_encode($this->createSyntheticJpeg($r, $g, $b));

        return array_fill(0, FaceAttendanceChallenge::FRAME_COUNT, $payload);
    }

    private function makeUser(string $role, array $overrides = []): User
    {
        $unique = bin2hex(random_bytes(4));

        return User::forceCreate(array_merge([
            'name' => ucfirst($role) . ' ' . $unique,
            'email' => $role . '.' . $unique . '@osmena.test',
            'email_verified_at' => now(),
            'student_number' => $role === 'student' ? '2026-' . strtoupper(substr($unique, 0, 5)) : null,
            'role' => $role,
            'course' => 'BSIT',
            'year_level' => 3,
            'semester' => 1,
            'section' => '3A',
            'is_active' => true,
            'password' => Hash::make('StrongPass123!'),
        ], $overrides));
    }

    private function enrollFaceProfile(User $student): void
    {
        $jpeg = $this->createSyntheticJpeg();
        app(ProfileFacePhotoService::class)->saveCameraViews($student, [
            'front' => $jpeg,
            'left' => $jpeg,
            'right' => $jpeg,
        ]);
        app(FaceAttendanceConsent::class)->update($student, $student, 'adult_student');
    }

    private function asActor(User $user): self
    {
        $this->withCredentials = false;
        $this->defaultCookies = [];
        $this->flushSession();

        return $this->actingAs($user)->withSession(['device_usage' => [
            'mode' => 'personal', 'authenticated_at' => now()->timestamp,
            'last_activity' => now()->timestamp, 'prompt' => false, 'remember' => false,
        ]]);
    }

    private function bindStudentDevice(User $student, string $deviceKey): void
    {
        $this->asActor($student)
            ->withHeaders(['X-Device-Key' => $deviceKey])
            ->postJson(route('device.bind'), ['password' => 'StrongPass123!', 'device_key' => $deviceKey])
            ->assertOk();
    }

    private function completeFaceCheckIn(User $student, string $deviceKey, string $qrToken, array $frames): \Illuminate\Testing\TestResponse
    {
        $this->asActor($student)
            ->withHeaders(['X-Device-Key' => $deviceKey])
            ->get(route('qr.scan', ['token' => $qrToken]))
            ->assertOk();

        $sessionId = app('session')->getId();
        $sessionCookie = (string) config('session.cookie');

        $options = $this->withCredentials()
            ->withCookie($sessionCookie, $sessionId)
            ->withHeaders(['X-Device-Key' => $deviceKey])
            ->postJson(route('qr.verify.options'), [
                'token' => $qrToken,
                'biometric_method' => 'face',
            ])
            ->assertOk();

        $faceChallenge = (string) $options->json('face_challenge.id');
        $this->assertNotSame('', $faceChallenge);

        // Simulate realistic 4-second live camera pose capture before submitting verification
        $this->travel(4)->seconds();

        return $this->withCredentials()
            ->withCookie($sessionCookie, $sessionId)
            ->withHeaders(['X-Device-Key' => $deviceKey])
            ->postJson(route('qr.verify.complete'), [
                'token' => $qrToken,
                'biometric_method' => 'face',
                'face_challenge' => $faceChallenge,
                'live_frames' => $frames,
                'latitude' => self::CLASSROOM_LAT,
                'longitude' => self::CLASSROOM_LNG,
                'accuracy' => 12,
                'location_timestamp_ms' => now()->getTimestampMs(),
            ]);
    }

    public function test_approved_departure_survives_gps_timeout_and_only_releases_eligible_check_ins(): void
    {
        $this->travelTo(Carbon::create(2026, 12, 15, 9, 10, 0, 'Asia/Manila'));
        Event::fake([TeacherAttendanceUpdated::class]);
        Setting::set('feature.gps_verification', '1');
        $teacher = $this->makeUser('teacher');
        $subject = Subject::create([
            'name' => 'Networking', 'code' => 'IT306', 'instructor_id' => $teacher->id,
            'course' => 'BSIT', 'year_level' => 3, 'semester' => 1, 'section' => '3A',
            'schedule_days' => 'Tuesday', 'start_time' => '09:00:00', 'end_time' => '10:30:00',
        ]);
        $session = AttendanceSession::create([
            'subject_code' => $subject->code, 'created_by' => $teacher->id,
            'token' => bin2hex(random_bytes(16)), 'session_code' => '145623',
            'classroom_lat' => self::CLASSROOM_LAT, 'classroom_lng' => self::CLASSROOM_LNG,
            'radius_meters' => 50, 'grace_period_minutes' => 5, 'active' => true,
            'expires_at' => now()->addMinutes(5), 'session_ends_at' => now()->addHour(),
        ]);
        $record = function (array $overrides = []) use ($session, $subject): Attendance {
            $student = $this->makeUser('student');
            $subject->enrolledStudents()->attach($student->id);

            return Attendance::create($overrides + [
                'user_id' => $student->id, 'subject_id' => $subject->id, 'subject_code' => $subject->code,
                'session_id' => $session->id, 'date' => now('Asia/Manila')->toDateString(),
                'status' => 'Present', 'method' => 'qr', 'monitoring_status' => 'active',
                'checked_in_at' => now(), 'time_in' => now('Asia/Manila')->format('H:i:s'),
                'last_location_check_at' => now(),
            ]);
        };
        $late = $record([
            'status' => 'Late', 'monitoring_status' => 'warning',
            'outside_since' => now()->subMinute(), 'consecutive_outside_count' => 2,
        ]);
        $unreleased = $record([
            'monitoring_status' => 'warning', 'outside_since' => now(), 'consecutive_outside_count' => 1,
        ]);
        $releaseUrl = route('teacher.qr.release', ['session' => $session->id]);
        $this->asActor($teacher)->postJson($releaseUrl, [])->assertUnprocessable();
        $this->postJson($releaseUrl, ['scope' => 'student'])->assertUnprocessable();
        $this->postJson($releaseUrl, ['scope' => 'checked_in', 'attendance_id' => $late->id])->assertUnprocessable();
        $this->postJson($releaseUrl, ['scope' => 'student', 'attendance_id' => $late->id])
            ->assertOk()->assertJsonPath('success', true)->assertJsonPath('released_count', 1);
        $late->refresh();
        $this->assertSame('completed', $late->monitoring_status);
        $this->assertNull($late->outside_since);
        $this->assertSame(0, $late->consecutive_outside_count);

        $this->travel(6)->minutes();
        $this->bindStudentDeviceFixture($late->user, 'approved-departure-device');
        $this->asActor($late->user)->getJson(route('student.presence.active'))
            ->assertOk()->assertJsonPath('has_active_session', false);
        $this->withHeaders(['X-Device-Key' => 'approved-departure-device'])
            ->postJson(route('student.presence.verify'), ['session_id' => $session->id])
            ->assertOk()->assertJsonPath('success', true)->assertJsonPath('session_active', true)
            ->assertJsonPath('monitoring_status', 'completed')->assertJsonPath('status', 'Late');
        $this->postJson(route('student.presence.verify'), [
            'session_id' => $session->id, 'latitude' => self::CLASSROOM_LAT + 0.01,
            'longitude' => self::CLASSROOM_LNG, 'accuracy' => 8, 'location_timestamp_ms' => now()->getTimestampMs(),
        ])->assertOk()->assertJsonPath('monitoring_status', 'completed');
        $this->assertNull($late->fresh()->last_latitude);
        $this->asActor($teacher)->getJson(route('teacher.qr.clockins', ['session_id' => $session->id]))
            ->assertOk()->assertJsonPath('session.active', true)->assertJsonPath('session.radius_meters', 50)
            ->assertJsonPath('stats.outside_area', 0)->assertJsonPath('stats.late', 1)
            ->assertJsonPath('stats.escaped', 1)->assertJsonPath('stats.inside_radius', 0);
        $this->assertSame('Escaped', $unreleased->fresh()->status);
        $this->assertNull($late->fresh()->escaped_at);

        $priorSession = $session->replicate();
        $priorSession->fill(['token' => bin2hex(random_bytes(16)), 'session_code' => '763202', 'active' => false])->save();
        $prior = $record(['session_id' => $priorSession->id]);
        $manual = $record(['method' => 'manual', 'monitoring_status' => 'manual_verified']);
        $peer = $record(['method' => 'peer_biometric', 'monitoring_status' => 'peer_verified']);
        $absent = $record(['status' => 'Absent', 'monitoring_status' => 'inactive', 'time_in' => null, 'checked_in_at' => null]);
        $arrival = $record();
        $this->postJson($releaseUrl, ['scope' => 'student', 'attendance_id' => $prior->id])->assertUnprocessable();
        $this->postJson($releaseUrl, ['scope' => 'checked_in'])
            ->assertOk()->assertJsonPath('released_count', 1);
        $this->assertSame('completed', $arrival->fresh()->monitoring_status);
        $this->assertSame('active', $prior->fresh()->monitoring_status);
        $this->assertSame('manual_verified', $manual->fresh()->monitoring_status);
        $this->assertSame('peer_verified', $peer->fresh()->monitoring_status);
        $this->assertSame('Absent', $absent->fresh()->status);
        $this->assertSame('Escaped', $unreleased->fresh()->status);
        $this->asActor($this->makeUser('admin', ['admin_sub_role' => 'super_admin']))
            ->post(route('admin.attendance.override', $late), ['status' => 'Present', 'reason' => 'Correct time of arrival'])
            ->assertRedirect();
        $this->assertSame('Present', $late->fresh()->status);
        $this->assertSame('completed', $late->fresh()->monitoring_status);

        // Ending a dismissed class keeps the attendance of students who are already outside.
        $leaving = $record(['monitoring_status' => 'warning', 'outside_since' => now()->subMinute(), 'consecutive_outside_count' => 2]);
        $this->asActor($teacher)->postJson(route('teacher.qr.stop'), ['session_id' => $session->id])->assertOk();
        $this->travel(10)->minutes();
        $this->getJson(route('teacher.qr.clockins', ['session_id' => $session->id]))->assertOk();
        $this->bindStudentDeviceFixture($leaving->user, 'dismissed-device');
        $this->asActor($leaving->user)->withHeaders(['X-Device-Key' => 'dismissed-device'])->postJson(route('student.presence.verify'), [
            'session_id' => $session->id, 'latitude' => self::CLASSROOM_LAT + 0.01,
            'longitude' => self::CLASSROOM_LNG, 'accuracy' => 8, 'location_timestamp_ms' => now()->getTimestampMs(),
        ])->assertJsonPath('session_active', false);
        $this->assertSame('Present', $leaving->fresh()->status);
    }

    public function test_full_real_time_live_attendance_monitor_workflow_for_teacher_and_student_assistant(): void
    {
        Storage::fake('local');
        Storage::fake('public');

        $manilaNow = Carbon::create(2026, 12, 15, 9, 10, 0, 'Asia/Manila');
        Carbon::setTestNow($manilaNow);

        try {
            Setting::set('feature.gps_verification', '1');
            Setting::set('feature.student_assistant_qr', '1');
            Setting::set('feature.face_verification', '1');
            Setting::set('require_biometric', '1');
            config()->set('face_match.attendance_enabled', true);

            $this->mock(LiveProfileFaceMatcher::class, function (MockInterface $mock): void {
                $mock->shouldReceive('attendanceReady')->andReturn(true);
                $mock->shouldReceive('verifyAttendance')->andReturn([
                    'match' => true,
                    'liveness_passed' => true,
                    'similarity' => 0.89,
                    'code' => 'MATCH',
                    'method' => 'opencv_yunet_sface',
                    'message' => 'Face verified.',
                ]);
            });

            $teacher = $this->makeUser('teacher', ['name' => 'Prof. Maria Santos']);
            $otherTeacher = $this->makeUser('teacher', ['name' => 'Prof. Unassigned']);

            $subject = Subject::create([
                'name' => 'System Integration and Architecture',
                'code' => 'IT305',
                'instructor_id' => $teacher->id,
                'course' => 'BSIT',
                'year_level' => 3,
                'semester' => 1,
                'section' => '3A',
                'schedule_days' => $manilaNow->format('l'),
                'start_time' => '09:00:00',
                'end_time' => '10:30:00',
            ]);

            $student1 = $this->makeUser('student', ['name' => 'Juan Dela Cruz', 'student_number' => '2023-00125']);
            $student2 = $this->makeUser('student', ['name' => 'Maria Clara Reyes', 'student_number' => '2023-00126']);
            $student3 = $this->makeUser('student', ['name' => 'Pedro Penduko', 'student_number' => '2023-00127']);
            $student4 = $this->makeUser('student', ['name' => 'Late Arriver', 'student_number' => '2023-00128']);
            $assistant = $this->makeUser('student', ['name' => 'Class Monitor Assistant', 'student_number' => '2023-00129']);
            $outsider = $this->makeUser('student', [
                'name' => 'Unenrolled Outsider',
                'student_number' => '2023-99999',
                'course' => 'BSCS',
                'section' => '1B',
            ]);

            foreach ([$student1, $student2, $student3, $student4, $assistant] as $st) {
                $subject->enrolledStudents()->attach($st->id);
            }
            $this->enrollFaceProfile($student1);
            $this->enrollFaceProfile($student2);

            $subject->schedules()->create(['day' => $manilaNow->format('l'), 'start_time' => '09:00:00', 'end_time' => '10:30:00']);

            // Appoint authorized Student Assistant for this subject via Teacher's real assignment endpoint
            $this->asActor($teacher)->post(route('teacher.classroom.assistants.store', $subject->code), [
                'student_id' => $assistant->id,
                'starts_at' => $manilaNow->toDateString(),
                'expires_at' => $manilaNow->copy()->addDays(14)->toDateString(),
                'can_submit_attendance' => true,
            ])->assertRedirect()->assertSessionHasNoErrors();

            // 1-3. STATE A: Teacher opens QR page with NO active session -> idle screen rendered, monitor hidden
            $idleHtml = $this->actingAs($teacher)
                ->get(route('teacher.qr', $subject->code))
                ->assertOk()
                ->getContent();
            $this->assertStringContainsString('id="idleQrStage"', $idleHtml);
            $this->assertStringContainsString('id="startBtn"', $idleHtml);
            $this->assertStringContainsString('Start the session to show the QR code students scan.', $idleHtml);
            $this->assertStringNotContainsString('id="headerGeofenceBadge"', $idleHtml);
            $this->assertStringNotContainsString('id="locationStatus"', $idleHtml);
            $this->assertMatchesRegularExpression('/<section id="liveAttendanceMonitor"[^>]*\bhidden\b/', $idleHtml);

            // 4. Teacher clicks Start Session
            $startRes = $this->actingAs($teacher)->postJson(route('teacher.qr.start'), [
                'subject_code' => $subject->code,
                'classroom_lat' => self::CLASSROOM_LAT,
                'classroom_lng' => self::CLASSROOM_LNG,
                'teacher_accuracy' => 12,
                'teacher_location_timestamp_ms' => now()->getTimestampMs(),
                'location_source' => 'device',
                'radius_meters' => 50,
            ])->assertOk()->assertJsonPath('success', true);

            $sessionId = (int) $startRes->json('session_id');
            $qrToken = (string) $startRes->json('token');
            $this->assertNotEmpty($startRes->json('session_started_at'));

            // 5. STATE B: Reopening Teacher QR page shows the live student list immediately (not hidden), idle stage hidden
            $activeHtml = $this->actingAs($teacher)
                ->get(route('teacher.qr', $subject->code))
                ->assertOk()
                ->getContent();
            $this->assertMatchesRegularExpression('/<div id="idleQrStage"[^>]*\bhidden\b/', $activeHtml);
            $this->assertDoesNotMatchRegularExpression('/<section id="liveAttendanceMonitor"[^>]*\bhidden\b/', $activeHtml);
            $this->assertStringContainsString('aria-label="Live attendance"', $activeHtml);
            // Nobody is called absent while they can still check in.
            $this->assertStringContainsString('data-lam-filter="unmarked"', $activeHtml);
            $this->assertMatchesRegularExpression('/data-lam-absent-tab hidden/', $activeHtml);
            $this->assertStringContainsString('Close this view', $activeHtml);
            $this->assertStringContainsString('End class', $activeHtml);
            // The teacher can always see whether students must be in the room, and can switch the check on.
            $this->assertStringContainsString('id="locationCheckOn"', $activeHtml);
            $this->assertStringContainsString('id="locationCheckOff"', $activeHtml);
            $this->assertStringContainsString('Students can check in from anywhere until you turn it on.', $activeHtml);
            $this->assertStringNotContainsString('Session Activity Log', $activeHtml);
            $this->assertStringContainsString('data-lam-action="projector"', $activeHtml);
            $this->assertStringNotContainsString('Release Class', $activeHtml);
            $this->assertStringContainsString('Show QR Code', $activeHtml);
            $this->assertStringNotContainsString('data-lam-action="toggle-qr"', $activeHtml);
            $this->assertStringNotContainsString('<span>Projector</span>', $activeHtml);
            $this->assertStringContainsString('End Session', $activeHtml);
            // The full-screen QR has two buttons, and shows who has checked in beside the code.
            foreach (['id="closeProjectorBtn"', 'id="dismissClassBtn"', 'id="projectorCheckIns"', 'id="projectorLiveToggle"', 'class="projector-stats"', 'data-remove-check-in='] as $part) {
                $this->assertStringContainsString($part, $activeHtml);
            }
            foreach (['copyLinkBtn', 'refreshBtn', 'emergencyQrBtn', 'projectorSoundBtn'] as $gone) {
                $this->assertStringNotContainsString($gone, $activeHtml);
            }
            $this->assertStringContainsString('BSIT · Year 3 · Sec 3A', $activeHtml);
            $this->assertStringContainsString('System Integration and Architecture (IT305)', $activeHtml);

            // 6-10. Student 1 scans QR & completes face verification -> encrypted selfie saved, monitor API & selfie stream succeed
            Event::fake([TeacherAttendanceUpdated::class]);

            $dev1 = 'device-student-1-' . bin2hex(random_bytes(4));
            $this->bindStudentDevice($student1, $dev1);
            $checkIn1 = $this->completeFaceCheckIn($student1, $dev1, $qrToken, $this->createSampleFrames(190, 90, 90));
            $checkIn1->assertJsonPath('redirect', route('home'));
            $this->assertSame(200, $checkIn1->status(), $checkIn1->getContent());
            $checkIn1
                ->assertJsonPath('success', true)
                ->assertJsonPath('face_verified', true)
                ->assertJsonPath('status', 'Present');

            $attendance1Id = (int) $checkIn1->json('attendance_id');
            $attendance1 = Attendance::findOrFail($attendance1Id);
            $this->assertNotEmpty($attendance1->verification_selfie_path);
            $this->assertMatchesRegularExpression('/^attendance-selfies\/\d+\/\d+\.enc$/', $attendance1->verification_selfie_path);

            // Private encrypted storage check: exists on local disk, NOT public disk, NOT raw JPEG plaintext
            Storage::disk('local')->assertExists($attendance1->verification_selfie_path);
            Storage::disk('public')->assertMissing($attendance1->verification_selfie_path);
            $storedCiphertext = Storage::disk('local')->get($attendance1->verification_selfie_path);
            $this->assertFalse(str_starts_with($storedCiphertext, "\xFF\xD8\xFF"));

            // Verify broadcast targets BOTH teacher-dashboard.{teacherId} AND assistant-session.{sessionId}
            Event::assertDispatched(TeacherAttendanceUpdated::class, function (TeacherAttendanceUpdated $event) use ($teacher, $sessionId): bool {
                $channelNames = array_map(fn ($ch) => $ch->name, $event->broadcastOn());

                return in_array('private-teacher-dashboard.' . $teacher->id, $channelNames, true)
                    && in_array('private-assistant-session.' . $sessionId, $channelNames, true)
                    && ($event->broadcastWith()['session_id'] ?? null) === $sessionId;
            });

            // Teacher fetches live clockins -> Student 1 appears with real selfie URL, name, student ID, count = 1
            $clockins1 = $this->asActor($teacher)
                ->getJson(route('teacher.qr.clockins', ['session_id' => $sessionId]))
                ->assertOk()
                ->assertJsonPath('stats.clocked_in', 1)
                ->assertJsonPath('stats.present', 1)
                ->assertJsonPath('session.subject_code', 'IT305')
                ->assertJsonPath('session.class_label', 'BSIT · Year 3 · Sec 3A');

            $s1Row = collect($clockins1->json('clockins'))->firstWhere('id', $student1->id);
            $this->assertNotNull($s1Row);
            $this->assertSame('Juan Dela Cruz', $s1Row['name']);
            $this->assertSame('2023-00125', $s1Row['student_number']);
            $this->assertSame('Present', $s1Row['status']);
            $this->assertTrue($s1Row['can_release']);
            $this->assertTrue($s1Row['has_captured_selfie']);
            $this->assertSame('selfie', $s1Row['photo_source']);
            $this->assertSame(route('attendance.selfie', ['session' => $sessionId, 'attendance' => $attendance1Id]), $s1Row['selfie_url']);

            // Teacher streams decrypted JPEG selfie
            $teacherSelfieRes = $this->asActor($teacher)
                ->get($s1Row['selfie_url'])
                ->assertOk()
                ->assertHeader('Content-Type', 'image/jpeg');
            $this->assertTrue(str_starts_with((string) $teacherSelfieRes->getContent(), "\xFF\xD8\xFF"));

            $releaseUrl = route('teacher.qr.release', ['session' => $sessionId]);
            $this->asActor($otherTeacher)->postJson($releaseUrl, ['scope' => 'checked_in'])->assertForbidden();
            $this->asActor($assistant)->postJson($releaseUrl, ['scope' => 'checked_in'])->assertForbidden();
            $this->asActor($teacher)->postJson($releaseUrl, ['scope' => 'checked_in'])
                ->assertOk()->assertJsonPath('success', true)->assertJsonPath('released_count', 1);
            $released = $attendance1->fresh();
            $this->assertSame('completed', $released->monitoring_status);
            $this->assertSame($attendance1->only(['status', 'time_in', 'method', 'verification_selfie_path']),
                $released->only(['status', 'time_in', 'method', 'verification_selfie_path']));

            // 11. Student 2 checks in 30 seconds later -> appears ABOVE Student 1 (newest first), count updates to 2
            Carbon::setTestNow($manilaNow->copy()->addSeconds(30));
            $dev2 = 'device-student-2-' . bin2hex(random_bytes(4));
            $this->bindStudentDevice($student2, $dev2);
            // Refresh teacher QR token since 30s elapsed
            $refreshRes = $this->asActor($teacher)->postJson(route('teacher.qr.refresh'), [
                'session_id' => $sessionId,
                'subject_code' => $subject->code,
            ])->assertOk();
            $freshQrToken = (string) $refreshRes->json('token');

            $checkIn2 = $this->completeFaceCheckIn($student2, $dev2, $freshQrToken, $this->createSampleFrames(90, 170, 140))
                ->assertOk()
                ->assertJsonPath('success', true);
            $attendance2Id = (int) $checkIn2->json('attendance_id');

            $clockins2 = $this->asActor($teacher)
                ->getJson(route('teacher.qr.clockins', ['session_id' => $sessionId]))
                ->assertOk()
                ->assertJsonPath('stats.clocked_in', 2);

            $checkedInOnly = collect($clockins2->json('clockins'))
                ->filter(fn (array $row) => $row['is_checked_in'])
                ->values();
            $this->assertCount(2, $checkedInOnly);
            $this->assertSame($student2->id, $checkedInOnly[0]['id'], 'Newest check-in (Student 2) must appear first');
            $this->assertSame($student1->id, $checkedInOnly[1]['id']);
            $this->assertTrue($checkedInOnly[0]['can_release']);
            $this->assertFalse($checkedInOnly[1]['can_release']);
            $this->assertTrue($checkedInOnly[1]['released']);
            $this->assertSame('completed', $checkedInOnly[1]['monitoring_status']);

            // 12. Duplicate scan by Student 1 -> prevented cleanly, count stays 2, single DB row
            $dupCheck = $this->completeFaceCheckIn($student1, $dev1, $freshQrToken, $this->createSampleFrames(190, 90, 90))
                ->assertOk()
                ->assertJsonPath('already_clocked_in', true);
            $this->assertSame((string) $attendance1Id, $dupCheck->json('attendance_id'));
            $this->assertSame(1, Attendance::where('user_id', $student1->id)->where('subject_code', 'IT305')->count());

            // 12b. Student 3 checked in via teacher manual override (no selfie) -> graceful initials fallback
            $this->asActor($teacher)->postJson(route('teacher.qr.override'), [
                'session_id' => $sessionId,
                'student_id' => $student3->id,
                'status' => 'Present',
            ])->assertOk()->assertJsonPath('success', true);

            $clockins3 = $this->asActor($teacher)
                ->getJson(route('teacher.qr.clockins', ['session_id' => $sessionId]))
                ->assertOk()
                ->assertJsonPath('stats.clocked_in', 3);
            $s3Row = collect($clockins3->json('clockins'))->firstWhere('id', $student3->id);
            $this->assertFalse($s3Row['has_captured_selfie']);
            $this->assertSame('initials', $s3Row['photo_source']);
            $this->assertNull($s3Row['selfie_url']);

            // 13. AUTHORIZED STUDENT ASSISTANT WORKFLOW (Shared Live Attendance Monitor)
            $assistantHtml = $this->asActor($assistant)
                ->get(route('student-assistant.sessions.show', $sessionId))
                ->assertOk()
                ->getContent();
            $this->assertStringContainsString('id="liveAttendanceMonitor"', $assistantHtml);
            $this->assertStringContainsString('data-role="assistant"', $assistantHtml);
            $this->assertStringContainsString('data-can-override="0"', $assistantHtml);
            $this->assertStringContainsString('data-lam-action="toggle-qr"', $assistantHtml);
            $this->assertStringContainsString('Show QR Code', $assistantHtml);
            $this->assertStringContainsString('data-lam-action="end-session"', $assistantHtml);
            $this->assertStringNotContainsString('data-lam-leaving-banner', $assistantHtml);
            $this->assertStringContainsString(route('student-assistant.sessions.clockins', $sessionId), $assistantHtml);

            // Assistant fetches live clockins -> receives real verified students + selfies
            $assistantClockins = $this->asActor($assistant)
                ->getJson(route('student-assistant.sessions.clockins', $sessionId))
                ->assertOk()
                ->assertJsonPath('stats.clocked_in', 3)
                ->assertJsonPath('session.subject_code', 'IT305');
            $assistantS1 = collect($assistantClockins->json('clockins'))->firstWhere('id', $student1->id);
            $this->assertNotContains(true, array_column($assistantClockins->json('clockins'), 'can_release'));
            $this->assertTrue($assistantS1['has_captured_selfie']);

            // Assistant streams Student 1's selfie during active session -> 200 JPEG
            $this->asActor($assistant)
                ->get($assistantS1['selfie_url'])
                ->assertOk()
                ->assertHeader('Content-Type', 'image/jpeg');

            // Assistant CANNOT end teacher's session or override status -> 403
            $this->asActor($assistant)->postJson(route('teacher.qr.stop'), [
                'session_id' => $sessionId,
                'subject_code' => $subject->code,
            ])->assertStatus(403);
            $this->asActor($assistant)->postJson(route('teacher.qr.override'), [
                'session_id' => $sessionId,
                'student_id' => $student1->id,
                'status' => 'Absent',
            ])->assertStatus(403);

            // Privacy & IDOR checks: unrelated student, unassigned teacher, and cross-session IDOR blocked
            $this->asActor($outsider)->getJson(route('student-assistant.sessions.clockins', $sessionId))->assertStatus(403);
            $this->asActor($outsider)->get($assistantS1['selfie_url'])->assertStatus(403);

            // An assistant with one phone opens the code from the class page and passes the same checks.
            $this->enrollFaceProfile($assistant);
            $this->bindStudentDevice($assistant, 'device-assistant-1');
            $ownUrl = $this->asActor($assistant)->post(route('student-assistant.sessions.check-in', $sessionId))->assertRedirect()->headers->get('Location');
            $this->completeFaceCheckIn($assistant, 'device-assistant-1', basename((string) parse_url($ownUrl, PHP_URL_PATH)), $this->createSampleFrames(120, 60, 200))
                ->assertOk()
                ->assertJsonPath('redirect', route('student-assistant.sessions.show', $sessionId));
            $own = Attendance::where('user_id', $assistant->id)->where('subject_code', 'IT305')->sole();
            $this->assertContains($own->status, ['Present', 'Late']);
            $own->forceDelete();
            $this->asActor($student2)->get($assistantS1['selfie_url'])->assertStatus(403);
            $this->asActor($otherTeacher)->get($assistantS1['selfie_url'])->assertStatus(403);

            // Cross-session IDOR: create unrelated session for same teacher and try fetching attendance1 under it -> 404
            $otherSubject = Subject::create([
                'name' => 'Other Subject',
                'code' => 'IT399',
                'instructor_id' => $teacher->id,
                'course' => 'BSIT',
                'year_level' => 3,
                'semester' => 1,
                'section' => '3B',
                'schedule_days' => $manilaNow->format('l'),
                'start_time' => '13:00:00',
                'end_time' => '14:30:00',
            ]);
            $otherSession = AttendanceSession::create([
                'subject_code' => $otherSubject->code,
                'token' => bin2hex(random_bytes(16)),
                'session_code' => '654321',
                'active' => true,
                'created_by' => $teacher->id,
                'expires_at' => $manilaNow->copy()->addMinutes(5),
                'session_ends_at' => $manilaNow->copy()->addHour(),
            ]);
            $this->asActor($teacher)
                ->get(route('attendance.selfie', ['session' => $otherSession->id, 'attendance' => $attendance1Id]))
                ->assertStatus(404);

            // 14. END SESSION: Teacher stops session -> new scans blocked, attendance + selfies preserved, State A restored
            $this->asActor($teacher)->postJson(route('teacher.qr.stop'), [
                'session_id' => $sessionId,
                'subject_code' => $subject->code,
            ])->assertOk()->assertJsonPath('success', true);

            $this->assertFalse((bool) AttendanceSession::findOrFail($sessionId)->active);
            $this->asActor($teacher)->postJson($releaseUrl, ['scope' => 'checked_in'])->assertUnprocessable();

            // Student 4 scan attempt after session ended -> rejected (422)
            $dev4 = 'device-student-4-' . bin2hex(random_bytes(4));
            $this->bindStudentDevice($student4, $dev4);
            $this->asActor($student4)
                ->withHeaders(['X-Device-Key' => $dev4])
                ->postJson(route('qr.verify.options'), [
                    'token' => $freshQrToken,
                    'biometric_method' => 'face',
                ])
                ->assertStatus(422);

            // All 3 checked-in Present records & both encrypted selfies remain intact (2 unmarked students finalized as Absent)
            $this->assertSame(3, Attendance::where('subject_code', 'IT305')->where('date', $manilaNow->toDateString())->where('status', 'Present')->count());
            $this->assertSame(2, Attendance::where('subject_code', 'IT305')->where('date', $manilaNow->toDateString())->where('status', 'Absent')->count());
            Storage::disk('local')->assertExists($attendance1->verification_selfie_path);
            Storage::disk('local')->assertExists(Attendance::findOrFail($attendance2Id)->verification_selfie_path);

            // Assistant access automatically expires once session is closed, while Teacher retains access to saved selfie
            $this->asActor($assistant)->getJson(route('student-assistant.sessions.clockins', $sessionId))->assertStatus(403);
            $this->asActor($assistant)->get($assistantS1['selfie_url'])->assertStatus(403);
            $this->asActor($teacher)->get($assistantS1['selfie_url'])->assertOk()->assertHeader('Content-Type', 'image/jpeg');

            // Reopening Teacher QR page returns cleanly to State A inactive screen
            $afterEndHtml = $this->asActor($teacher)
                ->get(route('teacher.qr', $subject->code))
                ->assertOk()
                ->getContent();
            $this->assertDoesNotMatchRegularExpression('/<div id="idleQrStage"[^>]*\bhidden\b/', $afterEndHtml);
            $this->assertMatchesRegularExpression('/<section id="liveAttendanceMonitor"[^>]*\bhidden\b/', $afterEndHtml);
        } finally {
            Carbon::setTestNow();
        }
    }
}
