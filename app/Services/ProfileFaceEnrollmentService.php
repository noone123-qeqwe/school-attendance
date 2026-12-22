<?php

namespace App\Services;

class ProfileFaceEnrollmentService
{
    /** Validate all views in one model process; do not trust pose labels from the browser. */
    public function validateViews(array $views): array
    {
        if (!array_is_list($views) || count($views) !== FaceAttendanceChallenge::ENROLL_COUNT) {
            return $this->failure('PROFILE_POSES_REQUIRED');
        }
        $totalBytes = 0;
        foreach ($views as $jpeg) {
            if (!is_string($jpeg)) return $this->failure('PROFILE_IMAGE_UNREADABLE');
            $totalBytes += strlen($jpeg);
            $metadata = @getimagesizefromstring($jpeg);
            if (strlen($jpeg) < 128 || !is_array($metadata) || $metadata['mime'] !== 'image/jpeg' ||
                min($metadata[0], $metadata[1]) < 100 || max($metadata[0], $metadata[1]) > 1280 ||
                $totalBytes > ProfileFacePhotoService::MAX_CAMERA_CAPTURE_BYTES) {
                return $this->failure('PROFILE_IMAGE_QUALITY');
            }
        }
        $threshold = filter_var(config('face_match.threshold'), FILTER_VALIDATE_FLOAT);
        if ($threshold === false || !is_finite($threshold) || $threshold <= 0 || $threshold > 1) {
            return $this->failure('MATCHER_UNAVAILABLE');
        }
        try {
            $result = app(FaceMatcherProcess::class)->run([
                'mode' => 'enroll_frontal',
                'pad_model' => (string) config('face_match.attendance_pad_model'),
                'pad_threshold' => (float) config('face_match.attendance_pad_threshold'),
                'frames_b64' => array_values(array_map('base64_encode', $views)),
                'detector_model' => (string) config('face_match.detector_model'),
                'recognizer_model' => (string) config('face_match.recognizer_model'),
                'threshold' => (float) $threshold,
                'emit_reference_embeddings' => true,
            ], 20);
            if (!is_array($result)) return $this->failure('MATCHER_UNAVAILABLE');
            $index = $result['reference_index'] ?? null;
            $embeddings = $result['computed_reference_embeddings'] ?? null;
            $cleanEmbeddings = is_array($embeddings)
                ? app(FaceReferenceEmbeddingCache::class)->sanitizeEmbeddings($embeddings)
                : null;
            if (($result['valid'] ?? false) === true && ($result['code'] ?? '') === 'PROFILE_READY'
                && ($result['liveness_passed'] ?? false) === true && ($result['frame_count'] ?? 0) === count($views)
                && is_int($index) && isset($views[$index]) && is_array($embeddings)
                && count($embeddings) >= 1 && count($embeddings) <= count($views)
                && $cleanEmbeddings !== null) {
                return [
                    'valid' => true,
                    'code' => 'PROFILE_READY',
                    'reference_index' => $index,
                    'embeddings' => $cleanEmbeddings,
                ];
            }
            $code = $result['code'] ?? null;
            if ($code === 'MATCHER_TIMEOUT') {
                return ['valid' => false, 'code' => 'MATCHER_TIMEOUT', 'message' => 'Connection timed out while verifying your scan — please retry.'];
            }
            if (in_array($code, ['LIVE_IMAGE_UNREADABLE', 'LIVE_IMAGE_QUALITY', 'LIVE_FACE_NOT_FOUND',
                'LIVE_MULTIPLE_FACES', 'LIVE_FACE_TOO_SMALL', 'LIVE_FACE_TOO_CLOSE', 'LIVE_FACE_OBSTRUCTED',
                'LIVE_FACE_GLARE', 'LIVE_IMAGE_BLURRY', 'LIVE_FRAME_INCONSISTENT', 'LIVE_IMAGE_LIGHTING',
                'LIVE_FACE_POSITION', 'LIVE_POSE_MISMATCH', 'LIVENESS_FAILED', 'LIVENESS_UNCERTAIN',
                'LIVENESS_MOTION_INSUFFICIENT'], true)) {
                return ['valid' => false, 'code' => $code, 'message' => app(LiveProfileFaceMatcher::class)->message($code)];
            }
            $allowed = ['PROFILE_IMAGE_UNREADABLE', 'PROFILE_IMAGE_QUALITY', 'PROFILE_FACE_NOT_FOUND',
                'PROFILE_MULTIPLE_FACES', 'PROFILE_FACE_TOO_SMALL', 'PROFILE_IMAGE_BLURRY',
                'PROFILE_FACE_OBSTRUCTED', 'PROFILE_FACE_POSITION', 'PROFILE_FACE_GLARE',
                'PROFILE_IDENTITY_MISMATCH'];
            return $this->failure(in_array($result['code'] ?? '', $allowed, true) ? $result['code'] : 'MATCHER_UNAVAILABLE');
        } catch (\Throwable) {
            return $this->failure('MATCHER_UNAVAILABLE');
        }
    }

