<?php

namespace Tests\Feature;

use App\Support\ActivityLabel;
use App\Models\AttendanceSession;
use App\Events\AttendanceSessionChanged;
use App\Models\Attendance;
use App\Models\Subject;
use App\Models\User;
use App\Support\NotificationLevel;
use App\Services\SubjectScheduleService;
use App\Support\ScheduleDays;
use Spatie\Activitylog\Models\Activity;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

class FormAndHistoryUiTest extends TestCase
{
    use RefreshDatabase;

    public function test_class_day_buttons_show_the_saved_days_and_send_them_unchanged(): void
    {
        $html = Blade::render('<x-day-picker id="d" value="TTH" />');

        $this->assertStringContainsString('name="days" id="d" value="TTH"', $html);
        $this->assertSame(6, substr_count($html, 'type="checkbox"'));
        $this->assertMatchesRegularExpression('/value="T" aria-label="Tuesday"\s+checked/', $html);
        $this->assertMatchesRegularExpression('/value="TH" aria-label="Thursday"\s+checked/', $html);
        $this->assertSame(2, substr_count($html, ' checked'));

        $locked = Blade::render('<x-day-picker id="d" value="M" :disabled="true" />');
        $this->assertMatchesRegularExpression('/<fieldset[^>]*\sdisabled/', $locked);
    }

    public function test_days_joined_by_commas_keep_tuesday_and_sunday_apart(): void
    {
        $subject = Subject::create(['code' => 'DAY101', 'name' => 'Days', 'year_level' => '1', 'semester' => '1']);

        SubjectScheduleService::replace($subject, 'T,U', '08:00', '09:00');

        $this->assertSame(['Tuesday', 'Sunday'], $subject->schedules()->orderBy('id')->pluck('day')->all());
        $this->assertSame(7, substr_count(Blade::render('<x-day-picker id="d" value="T,U" />'), 'type="checkbox"'));
    }

    public function test_the_scanner_offers_a_real_button_when_location_is_blocked(): void
    {
        $scanner = File::get(resource_path('views/partials/student-scanner-modal.blade.php'));

        $this->assertSame(2, substr_count($scanner, 'data-action="allow-location"'));
        $this->assertStringContainsString("case 'allow-location': requestLocationAccess()", $scanner);
        $this->assertStringNotContainsString('Enable location permission to check in', $scanner);
    }

    public function test_student_histories_start_with_ten_rows(): void
    {
        foreach (['admin/student', 'teacher/student-detail'] as $view) {
            $html = File::get(resource_path("views/{$view}.blade.php"));
            $this->assertStringContainsString('history-table', $html);
            $this->assertStringContainsString('data-show-more="attendanceHistoryRows"', $html);
            $this->assertStringContainsString('>= 10) hidden', $html);
        }
    }

    public function test_an_unknown_address_leads_back_into_the_app(): void
    {
        $this->get('/no-such-page')->assertNotFound()->assertSee('Return to App')->assertDontSee('>Sign In<', false);
    }

    public function test_excuse_forms_show_missed_fields_in_the_page(): void
    {
        foreach (['excuses/form', 'parent/excuse-form', 'parent/excuse-form-general', 'teacher/my_excuses/create'] as $view) {
            $this->assertStringContainsString('data-inline-errors', File::get(resource_path("views/{$view}.blade.php")), $view);
        }
    }

    public function test_every_form_shows_missed_fields_in_the_page(): void
    {
        $this->assertStringContainsString("addEventListener('invalid'", File::get(public_path('js/field-errors.js')));
        foreach (['partials/navigation-controls', 'layouts/app', 'parent/guest-excuse'] as $view) {
            $this->assertStringContainsString("@include('partials.field-errors')", File::get(resource_path("views/{$view}.blade.php")), $view);
        }
        // A message under a field would move the sign-in form.
        $this->assertStringNotContainsString('field-errors', File::get(resource_path('views/auth/login.blade.php')));
    }

