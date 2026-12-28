<?php

namespace App\Services;

use App\Models\PeerVouchRequest;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/** Verifies classmate live frames using either a configured HTTPS microservice or local OpenCV models. */
class PeerFaceVerifier
{
    public function isAvailable(): bool
    {
        return $this->usesExternalVerifier() || $this->usesLocalVerifier();
    }

    public function usesExternalVerifier(): bool
    {
        return str_starts_with((string) config('peer_snap.verifier_url'), 'https://')
            && (bool) config('peer_snap.verifier_token')
            && (bool) config('peer_snap.model_version')
            && (float) config('peer_snap.match_threshold') > 0
            && (float) config('peer_snap.match_threshold') <= 1
            && (float) config('peer_snap.pad_threshold') > 0
            && (float) config('peer_snap.pad_threshold') <= 1;
    }

    public function usesLocalVerifier(): bool
    {
        if ($this->usesExternalVerifier()) {
            return false;
        }

        $localThreshold = (float) config('peer_snap.local_match_threshold', config('face_match.threshold', 0.363));
        $padThreshold = (float) config('peer_snap.pad_threshold', 0.90);

        return $localThreshold > 0 && $localThreshold <= 1
            && $padThreshold > 0.5 && $padThreshold <= 1
            && is_file((string) config('face_match.detector_model'))
            && is_file((string) config('face_match.recognizer_model'))
            && is_file((string) config('face_match.attendance_pad_model'));
    }

    public function activeModelVersion(): string
    {
        if ($this->usesExternalVerifier()) {
            return (string) config('peer_snap.model_version');
        }

        return (string) config('peer_snap.local_model_version', 'opencv_yunet_sface_v1');
    }

    /** @param UploadedFile[] $frames */
    public function verify(PeerVouchRequest $attempt, string $nonce, string $subjectRef, array $frames): array
    {
        // A classmate's phone cannot show which twin is in front of it.
        if (app(FaceTwinService::class)->twinIds((int) $attempt->subject_student_id) !== []) {
            return ['accepted' => false, 'reason' => 'twin'];
        }

        if ($this->usesExternalVerifier()) {
            return $this->verifyExternally($attempt, $nonce, $subjectRef, $frames);
        }

        if ($this->usesLocalVerifier()) {
            return $this->verifyLocally($attempt, $frames);
        }

        throw new RuntimeException('Peer face verifier is not configured.');
    }

    /** @param UploadedFile[] $frames */
    private function verifyExternally(PeerVouchRequest $attempt, string $nonce, string $subjectRef, array $frames): array
    {
        $url = (string) config('peer_snap.verifier_url');
        $token = (string) config('peer_snap.verifier_token');
        $model = (string) config('peer_snap.model_version');
        if (!str_starts_with($url, 'https://') || !$token || !$model) {
            throw new RuntimeException('Peer face verifier is not configured.');
        }

        $request = Http::withToken($token)->acceptJson()->timeout(12)
            ->withOptions(['allow_redirects' => false])
            ->withHeaders(['X-Peer-Verification-Id' => $attempt->verification_id]);
        foreach (array_values($frames) as $i => $frame) {
            $request = $request->attach('frames['.$i.']', $frame->get(), 'frame-'.$i.'.jpg', ['Content-Type' => 'image/jpeg']);
        }

        $response = $request->post($url, [
            'verification_id' => $attempt->verification_id,
            'nonce' => $nonce,
            'challenge' => $attempt->challenge,
            'subject_ref' => $subjectRef,
            'model_version' => $model,
        ]);

        if (!$response->successful() || !is_array($response->json())) {
            throw new RuntimeException('Peer face verifier failed.');
        }

        $result = $response->json();
        foreach (['verification_id' => $attempt->verification_id, 'nonce' => $nonce,
                  'challenge' => $attempt->challenge, 'subject_ref' => $subjectRef,
                  'model_version' => $model] as $key => $expected) {
            if (!isset($result[$key]) || !hash_equals($expected, (string) $result[$key])) {
                throw new RuntimeException('Peer face verifier binding failed.');
            }
        }

        if (!isset($result['frames']) || !is_array($result['frames']) || count($result['frames']) !== count($frames)) {
            throw new RuntimeException('Peer face verifier frame evidence missing.');
        }

        foreach ($result['frames'] as $frame) {
            if (!is_array($frame) || ($frame['face_count'] ?? null) !== 1) {
                return ['accepted' => false, 'reason' => 'face_count'];
            }
            if (($frame['quality_passed'] ?? null) !== true) {
                return ['accepted' => false, 'reason' => 'image_quality'];
            }
            if (!is_numeric($frame['pad_score'] ?? null) || (float) $frame['pad_score'] > 1
                || (float) $frame['pad_score'] < config('peer_snap.pad_threshold')) {
                return ['accepted' => false, 'reason' => 'liveness'];
            }
        }

        if (($result['challenge_passed'] ?? null) !== true) {
            return ['accepted' => false, 'reason' => 'liveness'];
        }
        if (!is_numeric($result['similarity'] ?? null) || (float) $result['similarity'] > 1
            || (float) $result['similarity'] < config('peer_snap.match_threshold')) {
            return ['accepted' => false, 'reason' => 'face_mismatch'];
        }

        return ['accepted' => true, 'reason' => null];
    }

