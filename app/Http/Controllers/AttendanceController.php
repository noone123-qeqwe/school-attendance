<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\Attendance;
use App\Models\Subject;
use App\Models\Setting;
use App\Events\AttendanceClockedIn;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Carbon\Carbon;
use App\Rules\ValidCoordinate;
use App\Http\Controllers\Controller;


class AttendanceController extends Controller
{
    public function index(Request $request)
    {
        return redirect()->to(route('student.calendar', $request->only([
            'year', 'month', 'q', 'status', 'record_date', 'page', 'appeal',
        ])).'#attendance-records');
    }

    /**
     * Return the authenticated student's complete history for the dashboard dialog.
     * This is intentionally loaded on demand so large histories do not slow every
     * dashboard visit or inflate the initial HTML response.
     */
    public function historyData(Request $request)
    {
        $limit = min(max((int) $request->integer('limit', 250), 1), 500);
        $records = Attendance::with(['subject.schedules', 'subject.instructorUser', 'excuseSubmission'])
            ->where('user_id', Auth::id())
            ->orderBy('date', 'desc')
            ->orderBy('time_in', 'desc')
            ->limit($limit + 1)
            ->get();

        $hasMore = $records->count() > $limit;
        if ($hasMore) {
            $records = $records->take($limit);
        }

        $formattedRecords = $records->toBase()->map(function (Attendance $record) {
            $date = Carbon::parse($record->date);
            $dayName = $date->format('l');
            $schedule = $record->subject?->schedules?->firstWhere('day', $dayName)
                ?? $record->subject?->schedules?->first();

            $scheduleStart = $schedule ? Carbon::parse($schedule->start_time)->format('g:i A') : null;
            $scheduleEnd = $schedule ? Carbon::parse($schedule->end_time)->format('g:i A') : null;
            $status = $record->status ? ucfirst(strtolower($record->status)) : 'Absent';
            $clockIn = $record->time_in
                ? Carbon::parse($record->time_in)->format('g:i A')
                : ($record->checked_in_at ? Carbon::parse($record->checked_in_at)->format('g:i A') : null);
            $clockOut = $record->time_out
                ? Carbon::parse($record->time_out)->format('g:i A')
                : null;

            return [
                'id' => $record->id,
                'date' => $date->format('Y-m-d'),
                'date_formatted' => $date->format('F j, Y'),
                'date_month' => $date->format('Y-m'),
                'day_name' => $dayName,
                'subject' => $record->subject->name ?? $record->subject_name ?? $record->subject_code ?? 'Class',
                'code' => $record->subject_code ?? $record->subject->code ?? '',
                'instructor' => $record->subject->instructorUser->name
                    ?? $record->subject->instructor
                    ?? 'Instructor TBA',
                'schedule' => ($scheduleStart && $scheduleEnd) ? "{$scheduleStart} – {$scheduleEnd}" : 'Schedule TBA',
                'status' => $status,
                'status_lower' => strtolower($status),
                'clock_in' => $clockIn ?? ($status === 'Absent' ? 'No clock-in' : '—'),
                'clock_out' => $clockOut ?? '—',
                'remarks' => $record->excuse_note
                    ?? $record->excuseSubmission->reason
                    ?? ($record->excused ? 'Excused Absence' : '—'),
                'excused' => (bool) $record->excused,
            ];
        });

        return response()->json([
            'records' => $formattedRecords,
            'has_more' => $hasMore,
            'limit' => $limit,
        ], 200, ['Cache-Control' => 'private, no-store']);
    }

    

