<?php

namespace App\Services;

use App\Models\FaceBiometricEnrollment;
use App\Models\User;

class LiveProfileFaceMatcher
{
    public function compare(User $user, ?string $liveFrame): array
    {
        return $this->compareFrameSet($user, [$liveFrame], false);
    }

    /** Compare two or three controlled camera samples against the encrypted enrollment. */
    public function compareFrames(User $user, array $liveFrames): array
    {
        if (count($liveFrames) < 2 || count($liveFrames) > 3) {
            return $this->failure('INCOMPLETE_MULTI_FRAME_CAPTURE');
        }

        return $this->compareFrameSet($user, $liveFrames, true);
    }

    public function attendanceReady(): bool
    {
        $threshold = filter_var(config('face_match.attendance_pad_threshold'), FILTER_VALIDATE_FLOAT);
        return $threshold !== false && is_finite($threshold) && $threshold > 0.5 && $threshold <= 1
            && is_readable(config('face_match.attendance_pad_model'))
            && is_readable(config('face_match.detector_model'))
            && is_readable(config('face_match.recognizer_model'));
    }

    /**
     * MN3 checks everyone. Listed accounts are checked by the MiniFASNet pair instead, at the same limit.
     * If a listed account's models are missing, MN3 still checks it.
     *
     * Registration uses this too, so a face that signs in can also be registered.
     *
     * @return array<string, mixed>
     */
    public static function padPayload(User $user): array
    {
        $payload = [
            'pad_model' => (string) config('face_match.attendance_pad_model'),
            'pad_threshold' => (float) config('face_match.attendance_pad_threshold'),
        ];
        $ids = array_map('trim', explode(',', (string) config('face_match.context_pad_user_ids')));
        $models = (array) config('face_match.context_pad_models');
        $listed = in_array('*', $ids, true) || in_array((string) $user->getKey(), $ids, true);
        if ($listed && self::contextModelsReadable($models)) {
            $payload['pad_context_models'] = $models;
        }

        return $payload;
    }

    /** @param array<mixed> $models */
    public static function contextModelsReadable(array $models): bool
    {
        return $models !== []
            && array_filter($models, static fn ($path): bool => !is_string($path) || !is_readable($path)) === [];
    }

    public function verifyAttendance(User $user, array $frames, array $poses): array
    {
        if (count($frames) !== FaceAttendanceChallenge::FRAME_COUNT || $poses !== array_fill(0, FaceAttendanceChallenge::FRAME_COUNT, 'front')) {
            return $this->failure('INCOMPLETE_MULTI_FRAME_CAPTURE');
        }
        if (!$this->attendanceReady()) {
            return $this->failure('MATCHER_UNAVAILABLE');
        }

        return $this->compareFrameSet($user, $frames, true, $poses);
    }

