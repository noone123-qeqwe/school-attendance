<?php

namespace Tests\Feature;

use App\Models\AcademicYear;
use App\Models\Announcement;
use App\Models\Attendance;
use App\Models\AttendanceCorrection;
use App\Models\AttendanceQrToken;
use App\Models\AttendanceSession;
use App\Models\Event;
use App\Models\ExcuseSubmission;
use App\Models\Notification;
use App\Models\Schedule;
use App\Models\Setting;
use App\Models\Subject;
use App\Models\User;
use App\Services\AnalyticsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class TeacherBackendHardeningTest extends TestCase
{
    use RefreshDatabase;

    private function createTeacher(array $overrides = []): User
    {
        static $seq = 1;
        $n = $seq++;

        return User::forceCreate(array_merge([
            'name' => "Prof Teacher {$n}",
            'student_number' => "TCH-AUDIT-{$n}",
            'course' => 'FACULTY',
            'year_level' => '1',
            'email' => "teacher.audit{$n}@gmail.com",
            'password' => Hash::make('StrongPass#12345'),
            'role' => 'teacher',
            'is_active' => true,
            'student_registration_pending' => false,
        ], $overrides));
    }

    private function createStudent(array $overrides = []): User
    {
        static $seq = 1;
        $n = $seq++;

        return User::forceCreate(array_merge([
            'name' => "Student Audit {$n}",
            'student_number' => "2026-TAUD-{$n}",
            'course' => 'BSCS',
            'year_level' => '2',
            'semester' => '1',
            'section' => 'A',
            'email' => "student.taudit{$n}@gmail.com",
            'phone' => '09171234567',
            'password' => Hash::make('StrongPass#12345'),
            'role' => 'student',
            'is_active' => true,
            'student_registration_pending' => false,
        ], $overrides));
    }

    private function createParent(array $overrides = []): User
    {
        static $seq = 1;
        $n = $seq++;

        return User::forceCreate(array_merge([
            'name' => "Parent Audit {$n}",
            'student_number' => "PAR-AUDIT-{$n}",
            'course' => 'PARENT',
            'year_level' => '1',
            'email' => "parent.audit{$n}@gmail.com",
            'password' => Hash::make('StrongPass#12345'),
            'role' => 'parent',
            'is_active' => true,
            'student_registration_pending' => false,
        ], $overrides));
    }

    private function createAdmin(array $overrides = []): User
    {
        static $seq = 1;
        $n = $seq++;

        return User::forceCreate(array_merge([
            'name' => "Admin Audit {$n}",
            'student_number' => "ADM-AUDIT-{$n}",
            'course' => 'ADMIN',
            'year_level' => '1',
            'email' => "admin.audit{$n}@gmail.com",
            'password' => Hash::make('StrongPass#12345'),
            'role' => 'admin',
            'admin_sub_role' => 'super_admin',
            'is_active' => true,
            'student_registration_pending' => false,
        ], $overrides));
    }

    private function createSubject(User $teacher, array $overrides = []): Subject
    {
        static $seq = 1;
        $n = $seq++;

        return Subject::create(array_merge([
            'code' => "CS{$n}01",
            'name' => "Subject Audit {$n}",
            'year_level' => '2',
            'semester' => '1',
            'course' => 'BSCS',
            'section' => 'A',
            'units' => 3,
            'instructor_id' => $teacher->id,
        ], $overrides));
    }

    public function test_teacher_middleware_returns_json_403_for_non_teacher_json_requests(): void
    {
        $student = $this->createStudent();

        $this->actingAs($student)
            ->getJson(route('teacher.dashboard'))
            ->assertStatus(403)
            ->assertJson(['success' => false]);
    }

    public function test_teacher_cannot_self_approve_or_self_reject_own_faculty_excuse_single_or_bulk(): void
    {
        $teacher = $this->createTeacher();
        $admin = $this->createAdmin();
        $subject = $this->createSubject($teacher);

        $this->actingAs($teacher)
            ->post(route('teacher.excuses.store'), [
                'subject_code' => $subject->code,
                'date' => now('Asia/Manila')->toDateString(),
                'reason' => 'Medical appointment',
                'description' => 'Scheduled hospital follow-up.',
            ])
            ->assertRedirect(route('teacher.excuses'));

        $facultyExcuse = ExcuseSubmission::where('user_id', $teacher->id)->firstOrFail();

        // Admin was notified about the pending faculty excuse
        $this->assertTrue(
            Notification::where('user_id', $admin->id)
                ->where('type', 'faculty_excuse')
                ->where('subject_code', $subject->code)
                ->exists()
        );

        // Single self-approve & self-reject must return 403
        $this->actingAs($teacher)
            ->postJson(route('teacher.excuse.approve', $facultyExcuse))
            ->assertStatus(403);

        $this->actingAs($teacher)
            ->postJson(route('teacher.excuse.reject', $facultyExcuse), [
                'admin_notes' => 'Self reject attempt',
            ])
            ->assertStatus(403);

        // Bulk self-approve & self-reject must ignore own faculty excuse (count = 0)
        $this->actingAs($teacher)
            ->postJson(route('teacher.excuse.bulk.approve'), [
                'ids' => [$facultyExcuse->id],
            ])
            ->assertOk()
            ->assertJson(['success' => true, 'count' => 0]);

        $this->actingAs($teacher)
            ->postJson(route('teacher.excuse.bulk.reject'), [
                'ids' => [$facultyExcuse->id],
                'admin_notes' => 'Bulk self reject attempt',
            ])
            ->assertOk()
            ->assertJson(['success' => true, 'count' => 0]);

        $this->assertSame('pending', $facultyExcuse->fresh()->status);
    }

    public function test_excuse_review_blocks_rereview_normalizes_override_protects_pii_and_notifies_parents(): void
    {
        $teacher = $this->createTeacher();
        $student = $this->createStudent(['phone' => '09998887777', 'email' => 'private.student@gmail.com']);
        $parent = $this->createParent();
        $student->parents()->attach($parent->id);
        $subject = $this->createSubject($teacher);

        $att1 = Attendance::create([
            'user_id' => $student->id,
            'subject_id' => $subject->id,
            'subject_code' => $subject->code,
            'subject_name' => $subject->name,
            'date' => '2026-11-18',
            'status' => 'Absent',
            'excused' => false,
            'escaped_at' => now(),
            'outside_since' => now(),
            'consecutive_outside_count' => 3,
        ]);
        $excuse1 = ExcuseSubmission::create([
            'user_id' => $student->id,
            'attendance_id' => $att1->id,
            'reason' => 'Sick',
            'description' => 'Flu',
            'status' => 'pending',
        ]);

        // View detail must NOT expose student private email or phone
        $detail = $this->actingAs($teacher)
            ->getJson(route('teacher.excuse.detail', $excuse1))
            ->assertOk()
            ->json('excuse.user');
        $this->assertArrayNotHasKey('email', $detail);
        $this->assertArrayNotHasKey('phone', $detail);

        // Commenting notifies student
        $this->actingAs($teacher)
            ->post(route('teacher.excuse.comment', $excuse1), ['body' => 'Please bring a med cert.'])
            ->assertRedirect();
        $this->assertTrue(
            Notification::where('user_id', $student->id)
                ->where('type', 'excuse_comment')
                ->exists()
        );

        // Invalid status_override must return HTTP 422 (not 500)
        $this->actingAs($teacher)
            ->postJson(route('teacher.excuse.approve', $excuse1), ['status_override' => 'INVALID'])
            ->assertStatus(422);

        // Approving with status_override = Present must set excused = false, populate time_in, clear escape fields
        $this->actingAs($teacher)
            ->postJson(route('teacher.excuse.approve', $excuse1), [
                'status_override' => 'Present',
                'admin_notes' => 'Verified in lab',
            ])
            ->assertOk()
            ->assertJson([
                'success' => true,
                'status' => 'approved',
                'attendance_status' => 'Present',
                'excused' => false,
            ]);

        $att1->refresh();
        $this->assertSame('Present', $att1->status);
        $this->assertFalse((bool) $att1->excused);
        $this->assertNull($att1->time_in, 'An earlier day has no known arrival time.');
        $this->assertNull($att1->escaped_at);
        $this->assertSame(0, (int) $att1->consecutive_outside_count);

        // Re-approving or rejecting an already reviewed excuse must return HTTP 409
        $this->actingAs($teacher)
            ->postJson(route('teacher.excuse.approve', $excuse1))
            ->assertStatus(409);

        $this->actingAs($teacher)
            ->postJson(route('teacher.excuse.reject', $excuse1), ['admin_notes' => 'Too late'])
            ->assertStatus(409);

        // Bulk reject notifies linked parents too
        $att2 = Attendance::create([
            'user_id' => $student->id,
            'subject_id' => $subject->id,
            'subject_code' => $subject->code,
            'subject_name' => $subject->name,
            'date' => '2026-11-19',
            'status' => 'Absent',
            'excused' => false,
        ]);
        $excuse2 = ExcuseSubmission::create([
            'user_id' => $student->id,
            'attendance_id' => $att2->id,
            'reason' => 'Overslept',
            'description' => 'Missed alarm',
            'status' => 'pending',
        ]);

        $this->actingAs($teacher)
            ->postJson(route('teacher.excuse.bulk.reject'), [
                'ids' => [$excuse2->id, $excuse1->id],
                'admin_notes' => 'Unexcused reason',
            ])
            ->assertOk()
            ->assertJson(['success' => true, 'count' => 1]);

        $this->assertTrue(
            Notification::where('user_id', $parent->id)
                ->where('subject_code', $subject->code)
                ->where('message', 'like', '%declined%')
                ->exists()
        );
    }

    public function test_teacher_calendar_enforces_group_ownership_invitee_privacy_and_date_validation(): void
    {
        $teacherA = $this->createTeacher(['name' => 'Alpha Instructor']);
        $teacherB = $this->createTeacher(['name' => 'Beta Instructor']);
        $admin = $this->createAdmin(['name' => 'Alpha SuperAdmin']);
        $student = $this->createStudent(['name' => 'Alpha Student']);
        $foreignSubject = $this->createSubject($teacherB);

        // Malformed start/end query returns 422 instead of 500
        $this->actingAs($teacherA)
            ->getJson(route('teacher.calendar.data', ['start' => 'not-a-date']))
            ->assertStatus(422);

        // Empty search query returns 422 (prevents full user dump)
        $this->actingAs($teacherA)
            ->getJson(route('teacher.calendar.search-invitees'))
            ->assertStatus(422);

        // Search excludes admins and does not return email addresses
        $searchRows = $this->actingAs($teacherA)
            ->getJson(route('teacher.calendar.search-invitees', ['q' => 'Alpha']))
            ->assertOk()
            ->json('data');

        $returnedIds = collect($searchRows)->pluck('id')->all();
        $this->assertContains($student->id, $returnedIds);
        $this->assertNotContains($admin->id, $returnedIds);
        $this->assertNotContains($teacherA->id, $returnedIds);
        foreach ($searchRows as $row) {
            $this->assertArrayNotHasKey('email', $row);
        }

        // Cross-teacher attendee_groups IDOR must return 403
        $this->actingAs($teacherA)
            ->postJson(route('teacher.calendar.meetings.store'), [
                'name' => 'Unauthorized Class Invite',
                'date' => '2026-12-10',
                'start_time' => '09:00',
                'end_time' => '10:00',
                'attendee_groups' => [
                    ['group_type' => 'class_students', 'class_id' => $foreignSubject->id],
                ],
            ])
            ->assertStatus(403);

        // Owned meeting works and reschedule rejects end <= start
        $createRes = $this->actingAs($teacherA)
            ->postJson(route('teacher.calendar.meetings.store'), [
                'name' => 'Advisory Meeting',
                'date' => '2026-12-10',
                'start_time' => '09:00',
                'end_time' => '10:00',
                'attendee_ids' => [$student->id, $admin->id],
            ])
            ->assertOk();

        $event = Event::findOrFail($createRes->json('event.id'));
        $this->assertTrue($event->attendees()->where('users.id', $student->id)->exists());
        // Admin must be filtered out of teacher meeting invites
        $this->assertFalse($event->attendees()->where('users.id', $admin->id)->exists());

        $this->actingAs($teacherA)
            ->putJson(route('teacher.calendar.reschedule', $event), [
                'date' => '2026-12-11',
                'start_time' => '11:00',
                'reschedule_reason' => 'Room conflict',
            ])
            ->assertStatus(422);
    }

    public function test_analytics_holiday_calendar_excludes_private_meetings_and_subject_announcements(): void
    {
        $teacher = $this->createTeacher();
        $subject = $this->createSubject($teacher);
        $today = now('Asia/Manila');

        Event::create([
            'name' => 'Private Confidential Meeting',
            'date' => $today->toDateString(),
            'start_time' => '09:00:00',
            'end_time' => '10:00:00',
            'type' => 'meeting',
            'status' => 'scheduled',
            'organizer_id' => $teacher->id,
            'created_by' => $teacher->id,
        ]);
        Event::create([
            'name' => 'Public Foundation Day',
            'date' => $today->toDateString(),
            'start_time' => '08:00:00',
            'end_time' => '17:00:00',
            'type' => 'school_event',
            'status' => 'scheduled',
            'organizer_id' => $teacher->id,
            'created_by' => $teacher->id,
        ]);

        Announcement::create([
            'title' => 'Private Subject Quiz',
            'content' => 'Only for CS101',
            'target_audience' => 'Subject',
            'target_id' => $subject->id,
            'author_id' => $teacher->id,
        ]);
        Announcement::create([
            'title' => 'School Wide Memo',
            'content' => 'For everyone',
            'target_audience' => 'All',
            'author_id' => $teacher->id,
        ]);

        $hcal = app(AnalyticsService::class)->getHolidayCalendarData($today->year, $today->month);
        $names = collect($hcal['hcalEventsMap'])->flatten(1)->pluck('name')->all();

        $this->assertContains('Public Foundation Day', $names);
        $this->assertContains('School Wide Memo', $names);
        $this->assertNotContains('Private Confidential Meeting', $names);
        $this->assertNotContains('Private Subject Quiz', $names);
    }

    public function test_teacher_profile_update_cannot_bypass_otp_to_change_email(): void
    {
        $teacher = $this->createTeacher(['email' => 'original.prof@gmail.com']);

        $this->actingAs($teacher)
            ->post(route('teacher.profile.update'), [
                'name' => 'Prof Updated Name',
                'email' => 'hijacked.prof@gmail.com',
                'department' => 'Computer Science',
            ])
            ->assertRedirect(route('teacher.profile'));

        $teacher->refresh();
        $this->assertSame('Prof Updated Name', $teacher->name);
        $this->assertSame('original.prof@gmail.com', $teacher->email);
    }

    public function test_absence_summary_blocks_idor_and_excludes_excused_absences(): void
    {
        $teacherA = $this->createTeacher();
        $teacherB = $this->createTeacher();
        $subjectA = $this->createSubject($teacherA);
        $studentA = $this->createStudent(['year_level' => '2', 'semester' => '1', 'course' => 'BSCS', 'section' => 'A']);
        $studentOther = $this->createStudent(['year_level' => '4', 'semester' => '2', 'course' => 'BSED', 'section' => 'Z']);

        Attendance::create([
            'user_id' => $studentA->id,
            'subject_id' => $subjectA->id,
            'subject_code' => $subjectA->code,
            'subject_name' => $subjectA->name,
            'date' => '2026-11-10',
            'status' => 'Absent',
            'excused' => false,
        ]);
        Attendance::create([
            'user_id' => $studentA->id,
            'subject_id' => $subjectA->id,
            'subject_code' => $subjectA->code,
            'subject_name' => $subjectA->name,
            'date' => '2026-11-11',
            'status' => 'Absent',
            'excused' => true,
        ]);

        // Unrelated student returns 403
        $this->actingAs($teacherA)
            ->getJson(route('teacher.student.absences', $studentOther))
            ->assertStatus(403);

        // Teacher A only sees unexcused absence count = 1
        $this->actingAs($teacherA)
            ->getJson(route('teacher.student.absences', $studentA))
            ->assertOk()
            ->assertJsonCount(1)
            ->assertJsonFragment([
                'subject_code' => $subjectA->code,
                'count' => 1,
            ]);

        // Teacher B (no subjects) cannot probe studentA
        $this->flushSession();
        $this->actingAs($teacherB)
            ->getJson(route('teacher.student.absences', $studentA))
            ->assertStatus(403);
    }

    public function test_teacher_notifications_include_direct_account_notifications(): void
    {
        $teacher = $this->createTeacher();

        Notification::create([
            'user_id' => $teacher->id,
            'type' => 'calendar_invite',
            'subject_code' => null,
            'message' => 'Direct dean meeting invitation',
            'is_read' => false,
        ]);

        $this->actingAs($teacher)
            ->get(route('teacher.notifications'))
            ->assertOk()
            ->assertSee('Direct dean meeting invitation');
    }

    public function test_subject_schedules_parse_full_day_names_cleanly_and_destroy_closes_active_qr(): void
    {
        $teacher = $this->createTeacher();

        $this->actingAs($teacher)
            ->post(route('teacher.subjects.store'), [
                'code' => 'CS901',
                'name' => 'Algorithms',
                'year_level' => '2',
                'semester' => '1',
                'section' => 'A',
                'days' => 'Monday, Wednesday',
                'start_time' => '09:00',
                'end_time' => '10:30',
            ])
            ->assertRedirect(route('teacher.classroom.index'));

        $subject = Subject::where('code', 'CS901')->firstOrFail();
        $days = $subject->schedules()->pluck('day')->sort()->values()->all();
        $this->assertSame(['Monday', 'Wednesday'], $days);

        // Create an active QR session + active signed QR token, then delete subject
        $session = AttendanceSession::create([
            'subject_code' => $subject->code,
            'created_by' => $teacher->id,
            'token' => AttendanceSession::generateToken($subject->code),
            'session_code' => '123456',
            'expires_at' => now()->addMinutes(5),
            'session_ends_at' => now()->addHour(),
            'active' => true,
        ]);
        $token = AttendanceQrToken::create([
            'attendance_session_id' => $session->id,
            'active_session_id' => $session->id,
            'nonce' => bin2hex(random_bytes(32)),
            'generated_by' => $teacher->id,
            'generator_type' => 'teacher',
            'rotation_type' => 'show',
            'issued_at' => now(),
            'expires_at' => now()->addMinute(),
        ]);

        $this->actingAs($teacher)
            ->delete(route('teacher.subjects.destroy', $subject))
            ->assertRedirect(route('teacher.classroom.index'));

        $this->assertFalse((bool) $session->fresh()->active);
        $this->assertNull($token->fresh()->active_session_id);
        $this->assertNotNull($token->fresh()->invalidated_at);
    }

    public function test_qr_clockins_with_gps_disabled_does_not_mark_present_escaped_and_excludes_faculty_row(): void
    {
        Setting::set('feature.gps_verification', '0');

        $teacher = $this->createTeacher();
        $subject = $this->createSubject($teacher);
        $student = $this->createStudent();
        $todayManila = now('Asia/Manila')->toDateString();

        $session = AttendanceSession::create([
            'subject_code' => $subject->code,
            'created_by' => $teacher->id,
            'token' => AttendanceSession::generateToken($subject->code),
            'session_code' => '654321',
            'expires_at' => now()->addMinute(),
            'session_ends_at' => now()->addHour(),
            'active' => true,
            'radius_meters' => 0,
            'grace_period_minutes' => 5,
        ]);

        $studentAtt = Attendance::create([
            'user_id' => $student->id,
            'subject_id' => $subject->id,
            'subject_code' => $subject->code,
            'subject_name' => $subject->name,
            'session_id' => $session->id,
            'date' => $todayManila,
            'status' => 'Present',
            'time_in' => '09:00:00',
            'last_location_check_at' => now()->subMinutes(20),
            'monitoring_status' => 'active',
        ]);

        // Faculty excuse row for the teacher on the same subject & date
        Attendance::create([
            'user_id' => $teacher->id,
            'subject_id' => $subject->id,
            'subject_code' => $subject->code,
            'subject_name' => $subject->name,
            'date' => $todayManila,
            'status' => 'Absent',
            'excused' => false,
        ]);

        $this->actingAs($teacher)
            ->getJson(route('teacher.qr.clockins', ['session_id' => $session->id]))
            ->assertOk()
            ->assertJsonPath('stats.total_students', 1)
            ->assertJsonPath('stats.present', 1)
            ->assertJsonPath('stats.escaped', 0);

        $this->assertSame('Present', $studentAtt->fresh()->status);
    }

    public function test_qr_override_populates_fields_and_stop_session_is_idempotent(): void
    {
        $teacher = $this->createTeacher();
        $subject = $this->createSubject($teacher);
        $studentPresent = $this->createStudent();
        $studentAbsent = $this->createStudent();
        // This class has no time, so only a student placed in it can be absent.
        \Illuminate\Support\Facades\DB::table('enrollments')->insert(['user_id' => $studentAbsent->id, 'subject_id' => $subject->id, 'created_at' => now(), 'updated_at' => now()]);

        $session = AttendanceSession::create([
            'subject_code' => $subject->code,
            'created_by' => $teacher->id,
            'token' => AttendanceSession::generateToken($subject->code),
            'session_code' => '223344',
            'expires_at' => now()->addMinute(),
            'session_ends_at' => now()->addHour(),
            'active' => true,
            'radius_meters' => 0,
        ]);

        $this->actingAs($teacher)
            ->postJson(route('teacher.qr.override'), [
                'session_id' => $session->id,
                'student_id' => $studentPresent->id,
                'status' => 'Present',
            ])
            ->assertOk()
            ->assertJson(['success' => true, 'status' => 'Present']);

        $this->actingAs($teacher)
            ->postJson(route('teacher.qr.stop'), ['session_id' => $session->id])
            ->assertOk()
            ->assertJson(['success' => true]);

        $autoAbsent = Attendance::where('user_id', $studentAbsent->id)
            ->where('subject_code', $subject->code)
            ->firstOrFail();
        $this->assertSame('Absent', $autoAbsent->status);
        $this->assertSame($subject->name, $autoAbsent->subject_name);
        $this->assertSame($session->id, $autoAbsent->session_id);

        // Second stop call is idempotent
        $this->actingAs($teacher)
            ->postJson(route('teacher.qr.stop'), ['session_id' => $session->id])
            ->assertOk()
            ->assertJson(['success' => true, 'message' => 'Attendance session already stopped.']);
    }

    public function test_offline_attendance_sync_handles_excused_flag_protects_verified_rows_and_restores_soft_deleted(): void
    {
        Setting::set('feature.offline_attendance', '1');

        $teacher = $this->createTeacher();
        $subject = $this->createSubject($teacher);
        $studentA = $this->createStudent();
        $studentB = $this->createStudent();
        $studentC = $this->createStudent();

        // Student B already has a verified QR attendance
        Attendance::create([
            'user_id' => $studentB->id,
            'subject_id' => $subject->id,
            'subject_code' => $subject->code,
            'subject_name' => $subject->name,
            'date' => '2026-11-20',
            'status' => 'Present',
            'method' => 'qr',
        ]);

        // Student C had a soft-deleted row on the same date
        $softDeleted = Attendance::create([
            'user_id' => $studentC->id,
            'subject_id' => $subject->id,
            'subject_code' => $subject->code,
            'subject_name' => $subject->name,
            'date' => '2026-11-20',
            'status' => 'Absent',
            'method' => 'offline_sync',
        ]);
        $softDeleted->delete();

        $res = $this->actingAs($teacher)
            ->postJson(route('teacher.offline.sync'), [
                'records' => [
                    [
                        'local_id' => 'loc-1',
                        'subject_code' => $subject->code,
                        'user_id' => $studentA->id,
                        'status' => 'Excused',
                        'date' => '2026-11-20',
                    ],
                    [
                        'local_id' => 'loc-2',
                        'subject_code' => $subject->code,
                        'user_id' => $studentB->id,
                        'status' => 'Absent',
                        'date' => '2026-11-20',
                    ],
                    [
                        'local_id' => 'loc-3',
                        'subject_code' => $subject->code,
                        'user_id' => $studentC->id,
                        'status' => 'Present',
                        'date' => '2026-11-20',
                        'time' => '09:15',
                    ],
                ],
            ])
            ->assertOk();

        $this->assertSame(2, $res->json('summary.synced'));
        $this->assertSame(1, $res->json('summary.skipped'));

        $attA = Attendance::where('user_id', $studentA->id)->where('subject_code', $subject->code)->firstOrFail();
        $this->assertSame('Excused', $attA->status);
        $this->assertTrue((bool) $attA->excused);

        $attB = Attendance::where('user_id', $studentB->id)->where('subject_code', $subject->code)->firstOrFail();
        $this->assertSame('Present', $attB->status);

        $attC = Attendance::where('user_id', $studentC->id)->where('subject_code', $subject->code)->firstOrFail();
        $this->assertSame('Present', $attC->status);
        $this->assertSame('09:15:00', $attC->time_in);
    }

    public function test_attendance_correction_approval_clears_escape_fields_and_notifies_student(): void
    {
        $teacher = $this->createTeacher();
        $subject = $this->createSubject($teacher);
        $student = $this->createStudent();

        $attendance = Attendance::create([
            'user_id' => $student->id,
            'subject_id' => $subject->id,
            'subject_code' => $subject->code,
            'subject_name' => $subject->name,
            'date' => '2026-11-22',
            'status' => 'Escaped',
            'escaped_at' => now(),
            'outside_since' => now(),
            'consecutive_outside_count' => 3,
        ]);

        $correction = AttendanceCorrection::create([
            'attendance_id' => $attendance->id,
            'student_id' => $student->id,
            'reason' => 'GPS drifted inside building',
            'status' => 'pending',
        ]);

        $this->actingAs($teacher)
            ->postJson(route('teacher.corrections.update', $correction), [
                'action' => 'approve',
                'target_status' => 'Present',
                'notes' => 'Confirmed present in seat',
            ])
            ->assertOk()
            ->assertJson(['success' => true]);

        $attendance->refresh();
        $this->assertSame('Present', $attendance->status);
        $this->assertNull($attendance->escaped_at);
        $this->assertNull($attendance->outside_since);
        $this->assertSame(0, (int) $attendance->consecutive_outside_count);
        $this->assertNull($attendance->time_in, 'An earlier day has no known arrival time.');

        $this->assertTrue(
            Notification::where('user_id', $student->id)
                ->where('type', 'correction_approved')
                ->exists()
        );
    }

    public function test_session_extension_enforces_four_hour_cap_and_logs_timeline_event(): void
    {
        $teacher = $this->createTeacher();
        $subject = $this->createSubject($teacher);
        $this->scheduleClassNow($subject);

        $session = AttendanceSession::create([
            'subject_code' => $subject->code,
            'created_by' => $teacher->id,
            'token' => AttendanceSession::generateToken($subject->code),
            'session_code' => '778899',
            'expires_at' => now()->addMinute(),
            'session_ends_at' => now()->addHours(3)->addMinutes(50),
            'active' => true,
        ]);

        // Extending by 15 mins exceeds 4h cap from created_at -> 422
        $this->actingAs($teacher)
            ->postJson(route('teacher.qr.extend', $session), ['minutes' => 15])
            ->assertStatus(422);

        // Extending by 5 mins succeeds and logs to timeline
        $this->actingAs($teacher)
            ->postJson(route('teacher.qr.extend', $session), ['minutes' => 5])
            ->assertOk()
            ->assertJson(['success' => true]);

        $timeline = $this->actingAs($teacher)
            ->getJson(route('teacher.qr.timeline', $session))
            ->assertOk()
            ->json('events');

        $this->assertTrue(collect($timeline)->contains('action', 'session_extended'));
    }

    public function test_teacher_reports_enforce_subject_ownership_and_survive_malformed_dates(): void
    {
        $teacherA = $this->createTeacher();
        $teacherB = $this->createTeacher();
        $subjectA = $this->createSubject($teacherA);
        $subjectB = $this->createSubject($teacherB);

        // Passing another teacher's subject returns 403 on all report endpoints
        $this->actingAs($teacherA)->get(route('teacher.reports', ['subject' => $subjectB->code]))->assertForbidden();
        $this->actingAs($teacherA)->get(route('teacher.reports.pdf', ['subject' => $subjectB->code]))->assertForbidden();
        $this->actingAs($teacherA)->get(route('teacher.reports.csv', ['subject' => $subjectB->code]))->assertForbidden();
        $this->actingAs($teacherA)->get(route('teacher.reports.xlsx', ['subject' => $subjectB->code]))->assertForbidden();

        // Malformed date/month query strings do not crash report or PDF export
        $this->actingAs($teacherA)
            ->get(route('teacher.reports', ['type' => 'daily', 'subject' => $subjectA->code, 'date' => 'not-a-date']))
            ->assertOk();

        $this->actingAs($teacherA)
            ->get(route('teacher.reports.pdf', ['type' => 'monthly', 'subject' => $subjectA->code, 'month' => 'invalid-month']))
            ->assertOk();
    }

    public function test_classroom_attendance_clears_excused_on_absent_and_students_csv_respects_filters(): void
    {
        $teacher = $this->createTeacher();
        $subject = $this->createSubject($teacher, ['course' => null, 'section' => null]);
        $studentCS = $this->createStudent(['name' => 'Alice Computer', 'course' => 'BSCS', 'year_level' => '2', 'semester' => '1']);
        $studentIT = $this->createStudent(['name' => 'Bob Information', 'course' => 'BSIT', 'year_level' => '2', 'semester' => '1']);

        // Create an excused row, then overwrite to Absent via classroomStoreAttendance
        Attendance::create([
            'user_id' => $studentCS->id,
            'subject_id' => $subject->id,
            'subject_code' => $subject->code,
            'subject_name' => $subject->name,
            'date' => '2026-11-25',
            'status' => 'Excused',
            'excused' => true,
            'excuse_note' => 'Old note',
        ]);

        $this->actingAs($teacher)
            ->post(route('teacher.classroom.attendance.store', $subject->code), [
                'date' => '2026-11-25',
                'attendance' => [$studentCS->id => 'Absent'],
            ])
            ->assertRedirect();

        $updated = Attendance::where('user_id', $studentCS->id)->where('date', '2026-11-25')->firstOrFail();
        $this->assertSame('Absent', $updated->status);
        $this->assertFalse((bool) $updated->excused);
        $this->assertNull($updated->excuse_note);

        // Students CSV export respects course filter
        $csv = $this->actingAs($teacher)
            ->get(route('teacher.students.csv', ['course' => 'BSCS']))
            ->assertOk()
            ->streamedContent();
        $this->assertStringContainsString('Alice Computer', $csv);
        $this->assertStringNotContainsString('Bob Information', $csv);
    }

    public function test_teacher_dashboard_analytics_excludes_faculty_excuse_rows_and_counts_excused_as_attended(): void
    {
        $teacher = $this->createTeacher();
        $subject = $this->createSubject($teacher);
        $student = $this->createStudent();
        $today = now('Asia/Manila')->toDateString();

        // Teacher's own faculty excuse row must be excluded from student metrics
        Attendance::create([
            'user_id' => $teacher->id,
            'subject_id' => $subject->id,
            'subject_code' => $subject->code,
            'subject_name' => $subject->name,
            'date' => $today,
            'status' => 'Absent',
            'excused' => false,
        ]);

        // Student's excused absence counts as attended (not at-risk, not unexcused absent)
        Attendance::create([
            'user_id' => $student->id,
            'subject_id' => $subject->id,
            'subject_code' => $subject->code,
            'subject_name' => $subject->name,
            'date' => $today,
            'status' => 'Absent',
            'excused' => true,
        ]);

        $data = app(AnalyticsService::class)->getTeacherDashboardData(request(), $teacher);

        $this->assertSame(0, $data['totalAbsent']);
        $this->assertSame(100.0, (float) $data['overallAttendanceRate']);
        $this->assertTrue($data['atRiskStudents']->isEmpty());
        $this->assertFalse($data['recentAttendance']->contains('user_id', $teacher->id));
    }

    public function test_attendance_and_student_policies_enforce_teacher_subject_scoping(): void
    {
        $teacherA = $this->createTeacher();
        $teacherB = $this->createTeacher();
        $subjectA = $this->createSubject($teacherA);
        $studentA = $this->createStudent();
        $studentOther = $this->createStudent(['year_level' => '4', 'semester' => '2', 'course' => 'BSN', 'section' => 'Z']);

        $attA = Attendance::create([
            'user_id' => $studentA->id,
            'subject_id' => $subjectA->id,
            'subject_code' => $subjectA->code,
            'subject_name' => $subjectA->name,
            'date' => '2026-11-26',
            'status' => 'Present',
        ]);

        $this->assertTrue(Gate::forUser($teacherA)->allows('view', $attA));
        $this->assertTrue(Gate::forUser($teacherA)->allows('update', $attA));
        $this->assertFalse(Gate::forUser($teacherB)->allows('view', $attA));
        $this->assertFalse(Gate::forUser($teacherB)->allows('update', $attA));

        $studentPolicy = new \App\Policies\StudentPolicy();
        $this->assertTrue($studentPolicy->view($teacherA, $studentA));
        $this->assertFalse($studentPolicy->view($teacherA, $studentOther));
        $this->assertFalse($studentPolicy->view($teacherB, $studentA));
    }
}
