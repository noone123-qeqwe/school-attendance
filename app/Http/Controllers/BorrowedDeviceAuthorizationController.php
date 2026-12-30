<?php

namespace App\Http\Controllers;

use App\Services\AccountLockoutService;
use App\Services\BiometricVerificationAuditService;
use App\Services\BorrowedDeviceAuthorizationService;
use App\Services\DeviceSecurityAuditService;
use App\Services\FaceAttendanceChallenge;
use App\Services\FaceChallengeChunkStore;
use App\Services\FaceLivenessShadow;
use App\Services\FaceVerificationAttemptLimiter;
use App\Services\LiveProfileFaceMatcher;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

class BorrowedDeviceAuthorizationController extends Controller
{
    public function show(Request $request, BorrowedDeviceAuthorizationService $service)
    {
        $state = $service->pending($request);
        $user = $service->pendingUser($request);
        if (!$state || !$user) {
            return redirect()->route('login')
                ->with('error', 'Device authorization required. Please sign in to continue.');
        }

        $faceVerified = ($state['face_verified'] ?? false) === true;

        return response()
            ->view('auth.device-authorization', [
                'accountName' => $user->name,
                'accountIdentifier' => $user->student_number ?: BorrowedDeviceAuthorizationService::maskEmail($user->email),
                'faceVerified' => $faceVerified,
                'codeRequired' => $faceVerified || $service->requiresCodeAfterFace($user),
                'faceReady' => app(LiveProfileFaceMatcher::class)->attendanceReady(),
                'methods' => $faceVerified ? $service->methodSummary($user) : null,
                'expiresAt' => (int) $state['expires_at'],
            ])
            ->header('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0, private')
            ->header('Pragma', 'no-cache');
    }

    public function cancel(Request $request, BorrowedDeviceAuthorizationService $service)
    {
        $service->cancel($request);

        if ($request->expectsJson() || $request->ajax()) {
            return $this->json(['success' => true, 'redirect' => route('login')]);
        }

        return redirect()->route('login')->with('info', 'Device authorization was canceled.');
    }

    public function faceOptions(
        Request $request,
        BorrowedDeviceAuthorizationService $service,
        AccountLockoutService $lockout
    ): JsonResponse {
        $user = $service->pendingUser($request);
        if (!$user) {
            return $this->json([
                'success' => false,
                'code' => 'AUTHORIZATION_EXPIRED',
                'message' => 'Device authorization required. Please sign in again.',
            ], 401);
        }

        if ($lockout->isUserLocked($user)) {
            $seconds = $lockout->getRemainingSeconds($lockout->canonicalIdentifierForUser($user), (string) $request->ip());
            $minutes = max(1, (int) ceil($seconds / 60));
            return $this->json([
                'success' => false,
                'code' => 'ACCOUNT_LOCKED',
                'message' => "Too many verification attempts. Try again in {$minutes} minute(s).",
                'retry_after' => max(1, $seconds),
            ], 429);
        }

        if (!app(LiveProfileFaceMatcher::class)->attendanceReady()) {
            return $this->json([
                'success' => false,
                'code' => 'VERIFICATION_SERVICE_UNAVAILABLE',
                'message' => 'Verification service unavailable. Please try again later or ask your instructor for help.',
            ], 503);
        }

        $limiter = app(FaceVerificationAttemptLimiter::class);
        if ($limiter->isLocked($user, 0)) {
            $seconds = max(1, $limiter->secondsUntilRetry($user, 0));
            $minutes = max(1, (int) ceil($seconds / 60));
            return $this->json([
                'success' => false,
                'code' => 'TOO_MANY_ATTEMPTS',
                'message' => "Too many verification attempts. Please wait {$minutes} minute(s) before trying again.",
                'retry_after' => $seconds,
            ], 429);
        }

        $challenge = app(FaceAttendanceChallenge::class)->issueForLogin($request, $user, true);

        return $this->json([
            'success' => true,
            'face_challenge' => $challenge,
        ]);
    }