    /**
     * Check the head turns asked for on an unrecognized device. Returns null when they pass.
     *
     * @param list<string> $turns
     * @return array<string, mixed>|null
     */
    public function rejectHeadTurns(User $user, mixed $frames, array $turns): ?array
    {
        $groups = is_array($frames) ? ($frames['turns'] ?? null) : null;
        if (!is_array($groups) || !array_is_list($groups) || count($groups) !== count($turns) || !isset($frames['front'])) {
            return $this->failure('HEAD_TURN_REQUIRED');
        }
        foreach ($groups as $group) {
            if (!is_array($group) || !array_is_list($group) || $group === [] || count($group) > FaceAttendanceChallenge::TURN_PICTURES) {
                return $this->failure('HEAD_TURN_REQUIRED');
            }
        }
        if (!$this->attendanceReady()) {
            return $this->failure('MATCHER_UNAVAILABLE');
        }
        $images = $hashes = [];
        foreach ([$frames['front'], ...array_merge(...$groups)] as $frame) {
            $decoded = $this->decodeLiveFrame(is_string($frame) ? $frame : null);
            if ($decoded === null) {
                return $this->failure('INVALID_LIVE_FRAME');
            }
            $images[] = $decoded['b64'];
            $hashes[] = hash('sha256', $decoded['bytes']);
        }
        if (!app(FaceEvidenceGuard::class)->claim((int) $user->id, $hashes)) {
            return $this->failure('LIVENESS_FAILED');
        }

        $cache = app(FaceReferenceEmbeddingCache::class);
        $meta = $cache->metadata((int) $user->id, true);
        if ($meta === null) {
            return $this->failure('NO_PROFILE_PHOTO');
        }
        $payload = [
            'mode' => 'head_turns',
            'turns' => $turns,
            'front_b64' => array_shift($images),
            'turns_b64' => array_map(static function (array $group) use (&$images): array {
                return array_splice($images, 0, count($group));
            }, $groups),
            'threshold' => (float) config('face_match.threshold'),
            'detector_model' => (string) config('face_match.detector_model'),
            'recognizer_model' => (string) config('face_match.recognizer_model'),
        ];
        $gallery = $this->resolveCachedOrPersistedEmbeddings((int) $user->id, $meta, true, $cache);
        if ($gallery !== null) {
            $payload['reference_embeddings'] = $gallery['embeddings'];
        } else {
            $references = app(ProfileFacePhotoService::class)->cameraReferences($user);
            if ($references === []) {
                return $this->failure('NO_PROFILE_PHOTO');
            }
            $payload['references_b64'] = array_map('base64_encode', $references);
        }

        try {
            $result = app(FaceMatcherProcess::class)->run($payload, 18);
        } catch (\Throwable) {
            $result = null;
        }
        // Numbers only, to check the limits before more accounts are added.
        try {
            activity('face-head-turn')->causedBy($user)->withProperties([
                'turns' => $turns,
                'code' => $result['code'] ?? null,
                'shifts' => $result['shifts'] ?? null,
                'matches' => $result['matches'] ?? null,
            ])->log('Head turn check');
        } catch (\Throwable $e) {
            report($e);
        }
        if (($result['ok'] ?? null) === true && ($result['code'] ?? null) === 'HEAD_TURNS_PASSED') {
            return null;
        }
        $code = (string) ($result['code'] ?? 'MATCHER_UNAVAILABLE');
        if (str_starts_with($code, 'PROFILE_')) {
            return $this->failure($code);
        }

        return $this->failure(match ($code) {
            'BIOMETRIC_MISMATCH', 'MATCHER_TIMEOUT', 'MATCHER_UNAVAILABLE', 'LIVENESS_FAILED', 'LIVE_MULTIPLE_FACES' => $code,
            default => 'HEAD_TURN_FAILED',
        });
    }

    /**
     * Extract compact descriptors for a progressive chunk. The complete
     * sequence is checked together on the final request.
     *
     * @param array<int, string> $rawFramesByIndex
     * @param list<string> $poses
     * @return array<string, mixed>
     */
    public function extractAttendanceChunk(User $user, array $rawFramesByIndex, array $poses): array
    {
        if ($poses !== array_fill(0, FaceAttendanceChallenge::FRAME_COUNT, 'front')
            || !$this->attendanceReady() || $rawFramesByIndex === [] || count($rawFramesByIndex) > 3) {
            return ['ok' => false, 'code' => 'MATCHER_UNAVAILABLE', 'message' => $this->message('MATCHER_UNAVAILABLE')];
        }

        $framesB64 = [];
        $hashes = [];
        foreach ($rawFramesByIndex as $idx => $uri) {
            if (!is_int($idx) || $idx < 0 || $idx >= FaceAttendanceChallenge::FRAME_COUNT) {
                return ['ok' => false, 'code' => 'INVALID_LIVE_FRAME', 'message' => $this->message('INVALID_LIVE_FRAME')];
            }
            $decoded = $this->decodeLiveFrame($uri);
            if ($decoded === null) {
                return ['ok' => false, 'code' => 'INVALID_LIVE_FRAME', 'message' => $this->message('INVALID_LIVE_FRAME')];
            }
            $framesB64[(string) $idx] = $decoded['b64'];
            $hashes[$idx] = hash('sha256', $decoded['bytes']);
        }

        $payload = [
            'mode' => 'extract_samples',
            'threshold' => (float) config('face_match.threshold'),
            'detector_model' => (string) config('face_match.detector_model'),
            'recognizer_model' => (string) config('face_match.recognizer_model'),
            'poses' => array_values($poses),
            'frames_by_index' => $framesB64,
        ] + self::padPayload($user);

        $result = app(FaceMatcherProcess::class)->run($payload, 18);
        if (!is_array($result)) {
            return ['ok' => false, 'code' => 'MATCHER_UNAVAILABLE', 'message' => $this->message('MATCHER_UNAVAILABLE')];
        }
        if (($result['ok'] ?? false) === true && is_array($result['samples'] ?? null)) {
            return ['ok' => true, 'samples' => $result['samples'], 'hashes' => $hashes];
        }

        $code = (string) ($result['code'] ?? 'MATCHER_UNAVAILABLE');
        return ['ok' => false, 'code' => $code, 'message' => $this->message($code)];
    }