    /** @return array{valid: bool, code: string, message: string} */
    public function validate(string $normalizedJpeg): array
    {
        $metadata = @getimagesizefromstring($normalizedJpeg);
        if (!is_array($metadata) || $metadata['mime'] !== 'image/jpeg' ||
            min($metadata[0], $metadata[1]) < 100 ||
            max($metadata[0], $metadata[1]) > 1280) {
            return $this->failure('PROFILE_IMAGE_UNREADABLE');
        }

        try {
            $result = app(FaceMatcherProcess::class)->run([
                'mode' => 'validate_profile',
                'image_b64' => base64_encode($normalizedJpeg),
                'detector_model' => (string) config('face_match.detector_model'),
                'recognizer_model' => (string) config('face_match.recognizer_model'),
                'emit_reference_embeddings' => true,
            ], 12);
            $code = is_array($result) ? (string) ($result['code'] ?? '') : '';
            if ($code === 'PROFILE_READY' && ($result['valid'] ?? false) === true) {
                return [
                    'valid' => true,
                    'code' => 'PROFILE_READY',
                    'message' => '',
                    'embeddings' => is_array($result['computed_reference_embeddings'] ?? null)
                        ? $result['computed_reference_embeddings']
                        : null,
                ];
            }

            $allowedCodes = [
                'PROFILE_IMAGE_UNREADABLE', 'PROFILE_IMAGE_QUALITY', 'PROFILE_FACE_NOT_FOUND',
                'PROFILE_MULTIPLE_FACES', 'PROFILE_FACE_TOO_SMALL', 'PROFILE_IMAGE_BLURRY',
                'PROFILE_FACE_OBSTRUCTED', 'PROFILE_FACE_POSITION', 'MATCHER_UNAVAILABLE',
            ];
            if (!in_array($code, $allowedCodes, true)) {
                $code = 'MATCHER_UNAVAILABLE';
            }

            return $this->failure($code);
        } catch (\Throwable) {
            return $this->failure('MATCHER_UNAVAILABLE');
        }
    }

    private function failure(string $code): array
    {
        $message = match ($code) {
            'PROFILE_POSES_REQUIRED' => 'Capture three clear samples while looking straight ahead.',
            'PROFILE_IDENTITY_MISMATCH' => 'All three captures must show the same person. Please retake the sequence with only your face in view.',
            'PROFILE_IMAGE_UNREADABLE', 'PROFILE_IMAGE_QUALITY' =>
                'This photo could not be read. Choose a JPG, PNG, WEBP, or GIF image at least 100 pixels wide and high.',
            'PROFILE_FACE_NOT_FOUND' =>
                'No clear face was found. Choose a recent, front-facing photo with your face visible.',
            'PROFILE_MULTIPLE_FACES' =>
                'More than one face was found. Choose a photo that shows only you.',
            'PROFILE_FACE_TOO_SMALL' =>
                'Your face is too small in this photo. Move closer or crop so your face is clearly visible.',
            'PROFILE_IMAGE_BLURRY' =>
                'This photo is too blurry for face matching. Choose a sharper photo with good lighting.',
            'PROFILE_FACE_OBSTRUCTED' =>
                'Keep both eyes, your nose, and your mouth clearly visible without obstructions.',
            'PROFILE_FACE_GLARE' =>
                'Reduce glare on your glasses or face. Tilt your chin slightly down or adjust lighting, then retry.',
            'PROFILE_FACE_POSITION' =>
                'Center your whole face inside the photo frame without cropping the edges.',
            'MATCHER_TIMEOUT' =>
                'Connection timed out while verifying your scan — please retry.',
            default =>
                'Face-photo checks are temporarily unavailable. Please retry later.',
        };

        return ['valid' => false, 'code' => $code, 'message' => $message];
    }
}
