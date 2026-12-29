<?php

namespace Tests\Feature;

use App\Jobs\BuildReportFile;
use App\Models\ReportFile;
use App\Models\User;
use App\Services\PdfReport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class PdfReportTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $role): User
    {
        static $n = 0;
        $n++;

        return User::forceCreate([
            "name" => "Test Person {$n}", "email" => "person{$n}@school.test", "password" => "Secret-Pass-123", "role" => $role,
            "is_active" => true, "email_verified_at" => now(),
        ]);
    }

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake((string) config('filesystems.private_uploads_disk', 'local'));
    }

    private function html(int $rows): string
    {
        $body = '';
        for ($i = 1; $i <= $rows; $i++) {
            $body .= "<tr><td>row-{$i};</td></tr>";
        }

        return '<html><head><style>td{color:#333}</style></head><body><div class="pdf-content"><p>Summary</p>'
            . '<table class="pdf-table"><thead><tr><th>Name</th></tr></thead><tbody>' . $body . '</tbody></table></div><footer>End</footer></body></html>';
    }

    public function test_a_long_table_is_split_without_losing_or_repeating_a_row(): void
    {
        $parts = app(PdfReport::class)->parts($this->html(250));

        $this->assertCount(3, $parts);
        $all = implode('', $parts);
        for ($i = 1; $i <= 250; $i++) {
            $this->assertSame(1, substr_count($all, "row-{$i};"), "Row {$i}");
        }
        foreach ($parts as $part) {
            $this->assertStringContainsString('<th>Name</th>', $part);
            $this->assertStringContainsString('<style>', $part);
            $this->assertSame(substr_count($part, '<tr>'), substr_count($part, '</tr>'));
            $this->assertStringEndsWith('</body></html>', $part);
        }
        $this->assertSame(1, substr_count($all, 'Summary'));
        $this->assertSame(1, substr_count($all, '<footer>End</footer>'));
    }

    public function test_short_documents_stay_whole_and_become_a_pdf(): void
    {
        $service = app(PdfReport::class);
        $this->assertSame([$this->html(20)], $service->parts($this->html(20)));
        $this->assertSame(['<p>No table</p>'], $service->parts('<p>No table</p>'));
        $this->assertStringStartsWith('%PDF', $service->build($this->html(150)));
    }

    private function askForLongReport(User $user): \Illuminate\Testing\TestResponse
    {
        view()->addNamespace('pdftest', $this->viewFolder());
        Route::middleware(['web', 'auth'])->get('/_long-report', fn () => app(PdfReport::class)
            ->respond('pdftest::long', ['html' => $this->html(230)], 'long.pdf', 230));

        return $this->actingAs($user)->get('/_long-report');
    }

    private function viewFolder(): string
    {
        $folder = sys_get_temp_dir() . '/pdf-report-test';
        @mkdir($folder);
        file_put_contents($folder . '/long.blade.php', '{!! $html !!}');

        return $folder;
    }

    public function test_a_long_report_is_made_once_in_the_background_for_its_owner_only(): void
    {
        Queue::fake();
        $owner = $this->user('teacher');
        $this->askForLongReport($owner)->assertRedirect(route('report-files.show', ReportFile::firstOrFail()->id));
        $this->get('/_long-report')->assertRedirect();
        $this->assertSame(1, ReportFile::count(), 'Asking twice makes one report.');
        Queue::assertPushedOn(BuildReportFile::QUEUE, BuildReportFile::class);
        Queue::assertPushed(BuildReportFile::class, 1);

        $file = ReportFile::firstOrFail();
        $this->getJson(route('report-files.show', $file->id))->assertOk()->assertExactJson(['status' => 'waiting']);
        $this->get(route('report-files.download', $file->id))->assertNotFound();

        (new BuildReportFile($file->id))->handle(app(PdfReport::class));

        $this->assertSame(ReportFile::READY, $file->fresh()->status);
        $this->get(route('report-files.show', $file->id))->assertOk()->assertSee('Your report is ready.');
        $download = $this->get(route('report-files.download', $file->id))->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF', $download->streamedContent());

        $this->flushSession();
        $other = $this->user('teacher');
        $this->actingAs($other)->get(route('report-files.show', $file->id))->assertNotFound();
        $this->actingAs($other)->get(route('report-files.download', $file->id))->assertNotFound();
    }

    public function test_the_report_worker_always_ends_before_a_second_one_may_start(): void
    {
        $event = collect(app(\Illuminate\Console\Scheduling\Schedule::class)->events())
            ->firstOrFail(fn ($event) => $event->description === 'report-files');
        preg_match('/--max-time=\D?(\d+)/', $event->command, $maxTime);
        preg_match('/--timeout=\D?(\d+)/', $event->command, $timeout);

        $this->assertSame((new BuildReportFile(1))->timeout, (int) $timeout[1]);
        $this->assertLessThan($event->expiresAt * 60, (int) $maxTime[1] + (int) $timeout[1]);
    }

    public function test_a_file_of_a_removed_account_is_still_cleaned_up(): void
    {
        Queue::fake();
        $owner = $this->user('teacher');
        $this->askForLongReport($owner);
        $file = ReportFile::firstOrFail();
        \Illuminate\Support\Facades\DB::table('users')->where('id', $owner->id)->delete();

        $this->assertNotNull($file->fresh());
        $file->fresh()->deleteWithFiles();
        ReportFile::disk()->assertMissing($file->sourcePath());
    }

    public function test_a_failed_report_says_so_and_old_reports_are_removed_with_their_files(): void
    {
        Queue::fake();
        $owner = $this->user('teacher');
        $this->askForLongReport($owner);
        $file = ReportFile::firstOrFail();
        ReportFile::disk()->assertExists($file->sourcePath());

        (new BuildReportFile($file->id))->failed(null);
        $this->get(route('report-files.show', $file->id))->assertOk()->assertSee('This report could not be made.');

        $file->deleteWithFiles();
        ReportFile::disk()->assertMissing($file->sourcePath());
        $this->assertSame(0, ReportFile::count());
    }
}
