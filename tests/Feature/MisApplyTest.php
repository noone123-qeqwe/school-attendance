<?php

namespace Tests\Feature;

use App\Enums\MisImportStatus;
use App\Models\AcademicYear;
use App\Models\Attendance;
use App\Models\AttendanceSession;
use App\Models\ClassSchedule;
use App\Models\ClassStudentAssistant;
use App\Models\Course;
use App\Models\Department;
use App\Models\MisAlias;
use App\Models\MisImportBatch;
use App\Models\MisImportRow;
use App\Models\Section;
use App\Models\Subject;
use App\Models\User;
use App\Services\FeatureFlagService;
use App\Services\MisImport\ImportPlanner;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use Tests\Concerns\BuildsClasses;
use Tests\Concerns\BuildsMisFiles;
use Tests\TestCase;

/** Matching MIS class lists with live records, applying them and undoing them. */
class MisApplyTest extends TestCase
{
    use BuildsClasses;
    use BuildsMisFiles;
    use RefreshDatabase;

    private User $admin;
    private User $teacher;
    private User $ana;
    private User $jose;
    private User $carla;
    private AcademicYear $term;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Carbon::setTestNow(Carbon::parse('2026-09-07 08:00:00', 'Asia/Manila')); // a Monday
        $this->admin = $this->makeUser('admin', ['admin_sub_role' => 'admin', 'section' => null]);
        app(FeatureFlagService::class)->set('feature.mis_import', true, $this->admin);
        $this->term = $this->makeTerm(1, true, '2026-08-01', '2026-12-20');
        $this->teacher = $this->makeUser('teacher', ['name' => 'Pedro Cruz']);
        // The file prints 2411001, 24J1002 (an MIS error) and 2411003.
        $this->ana = $this->makeUser('student', ['student_number' => '2411001', 'name' => 'Ana B. Santos']);
        $this->jose = $this->makeUser('student', ['student_number' => '2421002', 'name' => 'Jose C. Penaflor Jr.']);
        $this->carla = $this->makeUser('student', ['student_number' => '2411003', 'name' => 'Carla Reyes']);
    }

    private function signIn(?User $admin = null): static
    {
        $admin ??= $this->admin;
        $this->flushSession();

        return $this->actingAs($admin)->withSession([
            'admin_2fa_verified' => true,
            'admin_2fa_user_id' => $admin->id,
            'admin_2fa_verified_at' => now()->timestamp,
        ]);
    }

    /**
     * @param array<string, string|null> $cells
     * @param list<array<int, string>>|null $students
     */
    private function import(array $cells = [], ?array $students = null): MisImportBatch
    {
        $this->travel(1)->minutes();
        // A number in an unused cell keeps two equal lists from being the same file.
        $path = $this->masterListPath($cells + ['A1' => 'Copy ' . (MisImportBatch::count() + 1)], $students);
        $this->signIn()->post(route('admin.mis-imports.store'), ['documents' => [$this->misUpload($path)]])->assertSessionHas('success');

        return MisImportBatch::latest('id')->firstOrFail();
    }

    /** @return array<string, mixed> */
    private function plan(MisImportBatch $batch): array
    {
        return app(ImportPlanner::class)->plan($batch->fresh());
    }

    /** @return array<string, mixed> */
    private function classPlan(MisImportBatch $batch): array
    {
        return $this->plan($batch)['classes'][1];
    }

    private function classRow(MisImportBatch $batch): MisImportRow
    {
        return $batch->rows()->where('kind', 'class')->sole();
    }

    private function studentRow(MisImportBatch $batch, int $index): MisImportRow
    {
        return $batch->rows()->where('kind', 'student')->orderBy('row_no')->get()[$index];
    }

    /** @param array<string, mixed> $class */
    private function choose(MisImportBatch $batch, array $class = [], array $students = []): TestResponse
    {
        return $this->signIn()->post(route('admin.mis-imports.choices', $batch), [
            'classes' => [$this->classRow($batch)->id => $class],
            'students' => $students,
        ]);
    }

    private function linkTeacher(MisImportBatch $batch): void
    {
        $this->choose($batch, ['teacher' => (string) $this->teacher->id])->assertSessionHas('success');
    }

    private function apply(MisImportBatch $batch, ?string $hash = null): TestResponse
    {
        return $this->signIn()->post(route('admin.mis-imports.apply', $batch), ['plan' => $hash ?? $this->plan($batch)['hash']]);
    }

    private function applied(array $cells = [], ?array $students = null): MisImportBatch
    {
        $batch = $this->import($cells, $students);
        $this->linkTeacher($batch);
        $this->apply($batch)->assertSessionHas('success');
        $this->assertSame(MisImportStatus::Applied, $batch->fresh()->status);

        return $batch->fresh();
    }

    /** @return array<string, string> */
    private function liveTables(): array
    {
        $tables = [];
        foreach (['users', 'subjects', 'sections', 'class_schedules', 'schedules', 'enrollments', 'attendances', 'notifications'] as $table) {
            $tables[$table] = DB::table($table)->orderBy('id')->get()->toJson();
        }

        return $tables;
    }

    /** @return list<int> */
    private function classList(Subject $subject): array
    {
        return DB::table('enrollments')->where('subject_id', $subject->id)->orderBy('user_id')->pluck('user_id')->map(fn ($id) => (int) $id)->all();
    }

    // ---------------------------------------------------------------- matching

    public function test_matching_changes_nothing_and_finds_each_student_by_the_owners_rules(): void
    {
        $batch = $this->import();
        $before = $this->liveTables();
        $students = array_values($this->classPlan($batch)['students']);

        $this->assertSame(['matched', 'by_digits', 'matched'], array_column($students, 'state'));
        $this->assertSame([$this->ana->id, $this->jose->id, $this->carla->id], array_map(fn (array $s) => $s['user']->id, $students));
        $this->assertSame($before, $this->liveTables());
    }

    public function test_the_last_digits_never_match_without_the_same_name(): void
    {
        $this->jose->update(['name' => 'Mark Lopez']);
        $this->assertSame('unresolved', array_values($this->classPlan($this->import())['students'])[1]['state']);
    }

    public function test_two_accounts_that_fit_are_left_to_an_admin(): void
    {
        $this->makeUser('student', ['student_number' => '2431002', 'name' => 'Jose C. Peñaflor Jr.']);
        $student = array_values($this->classPlan($this->import())['students'])[1];

        $this->assertSame('unresolved', $student['state']);
        $this->assertCount(2, $student['candidates']);
    }

    public function test_a_valid_number_that_is_not_found_is_reported_and_never_matched_by_its_last_digits(): void
    {
        $this->ana->update(['student_number' => '2421001']);
        $student = array_values($this->classPlan($this->import())['students'])[0];

        $this->assertSame('unresolved', $student['state']);
        $this->assertStringContainsString('not found', $student['message']);
    }

    public function test_the_right_number_with_another_name_is_a_conflict(): void
    {
        $this->ana->update(['name' => 'Mark Lopez']);
        $student = array_values($this->classPlan($this->import())['students'])[0];

        $this->assertSame('unresolved', $student['state']);
        $this->assertStringContainsString('name', $student['message']);
        $this->assertSame([$this->ana->id], array_map(fn (User $user) => $user->id, $student['candidates']));
    }

    public function test_accounts_that_cannot_join_a_class_are_reported(): void
    {
        $this->ana->forceFill(['is_active' => false])->save();
        $this->jose->delete();
        $this->carla->forceFill(['student_registration_pending' => true])->save();
        $plan = $this->classPlan($this->import());

        $this->assertSame(['unresolved', 'unresolved', 'unresolved'], array_column($plan['students'], 'state'));
        $messages = implode(' ', array_column($plan['students'], 'message'));
        $this->assertStringContainsString('deactivated', $messages);
        $this->assertStringContainsString('waiting for approval', $messages);
        $this->assertSame([], $plan['enroll']);
    }

    public function test_an_admin_can_choose_or_skip_a_student_and_the_choice_is_remembered(): void
    {
        $this->jose->update(['name' => 'Joey Lopez']);
        $batch = $this->import();
        $row = $this->studentRow($batch, 1);

        $this->choose($batch, [], [$row->id => ['number' => '9999999']])->assertSessionHasErrors("students.{$row->id}.number");
        $this->choose($batch, [], [$row->id => ['number' => '2421002']])->assertSessionHas('success');
        $this->assertSame('chosen', $this->classPlan($batch)['students'][$row->id]['state']);
        $this->choose($batch, ['teacher' => (string) $this->teacher->id], [$row->id => ['pick' => (string) $this->jose->id], $this->studentRow($batch, 2)->id => ['pick' => 'skip']]);
        $this->apply($batch)->assertSessionHas('success');
        $this->assertSame([$this->ana->id, $this->jose->id], $this->classList(Subject::where('mis_section_no', '1404')->sole()));

        $next = $this->import(['H18' => '1405']);
        $this->assertSame('chosen', array_values($this->classPlan($next)['students'])[1]['state']);
        // The wrong number is never written to the account.
        $this->assertSame('2421002', $this->jose->fresh()->student_number);
    }

    public function test_one_account_cannot_be_used_for_two_students(): void
    {
        $batch = $this->import();
        $row = $this->studentRow($batch, 2);
        $this->choose($batch, [], [$row->id => ['pick' => (string) $this->ana->id]]);

        $this->assertSame('unresolved', $this->classPlan($batch)['students'][$row->id]['state']);
    }

    public function test_a_teacher_is_never_assigned_from_a_name_until_an_admin_links_it_once(): void
    {
        $batch = $this->import();
        $class = $this->classPlan($batch);
        $this->assertNull($class['teacher']);
        $this->assertNotSame([], $class['blocks']);
        $this->apply($batch)->assertSessionHas('error');
        $this->assertSame(0, Subject::count());

        $this->linkTeacher($batch);
        $this->assertSame($this->teacher->id, $this->classPlan($batch)['teacher']->id);
        $this->assertSame($this->teacher->id, $this->classPlan($this->import(['H18' => '1405']))['teacher']->id);

        // A second teacher with the same name puts the link in doubt.
        $this->makeUser('teacher', ['name' => 'Pedro S. Cruz']);
        $this->assertNull($this->classPlan($this->import(['H18' => '1406']))['teacher']);
    }

    public function test_only_an_active_teacher_can_be_linked_and_a_link_can_be_removed(): void
    {
        $batch = $this->import();
        $this->choose($batch, ['teacher' => (string) $this->ana->id])->assertSessionHasErrors();
        $this->assertSame(0, MisAlias::count());

        $this->linkTeacher($batch);
        $this->signIn()->post(route('admin.mis-imports.links.remove', MisAlias::where('type', 'teacher')->sole()))->assertSessionHas('success');
        $this->assertNull($this->classPlan($this->import(['H18' => '1405']))['teacher']);
    }

    public function test_a_missing_term_blocks_and_is_never_created(): void
    {
        $batch = $this->import(['A10' => 'Second Semester 2026 - 2027']);
        $this->linkTeacher($batch);

        $this->assertStringContainsString('Academic terms', implode(' ', $this->classPlan($batch)['blocks']));
        $this->assertSame(1, AcademicYear::count());
    }

    public function test_mixed_year_levels_and_unclear_times_wait_for_an_admin(): void
    {
        $students = $this->misStudents();
        $students[2][2] = '4';
        $batch = $this->import(['H15' => '10:00 - 11:00'], $students);
        $this->linkTeacher($batch);
        $this->assertCount(2, $this->classPlan($batch)['blocks']);

        $this->choose($batch, ['fields' => ['time1' => 'later']])->assertSessionHasErrors();
        $this->choose($batch, ['year_level' => '4', 'fields' => ['time1' => '10:00 - 11:00 am']])->assertSessionHas('success');
        $this->assertSame([], $this->classPlan($batch)['blocks']);
        $this->apply($batch)->assertSessionHas('success');

        $subject = Subject::sole();
        $this->assertSame(4, (int) $subject->year_level);
        $this->assertSame(3, $subject->schedules()->count());
        // The original text stays beside the correction.
        $this->assertSame('10:00 - 11:00', $this->classRow($batch)->fields['time1']['raw']);
    }

    public function test_a_schedule_marked_tba_makes_a_class_without_meeting_times(): void
    {
        $this->applied(['H15' => 'TBA', 'S15' => 'TBA', 'AC15' => 'TBA']);

        $this->assertSame(0, Subject::sole()->schedules()->count());
    }

    // ---------------------------------------------------------------- applying

    public function test_an_approved_list_creates_the_class_its_schedule_and_its_class_list(): void
    {
        $lookalike = $this->makeUser('student', ['student_number' => '2411999', 'section' => '1404']);
        $users = DB::table('users')->orderBy('id')->get()->toJson();
        $batch = $this->applied();

        $subject = Subject::sole();
        $this->assertSame(['WPD-1404', 'Web Programming and Design', '1404', '1404', 'WPD', 3, 1, $this->term->id, $this->teacher->id], [
            $subject->code, $subject->name, $subject->section, $subject->mis_section_no, $subject->mis_subject_code,
            (int) $subject->year_level, (int) $subject->semester, (int) $subject->academic_year_id, (int) $subject->instructor_id,
        ]);
        $this->assertSame(['Monday', 'Wednesday', 'Friday'], $subject->schedules()->orderBy('id')->pluck('day')->all());
        $this->assertSame('511', $subject->schedules()->first()->room);
        $this->assertSame([$this->ana->id, $this->jose->id, $this->carla->id], $this->classList($subject));
        $this->assertFalse($subject->hasStudent($lookalike));
        $this->assertSame($users, DB::table('users')->orderBy('id')->get()->toJson());
        $this->assertEqualsCanonicalizing([$this->ana->id, $this->jose->id, $this->carla->id], DB::table('notifications')->pluck('user_id')->all(), 'Only the students who were added are told.');
        $this->assertSame($this->admin->id, (int) $batch->applied_by);
        $this->signIn()->get(route('admin.mis-imports.show', $batch))->assertOk()->assertSee('WPD-1404')->assertSee('Undo import');
    }

    public function test_absences_follow_the_imported_class_list_and_stop_after_undo(): void
    {
        $this->makeUser('student', ['student_number' => '2411999', 'section' => '1404']);
        $batch = $this->applied();
        Carbon::setTestNow(Carbon::parse('2026-09-07 15:00:00', 'Asia/Manila'));
        $this->artisan('attendance:mark-absent')->assertSuccessful();
        $this->assertSame([$this->ana->id, $this->jose->id, $this->carla->id],
            Attendance::orderBy('user_id')->pluck('user_id')->map(fn ($id) => (int) $id)->all());

        $this->signIn()->post(route('admin.mis-imports.undo', $batch))->assertSessionHas('success');
        Carbon::setTestNow(Carbon::parse('2026-09-09 15:00:00', 'Asia/Manila'));
        $this->artisan('attendance:mark-absent')->assertSuccessful();
        $this->assertSame(3, Attendance::count());
    }

    public function test_a_plan_that_changed_since_the_review_is_not_applied(): void
    {
        $batch = $this->import();
        $this->linkTeacher($batch);
        $hash = $this->plan($batch)['hash'];
        $this->carla->forceFill(['is_active' => false])->save();

        $this->apply($batch, $hash)->assertSessionHas('error');
        $this->assertSame(0, Subject::count());
        $this->assertSame(MisImportStatus::NeedsReview, $batch->fresh()->status);
    }

    public function test_applying_twice_changes_nothing_and_a_failure_leaves_nothing_behind(): void
    {
        $batch = $this->import();
        $this->linkTeacher($batch);
        $before = $this->liveTables();
        $hash = $this->plan($batch)['hash'];
        Subject::created(static function (): void {
            throw new \RuntimeException('Stop halfway');
        });
        $this->apply($batch, $hash)->assertServerError();
        Subject::flushEventListeners();
        $this->assertSame($before, $this->liveTables());
        $this->assertSame(MisImportStatus::NeedsReview, $batch->fresh()->status);

        $this->apply($batch, $hash)->assertSessionHas('success');
        $after = $this->liveTables();
        $this->apply($batch, $hash)->assertSessionHas('error');
        $this->assertSame($after, $this->liveTables());
    }

    public function test_the_same_class_from_a_newer_file_is_updated_and_other_classes_stay_the_same(): void
    {
        $other = $this->makeMisClass('1500', $this->term);
        $other->schedules()->update(['day' => 'Tuesday']);
        $this->enroll($this->carla, $other);
        $this->applied();
        $subject = Subject::where('mis_section_no', '1404')->sole();
        $untouched = [$other->fresh()->toJson(), $this->classList($other), $other->schedules()->get()->toJson()];
        $lea = $this->makeUser('student', ['student_number' => '2411004', 'name' => 'Lea Tan']);

        $batch = $this->import(['H15' => '01:00 - 02:00 pm'], [$this->misStudents()[0], $this->misStudents()[1], ['2411004', 'Tan, Lea', '3', '3', 'BS Com Sci']]);
        $class = $this->classPlan($batch);
        $this->assertSame([$lea->id], $class['enroll']);
        // Carla is not in the newer file. She stays unless the admin says so.
        $this->assertSame([$this->carla->id], array_map(fn (User $user) => $user->id, $class['missing']));
        $this->apply($batch)->assertSessionHas('success');

        $this->assertSame(2, Subject::count());
        $this->assertSame([$this->ana->id, $this->jose->id, $this->carla->id, $lea->id], $this->classList($subject));
        $this->assertStringStartsWith('13:00', (string) $subject->schedules()->first()->start_time);
        $this->assertSame($untouched, [$other->fresh()->toJson(), $this->classList($other), $other->schedules()->get()->toJson()]);
    }

    public function test_a_student_is_removed_only_when_the_admin_ticks_it_and_undo_brings_back_the_original_date(): void
    {
        $this->applied();
        $subject = Subject::sole();
        $original = DB::table('enrollments')->where('user_id', $this->carla->id)->first();
        $assistant = ClassStudentAssistant::forceCreate(['subject_id' => $subject->id, 'student_id' => $this->carla->id, 'assigned_by_teacher_id' => $this->teacher->id, 'active_slot' => 1, 'starts_at' => now()->subMinute(), 'expires_at' => now()->addDays(7), 'can_submit_attendance' => true]);

        $batch = $this->import([], array_slice($this->misStudents(), 0, 2));
        $this->choose($batch, ['remove' => [(string) $this->carla->id]])->assertSessionHas('success');
        $this->apply($batch)->assertSessionHas('success');
        $this->assertSame([$this->ana->id, $this->jose->id], $this->classList($subject));
        $this->assertNotNull($assistant->fresh()->revoked_at);

        $this->signIn()->post(route('admin.mis-imports.undo', $batch))->assertSessionHas('success');
        $this->assertSame($original->created_at, DB::table('enrollments')->where('user_id', $this->carla->id)->value('created_at'));
    }

    public function test_the_same_section_number_with_another_subject_is_a_conflict(): void
    {
        $this->applied();

        $this->assertStringContainsString('WPD', implode(' ', $this->classPlan($this->import(['Q18' => 'THS 103']))['blocks']));
    }

    public function test_the_same_subject_in_two_sections_makes_two_classes_and_terms_stay_apart(): void
    {
        $this->applied();
        $this->makeTerm(2, false, '2027-01-04', '2027-05-28');
        $this->applied(['H18' => '1405', 'H15' => '01:00 - 02:00 pm']);
        $this->applied(['A10' => 'Second Semester 2026 - 2027']);

        $this->assertSame(['WPD-1404', 'WPD-1405', 'WPD-1404-2627-2'], Subject::orderBy('id')->pluck('code')->all());
    }

    public function test_a_double_booked_teacher_or_room_needs_a_decision(): void
    {
        $this->applied();
        $batch = $this->import(['H18' => '1405']);
        $blocks = implode(' ', $this->classPlan($batch)['blocks']);
        $this->assertStringContainsString('WPD-1404', $blocks);
        $this->apply($batch)->assertSessionHas('error');

        $this->choose($batch, ['allow_overlap' => '1']);
        $this->apply($batch)->assertSessionHas('success');
        $this->assertSame(2, Subject::count());
    }

    public function test_a_class_entered_by_hand_is_never_replaced_but_can_be_linked(): void
    {
        $manual = $this->makeClass('WPD', ['instructor_id' => $this->teacher->id]);
        $batch = $this->import();
        $this->linkTeacher($batch);
        $this->assertSame([$manual->id], array_map(fn (Subject $s) => $s->id, $this->classPlan($batch)['duplicates']));
        $this->apply($batch)->assertSessionHas('error');

        $this->choose($batch, ['link' => (string) $manual->id])->assertSessionHas('success');
        $this->apply($batch)->assertSessionHas('success');
        $linked = Subject::sole();
        $this->assertSame([$manual->id, 'WPD', '1404', $this->term->id], [$linked->id, $linked->code, $linked->mis_section_no, (int) $linked->academic_year_id]);

        $this->signIn()->post(route('admin.mis-imports.undo', $batch))->assertSessionHas('success');
        $this->assertSame([null, null, null], array_values($manual->fresh()->only('mis_section_no', 'section', 'academic_year_id')));
        $this->assertSame(['Monday'], $manual->schedules()->pluck('day')->all());
    }

    public function test_a_class_with_a_block_schedule_cannot_be_linked(): void
    {
        $manual = $this->makeClass('WPD', ['instructor_id' => $this->teacher->id]);
        $department = Department::create(['code' => 'CS', 'name' => 'Computing']);
        $course = Course::create(['department_id' => $department->id, 'code' => 'BSCS', 'name' => 'Computer Science']);
        $block = Section::create(['course_id' => $course->id, 'name' => 'A', 'year_level' => 3]);
        ClassSchedule::create(['subject_id' => $manual->id, 'teacher_id' => $this->teacher->id, 'section_id' => $block->id, 'day_of_week' => 'Monday', 'start_time' => '10:00', 'end_time' => '11:00', 'room' => '511']);
        $batch = $this->import();

        $this->choose($batch, ['link' => (string) $manual->id])->assertSessionHasErrors();
        $this->choose($batch, ['link' => 'new', 'teacher' => (string) $this->teacher->id, 'allow_overlap' => '1'])->assertSessionHas('success');
        $this->apply($batch)->assertSessionHas('success');
        $this->assertSame(2, Subject::count());
    }

    // ---------------------------------------------------------------- undo

    public function test_undo_restores_everything_and_keeps_attendance(): void
    {
        $before = $this->liveTables();
        $batch = $this->applied();
        $subject = Subject::sole();
        Attendance::forceCreate(['user_id' => $this->ana->id, 'subject_id' => $subject->id, 'subject_code' => $subject->code, 'subject_name' => $subject->name, 'date' => '2026-09-07', 'status' => 'Present', 'time_in' => '10:00:00']);
        $attendance = DB::table('attendances')->get()->toJson();

        $this->signIn()->get(route('admin.mis-imports.show', $batch))->assertSee('1 attendance record');
        $this->signIn()->post(route('admin.mis-imports.undo', $batch))->assertSessionHas('success');

        $this->assertSame(MisImportStatus::RolledBack, $batch->fresh()->status);
        $this->assertSame(0, Subject::count());
        $this->assertSame($before['enrollments'], $this->liveTables()['enrollments']);
        $this->assertSame($attendance, DB::table('attendances')->get()->toJson());
        $this->signIn()->post(route('admin.mis-imports.undo', $batch))->assertSessionHas('error');
    }

    public function test_undo_does_not_overwrite_later_changes_and_lists_them(): void
    {
        $batch = $this->applied();
        $subject = Subject::sole();
        $subject->update(['name' => 'Renamed by an admin']);
        $extra = $this->makeUser('student', ['student_number' => '2411777']);
        $this->enroll($extra, $subject);

        $this->signIn()->post(route('admin.mis-imports.undo', $batch))->assertSessionHas('success');

        $this->assertSame('Renamed by an admin', Subject::sole()->name);
        $this->assertSame([$extra->id], $this->classList($subject));
        $this->signIn()->get(route('admin.mis-imports.show', $batch))->assertSee('changed after the import');
    }

    public function test_undo_waits_for_newer_imports_and_open_attendance(): void
    {
        $first = $this->applied();
        $second = $this->import(['H15' => '01:00 - 02:00 pm']);
        $this->apply($second)->assertSessionHas('success');
        $this->signIn()->post(route('admin.mis-imports.undo', $first))
            ->assertSessionHas('error', fn (string $message) => str_contains($message, "#{$second->id}"));

        AttendanceSession::create(['subject_code' => 'WPD-1404', 'created_by' => $this->teacher->id, 'token' => 'x', 'expires_at' => now()->addHour(), 'session_ends_at' => now()->addHour(), 'active' => true]);
        $this->signIn()->post(route('admin.mis-imports.undo', $second))->assertSessionHas('error');
        AttendanceSession::query()->update(['active' => false]);
        $this->signIn()->post(route('admin.mis-imports.undo', $second))->assertSessionHas('success');
        $this->assertStringStartsWith('10:00', (string) Subject::sole()->schedules()->first()->start_time);
        $this->signIn()->post(route('admin.mis-imports.undo', $first))->assertSessionHas('success');
    }

    public function test_an_undone_class_comes_back_when_it_is_imported_again(): void
    {
        $batch = $this->applied();
        $id = Subject::sole()->id;
        $this->signIn()->post(route('admin.mis-imports.undo', $batch));

        $this->signIn()->post(route('admin.mis-imports.again', $batch))->assertSessionHas('success');
        $again = MisImportBatch::latest('id')->first();
        $this->assertSame([$batch->document_id, MisImportStatus::NeedsReview], [$again->document_id, $again->status]);
        $this->apply($again)->assertSessionHas('success');

        $this->assertSame($id, Subject::sole()->id);
        $this->assertCount(3, $this->classList(Subject::sole()));
        $this->assertSame(3, Subject::sole()->schedules()->count());
    }

    public function test_a_class_deleted_by_hand_goes_back_to_deleted_after_undo(): void
    {
        $this->applied();
        $subject = Subject::sole();
        $subject->delete();
        $deletedAt = DB::table('subjects')->value('deleted_at');

        $batch = $this->import(['K13' => 'Web Design']);
        $this->assertStringContainsString('brings it back', implode(' ', $this->classPlan($batch)['warnings']));
        $this->apply($batch)->assertSessionHas('success');
        $this->assertSame('Web Design', Subject::sole()->name);

        $this->signIn()->post(route('admin.mis-imports.undo', $batch))->assertSessionHas('success');
        $this->assertSame([$deletedAt, 'Web Programming and Design'], array_values((array) DB::table('subjects')->first(['deleted_at', 'name'])));
        $this->assertCount(3, $this->classList($subject));
    }

    public function test_two_sheets_of_one_file_cannot_change_the_same_class_or_share_a_room(): void
    {
        $book = new Spreadsheet();
        $this->fillMasterList($book->getActiveSheet()->setTitle('One'));
        $this->fillMasterList($book->createSheet()->setTitle('Two'));
        $this->fillMasterList($book->createSheet()->setTitle('Three'), ['H18' => '1405']);
        $this->signIn()->post(route('admin.mis-imports.store'), ['documents' => [$this->misUpload($this->saveMisBook($book))]]);
        $classes = $this->plan(MisImportBatch::sole())['classes'];

        $this->assertStringContainsString('also in the sheet', implode(' ', $classes[2]['blocks']));
        $this->assertStringContainsString('Room 511', implode(' ', $classes[3]['blocks']));
    }

    public function test_a_wrong_section_number_can_be_corrected(): void
    {
        $batch = $this->import();
        $this->choose($batch, ['teacher' => (string) $this->teacher->id, 'fields' => ['section' => '1409']])->assertSessionHas('success');
        $this->apply($batch)->assertSessionHas('success');

        $this->assertSame('WPD-1409', Subject::sole()->code);
        $this->assertSame('1404', $this->classRow($batch)->fields['section']['value']);
    }

    // ---------------------------------------------------------------- access

    public function test_auditors_see_the_plan_but_cannot_choose_apply_or_undo(): void
    {
        $auditor = $this->makeUser('admin', ['admin_sub_role' => 'auditor', 'section' => null]);
        $batch = $this->import();
        $this->linkTeacher($batch);
        $hash = $this->plan($batch)['hash'];
        $this->signIn($auditor)->get(route('admin.mis-imports.show', $batch))->assertOk()->assertSee('Matched')->assertDontSee('Approve and apply');
        $this->signIn($auditor)->post(route('admin.mis-imports.apply', $batch), ['plan' => $hash]);
        $this->assertSame(0, Subject::count());

        $this->apply($batch, $hash);
        $this->signIn($auditor)->post(route('admin.mis-imports.undo', $batch));
        $this->assertSame(1, Subject::count());
    }

    public function test_page_scripts_are_allowed_by_the_security_policy(): void
    {
        $batch = $this->import();
        $this->linkTeacher($batch);
        $review = $this->signIn()->get(route('admin.mis-imports.show', $batch))->getContent();
        $batch->update(['status' => MisImportStatus::Processing]);
        $waiting = $this->signIn()->get(route('admin.mis-imports.show', $batch))->getContent();
        $list = $this->signIn()->get(route('admin.mis-imports.index'))->getContent();

        $this->assertMatchesRegularExpression('/<script nonce="[^"]+">[^<]*document\.getElementById\(\'misChoices\'\)/', $review);
        $this->assertMatchesRegularExpression('/<script nonce="[^"]+">[^<]*location\.reload\(\)/', $waiting);
        $this->assertMatchesRegularExpression('/<script nonce="[^"]+">setInterval\(\(\) => \{ if/', $list);
    }

    public function test_the_review_page_explains_the_plan(): void
    {
        $batch = $this->import();
        $this->signIn()->get(route('admin.mis-imports.show', $batch))->assertOk()
            ->assertSee('New class')->assertSee('WPD-1404')->assertSee('Matched by last 3 digits + name')
            ->assertSee('2421002')->assertSee('Mr. Pedro S. Cruz')->assertDontSee('Approve and apply');
        $this->linkTeacher($batch);
        $this->signIn()->get(route('admin.mis-imports.show', $batch))->assertSee('Approve and apply')->assertSee('meets today');
    }

    public function test_the_same_number_with_a_name_written_a_little_differently_is_matched_and_shown(): void
    {
        $this->ana->update(['name' => 'Ana C. Santos']);
        $batch = $this->import();
        $this->linkTeacher($batch);
        $student = array_values($this->classPlan($batch)['students'])[0];

        $this->assertSame('similar', $student['state']);
        $this->assertSame($this->ana->id, $student['user']->id);
        $this->signIn()->get(route('admin.mis-imports.show', $batch))->assertSee('Same number, name differs a little');

        $this->choose($batch, [], [$this->studentRow($batch, 0)->id => ['pick' => 'skip']]);
        $this->assertSame('skipped', array_values($this->classPlan($batch)['students'])[0]['state']);
    }

    public function test_a_teacher_marked_tba_is_never_linked_to_an_account(): void
    {
        $batch = $this->import(['L19' => 'T.B.A.']);
        $this->assertStringContainsString('names no teacher', implode(' ', $this->classPlan($batch)['blocks']));

        $this->linkTeacher($batch);
        $this->assertSame($this->teacher->id, $this->classPlan($batch)['teacher']->id);
        $this->assertSame(0, MisAlias::where('type', 'teacher')->count());
        $this->assertNull($this->classPlan($this->import(['H18' => '1405', 'L19' => 'TBA']))['teacher']);
    }

    public function test_a_subject_code_with_a_slash_makes_a_class_that_opens(): void
    {
        $this->applied(['Q18' => 'NSTP/CWTS 1']);
        $subject = Subject::sole();
        $this->assertSame('NSTP/CWTS 1', $subject->mis_subject_code);

        $this->flushSession();
        $this->actingAs($this->teacher)->get(route('teacher.classroom.show', $subject->code))->assertOk();
        $this->actingAs($this->teacher)->get(route('teacher.qr', $subject->code))->assertOk();
    }

    public function test_an_accepted_double_booking_does_not_cover_a_later_one(): void
    {
        $first = $this->makeClass('BUSY-1', ['instructor_id' => $this->teacher->id, 'instructor' => $this->teacher->name]);
        $first->schedules()->delete();
        $first->schedules()->create(['day' => 'Monday', 'start_time' => '10:00', 'end_time' => '11:00']);
        $batch = $this->import();
        $this->choose($batch, ['teacher' => (string) $this->teacher->id, 'allow_overlap' => '1'])->assertSessionHas('success');
        $plan = $this->plan($batch);
        $this->assertFalse($plan['blocked']);

        $second = $this->makeClass('BUSY-2', ['instructor_id' => $this->teacher->id, 'instructor' => $this->teacher->name]);
        $second->schedules()->delete();
        $second->schedules()->create(['day' => 'Friday', 'start_time' => '10:30', 'end_time' => '11:30']);
        $this->apply($batch, $plan['hash'])->assertSessionHas('error');
        $this->assertSame(0, Subject::whereNotNull('mis_section_no')->count());
    }

    public function test_a_refused_save_keeps_what_was_chosen(): void
    {
        $batch = $this->import();
        $class = $this->classRow($batch)->id;
        $row = $this->studentRow($batch, 1)->id;
        $page = route('admin.mis-imports.show', $batch);
        $html = (string) $this->signIn()->followingRedirects()->from($page)->post(route('admin.mis-imports.choices', $batch), [
            'classes' => [$class => ['teacher' => (string) $this->teacher->id, 'year_level' => '4', 'fields' => ['time1' => 'later']]],
            'students' => [$row => ['pick' => 'skip']],
        ])->assertOk()->assertSee('Nothing was saved')->getContent();

        $this->assertMatchesRegularExpression('#<option value="' . $this->teacher->id . '"\s+selected#', $html);
        $this->assertMatchesRegularExpression('#<option value="4"\s+selected#', $html);
        $this->assertMatchesRegularExpression('#<option value="skip"\s+selected#', $html);
        $this->assertStringContainsString('value="later"', $html);
    }

    public function test_a_class_that_cannot_be_linked_is_not_offered(): void
    {
        $class = $this->makeClass('WPD');
        $class->update(['semester' => 1]);
        $department = Department::firstOrCreate(['code' => 'CCS'], ['name' => 'Computing']);
        $course = Course::firstOrCreate(['code' => 'BSCS'], ['name' => 'Computer Science', 'department_id' => $department->id]);
        $section = Section::create(['name' => 'A', 'course_id' => $course->id, 'year_level' => 3, 'academic_year_id' => $this->term->id]);
        ClassSchedule::create(['section_id' => $section->id, 'subject_id' => $class->id, 'teacher_id' => $this->teacher->id,
            'day_of_week' => 'Tuesday', 'start_time' => '08:00', 'end_time' => '09:00']);
        $batch = $this->import();

        $html = (string) $this->signIn()->get(route('admin.mis-imports.show', $batch))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('#<option value="' . $class->id . '"\s+disabled#', $html);
        $this->assertStringContainsString('has a block schedule', $html);
    }

    public function test_after_applying_the_page_names_students_who_are_not_in_the_class_yet(): void
    {
        $this->carla->delete();
        $batch = $this->applied();

        $this->signIn()->get(route('admin.mis-imports.show', $batch))->assertOk()
            ->assertSee('Not in the class yet')->assertSee('Reyes, Carla')
            ->assertSee(route('admin.enrollments.index', Subject::sole()));
    }

    public function test_the_page_counts_what_still_needs_a_decision_and_keeps_the_filter(): void
    {
        $this->carla->update(['name' => 'Someone Else']);
        $batch = $this->import();

        $page = route('admin.mis-imports.show', [$batch, 'show' => 'issues']);
        $this->signIn()->get($page)->assertOk()->assertSee('data-count-ready="2"', false)->assertSee('data-count-open="1"', false);
        $this->signIn()->from($page)->post(route('admin.mis-imports.choices', [$batch, 'show' => 'issues']), ['students' => []])->assertRedirect($page);
    }

    public function test_a_number_that_is_not_seven_digits_is_explained(): void
    {
        $students = $this->misStudents();
        $students[0][0] = '24110';
        $student = array_values($this->classPlan($this->import([], $students))['students'])[0];

        $this->assertStringContainsString('not a 7-digit number', $student['message']);
        $this->assertSame([$this->ana->id], array_map(fn (User $user) => $user->id, $student['candidates']));
    }

    public function test_a_file_that_matches_the_class_says_that_nothing_would_change(): void
    {
        $first = $this->applied();
        $this->signIn()->post(route('admin.mis-imports.again', $first))->assertSessionHasNoErrors();
        $again = MisImportBatch::latest('id')->firstOrFail();

        $this->signIn()->get(route('admin.mis-imports.show', $again))->assertOk()->assertSee('There is nothing to apply');
        $this->signIn()->get(route('admin.enrollments.index', Subject::sole()))->assertOk()->assertSee('Class list: WPD-1404')->assertSee('Ana B. Santos');
    }

    public function test_the_list_says_which_class_each_file_is_and_can_be_searched(): void
    {
        $this->import();
        $second = $this->import(['H18' => '1405', 'Q18' => 'NET']);
        $second->update(['status' => MisImportStatus::Rejected]);

        $this->signIn()->get(route('admin.mis-imports.index'))->assertOk()->assertSee('WPD 1404')->assertSee('NET 1405')->assertSee('Mr. Pedro S. Cruz');
        $this->signIn()->get(route('admin.mis-imports.index', ['show' => 'review']))->assertSee('WPD 1404')->assertDontSee('NET 1405');
        $this->signIn()->get(route('admin.mis-imports.index', ['q' => '1405']))->assertSee('NET 1405')->assertDontSee('WPD 1404');
        $this->signIn()->get(route('admin.mis-imports.index', ['q' => '100%']))->assertSee('No files found');
        $this->signIn()->get(route('admin.mis-imports.index', ['q' => ['x'], 'show' => ['y']]))->assertOk();
    }

    public function test_the_next_file_to_review_is_one_step_away(): void
    {
        $first = $this->import();
        $second = $this->import(['H18' => '1405']);
        $this->linkTeacher($first);
        $this->signIn()->get(route('admin.mis-imports.show', $second))->assertSee('Next file')->assertSee(route('admin.mis-imports.show', $first));

        $second->update(['status' => MisImportStatus::Rejected]);
        $this->signIn()->get(route('admin.mis-imports.show', $first))->assertDontSee('Next file');
    }

    public function test_the_page_helps_to_settle_the_teacher_the_term_and_the_year(): void
    {
        $page = fn (MisImportBatch $batch) => $this->signIn()->get(route('admin.mis-imports.show', $batch))->assertOk();
        $page($this->import())->assertSee('Similar name found: Pedro Cruz');
        $page($this->import(['H18' => '1405', 'L19' => 'Ms. Nobody Known']))->assertSee('No teacher account has a similar name')
            ->assertSee(route('admin.teachers'));
        $page($this->import(['H18' => '1406', 'A10' => 'Second Semester 2026 - 2027']))->assertSee('Open Academic terms');

        $students = $this->misStudents();
        $students[2][2] = '4';
        $blocks = $this->classPlan($this->import(['H18' => '1407'], $students))['blocks'];
        $this->assertStringContainsString('2 in year 3, 1 in year 4', implode(' ', $blocks));
    }

    public function test_a_student_without_any_possible_account_only_asks_for_the_number(): void
    {
        $this->carla->update(['name' => 'Somebody Else', 'student_number' => '2499999']);
        $this->ana->update(['student_number' => '2488888']);
        $batch = $this->import();
        $carla = $this->studentRow($batch, 2)->id;
        $ana = $this->studentRow($batch, 0)->id;

        $this->signIn()->get(route('admin.mis-imports.show', $batch))
            ->assertDontSee("name=\"students[{$carla}][pick]\"", false)->assertSee("name=\"students[{$carla}][number]\"", false)
            ->assertSee("name=\"students[{$ana}][pick]\"", false)->assertSee('Maybe Ana B. Santos (2488888)');
    }

    public function test_the_last_question_says_what_will_happen(): void
    {
        $batch = $this->import();
        $this->linkTeacher($batch);

        $this->signIn()->get(route('admin.mis-imports.show', $batch))->assertSee('WPD-1404: new class, 3 students added.');
    }
}
