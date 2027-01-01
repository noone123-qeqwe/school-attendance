<?php

namespace App\Http\Controllers;

use App\Actions\Attendance\RecordQrAttendanceAction;
use App\Models\AttendanceSession;
use App\Models\Attendance;
use App\Models\Subject;
use App\Models\User;
use App\Services\WebauthnService;
use App\Services\LocationIntegrityService;
use App\Services\LocationWarning;
use App\Services\AttendanceQrTokenService;
use App\Services\AttendanceWindow;
use App\Services\FaceAttendanceChallenge;
use App\Services\FaceAttendanceConsent;
use App\Services\FaceVerificationAttemptLimiter;
use App\Services\BiometricVerificationAuditService;
use App\Services\LiveProfileFaceMatcher;
use App\Services\ProfileFacePhotoService;
use App\Services\FeatureFlagService;
use App\Models\Setting;
use App\Events\TeacherAttendanceUpdated;
use App\Events\AttendanceSessionChanged;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use App\Services\QrSessionService;
use App\Services\StudentScheduleService;
use App\Rules\ValidCoordinate;

class QrAttendanceController extends Controller
{
    protected $qrSessionService;

    public function __construct(QrSessionService $qrSessionService)
    {
        $this->qrSessionService = $qrSessionService;
    }
    public const QR_TTL_SECONDS = 15; // QR and attendance code regenerate every 15 seconds
    public const NETWORK_GRACE_SECONDS = 5; // Grace period for in-flight requests and clock skew

    /**
     * Read the administrator-configured campus anchor when both coordinates exist.
     * This is an explicit teacher-selectable reference for devices whose browser
     * location is based on the network rather than a reliable GPS fix.
     *
     * @return array{latitude: float, longitude: float}|null
     */
    private function configuredCampusAnchor(): ?array
    {
        $latitude = \App\Models\Setting::get('gps_lat');
        $longitude = \App\Models\Setting::get('gps_lng');

        if (!is_numeric($latitude) || !is_numeric($longitude)) {
            return null;
        }

        $latitude = (float) $latitude;
        $longitude = (float) $longitude;
        if (!is_finite($latitude) || !is_finite($longitude) || abs($latitude) > 90 || abs($longitude) > 180 || LocationIntegrityService::isNullIsland($latitude, $longitude)) {
            return null;
        }

        [$latitude, $longitude] = self::normalizeCoordinates($latitude, $longitude);

        return ['latitude' => $latitude, 'longitude' => $longitude];
    }

    private function isCampusAnchor(AttendanceSession $session): bool
    {
        $anchor = $this->configuredCampusAnchor();
        if (!$anchor || $session->classroom_lat === null || $session->classroom_lng === null) {
            return false;
        }

        try {
            return $this->distance(
                (float) $session->classroom_lat,
                (float) $session->classroom_lng,
                $anchor['latitude'],
                $anchor['longitude']
            ) <= 2;
        } catch (\InvalidArgumentException) {
            return false;
        }
    }

    /**
     * Normalize and validate coordinates, automatically detecting and correcting swapped (lng, lat) coordinates.
     * Latitude must be in [-90, 90], Longitude in [-180, 180].
     *
     * @param float $lat
     * @param float $lng
     * @return array [float $lat, float $lng]
     */
    public static function normalizeCoordinates(float $lat, float $lng): array
    {
        return LocationIntegrityService::normalizeCoordinates($lat, $lng);
    }

    /**
     * Resolve the stored reference location for an attendance session.
     * This may be a fresh teacher-device fix or an explicitly selected campus anchor.
     *
     * @param AttendanceSession $session
     * @param float|null $studentLat
     * @param float|null $studentLng
     * @return array [
     *     'schoolLat'  => ?float,
     *     'schoolLng'  => ?float,
     *     'isExplicit' => bool,
     *     'disabled'   => bool
     * ]
     */
    private function resolveClassroomCoords(AttendanceSession $session, ?float $studentLat = null, ?float $studentLng = null): array
    {
        $radius = (int) $session->getAllowedRadius();
        if ($radius <= 0) {
            return [
                'schoolLat'  => null,
                'schoolLng'  => null,
                'isExplicit' => false,
                'disabled'   => true,
            ];
        }

        // The teacher's laptop is the only central device for the geofence
        if ($session->classroom_lat !== null && $session->classroom_lng !== null) {
            try {
                [$cLat, $cLng] = self::normalizeCoordinates((float) $session->classroom_lat, (float) $session->classroom_lng);
            } catch (\InvalidArgumentException) {
                return [
                    'schoolLat' => null,
                    'schoolLng' => null,
                    'isExplicit' => false,
                    'disabled' => false,
                ];
            }
            if (LocationIntegrityService::isNullIsland($cLat, $cLng)) {
                return [
                    'schoolLat' => null,
                    'schoolLng' => null,
                    'isExplicit' => false,
                    'disabled' => false,
                ];
            }
            return [
                'schoolLat'  => $cLat,
                'schoolLng'  => $cLng,
                'isExplicit' => true,
                'disabled'   => false,
            ];
        }

        return [
            'schoolLat'  => null,
            'schoolLng'  => null,
            'isExplicit' => false,
            'disabled'   => false,
        ];
    }

    private function getRpId(Request $request): string
    {
        // Always bind WebAuthn RP ID to deployment configuration, never to untrusted request headers.
        return app(WebauthnService::class)->rpId();
    }
    private const QR_SCAN_BUFFER_SECONDS = 90; // Fingerprint prompt (60s), fresh GPS (15s), and network latency

    private function buildScanUrl(string $token, Carbon $sessionEndTime): string
    {
        return route('qr.scan', ['token' => $token]);
    }

    private function base64UrlEncode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    // ─────────────────────────────────────────
    // Get schedule info for QR session timing
    // ─────────────────────────────────────────
    public function getScheduleInfo(Request $request)
    {
            $validator = \Illuminate\Support\Facades\Validator::make($request->all(), [
                'subject_code' => 'required|string',
            ]);
            if ($validator->fails()) {
                return response()->json(['error' => $validator->errors()->first()], 422);
            }
            
            $subject = Subject::with('schedules')
                ->where('code', $request->subject_code)
                ->first();

            if (!$subject) {
                return response()->json(['error' => 'Class not found.'], 404);
            }
            if (!\Illuminate\Support\Facades\Gate::allows('manage', $subject)) {
                return response()->json(['error' => 'Unauthorized.'], 403);
            }

            $period = app(AttendanceWindow::class)->forSubject($subject);

            return response()->json($period->toArray() + [
                'can_start' => $period->isOpen(),
                'has_schedule' => $period->isOpen(),
            ])->header('Cache-Control', 'private, no-store, max-age=0');
    }

    /** Switches the attendance buttons on every page. The clock is the server's, never the device's. */
    public function availability(Request $request, AttendanceWindow $window)
    {
        // A class that was just moved shows at once, not when the saved timetable expires.
        StudentScheduleService::forget($request->user());

        return response()->json($window->payload($request->user()))
            ->header('Cache-Control', 'private, no-store, max-age=0');
    }

    // ─────────────────────────────────────────
    // Teacher QR page
    // ─────────────────────────────────────────
    public function showTeacherQrPage(string $subjectCode)
    {
        $teacher = auth()->user();
        
        $subject = Subject::with('schedules')
            ->where('code', $subjectCode)
            ->when(!$teacher->isAdmin(), fn ($q) => $q->where('instructor_id', $teacher->id))
            ->firstOrFail();

        $activeSession = AttendanceSession::where('subject_code', $subject->code)
            ->where('active', true)
            ->where('session_ends_at', '>', now())
            ->latest('id')
            ->first();
        if ($activeSession && $this->qrSessionService->followSchedule($activeSession)) {
            $activeSession = null;
        }
        $attendancePeriod = app(AttendanceWindow::class)->forSubject($subject);

        $gpsVerificationEnabled = app(\App\Services\FeatureFlagService::class)->enabled('feature.gps_verification');
        $activeSessionPayload = null;
        if ($activeSession) {
            $effectiveActiveRadius = $gpsVerificationEnabled ? $activeSession->getAllowedRadius() : 0;
            $signedHistoryExists = $activeSession->qrTokens()->exists();
            if ($signedHistoryExists) {
                $signedToken = app(AttendanceQrTokenService::class)->issue($activeSession, $teacher, 'auto');
                $rawToken = app(AttendanceQrTokenService::class)->tokenFor($signedToken);
                $activeSessionPayload = [
                    'success' => true,
                    'session_id' => $activeSession->id,
                    'token' => $rawToken,
                    'session_code' => null,
                    'formatted_code' => null,
                    'scan_url' => route('qr.scan', $rawToken),
                    'expires_at' => $signedToken->expires_at->timestamp,
                    'ttl' => $activeSession->codeSeconds((int) config('student_assistants.qr_token_ttl', 15)),
                    'remaining_ttl' => max(1, now()->diffInSeconds($signedToken->expires_at, false)),
                    'session_started_at' => $activeSession->created_at?->copy()->timezone('Asia/Manila')->format('h:i A'),
                    'session_started_at_ts' => $activeSession->created_at?->timestamp,
                    'session_end' => $activeSession->session_ends_at->timestamp,
                    'classroom_lat' => $activeSession->classroom_lat,
                    'classroom_lng' => $activeSession->classroom_lng,
                    'location_source' => $this->isCampusAnchor($activeSession) ? 'campus_anchor' : 'device',
                    'center' => $this->centerInfo($activeSession),
                    'radius_meters' => $effectiveActiveRadius,
                    'signed_qr' => true,
                    'generated_by' => $signedToken->generator?->name,
                ];
            } else {
            // If the 15-second rotation window has elapsed, refresh to active code
            if (now('Asia/Manila')->gt($activeSession->expires_at)) {
                try {
                    $activeSession = $this->qrSessionService->refreshToken($activeSession);
                } catch (\Throwable $e) {}
            }

            $remainingTtl = max(1, $activeSession->expires_at ? now('Asia/Manila')->diffInSeconds($activeSession->expires_at, false) : self::QR_TTL_SECONDS);

            $activeSessionPayload = [
                'success'        => true,
                'session_id'     => $activeSession->id,
                'token'          => $activeSession->token,
                'session_code'   => $activeSession->session_code,
                'formatted_code' => $activeSession->getFormattedCode(),
                'scan_url'       => $this->buildScanUrl($activeSession->token, $activeSession->session_ends_at),
                'expires_at'     => $activeSession->expires_at ? $activeSession->expires_at->timestamp : now()->timestamp,
                'ttl'            => $activeSession->codeSeconds(self::QR_TTL_SECONDS),
                'remaining_ttl'  => $remainingTtl,
                'session_started_at' => $activeSession->created_at?->copy()->timezone('Asia/Manila')->format('h:i A'),
                'session_started_at_ts' => $activeSession->created_at?->timestamp,
                'session_end'    => $activeSession->session_ends_at->timestamp,
                'classroom_lat'  => $activeSession->classroom_lat,
                'classroom_lng'  => $activeSession->classroom_lng,
                'location_source' => $this->isCampusAnchor($activeSession) ? 'campus_anchor' : 'device',
                'center' => $this->centerInfo($activeSession),
                'radius_meters' => $effectiveActiveRadius,
            ];
            }
        }

        $studentAssistants = $subject->studentAssistantAssignments()->with('student')
            ->whereNotNull('active_slot')->whereNull('revoked_at')
            ->where('starts_at', '<=', now())->where('expires_at', '>=', now())
            ->get()->filter(fn ($assignment) => $assignment->isActive());

        return view('teacher.qr', compact('subject', 'activeSessionPayload', 'studentAssistants', 'gpsVerificationEnabled', 'attendancePeriod') + [
            'roomPlaces' => $gpsVerificationEnabled ? app(\App\Services\ClassLocationService::class)->rooms($subject) : [],
        ]);
    }
    // ─────────────────────────────────────────
    // Teacher: Start QR session
    // ─────────────────────────────────────────
    public function startTeacherSession(Request $request)
    {
        $teacherId = Auth::id();
        $user = Auth::user();
        $request->validate([
            'subject_code'         => 'required|string|exists:subjects,code',
            'classroom_lat'        => ['nullable', ValidCoordinate::latitude()],
            'classroom_lng'        => ['nullable', ValidCoordinate::longitude()],
            'teacher_accuracy'     => 'nullable|numeric|gt:0|max:10000',
            'teacher_location_timestamp_ms' => 'nullable|numeric',
            'location_source'      => 'nullable|in:device,campus_anchor,saved,map',
            'other_room'           => 'nullable|boolean',
            'usual_room'           => 'nullable|boolean',
            'radius_meters'        => 'nullable|integer|min:0|max:1000',
            'grace_period_minutes' => 'nullable|integer|min:1|max:60',
        ]);

        $subject = Subject::where('code', $request->subject_code)->first();
        if (!$subject) {
            return response()->json(['success' => false, 'message' => 'Class not found or archived.'], 404);
        }
        $isAuthorized = ((int) $subject->instructor_id === (int) $teacherId)
            || $user->canMutateAsAdmin();
        if (!$isAuthorized) {
            return response()->json(['success' => false, 'message' => 'Unauthorized.'], 403);
        }

        $gpsVerificationEnabled = app(\App\Services\FeatureFlagService::class)->enabled('feature.gps_verification');
        $requestedRadius = $request->filled('radius_meters')
            ? (int) $request->radius_meters
            : LocationIntegrityService::defaultCampusRadius();
        if ($gpsVerificationEnabled && !LocationIntegrityService::isValidSessionRadius($requestedRadius)) {
            return response()->json(['success' => false, 'message' => 'Geofence radius must be 0 (disabled) or between 10 and 1000 meters.'], 422);
        }
        $radius = $gpsVerificationEnabled ? $requestedRadius : 0;
        $locationSource = $request->input('location_source', 'device');
        $places = app(\App\Services\ClassLocationService::class);
        // The teacher says the class meets in another room this time.
        $otherRoom = $radius > 0 && $request->boolean('other_room') && in_array($locationSource, ['device', 'map'], true);
        if ($locationSource === 'map' && !$otherRoom) {
            return response()->json(['success' => false, 'message' => 'Only a class in another room can be marked on the map when it starts.'], 422);
        }
        if ($radius > 0 && $locationSource === 'campus_anchor') {
            $campusAnchor = $this->configuredCampusAnchor();
            if (!$campusAnchor) {
                return response()->json(['success' => false, 'message' => 'A valid campus GPS anchor is not configured. Ask an administrator to set and verify the campus coordinates first.'], 422);
            }
            $lat = $campusAnchor['latitude'];
            $lng = $campusAnchor['longitude'];
        } elseif ($radius > 0 && $locationSource === 'saved') {
            $start = $places->startingPlace($subject, $request->boolean('usual_room'));
            if (!$start) {
                return $this->noSavedClassLocation();
            }
            ['latitude' => $lat, 'longitude' => $lng, 'other_room' => $otherRoom] = $start;
        } elseif ($locationSource === 'map') {
            if (!$request->filled('classroom_lat') || !$request->filled('classroom_lng')) {
                return response()->json(['success' => false, 'message' => 'Mark the room on the map first.'], 422);
            }
            $lat = (float) $request->classroom_lat;
            $lng = (float) $request->classroom_lng;
        } else {
            if ($radius > 0 && (!$request->filled('classroom_lat') || !$request->filled('classroom_lng') || !$request->filled('teacher_accuracy'))) {
                return response()->json(['success' => false, 'message' => 'A fresh, accurate device location is required to start a geofenced session.'], 422);
            }
            $maxTeacherAccuracy = LocationIntegrityService::maxAcceptableTeacherAccuracyForRadius($radius);
            if ($radius > 0 && (float) $request->teacher_accuracy > $maxTeacherAccuracy) {
                return response()->json([
                    'success' => false,
                    'message' => 'Device GPS accuracy is too poor (±' . round((float) $request->teacher_accuracy) . 'm; max ±' . round($maxTeacherAccuracy) . 'm for ' . $radius . 'm radius). Set the room location with a phone in the room, or mark the room on the map.',
                ], 422);
            }
            if ($radius > 0 && app(LocationIntegrityService::class)->isStaleRoomFix(
                $request->input('teacher_location_age_ms'),
                $request->input('teacher_location_timestamp_ms')
            )) {
                return response()->json(['success' => false, 'message' => 'The teacher GPS reading expired before the session started. Refresh the location and retry.'], 422);
            }
            // When starting with geofencing disabled (radius = 0), do not persist unvalidated/stale device
            // coordinates that could later be activated mid-session without accuracy verification.
            $lat = ($radius > 0 && $request->filled('classroom_lat')) ? (float) $request->classroom_lat : null;
            $lng = ($radius > 0 && $request->filled('classroom_lng')) ? (float) $request->classroom_lng : null;
        }
        if ($radius > 0 && ($lat === null || $lng === null || LocationIntegrityService::isNullIsland((float) $lat, (float) $lng))) {
            return response()->json(['success' => false, 'message' => 'The selected session center is invalid (0,0). Please choose a valid location.'], 422);
        }
        if ($lat !== null && $lng !== null) {
            try {
                [$lat, $lng] = self::normalizeCoordinates((float) $lat, (float) $lng);
            } catch (\InvalidArgumentException) {
                return response()->json(['success' => false, 'message' => 'The selected session coordinates are out of range.'], 422);
            }
            if (LocationIntegrityService::isNullIsland((float) $lat, (float) $lng)) {
                $lat = null;
                $lng = null;
            }
        }
        // Started away from the room, such as from the office: the class still meets in its room.
        if ($radius > 0 && !$otherRoom && $locationSource === 'device' && $lat !== null && $lng !== null
            && $places->metersAway($subject, (float) $lat, (float) $lng, (float) $request->teacher_accuracy) !== null) {
            ['latitude' => $lat, 'longitude' => $lng, 'other_room' => $otherRoom] = $places->startingPlace($subject);
            $locationSource = 'saved';
        }
        $inAnotherRoom = $otherRoom && ($locationSource === 'saved' || $places->saved($subject) === null
            || $places->isMove($subject, (float) $lat, (float) $lng, $locationSource === 'map' ? null : (float) $request->teacher_accuracy));

        try {
            $session = $this->qrSessionService->startSession(
                $teacherId, 
                $request->subject_code, 
                $lat, 
                $lng,
                $radius,
                $request->grace_period_minutes,
                $inAnotherRoom
            );

            if ($radius > 0 && !$inAnotherRoom && $locationSource === 'device' && $lat !== null && $lng !== null) {
                app(\App\Services\ClassLocationService::class)->remember($subject, (float) $lat, (float) $lng, (float) $request->teacher_accuracy);
            }

            Log::info('Teacher session started', [
                'session_id'   => $session->id,
                'subject_code' => $request->subject_code,
                'teacher_id'   => $teacherId,
                'session_ends' => $session->session_ends_at->toDateTimeString(),
                'radius'       => $session->getAllowedRadius(),
                'grace_period' => $session->getGracePeriodMinutes(),
            ]);
            if (config('app.debug')) {
                Log::debug('Geofence teacher center captured', [
                    'session_id' => $session->id,
                    'teacher_latitude' => $session->classroom_lat,
                    'teacher_longitude' => $session->classroom_lng,
                    'teacher_accuracy_meters' => $request->teacher_accuracy,
                    'allowed_radius_meters' => $session->getAllowedRadius(),
                ]);
            }

            try {
                AttendanceSessionChanged::dispatch(
                    $session->id, $teacherId, $session->subject_code,
                    'started', $session->session_ends_at->timestamp
                );
            } catch (\Throwable $exception) {
                Log::warning('Attendance session start broadcast failed', [
                    'session_id' => $session->id, 'error' => $exception->getMessage(),
                ]);
            }

            try {
                app(\App\Services\AttendanceOpenAlert::class)->send($session);
            } catch (\Throwable $exception) {
                // The class can go on without the alert.
                Log::warning('Attendance open alert failed', [
                    'session_id' => $session->id, 'error' => $exception->getMessage(),
                ]);
            }

            return response()->json([
                'success'              => true,
                'session_id'           => $session->id,
                'token'                => $session->token,
                'session_code'         => $session->session_code,
                'formatted_code'       => $session->getFormattedCode(),
                'scan_url'             => $this->buildScanUrl($session->token, $session->session_ends_at),
                'expires_at'           => $session->expires_at->timestamp,
                'ttl'                  => $session->codeSeconds(self::QR_TTL_SECONDS),
                'session_started_at'   => $session->created_at?->copy()->timezone('Asia/Manila')->format('h:i A'),
                'session_started_at_ts'=> $session->created_at?->timestamp,
                'session_end'          => $session->session_ends_at->timestamp,
                'server_time'          => now()->timestamp,
                'classroom_lat'        => $session->classroom_lat,
                'classroom_lng'        => $session->classroom_lng,
                'location_source'      => $radius > 0 ? $locationSource : 'device',
                'radius_meters'        => $session->getAllowedRadius(),
                'center'               => $this->centerInfo($session),
                'grace_period_minutes' => $session->getGracePeriodMinutes(),
                'message'              => 'QR & Code attendance session started successfully!'
            ])->header('Cache-Control', 'private, no-store, max-age=0');
        } catch (\App\Exceptions\QrSessionException $e) {
            return response()->json([
                'success' => false,
                'error_type' => strtolower($e->errorCode()),
                'message' => $e->getMessage(),
            ], 422);
        } catch (\Throwable $e) {
            Log::error('Failed to start teacher QR session', [
                'teacher_id' => $teacherId,
                'subject_code' => $request->subject_code,
                'exception' => get_class($e),
                'message' => $e->getMessage(),
            ]);
            return response()->json([
                'success' => false,
                'message' => 'Unable to start attendance session right now. Please try again.',
            ], 500);
        }
    }

    /** Lets the screen with the QR code notice that the check was turned on from the teacher's phone. */
    private function liveRadius(AttendanceSession $session): int
    {
        return app(\App\Services\FeatureFlagService::class)->enabled('feature.gps_verification') ? (int) $session->getAllowedRadius() : 0;
    }

    /**
     * Where the location check of this session is measured from, for the teacher's page.
     *
     * @return array<string, mixed>
     */
    private function centerInfo(AttendanceSession $session): array
    {
        $places = app(\App\Services\ClassLocationService::class);
        $on = $this->liveRadius($session) > 0;

        return [
            'latitude' => $session->classroom_lat !== null ? (float) $session->classroom_lat : null,
            'longitude' => $session->classroom_lng !== null ? (float) $session->classroom_lng : null,
            'saved' => $on ? $places->usedBy($session) : null,
            'campus' => $on && $this->isCampusAnchor($session),
            'other_room' => $on && $session->other_room,
            'alert' => $on ? $places->suspiciousRefusals($session) : null,
        ];
    }

    private function outsideClassMessage(float $distance, int $radius): string
    {
        return 'You are ' . LocationIntegrityService::distanceText($distance) . ' from the room' . (round($distance) >= 1000 ? ' in a straight line' : '')
            . '. You must be within ' . $radius . ' m. If you are already in the room, ask your teacher to check its place on the map.';
    }

    private function unclearPlaceMessage(float $distance, int $radius): string
    {
        return $distance <= $radius
            ? 'Your phone cannot find your exact place in here. Move near a window, stay still and try again. If it keeps happening, tell your teacher.'
            : 'Your phone shows you about ' . round($distance) . ' m from the room. You must be within ' . $radius . ' m. Go inside, stay still and try again. If you are already in the room, tell your teacher.';
    }

    private function weakSignalMessage(): string
    {
        return 'Your phone cannot find your exact place. Turn on precise location and Wi-Fi, move near a window and try again.';
    }

    /** A student assistant goes back to the class they are running. */
    private function afterCheckIn(User $user, AttendanceSession $session): string
    {
        return $user->can('viewAssistantQr', $session) ? route('student-assistant.sessions.show', $session) : route('home');
    }

    private function noSavedClassLocation(): \Illuminate\Http\JsonResponse
    {
        return response()->json([
            'success' => false,
            'error_type' => 'no_saved_location',
            'message' => 'No exact location is saved for this class yet. Open this class on your phone in the room and turn on the location check there.',
        ], 422, ['Cache-Control' => 'private, no-store, max-age=0']);
    }

