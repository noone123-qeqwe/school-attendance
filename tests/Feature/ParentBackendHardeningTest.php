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

        return User::create(array_merge([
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

        return User::create(array_merge([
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

        return User::create(array_merge([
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
}
