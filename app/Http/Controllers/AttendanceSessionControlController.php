<?php

namespace App\Http\Controllers;

use App\Events\AttendanceSessionChanged;
use App\Http\Requests\ExtendAttendanceSessionRequest;
use App\Models\Attendance;
use App\Models\AttendanceSession;
use App\Services\AttendanceWindow;
use App\Services\FeatureFlagService;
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

    public function release(Request $request, AttendanceSession $session)
    {
        $teacher = $request->user();
        abort_unless($teacher && $teacher->isTeacher() && $teacher->isActive()
            && (int) $session->subject?->instructor_id === (int) $teacher->id, 403);

        $data = $request->validate([
            'scope' => 'required|in:student,checked_in',
            'attendance_id' => 'required_if:scope,student|prohibited_unless:scope,student|integer|min:1',
        ]);

        $released = DB::transaction(function () use ($teacher, $session, $data) {
            // Serialize with new check-ins and GPS pings. Only existing check-ins are released.
            $locked = AttendanceSession::whereKey($session->id)->lockForUpdate()->firstOrFail();
            if (!$locked->isSessionActive()) {
                throw ValidationException::withMessages(['session' => 'Attendance session has ended.']);
            }
            if ($locked->getAllowedRadius() <= 0 || !app(FeatureFlagService::class)->enabled('feature.gps_verification')) {
                throw ValidationException::withMessages(['session' => 'Location checks are already off.']);
            }

            $rows = $locked->attendances()
                ->when($data['scope'] === 'student', fn ($query) => $query->whereKey($data['attendance_id']))
                ->whereIn('status', ['Present', 'Late'])
                ->orderBy('id')->lockForUpdate()->get()
                ->filter(fn (Attendance $row) => $row->canReleaseFromPresence());

            if ($rows->isEmpty()) {
                if ($data['scope'] === 'student') {
                    throw ValidationException::withMessages(['attendance_id' => 'This check-in is no longer being monitored. Refresh the roster.']);
                }
                return 0;
            }

            $count = $locked->attendances()->whereKey($rows->modelKeys())->update([
                'monitoring_status' => 'completed',
                'outside_since' => null,
                'consecutive_outside_count' => 0,
            ]);

            activity('attendance-session')->causedBy($teacher)->performedOn($locked)
                ->withProperties(['scope' => $data['scope'], 'attendance_ids' => $rows->modelKeys()])
                ->log('students_released');

            return $count;
        }, 3);

        return response()->json(['success' => true, 'released_count' => $released])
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

            // Extra time is only there when the class itself was given a later end time.
            $period = $locked->subject ? app(AttendanceWindow::class)->forSubject($locked->subject) : null;
            if (!$period?->isOpen() || $locked->session_ends_at->gte($period->end)) {
                throw ValidationException::withMessages([
                    'minutes' => $period?->isOpen()
                        ? 'Attendance ends with the class at ' . $period->end->format('g:i A') . '.'
                        : ($period?->fullMessage() ?? 'Class subject not found.'),
                ]);
            }
            $newEnd = $newEnd->min($period->end);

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
