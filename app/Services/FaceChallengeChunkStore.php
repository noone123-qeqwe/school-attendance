<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;

/**
 * Short-lived, challenge-bound encrypted cache for progressively extracted
 * attendance/login face samples (pose, box, PAD score, SFace embedding, aligned grayscale,
 * and raw frame SHA-256 digest).
 *
 * Samples are computed strictly server-side, never returned to the browser,
 * bound via HMAC-SHA256 to (user, challenge, binding), and deleted immediately
 * once consumed or finalized.
 */
class FaceChallengeChunkStore
{
    private const CACHE_PREFIX = 'face_chunk:v1:';
    private const FORMAT_VERSION = 'sample-v1';

    /**
     * Store a server-extracted sample for frame index $index (0..FRAME_COUNT-1).
     *
     * @param array<string, mixed> $sample
     */
    public function put(
        int $userId,
        string $binding,
        string $challengeId,
        int $index,
        array $sample,
        string $frameSha256,
        int $ttlSeconds,
        ?string $frame0DataUri = null
    ): bool {
        if ($userId <= 0 || $binding === '' || $challengeId === '' || $ttlSeconds <= 0
            || $index < 0 || $index >= FaceAttendanceChallenge::FRAME_COUNT) {
            return false;
        }

        try {
            $payload = [
                'format' => self::FORMAT_VERSION,
                'binding' => $this->key($userId, $binding, $challengeId, $index),
                'sample' => $sample,
                'sha256' => $frameSha256,
            ];
            if ($index === 0 && is_string($frame0DataUri) && $frame0DataUri !== '') {
                $payload['frame0'] = $frame0DataUri;
            }
            $ciphertext = Crypt::encryptString(json_encode($payload, JSON_THROW_ON_ERROR));
            return Cache::put($this->key($userId, $binding, $challengeId, $index), $ciphertext, min(FaceAttendanceChallenge::ATTENDANCE_TURN_TTL_SECONDS + FaceAttendanceChallenge::SEND_SECONDS, $ttlSeconds));
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Read all currently cached samples for a challenge without deleting them.
     *
     * @return array<int, array{sample: array<string, mixed>, sha256: string, frame0?: string}>
     */
    public function peekAll(int $userId, string $binding, string $challengeId): array
    {
        if ($userId <= 0 || $binding === '' || $challengeId === '') {
            return [];
        }

        $out = [];
        for ($i = 0; $i < FaceAttendanceChallenge::FRAME_COUNT; $i++) {
            $ciphertext = Cache::get($this->key($userId, $binding, $challengeId, $i));
            if (!is_string($ciphertext) || $ciphertext === '') {
                continue;
            }
            try {
                $decoded = json_decode(Crypt::decryptString($ciphertext), true, 10, JSON_THROW_ON_ERROR);
                if (is_array($decoded)
                    && ($decoded['format'] ?? null) === self::FORMAT_VERSION
                    && ($decoded['binding'] ?? null) === $this->key($userId, $binding, $challengeId, $i)
                    && is_array($decoded['sample'] ?? null)
                    && is_string($decoded['sha256'] ?? null)
                    && strlen($decoded['sha256']) === 64) {
                    $out[$i] = $decoded;
                }
            } catch (\Throwable) {
                continue;
            }
        }

        return $out;
    }

    /** Delete all cached sample entries for a challenge immediately after consumption. */
    public function forgetAll(int $userId, string $binding, string $challengeId): void
    {
        if ($userId <= 0 || $binding === '' || $challengeId === '') {
            return;
        }

        for ($i = 0; $i < FaceAttendanceChallenge::FRAME_COUNT; $i++) {
            Cache::forget($this->key($userId, $binding, $challengeId, $i));
        }
    }

    private function key(int $userId, string $binding, string $challengeId, int $index): string
    {
        $secret = (string) config('app.key');
        $raw = $userId . '|' . $binding . '|' . $challengeId . '|' . $index;
        $mac = $secret !== '' ? hash_hmac('sha256', $raw, $secret) : hash('sha256', $raw);

        return self::CACHE_PREFIX . $mac;
    }
}
