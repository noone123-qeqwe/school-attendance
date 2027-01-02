<?php

namespace App\Services\Biometric;

use App\Models\FaceBiometricEnrollment;
use App\Models\FaceBiometricSession;
use App\Models\PeerFaceEnrollment;
use App\Models\User;
use App\Services\BiometricAuthenticationLogService;
use App\Services\BiometricVerificationAuditService;
use App\Services\FaceAttendanceChallenge;
use App\Services\FaceAttendanceConsent;
use App\Services\FaceEnrollmentAdvisor;
use App\Services\FaceEvidenceGuard;
use App\Services\FaceReferenceEmbeddingCache;
use App\Services\FeatureFlagService;
use App\Exceptions\FaceAlreadyRegisteredException;
use App\Services\FaceOwnershipGuard;
use App\Services\FaceTwinService;
use App\Services\LiveProfileFaceMatcher;
use App\Services\ProfileFaceEnrollmentService;
use App\Services\ProfileFacePhotoService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Unified orchestration layer bridging web, Android, and iOS clients to the centralized
 * Go biometric backend (FaceTec 3D Liveness / Amazon Rekognition Face Liveness) while
 * maintaining backwards-compatible encrypted enrollment persistence and strict fail-closed rules.
 */
class FaceBiometricOrchestrator
{
    public const PROVIDER_FACETEC = 'facetec';
    public const PROVIDER_AWS_REKOGNITION = 'aws_rekognition';
    public const PROVIDER_LOCAL_LIVE = 'local_live';

    public function __construct(
        private GoBiometricClient $goClient,
        private ProfileFacePhotoService $photos,
        private FaceReferenceEmbeddingCache $embeddingCache,
        private FaceAttendanceConsent $consent,
        private BiometricAuthenticationLogService $authLog,
        private BiometricVerificationAuditService $audit,
    ) {
    }

    /**
     * Resolve the active single liveness provider for this deployment.
     * Never silently substitutes a weaker method when FaceTec or AWS Rekognition is configured.
     */
    public function activeProvider(): string
    {
        $configured = strtolower(trim((string) config('biometric.face_provider', 'auto')));
        if (in_array($configured, [self::PROVIDER_FACETEC, self::PROVIDER_AWS_REKOGNITION], true)) {
            return $configured;
        }
        if ($this->goClient->isEnabled()) {
            return self::PROVIDER_FACETEC;
        }

        return self::PROVIDER_LOCAL_LIVE;
    }

    public function usesGoBackend(): bool
    {
        $provider = $this->activeProvider();
        return in_array($provider, [self::PROVIDER_FACETEC, self::PROVIDER_AWS_REKOGNITION], true);
    }

    /**
     * Authoritative backend enrollment status for GET /api/biometrics/face/enroll/status.
     *
     * @return array<string, mixed>
     */
    public function enrollmentStatus(User $user, Request $request): array
    {
        $featureEnabled = app(FeatureFlagService::class)->enabled('feature.face_verification');
        $provider = $this->activeProvider();

        $record = FaceBiometricEnrollment::query()
            ->select(['user_id', 'status', 'provider', 'reference_format', 'sample_count', 'updated_at', 'revoked_at'])
            ->find($user->id);
        $photoRecord = $this->photos->cameraEnrollmentRecord($user);
        $hasCameraPhoto = $photoRecord !== null;

        $goStatus = null;
        if ($this->usesGoBackend() && $this->goClient->isEnabled()) {
            $resp = $this->goClient->request(
                'GET',
                '/api/biometrics/face/enroll/status',
                null,
                (string) $user->id,
                (string) $user->role,
                $this->deviceIdentifier($request),
                (string) ($request->header('X-Request-ID') ?? '')
            );
            if ($resp['ok']) {
                $goStatus = $resp['data'];
            }
        }

        $enrolled = ($record !== null && $record->isEnrolled())
            || $hasCameraPhoto
            || ($goStatus !== null && ($goStatus['enrolled'] ?? false) === true);

        $enrolledAt = $record?->updated_at
            ?? $photoRecord?->updated_at
            ?? (is_string($goStatus['enrolled_at'] ?? null) ? $goStatus['enrolled_at'] : null);

        $providerConfigured = $this->usesGoBackend()
            ? ($this->goClient->isEnabled() && ($goStatus === null || ($goStatus['provider_configured'] ?? true) === true))
            : app(LiveProfileFaceMatcher::class)->attendanceReady();

        return [
            'success' => true,
            'enrolled' => $enrolled,
            'update_suggested' => $hasCameraPhoto && app(FaceEnrollmentAdvisor::class)->updateSuggested((int) $user->id),
            'status' => $enrolled ? 'enrolled' : 'not_enrolled',
            'feature_enabled' => $featureEnabled,
            'provider' => $record?->provider ?? ($goStatus['provider'] ?? $provider),
            'active_provider' => $provider,
            'provider_configured' => $providerConfigured,
            'reference_format' => $record?->reference_format
                ?? ($goStatus['reference_format'] ?? ($hasCameraPhoto ? 'sface-f32le-v1' : null)),
            'sample_count' => $record?->sample_count ?? ($hasCameraPhoto ? FaceAttendanceChallenge::ENROLL_COUNT : 0),
            'consent_approved' => $user->isStudent() ? $this->consent->approved($user) : $enrolled,
            'enrolled_at' => $enrolledAt instanceof \DateTimeInterface ? $enrolledAt->toIso8601String() : $enrolledAt,
            'enrolled_date_display' => $enrolledAt instanceof \DateTimeInterface
                ? $enrolledAt->format('F j, Y')
                : null,
            'has_preview_photo' => $hasCameraPhoto,
            'preview_photo_url' => $hasCameraPhoto ? route('profile.face.enrollment.photo') : null,
            'capabilities' => $this->clientCapabilities($provider, $providerConfigured, $goStatus['capabilities'] ?? null),
        ];
    }

