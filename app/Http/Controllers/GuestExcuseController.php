<?php

namespace App\Http\Controllers;

use App\Models\Attendance;
use App\Models\ExcuseSubmission;
use App\Models\Notification;
use App\Models\Subject;
use App\Services\AnalyticsService;
use App\View\Composers\SidebarComposer;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class GuestExcuseController extends Controller
{
    public function showForm(Attendance $attendance)
    {
        $attendance->loadMissing(['user.parents', 'subject.instructorUser']);

        // Check if an excuse already exists
        $existing = ExcuseSubmission::where('attendance_id', $attendance->id)->first();
        if ($existing) {
            return response()->view('parent.guest-excuse-result', [
                'status' => 'info',
                'attendance' => $attendance,
                'excuse' => $existing,
                'message' => 'An excuse letter has already been submitted for this attendance record.'
            ])->header('Cache-Control', 'private, no-store, max-age=0');
        }

        if ((bool) $attendance->excused) {
            return response()->view('parent.guest-excuse-result', [
                'status' => 'info',
                'attendance' => $attendance,
                'excuse' => null,
                'message' => 'This attendance record has already been marked as excused.'
            ])->header('Cache-Control', 'private, no-store, max-age=0');
        }

        if (!in_array($attendance->status, ['Absent', 'Late'], true)
            || ($attendance->date && $attendance->date->isAfter(now('Asia/Manila')->endOfDay()))) {
            return response()->view('parent.guest-excuse-result', [
                'status' => 'info',
                'attendance' => $attendance,
                'excuse' => null,
                'message' => 'An excuse can only be submitted for a recorded absence or late arrival.'
            ])->header('Cache-Control', 'private, no-store, max-age=0');
        }

        return response()->view('parent.guest-excuse', compact('attendance'))
            ->header('Cache-Control', 'private, no-store, max-age=0');
    }

    public function storeExcuse(Request $request, Attendance $attendance)
    {
        $attendance->loadMissing(['user.parents', 'subject.instructorUser']);

        if (!in_array($attendance->status, ['Absent', 'Late'], true)
            || (bool) $attendance->excused
            || ($attendance->date && $attendance->date->isAfter(now('Asia/Manila')->endOfDay()))) {
            abort(422, 'An excuse can only be submitted for an unexcused recorded absence or late arrival.');
        }

        // Fast pre-check before validating/storing attachment
        $existing = ExcuseSubmission::where('attendance_id', $attendance->id)->first();
        if ($existing) {
            return response()->view('parent.guest-excuse-result', [
                'status' => 'info',
                'attendance' => $attendance,
                'excuse' => $existing,
                'message' => 'An excuse letter has already been submitted for this attendance record.'
            ])->header('Cache-Control', 'private, no-store, max-age=0');
        }

        $request->validate([
            'reason' => 'required|string|min:5|max:1000',
            'reason_category' => 'nullable|string|max:100',
            'parent_name' => 'nullable|string|max:100',
            'parent_phone' => 'nullable|string|max:30',
            'attachment' => 'nullable|file|mimes:jpeg,png,jpg,webp,pdf|max:5120', // Max 5MB
        ]);

        $filePath = null;
        if ($request->hasFile('attachment')) {
            $filePath = app(\App\Services\ExcuseAttachmentStorage::class)->store($request->file('attachment'));
        }

        $category = $request->input('reason_category');
        $rawReason = trim($request->input('reason'));
        $parentName = trim((string) $request->input('parent_name'));
        $parentPhone = trim((string) $request->input('parent_phone'));

        $fullReason = Str::limit($category ? "[{$category}] {$rawReason}" : $rawReason, 252, '...');

        $descParts = [];
        if (!empty($parentName)) {
            $descParts[] = "Submitted by Parent/Guardian: {$parentName}" . (!empty($parentPhone) ? " (Contact: {$parentPhone})" : "");
        }
        if (!empty($category)) {
            $descParts[] = "Category: {$category}";
        }
        $descParts[] = "Explanation:\n" . $rawReason;
        $description = implode("\n\n", $descParts);

        $cleanupFile = static function (?string $path): void {
            if ($path) {
                try {
                    Storage::disk(app(\App\Services\ExcuseAttachmentStorage::class)->diskName())->delete($path);
                } catch (\Throwable) {
                }
            }
        };

        try {
            $result = DB::transaction(function () use ($attendance, $fullReason, $description, $filePath) {
                $lockedAttendance = Attendance::whereKey($attendance->id)->lockForUpdate()->first();
                if (
                    !$lockedAttendance
                    || !in_array($lockedAttendance->status, ['Absent', 'Late'], true)
                    || (bool) $lockedAttendance->excused
                    || ($lockedAttendance->date && $lockedAttendance->date->isAfter(now('Asia/Manila')->endOfDay()))
                ) {
                    return ['created' => false, 'ineligible' => true, 'excuse' => null];
                }

                $existingLocked = ExcuseSubmission::where('attendance_id', $attendance->id)
                    ->lockForUpdate()
                    ->first();

                if ($existingLocked) {
                    return ['created' => false, 'ineligible' => false, 'excuse' => $existingLocked];
                }

                $excuse = ExcuseSubmission::create([
                    'attendance_id' => $attendance->id,
                    'user_id' => $attendance->user_id,
                    'reason' => $fullReason,
                    'description' => $description,
                    'attachments' => $filePath ? [$filePath] : null,
                    'status' => 'pending',
                ]);

                return ['created' => true, 'ineligible' => false, 'excuse' => $excuse];
            });
        } catch (QueryException $e) {
            $cleanupFile($filePath);
            $sqlState = (string) ($e->errorInfo[0] ?? $e->getCode());
            $existing = in_array($sqlState, ['23000', '23505'], true)
                ? ExcuseSubmission::where('attendance_id', $attendance->id)->first()
                : null;
            if ($existing) {
                return response()->view('parent.guest-excuse-result', [
                    'status' => 'info',
                    'attendance' => $attendance,
                    'excuse' => $existing,
                    'message' => 'An excuse letter has already been submitted for this attendance record.'
                ])->header('Cache-Control', 'private, no-store, max-age=0');
            }
            throw $e;
        } catch (\Throwable $e) {
            $cleanupFile($filePath);
            throw $e;
        }

        if (!empty($result['ineligible'])) {
            $cleanupFile($filePath);
            abort(422, 'An excuse can only be submitted for an unexcused recorded absence or late arrival.');
        }

        if (!$result['created']) {
            $cleanupFile($filePath);
            return response()->view('parent.guest-excuse-result', [
                'status' => 'info',
                'attendance' => $attendance,
                'excuse' => $result['excuse'],
                'message' => 'An excuse letter has already been submitted for this attendance record.'
            ])->header('Cache-Control', 'private, no-store, max-age=0');
        }

        $excuse = $result['excuse'];

        // Notify the Instructor for this subject
        $subject = $attendance->subject ?? Subject::where('code', $attendance->subject_code)->first();
        $instructorId = $subject?->instructor_id;
        $studentName = $attendance->user->name ?? 'Student';
        $formattedDate = $attendance->date ? $attendance->date->format('M d, Y') : 'N/A';

        if ($instructorId) {
            try {
                Notification::create([
                    'user_id' => $instructorId,
                    'related_user_id' => $attendance->user_id,
                    'sent_by' => $attendance->user_id,
                    'type' => 'excuse_submitted',
                    'subject_code' => $attendance->subject_code,
                    'message' => "Parent submitted an excuse letter for {$studentName} in {$attendance->subject_code} ({$formattedDate}).",
                    'is_read' => false,
                ]);
                SidebarComposer::forgetTeacherCache((int) $instructorId);
                AnalyticsService::forgetTeacherDashboardCache((int) $instructorId, $attendance->date?->toDateString());
            } catch (\Throwable $e) {
                Log::warning('Failed notifying instructor of parent excuse: ' . $e->getMessage());
            }
        }

        SidebarComposer::forgetStudentCache((int) $attendance->user_id);

        // Notify active linked parent user(s) who have not opted out of in-app notifications
        if ($attendance->user && $attendance->user->parents->isNotEmpty()) {
            foreach ($attendance->user->parents as $parent) {
                if (!$parent->isActive()) {
                    continue;
                }
                $prefs = is_array($parent->notification_preferences) ? $parent->notification_preferences : [];
                if (($prefs['push_notifications'] ?? $prefs['in_app'] ?? true) === false) {
                    continue;
                }
                try {
                    Notification::create([
                        'user_id' => $parent->id,
                        'related_user_id' => $attendance->user_id,
                        'sent_by' => null,
                        'type' => 'excuse_submitted',
                        'subject_code' => $attendance->subject_code,
                        'message' => "An excuse letter for {$studentName} in {$attendance->subject_code} was submitted and is pending teacher review.",
                        'is_read' => false,
                    ]);
                    SidebarComposer::forgetParentCache((int) $parent->id);
                } catch (\Throwable $e) {
                    // Ignore notification error
                }
            }
        }

        return response()->view('parent.guest-excuse-result', [
            'status' => 'success',
            'attendance' => $attendance,
            'excuse' => $excuse,
            'message' => 'Your excuse letter has been successfully submitted and is pending teacher review.'
        ])->header('Cache-Control', 'private, no-store, max-age=0');
    }
}

