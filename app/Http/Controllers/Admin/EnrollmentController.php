<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ClassStudentAssistant;
use App\Models\Subject;
use App\Models\User;
use App\Services\AnalyticsService;
use App\Services\MisImport\MisClassLists;
use App\Services\StudentAssistantAssignmentService;
use App\View\Composers\SidebarComposer;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class EnrollmentController extends Controller
{
    /**
     * Display a listing of students enrolled in a subject.
     */
    public function index(Subject $subject, MisClassLists $lists)
    {
        $subject->load('enrolledStudents');
        $misList = $lists->waiting($subject);
        // A class entered by hand also has every student whose profile fits it.
        $byProfile = $subject->isFromMis() ? 0 : $subject->getAllStudents()->whereNotIn('id', $subject->enrolledStudents->pluck('id'))->count();

        // Get all active, approved students not explicitly enrolled in this subject
        $availableStudents = User::where('role', 'student')
            ->where('is_active', true)
            ->where('student_registration_pending', false)
            ->whereNotIn('id', $subject->enrolledStudents->pluck('id'))
            ->orderBy('name')
            ->get();

        return view('admin.enrollments.index', compact('subject', 'availableStudents', 'misList', 'byProfile'));
    }

    /**
     * Store a newly created enrollment in storage.
     */
    public function store(Request $request, Subject $subject, MisClassLists $lists)
    {
        $validated = $request->validate([
            'student_id' => [
                'required',
                'integer',
                Rule::exists('users', 'id')->where(fn ($query) => $query
                    ->where('role', 'student')
                    ->where('is_active', true)
                    ->where('student_registration_pending', false)
                    ->whereNull('deleted_at')),
            ],
        ]);

        $student = User::where('role', 'student')
            ->where('is_active', true)
            ->where('student_registration_pending', false)
            ->findOrFail((int) $validated['student_id']);

        $inserted = DB::transaction(function () use ($subject, $student, $lists): int {
            $lockedSubject = Subject::whereKey($subject->id)->lockForUpdate()->firstOrFail();

            $rowsInserted = (int) DB::table('enrollments')->insertOrIgnore([
                'subject_id' => $lockedSubject->id,
                'user_id' => $student->id,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            if ($rowsInserted > 0) {
                $lists->setLeftOut($lockedSubject, $student, false, User::findOrFail(Auth::id()));
                activity('academic')
                    ->causedBy(Auth::user())
                    ->performedOn($lockedSubject)
                    ->withProperties(['student_id' => $student->id])
                    ->log("Enrolled student {$student->name} in {$lockedSubject->code}");
            }

            return $rowsInserted;
        });

        $this->flushEnrollmentCaches($subject, $student);

        if ($inserted === 0) {
            return back()->with('info', "Student {$student->name} is already enrolled in {$subject->code}.");
        }

        return back()->with('success', "Student {$student->name} successfully enrolled in {$subject->code}.");
    }

    /**
     * Remove the specified enrollment from storage.
     */
    public function destroy(Subject $subject, User $student, StudentAssistantAssignmentService $assistantService, MisClassLists $lists)
    {
        abort_unless($student->role === 'student', 404);

        DB::transaction(function () use ($subject, $student, $assistantService, $lists) {
            $lockedSubject = Subject::whereKey($subject->id)->lockForUpdate()->firstOrFail();
            $detached = $lockedSubject->enrolledStudents()->detach($student->id);

            // If the student is no longer on this subject's roster at all, revoke any active assistant assignment
            if (!$lockedSubject->hasStudent($student)) {
                $activeAssignments = ClassStudentAssistant::where('subject_id', $lockedSubject->id)
                    ->where('student_id', $student->id)
                    ->whereNotNull('active_slot')
                    ->whereNull('revoked_at')
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get();

                $actor = Auth::user();
                foreach ($activeAssignments as $assignment) {
                    if ($actor instanceof User) {
                        $assistantService->revokeForStudentLifecycle($lockedSubject, $actor, $assignment, 'unenrolled');
                    }
                }
            }

            if ($detached > 0) {
                $lists->setLeftOut($lockedSubject, $student, true, User::findOrFail(Auth::id()));
                activity('academic')
                    ->causedBy(Auth::user())
                    ->performedOn($lockedSubject)
                    ->withProperties(['student_id' => $student->id])
                    ->log("Removed student {$student->name} from {$lockedSubject->code}");
            }
        });

        $this->flushEnrollmentCaches($subject, $student);

        return back()->with('success', "Student {$student->name} removed from {$subject->code}.");
    }

    private function flushEnrollmentCaches(Subject $subject, User $student): void
    {
        Cache::forget("subject_roster_count:{$subject->id}");
        Cache::forget("student:assistant_codes:{$student->id}");
        SidebarComposer::forgetStudentCache((int) $student->id);
        \App\Services\StudentScheduleService::forget($student);

        if ($subject->instructor_id) {
            SidebarComposer::forgetTeacherCache((int) $subject->instructor_id);
            AnalyticsService::forgetTeacherDashboardCache((int) $subject->instructor_id);
        }
    }
}