    public function faceChunk(Request $request, BorrowedDeviceAuthorizationService $service): JsonResponse
    {
        $request->validate([
            'face_challenge' => ['required', 'string', 'size:64'],
            'frames_by_index' => ['required', 'array', 'min:1', 'max:3'],
            'frames_by_index.*' => ['required', 'string', 'max:' . FaceAttendanceChallenge::MAX_FRAME_LENGTH],
        ]);

        $user = $service->pendingUser($request);
        if (!$user || !app(LiveProfileFaceMatcher::class)->attendanceReady()) {
            return $this->json(['ok' => false, 'code' => 'FACE_CHALLENGE_INVALID'], 422);
        }

        if (app(FaceVerificationAttemptLimiter::class)->isLocked($user, 0)) {
            return $this->json(['ok' => false, 'code' => 'TOO_MANY_ATTEMPTS'], 429);
        }

        $challengeId = (string) $request->input('face_challenge');
        $info = app(FaceAttendanceChallenge::class)->inspectForLogin($request, $user);
        if ($info === null) {
            return $this->json(['ok' => false, 'code' => 'FACE_CHALLENGE_INVALID'], 422);
        }

        $rawMap = [];
        foreach ((array) $request->input('frames_by_index', []) as $k => $v) {
            if (!is_int($k) || !is_string($v) || $k < 0 || $k >= FaceAttendanceChallenge::FRAME_COUNT) {
                return $this->json(['ok' => false, 'code' => 'INVALID_LIVE_FRAME'], 422);
            }
            $rawMap[$k] = $v;
        }

        $extracted = app(LiveProfileFaceMatcher::class)->extractAttendanceChunk($user, $rawMap, $info['poses']);
        if (($extracted['ok'] ?? false) !== true) {
            return $this->json([
                'ok' => false,
                'code' => (string) ($extracted['code'] ?? 'MATCHER_UNAVAILABLE'),
                'message' => (string) ($extracted['message'] ?? ''),
            ]);
        }

        // Refused frames are sent again with the final request and are scored there.
        app(FaceLivenessShadow::class)->later($user, $rawMap, $challengeId, 'early', 'accepted');

        $store = app(FaceChallengeChunkStore::class);
        $stored = [];
        foreach ($extracted['hashes'] as $idx => $sha256) {
            $sample = $extracted['samples'][(string) $idx] ?? null;
            if (is_array($sample)
                && $store->put((int) $user->id, $info['binding'], $challengeId, (int) $idx, $sample, (string) $sha256, $info['remaining_seconds'])) {
                $stored[] = (int) $idx;
            }
        }

        return $this->json(['ok' => true, 'stored' => $stored]);
    }

