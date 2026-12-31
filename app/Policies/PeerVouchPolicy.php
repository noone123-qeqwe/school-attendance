<?php

namespace App\Policies;

use App\Models\Attendance;
use App\Models\AttendanceSession;
use App\Models\Subject;
use App\Models\User;
use App\Services\FeatureFlagService;
use App\Services\LocationIntegrityService;

class PeerVouchPolicy
{
    public function create(User $host, AttendanceSession $session): bool
    {
        if ($host->role !== 'student' || !$host->isActive() || !$session->isSessionActive()
            || !app(FeatureFlagService::class)->enabled('feature.gps_verification')
            || $session->getAllowedRadius() <= 0) {
            return false;
        }

        $subject = $session->subject;
        if (!$subject || !$this->isClassMember($host, $subject)) {
            return false;
        }

        $presence = Attendance::where('session_id', $session->id)
            ->where('user_id', $host->id)
            ->whereIn('status', ['Present', 'Late'])
            ->whereIn('method', [
                'qr',
                'code',
                'webauthn',
                'qr_face',
                'qr_face_fingerprint',
                'qr_face_device',
                'qr_face_fingerprint_and_device',
            ])
            ->where('monitoring_status', 'active')
            ->where('last_location_check_at', '>=', now()->subSeconds(config('peer_snap.presence_fresh_seconds')))
            ->where('last_location_check_at', '<=', now())
            ->latest('id')->first();

        if ($presence === null
            || $session->classroom_lat === null
            || $session->classroom_lng === null
            || LocationIntegrityService::isNullIsland((float) $session->classroom_lat, (float) $session->classroom_lng)) {
            return false;
        }

        $radius = $session->getAllowedRadius();
        $maxAccuracy = LocationIntegrityService::maxAcceptableAccuracyForRadius($radius);
        $effectiveDistance = $presence->last_distance_meters !== null ? (float) $presence->last_distance_meters : null;

        // Recompute distance against current session coordinates whenever host coordinates exist
        // so a mid-session center change cannot leave a stale distance approved.
        if ($presence->last_latitude !== null && $presence->last_longitude !== null) {
            $hostLat = (float) $presence->last_latitude;
            $hostLng = (float) $presence->last_longitude;
            if (LocationIntegrityService::isNullIsland($hostLat, $hostLng)) {
                return false;
            }
            try {
                $effectiveDistance = app(LocationIntegrityService::class)->distanceMeters(
                    $hostLat,
                    $hostLng,
                    (float) $session->classroom_lat,
                    (float) $session->classroom_lng
                );
            } catch (\InvalidArgumentException) {
                return false;
            }
        }

        if ($effectiveDistance === null || !is_finite($effectiveDistance) || $effectiveDistance < 0 || $effectiveDistance > $radius) {
            return false;
        }

        if ($presence->last_accuracy !== null) {
            $acc = (float) $presence->last_accuracy;
            if (!is_finite($acc) || $acc <= 0 || $acc > $maxAccuracy || !app(LocationIntegrityService::class)->isInside($effectiveDistance, $radius, $acc)) {
                return false;
            }
        }

        return true;
    }

    /** Match Subject::getAllStudents without loading the whole roster. */
    public function isClassMember(User $student, Subject $subject): bool
    {
        return $subject->hasStudent($student);
    }
}
