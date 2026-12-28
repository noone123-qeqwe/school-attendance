<?php

namespace App\Services\Biometric;

/**
 * Canonical structured biometric error classification shared across Go, Laravel,
 * Web, Android, and iOS clients.
 */
final class BiometricErrorCode
{
    public const CAMERA_PERMISSION_DENIED = 'CAMERA_PERMISSION_DENIED';
    public const CAMERA_NOT_AVAILABLE = 'CAMERA_NOT_AVAILABLE';
    public const CAMERA_INITIALIZATION_FAILED = 'CAMERA_INITIALIZATION_FAILED';
    public const CAMERA_STREAM_INTERRUPTED = 'CAMERA_STREAM_INTERRUPTED';
    public const CAMERA_FRAME_UNAVAILABLE = 'CAMERA_FRAME_UNAVAILABLE';
    public const NO_FACE_DETECTED = 'NO_FACE_DETECTED';
    public const MULTIPLE_FACES_DETECTED = 'MULTIPLE_FACES_DETECTED';
    public const FACE_NOT_CENTERED = 'FACE_NOT_CENTERED';
    public const FACE_TOO_CLOSE = 'FACE_TOO_CLOSE';
    public const FACE_TOO_FAR = 'FACE_TOO_FAR';
    public const POOR_LIGHTING = 'POOR_LIGHTING';
    public const FACE_IMAGE_TOO_BLURRY = 'FACE_IMAGE_TOO_BLURRY';
    public const FACE_OBSTRUCTED = 'FACE_OBSTRUCTED';
    public const FACE_GLARE_DETECTED = 'FACE_GLARE_DETECTED';
    public const INCOMPLETE_CAPTURE = 'INCOMPLETE_CAPTURE';
    public const INSUFFICIENT_SAMPLES = 'INSUFFICIENT_SAMPLES';
    public const LIVENESS_SESSION_CREATION_FAILED = 'LIVENESS_SESSION_CREATION_FAILED';
    public const LIVENESS_SESSION_EXPIRED = 'LIVENESS_SESSION_EXPIRED';
    public const LIVENESS_SESSION_MISMATCH = 'LIVENESS_SESSION_MISMATCH';
    public const LIVENESS_NETWORK_TIMEOUT = 'LIVENESS_NETWORK_TIMEOUT';
    public const LIVENESS_MOTION_REQUIRED = 'LIVENESS_MOTION_REQUIRED';
    public const LIVENESS_RATE_LIMITED = 'LIVENESS_RATE_LIMITED';
    public const LIVENESS_VERIFICATION_FAILED = 'LIVENESS_VERIFICATION_FAILED';
    public const FACE_MATCH_FAILED = 'FACE_MATCH_FAILED';
    public const FACE_ALREADY_REGISTERED = 'FACE_ALREADY_REGISTERED';
    public const BIOMETRIC_STORAGE_FAILED = 'BIOMETRIC_STORAGE_FAILED';
    public const BACKEND_VERIFICATION_ERROR = 'BACKEND_VERIFICATION_ERROR';

    /** @return list<string> */
    public static function all(): array
    {
        return [
            self::CAMERA_PERMISSION_DENIED,
            self::CAMERA_NOT_AVAILABLE,
            self::CAMERA_INITIALIZATION_FAILED,
            self::CAMERA_STREAM_INTERRUPTED,
            self::CAMERA_FRAME_UNAVAILABLE,
            self::NO_FACE_DETECTED,
            self::MULTIPLE_FACES_DETECTED,
            self::FACE_NOT_CENTERED,
            self::FACE_TOO_CLOSE,
            self::FACE_TOO_FAR,
            self::POOR_LIGHTING,
            self::FACE_IMAGE_TOO_BLURRY,
            self::FACE_OBSTRUCTED,
            self::FACE_GLARE_DETECTED,
            self::INCOMPLETE_CAPTURE,
            self::INSUFFICIENT_SAMPLES,
            self::LIVENESS_SESSION_CREATION_FAILED,
            self::LIVENESS_SESSION_EXPIRED,
            self::LIVENESS_SESSION_MISMATCH,
            self::LIVENESS_NETWORK_TIMEOUT,
            self::LIVENESS_MOTION_REQUIRED,
            self::LIVENESS_RATE_LIMITED,
            self::LIVENESS_VERIFICATION_FAILED,
            self::FACE_MATCH_FAILED,
            self::FACE_ALREADY_REGISTERED,
            self::BIOMETRIC_STORAGE_FAILED,
            self::BACKEND_VERIFICATION_ERROR,
        ];
    }