    /**
     * Verify a frontal attendance/login challenge combining already-extracted
     * server-cached samples with the remaining raw frames sent at completion.
     *
     * @param array<int, string> $rawFramesByIndex
     * @param array<int, array{sample: array<string, mixed>, sha256: string}> $cachedSamples
     * @param list<string> $poses
     */
    public function verifyAttendanceChunked(User $user, array $rawFramesByIndex, array $cachedSamples, array $poses): array
    {
        if ($poses !== array_fill(0, FaceAttendanceChallenge::FRAME_COUNT, 'front')) {
            return $this->failure('INCOMPLETE_MULTI_FRAME_CAPTURE');
        }
        if (!$this->attendanceReady()) {
            return $this->failure('MATCHER_UNAVAILABLE');
        }

        $embeddingCache = app(FaceReferenceEmbeddingCache::class);
        $meta = $embeddingCache->metadata((int) $user->id, true);
        if ($meta === null) {
            return $this->failure('NO_PROFILE_PHOTO');
        }
        $gallery = $this->resolveCachedOrPersistedEmbeddings((int) $user->id, $meta, true, $embeddingCache);
        $cachedEmbeddings = $gallery['embeddings'] ?? null;
        $references = [];
        if ($cachedEmbeddings === null) {
            $references = app(ProfileFacePhotoService::class)->cameraReferences($user);
            if ($references === []) {
                return $this->failure('NO_PROFILE_PHOTO');
            }
        }

        $framesB64 = [];
        $precomputed = [];
        $frameHashes = [];
        for ($i = 0; $i < FaceAttendanceChallenge::FRAME_COUNT; $i++) {
            if (array_key_exists($i, $rawFramesByIndex)) {
                $decoded = $this->decodeLiveFrame($rawFramesByIndex[$i]);
                if ($decoded === null) {
                    return $this->failure('INVALID_LIVE_FRAME');
                }
                $framesB64[(string) $i] = $decoded['b64'];
                $frameHashes[] = hash('sha256', $decoded['bytes']);
            } elseif (isset($cachedSamples[$i])) {
                $precomputed[(string) $i] = $cachedSamples[$i]['sample'];
                $frameHashes[] = $cachedSamples[$i]['sha256'];
            } else {
                return $this->failure('INCOMPLETE_MULTI_FRAME_CAPTURE');
            }
        }

        if (!app(FaceEvidenceGuard::class)->claim((int) $user->id, $frameHashes)) {
            return $this->failure('LIVENESS_FAILED');
        }

        $threshold = filter_var(config('face_match.threshold'), FILTER_VALIDATE_FLOAT);
        if ($threshold === false || !is_finite((float) $threshold) || $threshold <= 0 || $threshold > 1) {
            return $this->failure('MATCHER_UNAVAILABLE');
        }

        try {
            $payload = [
                'mode' => 'attendance',
                'detector_model' => (string) config('face_match.detector_model'),
                'recognizer_model' => (string) config('face_match.recognizer_model'),
                'threshold' => (float) $threshold,
                'poses' => array_values($poses),
                'frames_by_index' => $framesB64,
                'precomputed_samples' => $precomputed,
            ] + self::padPayload($user) + app(FaceTwinService::class)->matcherPayload((int) $user->id);
            if ($cachedEmbeddings !== null) {
                $payload['reference_embeddings'] = $cachedEmbeddings;
                $payload['enrolled_reference_count'] = $gallery['enrolled'];
            } else {
                $payload['references_b64'] = array_map('base64_encode', $references);
                $payload['emit_reference_embeddings'] = true;
            }

            $result = app(FaceMatcherProcess::class)->run($payload, 25);
            return $this->interpretMatcherResult(
                $result,
                (float) $threshold,
                true,
                $poses,
                $frameHashes,
                $cachedEmbeddings === null ? $meta : null,
                $embeddingCache,
                (int) $user->id,
                $meta,
                $gallery
            );
        } catch (\Throwable) {
            return $this->failure('MATCHER_UNAVAILABLE');
        }
    }

