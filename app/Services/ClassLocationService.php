<?php

namespace App\Services;

use App\Models\ClassLocation;
use App\Models\Subject;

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

    /**
     * The saved place of the room this class is in now. Null when there is none, or when the device is
     * clearly somewhere else, even with its rough reading taken generously.
     */
    public function saved(Subject $subject, ?float $roughLatitude = null, ?float $roughLongitude = null, ?float $roughAccuracy = null): ?ClassLocation
    {
        $saved = $this->find($subject, $this->roomNow($subject));
        if ($saved && $roughLatitude !== null && $roughLongitude !== null && $roughAccuracy !== null
            && $this->integrity->distanceMeters($saved->latitude, $saved->longitude, $roughLatitude, $roughLongitude) > 2 * $roughAccuracy + $saved->accuracy) {
            return null;
        }

        return $saved;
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
