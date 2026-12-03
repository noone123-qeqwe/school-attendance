<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Models\Attendance;
use App\Models\AttendanceSession;
use App\Models\Subject;
use App\Models\ClassSchedule;
use App\Models\Notification;
use App\Models\Holiday;
use App\Models\ExcuseSubmission;
use App\Events\NotificationSent;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Carbon\Carbon;
use Barryvdh\DomPDF\Facade\Pdf;
use App\Models\Warning;
use App\Services\AnalyticsService;
use App\Services\AttendanceReportService;
use App\Services\ClassScheduleLock;
use App\Services\SubjectRosterService;
use Maatwebsite\Excel\Facades\Excel;
use App\Exports\StudentsExport;
use App\Exports\AttendanceExport;

class TeacherController extends Controller
{
    // ─────────────────────────────────────────
    // TEACHER DASHBOARD
    // ─────────────────────────────────────────
    public function index(Request $request, AnalyticsService $analyticsService)
    {

        $teacher = Auth::user();
        
        // ── Holiday & Events Calendar Data ──
        $calYear = (int) $request->input('hcal_year', now()->year);
        $calMonth = (int) $request->input('hcal_month', now()->month);
        $hcalData = $analyticsService->getHolidayCalendarData($calYear, $calMonth);
        $hcalEventsMap = $hcalData['hcalEventsMap'];
        $hcalUpcoming = $hcalData['hcalUpcoming'];


        
        $data = $analyticsService->getTeacherDashboardData($request, $teacher);
        $data['calYear'] = $calYear;
        $data['calMonth'] = $calMonth;
        $data['hcalEventsMap'] = $hcalEventsMap;
        $data['hcalUpcoming'] = $hcalUpcoming;
        
        return view('teacher.dashboard', $data);
    }



    // ─────────────────────────────────────────
    // MY SUBJECTS
    // ─────────────────────────────────────────
    public function mySubjects(Request $request)
    {
        return redirect()->route('teacher.classroom.index');
    }

    public function createSubject()
    {
        return view('teacher.subjects.create');
    }

    public function storeSubject(Request $request)
    {
        $teacher = Auth::user();
        
        $request->validate([
            'code'       => 'required|string|unique:subjects,code',
            'name'       => 'required|string',
            'year_level' => 'required',
            'semester'   => 'required',
            'units'      => 'nullable|integer|min:1|max:6',
            'days'       => 'nullable|string',
            'start_time' => 'nullable|date_format:H:i',
            'end_time'   => 'nullable|date_format:H:i',
            'section'    => 'nullable|string',
        ]);

        $subject = Subject::create(array_merge($request->only([
            'code', 'name', 'year_level', 'semester', 'units', 'section'
        ]), [
            'instructor_id' => $teacher->id
        ]));

        $this->saveSubjectSchedules($subject, $request);

        return redirect()->route('teacher.classroom.index')->with('success', 'Subject added successfully.');
    }

    public function storeAnnouncement(Request $request)
    {
        $teacher = Auth::user();
        
        $request->validate([
            'title' => 'required|string|max:255',
            'content' => 'required|string',
            'target_id' => 'required|exists:subjects,id',
            'scheduled_for' => 'nullable|date',
        ]);

        // Verify teacher owns the subject
        $subject = Subject::where('id', $request->target_id)->where('instructor_id', $teacher->id)->firstOrFail();

        \App\Models\Announcement::create([
            'title' => $request->title,
            'content' => $request->content,
            'target_audience' => 'Subject',
            'target_id' => $subject->id,
            'author_id' => $teacher->id,
            'scheduled_for' => $request->scheduled_for,
        ]);

        return redirect()->back()->with('success', 'Announcement posted successfully.');
    }

    public function editSubject(Subject $subject)
    {
        $teacher = Auth::user();
        
        // Verify teacher owns this subject
        if ($subject->instructor_id !== $teacher->id) {
            abort(403, 'Unauthorized access to this subject.');
        }

        $subject->load('schedules');
        $hasClassSchedules = ClassSchedule::where('subject_id', $subject->id)->exists();
        return view('teacher.subjects.edit', compact('subject', 'hasClassSchedules'));
    }

    public function updateSubject(Request $request, Subject $subject)
    {
        $teacher = Auth::user();
        
        // Verify teacher owns this subject
        if ($subject->instructor_id !== $teacher->id) {
            abort(403, 'Unauthorized access to this subject.');
        }

        $request->merge([
            'start_time' => $request->start_time ?: null,
            'end_time'   => $request->end_time ?: null,
        ]);

        $request->validate([
            'code'       => 'required|string|unique:subjects,code,'.$subject->id,
            'name'       => 'required|string',
            'year_level' => 'required',
            'semester'   => 'required',
            'units'      => 'nullable|integer|min:1|max:6',
            'days'       => 'nullable|string',
            'start_time' => 'nullable|date_format:H:i',
            'end_time'   => 'nullable|date_format:H:i',
            'section'    => 'nullable|string',
        ]);

        DB::transaction(function () use ($request, $subject, $teacher) {
            ClassScheduleLock::acquire();
            $subject = Subject::findOrFail($subject->id);
            abort_unless((int) $subject->instructor_id === (int) $teacher->id, 403);

            $data = $request->only(['code', 'name', 'year_level', 'semester', 'units', 'section']);
            $hasClassSchedules = ClassSchedule::where('subject_id', $subject->id)->exists();
            if ($hasClassSchedules) {
                foreach (['code', 'year_level', 'semester', 'section'] as $field) {
                    if (array_key_exists($field, $data) && (string) ($data[$field] ?? '') !== (string) ($subject->{$field} ?? '')) {
                        throw ValidationException::withMessages([
                            $field => 'Remove or update this subject\'s class schedules before changing its code or cohort.',
                        ]);
                    }
                }
            }

            if (($data['code'] ?? $subject->code) !== $subject->code
                && Attendance::where(function ($query) use ($subject) {
                    $query->where('subject_id', $subject->id)->orWhere('subject_code', $subject->code);
                })->exists()) {
                throw ValidationException::withMessages(['code' => 'A subject with attendance records cannot change its code.']);
            }

            $subject->update($data);
            if (!$hasClassSchedules) {
                $this->saveSubjectSchedules($subject, $request);
            }
        }, 3);

        return redirect()->route('teacher.classroom.index')->with('success', 'Subject updated successfully.');
    }

    public function destroySubject(Subject $subject)
    {
        $teacher = Auth::user();
        
        // Verify teacher owns this subject
        if ($subject->instructor_id !== $teacher->id) {
            abort(403, 'Unauthorized access to this subject.');
        }

        $subject->delete();
        return redirect()->route('teacher.classroom.index')->with('success', 'Subject deleted successfully.');
    }

    public function storeMaterial(Request $request, $subjectCode)
    {
        $teacher = Auth::user();
        $subject = Subject::where('code', $subjectCode)
            ->where('instructor_id', $teacher->id)
            ->firstOrFail();

        $request->validate([
            'title' => 'required|string|max:255',
            'description' => 'nullable|string|max:1000',
            'file' => 'required|file|mimes:pdf,doc,docx,ppt,pptx,xls,xlsx,txt,zip,rar,jpeg,png,jpg|max:10240', // Max 10MB
        ]);

        $file = $request->file('file');
        $originalName = strip_tags(basename($file->getClientOriginalName()));
        $fileSize = $file->getSize();
        
        // Convert to KB/MB
        if ($fileSize > 1048576) {
            $formattedSize = round($fileSize / 1048576, 2) . ' MB';
        } else {
            $formattedSize = round($fileSize / 1024, 2) . ' KB';
        }

        $path = $file->store('materials/' . $subjectCode, 'public');

        $subject->materials()->create([
            'title' => $request->title,
            'description' => $request->description,
            'file_path' => $path,
            'file_type' => strtolower($file->getClientOriginalExtension()),
            'original_filename' => $originalName,
            'file_size' => $formattedSize,
        ]);

        return redirect()->back()->with('success', 'Material uploaded successfully.');
    }

    public function destroyMaterial(Request $request, $subjectCode, \App\Models\SubjectMaterial $material)
    {
        $teacher = Auth::user();
        $subject = Subject::where('code', $subjectCode)
            ->where('instructor_id', $teacher->id)
            ->firstOrFail();

        if ($material->subject_id !== $subject->id) {
            abort(403, 'Unauthorized access.');
        }

        \Illuminate\Support\Facades\Storage::disk('public')->delete($material->file_path);
        $material->delete();

        return redirect()->back()->with('success', 'Material deleted successfully.');
    }

    private function saveSubjectSchedules(Subject $subject, Request $request)
    {
        if ($request->has('days') || $request->has('start_time') || $request->has('end_time')) {
            // Clear existing schedules
            $subject->schedules()->delete();

            if ($request->filled('days') && $request->filled('start_time') && $request->filled('end_time')) {
                $daysString = strtoupper($request->days);
                $dayMap = [
                    'M' => 'Monday', 'T' => 'Tuesday', 'W' => 'Wednesday', 
                    'TH' => 'Thursday', 'F' => 'Friday', 'S' => 'Saturday'
                ];

                $days = [];
                // Handle special cases like "TH" first
                if (strpos($daysString, 'TH') !== false) {
                    $days[] = 'Thursday';
                    $daysString = str_replace('TH', '', $daysString);
                }
                
                // Handle remaining single characters
                for ($i = 0; $i < strlen($daysString); $i++) {
                    $char = $daysString[$i];
                    if (isset($dayMap[$char])) {
                        $days[] = $dayMap[$char];
                    }
                }

                foreach (array_unique($days) as $day) {
                    $subject->schedules()->create([
                        'day' => $day,
                        'start_time' => $request->start_time,
                        'end_time' => $request->end_time,
                    ]);
                }
            }
        }
    }