    // ─────────────────────────────────────────
    // Teacher: Update session classroom location & geofence
    // ─────────────────────────────────────────
    public function updateSessionLocation(Request $request)
    {
        $request->validate([
            'session_id'    => 'required|integer|exists:attendance_sessions,id',
            'classroom_lat' => ['nullable', ValidCoordinate::latitude()],
            'classroom_lng' => ['nullable', ValidCoordinate::longitude()],
            'teacher_accuracy' => 'nullable|numeric|gt:0|max:10000',
            'teacher_location_timestamp_ms' => 'nullable|numeric',
            'location_source' => 'nullable|in:device,campus_anchor,saved,map',
            'move_class' => 'nullable|boolean',
            'radius_meters' => 'nullable|integer|min:0|max:1000',
        ]);

        $noStore = ['Cache-Control' => 'private, no-store, max-age=0'];
        $user = Auth::user();
        $gpsVerificationEnabled = app(\App\Services\FeatureFlagService::class)->enabled('feature.gps_verification');
        $hasRadius = $request->filled('radius_meters');
        if ($hasRadius) {
            $requestedRadius = (int) $request->radius_meters;
            if (!LocationIntegrityService::isValidSessionRadius($requestedRadius)) {
                return response()->json(['success' => false, 'message' => 'Geofence radius must be 0 (disabled) or between 10 and 1000 meters.'], 422, $noStore);
            }
            if (!$gpsVerificationEnabled && $requestedRadius > 0) {
                return response()->json(['success' => false, 'message' => 'GPS verification is currently disabled by administrator settings.'], 422, $noStore);
            }
        }
        $locationSource = $request->input('location_source', 'device');
        $hasCampusAnchor = $locationSource === 'campus_anchor';
        $hasSavedLocation = $locationSource === 'saved';
        // The teacher marked the room on a map, so no device reading is involved.
        $hasMapPlace = $locationSource === 'map';
        $hasLocation = $hasCampusAnchor || $hasMapPlace || $hasSavedLocation || $request->filled('classroom_lat') || $request->filled('classroom_lng');
        if (!$hasLocation && !$hasRadius) {
            return response()->json(['success' => false, 'message' => 'No location or radius change was provided.'], 422, $noStore);
        }

        $newLat = null;
        $newLng = null;
        if ($hasLocation) {
            if ($hasSavedLocation) {
                $own = AttendanceSession::with('subject')->findOrFail($request->session_id)->subject;
                if (!$own || ((int) $own->instructor_id !== (int) $user->id && !$user->canMutateAsAdmin())) {
                    return response()->json(['success' => false, 'message' => 'Unauthorized to update this session.'], 403, $noStore);
                }
                $saved = app(\App\Services\ClassLocationService::class)->saved($own);
                if (!$saved) {
                    return $this->noSavedClassLocation();
                }
                $newLat = $saved->latitude;
                $newLng = $saved->longitude;
            } elseif ($hasCampusAnchor) {
                $campusAnchor = $this->configuredCampusAnchor();
                if (!$campusAnchor) {
                    return response()->json(['success' => false, 'message' => 'A valid campus GPS anchor is not configured. Ask an administrator to set and verify the campus coordinates first.'], 422, $noStore);
                }
                $newLat = $campusAnchor['latitude'];
                $newLng = $campusAnchor['longitude'];
            } elseif ($hasMapPlace) {
                if (!$request->filled('classroom_lat') || !$request->filled('classroom_lng')) {
                    return response()->json(['success' => false, 'message' => 'Mark the room on the map first.'], 422, $noStore);
                }
                [$newLat, $newLng] = self::normalizeCoordinates((float) $request->classroom_lat, (float) $request->classroom_lng);
            } else {
                if (!$request->filled('classroom_lat') || !$request->filled('classroom_lng') || !$request->filled('teacher_accuracy')) {
                    return response()->json(['success' => false, 'message' => 'Both device coordinates and GPS accuracy are required to update the center.'], 422, $noStore);
                }
                if ((float) $request->teacher_accuracy > LocationIntegrityService::MAX_TEACHER_LARGE_RADIUS_ACCURACY_METERS) {
                    return response()->json(['success' => false, 'message' => 'Device GPS accuracy is too poor. Set the room location with a phone in the room, or mark the room on the map.'], 422, $noStore);
                }
                if (app(LocationIntegrityService::class)->isStaleRoomFix(
                    $request->input('teacher_location_age_ms'),
                    $request->input('teacher_location_timestamp_ms')
                )) {
                    return response()->json(['success' => false, 'message' => 'The teacher GPS reading is stale. Refresh the location and retry.'], 422, $noStore);
                }
                try {
                    [$newLat, $newLng] = self::normalizeCoordinates((float) $request->classroom_lat, (float) $request->classroom_lng);
                } catch (\InvalidArgumentException) {
                    return response()->json(['success' => false, 'message' => 'The supplied session coordinates are out of range.'], 422, $noStore);
                }
            }
            if (LocationIntegrityService::isNullIsland((float) $newLat, (float) $newLng)) {
                return response()->json(['success' => false, 'message' => 'The selected session center is invalid (0,0). Please choose a valid location.'], 422, $noStore);
            }
        }

        $askToReplace = false;
        $outcome = DB::transaction(function () use (&$askToReplace, $request, $user, $hasLocation, $hasCampusAnchor, $hasSavedLocation, $hasMapPlace, $newLat, $newLng, $noStore) {
            $session = AttendanceSession::with('subject')->whereKey($request->session_id)->lockForUpdate()->firstOrFail();
            $isTeacher = $session->subject
                ? (int) $session->subject->instructor_id === (int) $user->id
                : (int) $session->created_by === (int) $user->id;

            if (!$isTeacher && !$user->canMutateAsAdmin()) {
                return response()->json(['success' => false, 'message' => 'Unauthorized to update this session.'], 403, $noStore);
            }

            if (!$session->isSessionActive()) {
                return response()->json(['success' => false, 'message' => 'Only an active session can be updated.'], 422, $noStore);
            }

            $previousRadius = $session->getAllowedRadius();
            $wasDisabled = $previousRadius <= 0;
            $effectiveRadiusForAccuracy = $request->filled('radius_meters')
                ? (int) $request->radius_meters
                : $previousRadius;
            if ($hasLocation && !$hasCampusAnchor && !$hasSavedLocation && !$hasMapPlace) {
                $targetRadiusForAcc = $effectiveRadiusForAccuracy > 0 ? $effectiveRadiusForAccuracy : LocationIntegrityService::defaultCampusRadius();
                $maxTeacherAcc = LocationIntegrityService::maxAcceptableTeacherAccuracyForRadius($targetRadiusForAcc);
                if ((float) $request->teacher_accuracy > $maxTeacherAcc) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Device GPS accuracy is too poor (±' . round((float) $request->teacher_accuracy) . 'm; max ±' . round($maxTeacherAcc) . 'm for ' . $targetRadiusForAcc . 'm radius). Set the room location with a phone in the room, or mark the room on the map.',
                    ], 422, $noStore);
                }
            }
            // A teacher who left the room must not take the class along by accident.
            if ($request->input('location_source', 'device') === 'device' && $hasLocation && $session->subject && !$request->boolean('move_class')) {
                $away = app(\App\Services\ClassLocationService::class)->metersAway($session->subject, (float) $newLat, (float) $newLng, (float) $request->teacher_accuracy);
                // A class that already is in another room only gets a more exact place there.
                $stays = $session->other_room && $session->classroom_lat !== null && $session->classroom_lng !== null
                    && app(LocationIntegrityService::class)->distanceMeters((float) $session->classroom_lat, (float) $session->classroom_lng, (float) $newLat, (float) $newLng) <= 50 + (float) $request->teacher_accuracy;
                if ($away !== null && !$stays) {
                    return response()->json([
                        'success' => false,
                        'error_type' => 'away_from_room',
                        'distance' => $away,
                        'message' => 'You are about ' . $away . ' m from the room saved for this class.',
                    ], 409, $noStore);
                }
            }
            $previousLat = $session->classroom_lat !== null ? (float) $session->classroom_lat : null;
            $previousLng = $session->classroom_lng !== null ? (float) $session->classroom_lng : null;

            if ($hasLocation) {
                $wasInAnotherRoom = (bool) $session->other_room;
                $places = app(\App\Services\ClassLocationService::class);
                $session->other_room = !$hasSavedLocation && !$hasCampusAnchor && $session->subject
                    && ($places->saved($session->subject) === null
                        ? $wasInAnotherRoom
                        : $places->isMove($session->subject, (float) $newLat, (float) $newLng, $hasMapPlace ? null : (float) $request->teacher_accuracy));
                $askToReplace = $session->other_room && !$wasInAnotherRoom;
                $session->classroom_lat = $newLat;
                $session->classroom_lng = $newLng;
            }
            if ($request->filled('radius_meters') && (int) $request->radius_meters > 0 &&
                ($session->classroom_lat === null || $session->classroom_lng === null || LocationIntegrityService::isNullIsland((float) $session->classroom_lat, (float) $session->classroom_lng))) {
                return response()->json(['success' => false, 'message' => 'Set a valid session location before enabling the geofence.'], 422, $noStore);
            }
            if ($request->filled('radius_meters')) {
                $session->radius_meters = (int) $request->radius_meters;
            }
            $session->save();

            $newRadius = $session->getAllowedRadius();
            $locationMoved = $hasLocation && (
                $previousLat === null || $previousLng === null
                || abs($previousLat - (float) $newLat) > 1e-7
                || abs($previousLng - (float) $newLng) > 1e-7
            );
            $radiusChanged = $newRadius !== $previousRadius;

            // Reset presence telemetry & warning state whenever geofencing is enabled (0 -> >0)
            // or the active geofence center/radius changes so pre-change coords cannot trigger
            // false teleportation warnings, stuck warnings, or stale PeerVouch approvals.
            if ($newRadius > 0 && ($wasDisabled || $locationMoved || $radiusChanged)) {
                Attendance::where('session_id', $session->id)
                    ->whereIn('status', ['Present', 'Late'])
                    ->where(function ($q) {
                        $q->whereNull('excused')->orWhere('excused', false);
                    })
                    ->where(function ($q) {
                        $q->whereNull('monitoring_status')
                            ->orWhereNotIn('monitoring_status', ['completed', 'peer_verified', 'manual_verified']);
                    })
                    ->update([
                        'monitoring_status' => 'active',
                        'last_location_check_at' => now(),
                        'last_latitude' => null,
                        'last_longitude' => null,
                        'last_accuracy' => null,
                        'last_distance_meters' => null,
                        'outside_since' => null,
                        'consecutive_outside_count' => 0,
                    ]);
            } elseif (!$wasDisabled && $newRadius <= 0) {
                // Symmetric cleanup when disabling geofencing mid-session (>0 -> 0)
                // so students in warning state are no longer shown as "Outside Area".
                Attendance::where('session_id', $session->id)
                    ->whereIn('status', ['Present', 'Late'])
                    ->where(function ($q) {
                        $q->whereNull('excused')->orWhere('excused', false);
                    })
                    ->where(function ($q) {
                        $q->whereNull('monitoring_status')
                            ->orWhereNotIn('monitoring_status', ['completed', 'peer_verified', 'manual_verified']);
                    })
                    ->update([
                        'monitoring_status' => 'disabled',
                        'last_latitude' => null,
                        'last_longitude' => null,
                        'last_accuracy' => null,
                        'last_distance_meters' => null,
                        'outside_since' => null,
                        'consecutive_outside_count' => 0,
                    ]);
            }