    /**
     * Create a fresh single-use enrollment session (POST /api/biometrics/face/enroll/session).
     *
     * @param  array<string, mixed>  $input
     * @return array{status: int, body: array<string, mixed>}
     */
    public function createEnrollmentSession(User $user, Request $request, array $input): array
    {
        if (!app(FeatureFlagService::class)->enabled('feature.face_verification')) {
            return $this->fail(BiometricErrorCode::LIVENESS_SESSION_CREATION_FAILED, 'Face registration is currently unavailable.', 503);
        }

        $approved = $user->isStudent() && $this->consent->approved($user);
        $consentAccepted = (bool) ($input['consent_accepted'] ?? false);
        $adultConfirmed = (bool) ($input['adult_confirmed'] ?? false);
        if (!$approved && (!$consentAccepted || ($user->isStudent() && !$adultConfirmed))) {
            return [
                'status' => 422,
                'body' => [
                    'success' => false,
                    'code' => 'CONSENT_REQUIRED',
                    'error_code' => BiometricErrorCode::LIVENESS_SESSION_MISMATCH,
                    'retryable' => true,
                    'message' => $user->isTeacher()
                        ? 'Please confirm consent before registering your face.'
                        : 'Adult students can give consent here. Minors need guardian consent recorded by the school.',
                ],
            ];
        }

        $replaceExisting = (bool) ($input['replace_existing'] ?? false);
        $alreadyEnrolled = $this->hasActiveEnrollment($user);
        if ($alreadyEnrolled && !$replaceExisting) {
            return [
                'status' => 409,
                'body' => [
                    'success' => false,
                    'code' => BiometricErrorCode::LIVENESS_SESSION_MISMATCH,
                    'error_code' => BiometricErrorCode::LIVENESS_SESSION_MISMATCH,
                    'retryable' => true,
                    'message' => 'Confirm that you want to replace your saved face enrollment.',
                ],
            ];
        }

        $sampleHashes = is_array($input['sample_hashes'] ?? null) ? array_values($input['sample_hashes']) : [];
        if ($sampleHashes !== [] && (count($sampleHashes) !== FaceAttendanceChallenge::ENROLL_COUNT
            || count(array_unique($sampleHashes)) !== FaceAttendanceChallenge::ENROLL_COUNT)) {
            return $this->fail(BiometricErrorCode::INSUFFICIENT_SAMPLES);
        }

        $provider = $this->activeProvider();
        $deviceId = $this->deviceIdentifier($request);
        $bindingHash = $this->sessionBindingHash($request, $user->id, $deviceId, 'enroll');
        $ttlSeconds = max(60, min(300, (int) config('biometric.face_session_ttl_seconds', 120)));

        if ($this->usesGoBackend()) {
            if (!$this->goClient->isEnabled()) {
                return $this->fail(
                    BiometricErrorCode::LIVENESS_SESSION_CREATION_FAILED,
                    'Professional live liveness service is not yet configured on this server. Use device verification or contact your administrator.',
                    503
                );
            }

            $goResp = $this->goClient->request(
                'POST',
                '/api/biometrics/face/enroll/session',
                [
                    'consent_accepted' => true,
                    'consent_version' => FaceAttendanceConsent::NOTICE_VERSION,
                    'replace_existing' => $replaceExisting,
                    'sample_hashes' => $sampleHashes,
                ],
                (string) $user->id,
                (string) $user->role,
                $deviceId,
                (string) ($request->header('X-Request-ID') ?? '')
            );

            if (!$goResp['ok']) {
                $this->authLog->record($user, null, 'face_enroll_session', 'failure', $provider, $goResp['error_code'] ?? BiometricErrorCode::LIVENESS_SESSION_CREATION_FAILED);
                return ['status' => $goResp['status'], 'body' => $goResp['data']];
            }

            $goData = $goResp['data'];
            $sessionId = (string) ($goData['session_id'] ?? ('enr_' . Str::random(24)));
            $expiresIn = (int) ($goData['expires_in_seconds'] ?? $ttlSeconds);

            FaceBiometricSession::create([
                'id' => $sessionId,
                'user_id' => $user->id,
                'purpose' => 'enroll',
                'provider' => (string) ($goData['provider'] ?? $provider),
                'provider_session_id' => (string) ($goData['provider_session_id'] ?? ''),
                'go_session_id' => (string) ($goData['session_id'] ?? ''),
                'device_fingerprint_hash' => $this->hashDevice($deviceId),
                'session_binding_hash' => $bindingHash,
                'status' => 'created',
                'consent_accepted' => true,
                'replace_existing' => $replaceExisting,
                'sample_hashes' => $sampleHashes,
                'expires_at' => now()->addSeconds($expiresIn),
            ]);

            $this->authLog->record($user, $sessionId, 'face_enroll_session', 'success', $provider);

            return [
                'status' => 200,
                'body' => [
                    'success' => true,
                    'session_id' => $sessionId,
                    'provider' => (string) ($goData['provider'] ?? $provider),
                    'provider_session_id' => (string) ($goData['provider_session_id'] ?? ''),
                    'expires_in_seconds' => $expiresIn,
                    'required_samples' => FaceAttendanceChallenge::ENROLL_COUNT,
                    'requires_live_liveness' => true,
                    'client_payload' => is_array($goData['client_payload'] ?? null) ? $goData['client_payload'] : [],
                ],
            ];
        }

        // Local live interactive capture mode (when Go external SDK is not enabled in local/dev):
        // STILL requires live camera liveness verification and never accepts a static review photo as proof of liveness.
        if (!app(LiveProfileFaceMatcher::class)->attendanceReady()) {
            return $this->fail(BiometricErrorCode::LIVENESS_SESSION_CREATION_FAILED, 'Camera verification models are temporarily unavailable.', 503);
        }

        $version = $this->embeddingCache->metadata((int) $user->id, true)['version'] ?? null;
        $challenge = app(FaceAttendanceChallenge::class)->issueForEnrollment($request, $approved, $version);
        $sessionId = 'enr_' . bin2hex(random_bytes(16));

        FaceBiometricSession::create([
            'id' => $sessionId,
            'user_id' => $user->id,
            'purpose' => 'enroll',
            'provider' => self::PROVIDER_LOCAL_LIVE,
            'provider_session_id' => $challenge['id'],
            'device_fingerprint_hash' => $this->hashDevice($deviceId),
            'session_binding_hash' => $bindingHash,
            'status' => 'created',
            'consent_accepted' => true,
            'replace_existing' => $replaceExisting,
            'sample_hashes' => $sampleHashes,
            'expires_at' => now()->addSeconds((int) $challenge['expires_in']),
        ]);

        $this->authLog->record($user, $sessionId, 'face_enroll_session', 'success', self::PROVIDER_LOCAL_LIVE);

        return [
            'status' => 200,
            'body' => [
                'success' => true,
                'session_id' => $sessionId,
                'provider' => self::PROVIDER_LOCAL_LIVE,
                'provider_session_id' => $challenge['id'],
                'expires_in_seconds' => (int) $challenge['expires_in'],
                'required_samples' => FaceAttendanceChallenge::ENROLL_COUNT,
                'min_elapsed_ms' => (int) $challenge['min_elapsed_ms'],
                'requires_live_liveness' => true,
                'client_payload' => [
                    'sdk' => self::PROVIDER_LOCAL_LIVE,
                    'mode' => 'enroll',
                    'challenge_id' => $challenge['id'],
                    'frame_count' => (int) $challenge['frame_count'],
                    'min_elapsed_ms' => (int) $challenge['min_elapsed_ms'],
                ],
            ],
        ];
    }

