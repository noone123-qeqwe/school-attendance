<?php

namespace Tests\Feature;

use App\Actions\Attendance\RecordQrAttendanceAction;
use App\Models\AcademicYear;
use App\Models\Attendance;
use App\Models\AttendanceSession;
use App\Models\ClassSchedule;
use App\Models\Course;
use App\Models\Department;
use App\Models\Holiday;
use App\Models\Section;
use App\Models\Subject;
use App\Models\User;
use App\Services\AttendanceQrTokenService;
use App\Services\AttendanceWindow;
use App\Support\AttendancePeriod;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** Attendance can only be started, scanned or saved while the class is running. */
class AttendanceScheduleWindowTest extends TestCase
{
    use RefreshDatabase;

    private User $teacher;
    private User $student;
    private Subject $subject;

    protected function setUp(): void
    {
        parent::setUp();
        \App\Models\Setting::set('feature.gps_verification', '0');
        \App\Models\Setting::set('require_biometric', '0');

        $this->teacher = $this->person('teacher');
        $this->student = $this->person('student');
        $this->subject = $this->subject('CS101', [['Monday', '08:00:00', '10:00:00']]);
        $this->at('2027-01-11 09:00:00'); // a Monday
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function at(string $time): void
    {
        Carbon::setTestNow(Carbon::parse($time, 'Asia/Manila'));
    }

    private function signIn(User $user): static
    {
        $this->flushSession();
        $this->actingAs($user)->withSession(['device_usage' => [
            'mode' => 'personal', 'authenticated_at' => now()->timestamp,
            'last_activity' => now()->timestamp, 'prompt' => false, 'remember' => false,
        ]]);
        if ($user->isStudent()) {
            $this->bindStudentDeviceFixture($user, "window-fixture-{$user->id}");
        }

        return $this;
    }

    private function person(string $role, array $extra = []): User
    {
        return User::forceCreate($extra + [
            'name' => ucfirst($role) . ' ' . Str::random(5), 'email' => Str::random(10) . '@example.test',
            'password' => bcrypt('x'), 'role' => $role, 'is_active' => true,
            'student_number' => $role === 'student' ? (string) random_int(1000000, 9999999) : null,
            'course' => 'BSCS', 'year_level' => '1', 'semester' => '1', 'section' => 'A',
        ]);
    }

    /** @param list<array{string, string, string}> $slots */
    private function subject(string $code, array $slots, array $extra = [], bool $enrol = true): Subject
    {
        $subject = Subject::forceCreate($extra + [
            'code' => $code, 'name' => "Class {$code}", 'units' => 3, 'year_level' => 1, 'semester' => 1,
            'course' => 'BSCS', 'section' => 'A', 'instructor_id' => $this->teacher->id,
        ]);
        foreach ($slots as [$day, $start, $end]) {
            $subject->schedules()->create(['day' => $day, 'start_time' => $start, 'end_time' => $end]);
        }
        if ($enrol) {
            $subject->enrolledStudents()->attach($this->student->id);
        }

        return $subject;
    }

    private function start(string $code = 'CS101', ?User $as = null): \Illuminate\Testing\TestResponse
    {
        return $this->signIn($as ?? $this->teacher)
            ->postJson(route('teacher.qr.start'), ['subject_code' => $code, 'radius_meters' => 0]);
    }

    private function scan(AttendanceSession $session, ?User $as = null): \Illuminate\Testing\TestResponse
    {
        return $this->signIn($as ?? $this->student)
            ->postJson(route('qr.scan.direct'), ['token' => $session->fresh()->token]);
    }

    /** A session row that does not come from the start button, as if it was left open by mistake. */
    private function openSession(string $ends = '+4 hours', string $code = 'CS101'): AttendanceSession
    {
        return AttendanceSession::create([
            'subject_code' => $code, 'created_by' => $this->teacher->id,
            'token' => AttendanceSession::generateToken($code), 'session_code' => AttendanceSession::generateSessionCode(),
            'expires_at' => now()->addSeconds(15), 'session_ends_at' => now()->modify($ends), 'active' => true,
            'radius_meters' => 0,
        ]);
    }

    private function periodAt(string $time, ?Subject $subject = null): AttendancePeriod
    {
        $this->at($time);

        return app(AttendanceWindow::class)->forSubject($subject ?? $this->subject);
    }

    public function test_the_period_includes_the_start_and_excludes_the_end(): void
    {
        $this->assertSame('not_yet', $this->periodAt('2027-01-11 07:59:59')->status);
        $this->assertSame('open', $this->periodAt('2027-01-11 08:00:00')->status);
        $this->assertSame('open', $this->periodAt('2027-01-11 09:59:59')->status);
        $this->assertSame('ended', $this->periodAt('2027-01-11 10:00:00')->status);
    }

    public function test_each_reason_is_explained_with_the_next_class(): void
    {
        $this->assertSame(
            'This subject is not scheduled right now. Attendance opens at 8:00 AM.',
            $this->periodAt('2027-01-11 07:00:00')->fullMessage()
        );
        $this->assertSame('Attendance is open until 10:00 AM.', $this->periodAt('2027-01-11 09:00:00')->fullMessage());
        $this->assertSame(
            'The attendance period has ended. Next: Monday, Jan 18, 8:00 AM to 10:00 AM.',
            $this->periodAt('2027-01-11 11:00:00')->fullMessage()
        );
        $this->assertSame(
            'This subject is not scheduled today. Next: Tomorrow, 8:00 AM to 10:00 AM.',
            $this->periodAt('2027-01-10 09:00:00')->fullMessage()
        );
        $this->assertSame(
            'This subject has no class schedule yet.',
            $this->periodAt('2027-01-11 09:00:00', $this->subject('NONE', []))->fullMessage()
        );
    }

    public function test_several_classes_in_one_day_open_one_by_one(): void
    {
        $this->subject->schedules()->create(['day' => 'Monday', 'start_time' => '13:00:00', 'end_time' => '15:00:00']);

        $this->assertSame('open', $this->periodAt('2027-01-11 09:00:00')->status);
        $between = $this->periodAt('2027-01-11 11:00:00');
        $this->assertSame('not_yet', $between->status);
        $this->assertStringContainsString('opens at 1:00 PM', $between->fullMessage());
        $this->assertSame('open', $this->periodAt('2027-01-11 14:00:00')->status);

        $this->start()->assertOk();
        $this->assertSame('15:00', AttendanceSession::latest('id')->first()->session_ends_at->format('H:i'));
        // Ten minutes into the second class is not late, although the first began at 8:00.
        $this->at('2027-01-11 13:10:00');
        $this->assertSame('Present', app(RecordQrAttendanceAction::class)
            ->resolveStatus($this->subject->fresh(), now('Asia/Manila'), true, null, $this->student));
    }

    public function test_a_class_past_midnight_stays_open_until_it_ends(): void
    {
        $night = $this->subject('NIGHT', [['Monday', '22:00:00', '01:00:00']]);

        $this->assertSame('open', $this->periodAt('2027-01-11 23:30:00', $night)->status);
        $this->assertSame('open', $this->periodAt('2027-01-12 00:59:59', $night)->status);
        $this->assertSame('not_today', $this->periodAt('2027-01-12 01:00:00', $night)->status);
        $this->assertSame('not_yet', $this->periodAt('2027-01-11 00:30:00', $night)->status);
    }

    public function test_the_device_clock_and_time_zone_do_not_matter(): void
    {
        // 9:00 AM in Manila while the clock of the caller is set to UTC.
        Carbon::setTestNow(Carbon::parse('2027-01-11 01:00:00', 'UTC'));
        $this->assertTrue(app(AttendanceWindow::class)->forSubject($this->subject)->isOpen());

        $this->at('2027-01-11 11:00:00');
        $this->signIn($this->teacher)->postJson(route('teacher.qr.start'), [
            'subject_code' => 'CS101', 'radius_meters' => 0, 'now' => '2027-01-11T09:00:00',
            'teacher_location_timestamp_ms' => Carbon::parse('2027-01-11 09:00', 'Asia/Manila')->getTimestampMs(),
        ])->assertUnprocessable();
    }

    public function test_holidays_and_terms_close_the_class_and_are_skipped_for_the_next_one(): void
    {
        Holiday::create(['date' => '2027-01-11', 'name' => 'Founding Day', 'type' => 'school', 'is_active' => true, 'created_by' => $this->teacher->id]);
        $period = $this->periodAt('2027-01-11 09:00:00');
        $this->assertSame('no_classes', $period->status);
        $this->assertSame('No classes today: Founding Day. Next: Monday, Jan 18, 8:00 AM to 10:00 AM.', $period->fullMessage());

        $old = AcademicYear::create([
            'name' => '2025-2026', 'semester' => 1, 'start_date' => '2025-08-01', 'end_date' => '2025-12-20', 'is_current' => false,
        ]);
        $past = $this->subject('OLD', [['Monday', '08:00:00', '10:00:00']], ['academic_year_id' => $old->id]);
        $this->assertSame('not_in_term', $this->periodAt('2027-01-18 09:00:00', $past)->status);
        $this->assertNull($this->periodAt('2027-01-18 09:00:00', $past)->nextLabel());
    }

    public function test_the_teacher_can_only_start_during_class(): void
    {
        foreach (['07:59:59' => 'opens at 8:00 AM', '10:00:00' => 'has ended'] as $time => $reason) {
            $this->at("2027-01-11 {$time}");
            $response = $this->start()->assertUnprocessable()->assertJsonPath('error_type', 'outside_schedule');
            $this->assertStringContainsString($reason, $response->json('message'));
        }
        $this->at('2027-01-12 09:00:00');
        $this->assertStringContainsString('not scheduled today', $this->start()->assertUnprocessable()->json('message'));
        $this->assertDatabaseCount('attendance_sessions', 0);

        $this->at('2027-01-11 08:00:00');
        $this->start()->assertOk()->assertJsonPath('session_end', Carbon::parse('2027-01-11 10:00', 'Asia/Manila')->timestamp);
        $this->at('2027-01-11 09:58:00');
        $this->start()->assertOk()->assertJsonPath('session_end', Carbon::parse('2027-01-11 10:00', 'Asia/Manila')->timestamp);
        $this->assertSame(1, AttendanceSession::where('active', true)->count());
    }

    public function test_an_administrator_follows_the_same_hours_and_other_teachers_are_refused(): void
    {
        $this->start('CS101', $this->person('teacher'))->assertForbidden();
        $this->start('CS101', $this->student)->assertStatus(403);
        $this->at('2027-01-11 11:00:00');
        $admin = $this->person('admin', ['admin_sub_role' => 'admin']);
        $response = $this->start('CS101', $admin);
        $this->assertGreaterThanOrEqual(400, $response->status());
        $this->assertDatabaseCount('attendance_sessions', 0);
    }

    public function test_the_schedule_check_answers_the_same_as_the_start_button(): void
    {
        foreach (['07:00:00' => false, '08:00:00' => true, '10:00:00' => false] as $time => $open) {
            $this->at("2027-01-11 {$time}");
            $this->signIn($this->teacher)->getJson(route('teacher.qr.schedule', ['subject_code' => 'CS101']))
                ->assertOk()->assertJsonPath('can_start', $open);
            $this->assertSame($open, $this->start()->isOk());
        }
        $this->signIn($this->person('teacher'))
            ->getJson(route('teacher.qr.schedule', ['subject_code' => 'CS101']))->assertForbidden();
    }

    public function test_the_student_can_check_in_during_class(): void
    {
        $this->start()->assertOk();
        $this->scan(AttendanceSession::first())->assertOk()->assertJsonPath('success', true);
        $this->assertDatabaseHas('attendances', ['user_id' => $this->student->id, 'subject_code' => 'CS101']);
        // A second scan does not add a record.
        $this->scan(AttendanceSession::first())->assertOk()->assertJsonPath('already_clocked_in', true);
        $this->assertDatabaseCount('attendances', 1);
    }

    public function test_every_check_in_route_refuses_outside_the_period(): void
    {
        foreach (['07:30:00', '10:00:00'] as $time) {
            $this->at("2027-01-11 {$time}");
            $session = $this->openSession();

            $this->scan($session)->assertUnprocessable()->assertJsonPath('error_type', 'outside_schedule');
            $this->postJson(route('qr.scan.process'), ['token' => $session->token])->assertJsonPath('error_type', 'outside_schedule');
            $this->postJson(route('qr.scan.direct'), ['session_code' => $session->session_code, 'token' => $session->session_code])
                ->assertUnprocessable();
            $this->postJson(route('qr.verify.options'), ['token' => $session->token])->assertUnprocessable();
            $this->postJson(route('qr.verify.complete'), ['token' => $session->token])->assertUnprocessable();
            $this->get(route('qr.scan', $session->token))->assertOk()->assertViewIs('qr.result')->assertViewHas('status', 'closed');
            $session->delete();
        }
        $this->assertDatabaseCount('attendances', 0);
    }

    public function test_the_final_write_refuses_when_the_class_ended_during_the_check(): void
    {
        $session = $this->openSession();
        $write = fn () => app(RecordQrAttendanceAction::class)->persistCheckIn(
            $this->student, $this->subject, $session, now('Asia/Manila'), 'Present', null, null, null, null, 'qr'
        );
        $this->at('2027-01-11 10:00:00');
        try {
            $write();
            $this->fail('The record was written after class.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('has ended', $e->getMessage());
        }
        $this->assertDatabaseCount('attendances', 0);
    }

    public function test_a_student_of_another_section_waits_for_their_own_time(): void
    {
        $course = Course::forceCreate(['code' => 'BSCS', 'name' => 'Computer Science', 'department_id' => Department::create(['code' => 'CCS', 'name' => 'Computer Studies'])->id]);
        $subject = $this->subject('SHARED', [
            ['Monday', '08:00:00', '10:00:00'], ['Monday', '13:00:00', '15:00:00'],
        ], ['section' => null], false);
        foreach (['A' => ['08:00:00', '10:00:00'], 'B' => ['13:00:00', '15:00:00']] as $name => [$start, $end]) {
            $section = Section::forceCreate(['name' => $name, 'course_id' => $course->id, 'year_level' => 1]);
            ClassSchedule::forceCreate([
                'subject_id' => $subject->id, 'section_id' => $section->id, 'teacher_id' => $this->teacher->id, 'day_of_week' => 'Monday',
                'start_time' => $start, 'end_time' => $end,
            ]);
        }
        $b = $this->person('student', ['section' => 'B']);
        $session = $this->openSession('+1 hour', 'SHARED');

        $this->assertTrue(app(AttendanceWindow::class)->forStudent($subject, $this->student)->isOpen());
        $response = $this->scan($session, $b)->assertUnprocessable()->assertJsonPath('error_type', 'outside_schedule');
        $this->assertStringContainsString('opens at 1:00 PM', $response->json('message'));
        $this->scan($session)->assertOk();

        // An irregular student of neither section who is enrolled by name may join either class.
        $irregular = $this->person('student', ['section' => 'Z']);
        $subject->enrolledStudents()->attach($irregular->id);
        $this->assertTrue(app(AttendanceWindow::class)->forStudent($subject, $irregular)->isOpen());
    }

    public function test_a_student_who_is_not_enrolled_is_refused_during_class(): void
    {
        $outsider = $this->person('student', ['section' => 'B', 'year_level' => '3']);
        $this->scan($this->openSession('+1 hour'), $outsider)->assertUnprocessable();
        $this->assertDatabaseCount('attendances', 0);
    }

    public function test_overlapping_classes_are_checked_one_by_one(): void
    {
        $other = $this->subject('CS102', [['Monday', '09:30:00', '11:00:00']]);
        $this->at('2027-01-11 09:45:00');
        $this->start('CS101')->assertOk();
        $this->start('CS102')->assertOk();
        $this->assertSame(2, AttendanceSession::where('active', true)->count());

        $this->at('2027-01-11 10:00:00');
        $this->assertFalse(app(AttendanceWindow::class)->forSubject($this->subject)->isOpen());
        $this->assertTrue(app(AttendanceWindow::class)->forSubject($other)->isOpen());
        $this->scan(AttendanceSession::where('subject_code', 'CS101')->first())->assertUnprocessable();
        $second = AttendanceSession::where('subject_code', 'CS102')->first();
        app(\App\Services\QrSessionService::class)->refreshToken($second);
        $this->scan($second)->assertOk();
    }

    public function test_moving_the_class_closes_a_running_session_without_marking_anyone_absent(): void
    {
        $this->start()->assertOk();
        $session = AttendanceSession::first();
        $this->subject->schedules()->update(['start_time' => '13:00:00', 'end_time' => '15:00:00']);

        $this->scan($session)->assertUnprocessable()->assertJsonPath('error_type', 'outside_schedule');
        $this->signIn($this->teacher)->postJson(route('teacher.qr.refresh'), ['session_id' => $session->id])
            ->assertUnprocessable()->assertJsonPath('session_expired', true);
        $this->assertFalse((bool) $session->fresh()->active);
        $this->assertDatabaseCount('attendances', 0);
    }

    public function test_more_time_is_only_given_when_the_class_itself_got_longer(): void
    {
        $this->start()->assertOk();
        $session = AttendanceSession::first();
        $extend = fn () => $this->signIn($this->teacher)->postJson(route('teacher.qr.extend', $session), ['minutes' => 10]);

        $extend()->assertUnprocessable();
        $this->subject->schedules()->update(['end_time' => '10:05:00']);
        $extend()->assertOk()->assertJsonPath('session_end', Carbon::parse('2027-01-11 10:05', 'Asia/Manila')->timestamp);
        $extend()->assertUnprocessable();
    }

    public function test_no_code_is_made_outside_the_period(): void
    {
        $this->at('2027-01-11 10:00:00');
        $session = $this->openSession();
        $this->expectException(ValidationException::class);
        app(AttendanceQrTokenService::class)->issue($session, $this->teacher);
    }

    public function test_roll_call_for_today_waits_for_class_but_corrections_stay_possible(): void
    {
        $save = fn (string $date) => $this->signIn($this->teacher)->post(
            route('teacher.classroom.attendance.store', 'CS101'),
            ['date' => $date, 'attendance' => [$this->student->id => 'Present']]
        );

        $this->at('2027-01-11 07:00:00');
        $save('2027-01-11')->assertSessionHasErrors('date');
        $this->post(route('teacher.classroom.markAllPresent', 'CS101'), ['date' => '2027-01-11'])->assertSessionHasErrors('date');
        $this->postJson(route('teacher.offline.sync'), ['records' => [[
            'subject_code' => 'CS101', 'user_id' => $this->student->id, 'status' => 'Present', 'date' => '2027-01-11',
        ]]]);
        $this->assertDatabaseCount('attendances', 0);

        $save('2027-01-04')->assertSessionHasNoErrors();
        $this->at('2027-01-11 17:00:00');
        $save('2027-01-11')->assertSessionHasNoErrors();
        $this->assertDatabaseCount('attendances', 2);
    }

    public function test_the_buttons_get_their_answer_from_the_server_for_the_users_own_classes(): void
    {
        $this->subject('OTHER', [['Monday', '08:00:00', '10:00:00']], ['instructor_id' => $this->person('teacher')->id, 'year_level' => 4], false);

        foreach ([$this->teacher, $this->student] as $user) {
            $this->at('2027-01-11 09:00:00');
            $this->signIn($user)->getJson(route('attendance.availability'))->assertOk()
                ->assertJsonPath('open', true)->assertJsonPath('subjects.CS101.open', true)
                ->assertJsonPath('changes_in', 3600)->assertJsonMissingPath('subjects.OTHER');
            $this->at('2027-01-11 07:59:00');
            $this->getJson(route('attendance.availability'))->assertJsonPath('open', false)->assertJsonPath('changes_in', 60)
                ->assertJsonPath('message', 'No class is open for attendance right now. Next: CS101, today, 8:00 AM to 10:00 AM.');
        }
        auth()->logout();
        $this->getJson(route('attendance.availability'))->assertUnauthorized();
    }

    /** The attributes of the first link on the page that leads to the address. */
    private function button(string $html, string $address): string
    {
        $address = e($address);
        $this->assertSame(1, preg_match('#<a[^>]*data-aw-href="' . preg_quote($address, '#') . '"[^>]*>#', $html, $match), "No attendance button for {$address}");

        return $match[0];
    }

    public function test_teacher_pages_switch_the_attendance_button_with_the_schedule(): void
    {
        $address = route('teacher.qr', 'CS101');
        $pages = [route('teacher.dashboard'), route('teacher.classroom.index'), route('teacher.classroom.show', 'CS101')];

        foreach ($pages as $page) {
            $this->at('2027-01-11 09:00:00');
            $html = $this->signIn($this->teacher)->get($page)->assertOk()->assertSee('Attendance is open until 10:00 AM.')->getContent();
            $this->assertStringContainsString(' href="' . $address . '"', $this->button($html, $address));

            $this->at('2027-01-11 07:30:00');
            $html = $this->get($page)->assertOk()->assertSee('Attendance opens at 8:00 AM.')->getContent();
            $this->assertStringNotContainsString(' href="', $this->button($html, $address));
            $this->assertStringContainsString('aria-disabled="true"', $this->button($html, $address));
        }
    }

    public function test_the_teacher_attendance_page_stays_readable_with_the_start_button_off(): void
    {
        $page = route('teacher.qr', 'CS101');
        $this->at('2027-01-11 11:00:00');
        $html = $this->signIn($this->teacher)->get($page)->assertOk()
            ->assertSee('The attendance period has ended. Next: Monday, Jan 18, 8:00 AM to 10:00 AM.')->getContent();
        $this->assertMatchesRegularExpression('/id="startBtn"[^>]*\sdisabled/', $html);

        $this->at('2027-01-11 09:00:00');
        $this->assertDoesNotMatchRegularExpression('/id="startBtn"[^>]*\sdisabled/', $this->get($page)->assertOk()->getContent());
    }

    public function test_student_pages_switch_the_check_in_buttons_and_stay_open_for_reading(): void
    {
        $scan = route('mobile.scan', ['open_scanner' => 1]);
        $closed = 'No class is open for attendance right now. Next: CS101, Monday, Jan 18, 8:00 AM to 10:00 AM.';

        $this->at('2027-01-11 09:00:00');
        $html = $this->signIn($this->student)->get(route('home'))->assertOk()->assertSee('CS101 is open until 10:00 AM.')->getContent();
        $this->assertStringContainsString(' href="', $this->button($html, $scan));

        $this->at('2027-01-11 10:00:00');
        $html = $this->signIn($this->student)->get(route('home'))->assertOk()->assertSee($closed)->getContent();
        $this->assertStringNotContainsString(' href="', $this->button($html, $scan));
        foreach (['student.classes', 'student.calendar', 'mobile.scan'] as $page) {
            $this->get(route($page))->assertOk()->assertSee($closed);
        }
        $this->get(route('mobile.scan'))->assertSee('Attendance is closed')->assertSee('See my schedule');
    }

    public function test_the_roll_call_form_waits_for_the_class(): void
    {
        $page = route('teacher.classroom.show', ['subjectCode' => 'CS101', 'tab' => 'sessions']);
        $save = '/id="saveRollCallBtn"[^>]*\sdisabled/';
        $this->at('2027-01-11 07:30:00');
        $html = $this->signIn($this->teacher)->get($page)->assertOk()->assertSee('data-opens-in="1800"', false)->getContent();
        $this->assertMatchesRegularExpression($save, $html);

        foreach (['2027-01-11 08:00:00', '2027-01-11 12:00:00'] as $time) {
            $this->at($time);
            $this->assertDoesNotMatchRegularExpression($save, $this->signIn($this->teacher)->get($page)->assertOk()->getContent());
        }
    }

    public function test_a_running_session_follows_a_changed_end_time(): void
    {
        $this->start()->assertOk();
        $session = AttendanceSession::sole();
        $close = fn () => app(\App\Services\AttendanceAutoCloseService::class)->closeExpiredSessions();

        $this->subject->schedules()->update(['end_time' => '10:30:00']);
        $close();
        $this->assertSame('10:30', $session->refresh()->session_ends_at->format('H:i'));

        $this->subject->schedules()->update(['end_time' => '09:30:00']);
        $close();
        $this->assertSame('09:30', $session->refresh()->session_ends_at->format('H:i'));
        $this->assertTrue((bool) $session->active);

        $this->subject->schedules()->update(['day' => 'Tuesday']);
        $close();
        $this->assertFalse((bool) $session->refresh()->active);
        $this->assertDatabaseCount('attendances', 0);
    }

    public function test_starting_twice_never_leaves_two_open_sessions(): void
    {
        $this->start()->assertOk();
        $this->start();
        $this->assertSame(1, AttendanceSession::where('subject_code', 'CS101')->where('active', true)->count());
    }
}
