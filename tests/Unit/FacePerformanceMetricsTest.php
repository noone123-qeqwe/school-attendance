<?php

namespace Tests\Unit;

use App\Services\FaceMatcherProcess;
use App\Services\FacePerformanceMetrics;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class FacePerformanceMetricsTest extends TestCase
{
    public function test_only_known_outcomes_are_counted(): void
    {
        config(['cache.default' => 'array', 'face_match.diagnostics' => true]);
        $metrics = new FacePerformanceMetrics;
        $key = 'face-performance:v1:enroll_frontal';
        Cache::forget($key);
        foreach (['LIVENESS_FAILED', 'EMBEDDING_GENERATION_FAILED', 'LIVENESS_FAILED', 'private-data'] as $outcome) {
            $metrics->record('enroll_frontal', 20, true, null, $outcome);
        }
        $this->assertSame(['LIVENESS_FAILED' => 2, 'EMBEDDING_GENERATION_FAILED' => 1],
            $metrics->snapshot('enroll_frontal')['outcomes']);
        $this->assertStringNotContainsString('private-data', json_encode(Cache::get($key)));
        Cache::forget($key);
    }

    public function test_matcher_records_unavailable_without_storing_payloads(): void
    {
        config(['cache.default' => 'array', 'face_match.diagnostics' => true]);
        Cache::forget('face-performance:v1:attendance');

        $this->assertNull(app(FaceMatcherProcess::class)->run(['mode' => 'attendance', 'invalid' => INF]));
        $report = app(FacePerformanceMetrics::class)->snapshot('attendance');
        $this->assertSame(1, $report['count']);
        $this->assertSame(1, $report['unavailable']);
        app(FacePerformanceMetrics::class)->record('attendance', 12.5, true, 'detection');
        app(FacePerformanceMetrics::class)->record('attendance', 99, true, 'unknown');
        $this->assertSame(12.5, app(FacePerformanceMetrics::class)->snapshot('attendance', 'detection')['median_ms']);
        $this->assertSame(0, app(FacePerformanceMetrics::class)->snapshot('attendance', 'unknown')['count']);
        Cache::forget('face-performance:v1:attendance');
        Cache::forget('face-performance:v1:attendance:detection');
    }

    public function test_metrics_are_opt_in_bounded_and_contain_only_operational_data(): void
    {
        config(['cache.default' => 'array', 'face_match.diagnostics' => false]);
        $key = 'face-performance:v1:attendance';
        Cache::forget($key);
        $metrics = new FacePerformanceMetrics;
        $metrics->record('attendance', 100, true);
        $this->assertNull(Cache::get($key));

        config(['face_match.diagnostics' => true]);
        $metrics->record('unrecognized', 100, true);
        $metrics->record('attendance', NAN, true);
        $metrics->record('attendance', -1, true);
        for ($i = 1; $i <= 300; $i++) {
            $metrics->record('attendance', (float) $i, $i !== 300);
        }
        $this->assertSame(['ms', 'available'], array_keys(Cache::get($key)[0]));
        $this->assertSame([
            'count' => 256, 'unavailable' => 1, 'median_ms' => 172.5, 'p95_ms' => 288.0,
        ], $metrics->snapshot('attendance'));
        $this->assertSame(0, $metrics->snapshot('unrecognized')['count']);
        Cache::forget($key);
    }
}