    public function test_bulk_excuse_buttons_wait_for_a_selection(): void
    {
        $html = File::get(resource_path('views/admin/excuses/index.blade.php'));

        $this->assertSame(2, substr_count($html, 'data-bulk-action disabled'));
        $this->assertStringContainsString('syncBulk', $html);
    }

    public function test_the_absent_report_says_when_no_attendance_was_taken(): void
    {
        $teacher = User::forceCreate(['name' => 'Test Teacher', 'email' => 'teacher@example.test', 'password' => 'secret', 'role' => 'teacher', 'employee_id' => 'T-ABS', 'email_verified_at' => now()]);
        $student = User::forceCreate(['name' => 'Test Student', 'email' => 'student@example.test', 'password' => 'secret', 'role' => 'student', 'student_number' => '7654321', 'email_verified_at' => now()]);
        Subject::create(['code' => 'ABS101', 'name' => 'Absent', 'year_level' => '1', 'semester' => '1', 'instructor_id' => $teacher->id]);
        $this->actingAs($teacher)->get('/teacher/absent?date=2026-01-05')->assertOk()
            ->assertSee('No attendance was taken in your classes that day.')->assertDontSee('No one was marked absent');

        Attendance::create(['user_id' => $student->id, 'subject_code' => 'ABS101', 'date' => '2026-01-05', 'status' => 'Present']);
        $this->actingAs($teacher)->get('/teacher/absent?date=2026-01-05')->assertOk()->assertSee('No one was marked absent in your classes.');
    }

    public function test_excused_classes_count_as_attended_in_the_teacher_class_list(): void
    {
        foreach (['admin/attendance/index' => '$log->excused_count) / $log->total', 'teacher/subject-students' => 'AttendanceRate::of($creditable, $totalRecords)'] as $view => $formula) {
            $this->assertStringContainsString($formula, File::get(resource_path("views/{$view}.blade.php")), $view);
        }
    }

    public function test_every_report_counts_excused_classes_as_attended(): void
    {
        $student = User::forceCreate(['name' => 'Report Student', 'email' => 'report@example.test', 'password' => 'secret', 'role' => 'student', 'student_number' => '7654322', 'course' => 'BSCS', 'year_level' => '1', 'email_verified_at' => now()]);
        Subject::create(['code' => 'REP101', 'name' => 'Reports', 'year_level' => '1', 'semester' => '1']);
        foreach ([['Present', false], ['Late', false], ['Absent', true], ['Absent', false]] as $i => [$status, $excused]) {
            Attendance::forceCreate(['user_id' => $student->id, 'subject_code' => 'REP101', 'date' => '2026-01-0' . ($i + 5), 'status' => $status, 'excused' => $excused]);
        }

        $service = app(\App\Services\AttendanceReportService::class);
        foreach (['percentage', 'class_summary', 'subject_summary', 'date_range'] as $type) {
            $report = $service->generate(['type' => $type, 'start_date' => '2026-01-01', 'end_date' => '2026-01-31']);
            $this->assertEquals(75, $report['stats']['rate'], $type);
            if ($type !== 'date_range') {
                $this->assertEquals(75, data_get($report['data']->first(), 'rate'), $type);
            }
        }
        $this->assertSame(75, $service->summarizeQuery(Attendance::where('subject_code', 'REP101'))['rate']);
    }

    public function test_a_report_without_records_shows_no_rate(): void
    {
        $teacher = User::forceCreate(['name' => 'Empty Teacher', 'email' => 'empty@example.test', 'password' => 'secret', 'role' => 'teacher', 'employee_id' => 'T-EMP', 'email_verified_at' => now()]);
        Subject::create(['code' => 'EMP101', 'name' => 'Empty', 'year_level' => '1', 'semester' => '1', 'instructor_id' => $teacher->id]);

        $this->actingAs($teacher)->get('/teacher/reports')->assertOk()->assertSee('—</div>', false)->assertDontSee('>0%</div>', false);
    }

