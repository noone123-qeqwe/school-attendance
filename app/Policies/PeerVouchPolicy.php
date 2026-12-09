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

        $radius = $session->getAllowedRadius();
        $maxAccuracy = LocationIntegrityService::maxAcceptableAccuracyForRadius($radius);
        $accuracyOk = $presence !== null && (
            $presence->last_accuracy === null
            || (
                $presence->last_accuracy > 0
                && $presence->last_accuracy <= $maxAccuracy
                && ($presence->last_distance_meters + $presence->last_accuracy) <= $radius
            )
        );

        return $presence !== null
            && $presence->last_distance_meters !== null
            && $presence->last_distance_meters >= 0
            && $presence->last_distance_meters <= $radius
            && $accuracyOk
            && $session->classroom_lat !== null
            && $session->classroom_lng !== null
            && !LocationIntegrityService::isNullIsland((float) $session->classroom_lat, (float) $session->classroom_lng);
    }

    /** Match Subject::getAllStudents without loading the whole roster. */
    public function isClassMember(User $student, Subject $subject): bool
    {
        return $subject->hasStudent($student);
    }
}
