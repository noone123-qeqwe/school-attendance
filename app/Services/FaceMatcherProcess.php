<?php

namespace App\Services;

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
     * @param array<string, mixed> $payload
     * @return array<string, mixed>|null
     */
    public function run(array $payload, int $timeoutSeconds = 20): ?array
    {
        $encoded = json_encode($payload, JSON_UNESCAPED_SLASHES);
        if (!is_string($encoded) || $encoded === '') {
            return null;
        }
        $line = $encoded . "\n";

        $socketPath = trim((string) config('face_match.daemon_socket', ''));
        if ($socketPath !== '' && DIRECTORY_SEPARATOR === '/' && @file_exists($socketPath)) {
            $daemonResult = $this->runViaDaemon($socketPath, $line, $timeoutSeconds);
            if ($daemonResult !== null) {
                return $daemonResult;
            }
        }

        return $this->runOneShot($line, $timeoutSeconds);
    }

    /** @return array<string, mixed>|null */
    private function runViaDaemon(string $socketPath, string $line, int $timeoutSeconds): ?array
    {
        $errno = 0;
        $errstr = '';
        $stream = @stream_socket_client(
            'unix://' . $socketPath,
            $errno,
            $errstr,
            min(2.0, (float) max(1, $timeoutSeconds))
        );
        if (!is_resource($stream)) {
            return null;
        }

        try {
            stream_set_blocking($stream, true);
            stream_set_timeout($stream, max(1, $timeoutSeconds));

            $length = strlen($line);
            $written = 0;
            while ($written < $length) {
                $chunk = @fwrite($stream, substr($line, $written));
                if (!is_int($chunk) || $chunk <= 0) {
                    return null;
                }
                $written += $chunk;
            }
            @stream_socket_shutdown($stream, STREAM_SHUT_WR);

            $response = @stream_get_line($stream, self::MAX_RESPONSE_BYTES, "\n");
            $meta = stream_get_meta_data($stream);
            if (!is_string($response) || $response === '' || !empty($meta['timed_out'])) {
                return null;
            }

            $decoded = json_decode(trim($response), true);
            return is_array($decoded) ? $decoded : null;
        } finally {
            @fclose($stream);
        }
    }

    /** @return array<string, mixed>|null */
    private function runOneShot(string $line, int $timeoutSeconds): ?array
    {
        $threads = trim((string) config('face_match.threads', '1'));
        if ($threads === '') {
            $threads = '1';
        }
        $blasThreads = ctype_digit($threads) ? (string) max(1, min(8, (int) $threads)) : '1';

        $process = new Process([
            (string) config('face_match.python', '/usr/bin/python3'),
            base_path('scripts/match_profile_face.py'),
            '--stdin-json',
        ]);
        $process->setTimeout(max(1, $timeoutSeconds));
        $process->setInput($line);
        $process->run(null, [
            'FACE_MATCH_THREADS' => $threads,
            'OMP_NUM_THREADS' => $blasThreads,
            'OPENBLAS_NUM_THREADS' => $blasThreads,
            'OPENCV_LOG_LEVEL' => 'ERROR',
        ]);

        if (!$process->isSuccessful()) {
            return null;
        }

        $decoded = json_decode(trim($process->getOutput()), true);
        return is_array($decoded) ? $decoded : null;
    }
}
