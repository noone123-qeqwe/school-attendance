<?php

namespace Tests\Feature;

use App\Models\AcademicYear;
use App\Models\Announcement;
use App\Models\Attendance;
use App\Models\AttendanceCorrection;
use App\Models\AttendanceSession;
use App\Models\ClassSchedule;
use App\Models\ClassStudentAssistant;
use App\Models\Course;
use App\Models\Department;
use App\Models\Event;
use App\Models\ExcuseSubmission;
use App\Models\Notification;
use App\Models\Schedule;
use App\Models\Section;
use App\Models\Setting;
use App\Models\StudentAssistantAttendanceReport;
use App\Models\StudentNote;
use App\Models\Subject;
use App\Models\SubjectMaterial;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Full end-to-end simulation of the Student <-> Teacher lifecycle across all
 * real HTTP routes, middleware, policies, services, and database state:
 *
 *  Phase  1: Authentication, RBAC isolation, class materials & subject announcements
 *  Phase  2: Live geofenced QR session, biometric gate, device binding, anti-proxy,
 *            enrollment isolation, token rotation, on-time Present & Late check-ins
 *  Phase  3: Continuous presence verification (mid-class geofence monitoring)
 *  Phase  4: Student Assistant (Beadle) delegation, QR rotation & attendance reporting
 *  Phase  5: Session extension, timeline audit & session stop (auto-absent finalization)
 *  Phase  6: Attendance correction dispute flow (Student Bob -> Teacher approval)
 *  Phase  7: Excuse letter + private attachment RBAC + threaded comment + Teacher approval
 *  Phase  8: Manual classroom roll-call, status override, private notes & absence warning
 *  Phase  9: Shared calendar meeting scheduling, rescheduling & student calendar CSV export
 *  Phase 10: Teacher offline roster & idempotent offline attendance sync
 *  Phase 11: Final reconciled dashboards, attendance history & CSV/PDF report exports
 */
class StudentTeacherFullSimulationTest extends TestCase
{
    use RefreshDatabase;

    private const CLASSROOM_LAT = 14.5995;
    private const CLASSROOM_LNG = 120.9842;
    private const OUTSIDE_LAT = 14.6500; // ~5.6 km away
    private const OUTSIDE_LNG = 121.0200;

    /**
     * Switch the active HTTP actor with an isolated browser session so Laravel's
     * AuthenticateSession middleware does not carry over another user's password hash.
     */
    private function asActor(User $user): self
    {
        $this->flushSession();

        return $this->actingAs($user)->withSession(['device_usage' => [
            'mode' => 'personal', 'authenticated_at' => now()->timestamp,
            'last_activity' => now()->timestamp, 'prompt' => false, 'remember' => false,
        ]]);
    }

    private function seedAcademicEnvironment(): array
    {
        $academicYear = AcademicYear::create([
            'name' => now('Asia/Manila')->year . '-' . (now('Asia/Manila')->year + 1),
            'semester' => '1st Semester',
            'start_date' => now('Asia/Manila')->subMonths(3)->toDateString(),
            'end_date' => now('Asia/Manila')->addMonths(3)->toDateString(),
            'is_current' => true,
        ]);

        $department = Department::create([
            'name' => 'College of Computing Studies',
            'code' => 'CCS',
        ]);

        $course = Course::create([
            'department_id' => $department->id,
            'name' => 'BS Information Technology',
            'code' => 'BSIT',
        ]);

        $section = Section::create([
            'course_id' => $course->id,
            'academic_year_id' => $academicYear->id,
            'name' => 'BSIT-3A',
            'year_level' => 3,
        ]);

        $teacher = User::forceCreate([
            'name' => 'Prof. Elena Cruz',
            'email' => 'elena.cruz@gmail.com',
            'employee_id' => 'TCH-3001',
            'password' => Hash::make('TeacherPass#2026'),
            'role' => 'teacher',
            'is_active' => true,
            'must_change_password' => false,
        ]);

        $subject = Subject::create([
            'code' => 'IT-301',
            'name' => 'Systems Integration & Security',
            'year_level' => 3,
            'semester' => '1st Semester',
            'course' => $course->code,
            'units' => 3,
            'instructor' => $teacher->name,
            'instructor_id' => $teacher->id,
            'section' => $section->name,
        ]);

        // Schedule class starting right now (09:00 -> 11:00 Manila) on the simulated day
        $todayName = now('Asia/Manila')->format('l');
        $schedule = Schedule::create([
            'subject_id' => $subject->id,
            'day' => $todayName,
            'start_time' => '09:00:00',
            'end_time' => '11:00:00',
            'room' => 'CCS-Lab-301',
        ]);

        ClassSchedule::create([
            'subject_id' => $subject->id,
            'teacher_id' => $teacher->id,
            'section_id' => $section->id,
            'day_of_week' => $todayName,
            'start_time' => '09:00:00',
            'end_time' => '11:00:00',
            'room' => 'CCS-Lab-301',
        ]);

        $makeStudent = function (string $name, string $email, string $studentNo, bool $enroll) use ($course, $section, $subject): User {
            $student = User::forceCreate([
                'name' => $name,
                'email' => $email,
                'student_number' => $studentNo,
                'course' => $course->code,
                'year_level' => '3',
                'section' => $enroll ? $section->name : 'BSIT-3B',
                'password' => Hash::make('StudentPass#2026'),
                'role' => 'student',
                'is_active' => true,
                'must_change_password' => false,
                'student_registration_pending' => false,
            ]);

            if ($enroll) {
                $subject->enrolledStudents()->attach($student->id);
            }

            return $student;
        };

        $alice = $makeStudent('Alice Mendoza', 'alice.mendoza@gmail.com', '2026-3001', true);
        $bob   = $makeStudent('Bob Reyes', 'bob.reyes@gmail.com', '2026-3002', true);
        $cara  = $makeStudent('Cara Santos', 'cara.santos@gmail.com', '2026-3003', true);
        $dave  = $makeStudent('Dave Outsider', 'dave.outsider@gmail.com', '2026-9999', false);

        // Ensure key features & campus geofence settings are explicitly configured
        Setting::set('feature.gps_verification', '1');
        Setting::set('feature.student_assistant_qr', '1');
        Setting::set('feature.offline_attendance', '1');
        Setting::set('anti_proxy_device_check', '1');
        Setting::set('gps_radius', '50');
        Setting::set('late_threshold', '10');
        Setting::set('presence_grace_minutes', '5');
        Setting::set('require_biometric', '1');
        Setting::flushCache();

        return compact('academicYear', 'department', 'course', 'section', 'teacher', 'subject', 'schedule', 'alice', 'bob', 'cara', 'dave');
    }

