<?php

namespace Tests\Feature;

use App\Enums\MisImportStatus;
use App\Models\AcademicYear;
use App\Models\MisImportBatch;
use App\Models\MisImportChange;
use App\Models\Notification;
use App\Models\Subject;
use App\Models\User;
use App\Services\FeatureFlagService;
use App\Services\MisImport\ImportApplier;
use App\Services\MisImport\ImportPlanner;
use App\Services\MisImport\MisClassLists;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\BuildsClasses;
use Tests\Concerns\BuildsMisFiles;
use Tests\TestCase;

/** Students on an applied MIS list join their class when their account is ready. */
class MisClassListsTest extends TestCase
{
    use BuildsClasses;
    use BuildsMisFiles;
    use RefreshDatabase;

    private User $admin;
    private User $teacher;
    private AcademicYear $term;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Carbon::setTestNow(Carbon::parse('2026-09-07 08:00:00', 'Asia/Manila'));
        $this->admin = $this->makeUser('admin', ['admin_sub_role' => 'admin', 'section' => null]);
        app(FeatureFlagService::class)->set('feature.mis_import', true, $this->admin);
        $this->term = $this->makeTerm(1, true, '2026-08-01', '2026-12-20');
        $this->teacher = $this->makeUser('teacher', ['name' => 'Pedro Cruz']);
        // The file prints 2411001, 24J1002 (an MIS error) and 2411003.
        $this->makeUser('student', ['student_number' => '2411001', 'name' => 'Ana B. Santos']);
    }

    private function signIn(): static
    {
        $this->flushSession();

        return $this->actingAs($this->admin)->withSession([
            'admin_2fa_verified' => true, 'admin_2fa_user_id' => $this->admin->id, 'admin_2fa_verified_at' => now()->timestamp,
        ]);
    }

    /** @param array<string, string|null> $cells */
    private function applied(array $cells = [], ?array $students = null): MisImportBatch
    {
        $this->travel(1)->minutes();
        $path = $this->masterListPath($cells + ['A1' => 'Copy ' . (MisImportBatch::count() + 1)], $students);
        $this->signIn()->post(route('admin.mis-imports.store'), ['documents' => [$this->misUpload($path)]])->assertSessionHas('success');
        $batch = MisImportBatch::latest('id')->firstOrFail();
        $class = $batch->rows()->where('kind', 'class')->sole();
        $this->signIn()->post(route('admin.mis-imports.choices', $batch), ['classes' => [$class->id => ['teacher' => (string) $this->teacher->id]]])
            ->assertSessionHas('success');
        $this->signIn()->post(route('admin.mis-imports.apply', $batch), ['plan' => app(ImportPlanner::class)->plan($batch->fresh())['hash']])
            ->assertSessionHas('success');

        return $batch->fresh();
    }

    /** @return list<string> */
    private function classList(?Subject $subject = null): array
    {
        return ($subject ?? Subject::sole())->enrolledStudents()->orderBy('student_number')->pluck('student_number')->all();
    }

    private function sync(): int
    {
        return app(MisClassLists::class)->addRegistered();
    }

    private function remove(User $student): TestResponse
    {
        return $this->signIn()->delete(route('admin.enrollments.destroy', [Subject::sole(), $student]))->assertSessionHas('success');
    }

    public function test_a_student_joins_the_class_right_after_an_admin_approves_the_account(): void
    {
        $batch = $this->applied();
        $this->assertSame(['2411001'], $this->classList());

        $carla = $this->makeUser('student', ['student_number' => '2411003', 'name' => 'Carla Reyes', 'student_registration_pending' => true]);
        $this->assertSame(0, $this->sync(), 'An account that waits for approval never joins.');

        $this->signIn()->patch(route('admin.student.approve-registration', $carla))->assertSessionHas('success');

        $this->assertSame(['2411001', '2411003'], $this->classList());
        $change = MisImportChange::where('user_id', $carla->id)->sole();
        $this->assertSame([$batch->id, 'added'], [$change->batch_id, $change->action]);
        $this->assertDatabaseHas('activity_log', ['description' => 'Added student Carla Reyes to WPD-1404 from its MIS class list', 'causer_id' => null]);
        $this->assertSame(0, $this->sync());
    }

    public function test_the_same_matching_rules_apply_as_in_an_import(): void
    {
        $this->applied();
        $this->makeUser('student', ['student_number' => '2411003', 'name' => 'Ramon Torres']);
        $wrong = $this->makeUser('student', ['student_number' => '2421009', 'name' => 'Jose C. Penaflor Jr.']);
        $this->assertSame(0, $this->sync(), 'Another name, or other last digits, never match.');

        // The letter in 24J1002 is an MIS error: the last 3 digits and the name decide.
        $wrong->update(['student_number' => '2421002']);
        $this->assertSame(1, $this->sync());
        $this->assertSame(['2411001', '2421002'], $this->classList());
    }

    public function test_a_student_that_an_admin_takes_out_stays_out_until_added_by_hand(): void
    {
        $this->applied();
        $ana = User::where('student_number', '2411001')->sole();
        $carla = $this->makeUser('student', ['student_number' => '2411003', 'name' => 'Carla Reyes']);
        $this->sync();

        $this->remove($ana);
        $this->remove($carla);
        $carla->update(['name' => 'Carla M. Reyes']);
        $this->assertSame(0, $this->sync());
        $this->assertSame([], $this->classList());
        $this->signIn()->get(route('admin.enrollments.index', Subject::sole()))->assertOk()->assertSee('Left out by an admin.');

        $this->signIn()->post(route('admin.enrollments.store', Subject::sole()), ['student_id' => $carla->id])->assertSessionHas('success');
        $this->assertSame(['2411003'], $this->classList());
        $rows = MisImportBatch::sole()->rows()->where('kind', 'student')->orderBy('row_no')->get();
        $this->assertSame([['skip' => true], null, null], $rows->pluck('choice')->all(), 'Only the student who is still out stays marked.');
    }

    public function test_a_student_taken_out_before_this_feature_is_not_added_again(): void
    {
        $this->applied();
        DB::table('enrollments')->delete();

        $this->assertSame(0, $this->sync());
        $this->signIn()->get(route('admin.enrollments.index', Subject::sole()))->assertSee('Taken out of the class by an admin.');
    }

    public function test_undo_also_takes_out_students_who_joined_later_and_nothing_joins_after_it(): void
    {
        $batch = $this->applied();
        $this->makeUser('student', ['student_number' => '2411003', 'name' => 'Carla Reyes']);
        $this->travel(5)->minutes();
        $this->assertSame(1, $this->sync());

        $this->signIn()->post(route('admin.mis-imports.undo', $batch))->assertSessionHas('success');

        $this->assertSame(MisImportStatus::RolledBack, $batch->fresh()->status);
        $this->assertSame([], $batch->fresh()->undo_notes);
        $this->assertSoftDeleted(Subject::withTrashed()->sole());
        $this->assertDatabaseCount('enrollments', 0);
        $this->assertSame(0, $this->sync());
    }

    public function test_the_newest_applied_list_decides_and_an_older_import_still_waits_for_it(): void
    {
        $old = $this->applied();
        $this->applied(['K13' => 'Web Design'], [['2411001', 'Santos, Ana B.', '3', '1', 'BS Com Sci']]);
        $this->makeUser('student', ['student_number' => '2411003', 'name' => 'Carla Reyes']);
        $this->assertSame(0, $this->sync(), 'Only the older list names this student.');

        $this->signIn()->post(route('admin.mis-imports.undo', $old))->assertSessionHas('error');
        $this->assertSame(MisImportStatus::Applied, $old->fresh()->status);
    }

    public function test_nothing_joins_when_the_term_is_over_or_the_import_is_switched_off(): void
    {
        $this->applied();
        $this->makeUser('student', ['student_number' => '2411003', 'name' => 'Carla Reyes']);

        app(FeatureFlagService::class)->set('feature.mis_import', false, $this->admin);
        $this->assertSame(0, $this->sync());
        app(FeatureFlagService::class)->set('feature.mis_import', true, $this->admin);
        $this->term->update(['end_date' => '2026-09-01']);
        $this->assertSame(0, $this->sync());
        $this->term->update(['end_date' => '2026-12-20']);
        $this->assertSame(1, $this->sync());
    }

    public function test_the_class_list_says_who_is_still_waiting_and_why(): void
    {
        $this->applied();
        $this->makeUser('student', ['student_number' => '2411003', 'name' => 'Carla Reyes', 'student_registration_pending' => true]);

        $this->signIn()->get(route('admin.enrollments.index', Subject::sole()))->assertOk()
            ->assertSee('Students join by themselves')->assertSee('On the MIS list, not in the class yet')
            ->assertSee('Reyes, Carla')->assertSee('waiting for approval')->assertDontSee('Santos, Ana B.');
    }

    public function test_students_are_told_once_when_they_join_and_can_open_the_schedule(): void
    {
        $batch = $this->applied();
        $ana = User::where('student_number', '2411001')->sole();
        $carla = $this->makeUser('student', ['student_number' => '2411003', 'name' => 'Carla Reyes']);
        $quiet = $this->makeUser('student', ['student_number' => '2421002', 'name' => 'Jose C. Penaflor Jr.', 'notification_preferences' => ['push_notifications' => false]]);
        $this->assertSame(2, $this->sync());
        $this->sync();

        $notices = Notification::where('type', ImportApplier::NOTICE)->orderBy('id')->get();
        $this->assertSame([$ana->id, $carla->id], $notices->pluck('user_id')->all());
        $this->assertSame('You were added to WPD-1404, Web Programming and Design. See the day, time, room and teacher under Classes & Schedule.', $notices[1]->message);
        $this->assertContains('2421002', $this->classList());

        $this->flushSession();
        $this->actingAs($carla)->get(route('notifications'))->assertOk()->assertSee('You were added to WPD-1404')->assertSee('New class')->assertSee('See schedule');
        $this->flushSession();
        $this->actingAs($this->teacher)->get(route('teacher.notifications'))->assertOk()->assertDontSee('You were added to WPD-1404');

        $notices[0]->update(['is_read' => true]);
        $this->signIn()->post(route('admin.mis-imports.undo', $batch))->assertSessionHas('success');
        $this->assertSame([$ana->id], Notification::where('type', ImportApplier::NOTICE)->pluck('user_id')->all(), 'An unread message about a class that is gone goes too.');
    }

    public function test_the_message_does_not_promise_a_schedule_that_is_not_there(): void
    {
        $this->applied(['H15' => 'TBA', 'S15' => 'TBA']);
        $this->assertStringEndsWith('The day and time are not set yet.', Notification::where('type', ImportApplier::NOTICE)->sole()->message);

        $this->makeTerm(2, false, '2027-01-05', '2027-05-20');
        $this->applied(['A10' => 'Second Semester 2026 - 2027']);
        $this->assertStringContainsString('You will see it under Classes & Schedule when 2nd Semester', Notification::where('type', ImportApplier::NOTICE)->latest('id')->first()->message);
    }

    public function test_a_student_without_a_section_is_asked_for_one_only_when_a_class_needs_it(): void
    {
        $carla = $this->makeUser('student', ['student_number' => '2411003', 'name' => 'Carla Reyes', 'section' => null, 'year_level' => '3', 'semester' => '1', 'course' => 'BSCS']);
        $pages = function (bool $asked) use ($carla): void {
            foreach (['home', 'student.classes'] as $page) {
                $this->flushSession();
                $response = $this->actingAs($carla->fresh())->get(route($page))->assertOk();
                $asked ? $response->assertSee('Class section not assigned') : $response->assertDontSee('Class section not assigned');
            }
        };
        $pages(true);

        $this->applied();
        $this->assertContains('2411003', $this->classList());
        $pages(false);

        // This class keeps its timetable hidden until the student has its section.
        $subject = Subject::create(['code' => 'CC301', 'name' => 'Algorithms', 'year_level' => 3, 'semester' => 1, 'course' => 'BSCS']);
        $section = \App\Models\Section::create(['course_id' => \App\Models\Course::firstOrCreate(['code' => 'BSCS'], ['name' => 'Computer Science',
            'department_id' => \App\Models\Department::create(['code' => 'CS', 'name' => 'Computing'])->id])->id, 'name' => 'A', 'year_level' => 3]);
        \App\Models\ClassSchedule::create(['subject_id' => $subject->id, 'section_id' => $section->id, 'teacher_id' => $this->teacher->id,
            'academic_year_id' => $this->term->id, 'day_of_week' => 'Tuesday', 'start_time' => '08:00', 'end_time' => '09:00', 'room' => '101']);
        $pages(true);
    }

    public function test_a_new_class_is_not_hidden_by_the_remembered_schedule(): void
    {
        $this->applied();
        $carla = $this->makeUser('student', ['student_number' => '2411003', 'name' => 'Carla Reyes', 'year_level' => '3', 'semester' => '1', 'course' => 'BSCS']);
        // Tests skip this cache when they read, so the saved entry itself is checked.
        $key = 'student_schedule:subjects:' . md5("{$carla->id}:3:1:BSCS:" . mb_strtolower(trim((string) $carla->section)));
        Cache::put($key, 'old', 90);
        $this->assertSame(1, $this->sync());
        $this->assertFalse(Cache::has($key));

        Cache::put($key, 'old', 90);
        $this->remove($carla);
        $this->assertFalse(Cache::has($key));
    }

    public function test_a_class_entered_by_hand_says_that_matching_profiles_belong_to_it(): void
    {
        $subject = Subject::create(['code' => 'CC101', 'name' => 'Computing', 'year_level' => 1, 'semester' => 1, 'course' => 'BSCS']);
        $this->makeUser('student', ['student_number' => '2611001', 'name' => 'Lia Cruz', 'year_level' => '1', 'semester' => '1', 'course' => 'BSCS']);

        $this->signIn()->get(route('admin.enrollments.index', $subject))->assertOk()
            ->assertSee('Students join by themselves')->assertSee('belongs to this class: 1 now')->assertDontSee('MIS list');
    }
}