    /**
     * Map legacy OpenCV/matcher codes into the canonical biometric error taxonomy.
     */
    public static function fromLegacyCode(string $legacy): string
    {
        if (in_array($legacy, self::all(), true)) {
            return $legacy;
        }

        return match ($legacy) {
            'LIVE_FACE_NOT_FOUND', 'PROFILE_FACE_NOT_FOUND' => self::NO_FACE_DETECTED,
            'LIVE_MULTIPLE_FACES', 'PROFILE_MULTIPLE_FACES' => self::MULTIPLE_FACES_DETECTED,
            'LIVE_FACE_POSITION', 'LIVE_POSE_MISMATCH', 'PROFILE_FACE_POSITION' => self::FACE_NOT_CENTERED,
            'LIVE_FACE_TOO_CLOSE' => self::FACE_TOO_CLOSE,
            'LIVE_FACE_TOO_SMALL', 'PROFILE_FACE_TOO_SMALL' => self::FACE_TOO_FAR,
            'LIVE_IMAGE_LIGHTING' => self::POOR_LIGHTING,
            'LIVE_IMAGE_BLURRY', 'PROFILE_IMAGE_BLURRY' => self::FACE_IMAGE_TOO_BLURRY,
            'LIVE_FACE_OBSTRUCTED', 'PROFILE_FACE_OBSTRUCTED' => self::FACE_OBSTRUCTED,
            'LIVE_FACE_GLARE', 'PROFILE_FACE_GLARE', 'EYEGLASS_GLARE' => self::FACE_GLARE_DETECTED,
            'INCOMPLETE_MULTI_FRAME_CAPTURE', 'LIVE_FRAME_INCONSISTENT', 'INVALID_LIVE_FRAME',
            'LIVE_IMAGE_UNREADABLE', 'LIVE_IMAGE_QUALITY', 'PROFILE_IMAGE_UNREADABLE',
            'PROFILE_IMAGE_QUALITY' => self::INCOMPLETE_CAPTURE,
            'PROFILE_POSES_REQUIRED' => self::INSUFFICIENT_SAMPLES,
            'FACE_CHALLENGE_INVALID', 'CHALLENGE_EXPIRED' => self::LIVENESS_SESSION_EXPIRED,
            'LIVENESS_MOTION_INSUFFICIENT' => self::LIVENESS_MOTION_REQUIRED,
            'LIVENESS_FAILED', 'LIVENESS_UNCERTAIN' => self::LIVENESS_VERIFICATION_FAILED,
            'MATCHER_TIMEOUT' => self::LIVENESS_NETWORK_TIMEOUT,
            'FACE_ATTEMPTS_EXHAUSTED', 'ACCOUNT_LOCKED', 'TOO_MANY_ATTEMPTS' => self::LIVENESS_RATE_LIMITED,
            'BIOMETRIC_MISMATCH', 'IDENTITY_UNCERTAIN', 'PROFILE_IDENTITY_MISMATCH', 'TWIN_UNCERTAIN',
            'NO_PROFILE_PHOTO' => self::FACE_MATCH_FAILED,
            'MATCHER_UNAVAILABLE', 'FACE_VERIFICATION_UNAVAILABLE' => self::LIVENESS_SESSION_CREATION_FAILED,
            default => self::BACKEND_VERIFICATION_ERROR,
        };
    }

    public static function httpStatus(string $code): int
    {
        return match ($code) {
            self::CAMERA_PERMISSION_DENIED, self::LIVENESS_SESSION_MISMATCH => 403,
            self::CAMERA_NOT_AVAILABLE, self::CAMERA_INITIALIZATION_FAILED,
            self::CAMERA_STREAM_INTERRUPTED, self::CAMERA_FRAME_UNAVAILABLE => 400,
            self::FACE_MATCH_FAILED => 401,
            self::FACE_ALREADY_REGISTERED => 409,
            self::LIVENESS_SESSION_CREATION_FAILED => 503,
            self::LIVENESS_NETWORK_TIMEOUT => 504,
            self::LIVENESS_RATE_LIMITED => 429,
            self::BIOMETRIC_STORAGE_FAILED => 500,
            self::BACKEND_VERIFICATION_ERROR => 502,
            default => 422,
        };
    }

