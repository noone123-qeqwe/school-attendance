<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Optional, bounded operational timings. Never accepts frames, identities,
 * scores or matcher payloads.
 */
class FacePerformanceMetrics
{
    public const MODES = ['attendance', 'peer_snap', 'compare', 'enroll_frontal', 'validate_profile', 'extract_samples'];

    public const STAGES = ['detection', 'quality', 'liveness', 'embedding', 'matching'];

    public function record(string $mode, float $milliseconds, bool $available, ?string $stage = null): void
    {
        if (! config('face_match.diagnostics') || ! in_array($mode, self::MODES, true)
            || ($stage !== null && ! in_array($stage, self::STAGES, true))
            || ! is_finite($milliseconds) || $milliseconds < 0) {
            return;
        }

        $key = $this->key($mode, $stage);
        try {
            $lock = Cache::lock($key.':lock', 5);
            if (! $lock->get()) {
                return;
            }
            try {
                $samples = Cache::get($key, []);
                if (! is_array($samples)) {
                    $samples = [];
                }
                $samples[] = ['ms' => round($milliseconds, 2), 'available' => $available];
                Cache::put($key, array_slice($samples, -256), now()->addDay());
            } finally {
                $lock->release();
            }
        } catch (Throwable) {
            // Diagnostics must never affect authentication or delay a retry.
        }
    }

    /** @return array{count: int, unavailable: int, median_ms: float|null, p95_ms: float|null} */
    public function snapshot(string $mode, ?string $stage = null): array
    {
        $empty = ['count' => 0, 'unavailable' => 0, 'median_ms' => null, 'p95_ms' => null];
        if (! in_array($mode, self::MODES, true) || ($stage !== null && ! in_array($stage, self::STAGES, true))) {
            return $empty;
        }
        try {
            $samples = Cache::get($this->key($mode, $stage), []);
            if (! is_array($samples) || $samples === []) {
                return $empty;
            }
            $times = array_column($samples, 'ms');
            if (count($times) !== count($samples)) {
                return $empty;
            }
            sort($times, SORT_NUMERIC);
            $count = count($times);
            $middle = intdiv($count, 2);
            $median = $count % 2 ? $times[$middle] : ($times[$middle - 1] + $times[$middle]) / 2;

            return ['count' => $count, 'unavailable' => count(array_filter($samples,
                static fn (array $sample): bool => ! ($sample['available'] ?? false))),
                'median_ms' => round($median, 2), 'p95_ms' => round($times[(int) ceil($count * .95) - 1], 2)];
        } catch (Throwable) {
            return $empty;
        }
    }

    private function key(string $mode, ?string $stage): string
    {
        return 'face-performance:v1:'.$mode.($stage === null ? '' : ':'.$stage);
    }
}
