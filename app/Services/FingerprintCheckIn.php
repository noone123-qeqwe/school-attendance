<?php

namespace App\Services;

use App\Models\Attendance;
use App\Models\AttendanceSession;
use App\Models\User;
use App\Models\WebauthnCredential;
use Illuminate\Support\Collection;
use Spatie\Activitylog\Models\Activity;

/**
 * When a student with a saved face may use a fingerprint at a strict check-in.
 * A phone never tells whose finger it read, so a lent phone needs these extra rules.
 */
class FingerprintCheckIn
{
    public const NEW_KEY = 'Your saved fingerprint is new, so show your face once first. After that, you can use the fingerprint too.';
    public const SPOT_CHECK = 'This is a surprise check. Show your face for this class today.';
    public const APP_ONLY = 'In a browser, a phone’s PIN can stand in for the fingerprint. Use the Android app, or tap Face.';

    /**
     * Why this student has to show their face now, or null when a fingerprint is enough.
     *
     * @param Collection<int, WebauthnCredential> $credentials
     */
    public function faceReason(User $user, AttendanceSession $session, Collection $credentials): ?string
    {
        // Saving a fingerprint only takes the password, so the student's face confirms it once.
        // The attendance row forgets the face when the teacher changes it or the student checks in again, so the log counts too.
        $lastFace = max(
            Attendance::withTrashed()->where('user_id', $user->id)->where('method', 'like', 'qr_face%')->max('checked_in_at'),
            Activity::inLog('face-attendance')->causedBy($user)->where('properties->result', 'success')->max('created_at'),
        );
        $confirmed = $lastFace !== null && $credentials->contains(
            fn (WebauthnCredential $key): bool => ($key->consent_given_at ?? $key->created_at)?->lt($lastFace) === true
        );
        if (!$confirmed) {
            return self::NEW_KEY;
        }

        return $this->isSpotCheck($user, $session) ? self::SPOT_CHECK : null;
    }

    /**
     * The app's key opens only with a strong biometric and is cancelled when a finger is added to the phone.
     * The origin is part of what that key signs, so a changed one fails the signature check.
     */
    public function isFromApp(array $assertion): bool
    {
        $encoded = $assertion['response']['clientDataJSON'] ?? null;
        $data = is_string($encoded) ? json_decode((string) base64_decode(strtr($encoded, '-_', '+/')), true) : null;

        return is_array($data) && is_string($data['origin'] ?? null) && str_starts_with($data['origin'], 'android:apk-key-hash:');
    }

    /** The same answer for the whole class, so scanning again does not give another chance. */
    private function isSpotCheck(User $user, AttendanceSession $session): bool
    {
        $oneIn = (int) config('face_match.fingerprint_spot_check');

        return $oneIn > 0
            && hexdec(substr(hash_hmac('sha256', "fingerprint-spot|{$user->id}|{$session->id}", (string) config('app.key')), 0, 8)) % $oneIn === 0;
    }
}
