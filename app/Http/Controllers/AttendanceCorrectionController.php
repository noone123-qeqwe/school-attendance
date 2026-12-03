<?php

namespace App\Http\Controllers;

use App\Models\AttendanceCorrection;
use App\Models\Attendance;
use App\Models\Notification;
use App\View\Composers\SidebarComposer;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class AttendanceCorrectionController extends Controller
{
    /**
     * Submit a correction request (Student)
     */
    public function store(Request $request)
    {
        $request->validate([
            'attendance_id' => 'required|exists:attendances,id',
            'reason' => 'required|string|max:500',
        ]);

        $student = Auth::user();

        $result = DB::transaction(function () use ($request, $student) {
            $attendance = Attendance::with('subject')->whereKey($request->attendance_id)->lockForUpdate()->firstOrFail();

            if ((int) $attendance->user_id !== (int) $student->id) {
                abort(403, 'Unauthorized');
            }

            $existing = AttendanceCorrection::where('attendance_id', $attendance->id)
                ->where('status', 'pending')
                ->exists();

            if ($existing) {
                return ['duplicate' => true, 'attendance' => $attendance];
            }

            $correction = AttendanceCorrection::create([
                'attendance_id' => $attendance->id,
                'student_id' => $student->id,
                'reason' => $request->reason,
                'status' => 'pending',
            ]);

            return ['duplicate' => false, 'attendance' => $attendance, 'correction' => $correction];
        }, 3);

        if ($result['duplicate']) {
            if ($request->expectsJson() || $request->ajax()) {
                return response()->json(['success' => false, 'message' => 'A correction request is already pending for this attendance record.'], 422);
            }
            return back()->with('error', 'A correction request is already pending for this attendance record.');
        }

        /** @var Attendance $attendance */
        $attendance = $result['attendance'];
        $instructorId = $attendance->subject?->instructor_id;
        if ($instructorId) {
            $dateLabel = $attendance->date ? \Carbon\Carbon::parse($attendance->date)->format('M j, Y') : 'recent session';
            Notification::create([
                'user_id' => $instructorId,
                'related_user_id' => $student->id,
                'sent_by' => $student->id,
                'subject_code' => $attendance->subject_code,
                'type' => 'correction_submitted',
                'message' => "{$student->name} requested an attendance correction for {$attendance->subject_code} ({$dateLabel}).",
                'is_read' => false,
            ]);
            SidebarComposer::forgetTeacherCache((int) $instructorId);
        }
        SidebarComposer::forgetStudentCache((int) $student->id);

        if ($request->expectsJson() || $request->ajax()) {
            return response()->json(['success' => true, 'message' => 'Correction request submitted successfully.']);
        }

        return back()->with('success', 'Correction request submitted successfully. Your teacher or admin will review it.');
    }

    /**
     * Review a correction request (Teacher)
     */
    public function update(Request $request, AttendanceCorrection $correction)
    {
        $request->validate([
            'action' => 'required|in:approve,reject',
            'target_status' => 'nullable|in:Present,Late,Excused',
            'notes' => 'nullable|string|max:500',
        ]);

        $teacher = Auth::user();
        $attendance = $correction->attendance;
        $subject = $attendance?->subject;

        if (!$subject || (int) $subject->instructor_id !== (int) $teacher->id) {
            abort(403, 'Unauthorized');
        }

        if ($correction->status !== 'pending') {
            if ($request->expectsJson() || $request->ajax()) {
                return response()->json(['success' => false, 'message' => 'Request has already been processed.'], 422);
            }
            return back()->with('error', 'Request has already been processed.');
        }

        if ($request->action === 'approve') {
            $correction->update([
                'status' => 'approved',
                'teacher_notes' => $request->notes,
            ]);

            $targetStatus = $request->input('target_status', 'Present');
            $oldStatus = $attendance->status . ($attendance->excused ? ' (Excused)' : '');
            $isExcused = $targetStatus === 'Excused';
            $actualStatus = $isExcused ? 'Absent' : $targetStatus;

            $attendance->update([
                'status' => $actualStatus,
                'excused' => $isExcused,
                'excuse_note' => $correction->reason,
            ]);
            
            activity()
                ->performedOn($attendance)
                ->causedBy($teacher)
                ->withProperties(['reason' => 'Correction Approved: ' . $correction->reason, 'old_status' => $oldStatus, 'new_status' => $targetStatus])
                ->log("Attendance corrected to {$targetStatus}. Reviewer notes: {$request->notes}");

        } else {
            $correction->update([
                'status' => 'rejected',
                'teacher_notes' => $request->notes,
            ]);
        }

        SidebarComposer::forgetTeacherCache((int) $teacher->id);
        if ($attendance?->user_id) {
            SidebarComposer::forgetStudentCache((int) $attendance->user_id);
        }

        if ($request->expectsJson() || $request->ajax()) {
            return response()->json(['success' => true, 'message' => 'Correction request ' . $request->action . 'd.']);
        }

        return back()->with('success', 'Correction request ' . $request->action . 'd.');
    }
}
