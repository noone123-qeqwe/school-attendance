<?php

namespace App\Jobs;

use App\Enums\MisImportStatus;
use App\Models\MisImportBatch;
use App\Services\MisImport\MisImportService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

class ProcessMisImport implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** Below the worker limit of 90 seconds. */
    public int $timeout = 80;

    public function __construct(public int $batchId)
    {
        $this->afterCommit();
    }

    public function handle(MisImportService $imports): void
    {
        $batch = MisImportBatch::find($this->batchId);
        if ($batch !== null) {
            $imports->process($batch);
        }
    }

    public function failed(?Throwable $e): void
    {
        MisImportBatch::whereKey($this->batchId)
            ->whereIn('status', [MisImportStatus::Received, MisImportStatus::Processing])
            ->update(['status' => MisImportStatus::Failed, 'error' => 'The saved file could not be opened. Try again.']);
    }
}
