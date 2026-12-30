<?php

namespace App\Http\Controllers;

use App\Models\AttendanceSession;
use App\Models\Subject;
use App\Models\User;
use App\Rules\ValidCoordinate;
use App\Services\ClassLocationService;
use App\Services\FeatureFlagService;
use App\Services\LocationIntegrityService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/** Lets a teacher set where a class meets before the class starts. */
class ClassLocationController extends Controller
{
    private const NO_STORE = ['Cache-Control' => 'private, no-store, max-age=0'];

    public function __construct(private readonly ClassLocationService $places) {}

    public function index(Request $request, string $subjectCode): JsonResponse
    {
        return response()->json(['success' => true, 'rooms' => $this->places->rooms($this->subject($request, $subjectCode))], 200, self::NO_STORE);
    }

    public function store(Request $request, string $subjectCode): JsonResponse
    {
        $subject = $this->subject($request, $subjectCode);
        if ($request->input('location_source') === 'session') {
            return $this->replaceWithSession($request, $subject);
        }
        $data = $request->validate([
            'room' => 'present|nullable|string|max:100',
            'location_source' => 'required|in:device,map',
            'latitude' => ['required', ValidCoordinate::latitude()],
            'longitude' => ['required', ValidCoordinate::longitude()],
            'accuracy' => 'required_if:location_source,device|nullable|numeric|gt:0|max:10000',
            'confirmed' => 'nullable|boolean',
            'timestamp_ms' => 'required_if:location_source,device|nullable|numeric',
            'age_ms' => 'nullable|numeric',
        ]);

        if (!app(FeatureFlagService::class)->enabled('feature.gps_verification')) {
            return $this->refuse('GPS verification is currently disabled by administrator settings.');
        }
        $room = (string) ($data['room'] ?? '');
        if (!in_array($room, array_column($this->places->rooms($subject), 'room'), true)) {
            return $this->refuse('This room is no longer on the schedule of this class. Refresh the page and try again.');
        }
        try {
            [$latitude, $longitude] = LocationIntegrityService::normalizeCoordinates((float) $data['latitude'], (float) $data['longitude']);
        } catch (\InvalidArgumentException) {
            return $this->refuse('This place is not valid. Please choose another one.');
        }
        if (LocationIntegrityService::isNullIsland($latitude, $longitude)) {
            return $this->refuse('This place is not valid. Please choose another one.');
        }

        $isMap = $data['location_source'] === 'map';
        $accuracy = $isMap ? null : (float) $data['accuracy'];
        $limit = LocationIntegrityService::maxAcceptableTeacherAccuracyForRadius(LocationIntegrityService::DEFAULT_SESSION_RADIUS_METERS);
        if ($accuracy !== null && $accuracy > $limit) {
            return $this->refuse('Your phone is only exact to about ' . round($accuracy) . ' m here, and ' . round($limit) . ' m is needed. Move near a window and try again, or mark the room on the map.');
        }
        if (!$isMap && app(LocationIntegrityService::class)->isStaleRoomFix($data['age_ms'] ?? null, $data['timestamp_ms'])) {
            return $this->refuse('Your phone\'s reading is too old. Please try again.');
        }
        if (!$request->boolean('confirmed') && ($doubt = $this->places->doubt($subject, $room, $latitude, $longitude, $accuracy))) {
            return response()->json(['success' => false, 'error_type' => 'place_far_away', 'message' => 'This place is far away.'] + $doubt, 409, self::NO_STORE);
        }

        if ($accuracy === null) {
            $this->places->registerMarked($subject, $room, $latitude, $longitude);
        } else {
            $this->places->register($subject, $room, $latitude, $longitude, $accuracy);
        }
        Log::info('Teacher set a room location', ['subject_id' => $subject->id, 'teacher_id' => $request->user()->id, 'source' => $data['location_source']]);

        return response()->json(['success' => true, 'rooms' => $this->places->rooms($subject)], 200, self::NO_STORE);
    }

    /** The saved place of the room was wrong, and the class running now has the right one. */
    private function replaceWithSession(Request $request, Subject $subject): JsonResponse
    {
        $data = $request->validate([
            'session_id' => 'required|integer',
            'accuracy' => 'nullable|numeric|gt:0|max:' . LocationIntegrityService::maxAcceptableTeacherAccuracyForRadius(LocationIntegrityService::DEFAULT_SESSION_RADIUS_METERS),
        ]);
        $session = AttendanceSession::whereKey($data['session_id'])->where('subject_code', $subject->code)->first();
        if (!$session || !$session->isSessionActive() || $session->getAllowedRadius() <= 0 || $session->classroom_lat === null || $session->classroom_lng === null) {
            return $this->refuse('This class has ended. Set the room location from the room box instead.');
        }
        $room = array_column(array_filter($this->places->rooms($subject), fn ($room) => $room['now']), 'room')[0] ?? '';
        if (isset($data['accuracy'])) {
            $this->places->register($subject, $room, (float) $session->classroom_lat, (float) $session->classroom_lng, (float) $data['accuracy']);
        } else {
            $this->places->registerMarked($subject, $room, (float) $session->classroom_lat, (float) $session->classroom_lng);
        }
        $session->update(['other_room' => false]);
        Log::info('Teacher replaced a room location during class', ['subject_id' => $subject->id, 'teacher_id' => $request->user()->id, 'session_id' => $session->id]);

        return response()->json(['success' => true, 'rooms' => $this->places->rooms($subject)], 200, self::NO_STORE);
    }

    private function subject(Request $request, string $code): Subject
    {
        /** @var User $user */
        $user = $request->user();
        $subject = Subject::where('code', $code)->firstOrFail();
        abort_unless((int) $subject->instructor_id === (int) $user->id || $user->canMutateAsAdmin(), 403);

        return $subject;
    }

    private function refuse(string $message): JsonResponse
    {
        return response()->json(['success' => false, 'message' => $message], 422, self::NO_STORE);
    }
}