    private function compareFrameSet(User $user, array $liveFrames, bool $requireConsistency, ?array $poses = null): array
    {
        $cameraOnly = $poses !== null;
        $embeddingCache = app(FaceReferenceEmbeddingCache::class);
        $meta = $embeddingCache->metadata((int) $user->id, $cameraOnly);
        $cacheEligible = $meta !== null && (
            $cameraOnly
            || $meta['source_path'] === 'camera-face-enrollment'
            || hash_equals($meta['source_path'], (string) $user->profile_image)
        );
        $gallery = $this->resolveCachedOrPersistedEmbeddings((int) $user->id, $meta, $cacheEligible, $embeddingCache);
        $cachedEmbeddings = $gallery['embeddings'] ?? null;
        $references = [];

        if ($cachedEmbeddings === null) {
            if ($cameraOnly && $meta === null) {
                return $this->failure('NO_PROFILE_PHOTO');
            }
            $photos = app(ProfileFacePhotoService::class);
            $references = $cameraOnly ? $photos->cameraReferences($user) : $photos->referenceImages($user);
            if ($references === []) {
                return $this->failure('NO_PROFILE_PHOTO');
            }
            if (!$cameraOnly && !$cacheEligible) {
                $meta = $embeddingCache->metadata((int) $user->id, false);
                $cacheEligible = $meta !== null && (
                    $meta['source_path'] === 'camera-face-enrollment'
                    || hash_equals($meta['source_path'], (string) $user->profile_image)
                );
            }
        }

        $liveBytes = [];
        $liveBase64 = [];
        foreach ($liveFrames as $frame) {
            $decoded = $this->decodeLiveFrame($frame);
            if ($decoded === null) {
                return $this->failure('INVALID_LIVE_FRAME');
            }
            $liveBytes[] = $decoded['bytes'];
            $liveBase64[] = $decoded['b64'];
        }
        $frameHashes = array_map(static fn (string $bytes): string => hash('sha256', $bytes), $liveBytes);
        if ($cameraOnly && !app(FaceEvidenceGuard::class)->claim((int) $user->id, $frameHashes)) {
            return $this->failure('LIVENESS_FAILED');
        }

        $threshold = filter_var(config('face_match.threshold'), FILTER_VALIDATE_FLOAT);
        if ($threshold === false || !is_finite((float) $threshold) || $threshold <= 0 || $threshold > 1) {
            return $this->failure('MATCHER_UNAVAILABLE');
        }

        try {
            $payload = [
                'mode' => $cameraOnly ? 'attendance' : 'compare',
                'detector_model' => (string) config('face_match.detector_model'),
                'recognizer_model' => (string) config('face_match.recognizer_model'),
                'threshold' => (float) $threshold,
                'frames_b64' => $liveBase64,
            ];
            if ($cameraOnly) {
                $payload['poses'] = array_values($poses);
                $payload += self::padPayload($user) + app(FaceTwinService::class)->matcherPayload((int) $user->id);
            }
            if ($cachedEmbeddings !== null) {
                $payload['reference_embeddings'] = $cachedEmbeddings;
                $payload['enrolled_reference_count'] = $gallery['enrolled'];
            } else {
                $payload['references_b64'] = array_map('base64_encode', $references);
                if ($cacheEligible) {
                    $payload['emit_reference_embeddings'] = true;
                }
            }

            $result = app(FaceMatcherProcess::class)->run($payload, 25);
            return $this->interpretMatcherResult(
                $result,
                (float) $threshold,
                $requireConsistency,
                $poses,
                $frameHashes,
                ($cachedEmbeddings === null && $cacheEligible) ? $meta : null,
                $embeddingCache,
                (int) $user->id,
                $cacheEligible ? $meta : null,
                $gallery
            );
        } catch (\Throwable) {
            return $this->failure('MATCHER_UNAVAILABLE');
        }
    }

