<?php

namespace Tests\Feature;

use App\Models\AcademicYear;
use App\Models\Attendance;
use App\Models\AttendanceCorrection;
use App\Models\AttendanceSession;
use App\Models\DeviceBinding;
use App\Models\Event;
use App\Models\ExcuseSubmission;
use App\Models\Holiday;
use App\Models\Notification;
use App\Models\Otp;
use App\Models\Schedule;
use App\Models\Setting;
use App\Models\Subject;
use App\Models\User;
use App\Services\DeviceBindingService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class StudentBackendHardeningTest extends TestCase
{
    use RefreshDatabase;

    private function createStudent(array $overrides = []): User
    {
        static $seq = 1;
        $n = $seq++;

        return User::forceCreate(array_merge([
            'name' => "Student Hardening {$n}",
            'student_number' => "2026-HARD-{$n}",
            'course' => 'BSCS',
            'year_level' => '2',
            'semester' => '1',
            'section' => 'A',
            'email' => "student.hardening{$n}@gmail.com",
            'password' => Hash::make('StrongPass#12345'),
            'role' => 'student',
            'is_active' => true,
            'student_registration_pending' => false,
        ], $overrides));
    }

    private function createTeacher(array $overrides = []): User
    {
        static $seq = 1;
        $n = $seq++;

        return User::forceCreate(array_merge([
            'name' => "Prof Hardening {$n}",
            'student_number' => "TCH-HARD-{$n}",
            'course' => 'FACULTY',
            'year_level' => '1',
            'email' => "prof.hardening{$n}@gmail.com",
            'password' => Hash::make('StrongPass#12345'),
            'role' => 'teacher',
            'is_active' => true,
        ], $overrides));
    }

    private function bindDeviceFor(User $student, string $rawKey = 'hardening-device-key-0001'): DeviceBinding
    {
        $service = app(DeviceBindingService::class);

        return DeviceBinding::forceCreate([
            'user_id' => $student->id,
            'device_hash' => $service->hashDeviceKey($rawKey),
            'device_name' => 'Test Device',
            'trust_score' => 95,
            'is_locked' => false,
        ]);
    }

    public function test_student_home_renders_cleanly_with_peer_biometric_enabled_and_links_to_peer_snap_index(): void
    {
        $teacher = $this->createTeacher();
        $student = $this->createStudent();

        $subject = Subject::create([
            'code' => 'CS301',
            'name' => 'Algorithms',
            'course' => 'BSCS',
            'year_level' => 2,
            'semester' => 1,
            'section' => 'A',
            'instructor_id' => $teacher->id,
        ]);

        $now = now('Asia/Manila');
        Schedule::create([
            'subject_id' => $subject->id,
            'day' => $now->format('l'),
            'start_time' => $now->copy()->subMinutes(5)->format('H:i:s'),
            'end_time' => $now->copy()->addMinutes(55)->format('H:i:s'),
            'room' => 'Room 201',
        ]);

        config()->set('peer_snap.enabled', true);
        config()->set('peer_snap.verifier_url', 'https://verifier.example.test');
        config()->set('peer_snap.verifier_token', 'test-token');
        config()->set('peer_snap.model_version', 'test-v1');

        $response = $this->actingAs($student)->get(route('home'));

        $response->assertOk();
        $response->assertSee(route('peer-snap.index'), false);
        $response->assertDontSee('mobile.peer-snap', false);
    }

    public function test_qr_process_scan_enforces_require_biometric_and_blocks_overwriting_escaped_or_excused(): void
    {
        $teacher = $this->createTeacher();
        $student = $this->createStudent();
        $rawKey = 'device-key-qr-scan-01';
        $this->bindDeviceFor($student, $rawKey);

        $subject = Subject::create([
            'code' => 'CS302',
            'name' => 'Operating Systems',
            'course' => 'BSCS',
            'year_level' => 2,
            'semester' => 1,
            'section' => 'A',
            'instructor_id' => $teacher->id,
        ]);
        $student->enrolledSubjects()->attach($subject->id);

        $session = AttendanceSession::create([
            'subject_code' => $subject->code,
            'created_by' => $teacher->id,
            'token' => bin2hex(random_bytes(16)),
            'session_code' => '654321',
            'expires_at' => now()->addMinutes(5),
            'session_ends_at' => now()->addMinutes(40),
            'active' => true,
            'radius_meters' => 0,
        ]);

        // 1. When require_biometric = 1, processScan must redirect to /qr/scan/{token} and NOT persist directly.
        Setting::set('require_biometric', '1');
        Setting::set('feature.gps_verification', '0');

        $bioRedirect = $this->actingAs($student)
            ->withHeader('X-Device-Key', $rawKey)
            ->postJson(route('qr.scan.process'), [
                'token' => $session->token,
            ]);

        $bioRedirect->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('verification_required', true)
            ->assertJsonPath('verification_url', route('qr.scan', $session->token, false));

        $this->assertDatabaseMissing('attendances', [
            'user_id' => $student->id,
            'subject_code' => $subject->code,
        ]);

        // 2. When require_biometric = 0 and student is marked Escaped, re-scanning must return 409 and preserve Escaped.
        Setting::set('require_biometric', '0');
        $todayManila = now('Asia/Manila')->toDateString();
        $escapedRecord = Attendance::create([
            'user_id' => $student->id,
            'subject_id' => $subject->id,
            'subject_code' => $subject->code,
            'subject_name' => $subject->name,
            'session_id' => $session->id,
            'date' => $todayManila,
            'status' => 'Escaped',
            'escaped_at' => now()->subMinutes(5),
            'monitoring_status' => 'escaped',
            'consecutive_outside_count' => 3,
        ]);

        $overwriteAttempt = $this->actingAs($student)
            ->withHeader('X-Device-Key', $rawKey)
            ->postJson(route('qr.scan.process'), [
                'token' => $session->token,
            ]);

        $overwriteAttempt->assertStatus(409)
            ->assertJsonPath('success', false)
            ->assertJsonPath('error_type', 'attendance_finalized')
            ->assertJsonPath('status', 'Escaped');

        $escapedRecord->refresh();
        $this->assertSame('Escaped', $escapedRecord->status);
        $this->assertNotNull($escapedRecord->escaped_at);
        $this->assertSame('escaped', $escapedRecord->monitoring_status);
    }

    public function test_attendance_store_enforces_biometric_active_session_holiday_and_never_overwrites_escaped(): void
    {
        $teacher = $this->createTeacher();
        $student = $this->createStudent();
        $rawKey = 'device-key-manual-store-01';
        $this->bindDeviceFor($student, $rawKey);

        $ay = AcademicYear::create([
            'name' => '2026-2027',
            'semester' => 1,
            'start_date' => now()->subMonths(2)->toDateString(),
            'end_date' => now()->addMonths(4)->toDateString(),
            'is_current' => true,
        ]);

        $subject = Subject::create([
            'code' => 'CS303',
            'name' => 'Networks',
            'course' => 'BSCS',
            'year_level' => 2,
            'semester' => 1,
            'section' => 'A',
            'instructor_id' => $teacher->id,
        ]);
        $student->enrolledSubjects()->attach($subject->id);

        $now = Carbon::today('Asia/Manila')->setTime(10, 10, 0);
        Carbon::setTestNow($now);

        try {
            Schedule::create([
                'subject_id' => $subject->id,
                'day' => $now->format('l'),
                'start_time' => $now->copy()->subMinutes(3)->format('H:i:s'),
                'end_time' => $now->copy()->addMinutes(55)->format('H:i:s'),
                'room' => 'Lab 1',
            ]);

            Setting::set('feature.gps_verification', '0');

            // 1. Blocked when require_biometric = 1
            Setting::set('require_biometric', '1');
            $this->actingAs($student)
                ->withHeader('X-Device-Key', $rawKey)
                ->postJson(route('attendance.store'), ['subject_code' => $subject->code])
                ->assertStatus(422);

            // 2. Blocked when no active session exists (even with GPS off and biometric off)
            Setting::set('require_biometric', '0');
            $this->actingAs($student)
                ->withHeader('X-Device-Key', $rawKey)
                ->postJson(route('attendance.store'), ['subject_code' => $subject->code])
                ->assertStatus(422)
                ->assertJsonPath('success', false);

            // 3. Blocked on declared holidays
            $holiday = Holiday::create([
                'date' => $now->toDateString(),
                'name' => 'Campus Foundation Day',
                'type' => 'school',
                'created_by' => $teacher->id,
            ]);
            $session = AttendanceSession::create([
                'subject_code' => $subject->code,
                'created_by' => $teacher->id,
                'token' => bin2hex(random_bytes(16)),
                'session_code' => '777888',
                'expires_at' => now()->addMinutes(5),
                'session_ends_at' => now()->addMinutes(40),
                'active' => true,
                'radius_meters' => 0,
            ]);

            $this->actingAs($student)
                ->withHeader('X-Device-Key', $rawKey)
                ->postJson(route('attendance.store'), ['subject_code' => $subject->code])
                ->assertStatus(422);

            $holiday->delete();

            // 4. Blocks overwriting an Escaped record
            $escaped = Attendance::create([
                'user_id' => $student->id,
                'subject_id' => $subject->id,
                'subject_code' => $subject->code,
                'session_id' => $session->id,
                'date' => $now->toDateString(),
                'status' => 'Escaped',
                'escaped_at' => now(),
                'monitoring_status' => 'escaped',
            ]);

            $this->actingAs($student)
                ->withHeader('X-Device-Key', $rawKey)
                ->postJson(route('attendance.store'), ['subject_code' => $subject->code])
                ->assertStatus(409);
            $this->assertSame('Escaped', $escaped->fresh()->status);

            // 5. Succeeds cleanly when no finalized row exists and records session_id + academic_year_id
            $escaped->forceDelete();

            $this->actingAs($student)
                ->withHeader('X-Device-Key', $rawKey)
                ->post(route('attendance.store'), ['subject_code' => $subject->code])
                ->assertRedirect();

            $created = Attendance::where('user_id', $student->id)
                ->where('subject_code', $subject->code)
                ->where('date', $now->toDateString())
                ->first();

            $this->assertNotNull($created);
            $this->assertSame('Present', $created->status);
            $this->assertSame($session->id, $created->session_id);
            $this->assertSame($ay->id, $created->academic_year_id);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_device_binding_blocks_unbind_while_locked_and_blocks_self_unlock_of_admin_lock(): void
    {
        $student = $this->createStudent();
        $binding = $this->bindDeviceFor($student, 'device-lock-test-key');

        // Admin-imposed lock
        $binding->lock('Admin fraud investigation', 'admin');

        // Student cannot unbind while locked (423)
        $this->actingAs($student)
            ->postJson(route('device.unbind'), ['password' => 'StrongPass#12345'])
            ->assertStatus(423);
        $this->assertDatabaseHas('device_bindings', ['id' => $binding->id, 'is_locked' => true]);

        // Student cannot self-unlock an admin lock (403)
        $this->actingAs($student)
            ->postJson(route('device.unlock'), ['password' => 'StrongPass#12345'])
            ->assertStatus(403);
        $this->assertTrue($binding->fresh()->isLocked());

        // Student cannot overwrite an admin lock with a student self-lock (403)
        $this->actingAs($student)
            ->postJson(route('device.lock'), ['reason' => 'My own lock'])
            ->assertStatus(403);
        $this->assertSame('admin', $binding->fresh()->locked_by_role);

        // Student self-lock blocks unbind (423) but allows self-unlock with password
        $binding->unlock();
        $this->actingAs($student)
            ->postJson(route('device.lock'), ['reason' => 'Lost phone'])
            ->assertOk()
            ->assertJsonPath('is_locked', true);

        $this->actingAs($student)
            ->postJson(route('device.unbind'), ['password' => 'StrongPass#12345'])
            ->assertStatus(423);

        $this->actingAs($student)
            ->postJson(route('device.unlock'), ['password' => 'StrongPass#12345'])
            ->assertOk()
            ->assertJsonPath('is_locked', false);

        $this->actingAs($student)
            ->postJson(route('device.unbind'), ['password' => 'StrongPass#12345'])
            ->assertOk()
            ->assertJsonPath('is_bound', false);
    }

    public function test_email_change_requires_current_password_and_binds_otp_to_pending_email(): void
    {
        $student = $this->createStudent(['email' => 'original.student@gmail.com']);
        $newEmail = 'updated.student@gmail.com';

        $otp = Otp::generateForEmail($newEmail, 'change_email', $student->id);
        $otpCode = $otp->code;

        // 1. Fails without current_password
        $this->actingAs($student)
            ->withSession(['pending_new_email' => $newEmail, 'pending_email_otp_target' => 'new'])
            ->post(route('otp.email.change'), [
                'new_email' => $newEmail,
                'otp' => $otpCode,
            ])
            ->assertSessionHasErrors('current_password');
        $this->assertSame('original.student@gmail.com', $student->fresh()->email);

        // 2. Fails when new_email does not match pending_new_email in session
        $this->actingAs($student)
            ->withSession(['pending_new_email' => $newEmail, 'pending_email_otp_target' => 'new'])
            ->post(route('otp.email.change'), [
                'new_email' => 'hijack.other@gmail.com',
                'otp' => $otpCode,
                'current_password' => 'StrongPass#12345',
            ])
            ->assertSessionHasErrors('new_email');
        $this->assertSame('original.student@gmail.com', $student->fresh()->email);

        // 3. Fails if wrong password supplied
        $this->actingAs($student)
            ->withSession(['pending_new_email' => $newEmail, 'pending_email_otp_target' => 'new'])
            ->post(route('otp.email.change'), [
                'new_email' => $newEmail,
                'otp' => $otpCode,
                'current_password' => 'WrongPass#99999',
            ])
            ->assertSessionHasErrors('current_password');

        // 4. Succeeds with matching password, matching pending_new_email, and valid OTP
        $this->actingAs($student)
            ->withSession(['pending_new_email' => $newEmail, 'pending_email_otp_target' => 'new'])
            ->post(route('otp.email.change'), [
                'new_email' => $newEmail,
                'otp' => $otpCode,
                'current_password' => 'StrongPass#12345',
            ])
            ->assertRedirect(route('settings'));

        $this->assertSame($newEmail, $student->fresh()->email);
    }

    public function test_student_calendar_search_invitees_and_store_meeting_enforce_privacy_and_role_limits(): void
    {
        $student = $this->createStudent(['name' => 'Requester Student']);
        $classmate = $this->createStudent(['name' => 'Target Classmate']);
        $pendingStudent = $this->createStudent(['name' => 'Target Pending', 'student_registration_pending' => true]);
        $inactiveStudent = $this->createStudent(['name' => 'Target Inactive', 'is_active' => false]);
        $admin = User::forceCreate([
            'name' => 'Target Admin',
            'email' => 'target.admin@gmail.com',
            'password' => Hash::make('StrongPass#12345'),
            'role' => 'admin',
            'is_active' => true,
        ]);

        // Empty query rejected (prevents bulk directory dump)
        $this->actingAs($student)
            ->getJson(route('student.calendar.search-invitees'))
            ->assertStatus(422);

        // Valid query returns only active non-pending student/teacher without email field
        $searchResp = $this->actingAs($student)
            ->getJson(route('student.calendar.search-invitees', ['q' => 'Target']))
            ->assertOk();

        $returnedIds = collect($searchResp->json('data'))->pluck('id')->all();
        $this->assertContains($classmate->id, $returnedIds);
        $this->assertNotContains($pendingStudent->id, $returnedIds);
        $this->assertNotContains($inactiveStudent->id, $returnedIds);
        $this->assertNotContains($admin->id, $returnedIds);
        $this->assertArrayNotHasKey('email', $searchResp->json('data.0'));

        // storeMeeting validates H:i and excludes admin/pending/inactive invitees
        $meetingResp = $this->actingAs($student)
            ->postJson(route('student.calendar.meetings.store'), [
                'name' => 'Study Group',
                'date' => now()->addDay()->toDateString(),
                'start_time' => '14:00',
                'end_time' => '15:00',
                'attendee_ids' => [$classmate->id, $admin->id, $pendingStudent->id, $inactiveStudent->id],
            ])
            ->assertOk()
            ->assertJsonPath('success', true);

        $event = Event::findOrFail($meetingResp->json('event.id'));
        $attendeeIds = $event->attendees()->pluck('users.id')->all();
        $this->assertSame([$classmate->id], $attendeeIds);
    }

    public function test_active_presence_session_does_not_mark_peer_biometric_student_as_escaped(): void
    {
        $teacher = $this->createTeacher();
        $student = $this->createStudent();

        $subject = Subject::create([
            'code' => 'CS304',
            'name' => 'Software Engineering',
            'course' => 'BSCS',
            'year_level' => 2,
            'semester' => 1,
            'section' => 'A',
            'instructor_id' => $teacher->id,
        ]);

        $session = AttendanceSession::create([
            'subject_code' => $subject->code,
            'created_by' => $teacher->id,
            'token' => bin2hex(random_bytes(16)),
            'session_code' => '222333',
            'expires_at' => now()->addMinutes(5),
            'session_ends_at' => now()->addMinutes(45),
            'active' => true,
            'classroom_lat' => 14.5995,
            'classroom_lng' => 120.9842,
            'radius_meters' => 50,
            'grace_period_minutes' => 5,
        ]);

        $attendance = Attendance::create([
            'user_id' => $student->id,
            'subject_id' => $subject->id,
            'subject_code' => $subject->code,
            'subject_name' => $subject->name,
            'session_id' => $session->id,
            'date' => now('Asia/Manila')->toDateString(),
            'status' => 'Present',
            'time_in' => now('Asia/Manila')->subMinutes(30)->format('H:i:s'),
            'checked_in_at' => now()->subMinutes(30),
            'last_location_check_at' => now()->subMinutes(30),
            'method' => 'peer_biometric',
            'verification_channel' => 'peer_biometric',
            'monitoring_status' => 'peer_verified',
        ]);

        $this->actingAs($student)
            ->getJson(route('student.presence.active'))
            ->assertOk()
            ->assertJsonPath('status', 'Present');

        $this->assertSame('Present', $attendance->fresh()->status);
        $this->assertNull($attendance->fresh()->escaped_at);
    }

    public function test_excuse_submission_prevents_orphaned_uploads_enforces_max_attachments_and_notifies_teacher_validly(): void
    {
        Storage::fake('local');

        $teacher = $this->createTeacher();
        $student = $this->createStudent();

        $subject = Subject::create([
            'code' => 'CS305',
            'name' => 'Database Systems',
            'course' => 'BSCS',
            'year_level' => 2,
            'semester' => 1,
            'section' => 'A',
            'instructor_id' => $teacher->id,
        ]);
        $student->enrolledSubjects()->attach($subject->id);

        $yesterday = now()->subDay()->toDateString();

        // 1. No eligible absence -> must NOT store uploaded file to disk
        $this->actingAs($student)->post(route('excuses.store_general'), [
            'subject_code' => $subject->code,
            'date' => $yesterday,
            'reason' => 'Medical',
            'description' => 'Had a fever.',
            'attachments' => [UploadedFile::fake()->create('note.pdf', 50, 'application/pdf')],
        ])->assertRedirect(route('excuses'));

        $this->assertEmpty(Storage::disk('local')->allFiles());

        // 2. Exceeding 5 attachments is rejected
        $sixFiles = [];
        for ($i = 1; $i <= 6; $i++) {
            $sixFiles[] = UploadedFile::fake()->create("doc{$i}.pdf", 10, 'application/pdf');
        }
        $this->actingAs($student)->post(route('excuses.store_general'), [
            'subject_code' => $subject->code,
            'date' => $yesterday,
            'reason' => 'Medical',
            'description' => 'Too many files.',
            'attachments' => $sixFiles,
        ])->assertSessionHasErrors('attachments');

        // 3. Valid absence creates 1 ExcuseSubmission and valid Notification columns; duplicate is blocked
        $absence = Attendance::create([
            'user_id' => $student->id,
            'subject_id' => $subject->id,
            'subject_code' => $subject->code,
            'subject_name' => $subject->name,
            'date' => $yesterday,
            'status' => 'Absent',
        ]);

        $this->actingAs($student)->post(route('excuses.store_general'), [
            'subject_code' => $subject->code,
            'date' => $yesterday,
            'reason' => 'Medical',
            'description' => 'Doctor visit.',
        ])->assertRedirect(route('excuses'))->assertSessionHas('success');

        $this->assertSame(1, ExcuseSubmission::where('attendance_id', $absence->id)->count());

        $notif = Notification::where('user_id', $teacher->id)
            ->where('type', 'excuse_submitted')
            ->first();
        $this->assertNotNull($notif);
        $this->assertSame($student->id, $notif->sent_by);
        $this->assertSame($student->id, $notif->related_user_id);
        $this->assertSame($subject->code, $notif->subject_code);

        // Second submission for same absence must not create duplicate
        $this->actingAs($student)->post(route('excuses.store_general'), [
            'subject_code' => $subject->code,
            'date' => $yesterday,
            'reason' => 'Medical',
            'description' => 'Duplicate attempt.',
        ])->assertRedirect(route('excuses'))->assertSessionHas('error');

        $this->assertSame(1, ExcuseSubmission::where('attendance_id', $absence->id)->count());
    }

    public function test_attendance_correction_notifies_teacher_and_prevents_duplicate_pending(): void
    {
        $teacher = $this->createTeacher();
        $student = $this->createStudent();

        $subject = Subject::create([
            'code' => 'CS306',
            'name' => 'Compilers',
            'course' => 'BSCS',
            'year_level' => 2,
            'semester' => 1,
            'section' => 'A',
            'instructor_id' => $teacher->id,
        ]);

        $attendance = Attendance::create([
            'user_id' => $student->id,
            'subject_id' => $subject->id,
            'subject_code' => $subject->code,
            'subject_name' => $subject->name,
            'date' => now()->subDay()->toDateString(),
            'status' => 'Absent',
        ]);

        $this->actingAs($student)
            ->postJson(route('corrections.store'), [
                'attendance_id' => $attendance->id,
                'reason' => 'I was present in row 2.',
            ])
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->assertSame(1, AttendanceCorrection::where('attendance_id', $attendance->id)->count());
        $this->assertDatabaseHas('notifications', [
            'user_id' => $teacher->id,
            'related_user_id' => $student->id,
            'subject_code' => $subject->code,
            'type' => 'correction_submitted',
        ]);

        // Duplicate pending correction rejected
        $this->actingAs($student)
            ->postJson(route('corrections.store'), [
                'attendance_id' => $attendance->id,
                'reason' => 'Duplicate request.',
            ])
            ->assertStatus(422);
    }

    public function test_classes_route_passes_subject_attendance_map_consistent_with_my_classes(): void
    {
        $teacher = $this->createTeacher();
        $student = $this->createStudent();

        $subject = Subject::create([
            'code' => 'CS307',
            'name' => 'HCI',
            'course' => 'BSCS',
            'year_level' => 2,
            'semester' => 1,
            'section' => 'A',
            'instructor_id' => $teacher->id,
        ]);
        $student->enrolledSubjects()->attach($subject->id);

        Attendance::create([
            'user_id' => $student->id,
            'subject_id' => $subject->id,
            'subject_code' => $subject->code,
            'subject_name' => $subject->name,
            'date' => now()->subDay()->toDateString(),
            'status' => 'Present',
            'time_in' => '09:00:00',
        ]);

        $resp = $this->actingAs($student)->get(route('classes.index'));
        $resp->assertOk();
        $resp->assertViewHas('subjectAttendanceMap', function ($map) use ($subject) {
            return isset($map[$subject->code])
                && $map[$subject->code]['count'] === 1
                && $map[$subject->code]['total'] === 1;
        });
    }

    public function test_anti_proxy_device_error_does_not_disclose_peer_student_name(): void
    {
        $teacher = $this->createTeacher();
        $studentA = $this->createStudent(['name' => 'Secret Peer Name']);
        $studentB = $this->createStudent(['name' => 'Second Student']);

        $subject = Subject::create([
            'code' => 'CS308',
            'name' => 'Information Assurance',
            'course' => 'BSCS',
            'year_level' => 2,
            'semester' => 1,
            'section' => 'A',
            'instructor_id' => $teacher->id,
        ]);
        $studentA->enrolledSubjects()->attach($subject->id);
        $studentB->enrolledSubjects()->attach($subject->id);

        $session = AttendanceSession::create([
            'subject_code' => $subject->code,
            'created_by' => $teacher->id,
            'token' => bin2hex(random_bytes(16)),
            'session_code' => '999111',
            'expires_at' => now()->addMinutes(5),
            'session_ends_at' => now()->addMinutes(30),
            'active' => true,
            'radius_meters' => 0,
        ]);

        $rawKey = 'shared-anti-proxy-key';
        $this->bindDeviceFor($studentA, $rawKey);
        $this->bindDeviceFor($studentB, $rawKey);

        Attendance::create([
            'user_id' => $studentA->id,
            'subject_id' => $subject->id,
            'subject_code' => $subject->code,
            'session_id' => $session->id,
            'date' => now('Asia/Manila')->toDateString(),
            'status' => 'Present',
            'time_in' => now('Asia/Manila')->format('H:i:s'),
        ]);

        Setting::set('anti_proxy_device_check', '1');

        $resp = $this->actingAs($studentB)
            ->withHeader('X-Device-Key', $rawKey)
            ->postJson(route('qr.scan.process'), ['token' => $session->token]);

        $resp->assertStatus(422)
            ->assertJsonPath('error_type', 'proxy_device_detected');
        $this->assertStringNotContainsString('Secret Peer Name', (string) $resp->json('message'));
    }

    public function test_student_settings_and_face_registration_do_not_confuse_avatar_upload_with_camera_face_enrollment(): void
    {
        $student = $this->createStudent();

        // Avatar-sourced ProfileFacePhoto (NOT camera-face-enrollment)
        \App\Models\ProfileFacePhoto::create([
            'user_id' => $student->id,
            'image_ciphertext' => \Illuminate\Support\Facades\Crypt::encryptString(base64_encode('avatar-bytes')),
            'mime_type' => 'image/jpeg',
            'source_path' => 'profile_images/avatar.jpg',
        ]);

        $this->actingAs($student)
            ->get(route('settings'))
            ->assertOk()
            ->assertViewHas('hasCameraFaceEnrollment', false);

        \Illuminate\Support\Facades\Vite::shouldReceive('asset')
            ->once()
            ->with('resources/js/attendance-face-guidance.js')
            ->andReturn('/build/assets/attendance-face-guidance.js');

        $this->actingAs($student)
            ->get(route('settings.biometrics.face'))
            ->assertOk()
            ->assertViewHas('hasCameraFaceEnrollment', false);
    }

    public function test_student_notifications_absence_tab_includes_absence_alert_records(): void
    {
        $student = $this->createStudent();

        Notification::create([
            'user_id' => $student->id,
            'type' => 'absence_alert',
            'subject_code' => 'CS101',
            'message' => 'Marked absent in CS101.',
            'is_read' => false,
        ]);

        $resp = $this->actingAs($student)->get(route('notifications', ['type' => 'absence']));
        $resp->assertOk();
        $resp->assertViewHas('counts', fn ($counts) => ($counts['absences'] ?? 0) === 1);
        $resp->assertSee('Marked absent in CS101.');
    }

    public function test_student_excuses_excludes_already_excused_and_future_absences(): void
    {
        $teacher = $this->createTeacher();
        $student = $this->createStudent();

        $subject = Subject::create([
            'code' => 'CS309',
            'name' => 'Discrete Math',
            'course' => 'BSCS',
            'year_level' => 2,
            'semester' => 1,
            'section' => 'A',
            'instructor_id' => $teacher->id,
        ]);
        $student->enrolledSubjects()->attach($subject->id);

        $alreadyExcused = Attendance::create([
            'user_id' => $student->id,
            'subject_id' => $subject->id,
            'subject_code' => $subject->code,
            'date' => now('Asia/Manila')->subDay()->toDateString(),
            'status' => 'Absent',
            'excused' => true,
        ]);

        $futureAbsence = Attendance::create([
            'user_id' => $student->id,
            'subject_id' => $subject->id,
            'subject_code' => $subject->code,
            'date' => now('Asia/Manila')->addDays(2)->toDateString(),
            'status' => 'Absent',
            'excused' => false,
        ]);

        $this->actingAs($student)
            ->get(route('excuses'))
            ->assertOk()
            ->assertViewHas('absentRecords', fn ($records) => $records->isEmpty());

        $this->actingAs($student)->get(route('excuses.create', $alreadyExcused))->assertForbidden();
        $this->actingAs($student)->get(route('excuses.create', $futureAbsence))->assertForbidden();

        $this->actingAs($student)
            ->post(route('excuses.store'), [
                'attendance_id' => $alreadyExcused->id,
                'reason' => 'Medical',
                'description' => 'Should be rejected because already excused.',
            ])
            ->assertRedirect(route('excuses'))
            ->assertSessionHas('error');

        $this->assertSame(0, ExcuseSubmission::count());
    }

    public function test_api_login_blocks_pending_registration_student_from_obtaining_sanctum_token(): void
    {
        $pendingStudent = $this->createStudent([
            'student_registration_pending' => true,
            'email' => 'pending.api.student@gmail.com',
        ]);

        $this->postJson('/api/login', [
            'identifier' => $pendingStudent->email,
            'password' => 'StrongPass#12345',
        ])
            ->assertStatus(403)
            ->assertJsonPath('code', 'registration_pending');

        $this->assertSame(0, $pendingStudent->tokens()->count());
    }

    public function test_api_otp_rejects_privileged_purposes_and_enforces_attempt_lockout(): void
    {
        $student = $this->createStudent(['email' => 'otp.api.hardening@gmail.com']);

        // Rejects privileged / internal purposes
        $this->postJson('/api/otp/send', [
            'email' => $student->email,
            'purpose' => 'admin_api_login',
        ])->assertStatus(422);

        $this->postJson('/api/otp/send', [
            'email' => $student->email,
            'purpose' => 'change_password',
        ])->assertStatus(422);

        $this->postJson('/api/otp/verify', [
            'email' => $student->email,
            'otp' => '123456',
            'purpose' => 'admin_api_login',
        ])->assertStatus(422);

        // Attempt lockout blocks matching even if valid OTP exists after MAX_VERIFY_ATTEMPTS failures
        $otp = Otp::generateForEmail($student->email, 'verification', $student->id);
        for ($i = 0; $i < Otp::MAX_VERIFY_ATTEMPTS; $i++) {
            Otp::recordFailedVerify($student->id, 'verification');
        }

        $this->postJson('/api/otp/verify', [
            'email' => $student->email,
            'otp' => $otp->code,
            'purpose' => 'verification',
        ])->assertStatus(422);
    }

    public function test_verify_presence_preserves_peer_biometric_status(): void
    {
        $teacher = $this->createTeacher();
        $student = $this->createStudent();
        $rawKey = 'peer-presence-key-01';
        $this->bindDeviceFor($student, $rawKey);

        $subject = Subject::create([
            'code' => 'CS310',
            'name' => 'AI',
            'course' => 'BSCS',
            'year_level' => 2,
            'semester' => 1,
            'section' => 'A',
            'instructor_id' => $teacher->id,
        ]);

        $session = AttendanceSession::create([
            'subject_code' => $subject->code,
            'created_by' => $teacher->id,
            'token' => bin2hex(random_bytes(16)),
            'session_code' => '444555',
            'expires_at' => now()->addMinutes(5),
            'session_ends_at' => now()->addMinutes(45),
            'active' => true,
            'classroom_lat' => 14.5995,
            'classroom_lng' => 120.9842,
            'radius_meters' => 50,
            'grace_period_minutes' => 5,
        ]);

        $attendance = Attendance::create([
            'user_id' => $student->id,
            'subject_id' => $subject->id,
            'subject_code' => $subject->code,
            'session_id' => $session->id,
            'date' => now('Asia/Manila')->toDateString(),
            'status' => 'Present',
            'time_in' => now('Asia/Manila')->subMinutes(20)->format('H:i:s'),
            'checked_in_at' => now()->subMinutes(20),
            'outside_since' => now()->subMinutes(15),
            'consecutive_outside_count' => 3,
            'method' => 'peer_biometric',
            'verification_channel' => 'peer_biometric',
            'monitoring_status' => 'peer_verified',
        ]);

        $this->actingAs($student)
            ->withHeader('X-Device-Key', $rawKey)
            ->postJson(route('student.presence.verify'), [
                'session_id' => $session->id,
                'error_code' => 'PERMISSION_DENIED',
            ])
            ->assertOk()
            ->assertJsonPath('status', 'Present')
            ->assertJsonPath('monitoring_status', 'peer_verified');

        $this->assertSame('Present', $attendance->fresh()->status);
    }

    public function test_calendar_data_validates_malformed_dates_and_parent_link_code_enforces_attempt_lockout(): void
    {
        $student = $this->createStudent();

        $this->actingAs($student)
            ->getJson(route('student.calendar.data', ['start' => 'not-a-date']))
            ->assertStatus(422)
            ->assertJsonValidationErrors('start');

        $parent = User::forceCreate([
            'name' => 'Parent Hardening',
            'email' => 'parent.hardening@gmail.com',
            'password' => Hash::make('StrongPass#12345'),
            'role' => 'parent',
            'is_active' => true,
        ]);

        $parentService = app(\App\Services\ParentService::class);
        $generated = $parentService->generateStudentLinkCode($student);
        $validCode = $generated['code'];
        $wrongCode = $validCode === '000000' ? '999999' : '000000';

        for ($i = 0; $i < Otp::MAX_VERIFY_ATTEMPTS; $i++) {
            try {
                $parentService->verifyAndLinkWithStudentCode($parent, $student->student_number, $wrongCode);
                $this->fail('Expected wrong link code to throw.');
            } catch (\Exception) {
                // expected
            }
        }

        // Valid code must now be invalidated after MAX_VERIFY_ATTEMPTS failures
        $this->expectException(\Exception::class);
        $parentService->verifyAndLinkWithStudentCode($parent, $student->student_number, $validCode);
    }
}
