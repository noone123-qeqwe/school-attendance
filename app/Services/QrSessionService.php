<?php

namespace App\Services;

use App\Exceptions\QrSessionException;
use App\Models\AttendanceQrToken;
use App\Models\AttendanceSession;
use App\Support\AttendancePeriod;
use Carbon\Carbon;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\DB;

class QrSessionService
{
    /** Many classes start on the hour. When two starts block each other, the database cancels one and it is tried again. */
    private const TRANSACTION_ATTEMPTS = 5;

    public function __construct(private readonly AttendanceWindow $window) {}

    /**
     * Start a new QR attendance session.
     */
    public function startSession($teacherId, $subjectCode, $lat = null, $lng = null, $radiusMeters = null, $gracePeriodMinutes = null, bool $otherRoom = false)
    {
        $subject = \App\Models\Subject::where('code', $subjectCode)->first();
        if (!$subject) {
            throw QrSessionException::subjectNotFound((string) $subjectCode);
        }

        $now = now('Asia/Manila');
        $period = $this->window->forSubject($subject, $now);
        if (!$period->isOpen()) {
            throw match (true) {
                !$subject->isInCurrentTerm() => QrSessionException::classNotInCurrentTerm($subject->code),
                $period->status === AttendancePeriod::NO_CLASSES
                    => QrSessionException::noClassesToday(\App\Models\Holiday::closedOn($now)->name ?? 'School holiday'),
                default => QrSessionException::outsideSchedule($period),
            };
        }
        // The session never outlasts the scheduled class.
        $sessionEnd = Carbon::instance($period->end);

        return DB::transaction(function () use ($teacherId, $subjectCode, $lat, $lng, $radiusMeters, $gracePeriodMinutes, $otherRoom, $now, $sessionEnd, $subject) {
            // Serialize concurrent session starts per subject by locking the Subject row first
            \App\Models\Subject::where('code', $subjectCode)->lockForUpdate()->first();

            // End any active sessions for this subject and invalidate their signed QR tokens
            $priorSessionIds = AttendanceSession::where('subject_code', $subjectCode)
                ->where('active', true)
                ->lockForUpdate()
                ->pluck('id');

            if ($priorSessionIds->isNotEmpty()) {
                AttendanceSession::whereIn('id', $priorSessionIds)->update([
                    'active' => false,
                    'expires_at' => now(),
                    'webauthn_challenge' => null,
                ]);
                \App\Models\AttendanceQrToken::whereIn('attendance_session_id', $priorSessionIds)
                    ->whereNull('invalidated_at')
                    ->update([
                        'active_session_id' => null,
                        'invalidated_at' => now(),
                    ]);
            }

            $sessionCode = AttendanceSession::generateSessionCode();
            while (AttendanceSession::where('session_code', $sessionCode)->where('active', true)->exists()) {
                $sessionCode = AttendanceSession::generateSessionCode();
            }

            $resolvedRadius = $radiusMeters !== null
                ? (int) $radiusMeters
                : LocationIntegrityService::defaultCampusRadius();
            $normalizedLat = null;
            $normalizedLng = null;
            if ($lat !== null && $lng !== null) {
                [$normalizedLat, $normalizedLng] = LocationIntegrityService::normalizeCoordinates((float) $lat, (float) $lng);
                if (LocationIntegrityService::isNullIsland($normalizedLat, $normalizedLng)) {
                    if ($resolvedRadius > 0) {
                        throw new QrSessionException('The selected session center is invalid (0,0). Please choose a valid location.');
                    }
                    $normalizedLat = null;
                    $normalizedLng = null;
                }
            }

            return AttendanceSession::create([
                'subject_code'          => $subjectCode,
                'created_by'            => $teacherId,
                'token'                 => AttendanceSession::generateToken($subjectCode),
                'session_code'          => $sessionCode,
                'previous_session_code' => null,
                'previous_token'        => null,
                'expires_at'            => TestDataService::isTestClass($subject) ? $sessionEnd : $now->copy()->addSeconds(15)->min($sessionEnd),
                'session_ends_at'       => $sessionEnd,
                'active'                => true,
                'classroom_lat'         => $normalizedLat,
                'classroom_lng'         => $normalizedLng,
                'radius_meters'         => $resolvedRadius,
                'other_room'            => $otherRoom,
                'grace_period_minutes'  => $gracePeriodMinutes ?? (int) \App\Models\Setting::get('presence_grace_minutes', 5),
            ]);
        }, self::TRANSACTION_ATTEMPTS);
    }
    
    /**
     * Keep a running session in step with a schedule that was changed meanwhile. It gets the new end
     * time, or it is closed when the class was moved away. Nobody is marked absent then: the class
     * did not take place at that time.
     *
     * @return AttendancePeriod|null the reason it was closed, or null when the session goes on
     */
    public function followSchedule(AttendanceSession $session): ?AttendancePeriod
    {
        if (!$session->subject || !$session->isSessionActive()) {
            return null;
        }
        $period = $this->window->forSubject($session->subject);
        if ($period->isOpen()) {
            if (!$session->session_ends_at->equalTo($period->end)) {
                $session->update(['session_ends_at' => $period->end]);
            }

            return null;
        }

        DB::transaction(function () use ($session): void {
            $closed = AttendanceSession::whereKey($session->id)->where('active', true)
                ->where('session_ends_at', '>', now())
                ->update(['active' => false, 'expires_at' => now(), 'webauthn_challenge' => null]);
            if ($closed) {
                AttendanceQrToken::where('attendance_session_id', $session->id)->whereNull('invalidated_at')
                    ->update(['active_session_id' => null, 'invalidated_at' => now()]);
            }
        });
        $session->refresh();

        return $period;
    }

    /**
     * Refresh the QR token and attendance code for an active session (15-second rotation).
     */
    public function refreshToken(AttendanceSession $session)
    {
        return DB::transaction(function () use ($session) {
        $session = AttendanceSession::whereKey($session->id)->lockForUpdate()->firstOrFail();
        if ($session->qrTokens()->exists()) {
            throw QrSessionException::signedRotationActive();
        }
        $session->markInactiveIfExpired();

        if (!$session->isSessionActive()) {
            throw QrSessionException::sessionExpired();
        }
        
        $oldToken = $session->token;
        $oldCode  = $session->session_code;
        $now      = now('Asia/Manila');

        if ($oldToken) {
            // Keep rotated token in cache with rotation timestamp for network delay validation
            \Illuminate\Support\Facades\Cache::put("session_prev_token_{$oldToken}", [
                'session_id' => $session->id,
                'rotated_at' => $now->timestamp,
            ], 60);
        }

        if ($oldCode) {
            // Keep rotated session code in cache with rotation timestamp for network delay validation
            \Illuminate\Support\Facades\Cache::put("session_prev_code_{$oldCode}", [
                'session_id' => $session->id,
                'rotated_at' => $now->timestamp,
            ], 60);
        }

        $newCode = AttendanceSession::generateSessionCode();
        while (
            $newCode === $oldCode || 
            AttendanceSession::where('session_code', $newCode)->where('active', true)->where('id', '!=', $session->id)->exists()
        ) {
            $newCode = AttendanceSession::generateSessionCode();
        }

        $session->update([
            'token'                 => AttendanceSession::generateToken($session->subject_code),
            'previous_token'        => $oldToken,
            'session_code'          => $newCode,
            'previous_session_code' => $oldCode,
            'expires_at'            => $session->codeExpiry(15),
        ]);
        
        return $session;
        }, self::TRANSACTION_ATTEMPTS);
    }
}