    /** @param UploadedFile[] $frames */
    private function verifyLocally(PeerVouchRequest $attempt, array $frames): array
    {
        $subject = User::find($attempt->subject_student_id);
        if (!$subject || !$subject->isActive() || $attempt->challenge !== 'front'
            || !app(FaceAttendanceConsent::class)->approved($subject)) {
            return ['accepted' => false, 'reason' => 'face_mismatch'];
        }

        $embeddingCache = app(FaceReferenceEmbeddingCache::class);
        $meta = $embeddingCache->metadata((int) $subject->id, true);
        if ($meta === null) {
            throw new RuntimeException('Subject camera face references unavailable.');
        }

        $cachedEmbeddings = $embeddingCache->get((int) $subject->id, $meta['version']);
        $references = [];
        if ($cachedEmbeddings === null) {
            $references = app(ProfileFacePhotoService::class)->cameraReferences($subject);
            if ($references === []) {
                throw new RuntimeException('Subject camera face references unavailable.');
            }
        }

        $framesB64 = [];
        $hashes = [];
        foreach (array_values($frames) as $frame) {
            $bytes = $frame->get();
            $framesB64[] = base64_encode($bytes);
            $hashes[] = hash('sha256', $bytes);
        }
        if (!app(FaceEvidenceGuard::class)->claim((int) $subject->id, $hashes)) {
            return ['accepted' => false, 'reason' => 'liveness'];
        }

        $payload = $this->localRequest($attempt, $subject, $framesB64);
        if ($cachedEmbeddings !== null) {
            $payload['reference_embeddings'] = $cachedEmbeddings;
        } else {
            $payload['references_b64'] = array_map('base64_encode', $references);
            $payload['emit_reference_embeddings'] = true;
        }

        $result = app(FaceMatcherProcess::class)->run($payload, 25);
        if (!is_array($result) || !is_bool($result['match'] ?? null)) {
            throw new RuntimeException('Local peer face matcher failed.');
        }

        if ($cachedEmbeddings === null && is_array($result['computed_reference_embeddings'] ?? null)) {
            $embeddingCache->put((int) $subject->id, $meta['version'], $result['computed_reference_embeddings']);
        }

        $code = (string) ($result['code'] ?? 'MATCHER_UNAVAILABLE');
        if ($code === 'MATCHER_UNAVAILABLE' || str_starts_with($code, 'PROFILE_')) {
            throw new RuntimeException('Local peer face matcher unavailable: ' . $code);
        }

        if ($result['match'] === true && $code === 'MATCH' && ($result['liveness_passed'] ?? false) === true
            && ($result['frame_count'] ?? null) === FaceAttendanceChallenge::FRAME_COUNT
            && ($result['frame_consistent'] ?? null) === true
            && is_numeric($result['similarity'] ?? null) && $result['similarity'] >= $payload['threshold'] && $result['similarity'] <= 1) {
            return ['accepted' => true, 'reason' => null];
        }

        $reason = match ($code) {
            'LIVE_FACE_NOT_FOUND', 'LIVE_MULTIPLE_FACES' => 'face_count',
            'LIVE_IMAGE_UNREADABLE', 'LIVE_IMAGE_QUALITY', 'LIVE_FACE_TOO_SMALL',
            'LIVE_IMAGE_BLURRY', 'LIVE_IMAGE_LIGHTING', 'LIVE_FACE_POSITION', 'LIVE_FACE_TOO_CLOSE', 'LIVE_FACE_OBSTRUCTED', 'LIVE_FACE_GLARE',
            'INCOMPLETE_MULTI_FRAME_CAPTURE' => 'image_quality',
            'LIVENESS_FAILED', 'LIVENESS_UNCERTAIN', 'LIVENESS_MOTION_INSUFFICIENT', 'LIVE_POSE_MISMATCH', 'LIVE_FRAME_INCONSISTENT' => 'liveness',
            default => 'face_mismatch',
        };

        return ['accepted' => false, 'reason' => $reason];
    }

    /** @param list<string> $framesB64 @return array<string, mixed> */
    private function localRequest(PeerVouchRequest $attempt, User $subject, array $framesB64): array
    {
        return [
            'mode' => 'peer_snap',
            'challenge' => (string) $attempt->challenge,
            // Peer Snap keeps its own limit, but the classmate gets the same live-person check as at sign-in.
            'pad_threshold' => (float) config('peer_snap.pad_threshold', 0.90),
            'detector_model' => (string) config('face_match.detector_model'),
            'recognizer_model' => (string) config('face_match.recognizer_model'),
            'threshold' => (float) config('peer_snap.local_match_threshold', config('face_match.threshold', 0.363)),
            'frames_b64' => $framesB64,
        ] + LiveProfileFaceMatcher::padPayload($subject);
    }
}
