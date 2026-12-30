<?php

namespace App\Services;

use App\Models\AttendanceSession;
use App\Models\ClassLocation;
use App\Models\Subject;
use Illuminate\Support\Facades\Cache;

/**
 * Remembers where a class meets. Most laptops guess their place from Wi-Fi and can be 100 m off. Once a
 * phone has given the exact place of the room, or the teacher has marked it on the map, later sessions
 * started on a laptop use that place.
 */
final class ClassLocationService
{
    /** A new reading this much less exact than the saved one does not replace it, unless the class moved. */
    private const WORSE_BY = 1.5;

    /** How exact a place marked on the map is taken to be. */
    private const MARKED_ACCURACY_METERS = 10.0;

    /** This many students refused from about the same far place suggest that the class location is wrong. */
    private const SUSPICIOUS_REFUSALS = 3;
    private const FAR_AWAY_METERS = 50.0;
    private const SAME_PLACE_METERS = 60.0;

    public function __construct(private readonly LocationIntegrityService $integrity) {}

    public function remember(Subject $subject, float $latitude, float $longitude, float $accuracy): void
    {
        if ($accuracy <= 0 || $accuracy > LocationIntegrityService::maxAcceptableTeacherAccuracyForRadius(LocationIntegrityService::DEFAULT_SESSION_RADIUS_METERS)) {
            return;
        }

        $room = $this->roomNow($subject);
        $saved = $this->find($subject, $room);
        $moved = $saved && $this->integrity->distanceMeters($saved->latitude, $saved->longitude, $latitude, $longitude) > $saved->accuracy + $accuracy;
        if ($saved && !$moved && $accuracy > $saved->accuracy * self::WORSE_BY) {
            return;
        }

        $this->store($subject, $room, $latitude, $longitude, $accuracy);
    }

    /** The teacher chose this place on purpose, so it always replaces the saved one. */
    public function rememberMarked(Subject $subject, float $latitude, float $longitude): void
    {
        $this->store($subject, $this->roomNow($subject), $latitude, $longitude, self::MARKED_ACCURACY_METERS);
    }

    private function store(Subject $subject, string $room, float $latitude, float $longitude, float $accuracy): void
    {
        ClassLocation::updateOrCreate(
            ['subject_id' => $subject->id, 'room' => $room],
            ['latitude' => $latitude, 'longitude' => $longitude, 'accuracy' => $accuracy],
        );
    }

    /** The saved place of the room this class is in now. The class stays there, wherever the teacher's device is. */
    public function saved(Subject $subject): ?ClassLocation
    {
        return $this->find($subject, $this->roomNow($subject));
    }

    /** How far a device surely is from the saved room, or null when it may be in or near it. */
    public function metersAway(Subject $subject, float $latitude, float $longitude, float $accuracy): ?int
    {
        $saved = $this->saved($subject);
        if (!$saved) {
            return null;
        }
        $distance = $this->integrity->distanceMeters($saved->latitude, $saved->longitude, $latitude, $longitude);

        return $distance > self::FAR_AWAY_METERS + $accuracy + $saved->accuracy ? (int) round($distance) : null;
    }

    /**
     * The saved place this session uses, so the teacher sees where it came from.
     *
     * @return array{accuracy: int, set_at: string|null}|null
     */
    public function usedBy(AttendanceSession $session): ?array
    {
        if ($session->classroom_lat === null || $session->classroom_lng === null) {
            return null;
        }
        $place = ClassLocation::whereHas('subject', fn ($subject) => $subject->where('code', $session->subject_code))->get()
            ->first(fn (ClassLocation $saved) => $this->integrity->distanceMeters($saved->latitude, $saved->longitude, (float) $session->classroom_lat, (float) $session->classroom_lng) <= 1);

        return $place ? [
            'accuracy' => (int) ceil($place->accuracy),
            'set_at' => $place->updated_at?->copy()->timezone('Asia/Manila')->format('M j, g:i A'),
        ] : null;
    }

    /** Remembers a refused student for a short time. It never lets anyone in. */
    public function noteRefusal(AttendanceSession $session, int $studentId, float $latitude, float $longitude, float $distance): void
    {
        if ($distance <= self::FAR_AWAY_METERS) {
            return;
        }
        $refused = Cache::get($this->refusalKey($session), []);
        $refused[$studentId] = [$latitude, $longitude, $distance];
        Cache::put($this->refusalKey($session), array_slice($refused, -20, null, true), now()->addMinutes(15));
    }

    /**
     * Students refused from about the same far place, when there are enough to doubt the class location.
     *
     * @return array{students: int, distance: int}|null
     */
    public function suspiciousRefusals(AttendanceSession $session): ?array
    {
        $refused = Cache::get($this->refusalKey($session), []);
        foreach ($refused as [$latitude, $longitude]) {
            $together = array_filter($refused, fn ($other) => $this->integrity->distanceMeters($latitude, $longitude, $other[0], $other[1]) <= self::SAME_PLACE_METERS);
            if (count($together) >= self::SUSPICIOUS_REFUSALS) {
                return ['students' => count($together), 'distance' => (int) round(array_sum(array_column($together, 2)) / count($together))];
            }
        }

        return null;
    }

    /** Refusals belong to one center, so they no longer count once the teacher moves it. */
    private function refusalKey(AttendanceSession $session): string
    {
        return sprintf('class_location_refusals:%d:%.6f:%.6f', $session->id, (float) $session->classroom_lat, (float) $session->classroom_lng);
    }

    private function find(Subject $subject, string $room): ?ClassLocation
    {
        return ClassLocation::where('subject_id', $subject->id)->where('room', $room)->first();
    }

    /** A class can meet in another room on another day, so each room has its own place. */
    private function roomNow(Subject $subject): string
    {
        $now = now('Asia/Manila');
        $slot = $subject->schedules()->get()->first(fn ($schedule) => strcasecmp((string) $schedule->day, $now->format('l')) === 0
            && (string) $schedule->start_time <= $now->format('H:i:s') && (string) $schedule->end_time > $now->format('H:i:s'));

        return mb_substr(mb_strtoupper(trim((string) $slot?->room)), 0, 100);
    }
}