            return $session;
        }, 3);

        if ($outcome instanceof \Illuminate\Http\JsonResponse) {
            return $outcome;
        }
        $session = $outcome;
        $sessionOnly = $hasLocation && $session->other_room && $session->getAllowedRadius() > 0;
        if (!$sessionOnly && $hasLocation && $locationSource === 'device' && $session->subject && $session->getAllowedRadius() > 0) {
            app(\App\Services\ClassLocationService::class)->remember($session->subject, (float) $newLat, (float) $newLng, (float) $request->teacher_accuracy, true);
        }
        if (!$sessionOnly && $hasMapPlace && $session->subject && $session->getAllowedRadius() > 0) {
            app(\App\Services\ClassLocationService::class)->rememberMarked($session->subject, (float) $newLat, (float) $newLng);
        }
        if (config('app.debug')) {
            Log::debug('Geofence session updated by teacher', [
                'session_id' => $session->id,
                'teacher_latitude' => $session->classroom_lat,
                'teacher_longitude' => $session->classroom_lng,
                'teacher_accuracy_meters' => $request->teacher_accuracy,
                'allowed_radius_meters' => $session->getAllowedRadius(),
            ]);
        }

        Log::info('Teacher updated session classroom location', [
            'session_id'    => $session->id,
            'teacher_id'    => $user->id,
            'radius'        => $session->getAllowedRadius(),
        ]);

        return response()->json([
            'success'       => true,
            'message'       => 'Classroom location synced successfully.',
            'classroom_lat' => $session->classroom_lat !== null ? (float) $session->classroom_lat : null,
            'classroom_lng' => $session->classroom_lng !== null ? (float) $session->classroom_lng : null,
            'location_source' => $hasSavedLocation || $hasMapPlace ? $locationSource : ($this->isCampusAnchor($session) ? 'campus_anchor' : 'device'),
            'radius_meters' => (int) $session->getAllowedRadius(),
            'center' => $this->centerInfo($session),
            'session_only' => $sessionOnly,
            'ask_to_replace' => $sessionOnly && $askToReplace,
        ], 200, $noStore);
    }
    // ─────────────────────────────────────────
    // Teacher: Refresh QR token
    // ─────────────────────────────────────────
    // Teacher: Refresh QR token
    // ─────────────────────────────────────────
    public function refreshTeacherToken(Request $request)
    {
        $request->validate([
            'session_id'   => 'nullable|integer',
            'subject_code' => 'nullable|string'
        ]);

        $session = null;
        if ($request->filled('session_id')) {
            $session = AttendanceSession::with('subject')->find($request->session_id);
        } elseif ($request->filled('subject_code')) {
            $session = AttendanceSession::with('subject')
                ->where('subject_code', $request->subject_code)
                ->where('active', true)
                ->latest('id')
                ->first();
        }

        if (!$session) {
            return response()->json(['success' => false, 'message' => 'Session not found or already closed.'], 404);
        }

        $user = Auth::user();
        $isOwner = $session->subject
            ? (int) $session->subject->instructor_id === (int) Auth::id()
            : (int) $session->created_by === (int) Auth::id();
        $isAuthorized = $isOwner || $user->canMutateAsAdmin();
        if (!$isAuthorized) {
            return response()->json(['success' => false, 'message' => 'Unauthorized.'], 403);
        }

        if ($offSchedule = $this->qrSessionService->followSchedule($session)) {
            return response()->json([
                'success' => false,
                'session_expired' => true,
                'error_type' => 'outside_schedule',
                'message' => $offSchedule->fullMessage(),
            ], 422)->header('Cache-Control', 'private, no-store, max-age=0');
        }

        if ($session->qrTokens()->exists()) {
            if (!$session->isSessionActive()) {
                return response()->json([
                    'success' => false,
                    'session_expired' => true,
                    'message' => 'Attendance session has ended.',
                ], 422)->header('Cache-Control', 'private, no-store, max-age=0');
            }
            $tokens = app(AttendanceQrTokenService::class);
            $signedToken = $tokens->issue($session, $user, $request->boolean('manual') ? 'manual' : 'auto');
            $rawToken = $tokens->tokenFor($signedToken);

            return response()->json([
                'success' => true,
                'token' => $rawToken,
                'session_code' => null,
                'formatted_code' => null,
                'scan_url' => route('qr.scan', $rawToken),
                'expires_at' => $signedToken->expires_at->timestamp,
                'ttl' => $session->codeSeconds((int) config('student_assistants.qr_token_ttl', 15)),
                'session_end' => $session->session_ends_at->timestamp,
                'radius_meters' => $this->liveRadius($session),
                'center' => $this->centerInfo($session),
                'server_time' => now()->timestamp,
                'signed_qr' => true,
                'generated_by' => $signedToken->generator?->name,
            ])->header('Cache-Control', 'private, no-store, max-age=0');
        }

        try {
            $session = $this->qrSessionService->refreshToken($session);

            return response()->json([
                'success'        => true,
                'token'          => $session->token,
                'session_code'   => $session->session_code,
                'formatted_code' => $session->getFormattedCode(),
                'scan_url'       => $this->buildScanUrl($session->token, $session->session_ends_at),
                'expires_at'     => $session->expires_at->timestamp,
                'ttl'            => $session->codeSeconds(self::QR_TTL_SECONDS),
                'session_end'    => $session->session_ends_at->timestamp,
                'radius_meters'  => $this->liveRadius($session),
                'center'         => $this->centerInfo($session),
                'server_time'    => now()->timestamp,
            ])->header('Cache-Control', 'private, no-store, max-age=0');
        } catch (\App\Exceptions\QrSessionException $e) {
            return response()->json([
                'success'         => false,
                'session_expired' => !$session->isSessionActive(),
                'message'         => $e->getMessage()
            ], 422);
        } catch (\Throwable $e) {
            Log::error('Failed to refresh teacher QR token', [
                'session_id' => $session->id,
                'exception' => get_class($e),
                'message' => $e->getMessage(),
            ]);
            return response()->json([
                'success'         => false,
                'session_expired' => !$session->isSessionActive(),
                'message'         => 'Unable to refresh QR code right now. Please try again.',
            ], 500);
        }
    }

    // ─────────────────────────────────────────
    // Teacher: Stop session
    // ─────────────────────────────────────────
    public function stopTeacherSession(Request $request)
    {
        $request->validate([
            'session_id'   => 'nullable|integer',
            'subject_code' => 'nullable|string'
        ]);

        $session = null;
        if ($request->filled('session_id')) {
            $session = AttendanceSession::with('subject')->find($request->session_id);
        } elseif ($request->filled('subject_code')) {
            $session = AttendanceSession::with('subject')
                ->where('subject_code', $request->subject_code)
                ->where('active', true)
                ->latest('id')
                ->first();
        }

        if (!$session) {
            return response()->json(['success' => false, 'message' => 'Session not found.'], 404);
        }

        $user = Auth::user();
        $isOwner = $session->subject
            ? (int) $session->subject->instructor_id === (int) Auth::id()
            : (int) $session->created_by === (int) Auth::id();
        $isAuthorized = $isOwner || $user->canMutateAsAdmin();
        if (!$isAuthorized) {
            return response()->json(['success' => false, 'message' => 'Unauthorized.'], 403);
        }

        return $this->closeSession($session, $user);
    }

    /** Closes the session and marks who is missing. The caller has checked that this person may do it. */
    public function closeSession(AttendanceSession $session, User $user): \Illuminate\Http\JsonResponse
    {
        $wasActive = false;
        $session = \Illuminate\Support\Facades\DB::transaction(function () use ($session, $user, &$wasActive) {
            $locked = AttendanceSession::whereKey($session->id)->lockForUpdate()->firstOrFail();
            $wasActive = (bool) $locked->active;
            if (!$wasActive) {
                return $locked;
            }
            $locked->update([
                'active' => false,
                'expires_at' => now(),
                'webauthn_challenge' => null,
            ]);
            $activeQr = $locked->activeQrToken()->first();
            if ($activeQr) {
                $activeQr->update(['active_session_id' => null, 'invalidated_at' => now()]);
            }
            return $locked;
        });

        if (!$wasActive) {
            return response()->json(['success' => true, 'message' => 'Attendance session already stopped.']);
        }
        try {
            AttendanceSessionChanged::dispatch(
                $session->id, (int) ($session->subject?->instructor_id ?: $session->created_by),
                $session->subject_code, 'closed', $session->session_ends_at->timestamp,
                $user->id
            );
        } catch (\Throwable $exception) {
            Log::warning('Attendance session closure broadcast failed', [
                'session_id' => $session->id, 'error' => $exception->getMessage(),
            ]);
        }

        // Dispatch notifications for absent/late students safely
        $subject = $session->subject;
        $sessionEnd = Carbon::parse($session->session_ends_at ?? $session->expires_at ?? $session->created_at)->timezone('Asia/Manila');
        $sessionStart = $session->created_at
            ? Carbon::parse($session->created_at)->timezone('Asia/Manila')
            : $sessionEnd->copy();
        if ($sessionStart->greaterThan($sessionEnd)) {
            $sessionStart = $sessionEnd->copy();
        }
        $attendanceDate = $sessionStart->toDateString();

        // On a holiday or break nobody missed a class.
        if ($subject && !\App\Models\Holiday::closedOn($attendanceDate)) {
            try {
                // Only students who have this class on their own schedule can miss it
                $students = $subject->studentsExpectedOn($sessionStart);
                $studentIds = $students->modelKeys();

                // Pre-fetch explicit enrollments and already-recorded students in 2 batched queries
                $enrollmentsByUserId = !empty($studentIds)
                    ? DB::table('enrollments')
                        ->where('subject_id', $subject->id)
                        ->whereIn('user_id', $studentIds)
                        ->pluck('created_at', 'user_id')
                    : collect();

                $existingAttendanceUserIds = !empty($studentIds)
                    ? Attendance::withTrashed()
                        ->whereIn('user_id', $studentIds)
                        ->where('date', $attendanceDate)
                        ->where(function ($q) use ($subject, $session) {
                            $q->where('subject_id', $subject->id)
                                ->orWhere('subject_code', $session->subject_code);
                        })
                        ->pluck('user_id')
                        ->flip()
                    : collect();

                foreach ($students as $student) {
                    try {
                        // Skip students who already have an attendance row for today
                        if ($existingAttendanceUserIds->has($student->id)) {
                            continue;
                        }

                        // A student created after the session began was not expected to attend it.
                        if ($student->created_at) {
                            $studentCreated = Carbon::parse($student->created_at)->timezone('Asia/Manila');
                            if ($studentCreated->greaterThan($sessionStart)) {
                                continue;
                            }
                        }

                        // Explicit enrollment must also predate the session.
                        $enrolledAtRaw = $enrollmentsByUserId->get($student->id);
                        if (!empty($enrolledAtRaw)) {
                            $enrolledAt = Carbon::parse($enrolledAtRaw)->timezone('Asia/Manila');
                            if ($enrolledAt->greaterThan($sessionStart)) {
                                continue;
                            }
                        }

                        $result = \App\Models\Attendance::createAbsentIfMissing([
                            'user_id' => $student->id,
                            'subject_id' => $subject->id,
                            'subject_code' => $session->subject_code,
                            'date' => $attendanceDate,
                        ], [
                            'subject_name' => $subject->name,
                            'class' => $subject->section ?? $student->section ?? 'Regular',
                            'session_id' => $session->id,
                            'academic_year_id' => \App\Models\AcademicYear::currentId(),
                            'time_in' => null,
                            'latitude' => null,
                            'longitude' => null,
                            'excused' => false,
                        ]);
                        $attendance = $result['attendance'];

                        if ($result['created']) {
                            \App\View\Composers\SidebarComposer::forgetStudentCache((int) $student->id);
                        }

                        if ($result['created'] && in_array($attendance->status, ['Absent', 'Late']) && !$attendance->excused) {
                            $signedUrl = \Illuminate\Support\Facades\URL::temporarySignedRoute(
                                'guest.excuse',
                                now()->addDays(14),
                                ['attendance' => $attendance->id]
                            );
                            try {
                                $student->notify(new \App\Notifications\AbsenceAlert($attendance, $signedUrl));
                            } catch (\Throwable $notifEx) {
                                Log::warning("Student AbsenceAlert notification failed for user {$student->id}: " . $notifEx->getMessage());
                            }
                        }
                    } catch (\Throwable $studentEx) {
                        Log::warning("Error recording attendance for user {$student->id}: " . $studentEx->getMessage());
                    }
                }
            } catch (\Throwable $groupEx) {
                Log::warning("Error preparing absence alerts for subject {$session->subject_code}: " . $groupEx->getMessage());
            }
        }

        \App\Services\AnalyticsService::forgetTeacherDashboardCache(
            (int) ($session->subject?->instructor_id ?: $session->created_by),
            $attendanceDate
        );

        return response()->json(['success' => true, 'message' => 'Attendance session stopped successfully.']);
    }

    // ─────────────────────────────────────────
    // Teacher: Get live clock-ins
    // ─────────────────────────────────────────
    public function getTeacherClockIns(Request $request)
    {
        $session = AttendanceSession::with('subject')->find($request->session_id);

        if ($session) {
            $user = $request->user();
            $ownerId = $session->subject?->instructor_id;
            abort_unless($user && ($user->isAdmin()
                || (int) $user->id === (int) $ownerId), 403);
        }

        $noStore = ['Cache-Control' => 'private, no-store, max-age=0'];
        if (!$session || !$session->subject) {
            return response()->json([
                'clockins' => [],
                'stats' => [
                    'total_students' => 0,
                    'clocked_in'     => 0,
                    'inside_radius'  => 0,
                    'present'        => 0,
                    'late'           => 0,
                    'outside_area'   => 0,
                    'escaped'        => 0,
                    'absent'         => 0,
                    'progress'       => 0,
                ],
                'session' => null,
            ], 200, $noStore);
        }

        return response()->json($this->buildLiveClockInsPayload($session, true), 200, $noStore);
    }

    /**
     * Shared real-time Live Attendance Monitor payload for both Teachers and authorized Student Assistants.
     */
    public function buildLiveClockInsPayload(AttendanceSession $session, bool $runStalenessAudit = true): array
    {
        $session->loadMissing('subject');
        $subject = $session->subject;
        if (!$subject) {
            return [
                'clockins' => [],
                'stats' => [
                    'total_students' => 0,
                    'clocked_in'     => 0,
                    'inside_radius'  => 0,
                    'present'        => 0,
                    'late'           => 0,
                    'outside_area'   => 0,
                    'escaped'        => 0,
                    'absent'         => 0,
                    'progress'       => 0,
                ],
                'session' => null,
            ];
        }

        $students = $subject->getAllStudents();
        $studentIds = $students->modelKeys();
        $sessionDateManila = $session->created_at
            ? $session->created_at->copy()->timezone('Asia/Manila')->toDateString()
            : now('Asia/Manila')->toDateString();

        $todayRecords = $studentIds !== []
            ? Attendance::with('user')
                ->where('subject_code', $session->subject_code)
                ->where('date', $sessionDateManila)
                ->whereIn('user_id', $studentIds)
                ->get()
            : collect();

        // Only query PeerVouchRequest when at least one peer check-in exists
        $hasPeerCheckIns = $todayRecords->contains('verification_channel', 'peer_biometric');
        $peerVouchers = $hasPeerCheckIns
            ? \App\Models\PeerVouchRequest::with('voucher')
                ->where('session_id', $session->id)->where('status', 'verified')
                ->get()->keyBy('subject_student_id')
            : collect();

        $now = now();
        $graceMinutes = $session->getGracePeriodMinutes();
        $gpsMonitoringActive = app(\App\Services\FeatureFlagService::class)->enabled('feature.gps_verification')
            && $session->getAllowedRadius() > 0;

        // Staleness audit: Detect students who closed their tab, killed GPS, or abandoned presence monitoring.
        // Only run on records belonging to THIS active session that are not already completed/exempt.
        if ($runStalenessAudit && $gpsMonitoringActive && $session->active && $now->lte($session->session_ends_at)) {
            $broadcastTeacherId = (int) ($subject->instructor_id ?: $session->created_by);
            foreach ($todayRecords as $record) {
                if ((int) $record->session_id !== (int) $session->id) {
                    continue;
                }
                if ($record->monitoring_status === 'completed' || $record->isPresenceMonitoringExempt()) {
                    continue;
                }
                if (!in_array($record->status, ['Present', 'Late'], true) || (bool) $record->excused) {
                    continue;
                }

                // If geofencing was previously disabled for this record and just re-enabled,
                // start a fresh heartbeat baseline instead of instantaneously marking Escaped.
                if ($record->monitoring_status === 'disabled') {
                    $reset = DB::transaction(function () use ($record, $session, $now): bool {
                        $locked = Attendance::whereKey($record->id)->lockForUpdate()->first();
                        if (!$locked
                            || (int) $locked->session_id !== (int) $session->id
                            || $locked->monitoring_status !== 'disabled'
                            || $locked->isPresenceMonitoringExempt()
                            || !in_array($locked->status, ['Present', 'Late'], true)
                            || (bool) $locked->excused) {
                            return false;
                        }
                        $locked->update([
                            'monitoring_status' => 'active',
                            'last_location_check_at' => $now,
                            'last_latitude' => null,
                            'last_longitude' => null,
                            'last_accuracy' => null,
                            'last_distance_meters' => null,
                            'outside_since' => null,
                            'consecutive_outside_count' => 0,
                        ]);
                        return true;
                    }, 3);
                    if ($reset) {
                        $record->monitoring_status = 'active';
                        $record->last_location_check_at = $now;
                        $record->outside_since = null;
                    }
                    continue;
                }

                // A silent phone (locked screen, closed page) is flagged below, never marked Escaped by itself.
                if ($record->hasExceededPresenceGrace($graceMinutes, $now)) {
                    $transitioned = DB::transaction(function () use ($record, $session, $now, $graceMinutes): ?Attendance {
                        $locked = Attendance::whereKey($record->id)->lockForUpdate()->first();
                        if (!$locked
                            || (int) $locked->session_id !== (int) $session->id
                            || $locked->monitoring_status === 'completed'
                            || $locked->monitoring_status === 'disabled'
                            || $locked->isPresenceMonitoringExempt()
                            || !in_array($locked->status, ['Present', 'Late'], true)
                            || (bool) $locked->excused) {
                            return null;
                        }

                        if (!$locked->hasExceededPresenceGrace($graceMinutes, $now)) {
                            return null;
                        }

                        $locked->update([
                            'status'                    => 'Escaped',
                            'escaped_at'                => $now,
                            'monitoring_status'         => 'escaped',
                            'consecutive_outside_count' => max(3, ($locked->consecutive_outside_count ?? 0) + 1),
                        ]);

                        return $locked;
                    }, 3);

                    if ($transitioned) {
                        $record->status = 'Escaped';
                        $record->monitoring_status = 'escaped';
                        $record->escaped_at = $now;

                        try {
                            broadcast(new TeacherAttendanceUpdated(
                                $broadcastTeacherId,
                                $record->user->name ?? 'Student',
                                $session->subject_code,
                                'Escaped',
                                'status_override',
                                (string) $record->user_id,
                                $record->id,
                                null,
                                (int) $session->id
                            ));
                        } catch (\Throwable $e) {}
                    }
                }
            }
        }

        $todayRecordsByUserId = $todayRecords->keyBy('user_id');

        $sessionActive = $session->isSessionActive();
        // Not for a student assistant: a sign is not proof, and classmates should not see it.
        $showLocationWarning = $gpsMonitoringActive && ! Auth::user()?->isStudent();
        $strictClass = \App\Services\TestDataService::isTestClass($subject) && ! Auth::user()?->isStudent();
        $canRelease = $sessionActive && $gpsMonitoringActive && Auth::user()?->isTeacher()
            && (int) $subject->instructor_id === (int) Auth::id();
        $clockins = $students->toBase()->map(function (User $student) use ($session, $todayRecordsByUserId, $peerVouchers, $gpsMonitoringActive, $sessionActive, $canRelease, $strictClass, $showLocationWarning, $graceMinutes, $now): array {
            $record = $todayRecordsByUserId->get($student->id);
            $inSession = $record && (int) $record->session_id === (int) $session->id;
            $rawStatus = $record ? $record->status : 'Missing';
            $monitoringStatus = $record ? ($record->monitoring_status ?? 'active') : null;

            // Determine status for teacher/assistant display
            if ($rawStatus === 'Escaped') {
                $status = 'Escaped';
            } elseif ($gpsMonitoringActive && $rawStatus !== 'Missing' && $rawStatus !== 'Absent' && $monitoringStatus === 'warning') {
                $status = 'Outside Area';
            } else {
                $status = $rawStatus;
            }

            // Weak signal or a silent phone never marks a student Escaped; the teacher is asked to look instead.
            $lastClearCheck = $record?->last_location_check_at ?? $record?->checked_in_at;
            $needsCheck = $sessionActive && $gpsMonitoringActive && $inSession
                && !in_array($monitoringStatus, ['warning', 'disabled', 'completed'], true) && !$record->isPresenceMonitoringExempt()
                && in_array($rawStatus, ['Present', 'Late'], true) && !$record->excused
                && ($lastClearCheck === null || $lastClearCheck->diffInMinutes($now, false) >= $graceMinutes);

            $distanceText = null;
            if ($record && $record->last_distance_meters !== null) {
                $distanceText = round($record->last_distance_meters) . 'm';
            }

            $lastVerifiedText = null;
            if ($record && $record->last_location_check_at) {
                $lastVerifiedText = Carbon::parse($record->last_location_check_at)->format('h:i A');
            }

            $profileAvatarUrl = $student->profile_image
                ? (str_starts_with($student->profile_image, 'http') ? $student->profile_image : public_storage_url($student->profile_image))
                : null;
            $hasCapturedSelfie = (bool) ($record && !empty($record->verification_selfie_path));
            $selfieUrl = $hasCapturedSelfie
                ? route('attendance.selfie', ['session' => $session->id, 'attendance' => $record->id])
                : $profileAvatarUrl;
            $photoSource = $hasCapturedSelfie ? 'selfie' : ($profileAvatarUrl ? 'profile' : 'initials');
            $checkedInTs = $record
                ? ($record->checked_in_at?->timestamp
                    ?? ($record->time_in ? Carbon::parse(($record->date?->toDateString() ?? now('Asia/Manila')->toDateString()) . ' ' . $record->time_in, 'Asia/Manila')->timestamp : $record->updated_at?->timestamp))
                : null;
            $isCheckedIn = in_array($rawStatus, ['Present', 'Late', 'Escaped'], true);

            return [
                'id'                   => $student->id,
                'attendance_id'        => $record?->id,
                'name'                 => $student->name,
                'student_number'       => $student->student_number ?? '—',
                'status'               => $status,
                'raw_status'           => $rawStatus,
                'monitoring_status'    => $monitoringStatus,
                'can_release'          => $canRelease && $inSession && $record->canReleaseFromPresence(),
                'released'             => $sessionActive && $inSession && $monitoringStatus === 'completed' && in_array($rawStatus, ['Present', 'Late'], true),
                'needs_check'          => $needsCheck,
                // No face was checked: the finger may belong to someone else who uses this phone.
                'fingerprint_only'     => $strictClass && $inSession && in_array($rawStatus, ['Present', 'Late'], true) && $record->method === 'qr',
                'location_warning'     => $showLocationWarning && $inSession && !$record->isPresenceMonitoringExempt() && in_array($rawStatus, ['Present', 'Late'], true)
                    ? $record->location_warning : null,
                'is_checked_in'        => $isCheckedIn,
                'time'                 => ($record && $record->time_in) ? Carbon::parse($record->time_in)->format('h:i A') : '—',
                'checked_in_at'        => $checkedInTs,
                'last_verified'        => $lastVerifiedText,
                'verification_method'  => $record?->method,
                'verification_channel' => $record?->verification_channel,
                'voucher_student_name' => $record?->verification_channel === 'peer_biometric'
                    ? $peerVouchers->get($student->id)?->voucher?->name : null,
                'distance'             => $distanceText,
                'outside_since'        => ($record && $record->outside_since) ? Carbon::parse($record->outside_since)->format('h:i A') : null,
                'escaped_at'           => ($record && $record->escaped_at) ? Carbon::parse($record->escaped_at)->format('h:i A') : null,
                'has_captured_selfie'  => $hasCapturedSelfie,
                'selfie_url'           => $selfieUrl,
                'photo_source'         => $photoSource,
                'avatar'               => $profileAvatarUrl
                    ?? ('https://ui-avatars.com/api/?name=' . urlencode($student->name) . '&background=7c2d12&color=fff&size=80'),
                'sort_order'           => match($status) {
                    'Escaped'      => 0,
                    'Outside Area' => 1,
                    'Present'      => 2,
                    'Late'         => 3,
                    default        => 4
                },
            ];
        })->sortBy(fn (array $row): string => sprintf(
            '%d|%012d|%010d|%s',
            $row['sort_order'],
            $row['checked_in_at'] ? max(0, 999999999999 - (int) $row['checked_in_at']) : 999999999999,
            $row['attendance_id'] ? max(0, 9999999999 - (int) $row['attendance_id']) : 9999999999,
            strtolower($row['name'])
        ))->values()->all();

        $totalStudents = $students->count();
        $released = count(array_filter(array_column($clockins, 'released')));

        $escaped = $todayRecords->where('status', 'Escaped')->count();
        $outsideArea = $gpsMonitoringActive
            ? $todayRecords->where('monitoring_status', 'warning')->whereNotIn('status', ['Escaped', 'Absent'])->count()
            : 0;
        $present = $gpsMonitoringActive
            ? $todayRecords->where('status', 'Present')->where('monitoring_status', '!=', 'warning')->count()
            : $todayRecords->where('status', 'Present')->count();
        $late = $gpsMonitoringActive
            ? $todayRecords->where('status', 'Late')->where('monitoring_status', '!=', 'warning')->count()
            : $todayRecords->where('status', 'Late')->count();
        $clockedIn = $todayRecords->whereIn('status', ['Present', 'Late', 'Escaped'])->count();
        $absent = max(0, $totalStudents - $clockedIn);
        $progress = $totalStudents > 0 ? round(($clockedIn / $totalStudents) * 100) : 0;

        $classParts = array_filter([
            $subject->course ? trim((string) $subject->course) : null,
            $subject->year_level ? 'Year ' . trim((string) $subject->year_level) : null,
            $subject->section ? 'Sec ' . trim((string) $subject->section) : null,
        ]);

        return [
            'clockins' => $clockins,
            'stats' => [
                'total_students' => $totalStudents,
                'clocked_in'     => $clockedIn,
                'present'        => $present,
                'late'           => $late,
                'outside_area'   => $outsideArea,
                'escaped'        => $escaped,
                'needs_check'    => count(array_filter(array_column($clockins, 'needs_check'))),
                'absent'         => $absent,
                'inside_radius'  => $present + $late - $released,
                'progress'       => $progress,
            ],
            'session' => [
                'id'            => $session->id,
                'active'        => $sessionActive,
                'subject_code'  => $subject->code,
                'subject_name'  => $subject->name,
                'class_label'   => $classParts !== [] ? implode(' · ', $classParts) : 'Class',
                'started_at'    => $session->created_at?->copy()->timezone('Asia/Manila')->format('h:i A'),
                'started_at_ts' => $session->created_at?->timestamp,
                'ends_at_ts'    => $session->session_ends_at?->timestamp,
                'radius_meters' => $gpsMonitoringActive ? (int) $session->getAllowedRadius() : 0,
            ],
        ];
    }

    /**
     * Stream an authorized student's encrypted check-in verification selfie strictly within its session.
     */
    public function showAttendanceSelfie(
        Request $request,
        AttendanceSession $session,
        Attendance $attendance,
        \App\Services\AttendanceSelfieService $selfies
    ) {
        $user = $request->user();
        abort_unless($user && $user->isActive(), 403);

        $session->loadMissing('subject');
        $isAuthorized = ($user->isAdmin())
            || $user->can('view', $session)
            || $user->can('viewAssistantQr', $session)
            || (int) $user->id === (int) $attendance->user_id;

        abort_unless($isAuthorized, 403);

        $sessionDateManila = $session->created_at
            ? $session->created_at->copy()->timezone('Asia/Manila')->toDateString()
            : now('Asia/Manila')->toDateString();
        $belongsToSession = (int) $attendance->session_id === (int) $session->id
            || ($attendance->subject_code === $session->subject_code && $attendance->date?->toDateString() === $sessionDateManila);

        abort_unless($belongsToSession, 404);

        $bytes = $selfies->readDecrypted($attendance);
        abort_if($bytes === null, 404);

        return response($bytes, 200, [
            'Content-Type' => 'image/jpeg',
            'Cache-Control' => 'private, max-age=300, no-transform',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    // ─────────────────────────────────────────
    // Teacher: Manual override student status
    // ─────────────────────────────────────────
    public function overrideStudentStatus(Request $request)
    {
        $request->validate([
            'session_id' => 'required|integer',
            'student_id' => 'required|integer',
            'status'     => 'required|string|in:Present,Absent,Late,Escaped'
        ]);

        $session = AttendanceSession::with('subject')->find($request->session_id);
        if (!$session) {
            return response()->json(['success' => false, 'message' => 'Session not found.'], 404);
        }

        $teacher = Auth::user();
        $subject = $session->subject;
        if (!$subject) {
            return response()->json(['success' => false, 'message' => 'The session is not linked to a valid class.'], 422);
        }

        $isAuthorized = $teacher->canMutateAsAdmin()
            || (int) $subject->instructor_id === (int) $teacher->id;
        if (!$isAuthorized) {
            return response()->json(['success' => false, 'message' => 'You are not authorized to update attendance for this session.'], 403);
        }

        if (!$session->isSessionActive()) {
            return response()->json(['success' => false, 'message' => 'Attendance overrides can only be performed on an active session.'], 422);
        }

        $student = User::where('id', $request->student_id)->where('role', 'student')->first();
        if (!$student) {
            return response()->json(['success' => false, 'message' => 'Student not found.'], 404);
        }

        if (!$subject->hasStudent($student)) {
            return response()->json(['success' => false, 'message' => 'This student is not enrolled in this class.'], 403);
        }

        $sessionDateManila = $session->created_at
            ? $session->created_at->copy()->timezone('Asia/Manila')->toDateString()
            : now('Asia/Manila')->toDateString();

        $attendance = \Illuminate\Support\Facades\DB::transaction(function () use ($student, $session, $subject, $request, $sessionDateManila) {
            $isAbsent = $request->status === 'Absent';
            $isEscaped = $request->status === 'Escaped';
            $nowApp = now();
            $nowManila = now('Asia/Manila');

            $existing = Attendance::where('user_id', $student->id)
                ->where('date', $sessionDateManila)
                ->where(function ($q) use ($session) {
                    $q->where('session_id', $session->id)
                      ->orWhere('subject_code', $session->subject_code);
                })
                ->lockForUpdate()
                ->first();

            // A student marked absent by mistake gets the time they really checked in back.
            $checkedInAt = $existing && (int) $existing->session_id === (int) $session->id ? $existing->checked_in_at : null;
            $timeIn = $isAbsent ? null : ($existing?->time_in ?: ($checkedInAt?->copy()->timezone('Asia/Manila') ?? $nowManila)->format('H:i:s'));

            $att = Attendance::updateOrCreateRecord(
                [
                    'user_id'      => $student->id,
                    'subject_code' => $session->subject_code,
                    'date'         => $sessionDateManila,
                ],
                [
                    'status'                    => $request->status,
                    'time_in'                   => $timeIn,
                    'session_id'                => $session->id,
                    'subject_id'                => $subject->id,
                    'subject_name'              => $subject->name,
                    'class'                     => $subject->section ?? $student->section ?? 'Regular',
                    'method'                    => 'manual',
                    'excused'                   => false,
                    'excuse_note'               => null,
                    'academic_year_id'          => \App\Models\AcademicYear::currentId(),
                    'outside_since'             => $isEscaped ? ($existing->outside_since ?? $nowApp) : null,
                    'consecutive_outside_count' => $isEscaped ? 3 : 0,
                    'escaped_at'                => $isEscaped ? $nowApp : null,
                    'monitoring_status'         => $isEscaped ? 'escaped' : ($isAbsent ? 'inactive' : 'manual_verified'),
                ]
            );

            activity()
                ->performedOn($att)
                ->causedBy(Auth::user())
                ->log("Teacher override: {$student->name} marked as {$request->status} for {$session->subject_code}");

            try {
                broadcast(new TeacherAttendanceUpdated(
                    (int) ($subject->instructor_id ?: $session->created_by ?: Auth::id()),
                    $student->name,
                    $session->subject_code,
                    $att->status,
                    'status_override',
                    (string) $student->id,
                    $att->id
                ));
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning('Teacher attendance broadcast failed on override', [
                    'error'      => $e->getMessage(),
                    'session_id' => $session->id,
                ]);
            }

            return $att;
        }, 3);

        \App\View\Composers\SidebarComposer::forgetStudentCache((int) $student->id);
        \App\Services\AnalyticsService::forgetTeacherDashboardCache((int) ($subject->instructor_id ?: $teacher->id), $sessionDateManila);

        return response()->json([
            'success' => true,
            'message' => "Student status updated to {$request->status}.",
            'status'  => $attendance->status,
        ])->header('Cache-Control', 'private, no-store, max-age=0');
    }

    // ─────────────────────────────────────────
    // Student: Periodic Presence Verification Ping
    // ─────────────────────────────────────────
    /**
     * Resolve the attendance date for a session, anchoring overnight sessions
     * that cross midnight to the session's start date in Asia/Manila.
     */
    private function resolveSessionAttendanceDate(AttendanceSession $session, ?Carbon $nowManila = null): string
    {
        $now = $nowManila ? $nowManila->copy()->timezone('Asia/Manila') : now('Asia/Manila');
        $today = $now->toDateString();
        if ($session->created_at) {
            $sessionStart = $session->created_at->copy()->timezone('Asia/Manila');
            $hoursElapsed = $sessionStart->diffInHours($now, false);
            if ($sessionStart->toDateString() !== $today && $hoursElapsed >= 0 && $hoursElapsed <= 18) {
                return $sessionStart->toDateString();
            }
        }

        return $today;
    }

    public function verifyPresence(Request $request)
    {
        $gpsVerificationEnabled = app(\App\Services\FeatureFlagService::class)->enabled('feature.gps_verification');
        $request->validate([
            'session_id'            => 'required|integer',
            'latitude'              => ['nullable', ValidCoordinate::latitude()],
            'longitude'             => ['nullable', ValidCoordinate::longitude()],
            'accuracy'              => 'nullable|numeric|max:1000000',
            'location_timestamp_ms' => 'nullable|numeric',
            'location_is_mock' => 'nullable|boolean',
            'error_code'            => 'nullable|string|max:50',
            'error_message'         => 'nullable|string|max:255',
        ]);

        $noStore = ['Cache-Control' => 'private, no-store, max-age=0'];

        $user = $request->user();
        if (!$user) {
            return response()->json(['success' => false, 'message' => 'Unauthenticated.'], 401, $noStore);
        }

        $session = AttendanceSession::with('subject')->find($request->session_id);
        if (!$session) {
            return response()->json(['success' => false, 'message' => 'Attendance session not found.'], 404, $noStore);
        }

        $sessionDateManila = $this->resolveSessionAttendanceDate($session);

        // Check if session has expired or ended — ONLY finalize attendance rows belonging to THIS session_id
        if (!$session->active || now()->gt($session->session_ends_at)) {
            $att = Attendance::where('user_id', $user->id)
                ->where('session_id', $session->id)
                ->latest('id')
                ->first();

            if ($att && in_array($att->status, ['Present', 'Late'], true) && !(bool) $att->excused && $att->monitoring_status !== 'completed') {
                DB::transaction(function () use ($att, $session): void {
                    $locked = Attendance::whereKey($att->id)->lockForUpdate()->first();
                    if ($locked
                        && (int) $locked->session_id === (int) $session->id
                        && in_array($locked->status, ['Present', 'Late'], true)
                        && !(bool) $locked->excused
                        && $locked->monitoring_status !== 'completed') {
                        $locked->update(['monitoring_status' => 'completed']);
                    }
                }, 3);
                $att->refresh();
            }

            return response()->json([
                'success'           => true,
                'session_active'    => false,
                'monitoring_status' => 'completed',
                'status'            => $att?->status,
                'message'           => 'Attendance session has ended. Presence monitoring finalized.'
            ], 200, $noStore);
        }

        // Find student attendance record for THIS session (supports overnight sessions crossing midnight;
        // only falls back by subject + session date when session_id IS NULL)
        $attendance = Attendance::where('user_id', $user->id)
            ->where(function ($q) use ($session, $sessionDateManila) {
                $q->where('session_id', $session->id)
                    ->orWhere(function ($legacy) use ($session, $sessionDateManila) {
                        $legacy->whereNull('session_id')
                            ->where('date', $sessionDateManila)
                            ->where(function ($sub) use ($session) {
                                if ($session->subject) {
                                    $sub->where('subject_id', $session->subject->id)
                                        ->orWhere('subject_code', $session->subject_code);
                                } else {
                                    $sub->where('subject_code', $session->subject_code);
                                }
                            });
                    });
            })
            ->latest('id')
            ->first();

        if (!$attendance) {
            return response()->json([
                'success' => false,
                'message' => 'No clock-in record found for this session. Please scan or enter attendance code first.'
            ], 404, $noStore);
        }

        // Peer-verified or teacher-verified records do not require continuous GPS phone heartbeats.
        if (($attendance->verification_channel ?? '') === 'peer_biometric'
            || ($attendance->method ?? '') === 'peer_biometric') {
            return response()->json([
                'success'           => true,
                'status'            => $attendance->status,
                'monitoring_status' => 'peer_verified',
                'message'           => 'Attendance was verified via Peer Snap.',
            ], 200, $noStore);
        }

        if ($attendance->isPresenceMonitoringExempt()) {
            return response()->json([
                'success'           => true,
                'status'            => $attendance->status,
                'monitoring_status' => 'manual_verified',
                'message'           => 'Attendance was verified by your teacher.',
            ], 200, $noStore);
        }

        // If student is already marked Escaped, escape remains final unless teacher overrides
        if ($attendance->status === 'Escaped') {
            return response()->json([
                'success'           => true,
                'status'            => 'Escaped',
                'monitoring_status' => 'escaped',
                'escaped_at'        => $attendance->escaped_at ? $attendance->escaped_at->format('h:i A') : null,
                'message'           => 'Your attendance was marked as ESCAPED because you remained outside the attendance area. Contact your teacher if this was an error.'
            ], 200, $noStore);
        }

        // Reject presence pings for Absent, Excused, or already-completed rows
        if (!in_array($attendance->status, ['Present', 'Late'], true) || (bool) $attendance->excused) {
            return response()->json([
                'success'           => false,
                'status'            => $attendance->status,
                'monitoring_status' => $attendance->monitoring_status ?? 'inactive',
                'message'           => 'Presence monitoring applies only to active Present or Late check-ins.',
            ], 422, $noStore);
        }

        $now = now();
        $radius = $gpsVerificationEnabled ? $session->getAllowedRadius() : 0;
        $graceMinutes = $session->getGracePeriodMinutes();
        $broadcastTeacherId = (int) ($session->subject?->instructor_id ?: $session->created_by);

        $completedResponse = static function (Attendance $record, ?AttendanceSession $current) use ($noStore) {
            $active = $current && $current->isSessionActive();
            return response()->json([
                'success'           => true,
                'session_active'    => $active,
                'monitoring_status' => 'completed',
                'status'            => $record->status,
                'message'           => $active
                    ? 'Your teacher has approved your departure. Location checks have stopped.'
                    : 'Attendance session has ended. Presence monitoring finalized.',
            ], 200, $noStore);
        };
        if ($attendance->monitoring_status === 'completed') {
            return $completedResponse($attendance, $session);
        }

        $lockedGuardResponse = function (?Attendance $locked, ?AttendanceSession $lockedSession) use ($noStore, $completedResponse): ?\Illuminate\Http\JsonResponse {
            if (!$locked) {
                return response()->json(['success' => false, 'message' => 'Attendance record not found.'], 404, $noStore);
            }
            if (($locked->verification_channel ?? '') === 'peer_biometric' || ($locked->method ?? '') === 'peer_biometric') {
                return response()->json([
                    'success'           => true,
                    'status'            => $locked->status,
                    'monitoring_status' => 'peer_verified',
                    'message'           => 'Attendance was verified via Peer Snap.',
                ], 200, $noStore);
            }
            if ($locked->isPresenceMonitoringExempt()) {
                return response()->json([
                    'success'           => true,
                    'status'            => $locked->status,
                    'monitoring_status' => 'manual_verified',
                    'message'           => 'Attendance was verified by your teacher.',
                ], 200, $noStore);
            }
            if ($locked->status === 'Escaped') {
                return response()->json([
                    'success'           => true,
                    'status'            => 'Escaped',
                    'monitoring_status' => 'escaped',
                    'escaped_at'        => $locked->escaped_at ? $locked->escaped_at->format('h:i A') : null,
                    'message'           => 'Your attendance was marked as ESCAPED because you remained outside the attendance area. Contact your teacher if this was an error.'
                ], 200, $noStore);
            }
            if ($locked->monitoring_status === 'completed') {
                return $completedResponse($locked, $lockedSession);
            }
            if (!in_array($locked->status, ['Present', 'Late'], true) || (bool) $locked->excused) {
                return response()->json([
                    'success'           => false,
                    'status'            => $locked->status,
                    'monitoring_status' => $locked->monitoring_status ?? 'inactive',
                    'message'           => 'Presence monitoring applies only to active Present or Late check-ins.',
                ], 422, $noStore);
            }
            return null;
        };

        $broadcastEvent = null;
        $broadcastIfNeeded = function () use (&$broadcastEvent, $broadcastTeacherId, $user, $session, $attendance): void {
            if ($broadcastEvent === null) {
                return;
            }
            try {
                broadcast(new TeacherAttendanceUpdated(
                    $broadcastTeacherId,
                    $user->name,
                    $session->subject_code,
                    $broadcastEvent['status'],
                    $broadcastEvent['type'],
                    (string) $user->id,
                    $attendance->id
                ));
            } catch (\Throwable $e) {}
            $broadcastEvent = null;
        };

        $enforceLockedSessionAndGrace = function (
            ?Attendance $locked,
            ?AttendanceSession $lockedSession,
            bool $enforceActiveGeofence = true,
            ?array $escapeExtraFields = null,
            ?array $escapeResponseExtra = null
        ) use ($lockedGuardResponse, $gpsVerificationEnabled, $now, $noStore, &$broadcastEvent): ?\Illuminate\Http\JsonResponse {
            if ($guard = $lockedGuardResponse($locked, $lockedSession)) {
                return $guard;
            }

            if (!$lockedSession || !$lockedSession->isSessionActive()) {
                if ((int) $locked->session_id === (int) ($lockedSession?->id ?? 0) && $locked->monitoring_status !== 'completed') {
                    $locked->update(['monitoring_status' => 'completed']);
                }
                return response()->json([
                    'success'           => true,
                    'session_active'    => false,
                    'monitoring_status' => 'completed',
                    'status'            => $locked->status,
                    'message'           => 'Attendance session has ended. Presence monitoring finalized.',
                ], 200, $noStore);
            }

            $currentRadius = $gpsVerificationEnabled ? $lockedSession->getAllowedRadius() : 0;
            $currentGrace = $lockedSession->getGracePeriodMinutes();

            if (!$enforceActiveGeofence && $currentRadius > 0) {
                // Teacher concurrently enabled geofencing (0 -> >0) while this request arrived:
                // reset baseline to active instead of overwriting with 'disabled'.
                $locked->update([
                    'monitoring_status'         => 'active',
                    'last_location_check_at'    => $now,
                    'last_latitude'             => null,
                    'last_longitude'            => null,
                    'last_accuracy'             => null,
                    'last_distance_meters'      => null,
                    'outside_since'             => null,
                    'consecutive_outside_count' => 0,
                ]);
                return response()->json([
                    'success'              => true,
                    'status'               => $locked->status,
                    'monitoring_status'    => 'active',
                    'radius'               => $currentRadius,
                    'grace_period_minutes' => $currentGrace,
                    'message'              => 'Your teacher turned on the location check. Checking your place now.',
                ], 200, $noStore);
            }

            if ($enforceActiveGeofence) {
                if ($currentRadius <= 0) {
                    $locked->update([
                        'last_latitude'             => null,
                        'last_longitude'            => null,
                        'last_accuracy'             => null,
                        'last_distance_meters'      => null,
                        'outside_since'             => null,
                        'consecutive_outside_count' => 0,
                        'monitoring_status'         => 'disabled',
                    ]);
                    return response()->json([
                        'success'           => true,
                        'status'            => $locked->status,
                        'monitoring_status' => 'disabled',
                        'distance'          => null,
                        'radius'            => 0,
                        'message'           => 'Presence monitoring is disabled for this session.',
                    ], 200, $noStore);
                }

                // Transitioning out of disabled mode: reset heartbeat baseline cleanly so a following
                // unreliable_gps or warning update never leaves a stale last_location_check_at.
                if ($locked->monitoring_status === 'disabled') {
                    $locked->update([
                        'monitoring_status'         => 'active',
                        'last_location_check_at'    => $now,
                        'last_latitude'             => null,
                        'last_longitude'            => null,
                        'last_accuracy'             => null,
                        'last_distance_meters'      => null,
                        'outside_since'             => null,
                        'consecutive_outside_count' => 0,
                    ]);
                } else {
                    if ($locked->hasExceededPresenceGrace($currentGrace, $now)) {
                        $locked->update(array_merge([
                            'status'                    => 'Escaped',
                            'escaped_at'                => $now,
                            'consecutive_outside_count' => max(3, ($locked->consecutive_outside_count ?? 0) + 1),
                            'monitoring_status'         => 'escaped',
                        ], $escapeExtraFields ?? []));
                        $broadcastEvent = ['status' => 'Escaped', 'type' => 'status_override'];

                        return response()->json(array_merge([
                            'success'           => true,
                            'status'            => 'Escaped',
                            'monitoring_status' => 'escaped',
                            'radius'            => $currentRadius,
                            'escaped_at'        => $now->format('h:i A'),
                            'message'           => 'Your grace period expired before presence could be re-verified. Your attendance has been marked as ESCAPED.',
                        ], $escapeResponseExtra ?? []), 200, $noStore);
                    }
                }
            }

            return null;
        };

        if ($radius <= 0) {
            return DB::transaction(function () use ($attendance, $session, $now, $enforceLockedSessionAndGrace, $noStore) {
                $lockedSession = AttendanceSession::whereKey($session->id)->lockForUpdate()->first();
                $locked = Attendance::whereKey($attendance->id)->lockForUpdate()->first();
                if ($guard = $enforceLockedSessionAndGrace($locked, $lockedSession, false)) {
                    return $guard;
                }
                // Do not persist unvalidated client GPS coordinates when geofencing is disabled
                // so disabled sessions cannot poison cross-session impossibleRecentJump() checks.
                $locked->update([
                    'last_location_check_at'    => $now,
                    'last_latitude'             => null,
                    'last_longitude'            => null,
                    'last_accuracy'             => null,
                    'last_distance_meters'      => null,
                    'outside_since'             => null,
                    'consecutive_outside_count' => 0,
                    'monitoring_status'         => 'disabled',
                ]);

                return response()->json([
                    'success'           => true,
                    'status'            => $locked->status,
                    'monitoring_status' => 'disabled',
                    'distance'          => null,
                    'radius'            => 0,
                    'message'           => 'Presence monitoring is disabled for this session.'
                ], 200, $noStore);
            }, 3);
        }

        // 1. Client-reported GPS permission denial or location hardware failure
        $reportsWeakSignal = $request->input('error_code') === 'weak_signal';
        if ($request->filled('error_code') && !$reportsWeakSignal) {
            $response = DB::transaction(function () use ($attendance, $session, $now, $enforceLockedSessionAndGrace, $noStore, &$broadcastEvent) {
                $lockedSession = AttendanceSession::whereKey($session->id)->lockForUpdate()->first();
                $locked = Attendance::whereKey($attendance->id)->lockForUpdate()->first();
                if ($guard = $enforceLockedSessionAndGrace($locked, $lockedSession, true)) {
                    return $guard;
                }

                $currentGrace = $lockedSession->getGracePeriodMinutes();
                $outsideSince = $locked->outside_since ? Carbon::parse($locked->outside_since) : $now;
                $newConsecutiveCount = ($locked->consecutive_outside_count ?? 0) + 1;
                $elapsedSeconds = max(0, (int) $outsideSince->diffInSeconds($now, false));
                $elapsedMinutes = max(0, (int) $outsideSince->diffInMinutes($now, false));

                // Grace period check
                if ($elapsedMinutes >= $currentGrace && $newConsecutiveCount >= 2) {
                    $locked->update([
                        'status'                    => 'Escaped',
                        'escaped_at'                => $now,
                        'outside_since'             => $outsideSince,
                        'consecutive_outside_count' => $newConsecutiveCount,
                        'monitoring_status'         => 'escaped',
                    ]);
                    $broadcastEvent = ['status' => 'Escaped', 'type' => 'status_override'];

                    return response()->json([
                        'success'           => true,
                        'status'            => 'Escaped',
                        'monitoring_status' => 'escaped',
                        'escaped_at'        => $now->format('h:i A'),
                        'message'           => 'Your location was off for too long, so you are marked as Escaped. Talk to your teacher.'
                    ], 200, $noStore);
                }

                // Never refresh last_location_check_at on an error ping so silence gaps
                // cannot be reset and stale coordinates are not re-timestamped.
                $locked->update([
                    'outside_since'             => $outsideSince,
                    'consecutive_outside_count' => $newConsecutiveCount,
                    'monitoring_status'         => 'warning',
                ]);

                $remainingGraceSeconds = max(0, ($currentGrace * 60) - $elapsedSeconds);

                return response()->json([
                    'success'                 => true,
                    'status'                  => $locked->status,
                    'monitoring_status'       => 'warning',
                    'outside_since'           => $outsideSince->toIso8601String(),
                    'remaining_grace_seconds' => $remainingGraceSeconds,
                    'grace_period_minutes'    => $currentGrace,
                    'message'                 => 'Your location is off. Turn it on now, or you will be marked as Escaped.'
                ], 200, $noStore);
            }, 3);

            $broadcastIfNeeded();

            return $response;
        }

        $warningMeta = static function (Attendance $locked, int $activeGraceMinutes) use ($now): array {
            if ($locked->monitoring_status !== 'warning' || $locked->outside_since === null) {
                return [];
            }
            $outsideSince = Carbon::parse($locked->outside_since);
            $elapsedSec = max(0, (int) $outsideSince->diffInSeconds($now, false));

            return [
                'outside_since'           => $outsideSince->toIso8601String(),
                'remaining_grace_seconds' => max(0, ($activeGraceMinutes * 60) - $elapsedSec),
                'grace_period_minutes'    => $activeGraceMinutes,
            ];
        };

        $respondUnreliable = function (string $message, array $extraPayload = []) use ($attendance, $session, $enforceLockedSessionAndGrace, $warningMeta, $noStore, $broadcastIfNeeded) {
            $resp = DB::transaction(function () use ($attendance, $session, $enforceLockedSessionAndGrace, $warningMeta, $noStore, $message, $extraPayload) {
                $lockedSession = AttendanceSession::whereKey($session->id)->lockForUpdate()->first();
                $locked = Attendance::whereKey($attendance->id)->lockForUpdate()->first();
                if ($guard = $enforceLockedSessionAndGrace($locked, $lockedSession, true)) {
                    return $guard;
                }
                $currentGrace = $lockedSession->getGracePeriodMinutes();
                // Never overwrite last_location_check_at or last_accuracy on discarded fixes.
                $nextMonitoringStatus = $locked->recordWeakSignal();

                return response()->json(array_merge([
                    'success'           => true,
                    'status'            => $locked->status,
                    'monitoring_status' => $nextMonitoringStatus,
                    'message'           => $message,
                ], $extraPayload, $warningMeta($locked, $currentGrace)), 200, $noStore);
            }, 3);

            $broadcastIfNeeded();
            return $resp;
        };

        // 2. The phone is responding but never settled on a usable position
        if ($reportsWeakSignal) {
            return $respondUnreliable('GPS signal is weak. Stay in class; your teacher may be asked to check you.');
        }

        if (!$request->filled('latitude') || !$request->filled('longitude')) {
            return response()->json([
                'success' => false,
                'message' => 'GPS coordinates are required while geofencing is active.',
            ], 422, $noStore);
        }

        try {
            [$studentLat, $studentLng] = self::normalizeCoordinates((float) $request->latitude, (float) $request->longitude);
        } catch (\InvalidArgumentException) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid GPS coordinates supplied.',
            ], 422, $noStore);
        }

        $accuracy = $request->filled('accuracy') ? (float) $request->accuracy : null;
        $integrity = app(LocationIntegrityService::class);
        if (LocationIntegrityService::isNullIsland($studentLat, $studentLng)) {
            return $respondUnreliable('Invalid GPS coordinates (0, 0) ignored. Retaining current presence status while acquiring fresh location.');
        }

        if ($integrity->isStaleClientFix(
            LocationIntegrityService::parseClientTimestampMs($request->input('location_timestamp_ms'))
        )) {
            return $respondUnreliable('Stale GPS fix ignored. Retaining current presence status while acquiring fresh location.');
        }

        // Do not turn an unknown or imprecise fix into an outside-classroom penalty,
        // and NEVER refresh last_location_check_at or clear an active 'warning' state.
        if ($accuracy === null || !is_finite($accuracy) || $accuracy <= 0) {
            return $respondUnreliable('Suspicious GPS accuracy reading detected. Retaining current presence status while retrying GPS fix.');
        }

        $clampedAccuracy = LocationIntegrityService::clampMetricMeters($accuracy);

        // Evaluate accuracy ceiling, classroom coordinates, Haversine distance, boundary uncertainty,
        // and grace-period transitions atomically inside the locked session/attendance transaction
        // so concurrent updateSessionLocation() / stopTeacherSession() calls cannot race.
        $center = null;
        $locationWarning = app(LocationWarning::class)->forReading($attendance->id, $studentLat, $studentLng, $accuracy,
            LocationIntegrityService::parseClientTimestampMs($request->input('location_timestamp_ms')), $request->boolean('location_is_mock'));
        $response = DB::transaction(function () use (
            $locationWarning,
            $attendance,
            $session,
            $user,
            $now,
            $studentLat,
            $studentLng,
            $accuracy,
            $clampedAccuracy,
            $gpsVerificationEnabled,
            $integrity,
            $enforceLockedSessionAndGrace,
            $warningMeta,
            $noStore,
            &$broadcastEvent,
            &$center
        ) {
            $lockedSession = AttendanceSession::whereKey($session->id)->lockForUpdate()->first();
            $locked = Attendance::whereKey($attendance->id)->lockForUpdate()->first();

            // First guard session active/disabled/expired-grace using authoritative locked session
            if ($guard = $enforceLockedSessionAndGrace($locked, $lockedSession, true)) {
                return $guard;
            }

            // Saved together with whatever this reading changes below.
            $locked->location_warning = LocationWarning::stronger($locked->location_warning, $locationWarning);
            if ($locked->isDirty('location_warning')) {
                $locked->save();
            }

            $radius = $gpsVerificationEnabled ? $lockedSession->getAllowedRadius() : 0;
            $graceMinutes = $lockedSession->getGracePeriodMinutes();
            $maxAccuracy = LocationIntegrityService::maxAcceptableAccuracyForRadius($radius);

            if ($accuracy > $maxAccuracy) {
                $nextMonitoringStatus = $locked->recordWeakSignal();

                return response()->json(array_merge([
                    'success'           => true,
                    'status'            => $locked->status,
                    'monitoring_status' => $nextMonitoringStatus,
                    'accuracy'          => round($accuracy),
                    'radius'            => $radius,
                    'message'           => 'Your phone cannot find your exact place yet. Your attendance stays the same. Trying again soon.',
                ], $warningMeta($locked, $graceMinutes)), 200, $noStore);
            }

            $coords = $this->resolveClassroomCoords($lockedSession, $studentLat, $studentLng);
            $schoolLat = $coords['schoolLat'];
            $schoolLng = $coords['schoolLng'];
            if ($schoolLat === null || $schoolLng === null) {
                $nextMonitoringStatus = $locked->recordWeakSignal();
                return response()->json(array_merge([
                    'success' => true,
                    'status' => $locked->status,
                    'monitoring_status' => $nextMonitoringStatus,
                    'message' => 'The location of this class is not set. Ask your teacher to set the room location.'
                ], $warningMeta($locked, $graceMinutes)), 200, $noStore);
            }

            $center = ['classroom_lat' => $schoolLat, 'classroom_lng' => $schoolLng];

            $distance = $this->distance($studentLat, $studentLng, $schoolLat, $schoolLng);
            $clampedDistance = LocationIntegrityService::clampMetricMeters($distance) ?? 0.0;

            if ($integrity->isUncertainBoundary($distance, $radius, $accuracy)) {
                $nextMonitoringStatus = $locked->recordWeakSignal();

                return response()->json(array_merge([
                    'success'           => true,
                    'status'            => $locked->status,
                    'monitoring_status' => $nextMonitoringStatus,
                    'distance'          => round($distance),
                    'radius'            => $radius,
                    'message'           => 'Your phone cannot tell yet if you are in the room. Your attendance stays the same. Trying again soon.',
                ], $warningMeta($locked, $graceMinutes)), 200, $noStore);
            }

            if ($integrity->isInside($distance, $radius, $accuracy)) {
                // Check for impossible velocity / teleportation leap INTO classroom (including <5s jumps)
                if ($locked->last_latitude !== null && $locked->last_longitude !== null && $locked->last_location_check_at !== null) {
                    $prevLat = (float) $locked->last_latitude;
                    $prevLng = (float) $locked->last_longitude;
                    if (!LocationIntegrityService::isNullIsland($prevLat, $prevLng)) {
                        try {
                            $distDeltaMeters = $this->distance($studentLat, $studentLng, $prevLat, $prevLng);
                        } catch (\InvalidArgumentException) {
                            $distDeltaMeters = null;
                        }
                        if ($distDeltaMeters !== null) {
                            $prevAccuracy = ($locked->last_accuracy !== null && (float) $locked->last_accuracy > 0)
                                ? (float) $locked->last_accuracy
                                : 0.0;
                            $minimumDeltaMeters = max(0.0, $distDeltaMeters - $accuracy - $prevAccuracy);
                            $secondsElapsed = (int) Carbon::parse($locked->last_location_check_at)->diffInSeconds($now, false);

                            if ($secondsElapsed >= 0 && $secondsElapsed <= 300 && $minimumDeltaMeters > 200) {
                                $effectiveSeconds = max(1, $secondsElapsed);
                                $speedMps = $minimumDeltaMeters / $effectiveSeconds;
                                // 40 m/s = 144 km/h (impossible physical movement in a school setting)
                                if ($speedMps > 40) {
                                    Log::warning('GPS spoofing / teleportation leap into classroom detected', [
                                        'user_id'         => $user->id,
                                        'session_id'      => $session->id,
                                        'speed_kmh'       => round($speedMps * 3.6),
                                        'distance_meters' => round($minimumDeltaMeters),
                                        'seconds_elapsed' => $secondsElapsed,
                                    ]);

                                    $locked->location_warning = LocationWarning::stronger($locked->location_warning, LocationWarning::JUMP);

                                    $outsideSince = $locked->outside_since ? Carbon::parse($locked->outside_since) : $now;
                                    $newConsecutiveCount = ($locked->consecutive_outside_count ?? 0) + 1;
                                    $elapsedSeconds = max(0, (int) $outsideSince->diffInSeconds($now, false));
                                    $elapsedMinutes = max(0, (int) $outsideSince->diffInMinutes($now, false));

                                    if ($elapsedMinutes >= $graceMinutes && $newConsecutiveCount >= 2) {
                                        $locked->update([
                                            'status'                    => 'Escaped',
                                            'escaped_at'                => $now,
                                            'outside_since'             => $outsideSince,
                                            'consecutive_outside_count' => $newConsecutiveCount,
                                            'monitoring_status'         => 'escaped',
                                        ]);
                                        $broadcastEvent = ['status' => 'Escaped', 'type' => 'status_override'];

                                        return response()->json([
                                            'success'           => true,
                                            'status'            => 'Escaped',
                                            'monitoring_status' => 'escaped',
                                            'distance'          => round($distance),
                                            'radius'            => $radius,
                                            'escaped_at'        => $now->format('h:i A'),
                                            'message'           => 'Your location kept jumping for too long, so you are marked as Escaped. Talk to your teacher.',
                                        ], 200, $noStore);
                                    }

                                    $locked->update([
                                        'outside_since'             => $outsideSince,
                                        'consecutive_outside_count' => $newConsecutiveCount,
                                        'monitoring_status'         => 'warning',
                                    ]);

                                    $remainingGraceSeconds = max(0, ($graceMinutes * 60) - $elapsedSeconds);

                                    return response()->json([
                                        'success'                 => true,
                                        'status'                  => $locked->status,
                                        'monitoring_status'       => 'warning',
                                        'distance'                => round($distance),
                                        'radius'                  => $radius,
                                        'outside_since'           => $outsideSince->toIso8601String(),
                                        'remaining_grace_seconds' => $remainingGraceSeconds,
                                        'grace_period_minutes'    => $graceMinutes,
                                        'message'                 => 'Your location jumped too far, too fast. Stay in the room and keep location on.'
                                    ], 200, $noStore);
                                }
                            }
                        }
                    }
                }

                // Inside allowed attendance area!
                $wasWarning = ($locked->monitoring_status === 'warning' || $locked->outside_since !== null);

                $locked->update([
                    'last_location_check_at'    => $now,
                    'last_latitude'             => $studentLat,
                    'last_longitude'            => $studentLng,
                    'last_accuracy'             => $clampedAccuracy,
                    'last_distance_meters'      => $clampedDistance,
                    'outside_since'             => null,
                    'consecutive_outside_count' => 0,
                    'monitoring_status'         => 'active',
                ]);

                if ($wasWarning) {
                    $broadcastEvent = ['status' => $locked->status, 'type' => 'presence_restored'];
                }

                return response()->json([
                    'success'           => true,
                    'status'            => $locked->status,
                    'monitoring_status' => 'active',
                    'distance'          => round($distance),
                    'radius'            => $radius,
                    'message'           => 'Presence verified inside classroom (' . round($distance) . 'm).'
                ], 200, $noStore);
            }

            // Outside allowed attendance area:
            $newConsecutiveCount = ($locked->consecutive_outside_count ?? 0) + 1;
            $outsideSince = $locked->outside_since ? Carbon::parse($locked->outside_since) : $now;
            $elapsedSeconds = max(0, (int) $outsideSince->diffInSeconds($now, false));
            $elapsedMinutes = max(0, (int) $outsideSince->diffInMinutes($now, false));

            // Grace period check: Must exceed configured grace minutes AND have at least 2 consecutive failed readings
            if ($elapsedMinutes >= $graceMinutes && $newConsecutiveCount >= 2) {
                // Mark ESCAPED
                $locked->update([
                    'status'                    => 'Escaped',
                    'escaped_at'                => $now,
                    'outside_since'             => $outsideSince,
                    'consecutive_outside_count' => $newConsecutiveCount,
                    'monitoring_status'         => 'escaped',
                    'last_location_check_at'    => $now,
                    'last_latitude'             => $studentLat,
                    'last_longitude'            => $studentLng,
                    'last_accuracy'             => $clampedAccuracy,
                    'last_distance_meters'      => $clampedDistance,
                ]);

                $broadcastEvent = ['status' => 'Escaped', 'type' => 'status_override'];

                return response()->json([
                    'success'           => true,
                    'status'            => 'Escaped',
                    'monitoring_status' => 'escaped',
                    'distance'          => round($distance),
                    'radius'            => $radius,
                    'escaped_at'        => $now->format('h:i A'),
                    'message'           => 'You have left the allowed attendance area (' . round($distance) . 'm away). Your attendance has been marked as ESCAPED because you remained outside the required attendance area.'
                ], 200, $noStore);
            }

            // Outside area, but still within grace period: Warning State
            $locked->update([
                'outside_since'             => $outsideSince,
                'consecutive_outside_count' => $newConsecutiveCount,
                'monitoring_status'         => 'warning',
                'last_location_check_at'    => $now,
                'last_latitude'             => $studentLat,
                'last_longitude'            => $studentLng,
                'last_accuracy'             => $clampedAccuracy,
                'last_distance_meters'      => $clampedDistance,
            ]);

            $remainingGraceSeconds = max(0, ($graceMinutes * 60) - $elapsedSeconds);

            return response()->json([
                'success'                 => true,
                'status'                  => $locked->status,
                'monitoring_status'       => 'warning',
                'distance'                => round($distance),
                'radius'                  => $radius,
                'outside_since'           => $outsideSince->toIso8601String(),
                'remaining_grace_seconds' => $remainingGraceSeconds,
                'grace_period_minutes'    => $graceMinutes,
                'message'                 => 'Warning: You are outside the allowed attendance area (' . round($distance) . 'm away). Please return to the classroom within ' . ceil($remainingGraceSeconds / 60) . ' minute(s) to avoid being marked Escaped.'
            ], 200, $noStore);
        }, 3);

        $broadcastIfNeeded();

        // The student's page measures the distance itself between checks. The teacher can move the center.
        return $center ? $response->setData($response->getData(true) + $center) : $response;
    }

    // ─────────────────────────────────────────
    // Student: Get Active Presence Monitoring Session
    // ─────────────────────────────────────────
    public function getActivePresenceSession(Request $request)
    {
        $noStore = ['Cache-Control' => 'private, no-store, max-age=0'];
        $user = $request->user();
        if (!$user) {
            return response()->json(['has_active_session' => false], 401, $noStore);
        }

        $minDate = now('Asia/Manila')->subDay()->toDateString();
        $now = now();
        $candidates = Attendance::with('session.subject')
            ->where('user_id', $user->id)
            ->where('date', '>=', $minDate)
            ->whereNotNull('session_id')
            ->whereIn('status', ['Present', 'Late', 'Escaped'])
            ->where(function ($q) {
                $q->whereNull('excused')->orWhere('excused', false);
            })
            ->where(function ($q) {
                $q->whereNull('monitoring_status')->orWhere('monitoring_status', '!=', 'completed');
            })
            ->whereHas('session', function ($query) use ($now) {
                $query->where('active', true)
                    ->where('session_ends_at', '>=', $now);
            })
            ->latest('id')
            ->get();

        $attendance = $candidates->first(function (Attendance $row): bool {
            $isPeer = ($row->verification_channel ?? '') === 'peer_biometric'
                || ($row->method ?? '') === 'peer_biometric';
            return $isPeer || !$row->isPresenceMonitoringExempt();
        });

        if (!$attendance || !$attendance->session) {
            return response()->json(['has_active_session' => false], 200, $noStore);
        }

        $session = $attendance->session;
        $graceMinutes = $session->getGracePeriodMinutes();
        $isPeerBiometric = ($attendance->verification_channel ?? '') === 'peer_biometric'
            || ($attendance->method ?? '') === 'peer_biometric';

        $gpsVerificationEnabled = app(\App\Services\FeatureFlagService::class)->enabled('feature.gps_verification');
        $effectiveRadius = $gpsVerificationEnabled ? $session->getAllowedRadius() : 0;

        if ($effectiveRadius <= 0) {
            if (!$isPeerBiometric
                && in_array($attendance->status, ['Present', 'Late'], true)
                && !(bool) $attendance->excused
                && $attendance->monitoring_status !== 'completed'
                && $attendance->monitoring_status !== 'disabled') {
                DB::transaction(function () use ($attendance, $now): void {
                    $locked = Attendance::whereKey($attendance->id)->lockForUpdate()->first();
                    if ($locked
                        && in_array($locked->status, ['Present', 'Late'], true)
                        && !(bool) $locked->excused
                        && $locked->monitoring_status !== 'completed') {
                        $locked->update([
                            'monitoring_status' => 'disabled',
                            'last_latitude' => null,
                            'last_longitude' => null,
                            'last_accuracy' => null,
                            'last_distance_meters' => null,
                            'outside_since' => null,
                            'consecutive_outside_count' => 0,
                        ]);
                    }
                }, 3);
                $attendance->refresh();
            }

            return response()->json([
                'has_active_session' => true,
                'session_id' => $session->id,
                'subject_code' => $session->subject_code,
                'subject_name' => $session->subject->name ?? $session->subject_code,
                'status' => $attendance->status,
                'monitoring_status' => $isPeerBiometric
                    ? 'peer_verified'
                    : ($attendance->status === 'Escaped'
                        ? 'escaped'
                        : ($attendance->monitoring_status === 'completed' ? 'completed' : 'disabled')),
                'radius' => 0,
                'grace_period_minutes' => 0,
                'session_ends_at' => $session->session_ends_at->timestamp,
                'last_distance' => null,
                'outside_since' => null,
                'remaining_grace_seconds' => 0,
                'escaped_at' => $attendance->escaped_at ? $attendance->escaped_at->format('h:i A') : null,
            ], 200, $noStore);
        }

        if (!$isPeerBiometric
            && in_array($attendance->status, ['Present', 'Late'], true)
            && !(bool) $attendance->excused
            && $attendance->monitoring_status !== 'completed') {
            $transitionedToEscaped = false;

            $updatedAttendance = DB::transaction(function () use ($attendance, $session, $now, $graceMinutes, &$transitionedToEscaped): ?Attendance {
                $locked = Attendance::whereKey($attendance->id)->lockForUpdate()->first();
                if (!$locked
                    || (int) $locked->session_id !== (int) $session->id
                    || $locked->monitoring_status === 'completed'
                    || $locked->isPresenceMonitoringExempt()
                    || !in_array($locked->status, ['Present', 'Late'], true)
                    || (bool) $locked->excused) {
                    return $locked;
                }

                if ($locked->monitoring_status === 'disabled') {
                    $locked->update([
                        'monitoring_status' => 'active',
                        'last_location_check_at' => $now,
                        'last_latitude' => null,
                        'last_longitude' => null,
                        'last_accuracy' => null,
                        'last_distance_meters' => null,
                        'outside_since' => null,
                        'consecutive_outside_count' => 0,
                    ]);
                    return $locked;
                }

                if ($locked->hasExceededPresenceGrace($graceMinutes, $now)) {
                    $locked->update([
                        'status'                    => 'Escaped',
                        'escaped_at'                => $now,
                        'monitoring_status'         => 'escaped',
                        'consecutive_outside_count' => max(3, ($locked->consecutive_outside_count ?? 0) + 1),
                    ]);
                    $transitionedToEscaped = true;
                }

                return $locked;
            }, 3);

            if ($updatedAttendance) {
                $attendance = $updatedAttendance;
            }

            if ($transitionedToEscaped) {
                try {
                    broadcast(new TeacherAttendanceUpdated(
                        (int) ($session->subject?->instructor_id ?: $session->created_by),
                        $user->name,
                        $session->subject_code,
                        'Escaped',
                        'status_override',
                        (string) $user->id,
                        $attendance->id
                    ));
                } catch (\Throwable $e) {}
            }
        }

        $elapsedSeconds = $attendance->outside_since
            ? max(0, (int) Carbon::parse($attendance->outside_since)->diffInSeconds($now, false))
            : 0;
        $remainingSeconds = max(0, ($graceMinutes * 60) - $elapsedSeconds);

        return response()->json([
            'has_active_session'      => true,
            'session_id'              => $session->id,
            'subject_code'            => $session->subject_code,
            'subject_name'            => $session->subject->name ?? $session->subject_code,
            'status'                  => $attendance->status,
            'monitoring_status'       => $isPeerBiometric ? 'peer_verified' : ($attendance->monitoring_status ?? 'active'),
            'radius'                  => $effectiveRadius,
            'grace_period_minutes'    => $graceMinutes,
            'session_ends_at'         => $session->session_ends_at->timestamp,
            'classroom_lat'           => $session->classroom_lat !== null ? (float) $session->classroom_lat : null,
            'classroom_lng'           => $session->classroom_lng !== null ? (float) $session->classroom_lng : null,
            'last_distance'           => $attendance->last_distance_meters !== null ? round((float) $attendance->last_distance_meters) : null,
            'outside_since'           => $attendance->outside_since ? $attendance->outside_since->toIso8601String() : null,
            'remaining_grace_seconds' => $remainingSeconds,
            'escaped_at'              => $attendance->escaped_at ? $attendance->escaped_at->format('h:i A') : null,
        ], 200, $noStore);
    }

    // ─────────────────────────────────────────
    // STUDENT: Scan QR → clock in
    // ─────────────────────────────────────────
    public function scan(Request $request, string $token)
    {
        // For now, skip signature validation to ensure QR codes work reliably
        // Signed QR validation is performed on the server; existing device and
        // location checks still run before attendance can be recorded.
        
        if (!Auth::check()) {
            // Redirect the student to the normal login page, preserving the QR token
            return redirect()->route('login', ['qr_token' => $token]);
        }

        $user = Auth::user();
        $faceChallenge = app(FaceAttendanceChallenge::class);
        $admittedId = $faceChallenge->admittedSession($request, $token);
        
        $signedQr = str_starts_with($token, 'aqr.')
            ? app(AttendanceQrTokenService::class)->inspect($token, $admittedId > 0) : null;
        if ($signedQr && $signedQr['status'] !== 'valid') {
            return view('qr.result', [
                'status' => $signedQr['status'] === 'closed' ? 'closed' : 'expired',
                'message' => $signedQr['status'] === 'closed'
                    ? 'The attendance session has ended.'
                    : 'This QR code is expired or no longer active. Please scan the current QR.',
            ]);
        }

        $cachedTokenMeta = !$signedQr ? Cache::get("session_prev_token_{$token}") : null;
        $cachedPrevSessionId = is_array($cachedTokenMeta) ? ($cachedTokenMeta['session_id'] ?? null) : $cachedTokenMeta;
        $session = $signedQr
            ? $signedQr['token']->session
            : AttendanceSession::where('token', $token)->orWhere('previous_token', $token)->first();
        $session ??= !$signedQr && $admittedId ? AttendanceSession::find($admittedId) : null;
        $session ??= !$signedQr && $cachedPrevSessionId ? AttendanceSession::find($cachedPrevSessionId) : null;

        if (!$session) {
            return view('qr.result', ['status' => 'expired', 'message' => 'This QR code is no longer active. Please scan the latest QR from your teacher.']);
        }

        if (!$signedQr && $session->qrTokens()->exists()) {
            return view('qr.result', ['status' => 'expired', 'message' => 'This QR was replaced. Please scan the current QR.']);
        }
        $cachedRotatedAt = (is_array($cachedTokenMeta) && (int) ($cachedTokenMeta['session_id'] ?? 0) === (int) $session->id && isset($cachedTokenMeta['rotated_at']) && is_numeric($cachedTokenMeta['rotated_at']))
            ? (int) $cachedTokenMeta['rotated_at']
            : null;
        $tokenValidation = $signedQr || $admittedId === (int) $session->id
            ? ['valid' => true] : $session->validateCodeOrToken($token, null, self::QR_TTL_SECONDS, self::NETWORK_GRACE_SECONDS, $cachedRotatedAt);
        if (!$tokenValidation['valid']) {
            return view('qr.result', ['status' => 'expired', 'message' => 'This QR code has expired (QR codes refresh every 15 seconds). Please scan the latest QR from your teacher.']);
        }

        // Only check if the entire session has expired (20 minutes), not individual token expiry
        if (!$session->active || now()->gt($session->session_ends_at)) {
            return view('qr.result', ['status' => 'closed', 'message' => 'The attendance window for this class has closed.']);
        }

        $subject   = $session->subject;
        if (!$subject) {
            return view('qr.result', ['status' => 'error', 'message' => 'Class not found.']);
        }
        $now       = now('Asia/Manila');
        $todayDate = $this->resolveSessionAttendanceDate($session, $now);

        $mismatchReason = $this->scheduleMismatchReason($subject, $user);
        if ($mismatchReason) {
            Log::warning('QR scan schedule mismatch', [
                'user_id' => $user->id,
                'user_year' => $user->year_level,
                'user_semester' => $user->semester,
                'user_course' => $user->course,
                'user_section' => $user->section,
                'subject_code' => $session->subject_code,
                'subject_year' => $subject->year_level,
                'subject_semester' => $subject->semester,
                'subject_course' => $subject->course,
                'subject_section' => $subject->section,
                'reason' => $mismatchReason,
            ]);

            return view('qr.result', [
                'status' => 'error',
                'message' => 'This class is not in your schedule. ' . $mismatchReason,
            ]);
        }

        if (!$subject->hasStudent($user)) {
            return view('qr.result', ['status' => 'error', 'message' => 'You are not enrolled in this class.']);
        }
        $period = app(AttendanceWindow::class)->forStudent($subject, $user, $now);
        if (!$period->isOpen()) {
            return view('qr.result', ['status' => 'closed', 'message' => $period->fullMessage()]);
        }

        $hasCustomPhoto = $this->faceAttendanceAvailable($user);
        $hasCredentials = $this->attendanceCredentials($user)->exists();

        if (!$hasCredentials && !$hasCustomPhoto) {
            return response()->view('qr.verify', [
                'status'          => 'setup',
                'message'         => 'Register a device sign-in method or ask your teacher to help record your attendance. Camera attendance requires school approval and an existing camera face profile.',
                'token'           => $token,
                'subject'         => $subject,
                'user'            => $user,
                'hasProfilePhoto' => false,
                'hasFaceMethod'   => false,
                'hasFingerprint'  => false,
                'defaultMethod'   => 'none',
                'classUrl'        => $user->can('viewAssistantQr', $session) ? route('student-assistant.sessions.show', $session) : null,
            ])->header('Cache-Control', 'private, no-store, max-age=0');
        }

        $existing = Attendance::where('user_id', $user->id)
            ->where('date', $todayDate)
            ->where(function ($q) use ($subject, $session) {
                $q->where('subject_id', $subject->id)
                    ->orWhere('subject_code', $session->subject_code);
            })
            ->first();

        if ($existing && ($existing->status !== 'Absent' || $existing->excused)) {
            $isCheckedIn = in_array($existing->status, ['Present', 'Late'], true);
            $finalizedLabel = $existing->excused ? 'Excused' : $existing->status;
            return response()->view('qr.result', [
                'status'     => $isCheckedIn ? 'already' : 'error',
                'message'    => $isCheckedIn
                    ? 'You have already clocked in for this class today.'
                    : "Your attendance for this class has already been finalized ({$finalizedLabel}). Please ask your teacher for help.",
                'subject'    => $subject->name . ' (' . $subject->code . ')',
                'instructor' => $subject->instructorUser()->value('name')
                    ?? (is_string($subject->getAttribute('instructor')) ? $subject->getAttribute('instructor') : null)
                    ?? 'Teacher',
                'section'    => $subject->section ?? $user->section ?? 'Regular',
                'time'       => $existing->time_in ? Carbon::parse($existing->time_in)->format('h:i A') : '',
                'date'       => Carbon::parse($existing->date)->format('F j, Y'),
                'status_val' => $existing->status
            ])->header('Cache-Control', 'private, no-store, max-age=0');
        }

        $gpsVerificationEnabled = app(\App\Services\FeatureFlagService::class)->enabled('feature.gps_verification');
        $coords = $gpsVerificationEnabled
            ? $this->resolveClassroomCoords($session)
            : ['schoolLat' => null, 'schoolLng' => null];
        $classroomLat = $coords['schoolLat'];
        $classroomLng = $coords['schoolLng'];
        $radiusMeters = $gpsVerificationEnabled ? (int) $session->getAllowedRadius() : 0;

        if (!$admittedId && ($hasCredentials || $this->faceAttendanceApproved($user))) {
            $faceChallenge->admitScan($request, $session, $token);
        }

        $strictFingerprint = $hasCredentials && $hasCustomPhoto && $faceChallenge->isStrictCheckIn($user, $session);

        return response()->view('qr.verify', [
            'status'          => 'ready',
            'message'         => 'Check your location and confirm it is you to finish checking in.',
            'classUrl'        => $user->can('viewAssistantQr', $session) ? route('student-assistant.sessions.show', $session) : null,
            'token'           => $token,
            'subject'         => $subject,
            'classroomLat'    => $classroomLat,
            'classroomLng'    => $classroomLng,
            'radiusMeters'    => $radiusMeters,
            'user'            => $user,
            'hasProfilePhoto' => $hasCustomPhoto,
            'hasFaceMethod'   => $hasCustomPhoto,
            'hasFingerprint'  => $hasCredentials,
            // The phone's own fingerprint check is quicker, so face is the second choice.
            // A strict check-in opens on face, because a finger may be a friend's on a lent phone.
            'defaultMethod'   => $hasCredentials && !$strictFingerprint ? 'fingerprint' : 'face',
            'fingerprintAppOnly' => $strictFingerprint,
            'fingerprintFaceReason' => $strictFingerprint
                ? app(\App\Services\FingerprintCheckIn::class)->faceReason($user, $session, $this->attendanceCredentials($user)->get()) : null,
            'canSetUpFace'    => !$hasCustomPhoto && $this->faceAttendanceCanBeSetUp(),
            'faceAdditionalFactor' => Setting::get('face_verification_additional_factor', 'none'),
        ])->header('Cache-Control', 'private, no-store');
    }
    public function verificationOptions(Request $request)
    {
        $request->validate([
            'token' => 'required|string|max:512',
            'biometric_method' => 'nullable|in:face,fingerprint',
        ]);
        $user = $request->user();
        $face = $request->input('biometric_method') === 'face';
        $faceChallenge = app(FaceAttendanceChallenge::class);
        $admittedId = $faceChallenge->admittedSession($request, $request->token);

        Log::debug('QR verificationOptions request', [
            'token_hash' => hash('sha256', $request->token),
            'user_id' => optional($request->user())->id,
        ]);

        $signedQr = str_starts_with($request->token, 'aqr.')
            ? app(AttendanceQrTokenService::class)->inspect($request->token, $admittedId > 0) : null;
        if ($signedQr && $signedQr['status'] !== 'valid') {
            return response()->json(['success' => false, 'code' => 'SCAN_EXPIRED', 'message' => 'This QR is expired or no longer active. Please scan the current QR.'], 422);
        }
        $cachedTokenMeta = !$signedQr ? Cache::get("session_prev_token_{$request->token}") : null;
        $cachedPrevSessionId = is_array($cachedTokenMeta) ? ($cachedTokenMeta['session_id'] ?? null) : $cachedTokenMeta;
        $session = $signedQr
            ? $signedQr['token']->session
            : AttendanceSession::where('token', $request->token)->orWhere('previous_token', $request->token)->first();
        $session ??= !$signedQr && $admittedId ? AttendanceSession::find($admittedId) : null;
        $session ??= !$signedQr && $cachedPrevSessionId ? AttendanceSession::find($cachedPrevSessionId) : null;

        if (!$session) {
            Log::error('QR verificationOptions - attendance session not found', [
                'token_hash' => hash('sha256', $request->token),
                'user_id' => optional($request->user())->id,
            ]);
            return response()->json(['success' => false, 'code' => 'SCAN_EXPIRED', 'message' => 'QR session not found. Please scan a fresh QR code.'], 422);
        }

        if (!$signedQr && $session->qrTokens()->exists()) {
            return response()->json(['success' => false, 'code' => 'SCAN_EXPIRED', 'message' => 'This QR was replaced. Please scan the current QR.'], 422);
        }
        $cachedRotatedAt = (is_array($cachedTokenMeta) && (int) ($cachedTokenMeta['session_id'] ?? 0) === (int) $session->id && isset($cachedTokenMeta['rotated_at']) && is_numeric($cachedTokenMeta['rotated_at']))
            ? (int) $cachedTokenMeta['rotated_at']
            : null;
        $tokenValidation = $signedQr || $admittedId === (int) $session->id
            ? ['valid' => true] : $session->validateCodeOrToken($request->token, null, self::QR_TTL_SECONDS, self::NETWORK_GRACE_SECONDS, $cachedRotatedAt);
        if (!$tokenValidation['valid']) {
            return response()->json(['success' => false, 'code' => 'SCAN_EXPIRED', 'message' => 'This QR code has expired (QR codes refresh every 15 seconds). Please scan the latest QR code displayed by your teacher.'], 422);
        }

        // Only check if the entire session has expired, not individual token expiry
        if (!$session->active || now()->gt($session->session_ends_at)) {
            Log::error('QR verificationOptions - session expired', [
                'session_active' => $session->active,
                'session_ends_at' => $session->session_ends_at,
                'now' => now(),
            ]);
            return response()->json(['success' => false, 'code' => 'CLASS_ENDED', 'message' => 'The attendance session has ended. Please get a new QR code.'], 422);
        }

        $user = $request->user();
        $subject = $session->subject;
        if (!$subject) {
            return response()->json(['success' => false, 'message' => 'Class not found.'], 404);
        }
        if ($this->scheduleMismatchReason($subject, $user) || !$subject->hasStudent($user)) {
            return response()->json(['success' => false, 'error_type' => 'not_enrolled', 'message' => 'You are not enrolled in this class.'], 422);
        }
        $period = app(AttendanceWindow::class)->forStudent($subject, $user);
        if (!$period->isOpen()) {
            return response()->json(['success' => false, 'error_type' => 'outside_schedule', 'code' => 'CLASS_ENDED', 'message' => $period->fullMessage()], 422);
        }

        // Don't clean up expired challenges here - that was causing the issue!
        // The challenge should persist until the user completes verification or it's very old
        // $session->cleanupExpiredChallenge();

        $hasCustomPhoto = $this->faceAttendanceAvailable($user);
        $validCredentials = $this->attendanceCredentials($user)->get();
        if ($face && (!$hasCustomPhoto || !$session->isSessionActive())) {
            return response()->json(['success' => false, 'code' => 'FACE_VERIFICATION_UNAVAILABLE',
                'message' => 'Camera attendance is unavailable. Use device verification or ask your teacher for help.'], 403);
        }
        if ($validCredentials->isEmpty() && !$hasCustomPhoto) {
            return response()->json([
                'success' => false,
                'message' => 'No attendance verification method is available. Register a device sign-in method or ask your teacher for help.'
            ], 422);
        }

        if (!$face && $hasCustomPhoto && $validCredentials->isNotEmpty() && $faceChallenge->isStrictCheckIn($user, $session)
            && ($reason = app(\App\Services\FingerprintCheckIn::class)->faceReason($user, $session, $validCredentials)) !== null) {
            return $this->fingerprintRefused('FACE_REQUIRED', $reason);
        }

        $availableMethods = [];
        if ($hasCustomPhoto) {
            $availableMethods[] = 'face';
        }
        if ($validCredentials->isNotEmpty()) {
            $availableMethods[] = 'fingerprint';
        }

        $makeOptions = function () use ($request, $user, $session, $availableMethods, $hasCustomPhoto, $face, $faceChallenge) {
            $webauthn = app(WebauthnService::class);
            $authOptions = $webauthn->authenticationOptions($user)['publicKey'];
            $challenge = $authOptions['challenge'];
            $allowIds = array_values(array_map(
                static fn (array $cred): string => (string) ($cred['id'] ?? ''),
                $authOptions['allowCredentials']
            ));

            // Everything this check needs has to last as long as its ticket.
            $window = $face ? $faceChallenge->attendanceSeconds($user, $session) + FaceAttendanceChallenge::SEND_SECONDS + 15 : self::QR_SCAN_BUFFER_SECONDS;
            $cacheKey = 'webauthn_qr_challenge:'.$session->id.':'.app(FaceAttendanceChallenge::class)->bindingForAttendance($request);
            Cache::put($cacheKey, [
                'challenge' => $challenge,
                'allow_credential_ids' => $allowIds,
                'issued_at' => now()->timestamp,
                'expires_at' => now()->timestamp + $window,
            ], $window);
            $scanKey = 'webauthn_qr_scan:'.app(FaceAttendanceChallenge::class)->bindingForAttendance($request);
            Cache::put($scanKey, $session->id, $window);
            // Extend an existing scan admission (strictly bounded by ADMIT_MAX_WINDOW_SECONDS)
            // so retries issued late in the window do not fail mid-verification.
            $faceChallenge->extendAdmittedScan($request, $session, $request->token);

            $liveGpsEnabled = app(\App\Services\FeatureFlagService::class)->enabled('feature.gps_verification');
            $liveCoords = $liveGpsEnabled ? $this->resolveClassroomCoords($session) : ['schoolLat' => null, 'schoolLng' => null];
            $liveRadius = $liveGpsEnabled ? (int) $session->getAllowedRadius() : 0;

            return response()->json([
                'success' => true,
                'challenge' => $challenge,
                'rpId' => $authOptions['rpId'],
                'hints' => $authOptions['hints'],
                'available_methods' => $availableMethods,
                'has_profile_photo' => $hasCustomPhoto,
                'student_name' => $user->name,
                'student_number' => $user->student_number,
                'allowCredentials' => $authOptions['allowCredentials'],
                'userVerification' => 'required',
                'timeout' => 60000,
                'face_challenge' => $face ? $faceChallenge->issue($request, $session) : null,
                'gps_config' => [
                    'gps_verification_enabled' => $liveGpsEnabled,
                    'classroom_lat' => $liveCoords['schoolLat'],
                    'classroom_lng' => $liveCoords['schoolLng'],
                    'radius_meters' => $liveRadius,
                ],
            ])->header('Cache-Control', 'private, no-store');
        };

        return Cache::lock($faceChallenge->lockKey($user, $session), 30)->get(function () use ($user, $session, $face, $makeOptions) {
            $limiter = app(FaceVerificationAttemptLimiter::class);
            if ($face && $limiter->isLocked($user, (int) $session->id)) {
                return $this->faceCooldown($limiter, $user, $session);
            }

            return $makeOptions();
        }) ?: $this->faceVerificationBusy();
    }

    public function confirm(Request $request, WebauthnService $webauthn)
    {
        return $this->completeVerification($request, $webauthn);
    }

    public function completeVerification(Request $request, WebauthnService $webauthn)
    {
        $gpsVerificationEnabled = app(\App\Services\FeatureFlagService::class)->enabled('feature.gps_verification');
        $request->validate([
            'token'            => 'required|string|max:512',
            'latitude'         => ['nullable', ValidCoordinate::latitude()],
            'longitude'        => ['nullable', ValidCoordinate::longitude()],
            'accuracy'         => 'nullable|numeric|max:1000000',
            'location_timestamp_ms' => 'nullable|numeric',
            'location_is_mock' => 'nullable|boolean',
            'credential'       => 'nullable',
            'face_descriptor'  => 'nullable|string|max:4096',
            'live_frame'       => 'prohibited',
            'live_frames'      => 'nullable|list|max:'.FaceAttendanceChallenge::FRAME_COUNT,
            'live_frames.*'    => 'required|string|max:'.FaceAttendanceChallenge::MAX_FRAME_LENGTH,
            'frames_by_index'  => 'nullable|array|max:'.FaceAttendanceChallenge::FRAME_COUNT,
            'frames_by_index.*' => 'required|string|max:'.FaceAttendanceChallenge::MAX_FRAME_LENGTH,
            'face_challenge'   => 'nullable|string|size:64',
            ...FaceAttendanceChallenge::turnFrameRules(),
            'biometric_method' => 'nullable|string',
        ]);

        $rawCredential = $request->input('credential');
        $credential = $rawCredential;
        if (is_string($credential) && (str_starts_with($credential, '{') || str_starts_with($credential, '['))) {
            $credential = json_decode($credential, true);
        }

        $user    = $request->user();
        $isFaceMethod = $request->input('biometric_method') === 'face' || $request->filled('face_descriptor')
            || $request->filled('face_challenge') || $request->filled('live_frames') || $request->filled('frames_by_index')
            || (is_array($credential) && (($credential['type'] ?? '') === 'face' || isset($credential['face_descriptor'])))
            || (is_string($rawCredential) && str_starts_with($rawCredential, 'face_desc_'));
        $scanKey = 'webauthn_qr_scan:'.app(FaceAttendanceChallenge::class)->bindingForAttendance($request);
        $startedSessionId = Cache::get($scanKey);
        $admittedId = app(FaceAttendanceChallenge::class)->admittedSession($request, $request->token);
        $signedQr = str_starts_with($request->token, 'aqr.')
            // Belongs to this student, browser and code, and is only written when a check was allowed to start.
            ? app(AttendanceQrTokenService::class)->inspect($request->token, (int) $startedSessionId > 0) : null;
        if ($signedQr && $signedQr['status'] !== 'valid') {
            return response()->json(['success' => false, 'code' => 'SCAN_EXPIRED', 'message' => 'This QR is expired or no longer active. Please scan the current QR.'], 422);
        }
        $cachedTokenMeta = !$signedQr ? Cache::get("session_prev_token_{$request->token}") : null;
        $cachedPrevSessionId = is_array($cachedTokenMeta) ? ($cachedTokenMeta['session_id'] ?? null) : $cachedTokenMeta;
        $session = $signedQr
            ? $signedQr['token']->session
            : AttendanceSession::where('token', $request->token)->orWhere('previous_token', $request->token)->first();

        if (!$session && $startedSessionId) {
            $session = AttendanceSession::find($startedSessionId);
        }
        if (!$session && !$signedQr && $cachedPrevSessionId) {
            $session = AttendanceSession::find($cachedPrevSessionId);
        }

        if (!$session) {
            return response()->json(['success' => false, 'code' => 'SCAN_EXPIRED', 'message' => 'This QR code is no longer active.'], 422);
        }

        if (!$signedQr && $session->qrTokens()->exists()) {
            return response()->json([
                'success' => false,
                'code' => 'SCAN_EXPIRED',
                'message' => 'This QR was replaced. Please scan the current QR.',
            ], 422);
        }

        $cachedRotatedAt = (is_array($cachedTokenMeta) && (int) ($cachedTokenMeta['session_id'] ?? 0) === (int) $session->id && isset($cachedTokenMeta['rotated_at']) && is_numeric($cachedTokenMeta['rotated_at']))
            ? (int) $cachedTokenMeta['rotated_at']
            : null;
        $tokenValidation = $signedQr ? ['valid' => true] : $session->validateCodeOrToken($request->token, null, self::QR_TTL_SECONDS, self::NETWORK_GRACE_SECONDS, $cachedRotatedAt);
        $cacheKey = 'webauthn_qr_challenge:'.$session->id.':'.app(FaceAttendanceChallenge::class)->bindingForAttendance($request);
        $startedScanValid = $startedSessionId && (int) $startedSessionId === (int) $session->id && Cache::has($cacheKey);
        if (!$tokenValidation['valid'] && !$startedScanValid) {
            return response()->json(['success' => false, 'code' => 'SCAN_EXPIRED', 'message' => 'This QR code has expired (QR codes refresh every 15 seconds). Please scan the latest QR code displayed by your teacher.'], 422);
        }

        // Only check if the entire session has expired, not individual token expiry
        if (!$session->active || now()->gt($session->session_ends_at)) {
            return response()->json(['success' => false, 'code' => 'CLASS_ENDED', 'message' => 'The attendance session has ended. Please get a new QR code.'], 422);
        }

        // The per-student cached challenge has a bounded lifetime. A session
        // column may contain an older student's challenge and must not extend it.
        $cachedChallenge = Cache::get($cacheKey);
        $challenge = is_array($cachedChallenge) ? ($cachedChallenge['challenge'] ?? null) : $cachedChallenge;
        $allowedCredentialIds = is_array($cachedChallenge) && is_array($cachedChallenge['allow_credential_ids'] ?? null)
            ? $cachedChallenge['allow_credential_ids']
            : [];
        $challengeExpired = is_array($cachedChallenge) && (($cachedChallenge['expires_at'] ?? 0) <= now()->timestamp);
        if (!is_string($challenge) || $challenge === '' || $challengeExpired) {
            Cache::forget($cacheKey);
            return response()->json([
                'success' => false,
                'code' => 'CHALLENGE_EXPIRED',
                'message' => 'The verification challenge expired. Start another check or scan the current QR.',
            ], 422);
        }

        Log::debug('QR completeVerification request', [
            'token_hash' => hash('sha256', $request->token),
            'user_id' => optional($user)->id,
            'has_cached_challenge' => !empty($challenge),
        ]);

        $subject   = $session->subject;
        if (!$subject) {
            return response()->json(['success' => false, 'message' => 'Class not found.'], 404);
        }
        $now       = now('Asia/Manila');
        $todayDate = $this->resolveSessionAttendanceDate($session, $now);

        $mismatchReason = $this->scheduleMismatchReason($subject, $user);
        if ($mismatchReason) {
            Log::warning('QR verification schedule mismatch', [
                'user_id' => $user->id,
                'user_year' => $user->year_level,
                'user_semester' => $user->semester,
                'user_course' => $user->course,
                'user_section' => $user->section,
                'subject_code' => $session->subject_code,
                'subject_year' => $subject->year_level,
                'subject_semester' => $subject->semester,
                'subject_course' => $subject->course,
                'subject_section' => $subject->section,
                'reason' => $mismatchReason,
            ]);

            return response()->json([
                'success' => false,
                'message' => 'This class is not in your schedule. ' . $mismatchReason,
            ], 422);
        }

        if (!$subject->hasStudent($user)) {
            return response()->json(['success' => false, 'error_type' => 'not_enrolled', 'message' => 'You are not enrolled in this class.'], 422);
        }
        $period = app(AttendanceWindow::class)->forStudent($subject, $user);
        if (!$period->isOpen()) {
            return response()->json(['success' => false, 'error_type' => 'outside_schedule', 'code' => 'CLASS_ENDED', 'message' => $period->fullMessage()], 422);
        }

        $noStore = ['Cache-Control' => 'private, no-store, max-age=0'];

        // Check existing finalized / already-clocked-in attendance BEFORE GPS checks
        // (mirrors scan() and processScan() so duplicate submissions return already_clocked_in cleanly).
        $existing = Attendance::where('user_id', $user->id)
            ->where('date', $todayDate)
            ->where(function ($q) use ($session) {
                $q->where('subject_id', $session->subject->id)
                    ->orWhere('subject_code', $session->subject_code);
            })
            ->first();

        if ($existing && ($existing->status !== 'Absent' || $existing->excused)) {
            $isCheckedIn = in_array($existing->status, ['Present', 'Late'], true);
            $subj = $session->subject;
            $subjName = $subj->name;
            $subjId = (string) $subj->id;

            if (!$isCheckedIn) {
                $finalizedLabel = $existing->excused ? 'Excused' : $existing->status;
                return response()->json([
                    'success'            => false,
                    'already_clocked_in' => true,
                    'error_type'         => 'attendance_finalized',
                    'message'            => "Attendance has already been finalized ({$finalizedLabel}). Ask your teacher for help.",
                    'attendance_id'      => (string) $existing->id,
                    'student_id'         => (string) $user->id,
                    'session_id'         => (string) $session->id,
                    'status'             => $existing->status,
                ], 409, $noStore);
            }

            return response()->json([
                'success'            => true,
                'already_clocked_in' => true,
                'redirect'           => $this->afterCheckIn($user, $session),
                'message'            => 'Attendance already recorded for this session. You have already clocked in.',
                'attendance_id'      => (string) $existing->id,
                'attendanceId'       => (string) $existing->id,
                'student_id'         => (string) $user->id,
                'studentId'          => (string) $user->id,
                'subject'            => $subjName,
                'subject_id'         => $subjId,
                'subjectId'          => $subjId,
                'session_id'         => (string) $session->id,
                'sessionId'          => (string) $session->id,
                'status'             => $existing->status,
            ], 200, $noStore);
        }

        if ($proxyResponse = $this->checkAntiProxyDeviceUsage($request, $user, $session)) {
            return $proxyResponse;
        }

        $radiusMeters = $gpsVerificationEnabled ? (int) $session->getAllowedRadius() : 0;

        if ($radiusMeters > 0) {
            $coords = $this->resolveClassroomCoords($session);
            $liveGpsConfig = [
                'gps_verification_enabled' => $gpsVerificationEnabled,
                'classroom_lat' => $coords['schoolLat'],
                'classroom_lng' => $coords['schoolLng'],
                'radius_meters' => $radiusMeters,
            ];
            if (!$coords['disabled'] && ($coords['schoolLat'] === null || $coords['schoolLng'] === null)) {
                return response()->json([
                    'success'    => false,
                    'error_type' => 'teacher_location_unavailable',
                    'gps_config' => $liveGpsConfig,
                    'message'    => 'The location of this class is not set. Ask your teacher to set the room location.'
                ], 422, $noStore);
            }

            if (!$request->filled('latitude') || !$request->filled('longitude')) {
                return response()->json([
                    'success'    => false,
                    'error_type' => 'location_required',
                    'gps_config' => $liveGpsConfig,
                    'message'    => 'Your phone could not read your location. Turn on location and try again.',
                ], 422, $noStore);
            }

            if (app(LocationIntegrityService::class)->isStaleClientFix(LocationIntegrityService::parseClientTimestampMs($request->input('location_timestamp_ms')))) {
                return response()->json([
                    'success' => false,
                    'error_type' => 'stale_location',
                    'gps_config' => $liveGpsConfig,
                    'message' => 'Your location is too old. Try again. If this keeps happening, turn on automatic date and time in your phone settings.',
                ], 422, $noStore);
            }

            try {
                [$studentLat, $studentLng] = self::normalizeCoordinates((float) $request->latitude, (float) $request->longitude);
            } catch (\InvalidArgumentException) {
                return response()->json([
                    'success'    => false,
                    'error_type' => 'unreliable_gps',
                    'gps_config' => $liveGpsConfig,
                    'message'    => 'Your phone could not read your location. Turn on location and try again.',
                ], 422, $noStore);
            }
            if (LocationIntegrityService::isNullIsland($studentLat, $studentLng)) {
                return response()->json([
                    'success'    => false,
                    'error_type' => 'unreliable_gps',
                    'gps_config' => $liveGpsConfig,
                    'message'    => 'Your phone could not read your location. Turn on location and try again.',
                ], 422, $noStore);
            }

            $studentAccuracy = $request->filled('accuracy') ? (float) $request->accuracy : null;
            $maxAccuracy = LocationIntegrityService::maxAcceptableAccuracyForRadius($radiusMeters);

            if ($studentAccuracy === null || !is_finite($studentAccuracy) || $studentAccuracy <= 0) {
                return response()->json([
                    'success'    => false,
                    'error_type' => 'unreliable_gps',
                    'gps_config' => $liveGpsConfig,
                    'message'    => 'Your phone could not read your location. Use a phone with location turned on.'
                ], 422, $noStore);
            }

            if ($studentAccuracy > $maxAccuracy) {
                return response()->json([
                    'success'      => false,
                    'error_type'   => 'unreliable_gps',
                    'accuracy'     => round($studentAccuracy),
                    'max_accuracy' => round($maxAccuracy),
                    'radius'       => $radiusMeters,
                    'gps_config'   => $liveGpsConfig,
                    'message'      => $this->weakSignalMessage()
                ], 422, $noStore);
            }

            if (!$coords['disabled']) {
                $schoolLat = $coords['schoolLat'];
                $schoolLng = $coords['schoolLng'];

                $distance = $this->distance(
                    $studentLat,
                    $studentLng,
                    $schoolLat,
                    $schoolLng
                );

                if (config('app.debug')) {
                    Log::debug('QR geofence distance check', [
                        'attendance_session_id' => $session->id,
                        'teacher_latitude' => $schoolLat,
                        'teacher_longitude' => $schoolLng,
                        'student_latitude' => $studentLat,
                        'student_longitude' => $studentLng,
                        'student_accuracy_meters' => $studentAccuracy,
                        'raw_distance_meters' => $distance,
                        'final_distance_meters' => $distance,
                        'allowed_radius_meters' => $radiusMeters,
                    ]);
                }

                if (app(LocationIntegrityService::class)->isUncertainBoundary($distance, $radiusMeters, $studentAccuracy)) {
                    return response()->json([
                        'success' => false,
                        'error_type' => 'location_uncertain',
                        'distance' => round($distance),
                        'accuracy' => round($studentAccuracy),
                        'radius' => $radiusMeters,
                        'gps_config' => $liveGpsConfig,
                        'message' => $this->unclearPlaceMessage($distance, $radiusMeters),
                    ], 422, $noStore);
                }
                if ($distance > $radiusMeters) {
                    app(\App\Services\ClassLocationService::class)->noteRefusal($session, (int) $user->id, $studentLat, $studentLng, $distance);
                    Log::warning('QR distance validation failed: student outside classroom', [
                        'session_id'                    => $session->id,
                        'student_id'                    => $user->id,
                        'distance_meters'               => $distance,
                        'radius_limit'                  => $radiusMeters,
                    ]);

                    return response()->json([
                        'success'            => false,
                        'error_type'         => 'outside_classroom',
                        'distance'           => round($distance),
                        'effective_distance' => round($distance),
                        'accuracy'           => round($studentAccuracy),
                        'radius'             => $radiusMeters,
                        'gps_config'         => $liveGpsConfig,
                        'message'            => $this->outsideClassMessage($distance, $radiusMeters)
                    ], 422, $noStore);
                }
            }
        }

        if ($radiusMeters > 0) {
            $jump = app(LocationIntegrityService::class)->impossibleRecentJump(
                $user->id, $session->id, $studentLat, $studentLng, $studentAccuracy
            );
            if ($jump) {
                Log::warning('QR verification location jump needs review', [
                    'user_id' => $user->id,
                    'session_id' => $session->id,
                    'jump' => $jump,
                ]);
                return response()->json([
                    'success' => false,
                    'error_type' => 'location_jump_review',
                    'message' => 'Your location jumped too far, too fast. Wait a moment and try again, or ask your teacher for help.',
                ], 422, $noStore);
            }
        }

        $recordedMethod = 'qr';

        if ($isFaceMethod) {
            if (!$this->faceAttendanceAvailable($user)) {
                return response()->json(['success' => false, 'code' => 'FACE_VERIFICATION_UNAVAILABLE',
                    'message' => 'Camera attendance is unavailable. Use device verification or ask your teacher for help.'], 403, $noStore);
            }

            $faceResult = Cache::lock(app(FaceAttendanceChallenge::class)->lockKey($user, $session), 30)->get(
                fn () => $this->verifyAttendanceFace($request, $user, $session, $credential, $challenge, $webauthn, $allowedCredentialIds)
            );
            if ($faceResult === false) {
                return $this->faceVerificationBusy();
            }
            if ($faceResult instanceof \Illuminate\Http\JsonResponse) {
                return $faceResult;
            }
            $recordedMethod = $faceResult;
        } else {
            if (!is_array($credential)) {
                return response()->json(['success' => false, 'message' => 'Invalid biometric assertion data.'], 422);
            }
            if (app(FaceAttendanceChallenge::class)->isStrictCheckIn($user, $session) && $this->faceAttendanceAvailable($user)) {
                $fingerprint = app(\App\Services\FingerprintCheckIn::class);
                if (!$fingerprint->isFromApp($credential)) {
                    return $this->fingerprintRefused('FINGERPRINT_APP_ONLY', $fingerprint::APP_ONLY);
                }
                $usedId = $webauthn->normalizeCredentialId((string) ($credential['id'] ?? ''));
                $used = $this->attendanceCredentials($user)->get()
                    ->filter(fn ($key): bool => $webauthn->normalizeCredentialId($key->credential_id) === $usedId);
                if (($reason = $fingerprint->faceReason($user, $session, $used)) !== null) {
                    return $this->fingerprintRefused('FACE_REQUIRED', $reason);
                }
            }

            try {
                $this->verifyQrFingerprintAssertion($user, $credential, $challenge, $webauthn, $allowedCredentialIds);
                Log::debug('QR completeVerification - verification successful', [
                    'user_id' => $user->id,
                    'attendance_session_id' => $session->id,
                ]);

            } catch (RuntimeException $e) {
                // Consume the single-use challenge on invalid assertion to prevent brute-force/replay on the same challenge.
                Cache::forget($cacheKey);
                Log::warning('QR completeVerification failure', [
                    'failure_category' => 'fingerprint_assertion_failed',
                    'attendance_session_id' => $session->id,
                    'user_id' => $user->id,
                    'reason' => $e->getMessage(),
                ]);
                $isRevoked = str_contains(strtolower($e->getMessage()), 'revoked');
                return response()->json([
                    'success' => false,
                    'code' => $isRevoked ? 'CREDENTIAL_REVOKED' : 'VERIFICATION_FAILED',
                    'message' => $isRevoked
                        ? 'This device credential was revoked. Register your device again in Settings or use another verification method.'
                        : 'Device verification failed. Please retry or use another enabled verification method.',
                ], 422);
            }
        }
        // Determine status and persist atomically via shared QR attendance action
        $subject = $session->subject;
        $recordAction = app(RecordQrAttendanceAction::class);
        $status = $recordAction->resolveStatus($subject, $now, true, $session, $user);

        $beforeWrite = function () use ($request, $user, $session, $isFaceMethod): void {
            if ($this->checkAntiProxyDeviceUsage($request, $user, $session) !== null) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'proxy_device' => 'Proxy attendance detected. This device was already used by another student to clock in for this session. Each student must use their own personal device.',
                ]);
            }

            if ($isFaceMethod) {
                $lockedSession = AttendanceSession::whereKey($session->id)->lockForUpdate()->firstOrFail();
                $lockedStudent = User::whereKey($user->id)->lockForUpdate()->firstOrFail();
                if (!$lockedSession->isSessionActive() || !$lockedStudent->isActive() || !$this->faceAttendanceApproved($lockedStudent)
                    || !app(ProfileFacePhotoService::class)->hasCameraEnrollment($lockedStudent)
                    || !$lockedSession->subject?->hasStudent($lockedStudent)) {
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        'qr' => 'Camera attendance is no longer available for this session.',
                    ]);
                }
            }
        };
        $allowChallengeGrace = $isFaceMethod || ($admittedId > 0 && $admittedId === (int) $startedSessionId);

        $alreadyRecorded = false;
        $afterWrite = function () use ($request, $user, $session): void {
            $this->recordAntiProxyDeviceUsage($request, $user, $session);
        };
        try {
            $persisted = $recordAction->persistCheckIn(
                $user,
                $subject,
                $session,
                $now,
                $status,
                isset($studentLat) ? $studentLat : $request->latitude,
                isset($studentLng) ? $studentLng : $request->longitude,
                isset($studentAccuracy) ? $studentAccuracy : ($request->filled('accuracy') ? $request->accuracy : null),
                isset($distance) ? (float) $distance : null,
                $recordedMethod,
                $signedQr ? $request->token : null,
                false,
                $beforeWrite,
                $allowChallengeGrace,
                $afterWrite,
                $request->boolean('location_is_mock') ? LocationWarning::MOCK : null
            );
            $attendance = $persisted['attendance'];
            $alreadyRecorded = $persisted['already_recorded'];
        } catch (\Illuminate\Validation\ValidationException $e) {
            if (isset($e->errors()['proxy_device'][0])) {
                return response()->json([
                    'success'    => false,
                    'error_type' => 'proxy_device_detected',
                    'message'    => $e->errors()['proxy_device'][0],
                ], 422, $noStore);
            }
            $freshSession = AttendanceSession::find($session->id);
            $freshGpsEnabled = app(\App\Services\FeatureFlagService::class)->enabled('feature.gps_verification');
            $freshCoords = ($freshSession && $freshGpsEnabled)
                ? $this->resolveClassroomCoords($freshSession)
                : ['schoolLat' => null, 'schoolLng' => null];
            $freshRadius = ($freshSession && $freshGpsEnabled) ? (int) $freshSession->getAllowedRadius() : 0;
            return response()->json([
                'success' => false,
                'error_type' => 'geofence_or_session_changed',
                'message' => $e->errors()['qr'][0] ?? $e->getMessage(),
                'gps_config' => [
                    'gps_verification_enabled' => $freshGpsEnabled,
                    'classroom_lat' => $freshCoords['schoolLat'],
                    'classroom_lng' => $freshCoords['schoolLng'],
                    'radius_meters' => $freshRadius,
                ],
            ], 422, $noStore);
        } catch (\Illuminate\Database\QueryException $e) {
            // Check if it's a unique constraint violation (code 23000 or 23505)
            if ($e->getCode() == '23000' || $e->getCode() == '23505') {
                Log::warning('QR race condition prevented duplicate attendance', [
                    'student_id'   => $user->id,
                    'subject_code' => $session->subject_code,
                    'date'         => $todayDate,
                ]);
                return response()->json([
                    'success' => false,
                    'message' => 'Attendance changed during verification. Please refresh and try again.',
                ], 409, $noStore);
            } else {
                throw $e;
            }
        }

        if ($alreadyRecorded) {
            $checkedIn = in_array($attendance->status, ['Present', 'Late'], true);
            return response()->json([
                'success' => $checkedIn,
                'already_clocked_in' => true,
                'message' => $checkedIn
                    ? 'Attendance already recorded for this session. You have already clocked in.'
                    : 'Attendance has already been finalized. Ask your teacher for help.',
                'attendance_id' => (string) $attendance->id,
                'student_id' => (string) $user->id,
                'session_id' => (string) $session->id,
                'status' => $attendance->status,
            ], $checkedIn ? 200 : 409, $noStore);
        }

        // Keep the scan usable through validation and persistence failures, then
        // consume its challenge only after attendance has been saved.
        Cache::forget($cacheKey);
        Cache::forget($scanKey);
        if ($isFaceMethod) {
            $liveFrames = $request->input('live_frames', []);
            $selfieFrame = (is_array($liveFrames) && isset($liveFrames[0]) && is_string($liveFrames[0]))
                ? $liveFrames[0]
                : $request->attributes->get('_face_selfie_frame0');
            if (is_string($selfieFrame) && $selfieFrame !== '') {
                app(\App\Services\AttendanceSelfieService::class)->storeFromDataUri($attendance, $selfieFrame);
            }
            app(FaceVerificationAttemptLimiter::class)->clear($user, (int) $session->id);
            app(BiometricVerificationAuditService::class)->record($user, $request, (int) $session->id, true, '');
        }

        event(new \App\Events\AttendanceMarked($attendance, notifyParentOnPresent: true));
        \App\View\Composers\SidebarComposer::forgetStudentCache((int) $user->id);

        // Broadcast a real-time update to the teacher dashboard / live attendance monitor & assistant session.
        $recordAction->broadcastTeacherUpdate($session, $subject, $user, $status, $todayDate, (int) $attendance->id);

        return response()->json([
            'success'              => true,
            'redirect'             => $this->afterCheckIn($user, $session),
            'message'              => 'Attendance recorded successfully.',
            'face_verified'        => $isFaceMethod,
            'attendance_id'        => (string) $attendance->id,
            'attendanceId'         => (string) $attendance->id,
            'student_id'           => (string) $user->id,
            'studentId'            => (string) $user->id,
            'subject'              => $subject->name,
            'subject_id'           => (string) $subject->id,
            'subjectId'            => (string) $subject->id,
            'subject_code'         => $subject->code,
            'session_id'           => (string) $session->id,
            'sessionId'            => (string) $session->id,
            'status'               => $status,
            'time'                 => $now->format('h:i A'),
            'date'                 => $now->format('F j, Y'),
            'radius'               => $radiusMeters,
            'grace_period_minutes' => $session->getGracePeriodMinutes(),
            'monitoring_active'    => $radiusMeters > 0,
            'session_ends_at'      => $session->session_ends_at->timestamp,
        ])->header('Cache-Control', 'private, no-store, max-age=0');
    }

    // ─────────────────────────────────────────
    // STUDENT: Direct In-App QR Scanner Process
    // ─────────────────────────────────────────
    private function faceAttendanceAvailable(User $student): bool
    {
        return $this->faceAttendanceApproved($student)
            && app(LiveProfileFaceMatcher::class)->attendanceReady()
            && app(ProfileFacePhotoService::class)->hasCameraEnrollment($student);
    }

    /** The school offers face check-in, so a student without it only has to save their face. */
    private function faceAttendanceCanBeSetUp(): bool
    {
        return config('face_match.attendance_enabled')
            && app(\App\Services\FeatureFlagService::class)->enabled('feature.face_verification')
            && app(LiveProfileFaceMatcher::class)->attendanceReady();
    }

    private function faceAttendanceApproved(User $student): bool
    {
        return app(FaceAttendanceConsent::class)->requiredForSelfCheckIn($student);
    }

    private function attendanceCredentials(User $student)
    {
        return $student->webauthnCredentials()->active();
    }

    private function fingerprintRefused(string $code, string $message): \Illuminate\Http\JsonResponse
    {
        return response()->json(['success' => false, 'code' => $code, 'message' => $message], 422)
            ->header('Cache-Control', 'private, no-store');
    }

    private function faceVerificationBusy(): \Illuminate\Http\JsonResponse
    {
        return response()->json(['success' => false, 'code' => 'FACE_VERIFICATION_BUSY',
            'message' => 'A camera check is already in progress. Wait a moment and try again.'], 409);
    }

    private function faceCooldown(FaceVerificationAttemptLimiter $limiter, User $user, AttendanceSession $session): \Illuminate\Http\JsonResponse
    {
        $seconds = $limiter->secondsUntilRetry($user, (int) $session->id);
        $minutes = max(1, (int) ceil($seconds / 60));

        return response()->json(['success' => false, 'code' => 'FACE_ATTEMPTS_EXHAUSTED',
            'message' => 'Too many face checks did not work. Try again in '.$minutes.' '.($minutes === 1 ? 'minute' : 'minutes').', or ask your teacher for help.'], 429)
            ->header('Retry-After', (string) $seconds);
    }

    public function uploadFaceChunk(Request $request): \Illuminate\Http\JsonResponse
    {
        $request->validate([
            'token' => 'required|string|max:512',
            'face_challenge' => 'required|string|size:64',
            'frames_by_index' => 'required|array|min:1|max:3',
            'frames_by_index.*' => 'required|string|max:'.FaceAttendanceChallenge::MAX_FRAME_LENGTH,
        ]);

        $user = $request->user();
        if (!$user || !$this->faceAttendanceAvailable($user)) {
            return response()->json(['ok' => false, 'code' => 'FACE_VERIFICATION_UNAVAILABLE'], 403);
        }

        $token = (string) $request->input('token');
        $challengeService = app(FaceAttendanceChallenge::class);
        $sessionId = $challengeService->admittedSession($request, $token);
        if ($sessionId <= 0) {
            $sessionId = (int) Cache::get('webauthn_qr_scan:'.$challengeService->bindingForAttendance($request), 0);
        }
        $session = $sessionId > 0 ? AttendanceSession::find($sessionId) : null;
        if (!$session || !$session->active || now()->gt($session->session_ends_at)) {
            return response()->json(['ok' => false, 'code' => 'FACE_CHALLENGE_INVALID'], 422);
        }
        if (app(FaceVerificationAttemptLimiter::class)->isLocked($user, (int) $session->id)) {
            return response()->json(['ok' => false, 'code' => 'FACE_ATTEMPTS_EXHAUSTED'], 429);
        }

        $info = $challengeService->inspect($request, $session);
        if ($info === null) {
            return response()->json(['ok' => false, 'code' => 'FACE_CHALLENGE_INVALID'], 422);
        }

        $rawMap = [];
        foreach ((array) $request->input('frames_by_index', []) as $k => $v) {
            if (!is_int($k) || !is_string($v)) {
                return response()->json(['ok' => false, 'code' => 'INVALID_LIVE_FRAME'], 422);
            }
            $idx = (int) $k;
            if ($idx < 0 || $idx >= FaceAttendanceChallenge::FRAME_COUNT) {
                return response()->json(['ok' => false, 'code' => 'INVALID_LIVE_FRAME'], 422);
            }
            $rawMap[$idx] = $v;
        }

        $challengeId = (string) $request->input('face_challenge');
        $store = app(\App\Services\FaceChallengeChunkStore::class);
        $extracted = app(LiveProfileFaceMatcher::class)->extractAttendanceChunk($user, $rawMap, $info['poses']);
        if (($extracted['ok'] ?? false) !== true) {
            return response()->json([
                'ok' => false,
                'code' => (string) ($extracted['code'] ?? 'MATCHER_UNAVAILABLE'),
                'message' => (string) ($extracted['message'] ?? ''),
            ])->header('Cache-Control', 'private, no-store');
        }

        $stored = [];
        foreach ($extracted['hashes'] as $idx => $sha256) {
            $sample = $extracted['samples'][(string) $idx] ?? null;
            if (is_array($sample)) {
                $frame0 = ((int) $idx === 0) ? ($rawMap[0] ?? null) : null;
                if ($store->put((int) $user->id, $info['binding'], $challengeId, (int) $idx, $sample, (string) $sha256, $info['remaining_seconds'], $frame0)) {
                    $stored[] = (int) $idx;
                }
            }
        }

        return response()->json(['ok' => true, 'stored' => $stored])->header('Cache-Control', 'private, no-store');
    }

    private function verifyAttendanceFace(Request $request, User $user, AttendanceSession $session, mixed $credential, string $challenge, WebauthnService $webauthn, array $allowedCredentialIds = []): string|\Illuminate\Http\JsonResponse
    {
        $limiter = app(FaceVerificationAttemptLimiter::class);
        $audit = app(BiometricVerificationAuditService::class);
        $sessionId = (int) $session->id;
        if ($limiter->isLocked($user, $sessionId)) {
            return $this->faceCooldown($limiter, $user, $session);
        }
        if (!app(\App\Services\FaceTwinService::class)->mayUseThisPhone($request, $user)) {
            $audit->record($user, $request, $sessionId, false, 'twin_phone_required');

            return response()->json(['success' => false, 'code' => 'TWIN_PHONE_REQUIRED',
                'message' => app(LiveProfileFaceMatcher::class)->message('TWIN_PHONE_REQUIRED')], 422);
        }

        $challengeService = app(FaceAttendanceChallenge::class);
        $challengeId = (string) $request->input('face_challenge', '');
        $binding = $challengeService->bindingForAttendance($request);
        $chunkStore = app(\App\Services\FaceChallengeChunkStore::class);
        $ticket = $challengeService->inspect($request, $session);
        $turns = $ticket['turns'] ?? [];
        $poses = $challengeService->consume($request, $session);
        $frames = $request->input('live_frames', []);
        $rawIndexed = $request->input('frames_by_index');
        $useChunked = is_array($rawIndexed) && $rawIndexed !== [] && (!is_array($frames) || count($frames) !== FaceAttendanceChallenge::FRAME_COUNT);
        if (!$poses || (!$useChunked && count($frames ?? []) !== FaceAttendanceChallenge::FRAME_COUNT)) {
            $chunkStore->forgetAll((int) $user->id, $binding, $challengeId);
            $audit->record($user, $request, $sessionId, false, 'invalid_challenge_or_capture');
            // Out of time is not a wrong face: nothing was compared, so it does not use up a try.
            if ($ticket !== null) {
                $limiter->recordFailure($user, $sessionId);
            }

            return response()->json(['success' => false, 'code' => 'FACE_CHALLENGE_INVALID',
                'message' => 'The face check ran out of time or was not complete. Start a new scan.'], 422);
        }

        try {
            $turnFailure = $turns === [] ? null : app(LiveProfileFaceMatcher::class)->rejectHeadTurns($user, $request->input('turn_frames'), $turns);
            if ($turnFailure !== null) {
                $result = $turnFailure;
            } elseif ($useChunked) {
                $rawMap = [];
                foreach ($rawIndexed as $k => $v) {
                    if (is_int($k) && is_string($v)) {
                        $rawMap[(int) $k] = $v;
                    }
                }
                $cached = $chunkStore->peekAll((int) $user->id, $binding, $challengeId);
                $frame0 = $rawMap[0] ?? ($cached[0]['frame0'] ?? null);
                if (is_string($frame0) && $frame0 !== '') {
                    $request->attributes->set('_face_selfie_frame0', $frame0);
                }
                $result = app(LiveProfileFaceMatcher::class)->verifyAttendanceChunked($user, $rawMap, $cached, $poses);
            } else {
                $result = app(LiveProfileFaceMatcher::class)->verifyAttendance($user, $frames, $poses);
            }
        } finally {
            $chunkStore->forgetAll((int) $user->id, $binding, $challengeId);
        }
        if (($result['liveness_passed'] ?? false) !== true || ($result['match'] ?? false) !== true) {
            $code = $result['code'] ?? 'MATCHER_UNAVAILABLE';
            $audit->record($user, $request, $sessionId, false, $code);
            if ($limiter::countsAsAttempt($code)) {
                $limiter->recordFailure($user, $sessionId);
            }

            return response()->json(['success' => false, 'code' => $code,
                'message' => $result['message']], $code === 'MATCHER_UNAVAILABLE' ? 503 : 422);
        }

        $factor = Setting::get('face_verification_additional_factor', 'none');
        if (!in_array($factor, ['none', 'fingerprint', 'device', 'fingerprint_and_device'], true)) {
            $factor = 'none';
        }

        try {
            if (in_array($factor, ['fingerprint', 'fingerprint_and_device'], true)) {
                if (!is_array($credential)) {
                    throw new RuntimeException('Device assertion is required.');
                }
                $this->verifyQrFingerprintAssertion($user, $credential, $challenge, $webauthn, $allowedCredentialIds);
            }
            if (in_array($factor, ['device', 'fingerprint_and_device'], true)
                && (!$user->deviceBinding()->exists() || !app(\App\Services\DeviceBindingService::class)->isCurrentDevice($user, $request))) {
                throw new RuntimeException('Device binding is required.');
            }
        } catch (RuntimeException) {
            $limiter->recordFailure($user, $sessionId);
            $audit->record($user, $request, $sessionId, false, 'additional_verification_failed');

            return response()->json(['success' => false, 'code' => 'ADDITIONAL_VERIFICATION_FAILED',
                'message' => 'The additional device check failed. Use your registered device or ask your teacher for help.'], 422);
        }

        return $factor === 'none' ? 'qr_face' : 'qr_face_'.$factor;
    }

    public function processScan(Request $request)
    {
        $gpsVerificationEnabled = app(FeatureFlagService::class)->enabled('feature.gps_verification');
        $request->validate([
            'token'     => 'required_without:code|nullable|string',
            'code'      => 'required_without:token|nullable|string',
            'latitude'  => ['nullable', ValidCoordinate::latitude()],
            'longitude' => ['nullable', ValidCoordinate::longitude()],
            'accuracy'  => 'nullable|numeric|max:1000000',
            'location_timestamp_ms' => 'nullable|numeric',
            'location_is_mock' => 'nullable|boolean',
        ]);

        if (!Auth::check()) {
            return response()->json([
                'success' => false,
                'require_login' => true,
                'message' => 'Please log in to record attendance.'
            ], 401);
        }

        $user = Auth::user();
        if ($user->role !== 'student') {
            return response()->json([
                'success' => false,
                'message' => 'Only enrolled students can record attendance.'
            ], 403);
        }

        // Enforce student device binding anti-proxy validation when enabled by policy/feature flag
        $deviceBindingEnabled = app(FeatureFlagService::class)->enabled('feature.device_binding')
            && filter_var(Setting::get('enforce_device_binding', '1'), FILTER_VALIDATE_BOOLEAN);
        if ($deviceBindingEnabled) {
            $deviceService = app(\App\Services\DeviceBindingService::class);
            if (!$deviceService->isCurrentDevice($user, $request)) {
                return response()->json([
                    'success' => false,
                    'error_type' => 'device_mismatch',
                    'message' => 'This device is not recognized as your registered device. Please log out and sign in from your bound device to record attendance.'
                ], 403)->header('Cache-Control', 'private, no-store, max-age=0');
            }
        }

        $rawTokenInput = trim((string) ($request->input('token') ?? ''));
        $rawCodeInput  = trim((string) ($request->input('code') ?? ''));

        if (empty($rawTokenInput) && empty($rawCodeInput)) {
            return response()->json([
                'success' => false,
                'error_type' => 'missing_input',
                'message' => 'Please scan the QR code or enter the check-in code.'
            ], 422);
        }

        // Dedicated extraction helpers for JSON payloads, full URLs, and raw codes/tokens
        $extractedToken = null;
        $extractedCode  = null;

        $checkJson = function ($str) use (&$extractedToken, &$extractedCode) {
            if (empty($str)) return false;
            $trimmed = trim((string) $str);
            if ((str_starts_with($trimmed, '{') && str_ends_with($trimmed, '}')) || (str_starts_with($trimmed, '[') && str_ends_with($trimmed, ']'))) {
                $decoded = json_decode($trimmed, true);
                if (is_array($decoded)) {
                    if (!empty($decoded['token'])) $extractedToken = trim((string) $decoded['token']);
                    if (!empty($decoded['session_token'])) $extractedToken = trim((string) $decoded['session_token']);
                    if (!empty($decoded['code'])) $extractedCode = trim((string) $decoded['code']);
                    if (!empty($decoded['session_code'])) $extractedCode = trim((string) $decoded['session_code']);
                    if (empty($extractedToken) && (!empty($decoded['scan_url']) || !empty($decoded['url']))) {
                        $url = trim((string) ($decoded['scan_url'] ?? $decoded['url']));
                        if (str_contains($url, '/qr/scan/')) {
                            $parts = explode('/qr/scan/', $url);
                            $t = explode('?', $parts[1] ?? '')[0];
                            $t = explode('#', $t)[0];
                            $extractedToken = trim(rtrim(urldecode($t), '/'));
                        }
                    }
                    return true;
                }
            }
            return false;
        };

        $checkJson($rawTokenInput);
        $checkJson($rawCodeInput);

        $parseUrl = function ($str) use (&$extractedToken, &$extractedCode) {
            if (empty($str)) return;
            $trimmed = trim((string) $str);
            // Support extracting URLs even if wrapped inside text or quotes
            if (preg_match('/https?:\/\/[^\s\'"<>]+/', $trimmed, $urlMatch)) {
                $trimmed = $urlMatch[0];
            }
            if (str_contains($trimmed, '/qr/scan/')) {
                $parts = explode('/qr/scan/', $trimmed);
                $t = explode('?', $parts[1] ?? '')[0];
                $t = explode('#', $t)[0];
                $t = trim(rtrim(urldecode($t), "/'\".,;:)]}"));
                if (!empty($t)) {
                    $extractedToken = $t;
                }
            } elseif (filter_var($trimmed, FILTER_VALIDATE_URL) || str_starts_with($trimmed, 'http://') || str_starts_with($trimmed, 'https://')) {
                $parsed = parse_url($trimmed);
                if (!empty($parsed['query'])) {
                    parse_str($parsed['query'], $query);
                    if (!empty($query['token'])) $extractedToken = trim(urldecode($query['token']));
                    if (!empty($query['code'])) $extractedCode = trim(urldecode($query['code']));
                    if (!empty($query['session_code'])) $extractedCode = trim(urldecode($query['session_code']));
                }
                if (empty($extractedToken) && !empty($parsed['path'])) {
                    $segments = explode('/', trim($parsed['path'], '/'));
                    $lastSegment = end($segments);
                    if (!empty($lastSegment) && strlen($lastSegment) >= 16) {
                        $extractedToken = trim(rtrim(urldecode($lastSegment), "/'\".,;:)]}"));
                    }
                }
            }
        };

        if (empty($extractedToken)) {
            $parseUrl($rawTokenInput);
            $parseUrl($rawCodeInput);
        }

        // Helper to extract 6-digit session PINs from copied text (e.g. "Code: 849 201", "849-201", "PIN: 849201", etc.)
        $extractSessionPin = function ($str) {
            if (empty($str)) return null;
            $s = trim((string) $str);
            // 1. Prefix pattern like "code: 849201", "PIN 849 201", "Attendance Code: 849-201"
            if (preg_match('/(?:code|pin|session|attendance)[:\s#\-_]*([0-9]{3})[\s\-_]*([0-9]{3})\b/i', $s, $m)) {
                return $m[1] . $m[2];
            }
            if (preg_match('/(?:code|pin|session|attendance)[:\s#\-_]*([0-9]{6})\b/i', $s, $m)) {
                return $m[1];
            }
            // 2. Exact 6 consecutive digits or 3+3 digits surrounded by word boundaries / whitespace
            if (preg_match('/(?<![0-9])([0-9]{3})[\s\-_]+([0-9]{3})(?![0-9])/', $s, $m)) {
                return $m[1] . $m[2];
            }
            if (preg_match('/(?<![0-9])([0-9]{6})(?![0-9])/', $s, $m)) {
                return $m[1];
            }
            // 3. Clean alphanumeric exactly 6 characters
            $clean = strtoupper(preg_replace('/[^0-9A-Za-z]/', '', $s));
            if (strlen($clean) === 6) {
                return $clean;
            }
            // 4. Ends with 6 digits (e.g. "CODE849201")
            if (preg_match('/([0-9]{6})$/', $clean, $m)) {
                return $m[1];
            }
            return null;
        };

        // Detect raw QR tokens (signed aqr.* or >=16-char token with strict token charset) from EITHER
        // token or code input BEFORE extracting 6-digit PINs — but never overwrite an already-parsed
        // JSON code payload (e.g. '{"code":"849201"}') or prefixed text PIN (e.g. 'AttendanceCode:849201').
        if (empty($extractedToken) && empty($extractedCode)) {
            foreach ([$rawTokenInput, $rawCodeInput] as $rawCandidate) {
                $cleanCandidate = trim((string) $rawCandidate);
                if ($cleanCandidate === '' || !preg_match('/^[A-Za-z0-9._-]+$/', $cleanCandidate)) {
                    continue;
                }
                if (str_starts_with($cleanCandidate, 'aqr.') || strlen($cleanCandidate) >= 16) {
                    $extractedToken = $cleanCandidate;
                    break;
                }
            }
        }

        // Only extract a 6-digit PIN when no QR token was parsed, OR when a distinct
        // non-URL 6-char code input was explicitly provided alongside a token.
        if (empty($extractedCode)) {
            if (empty($extractedToken)) {
                $extractedCode = $extractSessionPin($rawCodeInput) ?: $extractSessionPin($rawTokenInput);
            } elseif (!empty($rawCodeInput) && $rawCodeInput !== $rawTokenInput && !str_contains($rawCodeInput, '/')) {
                $cleanExplicitCode = strtoupper(preg_replace('/[^0-9A-Za-z]/', '', $rawCodeInput));
                if (strlen($cleanExplicitCode) === 6) {
                    $extractedCode = $cleanExplicitCode;
                }
            }
        }

        // Only fall back to normalizing raw input as a code when no QR token was identified
        if (empty($extractedCode) && empty($extractedToken)) {
            $codeCandidate = !empty($rawCodeInput) ? $rawCodeInput : $rawTokenInput;
            $cleanCandidate = strtoupper(preg_replace('/[^0-9A-Za-z]/', '', (string) $codeCandidate));
            if (!empty($cleanCandidate) && !str_contains((string) $codeCandidate, '/')) {
                $extractedCode = $cleanCandidate;
            }
        }

        $isCodeMethod = empty($extractedToken) && ($request->input('method') === 'code' || !empty($extractedCode));
        $queryByTokenOnly = !empty($extractedToken) && !$isCodeMethod;

        // Signed assistant/teacher QR values are verified independently of the
        // legacy 15-second token and code rotation.
        $signedQr = !empty($extractedToken) && str_starts_with($extractedToken, 'aqr.')
            ? app(AttendanceQrTokenService::class)->inspect($extractedToken) : null;
        if ($signedQr && $signedQr['status'] !== 'valid') {
            return response()->json([
                'success' => false,
                'error_type' => $signedQr['status'] === 'closed' ? 'session_closed' : 'invalid_or_expired',
                'error_detail' => 'qr_' . $signedQr['status'],
                'message' => $signedQr['status'] === 'closed'
                    ? 'The attendance session has ended.'
                    : 'This QR code is expired or no longer active. Please scan the current QR.',
            ], 422);
        }

        // Step 1: Look for an ACTIVE legacy session matching token or code.
        $session = $signedQr ? $signedQr['token']->session : null;
        if (!$session && (!empty($extractedToken) || !empty($extractedCode))) {
            $session = AttendanceSession::with(['subject.instructor'])
                ->where('active', true)
                ->where('session_ends_at', '>', now('Asia/Manila'))
                ->where(function ($query) use ($extractedToken, $extractedCode, $queryByTokenOnly) {
                    if ($queryByTokenOnly) {
                        $query->where('token', $extractedToken)
                              ->orWhere('previous_token', $extractedToken);
                    } elseif (!empty($extractedToken) && !empty($extractedCode)) {
                        $query->where('token', $extractedToken)
                              ->orWhere('previous_token', $extractedToken)
                              ->orWhere('session_code', $extractedCode)
                              ->orWhere('previous_session_code', $extractedCode);
                    } elseif (!empty($extractedToken)) {
                        $query->where('token', $extractedToken)
                              ->orWhere('previous_token', $extractedToken);
                    } else {
                        $query->where('session_code', $extractedCode)
                              ->orWhere('previous_session_code', $extractedCode);
                    }
                })
                ->latest('id')
                ->first();
        }

        // Step 2: Check cache for rotated token or code metadata (exact rotated_at grace timestamp)
        $cachedRotatedAt = null;
        if (!empty($extractedCode) && !$queryByTokenOnly) {
            $cachedCode = Cache::get("session_prev_code_{$extractedCode}");
            $prevSessionId = is_array($cachedCode) ? ($cachedCode['session_id'] ?? null) : $cachedCode;
            if (!$session && $prevSessionId) {
                $prevSession = AttendanceSession::with(['subject.instructor'])->find($prevSessionId);
                if ($prevSession && $prevSession->active && now('Asia/Manila')->lte($prevSession->session_ends_at)) {
                    $session = $prevSession;
                }
            }
            if ($session && is_array($cachedCode) && (int) ($cachedCode['session_id'] ?? 0) === (int) $session->id
                && isset($cachedCode['rotated_at']) && is_numeric($cachedCode['rotated_at'])) {
                $cachedRotatedAt = (int) $cachedCode['rotated_at'];
            }
        }
        if (!empty($extractedToken)) {
            $cachedToken = Cache::get("session_prev_token_{$extractedToken}");
            $prevSessionId = is_array($cachedToken) ? ($cachedToken['session_id'] ?? null) : $cachedToken;
            if (!$session && $prevSessionId) {
                $prevSession = AttendanceSession::with(['subject.instructor'])->find($prevSessionId);
                if ($prevSession && $prevSession->active && now('Asia/Manila')->lte($prevSession->session_ends_at)) {
                    $session = $prevSession;
                }
            }
            if ($session && is_array($cachedToken) && (int) ($cachedToken['session_id'] ?? 0) === (int) $session->id
                && isset($cachedToken['rotated_at']) && is_numeric($cachedToken['rotated_at'])) {
                $cachedRotatedAt = $cachedRotatedAt ?? (int) $cachedToken['rotated_at'];
            }
        }

        // Step 3: Validate server-side 15-second expiration and network grace tolerance
        if ($session && !$signedQr) {
            $codeValidation = $session->validateCodeOrToken(
                $extractedToken,
                $queryByTokenOnly ? null : $extractedCode,
                self::QR_TTL_SECONDS,
                self::NETWORK_GRACE_SECONDS,
                $cachedRotatedAt
            );
            if (!$codeValidation['valid']) {
                return response()->json([
                    'success'      => false,
                    'error_type'   => 'invalid_or_expired',
                    'error_detail' => $isCodeMethod ? 'code_expired' : 'token_expired',
                    'message'      => $isCodeMethod
                        ? 'This code is too old. A new one shows every 15 seconds. Enter the code now on the screen.'
                        : 'This QR code is too old. A new one shows every 15 seconds. Scan the one now on the screen.'
                ], 422);
            }
        }

        // Step 4: If no active session found, query for expired/inactive sessions to provide specific error message
        if (!$session) {
            $pastSession = null;
            if (!empty($extractedToken) || !empty($extractedCode)) {
                $pastSession = AttendanceSession::where(function ($query) use ($extractedToken, $extractedCode, $queryByTokenOnly) {
                    if ($queryByTokenOnly) {
                        $query->where('token', $extractedToken)
                              ->orWhere('previous_token', $extractedToken);
                    } elseif (!empty($extractedToken) && !empty($extractedCode)) {
                        $query->where('token', $extractedToken)
                              ->orWhere('previous_token', $extractedToken)
                              ->orWhere('session_code', $extractedCode)
                              ->orWhere('previous_session_code', $extractedCode);
                    } elseif (!empty($extractedToken)) {
                        $query->where('token', $extractedToken)
                              ->orWhere('previous_token', $extractedToken);
                    } else {
                        $query->where('session_code', $extractedCode)
                              ->orWhere('previous_session_code', $extractedCode);
                    }
                })->latest('id')->first();
            }

            if ($pastSession) {
                if (now('Asia/Manila')->gt($pastSession->session_ends_at)) {
                    return response()->json([
                        'success' => false,
                        'error_type' => 'session_closed',
                        'error_detail' => 'session_expired',
                        'message' => 'Attendance for this class has closed. Codes only work while attendance is open.'
                    ], 422);
                }
                if (!$pastSession->active) {
                    return response()->json([
                        'success' => false,
                        'error_type' => 'session_closed',
                        'error_detail' => 'session_inactive',
                        'message' => 'Your teacher has closed attendance for this class.'
                    ], 422);
                }

                return response()->json([
                    'success' => false,
                    'error_type' => 'invalid_or_expired',
                    'error_detail' => $isCodeMethod ? 'code_expired' : 'token_expired',
                    'message' => $isCodeMethod
                        ? 'This code is too old. A new one shows every 15 seconds. Enter the code now on the screen.'
                        : 'This QR code is too old. A new one shows every 15 seconds. Scan the one now on the screen.'
                ], 422);
            }

            return response()->json([
                'success' => false,
                'error_type' => 'invalid_or_expired',
                'error_detail' => $isCodeMethod ? 'invalid_code' : 'invalid_token',
                'message' => $isCodeMethod
                    ? "That code is not right. Check the 6 numbers on your teacher's screen."
                    : "This QR code does not work. Scan the one now on your teacher's screen."
            ], 422);
        }

        if (!$session->active || now('Asia/Manila')->gt($session->session_ends_at)) {
            return response()->json([
                'success' => false,
                'error_type' => 'session_closed',
                'message' => 'Attendance for this class has closed. Codes only work while attendance is open.'
            ], 422);
        }

        $subject = $session->subject;
        if (!$subject) {
            return response()->json([
                'success' => false,
                'message' => 'Class not found.'
            ], 404);
        }

        $now = now('Asia/Manila');
        $todayDate = $this->resolveSessionAttendanceDate($session, $now);

        // 1. Schedule & Class / Section Validation
        $mismatchReason = $this->scheduleMismatchReason($subject, $user);
        if ($mismatchReason) {
            return response()->json([
                'success' => false,
                'error_type' => 'schedule_mismatch',
                'message' => 'This QR code is not intended for your class: ' . $mismatchReason
            ], 422);
        }

        if (!$subject->hasStudent($user)) {
            return response()->json([
                'success' => false,
                'error_type' => 'not_enrolled',
                'message' => 'You are not enrolled in this class.',
            ], 422);
        }

        // The class must be running now on this student's own schedule.
        $period = app(AttendanceWindow::class)->forStudent($subject, $user, $now);
        if (!$period->isOpen()) {
            return response()->json([
                'success' => false,
                'error_type' => 'outside_schedule',
                'message' => $period->fullMessage(),
            ], 422, ['Cache-Control' => 'private, no-store, max-age=0']);
        }

        // 2. Prevent duplicate scan
        $existing = Attendance::where('user_id', $user->id)
            ->where('date', $todayDate)
            ->where(function ($q) use ($subject, $session) {
                $q->where('subject_id', $subject->id)
                    ->orWhere('subject_code', $session->subject_code);
            })
            ->first();

        if ($existing && ($existing->status !== 'Absent' || $existing->excused)) {
            $isCheckedIn = in_array($existing->status, ['Present', 'Late'], true);
            $existingTime = $existing->time_in ? Carbon::parse($existing->time_in)->format('h:i A') : 'Earlier';
            $legacyInstructor = $subject->getAttribute('instructor');
            $instructorName = $subject->instructorUser()->value('name')
                ?? (is_string($legacyInstructor) ? $legacyInstructor : null)
                ?? 'Teacher';

            if (!$isCheckedIn) {
                $finalizedLabel = $existing->excused ? 'Excused' : $existing->status;
                return response()->json([
                    'success'            => false,
                    'already_clocked_in' => true,
                    'error_type'         => 'attendance_finalized',
                    'status'             => $existing->status,
                    'time'               => $existingTime,
                    'subject'            => $subject->name,
                    'subject_code'       => $subject->code,
                    'instructor'         => $instructorName,
                    'message'            => "Your attendance for {$subject->name} has already been finalized ({$finalizedLabel}). Please ask your teacher for help.",
                ], 409);
            }

            return response()->json([
                'success'            => true,
                'already_clocked_in' => true,
                'status'             => $existing->status,
                'time'               => $existingTime,
                'date'               => Carbon::parse($existing->date)->format('F j, Y'),
                'student_name'       => $user->name,
                'student_id'         => (string) $user->id,
                'studentId'          => (string) $user->id,
                'subject'            => $subject->name,
                'subject_id'         => (string) $subject->id,
                'subjectId'          => (string) $subject->id,
                'subject_code'       => $subject->code,
                'attendance_id'      => (string) $existing->id,
                'attendanceId'       => (string) $existing->id,
                'section'            => $subject->section ?? $user->section ?? 'Regular',
                'instructor'         => $instructorName,
                'session_id'         => (string) $session->id,
                'sessionId'          => (string) $session->id,
                'message'            => 'Attendance already recorded for this session. You have already clocked in.'
            ]);
        }

        if ($proxyResponse = $this->checkAntiProxyDeviceUsage($request, $user, $session, true)) {
            return $proxyResponse;
        }

        // 3. Geofence Distance Check
        $radiusMeters = $gpsVerificationEnabled
            ? (int) $session->getAllowedRadius()
            : 0;
        $hasCoordinates = $request->filled('latitude') && $request->filled('longitude');
        $noStore = ['Cache-Control' => 'private, no-store, max-age=0'];

        if ($radiusMeters > 0) {
            $coords = $this->resolveClassroomCoords($session);
            if (!$coords['disabled'] && ($coords['schoolLat'] === null || $coords['schoolLng'] === null)) {
                return response()->json([
                    'success' => false,
                    'error_type' => 'teacher_location_unavailable',
                    'message' => 'The location of this class is not set. Ask your teacher to set the room location.'
                ], 422, $noStore);
            }

            if (!$hasCoordinates) {
                return response()->json([
                    'success' => false,
                    'error_type' => 'location_required',
                    'message' => 'Your phone could not read your location. Turn on location and try again.'
                ], 422, $noStore);
            }
            if (app(LocationIntegrityService::class)->isStaleClientFix(LocationIntegrityService::parseClientTimestampMs($request->input('location_timestamp_ms')))) {
                return response()->json([
                    'success' => false,
                    'error_type' => 'stale_location',
                    'message' => 'Your location is too old. Try again. If this keeps happening, turn on automatic date and time in your phone settings.',
                ], 422, $noStore);
            }
            try {
                [$studentLat, $studentLng] = self::normalizeCoordinates((float) $request->latitude, (float) $request->longitude);
            } catch (\InvalidArgumentException) {
                return response()->json([
                    'success'    => false,
                    'error_type' => 'unreliable_gps',
                    'message'    => 'Your phone could not read your location. Turn on location and try again.',
                ], 422, $noStore);
            }
            if (LocationIntegrityService::isNullIsland($studentLat, $studentLng)) {
                return response()->json([
                    'success'    => false,
                    'error_type' => 'unreliable_gps',
                    'message'    => 'Your phone could not read your location. Turn on location and try again.',
                ], 422, $noStore);
            }
            $accuracy = $request->filled('accuracy') ? (float) $request->accuracy : null;
            $maxAccuracy = LocationIntegrityService::maxAcceptableAccuracyForRadius($radiusMeters);

            if ($accuracy === null || !is_finite($accuracy) || $accuracy <= 0) {
                return response()->json([
                    'success'    => false,
                    'error_type' => 'unreliable_gps',
                    'message'    => 'Your phone could not read your location. Use a phone with location turned on.'
                ], 422, $noStore);
            }

            if ($accuracy > $maxAccuracy) {
                return response()->json([
                    'success'      => false,
                    'error_type'   => 'unreliable_gps',
                    'accuracy'     => round($accuracy),
                    'max_accuracy' => round($maxAccuracy),
                    'radius'       => $radiusMeters,
                    'message'      => $this->weakSignalMessage(),
                ], 422, $noStore);
            }

            if (!$coords['disabled']) {
                $schoolLat = $coords['schoolLat'];
                $schoolLng = $coords['schoolLng'];

                $distance = $this->distance($studentLat, $studentLng, $schoolLat, $schoolLng);

                if (config('app.debug')) {
                    Log::debug('QR scan geofence distance check', [
                        'attendance_session_id' => $session->id,
                        'teacher_latitude' => $schoolLat,
                        'teacher_longitude' => $schoolLng,
                        'student_latitude' => $studentLat,
                        'student_longitude' => $studentLng,
                        'student_accuracy_meters' => $accuracy,
                        'raw_distance_meters' => $distance,
                        'final_distance_meters' => $distance,
                        'allowed_radius_meters' => $radiusMeters,
                    ]);
                }
                if (app(LocationIntegrityService::class)->isUncertainBoundary($distance, $radiusMeters, $accuracy)) {
                    return response()->json([
                        'success' => false,
                        'error_type' => 'location_uncertain',
                        'distance' => round($distance),
                        'accuracy' => round($accuracy),
                        'radius' => $radiusMeters,
                        'message' => $this->unclearPlaceMessage($distance, $radiusMeters),
                    ], 422, $noStore);
                }
                if ($distance > $radiusMeters) {
                    app(\App\Services\ClassLocationService::class)->noteRefusal($session, (int) $user->id, $studentLat, $studentLng, $distance);
                    return response()->json([
                        'success'            => false,
                        'error_type'         => 'outside_classroom',
                        'distance'           => round($distance),
                        'effective_distance' => round($distance),
                        'accuracy'           => round($accuracy),
                        'radius'             => $radiusMeters,
                        'message'            => $this->outsideClassMessage($distance, $radiusMeters)
                    ], 422, $noStore);
                }
            }
        }

        if ($radiusMeters > 0) {
            $jump = app(LocationIntegrityService::class)->impossibleRecentJump(
                $user->id, $session->id, $studentLat, $studentLng, $accuracy
            );
            if ($jump) {
                Log::warning('QR scan location jump needs review', [
                    'user_id' => $user->id,
                    'session_id' => $session->id,
                    'jump' => $jump,
                ]);
                return response()->json([
                    'success' => false,
                    'error_type' => 'location_jump_review',
                    'message' => 'Your location jumped too far, too fast. Wait a moment and try again, or ask your teacher for help.',
                ], 422, $noStore);
            }
        }

        // A student approved for guided camera attendance — or any student when biometric
        // verification is required — must complete identity verification via /qr/scan/{token}.
        $biometricRequired = filter_var(Setting::get('require_biometric', 1), FILTER_VALIDATE_BOOLEAN);
        if ($this->faceAttendanceApproved($user) || $biometricRequired) {
            $verificationToken = $signedQr ? $extractedToken : (string) $session->token;
            // Admit the validated scan for both fingerprint and face verification so
            // acquiring a fresh GPS lock on /qr/scan/{token} does not expire the 15s token.
            app(FaceAttendanceChallenge::class)->admitScan($request, $session, $verificationToken);

            return response()->json([
                'success' => true,
                'verification_required' => true,
                'verification_url' => route('qr.scan', $verificationToken, false),
            ])->header('Cache-Control', 'private, no-store, max-age=0');
        }

        // 4. Calculate Timing (Present vs Late threshold) & persist via shared action
        $recordAction = app(RecordQrAttendanceAction::class);
        $status = $recordAction->resolveStatus($subject, $now, true, $session, $user);

        // 5. Record Attendance in Database (never overwrite Present/Late/Escaped/Excused rows; re-check anti-proxy under session lock)
        $alreadyRecorded = false;
        $antiProxyGuard = function () use ($request, $user, $session): void {
            if ($this->checkAntiProxyDeviceUsage($request, $user, $session, true) !== null) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'proxy_device' => 'Proxy attendance detected. This device was already used by another student to clock in for this session. Each student must use their own personal device.',
                ]);
            }
        };
        $afterWrite = function () use ($request, $user, $session): void {
            $this->recordAntiProxyDeviceUsage($request, $user, $session);
        };
        try {
            $persisted = $recordAction->persistCheckIn(
                $user,
                $subject,
                $session,
                $now,
                $status,
                isset($studentLat) ? $studentLat : $request->latitude,
                isset($studentLng) ? $studentLng : $request->longitude,
                isset($accuracy) ? $accuracy : ($request->filled('accuracy') ? $request->accuracy : null),
                isset($distance) ? (float) $distance : null,
                $isCodeMethod ? 'code' : 'qr',
                $signedQr ? $extractedToken : null,
                false,
                $antiProxyGuard,
                false,
                $afterWrite,
                $request->boolean('location_is_mock') ? LocationWarning::MOCK : null
            );
            $attendance = $persisted['attendance'];
            $alreadyRecorded = (bool) ($persisted['already_recorded'] ?? false);
        } catch (\Illuminate\Validation\ValidationException $e) {
            if (isset($e->errors()['proxy_device'][0])) {
                return response()->json([
                    'success'    => false,
                    'error_type' => 'proxy_device_detected',
                    'message'    => $e->errors()['proxy_device'][0],
                ], 422, $noStore);
            }
            return response()->json([
                'success' => false,
                'error_type' => 'invalid_or_expired',
                'message' => $e->errors()['qr'][0] ?? $e->getMessage(),
            ], 422, $noStore);
        } catch (\Illuminate\Database\QueryException $e) {
            if ((string) $e->getCode() === '23000' || (string) $e->getCode() === '23505') {
                return response()->json([
                    'success' => false,
                    'message' => 'Attendance changed during verification. Please refresh and try again.',
                ], 409, $noStore);
            }
            Log::error('Failed to record attendance in processScan: ' . $e->getMessage(), [
                'user_id' => $user->id,
                'subject_code' => $session->subject_code,
                'exception' => $e,
            ]);
            return response()->json([
                'success' => false,
                'message' => 'Unable to save attendance record. Please try again or notify your teacher.',
            ], 500, $noStore);
        } catch (\Throwable $e) {
            Log::error('Failed to record attendance in processScan: ' . $e->getMessage(), [
                'user_id' => $user->id,
                'subject_code' => $session->subject_code,
                'exception' => $e,
            ]);
            return response()->json([
                'success' => false,
                'message' => 'Unable to save attendance record. Please try again or notify your teacher.',
            ], 500, $noStore);
        }

        if (!$attendance) {
            return response()->json([
                'success' => false,
                'message' => 'Unable to save attendance record. Please try again or notify your teacher.'
            ], 500, $noStore);
        }

        $legacyInstructor = $subject->getAttribute('instructor');
        $instructorName = $subject->instructorUser()->value('name')
            ?? (is_string($legacyInstructor) ? $legacyInstructor : null)
            ?? 'Teacher';

        if ($alreadyRecorded) {
            $checkedIn = in_array($attendance->status, ['Present', 'Late'], true);
            $finalizedLabel = $attendance->excused ? 'Excused' : $attendance->status;
            $existingTime = $attendance->time_in ? Carbon::parse($attendance->time_in)->format('h:i A') : 'Earlier';
            return response()->json([
                'success'            => $checkedIn,
                'already_clocked_in' => true,
                'error_type'         => $checkedIn ? null : 'attendance_finalized',
                'status'             => $attendance->status,
                'time'               => $existingTime,
                'date'               => Carbon::parse($attendance->date)->format('F j, Y'),
                'student_name'       => $user->name,
                'student_id'         => (string) $user->id,
                'studentId'          => (string) $user->id,
                'subject'            => $subject->name,
                'subject_id'         => (string) $subject->id,
                'subjectId'          => (string) $subject->id,
                'subject_code'       => $subject->code,
                'attendance_id'      => (string) $attendance->id,
                'attendanceId'       => (string) $attendance->id,
                'section'            => $subject->section ?? $user->section ?? 'Regular',
                'instructor'         => $instructorName,
                'session_id'         => (string) $session->id,
                'sessionId'          => (string) $session->id,
                'message'            => $checkedIn
                    ? "Already recorded as {$attendance->status} for {$subject->name}."
                    : "Your attendance for {$subject->name} has already been finalized ({$finalizedLabel}). Please ask your teacher for help.",
            ], $checkedIn ? 200 : 409, $noStore);
        }

        event(new \App\Events\AttendanceMarked($attendance, notifyParentOnPresent: true));
        \App\View\Composers\SidebarComposer::forgetStudentCache((int) $user->id);

        // 6. Broadcast Real-Time Update to Teacher & Assistant Live Monitor using canonical SubjectRosterService
        $recordAction->broadcastTeacherUpdate($session, $subject, $user, $status, $todayDate, (int) $attendance->id);

        return response()->json([
            'success'              => true,
            'already_clocked_in'   => false,
            'status'               => $status,
            'time'                 => $now->format('h:i A'),
            'date'                 => $now->format('F j, Y'),
            'student_name'         => $user->name,
            'student_id'           => (string) $user->id,
            'studentId'            => (string) $user->id,
            'subject'              => $subject->name,
            'subject_id'           => (string) $subject->id,
            'subjectId'            => (string) $subject->id,
            'subject_code'         => $subject->code,
            'attendance_id'        => (string) $attendance->id,
            'attendanceId'         => (string) $attendance->id,
            'section'              => $subject->section ?? $user->section ?? 'Regular',
            'instructor'           => $instructorName,
            'session_id'           => (string) $session->id,
            'sessionId'            => (string) $session->id,
            'radius'               => $radiusMeters,
            'grace_period_minutes' => $session->getGracePeriodMinutes(),
            'monitoring_active'    => $radiusMeters > 0,
            'session_ends_at'      => $session->session_ends_at->timestamp,
            'message'              => 'Attendance recorded successfully.'
        ])->header('Cache-Control', 'private, no-store, max-age=0');
    }

    // ─────────────────────────────────────────
    // HELPER METHODS
    // ─────────────────────────────────────────
    private function verifyQrFingerprintAssertion(User $user, array $credential, ?string $challenge, WebauthnService $webauthn, array $allowedCredentialIds = []): void
    {
        $credentialId = is_string($credential['id'] ?? null) ? $credential['id'] : null;
        try {
            if (!$challenge) {
                throw new RuntimeException('The biometric challenge expired. Please scan the QR code again.');
            }

            if ($allowedCredentialIds !== []) {
                $presentedId = is_string($credential['id'] ?? null)
                    ? $webauthn->normalizeCredentialId($credential['id'])
                    : '';
                if ($presentedId === '' || !in_array($presentedId, $allowedCredentialIds, true)) {
                    throw new RuntimeException('The presented credential is not authorized for this verification challenge.');
                }
            }

            $webauthn->verifyAssertion($user, $credential, $challenge);
        } catch (\Throwable $e) {
            app(\App\Services\BiometricAuthenticationLogService::class)->record(
                $user,
                $credentialId,
                'authentication',
                'failure',
                'webauthn_attendance',
                'VERIFICATION_FAILED'
            );
            throw $e;
        }

        app(\App\Services\BiometricAuthenticationLogService::class)->record(
            $user,
            $credentialId,
            'authentication',
            'success',
            'webauthn_attendance'
        );
    }

    private function scheduleMismatchReason(Subject $subject, User $student): ?string
    {
        // 1. Explicit enrollment in enrollments table by subject_id
        if ($student->enrolledSubjects()->where('subject_id', $subject->id)->exists()) {
            return null;
        }

        // 2. Explicit enrollment matching subject code
        if (\Illuminate\Support\Facades\DB::table('enrollments')
            ->join('subjects', 'enrollments.subject_id', '=', 'subjects.id')
            ->where('enrollments.user_id', $student->id)
            ->where('subjects.code', $subject->code)
            ->exists()) {
            return null;
        }

        // 3. Check year level (if student has year level specified)
        if ($student->year_level && $subject->year_level && (int)$student->year_level !== (int)$subject->year_level) {
            return "Year mismatch: you are year {$student->year_level}, but this class is year {$subject->year_level}.";
        }

        // 4. Check semester (normalize Summer -> 3, First/1st -> 1, Second/2nd -> 2, matching Subject::matchesStudentProfile)
        if ($student->semester && $subject->semester) {
            $studentSem = Subject::normalizeSemesterValue($student->semester);
            $subjectSem = Subject::normalizeSemesterValue($subject->semester);
            $semMismatch = ($studentSem !== null && $subjectSem !== null)
                ? $studentSem !== $subjectSem
                : strcasecmp(trim((string) $student->semester), trim((string) $subject->semester)) !== 0;
            if ($semMismatch) {
                return "Semester mismatch: you are semester {$student->semester}, but this class is semester {$subject->semester}.";
            }
        }

        // 5. Course check (case-insensitive, only if both are non-empty)
        if (!empty($subject->course) && !empty($student->course) && strcasecmp(trim((string) $student->course), trim((string) $subject->course)) !== 0) {
            return "Course mismatch: you are in {$student->course}, but this class is for {$subject->course}.";
        }

        // 6. Section check (only if both are non-empty)
        if (!empty($subject->section) && !empty($student->section) && strcasecmp(trim((string) $student->section), trim((string) $subject->section)) !== 0) {
            return "Section mismatch: your section is {$student->section}, but this class is section {$subject->section}.";
        }

        return null;
    }

    /**
     * Block proxy clock-ins when another student already checked in for the session
     * from the same bound device hash or hardware fingerprint.
     */
    /**
     * Collect normalized device hashes and hardware fingerprints associated with this request and user.
     *
     * @return array{0: array<int, string>, 1: array<int, string>}
     */
    private function collectAntiProxyDeviceKeys(Request $request, User $user): array
    {
        $deviceService = app(\App\Services\DeviceBindingService::class);
        $deviceHashes = array_values(array_unique(array_filter([
            $user->deviceBinding?->device_hash,
            $deviceService->getDeviceHashFromRequest($request),
        ])));
        $hwFingerprints = array_values(array_unique(array_filter([
            $user->deviceBinding?->hardware_fingerprint,
            $deviceService->getHardwareFingerprintFromRequest($request),
        ])));

        return [$deviceHashes, $hwFingerprints];
    }

    /**
     * Record physical device keys used by a student to check in to a session while holding the session lock.
     */
    private function recordAntiProxyDeviceUsage(Request $request, User $user, AttendanceSession $session): void
    {
        [$deviceHashes, $hwFingerprints] = $this->collectAntiProxyDeviceKeys($request, $user);
        if (empty($deviceHashes) && empty($hwFingerprints)) {
            return;
        }
        app(\App\Services\DeviceBindingService::class)->recordSessionDeviceUsage(
            (int) $session->id,
            (int) $user->id,
            $deviceHashes,
            $hwFingerprints
        );
    }

    private function checkAntiProxyDeviceUsage(
        Request $request,
        User $user,
        AttendanceSession $session,
        bool $logWarning = false,
    ): ?\Illuminate\Http\JsonResponse {
        if (!filter_var(Setting::get('anti_proxy_device_check', 1), FILTER_VALIDATE_BOOLEAN)) {
            return null;
        }

        [$deviceHashes, $hwFingerprints] = $this->collectAntiProxyDeviceKeys($request, $user);

        if (empty($deviceHashes) && empty($hwFingerprints)) {
            return null;
        }

        $otherUserIdsOnSameDevice = \App\Models\DeviceBinding::where(function ($q) use ($deviceHashes, $hwFingerprints) {
            if (!empty($deviceHashes)) {
                $q->orWhereIn('device_hash', $deviceHashes);
            }
            if (!empty($hwFingerprints)) {
                $q->orWhereIn('hardware_fingerprint', $hwFingerprints);
            }
        })
            ->where('user_id', '!=', $user->id)
            ->pluck('user_id')
            ->map(static fn ($id): int => (int) $id)
            ->all();

        $cachedPeerIds = app(\App\Services\DeviceBindingService::class)->getSessionDevicePeerIds(
            (int) $session->id,
            $deviceHashes,
            $hwFingerprints,
            (int) $user->id
        );

        $otherUserIdsOnSameDevice = array_values(array_unique(array_merge($otherUserIdsOnSameDevice, $cachedPeerIds)));

        if ($otherUserIdsOnSameDevice === []) {
            return null;
        }

        $alreadyClockedInPeer = Attendance::where('session_id', $session->id)
            ->whereIn('user_id', $otherUserIdsOnSameDevice)
            ->whereIn('status', ['Present', 'Late'])
            ->first(['id', 'user_id']);

        if (!$alreadyClockedInPeer) {
            return null;
        }

        if ($logWarning) {
            Log::warning('Proxy attendance attempt blocked in processScan', [
                'current_user_id' => $user->id,
                'peer_user_id'    => $alreadyClockedInPeer->user_id,
                'session_id'      => $session->id,
                'device_hash'     => $deviceHashes[0] ?? null,
            ]);
        }

        return response()->json([
            'success'    => false,
            'error_type' => 'proxy_device_detected',
            'message'    => 'Proxy attendance detected. This device was already used by another student to clock in for this session. Each student must use their own personal device.',
        ], 422, ['Cache-Control' => 'private, no-store, max-age=0']);
    }

    /**
     * Compute Haversine distance between two coordinates in meters.
     */
    public function distance(float $lat1, float $lon1, float $lat2, float $lon2): float
    {
        return app(LocationIntegrityService::class)->distanceMeters($lat1, $lon1, $lat2, $lon2);
    }
}