    public function verifyFace(
        Request $request,
        BorrowedDeviceAuthorizationService $service,
        AccountLockoutService $lockout
    ): JsonResponse {
        $request->validate([
            'face_challenge' => ['required', 'string', 'size:64'],
            'live_frames' => ['required_without:frames_by_index', 'nullable', 'array', 'size:' . FaceAttendanceChallenge::FRAME_COUNT],
            'live_frames.*' => ['required', 'string', 'max:' . FaceAttendanceChallenge::MAX_FRAME_LENGTH],
            'frames_by_index' => ['required_without:live_frames', 'nullable', 'array', 'min:1', 'max:' . FaceAttendanceChallenge::FRAME_COUNT],
            'frames_by_index.*' => ['required', 'string', 'max:' . FaceAttendanceChallenge::MAX_FRAME_LENGTH],
            ...FaceAttendanceChallenge::turnFrameRules(),
        ]);

        $user = $service->pendingUser($request);
        if (!$user) {
            return $this->json([
                'success' => false,
                'code' => 'AUTHORIZATION_EXPIRED',
                'message' => 'Device authorization required. Please sign in again.',
            ], 401);
        }

        if ($lockout->isUserLocked($user)) {
            return $this->json([
                'success' => false,
                'code' => 'TOO_MANY_ATTEMPTS',
                'message' => 'Too many verification attempts. Please try again later.',
            ], 429);
        }

        $matcher = app(LiveProfileFaceMatcher::class);
        if (!$matcher->attendanceReady()) {
            return $this->json([
                'success' => false,
                'code' => 'VERIFICATION_SERVICE_UNAVAILABLE',
                'message' => 'Verification service unavailable. Please try again later or ask your instructor for help.',
            ], 503);
        }

        $limiter = app(FaceVerificationAttemptLimiter::class);
        if ($limiter->isLocked($user, 0)) {
            $seconds = max(1, $limiter->secondsUntilRetry($user, 0));
            $minutes = max(1, (int) ceil($seconds / 60));
            return $this->json([
                'success' => false,
                'code' => 'TOO_MANY_ATTEMPTS',
                'message' => "Too many verification attempts. Please wait {$minutes} minute(s) before trying again.",
                'retry_after' => $seconds,
            ], 429);
        }

        $challengeService = app(FaceAttendanceChallenge::class);
        $audit = app(BiometricVerificationAuditService::class);

        $lockedResponse = Cache::lock($challengeService->loginLockKey($user), 30)->get(function () use (
            $request,
            $user,
            $service,
            $matcher,
            $limiter,
            $challengeService,
            $audit
        ): JsonResponse {
            if ($limiter->isLocked($user, 0)) {
                return $this->json([
                    'success' => false,
                    'code' => 'TOO_MANY_ATTEMPTS',
                    'message' => 'Too many verification attempts. Please try again later.',
                ], 429);
            }

            $challengeId = (string) $request->input('face_challenge');
            $binding = $challengeService->bindingForLogin($request);
            $turns = $challengeService->inspectForLogin($request, $user)['turns'] ?? [];
            $poses = $challengeService->consumeForLogin($request, $user);
            $frames = $request->input('live_frames', []);
            $rawIndexed = $request->input('frames_by_index');
            $useChunked = is_array($rawIndexed) && $rawIndexed !== []
                && (!is_array($frames) || count($frames) !== FaceAttendanceChallenge::FRAME_COUNT);
            $chunkStore = app(FaceChallengeChunkStore::class);

            if (!$poses || (!$useChunked && count((array) $frames) !== FaceAttendanceChallenge::FRAME_COUNT)) {
                if ($binding !== null) {
                    $chunkStore->forgetAll((int) $user->id, $binding, $challengeId);
                }
                $audit->record($user, $request, 0, false, 'device_auth_invalid_challenge');
                $limiter->recordFailure($user, 0);
                app(DeviceSecurityAuditService::class)->record(
                    $user,
                    'device_auth_face_failed',
                    'failed',
                    'Face verification challenge expired or capture was incomplete.',
                    'face',
                    null,
                    $request
                );

                return $this->json([
                    'success' => false,
                    'code' => 'FACE_CHALLENGE_INVALID',
                    'message' => 'The camera check expired or was incomplete. Start face verification again.',
                ], 422);
            }

            try {
                $turnFailure = $turns === [] ? null : $matcher->rejectHeadTurns($user, $request->input('turn_frames'), $turns);
                if ($turnFailure !== null) {
                    $result = $turnFailure;
                } elseif ($useChunked && $binding !== null) {
                    $cached = $chunkStore->peekAll((int) $user->id, $binding, $challengeId);
                    $remaining = [];
                    foreach ($rawIndexed as $k => $v) {
                        if (is_int($k) && is_string($v) && $k >= 0 && $k < FaceAttendanceChallenge::FRAME_COUNT) {
                            $remaining[$k] = $v;
                        }
                    }
                    $result = $matcher->verifyAttendanceChunked($user, $remaining, $cached, $poses);
                } else {
                    if ($binding !== null) {
                        $chunkStore->forgetAll((int) $user->id, $binding, $challengeId);
                    }
                    $result = $matcher->verifyAttendance($user, (array) $frames, $poses);
                }
            } finally {
                if ($binding !== null) {
                    $chunkStore->forgetAll((int) $user->id, $binding, $challengeId);
                }
            }

            $code = (string) ($result['code'] ?? 'MATCHER_UNAVAILABLE');
            app(FaceLivenessShadow::class)->later(
                $user,
                $useChunked ? (array) $rawIndexed : (array) $frames,
                $challengeId,
                'final',
                $code
            );
            $verified = ($result['match'] ?? false) === true && ($result['liveness_passed'] ?? false) === true;

            if (!$verified) {
                $audit->record($user, $request, 0, false, 'device_auth_' . strtolower($code), $result['similarity'] ?? null);
                if ($limiter::countsAsAttempt($code)) {
                    $limiter->recordFailure($user, 0);
                }
                app(DeviceSecurityAuditService::class)->record(
                    $user,
                    'device_auth_face_failed',
                    'failed',
                    'Live face verification rejected (' . $this->friendlyFaceFailure($code) . ').',
                    'face',
                    null,
                    $request
                );

                $status = $code === 'MATCHER_UNAVAILABLE' ? 503 : (in_array($code, ['BIOMETRIC_MISMATCH', 'LIVENESS_FAILED'], true) ? 401 : 422);

                return $this->json([
                    'success' => false,
                    'code' => $code,
                    'message' => ($result['enrollment_update_suggested'] ?? false) === true
                        ? (string) $result['message']
                        : $this->friendlyFaceFailure($code, (string) ($result['message'] ?? '')),
                ], $status);
            }

            $limiter->clear($user, 0);
            $audit->record($user, $request, 0, true, 'device_auth_face_match', $result['similarity'] ?? null);
            $methods = $service->markFaceVerified($request, $user);

            if (! $service->requiresCodeAfterFace($user)) {
                return $this->json([
                    'success' => true,
                    'code' => 'FACE_VERIFIED',
                    'title' => 'Face Verification Successful',
                    'message' => 'Your identity has been verified. Opening your dashboard…',
                    'redirect' => $service->completeWithFace($request, $user),
                ]);
            }

            return $this->json([
                'success' => true,
                'code' => 'FACE_VERIFIED',
                'title' => 'Face Verification Successful',
                'message' => 'Your identity has been successfully verified. Complete one additional security verification to authorize this device.',
                'methods' => $methods,
            ]);
        });

        if ($lockedResponse === null) {
            return $this->json([
                'success' => false,
                'code' => 'VERIFICATION_IN_PROGRESS',
                'message' => 'Face verification in progress. Please wait a moment.',
            ], 429);
        }

        return $lockedResponse;
    }