    public function subjectStudents($subjectCode)
    {
        $teacher = Auth::user();
        $subject = Subject::where('code', $subjectCode)
            ->where('instructor_id', $teacher->id)
            ->firstOrFail();

        // Get students enrolled in this subject
        $students = $subject->getAllStudents();
        $students->load(['attendances' => function($q) use ($subjectCode) {
            $q->where('subject_code', $subjectCode);
        }]);
        $students = $students->sortBy('name');

        return view('teacher.subject-students', compact('subject', 'students'));
    }

    // ─────────────────────────────────────────
    // ATTENDANCE MANAGEMENT
    // ─────────────────────────────────────────

    /**
     * Validate any class filter parameters against subjects assigned to the authenticated teacher.
     *
     * @return array{0: \Illuminate\Database\Eloquent\Collection<int, Subject>, 1: list<string>, 2: ?Subject}
     */
    private function authorizeAttendanceFilters(Request $request, User $teacher): array
    {
        $teacherSubjects = $teacher->subjects()->get();
        $subjectCodes = $teacherSubjects->pluck('code')->all();

        $ownedById = null;
        if ($request->filled('subject_id')) {
            $ownedById = $teacherSubjects->firstWhere('id', $request->integer('subject_id'));
            abort_unless($ownedById, 403, 'Unauthorized access to this class.');
        }

        $requestedCode = $request->filled('subject')
            ? (string) $request->input('subject')
            : ($request->filled('subject_code') ? (string) $request->input('subject_code') : null);

        $ownedByCode = null;
        if ($requestedCode !== null && $requestedCode !== '') {
            abort_unless(in_array($requestedCode, $subjectCodes, true), 403, 'Unauthorized access to this class.');
            $ownedByCode = $teacherSubjects->firstWhere('code', $requestedCode);
        }

        if ($ownedById && $ownedByCode && $ownedById->id !== $ownedByCode->id) {
            abort(403, 'Unauthorized access to this class.');
        }

        return [$teacherSubjects, $subjectCodes, $ownedById ?? $ownedByCode];
    }

    private function teacherOwnsAttendance(Attendance $attendance, User $teacher): bool
    {
        if ($attendance->subject_id) {
            return Subject::whereKey($attendance->subject_id)
                ->where('instructor_id', $teacher->id)
                ->exists();
        }

        return Subject::where('code', $attendance->subject_code)
            ->where('instructor_id', $teacher->id)
            ->exists();
    }

    public function attendance(Request $request)
    {
        [, , $scopedSubject] = $this->authorizeAttendanceFilters($request, $request->user());

        if ($scopedSubject) {
            return redirect()->route('teacher.classroom.show', array_merge(
                ['subjectCode' => $scopedSubject->code, 'tab' => 'records'],
                $request->only(['date', 'date_from', 'date_to', 'status', 'student_id', 'student_name', 'session_id'])
            ));
        }

        return redirect()->route('teacher.classroom.index', ['task' => 'records']);
    }

    public function excuseAttendance(Request $request, Attendance $attendance)
    {
        $teacher = Auth::user();

        if (!$this->teacherOwnsAttendance($attendance, $teacher)) {
            abort(403, 'Unauthorized access to this attendance record.');
        }

        $attendance->update([
            'excused' => true,
            'excuse_note' => $request->excuse_note
        ]);

        return back()->with('success', 'Attendance marked as excused.');
    }

    public function exportAttendancePdf(Request $request, AttendanceReportService $reportService)
    {
        $teacher = $request->user();
        [$teacherSubjects, $subjectCodes, $scopedSubject] = $this->authorizeAttendanceFilters($request, $teacher);
        $query = $reportService->recordsQuery($request->query(), $subjectCodes);

        $attendanceRecords = $query->get();
        $filters = $request->only(['date', 'date_from', 'date_to', 'status', 'subject', 'subject_id', 'student_id', 'student_name', 'session_id']);

        $options = [
            'isRemoteEnabled' => true,
            'dpi' => 150,
            'isHtml5ParserEnabled' => true,
        ];

        $pdf = Pdf::setOptions($options)
            ->setPaper('a4', 'portrait')
            ->loadView('teacher.attendance.pdf', compact('attendanceRecords', 'filters', 'teacher', 'teacherSubjects', 'scopedSubject'));

        $prefix = $scopedSubject ? strtolower($scopedSubject->code) . '-' : 'teacher-';
        $filename = $prefix . 'attendance-records-' . now()->format('Y-m-d-H-i-s') . '.pdf';
        return $pdf->download($filename);
    }

    public function previewAttendancePdf(Request $request, AttendanceReportService $reportService)
    {
        $teacher = $request->user();
        [$teacherSubjects, $subjectCodes, $scopedSubject] = $this->authorizeAttendanceFilters($request, $teacher);
        $query = $reportService->recordsQuery($request->query(), $subjectCodes);

        $attendanceRecords = $query->get();
        $filters = $request->only(['date', 'date_from', 'date_to', 'status', 'subject', 'subject_id', 'student_id', 'student_name', 'session_id']);

        return view('teacher.attendance.preview', compact('attendanceRecords', 'filters', 'teacher', 'teacherSubjects', 'scopedSubject'));
    }

    public function overrideAttendance(Request $request, Attendance $attendance)
    {
        $teacher = Auth::user();

        $request->validate([
            'status' => 'required|in:Present,Late,Absent,Excused',
            'reason' => 'nullable|string|max:255',
            'excuse_note' => 'nullable|string|max:255',
        ]);

        $reason = $request->reason ?: 'Manual override by instructor';

        if (!$this->teacherOwnsAttendance($attendance, $teacher)) {
            return response()->json(['success' => false, 'message' => 'Unauthorized access.'], 403);
        }

        $oldStatus = $attendance->status;
        $newStatus = $request->status;

        $attendance->status = $newStatus;
        if ($newStatus === 'Excused') {
            $attendance->excused = true;
            $attendance->excuse_note = $request->filled('excuse_note')
                ? $request->input('excuse_note')
                : ($attendance->excuse_note ?: $reason);
        } else {
            $attendance->excused = false;
            $attendance->excuse_note = null;
        }
        $attendance->save();

        activity()
            ->performedOn($attendance)
            ->causedBy($teacher)
            ->withProperties(['reason' => $reason, 'old_status' => $oldStatus, 'new_status' => $newStatus])
            ->log("Attendance status overridden from {$oldStatus} to {$newStatus}. Reason: {$reason}");

        return response()->json([
            'success' => true,
            'message' => 'Attendance status updated successfully.',
            'status' => $newStatus,
            'excused' => $attendance->excused,
            'excuse_note' => $attendance->excuse_note,
        ]);
    }

    // ─────────────────────────────────────────
    // STUDENT MANAGEMENT (Teacher-scoped)
    // ─────────────────────────────────────────


    /**
     * Check whether a student belongs to any of the teacher's subjects in at most 1 DB query.
     */
    private function teacherHasStudentAccess(\Illuminate\Support\Collection $teacherSubjects, User $student): bool
    {
        if ($student->role !== 'student' || $student->student_registration_pending || $teacherSubjects->isEmpty()) {
            return false;
        }

        if ($teacherSubjects->contains(fn (Subject $subject) => $subject->matchesStudentProfile($student))) {
            return true;
        }

        return DB::table('enrollments')
            ->where('user_id', $student->id)
            ->whereIn('subject_id', $teacherSubjects->pluck('id')->all())
            ->exists();
    }

