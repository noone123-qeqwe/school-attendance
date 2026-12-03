<?php

namespace App\Http\Controllers;

use App\Models\Attendance;
use App\Models\ExcuseSubmission;
use App\Models\Notification;
use App\Models\Subject;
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
            return view('parent.guest-excuse-result', [
                'status' => 'info',
                'attendance' => $attendance,
                'excuse' => $existing,
                'message' => 'An excuse letter has already been submitted for this attendance record.'
            ]);
        }

        return view('parent.guest-excuse', compact('attendance'));
    }

    public function storeExcuse(Request $request, Attendance $attendance)
    {
        $attendance->loadMissing(['user.parents', 'subject.instructorUser']);

        if (!in_array($attendance->status, ['Absent', 'Late'], true)
            || $attendance->date->isAfter(now('Asia/Manila')->endOfDay())) {
            abort(422, 'An excuse can only be submitted for a recorded absence or late arrival.');
        }

        // Fast pre-check before validating/storing attachment
        $existing = ExcuseSubmission::where('attendance_id', $attendance->id)->first();
        if ($existing) {
            return view('parent.guest-excuse-result', [
                'status' => 'info',
                'attendance' => $attendance,
                'excuse' => $existing,
                'message' => 'An excuse letter has already been submitted for this attendance record.'
            ]);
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

        $fullReason = $category ? "[{$category}] " . Str::limit($rawReason, 200) : Str::limit($rawReason, 250);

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
                $existingLocked = ExcuseSubmission::where('attendance_id', $attendance->id)
                    ->lockForUpdate()
                    ->first();

                if ($existingLocked) {
                    return ['created' => false, 'excuse' => $existingLocked];
                }

                $excuse = ExcuseSubmission::create([
                    'attendance_id' => $attendance->id,
                    'user_id' => $attendance->user_id,
                    'reason' => $fullReason,
                    'description' => $description,
                    'attachments' => $filePath ? [$filePath] : null,
                    'status' => 'pending',
                ]);

                return ['created' => true, 'excuse' => $excuse];
            });
        } catch (QueryException) {
            $cleanupFile($filePath);
            $existing = ExcuseSubmission::where('attendance_id', $attendance->id)->first();
            return view('parent.guest-excuse-result', [
                'status' => 'info',
                'attendance' => $attendance,
                'excuse' => $existing,
                'message' => 'An excuse letter has already been submitted for this attendance record.'
            ]);
        } catch (\Throwable $e) {
            $cleanupFile($filePath);
            throw $e;
        }

        if (!$result['created']) {
            $cleanupFile($filePath);
            return view('parent.guest-excuse-result', [
                'status' => 'info',
                'attendance' => $attendance,
                'excuse' => $result['excuse'],
                'message' => 'An excuse letter has already been submitted for this attendance record.'
            ]);
        }

        $excuse = $result['excuse'];

        // Notify the Instructor for this subject
        $subject = $attendance->subject ?? Subject::where('code', $attendance->subject_code)->first();
        $instructorId = $subject?->instructor_id;
        $studentName = $attendance->user->name ?? 'Student';
        $formattedDate = $attendance->date->format('M d, Y');

        if ($instructorId) {
            try {
                Notification::create([
                    'user_id' => $instructorId,
                    'sent_by' => $attendance->user_id,
                    'type' => 'excuse_submitted',
                    'subject_code' => $attendance->subject_code,
                    'message' => "Parent submitted an excuse letter for {$studentName} in {$attendance->subject_code} ({$formattedDate}).",
                    'is_read' => false,
                ]);
                SidebarComposer::forgetTeacherCache((int) $instructorId);
            } catch (\Throwable $e) {
                Log::warning('Failed notifying instructor of parent excuse: ' . $e->getMessage());
            }
        }

        // Notify linked parent user(s) if applicable
        if ($attendance->user && $attendance->user->parents->isNotEmpty()) {
            foreach ($attendance->user->parents as $parent) {
                try {
                    Notification::create([
                        'user_id' => $parent->id,
                        'sent_by' => null,
                        'type' => 'excuse_submitted',
                        'subject_code' => $attendance->subject_code,
                        'message' => "An excuse letter for {$studentName} in {$attendance->subject_code} was submitted and is pending teacher review.",
                        'is_read' => false,
                    ]);
                } catch (\Throwable $e) {
                    // Ignore notification error
                }
            }
        }

        return view('parent.guest-excuse-result', [
            'status' => 'success',
            'attendance' => $attendance,
            'excuse' => $excuse,
            'message' => 'Your excuse letter has been successfully submitted and is pending teacher review.'
        ]);
    }
}

