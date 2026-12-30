<?php

namespace Tests\Feature;

use App\Models\Attendance;
use App\Models\ClassSchedule;
use App\Models\Enrollment;
use App\Models\ExcuseSubmission;
use App\Models\Schedule;
use App\Models\Setting;
use App\Models\Subject;
use App\Models\User;
use App\Services\TestDataService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\Concerns\BuildsClasses;
use Tests\TestCase;

/** The test classes can be made and removed at any time without touching a real record. */
class TestDataCommandTest extends TestCase
{
    use BuildsClasses;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // A Monday inside the term.
        Carbon::setTestNow(Carbon::parse('2026-10-05 07:35:00', 'Asia/Manila'));
        \App\Models\AcademicYear::create(['name' => '2026-2027', 'semester' => 1, 'start_date' => '2026-08-01', 'end_date' => '2027-01-31', 'is_current' => true]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function person(string $role, string $email, array $values = []): User
    {
        return User::forceCreate($values + [
            'name' => 'Real '.ucfirst($role), 'email' => $email, 'password' => Hash::make('Secret-pass-1'), 'role' => $role,
            'is_active' => true, 'must_change_password' => false, 'email_verified_at' => now(),
        ]);
    }

    private function asActor(User $user): self
    {
        $this->flushSession();

        return $this->actingAs($user)->withSession(['device_usage' => [
            'mode' => 'personal', 'authenticated_at' => now()->timestamp, 'last_activity' => now()->timestamp, 'prompt' => false, 'remember' => false,
        ]]);
    }

    /** @return array<string, int> */
    private function tableCounts(): array
    {
        return collect(['users', 'subjects', 'sections', 'courses', 'departments', 'enrollments', 'schedules', 'class_schedules', 'attendances',
            'excuse_submissions', 'attendance_sessions', 'attendance_qr_tokens', 'notifications', 'warnings'])
            ->mapWithKeys(fn (string $table) => [$table => DB::table($table)->count()])->all();
    }

    public function test_running_it_twice_adds_nothing_twice(): void
    {
        $this->artisan('test-data create --history=2')->assertSuccessful();
        $first = $this->tableCounts();
        $this->artisan('test-data create --history=2')->assertSuccessful();

        $this->assertSame($first, $this->tableCounts());
        $this->assertSame([22, 8, 4, 40, 16, 16], [$first['users'], $first['subjects'], $first['sections'], $first['enrollments'], $first['schedules'], $first['class_schedules']]);
        $this->assertGreaterThan(0, $first['attendances']);
        $this->assertSame([], app(TestDataService::class)->problems());
        foreach (ClassSchedule::all() as $slot) {
            $clash = ClassSchedule::where('day_of_week', $slot->day_of_week)->whereKeyNot($slot->id)
                ->where(fn ($query) => $query->where('teacher_id', $slot->teacher_id)->orWhere('section_id', $slot->section_id))
                ->where('start_time', '<', $slot->end_time)->where('end_time', '>', $slot->start_time)->exists();
            $this->assertFalse($clash, 'Two test classes meet at the same time.');
        }
    }

    public function test_reset_leaves_every_real_record_as_it_was(): void
    {
        $teacher = $this->person('teacher', 'jo@gmail.com', ['employee_id' => 'jovelyn']);
        $student = $this->person('student', 'real@gmail.com', ['student_number' => '0703250', 'course' => 'BSIT', 'year_level' => '1', 'semester' => '1', 'section' => '1-A']);
        $this->person('student', 'free@gmail.com', ['student_number' => '0703299', 'course' => 'BSIT', 'year_level' => '1', 'semester' => '1']);
        $department = \App\Models\Department::create(['name' => 'Computing', 'code' => 'CCS']);
        \App\Models\Course::create(['department_id' => $department->id, 'name' => 'Real course', 'code' => 'BSIT']);
        $class = Subject::forceCreate(['code' => 'IT111', 'name' => 'Real class', 'year_level' => 1, 'semester' => 1, 'course' => 'BSIT', 'instructor_id' => $teacher->id]);
        Schedule::create(['subject_id' => $class->id, 'day' => 'Monday', 'start_time' => '07:30', 'end_time' => '09:00']);
        Attendance::forceCreate(['user_id' => $student->id, 'subject_id' => $class->id, 'subject_code' => 'IT111', 'subject_name' => 'Real class', 'date' => '2026-09-28', 'status' => 'Present']);
        $before = $this->tableCounts();
        $rows = [$teacher->fresh()->getAttributes(), $student->fresh()->getAttributes(), $class->fresh()->getAttributes()];

        $this->artisan('test-data create --teacher=jovelyn --history=2')->assertSuccessful();

        $this->assertSame(9, Subject::where('instructor_id', $teacher->id)->count());
        $this->assertSame(0, User::where('employee_id', 'like', 'TEST-%')->count());
        $this->assertSame(2, $class->fresh()->getAllStudents()->count());
        $this->assertSame(['IT111'], $student->fresh()->getAllSubjects()->pluck('code')->all());
        // Jovelyn is already teaching then, so no test class may use that time.
        $this->assertFalse(ClassSchedule::where('day_of_week', 'Monday')->where('start_time', 'like', '07:30%')->exists());

        // The classes stay with Jovelyn when they are made again, unless someone asks for the test teachers.
        $this->artisan('test-data refresh --force')->assertSuccessful();
        $this->assertSame(9, Subject::where('instructor_id', $teacher->id)->count());
        $this->artisan('test-data create --teacher=test')->assertSuccessful();
        $this->assertSame(1, Subject::where('instructor_id', $teacher->id)->count());
        $this->assertSame(0, ClassSchedule::where('teacher_id', $teacher->id)->count());

        $this->artisan('test-data reset --force')->assertSuccessful();

        $this->assertSame($before, $this->tableCounts());
        $this->assertSame($rows, [$teacher->fresh()->getAttributes(), $student->fresh()->getAttributes(), $class->fresh()->getAttributes()]);
    }

    public function test_it_stops_when_a_real_record_already_uses_a_test_code_or_number(): void
    {
        $this->person('student', 'someone@gmail.com', ['student_number' => '9900105']);
        $before = $this->tableCounts();
        $this->artisan('test-data create')->expectsOutputToContain('9900105')->assertFailed();
        $this->assertSame($before, $this->tableCounts());

        $this->artisan('test-data reset --force')->assertSuccessful();
        $this->assertSame($before, $this->tableCounts());
    }

    public function test_past_attendance_stays_inside_a_term_that_is_over(): void
    {
        \App\Models\AcademicYear::query()->update(['end_date' => '2026-09-20']);

        $this->artisan('test-data create --history=2')->assertSuccessful();

        $this->assertSame(160, Attendance::count());
        $this->assertSame(0, Attendance::whereDate('date', '>', '2026-09-20')->orWhereDate('date', '<', '2026-09-07')->count());
    }

    public function test_a_teacher_with_a_class_all_day_still_gets_every_test_class(): void
    {
        $teacher = $this->person('teacher', 'jo@gmail.com', ['employee_id' => 'jovelyn']);
        $class = Subject::forceCreate(['code' => 'SCAN101', 'name' => 'All day', 'year_level' => 4, 'semester' => 1, 'course' => 'BSCS', 'instructor_id' => $teacher->id]);
        foreach (['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'] as $day) {
            Schedule::create(['subject_id' => $class->id, 'day' => $day, 'start_time' => '10:30', 'end_time' => '22:00']);
        }

        $this->artisan('test-data create --teacher=jovelyn')->assertSuccessful();

        $this->assertSame(16, ClassSchedule::where('teacher_id', $teacher->id)->where('end_time', '<=', '10:30:00')->count());
        $this->assertSame(16, ClassSchedule::get()->unique(fn ($slot) => $slot->day_of_week.$slot->start_time)->count());
    }

    public function test_a_teacher_who_cannot_be_found_stops_it(): void
    {
        $this->artisan('test-data create --teacher=nobody')->assertFailed();
        $this->assertSame(0, Subject::count());
    }

    public function test_the_live_database_needs_a_clear_yes_and_never_gets_the_public_password(): void
    {
        $this->app['env'] = 'production';

        $this->artisan('test-data create --force')->assertFailed();
        $this->artisan('test-data create --live --force --password='.TestDataService::LOCAL_PASSWORD)->assertFailed();
        $this->assertSame(0, User::count());

        $this->artisan('test-data create --live --force')->assertSuccessful();
        $student = User::where('student_number', '9900101')->firstOrFail();
        $this->assertFalse(Hash::check(TestDataService::LOCAL_PASSWORD, $student->password));

        // A repair keeps the password people were already given.
        $this->artisan('test-data create --live --force')->assertSuccessful();
        $this->assertSame($student->password, $student->fresh()->password);
    }

    public function test_one_test_class_can_be_opened_on_a_holiday_after_the_term_without_opening_real_classes(): void
    {
        $this->artisan('test-data create')->assertSuccessful();
        \App\Models\AcademicYear::query()->update(['end_date' => '2026-12-20']);
        Setting::set('feature.gps_verification', '0');
        Setting::set('require_biometric', '0');
        $at = fn (string $time) => Carbon::setTestNow(Carbon::parse($time, 'Asia/Manila'));
        $at('2026-12-30 11:40:00');
        foreach (['2026-12-30' => 'Rizal Day', '2026-12-31' => 'Last day'] as $date => $name) {
            \App\Models\Holiday::create(['name' => $name, 'date' => $date, 'is_active' => true, 'type' => 'school', 'created_by' => User::value('id')]);
        }
        $window = app(\App\Services\AttendanceWindow::class);
        $class = Subject::firstWhere('code', 'TEST-IT111-1A');
        $other = Subject::firstWhere('code', 'TEST-IT112-1A');
        $real = Subject::forceCreate(['code' => 'REAL101', 'name' => 'Real class', 'course' => 'BSIT', 'year_level' => 1, 'semester' => 1, 'instructor_id' => $class->instructor_id, 'academic_year_id' => $class->academic_year_id]);
        $this->assertFalse($window->forSubject($class)->isOpen());

        foreach (['--class=REAL101 --until=2026-12-31', '--class=TEST-IT111-1A', '--class=TEST-IT111-1A --until=soon', '--class=TEST-IT111-1A --until=2026-12-29', '--class=TEST-IT111-1A --until=2027-02-01'] as $wrong) {
            $this->artisan('test-data open --force '.$wrong)->assertFailed();
        }
        $this->artisan('test-data open --force --class=TEST-IT111-1A --until=2026-12-31')->assertSuccessful();

        $student = $class->enrolledStudents()->orderBy('users.id')->firstOrFail();
        foreach (['2026-12-30 11:41:00', '2026-12-30 23:59:00', '2026-12-31 00:00:00', '2026-12-31 23:59:00'] as $open) {
            $at($open);
            $this->assertTrue($window->forSubject($class)->isOpen(), $open);
            $this->assertTrue($window->forStudent($class, $student)->isOpen(), $open);
            $this->assertFalse($window->forSubject($other)->isOpen());
            $this->assertFalse($window->forSubject($real)->isOpen());
        }
        $at('2027-01-01 00:00:00');
        $this->assertFalse($window->forSubject($class)->isOpen());

        $at('2026-12-30 13:00:00');
        $button = ' href="'.route('teacher.qr', $class->code).'"';
        $page = $this->asActor($class->instructorUser)->get(route('teacher.dashboard'))->assertOk();
        $this->assertSame(2, substr_count($page->getContent(), $button), 'The main card and the class list both start attendance.');
        $page->assertDontSee(' href="'.route('teacher.qr', $other->code).'"', false)->assertDontSee(' href="'.route('teacher.qr', 'REAL101').'"', false);
        foreach ([route('teacher.classroom.index'), route('teacher.classroom.show', $class->code)] as $url) {
            $this->asActor($class->instructorUser)->get($url)->assertOk()->assertSee($button, false);
        }
        $this->asActor($class->instructorUser)->get(route('teacher.qr', $class->code))->assertOk();
        $home = $this->asActor($student)->get(route('home'))->assertOk()->assertSee('Happening now');
        $this->assertSame([$class->code], $home->viewData('todaySchedule')->pluck('subject.code')->all());
        $session = $this->asActor($class->instructorUser)->postJson(route('teacher.qr.start'), ['subject_code' => $class->code])->assertOk();
        $key = ['X-Device-Key' => "device-{$student->id}-0123456789"];
        $this->asActor($student)->withHeaders($key)->postJson(route('device.bind'), ['password' => TestDataService::LOCAL_PASSWORD, 'device_key' => $key['X-Device-Key']])->assertOk();
        $this->asActor($student)->get(route('home'))->assertOk()->assertSee($class->code);
        $this->asActor($student)->withHeaders($key)->postJson(route('qr.scan.direct'), ['code' => $session->json('session_code')])->assertOk()->assertJsonPath('status', 'Late');

        $this->artisan('test-data close --force')->assertSuccessful();
        $this->assertFalse($window->forSubject($class)->isOpen());
    }

    public function test_only_a_test_class_shows_a_code_without_a_time_limit(): void
    {
        app(TestDataService::class)->create(null, 'Secret-pass-1');
        $service = app(\App\Services\QrSessionService::class);
        $tokens = app(\App\Services\AttendanceQrTokenService::class);
        $test = app(TestDataService::class)->classes()->first(fn (Subject $class) => $class->schedules->contains(
            fn ($slot) => $slot->day === 'Monday' && $slot->start_time <= '07:35:00' && $slot->end_time > '08:00:00'));
        $this->assertNotNull($test);
        $realTeacher = $this->person('teacher', 'real.teacher@example.com', ['employee_id' => 'REAL-1']);
        $real = Subject::forceCreate($test->only(['course', 'year_level', 'semester', 'academic_year_id', 'units', 'instructor'])
            + ['code' => 'REAL101', 'name' => 'Real Class', 'section' => 'A', 'instructor_id' => $realTeacher->id]);
        $real->schedules()->create(['day' => 'Monday', 'start_time' => '07:30', 'end_time' => '09:00', 'room' => 'Room 1']);

        $open = $service->startSession($test->instructor_id, $test->code, radiusMeters: 0);
        $short = $service->startSession($realTeacher->id, $real->code, radiusMeters: 0);
        $this->assertTrue($open->expires_at->equalTo($open->session_ends_at));
        $this->assertGreaterThan(300, $open->codeSeconds(15));
        $this->assertSame(15, $short->codeSeconds(15));
        [$openCode, $shortCode] = [$open->session_code, $short->session_code];

        $this->travel(20)->minutes();
        $this->assertTrue($open->fresh()->validateCodeOrToken(null, $openCode)['valid']);
        $this->assertFalse($short->fresh()->validateCodeOrToken(null, $shortCode)['valid']);

        // A code the teacher replaced stops working here too.
        $service->refreshToken($open);
        $this->assertFalse($open->fresh()->validateCodeOrToken(null, $openCode)['valid']);

        // The signed QR an assistant shows follows the same rule.
        $openRaw = $tokens->tokenFor($tokens->issue($open->fresh(), $test->instructorUser));
        $shortRaw = $tokens->tokenFor($tokens->issue($short->fresh(), $realTeacher));
        $this->travel(5)->minutes();
        $this->assertSame('valid', $tokens->inspect($openRaw)['status']);
        $this->assertNotSame('valid', $tokens->inspect($shortRaw)['status']);

        $this->travelTo($open->fresh()->session_ends_at->copy()->addSecond());
        $this->assertSame('closed', $tokens->inspect($openRaw)['status']);
    }

    public function test_a_whole_class_day_works_with_the_test_accounts(): void
    {
        $this->artisan('test-data create --history=2')->assertSuccessful();
        Setting::set('feature.gps_verification', '1');
        Setting::set('require_biometric', '0');
        Setting::flushCache();
        $class = Subject::whereHas('schedules', fn ($query) => $query->where('day', 'Monday')->where('start_time', 'like', '07:30%'))
            ->whereHas('instructorUser', fn ($query) => $query->where('employee_id', 'TEST-T1'))->firstOrFail();
        $teacher = $class->instructorUser;
        [$first, $second, $third] = $class->enrolledStudents()->orderBy('users.id')->get()->all();
        $outsider = User::where('section', '!=', $class->section)->where('role', 'student')->firstOrFail();

        foreach ([[$teacher, 'TEST-T1'], [$first, $first->student_number]] as [$user, $id]) {
            $this->assertTrue(Hash::check(TestDataService::LOCAL_PASSWORD, $user->password));
            $this->assertTrue($user->is(User::findByIdentifier($id)));
        }

        $here = ['latitude' => 14.5995, 'longitude' => 120.9842, 'accuracy' => 9, 'location_timestamp_ms' => now()->getTimestampMs()];
        $session = $this->asActor($teacher)->postJson(route('teacher.qr.start'), ['subject_code' => $class->code, 'classroom_lat' => 14.5995, 'classroom_lng' => 120.9842,
            'teacher_accuracy' => 8, 'teacher_location_timestamp_ms' => now()->getTimestampMs(), 'radius_meters' => 50])->assertOk();
        foreach ([$first, $second, $outsider] as $student) {
            $this->asActor($student)->withHeaders(['X-Device-Key' => "device-{$student->id}-0123456789"])
                ->postJson(route('device.bind'), ['password' => TestDataService::LOCAL_PASSWORD, 'device_key' => "device-{$student->id}-0123456789"])->assertOk();
        }
        $scan = fn (User $student, array $what) => $this->asActor($student)->withHeaders(['X-Device-Key' => "device-{$student->id}-0123456789"])
            ->postJson(route('qr.scan.direct'), $what + $here);
        $scan($first, ['token' => $session->json('scan_url')])->assertOk()->assertJsonPath('status', 'Present');
        $scan($second, ['code' => $session->json('session_code')])->assertOk()->assertJsonPath('status', 'Present');
        $this->assertFalse($scan($outsider, ['code' => $session->json('session_code')])->isOk(), 'A student from another section got in.');

        $this->asActor($teacher)->getJson(route('teacher.qr.clockins', ['session_id' => $session->json('session_id')]))
            ->assertOk()->assertJsonPath('stats.present', 2)->assertJsonPath('stats.progress', 40);
        $this->asActor($teacher)->post(route('teacher.classroom.attendance.store', $class->code), ['date' => '2026-10-05', 'attendance' => [$third->id => 'Late']])->assertSessionHasNoErrors();
        $this->assertSame('Late', Attendance::where('user_id', $third->id)->where('subject_id', $class->id)->whereDate('date', '2026-10-05')->value('status'));

        $excuse = ExcuseSubmission::whereHas('attendance', fn ($query) => $query->where('subject_id', $class->id))->firstOrFail();
        $this->asActor(User::firstWhere('employee_id', 'TEST-T2'))->postJson(route('teacher.excuse.approve', $excuse), ['admin_notes' => 'No'])->assertForbidden();
        $this->asActor($teacher)->postJson(route('teacher.excuse.approve', $excuse), ['admin_notes' => 'Yes'])->assertOk()->assertJsonPath('status', 'approved');

        foreach (['teacher.dashboard', 'teacher.classroom.index', 'teacher.subjects', 'teacher.students', 'teacher.attendance', 'teacher.reports', 'teacher.excuse.reviews'] as $page) {
            $this->asActor($teacher)->followingRedirects()->get(route($page))->assertOk();
        }
        $this->asActor($teacher)->get(route('teacher.classroom.show', $class->code))->assertOk()->assertSee($third->name);
        $this->asActor($first)->followingRedirects()->get(route('student.schedule'))->assertOk()->assertSee($class->name);
        $this->asActor($first)->followingRedirects()->get(route('classes.index'))->assertOk()->assertSee($class->name);
        $this->asActor($first)->followingRedirects()->get(route('attendance.history'))->assertOk();

        $admin = $this->makeAdmin();
        foreach (['admin.dashboard', 'admin.students', 'admin.teachers', 'admin.subjects', 'admin.class-schedules.index', 'admin.attendance', 'admin.reports', 'admin.excuses'] as $page) {
            $this->asActor($admin)->withSession(['admin_2fa_verified' => true, 'admin_2fa_verified_at' => now()->timestamp])->followingRedirects()->get(route($page))->assertOk();
        }
        $this->asActor($first)->get(route('admin.dashboard'))->assertRedirect();
        $admin->forceDelete();

        $this->artisan('test-data reset --force')->assertSuccessful();
        foreach ($this->tableCounts() as $table => $count) {
            $this->assertSame(0, $count, "{$table} still has test records.");
        }
        $this->artisan('test-data create')->assertSuccessful();
        $this->assertSame(40, Enrollment::count());
    }
}