    public function test_full_end_to_end_student_and_teacher_classroom_simulation(): void
    {
        Storage::fake('public');
        Storage::fake('local');
        config(['filesystems.private_uploads_disk' => 'local']);
        Cache::flush();

        // Freeze simulation clock at 09:02 AM Asia/Manila today (2 minutes into a 09:00-11:00 class)
        $classStartClock = Carbon::today('Asia/Manila')->setTime(9, 2, 0);
        Carbon::setTestNow($classStartClock);

        try {
            $env = $this->seedAcademicEnvironment();
            /** @var User $teacher */
            $teacher = $env['teacher'];
            /** @var Subject $subject */
            $subject = $env['subject'];
            /** @var User $alice */
            $alice = $env['alice'];
            /** @var User $bob */
            $bob = $env['bob'];
            /** @var User $cara */
            $cara = $env['cara'];
            /** @var User $dave */
            $dave = $env['dave'];

            $todayDate = now('Asia/Manila')->toDateString();

            // =========================================================================
            // PHASE 1: Login, RBAC Isolation, Course Materials & Subject Announcements
            // =========================================================================
            $this->post(route('login.submit'), [
                'identifier' => $teacher->email,
                'password' => 'TeacherPass#2026',
            ])->assertRedirect(route('teacher.dashboard'));
            $this->assertAuthenticatedAs($teacher);

            // Teacher cannot access student-only routes (redirects to teacher dashboard on web, 403 on JSON)
            $this->asActor($teacher)->get(route('home'))->assertRedirect(route('teacher.dashboard'));
            $this->asActor($teacher)->getJson(route('student.classes'))->assertStatus(403);

            // Student cannot access teacher-only routes (redirects to student home on web, 403 on JSON)
            $this->asActor($alice)->get(route('teacher.dashboard'))->assertRedirect(route('home'));
            $this->asActor($alice)->getJson(route('teacher.classroom.index'))->assertStatus(403);

            // Teacher accesses dashboard, subjects & classroom workspace
            $this->asActor($teacher)->get(route('teacher.dashboard'))->assertOk()->assertSee('IT-301');
            $this->asActor($teacher)->get(route('teacher.subjects'))->assertRedirect(route('teacher.classroom.index'));
            $this->asActor($teacher)->get(route('teacher.classroom.index'))->assertOk()->assertSee('Systems Integration & Security');
            $this->asActor($teacher)->get(route('teacher.classroom.show', $subject->code))->assertOk()->assertSee('Alice Mendoza');

            // Teacher uploads course material for IT-301
            $syllabus = UploadedFile::fake()->create('it301-week1-syllabus.pdf', 120, 'application/pdf');
            $this->asActor($teacher)
                ->post(route('teacher.materials.store', $subject->code), [
                    'title' => 'Week 1 Systems Security Syllabus',
                    'description' => 'Read chapters 1-2 before lab.',
                    'file' => $syllabus,
                ])
                ->assertRedirect();

            $material = SubjectMaterial::where('subject_id', $subject->id)->first();
            $this->assertNotNull($material);
            Storage::disk('public')->assertExists($material->file_path);

            // Teacher posts a subject-scoped announcement
            $this->asActor($teacher)
                ->post(route('teacher.announcements.store'), [
                    'title' => 'Lab Quiz Reminder',
                    'content' => 'Bring your school ID and charger for today\'s lab.',
                    'target_id' => $subject->id,
                ])
                ->assertRedirect();

            $this->assertDatabaseHas('announcements', [
                'title' => 'Lab Quiz Reminder',
                'target_audience' => 'Subject',
                'target_id' => $subject->id,
                'author_id' => $teacher->id,
            ]);

            // Enrolled student Alice sees her class, schedule & announcement; outsider Dave does NOT
            $this->asActor($alice)->get(route('home'))->assertOk()->assertSee('Lab Quiz Reminder');
            $this->asActor($alice)->get(route('student.classes'))->assertOk()->assertSee('IT-301')->assertSee('Systems Integration & Security');
            $this->asActor($alice)->get(route('student.schedule'))->assertOk()->assertSee('IT-301');
            $this->asActor($dave)->get(route('home'))->assertOk()->assertDontSee('Lab Quiz Reminder');

            // =========================================================================
            // PHASE 2: Live Geofenced QR Session, Device Binding, Anti-Proxy & Check-in
            // =========================================================================
            // Teacher loads QR cockpit and starts a live geofenced QR session
            $this->asActor($teacher)->get(route('teacher.qr', $subject->code))->assertOk();

            $startRes = $this->asActor($teacher)->postJson(route('teacher.qr.start'), [
                'subject_code' => $subject->code,
                'classroom_lat' => self::CLASSROOM_LAT,
                'classroom_lng' => self::CLASSROOM_LNG,
                'teacher_accuracy' => 8.5,
                'teacher_location_timestamp_ms' => now()->getTimestampMs(),
                'location_source' => 'device',
                'radius_meters' => 50,
                'grace_period_minutes' => 5,
            ])->assertOk()->assertJsonPath('success', true);

            $sessionId = (int) $startRes->json('session_id');
            $initialToken = (string) $startRes->json('token');
            $initialCode = (string) $startRes->json('session_code');
            $this->assertNotEmpty($initialToken);
            $this->assertSame(6, strlen($initialCode));

            $session = AttendanceSession::findOrFail($sessionId);

            // Bind distinct physical devices for Alice, Bob, Cara, and Dave
            $aliceDeviceKey = 'dev-alice-' . bin2hex(random_bytes(8));
            $bobDeviceKey   = 'dev-bob-' . bin2hex(random_bytes(8));
            $daveDeviceKey  = 'dev-dave-' . bin2hex(random_bytes(8));

            $this->asActor($alice)
                ->withHeaders(['X-Device-Key' => $aliceDeviceKey])
                ->postJson(route('device.bind'), ['password' => 'StudentPass#2026', 'device_key' => $aliceDeviceKey])
                ->assertOk()
                ->assertJsonPath('is_bound', true);

            $this->asActor($bob)
                ->withHeaders(['X-Device-Key' => $bobDeviceKey])
                ->postJson(route('device.bind'), ['password' => 'StudentPass#2026', 'device_key' => $bobDeviceKey])
                ->assertOk()
                ->assertJsonPath('is_bound', true);

            $this->asActor($dave)
                ->withHeaders(['X-Device-Key' => $daveDeviceKey])
                ->postJson(route('device.bind'), ['password' => 'StudentPass#2026', 'device_key' => $daveDeviceKey])
                ->assertOk()
                ->assertJsonPath('is_bound', true);

            // 2a. With default require_biometric=1, Alice's direct QR scan gates behind biometric verification URL
            $gatedScan = $this->asActor($alice)
                ->withHeaders(['X-Device-Key' => $aliceDeviceKey])
                ->postJson(route('qr.scan.direct'), [
                    'token' => $initialToken,
                    'latitude' => self::CLASSROOM_LAT,
                    'longitude' => self::CLASSROOM_LNG,
                    'accuracy' => 10,
                    'location_timestamp_ms' => now()->getTimestampMs(),
                ])
                ->assertOk()
                ->assertJsonPath('verification_required', true);

            $this->asActor($alice)
                ->get((string) $gatedScan->json('verification_url'))
                ->assertOk();

            // 2b. Switch to direct QR + GPS + device-bound mode (require_biometric=0) for full check-in lifecycle
            Setting::set('require_biometric', '0');
            Setting::flushCache();

            // Alice scans inside geofence on her bound device at 09:02 -> Present!
            $this->asActor($alice)
                ->withHeaders(['X-Device-Key' => $aliceDeviceKey])
                ->postJson(route('qr.scan.direct'), [
                    'token' => $initialToken,
                    'latitude' => self::CLASSROOM_LAT,
                    'longitude' => self::CLASSROOM_LNG,
                    'accuracy' => 9.5,
                    'location_timestamp_ms' => now()->getTimestampMs(),
                ])
                ->assertOk()
                ->assertJsonPath('success', true)
                ->assertJsonPath('status', 'Present');

            $aliceAttendance = Attendance::where('user_id', $alice->id)
                ->where('subject_code', $subject->code)
                ->where('date', $todayDate)
                ->firstOrFail();
            $this->assertSame('Present', $aliceAttendance->status);

            // Unenrolled student Dave scans the exact same live token -> rejected (not_enrolled)
            $this->asActor($dave)
                ->withHeaders(['X-Device-Key' => $daveDeviceKey])
                ->postJson(route('qr.scan.direct'), [
                    'token' => $initialToken,
                    'latitude' => self::CLASSROOM_LAT,
                    'longitude' => self::CLASSROOM_LNG,
                    'accuracy' => 10,
                    'location_timestamp_ms' => now()->getTimestampMs(),
                ])
                ->assertStatus(422)
                ->assertJsonPath('success', false);
            $this->assertDatabaseMissing('attendances', ['user_id' => $dave->id, 'subject_code' => $subject->code]);

            // Anti-proxy: Bob tries scanning using Alice's bound device key -> rejected (403 device_mismatch)
            $this->asActor($bob)
                ->withHeaders(['X-Device-Key' => $aliceDeviceKey])
                ->postJson(route('qr.scan.direct'), [
                    'token' => $initialToken,
                    'latitude' => self::CLASSROOM_LAT,
                    'longitude' => self::CLASSROOM_LNG,
                    'accuracy' => 10,
                    'location_timestamp_ms' => now()->getTimestampMs(),
                ])
                ->assertStatus(403)
                ->assertJsonPath('error_type', 'device_mismatch');

            // Geofence enforcement: Bob tries scanning from 5.6 km outside campus on his own device -> rejected (422)
            $this->asActor($bob)
                ->withHeaders(['X-Device-Key' => $bobDeviceKey])
                ->postJson(route('qr.scan.direct'), [
                    'token' => $initialToken,
                    'latitude' => self::OUTSIDE_LAT,
                    'longitude' => self::OUTSIDE_LNG,
                    'accuracy' => 10,
                    'location_timestamp_ms' => now()->getTimestampMs(),
                ])
                ->assertStatus(422)
                ->assertJsonPath('success', false);

            // Advance clock gradually while Alice's browser sends continuous presence heartbeats
            // (every 4 minutes, staying within the 5-minute grace period) until 09:15 AM (> 10-min late threshold)
            foreach ([4, 8, 12] as $offsetMinutes) {
                Carbon::setTestNow($classStartClock->copy()->addMinutes($offsetMinutes));
                $this->asActor($alice)
                    ->withHeaders(['X-Device-Key' => $aliceDeviceKey])
                    ->postJson(route('student.presence.verify'), [
                        'session_id' => $session->id,
                        'latitude' => self::CLASSROOM_LAT,
                        'longitude' => self::CLASSROOM_LNG,
                        'accuracy' => 8,
                        'location_timestamp_ms' => now()->getTimestampMs(),
                    ])
                    ->assertOk()
                    ->assertJsonPath('success', true);
            }

            // Now at 09:15 AM (15 mins after 09:00 start > 10-min late threshold)
            Carbon::setTestNow($classStartClock->copy()->addMinutes(13));

            // Teacher refreshes/rotates QR token & 6-digit code
            $refreshRes = $this->asActor($teacher)
                ->postJson(route('teacher.qr.refresh'), ['session_id' => $session->id])
                ->assertOk()
                ->assertJsonPath('success', true);

            $rotatedToken = (string) $refreshRes->json('token');
            $rotatedCode = (string) $refreshRes->json('session_code');
            $this->assertNotSame($initialToken, $rotatedToken);
            $this->assertNotEmpty($rotatedCode);

            // Bob arrives inside the classroom at 09:15 AM and checks in via rotated 6-digit code -> Late!
            $this->asActor($bob)
                ->withHeaders(['X-Device-Key' => $bobDeviceKey])
                ->postJson(route('qr.scan.direct'), [
                    'code' => $rotatedCode,
                    'latitude' => self::CLASSROOM_LAT + 0.00005, // ~5m inside geofence
                    'longitude' => self::CLASSROOM_LNG,
                    'accuracy' => 12,
                    'location_timestamp_ms' => now()->getTimestampMs(),
                ])
                ->assertOk()
                ->assertJsonPath('success', true)
                ->assertJsonPath('status', 'Late');

            $bobAttendance = Attendance::where('user_id', $bob->id)
                ->where('subject_code', $subject->code)
                ->where('date', $todayDate)
                ->firstOrFail();
            $this->assertSame('Late', $bobAttendance->status);

            // Teacher polls live clock-ins and sees both Alice (Present) and Bob (Late)
            $clockIns = $this->asActor($teacher)
                ->getJson(route('teacher.qr.clockins', ['session_id' => $session->id]))
                ->assertOk();
            $clockInsPayload = json_encode($clockIns->json());
            $this->assertStringContainsString('Alice Mendoza', (string) $clockInsPayload);
            $this->assertStringContainsString('Bob Reyes', (string) $clockInsPayload);

            // =========================================================================
            // PHASE 3: Continuous Presence Verification (Mid-Class Monitoring)
            // =========================================================================
            $activePresence = $this->asActor($alice)
                ->getJson(route('student.presence.active'))
                ->assertOk();
            $this->assertSame($session->id, (int) $activePresence->json('session_id'));

            $this->asActor($alice)
                ->withHeaders(['X-Device-Key' => $aliceDeviceKey])
                ->postJson(route('student.presence.verify'), [
                    'session_id' => $session->id,
                    'latitude' => self::CLASSROOM_LAT,
                    'longitude' => self::CLASSROOM_LNG,
                    'accuracy' => 8,
                    'location_timestamp_ms' => now()->getTimestampMs(),
                ])
                ->assertOk()
                ->assertJsonPath('success', true);

            // =========================================================================
            // PHASE 4: Student Assistant (Beadle) Delegation & Attendance Reporting
            // =========================================================================
            $this->asActor($teacher)
                ->post(route('teacher.classroom.assistants.store', $subject->code), [
                    'student_id' => $alice->id,
                    'starts_at' => $todayDate,
                    'expires_at' => now('Asia/Manila')->addDays(30)->toDateString(),
                    'can_submit_attendance' => false,
                ])
                ->assertRedirect()
                ->assertSessionHasNoErrors();

            $assignment = ClassStudentAssistant::where('subject_id', $subject->id)
                ->where('student_id', $alice->id)
                ->firstOrFail();
            $this->assertFalse((bool) $assignment->can_submit_attendance);

            // Teacher grants Alice permission to submit assistant attendance reports
            $this->asActor($teacher)
                ->patch(route('teacher.classroom.assistants.permissions', [$subject->code, $assignment->id]), [
                    'can_submit_attendance' => true,
                ])
                ->assertRedirect();
            $this->assertTrue((bool) $assignment->fresh()->can_submit_attendance);

            // Unassigned student Bob is forbidden from opening the student-assistant session
            $this->asActor($bob)
                ->get(route('student-assistant.sessions.show', $session->id))
                ->assertStatus(403);

            // Alice opens student-assistant portal, checks/generates signed QR, and submits a report for Cara
            $this->asActor($alice)->get(route('student-assistant.classes'))->assertOk()->assertSee('IT-301');
            $this->asActor($alice)->get(route('student-assistant.sessions.show', $session->id))->assertOk();
            $this->asActor($alice)->postJson(route('student-assistant.qr.generate', $session->id))->assertOk();
            $this->asActor($alice)->getJson(route('student-assistant.qr.status', $session->id))->assertOk();

            $this->asActor($alice)
                ->post(route('student-assistant.attendance-reports.store', $session->id), [
                    'student_id' => $cara->id,
                    'suggested_status' => 'present',
                    'reason' => 'Thought Cara was seated in the back row.',
                ])
                ->assertRedirect()
                ->assertSessionHasNoErrors();

            $assistantReport = StudentAssistantAttendanceReport::where('attendance_session_id', $session->id)
                ->where('student_id', $cara->id)
                ->firstOrFail();
            $this->assertSame('pending', $assistantReport->review_status);

            // Teacher reviews and dismisses the draft report (preferring official auto-absent on session stop)
            $this->asActor($teacher)
                ->get(route('teacher.classroom.assistant-attendance.index', $subject->code))
                ->assertOk()
                ->assertSee('Cara Santos');

            $this->asActor($teacher)
                ->patch(route('teacher.classroom.assistant-attendance.update', [$subject->code, $assistantReport->id]), [
                    'decision' => 'dismiss',
                ])
                ->assertRedirect();
            $this->assertSame('dismissed', $assistantReport->fresh()->review_status);

            // =========================================================================
            // PHASE 5: Session Extension, Timeline Audit & Stop (Auto-Absent Cara)
            // =========================================================================
            $this->asActor($teacher)
                ->postJson(route('teacher.qr.extend', $session->id), ['minutes' => 10])
                ->assertUnprocessable();
            // The class itself is given ten more minutes; now the session can follow.
            $subject->schedules()->update(['end_time' => '11:10:00']);
            $this->asActor($teacher)
                ->postJson(route('teacher.qr.extend', $session->id), ['minutes' => 10])
                ->assertOk();

            $this->asActor($teacher)
                ->getJson(route('teacher.qr.timeline', $session->id))
                ->assertOk();

            // Teacher stops the session -> Cara (who never checked in) is automatically marked Absent
            $this->asActor($teacher)
                ->postJson(route('teacher.qr.stop'), ['session_id' => $session->id])
                ->assertOk()
                ->assertJsonPath('success', true);

            $this->assertFalse((bool) $session->fresh()->active);

            $caraAttendance = Attendance::where('user_id', $cara->id)
                ->where('subject_code', $subject->code)
                ->where('date', $todayDate)
                ->firstOrFail();
            $this->assertSame('Absent', $caraAttendance->status);
            $this->assertFalse((bool) $caraAttendance->excused);

            // Teacher's Absent Report & Absence Summary show Cara
            $this->asActor($teacher)->get(route('teacher.absent'))->assertOk()->assertSee('Cara Santos');
            $this->asActor($teacher)->getJson(route('teacher.student.absences', $cara->id))->assertOk();

            // =========================================================================
            // PHASE 6: Attendance Correction Dispute (Student Bob -> Teacher Approval)
            // =========================================================================
            // Security check: Alice cannot submit a correction for Bob's attendance record
            $this->asActor($alice)
                ->postJson(route('corrections.store'), [
                    'attendance_id' => $bobAttendance->id,
                    'reason' => 'Unauthorized cross-student tamper attempt',
                ])
                ->assertStatus(403);

            // Bob checks his attendance records (redirects to unified calendar#attendance-records) & history JSON
            $this->asActor($bob)->get(route('attendance.records'))->assertRedirect(route('student.calendar') . '#attendance-records');
            $this->asActor($bob)->get(route('student.calendar'))->assertOk()->assertSee('IT-301');
            $this->asActor($bob)->getJson(route('attendance.history.data'))->assertOk()->assertSee('IT-301');

            $this->asActor($bob)
                ->postJson(route('corrections.store'), [
                    'attendance_id' => $bobAttendance->id,
                    'reason' => 'I was seated at 09:05 AM but my phone camera stalled.',
                ])
                ->assertOk()
                ->assertJsonPath('success', true);

            $correction = AttendanceCorrection::where('attendance_id', $bobAttendance->id)->firstOrFail();
            $this->assertSame('pending', $correction->status);

            // Teacher received correction_submitted notification
            $this->assertDatabaseHas('notifications', [
                'user_id' => $teacher->id,
                'type' => 'correction_submitted',
                'subject_code' => $subject->code,
            ]);

            // Teacher views corrections queue and approves Bob's Late -> Present correction
            $this->asActor($teacher)->get(route('teacher.corrections'))->assertOk()->assertSee('Bob Reyes');

            $this->asActor($teacher)
                ->post(route('teacher.corrections.update', $correction->id), [
                    'action' => 'approve',
                    'target_status' => 'Present',
                    'notes' => 'Confirmed in classroom seating chart.',
                ])
                ->assertRedirect();

            $this->assertSame('approved', $correction->fresh()->status);
            $this->assertSame('Present', $bobAttendance->fresh()->status);

            // =========================================================================
            // PHASE 7: Excuse Letter + Private Attachment RBAC + Comment + Approval
            // =========================================================================
            // Cara views excuse form for her Absent record and submits a medical certificate
            $this->asActor($cara)->get(route('excuses.create', $caraAttendance->id))->assertOk();

            $medCert = UploadedFile::fake()->image('cara-medical-cert.png', 400, 300);
            $this->asActor($cara)
                ->post(route('excuses.store'), [
                    'attendance_id' => $caraAttendance->id,
                    'reason' => 'Medical Emergency',
                    'description' => 'Clinic visit for acute fever; certificate attached.',
                    'attachments' => [$medCert],
                ])
                ->assertRedirect();

            $excuse = ExcuseSubmission::where('attendance_id', $caraAttendance->id)
                ->where('user_id', $cara->id)
                ->firstOrFail();
            $this->assertSame('pending', $excuse->status);
            $this->assertNotEmpty($excuse->attachments);

            // Private attachment RBAC: Cara and Teacher can view; Alice and Dave get 403; public /storage gets 404
            $this->asActor($cara)->get(route('excuse-attachments.show', [$excuse->id, 0]))->assertOk();
            $this->asActor($teacher)->get(route('excuse-attachments.show', [$excuse->id, 0]))->assertOk();
            $this->asActor($alice)->get(route('excuse-attachments.show', [$excuse->id, 0]))->assertStatus(403);
            $this->asActor($dave)->get(route('excuse-attachments.show', [$excuse->id, 0]))->assertStatus(403);
            $this->asActor($dave)->get('/storage/' . ltrim((string) $excuse->attachments[0], '/'))->assertStatus(404);

            // Teacher reviews excuse detail, posts comment, and approves excuse
            $this->asActor($teacher)->get(route('teacher.excuse.reviews'))->assertOk()->assertSee('Cara Santos');
            $this->asActor($teacher)->get(route('teacher.excuse.detail', $excuse->id))->assertOk()->assertSee('Medical Emergency');

            $this->asActor($teacher)
                ->post(route('teacher.excuse.comment', $excuse->id), [
                    'body' => 'Received your clinic certificate. Get well soon!',
                ])
                ->assertRedirect();

            $this->asActor($teacher)
                ->postJson(route('teacher.excuse.approve', $excuse->id), [
                    'admin_notes' => 'Verified clinic receipt.',
                    'status_override' => 'Excused',
                ])
                ->assertOk()
                ->assertJsonPath('success', true);

            $this->assertSame('approved', $excuse->fresh()->status);
            $this->assertTrue((bool) $caraAttendance->fresh()->excused);
            $this->assertDatabaseHas('notifications', [
                'user_id' => $cara->id,
                'type' => 'excuse_approved',
                'subject_code' => $subject->code,
            ]);

            // Cara sees approved excuse & teacher comment on her Excuses page
            $this->asActor($cara)
                ->get(route('excuses'))
                ->assertOk()
                ->assertSee('Medical Emergency');

            // =========================================================================
            // PHASE 8: Manual Classroom Roll-Call, Override, Student Note & Warning
            // =========================================================================
            $day2Date = $classStartClock->copy()->subDays(2)->toDateString();

            // Teacher records manual attendance for Day 2
            $this->asActor($teacher)
                ->post(route('teacher.classroom.attendance.store', $subject->code), [
                    'date' => $day2Date,
                    'attendance' => [
                        $alice->id => 'Present',
                        $bob->id => 'Present',
                        $cara->id => 'Absent',
                    ],
                ])
                ->assertRedirect();

            $caraDay2 = Attendance::where('user_id', $cara->id)
                ->where('subject_code', $subject->code)
                ->where('date', $day2Date)
                ->firstOrFail();
            $this->assertSame('Absent', $caraDay2->status);

            // Security check: Teacher cannot submit attendance for unenrolled student Dave
            $this->asActor($teacher)
                ->post(route('teacher.classroom.attendance.store', $subject->code), [
                    'date' => $day2Date,
                    'attendance' => [
                        $dave->id => 'Present',
                    ],
                ])
                ->assertStatus(403);

            // Teacher overrides Cara's Day 2 status from Absent -> Late
            $this->asActor($teacher)
                ->postJson(route('teacher.attendance.override', $caraDay2->id), [
                    'status' => 'Late',
                    'reason' => 'Checked lab logbook',
                ])
                ->assertOk();
            $this->assertSame('Late', $caraDay2->fresh()->status);

            // Teacher adds a private advisor note on Cara and verifies it appears on teacher's student detail page
            $this->asActor($teacher)
                ->post(route('teacher.notes.store'), [
                    'student_id' => $cara->id,
                    'note' => 'Follow up on lab exercise #2 makeup schedule.',
                ])
                ->assertRedirect();

            $this->assertDatabaseHas('student_notes', [
                'teacher_id' => $teacher->id,
                'student_id' => $cara->id,
            ]);
            $this->asActor($teacher)
                ->get(route('teacher.student', $cara->id))
                ->assertOk()
                ->assertSee('Follow up on lab exercise #2 makeup schedule.');

            // Teacher sends an official absence warning to Cara
            $this->asActor($teacher)
                ->post(route('teacher.student.warn', $cara->id), [
                    'subject_code' => $subject->code,
                    'type' => 'custom',
                    'message' => 'Please review the attendance policy and keep up with lab sessions.',
                ])
                ->assertRedirect();

            $warningNotification = Notification::where('user_id', $cara->id)
                ->where('type', 'custom')
                ->latest('id')
                ->firstOrFail();

            // Cara reads & archives her notification and polls live notification count
            $this->asActor($cara)->get(route('notifications'))->assertOk()->assertSee('keep up with lab sessions');
            $this->asActor($cara)->getJson(route('notifications.poll'))->assertOk();
            $this->asActor($cara)->postJson(route('notifications.markRead', $warningNotification->id))->assertOk();
            $this->assertTrue((bool) $warningNotification->fresh()->is_read);
            $this->asActor($cara)->post(route('notifications.archive', $warningNotification->id))->assertRedirect();

            // =========================================================================
            // PHASE 9: Shared Calendar Meeting, Reschedule & Student CSV Export
            // =========================================================================
            $meetingDate = now('Asia/Manila')->addDays(2)->toDateString();
            $this->asActor($teacher)
                ->postJson(route('teacher.calendar.meetings.store'), [
                    'name' => 'IT-301 Midterm Consultation',
                    'description' => 'One-on-one project architecture review.',
                    'date' => $meetingDate,
                    'start_time' => '14:00',
                    'end_time' => '15:00',
                    'location' => 'CCS Faculty Room 204',
                    'attendee_ids' => [$alice->id],
                ])
                ->assertSuccessful();

            $meetingEvent = Event::where('name', 'IT-301 Midterm Consultation')->firstOrFail();

            // Teacher reschedules meeting -> attendee Alice sees updated schedule
            $this->asActor($teacher)
                ->putJson(route('teacher.calendar.reschedule', $meetingEvent->id), [
                    'date' => $meetingDate,
                    'start_time' => '15:00',
                    'end_time' => '16:00',
                    'location' => 'CCS Lab 302',
                    'reschedule_reason' => 'Faculty assembly overlap.',
                ])
                ->assertOk();

            $this->asActor($teacher)->get(route('teacher.calendar'))->assertOk();
            $this->asActor($teacher)->getJson(route('teacher.calendar.data'))->assertOk();

            // Student Alice sees calendar (with rescheduled consultation meeting), invitee search & CSV export
            $this->asActor($alice)->get(route('student.calendar'))->assertOk();
            $this->asActor($alice)->getJson(route('student.calendar.data'))->assertOk()->assertSee('IT-301 Midterm Consultation');
            $this->asActor($alice)->get(route('student.attendance.calendar'))->assertRedirect(route('student.calendar'));
            $this->asActor($alice)->getJson(route('student.calendar.search-invitees', ['q' => 'Elena']))->assertOk()->assertSee('Prof. Elena Cruz');
            $this->asActor($alice)->get(route('student.calendar.export-csv'))->assertOk();

            // =========================================================================
            // PHASE 10: Teacher Offline Roster & Idempotent Offline Attendance Sync
            // =========================================================================
            $day3Date = $classStartClock->copy()->subDays(4)->toDateString();

            $this->asActor($teacher)
                ->getJson(route('teacher.offline.roster'))
                ->assertOk();

            $offlineBatch = [
                'records' => [
                    [
                        'local_id' => 'offline-1',
                        'subject_code' => $subject->code,
                        'user_id' => $alice->id,
                        'status' => 'Present',
                        'date' => $day3Date,
                        'time' => '09:01:00',
                    ],
                    [
                        'local_id' => 'offline-2',
                        'subject_code' => $subject->code,
                        'user_id' => $bob->id,
                        'status' => 'Absent',
                        'date' => $day3Date,
                        'time' => '09:30:00',
                    ],
                    // Unenrolled student Dave must be rejected cleanly inside batch
                    [
                        'local_id' => 'offline-3',
                        'subject_code' => $subject->code,
                        'user_id' => $dave->id,
                        'status' => 'Present',
                        'date' => $day3Date,
                    ],
                ],
            ];

            $sync1 = $this->asActor($teacher)
                ->postJson(route('teacher.offline.sync'), $offlineBatch)
                ->assertOk()
                ->assertJsonPath('success', true);
            $this->assertCount(2, (array) $sync1->json('synced'));
            $this->assertCount(1, (array) $sync1->json('failed'));

            // Replaying the same batch must NOT create duplicate attendance rows
            $this->asActor($teacher)
                ->postJson(route('teacher.offline.sync'), $offlineBatch)
                ->assertOk();

            $this->assertSame(
                1,
                Attendance::where('user_id', $alice->id)
                    ->where('subject_code', $subject->code)
                    ->where('date', $day3Date)
                    ->count()
            );

            // =========================================================================
            // PHASE 11: Final Reconciled Dashboards, Reports & CSV Exports
            // =========================================================================
            // Verify ground-truth reconciled database totals for all 3 enrolled students across 3 class days:
            //   Alice: Day1 Present (QR) + Day2 Present (Manual) + Day3 Present (Offline) = 3 Present
            //   Bob:   Day1 Present (QR Late -> Correction Approved) + Day2 Present (Manual) + Day3 Absent (Offline) = 2 Present, 1 Absent
            //   Cara:  Day1 Excused (Auto-Absent -> Excuse Approved) + Day2 Late (Manual -> Override) = 1 Excused, 1 Late
            $this->assertSame(3, Attendance::where('user_id', $alice->id)->where('status', 'Present')->count());
            $this->assertSame(2, Attendance::where('user_id', $bob->id)->where('status', 'Present')->count());
            $this->assertSame(1, Attendance::where('user_id', $bob->id)->where('status', 'Absent')->count());
            $this->assertSame(1, Attendance::where('user_id', $cara->id)->where('excused', true)->count());
            $this->assertSame(1, Attendance::where('user_id', $cara->id)->where('status', 'Late')->count());

            // Teacher dashboards, unified classroom records tab, student directory, reports & CSV exports all render cleanly
            $this->asActor($teacher)->get(route('teacher.dashboard'))->assertOk();
            $this->asActor($teacher)->get(route('teacher.attendance', ['subject' => $subject->code]))
                ->assertRedirect(route('teacher.classroom.show', ['subjectCode' => $subject->code, 'tab' => 'records']));
            $this->asActor($teacher)->get(route('teacher.classroom.show', ['subjectCode' => $subject->code, 'tab' => 'records']))
                ->assertOk()
                ->assertSee('Alice Mendoza')
                ->assertSee('Bob Reyes');
            $this->asActor($teacher)->get(route('teacher.students'))->assertOk()->assertSee('Cara Santos');
            $this->asActor($teacher)->get(route('teacher.reports'))->assertOk();
            $attendanceCsv = $this->asActor($teacher)->get(route('teacher.attendance.csv'))->assertOk();
            $this->assertStringContainsString('Alice Mendoza', $attendanceCsv->streamedContent());
            $this->asActor($teacher)->get(route('teacher.reports.csv'))->assertOk();
            $studentsCsv = $this->asActor($teacher)->get(route('teacher.students.csv'))->assertOk();
            $this->assertStringContainsString('Cara Santos', $studentsCsv->streamedContent());

            // Every enrolled student's portal renders cleanly with reconciled data
            foreach ([$alice, $bob, $cara] as $student) {
                $this->asActor($student)->get(route('home'))->assertOk();
                $this->asActor($student)->get(route('attendance.records'))->assertRedirect(route('student.calendar') . '#attendance-records');
                $this->asActor($student)->get(route('student.calendar'))->assertOk();
                $this->asActor($student)->get(route('student.classes'))->assertOk();
                $this->asActor($student)->get(route('profile'))->assertOk();
            }
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_continuous_presence_escape_detection_and_live_teacher_qr_override(): void
    {
        Cache::flush();
        $clock = Carbon::today('Asia/Manila')->setTime(9, 2, 0);
        Carbon::setTestNow($clock);

        try {
            $env = $this->seedAcademicEnvironment();
            /** @var User $teacher */
            $teacher = $env['teacher'];
            /** @var Subject $subject */
            $subject = $env['subject'];
            /** @var User $alice */
            $alice = $env['alice'];

            Setting::set('require_biometric', '0');
            Setting::flushCache();

            $startRes = $this->asActor($teacher)->postJson(route('teacher.qr.start'), [
                'subject_code' => $subject->code,
                'classroom_lat' => self::CLASSROOM_LAT,
                'classroom_lng' => self::CLASSROOM_LNG,
                'teacher_accuracy' => 8,
                'teacher_location_timestamp_ms' => now()->getTimestampMs(),
                'location_source' => 'device',
                'radius_meters' => 50,
                'grace_period_minutes' => 5,
            ])->assertOk();

            $sessionId = (int) $startRes->json('session_id');
            $token = (string) $startRes->json('token');

            $aliceDeviceKey = 'dev-escape-' . bin2hex(random_bytes(8));
            $this->asActor($alice)
                ->withHeaders(['X-Device-Key' => $aliceDeviceKey])
                ->postJson(route('device.bind'), ['password' => 'StudentPass#2026', 'device_key' => $aliceDeviceKey])
                ->assertOk();

            $this->asActor($alice)
                ->withHeaders(['X-Device-Key' => $aliceDeviceKey])
                ->postJson(route('qr.scan.direct'), [
                    'token' => $token,
                    'latitude' => self::CLASSROOM_LAT,
                    'longitude' => self::CLASSROOM_LNG,
                    'accuracy' => 9,
                    'location_timestamp_ms' => now()->getTimestampMs(),
                ])
                ->assertOk()
                ->assertJsonPath('status', 'Present');

            // Student blocks location, then 7 more minutes pass (> 5 min grace period)
            Carbon::setTestNow($clock->copy()->addMinute());
            $this->asActor($alice)->withHeaders(['X-Device-Key' => $aliceDeviceKey])
                ->postJson(route('student.presence.verify'), ['session_id' => $sessionId, 'error_code' => 'permission_denied'])
                ->assertOk()->assertJsonPath('monitoring_status', 'warning');
            Carbon::setTestNow($clock->copy()->addMinutes(8));

            $this->asActor($teacher)
                ->getJson(route('teacher.qr.clockins', ['session_id' => $sessionId]))
                ->assertOk();

            $attendance = Attendance::where('user_id', $alice->id)
                ->where('subject_code', $subject->code)
                ->where('date', now('Asia/Manila')->toDateString())
                ->firstOrFail();
            $this->assertSame('Escaped', $attendance->status);

            // Teacher verifies student is still in room and overrides live status back to Present
            $this->asActor($teacher)
                ->postJson(route('teacher.qr.override'), [
                    'session_id' => $sessionId,
                    'student_id' => $alice->id,
                    'status' => 'Present',
                ])
                ->assertOk()
                ->assertJsonPath('success', true);

            $this->assertSame('Present', $attendance->fresh()->status);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_rule_exists_boolean_validation_allows_active_approved_students_across_admin_flows(): void
    {
        $env = $this->seedAcademicEnvironment();
        /** @var Subject $subject */
        $subject = $env['subject'];
        /** @var User $dave */
        $dave = $env['dave']; // active, student_registration_pending = false

        $admin = User::forceCreate([
            'name' => 'Sim Super Admin',
            'email' => 'sim.admin@gmail.com',
            'password' => Hash::make('AdminPass#2026'),
            'role' => 'admin',
            'admin_sub_role' => 'super_admin',
            'is_active' => true,
            'must_change_password' => false,
        ]);

        $parent = User::forceCreate([
            'name' => 'Sim Guardian',
            'email' => 'sim.guardian@gmail.com',
            'password' => Hash::make('ParentPass#2026'),
            'role' => 'parent',
            'is_active' => true,
            'must_change_password' => false,
        ]);

        $adminSession = [
            'admin_2fa_verified' => true,
            'admin_2fa_verified_at' => now()->timestamp,
            'admin_2fa_user_id' => $admin->id,
        ];

        // 1. Admin can enroll an active, approved student (Rule::exists boolean closure)
        $this->asActor($admin)
            ->withSession($adminSession)
            ->post(route('admin.enrollments.store', $subject->id), [
                'student_id' => $dave->id,
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();
        $this->assertTrue($subject->enrolledStudents()->where('users.id', $dave->id)->exists());

        // 2. Admin can link a parent to an active, approved student
        $this->asActor($admin)
            ->withSession($adminSession)
            ->post(route('admin.parents.link_student', $parent->id), [
                'student_id' => $dave->id,
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();
        $this->assertTrue($parent->children()->where('users.id', $dave->id)->exists());

        // 3. Admin can bulk print QR codes for active, approved students
        $this->asActor($admin)
            ->withSession($adminSession)
            ->post(route('admin.qr.bulk-print'), [
                'student_ids' => [$dave->id],
            ])
            ->assertOk();
    }
}
