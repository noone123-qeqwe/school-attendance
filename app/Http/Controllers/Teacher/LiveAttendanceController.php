<?php

namespace App\Http\Controllers\Teacher;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\Subject;
use App\Models\AttendanceSession;
use App\Models\Attendance;
use Carbon\Carbon;

class LiveAttendanceController extends Controller
{
    /**
     * Display the live attendance screen for an active session.
     */
    public function show(Subject $subject)
    {
        $teacher = auth()->user();
        abort_unless($teacher && ($teacher->isAdmin() || (int) $subject->instructor_id === (int) $teacher->id), 403);

        // Get the active session if one exists
        $session = AttendanceSession::where('subject_code', $subject->code)
            ->where('active', true)
            ->where('session_ends_at', '>', now())
            ->latest('id')
            ->first();

        if (!$session) {
            return redirect()->route('teacher.dashboard')->with('error', 'No active attendance session found for this subject.');
        }

        return redirect()->route('teacher.qr', $subject->code);
    }

    /**
     * Manual override: Mark a student as present, late, or absent.
     */
    public function override(Request $request, Subject $subject, AttendanceSession $session)
    {
        $teacher = $request->user();
        abort_unless(
            $teacher
                && ($teacher->isAdmin() || (int) $subject->instructor_id === (int) $teacher->id)
                && strcasecmp((string) $session->subject_code, (string) $subject->code) === 0,
            403
        );

        $request->validate([
            'student_id' => 'required|exists:users,id',
            'status'     => 'required|in:present,late,absent'
        ]);

        // Ensure student is enrolled
        $student = $subject->getAllStudents()->firstWhere('id', (int) $request->student_id);
        if (!$student) {
            return back()->with('error', 'Student is not enrolled in this subject.');
        }

        $normalizedStatus = ucfirst(strtolower($request->status));
        $nowManila = now('Asia/Manila');

        // Update or create the attendance record safely
        Attendance::updateOrCreateRecord(
            [
                'user_id' => $student->id,
                'subject_id' => $subject->id,
                'subject_code' => $subject->code,
                'date' => $session->created_at->copy()->timezone('Asia/Manila')->toDateString(),
            ],
            [
                'session_id' => $session->id,
                'subject_name' => $subject->name,
                'class' => $subject->section ?? $student->section ?? 'Regular',
                'academic_year_id' => \App\Models\AcademicYear::currentId(),
                'status' => $normalizedStatus,
                'excused' => false,
                'excuse_note' => null,
                'time_in' => in_array($normalizedStatus, ['Present', 'Late'], true) ? $nowManila->format('H:i:s') : null,
                'method' => 'manual',
            ]
        );

        \App\View\Composers\SidebarComposer::forgetStudentCache((int) $student->id);
        \App\Services\AnalyticsService::forgetTeacherDashboardCache((int) ($subject->instructor_id ?: $teacher->id));

        return back()->with('success', 'Attendance status overridden manually.');
    }
}
