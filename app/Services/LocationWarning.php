<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;

/**
 * Signs that a phone's location may not be real. A sign is never proof: phones are wrong too,
 * so it only asks the teacher to look and never changes a student's status.
 */
class LocationWarning
{
    /** Android itself says the position came from another app. */
    public const MOCK = 'mock';
    /** The phone moved faster than a person can. */
    public const JUMP = 'jump';
    /** Very exact, yet not one centimetre of movement in many new readings. */
    public const FROZEN = 'frozen';

    private const FROZEN_READINGS = 10;
    /** Wi-Fi positions often stay the same, but do not claim to be this exact. */
    private const FROZEN_MAX_ACCURACY_METERS = 5.0;

    /** The stronger of the sign already saved and the new one. */
    public static function stronger(?string $saved, ?string $new): ?string
    {
        $strength = [self::FROZEN => 1, self::JUMP => 2, self::MOCK => 3];

        return ($strength[$new] ?? 0) > ($strength[$saved] ?? 0) ? $new : $saved;
    }

    public function forReading(int $attendanceId, float $lat, float $lng, float $accuracy, ?int $takenAtMs, bool $mock): ?string
    {
        if ($mock) {
            return self::MOCK;
        }

        return $this->isFrozen($attendanceId, $lat, $lng, $accuracy, $takenAtMs) ? self::FROZEN : null;
    }

    private function isFrozen(int $attendanceId, float $lat, float $lng, float $accuracy, ?int $takenAtMs): bool
    {
        // Without its time, an old reading sent again would look like a new one.
        if ($takenAtMs === null || $accuracy > self::FROZEN_MAX_ACCURACY_METERS) {
            return false;
        }
        $key = "location-frozen:{$attendanceId}";
        $place = sprintf('%.8f,%.8f', $lat, $lng);
        $last = Cache::get($key);
        $same = is_array($last) && ($last['place'] ?? null) === $place;
        if ($same && $takenAtMs <= $last['at']) {
            return false;
        }
        $count = $same ? $last['count'] + 1 : 1;
        Cache::put($key, ['place' => $place, 'at' => $takenAtMs, 'count' => $count], now()->addMinutes(15));

        return $count >= self::FROZEN_READINGS;
    }
}