    /**
     * Resolve cached embeddings or fall back to a version-matched encrypted enrollment template.
     *
     * @param array{user_id: int, source_path: string, version: string}|null $meta
     * @return array{embeddings: list<string>, enrolled: int}|null
     */
    private function resolveCachedOrPersistedEmbeddings(
        int $userId,
        ?array $meta,
        bool $cacheEligible,
        FaceReferenceEmbeddingCache $embeddingCache
    ): ?array {
        if (!$cacheEligible || $meta === null) {
            return null;
        }

        $cached = $embeddingCache->gallery($userId, $meta['version']);
        if ($cached !== null) {
            return $cached;
        }

        $ciphertext = FaceBiometricEnrollment::query()
            ->whereKey($userId)
            ->where('status', 'enrolled')
            ->whereNull('revoked_at')
            ->value('template_ciphertext');

        $persisted = $embeddingCache->decryptTemplate(is_string($ciphertext) ? $ciphertext : null, $meta['version'], $userId);
        if ($persisted !== null) {
            $embeddingCache->put($userId, $meta['version'], $persisted);
            return ['embeddings' => $persisted, 'enrolled' => count($persisted)];
        }

        return null;
    }

    /**
     * @param array<string, mixed>|null $result
     * @param list<string>|null $poses
     * @param list<string> $frameHashes
     * @param array{version: string}|null $cacheMetaToPopulate
     * @param array{version: string}|null $activeMeta
     * @param array{embeddings: list<string>, enrolled: int}|null $activeGallery
     */
    private function interpretMatcherResult(
        ?array $result,
        float $threshold,
        bool $requireConsistency,
        ?array $poses,
        array $frameHashes,
        ?array $cacheMetaToPopulate,
        FaceReferenceEmbeddingCache $embeddingCache,
        int $userId,
        ?array $activeMeta = null,
        ?array $activeGallery = null
    ): array {
        if (!is_array($result) || !is_bool($result['match'] ?? null)) {
            return $this->failure('MATCHER_UNAVAILABLE');
        }
        if (($result['code'] ?? null) === 'MATCHER_TIMEOUT') {
            return $this->failure('MATCHER_TIMEOUT');
        }

        if ($cacheMetaToPopulate !== null && is_array($result['computed_reference_embeddings'] ?? null)) {
            $embeddingCache->put($userId, $cacheMetaToPopulate['version'], $result['computed_reference_embeddings']);
        }

        $similarity = $result['similarity'] ?? null;
        if (!is_numeric($similarity) || !is_finite((float) $similarity) ||
            (float) $similarity < -1 || (float) $similarity > 1) {
            return $this->failure('MATCHER_UNAVAILABLE');
        }

        $code = (string) ($result['code'] ?? 'MATCHER_UNAVAILABLE');
        $allowedCodes = [
            'MATCH', 'BIOMETRIC_MISMATCH', 'PROFILE_IMAGE_UNREADABLE',
            'PROFILE_IMAGE_QUALITY', 'PROFILE_FACE_NOT_FOUND',
            'PROFILE_MULTIPLE_FACES', 'PROFILE_FACE_TOO_SMALL',
            'PROFILE_IMAGE_BLURRY', 'PROFILE_FACE_OBSTRUCTED', 'PROFILE_FACE_POSITION',
            'LIVE_IMAGE_UNREADABLE',
            'LIVE_IMAGE_QUALITY', 'LIVE_FACE_NOT_FOUND',
            'LIVE_MULTIPLE_FACES', 'LIVE_FACE_TOO_SMALL',
            'LIVE_IMAGE_BLURRY', 'LIVE_FRAME_INCONSISTENT', 'LIVE_FACE_TOO_CLOSE', 'LIVE_FACE_OBSTRUCTED',
            'LIVE_FACE_GLARE', 'PROFILE_FACE_GLARE',
            'LIVE_IMAGE_LIGHTING', 'LIVE_FACE_POSITION', 'LIVE_POSE_MISMATCH',
            'LIVENESS_FAILED', 'LIVENESS_UNCERTAIN', 'LIVENESS_MOTION_INSUFFICIENT', 'IDENTITY_UNCERTAIN',
            'INCOMPLETE_MULTI_FRAME_CAPTURE', 'MATCHER_TIMEOUT',
        ];
        if (!in_array($code, $allowedCodes, true)) {
            return $this->failure('MATCHER_UNAVAILABLE');
        }

        $similarity = (float) $similarity;
        $frameConsistent = ($result['frame_consistent'] ?? ($poses === null)) === true;
        $livenessPassed = $poses !== null && ($result['liveness_passed'] ?? null) === true
            && ($result['frame_count'] ?? null) === FaceAttendanceChallenge::FRAME_COUNT;
        $cutoff = min(1.0, $threshold + 0.025);
        $match = $result['match'] && $code === 'MATCH' && $similarity >= $cutoff
            && (!$requireConsistency || $frameConsistent) && ($poses === null || $livenessPassed);
        if ($code === 'MATCH' && !$match) {
            $code = ($similarity >= $threshold && (!$requireConsistency || $frameConsistent) && ($poses === null || $livenessPassed))
                ? 'IDENTITY_UNCERTAIN'
                : 'BIOMETRIC_MISMATCH';
        }

        if ($match && !app(FaceTwinService::class)->isClearlyThisPerson($userId, $result)) {
            $match = false;
            $code = 'TWIN_UNCERTAIN';
        }

        if ($match && $livenessPassed && $activeMeta !== null && is_string($result['adaptive_live_embedding'] ?? null)) {
            $baseEmbeddings = $activeGallery['embeddings']
                ?? (is_array($result['computed_reference_embeddings'] ?? null) ? $result['computed_reference_embeddings'] : null);
            if (is_array($baseEmbeddings)) {
                $embeddingCache->refreshAuxiliaryEmbedding(
                    $userId,
                    $activeMeta['version'],
                    $baseEmbeddings,
                    $result['adaptive_live_embedding'],
                    $activeGallery['enrolled'] ?? count($baseEmbeddings)
                );
            }
        }

        // Only a check that proved a live face can say anything about a changed appearance.
        $suggestUpdate = false;
        if ($livenessPassed && $activeMeta !== null) {
            $advisor = app(FaceEnrollmentAdvisor::class);
            if ($match) {
                $advisor->recordMatch($userId, $activeMeta['version']);
            } elseif (in_array($code, ['BIOMETRIC_MISMATCH', 'IDENTITY_UNCERTAIN'], true)) {
                $suggestUpdate = $advisor->recordMismatch($userId, $activeMeta['version']);
            }
        }

        return [
            'match' => $match,
            'code' => $code,
            'enrollment_update_suggested' => $suggestUpdate,
            'similarity' => $similarity,
            'method' => 'opencv_yunet_sface',
            'frame_count' => count($frameHashes),
            'liveness_passed' => $livenessPassed,
            // Identical samples are recorded only as a diagnostic; they are not proof of spoofing.
            'frames_identical' => count(array_unique($frameHashes)) === 1,
            'message' => $this->message($suggestUpdate ? 'ENROLLMENT_UPDATE_SUGGESTED' : $code),
        ];
    }

