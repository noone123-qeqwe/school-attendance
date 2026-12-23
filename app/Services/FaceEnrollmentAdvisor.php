<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;

/**
 * Notices when live faces repeatedly fail to match the saved enrollment, which can mean
 * the person's look has changed. It only suggests re-registering. It never changes the
 * enrollment, the match decision, or the attempt limits.
 */
class FaceEnrollmentAdvisor
{
    public const SUGGEST_AFTER = 3;
    private const WINDOW_SECONDS = 14 * 86400;

    public function __construct(private FaceReferenceEmbeddingCache $references)
    {
    }

    /** Count a check that passed liveness but not identity. Returns whether to suggest an update. */
    public function recordMismatch(int $userId, string $enrollmentVersion): bool
    {
        $key = $this->key($userId, $enrollmentVersion);
        Cache::add($key, 0, self::WINDOW_SECONDS);

        return (int) Cache::increment($key) >= self::SUGGEST_AFTER;
    }

    public function recordMatch(int $userId, string $enrollmentVersion): void
    {
        Cache::forget($this->key($userId, $enrollmentVersion));
    }

    /**
     * Same advice for FaceTec and AWS sessions. The provider reports a face mismatch only
     * after its own liveness check has passed, so other failures must never be sent here.
     */
    public function recordProviderResult(int $userId, bool $matched): bool
    {
        $version = $this->references->metadata($userId, true)['version'] ?? null;
        if ($version === null) {
            return false;
        }
        if ($matched) {
            $this->recordMatch($userId, $version);
            return false;
        }

        return $this->recordMismatch($userId, $version);
    }

    /** A new enrollment has a new version, so the suggestion ends when the face is updated. */
    public function updateSuggested(int $userId): bool
    {
        $version = $this->references->metadata($userId, true)['version'] ?? null;

        return $version !== null && (int) Cache::get($this->key($userId, $version), 0) >= self::SUGGEST_AFTER;
    }

    private function key(int $userId, string $version): string
    {
        return 'face_identity_misses:' . $userId . ':' . substr(hash('sha256', $version), 0, 24);
    }
}
