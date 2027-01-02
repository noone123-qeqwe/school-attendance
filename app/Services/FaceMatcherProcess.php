<?php

namespace App\Services;

use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

/**
 * Executes face matcher requests against a warm local Unix-socket worker when
 * configured and reachable, falling back cleanly to a one-shot Python process
 * reading the JSON request over stdin (no temporary image files on disk).
 */
class FaceMatcherProcess
{
    private const MAX_RESPONSE_BYTES = 1024 * 1024;

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>|null
     */
    public function run(array $payload, int $timeoutSeconds = 20): ?array
    {
        if (! config('face_match.diagnostics')) {
            return $this->execute($payload, $timeoutSeconds);
        }

        $start = hrtime(true);
        $result = null;
        $stages = [];
        $payload['_collect_stage_timings'] = true;
        try {
            $result = $this->execute($payload, $timeoutSeconds);
            if (is_array($result)) {
                $stages = $result['_stage_timings_ms'] ?? [];
                unset($result['_stage_timings_ms']);
            }

            return $result;
        } finally {
            try {
                $mode = $payload['mode'] ?? '';
                if (is_string($mode)) {
                    $outcome = $result['code'] ?? (($result['ok'] ?? false) === true ? 'SAMPLES_READY' : 'MATCHER_UNAVAILABLE');
                    $available = ! in_array($outcome, ['MATCHER_UNAVAILABLE', 'EMBEDDING_GENERATION_FAILED'], true);
                    $metrics = app(FacePerformanceMetrics::class);
                    $metrics->record($mode, (hrtime(true) - $start) / 1e6, $available, null, $outcome);
                    if (is_array($stages)) {
                        foreach ($stages as $stage => $ms) {
                            if (is_string($stage) && (is_float($ms) || is_int($ms))) {
                                $metrics->record($mode, (float) $ms, $available, $stage);
                            }
                        }
                    }
                }
            } catch (\Throwable) {
                // Instrumentation must not change the matcher result.
            }
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>|null
     */
    private function execute(array $payload, int $timeoutSeconds): ?array
    {
        // A map beginning with indices 0,1 would otherwise become a JSON list.
        foreach (['frames_by_index', 'precomputed_samples'] as $field) {
            if (isset($payload[$field]) && is_array($payload[$field])) {
                $payload[$field] = (object) $payload[$field];
            }
        }
        $encoded = json_encode($payload, JSON_UNESCAPED_SLASHES);
        if (! is_string($encoded) || $encoded === '') {
            return null;
        }
        $line = $encoded."\n";

        $socketPath = trim((string) config('face_match.daemon_socket', ''));
        if ($socketPath !== '' && DIRECTORY_SEPARATOR === '/' && @file_exists($socketPath)) {
            $daemon = $this->runViaDaemon($socketPath, $line, $timeoutSeconds);
            if ($daemon['connected']) {
                // Do not spawn a duplicate one-shot Python process if the warm daemon
                // already accepted the request and timed out (avoids 2x wait & OOM).
                return $daemon['result'];
            }
        }

        return $this->runOneShot($line, $timeoutSeconds);
    }

    /** @return array{connected: bool, result: array<string, mixed>|null} */
    private function runViaDaemon(string $socketPath, string $line, int $timeoutSeconds): array
    {
        $errno = 0;
        $errstr = '';
        $stream = @stream_socket_client(
            'unix://'.$socketPath,
            $errno,
            $errstr,
            min(2.0, (float) max(1, $timeoutSeconds))
        );
        if (! is_resource($stream)) {
            return ['connected' => false, 'result' => null];
        }

        try {
            stream_set_blocking($stream, true);
            stream_set_timeout($stream, max(1, $timeoutSeconds));

            $length = strlen($line);
            $written = 0;
            while ($written < $length) {
                $chunk = @fwrite($stream, substr($line, $written));
                if (! is_int($chunk) || $chunk <= 0) {
                    return ['connected' => $written > 0, 'result' => null];
                }
                $written += $chunk;
            }
            @stream_socket_shutdown($stream, STREAM_SHUT_WR);

            $response = @stream_get_line($stream, self::MAX_RESPONSE_BYTES, "\n");
            $meta = stream_get_meta_data($stream);
            if (! empty($meta['timed_out'])) {
                return [
                    'connected' => true,
                    'result' => ['valid' => false, 'ok' => false, 'match' => false, 'code' => 'MATCHER_TIMEOUT'],
                ];
            }
            if (! is_string($response) || $response === '') {
                return ['connected' => true, 'result' => null];
            }

            $decoded = json_decode(trim($response), true);

            return ['connected' => true, 'result' => is_array($decoded) ? $decoded : null];
        } finally {
            @fclose($stream);
        }
    }

    /** @return array<string, mixed>|null */
    private function runOneShot(string $line, int $timeoutSeconds): ?array
    {
        $threads = trim((string) config('face_match.threads', 'adaptive'));
        if ($threads === '') {
            $threads = 'adaptive';
        }
        $blasThreads = in_array(strtolower($threads), ['adaptive', 'auto'], true)
            ? '2'
            : (ctype_digit($threads) ? (string) max(1, min(8, (int) $threads)) : '1');

        $process = new Process([
            (string) config('face_match.python', '/usr/bin/python3'),
            base_path('scripts/match_profile_face.py'),
            '--stdin-json',
        ]);
        $process->setTimeout(max(1, $timeoutSeconds));
        $process->setInput($line);
        try {
            $process->run(null, [
                'FACE_MATCH_THREADS' => $threads,
                'OMP_NUM_THREADS' => $blasThreads,
                'OPENBLAS_NUM_THREADS' => $blasThreads,
                'OPENCV_LOG_LEVEL' => 'ERROR',
            ]);
        } catch (ProcessTimedOutException) {
            return ['valid' => false, 'ok' => false, 'match' => false, 'code' => 'MATCHER_TIMEOUT'];
        }

        if (! $process->isSuccessful()) {
            return null;
        }

        $decoded = json_decode(trim($process->getOutput()), true);

        return is_array($decoded) ? $decoded : null;
    }
}
