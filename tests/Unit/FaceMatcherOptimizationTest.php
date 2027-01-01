<?php

namespace Tests\Unit;

use App\Models\ProfileFacePhoto;
use App\Models\User;
use App\Services\FaceAttendanceChallenge;
use App\Services\FaceChallengeChunkStore;
use App\Services\FaceMatcherProcess;
use App\Services\FaceReferenceEmbeddingCache;
use App\Services\LiveProfileFaceMatcher;
use App\Services\ProfileFaceEnrollmentService;
use App\Services\ProfileFacePhotoService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class FaceMatcherOptimizationTest extends TestCase
{
    use RefreshDatabase;

    private function makeStudent(string $number = '2026-OPT1'): User
    {
        return User::forceCreate([
            'name' => 'Opt Student',
            'email' => strtolower($number) . '@example.test',
            'student_number' => $number,
            'role' => 'student',
            'is_active' => true,
            'password' => Hash::make('StrongPass#12345'),
        ]);
    }

    private function makeJpeg(int $seed = 1): string
    {
        $img = imagecreatetruecolor(240, 240);
        for ($y = 0; $y < 240; $y++) {
            imageline($img, 0, $y, 239, $y, imagecolorallocate($img, (80 + $y + $seed * 3) % 255, (100 + $y) % 255, 140));
        }
        for ($i = 0; $i < 120; $i++) {
            imagesetpixel($img, ($i * 37 + $seed * 13) % 240, ($i * 53 + $seed * 7) % 240, imagecolorallocate($img, 255, 255, 255));
        }
        ob_start();
        imagejpeg($img, null, 90);
        imagedestroy($img);
        return (string) ob_get_clean();
    }

    private function makeEmbedding(float $seed): string
    {
        $floats = [];
        for ($i = 0; $i < 128; $i++) {
            $floats[] = sin($seed + $i * 0.1);
        }
        return base64_encode(pack('g128', ...$floats));
    }

    public function test_reference_embedding_cache_encrypts_validates_and_invalidates_on_model_events(): void
    {
        $student = $this->makeStudent();
        $cache = app(FaceReferenceEmbeddingCache::class);
        $this->assertNull($cache->metadata((int) $student->id, true));

        $jpeg = $this->makeJpeg(1);
        app(ProfileFacePhotoService::class)->saveCameraViews($student, [
            'front' => $jpeg,
            'left' => $jpeg,
            'right' => $jpeg,
        ]);

        $meta = $cache->metadata((int) $student->id, true);
        $this->assertNotNull($meta);
        $this->assertNull($cache->get((int) $student->id, $meta['version']));

        $embeddings = [$this->makeEmbedding(1.0), $this->makeEmbedding(2.0), $this->makeEmbedding(3.0)];
        $cache->put((int) $student->id, $meta['version'], $embeddings);

        // Raw cache payload must never contain the plaintext embedding string.
        $rawEntry = Cache::get('face_ref_emb:v2:' . $student->id);
        $this->assertIsArray($rawEntry);
        $this->assertStringNotContainsString($embeddings[0], (string) ($rawEntry['ciphertext'] ?? ''));

        $this->assertSame($embeddings, $cache->get((int) $student->id, $meta['version']));
        $this->assertNull($cache->get((int) $student->id, 'wrong-version'));

        $this->assertNull($cache->sanitizeEmbeddings([base64_encode(str_repeat("\0", 512))]));
        $this->assertNull($cache->sanitizeEmbeddings([$this->makeEmbedding(NAN)]));
        $this->assertNull($cache->sanitizeEmbeddings([base64_encode(str_repeat(pack('g', 1.0e30), 128))]));

        // Corrupt / wrong-length embeddings are rejected.
        $cache->put((int) $student->id, $meta['version'], ['not-512-bytes']);
        $this->assertSame($embeddings, $cache->get((int) $student->id, $meta['version']));

        // Saving a replacement photo invalidates cache automatically.
        $jpeg2 = $this->makeJpeg(2);
        app(ProfileFacePhotoService::class)->saveCameraViews($student, [
            'front' => $jpeg2,
            'left' => $jpeg2,
            'right' => $jpeg2,
        ]);
        $this->assertNull(Cache::get('face_ref_emb:v2:' . $student->id));

        // Deleting the row also invalidates cache automatically.
        $meta2 = $cache->metadata((int) $student->id, true);
        $cache->put((int) $student->id, $meta2['version'], $embeddings);
        $this->assertNotNull($cache->get((int) $student->id, $meta2['version']));
        ProfileFacePhoto::find($student->id)?->delete();
        $this->assertNull(Cache::get('face_ref_emb:v2:' . $student->id));
        // Deleting via ProfileFacePhotoService::delete() (mass where->delete) also purges immediately.
        $jpeg3 = $this->makeJpeg(3);
        app(ProfileFacePhotoService::class)->saveCameraViews($student, [
            'front' => $jpeg3,
            'left' => $jpeg3,
            'right' => $jpeg3,
        ]);
        $meta3 = $cache->metadata((int) $student->id, true);
        $cache->put((int) $student->id, $meta3['version'], $embeddings);
        app(ProfileFacePhotoService::class)->delete($student);
        $this->assertNull(Cache::get('face_ref_emb:v2:' . $student->id));
    }

    #[TestWith([2])]
    #[TestWith([4])]
    public function test_chunk_store_and_chunked_attendance_verification_merge_and_enforce_replay(int $cachedCount): void
    {
        $student = $this->makeStudent('2026-OPT3');
        $jpeg = $this->makeJpeg(30);
        app(ProfileFacePhotoService::class)->saveCameraViews($student, [
            'front' => $jpeg,
            'left' => $jpeg,
            'right' => $jpeg,
        ]);

        $dummy = tempnam(sys_get_temp_dir(), 'mdl_');
        file_put_contents($dummy, 'model');
        config([
            'face_match.detector_model' => $dummy,
            'face_match.recognizer_model' => $dummy,
            'face_match.attendance_pad_model' => $dummy,
            'face_match.attendance_pad_threshold' => 0.90,
            'face_match.threshold' => 0.363,
        ]);

        try {
            $store = app(FaceChallengeChunkStore::class);
            $challengeId = str_repeat('b', 64);
            $binding = 'login_face:test-binding';
            $emb = $this->makeEmbedding(5.0);
            $aligned = base64_encode(str_repeat("\x10", 112 * 112));

            for ($i = 0; $i < $cachedCount; $i++) {
                $store->put(
                    (int) $student->id,
                    $binding,
                    $challengeId,
                    $i,
                    ['pose' => [0.0, 0.5], 'box' => [0.5, 0.5, 0.4, 0.5], 'pad_score' => 0.97, 'embedding_b64' => $emb, 'aligned_gray' => $aligned],
                    hash('sha256', 'unique-raw-' . $i),
                    60
                );
            }

            // Different binding cannot read another challenge's chunks.
            $this->assertSame([], $store->peekAll((int) $student->id, 'other-binding', $challengeId));
            $cached = $store->peekAll((int) $student->id, $binding, $challengeId);
            $this->assertCount($cachedCount, $cached);

            $captured = null;
            $this->mock(FaceMatcherProcess::class, function (MockInterface $mock) use (&$captured): void {
                $mock->shouldReceive('run')->once()->andReturnUsing(function (array $payload) use (&$captured): array {
                    $captured = $payload;
                    return [
                        'match' => true,
                        'code' => 'MATCH',
                        'similarity' => 0.81,
                        'frame_count' => FaceAttendanceChallenge::FRAME_COUNT,
                        'frame_consistent' => true,
                        'liveness_passed' => true,
                    ];
                });
            });

            $remaining = [];
            for ($i = $cachedCount; $i < FaceAttendanceChallenge::FRAME_COUNT; $i++) {
                $remaining[$i] = 'data:image/jpeg;base64,' . base64_encode($this->makeJpeg(300 + $i));
            }
            $res = app(LiveProfileFaceMatcher::class)->verifyAttendanceChunked(
                $student,
                $remaining,
                $cached,
                array_fill(0, FaceAttendanceChallenge::FRAME_COUNT, 'front')
            );
            $this->assertTrue($res['match']);
            $this->assertCount($cachedCount, $captured['precomputed_samples']);
            $this->assertCount(FaceAttendanceChallenge::FRAME_COUNT - $cachedCount, $captured['frames_by_index']);

            // Replaying the exact same frame digests must fail closed with LIVENESS_FAILED.
            $replay = app(LiveProfileFaceMatcher::class)->verifyAttendanceChunked(
                $student,
                $remaining,
                $cached,
                array_fill(0, FaceAttendanceChallenge::FRAME_COUNT, 'front')
            );
            $this->assertFalse($replay['match']);
            $this->assertSame('LIVENESS_FAILED', $replay['code']);

            $store->forgetAll((int) $student->id, $binding, $challengeId);
            $this->assertSame([], $store->peekAll((int) $student->id, $binding, $challengeId));
        } finally {
            @unlink($dummy);
        }
    }

    public function test_live_profile_face_matcher_populates_and_reuses_cached_reference_embeddings(): void
    {
        $student = $this->makeStudent('2026-OPT2');
        $jpeg = $this->makeJpeg(10);
        app(ProfileFacePhotoService::class)->saveCameraViews($student, [
            'front' => $jpeg,
            'left' => $jpeg,
            'right' => $jpeg,
        ]);

        // Create temporary dummy model files so attendanceReady() passes.
        $dummy = tempnam(sys_get_temp_dir(), 'mdl_');
        file_put_contents($dummy, 'model');
        config([
            'face_match.detector_model' => $dummy,
            'face_match.recognizer_model' => $dummy,
            'face_match.attendance_pad_model' => $dummy,
            'face_match.attendance_pad_threshold' => 0.90,
            'face_match.threshold' => 0.363,
        ]);

        try {
            $emitted = [$this->makeEmbedding(1.0), $this->makeEmbedding(2.0), $this->makeEmbedding(3.0)];
            $payloads = [];

            $this->mock(FaceMatcherProcess::class, function (MockInterface $mock) use (&$payloads, $emitted): void {
                $mock->shouldReceive('run')->twice()->andReturnUsing(function (array $payload) use (&$payloads, $emitted): array {
                    $payloads[] = $payload;
                    return [
                        'match' => true,
                        'code' => 'MATCH',
                        'similarity' => 0.72,
                        'frame_count' => FaceAttendanceChallenge::FRAME_COUNT,
                        'frame_consistent' => true,
                        'liveness_passed' => true,
                        ...(isset($payload['emit_reference_embeddings']) ? ['computed_reference_embeddings' => $emitted] : []),
                    ];
                });
            });

            $matcher = app(LiveProfileFaceMatcher::class);
            $poses = array_fill(0, FaceAttendanceChallenge::FRAME_COUNT, 'front');

            $frames1 = array_map(fn ($i) => 'data:image/jpeg;base64,' . base64_encode($this->makeJpeg(100 + $i)), range(0, FaceAttendanceChallenge::FRAME_COUNT - 1));
            $res1 = $matcher->verifyAttendance($student, $frames1, $poses);
            $this->assertTrue($res1['match']);
            $this->assertArrayHasKey('references_b64', $payloads[0]);
            $this->assertTrue($payloads[0]['emit_reference_embeddings']);
            $this->assertArrayNotHasKey('reference_embeddings', $payloads[0]);

            // Second call with fresh frames must pass cached reference_embeddings and omit raw references_b64.
            $frames2 = array_map(fn ($i) => 'data:image/jpeg;base64,' . base64_encode($this->makeJpeg(200 + $i)), range(0, FaceAttendanceChallenge::FRAME_COUNT - 1));
            $res2 = $matcher->verifyAttendance($student, $frames2, $poses);
            $this->assertTrue($res2['match']);
            $this->assertSame($emitted, $payloads[1]['reference_embeddings']);
            $this->assertArrayNotHasKey('references_b64', $payloads[1]);

            // Direct compare enforces the 0.025 uncertainty band and rejects truncated JPEGs.
            $this->mock(FaceMatcherProcess::class, function (MockInterface $mock): void {
                $mock->shouldReceive('run')->once()->andReturn([
                    'match' => true,
                    'code' => 'MATCH',
                    'similarity' => 0.375,
                    'frame_count' => 1,
                    'frame_consistent' => true,
                ]);
            });
            $uncertain = $matcher->compare($student, 'data:image/jpeg;base64,' . base64_encode($this->makeJpeg(400)));
            $this->assertFalse($uncertain['match']);
            $this->assertSame('IDENTITY_UNCERTAIN', $uncertain['code']);

            $truncatedJpg = substr($this->makeJpeg(401), 0, 1200);
            $this->assertNull(app(ProfileFacePhotoService::class)->normalizeForMatching($truncatedJpg));
            $truncatedRes = $matcher->compare($student, 'data:image/jpeg;base64,' . base64_encode($truncatedJpg));
            $this->assertFalse($truncatedRes['match']);
            $this->assertSame('INVALID_LIVE_FRAME', $truncatedRes['code']);
        } finally {
            @unlink($dummy);
        }
    }

    public function test_normalize_for_matching_preserves_clean_canvas_jpeg_and_strips_exif_metadata(): void
    {
        $service = app(ProfileFacePhotoService::class);
        $cleanJpeg = $this->makeJpeg(501);

        // Clean metadata-free <=1280px JFIF JPEG is preserved verbatim (no double-DCT re-encoding).
        $this->assertSame($cleanJpeg, $service->normalizeForMatching($cleanJpeg));

        // Inject an APP1 EXIF marker right after SOI (\xFF\xD8): must be stripped via GD re-encode.
        $exifPayload = "Exif\x00\x00MM\x00\x2A\x00\x00\x00\x08\x00\x00";
        $app1Segment = "\xFF\xE1" . pack('n', strlen($exifPayload) + 2) . $exifPayload;
        $withExif = substr($cleanJpeg, 0, 2) . $app1Segment . substr($cleanJpeg, 2);

        $stripped = $service->normalizeForMatching($withExif);
        $this->assertNotNull($stripped);
        $this->assertNotSame($withExif, $stripped);
        $this->assertStringNotContainsString("\xFF\xE1", substr($stripped, 0, 4096));
    }

    public function test_multi_sample_enrollment_and_pinned_anchor_auxiliary_embedding_adaptation(): void
    {
        $student = $this->makeStudent('2026-OPT4');
        $jpeg = $this->makeJpeg(601);
        app(ProfileFacePhotoService::class)->saveCameraEnrollment($student, $jpeg);

        $dummy = tempnam(sys_get_temp_dir(), 'mdl_');
        file_put_contents($dummy, 'model');
        config([
            'face_match.detector_model' => $dummy,
            'face_match.recognizer_model' => $dummy,
            'face_match.attendance_pad_model' => $dummy,
            'face_match.attendance_pad_threshold' => 0.90,
            'face_match.threshold' => 0.363,
        ]);

        try {
            $emb0 = $this->makeEmbedding(1.0);
            $emb1 = $this->makeEmbedding(2.0);
            $emb2 = $this->makeEmbedding(3.0);
            $adaptiveEmb = $this->makeEmbedding(9.0);

            // 1. ProfileFaceEnrollmentService::validateViews accepts 3 embeddings from enroll_frontal.
            $this->mock(FaceMatcherProcess::class, function (MockInterface $mock) use ($emb0, $emb1, $emb2): void {
                $mock->shouldReceive('run')->once()->andReturn([
                    'valid' => true,
                    'code' => 'PROFILE_READY',
                    'liveness_passed' => true,
                    'frame_count' => 3,
                    'reference_index' => 1,
                    'computed_reference_embeddings' => [$emb0, $emb1, $emb2],
                ]);
            });
            $validated = app(ProfileFaceEnrollmentService::class)->validateViews([
                $this->makeJpeg(610),
                $this->makeJpeg(611),
                $this->makeJpeg(612),
            ], $student);
            $this->assertTrue($validated['valid']);
            $this->assertSame([$emb0, $emb1, $emb2], $validated['embeddings']);

            // 2. Encrypted template round-trip & version binding check.
            $cache = app(FaceReferenceEmbeddingCache::class);
            $meta = $cache->metadata((int) $student->id, true);
            $this->assertNotNull($meta);
            $cipher = $cache->encryptTemplate($meta['version'], (int) $student->id, [$emb0, $emb1, $emb2]);
            $this->assertNotNull($cipher);
            $this->assertSame([$emb0, $emb1, $emb2], $cache->decryptTemplate($cipher, $meta['version'], (int) $student->id));
            $this->assertNull($cache->decryptTemplate($cipher, 'stale-version', (int) $student->id));
            $this->assertNull($cache->decryptTemplate($cipher, $meta['version'], (int) $student->id + 999));

            // 3. High-confidence live match with adaptive_live_embedding refreshes ONLY auxiliary slot 2
            // while keeping enrolled anchors 0 and 1 permanently pinned.
            $cache->put((int) $student->id, $meta['version'], [$emb0, $emb1, $emb2]);
            $this->mock(FaceMatcherProcess::class, function (MockInterface $mock) use ($adaptiveEmb): void {
                $mock->shouldReceive('run')->once()->andReturn([
                    'match' => true,
                    'code' => 'MATCH',
                    'similarity' => 0.78,
                    'frame_count' => FaceAttendanceChallenge::FRAME_COUNT,
                    'frame_consistent' => true,
                    'liveness_passed' => true,
                    'adaptive_live_embedding' => $adaptiveEmb,
                ]);
            });
            $poses = array_fill(0, FaceAttendanceChallenge::FRAME_COUNT, 'front');
            $frames = array_map(
                fn ($i) => 'data:image/jpeg;base64,' . base64_encode($this->makeJpeg(700 + $i)),
                range(0, FaceAttendanceChallenge::FRAME_COUNT - 1)
            );
            $res = app(LiveProfileFaceMatcher::class)->verifyAttendance($student, $frames, $poses);
            $this->assertTrue($res['match']);
            $this->assertSame([$emb0, $emb1, $adaptiveEmb], $cache->get((int) $student->id, $meta['version']));
            $this->assertSame(2, $cache->gallery((int) $student->id, $meta['version'])['enrolled']);

            // 4. A single-photo enrollment keeps its one anchor. An earlier recent look is never promoted.
            $cache->put((int) $student->id, $meta['version'], [$emb0]);
            foreach ([$emb1, $emb2] as $recent) {
                $gallery = $cache->gallery((int) $student->id, $meta['version']);
                $cache->refreshAuxiliaryEmbedding((int) $student->id, $meta['version'], $gallery['embeddings'], $recent, $gallery['enrolled']);
            }
            $this->assertSame(['embeddings' => [$emb0, $emb2], 'enrolled' => 1], $cache->gallery((int) $student->id, $meta['version']));

            // 5. The matcher is told which references are enrolled. Repeated live mismatches
            // suggest an update, leave the references alone and stop after a match.
            $outcome = ['match' => false, 'code' => 'BIOMETRIC_MISMATCH', 'similarity' => 0.2,
                'frame_count' => FaceAttendanceChallenge::FRAME_COUNT, 'liveness_passed' => true];
            $this->mock(FaceMatcherProcess::class, function (MockInterface $mock) use (&$outcome): void {
                $mock->shouldReceive('run')->andReturnUsing(function (array $payload) use (&$outcome): array {
                    $this->assertSame(1, $payload['enrolled_reference_count']);
                    return $outcome;
                });
            });
            $seed = 720;
            $attempt = function () use (&$seed, $student, $poses): array {
                $frames = [];
                foreach ($poses as $ignored) {
                    $frames[] = 'data:image/jpeg;base64,' . base64_encode($this->makeJpeg($seed++));
                }
                return app(LiveProfileFaceMatcher::class)->verifyAttendance($student, $frames, $poses);
            };
            $advisor = app(\App\Services\FaceEnrollmentAdvisor::class);
            $this->assertFalse($attempt()['enrollment_update_suggested']);
            $this->assertFalse($attempt()['enrollment_update_suggested']);
            // A failed liveness check says nothing about appearance.
            $outcome = ['match' => false, 'code' => 'LIVENESS_FAILED', 'similarity' => 0.0, 'liveness_passed' => false];
            $this->assertFalse($attempt()['enrollment_update_suggested']);
            $this->assertFalse($advisor->updateSuggested((int) $student->id));
            $outcome = ['match' => false, 'code' => 'IDENTITY_UNCERTAIN', 'similarity' => 0.37,
                'frame_count' => FaceAttendanceChallenge::FRAME_COUNT, 'liveness_passed' => true];
            $third = $attempt();
            $this->assertFalse($third['match']);
            $this->assertTrue($third['enrollment_update_suggested']);
            $this->assertStringContainsString('Settings > Biometrics', $third['message']);
            $this->assertTrue($advisor->updateSuggested((int) $student->id));
            $this->assertSame([$emb0, $emb2], $cache->get((int) $student->id, $meta['version']));
            $outcome = ['match' => true, 'code' => 'MATCH', 'similarity' => 0.6, 'frame_consistent' => true,
                'frame_count' => FaceAttendanceChallenge::FRAME_COUNT, 'liveness_passed' => true];
            $this->assertTrue($attempt()['match']);
            $this->assertFalse($advisor->updateSuggested((int) $student->id));

            // 6. A replacement scan is compared with the enrolled scan, never the recent look.
            $axis = static function (int $i): string {
                $values = array_fill(0, 128, 0.0);
                $values[$i] = 1.0;
                return base64_encode(pack('g*', ...$values));
            };
            $cache->put((int) $student->id, $meta['version'], [$axis(0), $axis(1)], 1);
            $this->assertTrue($cache->matchesCurrentEnrollment((int) $student->id, [$axis(0)]));
            $this->assertFalse($cache->matchesCurrentEnrollment((int) $student->id, [$axis(1)]));
            $this->assertNull($cache->matchesCurrentEnrollment((int) $student->id + 999, [$axis(0)]));

            // 7. Default adaptive reference cache retention spans 14 days so verified recent looks
            // survive MWF/TTh class schedules and weekends until invalidated by re-enrollment.
            $this->assertSame(14 * 86400, (int) config('face_match.reference_cache_ttl'));
        } finally {
            @unlink($dummy);
        }
    }
}