    /**
     * Fetch SQL-aggregated attendance stats per student across the given subject codes.
     */
    private function fetchTeacherStudentSummaries(array $studentIds, array $subjectCodes): \Illuminate\Support\Collection
    {
        if ($studentIds === [] || $subjectCodes === []) {
            return collect();
        }

        return Attendance::whereIn('user_id', $studentIds)
            ->whereIn('subject_code', $subjectCodes)
            ->selectRaw("
                user_id,
                COUNT(*) as total_count,
                SUM(CASE WHEN COALESCE(excused, 0) = 1 THEN 1 ELSE 0 END) as excused_count,
                SUM(CASE WHEN COALESCE(excused, 0) = 0 AND status = 'Present' THEN 1 ELSE 0 END) as present_count,
                SUM(CASE WHEN COALESCE(excused, 0) = 0 AND status = 'Late' THEN 1 ELSE 0 END) as late_count,
                SUM(CASE WHEN COALESCE(excused, 0) = 0 AND status = 'Absent' THEN 1 ELSE 0 END) as absent_count,
                SUM(CASE WHEN status IN ('Present', 'Late') THEN 1 ELSE 0 END) as present_late_count
            ")
            ->groupBy('user_id')
            ->toBase()
            ->get()
            ->keyBy('user_id');
    }

    /**
     * Attach SQL-aggregated attendance summaries to student models without hydrating historical Attendance rows.
     */
    private function attachAttendanceSummaries(\Illuminate\Support\Collection $students, \Illuminate\Support\Collection $summaryByUserId): void
    {
        foreach ($students as $student) {
            $row = $summaryByUserId->get($student->id);
            $total = (int) ($row->total_count ?? 0);
            $present = (int) ($row->present_count ?? 0);
            $late = (int) ($row->late_count ?? 0);
            $absent = (int) ($row->absent_count ?? 0);
            $excused = (int) ($row->excused_count ?? 0);
            $presentLate = (int) ($row->present_late_count ?? 0);

            $student->attendance_rate = $total > 0 ? round(($presentLate / $total) * 100) : 0;

            $summaryCollection = new class($total, $present, $late, $absent, $excused, $presentLate) extends \Illuminate\Support\Collection {
                private int $totalCount;
                private int $presentCount;
                private int $lateCount;
                private int $absentCount;
                private int $excusedCount;
                private int $presentLateCount;

                public function __construct(int $total, int $present, int $late, int $absent, int $excused, int $presentLate)
                {
                    parent::__construct([]);
                    $this->totalCount = $total;
                    $this->presentCount = $present;
                    $this->lateCount = $late;
                    $this->absentCount = $absent;
                    $this->excusedCount = $excused;
                    $this->presentLateCount = $presentLate;
                }

                public function count(): int
                {
                    return $this->totalCount;
                }

                public function where($key, $operator = null, $value = null)
                {
                    $target = func_num_args() === 2 ? $operator : $value;
                    if ($key === 'excused') {
                        if ((bool) $target) {
                            return new self($this->excusedCount, 0, 0, 0, $this->excusedCount, 0);
                        }
                        $unexcusedTotal = max(0, $this->totalCount - $this->excusedCount);
                        return new self($unexcusedTotal, $this->presentCount, $this->lateCount, $this->absentCount, 0, $this->presentCount + $this->lateCount);
                    }
                    if ($key === 'status') {
                        $st = strtolower((string) $target);
                        $cnt = match ($st) {
                            'present' => $this->presentCount,
                            'late' => $this->lateCount,
                            'absent' => $this->absentCount,
                            'excused' => $this->excusedCount,
                            default => 0,
                        };
                        return new self(
                            $cnt,
                            $st === 'present' ? $cnt : 0,
                            $st === 'late' ? $cnt : 0,
                            $st === 'absent' ? $cnt : 0,
                            $st === 'excused' ? $cnt : 0,
                            in_array($st, ['present', 'late'], true) ? $cnt : 0
                        );
                    }
                    return parent::where($key, $operator, $value);
                }

                public function whereIn($key, $values, $strict = false)
                {
                    if ($key === 'status') {
                        $vals = array_map(
                            fn ($v) => strtolower((string) $v),
                            is_array($values) ? $values : iterator_to_array($values)
                        );
                        if (count($vals) === 2 && in_array('present', $vals, true) && in_array('late', $vals, true)) {
                            return new self($this->presentLateCount, $this->presentCount, $this->lateCount, 0, 0, $this->presentLateCount);
                        }
                        $sum = 0;
                        if (in_array('present', $vals, true)) $sum += $this->presentCount;
                        if (in_array('late', $vals, true)) $sum += $this->lateCount;
                        if (in_array('absent', $vals, true)) $sum += $this->absentCount;
                        if (in_array('excused', $vals, true)) $sum += $this->excusedCount;
                        return new self($sum, 0, 0, 0, 0, 0);
                    }
                    return parent::whereIn($key, $values, $strict);
                }
            };

            $student->setRelation('attendances', $summaryCollection);
        }
    }

    public function students(Request $request)
    {
        $teacher = Auth::user();
        $teacherSubjects = Subject::where('instructor_id', $teacher->id)->get();
        $subjectCodes = $teacherSubjects->pluck('code')->all();
        $rosterIds = SubjectRosterService::studentIds($teacherSubjects);

        if ($rosterIds === []) {
            $students = collect();
            return view('teacher.students.index', compact('students', 'teacherSubjects'));
        }

        $query = User::where('role', 'student')
            ->whereIn('id', $rosterIds);

        // Apply filters
        if ($request->filled('year_level')) {
            $query->where('year_level', $request->year_level);
        }
        if ($request->filled('semester')) {
            $query->where('semester', $request->semester);
        }
        if ($request->filled('course')) {
            $query->where('course', $request->course);
        }
        if ($request->filled('search')) {
            $query->where(function ($q) use ($request) {
                $q->where('name', 'like', '%'.$request->search.'%')
                  ->orWhere('student_number', 'like', '%'.$request->search.'%');
            });
        }
        $students = $query->orderBy('year_level')->orderBy('name')->get();

        if ($students->isNotEmpty()) {
            $summaries = $this->fetchTeacherStudentSummaries($students->modelKeys(), $subjectCodes);
            $this->attachAttendanceSummaries($students, $summaries);
        }

        return view('teacher.students.index', compact('students', 'teacherSubjects'));
    }

    public function storeStudentNote(Request $request)
    {
        $request->validate([
            'student_id' => 'required|exists:users,id',
            'note' => 'required|string|max:1000',
        ]);

        $student = User::whereKey($request->integer('student_id'))
            ->where('role', 'student')
            ->firstOrFail();
        $teacherSubjects = Subject::where('instructor_id', Auth::id())->get();
        $hasAccess = $this->teacherHasStudentAccess($teacherSubjects, $student);
        abort_unless($hasAccess, 403, 'You do not have access to this student.');

        \App\Models\StudentNote::create([
            'teacher_id' => Auth::id(),
            'student_id' => $student->id,
            'note' => $request->note,
        ]);

        return back()->with('success', 'Note added successfully.');
    }

    public function destroyStudentNote(\App\Models\StudentNote $note)
    {
        if ($note->teacher_id !== Auth::id()) {
            abort(403);
        }

        $note->delete();
        return back()->with('success', 'Note deleted successfully.');
    }

    public function studentDetail(User $student)
    {
        $teacher = Auth::user();
        $teacherSubjects = Subject::where('instructor_id', $teacher->id)->get();
        $subjectCodes = $teacherSubjects->pluck('code');

        // Verify teacher has access to this student in at most 1 query
        if (!$this->teacherHasStudentAccess($teacherSubjects, $student)) {
            abort(403, 'You do not have access to this student\'s records.');
        }

        // Only show attendance records for teacher's subjects
        $records = Attendance::with('subject')
            ->where('user_id', $student->id)
            ->whereIn('subject_code', $subjectCodes)
            ->orderBy('date', 'desc')->get();

        $totalPresent = $records->where('status', 'Present')->count();
        $totalLate    = $records->where('status', 'Late')->count();
        $totalAbsent  = $records->where('status', 'Absent')->count();
        $total        = $records->count();
        $rate         = $total > 0 ? round((($totalPresent + $totalLate) / $total) * 100) : 0;

        $notes = \App\Models\StudentNote::where('student_id', $student->id)
            ->where('teacher_id', $teacher->id)
            ->orderBy('created_at', 'desc')
            ->get();

        return view('teacher.student-detail', compact('student','records','totalPresent','totalLate','totalAbsent','total','rate','teacherSubjects', 'notes'));
    }

    public function exportStudentsPdf(Request $request)
    {
        $teacher = Auth::user();
        $teacherSubjects = Subject::where('instructor_id', $teacher->id)->get();
        $subjectCodes = $teacherSubjects->pluck('code')->all();
        $rosterIds = SubjectRosterService::studentIds($teacherSubjects);

        if ($rosterIds === []) {
            $students = collect();
        } else {
            $query = User::where('role', 'student')->whereIn('id', $rosterIds);

            if ($request->filled('search')) {
                $search = $request->search;
                $query->where(function ($q) use ($search) {
                    $q->where('name', 'like', "%{$search}%")
                      ->orWhere('student_number', 'like', "%{$search}%");
                });
            }
            if ($request->filled('course'))     $query->where('course', $request->course);
            if ($request->filled('year_level')) $query->where('year_level', $request->year_level);
            if ($request->filled('semester'))   $query->where('semester', $request->semester);

            $students = $query->orderBy('year_level')->orderBy('course')->orderBy('name')->get();

            if ($students->isNotEmpty()) {
                $summaries = $this->fetchTeacherStudentSummaries($students->modelKeys(), $subjectCodes);
                $this->attachAttendanceSummaries($students, $summaries);
            }
        }

        $filters = $request->only(['search', 'course', 'year_level', 'semester']);

        $options = [
            'isRemoteEnabled' => true,
            'dpi' => 150,
            'isHtml5ParserEnabled' => true,
        ];

        $pdf = Pdf::setOptions($options)
            ->setPaper('a4', 'portrait')
            ->loadView('teacher.students.pdf', compact('students', 'filters', 'teacher', 'teacherSubjects'));

        $filename = 'teacher-students-list-' . now()->format('Y-m-d-H-i-s') . '.pdf';
        return $pdf->download($filename);
    }

    public function previewStudentsPdf(Request $request)
    {
        $teacher = Auth::user();
        $teacherSubjects = Subject::where('instructor_id', $teacher->id)->get();
        $subjectCodes = $teacherSubjects->pluck('code')->all();
        $rosterIds = SubjectRosterService::studentIds($teacherSubjects);

        if ($rosterIds === []) {
            $students = collect();
        } else {
            $query = User::where('role', 'student')->whereIn('id', $rosterIds);

            if ($request->filled('search')) {
                $search = $request->search;
                $query->where(function ($q) use ($search) {
                    $q->where('name', 'like', "%{$search}%")
                      ->orWhere('student_number', 'like', "%{$search}%");
                });
            }
            if ($request->filled('course'))     $query->where('course', $request->course);
            if ($request->filled('year_level')) $query->where('year_level', $request->year_level);
            if ($request->filled('semester'))   $query->where('semester', $request->semester);

            $students = $query->orderBy('year_level')->orderBy('course')->orderBy('name')->get();

            if ($students->isNotEmpty()) {
                $summaries = $this->fetchTeacherStudentSummaries($students->modelKeys(), $subjectCodes);
                $this->attachAttendanceSummaries($students, $summaries);
            }
        }

        $filters = $request->only(['search', 'course', 'year_level', 'semester']);

        return view('teacher.students.preview', compact('students', 'filters', 'teacher', 'teacherSubjects'));
    }

    // ─────────────────────────────────────────
    // REPORTS
    // ─────────────────────────────────────────
    public function reports(Request $request, \App\Services\AttendanceReportService $reportService)
    {
        $teacher = Auth::user();
        $teacherSubjects = Subject::where('instructor_id', $teacher->id)->get();
        $subjectCodes = $teacherSubjects->pluck('code')->toArray();

        $report = $reportService->generate($request->all(), $subjectCodes);

        return view('teacher.reports', array_merge($report, compact('teacherSubjects')));
    }

    public function exportPdf(Request $request, \App\Services\AttendanceReportService $reportService)
    {
        $teacher = Auth::user();
        $teacherSubjects = Subject::where('instructor_id', $teacher->id)->get();
        $subjectCodes = $teacherSubjects->pluck('code')->toArray();

        $report = $reportService->generate($request->all(), $subjectCodes);

        $pdf = Pdf::loadView('admin.reports.pdf', $report);
        $filename = "teacher-report-{$report['type']}-" . now()->format('Y-m-d') . ".pdf";
        return $pdf->download($filename);
    }

    public function exportCsv(Request $request, \App\Services\AttendanceReportService $reportService)
    {
        $teacher = Auth::user();
        $teacherSubjects = Subject::where('instructor_id', $teacher->id)->get();
        $subjectCodes = $teacherSubjects->pluck('code')->toArray();

        $report = $reportService->generate($request->all(), $subjectCodes);

        return $reportService->downloadCsv($report);
    }

    public function exportExcel(Request $request, \App\Services\AttendanceReportService $reportService)
    {
        $subjectCodes = $request->user()->subjects()->pluck('code')->all();

        return $reportService->downloadExcel($reportService->generate($request->query(), $subjectCodes));
    }

    // ─────────────────────────────────────────
    // ABSENT REPORT (Teacher-scoped)
    // ─────────────────────────────────────────
    public function absentReport(Request $request)
    {
        return $this->renderRequestsHub($request, 'absent');
    }

    // ─────────────────────────────────────────
    // NOTIFICATIONS (Teacher-scoped)
    // ─────────────────────────────────────────
    private function authorizeTeacherNotificationRecipient(Notification $notification): void
    {
        abort_unless(
            (int) $notification->user_id === (int) Auth::id(),
            403,
            'You can only manage notifications addressed to your account.'
        );
    }

    public function markNotificationsRead()
    {
        $teacher = Auth::user();
        Notification::where('user_id', $teacher->id)
            ->where('is_read', false)
            ->update(['is_read' => true]);

        return response()->json(['success' => true]);
    }

    public function notifications(Request $request)
    {
        $teacher = Auth::user();
        $teacherSubjects = Subject::where('instructor_id', $teacher->id)
            ->get();
        
        $subjectCodes = $teacherSubjects->pluck('code');
        
        // The teacher may review notifications for their classes, but the row's
        // read/archive state belongs to its recipient.
        $query = Notification::with(['user', 'sender', 'subject'])
            ->where(function($q) use ($teacher, $subjectCodes) {
                $q->where('sent_by', $teacher->id)
                  ->orWhereIn('subject_code', $subjectCodes);
            })
            ->orderBy('created_at', 'desc');

        // Filter by status (active/archived)
        if ($request->filled('status')) {
            if ($request->status === 'archived') {
                $query->archived();
            } else {
                $query->active();
            }
        } else {
            $query->active(); // Default to active notifications
        }

        // Filter by type
        if ($request->filled('type')) {
            $query->where('type', $request->type);
        }

        // Filter by user (only students in teacher's subjects)
        if ($request->filled('user_id')) {
            $query->where('user_id', $request->user_id);
        }

        $notifications = $query->paginate(20)->withQueryString();
        
        // Only show students who have attendance in teacher's subjects
        $studentIds = Attendance::whereIn('subject_code', $subjectCodes)
            ->distinct()
            ->pluck('user_id');
        $users = User::where('role', 'student')
            ->whereIn('id', $studentIds)
            ->orderBy('name')
            ->get();

        return view('teacher.notifications.index', compact('notifications', 'users', 'teacherSubjects'));
    }

    public function archiveNotification(Notification $notification)
    {
        $this->authorizeTeacherNotificationRecipient($notification);
        $notification->archive();
        return response()->json(['success' => true]);
    }

    public function unarchiveNotification(Notification $notification)
    {
        $this->authorizeTeacherNotificationRecipient($notification);
        $notification->unarchive();
        return response()->json(['success' => true]);
    }

    public function deleteNotification(Notification $notification)
    {
        $this->authorizeTeacherNotificationRecipient($notification);
        $notification->delete();
        return response()->json(['success' => true]);
    }

    // ─────────────────────────────────────────
    // WARNING SYSTEM (Teacher-scoped)
    // ─────────────────────────────────────────
    public function sendWarning(Request $request, User $student)
    {
        $teacher = Auth::user();
        $teacherSubjects = Subject::where('instructor_id', $teacher->id)
            ->get();
        
        $subjectCodes = $teacherSubjects->pluck('code');
        
        $request->validate([
            'subject_code'=>'required|string',
            'type'=>'required|in:warning_2,warning_3,warning_consecutive_3,custom',
            'message'=>'nullable|string|max:500'
        ]);

        // Verify teacher teaches this subject
        if (!$subjectCodes->contains($request->subject_code)) {
            abort(403, 'You do not have permission to send warnings for this subject.');
        }

        // Verify student is enrolled in this subject
        $isEnrolled = $student->getAllSubjects()->contains('code', $request->subject_code);
            
        if (!$isEnrolled) {
            return back()->with('error', 'This student is not enrolled in your subject.');
        }

        // Prevent duplicate warning
        $exists = Warning::where('user_id', $student->id)
            ->where('subject_code', $request->subject_code)
            ->exists();

        if ($exists) {
            return back()->with('error', 'This student is already warned for this subject.');
        }

        $subject = Subject::where('code', $request->subject_code)->first();
        $subjectName = $subject ? $subject->name : $request->subject_code;

        $messages = [
            'warning_2' => "⚠️ Warning: You have been absent for 2 consecutive sessions in {$subjectName}.",
            'warning_3' => "🚨 Final Notice: You have been absent 3 or more times in {$subjectName}.",
            'warning_consecutive_3' => "🚨 URGENT: You have been absent for 3 CONSECUTIVE sessions in {$subjectName}. YOU HAVE TO GO TO THE OSAS TO GET THE READMISSION TO ENTER MY CLASS.",
            'custom'    => $request->message ?? "You have been flagged for excessive absences in {$subjectName}.",
        ];

        // Save warning record
        Warning::create([
            'user_id' => $student->id,
            'subject_code' => $request->subject_code,
            'type' => $request->type,
            'message' => $messages[$request->type],
            'sent_by' => $teacher->id,
        ]);

        Notification::create([
            'user_id'=>$student->id,
            'sent_by'=>$teacher->id,
            'type'=>$request->type,
            'subject_code'=>$request->subject_code,
            'message'=>$messages[$request->type]
        ]);

        try {
            broadcast(new NotificationSent(
                userId:  $student->id,
                message: $messages[$request->type],
                type:    $request->type
            ));
            
            // Broadcast to parents
            foreach ($student->parents as $parent) {
                broadcast(new \App\Events\LiveNotification(
                    userId: $parent->id,
                    title: 'Warning Issued',
                    message: $messages[$request->type],
                    type: 'error'
                ))->toOthers();
            }
        } catch (\Exception $e) {}

        return back()->with('success', "Warning sent to {$student->name}.");
    }

    // ─────────────────────────────────────────
    // AUTOMATIC CONSECUTIVE ABSENCE DETECTION
    // ─────────────────────────────────────────
    public function checkConsecutiveAbsences($studentId, $subjectCode)
    {
        // Get the last 3 attendance records for this student in this subject
        $recentAttendance = Attendance::where('user_id', $studentId)
            ->where('subject_code', $subjectCode)
            ->orderBy('date', 'desc')
            ->take(3)
            ->get();

        // Check if all 3 are absent and consecutive
        if ($recentAttendance->count() >= 3 && 
            $recentAttendance->every(fn($record) => $record->status === 'Absent')) {
            
            // Check if dates are consecutive (allowing for weekends/holidays)
            $dates = $recentAttendance->pluck('date')->sort()->values();
            $isConsecutive = true;
            
            for ($i = 1; $i < $dates->count(); $i++) {
                $daysDiff = $dates[$i]->diffInDays($dates[$i-1]);
                // Allow up to 7 days difference (accounting for weekends)
                if ($daysDiff > 7) {
                    $isConsecutive = false;
                    break;
                }
            }

            if ($isConsecutive) {
                // Check if OSAS warning already sent
                $osasWarningExists = Warning::where('user_id', $studentId)
                    ->where('subject_code', $subjectCode)
                    ->where('type', 'warning_consecutive_3')
                    ->exists();

                if (!$osasWarningExists) {
                    $this->sendAutomaticOsasWarning($studentId, $subjectCode);
                }
            }
        }
    }

    private function sendAutomaticOsasWarning($studentId, $subjectCode)
    {
        $teacher = Auth::user();
        $student = User::find($studentId);
        $subject = Subject::where('code', $subjectCode)->first();
        $subjectName = $subject ? $subject->name : $subjectCode;

        $message = "🚨 URGENT: You have been absent for 3 CONSECUTIVE sessions in {$subjectName}. YOU HAVE TO GO TO THE OSAS TO GET THE READMISSION TO ENTER MY CLASS.";

        // Save warning record
        Warning::create([
            'user_id' => $studentId,
            'subject_code' => $subjectCode,
            'type' => 'warning_consecutive_3',
            'message' => $message,
            'sent_by' => $teacher->id,
        ]);

        // Create notification
        Notification::create([
            'user_id' => $studentId,
            'sent_by' => $teacher->id,
            'type' => 'warning_consecutive_3',
            'subject_code' => $subjectCode,
            'message' => $message
        ]);

        try {
            broadcast(new NotificationSent(
                userId: $studentId,
                message: $message,
                type: 'warning_consecutive_3'
            ));
        } catch (\Exception $e) {}
    }

    public function absenceSummary(User $student)
    {
        $teacher = Auth::user();
        $teacherSubjects = Subject::where('instructor_id', $teacher->id)
            ->pluck('code');
        
        // Only show absence summary for teacher's subjects
        $summary = Attendance::with('subject')
            ->where('user_id',$student->id)
            ->where('status','Absent')
            ->whereIn('subject_code', $teacherSubjects)
            ->get()
            ->groupBy('subject_code')
            ->map(fn($r) => [
                'subject_code'=>$r->first()->subject_code,
                'subject_name'=>$r->first()->subject->name??$r->first()->subject_code,
                'count'=>$r->count()
            ])
            ->values();
            
        return response()->json($summary);
    }

    // ─────────────────────────────────────────
    // EXCUSES & CORRECTIONS HUB (Teacher-scoped)
    // ─────────────────────────────────────────
    public function excuseReviews(Request $request)
    {
        return $this->renderRequestsHub($request, 'excuses');
    }

    private function renderRequestsHub(Request $request, string $defaultTab)
    {
        $requestedTab = $request->query('tab');
        $activeTab = in_array($requestedTab, ['excuses', 'corrections', 'absent', 'my-excuses'], true)
            ? $requestedTab
            : $defaultTab;

        $teacher = Auth::user();
        $teacherSubjects = Subject::where('instructor_id', $teacher->id)->get();
        $subjectCodes = $teacherSubjects->pluck('code');

        // 1. Excuse Reviews (student excuse letters for teacher's subjects)
        $excuseStatus = $request->filled('excuse_status')
            ? $request->input('excuse_status')
            : ($activeTab === 'excuses' ? $request->input('status') : null);

        $excuseBaseQuery = ExcuseSubmission::with(['user', 'attendance.subject', 'reviewer'])
            ->where('user_id', '!=', $teacher->id)
            ->whereHas('attendance', function ($q) use ($subjectCodes) {
                $q->whereIn('subject_code', $subjectCodes);
            });

        $excuseQuery = (clone $excuseBaseQuery)->orderBy('created_at', 'desc');

        if ($excuseStatus && in_array($excuseStatus, ['pending', 'approved', 'rejected'], true)) {
            $excuseQuery->where('status', $excuseStatus);
        }

        if ($request->filled('student_id')) {
            $excuseQuery->where('user_id', $request->student_id);
        }

        if ($request->filled('subject')) {
            $requestedSubject = $request->input('subject');
            if ($subjectCodes->contains($requestedSubject)) {
                $excuseQuery->whereHas('attendance', function ($q) use ($requestedSubject) {
                    $q->where('subject_code', $requestedSubject);
                });
            }
        }

        $excuseSubmissions = $excuseQuery
            ->paginate(20, ['*'], 'excuse_page')
            ->withQueryString();

        $students = User::where('role', 'student')
            ->whereHas('excuseSubmissions', function ($q) use ($subjectCodes, $teacher) {
                $q->where('user_id', '!=', $teacher->id)
                    ->whereHas('attendance', fn ($attQ) => $attQ->whereIn('subject_code', $subjectCodes));
            })
            ->orderBy('name')
            ->get();

        $excuseStatusCounts = (clone $excuseBaseQuery)
            ->setEagerLoads([])
            ->selectRaw('status, COUNT(*) as cnt')
            ->groupBy('status')
            ->pluck('cnt', 'status');
        $pendingCount = (int) $excuseStatusCounts->get('pending', 0);
        $approvedCount = (int) $excuseStatusCounts->get('approved', 0);
        $rejectedCount = (int) $excuseStatusCounts->get('rejected', 0);
        $totalSubmissions = (int) $excuseStatusCounts->sum();

        // 2. Correction Requests (student attendance adjustment requests for teacher's subjects)
        $correctionStatus = $request->filled('correction_status')
            ? $request->input('correction_status')
            : ($activeTab === 'corrections' ? $request->input('status') : null);

        $correctionBaseQuery = \App\Models\AttendanceCorrection::with(['student', 'attendance.subject'])
            ->whereHas('attendance', function ($q) use ($subjectCodes) {
                $q->whereIn('subject_code', $subjectCodes);
            });

        $correctionStatusCounts = (clone $correctionBaseQuery)
            ->setEagerLoads([])
            ->selectRaw('status, COUNT(*) as cnt')
            ->groupBy('status')
            ->pluck('cnt', 'status');
        $totalCorrectionsCount = (int) $correctionStatusCounts->sum();
        $pendingCorrectionsTotal = (int) $correctionStatusCounts->get('pending', 0);

        $correctionQuery = (clone $correctionBaseQuery)->latest();
        if ($correctionStatus && in_array($correctionStatus, ['pending', 'approved', 'rejected'], true)) {
            $correctionQuery->where('status', $correctionStatus);
        }

        $corrections = $correctionQuery
            ->paginate(20, ['*'], 'correction_page')
            ->withQueryString();

        // 3. Absent Report (student absences across teacher's subjects)
        $absentDate = $request->filled('date') ? $request->input('date') : today()->toDateString();

        $absentQuery = Attendance::with(['user', 'subject'])
            ->where('status', 'Absent')
            ->where('user_id', '!=', $teacher->id)
            ->where('date', Carbon::parse($absentDate)->toDateString())
            ->whereIn('subject_code', $subjectCodes)
            ->orderBy('created_at', 'desc');

        if ($request->filled('year_level') || $request->filled('semester')) {
            $absentQuery->whereHas('user', function ($u) use ($request) {
                if ($request->filled('year_level')) {
                    $u->where('year_level', $request->year_level);
                }
                if ($request->filled('semester')) {
                    $u->where('semester', $request->semester);
                }
            });
        }

        $absentRecords = $absentQuery->get();

        $absentRecordsCount = $absentRecords->count();
        $absentUnexcusedCount = $absentRecords->where('excused', false)->count();
        $absentExcusedCount = $absentRecords->where('excused', true)->count();

        // 4. My Excuses (teacher's own faculty excuse submissions)
        $myExcuseSubmissions = ExcuseSubmission::with(['attendance.subject'])
            ->where('user_id', $teacher->id)
            ->orderBy('created_at', 'desc')
            ->get();
        $myExcusesCount = $myExcuseSubmissions->count();

        return view('teacher.requests-hub', compact(
            'activeTab',
            'excuseStatus',
            'correctionStatus',
            'excuseSubmissions',
            'teacherSubjects',
            'students',
            'totalSubmissions',
            'pendingCount',
            'approvedCount',
            'rejectedCount',
            'corrections',
            'totalCorrectionsCount',
            'pendingCorrectionsTotal',
            'absentRecords',
            'absentDate',
            'absentRecordsCount',
            'absentUnexcusedCount',
            'absentExcusedCount',
            'myExcuseSubmissions',
            'myExcusesCount'
        ));
    }

    public function approveExcuse(Request $request, ExcuseSubmission $excuseSubmission)
    {
        $teacher = Auth::user();
        $teacherSubjects = Subject::where('instructor_id', $teacher->id)
            ->pluck('code');

        if (!$excuseSubmission->attendance || !$teacherSubjects->contains($excuseSubmission->attendance->subject_code)) {
            abort(403, 'Unauthorized access to this excuse submission.');
        }

        try {
            $request->validate([
                'admin_notes' => 'nullable|string|max:500',
                'status_override' => 'nullable|string|in:keep,Excused,Present,Late',
            ]);

            $adminNotes = $request->input('admin_notes');
            $statusOverride = $request->input('status_override', 'keep');

            // Step 1: Update excuse submission
            $excuseSubmission->status = 'approved';
            $excuseSubmission->reviewed_at = now();
            $excuseSubmission->reviewed_by = $teacher->id;
            if ($adminNotes !== null) {
                $excuseSubmission->admin_notes = $adminNotes;
            }
            $excuseSubmission->save();

            // Step 2: Update attendance record
            $attendance = $excuseSubmission->attendance;
            $attendance->excused = true;
            $attendance->excuse_note = $adminNotes ?: 'Approved by instructor ' . $teacher->name;

            if ($statusOverride && $statusOverride !== 'keep') {
                $attendance->status = $statusOverride;
            }
            $attendance->save();

            // Step 3: Notifications
            $student = $excuseSubmission->user;
            $subjectLabel = $attendance->subject->name ?? $attendance->subject_code ?: 'class';
            $dateLabel = $attendance->date->format('M j, Y');
            $approvalMessage = "Your excuse request for {$subjectLabel} on {$dateLabel} has been approved" . ($adminNotes ? ": {$adminNotes}" : ".");

            // 3a. In-App Notification to Student
            \App\Models\Notification::create([
                'user_id' => $excuseSubmission->user_id,
                'sent_by' => $teacher->id,
                'type' => 'excuse_approved',
                'subject_code' => $attendance->subject_code,
                'message' => $approvalMessage,
                'is_read' => false,
            ]);

            // 3b. Notify Linked Parents
            if ($student && $student->parents->isNotEmpty()) {
                $parentMessage = "Excuse letter for {$student->name} in {$subjectLabel} ({$dateLabel}) was approved by {$teacher->name}" . ($adminNotes ? ": {$adminNotes}" : ".");
                foreach ($student->parents as $parent) {
                    try {
                        \App\Models\Notification::create([
                            'user_id' => $parent->id,
                            'sent_by' => $teacher->id,
                            'type' => 'excuse_approved',
                            'subject_code' => $attendance->subject_code,
                            'message' => $parentMessage,
                            'is_read' => false,
                        ]);
                    } catch (\Throwable $e) {
                        \Log::warning('Parent notification failed on approve: ' . $e->getMessage());
                    }
                }
            }

            return response()->json([
                'success' => true, 
                'message' => 'Excuse approved successfully!',
                'status' => 'approved',
                'attendance_status' => $attendance->status,
                'excused' => true,
            ]);
            
        } catch (\Exception $e) {
            \Log::error('Excuse approval error: ' . $e->getMessage());
            
            return response()->json([
                'success' => false, 
                'message' => 'Error: ' . $e->getMessage()
            ], 500);
        }
    }

    public function rejectExcuse(Request $request, ExcuseSubmission $excuseSubmission)
    {
        $teacher = Auth::user();
        $teacherSubjects = Subject::where('instructor_id', $teacher->id)
            ->pluck('code');

        // Verify teacher has access to this excuse submission
        if (!$excuseSubmission->attendance || !$teacherSubjects->contains($excuseSubmission->attendance->subject_code)) {
            abort(403, 'Unauthorized access to this excuse submission.');
        }

        try {
            $request->validate([
                'admin_notes' => 'required|string|max:500'
            ]);

            $adminNotes = $request->input('admin_notes');

            $excuseSubmission->update([
                'status' => 'rejected',
                'reviewed_at' => now(),
                'reviewed_by' => $teacher->id,
                'admin_notes' => $adminNotes,
            ]);

            // Update attendance record
            $attendance = $excuseSubmission->attendance;
            $attendance->excused = false;
            $attendance->excuse_note = 'Rejected: ' . $adminNotes;
            $attendance->save();

            $student = $excuseSubmission->user;
            $subjectCode = $attendance->subject_code ?: 'Class';
            $dateLabel = $attendance->date->format('M j, Y');
            $rejectMessage = "Your excuse for {$subjectCode} on {$dateLabel} was declined. Reason: {$adminNotes}";

            // In-app notification for student
            try {
                \App\Models\Notification::create([
                    'user_id' => $excuseSubmission->user_id,
                    'sent_by' => $teacher->id,
                    'subject_code' => $subjectCode,
                    'type' => 'warning_2',
                    'message' => $rejectMessage,
                    'is_read' => false,
                ]);
            } catch (\Exception $notifError) {
                \Log::warning('Notification creation failed on reject: ' . $notifError->getMessage());
            }

            // Notify Linked Parents
            if ($student && $student->parents->isNotEmpty()) {
                $parentRejectMessage = "Excuse letter for {$student->name} in {$subjectCode} ({$dateLabel}) was declined by {$teacher->name}. Reason: {$adminNotes}";
                foreach ($student->parents as $parent) {
                    try {
                        \App\Models\Notification::create([
                            'user_id' => $parent->id,
                            'sent_by' => $teacher->id,
                            'subject_code' => $subjectCode,
                            'type' => 'warning_2',
                            'message' => $parentRejectMessage,
                            'is_read' => false,
                        ]);
                    } catch (\Throwable $e) {
                        \Log::warning('Parent notification failed on reject: ' . $e->getMessage());
                    }
                }
            }

            return response()->json([
                'success' => true, 
                'message' => 'Excuse rejected with feedback.',
                'status' => 'rejected',
            ]);
        } catch (\Exception $e) {
            \Log::error('Excuse reject error: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Error: ' . $e->getMessage()
            ], 500);
        }
    }