    /**
     * Complete enrollment after genuine live liveness capture (POST /api/biometrics/face/enroll/complete).
     *
     * @param  array<string, mixed>  $input
     * @return array{status: int, body: array<string, mixed>}
     */
    public function completeEnrollment(User $user, Request $request, array $input): array
    {
        $sessionId = trim((string) ($input['session_id'] ?? ''));
        $deviceId = $this->deviceIdentifier($request);
        $bindingHash = $this->sessionBindingHash($request, $user->id, $deviceId, 'enroll');

        $claimed = $this->claimLocalSession($sessionId, $user->id, 'enroll', $bindingHash);
        if (!$claimed['ok']) {
            $this->authLog->record($user, $sessionId, 'face_enroll_complete', 'failure', $this->activeProvider(), $claimed['error_code']);
            return $this->fail($claimed['error_code']);
        }
        /** @var FaceBiometricSession $session */
        $session = $claimed['session'];

        if (in_array($session->provider, [self::PROVIDER_FACETEC, self::PROVIDER_AWS_REKOGNITION], true)) {
            return $this->completeGoEnrollment($user, $request, $session, $input);
        }

        return $this->completeLocalEnrollment($user, $request, $session, $input);
    }

    /**
     * Create a fresh verification session for sign-in, QR attendance, or device authorization
     * (POST /api/biometrics/face/verify/session).
     *
     * @return array{status: int, body: array<string, mixed>}
     */
    public function createVerificationSession(User $user, Request $request, string $purpose = 'verify_login'): array
    {
        if (!app(FeatureFlagService::class)->enabled('feature.face_verification')) {
            return $this->fail(BiometricErrorCode::LIVENESS_SESSION_CREATION_FAILED, 'Face verification is currently unavailable.', 503);
        }

        if (!$this->hasActiveEnrollment($user)) {
            return [
                'status' => 404,
                'body' => [
                    'success' => false,
                    'code' => 'FACE_LOGIN_UNAVAILABLE',
                    'error_code' => BiometricErrorCode::FACE_MATCH_FAILED,
                    'retryable' => false,
                    'message' => 'No registered face profile was found for those sign-in details. Sign in with your password and register your face in Settings.',
                ],
            ];
        }

        $provider = $this->activeProvider();
        $deviceId = $this->deviceIdentifier($request);
        $bindingHash = $this->sessionBindingHash($request, $user->id, $deviceId, $purpose);

        if ($this->usesGoBackend()) {
            if (!$this->goClient->isEnabled()) {
                return $this->fail(BiometricErrorCode::LIVENESS_SESSION_CREATION_FAILED, 'Live face verification service is unavailable.', 503);
            }

            $goResp = $this->goClient->request(
                'POST',
                '/api/biometrics/face/verify/session',
                ['purpose' => $purpose],
                (string) $user->id,
                (string) $user->role,
                $deviceId,
                (string) ($request->header('X-Request-ID') ?? '')
            );

            if (!$goResp['ok']) {
                $this->audit->record($user, $request, 0, false, strtolower($goResp['error_code'] ?? 'verify_session_failed'));
                return ['status' => $goResp['status'], 'body' => $goResp['data']];
            }

            $goData = $goResp['data'];
            $sessionId = (string) ($goData['session_id'] ?? ('ver_' . Str::random(24)));
            $expiresIn = (int) ($goData['expires_in_seconds'] ?? 120);

            FaceBiometricSession::create([
                'id' => $sessionId,
                'user_id' => $user->id,
                'purpose' => $purpose,
                'provider' => (string) ($goData['provider'] ?? $provider),
                'provider_session_id' => (string) ($goData['provider_session_id'] ?? ''),
                'go_session_id' => (string) ($goData['session_id'] ?? ''),
                'device_fingerprint_hash' => $this->hashDevice($deviceId),
                'session_binding_hash' => $bindingHash,
                'status' => 'created',
                'expires_at' => now()->addSeconds($expiresIn),
            ]);

            return [
                'status' => 200,
                'body' => [
                    'success' => true,
                    'session_id' => $sessionId,
                    'provider' => (string) ($goData['provider'] ?? $provider),
                    'provider_session_id' => (string) ($goData['provider_session_id'] ?? ''),
                    'purpose' => $purpose,
                    'expires_in_seconds' => $expiresIn,
                    'client_payload' => is_array($goData['client_payload'] ?? null) ? $goData['client_payload'] : [],
                ],
            ];
        }

        if (!app(LiveProfileFaceMatcher::class)->attendanceReady()) {
            return $this->fail(BiometricErrorCode::LIVENESS_SESSION_CREATION_FAILED, 'Live face verification is unavailable on this server right now.', 503);
        }

        $challenge = app(FaceAttendanceChallenge::class)->issueForLogin($request, $user);
        $sessionId = 'ver_' . bin2hex(random_bytes(16));
        FaceBiometricSession::create([
            'id' => $sessionId,
            'user_id' => $user->id,
            'purpose' => $purpose,
            'provider' => self::PROVIDER_LOCAL_LIVE,
            'provider_session_id' => $challenge['id'],
            'device_fingerprint_hash' => $this->hashDevice($deviceId),
            'session_binding_hash' => $bindingHash,
            'status' => 'created',
            'expires_at' => now()->addSeconds((int) $challenge['expires_in']),
        ]);

        return [
            'status' => 200,
            'body' => [
                'success' => true,
                'session_id' => $sessionId,
                'provider' => self::PROVIDER_LOCAL_LIVE,
                'provider_session_id' => $challenge['id'],
                'purpose' => $purpose,
                'expires_in_seconds' => (int) $challenge['expires_in'],
                'face_challenge' => $challenge,
                'client_payload' => [
                    'sdk' => self::PROVIDER_LOCAL_LIVE,
                    'mode' => 'verify',
                    'challenge_id' => $challenge['id'],
                    'frame_count' => (int) $challenge['frame_count'],
                    'poses' => $challenge['poses'],
                    'min_elapsed_ms' => (int) $challenge['min_elapsed_ms'],
                ],
            ],
        ];
    }

