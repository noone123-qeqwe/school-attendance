<?php

namespace App\Actions\Attendance;

use App\Events\TeacherAttendanceUpdated;
use App\Models\AcademicYear;
use App\Models\Attendance;
use App\Models\AttendanceSession;
use App\Models\Setting;
use App\Models\Subject;
use App\Models\User;
use App\Services\AttendanceQrTokenService;
use App\Services\AttendanceWindow;
use App\Services\FeatureFlagService;
use App\Services\LocationIntegrityService;
use App\Services\SubjectRosterService;
use Carbon\Carbon;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Shared atomic QR/code attendance check-in persistence and real-time broadcast action.
 */
class RecordQrAttendanceAction
{
    public function __construct(
        protected AttendanceQrTokenService $tokenService
    ) {}

    /**
     * Resolve whether check-in is Present or Late based on the session's anchored subject schedule.
     */
    public function resolveStatus(Subject $subject, Carbon $now, bool $matchWindowSlot = false, ?AttendanceSession $session = null, ?User $student = null): string
    {
        // With several classes in a day, lateness counts from the one that is running for this student.
        $period = $student ? app(AttendanceWindow::class)->forStudent($subject, $student, $now) : null;
        if ($period?->isOpen()) {
            return $now->lte($period->start->addMinutes((int) Setting::get('late_threshold', 15))) ? 'Present' : 'Late';
        }

        $tz = $now->getTimezone();
        $anchor = $now->copy();
        if ($session && $session->created_at) {
            $sessionStart = $session->created_at->copy()->timezone($tz);
            $hoursElapsed = $sessionStart->diffInHours($now, false);
            if ($sessionStart->toDateString() !== $now->toDateString() && $hoursElapsed >= 0 && $hoursElapsed <= 18) {
                $anchor = $sessionStart;
            }
        }

        $anchorDate = $anchor->toDateString();
        $anchorDay = $anchor->format('l');
        $startTime = null;

        $matchingSchedules = $subject->schedules->filter(
            fn ($sched) => strcasecmp(trim((string) ($sched->day ?? '')), $anchorDay) === 0
        );

        if ($matchingSchedules->isNotEmpty()) {
            $todaySchedule = $matchWindowSlot
                ? ($matchingSchedules->first(function ($sched) use ($now, $anchorDate, $tz) {
                    $slotStart = Carbon::parse($anchorDate . ' ' . $sched->start_time, $tz);
                    $slotEnd = Carbon::parse($anchorDate . ' ' . $sched->end_time, $tz);
                    if ($slotEnd->lte($slotStart)) {
                        $slotEnd->addDay();
                    }
                    return $now->between($slotStart->copy()->subMinutes(30), $slotEnd->copy()->addMinutes(30));
                }) ?? $matchingSchedules->first())
                : $matchingSchedules->first();

            if (!empty($todaySchedule->start_time)) {
                $startTime = Carbon::parse($anchorDate . ' ' . $todaySchedule->start_time, $tz);
            }
        }

        // Days without a class do not borrow an unrelated weekday's start_time.
        if (!$startTime) {
            return 'Present';
        }

        $lateMinutes = (int) Setting::get('late_threshold', 15);

        return $now->lte($startTime->copy()->addMinutes($lateMinutes)) ? 'Present' : 'Late';
    }

