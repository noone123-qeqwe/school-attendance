<?php

namespace Tests\Feature;

use App\Models\AcademicYear;
use App\Models\Attendance;
use App\Models\AttendanceCorrection;
use App\Models\AttendanceSession;
use App\Models\ClassSchedule;
use App\Models\ClassStudentAssistant;
use App\Models\Course;
use App\Models\Department;
use App\Models\Event;
use App\Models\ExcuseSubmission;
use App\Models\Holiday;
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
 * Round 2 deep end-to-end simulation between Students and Teachers:
 *   1. Teacher live override, Student Assistant approval & manual attendance MUST NOT
 *      be auto-flipped back to Escaped by continuous presence monitoring.
 *   2. Teacher excuseAttendance on an Escaped record cleans up escaped_at/status/monitoring_status.
 *   3. Teacher markAllPresent preserves existing verified QR check-ins and filters students only.
 *   4. Bulk excuse approve/reject, single excuse reject, double-review 409 lock, and Student general excuses.
 *   5. Signed Assistant QR lifecycle (generate, rotate, replace) + Teacher emergency QR + Assistant replace/revoke.
 *   6. Teacher live session location update + Student manual GPS check-in (/attendance/store) + holiday block + window lockout.
 *   7. Student & Teacher profile, settings, preferences, materials delete, subject CRUD + code-change lock, faculty excuse.
 *   8. All Student & Teacher PDF, Excel (XLSX), and preview exports + dashboard calendar JSON + Student meeting creation.
 *   9. Cross-teacher isolation (Teacher B cannot tamper with Teacher A's class, QR, excuses, corrections, notes, or materials).
 */
class StudentTeacherDeepSimulationTest extends TestCase
{
    use RefreshDatabase;

    private const CLASSROOM_LAT = 14.5995;
    private const CLASSROOM_LNG = 120.9842;

    private function asActor(User $user): self
    {
        $this->flushSession();

        return $this->actingAs($user)->withSession(['device_usage' => [
            'mode' => 'personal', 'authenticated_at' => now()->timestamp,
            'last_activity' => now()->timestamp, 'prompt' => false, 'remember' => false,
        ]]);
    }

    private function seedTwoTeacherCampus(): array
    {
        $academicYear = AcademicYear::create([
            'name' => now('Asia/Manila')->year . '-' . (now('Asia/Manila')->year + 1),
            'semester' => '1st Semester',
            'start_date' => now('Asia/Manila')->subMonths(3)->toDateString(),
            'end_date' => now('Asia/Manila')->addMonths(3)->toDateString(),
            'is_current' => true,
        ]);

        $dept = Department::create(['name' => 'Computing', 'code' => 'CCS']);
        $course = Course::create(['department_id' => $dept->id, 'name' => 'BSIT', 'code' => 'BSIT']);
        $section = Section::create([
            'course_id' => $course->id,
            'academic_year_id' => $academicYear->id,
            'name' => 'BSIT-4A',
            'year_level' => 4,
        ]);

        $teacherA = User::forceCreate([
            'name' => 'Prof. Clara Diaz',
            'email' => 'clara.diaz@gmail.com',
            'employee_id' => 'TCH-4001',
            'password' => Hash::make('TeacherPass#2026'),
            'role' => 'teacher',
            'is_active' => true,
            'must_change_password' => false,
        ]);

        $teacherB = User::forceCreate([
            'name' => 'Prof. Marco Tan',
            'email' => 'marco.tan@gmail.com',
            'employee_id' => 'TCH-4002',
            'password' => Hash::make('TeacherPass#2026'),
            'role' => 'teacher',
            'is_active' => true,
            'must_change_password' => false,
        ]);

        $subjectA = Subject::create([
            'code' => 'IT-401',
            'name' => 'Capstone Project 2',
            'year_level' => 4,
            'semester' => '1st Semester',
            'course' => $course->code,
            'units' => 3,
            'instructor' => $teacherA->name,
            'instructor_id' => $teacherA->id,
            'section' => $section->name,
        ]);

        $todayName = now('Asia/Manila')->format('l');
        Schedule::create([
            'subject_id' => $subjectA->id,
            'day' => $todayName,
            'start_time' => '09:00:00',
            'end_time' => '11:00:00',
            'room' => 'CCS-401',
        ]);
        ClassSchedule::create([
            'subject_id' => $subjectA->id,
            'teacher_id' => $teacherA->id,
            'section_id' => $section->id,
            'day_of_week' => $todayName,
            'start_time' => '09:00:00',
            'end_time' => '11:00:00',
            'room' => 'CCS-401',
        ]);

        $makeStudent = function (string $name, string $email, string $no) use ($course, $section, $subjectA): User {
            $student = User::forceCreate([
                'name' => $name,
                'email' => $email,
                'student_number' => $no,
                'course' => $course->code,
                'year_level' => '4',
                'section' => $section->name,
                'password' => Hash::make('StudentPass#2026'),
                'role' => 'student',
                'is_active' => true,
                'must_change_password' => false,
                'student_registration_pending' => false,
            ]);
            $subjectA->enrolledStudents()->attach($student->id);
            return $student;
        };

        $s1 = $makeStudent('Nora Lim', 'nora.lim@gmail.com', '2026-4001');
        $s2 = $makeStudent('Owen Cruz', 'owen.cruz@gmail.com', '2026-4002');
        $s3 = $makeStudent('Pia Gomez', 'pia.gomez@gmail.com', '2026-4003');

        Setting::set('feature.gps_verification', '1');
        Setting::set('feature.student_assistant_qr', '1');
        Setting::set('feature.offline_attendance', '1');
        Setting::set('anti_proxy_device_check', '1');
        Setting::set('gps_radius', '50');
        Setting::set('late_threshold', '10');
        Setting::set('absent_threshold', '45');
        Setting::set('presence_grace_minutes', '5');
        Setting::set('require_biometric', '0');
        Setting::flushCache();

        return compact('academicYear', 'course', 'section', 'teacherA', 'teacherB', 'subjectA', 's1', 's2', 's3');
    }

    public function test_teacher_override_assistant_approval_and_manual_rollcall_survive_continuous_presence_polls(): void
    {
        Cache::flush();
        $clock = Carbon::today('Asia/Manila')->setTime(9, 2, 0);
        Carbon::setTestNow($clock);

        try {
            $env = $this->seedTwoTeacherCampus();
            /** @var User $teacherA */
            $teacherA = $env['teacherA'];
            /** @var Subject $subjectA */
            $subjectA = $env['subjectA'];
            /** @var User $s1 */
            $s1 = $env['s1'];
            /** @var User $s2 */
            $s2 = $env['s2'];
            /** @var User $s3 */
            $s3 = $env['s3'];

            $todayDate = now('Asia/Manila')->toDateString();

            $startRes = $this->asActor($teacherA)->postJson(route('teacher.qr.start'), [
                'subject_code' => $subjectA->code,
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

            // s1 checks in via QR, then blocks location and gets marked Escaped, then Teacher overrides s1 back to Present
            $s1Dev = 'dev-s1-' . bin2hex(random_bytes(6));
            $this->asActor($s1)->withHeaders(['X-Device-Key' => $s1Dev])->postJson(route('device.bind'), ['password' => 'StudentPass#2026', 'device_key' => $s1Dev])->assertOk();
            $this->asActor($s1)->withHeaders(['X-Device-Key' => $s1Dev])->postJson(route('qr.scan.direct'), [
                'token' => $token,
                'latitude' => self::CLASSROOM_LAT,
                'longitude' => self::CLASSROOM_LNG,
                'accuracy' => 9,
                'location_timestamp_ms' => now()->getTimestampMs(),
            ])->assertOk()->assertJsonPath('status', 'Present');

            // Appoint s1 as Student Assistant with attendance-report permission
            $this->asActor($teacherA)->post(route('teacher.classroom.assistants.store', $subjectA->code), [
                'student_id' => $s1->id,
                'starts_at' => $todayDate,
                'expires_at' => now('Asia/Manila')->addDays(15)->toDateString(),
                'can_submit_attendance' => true,
            ])->assertRedirect()->assertSessionHasNoErrors();

            // s1 blocks location, then 6 more minutes pass (> 5-min grace) -> Escaped on poll
            Carbon::setTestNow($clock->copy()->addMinute());
            $this->asActor($s1)->withHeaders(['X-Device-Key' => $s1Dev])->postJson(route('student.presence.verify'), [
                'session_id' => $sessionId, 'error_code' => 'permission_denied',
            ])->assertOk()->assertJsonPath('monitoring_status', 'warning');
            Carbon::setTestNow($clock->copy()->addMinutes(7));
            $this->asActor($teacherA)->getJson(route('teacher.qr.clockins', ['session_id' => $sessionId]))->assertOk();

            $s1Att = Attendance::where('user_id', $s1->id)->where('date', $todayDate)->firstOrFail();
            $this->assertSame('Escaped', $s1Att->status);

            // Teacher manually overrides s1 back to Present
            $this->asActor($teacherA)->postJson(route('teacher.qr.override'), [
                'session_id' => $sessionId,
                'student_id' => $s1->id,
                'status' => 'Present',
            ])->assertOk()->assertJsonPath('status', 'Present');

            // s1 (as Student Assistant) submits an attendance report for s2 (whose phone has no battery), and Teacher APPROVES it
            $this->asActor($s1)->post(route('student-assistant.attendance-reports.store', $sessionId), [
                'student_id' => $s2->id,
                'suggested_status' => 'present',
                'reason' => 'Physically present in lab without phone.',
            ])->assertRedirect()->assertSessionHasNoErrors();

            $report = StudentAssistantAttendanceReport::where('attendance_session_id', $sessionId)
                ->where('student_id', $s2->id)
                ->firstOrFail();

            $this->asActor($teacherA)
                ->patch(route('teacher.classroom.assistant-attendance.update', [$subjectA->code, $report->id]), [
                    'decision' => 'approve',
                ])
                ->assertRedirect()
                ->assertSessionHasNoErrors();

            // Teacher also records s3 manually via classroom attendance form
            $this->asActor($teacherA)->post(route('teacher.classroom.attendance.store', $subjectA->code), [
                'date' => $todayDate,
                'attendance' => [
                    $s3->id => 'Late',
                ],
            ])->assertRedirect();

            // Advance ANOTHER 10 minutes (> 5-min grace period!) and poll BOTH teacher clockins & student active presence
            Carbon::setTestNow($clock->copy()->addMinutes(17));

            $clockins = $this->asActor($teacherA)
                ->getJson(route('teacher.qr.clockins', ['session_id' => $sessionId]))
                ->assertOk();
            $this->assertSame(0, (int) $clockins->json('stats.escaped'), 'Teacher-verified students must never be auto-flipped to Escaped');

            // All three teacher-verified students (s1 override, s2 assistant-approved, s3 manual) MUST remain Present/Late!
            $this->assertSame('Present', Attendance::where('user_id', $s1->id)->where('date', $todayDate)->value('status'));
            $this->assertSame('Present', Attendance::where('user_id', $s2->id)->where('date', $todayDate)->value('status'));
            $this->assertSame('Late', Attendance::where('user_id', $s3->id)->where('date', $todayDate)->value('status'));

            // Student active-presence poll MUST NOT flip any of them to Escaped either
            $this->asActor($s1)->getJson(route('student.presence.active'))->assertOk();
            $this->asActor($s2)->getJson(route('student.presence.active'))->assertOk();
            $this->asActor($s3)->getJson(route('student.presence.active'))->assertOk();

            $this->assertSame('Present', Attendance::where('user_id', $s1->id)->where('date', $todayDate)->value('status'));
            $this->assertSame('Present', Attendance::where('user_id', $s2->id)->where('date', $todayDate)->value('status'));
            $this->assertSame('Late', Attendance::where('user_id', $s3->id)->where('date', $todayDate)->value('status'));
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_excuse_attendance_cleanup_mark_all_present_preservation_and_bulk_excuse_workflows(): void
    {
        Storage::fake('local');
        config(['filesystems.private_uploads_disk' => 'local']);
        Cache::flush();

        $clock = Carbon::today('Asia/Manila')->setTime(9, 5, 0);
        Carbon::setTestNow($clock);

        try {
            $env = $this->seedTwoTeacherCampus();
            /** @var User $teacherA */
            $teacherA = $env['teacherA'];
            /** @var User $teacherB */
            $teacherB = $env['teacherB'];
            /** @var Subject $subjectA */
            $subjectA = $env['subjectA'];
            /** @var User $s1 */
            $s1 = $env['s1'];
            /** @var User $s2 */
            $s2 = $env['s2'];
            /** @var User $s3 */
            $s3 = $env['s3'];

            $day1 = $clock->copy()->subDays(3)->toDateString();
            $day2 = $clock->copy()->subDays(2)->toDateString();
            $day3 = $clock->copy()->subDays(1)->toDateString();

            // 1. excusing an Escaped record cleans up escaped_at, outside_since, monitoring_status, and status
            $escapedAtt = Attendance::create([
                'user_id' => $s1->id,
                'subject_id' => $subjectA->id,
                'subject_code' => $subjectA->code,
                'subject_name' => $subjectA->name,
                'date' => $day1,
                'status' => 'Escaped',
                'escaped_at' => now()->subDays(3),
                'outside_since' => now()->subDays(3),
                'consecutive_outside_count' => 4,
                'monitoring_status' => 'escaped',
                'excused' => false,
            ]);

            // Cross-teacher protection: Teacher B cannot excuse Teacher A's attendance record
            $this->asActor($teacherB)
                ->post(route('teacher.attendance.excuse', $escapedAtt->id), ['excuse_note' => 'Unauthorized'])
                ->assertStatus(403);

            $this->asActor($teacherA)
                ->post(route('teacher.attendance.excuse', $escapedAtt->id), ['excuse_note' => 'Emergency nurse visit'])
                ->assertRedirect();

            $escapedAtt->refresh();
            $this->assertTrue((bool) $escapedAtt->excused);
            $this->assertNotSame('Escaped', $escapedAtt->status);
            $this->assertNull($escapedAtt->escaped_at);
            $this->assertNull($escapedAtt->outside_since);
            $this->assertSame(0, (int) $escapedAtt->consecutive_outside_count);
            $this->assertSame('inactive', $escapedAtt->monitoring_status);

            // 2. markAllPresent preserves an already-verified QR Present record (time_in + method)
            $qrPresent = Attendance::create([
                'user_id' => $s1->id,
                'subject_id' => $subjectA->id,
                'subject_code' => $subjectA->code,
                'subject_name' => $subjectA->name,
                'date' => $day2,
                'status' => 'Present',
                'time_in' => '09:01:00',
                'method' => 'qr',
                'excused' => false,
                'monitoring_status' => 'completed',
            ]);

            $this->asActor($teacherA)
                ->post(route('teacher.classroom.markAllPresent', $subjectA->code), ['date' => $day2])
                ->assertRedirect();

            $qrPresent->refresh();
            $this->assertSame('Present', $qrPresent->status);
            $this->assertSame('qr', $qrPresent->method, 'markAllPresent must preserve already-verified QR method');
            $this->assertSame('09:01:00', $qrPresent->time_in, 'markAllPresent must preserve original QR time_in');
            $this->assertSame('Present', Attendance::where('user_id', $s2->id)->where('date', $day2)->value('status'));
            $this->assertSame('Present', Attendance::where('user_id', $s3->id)->where('date', $day2)->value('status'));

            // 3. Student general excuse submission: rejected cleanly when no official absence exists (cannot fabricate attendance rows)
            $this->asActor($s1)->get(route('excuses.create_general'))->assertOk();
            $this->asActor($s1)->post(route('excuses.store_general'), [
                'subject_code' => $subjectA->code,
                'date' => $day3,
                'reason' => 'Fabricated Row Attempt',
                'description' => 'Should be rejected because no absence exists on this date.',
            ])->assertRedirect(route('excuses'))->assertSessionHas('error');
            $this->assertDatabaseMissing('attendances', ['user_id' => $s1->id, 'date' => $day3]);

            // Once an official Absent row exists on $day3, general excuse submission succeeds
            Attendance::create([
                'user_id' => $s1->id, 'subject_id' => $subjectA->id, 'subject_code' => $subjectA->code,
                'subject_name' => $subjectA->name, 'date' => $day3, 'status' => 'Absent', 'excused' => false,
            ]);
            $this->asActor($s1)->post(route('excuses.store_general'), [
                'subject_code' => $subjectA->code,
                'date' => $day3,
                'reason' => 'Family Event',
                'description' => 'Attended urgent family travel.',
            ])->assertRedirect()->assertSessionHasNoErrors();

            $s1GeneralExcuse = ExcuseSubmission::where('user_id', $s1->id)->latest('id')->firstOrFail();
            $this->assertSame('pending', $s1GeneralExcuse->status);

            // Cross-teacher check: Teacher B cannot reject Teacher A's student excuse
            $this->asActor($teacherB)
                ->postJson(route('teacher.excuse.reject', $s1GeneralExcuse->id), ['admin_notes' => 'Not my class'])
                ->assertStatus(403);

            // Teacher A rejects s1's excuse, and re-reviewing returns 409 Conflict
            $this->asActor($teacherA)
                ->postJson(route('teacher.excuse.reject', $s1GeneralExcuse->id), ['admin_notes' => 'Insufficient documentation provided.'])
                ->assertOk()
                ->assertJsonPath('status', 'rejected');

            $this->asActor($teacherA)
                ->postJson(route('teacher.excuse.approve', $s1GeneralExcuse->id), ['admin_notes' => 'Double review attempt'])
                ->assertStatus(409);

            // Bulk approve + bulk reject for s2 & s3 on $day3
            $s2Absent = Attendance::create([
                'user_id' => $s2->id, 'subject_id' => $subjectA->id, 'subject_code' => $subjectA->code,
                'subject_name' => $subjectA->name, 'date' => $day3, 'status' => 'Absent', 'excused' => false,
            ]);
            $s3Absent = Attendance::create([
                'user_id' => $s3->id, 'subject_id' => $subjectA->id, 'subject_code' => $subjectA->code,
                'subject_name' => $subjectA->name, 'date' => $day3, 'status' => 'Absent', 'excused' => false,
            ]);

            $this->asActor($s2)->post(route('excuses.store'), [
                'attendance_id' => $s2Absent->id, 'reason' => 'Dental Clinic', 'description' => 'Emergency extraction.',
            ])->assertRedirect();
            $this->asActor($s3)->post(route('excuses.store'), [
                'attendance_id' => $s3Absent->id, 'reason' => 'Overslept', 'description' => 'Alarm failed to ring.',
            ])->assertRedirect();

            $s2Excuse = ExcuseSubmission::where('attendance_id', $s2Absent->id)->firstOrFail();
            $s3Excuse = ExcuseSubmission::where('attendance_id', $s3Absent->id)->firstOrFail();

            $this->asActor($teacherA)->postJson(route('teacher.excuse.bulk.approve'), [
                'ids' => [$s2Excuse->id],
                'admin_notes' => 'Dental slip verified.',
                'status_override' => 'Excused',
            ])->assertOk()->assertJsonPath('count', 1);
            $this->assertTrue((bool) $s2Absent->fresh()->excused);

            $this->asActor($teacherA)->postJson(route('teacher.excuse.bulk.reject'), [
                'ids' => [$s3Excuse->id],
                'admin_notes' => 'Oversleeping is not an excused absence.',
            ])->assertOk()->assertJsonPath('count', 1);
            $this->assertSame('rejected', $s3Excuse->fresh()->status);
            $this->assertFalse((bool) $s3Absent->fresh()->excused);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_assistant_qr_rotation_emergency_qr_live_location_update_and_manual_gps_store(): void
    {
        Cache::flush();
        $clock = Carbon::today('Asia/Manila')->setTime(9, 4, 0);
        Carbon::setTestNow($clock);

        try {
            $env = $this->seedTwoTeacherCampus();
            /** @var User $teacherA */
            $teacherA = $env['teacherA'];
            /** @var User $teacherB */
            $teacherB = $env['teacherB'];
            /** @var Subject $subjectA */
            $subjectA = $env['subjectA'];
            /** @var User $s1 */
            $s1 = $env['s1'];
            /** @var User $s2 */
            $s2 = $env['s2'];
            /** @var User $s3 */
            $s3 = $env['s3'];

            $todayDate = now('Asia/Manila')->toDateString();

            // Teacher A checks QR schedule info & starts live session
            $this->asActor($teacherA)->getJson(route('teacher.qr.schedule', ['subject_code' => $subjectA->code]))->assertOk();

            $startRes = $this->asActor($teacherA)->postJson(route('teacher.qr.start'), [
                'subject_code' => $subjectA->code,
                'classroom_lat' => self::CLASSROOM_LAT,
                'classroom_lng' => self::CLASSROOM_LNG,
                'teacher_accuracy' => 8,
                'teacher_location_timestamp_ms' => now()->getTimestampMs(),
                'location_source' => 'device',
                'radius_meters' => 50,
                'grace_period_minutes' => 5,
            ])->assertOk();
            $sessionId = (int) $startRes->json('session_id');

            // Teacher A updates live session location + radius; Teacher B gets 403
            $this->asActor($teacherB)->postJson(route('teacher.qr.update-location'), [
                'session_id' => $sessionId,
                'classroom_lat' => self::CLASSROOM_LAT,
                'classroom_lng' => self::CLASSROOM_LNG,
                'teacher_accuracy' => 10,
                'teacher_location_timestamp_ms' => now()->getTimestampMs(),
                'radius_meters' => 75,
            ])->assertStatus(403);

            $this->asActor($teacherA)->postJson(route('teacher.qr.update-location'), [
                'session_id' => $sessionId,
                'classroom_lat' => self::CLASSROOM_LAT,
                'classroom_lng' => self::CLASSROOM_LNG,
                'teacher_accuracy' => 10,
                'teacher_location_timestamp_ms' => now()->getTimestampMs(),
                'radius_meters' => 75,
            ])->assertOk()->assertJsonPath('radius_meters', 75);

            // Appoint s1 as Student Assistant -> generate, rotate, replace signed QR -> Teacher emergency QR -> replace assistant with s2 -> revoke s2
            $this->asActor($teacherA)->post(route('teacher.classroom.assistants.store', $subjectA->code), [
                'student_id' => $s1->id,
                'starts_at' => $todayDate,
                'expires_at' => now('Asia/Manila')->addDays(15)->toDateString(),
                'can_submit_attendance' => true,
            ])->assertRedirect()->assertSessionHasNoErrors();
            $assignment = ClassStudentAssistant::where('subject_id', $subjectA->id)->where('student_id', $s1->id)->firstOrFail();

            $gen1 = $this->asActor($s1)->postJson(route('student-assistant.qr.generate', $sessionId))->assertOk();
            // Auto-rotation mints a fresh token once the previous token expires
            Carbon::setTestNow(Carbon::createFromTimestamp((int) $gen1->json('expires_at'), 'Asia/Manila')->addSecond());
            $rot1 = $this->asActor($s1)->postJson(route('student-assistant.qr.rotate', $sessionId))->assertOk();
            $this->assertNotSame($gen1->json('token'), $rot1->json('token'));

            $rep1 = $this->asActor($s1)->postJson(route('student-assistant.qr.replace', $sessionId))->assertOk();
            $this->assertNotSame($rot1->json('token'), $rep1->json('token'));

            // Teacher issues emergency QR -> supersedes assistant QR; s2 scans the emergency signed QR token!
            $emerg = $this->asActor($teacherA)->postJson(route('teacher.qr.emergency', $sessionId))->assertOk();
            $emergToken = (string) $emerg->json('token');
            $this->assertStringStartsWith('aqr.', $emergToken);

            $s2Dev = 'dev-s2-' . bin2hex(random_bytes(6));
            $this->asActor($s2)->withHeaders(['X-Device-Key' => $s2Dev])->postJson(route('device.bind'), ['password' => 'StudentPass#2026', 'device_key' => $s2Dev])->assertOk();
            $this->asActor($s2)->withHeaders(['X-Device-Key' => $s2Dev])->postJson(route('qr.scan.direct'), [
                'token' => $emergToken,
                'latitude' => self::CLASSROOM_LAT,
                'longitude' => self::CLASSROOM_LNG,
                'accuracy' => 10,
                'location_timestamp_ms' => now()->getTimestampMs(),
            ])->assertOk()->assertJsonPath('status', 'Present');

            // Teacher replaces assistant s1 with s2, then revokes s2 -> s1 & s2 lose assistant access
            $this->asActor($teacherA)->put(route('teacher.classroom.assistants.replace', [$subjectA->code, $assignment->id]), [
                'student_id' => $s2->id,
                'starts_at' => $todayDate,
                'expires_at' => now('Asia/Manila')->addDays(15)->toDateString(),
                'can_submit_attendance' => false,
            ])->assertRedirect()->assertSessionHasNoErrors();

            $s2Assignment = ClassStudentAssistant::where('subject_id', $subjectA->id)->where('student_id', $s2->id)->firstOrFail();
            $this->asActor($s1)->get(route('student-assistant.sessions.show', $sessionId))->assertStatus(403);

            $this->asActor($teacherA)->delete(route('teacher.classroom.assistants.destroy', [$subjectA->code, $s2Assignment->id]))->assertRedirect();
            $this->asActor($s2)->get(route('student-assistant.sessions.show', $sessionId))->assertStatus(403);

            // Student s3 checks in via /attendance/store (manual GPS flow when require_biometric = 0)
            $s3Dev = 'dev-s3-' . bin2hex(random_bytes(6));
            $this->asActor($s3)->withHeaders(['X-Device-Key' => $s3Dev])->postJson(route('device.bind'), ['password' => 'StudentPass#2026', 'device_key' => $s3Dev])->assertOk();
            $this->asActor($s3)->withHeaders(['X-Device-Key' => $s3Dev])->postJson(route('attendance.store'), [
                'subject_code' => $subjectA->code,
                'latitude' => self::CLASSROOM_LAT,
                'longitude' => self::CLASSROOM_LNG,
                'accuracy' => 11,
                'location_timestamp_ms' => now()->getTimestampMs(),
            ])->assertOk()->assertJsonPath('status', 'Present');

            // Duplicate check-in via /attendance/store returns 409 Conflict
            $this->asActor($s3)->withHeaders(['X-Device-Key' => $s3Dev])->postJson(route('attendance.store'), [
                'subject_code' => $subjectA->code,
                'latitude' => self::CLASSROOM_LAT,
                'longitude' => self::CLASSROOM_LNG,
                'accuracy' => 11,
                'location_timestamp_ms' => now()->getTimestampMs(),
            ])->assertStatus(409);

            // Stop session
            $this->asActor($teacherA)->postJson(route('teacher.qr.stop'), ['session_id' => $sessionId])->assertOk();
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_exports_pdfs_xlsx_settings_subject_crud_faculty_excuse_and_student_meeting(): void
    {
        Storage::fake('public');
        Storage::fake('local');
        config(['filesystems.private_uploads_disk' => 'local']);
        Cache::flush();

        $clock = Carbon::today('Asia/Manila')->setTime(10, 0, 0);
        Carbon::setTestNow($clock);

        try {
            $env = $this->seedTwoTeacherCampus();
            /** @var User $teacherA */
            $teacherA = $env['teacherA'];
            /** @var User $teacherB */
            $teacherB = $env['teacherB'];
            /** @var Subject $subjectA */
            $subjectA = $env['subjectA'];
            /** @var User $s1 */
            $s1 = $env['s1'];

            $todayDate = now('Asia/Manila')->toDateString();

            Attendance::create([
                'user_id' => $s1->id,
                'subject_id' => $subjectA->id,
                'subject_code' => $subjectA->code,
                'subject_name' => $subjectA->name,
                'date' => $todayDate,
                'status' => 'Present',
                'time_in' => '09:02:00',
                'method' => 'qr',
            ]);

            // 1. All Teacher & Student PDF, Preview, and XLSX exports succeed cleanly
            $this->asActor($teacherA)->get(route('teacher.attendance.preview'))->assertOk();
            $this->asActor($teacherA)->get(route('teacher.attendance.pdf'))->assertOk();
            $this->asActor($teacherA)->get(route('teacher.attendance.xlsx'))->assertOk();
            $this->asActor($teacherA)->get(route('teacher.reports.pdf'))->assertOk();
            $this->asActor($teacherA)->get(route('teacher.reports.xlsx'))->assertOk();
            $this->asActor($teacherA)->get(route('teacher.students.preview'))->assertOk();
            $this->asActor($teacherA)->get(route('teacher.students.pdf'))->assertOk();
            $this->asActor($s1)->get(route('student.classes.pdf'))->assertOk();
            $this->asActor($s1)->getJson(route('student.dashboard.calendar.data'))->assertOk();

            // 2. Teacher Subject CRUD + material upload & delete + code-change protection when attendance exists
            $this->asActor($teacherA)->get(route('teacher.subjects.create'))->assertOk();
            $this->asActor($teacherA)->post(route('teacher.subjects.store'), [
                'code' => 'IT-499',
                'name' => 'Special Topics in Security',
                'year_level' => 4,
                'semester' => '1st Semester',
                'units' => 3,
                'section' => 'BSIT-4A',
                'days' => 'Tuesday, Thursday',
                'start_time' => '13:00',
                'end_time' => '14:30',
            ])->assertRedirect(route('teacher.classroom.index'));

            $newSubject = Subject::where('code', 'IT-499')->firstOrFail();

            // Cross-teacher isolation: Teacher B cannot edit or delete Teacher A's subject
            $this->asActor($teacherB)->put(route('teacher.subjects.update', $newSubject->id), [
                'code' => 'IT-499', 'name' => 'Hijacked', 'year_level' => 4, 'semester' => '1st Semester',
            ])->assertStatus(403);
            $this->asActor($teacherB)->delete(route('teacher.subjects.destroy', $newSubject->id))->assertStatus(403);

            // Upload & delete material on newSubject
            $doc = UploadedFile::fake()->create('notes.pdf', 50, 'application/pdf');
            $this->asActor($teacherA)->post(route('teacher.materials.store', $newSubject->code), [
                'title' => 'Lecture 1 Notes',
                'file' => $doc,
            ])->assertRedirect();
            $mat = SubjectMaterial::where('subject_id', $newSubject->id)->firstOrFail();
            $this->asActor($teacherA)->delete(route('teacher.materials.destroy', [$newSubject->code, $mat->id]))->assertRedirect();
            $this->assertDatabaseMissing('subject_materials', ['id' => $mat->id]);

            // Teacher A updates & deletes newSubject
            $this->asActor($teacherA)->get(route('teacher.subjects.edit', $newSubject->id))->assertOk();
            $this->asActor($teacherA)->put(route('teacher.subjects.update', $newSubject->id), [
                'code' => 'IT-499',
                'name' => 'Advanced Security Topics',
                'year_level' => 4,
                'semester' => '1st Semester',
                'units' => 3,
                'section' => 'BSIT-4A',
            ])->assertRedirect(route('teacher.classroom.index'));
            $this->assertSame('Advanced Security Topics', $newSubject->fresh()->name);

            $this->asActor($teacherA)->delete(route('teacher.subjects.destroy', $newSubject->id))
                ->assertRedirect(route('teacher.classroom.index'));
            $this->assertSoftDeleted('subjects', ['id' => $newSubject->id]);

            // 3. Teacher faculty excuse submission & profile update
            $this->asActor($teacherA)->get(route('teacher.excuses'))->assertOk();
            $this->asActor($teacherA)->get(route('teacher.excuses.create'))->assertOk();
            $this->asActor($teacherA)->post(route('teacher.excuses.store'), [
                'subject_code' => $subjectA->code,
                'date' => now('Asia/Manila')->addDay()->toDateString(),
                'reason' => 'Official Conference',
                'description' => 'Representing college at regional cybersecurity summit.',
            ])->assertRedirect();

            $this->asActor($teacherA)->get(route('teacher.profile'))->assertOk();
            $this->asActor($teacherA)->post(route('teacher.profile.update'), [
                'name' => 'Prof. Clara Diaz',
                'phone' => '09171234567',
            ])->assertRedirect();

            // 4. Student settings, phone update, preferences update & student-initiated meeting with Teacher A
            $this->asActor($s1)->get(route('settings'))->assertOk();
            $this->asActor($s1)->post(route('settings.update'), ['phone' => '09189876543'])->assertRedirect(route('settings') . '#tab-credentials');
            $this->assertSame('09189876543', $s1->fresh()->phone);

            $this->asActor($s1)->post(route('settings.preferences.update'), [
                'prefs' => ['in_app' => '1', 'email' => '1'],
            ])->assertRedirect(route('settings'));

            $this->asActor($s1)->postJson(route('student.calendar.meetings.store'), [
                'name' => 'Thesis Defense Prep',
                'date' => now('Asia/Manila')->addDays(3)->toDateString(),
                'start_time' => '10:00',
                'end_time' => '11:00',
                'location' => 'Library Room B',
                'attendee_ids' => [$teacherA->id],
            ])->assertOk()->assertJsonPath('success', true);

            $meeting = Event::where('name', 'Thesis Defense Prep')->firstOrFail();
            $this->assertTrue($meeting->attendees()->where('users.id', $teacherA->id)->exists());
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_geofence_warning_recovery_escape_irreversibility_and_gps_integrity_guards(): void
    {
        Cache::flush();
        $clock = Carbon::today('Asia/Manila')->setTime(9, 2, 0);
        Carbon::setTestNow($clock);

        try {
            $env = $this->seedTwoTeacherCampus();
            /** @var User $teacherA */
            $teacherA = $env['teacherA'];
            /** @var Subject $subjectA */
            $subjectA = $env['subjectA'];
            /** @var User $s1 */
            $s1 = $env['s1'];
            /** @var User $s2 */
            $s2 = $env['s2'];

            // 1. Teacher GPS integrity guards on QR start
            // Poor accuracy (> 50m)
            $this->asActor($teacherA)->postJson(route('teacher.qr.start'), [
                'subject_code' => $subjectA->code,
                'classroom_lat' => self::CLASSROOM_LAT,
                'classroom_lng' => self::CLASSROOM_LNG,
                'teacher_accuracy' => 120,
                'teacher_location_timestamp_ms' => now()->getTimestampMs(),
                'radius_meters' => 50,
            ])->assertStatus(422);

            // Null island (0, 0)
            $this->asActor($teacherA)->postJson(route('teacher.qr.start'), [
                'subject_code' => $subjectA->code,
                'classroom_lat' => 0,
                'classroom_lng' => 0,
                'teacher_accuracy' => 10,
                'teacher_location_timestamp_ms' => now()->getTimestampMs(),
                'radius_meters' => 50,
            ])->assertStatus(422);

            // Stale GPS fix (30 seconds old)
            $this->asActor($teacherA)->postJson(route('teacher.qr.start'), [
                'subject_code' => $subjectA->code,
                'classroom_lat' => self::CLASSROOM_LAT,
                'classroom_lng' => self::CLASSROOM_LNG,
                'teacher_accuracy' => 10,
                'teacher_location_timestamp_ms' => now()->subSeconds(30)->getTimestampMs(),
                'radius_meters' => 50,
            ])->assertStatus(422);

            // Valid Teacher QR start
            $startRes = $this->asActor($teacherA)->postJson(route('teacher.qr.start'), [
                'subject_code' => $subjectA->code,
                'classroom_lat' => self::CLASSROOM_LAT,
                'classroom_lng' => self::CLASSROOM_LNG,
                'teacher_accuracy' => 8,
                'teacher_location_timestamp_ms' => now()->getTimestampMs(),
                'radius_meters' => 50,
                'grace_period_minutes' => 5,
            ])->assertOk();
            $sessionId = (int) $startRes->json('session_id');
            $token = (string) $startRes->json('token');

            // Bind s1 & s2 devices
            $s1Dev = 'dev-geo-s1-' . bin2hex(random_bytes(6));
            $s2Dev = 'dev-geo-s2-' . bin2hex(random_bytes(6));
            $this->asActor($s1)->withHeaders(['X-Device-Key' => $s1Dev])->postJson(route('device.bind'), ['password' => 'StudentPass#2026', 'device_key' => $s1Dev])->assertOk();
            $this->asActor($s2)->withHeaders(['X-Device-Key' => $s2Dev])->postJson(route('device.bind'), ['password' => 'StudentPass#2026', 'device_key' => $s2Dev])->assertOk();

            // 2. Student GPS integrity guards on QR scan
            // Poor accuracy (85m)
            $this->asActor($s2)->withHeaders(['X-Device-Key' => $s2Dev])->postJson(route('qr.scan.direct'), [
                'token' => $token,
                'latitude' => self::CLASSROOM_LAT,
                'longitude' => self::CLASSROOM_LNG,
                'accuracy' => 85,
                'location_timestamp_ms' => now()->getTimestampMs(),
            ])->assertStatus(422)->assertJsonPath('error_type', 'unreliable_gps');

            // Stale fix (30s old)
            $this->asActor($s2)->withHeaders(['X-Device-Key' => $s2Dev])->postJson(route('qr.scan.direct'), [
                'token' => $token,
                'latitude' => self::CLASSROOM_LAT,
                'longitude' => self::CLASSROOM_LNG,
                'accuracy' => 10,
                'location_timestamp_ms' => now()->subSeconds(30)->getTimestampMs(),
            ])->assertStatus(422)->assertJsonPath('error_type', 'stale_location');

            // Uncertain boundary (~52m outside with 15m accuracy overlapping 50m radius -> rejected)
            $this->asActor($s2)->withHeaders(['X-Device-Key' => $s2Dev])->postJson(route('qr.scan.direct'), [
                'token' => $token,
                'latitude' => self::CLASSROOM_LAT + 0.00047, // ~52m north
                'longitude' => self::CLASSROOM_LNG,
                'accuracy' => 15,
                'location_timestamp_ms' => now()->getTimestampMs(),
            ])->assertStatus(422)->assertJsonPath('success', false);

            // 3. s1 checks in validly inside geofence -> Present (active)
            $this->asActor($s1)->withHeaders(['X-Device-Key' => $s1Dev])->postJson(route('qr.scan.direct'), [
                'token' => $token,
                'latitude' => self::CLASSROOM_LAT,
                'longitude' => self::CLASSROOM_LNG,
                'accuracy' => 8,
                'location_timestamp_ms' => now()->getTimestampMs(),
            ])->assertOk()->assertJsonPath('status', 'Present');

            $s1Att = Attendance::where('user_id', $s1->id)->where('date', now('Asia/Manila')->toDateString())->firstOrFail();

            // 4. s1 walks ~90m outside classroom (restroom/hallway) at +1 min -> enters 'warning' grace period (still Present)
            Carbon::setTestNow($clock->copy()->addMinutes(1));
            $this->asActor($s1)->withHeaders(['X-Device-Key' => $s1Dev])->postJson(route('student.presence.verify'), [
                'session_id' => $sessionId,
                'latitude' => self::CLASSROOM_LAT + 0.00085, // ~95m away (> 50m radius)
                'longitude' => self::CLASSROOM_LNG,
                'accuracy' => 10,
                'location_timestamp_ms' => now()->getTimestampMs(),
            ])->assertOk()->assertJsonPath('monitoring_status', 'warning');
            $this->assertSame('Present', $s1Att->fresh()->status);

            // 5. s1 walks back inside classroom at +3 min (before 5-min grace expires, realistic walking speed) -> recovers to 'active'
            Carbon::setTestNow($clock->copy()->addMinutes(3));
            $this->asActor($s1)->withHeaders(['X-Device-Key' => $s1Dev])->postJson(route('student.presence.verify'), [
                'session_id' => $sessionId,
                'latitude' => self::CLASSROOM_LAT,
                'longitude' => self::CLASSROOM_LNG,
                'accuracy' => 8,
                'location_timestamp_ms' => now()->getTimestampMs(),
            ])->assertOk()->assertJsonPath('monitoring_status', 'active');
            $this->assertSame('Present', $s1Att->fresh()->status);
            $this->assertNull($s1Att->fresh()->outside_since);

            // 6. Anti-spoofing velocity check: jumping 6.8 km away and teleporting back in 60s retains 'warning'
            Carbon::setTestNow($clock->copy()->addMinutes(4));
            $this->asActor($s1)->withHeaders(['X-Device-Key' => $s1Dev])->postJson(route('student.presence.verify'), [
                'session_id' => $sessionId,
                'latitude' => 14.6500,
                'longitude' => 121.0200,
                'accuracy' => 10,
                'location_timestamp_ms' => now()->getTimestampMs(),
            ])->assertOk()->assertJsonPath('monitoring_status', 'warning');

            Carbon::setTestNow($clock->copy()->addMinutes(5));
            $this->asActor($s1)->withHeaders(['X-Device-Key' => $s1Dev])->postJson(route('student.presence.verify'), [
                'session_id' => $sessionId,
                'latitude' => self::CLASSROOM_LAT,
                'longitude' => self::CLASSROOM_LNG,
                'accuracy' => 8,
                'location_timestamp_ms' => now()->getTimestampMs(),
            ])->assertOk()->assertJsonPath('monitoring_status', 'warning');

            // 7. Staying outside past 5-min grace (+10 min) -> Escaped!
            Carbon::setTestNow($clock->copy()->addMinutes(10));
            $this->asActor($s1)->withHeaders(['X-Device-Key' => $s1Dev])->postJson(route('student.presence.verify'), [
                'session_id' => $sessionId,
                'latitude' => 14.6500,
                'longitude' => 121.0200,
                'accuracy' => 10,
                'location_timestamp_ms' => now()->getTimestampMs(),
            ])->assertOk()->assertJsonPath('status', 'Escaped');
            $this->assertSame('Escaped', $s1Att->fresh()->status);

            // 8. Irreversibility: s1 pinging back inside geofence or rescanning QR CANNOT self-clear Escaped
            Carbon::setTestNow($clock->copy()->addMinutes(11));
            $this->asActor($s1)->withHeaders(['X-Device-Key' => $s1Dev])->postJson(route('student.presence.verify'), [
                'session_id' => $sessionId,
                'latitude' => self::CLASSROOM_LAT,
                'longitude' => self::CLASSROOM_LNG,
                'accuracy' => 8,
                'location_timestamp_ms' => now()->getTimestampMs(),
            ])->assertOk()->assertJsonPath('status', 'Escaped');
            $this->assertSame('Escaped', $s1Att->fresh()->status);

            $refresh = $this->asActor($teacherA)->postJson(route('teacher.qr.refresh'), ['session_id' => $sessionId])->assertOk();
            $this->asActor($s1)->withHeaders(['X-Device-Key' => $s1Dev])->postJson(route('qr.scan.direct'), [
                'token' => (string) $refresh->json('token'),
                'latitude' => self::CLASSROOM_LAT,
                'longitude' => self::CLASSROOM_LNG,
                'accuracy' => 8,
                'location_timestamp_ms' => now()->getTimestampMs(),
            ])->assertStatus(409)->assertJsonPath('error_type', 'attendance_finalized');
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_holiday_gate_deactivated_and_pending_students_and_mid_session_revocation_invalidation(): void
    {
        Cache::flush();
        $clock = Carbon::today('Asia/Manila')->setTime(9, 2, 0);
        Carbon::setTestNow($clock);

        try {
            $env = $this->seedTwoTeacherCampus();
            /** @var User $teacherA */
            $teacherA = $env['teacherA'];
            /** @var Subject $subjectA */
            $subjectA = $env['subjectA'];
            /** @var User $s1 */
            $s1 = $env['s1'];
            /** @var User $s2 */
            $s2 = $env['s2'];
            /** @var User $s3 */
            $s3 = $env['s3'];

            $todayDate = now('Asia/Manila')->toDateString();

            $startRes = $this->asActor($teacherA)->postJson(route('teacher.qr.start'), [
                'subject_code' => $subjectA->code,
                'classroom_lat' => self::CLASSROOM_LAT,
                'classroom_lng' => self::CLASSROOM_LNG,
                'teacher_accuracy' => 8,
                'teacher_location_timestamp_ms' => now()->getTimestampMs(),
                'radius_meters' => 50,
            ])->assertOk();
            $sessionId = (int) $startRes->json('session_id');

            // 1. Mid-session assistant revocation IMMEDIATELY invalidates assistant's signed QR token
            $this->asActor($teacherA)->post(route('teacher.classroom.assistants.store', $subjectA->code), [
                'student_id' => $s1->id,
                'starts_at' => $todayDate,
                'expires_at' => now('Asia/Manila')->addDays(10)->toDateString(),
                'can_submit_attendance' => false,
            ])->assertRedirect()->assertSessionHasNoErrors();

            $assignment = ClassStudentAssistant::where('subject_id', $subjectA->id)->where('student_id', $s1->id)->firstOrFail();
            $issuedQr = $this->asActor($s1)->postJson(route('student-assistant.qr.generate', $sessionId))->assertOk();
            $signedToken = (string) $issuedQr->json('token');
            $this->assertStringStartsWith('aqr.', $signedToken);

            // Teacher revokes s1 mid-session
            $this->asActor($teacherA)->delete(route('teacher.classroom.assistants.destroy', [$subjectA->code, $assignment->id]))->assertRedirect();

            // s2 attempts to scan s1's revoked signed QR -> rejected (422)
            $s2Dev = 'dev-rev-s2-' . bin2hex(random_bytes(6));
            $this->asActor($s2)->withHeaders(['X-Device-Key' => $s2Dev])->postJson(route('device.bind'), ['password' => 'StudentPass#2026', 'device_key' => $s2Dev])->assertOk();
            $this->asActor($s2)->withHeaders(['X-Device-Key' => $s2Dev])->postJson(route('qr.scan.direct'), [
                'token' => $signedToken,
                'latitude' => self::CLASSROOM_LAT,
                'longitude' => self::CLASSROOM_LNG,
                'accuracy' => 9,
                'location_timestamp_ms' => now()->getTimestampMs(),
            ])->assertStatus(422)->assertJsonPath('success', false);

            // 2. Deactivated & pending-approval students are blocked by middleware
            $s3->forceFill(['is_active' => false])->save();
            $this->asActor($s3)->getJson(route('home'))->assertStatus(403);
            $s3->forceFill(['is_active' => true, 'student_registration_pending' => true])->save();
            $this->asActor($s3)->get(route('home'))->assertRedirect(route('student.pending-approval'));
            $s3->forceFill(['student_registration_pending' => false])->save();

            // 3. Declared school holiday blocks /attendance/store when auto_holiday = 1
            Setting::set('auto_holiday', '1');
            Setting::flushCache();
            Holiday::create([
                'date' => $todayDate,
                'name' => 'Simulated Campus Holiday',
                'type' => 'school',
                'is_active' => true,
                'created_by' => $teacherA->id,
            ]);

            $this->asActor($s2)->withHeaders(['X-Device-Key' => $s2Dev])->postJson(route('attendance.store'), [
                'subject_code' => $subjectA->code,
                'latitude' => self::CLASSROOM_LAT,
                'longitude' => self::CLASSROOM_LNG,
                'accuracy' => 9,
                'location_timestamp_ms' => now()->getTimestampMs(),
            ])->assertStatus(422)->assertJsonPath('success', false);
            Holiday::where('name', 'Simulated Campus Holiday')->delete();

            // 4. Deleting a subject mid-session immediately closes its active QR session & tokens
            $auxSubject = Subject::create([
                'code' => 'IT-498',
                'name' => 'Temp Lab',
                'year_level' => 4,
                'semester' => '1st Semester',
                'course' => 'BSIT',
                'units' => 1,
                'instructor' => $teacherA->name,
                'instructor_id' => $teacherA->id,
                'section' => 'BSIT-4A',
            ]);
            $auxStart = $this->asActor($teacherA)->postJson(route('teacher.qr.start'), [
                'subject_code' => $auxSubject->code,
                'classroom_lat' => self::CLASSROOM_LAT,
                'classroom_lng' => self::CLASSROOM_LNG,
                'teacher_accuracy' => 9,
                'teacher_location_timestamp_ms' => now()->getTimestampMs(),
                'radius_meters' => 50,
            ])->assertOk();
            $auxSessionId = (int) $auxStart->json('session_id');
            $this->asActor($teacherA)->postJson(route('teacher.qr.emergency', $auxSessionId))->assertOk();

            $this->asActor($teacherA)->delete(route('teacher.subjects.destroy', $auxSubject->id))->assertRedirect();
            $this->assertFalse((bool) AttendanceSession::findOrFail($auxSessionId)->active);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_correction_rejection_resubmission_duplicate_guard_and_invalid_excuse_guards(): void
    {
        Cache::flush();
        $clock = Carbon::today('Asia/Manila')->setTime(10, 0, 0);
        Carbon::setTestNow($clock);

        try {
            $env = $this->seedTwoTeacherCampus();
            /** @var User $teacherA */
            $teacherA = $env['teacherA'];
            /** @var User $teacherB */
            $teacherB = $env['teacherB'];
            /** @var Subject $subjectA */
            $subjectA = $env['subjectA'];
            /** @var User $s1 */
            $s1 = $env['s1'];

            $lateAtt = Attendance::create([
                'user_id' => $s1->id,
                'subject_id' => $subjectA->id,
                'subject_code' => $subjectA->code,
                'subject_name' => $subjectA->name,
                'date' => $clock->copy()->subDay()->toDateString(),
                'status' => 'Late',
                'time_in' => '09:18:00',
                'method' => 'qr',
                'excused' => false,
            ]);

            // 1. Submit correction + duplicate pending guard
            $this->asActor($s1)->postJson(route('corrections.store'), [
                'attendance_id' => $lateAtt->id,
                'reason' => 'Initial appeal without detail.',
            ])->assertOk()->assertJsonPath('success', true);

            $this->asActor($s1)->postJson(route('corrections.store'), [
                'attendance_id' => $lateAtt->id,
                'reason' => 'Duplicate appeal while first is pending.',
            ])->assertStatus(422)->assertJsonPath('success', false);

            $firstCorrection = AttendanceCorrection::where('attendance_id', $lateAtt->id)->firstOrFail();

            // Cross-teacher protection: Teacher B cannot review Teacher A's correction
            $this->asActor($teacherB)->postJson(route('teacher.corrections.update', $firstCorrection->id), [
                'action' => 'approve',
                'target_status' => 'Present',
            ])->assertStatus(403);

            // Teacher A rejects first correction -> re-reviewing returns 422
            $this->asActor($teacherA)->postJson(route('teacher.corrections.update', $firstCorrection->id), [
                'action' => 'reject',
                'notes' => 'Please provide seating verification.',
            ])->assertOk()->assertJsonPath('success', true);
            $this->assertSame('rejected', $firstCorrection->fresh()->status);
            $this->assertSame('Late', $lateAtt->fresh()->status);

            $this->asActor($teacherA)->postJson(route('teacher.corrections.update', $firstCorrection->id), [
                'action' => 'approve',
                'target_status' => 'Present',
            ])->assertStatus(422)->assertJsonPath('success', false);

            // Student resubmits correction after rejection -> Teacher A approves -> status becomes Present
            $this->asActor($s1)->postJson(route('corrections.store'), [
                'attendance_id' => $lateAtt->id,
                'reason' => 'Confirmed with lab assistant seat log at 09:05 AM.',
            ])->assertOk()->assertJsonPath('success', true);

            $secondCorrection = AttendanceCorrection::where('attendance_id', $lateAtt->id)
                ->where('status', 'pending')
                ->latest('id')
                ->firstOrFail();

            $this->asActor($teacherA)->postJson(route('teacher.corrections.update', $secondCorrection->id), [
                'action' => 'approve',
                'target_status' => 'Present',
                'notes' => 'Verified with seat log.',
            ])->assertOk()->assertJsonPath('success', true);
            $this->assertSame('Present', $lateAtt->fresh()->status);

            // 2. Submitting an excuse letter for a Present record is rejected cleanly (no ExcuseSubmission created)
            $this->asActor($s1)->post(route('excuses.store'), [
                'attendance_id' => $lateAtt->id,
                'reason' => 'Invalid excuse on Present row',
                'description' => 'Should be rejected because student was Present.',
            ])->assertRedirect();
            $this->assertDatabaseMissing('excuse_submissions', ['attendance_id' => $lateAtt->id]);

            // Submitting an excuse letter for an already-Excused Absent record is rejected cleanly
            $alreadyExcused = Attendance::create([
                'user_id' => $s1->id,
                'subject_id' => $subjectA->id,
                'subject_code' => $subjectA->code,
                'subject_name' => $subjectA->name,
                'date' => $clock->copy()->subDays(5)->toDateString(),
                'status' => 'Absent',
                'excused' => true,
            ]);
            $this->asActor($s1)->post(route('excuses.store'), [
                'attendance_id' => $alreadyExcused->id,
                'reason' => 'Duplicate excuse on already excused row',
                'description' => 'Should be rejected.',
            ])->assertRedirect();
            $this->assertDatabaseMissing('excuse_submissions', ['attendance_id' => $alreadyExcused->id]);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_notification_lifecycle_and_cross_user_idor_protection_across_students_and_teachers(): void
    {
        $env = $this->seedTwoTeacherCampus();
        /** @var User $teacherA */
        $teacherA = $env['teacherA'];
        /** @var User $teacherB */
        $teacherB = $env['teacherB'];
        /** @var User $s1 */
        $s1 = $env['s1'];
        /** @var User $s2 */
        $s2 = $env['s2'];

        $teacherNotif = Notification::create([
            'user_id' => $teacherA->id,
            'type' => 'correction_submitted',
            'subject_code' => 'IT-401',
            'message' => 'Student submitted a correction request.',
            'is_read' => false,
        ]);

        $studentNotif = Notification::create([
            'user_id' => $s1->id,
            'type' => 'custom',
            'subject_code' => 'IT-401',
            'message' => 'Please review your lab submission.',
            'is_read' => false,
        ]);

        // Cross-user IDOR blocks: s2 cannot read/archive/delete s1's notification; teacherB cannot touch teacherA's or s1's
        $this->asActor($s2)->postJson(route('notifications.markRead', $studentNotif->id))->assertStatus(403);
        $this->asActor($s2)->post(route('notifications.archive', $studentNotif->id))->assertStatus(403);
        $this->asActor($s2)->delete(route('notifications.delete', $studentNotif->id))->assertStatus(403);

        $this->asActor($teacherB)->post(route('teacher.notifications.archive', $teacherNotif->id))->assertStatus(403);
        $this->asActor($teacherB)->delete(route('teacher.notifications.delete', $teacherNotif->id))->assertStatus(403);
        $this->asActor($teacherA)->delete(route('teacher.notifications.delete', $studentNotif->id))->assertStatus(403);

        // Teacher A notification lifecycle: list -> mark read -> archive -> unarchive -> delete
        $this->asActor($teacherA)->get(route('teacher.notifications'))->assertOk()->assertSee('Student submitted a correction request.');
        $this->asActor($teacherA)->postJson(route('teacher.notifications.read'))->assertOk();
        $this->assertTrue((bool) $teacherNotif->fresh()->is_read);
        $this->asActor($teacherA)->postJson(route('teacher.notifications.archive', $teacherNotif->id))->assertOk()->assertJsonPath('success', true);
        $this->assertNotNull($teacherNotif->fresh()->archived_at);
        $this->asActor($teacherA)->postJson(route('teacher.notifications.unarchive', $teacherNotif->id))->assertOk()->assertJsonPath('success', true);
        $this->assertNull($teacherNotif->fresh()->archived_at);
        $this->asActor($teacherA)->deleteJson(route('teacher.notifications.delete', $teacherNotif->id))->assertOk()->assertJsonPath('success', true);
        $this->assertDatabaseMissing('notifications', ['id' => $teacherNotif->id]);

        // Student s1 notification lifecycle: list -> mark single read -> archive -> unarchive -> delete
        $this->asActor($s1)->get(route('notifications'))->assertOk()->assertSee('Please review your lab submission.');
        $this->asActor($s1)->postJson(route('notifications.markRead', $studentNotif->id))->assertOk();
        $this->assertTrue((bool) $studentNotif->fresh()->is_read);
        $this->asActor($s1)->postJson(route('notifications.archive', $studentNotif->id))->assertOk()->assertJsonPath('success', true);
        $this->assertNotNull($studentNotif->fresh()->archived_at);
        $this->asActor($s1)->postJson(route('notifications.unarchive', $studentNotif->id))->assertOk()->assertJsonPath('success', true);
        $this->assertNull($studentNotif->fresh()->archived_at);
        $this->asActor($s1)->deleteJson(route('notifications.delete', $studentNotif->id))->assertOk()->assertJsonPath('success', true);
        $this->assertDatabaseMissing('notifications', ['id' => $studentNotif->id]);
    }
}
