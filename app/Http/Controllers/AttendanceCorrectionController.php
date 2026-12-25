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

            $todayStr = now('Asia/Manila')->toDateString();
            $attDateStr = $attendance->date ? \Carbon\Carbon::parse($attendance->date)->toDateString() : null;
            if ($attendance->status === 'Present'
                || (bool) $attendance->excused
                || $attendance->status === 'Excused'
                || ($attDateStr !== null && $attDateStr > $todayStr)) {
                return ['ineligible' => true, 'duplicate' => false, 'attendance' => $attendance];
            }

            $existing = AttendanceCorrection::where('attendance_id', $attendance->id)
                ->where('status', 'pending')
                ->exists();

            if ($existing) {
                return ['ineligible' => false, 'duplicate' => true, 'attendance' => $attendance];
            }

            $correction = AttendanceCorrection::create([
                'attendance_id' => $attendance->id,
                'student_id' => $student->id,
                'reason' => $request->reason,
                'status' => 'pending',
            ]);

            return ['ineligible' => false, 'duplicate' => false, 'attendance' => $attendance, 'correction' => $correction];
        }, 3);

        if (!empty($result['ineligible'])) {
            if ($request->expectsJson() || $request->ajax()) {
                return response()->json(['success' => false, 'message' => 'This attendance record is not eligible for a correction request.'], 422);
            }
            return back()->with('error', 'This attendance record is not eligible for a correction request.');
        }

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

        $outcome = DB::transaction(function () use ($request, $correction, $teacher) {
            $lockedCorrection = AttendanceCorrection::whereKey($correction->id)->lockForUpdate()->firstOrFail();
            $attendance = $lockedCorrection->attendance()->with('subject')->lockForUpdate()->first();
            $subject = $attendance?->subject;
            if (!$subject && $attendance && !empty($attendance->subject_code)) {
                $subject = \App\Models\Subject::where('code', $attendance->subject_code)
                    ->where('instructor_id', $teacher->id)
                    ->first();
            }

            if (!$subject || (int) $subject->instructor_id !== (int) $teacher->id) {
                abort(403, 'Unauthorized');
            }

            if ($lockedCorrection->status !== 'pending') {
                return ['already_processed' => true, 'attendance' => $attendance];
            }

            if ($request->action === 'approve') {
                $lockedCorrection->update([
                    'status' => 'approved',
                    'teacher_notes' => $request->notes,
                ]);

                $targetStatus = $request->filled('target_status') ? (string) $request->input('target_status') : 'Present';
                $oldStatus = $attendance->status . ($attendance->excused ? ' (Excused)' : '');
                $isExcused = $targetStatus === 'Excused';
                $actualStatus = $isExcused ? 'Absent' : $targetStatus;

                $updatePayload = [
                    'status' => $actualStatus,
                    'excused' => $isExcused,
                    'excuse_note' => $isExcused ? $lockedCorrection->reason : null,
                    'monitoring_status' => $isExcused ? 'inactive' : 'manual_verified',
                    'escaped_at' => null,
                    'outside_since' => null,
                    'consecutive_outside_count' => 0,
                ];
                if (in_array($actualStatus, ['Present', 'Late'], true) && empty($attendance->time_in)) {
                    $updatePayload['time_in'] = Attendance::manualTimeIn(null, $attendance->date);
                }
                $attendance->update($updatePayload);

                activity()
                    ->performedOn($attendance)
                    ->causedBy($teacher)
                    ->withProperties(['reason' => 'Correction Approved: ' . $lockedCorrection->reason, 'old_status' => $oldStatus, 'new_status' => $targetStatus])
                    ->log("Attendance corrected to {$targetStatus}. Reviewer notes: {$request->notes}");

                return ['already_processed' => false, 'attendance' => $attendance, 'target_status' => $targetStatus];
            }

            $lockedCorrection->update([
                'status' => 'rejected',
                'teacher_notes' => $request->notes,
            ]);

            return ['already_processed' => false, 'attendance' => $attendance, 'target_status' => null];
        }, 3);

        if ($outcome['already_processed']) {
            if ($request->expectsJson() || $request->ajax()) {
                return response()->json(['success' => false, 'message' => 'Request has already been processed.'], 422);
            }
            return back()->with('error', 'Request has already been processed.');
        }

        /** @var Attendance|null $attendance */
        $attendance = $outcome['attendance'];
        if ($attendance?->user_id) {
            $dateLabel = $attendance->date ? \Carbon\Carbon::parse($attendance->date)->format('M j, Y') : 'recent session';
            $notesSuffix = $request->filled('notes') ? ' Note: ' . $request->notes : '';
            $studentMsg = $request->action === 'approve'
                ? "Your attendance correction for {$attendance->subject_code} ({$dateLabel}) was approved ({$outcome['target_status']}).{$notesSuffix}"
                : "Your attendance correction for {$attendance->subject_code} ({$dateLabel}) was declined.{$notesSuffix}";

            Notification::create([
                'user_id' => $attendance->user_id,
                'sent_by' => $teacher->id,
                'subject_code' => $attendance->subject_code,
                'type' => $request->action === 'approve' ? 'correction_approved' : 'correction_rejected',
                'message' => $studentMsg,
                'is_read' => false,
            ]);
            SidebarComposer::forgetStudentCache((int) $attendance->user_id);
        }

        SidebarComposer::forgetTeacherCache((int) $teacher->id);
        \App\Services\AnalyticsService::forgetTeacherDashboardCache(
            (int) $teacher->id,
            $attendance?->date ? \Carbon\Carbon::parse($attendance->date)->toDateString() : null
        );

        if ($request->expectsJson() || $request->ajax()) {
            return response()->json(['success' => true, 'message' => 'Correction request ' . $request->action . 'd.'])
                ->header('Cache-Control', 'private, no-store');
        }

        return back()->with('success', 'Correction request ' . $request->action . 'd.');
    }
}