    public static function retryable(string $code): bool
    {
        return !in_array($code, [self::CAMERA_NOT_AVAILABLE, self::FACE_ALREADY_REGISTERED], true);
    }

    public static function userMessage(string $code): string
    {
        return match ($code) {
            self::CAMERA_PERMISSION_DENIED =>
                'Camera permission was denied. Allow camera access in your device or browser settings and try again.',
            self::CAMERA_NOT_AVAILABLE =>
                'No compatible front-facing camera was found on this device. Use device verification or another device.',
            self::CAMERA_INITIALIZATION_FAILED =>
                'The camera could not be initialized. Close other camera apps and try again.',
            self::CAMERA_STREAM_INTERRUPTED =>
                'The live camera stream was interrupted. Keep the app in the foreground and retry.',
            self::CAMERA_FRAME_UNAVAILABLE =>
                'The camera is not producing live video frames. Restart the camera and try again.',
            self::NO_FACE_DETECTED =>
                'Move your face into the frame and look straight at the camera.',
            self::MULTIPLE_FACES_DETECTED =>
                'Multiple faces were detected. Make sure only your face is visible in the frame.',
            self::FACE_NOT_CENTERED =>
                'Keep your face in the middle of the picture and look straight ahead.',
            self::FACE_TOO_CLOSE =>
                'Move slightly farther away so your full face fits inside the frame.',
            self::FACE_TOO_FAR =>
                'Move slightly closer to the camera so your face is clearly visible.',
            self::POOR_LIGHTING =>
                'Improve the lighting. Face an even light source and avoid strong light behind you.',
            self::FACE_IMAGE_TOO_BLURRY =>
                'The capture was too blurry. Hold still while the camera focuses and try again.',
            self::FACE_OBSTRUCTED =>
                'Remove anything covering your face and make sure both eyes, nose, and mouth are visible.',
            self::FACE_GLARE_DETECTED =>
                'Bright glare was detected on your glasses or face. Tilt your chin slightly down or turn away from direct light and retry.',
            self::INCOMPLETE_CAPTURE =>
                'The live face capture did not complete. Tap Retry to start a fresh live scan.',
            self::INSUFFICIENT_SAMPLES =>
                'Three distinct, clear face samples are required before registration can continue.',
            self::LIVENESS_SESSION_CREATION_FAILED =>
                'Could not start a live verification session right now. Retry shortly, use device verification, or ask your teacher for help.',
            self::LIVENESS_SESSION_EXPIRED =>
                'Your live verification session expired. Tap Retry to start a fresh session.',
            self::LIVENESS_SESSION_MISMATCH =>
                'This verification session does not match your active account or device. Start a new scan.',
            self::LIVENESS_NETWORK_TIMEOUT =>
                'Connection timed out while verifying your scan — please check your network and retry.',
            self::LIVENESS_MOTION_REQUIRED =>
                'Subtle live movement is required to confirm presence. Look at the camera and blink naturally or gently nod while retrying.',
            self::LIVENESS_RATE_LIMITED =>
                'Too many verification attempts in a short period. Please wait a moment before trying again.',
            self::LIVENESS_VERIFICATION_FAILED =>
                'Live human presence could not be verified. Use the live camera directly in even light (static photos cannot verify liveness), or use device verification.',
            self::FACE_MATCH_FAILED =>
                'Your live face did not match the registered biometric profile. Retry in even lighting or use another verification method.',
            self::FACE_ALREADY_REGISTERED =>
                'This face is already registered on another account. Each account needs its own face. If this is your only account, or you have an identical twin, ask your school administrator for help.',
            self::BIOMETRIC_STORAGE_FAILED =>
                'Your biometric registration could not be stored securely. Please retry.',
            default =>
                'Biometric verification encountered a temporary server error. Please retry shortly.',
        };
    }

    /** @return array{success: false, code: string, error_code: string, message: string, retryable: bool} */
    public static function payload(string $code, ?string $customMessage = null, ?string $legacyCode = null): array
    {
        $canonical = self::fromLegacyCode($code);

        return [
            'success' => false,
            'code' => $legacyCode ?? $canonical,
            'error_code' => $canonical,
            'message' => ($customMessage !== null && $customMessage !== '') ? $customMessage : self::userMessage($canonical),
            'retryable' => self::retryable($canonical),
        ];
    }
}