    public function sendOtp(Request $request, BorrowedDeviceAuthorizationService $service): JsonResponse
    {
        $data = $request->validate([
            'channel' => ['required', 'string', 'in:sms,email'],
        ]);

        $user = $service->pendingUser($request);
        if (!$user) {
            return $this->json([
                'success' => false,
                'code' => 'AUTHORIZATION_EXPIRED',
                'message' => 'Device authorization required. Please sign in again.',
            ], 401);
        }

        $outcome = $service->sendOtp($request, $user, $data['channel']);

        return $this->json(array_merge([
            'success' => $outcome['ok'],
            'code' => $outcome['code'],
            'message' => $outcome['message'],
        ], $outcome['data'] ?? []), $outcome['status']);
    }

    public function verifyOtp(Request $request, BorrowedDeviceAuthorizationService $service): JsonResponse
    {
        $data = $request->validate([
            'channel' => ['required', 'string', 'in:sms,email'],
            'otp' => ['required', 'string', 'max:12'],
        ]);

        $user = $service->pendingUser($request);
        if (!$user) {
            return $this->json([
                'success' => false,
                'code' => 'AUTHORIZATION_EXPIRED',
                'message' => 'Device authorization required. Please sign in again.',
            ], 401);
        }

        $outcome = $service->verifyOtp($request, $user, $data['channel'], $data['otp']);

        return $this->json(array_merge([
            'success' => $outcome['ok'],
            'code' => $outcome['code'],
            'message' => $outcome['message'],
        ], $outcome['data'] ?? []), $outcome['status']);
    }