    public function test_filter_chips_wrap_on_phones_instead_of_hiding_past_the_edge(): void
    {
        $compact = File::get(public_path('css/compact-ui.css'));
        $this->assertStringContainsString('.pf-content .pf-filter-pills { flex-wrap: wrap;', $compact);
        $this->assertStringContainsString('.sf-content .sf-filter-pills.sf-filter-pills { flex-wrap: wrap;', $compact);
        $this->assertStringContainsString('.directory-status-tabs { display: flex; flex-wrap: wrap;', File::get(public_path('css/admin-academic.css')));
        $this->assertStringContainsString('.ac-row-actions:has(> :nth-child(2)) { display: contents; }', File::get(public_path('css/attendance-calendar.css')));
    }

    public function test_the_role_picker_has_a_name_for_screen_readers(): void
    {
        $this->assertStringContainsString('<select name="role" aria-label="Role"', File::get(resource_path('views/admin/roles/index.blade.php')));
    }

    private function account(string $role, array $extra = []): User
    {
        return User::forceCreate($extra + ['name' => 'Test Account', 'email' => $role . '.account@gmail.com', 'password' => 'secret', 'role' => $role, 'email_verified_at' => now()]);
    }

    public function test_teacher_sign_up_asks_only_for_the_name_and_employee_id(): void
    {
        $page = File::get(resource_path('views/auth/register.blade.php'));
        foreach (['first_name', 'middle_name', 'surname', 'employee_id'] as $field) {
            $this->assertStringContainsString('name="' . $field . '"', $page);
        }
        foreach (['department', 'position', 'specialization'] as $field) {
            $this->assertStringNotContainsString('name="' . $field . '"', $page);
        }
    }

    public function test_an_admin_adds_a_teacher_with_separate_names_and_an_employee_id(): void
    {
        $admin = $this->account('admin', ['admin_sub_role' => 'admin']);
        $this->actingAs($admin)->get(route('admin.teacher.create'))->assertOk()
            ->assertSee('name="surname"', false)->assertDontSee('name="department"', false)->assertDontSee('name="position"', false);

        $this->actingAs($admin)->post(route('admin.teacher.store'), [
            'first_name' => 'Ana', 'middle_name' => 'Reyes', 'surname' => 'Santos', 'employee_id' => 'T-901', 'email' => 'ana.santos@gmail.com',
            'password' => 'Str0ng!Passw0rd#26', 'password_confirmation' => 'Str0ng!Passw0rd#26',
        ])->assertSessionHasNoErrors();

        $this->assertDatabaseHas('users', ['name' => 'Ana Reyes Santos', 'employee_id' => 'T-901', 'role' => 'teacher']);
    }

    #[\PHPUnit\Framework\Attributes\TestWith(['teacher', 'teacher.profile', 'tab-credentials'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['parent', 'parent.profile', 'tab-security'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['admin', 'admin.profile', 'admPhoneSection'])]
    public function test_email_phone_and_password_are_together_for_every_role(string $role, string $route, string $section): void
    {
        $user = $this->account($role, $role === 'admin' ? ['admin_sub_role' => 'admin'] : []);
        $this->withSession(['admin_2fa_verified' => true, 'admin_2fa_user_id' => $user->id, 'admin_2fa_verified_at' => now()->timestamp]);
        $page = $this->actingAs($user)->get(route($route));
        $this->assertSame('', (string) $page->headers->get('Location'));
        $dom = new \DOMDocument();
        $dom->loadHTML($page->assertOk()->assertSee('Email, phone &amp; password', false)->getContent(), LIBXML_NOERROR | LIBXML_NOWARNING);
        $this->assertSame(1, (new \DOMXPath($dom))->query('//*[@id="' . $section . '"]//input[@name="phone"]')->length);

        $this->actingAs($user)->post(route('settings.update'), ['phone' => '09171234567'])->assertRedirect(route($route) . '#' . $section);
        $this->assertSame('09171234567', $user->fresh()->phone);
    }