    /**
     * Complete face verification after live liveness capture (POST /api/biometrics/face/verify/complete).
     *
     * @param  array<string, mixed>  $input
     * @return array{status: int, body: array<string, mixed>, verified: bool}
     */
    public function completeVerification(User $user, Request $request, array $input, string $purpose = 'verify_login'): array
    {
        $sessionId = trim((string) ($input['session_id'] ?? ''));
        $deviceId = $this->deviceIdentifier($request);
        $bindingHash = $this->sessionBindingHash($request, $user->id, $deviceId, $purpose);

        $claimed = $this->claimLocalSession($sessionId, $user->id, $purpose, $bindingHash);
        if (!$claimed['ok']) {
            $this->audit->record($user, $request, 0, false, strtolower($claimed['error_code']));
            $failed = $this->fail($claimed['error_code']);
            return $failed + ['verified' => false];
        }
        /** @var FaceBiometricSession $session */
        $session = $claimed['session'];

        if (!app(FaceTwinService::class)->mayUseThisPhone($request, $user)) {
            $this->finishSession($session, 'failed', BiometricErrorCode::FACE_MATCH_FAILED, false, false);

            return $this->fail(
                BiometricErrorCode::FACE_MATCH_FAILED,
                app(LiveProfileFaceMatcher::class)->message('TWIN_PHONE_REQUIRED')
            ) + ['verified' => false];
        }

        if (in_array($session->provider, [self::PROVIDER_FACETEC, self::PROVIDER_AWS_REKOGNITION], true)) {
            $goResp = $this->goClient->request(
                'POST',
                '/api/biometrics/face/verify/complete',
                [
                    'session_id' => $session->go_session_id ?: $session->id,
                    'provider_session_id' => (string) ($input['provider_session_id'] ?? $session->provider_session_id),
                    'purpose' => $purpose,
                    'face_scan' => (string) ($input['face_scan'] ?? ''),
                    'audit_trail_image' => (string) ($input['audit_trail_image'] ?? ''),
                    'low_quality_audit_trail_image' => (string) ($input['low_quality_audit_trail_image'] ?? ''),
                    'client_user_agent' => (string) ($input['client_user_agent'] ?? $request->userAgent()),
                ],
                (string) $user->id,
                (string) $user->role,
                $deviceId,
                (string) ($request->header('X-Request-ID') ?? '')
            );

            if (!$goResp['ok'] || ($goResp['data']['verified'] ?? false) !== true) {
                $errCode = $goResp['error_code'] ?? BiometricErrorCode::LIVENESS_VERIFICATION_FAILED;
                // The provider only compares faces after its liveness check has passed.
                $mismatch = !$goResp['ok'] && $errCode === BiometricErrorCode::FACE_MATCH_FAILED;
                $this->finishSession($session, 'failed', $errCode, $mismatch, false);
                $this->audit->record($user, $request, 0, false, strtolower($errCode));
                $this->authLog->record($user, $session->id, 'face_verify', 'failure', $session->provider, $errCode);
                $body = $goResp['data'];
                if ($mismatch && app(FaceEnrollmentAdvisor::class)->recordProviderResult((int) $user->id, false)) {
                    $body['message'] = app(LiveProfileFaceMatcher::class)->message('ENROLLMENT_UPDATE_SUGGESTED');
                }
                return ['status' => $goResp['status'], 'body' => $body, 'verified' => false];
            }

            $data = $goResp['data'];
            $this->finishSession($session, 'completed', null, true, true);
            app(FaceEnrollmentAdvisor::class)->recordProviderResult((int) $user->id, true);
            $this->audit->record($user, $request, 0, true, '');
            $this->authLog->record($user, $session->id, 'face_verify', 'success', $session->provider);

            return [
                'status' => 200,
                'verified' => true,
                'body' => [
                    'success' => true,
                    'verified' => true,
                    'provider' => $session->provider,
                    'purpose' => $purpose,
                    'liveness' => $data['liveness'] ?? ['passed' => true, 'provider' => $session->provider],
                    'matching' => $data['matching'] ?? ['evaluated' => true, 'passed' => true, 'provider' => $session->provider],
                    'scan_result_blob' => $data['scan_result_blob'] ?? null,
                    'message' => 'Live face liveness and identity verified.',
                ],
            ];
        }

        // This older local path has no head turns, so it cannot sign in an account that needs them.
        if ($purpose === 'verify_login' && $request->hasSession()
            && app(FaceAttendanceChallenge::class)->needsHeadTurns($user)
            && !app(\App\Services\LoginDeviceProof::class)->isRecognized($request, $user)) {
            $this->finishSession($session, 'failed', BiometricErrorCode::INCOMPLETE_CAPTURE, false, false);

            return $this->fail(
                BiometricErrorCode::INCOMPLETE_CAPTURE,
                app(LiveProfileFaceMatcher::class)->message('HEAD_TURN_REQUIRED')
            ) + ['verified' => false];
        }

        // Local live verification path (strictly requires 5 live frontal frames & valid challenge)
        $frames = $input['live_frames'] ?? [];
        if (!is_array($frames) || count($frames) !== FaceAttendanceChallenge::FRAME_COUNT) {
            $this->finishSession($session, 'failed', BiometricErrorCode::INCOMPLETE_CAPTURE, false, false);
            return $this->fail(BiometricErrorCode::INCOMPLETE_CAPTURE) + ['verified' => false];
        }

        $result = app(LiveProfileFaceMatcher::class)->verifyAttendance(
            $user,
            $frames,
            array_fill(0, FaceAttendanceChallenge::FRAME_COUNT, 'front')
        );

        $livenessPassed = ($result['liveness_passed'] ?? false) === true;
        $matchPassed = ($result['match'] ?? false) === true;

        if (!$livenessPassed || !$matchPassed) {
            $canonical = BiometricErrorCode::fromLegacyCode((string) ($result['code'] ?? 'BACKEND_VERIFICATION_ERROR'));
            $this->finishSession($session, 'failed', $canonical, $livenessPassed, $matchPassed);
            $this->audit->record($user, $request, 0, false, strtolower($canonical));
            $this->authLog->record($user, $session->id, 'face_verify', 'failure', self::PROVIDER_LOCAL_LIVE, $canonical);

            return [
                'status' => BiometricErrorCode::httpStatus($canonical),
                'verified' => false,
                'body' => BiometricErrorCode::payload($canonical, (string) ($result['message'] ?? ''), (string) ($result['code'] ?? $canonical)),
            ];
        }

        $this->finishSession($session, 'completed', null, true, true);
        $this->audit->record($user, $request, 0, true, '');
        $this->authLog->record($user, $session->id, 'face_verify', 'success', self::PROVIDER_LOCAL_LIVE);

        return [
            'status' => 200,
            'verified' => true,
            'body' => [
                'success' => true,
                'verified' => true,
                'provider' => self::PROVIDER_LOCAL_LIVE,
                'purpose' => $purpose,
                'liveness' => [
                    'passed' => true,
                    'provider' => self::PROVIDER_LOCAL_LIVE,
                    'status' => 'LIVENESS_VERIFIED',
                ],
                'matching' => [
                    'evaluated' => true,
                    'passed' => true,
                    'provider' => self::PROVIDER_LOCAL_LIVE,
                ],
                'message' => 'Live face liveness and identity verified.',
            ],
        ];
    }

