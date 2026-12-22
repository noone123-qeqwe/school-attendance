<?php

namespace App\Services;

use App\Models\ProfileFacePhoto;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;

/**
 * Caches encrypted SFace float32[128] reference embeddings keyed to the exact
 * enrolled ProfileFacePhoto row metadata and active YuNet/SFace model files.
 *
 * Raw embeddings are never stored in plaintext or exposed to clients. Any
 * re-enrollment, photo deletion, or model update invalidates the cached entry.
 */
class FaceReferenceEmbeddingCache
{
    private const CACHE_PREFIX = 'face_ref_emb:v1:';
    private const FORMAT_VERSION = 'sface-f32le-v1';
    private const EXPECTED_BYTE_LENGTH = 128 * 4;
    private const MAX_VIEWS = 3;

    /**
     * Fetch lightweight metadata for a user's stored profile face photo without
     * transferring the multi-hundred-KB encrypted image payload over the DB link.
     *
     * @return array{user_id: int, source_path: string, version: string}|null
     */
    public function metadata(int $userId, bool $cameraOnly = false): ?array
    {
        if ($userId <= 0) {
            return null;
        }

        $query = ProfileFacePhoto::query()
            ->whereKey($userId)
            ->select(['user_id', 'source_path', 'updated_at']);

        if ($cameraOnly) {
            $query->where('source_path', 'camera-face-enrollment');
        }

        $row = $query->first();
        if (!$row) {
            return null;
        }

        return [
            'user_id' => $userId,
            'source_path' => (string) $row->source_path,
            'version' => $this->versionStamp(
                $userId,
                (string) $row->source_path,
                $row->updated_at ? $row->updated_at->format('Y-m-d H:i:s.u') : '',
                $this->modelFingerprint()
            ),
        ];
    }

    /**
     * Return cached base64-encoded float32[128] embeddings when the version stamp matches.
     *
     * @return list<string>|null
     */
    public function get(int $userId, string $version): ?array
    {
        if ($this->ttl() <= 0 || $userId <= 0 || $version === '') {
            return null;
        }

        $entry = Cache::get($this->key($userId));
        if (!is_array($entry)
            || !is_string($entry['version'] ?? null)
            || !is_string($entry['ciphertext'] ?? null)
            || !hash_equals($version, $entry['version'])) {
            return null;
        }

        try {
            $decoded = json_decode(Crypt::decryptString($entry['ciphertext']), true, 8, JSON_THROW_ON_ERROR);
        } catch (\Throwable) {
            $this->forget($userId);
            return null;
        }

        if (!is_array($decoded)
            || ($decoded['format'] ?? null) !== self::FORMAT_VERSION
            || ($decoded['version'] ?? null) !== $version
            || ($decoded['user_id'] ?? null) !== $userId
            || !is_array($decoded['embeddings'] ?? null)) {
            $this->forget($userId);
            return null;
        }

        return $this->sanitizeEmbeddings($decoded['embeddings']);
    }

    /**
     * Encrypt and store validated SFace reference embeddings for a user.
     *
     * @param array<int, mixed> $embeddings
     */
    public function put(int $userId, string $version, array $embeddings): void
    {
        $ttl = $this->ttl();
        if ($ttl <= 0 || $userId <= 0 || $version === '') {
            return;
        }

        $clean = $this->sanitizeEmbeddings($embeddings);
        if ($clean === null) {
            return;
        }

        try {
            $ciphertext = Crypt::encryptString(json_encode([
                'format' => self::FORMAT_VERSION,
                'version' => $version,
                'user_id' => $userId,
                'embeddings' => $clean,
            ], JSON_THROW_ON_ERROR));

            Cache::put($this->key($userId), [
                'version' => $version,
                'ciphertext' => $ciphertext,
            ], $ttl);
        } catch (\Throwable) {
            // Never fail verification if the optional embedding cache cannot be written.
        }
    }

