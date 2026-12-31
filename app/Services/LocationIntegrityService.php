<?php

namespace App\Services;

use App\Models\Attendance;
use App\Models\Setting;

class LocationIntegrityService
{
    public const MAX_ACCEPTABLE_ACCURACY_METERS = 50.0;
    public const MAX_LARGE_RADIUS_ACCURACY_METERS = 100.0;
    public const MAX_TEACHER_LARGE_RADIUS_ACCURACY_METERS = 250.0;
    public const MAX_CLIENT_FIX_AGE_MS = 20000;
    public const MAX_CLIENT_CLOCK_LEAD_MS = 10000;
    public const MAX_ROOM_FIX_AGE_MS = 60000;
    public const DEFAULT_SESSION_RADIUS_METERS = 25;
    public const MIN_SESSION_RADIUS_METERS = 10;
    public const MAX_SESSION_RADIUS_METERS = 1000;
    public const MAX_STORED_METRIC_METERS = 999999.99;

    /**
     * Maximum acceptable GPS uncertainty for a session geofence radius.
     * Strict 50m cap for standard <=50m classrooms; scales smoothly up to 100m
     * for wider 100m–1000m geofences. See isInside() for who is let in.
     */
    public static function maxAcceptableAccuracyForRadius(int $radius): float
    {
        if ($radius <= 50) {
            return self::MAX_ACCEPTABLE_ACCURACY_METERS;
        }

        return min(
            self::MAX_LARGE_RADIUS_ACCURACY_METERS,
            max(self::MAX_ACCEPTABLE_ACCURACY_METERS, round($radius * 0.65, 1))
        );
    }

    /**
     * Maximum acceptable teacher device GPS uncertainty for a session geofence radius.
     * The center may never be less exact than the area itself (at least 15m for tiny areas), scales smoothly for 51m–199m,
     * and allows indoor/laptop Wi-Fi fixes up to 250m at >=200m so classroom sessions
     * never need to inflate beyond the 200m preset while still rejecting >250m IP fixes.
     */
    public static function maxAcceptableTeacherAccuracyForRadius(int $radius): float
    {
        if ($radius <= 50) {
            return (float) max(15, $radius);
        }

        if ($radius >= 200) {
            return self::MAX_TEACHER_LARGE_RADIUS_ACCURACY_METERS;
        }

        return min(
            self::MAX_TEACHER_LARGE_RADIUS_ACCURACY_METERS,
            max(self::MAX_ACCEPTABLE_ACCURACY_METERS, round($radius * 0.75, 1))
        );
    }

    /**
     * Normalize only an unmistakably reversed pair where the supplied latitude
     * is impossible. Valid coordinate pairs are never guessed or re-ordered.
     *
     * @return array{0: float, 1: float}
     */
    public static function normalizeCoordinates(float $lat, float $lng): array
    {
        if (abs($lat) > 90.0 && abs($lat) <= 180.0 && abs($lng) <= 90.0) {
            [$lat, $lng] = [$lng, $lat];
        }

        if (!is_finite($lat) || !is_finite($lng) || abs($lat) > 90.0 || abs($lng) > 180.0) {
            throw new \InvalidArgumentException('GPS coordinates are outside valid latitude/longitude ranges.');
        }

        return [$lat, $lng];
    }

    /** Reject (0, 0) Null Island defaults and non-finite coordinates. */
    public static function isNullIsland(float $lat, float $lng): bool
    {
        return !is_finite($lat)
            || !is_finite($lng)
            || (abs($lat) < 0.0001 && abs($lng) < 0.0001);
    }

    /**
     * Clamp meter measurements so PostgreSQL DECIMAL(8,2) columns never overflow
     * on overseas coordinates or coarse cell-tower accuracy spikes.
     */
    public static function clampMetricMeters(?float $value): ?float
    {
        if ($value === null || !is_finite($value)) {
            return null;
        }

        return min(self::MAX_STORED_METRIC_METERS, max(0.0, round($value, 2)));
    }

    /** A session geofence must either be disabled (0) or within 10m..1000m. */
    public static function isValidSessionRadius(int $radius): bool
    {
        return $radius === 0
            || ($radius >= self::MIN_SESSION_RADIUS_METERS && $radius <= self::MAX_SESSION_RADIUS_METERS);
    }

    public static function defaultCampusRadius(): int
    {
        $raw = Setting::get('gps_radius', self::DEFAULT_SESSION_RADIUS_METERS);
        if ($raw === null || $raw === '' || !is_numeric($raw)) {
            return self::DEFAULT_SESSION_RADIUS_METERS;
        }

        $configured = (int) $raw;
        if ($configured <= 0) {
            return 0;
        }

        return max(self::MIN_SESSION_RADIUS_METERS, min(self::MAX_SESSION_RADIUS_METERS, $configured));
    }

    /**
     * Inside when the phone's place is within the radius and the phone knows it at least as well as the area is wide.
     * Asking for the whole error circle to fit refused students in the room: indoors a phone is often 20 m unsure.
     * The same rule is in qr-verify.js and student-scanner-modal.blade.php.
     */
    public function isInside(float $distance, int $radius, float $accuracy): bool
    {
        return $radius > 0 && is_finite($distance) && is_finite($accuracy)
            && $accuracy > 0 && $accuracy <= $radius && $distance <= $radius;
    }

    /** A close outside fix is inconclusive, but it must never count as inside. */
    public function isUncertainBoundary(float $distance, int $radius, float $accuracy): bool
    {
        return $radius > 0
            && is_finite($distance)
            && is_finite($accuracy)
            && $accuracy > 0
            && !$this->isInside($distance, $radius, $accuracy)
            && $distance - $accuracy <= $radius;
    }