    /**
     * Cancel an active biometric session (POST /api/biometrics/face/session/cancel).
     *
     * @return array{status: int, body: array<string, mixed>}
     */
    public function cancelSession(User $user, Request $request, string $sessionId): array
    {
        $session = FaceBiometricSession::query()
            ->where('id', trim($sessionId))
            ->where('user_id', $user->id)
            ->first();

        if (!$session) {
            return $this->fail(BiometricErrorCode::LIVENESS_SESSION_MISMATCH);
        }

        if (in_array($session->status, ['created', 'in_progress'], true)) {
            $session->forceFill([
                'status' => 'cancelled',
                'completed_at' => now(),
            ])->save();
        }

        if ($session->go_session_id && $this->goClient->isEnabled()) {
            $this->goClient->request(
                'POST',
                '/api/biometrics/face/session/cancel',
                ['session_id' => $session->go_session_id],
                (string) $user->id,
                (string) $user->role,
                $this->deviceIdentifier($request)
            );
        }

        $this->authLog->record($user, $session->id, 'face_session_cancel', 'cancelled', $session->provider);

        return [
            'status' => 200,
            'body' => [
                'success' => true,
                'session_id' => $session->id,
                'status' => 'cancelled',
            ],
        ];
    }

    /**
     * Revoke and securely delete a user's biometric enrollment (DELETE /api/biometrics/face/enrollment).
     *
     * @return array{status: int, body: array<string, mixed>}
     */
    public function revokeEnrollment(User $user, Request $request, string $reason = 'user_revoked'): array
    {
        $deviceId = $this->deviceIdentifier($request);
        if ($this->usesGoBackend() && $this->goClient->isEnabled()) {
            $goResp = $this->goClient->request(
                'DELETE',
                '/api/biometrics/face/enrollment',
                ['reason' => $reason],
                (string) $user->id,
                (string) $user->role,
                $deviceId
            );
            if (!$goResp['ok']) {
                return ['status' => $goResp['status'], 'body' => $goResp['data']];
            }
        }

        try {
            DB::transaction(function () use ($user, $reason): void {
                $this->photos->delete($user);
                FaceBiometricEnrollment::query()
                    ->where('user_id', $user->id)
                    ->update([
                        'status' => 'revoked',
                        'template_ciphertext' => null,
                        'reference_sha256' => null,
                        'revoked_at' => now(),
                        'revoked_reason' => mb_substr($reason, 0, 120),
                    ]);
                PeerFaceEnrollment::query()
                    ->where('user_id', $user->id)
                    ->whereNull('revoked_at')
                    ->update(['revoked_at' => now()]);
                activity('biometric')
                    ->causedBy($user)
                    ->withProperties(['reason' => $reason])
                    ->log('Revoked face biometric enrollment');
            });
        } catch (\Throwable $e) {
            Log::error('Biometric enrollment revocation failed', ['user_id' => $user->id, 'exception' => $e::class]);
            return $this->fail(BiometricErrorCode::BIOMETRIC_STORAGE_FAILED);
        }

        $this->authLog->record($user, null, 'face_enroll_revoke', 'success', $this->activeProvider());

        return [
            'status' => 200,
            'body' => [
                'success' => true,
                'enrolled' => false,
                'status' => 'not_enrolled',
                'message' => 'Your biometric face registration has been permanently deleted.',
            ],
        ];
    }

