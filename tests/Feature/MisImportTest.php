<?php

namespace Tests\Feature;

use App\Enums\MisImportStatus;
use App\Jobs\ProcessMisImport;
use App\Models\MisDocument;
use App\Models\MisImportBatch;
use App\Models\MisImportRow;
use App\Models\MisMappingProfile;
use App\Models\User;
use App\Services\FeatureFlagService;
use App\Support\AdminNavigation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use Spatie\Activitylog\Models\Activity;
use Tests\Concerns\BuildsClasses;
use Tests\Concerns\BuildsMisFiles;
use Tests\TestCase;

/** Uploading and reading MIS files. Nothing here may change classes, schedules, class lists or accounts. */
class MisImportTest extends TestCase
{
    use BuildsClasses;
    use BuildsMisFiles;
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->admin = $this->makeUser('admin', ['admin_sub_role' => 'admin', 'section' => null]);
        app(FeatureFlagService::class)->set('feature.mis_import', true, $this->admin);
    }

    private function signIn(User $admin): static
    {
        $this->flushSession();

        return $this->actingAs($admin)->withSession([
            'admin_2fa_verified' => true,
            'admin_2fa_user_id' => $admin->id,
            'admin_2fa_verified_at' => now()->timestamp,
        ]);
    }

    private function upload(string $path, string $name = 'Section - 1404.xls'): TestResponse
    {
        return $this->signIn($this->admin)->from(route('admin.mis-imports.index'))
            ->post(route('admin.mis-imports.store'), ['documents' => [$this->misUpload($path, $name)]]);
    }

    private function batch(string $path): MisImportBatch
    {
        $response = $this->upload($path)->assertSessionHas('success');
        $batch = MisImportBatch::latest('id')->firstOrFail();
        $response->assertRedirect(route('admin.mis-imports.show', $batch));

        return $batch;
    }

    /** @return array<string, string> */
    private function liveTables(): array
    {
        $tables = [];
        foreach (['users', 'subjects', 'sections', 'courses', 'class_schedules', 'schedules', 'enrollments', 'academic_years', 'attendances', 'notifications'] as $table) {
            $tables[$table] = DB::table($table)->orderBy('id')->get()->toJson();
        }

        return $tables;
    }

    public function test_an_uploaded_list_is_read_and_waits_for_review_without_changing_live_data(): void
    {
        $term = $this->makeTerm(1, true, '2026-08-01', '2026-12-20');
        $this->makeMisClass('1404', $term);
        $this->makeUser('student', ['student_number' => '2411001', 'name' => 'Ana B. Santos']);
        $before = $this->liveTables();

        $batch = $this->batch($this->masterListPath());

        $this->assertSame(MisImportStatus::NeedsReview, $batch->status);
        $this->assertSame('enrollment_master_list', $batch->category);
        $this->assertSame([3, 1], [$batch->student_count, $batch->issue_count]);
        $class = $batch->rows()->where('kind', 'class')->sole();
        $this->assertSame('1404', $class->fields['section']['value']);
        $this->assertSame('Mr. Pedro S. Cruz', $class->fields['teacher']['value']);
        $this->assertSame('H18', $class->fields['section']['cell']);
        $this->assertSame(['2411001', '24J1002', '2411003'], $batch->rows()->where('kind', 'student')->orderBy('row_no')
            ->get()->map(fn (MisImportRow $row) => $row->fields['student_number']['value'])->all());
        $this->assertSame($before, $this->liveTables());
    }

    public function test_the_original_is_kept_privately_and_downloads_unchanged(): void
    {
        $path = $this->masterListPath();
        $contents = (string) file_get_contents($path);
        $batch = $this->batch($path);

        $document = $batch->document;
        $this->assertSame(hash('sha256', $contents), $document->sha256);
        $this->assertSame('local', $document->disk);
        $this->assertStringNotContainsString('1404', $document->path);
        Storage::disk('local')->assertExists($document->path);

        $response = $this->signIn($this->admin)->get(route('admin.mis-imports.original', $batch))->assertOk()
            ->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertStringContainsString('attachment', (string) $response->headers->get('Content-Disposition'));
        $this->assertSame($contents, $response->streamedContent());
        $this->assertSame(1, Activity::where('description', 'MIS file downloaded')->count());
    }

    public function test_the_same_file_is_not_read_twice_until_the_first_is_discarded(): void
    {
        $path = $this->masterListPath();
        $first = $this->batch($path);

        $this->upload($path, 'Copy.xls')->assertSessionHas('mis_upload_errors',
            fn (array $errors) => str_contains($errors[0], 'Copy.xls') && str_contains($errors[0], 'already'));
        $this->assertSame(1, MisImportBatch::count());

        $this->signIn($this->admin)->post(route('admin.mis-imports.discard', $first))->assertSessionHas('success');
        $this->assertSame(MisImportStatus::Rejected, $first->fresh()->status);
        $this->batch($path);
        $this->assertSame(2, MisImportBatch::count());
    }

    /** @return array<string, array{MisImportStatus}> */
    public static function deletable(): array
    {
        return [
            'waiting' => [MisImportStatus::Received],
            'unknown layout' => [MisImportStatus::NeedsMapping],
            'ready to review' => [MisImportStatus::NeedsReview],
            'could not be read' => [MisImportStatus::Failed],
            'discarded' => [MisImportStatus::Rejected],
        ];
    }

    #[DataProvider('deletable')]
    public function test_an_import_that_was_never_applied_can_be_deleted_with_its_file(MisImportStatus $status): void
    {
        $batch = $this->batch($this->masterListPath());
        $batch->update(['status' => $status]);
        $live = $this->liveTables();

        $this->signIn($this->admin)->get(route('admin.mis-imports.index'))->assertOk()->assertSee(route('admin.mis-imports.delete', $batch));
        $this->post(route('admin.mis-imports.delete', $batch))
            ->assertRedirect(route('admin.mis-imports.index'))->assertSessionHas('success');

        $this->assertSame([0, 0, 0], [MisImportBatch::count(), MisImportRow::count(), MisDocument::count()]);
        $this->assertSame([], Storage::disk('local')->allFiles());
        $this->assertSame($live, $this->liveTables());
        $log = Activity::where('description', 'MIS import deleted')->sole();
        $this->assertSame([$batch->id, $this->admin->id], [$log->properties['import'], (int) $log->causer_id]);

        // The reading job of a deleted import does nothing.
        ProcessMisImport::dispatchSync($batch->id);
        $this->assertSame(0, MisImportBatch::count());
    }

    /** @return array<string, array{MisImportStatus, bool}> */
    public static function notDeletable(): array
    {
        return [
            'being read' => [MisImportStatus::Processing, false],
            'applied' => [MisImportStatus::Applied, true],
            'undone' => [MisImportStatus::RolledBack, true],
        ];
    }

    #[DataProvider('notDeletable')]
    public function test_an_import_that_changed_classes_or_is_being_read_cannot_be_deleted(MisImportStatus $status, bool $applied): void
    {
        $batch = $this->batch($this->masterListPath());
        $batch->update(['status' => $status, 'applied_at' => $applied ? now() : null]);

        $this->signIn($this->admin)->get(route('admin.mis-imports.index'))->assertOk()->assertDontSee(route('admin.mis-imports.delete', $batch));
        $this->post(route('admin.mis-imports.delete', $batch))->assertRedirect(route('admin.mis-imports.show', $batch))->assertSessionHas('error');

        $this->assertModelExists($batch);
        $this->assertCount(1, Storage::disk('local')->allFiles());
    }

    public function test_deleting_keeps_a_file_that_another_import_uses(): void
    {
        $applied = $this->batch($this->masterListPath());
        $applied->update(['status' => MisImportStatus::Applied, 'applied_at' => now()]);
        $again = $applied->document->batches()->create(['status' => MisImportStatus::Rejected]);

        $this->signIn($this->admin)->post(route('admin.mis-imports.delete', $again))->assertSessionHas('success');

        $this->assertModelMissing($again);
        $this->assertModelExists($applied);
        $this->assertCount(1, Storage::disk('local')->allFiles());
    }
    public function test_a_bad_file_does_not_stop_the_others(): void
    {
        $this->signIn($this->admin)->post(route('admin.mis-imports.store'), ['documents' => [
            $this->misUpload($this->misFile("%PDF-1.7\n"), 'scan.xls'),
            $this->misUpload($this->masterListPath(), 'good.xls'),
        ]])->assertSessionHas('success')->assertSessionHas('mis_upload_errors',
            fn (array $errors) => count($errors) === 1 && str_starts_with($errors[0], 'scan.xls'));

        $this->assertSame(1, MisImportBatch::count());
        $this->assertCount(1, Storage::disk('local')->allFiles());
    }

    public function test_upload_limits(): void
    {
        $this->signIn($this->admin)->post(route('admin.mis-imports.store'), [])->assertSessionHasErrors('documents');
        $this->upload($this->misFile(str_repeat('a', 2 * 1024 * 1024 + 1024)))->assertSessionHasErrors('documents.0');
        $this->assertSame(0, MisDocument::count());
    }

    public function test_reading_happens_in_the_background_and_only_once(): void
    {
        Queue::fake();
        $batch = $this->batch($this->masterListPath());
        $this->assertSame(MisImportStatus::Received, $batch->status);
        Queue::assertPushed(ProcessMisImport::class, 1);
        $this->signIn($this->admin)->get(route('admin.mis-imports.show', $batch))->assertOk()->assertSee('Waiting to be read');

        app()->call([new ProcessMisImport($batch->id), 'handle']);
        app()->call([new ProcessMisImport($batch->id), 'handle']);

        $this->assertSame(MisImportStatus::NeedsReview, $batch->fresh()->status);
        $this->assertSame(4, $batch->rows()->count());
    }

    public function test_a_file_that_cannot_be_read_can_be_tried_again(): void
    {
        Queue::fake();
        $batch = $this->batch($this->masterListPath());
        $contents = Storage::disk('local')->get($batch->document->path);
        Storage::disk('local')->put($batch->document->path, 'changed');
        $job = new ProcessMisImport($batch->id);
        try {
            app()->call([$job, 'handle']);
            $this->fail('A changed file was read.');
        } catch (\RuntimeException $e) {
            $job->failed($e);
        }
        $this->assertSame(MisImportStatus::Failed, $batch->fresh()->status);
        $this->assertSame(0, $batch->rows()->count());

        Storage::disk('local')->put($batch->document->path, (string) $contents);
        $this->signIn($this->admin)->post(route('admin.mis-imports.retry', $batch))->assertSessionHas('success');
        app()->call([new ProcessMisImport($batch->id), 'handle']);
        $this->assertSame(MisImportStatus::NeedsReview, $batch->fresh()->status);
    }

    /** @return array<string, string> */
    private function labelsFor(string $studentNumber, string $section): array
    {
        return ['section' => $section, 'subject_code' => 'Subject Code :', 'teacher' => 'Name of Teacher :',
            'student_number' => $studentNumber, 'student_name' => 'Student Name', 'time' => 'Time1 :', 'day' => 'Day1 :',
            'room' => 'Room1 :', 'title' => '', 'year_level' => '', 'class_number' => '', 'course' => 'Course'];
    }

    public function test_an_unknown_layout_is_mapped_once_and_then_read_without_help(): void
    {
        $changes = ['E21' => 'ID Number', 'E18' => 'Class Code : '];
        $batch = $this->batch($this->masterListPath($changes));
        $this->assertSame(MisImportStatus::NeedsMapping, $batch->status);
        $this->assertSame(0, $batch->rows()->count());

        $this->signIn($this->admin)->get(route('admin.mis-imports.mapping', $batch))->assertOk()
            ->assertSee('ID Number')->assertDontSee('Santos');
        $this->signIn($this->admin)->post(route('admin.mis-imports.map', $batch), [
            'name' => 'New MIS list', 'labels' => $this->labelsFor('ID Number', 'Class Code :'),
        ])->assertRedirect(route('admin.mis-imports.show', $batch))->assertSessionHas('success');

        $batch->refresh();
        $this->assertSame(MisImportStatus::NeedsReview, $batch->status);
        $this->assertSame(3, $batch->student_count);
        $this->assertSame('idnumber', $batch->mappingProfile->rules['student_number']);

        // The next class with the same labels needs no help, and the usual layout is still read as before.
        $next = $this->batch($this->masterListPath($changes + ['H18' => '1405']));
        $this->assertSame(MisImportStatus::NeedsReview, $next->status);
        $this->assertSame($batch->mapping_profile_id, $next->mapping_profile_id);
        $usual = $this->batch($this->masterListPath(['H18' => '1406']));
        $this->assertSame(MisImportStatus::NeedsReview, $usual->status);
        $this->assertNull($usual->mapping_profile_id);
    }

    public function test_a_wrong_mapping_is_refused_and_not_saved(): void
    {
        $batch = $this->batch($this->masterListPath(['E21' => 'ID Number']));
        $map = fn (array $labels) => $this->signIn($this->admin)->post(route('admin.mis-imports.map', $batch), ['name' => 'X', 'labels' => $labels]);

        $map(array_merge($this->labelsFor('ID Number', 'Section :'), ['student_name' => '']))->assertSessionHasErrors('labels.student_name');
        $map($this->labelsFor('Not in the file', 'Section :'))->assertSessionHasErrors('labels.student_number');
        $map($this->labelsFor('ID Number', 'Subject Code :'))->assertSessionHasErrors('labels.subject_code');
        $map($this->labelsFor('Sample City', 'Section :'))->assertSessionHasErrors('labels');

        $this->assertSame(0, MisMappingProfile::count());
        $this->assertSame(MisImportStatus::NeedsMapping, $batch->fresh()->status);
    }

    public function test_saving_a_format_again_makes_a_new_version_and_a_format_can_be_switched_off(): void
    {
        $batch = $this->batch($this->masterListPath(['E21' => 'ID Number']));
        foreach ([1, 2] as $ignored) {
            $this->signIn($this->admin)->post(route('admin.mis-imports.map', $batch), [
                'name' => 'New MIS list', 'labels' => $this->labelsFor('ID Number', 'Section :'),
            ])->assertSessionHas('success');
        }
        $this->assertSame([[1, false], [2, true]], MisMappingProfile::orderBy('version')->get()
            ->map(fn (MisMappingProfile $profile) => [$profile->version, $profile->is_active])->all());
        $this->assertSame(4, $batch->rows()->count());

        $this->signIn($this->admin)->post(route('admin.mis-imports.profiles.disable', MisMappingProfile::where('version', 2)->sole()))
            ->assertSessionHas('success');
        $next = $this->batch($this->masterListPath(['E21' => 'ID Number', 'H18' => '1405']));
        $this->assertSame(MisImportStatus::NeedsMapping, $next->status);
    }

    public function test_every_sheet_is_read_and_a_sheet_without_a_list_is_reported(): void
    {
        $book = new Spreadsheet();
        $this->fillMasterList($book->getActiveSheet()->setTitle('One'));
        $this->fillMasterList($book->createSheet()->setTitle('Two'), ['H18' => '1405']);
        $book->createSheet()->setTitle('Notes')->setCellValue('A1', 'Call the registrar');
        $batch = $this->batch($this->saveMisBook($book));

        $this->assertSame(['1404', '1405'], $batch->rows()->where('kind', 'class')->orderBy('group_no')->get()
            ->map(fn (MisImportRow $row) => $row->fields['section']['value'])->all());
        $this->assertSame(6, $batch->student_count);
        $this->assertStringContainsString('Notes', $batch->issues[0]['message']);
    }

    public function test_the_review_page_shows_the_class_and_its_problems_safely(): void
    {
        $this->makeUser('student', ['student_number' => '2411003', 'name' => 'Carla Reyes']);
        $batch = $this->batch($this->masterListPath(['H24' => '<script>alert(1)</script>, Ana']));

        $this->signIn($this->admin)->get(route('admin.mis-imports.show', $batch))->assertOk()
            ->assertSee('Web Programming and Design')->assertSee('Monday, Wednesday, Friday')->assertSee('10:00 AM')
            ->assertSee('24J1002')->assertSee('The number has a letter')
            ->assertSee('<script>alert(1)</script>, Ana')->assertDontSee('<script>alert(1)</script>', false);
        $this->signIn($this->admin)->get(route('admin.mis-imports.show', [$batch, 'show' => 'issues']))
            ->assertSee('24J1002')->assertDontSee('2411003');
    }

    public function test_class_details_have_a_fixed_order_whatever_the_database_returns(): void
    {
        $row = new MisImportRow(['fields' => array_fill_keys(['room1', 'day2', 'time1', 'title', 'term', 'day1', 'teacher', 'section', 'time2', 'room2', 'subject_code'], [])]);

        $this->assertSame(['term', 'subject_code', 'title', 'section', 'teacher', 'time1', 'day1', 'room1', 'time2', 'day2', 'room2'], $row->classFields());
    }

    public function test_auditors_can_look_but_not_change_or_download(): void
    {
        $batch = $this->batch($this->masterListPath());
        $auditor = $this->makeUser('admin', ['admin_sub_role' => 'auditor', 'section' => null]);

        $this->signIn($auditor)->get(route('admin.mis-imports.index'))->assertOk()->assertDontSee('name="documents[]"', false);
        $this->signIn($auditor)->get(route('admin.mis-imports.show', $batch))->assertOk()->assertDontSee(route('admin.mis-imports.discard', $batch));
        $this->signIn($auditor)->get(route('admin.mis-imports.original', $batch))->assertForbidden();
        $this->signIn($auditor)->get(route('admin.mis-imports.mapping', $batch))->assertForbidden();
        $this->signIn($auditor)->post(route('admin.mis-imports.store'), ['documents' => [$this->misUpload($this->masterListPath(['H18' => '1405']))]]);
        $this->signIn($auditor)->post(route('admin.mis-imports.discard', $batch));
        $this->signIn($auditor)->post(route('admin.mis-imports.delete', $batch));
        $this->signIn($auditor)->get(route('admin.mis-imports.index'))->assertDontSee(route('admin.mis-imports.delete', $batch));

        $this->assertSame(1, MisImportBatch::count());
        $this->assertSame(MisImportStatus::NeedsReview, $batch->fresh()->status);
    }

    public function test_students_and_teachers_cannot_open_it(): void
    {
        foreach (['student', 'teacher'] as $role) {
            $status = $this->actingAs($this->makeUser($role))->get(route('admin.mis-imports.index'))->status();
            $this->assertContains($status, [302, 403]);
        }
    }

    public function test_with_the_switch_off_there_is_no_page_and_no_menu_item(): void
    {
        $inMenu = fn () => str_contains((string) json_encode(AdminNavigation::academicTabs($this->admin)), 'mis-imports');
        $this->assertTrue($inMenu());

        app(FeatureFlagService::class)->set('feature.mis_import', false, $this->admin);

        $this->assertFalse($inMenu());
        $this->signIn($this->admin)->get(route('admin.mis-imports.index'))->assertForbidden();
        $this->upload($this->masterListPath())->assertForbidden();
        $this->signIn($this->admin)->get(route('admin.settings'))->assertOk()->assertSee('name="features[mis_import]"', false);
    }

    public function test_the_suggested_keep_date_is_the_end_of_the_next_term(): void
    {
        $this->travelTo('2026-09-07 09:00:00');
        $this->makeTerm(1, true, '2026-08-01', '2026-12-20');
        $this->makeTerm(2, false, '2027-01-04', '2027-05-28');

        $this->assertSame('2027-05-28', $this->batch($this->masterListPath())->document->retain_until->toDateString());
    }

    public function test_the_activity_log_holds_no_names_or_student_numbers(): void
    {
        $this->batch($this->masterListPath());

        $log = Activity::where('description', 'like', 'MIS%')->get()->toJson();
        $this->assertStringContainsString('MIS file uploaded', $log);
        foreach (['Santos', '2411001', 'Cruz'] as $private) {
            $this->assertStringNotContainsString($private, $log);
        }
    }

    public function test_one_uploaded_file_opens_its_review_and_several_open_the_list(): void
    {
        $this->upload($this->masterListPath())->assertRedirect(route('admin.mis-imports.show', MisImportBatch::sole()));
        $files = [$this->misUpload($this->masterListPath(['H18' => '1405'])), $this->misUpload($this->masterListPath(['H18' => '1406']))];
        $this->signIn($this->admin)->post(route('admin.mis-imports.store'), ['documents' => $files])->assertRedirect(route('admin.mis-imports.index'));
    }

    public function test_a_file_that_waits_too_long_can_be_read_at_once(): void
    {
        Queue::fake();
        $this->upload($this->masterListPath());
        $batch = MisImportBatch::sole();
        $this->signIn($this->admin)->get(route('admin.mis-imports.show', $batch))->assertOk()->assertDontSee('Read it now');
        $this->signIn($this->admin)->post(route('admin.mis-imports.retry', $batch))->assertSessionHas('error');

        // Nothing is working on the queue, or the job was cut off.
        foreach (['received', 'processing'] as $status) {
            $this->travel(1)->minutes();
            $batch->update(['status' => $status]);
            $this->travel($status === 'received' ? 30 : 120)->seconds();
            $this->signIn($this->admin)->get(route('admin.mis-imports.show', $batch))->assertOk()->assertSee('Read it now');
            $this->signIn($this->admin)->post(route('admin.mis-imports.retry', $batch))->assertSessionHas('success');
            $this->assertSame(MisImportStatus::NeedsReview, $batch->fresh()->status);
        }
    }

    public function test_a_file_that_was_used_before_says_what_to_do(): void
    {
        $path = $this->masterListPath();
        $this->upload($path);
        MisImportBatch::sole()->update(['status' => MisImportStatus::Applied, 'applied_at' => now()]);
        $this->upload($path);

        $this->assertStringContainsString('Import again', implode(' ', session('mis_upload_errors')));
    }

    public function test_a_waiting_file_can_be_read_from_the_list(): void
    {
        Queue::fake();
        $this->upload($this->masterListPath());
        $this->signIn($this->admin)->get(route('admin.mis-imports.index'))->assertDontSee('Read now');
        $this->travel(30)->seconds();
        $this->signIn($this->admin)->get(route('admin.mis-imports.index'))->assertSee('Read now');
    }
}
