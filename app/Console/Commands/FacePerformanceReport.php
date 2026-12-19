<?php

namespace App\Console\Commands;

use App\Services\FacePerformanceMetrics;
use Illuminate\Console\Command;

class FacePerformanceReport extends Command
{
    protected $signature = 'face:performance {mode=attendance : Matcher operation to summarize} {--stage= : Optional matcher stage}';

    protected $description = 'Show bounded, aggregate face matcher timings';

    public function handle(FacePerformanceMetrics $metrics): int
    {
        $mode = (string) $this->argument('mode');
        if (! in_array($mode, FacePerformanceMetrics::MODES, true)) {
            $this->error('Unsupported matcher operation.');

            return self::FAILURE;
        }
        $stage = $this->option('stage');
        if ($stage !== null && ! in_array($stage, FacePerformanceMetrics::STAGES, true)) {
            $this->error('Unsupported matcher stage.');

            return self::FAILURE;
        }

        $this->line(json_encode($metrics->snapshot($mode, $stage), JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));

        return self::SUCCESS;
    }
}