    /** @return array{status: int, body: array<string, mixed>} */
    private function completeGoEnrollment(User $user, Request $request, FaceBiometricSession $session, array $input): array
    {
        $sampleImages = is_array($input['sample_images'] ?? null) ? array_values($input['sample_images']) : [];
        $goPayload = [
            'session_id' => $session->go_session_id ?: $session->id,
            'provider_session_id' => (string) ($input['provider_session_id'] ?? $session->provider_session_id),
            'face_scan' => (string) ($input['face_scan'] ?? ''),
            'audit_trail_image' => (string) ($input['audit_trail_image'] ?? ''),
            'low_quality_audit_trail_image' => (string) ($input['low_quality_audit_trail_image'] ?? ''),
            'client_user_agent' => (string) ($input['client_user_agent'] ?? $request->userAgent()),
            'sample_images' => $sampleImages,
        ];

        $goResp = $this->goClient->request(
            'POST',
            '/api/biometrics/face/enroll/complete',
            $goPayload,
            (string) $user->id,
            (string) $user->role,
            $this->deviceIdentifier($request),
            (string) ($request->header('X-Request-ID') ?? '')
        );

        if (!$goResp['ok'] || ($goResp['data']['enrolled'] ?? false) !== true) {
            $errCode = $goResp['error_code'] ?? BiometricErrorCode::LIVENESS_VERIFICATION_FAILED;
            $this->finishSession($session, 'failed', $errCode, false, false);
            $this->authLog->record($user, $session->id, 'face_enroll_complete', 'failure', $session->provider, $errCode);
            return ['status' => $goResp['status'], 'body' => $goResp['data']];
        }

        $data = $goResp['data'];
        $previewBytes = $this->extractPreviewBytes($input['audit_trail_image'] ?? ($sampleImages[0] ?? null));

        try {
            $enrollment = DB::transaction(function () use ($user, $session, $data, $previewBytes): FaceBiometricEnrollment {
                $lockedUser = User::query()->lockForUpdate()->findOrFail($user->id);
                if ($lockedUser->isStudent() && !$this->consent->approved($lockedUser)) {
                    $this->consent->update($lockedUser, $lockedUser, 'adult_student');
                }
                if ($previewBytes !== null) {
                    $normalized = $this->photos->normalizeForMatching($previewBytes);
                    if ($normalized !== null) {
                        $this->photos->saveCameraEnrollment($lockedUser, $normalized);
                    }
                }
                $retentionDays = max(30, (int) config('biometric.retention_days', 365));
                $record = FaceBiometricEnrollment::query()->updateOrCreate(
                    ['user_id' => $lockedUser->id],
                    [
                        'status' => 'enrolled',
                        'provider' => (string) ($data['provider'] ?? $session->provider),
                        'external_ref_id' => (string) ($data['external_ref_id'] ?? ('ext_' . $lockedUser->id . '_' . Str::random(12))),
                        'reference_format' => (string) ($data['reference_format'] ?? 'provider-3d-v1'),
                        'template_ciphertext' => Crypt::encryptString(json_encode([
                            'provider' => $data['provider'] ?? $session->provider,
                            'external_ref_id' => $data['external_ref_id'] ?? '',
                            'format' => $data['reference_format'] ?? '',
                        ], JSON_THROW_ON_ERROR)),
                        'reference_sha256' => hash('sha256', (string) ($data['external_ref_id'] ?? $lockedUser->id)),
                        'sample_count' => max(1, (int) ($data['quality']['sample_count'] ?? FaceAttendanceChallenge::ENROLL_COUNT)),
                        'consent_version' => FaceAttendanceConsent::NOTICE_VERSION,
                        'consented_at' => $session->created_at ?? now(),
                        'liveness_verified_at' => now(),
                        'retention_expires_at' => now()->addDays($retentionDays),
                        'revoked_at' => null,
                        'revoked_reason' => null,
                    ]
                );
                activity('biometric')->causedBy($lockedUser)->withProperties([
                    'provider' => $record->provider,
                    'reference_format' => $record->reference_format,
                    'consent' => true,
                    'notice_version' => FaceAttendanceConsent::NOTICE_VERSION,
                ])->log('Completed verified live face biometric enrollment');

                return $record;
            });
        } catch (\Throwable $e) {
            Log::error('Failed to persist verified biometric enrollment', ['user_id' => $user->id, 'exception' => $e::class]);
            $this->finishSession($session, 'failed', BiometricErrorCode::BIOMETRIC_STORAGE_FAILED, true, true);
            return $this->fail(BiometricErrorCode::BIOMETRIC_STORAGE_FAILED);
        }

        $this->finishSession($session, 'completed', null, true, true);
        // The saved photo keeps its version when the provider sends no preview, so end old advice here.
        app(FaceEnrollmentAdvisor::class)->recordProviderResult((int) $user->id, true);
        $this->authLog->record($user, $session->id, 'face_enroll_complete', 'success', $enrollment->provider);

        return [
            'status' => 200,
            'body' => [
                'success' => true,
                'enrolled' => true,
                'status' => 'enrolled',
                'provider' => $enrollment->provider,
                'reference_format' => $enrollment->reference_format,
                'enrolled_at' => $enrollment->updated_at?->toIso8601String(),
                'enrolled_date_display' => $enrollment->updated_at?->format('F j, Y'),
                'quality' => $data['quality'] ?? ['sample_count' => $enrollment->sample_count, 'passed' => true],
                'liveness' => $data['liveness'] ?? ['passed' => true, 'provider' => $enrollment->provider],
                'matching' => $data['matching'] ?? ['evaluated' => true, 'passed' => true, 'provider' => $enrollment->provider],
                'scan_result_blob' => $data['scan_result_blob'] ?? null,
                'message' => 'Your face was verified and registered securely.',
            ],
        ];
    }

