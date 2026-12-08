<?php

namespace App\Http\Controllers;

use App\Events\AttendanceSessionChanged;
use App\Http\Requests\ExtendAttendanceSessionRequest;
use App\Models\AttendanceSession;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Spatie\Activitylog\Models\Activity;

class AttendanceSessionControlController extends Controller
{
    public function timeline(Request $request, AttendanceSession $session)
    {
        $teacher = $request->user();
        abort_unless($teacher && $teacher->isTeacher() && $teacher->isActive()
            && (int) $session->subject?->instructor_id === (int) $teacher->id, 403);

        $events = Activity::with('causer')->where('subject_type', AttendanceSession::class)
            ->where('subject_id', $session->id)
            ->whereIn('log_name', ['attendance-qr', 'attendance-session'])
            ->latest('id')->limit(50)->get()->toBase()->map(fn (Activity $activity) => [
                'id' => $activity->id,
                'action' => $activity->description,
                'actor' => $activity->causer instanceof \App\Models\User
                    ? $activity->causer->name
                    : $activity->causer?->getAttribute('name'),
                'reason' => $activity->properties->get('reason'),
                'at' => $activity->created_at->toIso8601String(),
            ]);

        return response()->json(['events' => $events, 'updated_at' => now()->toIso8601String()])
            ->header('Cache-Control', 'private, no-store, max-age=0');
    }

    public function extend(ExtendAttendanceSessionRequest $request, AttendanceSession $session)
    {
        $minutes = (int) $request->integer('minutes');
        $session = DB::transaction(function () use ($session, $request, $minutes) {
            $locked = AttendanceSession::whereKey($session->id)->lockForUpdate()->firstOrFail();
            if (!$locked->isSessionActive()) {
                throw ValidationException::withMessages(['session' => 'Attendance session has ended.']);
            }

            $maxEnd = ($locked->created_at ?? now())->copy()->addHours(4);
            $newEnd = $locked->session_ends_at->copy()->addMinutes($minutes);
            if ($newEnd->greaterThan($maxEnd)) {
                throw ValidationException::withMessages([
                    'minutes' => 'A session cannot be extended more than 4 hours past its start time.',
                ]);
            }

            $locked->update([
                'session_ends_at' => $newEnd,
            ]);

            activity('attendance-session')
                ->causedBy($request->user())
                ->performedOn($locked)
                ->withProperties([
                    'minutes' => $minutes,
                    'session_ends_at' => $newEnd->toIso8601String(),
                    'reason' => "Extended by {$minutes} minute(s)",
                ])
                ->log('session_extended');

            return $locked;
        });

        try {
            AttendanceSessionChanged::dispatch(
                $session->id, $request->user()->id, $session->subject_code,
                'extended', $session->session_ends_at->timestamp
            );
        } catch (\Throwable $exception) {
            Log::warning('Attendance session extension broadcast failed', [
                'session_id' => $session->id, 'error' => $exception->getMessage(),
            ]);
        }

        return response()->json([
            'success' => true,
            'session_id' => $session->id,
            'session_end' => $session->session_ends_at->timestamp,
            'message' => 'Attendance session extended.',
        ])->header('Cache-Control', 'private, no-store, max-age=0');
    }
}