    public function test_every_kind_of_notification_says_how_much_it_matters(): void
    {
        $this->assertSame('Urgent', NotificationLevel::for('warning_3')->label());
        $this->assertSame('Important', NotificationLevel::for('absence_alert')->label());
        $this->assertSame('For your info', NotificationLevel::for('something_new')->label());
        foreach (['notifications', 'parent/notifications', 'admin/notifications/index', 'teacher/notifications/index'] as $view) {
            $this->assertStringContainsString('<x-notification-level', File::get(resource_path("views/{$view}.blade.php")), $view);
        }
        foreach (['student', 'parent', 'teacher', 'admin'] as $role) {
            $this->assertStringContainsString('level_label', File::get(public_path("js/{$role}-frontend.js")), $role);
        }
    }

    public function test_the_account_menu_has_no_manage_devices_and_no_founding_year(): void
    {
        foreach (['layouts/sidebars/partials/account-footer', 'layouts/teacher-shell', 'layouts/app', 'auth/login', 'auth/register'] as $view) {
            $path = resource_path("views/{$view}.blade.php");
            $this->assertDoesNotMatchRegularExpression('/Manage devices|Est\. 1948/i', File::get($path), $view);
        }
    }

    public function test_a_schedule_reads_as_days_and_hours(): void
    {
        $slot = fn (string $day, ?string $from, ?string $to) => (object) ['day' => $day, 'start_time' => $from, 'end_time' => $to];

        $this->assertSame('Tue 1:00–2:00 PM', ScheduleDays::label([$slot('Tuesday', '13:00:00', '14:00:00')]));
        $this->assertSame('Mon, Thu 11:00 AM–12:30 PM; Sun 8:00–9:00 AM', ScheduleDays::label([
            $slot('Sunday', '08:00', '09:00'), $slot('Thursday', '11:00', '12:30'), $slot('Monday', '11:00', '12:30'),
        ]));
        $this->assertSame('Fri', ScheduleDays::label([$slot('Friday', null, null)]));
        $this->assertSame('', ScheduleDays::label([]));
    }

    public function test_the_attendance_pdf_and_its_preview_go_straight_to_the_table(): void
    {
        $student = $this->account('student', ['name' => 'Preview Student', 'student_number' => '9900777']);
        Subject::create(['code' => 'PDF101', 'name' => 'Printing', 'year_level' => '1', 'semester' => '1']);
        for ($i = 1; $i <= 12; $i++) {
            Attendance::create(['user_id' => $student->id, 'subject_code' => 'PDF101', 'date' => sprintf('2026-01-%02d', $i), 'status' => $i < 12 ? 'Present' : 'Late']);
        }
        $admin = $this->account('admin');

        $preview = $this->actingAs($admin)->get(route('admin.attendance.preview', ['subject' => 'PDF101', 'date_from' => '2026-01-01']))->assertOk()
            ->assertSee('From: Jan 1, 2026 · Class: PDF101')->assertSee('12 records: 11 present, 1 late, 0 absent, 0 excused')
            ->assertSee('Showing the first 10.')->assertSee('all 12.')
            ->assertDontSee('Applied Filters')->assertDontSee('Total Records')->getContent();
        $this->assertSame(10, substr_count($preview, '9900777'));

        $this->get(route('admin.attendance.preview', ['subject' => 'NONE']))->assertOk()
            ->assertSee('No attendance records match these filters.')->assertDontSee('0 records');

        $pdf = view('admin.attendance.pdf', ['logs' => Attendance::with('user', 'subject')->get(), 'filters' => ['subject' => 'PDF101']])->render();
        $this->assertStringContainsString('12 records: 11 present', $pdf);
        $this->assertStringNotContainsString('class="stats-grid"', $pdf);
    }

