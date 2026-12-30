<?php

namespace App\Services;

use App\Events\AttendanceSessionChanged;
use App\Exceptions\QrSessionException;
use App\Models\Attendance;
use App\Models\AttendanceSession;
use App\Models\ClassStudentAssistant;
use App\Models\Notification;
use App\Models\Subject;
use App\Models\User;
use App\View\Composers\SidebarComposer;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Spatie\Activitylog\Models\Activity;

/**
 * Lets a student assistant open a class while the teacher is away. The assistant is a student too, so
 * the room and the time always come from what the teacher and the school saved, never from the assistant.
 */
final class AssistantSessionService
{
    public const LEAVE_REQUEST = 'assistant_leave_request';

    public function __construct(
        private readonly AttendanceWindow $window,
        private readonly QrSessionService $sessions,
        private readonly ClassLocationService $places,
        private readonly FeatureFlagService $features,
    ) {}

    /** Why this class cannot be started by an assistant now, or null when it can. */
    public function refusal(Subject $subject): ?string
    {
        $period = $this->window->forSubject($subject);
        if (!$period->isOpen()) {
            return $period->fullMessage();
        }
        if (!$subject->instructor_id) {
            return 'This class has no teacher yet.';
        }
        if ($this->teacherEnded($subject)) {
            return 'Your teacher already ended this class. Only your teacher can start it again.';
        }
        if ($this->radius() > 0 && !$this->places->startingPlace($subject)) {
            return 'No room location is saved for this class. Ask your teacher to set it on the Live QR page of this class.';
        }

        return null;
    }

    /** Starts the class, or returns the session that is already running. */
    public function start(Subject $subject, User $assistant): AttendanceSession
    {
        [$session, $started] = DB::transaction(function () use ($subject, $assistant): array {
            // The same lock as a teacher's start, so two people cannot end each other's new session.
            $subject = Subject::whereKey($subject->id)->lockForUpdate()->firstOrFail();
            abort_unless(ClassStudentAssistant::activeFor($subject, $assistant) !== null, 403);

            $running = AttendanceSession::where('subject_code', $subject->code)->where('active', true)->latest('id')->first();
            if ($running?->isSessionActive()) {
                return [$running, false];
            }
            if ($reason = $this->refusal($subject)) {
                throw ValidationException::withMessages(['session' => $reason]);
            }

            $radius = $this->radius();
            $room = $radius > 0 ? $this->places->startingPlace($subject) : null;
            try {
                return [$this->sessions->startSession((int) $subject->instructor_id, $subject->code, $room['latitude'] ?? null, $room['longitude'] ?? null, $radius, null, $room['other_room'] ?? false), true];
            } catch (QrSessionException $exception) {
                throw ValidationException::withMessages(['session' => $exception->getMessage()]);
            }
        }, 5);

        if ($started) {
            try {
                AttendanceSessionChanged::dispatch($session->id, (int) $session->created_by, $session->subject_code, 'started', $session->session_ends_at->timestamp, $assistant->id);
                app(AttendanceOpenAlert::class)->send($session);
            } catch (\Throwable $exception) {
                // The class can go on without the alerts.
                Log::warning('Assistant session alert failed', ['session_id' => $session->id, 'error' => $exception->getMessage()]);
            }
        }

        return $session;
    }

    /** Whether the assistant can ask to leave: only while their own location is still being checked. */
    public function ownCheckIn(AttendanceSession $session, User $assistant): ?Attendance
    {
        return $session->attendances()->where('user_id', $assistant->id)->latest('id')->first();
    }

    public function checksLocation(AttendanceSession $session): bool
    {
        return $session->getAllowedRadius() > 0 && $this->features->enabled('feature.gps_verification');
    }

    public function leaveRequested(AttendanceSession $session, User $assistant): bool
    {
        return $this->leaveRequests($session, $assistant)->exists();
    }

    public function mayLeave(AttendanceSession $session, User $assistant): bool
    {
        return (bool) ClassStudentAssistant::activeFor($session->subject, $assistant)?->mayLeaveToday();
    }