    /**
     * Parse numeric client timestamp (including fractional WebView ms timestamps) safely.
     */
    public static function parseClientTimestampMs(mixed $value): ?int
    {
        if ($value === null || $value === '' || is_bool($value) || !is_numeric($value)) {
            return null;
        }
        $floatVal = (float) $value;
        if (!is_finite($floatVal) || abs($floatVal) > 9e15) {
            return null;
        }

        return (int) round($floatVal);
    }

    /**
     * Browser timestamps help reject accidental stale fixes; they are not attestation.
     * Allows mild device clock skew (+10s ahead) and mobile upload/face-frame latency (20s).
     */
    public function isStaleClientFix(?int $timestampMs): bool
    {
        if ($timestampMs === null) {
            return true;
        }

        $ageMs = (int) now()->getTimestampMs() - $timestampMs;

        return $ageMs < -self::MAX_CLIENT_CLOCK_LEAD_MS || $ageMs > self::MAX_CLIENT_FIX_AGE_MS;
    }

    /**
     * A teacher's reading of a room. Its age is measured on the phone itself, so a wrong clock does not matter,
     * and a room does not move while the phone finishes measuring. Older pages send only the time of the reading.
     */
    public function isStaleRoomFix(mixed $ageMs, mixed $timestampMs): bool
    {
        if (is_numeric($ageMs)) {
            return (float) $ageMs < 0 || (float) $ageMs > self::MAX_ROOM_FIX_AGE_MS;
        }

        return $this->isStaleClientFix(self::parseClientTimestampMs($timestampMs));
    }

    /**
     * Flag only an extreme jump between two reasonably accurate, server-timed
     * attendance fixes. Browser GPS alone cannot prove that a location is genuine.
     */
    public function impossibleRecentJump(int $userId, int $sessionId, float $lat, float $lng, float $accuracy): ?array
    {
        if (!is_finite($accuracy) || $accuracy <= 0 || $accuracy > self::MAX_LARGE_RADIUS_ACCURACY_METERS) {
            return null;
        }
        if (self::isNullIsland($lat, $lng)) {
            return null;
        }

        $prior = Attendance::where('user_id', $userId)
            ->where(function ($query) use ($sessionId) {
                $query->whereNull('session_id')
                    ->orWhere('session_id', '!=', $sessionId);
            })
            ->whereIn('status', ['Present', 'Late', 'Escaped'])
            ->where(function ($query) {
                $query->whereNull('monitoring_status')
                    ->orWhere('monitoring_status', '!=', 'disabled');
            })
            ->whereNotNull('last_latitude')
            ->whereNotNull('last_longitude')
            ->whereRaw('(ABS(last_latitude) >= 0.0001 OR ABS(last_longitude) >= 0.0001)')
            ->whereNotNull('last_accuracy')
            ->where('last_accuracy', '>', 0)
            ->where('last_accuracy', '<=', self::MAX_LARGE_RADIUS_ACCURACY_METERS)
            ->where('last_location_check_at', '>=', now()->subMinutes(5))
            ->where('last_location_check_at', '<=', now())
            ->orderByDesc('last_location_check_at')
            ->first();

        if (!$prior || !$prior->last_location_check_at || $prior->last_location_check_at->isFuture()) {
            return null;
        }

        $priorLat = (float) $prior->last_latitude;
        $priorLng = (float) $prior->last_longitude;
        if (self::isNullIsland($priorLat, $priorLng)) {
            return null;
        }

        $seconds = (int) $prior->last_location_check_at->diffInSeconds(now(), false);
        if ($seconds < 0 || $seconds > 300) {
            return null;
        }
        $effectiveSeconds = max(1, $seconds);

        try {
            $distance = $this->distanceMeters($lat, $lng, $priorLat, $priorLng);
        } catch (\InvalidArgumentException) {
            return null;
        }
        $minimumDistance = max(0.0, $distance - $accuracy - (float) $prior->last_accuracy);
        $speedMetersPerSecond = $minimumDistance / $effectiveSeconds;

        // Exclude ordinary GPS jitter and fast road travel. This is an anomaly,
        // not a definitive finding of spoofing or VPN use.
        if ($minimumDistance <= 1000 || $speedMetersPerSecond <= 60) {
            return null;
        }

        return [
            'previous_attendance_id' => $prior->id,
            'distance_meters' => round($minimumDistance),
            'speed_kmh' => round($speedMetersPerSecond * 3.6),
        ];
    }

    /** "18 m" near by, "25.1 km" far away. */
    public static function distanceText(float $meters): string
    {
        return round($meters) >= 1000 ? number_format($meters / 1000, 1) . ' km' : round($meters) . ' m';
    }

    public function distanceMeters(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        [$lat1, $lng1] = self::normalizeCoordinates($lat1, $lng1);
        [$lat2, $lng2] = self::normalizeCoordinates($lat2, $lng2);

        $latDelta = deg2rad($lat2 - $lat1);
        $lngDelta = deg2rad($lng2 - $lng1);
        // The earth is a little flat, so a perfect ball is 0.5% off here. Near by, its true shape (WGS84, as GPS uses) is exact.
        if (abs($latDelta) < 0.01 && abs($lngDelta) < 0.01) {
            $middle = deg2rad(($lat1 + $lat2) / 2);
            $curve = 1 - 0.00669437999014 * sin($middle) ** 2;

            return hypot(
                6335439.32729 / $curve ** 1.5 * $latDelta,
                6378137.0 / sqrt($curve) * cos($middle) * $lngDelta
            );
        }

        $a = sin($latDelta / 2) ** 2
            + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($lngDelta / 2) ** 2;
        $a = min(1.0, max(0.0, $a));

        return 6371000.0 * 2.0 * atan2(sqrt($a), sqrt(max(0.0, 1.0 - $a)));
    }
}