   public function store(Request $request)
{
   $gpsVerificationEnabled = app(\App\Services\FeatureFlagService::class)->enabled('feature.gps_verification');
   $request->validate([
    'subject_code' => 'required|string',
    'latitude' => ['nullable', ValidCoordinate::latitude()],
    'longitude' => ['nullable', ValidCoordinate::longitude()],
    'accuracy' => 'nullable|numeric|max:1000000',
    'location_timestamp_ms' => 'nullable|numeric',
]);
    $user = auth()->user();
    $respondError = static function (string $message, int $status = 422) use ($request) {
        return ($request->expectsJson() || $request->ajax())
            ? response()->json(['success' => false, 'message' => $message], $status, ['Cache-Control' => 'private, no-store, max-age=0'])
            : redirect()->back()->with('error', $message);
    };

    $biometricRequired = filter_var(\App\Models\Setting::get('require_biometric', 1), FILTER_VALIDATE_BOOLEAN);
    if ($biometricRequired || app(\App\Services\FaceAttendanceConsent::class)->requiredForSelfCheckIn($user)) {
        return $respondError('Scan your teacher’s QR code to verify your identity, or ask your teacher to help record attendance.');
    }

    $now = now('Asia/Manila');
    $todayDate = $now->toDateString();

    $subject = Subject::with('schedules')->where('code', $request->subject_code)->first();

    if (!$subject) {
        return $respondError('Subject not found.', 404);
    }

    $isEnrolled = $user->getAllSubjects()->contains('id', $subject->id);

    if (!$isEnrolled) {
        return $respondError('You are not enrolled in this subject.', 403);
    }

    // Require an active teacher-started AttendanceSession (even when GPS verification is disabled)
    $activeSession = \App\Models\AttendanceSession::where('subject_code', $subject->code)
        ->where('active', true)
        ->where('session_ends_at', '>', now())
        ->latest('id')
        ->first();

    if (!$activeSession) {
        return $respondError('No active attendance session is currently open for this class. Wait for your instructor to start attendance.');
    }

    // Anchor overnight sessions crossing midnight to the session's start date/day in Asia/Manila
    $sessionAnchor = $now;
    if ($activeSession->created_at) {
        $sessionStartManila = $activeSession->created_at->copy()->timezone('Asia/Manila');
        $hoursElapsed = $sessionStartManila->diffInHours($now, false);
        if ($sessionStartManila->toDateString() !== $todayDate && $hoursElapsed >= 0 && $hoursElapsed <= 18) {
            $todayDate = $sessionStartManila->toDateString();
            $sessionAnchor = $sessionStartManila;
        }
    }

    if (filter_var(\App\Models\Setting::get('auto_holiday', 1), FILTER_VALIDATE_BOOLEAN)
        && \App\Models\Holiday::isHoliday($todayDate)) {
        return $respondError('Attendance check-in is disabled on declared school holidays.');
    }

    // Anti-proxy device check (mirrors QrAttendanceController::checkAntiProxyDeviceUsage)
    $antiProxyEnabled = filter_var(\App\Models\Setting::get('anti_proxy_device_check', 1), FILTER_VALIDATE_BOOLEAN);
    $bindingService = app(\App\Services\DeviceBindingService::class);
    $antiProxyDeviceHashes = array_values(array_unique(array_filter([
        $user->deviceBinding?->device_hash,
        $bindingService->getDeviceHashFromRequest($request),
    ])));
    $antiProxyHwFingerprints = array_values(array_unique(array_filter([
        $user->deviceBinding?->hardware_fingerprint,
        $bindingService->getHardwareFingerprintFromRequest($request),
    ])));
    if ($antiProxyEnabled && (!empty($antiProxyDeviceHashes) || !empty($antiProxyHwFingerprints))) {
        $boundPeerIds = \App\Models\DeviceBinding::where(function ($q) use ($antiProxyDeviceHashes, $antiProxyHwFingerprints) {
            if (!empty($antiProxyDeviceHashes)) {
                $q->orWhereIn('device_hash', $antiProxyDeviceHashes);
            }
            if (!empty($antiProxyHwFingerprints)) {
                $q->orWhereIn('hardware_fingerprint', $antiProxyHwFingerprints);
            }
        })
            ->where('user_id', '!=', $user->id)
            ->pluck('user_id')
            ->map(static fn ($id): int => (int) $id)
            ->all();

        $cachedPeerIds = $bindingService->getSessionDevicePeerIds(
            (int) $activeSession->id,
            $antiProxyDeviceHashes,
            $antiProxyHwFingerprints,
            (int) $user->id
        );
        $otherUserIds = array_values(array_unique(array_merge($boundPeerIds, $cachedPeerIds)));

        if ($otherUserIds !== []) {
            $peerExists = Attendance::where('session_id', $activeSession->id)
                ->whereIn('user_id', $otherUserIds)
                ->whereIn('status', ['Present', 'Late'])
                ->exists();

            if ($peerExists) {
                return $respondError('Proxy attendance detected. This device was already used by another student to clock in for this session. Each student must use their own personal device.');
            }
        }
    }

    $radiusMeters = $gpsVerificationEnabled ? (int) $activeSession->getAllowedRadius() : 0;
    $studentLat = null;
    $studentLng = null;
    $accuracy = null;

    if ($radiusMeters > 0) {
        if ($activeSession->classroom_lat === null || $activeSession->classroom_lng === null) {
            return $respondError('The teacher\'s laptop location is not available for this session. Please ask your instructor to enable location on their laptop.');
        }

        try {
            [$schoolLat, $schoolLng] = \App\Http\Controllers\QrAttendanceController::normalizeCoordinates((float) $activeSession->classroom_lat, (float) $activeSession->classroom_lng);
        } catch (\InvalidArgumentException) {
            return $respondError('The teacher session has an invalid location center. Please ask your instructor to refresh the session location.');
        }
        if (\App\Services\LocationIntegrityService::isNullIsland($schoolLat, $schoolLng)) {
            return $respondError('The teacher session has an invalid location center. Please ask your instructor to refresh the session location.');
        }

        // GPS VALIDATION — require both coordinates when geofencing is active
        if (is_null($request->latitude) || is_null($request->longitude)) {
            return $respondError('GPS location is required for clock-in.');
        }

        try {
            [$studentLat, $studentLng] = \App\Http\Controllers\QrAttendanceController::normalizeCoordinates((float) $request->latitude, (float) $request->longitude);
        } catch (\InvalidArgumentException) {
            return $respondError('Invalid GPS coordinates supplied. Acquire a fresh location fix and try again.');
        }
        if (\App\Services\LocationIntegrityService::isNullIsland($studentLat, $studentLng)) {
            return $respondError('Invalid GPS coordinates (0, 0) detected. Enable precise location and try again.');
        }

        $accuracy = $request->filled('accuracy') ? (float) $request->accuracy : null;

        if ($accuracy === null || !is_finite($accuracy) || $accuracy <= 0) {
            return $respondError('Invalid GPS accuracy reading detected. Please use a physical mobile device with GPS enabled.');
        }

        $maxAccuracy = \App\Services\LocationIntegrityService::maxAcceptableAccuracyForRadius($radiusMeters);
        if ($accuracy > $maxAccuracy) {
            return $respondError("GPS signal accuracy is too low (±" . round($accuracy) . "m; needs ±" . round($maxAccuracy) . "m or better) to verify your proximity. Please move near a window, enable High Accuracy GPS, and try again.");
        }

        $integrity = app(\App\Services\LocationIntegrityService::class);
        if ($integrity->isStaleClientFix(\App\Services\LocationIntegrityService::parseClientTimestampMs($request->input('location_timestamp_ms')))) {
            return $respondError('Your GPS reading is stale. Acquire a fresh location fix and try again.');
        }

        // CALCULATE DISTANCE (Haversine formula in meters)
        $distance = $integrity->distanceMeters(
            $studentLat,
            $studentLng,
            $schoolLat,
            $schoolLng
        );

        if ($integrity->isUncertainBoundary($distance, $radiusMeters, $accuracy)) {
            return $respondError('GPS uncertainty overlaps the classroom boundary (' . round($distance) . 'm). Wait for a clearer GPS fix and retry, or ask your instructor for help.');
        }
        if ($distance > $radiusMeters) {
            return $respondError("You are outside the attendance boundary (" . round($distance) . "m away, allowed within {$radiusMeters}m). Attendance can only be marked while near the teacher's laptop.");
        }

        $jump = $integrity->impossibleRecentJump($user->id, $activeSession->id, $studentLat, $studentLng, $accuracy);
        if ($jump) {
            \Illuminate\Support\Facades\Log::warning('Manual GPS check-in location jump needs review', [
                'user_id' => $user->id,
                'session_id' => $activeSession->id,
                'jump' => $jump,
            ]);
            return $respondError('Recent GPS readings changed too quickly to verify your location. Please retry with a fresh GPS fix or ask your instructor for help.');
        }
    }

    // 1. DAY VALIDATION (case-insensitive & trimmed; anchored to session start day for overnight classes)
    $todayFull = $sessionAnchor->format('l'); // e.g. "Monday", "Thursday"
    $todaySchedules = $subject->schedules->filter(function ($sched) use ($todayFull) {
        return strcasecmp(trim((string) ($sched->day ?? '')), $todayFull) === 0;
    });

    if ($todaySchedules->isEmpty()) {
        return $respondError("This class does not meet on {$todayFull}.");
    }

    // 2. TIME & LOCKOUT VALIDATION
    // Match the specific schedule slot for the current time (supporting overnight schedules)
    $todaySchedule = $todaySchedules->first(function ($sched) use ($now, $todayDate) {
        $slotStart = \Carbon\Carbon::parse($todayDate . ' ' . $sched->start_time, 'Asia/Manila');
        $slotEnd = \Carbon\Carbon::parse($todayDate . ' ' . $sched->end_time, 'Asia/Manila');
        if ($slotEnd->lte($slotStart)) {
            $slotEnd->addDay();
        }
        return $now->between($slotStart->copy()->subMinutes(15), $slotEnd);
    }) ?? $todaySchedules->first();

    $startTime = \Carbon\Carbon::parse($todayDate . ' ' . $todaySchedule->start_time, 'Asia/Manila');
    $endTime = \Carbon\Carbon::parse($todayDate . ' ' . $todaySchedule->end_time, 'Asia/Manila');
    if ($endTime->lte($startTime)) {
        $endTime->addDay();
    }

    $lateMinutes = max(1, (int) \App\Models\Setting::get('late_threshold', 15));
    $absentMinutes = max($lateMinutes, (int) \App\Models\Setting::get('absent_threshold', 45));
    $lockoutTime = $startTime->copy()->addMinutes($absentMinutes);

    // Guard Clause: Too Early
    if ($now->lt($startTime->copy()->subMinutes(5))) {
        return $respondError('Too early! You can only clock in 5 minutes before class.');
    }

    // Guard Clause: Class Ended (check BEFORE lockout — more specific message)
    if ($now->gt($endTime)) {
        return $respondError('This class session has already ended.');
    }

    // Guard Clause: Lockout window
    if ($now->gt($lockoutTime)) {
        return $respondError("Attendance Closed. You cannot clock in after the {$absentMinutes}-minute attendance window.");
    }

    // 3. DETERMINE STATUS (Present vs Late)
    $lateThreshold = $startTime->copy()->addMinutes($lateMinutes);
    $status = $now->lte($lateThreshold) ? 'Present' : 'Late';

    // 4. SAVE RECORD (Atomic transaction, guarding against closed sessions, anti-proxy races, geofence TOCTOU, and overwriting finalized/Escaped rows)
    $alreadyFinalized = null;
    $sessionClosed = false;
    $geofenceChanged = false;
    $proxyDetectedInTx = false;
    $clampedAccuracy = ($accuracy !== null && $accuracy > 0)
        ? \App\Services\LocationIntegrityService::clampMetricMeters($accuracy)
        : null;

    try {
        $attendance = \Illuminate\Support\Facades\DB::transaction(function () use (
            $user, $subject, $activeSession, $todayDate, $status, $now,
            $studentLat, $studentLng, $clampedAccuracy,
            $antiProxyEnabled, $antiProxyDeviceHashes, $antiProxyHwFingerprints, $bindingService,
            &$alreadyFinalized, &$sessionClosed, &$geofenceChanged, &$proxyDetectedInTx
        ) {
            $lockedSession = \App\Models\AttendanceSession::whereKey($activeSession->id)->lockForUpdate()->first();
            if (!$lockedSession || !$lockedSession->isSessionActive()) {
                $sessionClosed = true;
                return null;
            }

            // Re-verify anti-proxy check while holding the session lock to prevent concurrent check-ins from a shared device.
            if ($antiProxyEnabled && (!empty($antiProxyDeviceHashes) || !empty($antiProxyHwFingerprints))) {
                $boundPeerIds = \App\Models\DeviceBinding::where(function ($q) use ($antiProxyDeviceHashes, $antiProxyHwFingerprints) {
                    if (!empty($antiProxyDeviceHashes)) {
                        $q->orWhereIn('device_hash', $antiProxyDeviceHashes);
                    }
                    if (!empty($antiProxyHwFingerprints)) {
                        $q->orWhereIn('hardware_fingerprint', $antiProxyHwFingerprints);
                    }
                })
                    ->where('user_id', '!=', $user->id)
                    ->pluck('user_id')
                    ->map(static fn ($id): int => (int) $id)
                    ->all();

                $cachedPeerIds = $bindingService->getSessionDevicePeerIds(
                    (int) $lockedSession->id,
                    $antiProxyDeviceHashes,
                    $antiProxyHwFingerprints,
                    (int) $user->id
                );
                $otherUserIds = array_values(array_unique(array_merge($boundPeerIds, $cachedPeerIds)));

                if ($otherUserIds !== []) {
                    $peerExists = Attendance::where('session_id', $lockedSession->id)
                        ->whereIn('user_id', $otherUserIds)
                        ->whereIn('status', ['Present', 'Late'])
                        ->exists();
                    if ($peerExists) {
                        $proxyDetectedInTx = true;
                        return null;
                    }
                }
            }

            $gpsNowEnabled = app(\App\Services\FeatureFlagService::class)->enabled('feature.gps_verification');
            $lockedRadius = $gpsNowEnabled ? (int) $lockedSession->getAllowedRadius() : 0;

            $storedLat = null;
            $storedLng = null;
            $storedAcc = null;
            $storedDist = null;
            if ($lockedRadius > 0) {
                $integrity = app(\App\Services\LocationIntegrityService::class);
                $maxAcc = \App\Services\LocationIntegrityService::maxAcceptableAccuracyForRadius($lockedRadius);
                if ($lockedSession->classroom_lat === null
                    || $lockedSession->classroom_lng === null
                    || \App\Services\LocationIntegrityService::isNullIsland((float) $lockedSession->classroom_lat, (float) $lockedSession->classroom_lng)
                    || $studentLat === null
                    || $studentLng === null
                    || $clampedAccuracy === null
                    || $clampedAccuracy <= 0
                    || $clampedAccuracy > $maxAcc) {
                    $geofenceChanged = true;
                    return null;
                }
                try {
                    $recomputedDist = $integrity->distanceMeters($studentLat, $studentLng, (float) $lockedSession->classroom_lat, (float) $lockedSession->classroom_lng);
                } catch (\InvalidArgumentException) {
                    $geofenceChanged = true;
                    return null;
                }
                if ($integrity->isUncertainBoundary($recomputedDist, $lockedRadius, $clampedAccuracy) || $recomputedDist > $lockedRadius) {
                    $geofenceChanged = true;
                    return null;
                }
                $storedLat = $studentLat;
                $storedLng = $studentLng;
                $storedAcc = $clampedAccuracy;
                $storedDist = \App\Services\LocationIntegrityService::clampMetricMeters($recomputedDist) ?? 0.0;
            }

            $current = Attendance::withTrashed()
                ->where('user_id', $user->id)
                ->where('date', $todayDate)
                ->where(function ($q) use ($subject) {
                    $q->where('subject_id', $subject->id)
                        ->orWhere('subject_code', $subject->code);
                })
                ->lockForUpdate()
                ->first();

            if ($current && !$current->trashed() && ($current->status !== 'Absent' || $current->excused)) {
                $alreadyFinalized = $current;
                return $current;
            }

            $payload = [
                'user_id'                   => $user->id,
                'subject_id'                => $subject->id,
                'subject_code'              => $subject->code,
                'subject_name'              => $subject->name,
                'class'                     => $subject->section ?? $user->section ?? 'Regular',
                'session_id'                => $lockedSession->id,
                'academic_year_id'          => \App\Models\AcademicYear::currentId(),
                'date'                      => $todayDate,
                'status'                    => $status,
                'excused'                   => false,
                'excuse_note'               => null,
                'time_in'                   => $now->format('H:i:s'),
                'checked_in_at'             => $now,
                'last_location_check_at'    => $now,
                'last_latitude'             => $storedLat,
                'last_longitude'            => $storedLng,
                'last_accuracy'             => $storedAcc,
                'last_distance_meters'      => $storedDist,
                'outside_since'             => null,
                'consecutive_outside_count' => 0,
                'escaped_at'                => null,
                'latitude'                  => $storedLat,
                'longitude'                 => $storedLng,
                'gps_accuracy'              => $storedAcc,
                'method'                    => 'manual_gps',
                'verification_channel'      => null,
                'is_provisional'            => false,
                'monitoring_status'         => $lockedRadius > 0 ? 'active' : 'disabled',
            ];

            if ($current) {
                if ($current->trashed()) {
                    $current->restore();
                }
                $current->fill($payload)->save();
                $record = $current;
            } else {
                $record = Attendance::create($payload);
            }

            if (!empty($antiProxyDeviceHashes) || !empty($antiProxyHwFingerprints)) {
                $bindingService->recordSessionDeviceUsage(
                    (int) $lockedSession->id,
                    (int) $user->id,
                    $antiProxyDeviceHashes,
                    $antiProxyHwFingerprints
                );
            }

            return $record;
        }, 3);
    } catch (\Illuminate\Database\QueryException $e) {
        if ((string) $e->getCode() === '23000' || (string) $e->getCode() === '23505') {
            return $respondError('Attendance changed during verification. Please refresh and try again.', 409);
        }
        throw $e;
    }

    if ($proxyDetectedInTx) {
        return $respondError('Proxy attendance detected. This device was already used by another student to clock in for this session. Each student must use their own personal device.');
    }

    if ($geofenceChanged) {
        return $respondError('Classroom location or geofence changed during verification. Please retry with a fresh GPS fix.', 422);
    }

    if ($sessionClosed || !$attendance) {
        return $respondError('This attendance session has already ended.', 422);
    }

    if (!$alreadyFinalized) {
        event(new \App\Events\AttendanceMarked($attendance));
    }

    if ($alreadyFinalized !== null) {
        $label = $alreadyFinalized->excused ? 'Excused' : $alreadyFinalized->status;
        return $respondError("Attendance for {$subject->name} has already been recorded ({$label}).", 409);
    }

    \App\View\Composers\SidebarComposer::forgetStudentCache((int) $user->id);

    // 5. BROADCAST real-time events
    try {
        // Broadcast to admin dashboard
        broadcast(new AttendanceClockedIn(
            studentName: $user->name,
            subjectName: $subject->name,
            status:      $status,
            time:        $now->format('h:i A')
        ))->toOthers();

        // Broadcast to teacher and parents if real-time events enabled
        try {
            if ($subject->instructor_id) {
                // Get updated stats for this teacher's subjects in 1 GROUP BY query
                $teacherSubjects = \App\Models\Subject::where('instructor_id', $subject->instructor_id)->pluck('code');
                $statusCounts = \App\Models\Attendance::where('date', $todayDate)
                    ->whereIn('subject_code', $teacherSubjects)
                    ->selectRaw('status, COUNT(*) as cnt')
                    ->groupBy('status')
                    ->pluck('cnt', 'status');

                $stats = [
                    'total_present'  => (int) $statusCounts->get('Present', 0),
                    'total_late'     => (int) $statusCounts->get('Late', 0),
                    'total_absent'   => (int) $statusCounts->get('Absent', 0),
                    'total_students' => (int) $statusCounts->sum(),
                ];

                broadcast(new \App\Events\TeacherAttendanceUpdated(
                    teacherId: $subject->instructor_id,
                    studentName: $user->name,
                    subjectCode: $request->subject_code,
                    status: $status,
                    type: 'clock_in',
                    stats: $stats
                ))->toOthers();
            }

            // Broadcast to parents
            foreach ($user->parents as $parent) {
                broadcast(new \App\Events\LiveNotification(
                    userId: $parent->id,
                    title: 'Attendance Update',
                    message: "{$user->name} was marked as {$status} in {$subject->name}.",
                    type: $status === 'Present' ? 'success' : 'warning'
                ))->toOthers();
            }
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('Attendance broadcast non-blocking error: ' . $e->getMessage());
        }
    } catch (\Exception $e) {
        // Broadcasting not available — skip, app continues normally
    }

    if ($request->expectsJson() || $request->ajax()) {
        return response()->json([
            'success' => true,
            'status' => $status,
            'attendance_id' => (string) $attendance->id,
            'message' => "Clock-in successful! Status: {$status}",
        ], 200, ['Cache-Control' => 'private, no-store, max-age=0']);
    }

    return redirect()->route('home')->with('success', "Clock-in successful! Status: $status");
}
}
