<?php

namespace Tests\Feature;

use App\Events\AttendanceMarked;
use App\Listeners\SendParentAttendanceAlert;
use App\Mail\ParentDailyDigest;
use App\Models\Attendance;
use App\Models\Event;
use App\Models\ExcuseSubmission;
use App\Models\Notification;
use App\Models\Otp;
use App\Models\Subject;
use App\Models\User;
use App\Notifications\AbsenceAlert;
use App\Services\ParentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ParentBackendHardeningTest extends TestCase
{
    use RefreshDatabase;

    private function createParent(array $overrides = []): User
    {
        static $seq = 1;
        $n = $seq++;

        return User::forceCreate(array_merge([
            'name' => "Guardian Audit {$n}",
            'student_number' => "PAR-HARD-{$n}",
            'course' => 'PARENT',
            'year_level' => '1',
            'email' => "guardian.hard{$n}@gmail.com",
            'password' => Hash::make('StrongPass#12345'),
            'role' => 'parent',
            'is_active' => true,
            'student_registration_pending' => false,
        ], $overrides));
    }

    private function createStudent(array $overrides = []): User
    {
        static $seq = 1;
        $n = $seq++;

        return User::forceCreate(array_merge([
            'name' => "Child Audit {$n}",
            'student_number' => "2026-CHLD-{$n}",
            'course' => 'BSCS',
            'year_level' => '2',
            'semester' => '1',
            'section' => 'A',
            'email' => "child.hard{$n}@gmail.com",
            'phone' => '09179998888',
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
            'name' => "Prof Guardian {$n}",
            'student_number' => "TCH-PAR-{$n}",
            'course' => 'FACULTY',
            'year_level' => '1',
            'email' => "prof.par{$n}@gmail.com",
            'password' => Hash::make('StrongPass#12345'),
            'role' => 'teacher',
            'is_active' => true,
            'student_registration_pending' => false,
        ], $overrides));
    }

    private function createSubject(User $teacher, array $overrides = []): Subject
    {
        static $seq = 1;
        $n = $seq++;

        return Subject::create(array_merge([
            'code' => "PR{$n}01",
            'name' => "Parent Subject {$n}",
            'year_level' => '2',
            'semester' => '1',
            'course' => 'BSCS',
            'section' => 'A',
            'units' => 3,
            'instructor_id' => $teacher->id,
        ], $overrides));
    }

    public function test_parent_middleware_returns_json_401_and_403_for_api_and_xhr_requests(): void
    {
        $student = $this->createStudent();

        // Unauthenticated API request returns 401 JSON
        $this->getJson('/api/parent/dashboard')->assertStatus(401);

        // Non-parent authenticated on web JSON route returns 403 JSON (not 302 redirect)
        $this->actingAs($student, 'web')
            ->getJson(route('parent.calendar.data'))
            ->assertStatus(403)
            ->assertJson(['success' => false]);

        // Non-parent authenticated on API route returns 403 JSON (not 302 redirect)
        Sanctum::actingAs($student);
        $this->getJson('/api/parent/dashboard')
            ->assertStatus(403)
            ->assertJson(['success' => false]);
    }

    public function test_parent_api_dashboard_omits_student_pii_sets_no_store_and_counts_excused_properly(): void
    {
        $parent = $this->createParent();
        $teacher = $this->createTeacher();
        $subject = $this->createSubject($teacher);
        $child = $this->createStudent([
            'email' => 'secret.child@gmail.com',
            'phone' => '09991112222',
            'guardian_email' => $parent->email,
        ]);
        $parent->children()->attach($child->id);

        Attendance::create([
            'user_id' => $child->id,
            'subject_id' => $subject->id,
            'subject_code' => $subject->code,
            'subject_name' => $subject->name,
            'date' => now('Asia/Manila')->toDateString(),
            'status' => 'Absent',
            'excused' => true,
            'latitude' => 12.3456,
            'longitude' => 123.4567,
            'ip_address' => '203.0.113.10',
        ]);

        Sanctum::actingAs($parent);
        $response = $this->getJson('/api/parent/dashboard')->assertOk();
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));

        $item = $response->json('data.0');
        $this->assertArrayNotHasKey('email', $item['child']);
        $this->assertArrayNotHasKey('phone', $item['child']);
        $this->assertArrayNotHasKey('guardian_email', $item['child']);
        $this->assertArrayNotHasKey('latitude', $item['child']['recent_attendances'][0]);
        $this->assertArrayNotHasKey('ip_address', $item['child']['recent_attendances'][0]);
        $this->assertSame(0, $item['stats']['absent']);
        $this->assertSame(1, $item['stats']['excused']);
        $this->assertSame(100, $item['stats']['rate']);
        $this->assertSame(1, $item['stats']['streak']);
    }

    public function test_parent_api_child_detail_blocks_idor_and_handles_null_excused_filter(): void
    {
        $parent = $this->createParent();
        $teacher = $this->createTeacher();
        $subject = $this->createSubject($teacher);
        $ownChild = $this->createStudent();
        $otherChild = $this->createStudent();
        $parent->children()->attach($ownChild->id);

        Attendance::create([
            'user_id' => $ownChild->id,
            'subject_id' => $subject->id,
            'subject_code' => $subject->code,
            'subject_name' => $subject->name,
            'date' => '2026-11-15',
            'status' => 'Present',
            'excused' => false,
        ]);
        Attendance::create([
            'user_id' => $ownChild->id,
            'subject_id' => $subject->id,
            'subject_code' => $subject->code,
            'subject_name' => $subject->name,
            'date' => '2026-11-16',
            'status' => 'Excused',
            'excused' => true,
        ]);

        Sanctum::actingAs($parent);

        // Unauthorized child returns 403
        $this->getJson("/api/parent/child/{$otherChild->id}")->assertStatus(403);

        // Excused filter returns Excused row; Present filter returns Present row
        $this->getJson("/api/parent/child/{$ownChild->id}?status=Excused")
            ->assertOk()
            ->assertJsonCount(1, 'data.data');
        $this->getJson("/api/parent/child/{$ownChild->id}?status=Present")
            ->assertOk()
            ->assertJsonCount(1, 'data.data');
    }

    public function test_parent_link_otp_prevents_student_enumeration_and_links_atomically(): void
    {
        $parent = $this->createParent();
        $student = $this->createStudent(['student_number' => '2026-LINK-900']);
        $inactiveStudent = $this->createStudent(['student_number' => '2026-INACT-901', 'is_active' => false]);

        // Unknown and inactive student numbers return the same neutral success response (no enumeration)
        $unknownRes = $this->actingAs($parent)
            ->postJson(route('parent.link.send-otp'), ['student_number' => 'NO-SUCH-ID'])
            ->assertOk()
            ->json('message');

        $inactiveRes = $this->actingAs($parent)
            ->postJson(route('parent.link.send-otp'), ['student_number' => $inactiveStudent->student_number])
            ->assertOk()
            ->json('message');

        $this->assertSame($unknownRes, $inactiveRes);

        // Verify OTP for nonexistent student returns neutral 422
        $this->actingAs($parent)
            ->postJson(route('parent.link.verify-otp'), [
                'student_number' => 'NO-SUCH-ID',
                'otp' => '123456',
            ])
            ->assertStatus(422)
            ->assertJson(['message' => 'Invalid student ID or expired confirmation code.']);

        // Valid OTP links atomically and marks OTP used
        $otp = Otp::generate($student->id, 'parent_link');
        $this->actingAs($parent)
            ->postJson(route('parent.link.verify-otp'), [
                'student_number' => $student->student_number,
                'otp' => $otp->code,
            ])
            ->assertOk()
            ->assertJson(['success' => true]);

        $this->assertTrue($parent->children()->where('student_id', $student->id)->exists());
        $this->assertTrue((bool) $otp->fresh()->used);
        $this->assertSame($parent->email, $student->fresh()->guardian_email);

        // Reusing same OTP after linking fails cleanly
        $this->actingAs($parent)
            ->postJson(route('parent.link.verify-otp'), [
                'student_number' => $student->student_number,
                'otp' => $otp->code,
            ])
            ->assertStatus(422);
    }

    public function test_parent_unlink_blocks_unlinked_student_and_clears_guardian_email(): void
    {
        $parent = $this->createParent();
        $linkedChild = $this->createStudent(['guardian_email' => $parent->email]);
        $strangerChild = $this->createStudent();
        $parent->children()->attach($linkedChild->id);

        // Attempting to unlink a stranger's child returns 403
        $this->actingAs($parent)
            ->postJson(route('parent.link.unlink'), ['student_id' => $strangerChild->id])
            ->assertStatus(403);

        // Unlinking own child succeeds and clears guardian_email
        $this->actingAs($parent)
            ->postJson(route('parent.link.unlink'), ['student_id' => $linkedChild->id])
            ->assertOk()
            ->assertJson(['success' => true]);

        $this->assertFalse($parent->children()->where('student_id', $linkedChild->id)->exists());
        $this->assertNull($linkedChild->fresh()->guardian_email);
    }

    public function test_parent_excuse_submission_notifies_teacher_blocks_already_excused_and_future_dates(): void
    {
        Storage::fake('local');

        $parent = $this->createParent(['name' => 'Maria Guardian']);
        $teacher = $this->createTeacher();
        $subject = $this->createSubject($teacher);
        $child = $this->createStudent();
        $stranger = $this->createStudent();
        $parent->children()->attach($child->id);

        $eligibleAtt = Attendance::create([
            'user_id' => $child->id,
            'subject_id' => $subject->id,
            'subject_code' => $subject->code,
            'subject_name' => $subject->name,
            'date' => now('Asia/Manila')->toDateString(),
            'status' => 'Absent',
            'excused' => false,
        ]);

        $alreadyExcusedAtt = Attendance::create([
            'user_id' => $child->id,
            'subject_id' => $subject->id,
            'subject_code' => $subject->code,
            'subject_name' => $subject->name,
            'date' => now('Asia/Manila')->subDay()->toDateString(),
            'status' => 'Absent',
            'excused' => true,
        ]);

        $futureAtt = Attendance::create([
            'user_id' => $child->id,
            'subject_id' => $subject->id,
            'subject_code' => $subject->code,
            'subject_name' => $subject->name,
            'date' => now('Asia/Manila')->addDays(3)->toDateString(),
            'status' => 'Absent',
            'excused' => false,
        ]);

        $strangerAtt = Attendance::create([
            'user_id' => $stranger->id,
            'subject_id' => $subject->id,
            'subject_code' => $subject->code,
            'subject_name' => $subject->name,
            'date' => now('Asia/Manila')->toDateString(),
            'status' => 'Absent',
            'excused' => false,
        ]);

        // Stranger's child attendance returns 403
        $this->actingAs($parent)
            ->post(route('parent.excuse.store'), [
                'attendance_id' => $strangerAtt->id,
                'reason' => 'Not my child',
            ])
            ->assertStatus(403);

        // Already excused & future dated attendances are blocked
        $this->actingAs($parent)
            ->post(route('parent.excuse.store'), [
                'attendance_id' => $alreadyExcusedAtt->id,
                'reason' => 'Already excused',
            ])
            ->assertSessionHas('error');

        $this->actingAs($parent)
            ->post(route('parent.excuse.store'), [
                'attendance_id' => $futureAtt->id,
                'reason' => 'Future absence',
            ])
            ->assertSessionHas('error');

        $this->assertSame(0, ExcuseSubmission::count());

        // Eligible attendance succeeds, stores Parent/Guardian description, and notifies teacher
        $this->actingAs($parent)
            ->post(route('parent.excuses.store_general'), [
                'attendance_id' => $eligibleAtt->id,
                'reason' => 'High fever with doctor note',
                'document' => UploadedFile::fake()->create('note.pdf', 100, 'application/pdf'),
            ])
            ->assertRedirect(route('parent.excuses'));

        $submission = ExcuseSubmission::where('attendance_id', $eligibleAtt->id)->firstOrFail();
        $this->assertStringContainsString('Parent/Guardian', (string) $submission->description);
        $this->assertTrue(
            Notification::where('user_id', $teacher->id)
                ->where('type', 'excuse_submitted')
                ->where('subject_code', $subject->code)
                ->exists()
        );
    }

    public function test_parent_general_excuse_form_excludes_already_excused_and_future_attendances(): void
    {
        $parent = $this->createParent();
        $teacher = $this->createTeacher();
        $subject = $this->createSubject($teacher);
        $child = $this->createStudent();
        $parent->children()->attach($child->id);

        $eligible = Attendance::create([
            'user_id' => $child->id,
            'subject_id' => $subject->id,
            'subject_code' => $subject->code,
            'subject_name' => $subject->name,
            'date' => now('Asia/Manila')->toDateString(),
            'status' => 'Absent',
            'excused' => false,
        ]);
        $excused = Attendance::create([
            'user_id' => $child->id,
            'subject_id' => $subject->id,
            'subject_code' => $subject->code,
            'subject_name' => $subject->name,
            'date' => now('Asia/Manila')->subDay()->toDateString(),
            'status' => 'Absent',
            'excused' => true,
        ]);
        $future = Attendance::create([
            'user_id' => $child->id,
            'subject_id' => $subject->id,
            'subject_code' => $subject->code,
            'subject_name' => $subject->name,
            'date' => now('Asia/Manila')->addDays(2)->toDateString(),
            'status' => 'Absent',
            'excused' => false,
        ]);

        $response = $this->actingAs($parent)->get(route('parent.excuses.create_general'))->assertOk();
        $loadedChildren = $response->viewData('children');
        $loadedIds = $loadedChildren->first()->attendances->pluck('id')->all();

        $this->assertContains($eligible->id, $loadedIds);
        $this->assertNotContains($excused->id, $loadedIds);
        $this->assertNotContains($future->id, $loadedIds);
    }

    public function test_parent_excuse_comment_notifies_teacher_and_blocks_foreign_excuse(): void
    {
        $parent = $this->createParent();
        $teacher = $this->createTeacher();
        $subject = $this->createSubject($teacher);
        $child = $this->createStudent();
        $stranger = $this->createStudent();
        $parent->children()->attach($child->id);

        $ownAtt = Attendance::create([
            'user_id' => $child->id,
            'subject_id' => $subject->id,
            'subject_code' => $subject->code,
            'subject_name' => $subject->name,
            'date' => '2026-11-18',
            'status' => 'Absent',
        ]);
        $ownExcuse = ExcuseSubmission::create([
            'user_id' => $child->id,
            'attendance_id' => $ownAtt->id,
            'reason' => 'Illness',
            'description' => 'Sick at home',
            'status' => 'pending',
        ]);

        $strangerAtt = Attendance::create([
            'user_id' => $stranger->id,
            'subject_id' => $subject->id,
            'subject_code' => $subject->code,
            'subject_name' => $subject->name,
            'date' => '2026-11-18',
            'status' => 'Absent',
        ]);
        $strangerExcuse = ExcuseSubmission::create([
            'user_id' => $stranger->id,
            'attendance_id' => $strangerAtt->id,
            'reason' => 'Private',
            'description' => 'Private reason',
            'status' => 'pending',
        ]);

        $this->actingAs($parent)->get(route('parent.excuse.show', $strangerExcuse))->assertStatus(403);
        $this->actingAs($parent)->post(route('parent.excuse.comment', $strangerExcuse), ['body' => 'Probe'])->assertStatus(403);

        $this->actingAs($parent)
            ->post(route('parent.excuse.comment', $ownExcuse), ['body' => 'Doctor letter attached.'])
            ->assertRedirect();

        $this->assertTrue(
            Notification::where('user_id', $teacher->id)
                ->where('type', 'excuse_comment')
                ->where('related_user_id', $child->id)
                ->exists()
        );
    }

    public function test_parent_notifications_hide_archived_and_preserve_child_read_state(): void
    {
        $parent = $this->createParent();
        $child = $this->createStudent();
        $parent->children()->attach($child->id);

        Notification::create([
            'user_id' => $parent->id,
            'type' => 'absence_alert',
            'message' => 'Archived old parent alert',
            'is_read' => false,
            'archived_at' => now(),
        ]);

        $childAlreadyRead = Notification::create([
            'user_id' => $child->id,
            'type' => 'absence_alert',
            'message' => 'Child already read this alert',
            'is_read' => true,
        ]);

        $childUnread = Notification::create([
            'user_id' => $child->id,
            'type' => 'absence_alert',
            'message' => 'Active unread child alert',
            'is_read' => false,
        ]);

        $response = $this->actingAs($parent)
            ->get(route('parent.notifications', ['type' => 'absence']))
            ->assertOk()
            ->assertDontSee('Archived old parent alert')
            ->assertSee('Child already read this alert')
            ->assertSee('Active unread child alert');

        $notifs = $response->viewData('notifications')->getCollection()->keyBy('id');
        $this->assertTrue((bool) $notifs[$childAlreadyRead->id]->is_read);
        $this->assertFalse((bool) $notifs[$childUnread->id]->is_read);

        // Marking all read clears unread state
        $this->actingAs($parent)->postJson(route('parent.notifications.read'))->assertOk();
        $after = $this->actingAs($parent)->get(route('parent.notifications'))->viewData('notifications')->getCollection()->keyBy('id');
        $this->assertTrue((bool) $after[$childUnread->id]->is_read);
    }

    public function test_event_visibility_and_parent_calendar_do_not_leak_unrelated_class_or_exam_events(): void
    {
        $teacher = $this->createTeacher();
        $ownSubject = $this->createSubject($teacher, ['course' => 'BSCS', 'year_level' => '2', 'semester' => '1', 'section' => 'A']);
        $foreignSubject = $this->createSubject($teacher, ['course' => 'BSN', 'year_level' => '4', 'semester' => '2', 'section' => 'Z']);

        $parentLinked = $this->createParent();
        $parentUnlinked = $this->createParent();
        $child = $this->createStudent(['course' => 'BSCS', 'year_level' => '2', 'semester' => '1', 'section' => 'A']);
        $parentLinked->children()->attach($child->id);

        $today = now('Asia/Manila')->toDateString();

        Event::create([
            'name' => 'BSCS Midterm Exam',
            'date' => $today,
            'start_time' => '09:00:00',
            'end_time' => '11:00:00',
            'type' => 'exam',
            'status' => 'scheduled',
            'class_id' => $ownSubject->id,
            'organizer_id' => $teacher->id,
            'created_by' => $teacher->id,
        ]);
        Event::create([
            'name' => 'Secret Nursing Practical Exam',
            'date' => $today,
            'start_time' => '13:00:00',
            'end_time' => '15:00:00',
            'type' => 'exam',
            'status' => 'scheduled',
            'class_id' => $foreignSubject->id,
            'organizer_id' => $teacher->id,
            'created_by' => $teacher->id,
        ]);
        Event::create([
            'name' => 'Campus Intramurals',
            'date' => $today,
            'start_time' => '08:00:00',
            'end_time' => '17:00:00',
            'type' => 'school_event',
            'status' => 'scheduled',
            'organizer_id' => $teacher->id,
            'created_by' => $teacher->id,
        ]);

        // Linked parent sees child's BSCS exam + school event, NEVER Nursing exam
        $linkedTitles = collect($this->actingAs($parentLinked)->getJson(route('parent.calendar.data', ['child_id' => $child->id]))->assertOk()->json())
            ->pluck('title')->all();
        $this->assertContains('BSCS Midterm Exam', $linkedTitles);
        $this->assertContains('Campus Intramurals', $linkedTitles);
        $this->assertNotContains('Secret Nursing Practical Exam', $linkedTitles);

        // Unlinked parent sees Campus Intramurals, NEVER ANY class/exam events
        $this->flushSession();
        $unlinkedTitles = collect($this->actingAs($parentUnlinked)->getJson(route('parent.calendar.data'))->assertOk()->json())
            ->pluck('title')->all();
        $this->assertContains('Campus Intramurals', $unlinkedTitles);
        $this->assertNotContains('BSCS Midterm Exam', $unlinkedTitles);
        $this->assertNotContains('Secret Nursing Practical Exam', $unlinkedTitles);
    }

    public function test_parent_calendar_data_validates_malformed_dates_and_blocks_foreign_child_id(): void
    {
        $parent = $this->createParent();
        $stranger = $this->createStudent();

        $this->actingAs($parent)
            ->getJson(route('parent.calendar.data', ['start' => 'not-a-date']))
            ->assertStatus(422);

        $this->actingAs($parent)
            ->getJson(route('parent.calendar.data', ['child_id' => $stranger->id]))
            ->assertStatus(403);
    }

    public function test_parent_profile_update_blocks_password_and_email_otp_bypass_and_saves_preferences(): void
    {
        $parent = $this->createParent([
            'email' => 'guardian.safe@gmail.com',
            'password' => Hash::make('OriginalPass#12345'),
        ]);

        $this->actingAs($parent)
            ->post(route('parent.profile.update'), [
                'name' => 'Updated Guardian',
                'phone' => '+63 917 555 0101',
                'email' => 'hijack@gmail.com',
                'current_password' => 'OriginalPass#12345',
                'password' => 'BypassedPass#99999',
                'password_confirmation' => 'BypassedPass#99999',
                'email_notifications' => '1',
            ])
            ->assertRedirect();

        $parent->refresh();
        $this->assertSame('Updated Guardian', $parent->name);
        $this->assertSame('guardian.safe@gmail.com', $parent->email);
        $this->assertTrue(Hash::check('OriginalPass#12345', $parent->password));
        $this->assertTrue((bool) ($parent->notification_preferences['email_notifications'] ?? false));
        $this->assertFalse((bool) ($parent->notification_preferences['push_notifications'] ?? true));
    }

    public function test_parent_email_change_synchronizes_linked_children_guardian_email(): void
    {
        $parent = $this->createParent([
            'email' => 'old.guardian@gmail.com',
            'password' => Hash::make('StrongPass#12345'),
        ]);
        $child = $this->createStudent(['guardian_email' => 'old.guardian@gmail.com']);
        $parent->children()->attach($child->id);

        $otp = Otp::generate($parent->id, 'change_email');

        $this->actingAs($parent)
            ->withSession([
                'pending_email_otp_target' => 'current',
                'pending_new_email' => 'new.guardian@gmail.com',
            ])
            ->post(route('otp.email.change'), [
                'otp' => $otp->code,
                'new_email' => 'new.guardian@gmail.com',
                'current_password' => 'StrongPass#12345',
            ])
            ->assertRedirect();

        $this->assertSame('new.guardian@gmail.com', $parent->fresh()->email);
        $this->assertSame('new.guardian@gmail.com', $child->fresh()->guardian_email);
    }

    public function test_send_parent_attendance_alert_sets_related_user_type_and_respects_preferences(): void
    {
        $teacher = $this->createTeacher();
        $subject = $this->createSubject($teacher);
        $child = $this->createStudent();
        $parentActive = $this->createParent(['notification_preferences' => ['push_notifications' => true]]);
        $parentOptOut = $this->createParent(['notification_preferences' => ['push_notifications' => false]]);
        $child->parents()->attach([$parentActive->id, $parentOptOut->id]);

        $attendance = Attendance::create([
            'user_id' => $child->id,
            'subject_id' => $subject->id,
            'subject_code' => $subject->code,
            'subject_name' => $subject->name,
            'date' => now('Asia/Manila')->toDateString(),
            'status' => 'Absent',
            'excused' => false,
        ]);

        (new SendParentAttendanceAlert())->handle(new AttendanceMarked($attendance));

        $alert = Notification::where('user_id', $parentActive->id)->first();
        $this->assertNotNull($alert);
        $this->assertSame('absence_alert', $alert->type);
        $this->assertSame($child->id, (int) $alert->related_user_id);

        $this->assertFalse(Notification::where('user_id', $parentOptOut->id)->exists());
    }

    public function test_qr_or_code_checkin_notifies_linked_parents_once(): void
    {
        $teacher = $this->createTeacher();
        $subject = $this->createSubject($teacher);
        $child = $this->createStudent();
        $parentActive = $this->createParent(['notification_preferences' => ['push_notifications' => true]]);
        $parentOptOut = $this->createParent(['notification_preferences' => ['push_notifications' => false]]);
        $child->parents()->attach([$parentActive->id, $parentOptOut->id]);

        $attendance = Attendance::create([
            'user_id' => $child->id,
            'subject_id' => $subject->id,
            'subject_code' => $subject->code,
            'subject_name' => $subject->name,
            'date' => now('Asia/Manila')->toDateString(),
            'time_in' => '07:42:00',
            'status' => 'Present',
            'excused' => false,
        ]);

        $listener = new SendParentAttendanceAlert();

        // A generic/manual attendance event does not generate a QR/code notice.
        $listener->handle(new AttendanceMarked($attendance));
        $this->assertFalse(Notification::where('user_id', $parentActive->id)->exists());

        // Both successful QR scans and code entry use this same opted-in event.
        $event = new AttendanceMarked($attendance, notifyParentOnPresent: true);
        $listener->handle($event);
        $listener->handle($event);

        $alert = Notification::where('user_id', $parentActive->id)->first();
        $this->assertNotNull($alert);
        $this->assertSame('checkin', $alert->type);
        $this->assertSame($child->id, (int) $alert->related_user_id);
        $this->assertSame($subject->code, $alert->subject_code);
        $this->assertStringContainsString($child->name, $alert->message);
        $this->assertStringContainsString($subject->name, $alert->message);
        $this->assertStringContainsString('7:42 AM', $alert->message);
        $this->assertSame(1, Notification::where('user_id', $parentActive->id)->count());
        $this->assertFalse(Notification::where('user_id', $parentOptOut->id)->exists());
    }

    public function test_send_parent_digests_skips_inactive_and_opted_out_parents(): void
    {
        Mail::fake();

        $teacher = $this->createTeacher();
        $subject = $this->createSubject($teacher);
        $child = $this->createStudent();

        $activeParent = $this->createParent(['email' => 'active.digest@gmail.com', 'is_active' => true, 'notification_preferences' => ['email_notifications' => true]]);
        $optedOutParent = $this->createParent(['email' => 'optout.digest@gmail.com', 'is_active' => true, 'notification_preferences' => ['email_notifications' => false]]);
        $inactiveParent = $this->createParent(['email' => 'inactive.digest@gmail.com', 'is_active' => false]);

        $child->parents()->attach([$activeParent->id, $optedOutParent->id, $inactiveParent->id]);

        Attendance::create([
            'user_id' => $child->id,
            'subject_id' => $subject->id,
            'subject_code' => $subject->code,
            'subject_name' => $subject->name,
            'date' => now('Asia/Manila')->toDateString(),
            'status' => 'Present',
        ]);

        $this->artisan('app:send-parent-digests')->assertExitCode(0);

        Mail::assertSent(ParentDailyDigest::class, fn ($m) => $m->hasTo('active.digest@gmail.com'));
        Mail::assertNotSent(ParentDailyDigest::class, fn ($m) => $m->hasTo('optout.digest@gmail.com'));
        Mail::assertNotSent(ParentDailyDigest::class, fn ($m) => $m->hasTo('inactive.digest@gmail.com'));
    }

    public function test_parent_report_pdf_downloads_cleanly_and_blocks_foreign_child(): void
    {
        $parent = $this->createParent();
        $teacher = $this->createTeacher();
        $subject = $this->createSubject($teacher);
        $child = $this->createStudent(['student_number' => '2026/A..B']);
        $stranger = $this->createStudent();
        $parent->children()->attach($child->id);

        Attendance::create([
            'user_id' => $child->id,
            'subject_id' => $subject->id,
            'subject_code' => $subject->code,
            'subject_name' => $subject->name,
            'date' => now('Asia/Manila')->toDateString(),
            'status' => 'Absent',
            'excused' => true,
        ]);

        $this->actingAs($parent)->get(route('parent.child.report', $stranger))->assertStatus(403);

        $res = $this->actingAs($parent)->get(route('parent.child.report', $child))->assertOk();
        $disposition = (string) $res->headers->get('Content-Disposition');
        $this->assertStringNotContainsString('..', $disposition);
        $this->assertStringContainsString('Attendance_Report_2026_A_B.pdf', $disposition);
    }

    public function test_absence_alert_respects_email_opt_out_preference(): void
    {
        $student = $this->createStudent();
        $parentOptedOut = $this->createParent(['notification_preferences' => ['email_notifications' => false]]);
        $parentAllowed = $this->createParent(['notification_preferences' => ['email_notifications' => true]]);

        $att = Attendance::create([
            'user_id' => $student->id,
            'subject_code' => 'CS101',
            'date' => '2026-11-24',
            'status' => 'Absent',
        ]);

        $alert = new AbsenceAlert($att);
        $this->assertNotContains('mail', $alert->via($parentOptedOut));
        $this->assertContains('mail', $alert->via($parentAllowed));
    }

    public function test_guest_excuse_blocks_already_excused_and_respects_parent_notification_preferences(): void
    {
        $teacher = $this->createTeacher();
        $subject = $this->createSubject($teacher);
        $child = $this->createStudent();
        $parentActive = $this->createParent(['notification_preferences' => ['push_notifications' => true]]);
        $parentOptOut = $this->createParent(['notification_preferences' => ['push_notifications' => false]]);
        $parentInactive = $this->createParent(['is_active' => false]);
        $child->parents()->attach([$parentActive->id, $parentOptOut->id, $parentInactive->id]);

        $alreadyExcused = Attendance::create([
            'user_id' => $child->id,
            'subject_id' => $subject->id,
            'subject_code' => $subject->code,
            'subject_name' => $subject->name,
            'date' => now('Asia/Manila')->toDateString(),
            'status' => 'Absent',
            'excused' => true,
        ]);

        $excusedFormUrl = URL::temporarySignedRoute('guest.excuse', now()->addHour(), ['attendance' => $alreadyExcused->id]);
        $excusedPostUrl = URL::temporarySignedRoute('guest.excuse.store', now()->addHour(), ['attendance' => $alreadyExcused->id]);

        $this->get($excusedFormUrl)->assertOk()->assertSee('already been marked as excused');
        $this->post($excusedPostUrl, ['reason' => 'Already handled excuse letter'])->assertStatus(422);

        $eligible = Attendance::create([
            'user_id' => $child->id,
            'subject_id' => $subject->id,
            'subject_code' => $subject->code,
            'subject_name' => $subject->name,
            'date' => now('Asia/Manila')->subDay()->toDateString(),
            'status' => 'Late',
            'excused' => false,
        ]);

        $postUrl = URL::temporarySignedRoute('guest.excuse.store', now()->addHour(), ['attendance' => $eligible->id]);
        $this->post($postUrl, [
            'reason_category' => 'Medical Illness',
            'reason' => 'Clinic appointment ran late this morning',
            'parent_name' => 'Guardian Guest',
        ])->assertOk()->assertSee('Excuse Submitted');

        $this->assertTrue(
            Notification::where('user_id', $teacher->id)
                ->where('related_user_id', $child->id)
                ->where('type', 'excuse_submitted')
                ->exists()
        );
        $this->assertTrue(
            Notification::where('user_id', $parentActive->id)
                ->where('related_user_id', $child->id)
                ->where('type', 'excuse_submitted')
                ->exists()
        );
        $this->assertFalse(
            Notification::where('user_id', $parentOptOut->id)->where('type', 'excuse_submitted')->exists()
        );
        $this->assertFalse(
            Notification::where('user_id', $parentInactive->id)->where('type', 'excuse_submitted')->exists()
        );
    }

    public function test_parent_frontend_p0_p1_p2_and_dark_oxblood_only_hardening(): void
    {
        $parent = $this->createParent();
        $teacher = $this->createTeacher();
        $subject = $this->createSubject($teacher);
        $childA = $this->createStudent(['name' => 'Alpha Student']);
        $childB = $this->createStudent(['name' => 'Beta Student']);
        $parent->children()->attach([$childA->id, $childB->id]);

        // Seed >20 attendance rows & alerts so pagination actually renders
        for ($i = 0; $i < 22; $i++) {
            Attendance::create([
                'user_id' => $childA->id,
                'subject_id' => $subject->id,
                'subject_code' => $subject->code,
                'subject_name' => $subject->name,
                'date' => now('Asia/Manila')->subDays($i)->toDateString(),
                'status' => $i === 0 ? 'Absent' : 'Present',
                'excused' => $i === 0,
            ]);
            Notification::create([
                'user_id' => $parent->id,
                'related_user_id' => $childA->id,
                'type' => 'absence_alert',
                'message' => "Alert row #{$i}",
                'is_read' => false,
            ]);
        }

        // 1. Dashboard: Dark Oxblood only, single h1, no bootstrap bundle, no Student install prompt,
        //    single CSRF meta, deferred JS, Excuse FAB synced, PDF download attr, dropdown outside topbar
        $dashHtml = $this->actingAs($parent)->get(route('parent.dashboard'))->assertOk()->getContent();
        $this->assertSame(1, preg_match_all('/<h1\b/i', $dashHtml), 'Parent dashboard must render exactly one h1.');
        $this->assertSame(1, substr_count($dashHtml, 'name="csrf-token"'), 'Must not emit duplicate CSRF meta tags.');
        $this->assertStringNotContainsString('bootstrap.bundle.min.js', $dashHtml);
        $this->assertStringNotContainsString('id="installPrompt"', $dashHtml);
        $this->assertStringNotContainsString('Light Porcelain', $dashHtml);
        $this->assertStringNotContainsString('data-action="toggle-theme"', $dashHtml);
        $this->assertStringNotContainsString('toggleTheme', $dashHtml);
        $this->assertStringContainsString('id="pfConfirmModal"', $dashHtml);
        $this->assertStringContainsString('defer src=', $dashHtml);
        $this->assertStringContainsString('class="pf-bn-fab-slot mbn-item-featured', $dashHtml);
        $this->assertMatchesRegularExpression('/class="pf-bn-fab-slot[^"]*"\s+data-parent-child-context/', $dashHtml);
        $this->assertStringContainsString('download>PDF Report</a>', $dashHtml);
        $headerEndPos = strpos($dashHtml, '</header>');
        $notifDdPos = strpos($dashHtml, 'id="pfNotifDropdown"');
        $this->assertNotFalse($headerEndPos);
        $this->assertNotFalse($notifDdPos);
        $this->assertGreaterThan($headerEndPos, $notifDdPos, 'Notification dropdown must live outside .pf-topbar backdrop-filter context.');

        // 2. Calendar: Excused stats & legend, mobile Switch Child button, download attr, Bootstrap 5 pagination (no Tailwind SVG bloat)
        $calHtml = $this->actingAs($parent)->get(route('parent.calendar', ['child_id' => $childA->id]))->assertOk()->getContent();
        $this->assertStringContainsString('id="pfStatExcused"', $calHtml);
        $this->assertStringContainsString('class="is-excused"', $calHtml);
        $this->assertStringContainsString('data-open-child-picker', $calHtml);
        $this->assertStringContainsString('download>', $calHtml);
        $this->assertStringContainsString('class="pagination"', $calHtml);
        $this->assertStringNotContainsString('class="w-5 h-5"', $calHtml);

        // 3. Notifications & Excuses: no duplicate topbar child switcher, Bootstrap 5 pagination
        $notifHtml = $this->actingAs($parent)->get(route('parent.notifications'))->assertOk()->getContent();
        $this->assertStringNotContainsString('id="globalChildSelect"', $notifHtml);
        $this->assertStringContainsString('class="pagination"', $notifHtml);
        $this->assertStringNotContainsString('class="w-5 h-5"', $notifHtml);

        $excusesHtml = $this->actingAs($parent)->get(route('parent.excuses'))->assertOk()->getContent();
        $this->assertStringNotContainsString('id="globalChildSelect"', $excusesHtml);

        // 4. Child warnings: mobile Switch Child button present
        $warningsHtml = $this->actingAs($parent)->get(route('parent.child.warnings', $childA))->assertOk()->getContent();
        $this->assertStringContainsString('data-open-child-picker', $warningsHtml);

        // 5. Profile: no Light Porcelain theme picker, no duplicate flash banner, type="tel", proper submit buttons, no confirm()
        $profileHtml = $this->actingAs($parent)->get(route('parent.profile'))->assertOk()->getContent();
        $this->assertStringNotContainsString('Light Porcelain', $profileHtml);
        $this->assertStringNotContainsString('pf-theme-picker', $profileHtml);
        $this->assertStringContainsString('type="tel"', $profileHtml);
        $this->assertStringContainsString('id="emailChangeForm"', $profileHtml);
        $this->assertStringContainsString('id="passwordChangeForm"', $profileHtml);
        $this->assertStringContainsString('pfConfirmAction', $profileHtml);

        // 6. Link Child: alphanumeric inputmode="text" & non-blocking pfConfirmAction
        $linkHtml = $this->actingAs($parent)->get(route('parent.link.form'))->assertOk()->getContent();
        $this->assertStringContainsString('inputmode="text"', $linkHtml);
        $this->assertStringContainsString('data-unlink-child-id=', $linkHtml);
        $this->assertStringNotContainsString('addslashes', $linkHtml);

        // 7. Excuse Show: renders full description, admin_notes, reviewer, all attachments
        $attForExcuse = Attendance::create([
            'user_id' => $childA->id,
            'subject_id' => $subject->id,
            'subject_code' => $subject->code,
            'subject_name' => $subject->name,
            'date' => now('Asia/Manila')->subDays(30)->toDateString(),
            'status' => 'Absent',
            'excused' => false,
        ]);
        $excuse = ExcuseSubmission::create([
            'user_id' => $childA->id,
            'attendance_id' => $attForExcuse->id,
            'reason' => 'Short summary',
            'description' => 'Detailed full medical narrative from guardian.',
            'admin_notes' => 'Verified medical certificate.',
            'reviewed_by' => $teacher->id,
            'reviewed_at' => now(),
            'attachments' => ['a.pdf', 'b.jpg'],
            'status' => 'approved',
        ]);
        $showHtml = $this->actingAs($parent)->get(route('parent.excuse.show', $excuse))->assertOk()->getContent();
        $this->assertStringContainsString('Detailed full medical narrative from guardian.', $showHtml);
        $this->assertStringContainsString('Verified medical certificate.', $showHtml);
        $this->assertStringContainsString('View Document #2', $showHtml);

        // 8. Guest Excuse & Result: Dark Oxblood styling, DataTransfer drop fix, login CTA, no DepEd Compliant
        $guestAtt = Attendance::create([
            'user_id' => $childB->id,
            'subject_id' => $subject->id,
            'subject_code' => $subject->code,
            'subject_name' => $subject->name,
            'date' => now('Asia/Manila')->subDays(2)->toDateString(),
            'status' => 'Absent',
            'excused' => false,
        ]);
        $guestFormUrl = URL::temporarySignedRoute('guest.excuse', now()->addHour(), ['attendance' => $guestAtt->id]);
        $guestFormHtml = $this->get($guestFormUrl)->assertOk()->getContent();
        $this->assertStringContainsString('new DataTransfer()', $guestFormHtml);
        $this->assertStringContainsString('#4E1C28', $guestFormHtml);
        $this->assertStringContainsString('Send by ' . $guestAtt->date->copy()->addDays(3)->format('M j'), $guestFormHtml);
        $this->assertStringNotContainsString('Verified Parent', $guestFormHtml);

        $guestResultHtml = view('parent.guest-excuse-result', [
            'status' => 'success',
            'attendance' => $guestAtt,
            'excuse' => $excuse,
        ])->render();
        $this->assertStringNotContainsString('DepEd Compliant', $guestResultHtml);
        $this->assertStringContainsString('Sign In to Parent Portal', $guestResultHtml);

        // 9. Force password change gate: isolated pf-gate-route with Dark Oxblood pf-card and no sidebar/bottom nav
        $gateParent = $this->createParent();
        $gateParent->forceFill(['must_change_password' => true])->save();
        $this->flushSession();
        $gateHtml = $this->actingAs($gateParent)->get(route('password.change.form'))->assertOk()->getContent();
        $this->assertStringContainsString('pf-gate-route', $gateHtml);
        $this->assertStringContainsString('class="pf-card', $gateHtml);
        $this->assertStringNotContainsString('id="sidebar"', $gateHtml);
        $this->assertStringNotContainsString('id="mobileBottomNav"', $gateHtml);

        // 10. Poll notifications aligns child is_read state with ParentController::notifications()
        $this->flushSession();
        $childReadNotif = Notification::create([
            'user_id' => $childA->id,
            'type' => 'absence_alert',
            'message' => 'Student already read this',
            'is_read' => true,
        ]);
        $pollData = $this->actingAs($parent)->getJson(route('notifications.poll'))->assertOk()->json('notifications');
        $matched = collect($pollData)->firstWhere('id', $childReadNotif->id);
        $this->assertNotNull($matched);
        $this->assertTrue((bool) $matched['is_read']);

        // 11. CSS & dead files verification
        $css = file_get_contents(public_path('css/parent-frontend.css')) ?: '';
        $this->assertStringNotContainsString('data-parent-theme="light"', $css);
        $this->assertStringNotContainsString('.pf-theme-picker', $css);
        $this->assertStringContainsString('--pf-z-modal:', $css);
        $this->assertStringContainsString('safe-area-inset-top', $css);
        $this->assertStringContainsString('keyboard-open', $css);
        $this->assertStringContainsString('@media (pointer: coarse)', $css);
        $this->assertStringContainsString('@media (prefers-reduced-motion: reduce)', $css);

        $this->assertFileDoesNotExist(resource_path('views/parent/attendance-calendar.blade.php'));
        $this->assertFileDoesNotExist(public_path('css/parent-simple.css'));
        $this->assertFileDoesNotExist(public_path('css/parent-portal-redesign.css'));
        $this->assertFileDoesNotExist(resource_path('views/partials/parent-navigation.blade.php'));
        $this->assertFileDoesNotExist(resource_path('views/partials/parent-child-context.blade.php'));
    }

    public function test_family_dashboard_scopes_record_links_and_offers_only_eligible_excuses(): void
    {
        $parent = $this->createParent();
        $child = $this->createStudent();
        $sibling = $this->createStudent();
        $other = $this->createStudent(['name' => 'Unlinked Student']);
        $parent->children()->attach([$child->id, $sibling->id]);
        $subject = $this->createSubject($this->createTeacher());
        $child->enrolledSubjects()->attach($subject->id);
        $today = today('Asia/Manila');
        $record = fn (User $user, int $daysAgo, string $status) => Attendance::create([
            'user_id' => $user->id,
            'subject_code' => $subject->code,
            'date' => $today->copy()->subDays($daysAgo)->toDateString(),
            'status' => $status,
            'excused' => false,
        ]);
        $eligible = $record($child, 0, 'Late');
        $pending = $record($child, 1, 'Absent');
        $future = $record($child, -1, 'Absent');
        $unlinked = $record($other, 0, 'Absent');
        $request = ExcuseSubmission::create([
            'user_id' => $child->id,
            'attendance_id' => $pending->id,
            'reason' => 'Medical checkup',
            'description' => 'Clinic appointment',
            'status' => 'pending',
        ]);
        $day = $today->toDateString();
        $calendar = route('parent.calendar', [
            'child_id' => $child->id, 'subject' => $subject->code, 'date_from' => $day, 'date_to' => $day,
        ]);

        $this->actingAs($parent)->get(route('parent.dashboard', ['child_id' => $child->id]))
            ->assertOk()
            ->assertViewHas('selectedChild', fn (User $selected) => $selected->is($child))
            ->assertSee('data-parent-child-panel="'.$sibling->id.'"', false)
            ->assertDontSee($other->name)
            ->assertSee('Needs your attention')
            ->assertSee('Late for '.$subject->name)
            ->assertSee('1 excuse request pending')
            ->assertSee($calendar.'#attendance-records')
            ->assertSee(route('parent.excuses', ['child_id' => $child->id, 'status' => 'pending']))
            ->assertSee(route('parent.excuse.show', $request))
            ->assertSee(route('parent.child.excuse', [$child, $eligible]))
            ->assertDontSee(route('parent.child.excuse', [$child, $pending]))
            ->assertDontSee(route('parent.child.excuse', [$child, $future]))
            ->assertDontSee(route('parent.child.excuse', [$other, $unlinked]));

        $this->get($calendar)->assertOk()
            ->assertViewHas('records', fn ($records) => $records->total() === 1 && $records->first()->is($eligible));
        $this->get(route('parent.child.excuse', [$sibling, $eligible]))->assertForbidden();
    }

    public function test_phone_pages_of_one_child_name_the_child_and_offer_a_switch_only_when_there_is_one(): void
    {
        $parent = $this->createParent();
        $child = $this->createStudent();
        $parent->children()->attach($child->id);
        $pages = [
            route('parent.calendar', ['child_id' => $child->id]),
            route('parent.schedule', ['child_id' => $child->id]),
            route('parent.child.warnings', $child),
        ];
        foreach ($pages as $page) {
            $this->actingAs($parent)->get($page)->assertOk()
                ->assertSee('<div class="pf-child-bar d-md-none"', false)
                ->assertDontSee('pf-child-bar-switch', false);
        }

        $parent->children()->attach($this->createStudent()->id);
        foreach ($pages as $page) {
            $this->get($page)->assertOk()
                ->assertSee('<button class="pf-child-bar d-md-none"', false)
                ->assertSee('pf-child-bar-switch', false);
        }
    }

    public function test_guardian_audit_fixes_cover_blade_leak_excused_view_data_profile_scopes_closed_thread_and_alerts(): void
    {
        $parent = $this->createParent([
            'notification_preferences' => [
                'email_notifications' => true,
                'push_notifications' => true,
            ],
        ]);
        $teacher = $this->createTeacher();
        $subject = $this->createSubject($teacher);
        $child = $this->createStudent(['name' => 'Elena Cruz']);
        $stranger = $this->createStudent();
        $parent->children()->attach($child->id);

        $excusedAtt = Attendance::create([
            'user_id' => $child->id,
            'subject_id' => $subject->id,
            'subject_code' => $subject->code,
            'subject_name' => $subject->name,
            'date' => now('Asia/Manila')->subDays(2)->toDateString(),
            'status' => 'Absent',
            'excused' => true,
        ]);
        $lateAtt = Attendance::create([
            'user_id' => $child->id,
            'subject_id' => $subject->id,
            'subject_code' => $subject->code,
            'subject_name' => $subject->name,
            'date' => now('Asia/Manila')->subDay()->toDateString(),
            'status' => 'Late',
            'excused' => false,
        ]);
        $approvedExcuse = ExcuseSubmission::create([
            'user_id' => $child->id,
            'attendance_id' => $excusedAtt->id,
            'reason' => 'Medical checkup',
            'description' => 'Clinic visit',
            'admin_notes' => 'Verified certificate.',
            'status' => 'approved',
        ]);

        // 1. Dashboard: zero raw Blade @if/@endif leak
        $dashHtml = $this->actingAs($parent)->get(route('parent.dashboard'))->assertOk()->getContent();
        $this->assertStringNotContainsString('@if(', $dashHtml);
        $this->assertStringNotContainsString('@endif', $dashHtml);
        $this->assertStringContainsString('<span class="is-excused"><b>1</b>Excused</span>', $dashHtml);

        // 2. Calendar passes `excused` count to view
        $calRes = $this->actingAs($parent)->get(route('parent.calendar', ['child_id' => $child->id]))->assertOk();
        $this->assertSame(1, $calRes->viewData('excused'));

        // 3. Single excuse form uses amber tone for Late status
        $singleFormHtml = $this->actingAs($parent)->get(route('parent.child.excuse', [$child, $lateAtt]))->assertOk()->getContent();
        $this->assertStringContainsString('pf-pill-amber', $singleFormHtml);

        // 4. Approved excuse hides comment form and displays closed-thread notice
        $approvedHtml = $this->actingAs($parent)->get(route('parent.excuse.show', $approvedExcuse))->assertOk()->getContent();
        $this->assertStringNotContainsString('id="excuseCommentForm"', $approvedHtml);
        $this->assertStringContainsString('so messages are closed.', $approvedHtml);

        // 5. Excuses page exposes per-status counts
        $excusesRes = $this->actingAs($parent)->get(route('parent.excuses'))->assertOk();
        $counts = $excusesRes->viewData('statusCounts');
        $this->assertSame(1, $counts['all']);
        $this->assertSame(1, $counts['approved']);
        $this->assertSame(0, $counts['pending']);

        // 6. Mirrored child notification strips emoji & reframes copy; single-alert read works & blocks foreign alerts
        $childMirrored = Notification::create([
            'user_id' => $child->id,
            'type' => 'absence',
            'message' => '📋 You were marked absent in ' . $subject->code . ' on Oct 5, 2026.',
            'is_read' => false,
        ]);
        $foreignNotif = Notification::create([
            'user_id' => $stranger->id,
            'type' => 'absence',
            'message' => 'Foreign student alert',
            'is_read' => false,
        ]);

        $alertsHtml = $this->actingAs($parent)->get(route('parent.notifications', ['unread' => 1]))->assertOk()->getContent();
        $this->assertStringNotContainsString('📋', $alertsHtml);
        $this->assertStringContainsString('Elena Cruz was marked absent in ' . $subject->code, $alertsHtml);

        $this->actingAs($parent)
            ->postJson(route('parent.notifications.read'), ['notification_id' => $foreignNotif->id])
            ->assertStatus(403);

        $this->actingAs($parent)
            ->postJson(route('parent.notifications.read'), ['notification_id' => $childMirrored->id])
            ->assertOk()
            ->assertJson(['success' => true, 'unread_count' => 0]);

        // 7. Profile passes recovery code counts & respects update_scope without clobbering fields
        \App\Models\RecoveryCode::create([
            'user_id' => $parent->id,
            'code' => Hash::make('ABCD-1234'),
            'used' => false,
        ]);
        $profileRes = $this->actingAs($parent)->get(route('parent.profile'))->assertOk();
        $this->assertSame(1, $profileRes->viewData('unusedRecoveryCodesCount'));
        $this->assertNotNull($profileRes->viewData('lastRecoveryGeneratedAt'));

        $this->actingAs($parent)
            ->post(route('parent.profile.update'), [
                'update_scope' => 'preferences',
                'email_notifications' => '1',
            ])
            ->assertRedirect(route('parent.profile') . '#tab-preferences');
        $parent->refresh();
        $this->assertTrue((bool) $parent->notification_preferences['email_notifications']);
        $this->assertFalse((bool) $parent->notification_preferences['push_notifications']);

        $this->actingAs($parent)
            ->post(route('parent.profile.update'), [
                'update_scope' => 'profile',
                'name' => 'Guardian Scoped Name',
                'phone' => '09171234567',
            ])
            ->assertRedirect(route('parent.profile') . '#tab-profile');
        $parent->refresh();
        $this->assertSame('Guardian Scoped Name', $parent->name);
        $this->assertTrue((bool) $parent->notification_preferences['email_notifications']);
        $this->assertFalse((bool) $parent->notification_preferences['push_notifications']);

        // 8. Guest Excuse & Result views contain no raw Bootstrap foreign color classes
        $guestFormUrl = URL::temporarySignedRoute('guest.excuse', now()->addHour(), ['attendance' => $lateAtt->id]);
        $guestFormHtml = $this->get($guestFormUrl)->assertOk()->getContent();
        $this->assertStringNotContainsString('text-primary', $guestFormHtml);
        $this->assertStringNotContainsString('small text-muted', $guestFormHtml);

        $guestResultHtml = view('parent.guest-excuse-result', [
            'status' => 'info',
            'attendance' => $excusedAtt,
            'excuse' => $approvedExcuse,
        ])->render();
        $this->assertStringNotContainsString('text-warning', $guestResultHtml);
        $this->assertStringNotContainsString('text-primary', $guestResultHtml);
    }

    public function test_warnings_name_the_class_for_students_and_the_child_for_parents(): void
    {
        $parent = $this->createParent();
        $student = $this->createStudent(['name' => 'Marco Warned']);
        $parent->children()->attach($student->id);
        Subject::create([
            'code' => 'WRN101', 'name' => 'Warned Subject', 'year_level' => 2, 'semester' => 1,
            'course' => 'BSCS', 'section' => 'A',
        ]);
        \App\Models\Warning::create([
            'user_id' => $student->id, 'subject_code' => 'WRN101', 'type' => 'custom',
            'message' => 'You have too many absences.',
        ]);

        $this->actingAs($student)->get(route('home'))->assertOk()
            ->assertSeeInOrder(['1 Attendance Warning', 'Warned Subject', 'You have too many absences.']);

        $this->flushSession();
        foreach ([
            route('parent.dashboard', ['child_id' => $student->id]),
            route('parent.child.warnings', $student),
        ] as $url) {
            $this->actingAs($parent)->get($url)->assertOk()
                ->assertSeeInOrder(['Warned Subject', 'Sent to Marco Warned:', 'You have too many absences.']);
        }
    }

    public function test_family_overview_sums_up_every_child_only_when_there_are_several(): void
    {
        $parent = $this->createParent();
        $first = $this->createStudent(['name' => 'First Child']);
        $second = $this->createStudent(['name' => 'Second Child']);
        $parent->children()->attach($first->id);
        $this->actingAs($parent)->get(route('parent.dashboard'))->assertOk()->assertDontSee('data-parent-child-tab', false);

        $parent->children()->attach($second->id);
        \App\Models\Warning::create(['user_id' => $second->id, 'subject_code' => 'CHK101', 'type' => 'custom', 'message' => 'Please check in.']);
        $html = $this->actingAs($parent->fresh())->get(route('parent.dashboard'))->assertOk()->getContent();
        $tabs = strstr(strstr($html, 'class="pf-children"'), '</section>', true);
        $this->assertStringContainsString('First Child', $tabs);
        $this->assertStringContainsString('Second Child', $tabs);
        $this->assertStringContainsString('1 warning<', $tabs);
        $this->assertSame(1, substr_count($tabs, 'aria-selected="true"'));
    }
}