    /** @return array{status: int, body: array<string, mixed>} */
    private function completeLocalEnrollment(User $user, Request $request, FaceBiometricSession $session, array $input): array
    {
        $rawImages = $input['sample_images'] ?? [];
        $uploadedFiles = $request->file('face_images');
        $bytesList = [];

        if (is_array($uploadedFiles) && count($uploadedFiles) === FaceAttendanceChallenge::ENROLL_COUNT) {
            foreach ($uploadedFiles as $file) {
                $bytesList[] = $file->get();
            }
        } elseif (is_array($rawImages) && count($rawImages) === FaceAttendanceChallenge::ENROLL_COUNT) {
            foreach ($rawImages as $b64) {
                $decoded = $this->extractPreviewBytes($b64);
                if ($decoded === null) {
                    $this->finishSession($session, 'failed', BiometricErrorCode::INCOMPLETE_CAPTURE, false, false);
                    return $this->fail(BiometricErrorCode::INCOMPLETE_CAPTURE);
                }
                $bytesList[] = $decoded;
            }
        } else {
            $this->finishSession($session, 'failed', BiometricErrorCode::INSUFFICIENT_SAMPLES, false, false);
            return $this->fail(BiometricErrorCode::INSUFFICIENT_SAMPLES);
        }

        // Enforce that distinct live capture samples were collected (never repeated copies of 1 static photo).
        $hashes = array_map(static fn (string $b): string => hash('sha256', $b), $bytesList);
        if (count(array_unique($hashes)) !== FaceAttendanceChallenge::ENROLL_COUNT) {
            $this->finishSession($session, 'failed', BiometricErrorCode::INSUFFICIENT_SAMPLES, false, false);
            return $this->fail(BiometricErrorCode::INSUFFICIENT_SAMPLES, 'Repeated copies of one photo cannot be used as separate samples.');
        }

        if (!app(FaceEvidenceGuard::class)->claim((int) $user->id, $hashes)) {
            $this->finishSession($session, 'failed', BiometricErrorCode::LIVENESS_VERIFICATION_FAILED, false, false);
            return $this->fail(BiometricErrorCode::LIVENESS_VERIFICATION_FAILED, 'Repeated camera frames detected. Start a new live scan.');
        }

        $views = [];
        foreach ($bytesList as $raw) {
            $normalized = $this->photos->normalizeForMatching($raw);
            if ($normalized === null) {
                $this->finishSession($session, 'failed', BiometricErrorCode::INCOMPLETE_CAPTURE, false, false);
                return $this->fail(BiometricErrorCode::INCOMPLETE_CAPTURE);
            }
            $views[] = $normalized;
        }

        $quality = app(ProfileFaceEnrollmentService::class)->validateViews($views, $user);
        if (!($quality['valid'] ?? false)) {
            $legacyCode = (string) ($quality['code'] ?? 'BACKEND_VERIFICATION_ERROR');
            $canonical = BiometricErrorCode::fromLegacyCode($legacyCode);
            $this->finishSession($session, 'failed', $canonical, false, false);
            $this->authLog->record($user, $session->id, 'face_enroll_complete', 'failure', self::PROVIDER_LOCAL_LIVE, $canonical);
            return [
                'status' => BiometricErrorCode::httpStatus($canonical),
                'body' => BiometricErrorCode::payload($canonical, (string) ($quality['message'] ?? ''), $legacyCode),
            ];
        }

        $selectedJpeg = $views[$quality['reference_index']];
        try {
            $result = app(FaceOwnershipGuard::class)->saveIfUnused($user, $quality['embeddings'] ?? null, fn () => DB::transaction(function () use ($user, $session, $selectedJpeg, $quality): array {
                $lockedUser = User::query()->lockForUpdate()->findOrFail($user->id);
                if ($lockedUser->isStudent() && !$this->consent->approved($lockedUser)) {
                    $this->consent->update($lockedUser, $lockedUser, 'adult_student');
                }
                $matchesPrevious = $this->embeddingCache->matchesCurrentEnrollment((int) $lockedUser->id, $quality['embeddings'] ?? null);
                $this->photos->saveCameraEnrollment($lockedUser, $selectedJpeg);
                $meta = $this->embeddingCache->metadata((int) $lockedUser->id, true);
                $templateCiphertext = (is_array($meta) && is_array($quality['embeddings'] ?? null))
                    ? $this->embeddingCache->encryptTemplate($meta['version'], (int) $lockedUser->id, $quality['embeddings'])
                    : null;
                $retentionDays = max(30, (int) config('biometric.retention_days', 365));
                $enrollment = FaceBiometricEnrollment::query()->updateOrCreate(
                    ['user_id' => $lockedUser->id],
                    [
                        'status' => 'enrolled',
                        'provider' => self::PROVIDER_LOCAL_LIVE,
                        'external_ref_id' => 'local_live_' . $lockedUser->id,
                        'reference_format' => 'sface-f32le-v1',
                        'template_ciphertext' => $templateCiphertext,
                        'reference_sha256' => hash('sha256', $selectedJpeg),
                        'sample_count' => FaceAttendanceChallenge::ENROLL_COUNT,
                        'consent_version' => FaceAttendanceConsent::NOTICE_VERSION,
                        'consented_at' => $session->created_at ?? now(),
                        'liveness_verified_at' => now(),
                        'retention_expires_at' => now()->addDays($retentionDays),
                        'revoked_at' => null,
                        'revoked_reason' => null,
                    ]
                );
                PeerFaceEnrollment::query()
                    ->where('user_id', $lockedUser->id)
                    ->where('verifier_subject_ref', 'local_profile_face_' . $lockedUser->id)
                    ->whereNotNull('revoked_at')
                    ->update(['revoked_at' => null, 'consented_at' => now()]);
                activity('biometric')->causedBy($lockedUser)->withProperties([
                    'provider' => self::PROVIDER_LOCAL_LIVE,
                    'consent' => true,
                    'notice_version' => FaceAttendanceConsent::NOTICE_VERSION,
                    'matches_previous_face' => $matchesPrevious,
                ])->log('Updated live camera face enrollment');

                return [
                    'meta' => $meta,
                    'enrollment' => $enrollment,
                ];
            }));
        } catch (FaceAlreadyRegisteredException) {
            $this->finishSession($session, 'failed', BiometricErrorCode::FACE_ALREADY_REGISTERED, true, false);
            $this->authLog->record($user, $session->id, 'face_enroll_complete', 'failure', self::PROVIDER_LOCAL_LIVE, BiometricErrorCode::FACE_ALREADY_REGISTERED);
            return $this->fail(BiometricErrorCode::FACE_ALREADY_REGISTERED);
        } catch (\Throwable $e) {
            Log::error('Local face enrollment storage failed', ['user_id' => $user->id, 'exception' => $e::class]);
            $this->finishSession($session, 'failed', BiometricErrorCode::BIOMETRIC_STORAGE_FAILED, true, true);
            return $this->fail(BiometricErrorCode::BIOMETRIC_STORAGE_FAILED);
        }

        if (is_array($result['meta'] ?? null) && is_array($quality['embeddings'] ?? null)) {
            $this->embeddingCache->put((int) $user->id, $result['meta']['version'], $quality['embeddings']);
        }

        /** @var FaceBiometricEnrollment $enrollment */
        $enrollment = $result['enrollment'];
        $this->finishSession($session, 'completed', null, true, true);
        $this->authLog->record($user, $session->id, 'face_enroll_complete', 'success', self::PROVIDER_LOCAL_LIVE);

        return [
            'status' => 200,
            'body' => [
                'success' => true,
                'enrolled' => true,
                'status' => 'enrolled',
                'provider' => self::PROVIDER_LOCAL_LIVE,
                'reference_format' => 'sface-f32le-v1',
                'enrolled_at' => $enrollment->updated_at?->toIso8601String(),
                'enrolled_date_display' => $enrollment->updated_at?->format('F j, Y'),
                'quality' => ['sample_count' => FaceAttendanceChallenge::ENROLL_COUNT, 'distinct_samples' => true, 'passed' => true],
                'liveness' => ['passed' => true, 'provider' => self::PROVIDER_LOCAL_LIVE, 'status' => 'LIVENESS_VERIFIED'],
                'matching' => ['evaluated' => true, 'passed' => true, 'provider' => self::PROVIDER_LOCAL_LIVE],
                'message' => 'Face registered securely.',
            ],
        ];
    }