    public function bulkApproveExcuses(Request $request)
    {
        try {
            $teacher = Auth::user();
            $teacherSubjects = Subject::where('instructor_id', $teacher->id)->pluck('code');

            $request->validate([
                'ids' => 'required|array',
                'ids.*' => 'integer|exists:excuse_submissions,id',
                'admin_notes' => 'nullable|string|max:500',
                'status_override' => 'nullable|string|in:keep,Excused,Present,Late',
            ]);

            $adminNotes = $request->input('admin_notes', 'Approved by teacher');
            $statusOverride = $request->input('status_override', 'keep');

            $submissions = ExcuseSubmission::with(['attendance.subject', 'user.parents'])
                ->whereIn('id', $request->ids)
                ->whereHas('attendance', function ($q) use ($teacherSubjects) {
                    $q->whereIn('subject_code', $teacherSubjects);
                })
                ->get();

            $approvedCount = 0;
            $notificationsToInsert = [];
            $now = now();

            DB::transaction(function () use ($submissions, $teacher, $adminNotes, $statusOverride, $now, &$approvedCount, &$notificationsToInsert) {
                foreach ($submissions as $submission) {
                    $submission->status = 'approved';
                    $submission->reviewed_at = $now;
                    $submission->reviewed_by = $teacher->id;
                    $submission->admin_notes = $adminNotes;
                    $submission->save();

                    if ($submission->attendance) {
                        $submission->attendance->excused = true;
                        $submission->attendance->excuse_note = $adminNotes;
                        if ($statusOverride && $statusOverride !== 'keep') {
                            $submission->attendance->status = $statusOverride;
                        }
                        $submission->attendance->save();
                    }

                    $student = $submission->user;
                    $subjectName = $submission->attendance->subject->name ?? $submission->attendance->subject_code ?? 'class';
                    $notificationsToInsert[] = [
                        'user_id' => $submission->user_id,
                        'sent_by' => $teacher->id,
                        'type' => 'excuse_approved',
                        'subject_code' => $submission->attendance?->subject_code,
                        'message' => "Your excuse request for {$subjectName} has been approved.",
                        'is_read' => false,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];

                    if ($student && $student->parents->isNotEmpty()) {
                        foreach ($student->parents as $p) {
                            $notificationsToInsert[] = [
                                'user_id' => $p->id,
                                'sent_by' => $teacher->id,
                                'type' => 'excuse_approved',
                                'subject_code' => $submission->attendance?->subject_code,
                                'message' => "Excuse for {$student->name} in {$subjectName} was approved.",
                                'is_read' => false,
                                'created_at' => $now,
                                'updated_at' => $now,
                            ];
                        }
                    }

                    $approvedCount++;
                }

                if ($notificationsToInsert !== []) {
                    try {
                        Notification::insert($notificationsToInsert);
                    } catch (\Throwable $e) {}
                }
            });

            return response()->json([
                'success' => true,
                'message' => "Successfully approved {$approvedCount} excuse submission(s).",
                'count' => $approvedCount,
            ]);
        } catch (\Exception $e) {
            \Log::error('Bulk approve error: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Error: ' . $e->getMessage()
            ], 500);
        }
    }

    public function bulkRejectExcuses(Request $request)
    {
        try {
            $teacher = Auth::user();
            $teacherSubjects = Subject::where('instructor_id', $teacher->id)->pluck('code');

            $request->validate([
                'ids' => 'required|array',
                'ids.*' => 'integer|exists:excuse_submissions,id',
                'admin_notes' => 'required|string|max:500',
            ]);

            $adminNotes = $request->input('admin_notes');

            $submissions = ExcuseSubmission::with(['attendance.subject', 'user.parents'])
                ->whereIn('id', $request->ids)
                ->whereHas('attendance', function ($q) use ($teacherSubjects) {
                    $q->whereIn('subject_code', $teacherSubjects);
                })
                ->get();

            $rejectedCount = 0;
            $notificationsToInsert = [];
            $now = now();

            DB::transaction(function () use ($submissions, $teacher, $adminNotes, $now, &$rejectedCount, &$notificationsToInsert) {
                foreach ($submissions as $submission) {
                    $submission->status = 'rejected';
                    $submission->reviewed_at = $now;
                    $submission->reviewed_by = $teacher->id;
                    $submission->admin_notes = $adminNotes;
                    $submission->save();

                    if ($submission->attendance) {
                        $submission->attendance->excused = false;
                        $submission->attendance->excuse_note = 'Rejected: ' . $adminNotes;
                        $submission->attendance->save();
                    }

                    $subjectName = $submission->attendance->subject->name ?? $submission->attendance->subject_code ?? 'class';
                    $notificationsToInsert[] = [
                        'user_id' => $submission->user_id,
                        'sent_by' => $teacher->id,
                        'type' => 'warning_2',
                        'subject_code' => $submission->attendance?->subject_code,
                        'message' => "Your excuse request for {$subjectName} was declined: {$adminNotes}",
                        'is_read' => false,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];

                    $rejectedCount++;
                }

                if ($notificationsToInsert !== []) {
                    try {
                        Notification::insert($notificationsToInsert);
                    } catch (\Throwable $e) {}
                }
            });

            return response()->json([
                'success' => true,
                'message' => "Successfully rejected {$rejectedCount} excuse submission(s).",
                'count' => $rejectedCount,
            ]);
        } catch (\Exception $e) {
            \Log::error('Bulk reject error: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Error: ' . $e->getMessage()
            ], 500);
        }
    }

    public function viewExcuseDetail(ExcuseSubmission $excuseSubmission)
    {
        $teacher = Auth::user();
        $teacherSubjects = Subject::where('instructor_id', $teacher->id)
            ->pluck('code');

        // Verify teacher has access to this excuse submission
        if (!$teacherSubjects->contains($excuseSubmission->attendance->subject_code)) {
            abort(403, 'Unauthorized access to this excuse submission.');
        }

        $excuseSubmission->load(['user', 'attendance.subject', 'reviewer', 'comments.user']);

        if (is_array($excuseSubmission->attachments)) {
            $attachmentPaths = array_values($excuseSubmission->attachments);
            $excuseSubmission->attachments = array_map(
                fn ($path, $index) => [
                    'url' => route('excuse-attachments.show', [$excuseSubmission->id, $index]),
                    'name' => basename((string) (parse_url((string) $path, PHP_URL_PATH) ?: $path)),
                ],
                $attachmentPaths,
                array_keys($attachmentPaths)
            );
        }

        return response()->json([
            'success' => true,
            'excuse' => $excuseSubmission
        ]);
    }

    public function storeExcuseComment(Request $request, ExcuseSubmission $excuseSubmission)
    {
        $teacher = Auth::user();
        $teacherSubjects = Subject::where('instructor_id', $teacher->id)
            ->pluck('code');

        if (!$teacherSubjects->contains($excuseSubmission->attendance->subject_code)) {
            abort(403, 'Unauthorized access to this excuse submission.');
        }

        $request->validate([
            'body' => 'required|string|max:1000',
        ]);

        $excuseSubmission->comments()->create([
            'user_id' => $teacher->id,
            'body' => $request->body,
        ]);

        return back()->with('success', 'Comment added.');
    }

    // ─────────────────────────────────────────
    // PROFILE
    // ─────────────────────────────────────────
    public function profile()
    {
        $teacher = Auth::user();
        $assignedClassesCount = Subject::where('instructor_id', $teacher->id)->count();

        return view('teacher.profile', compact('teacher', 'assignedClassesCount'));
    }

    public function updateProfile(Request $request)
    {
        $teacher = Auth::user();

        // Handle Notification Preferences Update
        if ($request->has('notif_email') || $request->has('notif_push') || $request->isMethod('post')) {
            $rawPrefs = $teacher->notification_preferences;
            $prefs = is_array($rawPrefs) ? $rawPrefs : [];
            
            // Only update if it's the notification form (it won't have name)
            if (!$request->has('name')) {
                $prefs['email'] = $request->has('notif_email');
                $prefs['push'] = $request->has('notif_push');
                
                $teacher->notification_preferences = $prefs;
                $teacher->save();
                
                return redirect()->route('teacher.profile')->with('success', 'Notification preferences updated!');
            }
        }

        $request->validate([
            'name' => 'required|string|max:255',
            'email' => [
                'required',
                'email',
                'unique:users,email,' . $teacher->id,
                function ($attribute, $value, $fail) {
                    if (!\App\Services\OtpService::isValidGmailFormat((string) $value)) {
                        $fail('The email must be a valid Gmail address (e.g., username@gmail.com).');
                    }
                },
            ],
            'phone' => 'nullable|string|max:20',
            'department' => 'nullable|string|max:255',
            'position' => 'nullable|string|max:255',
            'specialization' => 'nullable|string|max:500',
        ]);

        $teacher->update($request->only([
            'name', 'email', 'phone', 'department', 'position', 'specialization'
        ]));

        return redirect()->route('teacher.profile')->with('success', 'Profile updated successfully!');
    }

    public function updateImage(Request $request)
    {
        return app(\App\Http\Controllers\ProfilePhotoController::class)->update($request);
    }

    // ─────────────────────────────────────────
    // HOLIDAY CALENDAR MANAGEMENT
    // ─────────────────────────────────────────
    public function calendar(Request $request)
    {
        $teacher = Auth::user();
        $year = (int) $request->get('year', now()->year);
        $month = (int) $request->get('month', now()->month);

        // Fetch all active holidays for the year ONCE and derive current month holidays in PHP
        $yearHolidaysList = Holiday::active()
            ->whereBetween('date', [sprintf('%04d-01-01', $year), sprintf('%04d-12-31', $year)])
            ->orderBy('date')
            ->get();

        $holidays = $yearHolidaysList
            ->filter(fn (Holiday $holiday) => (int) $holiday->date->month === $month)
            ->values();

        $yearHolidays = $yearHolidaysList->keyBy(fn (Holiday $holiday) => $holiday->date->format('Y-m-d'));

        return view('teacher.calendar', compact('teacher', 'holidays', 'yearHolidays', 'year', 'month'));
    }

    public function storeHoliday(Request $request)
    {
        $teacher = Auth::user();

        // Only admins or authorized faculty can add holidays/no-class events
        $allowedTypes = $teacher->isAdmin() 
            ? 'in:national,local,school,no_class' 
            : 'in:no_class';

        $request->validate([
            'date' => 'required|date|after_or_equal:today',
            'name' => 'required|string|max:255',
            'description' => 'nullable|string|max:500',
            'type' => 'required|' . $allowedTypes,
        ]);

        // Check if holiday already exists for this date
        $cleanDate = Carbon::parse($request->date)->format('Y-m-d');
        $existingHoliday = Holiday::forDate($cleanDate)->first();
        
        if ($existingHoliday) {
            return back()->with('error', 'A holiday is already marked for this date: ' . $existingHoliday->name);
        }

        Holiday::create([
            'date' => $cleanDate,
            'name' => $request->name,
            'description' => $request->description,
            'type' => $request->type,
            'created_by' => $teacher->id
        ]);

        return back()->with('success', 'Event added successfully!');
    }

    public function updateHoliday(Request $request, Holiday $holiday)
    {
        $teacher = Auth::user();

        if ($holiday->created_by !== $teacher->id && !$teacher->isAdmin()) {
            abort(403, 'You do not have permission to modify this calendar event.');
        }

        $allowedTypes = $teacher->isAdmin() 
            ? 'in:national,local,school,no_class' 
            : 'in:no_class';

        $request->validate([
            'name' => 'required|string|max:255',
            'description' => 'nullable|string|max:500',
            'type' => 'required|' . $allowedTypes,
        ]);

        $holiday->update([
            'name' => $request->name,
            'description' => $request->description,
            'type' => $request->type
        ]);

        return back()->with('success', 'Event updated successfully!');
    }

    public function destroyHoliday(Holiday $holiday)
    {
        $teacher = Auth::user();

        if ($holiday->created_by !== $teacher->id && !$teacher->isAdmin()) {
            abort(403, 'You do not have permission to remove this calendar event.');
        }

        $holiday->delete();
        return back()->with('success', 'Event removed successfully!');
    }

    public function getCalendarData(Request $request)
    {
        $year = $request->get('year', now()->year);
        $month = $request->get('month', now()->month);

        $holidays = Holiday::active()
            ->forMonth($year, $month)
            ->get()
            ->map(function($holiday) {
                return [
                    'id' => $holiday->id,
                    'date' => $holiday->date->format('Y-m-d'),
                    'name' => $holiday->name,
                    'description' => $holiday->description,
                    'type' => $holiday->type,
                    'type_label' => $holiday->type_label,
                    'color' => $holiday->type_color
                ];
            });

        return response()->json($holidays);
    }

    // ─────────────────────────────────────────
    // TEACHER EXCUSES
    // ─────────────────────────────────────────
    public function myExcuses(Request $request)
    {
        return $this->renderRequestsHub($request, 'my-excuses');
    }

    public function createExcuse()
    {
        $teacher = Auth::user();
        $subjects = \App\Models\Subject::where('instructor_id', $teacher->id)->get();
        return view('teacher.my_excuses.create', compact('subjects'));
    }

    public function storeExcuse(Request $request)
    {
        $request->validate([
            'subject_code' => 'required|exists:subjects,code',
            'date' => 'required|date',
            'reason' => 'required|string|max:255',
            'description' => 'required|string|max:1000',
            'attachments.*' => 'nullable|file|mimes:jpg,jpeg,png,pdf,doc,docx|max:5120',
        ]);

        $teacher = Auth::user();

        // Ensure teacher is the instructor for this subject
        if (!\App\Models\Subject::where('code', $request->subject_code)->where('instructor_id', $teacher->id)->exists()) {
            abort(403, 'You are not the instructor for this subject.');
        }

        // Get or create the attendance record
        $attendance = \App\Models\Attendance::firstOrCreate([
            'user_id' => $teacher->id,
            'subject_code' => $request->subject_code,
            'date' => $request->date,
        ], [
            'status' => 'Absent',
            'time_in' => null,
            'excused' => false
        ]);

        // If it already has an excuse, reject
        if ($attendance->excuseSubmission) {
            return redirect()->route('teacher.excuses')->with('error', 'Excuse already submitted for this class and date.');
        }

        $attachmentPaths = [];
        if ($request->hasFile('attachments')) {
            foreach ($request->file('attachments') as $file) {
                $path = app(\App\Services\ExcuseAttachmentStorage::class)->store($file);
                $attachmentPaths[] = $path;
            }
        }

        \App\Models\ExcuseSubmission::create([
            'user_id' => $teacher->id,
            'attendance_id' => $attendance->id,
            'reason' => $request->reason,
            'description' => $request->description,
            'attachments' => empty($attachmentPaths) ? null : $attachmentPaths,
            'status' => 'pending',
        ]);

        return redirect()->route('teacher.excuses')->with('success', 'Excuse submitted successfully. It is pending administrative review.');
    }

    // ─────────────────────────────────────────
    // CLASSROOM MANAGER (UNIFIED)
    // ─────────────────────────────────────────
    public function classroomIndex(Request $request)
    {
        $teacher = Auth::user();
        $query = Subject::where('instructor_id', $teacher->id)
            ->with('schedules');

        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function($q) use ($search) {
                $q->where('code', 'like', "%{$search}%")
                  ->orWhere('name', 'like', "%{$search}%");
            });
        }

        $subjects = $query->orderBy('year_level')->orderBy('code')->get();
        return view('teacher.classroom.index', compact('subjects'));
    }

    public function classroomShow(Request $request, $subjectCode, AttendanceReportService $reportService)
    {
        $teacher = Auth::user();

        if (!$teacher) {
            abort(401, 'Unauthorized');
        }

        $subject = Subject::where('code', $subjectCode)
            ->where('instructor_id', $teacher->id)
            ->with(['schedules', 'materials'])
            ->firstOrFail();

        $filterKeys = ['date', 'date_from', 'date_to', 'status', 'student_id', 'student_name', 'session_id'];
        $requestedTab = $request->query('tab');
        $hasRecordFilters = $request->hasAny(array_merge($filterKeys, ['page']));
        $activeTab = in_array($requestedTab, ['overview', 'roster', 'records', 'sessions'], true)
            ? $requestedTab
            : ($hasRecordFilters ? 'records' : 'overview');

        // 1. Enrolled Students (scoped strictly to this class) with SQL-aggregated roster stats
        $students = $subject->getAllStudents()->sortBy('name')->values();
        if ($students->isNotEmpty()) {
            $rosterSummaries = Attendance::whereIn('user_id', $students->modelKeys())
                ->where(function ($sub) use ($subject) {
                    $sub->where('subject_id', $subject->id)
                        ->orWhere(fn ($legacy) => $legacy->whereNull('subject_id')->where('subject_code', $subject->code));
                })
                ->selectRaw("
                    user_id,
                    COUNT(*) as total_count,
                    SUM(CASE WHEN COALESCE(excused, 0) = 1 THEN 1 ELSE 0 END) as excused_count,
                    SUM(CASE WHEN COALESCE(excused, 0) = 0 AND status = 'Present' THEN 1 ELSE 0 END) as present_count,
                    SUM(CASE WHEN COALESCE(excused, 0) = 0 AND status = 'Late' THEN 1 ELSE 0 END) as late_count,
                    SUM(CASE WHEN COALESCE(excused, 0) = 0 AND status = 'Absent' THEN 1 ELSE 0 END) as absent_count,
                    SUM(CASE WHEN status IN ('Present', 'Late') THEN 1 ELSE 0 END) as present_late_count
                ")
                ->groupBy('user_id')
                ->toBase()
                ->get()
                ->keyBy('user_id');

            $this->attachAttendanceSummaries($students, $rosterSummaries);
        }

        // 2. Complete Class Attendance Stats & Recent Snapshot (strictly scoped by subject_id / code)
        $baseClassQuery = $reportService->recordsQuery(
            ['subject_id' => $subject->id, 'subject' => $subject->code],
            [$subject->code]
        );
        $classStats = $reportService->summarizeQuery($baseClassQuery);
        $recentClassRecords = (clone $baseClassQuery)->limit(5)->get();

        // 3. Filtered Paginated Attendance Records for this class (skip duplicate summary when unfiltered)
        $recordFilters = $request->only($filterKeys);
        $hasActiveRecordFilterValues = count(array_filter($recordFilters, fn ($val) => filled($val))) > 0;
        if ($hasActiveRecordFilterValues) {
            $scopedRecordFilters = array_merge($recordFilters, [
                'subject_id' => $subject->id,
                'subject' => $subject->code,
            ]);
            $filteredRecordsQuery = $reportService->recordsQuery($scopedRecordFilters, [$subject->code]);
            $filteredStats = $reportService->summarizeQuery($filteredRecordsQuery);
        } else {
            $filteredRecordsQuery = clone $baseClassQuery;
            $filteredStats = $classStats;
        }
        $attendanceRecords = $filteredRecordsQuery
            ->paginate(20)
            ->appends(array_merge($recordFilters, ['tab' => 'records']));

        // 4. Class Attendance Sessions (QR + assistant-hosted sessions for this subject)
        $attendanceSessions = AttendanceSession::where('subject_code', $subject->code)
            ->with('creator')
            ->withCount([
                'attendances' => fn ($q) => $q->where(function ($sub) use ($subject) {
                    $sub->where('subject_id', $subject->id)
                        ->orWhere(fn ($legacy) => $legacy->whereNull('subject_id')->where('subject_code', $subject->code));
                }),
            ])
            ->orderByDesc('created_at')
            ->limit(50)
            ->get();

        $studentAssistants = $subject->studentAssistantAssignments()
            ->with('student')->orderByDesc('created_at')->get();
        $occupiedStudentIds = $studentAssistants
            ->filter(fn ($assignment) => $assignment->active_slot !== null
                && $assignment->revoked_at === null
                && $assignment->expires_at >= now())
            ->pluck('student_id');
        $eligibleAssistantStudents = $students
            ->filter(fn ($student) => $student->isActive() && !$occupiedStudentIds->contains($student->id));
        $availableAssistantSlots = max(0, 2 - $occupiedStudentIds->count());

        return view('teacher.classroom.show', compact(
            'subject',
            'students',
            'activeTab',
            'classStats',
            'filteredStats',
            'recentClassRecords',
            'attendanceRecords',
            'recordFilters',
            'attendanceSessions',
            'studentAssistants',
            'eligibleAssistantStudents',
            'availableAssistantSlots'
        ));
    }

    public function classroomStoreAttendance(Request $request, $subjectCode)
    {
        $teacher = Auth::user();
        $subject = Subject::where('code', $subjectCode)
            ->where('instructor_id', $teacher->id)
            ->firstOrFail();

        $request->validate([
            'date' => 'required|date',
            'attendance' => 'required|array',
            'attendance.*' => 'required|string|in:Present,Late,Absent,Excused,present,late,absent,excused',
        ]);

        $allowedStudentIds = $subject->getAllStudents()
            ->where('role', 'student')
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();
        $submittedStudentIds = array_map('intval', array_keys($request->attendance));
        if (array_diff($submittedStudentIds, $allowedStudentIds)) {
            abort(403, 'Attendance can only be recorded for students enrolled in this subject.');
        }

        $count = 0;
        DB::transaction(function () use ($request, $subject, &$count) {
            foreach ($request->attendance as $userId => $status) {
                $statusNormalized = ucfirst(strtolower($status));

                $updateData = [
                    'subject_id' => $subject->id,
                    'subject_code' => $subject->code,
                    'subject_name' => $subject->name,
                    'status' => $statusNormalized,
                    'method' => 'manual',
                ];

                if ($statusNormalized === 'Excused') {
                    $updateData['excused'] = true;
                } elseif ($statusNormalized !== 'Absent') {
                    $updateData['excused'] = false;
                    $updateData['excuse_note'] = null;
                }

                Attendance::updateOrCreateRecord(
                    [
                        'user_id' => (int) $userId,
                        'subject_id' => $subject->id,
                        'subject_code' => $subject->code,
                        'date' => $request->date,
                    ],
                    $updateData
                );
                $count++;
            }
        });

        return redirect()
            ->route('teacher.classroom.show', ['subjectCode' => $subject->code, 'tab' => 'records', 'date' => $request->date])
            ->with('success', "Attendance saved for {$count} student(s) on " . Carbon::parse($request->date)->format('M d, Y') . ".");
    }

    public function markAllPresent(Request $request, $subjectCode)
    {
        $teacher = Auth::user();
        $subject = Subject::where('code', $subjectCode)
            ->where('instructor_id', $teacher->id)
            ->firstOrFail();

        $request->validate([
            'date' => 'required|date',
        ]);

        $students = $subject->getAllStudents();

        $count = 0;
        DB::transaction(function () use ($students, $subject, $request, &$count) {
            foreach ($students as $student) {
                Attendance::updateOrCreateRecord(
                    [
                        'user_id' => $student->id,
                        'subject_id' => $subject->id,
                        'subject_code' => $subject->code,
                        'date' => $request->date,
                    ],
                    [
                        'subject_id' => $subject->id,
                        'subject_code' => $subject->code,
                        'subject_name' => $subject->name,
                        'status' => 'Present',
                        'method' => 'manual',
                        'excused' => false,
                        'excuse_note' => null,
                    ]
                );
                $count++;
            }
        });

        return redirect()
            ->route('teacher.classroom.show', ['subjectCode' => $subject->code, 'tab' => 'records', 'date' => $request->date])
            ->with('success', "Marked all {$count} student(s) present for " . Carbon::parse($request->date)->format('M d, Y') . ".");
    }

    public function exportStudentsCsv(Request $request)
    {
        $teacher = Auth::user();
        $teacherSubjects = $teacher->subjects()->get();
        $subjectCodes = $teacherSubjects->pluck('code')->all();
        $rosterIds = SubjectRosterService::studentIds($teacherSubjects);

        if ($rosterIds === []) {
            return Excel::download(new StudentsExport(collect()), 'students.csv', \Maatwebsite\Excel\Excel::CSV);
        }

        $query = User::where('role', 'student')
            ->whereIn('id', $rosterIds);

        if ($request->filled('search')) {
            $search = strtolower($request->search);
            $query->where(function ($q) use ($search) {
                $q->where('name', 'LIKE', "%{$search}%")
                  ->orWhere('student_number', 'LIKE', "%{$search}%");
            });
        }

        $students = $query->get();
        if ($students->isNotEmpty()) {
            $summaries = $this->fetchTeacherStudentSummaries($students->modelKeys(), $subjectCodes);
            $this->attachAttendanceSummaries($students, $summaries);
        }

        return Excel::download(new StudentsExport($students), 'students.csv', \Maatwebsite\Excel\Excel::CSV);
    }

    public function exportAttendanceCsv(Request $request, AttendanceReportService $reportService)
    {
        [, $subjectCodes] = $this->authorizeAttendanceFilters($request, $request->user());

        $logs = $reportService->recordsQuery($request->query(), $subjectCodes)->get();

        return Excel::download(new AttendanceExport($logs), 'attendance.csv', \Maatwebsite\Excel\Excel::CSV);
    }

    public function exportAttendanceExcel(Request $request, AttendanceReportService $reportService)
    {
        [, $subjectCodes] = $this->authorizeAttendanceFilters($request, $request->user());
        $records = $reportService->recordsQuery($request->query(), $subjectCodes)->lazy();

        return $reportService->downloadRecordsExcel($records);
    }

    public function corrections(Request $request)
    {
        return $this->renderRequestsHub($request, 'corrections');
    }
}