    public function test_a_hand_made_attendance_change_is_one_audit_entry_with_the_reason_and_the_values(): void
    {
        $teacher = $this->account('teacher');
        $student = $this->account('student', ['name' => 'Audit Student', 'student_number' => '9900778']);
        Subject::create(['code' => 'AUD101', 'name' => 'Audits', 'year_level' => '1', 'semester' => '1', 'instructor_id' => $teacher->id]);
        $record = Attendance::create(['user_id' => $student->id, 'subject_code' => 'AUD101', 'date' => '2026-01-05', 'status' => 'Present', 'time_in' => '08:00:00']);
        $entries = fn () => Activity::where('subject_type', Attendance::class)->where('subject_id', $record->id)->orderBy('id')->get();
        $this->assertCount(1, $entries());

        // By the teacher, then by an administrator.
        $this->actingAs($teacher)->postJson(route('teacher.attendance.override', $record), ['status' => 'Late', 'reason' => 'Came in late'])->assertOk();
        $this->assertCount(2, $entries());
        $entry = $entries()->last();
        $this->assertSame('updated', $entry->event);
        $this->assertSame($teacher->id, $entry->causer_id);
        $this->assertSame('Attendance status overridden from Present to Late. Reason: Came in late', $entry->description);
        $this->assertSame(['Present', 'Late', 'Came in late'], [$entry->properties['old']['status'], $entry->properties['attributes']['status'], $entry->properties['reason']]);

        $this->flushSession();
        $admin = $this->account('admin', ['admin_sub_role' => 'admin']);
        $this->actingAs($admin)->post(route('admin.attendance.override', $record), ['status' => 'Absent', 'reason' => 'Checked again'])->assertSessionHas('success');
        $this->flushSession();
        $this->assertCount(3, $entries());
        $this->assertStringContainsString('changed from Late to Absent. Reason: Checked again', $entries()->last()->description);
        $this->assertSame($admin->id, $entries()->last()->causer_id);

        // Nothing changed, but the action is still kept, and later changes get their own words back.
        $this->actingAs($teacher)->postJson(route('teacher.attendance.override', $record), ['status' => 'Absent', 'reason' => 'Same again'])->assertOk();
        $this->assertCount(4, $entries());
        $this->assertStringContainsString('Same again', $entries()->last()->description);
        $record->refresh()->update(['status' => 'Present']);
        $this->assertSame('updated', $entries()->last()->description);
    }

    public function test_the_system_tagline_is_gone_and_the_administrators_list_has_no_idle_tick_boxes(): void
    {
        $teacher = $this->account('teacher');
        $admin = $this->account('admin', ['admin_sub_role' => 'admin']);
        Subject::create(['code' => 'TAG101', 'name' => 'Taglines', 'year_level' => '1', 'semester' => '1', 'instructor_id' => $teacher->id]);

        foreach ([[$teacher, 'teacher.attendance.preview'], [$teacher, 'teacher.students.preview'], [$admin, 'admin.attendance.preview'], [$admin, 'admin.students.preview']] as [$user, $page]) {
            $this->flushSession();
            $this->actingAs($user)->get(route($page))->assertOk()->assertDontSee('Biometric-Based');
        }
        $this->assertStringNotContainsString('Biometric-Based', view('layouts.pdf')->render());
        $this->actingAs($admin)->get(route('admin.admins'))->assertOk()->assertSee($admin->name)->assertDontSee('admin-checkbox');
    }

