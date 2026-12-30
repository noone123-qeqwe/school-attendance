<?php

namespace App\Http\Controllers;

use App\Models\Attendance;
use App\Models\AttendanceSession;
use App\Models\ClassStudentAssistant;
use App\Models\StudentAssistantAttendanceReport;
use App\Models\Subject;
use App\Services\AssistantSessionService;
use App\Services\AttendanceQrTokenService;
use App\Services\StudentAssistantAttendanceService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class StudentAssistantSessionController extends Controller
{
    public function index(Request $request, AssistantSessionService $classes)
    {
        abort_unless($request->user()->isStudent() && $request->user()->isActive(), 403);

        $assignments = ClassStudentAssistant::with('subject.schedules')
            ->where('student_id', $request->user()->id)
            ->whereNotNull('active_slot')->whereNull('revoked_at')
            ->where('starts_at', '<=', now())->where('expires_at', '>=', now())
            ->get()
            ->filter(fn ($assignment) => $assignment->isActive());

        $sessions = AttendanceSession::with('subject.schedules')
            ->whereIn('subject_code', $assignments->pluck('subject.code')->filter())
            ->where('active', true)->where('session_ends_at', '>', now())
            ->where('created_at', '>=', now('Asia/Manila')->subHours(18))
            ->orderByDesc('id')->get()
            ->filter(fn ($session) => $request->user()->can('viewAssistantQr', $session));

        $attendanceReports = StudentAssistantAttendanceReport::with(['student', 'session.subject'])
            ->where('submitted_by', $request->user()->id)
            ->where('created_at', '>=', now()->subDays(30))
            ->latest()->limit(20)->get();

        $refusals = $assignments->filter(fn ($assignment) => $assignment->subject !== null)
            ->mapWithKeys(fn ($assignment) => [$assignment->subject_id => $classes->refusal($assignment->subject)]);

        return view('student-assistant.index', compact('assignments', 'sessions', 'attendanceReports', 'refusals'));
    }

    public function start(Request $request, Subject $subject, AssistantSessionService $classes)
    {
        return redirect()->route('student-assistant.sessions.show', $classes->start($subject, $request->user()));
    }

    /** A phone cannot scan its own screen, so this opens the current code. Every check after the scan stays the same. */
    public function checkIn(Request $request, AttendanceSession $session, AttendanceQrTokenService $tokens)
    {
        $this->authorize('generateAssistantQr', $session);

        return redirect()->route('qr.scan', $tokens->tokenFor($tokens->issue($session, $request->user())));
    }

    public function end(Request $request, AttendanceSession $session, QrAttendanceController $qr)
    {
        $this->authorize('endAssistantSession', $session);

        return $qr->closeSession($session, $request->user());
    }

    public function leave(Request $request, AttendanceSession $session, AssistantSessionService $classes)
    {
        $this->authorize('viewAssistantQr', $session);

        return response()->json(['success' => true, 'left' => $classes->leave($session, $request->user())]);
    }

    public function show(Request $request, AttendanceSession $session, StudentAssistantAttendanceService $reports, AssistantSessionService $classes)
    {
        $this->authorize('viewAssistantQr', $session);
        $session->loadMissing('subject');

        $assistant = $request->user();
        $canSubmitAttendance = $assistant->can('submitAssistantAttendance', $session);
        $attendanceReportStudents = $canSubmitAttendance ? $reports->eligibleStudents($session, $assistant) : collect();
        $attendanceReports = StudentAssistantAttendanceReport::with('student')
            ->where('attendance_session_id', $session->id)
            ->where('submitted_by', $assistant->id)
            ->latest()->get();
        $showSubmissionFeedback = $attendanceReports->contains('id', $request->integer('submitted'));

        $canAskToLeave = $classes->checksLocation($session);
        $leaveRequested = $canAskToLeave && $classes->leaveRequested($session, $assistant);

        // On a phone, checking in comes first and the rest of the class waits below one button.
        $mustCheckIn = ! $showSubmissionFeedback && ! $request->session()->has('errors') && ! Attendance::where('user_id', $assistant->id)
            ->where('subject_code', $session->subject_code)
            ->where('date', $session->created_at->copy()->timezone('Asia/Manila')->toDateString())
            ->where('status', '!=', 'Absent')->exists();

        return view('student-assistant.session', compact(
            'mustCheckIn', 'canAskToLeave', 'leaveRequested', 'session', 'canSubmitAttendance', 'attendanceReportStudents', 'attendanceReports', 'showSubmissionFeedback'
        ));
    }

    public function clockIns(Request $request, AttendanceSession $session, QrAttendanceController $qr, AssistantSessionService $classes)
    {
        $this->authorize('viewAssistantQr', $session);

        return response()->json($qr->buildLiveClockInsPayload($session, false) + ['may_leave' => $classes->mayLeave($session, $request->user())], 200, [
            'Cache-Control' => 'private, no-store, max-age=0',
        ]);
    }

    public function submitAttendance(Request $request, AttendanceSession $session, StudentAssistantAttendanceService $reports)
    {
        $this->authorize('submitAssistantAttendance', $session);

        $data = $request->validate([
            'student_id' => ['required', 'integer'],
            'suggested_status' => ['required', Rule::in(StudentAssistantAttendanceReport::SUGGESTED_STATUSES)],
            'reason' => ['nullable', 'string', 'max:250'],
        ]);
        $report = $reports->submit($session, $request->user(), $data);

        return redirect()->to(route('student-assistant.sessions.show', [
            'session' => $session, 'submitted' => $report->id,
        ]) . '#assistant-submission-feedback');
    }
}