    /** @return array{bytes: string, b64: string}|null */
    private function decodeLiveFrame(?string $frame): ?array
    {
        if (!is_string($frame) || strlen($frame) > 4 * 1024 * 1024) {
            return null;
        }

        $prefix = null;
        foreach (['data:image/jpeg;base64,', 'data:image/png;base64,', 'data:image/webp;base64,'] as $candidate) {
            if (str_starts_with($frame, $candidate)) {
                $prefix = $candidate;
                break;
            }
        }
        if ($prefix === null) {
            return null;
        }

        $b64 = substr($frame, strlen($prefix));
        if ($b64 === '' || strspn($b64, 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789+/=') !== strlen($b64)) {
            return null;
        }

        $bytes = base64_decode($b64, true);
        if (!is_string($bytes) || strlen($bytes) < 1024 || strlen($bytes) > 2 * 1024 * 1024) {
            return null;
        }
        if (str_starts_with($bytes, "\xFF\xD8") && !str_contains(substr($bytes, -min(2048, strlen($bytes))), "\xFF\xD9")) {
            return null;
        }

        $size = @getimagesizefromstring($bytes);
        if (!is_array($size) || !in_array($size['mime'], ['image/jpeg', 'image/png', 'image/webp'], true)
            || min($size[0], $size[1]) < 100 || max($size[0], $size[1]) > 2000) {
            return null;
        }

        return ['bytes' => $bytes, 'b64' => $b64];
    }

    private function failure(string $code): array
    {
        return [
            'match' => false,
            'code' => $code,
            'similarity' => 0.0,
            'method' => 'opencv_yunet_sface',
            'liveness_passed' => false,
            'message' => $this->message($code),
        ];
    }

    public function message(string $code): string
    {
        return match ($code) {
            'MATCH' => 'Face samples matched your registered face profile.',
            'NO_PROFILE_PHOTO', 'PROFILE_IMAGE_UNREADABLE', 'PROFILE_FACE_NOT_FOUND' =>
                'Your face profile is unavailable or has no clear face. Register your face again in Settings > Biometrics > Face registration.',
            'PROFILE_MULTIPLE_FACES', 'PROFILE_FACE_TOO_SMALL', 'PROFILE_IMAGE_BLURRY', 'PROFILE_IMAGE_QUALITY',
            'PROFILE_FACE_OBSTRUCTED', 'PROFILE_FACE_POSITION' =>
                'Your face profile needs clear camera captures. Register your face again in Settings > Biometrics > Face registration.',
            'LIVE_FACE_NOT_FOUND' => 'Show your face to the camera and look straight at it.',
            'LIVE_FACE_TOO_SMALL' => 'Move closer to the camera and try again.',
            'LIVE_FACE_TOO_CLOSE' => 'Move slightly farther away so your whole face is visible.',
            'LIVE_FACE_OBSTRUCTED' => 'Keep both eyes, your nose and mouth visible. Check for glare.',
            'LIVE_FACE_GLARE', 'PROFILE_FACE_GLARE' => 'Reduce glare on your glasses or face. Tilt your chin slightly down or turn away from direct light, then retry.',
            'LIVE_IMAGE_BLURRY' => 'Keep the phone steady while the camera focuses.',
            'LIVE_IMAGE_QUALITY' => 'Clean the lens and use even light, then try again.',
            'LIVE_MULTIPLE_FACES' => 'Only one person can be in the camera frame. Please try again.',
            'LIVE_FRAME_INCONSISTENT' => 'Your face moved between the camera samples. Keep your face steady and retry.',
            'LIVE_IMAGE_LIGHTING' => 'Use even light from the front. Avoid bright lights behind you and try again.',
            'LIVE_FACE_POSITION' => 'Keep your face in the middle of the picture and try again.',
            'LIVE_POSE_MISMATCH' => 'Look straight at the camera with your face centered and your head level.',
            'LIVENESS_FAILED' => 'Liveness could not be verified. Use the live camera, device verification, or ask your teacher for help.',
            'IDENTITY_UNCERTAIN' => 'The face match was unclear. Try again in even light or ask your teacher for help.',
            'TWIN_UNCERTAIN' => 'We could not tell you apart from your twin. Try again in even light, or use your fingerprint or password.',
            'TWIN_PHONE_REQUIRED' => 'You have a confirmed twin, so your face only works on your own linked phone. Use that phone, or your password or fingerprint, or ask your teacher for help.',
            'LIVENESS_UNCERTAIN' =>
                'The camera picture was not clear enough to confirm a live person. Hold the camera about an arm\'s length away, face an even light and retry.',
            'LIVENESS_MOTION_INSUFFICIENT' =>
                'Subtle live movement is needed to confirm presence. Look at the camera and blink naturally or gently nod while retrying.',
            'ENROLLMENT_UPDATE_SUGGESTED' => 'Your face still does not match your saved face. If your look has changed, use your password and update it in Settings > Biometrics > Face registration.',
            'HEAD_TURN_FAILED' => 'We could not confirm your head turns. Turn your head toward each arrow without leaving the picture, then try again.',
            'HEAD_TURN_REQUIRED' => 'This device also needs a short head turn check. Refresh the page and try again.',
            'MATCHER_TIMEOUT' => 'Connection timed out while verifying your scan — please retry.',
            'INCOMPLETE_MULTI_FRAME_CAPTURE' => 'The camera capture was incomplete. Please retry the face check.',
            'INVALID_LIVE_FRAME', 'LIVE_IMAGE_UNREADABLE' => 'The camera frame could not be read. Please retry the camera scan.',
            'BIOMETRIC_MISMATCH' => 'Your face samples did not match your registered face profile. Please try again in good lighting.',
            default => 'Face matching is temporarily unavailable. Please use your registered fingerprint or ask your teacher for help.',
        };
    }
}