    /**
     * Leaves at once when the teacher allowed it for today, otherwise asks the teacher.
     *
     * @return bool whether the assistant may go now
     */
    public function leave(AttendanceSession $session, User $assistant): bool
    {
        if (!$this->mayLeave($session, $assistant)) {
            $this->requestLeave($session, $assistant);

            return false;
        }

        DB::transaction(function () use ($session, $assistant): void {
            // The same lock as a teacher's release, so a location check cannot undo it.
            $locked = AttendanceSession::whereKey($session->id)->lockForUpdate()->firstOrFail();
            $mine = $locked->attendances()->where('user_id', $assistant->id)->latest('id')->lockForUpdate()->first();
            if (!$locked->isSessionActive() || !$this->checksLocation($locked) || !$mine?->canReleaseFromPresence()) {
                throw ValidationException::withMessages(['leave' => 'Your location is not being checked now. Check in first, or ask your teacher.']);
            }
            $mine->update(['monitoring_status' => 'completed', 'outside_since' => null, 'consecutive_outside_count' => 0]);
            activity('attendance-session')->causedBy($assistant)->performedOn($locked)
                ->withProperties(['attendance_ids' => [$mine->id]])->log('assistant_left_early');
        }, 3);
        $this->tellTeacher($session, $assistant, 'assistant_left_early', "Student assistant {$assistant->name} left {$session->subject_code} early at " . now('Asia/Manila')->format('g:i A') . ', as you allowed. The class is still open.');

        return true;
    }

    /** Nothing changes until the teacher chooses Allow to Leave. */
    private function requestLeave(AttendanceSession $session, User $assistant): void
    {
        if (!$this->checksLocation($session) || !$this->ownCheckIn($session, $assistant)?->canReleaseFromPresence()) {
            throw ValidationException::withMessages(['leave' => 'Check in first. You can ask to leave while your location is being checked.']);
        }
        if ($this->leaveRequested($session, $assistant)) {
            return;
        }
        $this->tellTeacher($session, $assistant, self::LEAVE_REQUEST, "Student assistant {$assistant->name} asks to leave {$session->subject_code} early. To allow it, open the class and choose Allow to Leave beside their name.");
    }

    private function tellTeacher(AttendanceSession $session, User $assistant, string $type, string $message): void
    {
        $teacherId = (int) ($session->subject?->instructor_id ?: $session->created_by);
        Notification::create([
            'user_id' => $teacherId,
            'related_user_id' => $assistant->id,
            'sent_by' => $assistant->id,
            'type' => $type,
            'subject_code' => $session->subject_code,
            'message' => $message,
            'is_read' => false,
        ]);
        SidebarComposer::forgetTeacherCache($teacherId);
    }

    /** @return \Illuminate\Database\Eloquent\Builder<Notification> */
    private function leaveRequests(AttendanceSession $session, User $assistant): \Illuminate\Database\Eloquent\Builder
    {
        return Notification::where('type', self::LEAVE_REQUEST)
            ->where('sent_by', $assistant->id)
            ->where('subject_code', $session->subject_code)
            ->where('created_at', '>=', $session->created_at);
    }

    private function radius(): int
    {
        return $this->features->enabled('feature.gps_verification') ? LocationIntegrityService::defaultCampusRadius() : 0;
    }

    /** A class the teacher closed stays closed, so an assistant cannot reopen it for a late friend. */
    private function teacherEnded(Subject $subject): bool
    {
        $period = $this->window->forSubject($subject);
        $last = AttendanceSession::where('subject_code', $subject->code)->where('created_at', '>=', $period->start)->latest('id')->first();
        if (!$last) {
            return false;
        }
        $closed = Activity::where('subject_type', $last->getMorphClass())->where('subject_id', $last->id)
            ->where('description', 'attendance_session_closed')->latest('id')->first();

        return $closed !== null && !($closed->causer instanceof User && $closed->causer->isStudent());
    }
}