    public function test_opening_extending_and_closing_attendance_are_one_audit_entry_each(): void
    {
        $teacher = $this->account('teacher');
        $subject = Subject::create(['code' => 'LOG101', 'name' => 'Logs', 'year_level' => '1', 'semester' => '1', 'instructor_id' => $teacher->id]);
        $this->actingAs($teacher);
        $session = AttendanceSession::create(['subject_code' => $subject->code, 'created_by' => $teacher->id, 'token' => AttendanceSession::generateToken('LOG101'), 'session_code' => '778899', 'expires_at' => now()->addMinute(), 'session_ends_at' => now()->addMinutes(30), 'active' => true]);
        AttendanceSessionChanged::dispatch($session->id, $teacher->id, 'LOG101', 'started', $session->session_ends_at->timestamp);
        $entries = fn () => Activity::where('subject_type', AttendanceSession::class)->where('subject_id', $session->id)->orderBy('id')->get();
        $this->assertSame([['attendance_session_started', 'created', 'attendance-session']], $entries()->map(fn ($entry) => [$entry->description, $entry->event, $entry->log_name])->all());
        $this->assertSame('LOG101', $entries()->last()->properties['attributes']['subject_code']);

        $this->postJson(route('teacher.qr.stop'), ['session_id' => $session->id])->assertOk();
        $this->assertSame(['attendance_session_started', 'attendance_session_closed'], $entries()->pluck('description')->all());
        $closed = $entries()->last();
        $this->assertSame(['updated', $teacher->id, true, false], [$closed->event, $closed->causer_id, $closed->properties['old']['active'], $closed->properties['attributes']['active']]);
        $this->assertSame('Closed attendance for LOG101', (new ActivityLabel(collect([$closed])))->for($closed));
    }

    public function test_an_account_change_is_one_audit_entry_and_is_found_under_its_kind(): void
    {
        $admin = $this->account('admin', ['admin_sub_role' => 'admin']);
        $student = $this->account('student', ['name' => 'Once Student', 'student_number' => '9900779']);
        $entries = fn () => Activity::where('subject_type', User::class)->where('subject_id', $student->id)->orderBy('id')->get();
        $this->assertCount(1, $entries());

        $this->actingAs($admin)->patch(route('admin.student.deactivate', $student))->assertSessionHas('success');
        $this->assertCount(2, $entries());
        $this->assertSame(['updated', false], [$entries()->last()->event, $entries()->last()->properties['attributes']['is_active']]);
        $this->assertStringStartsWith('Deactivated student account', $entries()->last()->description);

        $this->get(route('admin.activity.log', ['action' => 'updated']))->assertOk()->assertSee('Deactivated student account');
        $this->get(route('admin.activity.log', ['action' => 'deleted']))->assertOk()->assertDontSee('Deactivated student account');

        $this->delete(route('admin.student.destroy', $student))->assertSessionHas('success');
        $this->assertCount(3, $entries());
        $this->assertSame('deleted', $entries()->last()->event);
    }

    public function test_the_student_and_subject_reports_start_with_the_table(): void
    {
        $teacher = $this->account('teacher', ['name' => 'Report Teacher']);
        $admin = $this->account('admin', ['admin_sub_role' => 'admin']);
        Subject::create(['code' => 'REP101', 'name' => 'Reports', 'course' => 'BSIT', 'units' => 3, 'year_level' => '1', 'semester' => '1', 'instructor_id' => $teacher->id]);
        foreach (range(1, 12) as $i) {
            User::forceCreate(['name' => "Report Student {$i}", 'email' => "report{$i}@gmail.com", 'password' => 'secret', 'role' => 'student', 'course' => 'BSIT', 'year_level' => '1', 'semester' => '1', 'student_number' => (string) (9900800 + $i)]);
        }

        $student = User::where('student_number', '9900801')->firstOrFail();
        foreach (['2026-01-05' => 'Present', '2026-01-06' => 'Late', '2026-01-07' => 'Absent', '2026-01-08' => 'Present'] as $day => $status) {
            Attendance::create(['user_id' => $student->id, 'subject_code' => 'REP101', 'date' => $day, 'status' => $status]);
        }

        $this->actingAs($admin)->get(route('admin.students.preview', ['course' => 'BSIT']))->assertOk()
            ->assertSee('Course: BSIT')->assertSee('12 students: 12 BSIT · 1 absence')->assertSee('The PDF has all 12.')
            ->assertDontSee('Applied Filters')->assertDontSee('Total Students');
        $this->get(route('admin.students.preview', ['search' => 'nobody']))->assertOk()->assertSee('No students match these filters.');
        foreach (['admin.students.pdf', 'admin.subjects.pdf'] as $pdf) {
            $this->assertStringStartsWith('%PDF', $this->get(route($pdf))->assertOk()->getContent());
        }
        $filters = [];
        $html = view('admin.subjects.pdf', ['subjects' => Subject::with('instructorUser')->get(), 'filters' => $filters])->render();
        $this->assertStringContainsString('1 class: 1 BSIT · 3 units', $html);
        $this->assertStringContainsString('Report Teacher', $html);

        $this->flushSession();
        $this->actingAs($teacher)->get(route('teacher.students.preview'))->assertOk()->assertSee('Teacher: Report Teacher')->assertSee('75%')->assertDontSee('Report Summary');
        $this->assertStringStartsWith('%PDF', $this->get(route('teacher.students.pdf'))->assertOk()->getContent());
    }