    /**
     * Encrypt validated SFace embeddings for durable database storage tied to the enrollment version.
     *
     * @param array<int, mixed> $embeddings
     */
    public function encryptTemplate(string $version, int $userId, array $embeddings): ?string
    {
        if ($userId <= 0 || $version === '') {
            return null;
        }

        $clean = $this->sanitizeEmbeddings($embeddings);
        if ($clean === null) {
            return null;
        }

        try {
            return Crypt::encryptString(json_encode([
                'format' => self::FORMAT_VERSION,
                'version' => $version,
                'user_id' => $userId,
                'embeddings' => $clean,
            ], JSON_THROW_ON_ERROR));
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Decrypt durably stored embeddings when their format, user binding, and version match.
     *
     * @return list<string>|null
     */
    public function decryptTemplate(?string $ciphertext, string $expectedVersion, int $userId): ?array
    {
        if (!is_string($ciphertext) || $ciphertext === '' || $expectedVersion === '' || $userId <= 0) {
            return null;
        }

        try {
            $decoded = json_decode(Crypt::decryptString($ciphertext), true, 8, JSON_THROW_ON_ERROR);
        } catch (\Throwable) {
            return null;
        }

        if (!is_array($decoded)
            || ($decoded['format'] ?? null) !== self::FORMAT_VERSION
            || !is_string($decoded['version'] ?? null)
            || !hash_equals($expectedVersion, $decoded['version'])
            || ($decoded['user_id'] ?? null) !== $userId
            || !is_array($decoded['embeddings'] ?? null)) {
            return null;
        }

        return $this->sanitizeEmbeddings($decoded['embeddings']);
    }

    /**
     * Refresh the auxiliary gallery slot with a high-confidence liveness-verified live embedding
     * while permanently keeping original enrolled anchor slots pinned against gradual drift.
     *
     * @param array<int, mixed> $existingEmbeddings
     * @return list<string>|null
     */
    public function refreshAuxiliaryEmbedding(
        int $userId,
        string $version,
        array $existingEmbeddings,
        string $adaptiveEmbedding
    ): ?array {
        if ($userId <= 0 || $version === '') {
            return null;
        }

        $cleanExisting = $this->sanitizeEmbeddings($existingEmbeddings);
        $cleanNew = $this->sanitizeEmbeddings([$adaptiveEmbedding]);
        if ($cleanExisting === null || $cleanNew === null) {
            return null;
        }

        $updated = count($cleanExisting) === 1
            ? [$cleanExisting[0], $cleanNew[0]]
            : [$cleanExisting[0], $cleanExisting[1], $cleanNew[0]];

        $this->put($userId, $version, $updated);

        return $updated;
    }

    public function forget(int $userId): void
    {
        if ($userId > 0) {
            Cache::forget($this->key($userId));
        }
    }

    /** @return list<string>|null */
    public function sanitizeEmbeddings(array $embeddings): ?array
    {
        if ($embeddings === [] || count($embeddings) > self::MAX_VIEWS) {
            return null;
        }

        $clean = [];
        foreach ($embeddings as $item) {
            if (!is_string($item) || $item === '' || strlen($item) > 1024) {
                return null;
            }
            $raw = base64_decode($item, true);
            if (!is_string($raw) || strlen($raw) !== self::EXPECTED_BYTE_LENGTH) {
                return null;
            }
            $norm = 0.0;
            foreach (unpack('g*', $raw) as $component) {
                $norm += $component * $component;
            }
            // Match the float32 descriptor norm used by OpenCV, even though
            // PHP accumulates in double precision.
            if (!is_finite($norm) || $norm <= 0 || $norm > 3.4028234663852886e38) {
                return null;
            }
            $clean[] = $item;
        }

        return $clean;
    }

    private function modelFingerprint(): string
    {
        $detector = (string) config('face_match.detector_model', '');
        $recognizer = (string) config('face_match.recognizer_model', '');
        $parts = [self::FORMAT_VERSION, 'norm:inner-gamma-v2'];
        foreach ([$detector, $recognizer] as $path) {
            if ($path !== '') {
                clearstatcache(true, $path);
            }
            $stat = ($path !== '' && is_file($path)) ? @stat($path) : false;
            $parts[] = $path . ':' . ($stat ? ($stat['size'] . ':' . $stat['mtime']) : 'missing');
        }

        return hash('sha256', implode('|', $parts));
    }

    private function versionStamp(int $userId, string $sourcePath, string $updatedAt, string $modelFp): string
    {
        $secret = (string) config('app.key');
        $payload = $userId . '|' . $sourcePath . '|' . $updatedAt . '|' . $modelFp;

        return $secret !== '' ? hash_hmac('sha256', $payload, $secret) : hash('sha256', $payload);
    }

    private function ttl(): int
    {
        return max(0, (int) config('face_match.reference_cache_ttl', 86400));
    }

    private function key(int $userId): string
    {
        return self::CACHE_PREFIX . $userId;
    }
}