    /** @return array{ok: bool, session?: FaceBiometricSession, error_code?: string} */
    private function claimLocalSession(string $sessionId, int $userId, string $purpose, string $bindingHash): array
    {
        if ($sessionId === '') {
            return ['ok' => false, 'error_code' => BiometricErrorCode::LIVENESS_SESSION_MISMATCH];
        }

        return DB::transaction(function () use ($sessionId, $userId, $purpose, $bindingHash): array {
            $session = FaceBiometricSession::query()->lockForUpdate()->find($sessionId);
            if (!$session) {
                return ['ok' => false, 'error_code' => BiometricErrorCode::LIVENESS_SESSION_MISMATCH];
            }
            if ((int) $session->user_id !== $userId
                || $session->purpose !== $purpose
                || !hash_equals((string) $session->session_binding_hash, $bindingHash)) {
                return ['ok' => false, 'error_code' => BiometricErrorCode::LIVENESS_SESSION_MISMATCH];
            }
            if ($session->isExpired()) {
                if ($session->status === 'created') {
                    $session->forceFill(['status' => 'expired', 'completed_at' => now()])->save();
                }
                return ['ok' => false, 'error_code' => BiometricErrorCode::LIVENESS_SESSION_EXPIRED];
            }
            if ($session->status !== 'created') {
                return ['ok' => false, 'error_code' => BiometricErrorCode::LIVENESS_SESSION_EXPIRED];
            }

            $session->forceFill(['status' => 'in_progress'])->save();
            return ['ok' => true, 'session' => $session];
        });
    }

    private function finishSession(
        FaceBiometricSession $session,
        string $status,
        ?string $errorCode,
        ?bool $livenessPassed,
        ?bool $matchPassed
    ): void {
        $session->forceFill([
            'status' => $status,
            'error_code' => $errorCode,
            'liveness_passed' => $livenessPassed,
            'match_passed' => $matchPassed,
            'completed_at' => now(),
        ])->save();
    }

    private function hasActiveEnrollment(User $user): bool
    {
        if ($this->photos->hasCameraEnrollment($user)) {
            return true;
        }

        return FaceBiometricEnrollment::query()
            ->where('user_id', $user->id)
            ->where('status', 'enrolled')
            ->whereNull('revoked_at')
            ->exists();
    }

    /** @return array<string, mixed> */
    private function clientCapabilities(string $provider, bool $configured, mixed $goCaps): array
    {
        $base = [
            'provider' => $provider,
            'configured' => $configured,
            'requires_live_liveness' => true,
            'required_samples' => FaceAttendanceChallenge::ENROLL_COUNT,
        ];

        if ($provider === self::PROVIDER_FACETEC) {
            $base['facetec'] = [
                'device_key_identifier' => (string) config('biometric.facetec.device_key_identifier', ''),
                'public_face_scan_encryption_key' => (string) config('biometric.facetec.public_face_scan_encryption_key', ''),
                'browser_sdk_url' => (string) config('biometric.facetec.browser_sdk_url', ''),
            ];
        } elseif ($provider === self::PROVIDER_AWS_REKOGNITION) {
            $base['aws_rekognition'] = [
                'region' => (string) config('biometric.aws_rekognition.region', ''),
                'amplify_sdk_url' => (string) config('biometric.aws_rekognition.amplify_sdk_url', ''),
            ];
        }

        if (is_array($goCaps)) {
            $base['server'] = $goCaps;
        }

        return $base;
    }

    private function deviceIdentifier(Request $request): string
    {
        foreach (['X-Device-Key', 'X-Device-Fingerprint'] as $header) {
            $val = trim((string) $request->header($header, ''));
            if ($val !== '') {
                return mb_substr($val, 0, 128);
            }
        }
        foreach (['device_key', 'device_id'] as $field) {
            $val = $request->input($field);
            if (is_string($val) && trim($val) !== '') {
                return mb_substr(trim($val), 0, 128);
            }
        }

        return hash('sha256', (string) $request->userAgent() . '|' . ($request->hasSession() ? $request->session()->getId() : 'stateless'));
    }

    private function hashDevice(string $deviceId): string
    {
        return hash_hmac('sha256', $deviceId, (string) config('app.key'));
    }

    private function sessionBindingHash(Request $request, int $userId, string $deviceId, string $purpose): string
    {
        $sessionToken = $request->hasSession() ? $request->session()->getId() : 'sanctum';
        return hash_hmac('sha256', implode('|', [$userId, $purpose, $deviceId, $sessionToken]), (string) config('app.key'));
    }

    private function extractPreviewBytes(mixed $raw): ?string
    {
        if (!is_string($raw) || trim($raw) === '') {
            return null;
        }
        $cleaned = trim($raw);
        if (str_contains($cleaned, ',') && str_starts_with($cleaned, 'data:image/')) {
            $cleaned = substr($cleaned, strpos($cleaned, ',') + 1);
        }
        $bytes = base64_decode($cleaned, true);
        if (!is_string($bytes) || strlen($bytes) < 128 || strlen($bytes) > 5 * 1024 * 1024) {
            return null;
        }

        return $bytes;
    }

    /** @return array{status: int, body: array<string, mixed>} */
    private function fail(string $code, ?string $message = null, ?int $status = null): array
    {
        return [
            'status' => $status ?? BiometricErrorCode::httpStatus($code),
            'body' => BiometricErrorCode::payload($code, $message),
        ];
    }
}