    /** Every page says "class" and "excuse"; the menus already do. */
    public function test_pages_say_class_and_excuse(): void
    {
        $wrong = [];
        foreach (\Illuminate\Support\Facades\File::allFiles(resource_path('views')) as $file) {
            // "MIS subject code" and the student list files keep the words of the MIS files.
            if (str_contains($file->getRelativePathname(), 'mis_imports')) {
                continue;
            }
            $html = preg_replace('/\{\{--.*?--\}\}|<!--.*?-->|<style.*?<\/style>|<script.*?<\/script>|\{\{.*?\}\}|@php.*?@endphp/s', '', $file->getContents());
            if (preg_match('/>[^<>{}$=\'\[\]]*\b(subjects?|excuse (?:letter|submission|request)s?)\b[^<>{}$=\'\[\]]*</i', $html, $found)) {
                $wrong[] = $file->getRelativePathname() . ': ' . trim($found[0]);
            }
        }
        $this->assertSame([], $wrong);

        $admin = User::forceCreate(['name' => 'Word Admin', 'email' => 'word.admin@gmail.com', 'password' => 'secret', 'role' => 'admin', 'admin_sub_role' => 'admin']);
        $this->actingAs($admin)->withSession(['admin_2fa_verified' => true])->get(route('admin.subjects'))->assertOk()
            ->assertSee('Add Class')->assertSee('No classes found')->assertDontSee('Add Subject');
        $this->post(route('admin.class-schedules.store'), [])->assertSessionHasErrors(['subject_id' => 'The class field is required.']);
        $classes = collect(\App\Support\AdminNavigation::searchItems($admin))->firstWhere('id', 'admin.subjects');
        $this->assertSame(['Classes & enrollment', 'subjects'], [$classes['label'], $classes['keywords']]);
    }

    /** The audit log file uses the names and words of the page. */
    public function test_audit_log_file_reads_like_the_page(): void
    {
        $admin = User::forceCreate(['name' => 'File Admin', 'email' => 'file.admin@gmail.com', 'password' => 'secret', 'role' => 'admin', 'admin_sub_role' => 'admin', 'department' => 'Registrar']);
        $student = User::forceCreate(['name' => 'Lito File', 'email' => 'lito.file@gmail.com', 'password' => 'secret', 'role' => 'student', 'student_number' => '9900970']);
        $this->actingAs($admin)->withSession(['admin_2fa_verified' => true]);
        $mark = Attendance::create(['user_id' => $student->id, 'subject_code' => 'FILE101', 'date' => '2026-01-05', 'status' => 'Absent']);
        $mark->update(['status' => 'Present']);

        $csv = $this->get(route('admin.activity.log.export'))->assertOk()->streamedContent();
        $this->assertStringContainsString('"Changed Lito File from absent to present, FILE101"', $csv);
        $this->assertStringContainsString('Status: Absent to Present', $csv);
        $this->assertStringNotContainsString("Attendance #{$mark->id}", $csv);
        $this->assertStringNotContainsString('User_id', $csv);

        // The filter lists the departments administrators really have.
        $this->get(route('admin.admins'))->assertOk()->assertSee('<option value="Registrar"', false)->assertDontSee('Information Tech');
    }
}