    public function verifyRecoveryCode(Request $request, BorrowedDeviceAuthorizationService $service): JsonResponse
    {
        $data = $request->validate([
            'recovery_code' => ['required', 'string', 'max:32'],
        ]);

        $user = $service->pendingUser($request);
        if (!$user) {
            return $this->json([
                'success' => false,
                'code' => 'AUTHORIZATION_EXPIRED',
                'message' => 'Device authorization required. Please sign in again.',
            ], 401);
        }

        $outcome = $service->verifyRecoveryCode($request, $user, $data['recovery_code']);

        return $this->json(array_merge([
            'success' => $outcome['ok'],
            'code' => $outcome['code'],
            'message' => $outcome['message'],
        ], $outcome['data'] ?? []), $outcome['status']);
    }

    public function complete(Request $request)
    {
        $completed = $request->session()->get(BorrowedDeviceAuthorizationService::COMPLETED_SESSION_KEY);
        if (!is_array($completed) || empty($completed['target_url'])) {
            return redirect()->route('home');
        }

        return response()
            ->view('auth.device-authorization-complete', [
                'targetUrl' => (string) $completed['target_url'],
                'method' => (string) ($completed['method'] ?? 'otp'),
                'idleMinutes' => (int) config('device_usage.temporary_idle_minutes', 15),
                'maxHours' => (int) config('device_usage.temporary_max_hours', 8),
            ])
            ->header('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0, private')
            ->header('Pragma', 'no-cache');
    }

    private function friendlyFaceFailure(string $code, string $fallback = ''): string
    {
        return match ($code) {
            'BIOMETRIC_MISMATCH', 'IDENTITY_UNCERTAIN' => 'Face mismatch. The captured face did not match your registered biometric profile.',
            'LIVENESS_FAILED' => 'We could not confirm a live person. Face a lamp or window, sit a little closer, and use the live camera, not a photo or screen.',
            'LIVENESS_UNCERTAIN', 'LIVENESS_MOTION_INSUFFICIENT' =>
                $fallback !== '' ? $fallback : 'Live presence could not be confirmed. Face an even light, blink naturally and retry.',
            'LIVE_FACE_POSITION', 'LIVE_POSE_MISMATCH', 'LIVE_FACE_NOT_FOUND', 'LIVE_FACE_TOO_SMALL', 'LIVE_FACE_TOO_CLOSE', 'LIVE_MULTIPLE_FACES', 'LIVE_FRAME_INCONSISTENT' =>
                $fallback !== '' ? $fallback : 'Face positioning incorrect. Keep only your full face in the middle of the picture and look straight ahead.',
            'LIVE_IMAGE_BLURRY', 'LIVE_IMAGE_LIGHTING', 'LIVE_IMAGE_QUALITY', 'LIVE_FACE_OBSTRUCTED', 'LIVE_IMAGE_UNREADABLE', 'INVALID_LIVE_FRAME' =>
                $fallback !== '' ? $fallback : 'Face image quality insufficient. Ensure good lighting, steady focus, and keep your eyes, nose, and mouth visible.',
            'HEAD_TURN_FAILED', 'HEAD_TURN_REQUIRED' => $fallback,
            'MATCHER_UNAVAILABLE' => 'Verification service unavailable. Please try again shortly or ask your instructor for help.',
            default => $fallback !== '' ? $fallback : 'Authorization failed. Please try face verification again.',
        };
    }

    private function json(array $payload, int $status = 200): JsonResponse
    {
        return response()->json($payload, $status)->header('Cache-Control', 'private, no-store, max-age=0');
    }
}
