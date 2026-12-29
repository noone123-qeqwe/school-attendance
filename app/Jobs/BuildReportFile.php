<?php

namespace App\Jobs;

use App\Models\ReportFile;
use App\Services\PdfReport;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/** Runs on its own queue, so a long report never holds up attendance alerts. The scheduler empties that queue every minute. */
class BuildReportFile implements ShouldQueue
{
    use Queueable;

    public const QUEUE = 'reports';

    public int $tries = 2;

    /** Longer than the usual worker limit. The scheduled worker is the only one that takes these jobs. */
    public int $timeout = 900;

    public function __construct(public int $reportFileId, public array $options = [])
    {
        $this->onQueue(self::QUEUE);
    }

    public function handle(PdfReport $reports): void
    {
        $file = ReportFile::find($this->reportFileId);
        if ($file === null || $file->status === ReportFile::READY) {
            return;
        }

        $file->update(['status' => ReportFile::WORKING]);
        $disk = ReportFile::disk();
        $html = gzdecode((string) $disk->get($file->sourcePath()));
        if (! is_string($html) || $html === '') {
            throw new \RuntimeException('The saved report content is missing.');
        }
        if (! $disk->put($file->pdfPath(), $reports->build($html, $this->options))) {
            throw new \RuntimeException('The finished report could not be saved.');
        }
        $disk->delete($file->sourcePath());
        $file->update(['status' => ReportFile::READY]);
    }

    public function failed(?Throwable $e): void
    {
        ReportFile::whereKey($this->reportFileId)->update(['status' => ReportFile::FAILED]);
    }
}