    /**
     * Atomically insert or update an absent row into Present/Late within token validity.
     *
     * @return array{attendance: Attendance, already_recorded: bool}
     */
    public function persistCheckIn(
        User $user,
        Subject $subject,
        AttendanceSession $session,
        Carbon $now,
        string $status,
        mixed $latitude,
        mixed $longitude,
        mixed $accuracy,
        ?float $distance,
        string $recordedMethod,
        ?string $signedToken = null,
        bool $allowOverwritePresent = false,
        ?Closure $beforeWrite = null,
        bool $allowChallengeGrace = false,
        ?Closure $afterWrite = null,
        ?string $locationWarning = null
    ): array {
        $todayDate = $now->toDateString();
        if ($session->created_at) {
            $sessionCreatedLocal = $session->created_at->copy()->timezone($now->getTimezone());
            $hoursElapsed = $sessionCreatedLocal->diffInHours($now, false);
            if ($sessionCreatedLocal->toDateString() !== $todayDate && $hoursElapsed >= 0 && $hoursElapsed <= 18) {
                $todayDate = $sessionCreatedLocal->toDateString();
            }
        }
        $academicYearId = AcademicYear::currentId();
        $normalizedLat = null;
        $normalizedLng = null;
        if (is_numeric($latitude) && is_numeric($longitude)) {
            try {
                [$normalizedLat, $normalizedLng] = LocationIntegrityService::normalizeCoordinates((float) $latitude, (float) $longitude);
                if (LocationIntegrityService::isNullIsland($normalizedLat, $normalizedLng)) {
                    $normalizedLat = null;
                    $normalizedLng = null;
                }
            } catch (\InvalidArgumentException) {
                $normalizedLat = null;
                $normalizedLng = null;
            }
        }
        $clampedAccuracy = ($normalizedLat !== null && $normalizedLng !== null && is_numeric($accuracy) && (float) $accuracy > 0)
            ? LocationIntegrityService::clampMetricMeters((float) $accuracy)
            : null;

        $alreadyRecorded = false;

        $attendance = DB::transaction(function () use (
            $signedToken,
            $session,
            $user,
            $subject,
            $now,
            $status,
            $todayDate,
            $academicYearId,
            $normalizedLat,
            $normalizedLng,
            $clampedAccuracy,
            $distance,
            $recordedMethod,
            $allowOverwritePresent,
            $beforeWrite,
            $afterWrite,
            $allowChallengeGrace,
            $locationWarning,
            &$alreadyRecorded
        ) {
            // A cancelled first try must not leave its answer behind.
            $alreadyRecorded = false;
            $lockedSession = AttendanceSession::whereKey($session->id)->lockForUpdate()->first();
            if (!$lockedSession || !$lockedSession->isSessionActive()) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'qr' => 'The attendance session has ended. Please get a new QR code.',
                ]);
            }
            if ($signedToken === null && $lockedSession->qrTokens()->exists()) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'qr' => 'This QR was replaced. Please scan the current QR.',
                ]);
            }

            // Last check before the record is written, by the server's clock and the current schedule.
            $period = app(AttendanceWindow::class)->forStudent($subject, $user);
            if (!$period->isOpen()) {
                throw \Illuminate\Validation\ValidationException::withMessages(['qr' => $period->fullMessage()]);
            }

            if ($beforeWrite !== null) {
                $beforeWrite();
            }

            $gpsEnabled = app(FeatureFlagService::class)->enabled('feature.gps_verification');
            $lockedRadius = $gpsEnabled ? (int) $lockedSession->getAllowedRadius() : 0;
            $gpsMonitoringActive = $lockedRadius > 0;

            $storedLat = null;
            $storedLng = null;
            $storedAccuracy = null;
            $storedDistance = null;

            if ($gpsMonitoringActive) {
                $integrity = app(LocationIntegrityService::class);
                $maxAccuracy = LocationIntegrityService::maxAcceptableAccuracyForRadius($lockedRadius);
                if ($lockedSession->classroom_lat === null
                    || $lockedSession->classroom_lng === null
                    || LocationIntegrityService::isNullIsland((float) $lockedSession->classroom_lat, (float) $lockedSession->classroom_lng)) {
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        'qr' => 'The session location center is not set. Please ask your teacher to update the location.',
                    ]);
                }
                if ($normalizedLat === null || $normalizedLng === null || $clampedAccuracy === null || $clampedAccuracy <= 0 || $clampedAccuracy > $maxAccuracy) {
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        'qr' => 'Classroom GPS requirements changed during verification. Please retry with a fresh GPS fix.',
                    ]);
                }
                try {
                    $recomputedDistance = $integrity->distanceMeters(
                        $normalizedLat,
                        $normalizedLng,
                        (float) $lockedSession->classroom_lat,
                        (float) $lockedSession->classroom_lng
                    );
                } catch (\InvalidArgumentException) {
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        'qr' => 'Invalid classroom location center. Please ask your teacher to refresh the session location.',
                    ]);
                }
                if ($integrity->isUncertainBoundary($recomputedDistance, $lockedRadius, $clampedAccuracy) || $recomputedDistance > $lockedRadius) {
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        'qr' => 'Classroom location or geofence changed during verification. Please scan again with a fresh GPS fix.',
                    ]);
                }

                $storedLat = $normalizedLat;
                $storedLng = $normalizedLng;
                $storedAccuracy = $clampedAccuracy;
                $storedDistance = LocationIntegrityService::clampMetricMeters($recomputedDistance) ?? 0.0;
            } elseif ($distance !== null) {
                $storedDistance = null;
            }

            $attendanceData = [
                'user_id'                   => $user->id,
                'subject_id'                => $subject->id,
                'subject_code'              => $lockedSession->subject_code,
                'date'                      => $todayDate,
                'subject_name'              => $subject->name,
                'class'                     => $subject->section ?? $user->section ?? 'Regular',
                'session_id'                => $lockedSession->id,
                'status'                    => $status,
                'excused'                   => false,
                'excuse_note'               => null,
                'time_in'                   => $now->format('H:i:s'),
                'checked_in_at'             => $now,
                'last_location_check_at'    => $now,
                'last_latitude'             => $storedLat,
                'last_longitude'            => $storedLng,
                'last_accuracy'             => $storedAccuracy,
                'last_distance_meters'      => $storedDistance,
                'outside_since'             => null,
                'consecutive_outside_count' => 0,
                'escaped_at'                => null,
                'monitoring_status'         => $gpsMonitoringActive ? 'active' : 'disabled',
                'location_warning'          => $gpsMonitoringActive ? $locationWarning : null,
                'latitude'                  => $storedLat,
                'longitude'                 => $storedLng,
                'gps_accuracy'              => $storedAccuracy,
                'method'                    => $recordedMethod,
                'verification_channel'      => null,
                'is_provisional'            => false,
                'academic_year_id'          => $academicYearId,
            ];

            $savedAttendance = $this->tokenService->recordWhileValid(
                $signedToken,
                $lockedSession,
                function () use ($user, $subject, $lockedSession, $todayDate, $attendanceData, $allowOverwritePresent, &$alreadyRecorded) {
                    if ($allowOverwritePresent) {
                        return Attendance::updateOrCreateRecord(
                            [
                                'user_id'      => $user->id,
                                'subject_id'   => $subject->id,
                                'subject_code' => $lockedSession->subject_code,
                                'date'         => $todayDate,
                            ],
                            collect($attendanceData)->except(['user_id', 'subject_id', 'subject_code', 'date'])->all()
                        );
                    }

                    $current = Attendance::withTrashed()
                        ->where('user_id', $user->id)
                        ->where('date', $todayDate)
                        ->where(function ($q) use ($subject, $lockedSession) {
                            $q->where('subject_id', $subject->id)
                                ->orWhere('subject_code', $lockedSession->subject_code);
                        })
                        ->lockForUpdate()
                        ->first();

                    if ($current && !$current->trashed() && ($current->status !== 'Absent' || $current->excused)) {
                        $alreadyRecorded = true;
                        return $current;
                    }

                    if ($current) {
                        if ($current->trashed()) {
                            $current->restore();
                        }
                        $current->fill($attendanceData)->save();
                        return $current;
                    }

                    return Attendance::create($attendanceData);
                },
                $allowChallengeGrace
            );

            if (!$alreadyRecorded && $afterWrite !== null) {
                $afterWrite($savedAttendance);
            }

            return $savedAttendance;
        }, 3);

        return [
            'attendance' => $attendance,
            'already_recorded' => $alreadyRecorded,
        ];
    }

    /**
     * Broadcast unified live roster stats to the teacher session view.
     */
    public function broadcastTeacherUpdate(AttendanceSession $session, Subject $subject, User $student, string $status, string $todayDate, ?int $attendanceId = null): void
    {
        try {
            $counts = Attendance::where('subject_code', $session->subject_code)
                ->where('date', $todayDate)
                ->whereNotNull('time_in')
                ->selectRaw("COUNT(*) as checked_in, SUM(CASE WHEN status = 'Present' THEN 1 ELSE 0 END) as total_present, SUM(CASE WHEN status = 'Late' THEN 1 ELSE 0 END) as total_late")
                ->first();

            $totalStudents = SubjectRosterService::countForSubject($subject);
            $checkedInCount = (int) ($counts->checked_in ?? 0);

            $stats = [
                'total_present'  => (int) ($counts->total_present ?? 0),
                'total_late'     => (int) ($counts->total_late ?? 0),
                'total_absent'   => max($totalStudents - $checkedInCount, 0),
                'total_students' => $totalStudents,
            ];

            broadcast(new TeacherAttendanceUpdated(
                (int) ($subject->instructor_id ?: $session->created_by),
                $student->name,
                $session->subject_code,
                $status,
                'clock_in',
                (string) $student->id,
                $attendanceId,
                $stats,
                (int) $session->id
            ));
        } catch (\Throwable $e) {
            Log::warning('Teacher attendance broadcast failed', [
                'error'        => $e->getMessage(),
                'subject_code' => $session->subject_code,
                'session_id'   => $session->id,
                'teacher_id'   => $session->created_by,
            ]);
        }
    }
}
