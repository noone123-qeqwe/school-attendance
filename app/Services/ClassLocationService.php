<?php

namespace App\Services;

use App\Models\AttendanceSession;
use App\Models\ClassLocation;
use App\Models\Setting;
use App\Models\Subject;
use Illuminate\Support\Collection;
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

    /** A classroom this far from the campus point is most likely a mistake, such as a teacher at home. */
    private const OFF_CAMPUS_METERS = 1000.0;

    /** Written in place of a room. Two classes with one of these do not share a room. */
    private const NOT_A_ROOM = '/^(ROOM|RM\.?)?\W*(TBA|TBD|TBC|NA|N\/A|NONE|ONLINE|VIRTUAL|FIELD|ANY|VARIES)?\W*$/';

    public function __construct(private readonly LocationIntegrityService $integrity) {}

    /**
     * Whether a place used during a class is another room than the saved one. The class then only moved for
     * this session, and the saved room stays as it is, also for the other classes that meet there.
     */
    public function isMove(Subject $subject, float $latitude, float $longitude, ?float $accuracy): bool
    {
        $saved = $this->saved($subject);

        return $saved !== null && $this->integrity->distanceMeters($saved->latitude, $saved->longitude, $latitude, $longitude)
            > $saved->accuracy + ($accuracy ?? self::MARKED_ACCURACY_METERS);
    }

    /**
     * The session that moved this class to another room in the class period running now, or null. A class that is
     * ended and started again stays in that room. The next class period is back in the usual one.
     */
    public function otherRoom(Subject $subject): ?AttendanceSession
    {
        $period = app(AttendanceWindow::class)->forSubject($subject);
        if (!$period->isOpen() || !$period->start) {
            return null;
        }
        $last = AttendanceSession::where('subject_code', $subject->code)->where('created_at', '>=', $period->start)->latest('id')->first();

        return $last && $last->other_room && $last->radius_meters > 0 && $last->classroom_lat !== null && $last->classroom_lng !== null ? $last : null;
    }

    /**
     * Where a class starts when nobody measures its place: the other room it is in now, or else its saved room.
     *
     * @return array{latitude: float, longitude: float, other_room: bool}|null
     */
    public function startingPlace(Subject $subject, bool $usualRoom = false): ?array
    {
        if (!$usualRoom && $other = $this->otherRoom($subject)) {
            return ['latitude' => (float) $other->classroom_lat, 'longitude' => (float) $other->classroom_lng, 'other_room' => true];
        }
        $saved = $this->saved($subject);

        return $saved ? ['latitude' => $saved->latitude, 'longitude' => $saved->longitude, 'other_room' => false] : null;
    }

    public function remember(Subject $subject, float $latitude, float $longitude, float $accuracy, bool $onPurpose = false): void
    {
        if ($accuracy <= 0 || $accuracy > LocationIntegrityService::maxAcceptableTeacherAccuracyForRadius(LocationIntegrityService::DEFAULT_SESSION_RADIUS_METERS)) {
            return;
        }

        $room = $this->roomNow($subject);
        $saved = $this->find($subject, $room);
        $moved = $saved && $this->integrity->distanceMeters($saved->latitude, $saved->longitude, $latitude, $longitude) > $saved->accuracy + $accuracy;
        // Started next door to the room: only this class session is there.
        if ($moved && $saved->set_by_teacher && !$onPurpose) {
            return;
        }
        if ($saved && !$moved && $accuracy > $saved->accuracy * self::WORSE_BY) {
            if ($onPurpose && !$saved->set_by_teacher) {
                $saved->update(['set_by_teacher' => true]);
            }

            return;
        }

        $this->store($subject, $room, $latitude, $longitude, $accuracy, $onPurpose || ($saved && !$moved && $saved->set_by_teacher));
    }

    /** The teacher chose this place on purpose, so it always replaces the saved one. */
    public function rememberMarked(Subject $subject, float $latitude, float $longitude): void
    {
        $this->store($subject, $this->roomNow($subject), $latitude, $longitude, self::MARKED_ACCURACY_METERS, true);
    }

    /** Set ahead of time by the teacher, standing in the room. It replaces the saved place. */
    public function register(Subject $subject, string $room, float $latitude, float $longitude, float $accuracy): void
    {
        $this->store($subject, $room, $latitude, $longitude, $accuracy, true);
    }

    /** Set ahead of time by the teacher on the map. */
    public function registerMarked(Subject $subject, string $room, float $latitude, float $longitude): void
    {
        $this->store($subject, $room, $latitude, $longitude, self::MARKED_ACCURACY_METERS, true);
    }

    /**
     * Every room on the schedule of this class and the place saved for it. A class without a room has one unnamed entry.
     *
     * @return list<array{room: string, label: string, now: bool, moved: bool, saved: array{latitude: float, longitude: float, accuracy: int, set_at: string|null, shared: bool, checked: bool}|null}>
     */
    public function rooms(Subject $subject): array
    {
        $names = $subject->schedules()->get()->mapWithKeys(fn ($slot) => [$this->key($slot->room) => trim((string) $slot->room)])->all() ?: ['' => ''];
        $now = $this->roomNow($subject);
        $moved = $this->otherRoom($subject) !== null;
        $rooms = [];
        foreach ($names as $room => $name) {
            $room = (string) $room;
            $place = $this->placeOf($subject, $room);
            $rooms[] = [
                'room' => $room,
                'label' => $this->label($name),
                'now' => $room === $now,
                'moved' => $moved && $room === $now,
                'saved' => $place ? [
                    'latitude' => $place->latitude,
                    'longitude' => $place->longitude,
                    'accuracy' => (int) ceil($place->accuracy),
                    'set_at' => $place->updated_at?->copy()->timezone('Asia/Manila')->format('M j, g:i A'),
                    'shared' => (int) $place->subject_id !== (int) $subject->id,
                    'checked' => $place->set_by_teacher,
                ] : null,
            ];
        }

        return $rooms;
    }

    /**
     * Why a new place for a room looks wrong, or null. The teacher can still confirm it.
     *
     * @return array{from: 'room'|'campus', distance: int}|null
     */
    public function doubt(Subject $subject, string $room, float $latitude, float $longitude, ?float $accuracy): ?array
    {
        $accuracy ??= self::MARKED_ACCURACY_METERS;
        if ($saved = $this->placeOf($subject, $room)) {
            $distance = $this->integrity->distanceMeters($saved->latitude, $saved->longitude, $latitude, $longitude);

            return $distance > self::FAR_AWAY_METERS + $accuracy + $saved->accuracy ? ['from' => 'room', 'distance' => (int) round($distance)] : null;
        }
        $campusLatitude = Setting::get('gps_lat');
        $campusLongitude = Setting::get('gps_lng');
        if (!is_numeric($campusLatitude) || !is_numeric($campusLongitude) || LocationIntegrityService::isNullIsland((float) $campusLatitude, (float) $campusLongitude)) {
            return null;
        }
        try {
            $distance = $this->integrity->distanceMeters((float) $campusLatitude, (float) $campusLongitude, $latitude, $longitude);
        } catch (\InvalidArgumentException) {
            return null;
        }

        return $distance > self::OFF_CAMPUS_METERS ? ['from' => 'campus', 'distance' => (int) round($distance)] : null;
    }

    /**
     * Rooms these classes meet in that have no saved place yet. A room used by several classes is listed once.
     *
     * @param Collection<int, Subject> $subjects with their schedules loaded
     * @return list<array{label: string, code: string}>
     */
    public function missing(Collection $subjects): array
    {
        $places = ClassLocation::whereIn('subject_id', $subjects->pluck('id'))->get()->map(fn ($place) => $place->subject_id . '|' . $place->room)->flip();
        $names = $subjects->flatMap(fn (Subject $subject) => $subject->schedules->map(fn ($slot) => $this->key($slot->room)))->unique()->values();
        $shared = ClassLocation::where('set_by_teacher', true)->whereIn('room', $names)->whereHas('subject')->pluck('room')->flip();

        $missing = [];
        foreach ($subjects as $subject) {
            foreach ($subject->schedules as $slot) {
                $room = $this->key($slot->room);
                $real = $this->isRealRoom($room);
                if (preg_match('/ONLINE|VIRTUAL/', $room) === 1 || $places->has($subject->id . '|' . $room) || ($real && $shared->has($room))) {
                    continue;
                }
                $missing[$real ? $room : '|' . $subject->id] ??= [
                    'label' => $real ? $this->label(trim((string) $slot->room)) : (string) $subject->code,
                    'code' => (string) $subject->code,
                ];
            }
        }

        return array_values($missing);
    }

    private function label(string $name): string
    {
        return match (true) {
            $name === '' => 'Classroom',
            preg_match('/^\d/', $name) === 1 => 'Room ' . $name,
            default => $name,
        };
    }

    private function store(Subject $subject, string $room, float $latitude, float $longitude, float $accuracy, bool $onPurpose): void
    {
        ClassLocation::updateOrCreate(
            ['subject_id' => $subject->id, 'room' => $room],
            ['latitude' => $latitude, 'longitude' => $longitude, 'accuracy' => $accuracy, 'set_by_teacher' => $onPurpose],
        );
    }

    /** The saved place of the room this class is in now. The class stays there, wherever the teacher's device is. */
    public function saved(Subject $subject): ?ClassLocation
    {
        return $this->placeOf($subject, $this->roomNow($subject));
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
        $subject = $session->subject;
        $rooms = $subject ? $subject->schedules()->get()->map(fn ($slot) => $this->key($slot->room))->filter(fn ($room) => $this->isRealRoom($room))->all() : [];
        $place = ClassLocation::whereHas('subject', fn ($own) => $own->where('code', $session->subject_code))
            ->orWhere(fn ($same) => $same->where('set_by_teacher', true)->whereIn('room', $rooms)->whereHas('subject'))->get()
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

    /**
     * The place the teacher set for this class comes first, then the last one any teacher set for the same room.
     * A place saved by itself comes last and is never shared: the class may have been started from the office.
     */
    private function placeOf(Subject $subject, string $room): ?ClassLocation
    {
        $own = $this->find($subject, $room);
        if ($own?->set_by_teacher || !$this->isRealRoom($room)) {
            return $own;
        }

        return ClassLocation::where('room', $room)->where('set_by_teacher', true)->whereHas('subject')->latest('updated_at')->latest('id')->first() ?? $own;
    }

    private function isRealRoom(string $room): bool
    {
        return preg_match(self::NOT_A_ROOM, $room) !== 1;
    }

    private function key(?string $room): string
    {
        return mb_substr(mb_strtoupper(trim((string) $room)), 0, 100);
    }

    private function find(Subject $subject, string $room): ?ClassLocation
    {
        return ClassLocation::where('subject_id', $subject->id)->where('room', $room)->first();
    }

    /** A class can meet in another room on another day, so each room has its own place. */
    private function roomNow(Subject $subject): string
    {
        $now = now('Asia/Manila');
        $slots = $subject->schedules()->get();
        $slot = $slots->first(fn ($schedule) => strcasecmp((string) $schedule->day, $now->format('l')) === 0
            && (string) $schedule->start_time <= $now->format('H:i:s') && (string) $schedule->end_time > $now->format('H:i:s'));

        if ($slot) {
            return $this->key($slot->room);
        }
        $rooms = $slots->map(fn ($schedule) => $this->key($schedule->room))->unique()->values();
        if ($rooms->count() <= 1) {
            return (string) $rooms->first();
        }

        // Only a test class can open outside its hours. With several rooms it is in the one the teacher set last.
        return (string) ClassLocation::where('subject_id', $subject->id)->whereIn('room', $rooms)->where('set_by_teacher', true)
            ->latest('updated_at')->latest('id')->value('room');
    }
}
