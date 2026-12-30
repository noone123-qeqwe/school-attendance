<?php

namespace Tests\Feature;

use App\Models\Attendance;
use App\Models\AttendanceSession;
use App\Models\ClassLocation;
use App\Models\ClassStudentAssistant;
use App\Models\Notification;
use App\Models\Setting;
use App\Models\Subject;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/** A student assistant can start and end the class while the teacher is away, and nothing more. */
class AssistantSessionTest extends TestCase
{
    use RefreshDatabase;

    private User $teacher;
    private User $assistant;
    private User $classmate;
    private Subject $subject;
    private ClassStudentAssistant $assignment;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now('Asia/Manila')->startOfWeek()->setTime(9, 0));
        Setting::set('feature.gps_verification', '1');
        Setting::set('feature.student_assistant_qr', '1');
        Setting::set('gps_radius', '25');
        $this->teacher = $this->person('teacher', 'Teacher');
        $this->assistant = $this->person('student', 'Ana Santos');
        $this->classmate = $this->person('student', 'Ben Cruz');
        $this->subject = Subject::forceCreate(['code' => 'AST101', 'name' => 'Assisted', 'course' => 'BSIT', 'year_level' => 1, 'semester' => 1, 'instructor_id' => $this->teacher->id]);
        $this->subject->enrolledStudents()->attach([$this->assistant->id, $this->classmate->id], ['created_at' => now()->subWeek(), 'updated_at' => now()->subWeek()]);
        $this->scheduleClassNow($this->subject);
        $this->assignment = ClassStudentAssistant::create([
            'subject_id' => $this->subject->id, 'student_id' => $this->assistant->id, 'assigned_by_teacher_id' => $this->teacher->id,
            'active_slot' => 1, 'starts_at' => now()->subDay(), 'expires_at' => now()->addMonth(),
        ]);
        ClassLocation::create(['subject_id' => $this->subject->id, 'room' => '', 'latitude' => 14.5995, 'longitude' => 120.9842, 'accuracy' => 5]);
    }

    private function person(string $role, string $name): User
    {
        return User::forceCreate(['name' => $name, 'email' => Str::random(8) . '@example.test', 'password' => bcrypt('x'), 'role' => $role, 'is_active' => true, 'email_verified_at' => now(), 'created_at' => now()->subMonth()]);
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

    private function start(?User $as = null, array $data = []): \Illuminate\Testing\TestResponse
    {
        return $this->asActor($as ?? $this->assistant)->postJson(route('student-assistant.sessions.start', $this->subject), $data);
    }

    private function checkIn(User $student, AttendanceSession $session): Attendance
    {
        return Attendance::forceCreate([
            'user_id' => $student->id, 'subject_id' => $this->subject->id, 'subject_code' => 'AST101', 'subject_name' => 'Assisted', 'class' => 'A',
            'session_id' => $session->id, 'date' => now('Asia/Manila')->toDateString(), 'time_in' => '09:01:00', 'checked_in_at' => now(),
            'status' => 'Present', 'method' => 'qr', 'monitoring_status' => 'active', 'last_location_check_at' => now(), 'excused' => false,
        ]);
    }

    public function test_an_assistant_starts_and_ends_the_class_and_the_teacher_is_told_who_did_it(): void
    {
        $this->asActor($this->assistant)->get(route('student-assistant.classes'))->assertOk()->assertSee('Start Session');
        // The assistant's own place and radius are ignored: the saved room is used.
        $this->start(null, ['classroom_lat' => 1, 'classroom_lng' => 1, 'radius_meters' => 0])->assertRedirect();
        $session = AttendanceSession::sole();
        $this->assertSame($this->teacher->id, (int) $session->created_by);
        $this->assertSame(25, $session->getAllowedRadius());
        $this->assertEqualsWithDelta(14.5995, (float) $session->classroom_lat, 0.00001);
        $this->assertStringContainsString('Student assistant Ana Santos started attendance for AST101', Notification::where('user_id', $this->teacher->id)->sole()->message);
        $this->asActor($this->assistant)->get(route('student-assistant.sessions.show', $session))->assertOk()
            ->assertSee('data-lam-action="end-session"', false)->assertDontSee('data-lam-leaving-banner', false);
        $this->postJson(route('student-assistant.qr.generate', $session))->assertOk();

        $present = $this->checkIn($this->assistant, $session);
        $this->travel(5)->minutes();
        $this->asActor($this->assistant)->postJson(route('student-assistant.sessions.end', $session))->assertOk()->assertJsonPath('success', true);
        $this->assertFalse((bool) $session->fresh()->active);
        $this->assertSame('Present', $present->fresh()->status);
        $this->assertSame('Absent', Attendance::where('user_id', $this->classmate->id)->sole()->status);
        $this->assertSame(1, Notification::where('user_id', $this->teacher->id)->where('message', 'like', 'Student assistant Ana Santos ended%')->count());
    }

    public function test_an_assistant_with_one_phone_opens_the_normal_check_in(): void
    {
        $this->start()->assertRedirect();
        $session = AttendanceSession::sole();
        $checkIn = route('student-assistant.sessions.check-in', $session);
        $this->asActor($this->classmate)->post($checkIn)->assertForbidden();
        $this->asActor($this->teacher)->post($checkIn);
        $this->assertSame(0, \App\Models\AttendanceQrToken::count());

        // It only opens the scanned code. Nothing is recorded before the location and identity checks.
        $url = $this->asActor($this->assistant)->post($checkIn)->assertRedirect()->headers->get('Location');
        $this->assertStringContainsString('/qr/scan/aqr.', $url);
        $this->get($url)->assertOk()->assertViewIs('qr.verify')->assertSee('Back to class')->assertDontSee('Back to scanner');
        $this->assertSame(0, Attendance::count());
    }

    public function test_only_a_current_assistant_of_this_class_can_start_or_end_it(): void
    {
        $this->start($this->classmate)->assertForbidden();
        $this->start($this->teacher)->assertForbidden();
        $this->start()->assertRedirect();
        $session = AttendanceSession::sole();
        $this->asActor($this->classmate)->postJson(route('student-assistant.sessions.end', $session))->assertForbidden();
        $this->assignment->update(['revoked_at' => now(), 'active_slot' => null]);
        $this->asActor($this->assistant)->postJson(route('student-assistant.sessions.end', $session))->assertForbidden();
        $this->start()->assertForbidden();
        $this->assertTrue((bool) $session->fresh()->active);
        $this->assertSame(1, AttendanceSession::count());
    }

    public function test_the_class_needs_a_saved_room_and_its_own_schedule(): void
    {
        ClassLocation::query()->delete();
        $this->start()->assertUnprocessable()->assertJsonValidationErrors('session');
        $this->asActor($this->assistant)->get(route('student-assistant.classes'))->assertOk()->assertSee('No room location is saved')->assertDontSee('Start Session');

        ClassLocation::create(['subject_id' => $this->subject->id, 'room' => '', 'latitude' => 14.5995, 'longitude' => 120.9842, 'accuracy' => 5]);
        $this->travel(6)->hours();
        $this->start()->assertUnprocessable()->assertJsonValidationErrors('session');
        $this->assertSame(0, AttendanceSession::count());
    }

    public function test_a_running_class_is_joined_and_one_the_teacher_ended_stays_closed(): void
    {
        $this->asActor($this->teacher)->postJson(route('teacher.qr.start'), ['subject_code' => 'AST101', 'location_source' => 'saved', 'radius_meters' => 25])->assertOk();
        $session = AttendanceSession::sole();
        $this->start()->assertRedirect(route('student-assistant.sessions.show', $session));
        $this->assertSame(1, AttendanceSession::count());

        $this->asActor($this->teacher)->postJson(route('teacher.qr.stop'), ['session_id' => $session->id])->assertOk();
        $this->start()->assertUnprocessable()->assertJsonValidationErrors('session');
        $this->assertSame(1, AttendanceSession::count());
    }

    public function test_an_assistant_can_reopen_a_class_they_ended_by_mistake(): void
    {
        $this->start()->assertRedirect();
        $this->postJson(route('student-assistant.sessions.end', AttendanceSession::sole()))->assertOk();
        $this->start()->assertRedirect();
        $this->assertSame(2, AttendanceSession::count());
    }

    public function test_an_assistant_who_reopens_a_moved_class_stays_in_the_other_room_and_students_are_told(): void
    {
        $this->start()->assertRedirect();
        $first = AttendanceSession::sole();
        $this->assertFalse((bool) $first->fresh()->other_room);
        $told = fn () => Notification::where('user_id', $this->classmate->id)->where('type', 'attendance_open')->latest('id')->value('message');
        $this->assertStringNotContainsString('another room', $told());
        $this->asActor($this->teacher)->postJson(route('teacher.qr.update-location'), [
            'session_id' => $first->id, 'location_source' => 'map', 'radius_meters' => 25, 'classroom_lat' => 14.6010, 'classroom_lng' => 120.9842,
        ])->assertOk()->assertJsonPath('session_only', true);

        $this->travel(5)->minutes();
        $this->asActor($this->assistant)->postJson(route('student-assistant.sessions.end', $first))->assertOk();
        $this->start()->assertRedirect();
        $second = AttendanceSession::latest('id')->first();
        $this->assertNotSame($first->id, $second->id);
        $this->assertTrue($second->other_room);
        $this->assertEqualsWithDelta(14.6010, (float) $second->classroom_lat, 0.00001);
        $this->assertStringContainsString('another room', $told());
        $this->assertEqualsWithDelta(14.5995, ClassLocation::sole()->latitude, 0.00001);
    }

    public function test_permission_given_in_advance_lets_only_the_assistant_go_and_only_that_day(): void
    {
        $allow = route('teacher.classroom.assistants.leave-early', [$this->subject->code, $this->assignment->id]);
        $this->assertContains($this->asActor($this->assistant)->patchJson($allow, ['allowed' => 1])->status(), [302, 403, 404]);
        $this->asActor($this->person('teacher', 'Other'))->patchJson($allow, ['allowed' => 1])->assertNotFound();
        $this->assertFalse($this->assignment->fresh()->mayLeaveToday());
        $this->asActor($this->teacher)->patch($allow, ['allowed' => 1])->assertRedirect();
        $this->assertTrue($this->assignment->fresh()->mayLeaveToday());
        $this->asActor($this->teacher)->get(route('teacher.classroom.show', $this->subject->code))->assertOk()->assertSee('May leave early today');

        $this->start()->assertRedirect();
        $session = AttendanceSession::sole();
        $leave = route('student-assistant.sessions.leave', $session);
        $this->asActor($this->assistant)->postJson($leave)->assertUnprocessable();
        $mine = $this->checkIn($this->assistant, $session);
        $other = $this->checkIn($this->classmate, $session);
        $this->asActor($this->classmate)->postJson($leave)->assertForbidden();
        $this->asActor($this->assistant)->getJson(route('student-assistant.sessions.clockins', $session))->assertOk()->assertJsonPath('may_leave', true);
        $this->postJson($leave)->assertOk()->assertJsonPath('left', true);
        $this->assertSame('completed', $mine->fresh()->monitoring_status);
        $this->assertSame('Present', $mine->fresh()->status);
        $this->assertSame('active', $other->fresh()->monitoring_status);
        $this->assertTrue((bool) $session->fresh()->active);
        $this->assertSame(1, Notification::where('type', 'assistant_left_early')->where('user_id', $this->teacher->id)->count());

        $this->travel(1)->days();
        $this->assertFalse($this->assignment->fresh()->mayLeaveToday());
    }

    public function test_permission_taken_back_means_asking_again(): void
    {
        $allow = route('teacher.classroom.assistants.leave-early', [$this->subject->code, $this->assignment->id]);
        $this->asActor($this->teacher)->patch($allow, ['allowed' => 1])->assertRedirect();
        $this->patch($allow, ['allowed' => 0])->assertRedirect();
        $this->start()->assertRedirect();
        $session = AttendanceSession::sole();
        $mine = $this->checkIn($this->assistant, $session);
        $this->asActor($this->assistant)->postJson(route('student-assistant.sessions.leave', $session))->assertOk()->assertJsonPath('left', false);
        $this->assertSame('active', $mine->fresh()->monitoring_status);
    }

    public function test_an_assistant_leaves_early_only_after_the_teacher_allows_it(): void
    {
        $this->start()->assertRedirect();
        $session = AttendanceSession::sole();
        $leave = route('student-assistant.sessions.leave', $session);
        $this->asActor($this->assistant)->postJson($leave)->assertUnprocessable();
        $mine = $this->checkIn($this->assistant, $session);
        $other = $this->checkIn($this->classmate, $session);
        $this->postJson($leave)->assertOk();
        $this->postJson($leave)->assertOk();
        $this->assertSame(1, Notification::where('type', 'assistant_leave_request')->where('user_id', $this->teacher->id)->count());
        $this->assertSame('active', $mine->fresh()->monitoring_status);

        // Neither the assistant's own release nor a classmate's is theirs to give.
        $release = route('teacher.qr.release', ['session' => $session->id]);
        foreach ([$mine, $other] as $row) {
            $this->assertContains($this->postJson($release, ['scope' => 'student', 'attendance_id' => $row->id])->status(), [302, 403]);
            $this->assertSame('active', $row->fresh()->monitoring_status);
        }
        $this->assertContains($this->postJson(route('teacher.qr.override'), ['session_id' => $session->id, 'student_id' => $this->classmate->id, 'status' => 'Late'])->status(), [302, 403]);
        $this->assertContains($this->postJson(route('teacher.qr.update-location'), ['session_id' => $session->id, 'radius_meters' => 0])->status(), [302, 403]);
        $this->assertSame(25, $session->fresh()->getAllowedRadius());

        $this->asActor($this->teacher)->postJson($release, ['scope' => 'student', 'attendance_id' => $mine->id])->assertOk();
        $this->assertSame('completed', $mine->fresh()->monitoring_status);
        $this->assertSame('Present', $mine->fresh()->status);
        $this->assertTrue((bool) $session->fresh()->active);
        $row = collect($this->asActor($this->assistant)->getJson(route('student-assistant.sessions.clockins', $session))->assertOk()->json('clockins'))->firstWhere('id', $this->assistant->id);
        $this->assertTrue($row['released']);
    }
}
