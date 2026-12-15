<?php

namespace App\Http\Controllers;

use App\Models\AcademicYear;
use App\Models\User;
use App\Models\Attendance;
use App\Models\AttendanceQrToken;
use App\Models\AttendanceSession;
use App\Models\Subject;
use App\Models\ClassSchedule;
use App\Models\Notification;
use App\Models\Holiday;
use App\Models\ExcuseSubmission;
use App\Events\NotificationSent;
use App\View\Composers\SidebarComposer;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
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
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class TeacherController extends Controller
{
    // ─────────────────────────────────────────
    // TEACHER DASHBOARD
    // ─────────────────────────────────────────
    public function index(Request $request, AnalyticsService $analyticsService)
    {

        $teacher = Auth::user();
        
        // ── Holiday & Events Calendar Data ──
        $nowManila = now('Asia/Manila');
        $calYear = filter_var($request->input('hcal_year'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1900, 'max_range' => 2200]]) ?: $nowManila->year;
        $calMonth = filter_var($request->input('hcal_month'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 12]]) ?: $nowManila->month;
        $hcalData = $analyticsService->getHolidayCalendarData($calYear, $calMonth);
        $hcalEventsMap = $hcalData['hcalEventsMap'];
        $hcalUpcoming = $hcalData['hcalUpcoming'];


        
        $data = $analyticsService->getTeacherDashboardData($request, $teacher);
        $data['calYear'] = $calYear;
        $data['calMonth'] = $calMonth;
        $data['hcalEventsMap'] = $hcalEventsMap;
        $data['hcalUpcoming'] = $hcalUpcoming;

        // Lightweight active QR subject lookup for Teaching Schedule live badge & greeting summary
        $subjectCodes = collect($data['teacherSubjects'] ?? [])->pluck('code')->filter()->values();
        $data['liveSubjectCode'] = $subjectCodes->isNotEmpty()
            ? AttendanceSession::whereIn('subject_code', $subjectCodes)
                ->where('active', true)
                ->where('session_ends_at', '>', now())
                ->latest('id')
                ->value('subject_code')
            : null;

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

        $rawSemester = trim((string) $request->input('semester', ''));
        $normalizedSemester = match (strtolower($rawSemester)) {
            '1', '1st', '1st semester', 'first', 'first semester' => 1,
            '2', '2nd', '2nd semester', 'second', 'second semester' => 2,
            '3', '3rd', 'summer', 'summer term', 'midyear' => 3,
            default => $rawSemester,
        };
        $normalizedCode = is_string($request->input('code')) ? strtoupper(trim($request->input('code'))) : $request->input('code');

        $request->merge([
            'code'       => $normalizedCode,
            'semester'   => $normalizedSemester,
            'start_time' => $request->start_time ?: null,
            'end_time'   => $request->end_time ?: null,
        ]);

        $request->validate([
            'code'       => 'required|string|max:50|unique:subjects,code',
            'name'       => 'required|string|max:255',
            'year_level' => 'required|integer|between:1,4',
            'semester'   => 'required|integer|in:1,2,3',
            'units'      => 'nullable|integer|min:1|max:6',
            'days'       => 'nullable|string|max:100',
            'start_time' => 'nullable|date_format:H:i',
            'end_time'   => 'nullable|date_format:H:i|after:start_time',
            'section'    => 'required|string|max:50',
        ]);

        if (Subject::whereRaw('UPPER(code) = ?', [$normalizedCode])->exists()) {
            throw ValidationException::withMessages(['code' => 'A subject with this code already exists.']);
        }

        DB::transaction(function () use ($request, $teacher, $normalizedCode, $normalizedSemester) {
            ClassScheduleLock::acquire();
            if (Subject::whereRaw('UPPER(code) = ?', [$normalizedCode])->exists()) {
                throw ValidationException::withMessages(['code' => 'A subject with this code already exists.']);
            }
            $subject = Subject::create(array_merge($request->only([
                'name', 'units', 'section'
            ]), [
                'code'          => $normalizedCode,
                'year_level'    => (int) $request->year_level,
                'semester'      => (int) $normalizedSemester,
                'instructor_id' => $teacher->id,
            ]));

            $this->saveSubjectSchedules($subject, $request);
        }, 3);

        SidebarComposer::forgetTeacherCache((int) $teacher->id);
        AnalyticsService::forgetTeacherDashboardCache((int) $teacher->id);

        return redirect()->route('teacher.classroom.index')->with('success', 'Subject added successfully.');
    }

    public function storeAnnouncement(Request $request)
    {
        $teacher = Auth::user();
        
        $request->validate([
            'title' => 'required|string|max:255',
            'content' => 'required|string|max:5000',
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
        if ((int) $subject->instructor_id !== (int) $teacher->id) {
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
        if ((int) $subject->instructor_id !== (int) $teacher->id) {
            abort(403, 'Unauthorized access to this subject.');
        }

        $rawSemester = trim((string) $request->input('semester', ''));
        $normalizedSemester = match (strtolower($rawSemester)) {
            '1', '1st', '1st semester', 'first', 'first semester' => 1,
            '2', '2nd', '2nd semester', 'second', 'second semester' => 2,
            '3', '3rd', 'summer', 'summer term', 'midyear' => 3,
            default => $rawSemester,
        };
        $normalizedCode = is_string($request->input('code')) ? strtoupper(trim($request->input('code'))) : $request->input('code');

        $request->merge([
            'code'       => $normalizedCode,
            'semester'   => $normalizedSemester,
            'start_time' => $request->start_time ?: null,
            'end_time'   => $request->end_time ?: null,
        ]);

        $request->validate([
            'code'       => 'required|string|max:50|unique:subjects,code,'.$subject->id,
            'name'       => 'required|string|max:255',
            'year_level' => 'required|integer|between:1,4',
            'semester'   => 'required|integer|in:1,2,3',
            'units'      => 'nullable|integer|min:1|max:6',
            'days'       => 'nullable|string|max:100',
            'start_time' => 'nullable|date_format:H:i',
            'end_time'   => 'nullable|date_format:H:i|after:start_time',
            'section'    => 'required|string|max:50',
        ]);

        DB::transaction(function () use ($request, $subject, $teacher, $normalizedCode, $normalizedSemester) {
            ClassScheduleLock::acquire();
            $subject = Subject::whereKey($subject->id)->lockForUpdate()->firstOrFail();
            abort_unless((int) $subject->instructor_id === (int) $teacher->id, 403);

            if (Subject::where('id', '!=', $subject->id)->whereRaw('UPPER(code) = ?', [$normalizedCode])->exists()) {
                throw ValidationException::withMessages(['code' => 'A subject with this code already exists.']);
            }

            $data = array_merge($request->only(['name', 'units', 'section']), [
                'code'       => $normalizedCode,
                'year_level' => (int) $request->year_level,
                'semester'   => (int) $normalizedSemester,
            ]);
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

            if (($data['code'] ?? $subject->code) !== $subject->code) {
                $hasLinkedHistory = Attendance::withTrashed()->where(function ($query) use ($subject) {
                    $query->where('subject_id', $subject->id)->orWhere('subject_code', $subject->code);
                })->exists()
                    || AttendanceSession::where('subject_code', $subject->code)->exists()
                    || Warning::where('subject_code', $subject->code)->exists()
                    || Notification::where('subject_code', $subject->code)->exists();

                if ($hasLinkedHistory) {
                    throw ValidationException::withMessages(['code' => 'A subject with existing attendance, session, warning, or notification history cannot change its code.']);
                }
            }

            $subject->update($data);
            if (!$hasClassSchedules) {
                $this->saveSubjectSchedules($subject, $request);
            }
        }, 3);

        SidebarComposer::forgetTeacherCache((int) $teacher->id);
        AnalyticsService::forgetTeacherDashboardCache((int) $teacher->id);

        return redirect()->route('teacher.classroom.index')->with('success', 'Subject updated successfully.');
    }

    public function destroySubject(Subject $subject)
    {
        $teacher = Auth::user();
        
        // Verify teacher owns this subject
        if ((int) $subject->instructor_id !== (int) $teacher->id) {
            abort(403, 'Unauthorized access to this subject.');
        }

        $blockedBySchedule = false;
        $revokedAssistantUserIds = [];

        DB::transaction(function () use ($subject, $teacher, &$blockedBySchedule, &$revokedAssistantUserIds) {
            ClassScheduleLock::acquire();
            $lockedSubject = Subject::whereKey($subject->id)->lockForUpdate()->firstOrFail();
            abort_unless((int) $lockedSubject->instructor_id === (int) $teacher->id, 403);

            if (ClassSchedule::where('subject_id', $lockedSubject->id)->exists()) {
                $blockedBySchedule = true;
                return;
            }

            $activeSessionIds = AttendanceSession::where('subject_code', $lockedSubject->code)
                ->where('active', true)
                ->pluck('id');

            if ($activeSessionIds->isNotEmpty()) {
                AttendanceSession::whereIn('id', $activeSessionIds)->update([
                    'active' => false,
                    'expires_at' => now(),
                    'webauthn_challenge' => null,
                ]);
                AttendanceQrToken::whereIn('attendance_session_id', $activeSessionIds)
                    ->whereNull('invalidated_at')
                    ->update([
                        'active_session_id' => null,
                        'invalidated_at' => now(),
                    ]);
            }

            $activeAssistants = $lockedSubject->studentAssistantAssignments()
                ->whereNull('revoked_at')
                ->whereNotNull('active_slot')
                ->get();
            foreach ($activeAssistants as $assignment) {
                $assignment->forceFill([
                    'active_slot' => null,
                    'revoked_at' => now(),
                ])->save();
                $revokedAssistantUserIds[] = (int) $assignment->student_id;
            }

            $lockedSubject->delete();
        }, 3);

        if ($blockedBySchedule) {
            return back()->with('error', 'Cannot delete this subject because it has published class schedules. Contact an administrator to remove its schedules first.');
        }

        foreach (array_unique($revokedAssistantUserIds) as $sid) {
            Cache::forget("student:assistant_codes:{$sid}");
            SidebarComposer::forgetStudentCache($sid);
        }
        SidebarComposer::forgetTeacherCache((int) $teacher->id);
        AnalyticsService::forgetTeacherDashboardCache((int) $teacher->id);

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

        $path = $file->store('materials/' . $subject->id, 'public');

        try {
            $subject->materials()->create([
                'title' => $request->title,
                'description' => $request->description,
                'file_path' => $path,
                'file_type' => strtolower($file->getClientOriginalExtension()),
                'original_filename' => $originalName,
                'file_size' => $formattedSize,
            ]);
        } catch (\Throwable $e) {
            if ($path) {
                Storage::disk('public')->delete($path);
            }
            throw $e;
        }

        return redirect()->back()->with('success', 'Material uploaded successfully.');
    }

    public function destroyMaterial(Request $request, $subjectCode, \App\Models\SubjectMaterial $material)
    {
        $teacher = Auth::user();
        $subject = Subject::where('code', $subjectCode)
            ->where('instructor_id', $teacher->id)
            ->firstOrFail();

        if ((int) $material->subject_id !== (int) $subject->id) {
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
                $rawDays = strtoupper(trim((string) $request->days));
                $fullDayAliases = [
                    'MONDAY' => 'Monday', 'MON' => 'Monday',
                    'TUESDAY' => 'Tuesday', 'TUE' => 'Tuesday', 'TUES' => 'Tuesday',
                    'WEDNESDAY' => 'Wednesday', 'WED' => 'Wednesday',
                    'THURSDAY' => 'Thursday', 'THU' => 'Thursday', 'THUR' => 'Thursday', 'THURS' => 'Thursday',
                    'FRIDAY' => 'Friday', 'FRI' => 'Friday',
                    'SATURDAY' => 'Saturday', 'SAT' => 'Saturday',
                    'SUNDAY' => 'Sunday', 'SUN' => 'Sunday',
                ];

                $days = [];
                $tokens = preg_split('/[\s,\/&]+/', $rawDays, -1, PREG_SPLIT_NO_EMPTY) ?: [];
                $matchedNamedToken = false;

                foreach ($tokens as $token) {
                    if (isset($fullDayAliases[$token])) {
                        $days[] = $fullDayAliases[$token];
                        $matchedNamedToken = true;
                    }
                }

                if (!$matchedNamedToken) {
                    $compact = preg_replace('/[^A-Z]/', '', $rawDays) ?? '';
                    $dayMap = [
                        'M' => 'Monday', 'T' => 'Tuesday', 'W' => 'Wednesday',
                        'F' => 'Friday', 'S' => 'Saturday',
                    ];

                    foreach (['SUN' => 'Sunday', 'SAT' => 'Saturday', 'TH' => 'Thursday'] as $multi => $dayName) {
                        if (str_contains($compact, $multi)) {
                            $days[] = $dayName;
                            $compact = str_replace($multi, '', $compact);
                        }
                    }

                    for ($i = 0; $i < strlen($compact); $i++) {
                        $char = $compact[$i];
                        if (isset($dayMap[$char])) {
                            $days[] = $dayMap[$char];
                        }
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

        // Get students enrolled in this subject with SQL-aggregated attendance stats
        $students = $subject->getAllStudents()->sortBy('name')->values();
        if ($students->isNotEmpty()) {
            $summaries = $this->fetchTeacherStudentSummaries($students->modelKeys(), [$subject->code]);
            $this->attachAttendanceSummaries($students, $summaries);
        }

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
            abort_unless($ownedById !== null, 403, 'Unauthorized access to this class.');
        }

        $rawSubject = $request->input('subject');
        $rawSubjectCode = $request->input('subject_code');
        $requestedCode = is_scalar($rawSubject) && trim((string) $rawSubject) !== ''
            ? trim((string) $rawSubject)
            : (is_scalar($rawSubjectCode) && trim((string) $rawSubjectCode) !== '' ? trim((string) $rawSubjectCode) : null);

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

        $validated = $request->validate([
            'excuse_note' => 'nullable|string|max:500',
        ]);

        $updateData = [
            'excused' => true,
            'excuse_note' => $validated['excuse_note'] ?? $attendance->excuse_note,
            'monitoring_status' => 'inactive',
            'escaped_at' => null,
            'outside_since' => null,
            'consecutive_outside_count' => 0,
        ];
        if ($attendance->status === 'Escaped') {
            $updateData['status'] = 'Excused';
        }
        $attendance->update($updateData);

        SidebarComposer::forgetStudentCache((int) $attendance->user_id);
        SidebarComposer::forgetTeacherCache((int) $teacher->id);
        AnalyticsService::forgetTeacherDashboardCache((int) $teacher->id, $attendance->date?->toDateString());

        return back()->with('success', 'Attendance marked as excused.');
    }

    /**
     * Sanitize attendance export/preview filter inputs into safe scalar strings.
     *
     * @return array<string, string|null>
     */
    private function sanitizeAttendanceExportFilters(Request $request): array
    {
        $keys = ['date', 'date_from', 'date_to', 'status', 'subject', 'subject_id', 'student_id', 'student_name', 'session_id'];
        $filters = [];

        foreach ($keys as $key) {
            $raw = match ($key) {
                'subject' => $request->query('subject', $request->query('subject_code')),
                'student_name' => $request->query('student_name', $request->query('search')),
                default => $request->query($key),
            };
            if (!is_scalar($raw)) {
                $filters[$key] = null;
                continue;
            }
            $trimmed = trim((string) $raw);
            if ($trimmed === '') {
                $filters[$key] = null;
                continue;
            }
            if (in_array($key, ['date', 'date_from', 'date_to'], true)) {
                try {
                    $filters[$key] = Carbon::parse($trimmed)->toDateString();
                } catch (\Throwable) {
                    $filters[$key] = null;
                }
                continue;
            }
            $filters[$key] = mb_substr($trimmed, 0, 120);
        }

        return $filters;
    }

    public function exportAttendancePdf(Request $request, AttendanceReportService $reportService)
    {
        $teacher = $request->user();
        [$teacherSubjects, $subjectCodes, $scopedSubject] = $this->authorizeAttendanceFilters($request, $teacher);
        $filters = $this->sanitizeAttendanceExportFilters($request);
        $query = $reportService->recordsQuery($filters, $subjectCodes);

        $attendanceRecords = $query->limit(2000)->get();

        $options = [
            'isRemoteEnabled' => false,
            'dpi' => 150,
            'isHtml5ParserEnabled' => true,
        ];

        $pdf = Pdf::setOptions($options)
            ->setPaper('a4', 'portrait')
            ->loadView('teacher.attendance.pdf', compact('attendanceRecords', 'filters', 'teacher', 'teacherSubjects', 'scopedSubject'));

        $prefix = $scopedSubject ? strtolower($scopedSubject->code) . '-' : 'teacher-';
        $filename = $prefix . 'attendance-records-' . now('Asia/Manila')->format('Y-m-d-H-i-s') . '.pdf';
        return $pdf->download($filename);
    }

    public function previewAttendancePdf(Request $request, AttendanceReportService $reportService)
    {
        $teacher = $request->user();
        [$teacherSubjects, $subjectCodes, $scopedSubject] = $this->authorizeAttendanceFilters($request, $teacher);
        $filters = $this->sanitizeAttendanceExportFilters($request);
        $baseQuery = $reportService->recordsQuery($filters, $subjectCodes);

        $countsRow = (clone $baseQuery)
            ->setEagerLoads([])
            ->reorder()
            ->selectRaw("
                COUNT(*) as total_count,
                SUM(CASE WHEN excused = true OR status = 'Excused' THEN 1 ELSE 0 END) as excused_count,
                SUM(CASE WHEN (excused = false OR excused IS NULL) AND status = 'Present' THEN 1 ELSE 0 END) as present_count,
                SUM(CASE WHEN (excused = false OR excused IS NULL) AND status = 'Late' THEN 1 ELSE 0 END) as late_count,
                SUM(CASE WHEN (excused = false OR excused IS NULL) AND status IN ('Absent', 'Escaped') THEN 1 ELSE 0 END) as absent_count
            ")
            ->first();

        $summary = [
            'total' => (int) ($countsRow->total_count ?? 0),
            'present' => (int) ($countsRow->present_count ?? 0),
            'late' => (int) ($countsRow->late_count ?? 0),
            'absent' => (int) ($countsRow->absent_count ?? 0),
            'excused' => (int) ($countsRow->excused_count ?? 0),
        ];

        $attendanceRecords = (clone $baseQuery)->limit(10)->get();

        return view('teacher.attendance.preview', compact('attendanceRecords', 'summary', 'filters', 'teacher', 'teacherSubjects', 'scopedSubject'));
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
            $attendance->monitoring_status = 'inactive';
            $attendance->escaped_at = null;
            $attendance->outside_since = null;
            $attendance->consecutive_outside_count = 0;
        } else {
            $attendance->excused = false;
            $attendance->excuse_note = null;
            if (in_array($newStatus, ['Present', 'Late'], true)) {
                $attendance->time_in = $attendance->time_in ?: now('Asia/Manila')->format('H:i:s');
                $attendance->method = $attendance->method ?: 'manual';
                $attendance->monitoring_status = 'manual_verified';
                $attendance->escaped_at = null;
                $attendance->outside_since = null;
                $attendance->consecutive_outside_count = 0;
            } elseif ($newStatus === 'Absent') {
                $attendance->monitoring_status = 'inactive';
                $attendance->escaped_at = null;
                $attendance->outside_since = null;
                $attendance->consecutive_outside_count = 0;
            }
        }
        $attendance->save();

        SidebarComposer::forgetStudentCache((int) $attendance->user_id);
        SidebarComposer::forgetTeacherCache((int) $teacher->id);
        AnalyticsService::forgetTeacherDashboardCache((int) $teacher->id, $attendance->date?->toDateString());

        activity()
            ->performedOn($attendance)
            ->causedBy($teacher)
            ->withProperties(['reason' => $reason, 'old_status' => $oldStatus, 'new_status' => $newStatus])
            ->log("Attendance status overridden from {$oldStatus} to {$newStatus}. Reason: {$reason}");

        return response()->json([
            'success' => true,
            'message' => 'Attendance status updated successfully.',
            'status' => $newStatus,
            'excused' => (bool) $attendance->excused,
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
                SUM(CASE WHEN excused = TRUE OR status = 'Excused' THEN 1 ELSE 0 END) as excused_count,
                SUM(CASE WHEN (excused IS NULL OR excused = FALSE) AND status = 'Present' THEN 1 ELSE 0 END) as present_count,
                SUM(CASE WHEN (excused IS NULL OR excused = FALSE) AND status = 'Late' THEN 1 ELSE 0 END) as late_count,
                SUM(CASE WHEN (excused IS NULL OR excused = FALSE) AND status IN ('Absent', 'Escaped') THEN 1 ELSE 0 END) as absent_count,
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

            $student->attendance_rate = $total > 0 ? round((($present + $late + $excused) / $total) * 100) : 0;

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
                    if ($key === 'subject_code') {
                        return $this;
                    }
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
        if (is_scalar($request->input('year_level')) && trim((string) $request->input('year_level')) !== '') {
            $query->whereIn('year_level', AttendanceReportService::normalizeYearLevelValues(trim((string) $request->input('year_level'))));
        }
        if (is_scalar($request->input('semester')) && trim((string) $request->input('semester')) !== '') {
            $query->whereIn('semester', Subject::semesterUserValues(trim((string) $request->input('semester'))));
        }
        if (is_scalar($request->input('course')) && trim((string) $request->input('course')) !== '') {
            $query->where('course', trim((string) $request->input('course')));
        }
        if (is_string($request->input('search')) && trim($request->input('search')) !== '') {
            $escapedSearch = addcslashes(mb_substr(trim($request->input('search')), 0, 100), '%_\\');
            $query->where(function ($q) use ($escapedSearch) {
                $q->whereLike('name', "%{$escapedSearch}%", caseSensitive: false)
                  ->orWhereLike('student_number', "%{$escapedSearch}%", caseSensitive: false);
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
        if ((int) $note->teacher_id !== (int) Auth::id()) {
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

        $totalExcused = $records->filter(fn ($r) => (bool) $r->excused || $r->status === 'Excused')->count();
        $totalPresent = $records->filter(fn ($r) => !(bool) $r->excused && $r->status === 'Present')->count();
        $totalLate    = $records->filter(fn ($r) => !(bool) $r->excused && $r->status === 'Late')->count();
        $totalAbsent  = $records->filter(fn ($r) => !(bool) $r->excused && in_array($r->status, ['Absent', 'Escaped'], true))->count();
        $total        = $records->count();
        $rate         = $total > 0 ? round((($totalPresent + $totalLate + $totalExcused) / $total) * 100) : 0;

        $notes = \App\Models\StudentNote::where('student_id', $student->id)
            ->where('teacher_id', $teacher->id)
            ->orderBy('created_at', 'desc')
            ->get();

        return view('teacher.student-detail', compact('student','records','totalPresent','totalLate','totalAbsent','totalExcused','total','rate','teacherSubjects', 'notes'));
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

            $searchFilter = is_string($request->input('search')) ? mb_substr(trim($request->input('search')), 0, 100) : '';
            $courseFilter = is_scalar($request->input('course')) ? trim((string) $request->input('course')) : '';
            $yearFilter = is_scalar($request->input('year_level')) ? trim((string) $request->input('year_level')) : '';
            $semFilter = is_scalar($request->input('semester')) ? trim((string) $request->input('semester')) : '';

            if ($searchFilter !== '') {
                $escapedSearch = addcslashes($searchFilter, '%_\\');
                $query->where(function ($q) use ($escapedSearch) {
                    $q->whereLike('name', "%{$escapedSearch}%", caseSensitive: false)
                      ->orWhereLike('student_number', "%{$escapedSearch}%", caseSensitive: false);
                });
            }
            if ($courseFilter !== '') $query->where('course', $courseFilter);
            if ($yearFilter !== '')   $query->whereIn('year_level', AttendanceReportService::normalizeYearLevelValues($yearFilter));
            if ($semFilter !== '')    $query->whereIn('semester', Subject::semesterUserValues($semFilter));

            $students = $query->orderBy('year_level')->orderBy('course')->orderBy('name')->get();

            if ($students->isNotEmpty()) {
                $summaries = $this->fetchTeacherStudentSummaries($students->modelKeys(), $subjectCodes);
                $this->attachAttendanceSummaries($students, $summaries);
            }
        }

        $filters = [
            'search' => is_string($request->input('search')) && trim($request->input('search')) !== '' ? mb_substr(trim($request->input('search')), 0, 100) : null,
            'course' => is_scalar($request->input('course')) && trim((string) $request->input('course')) !== '' ? trim((string) $request->input('course')) : null,
            'year_level' => is_scalar($request->input('year_level')) && trim((string) $request->input('year_level')) !== '' ? trim((string) $request->input('year_level')) : null,
            'semester' => is_scalar($request->input('semester')) && trim((string) $request->input('semester')) !== '' ? trim((string) $request->input('semester')) : null,
        ];

        $options = [
            'isRemoteEnabled' => false,
            'dpi' => 150,
            'isHtml5ParserEnabled' => true,
        ];

        $pdf = Pdf::setOptions($options)
            ->setPaper('a4', 'portrait')
            ->loadView('teacher.students.pdf', compact('students', 'filters', 'teacher', 'teacherSubjects'));

        $filename = 'teacher-students-list-' . now('Asia/Manila')->format('Y-m-d-H-i-s') . '.pdf';
        return $pdf->download($filename)->setPrivate()->header('Cache-Control', 'private, no-store, max-age=0');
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

            $searchFilter = is_string($request->input('search')) ? mb_substr(trim($request->input('search')), 0, 100) : '';
            $courseFilter = is_scalar($request->input('course')) ? trim((string) $request->input('course')) : '';
            $yearFilter = is_scalar($request->input('year_level')) ? trim((string) $request->input('year_level')) : '';
            $semFilter = is_scalar($request->input('semester')) ? trim((string) $request->input('semester')) : '';

            if ($searchFilter !== '') {
                $escapedSearch = addcslashes($searchFilter, '%_\\');
                $query->where(function ($q) use ($escapedSearch) {
                    $q->whereLike('name', "%{$escapedSearch}%", caseSensitive: false)
                      ->orWhereLike('student_number', "%{$escapedSearch}%", caseSensitive: false);
                });
            }
            if ($courseFilter !== '') $query->where('course', $courseFilter);
            if ($yearFilter !== '')   $query->whereIn('year_level', AttendanceReportService::normalizeYearLevelValues($yearFilter));
            if ($semFilter !== '')    $query->whereIn('semester', Subject::semesterUserValues($semFilter));

            $students = $query->orderBy('year_level')->orderBy('course')->orderBy('name')->get();

            if ($students->isNotEmpty()) {
                $summaries = $this->fetchTeacherStudentSummaries($students->modelKeys(), $subjectCodes);
                $this->attachAttendanceSummaries($students, $summaries);
            }
        }

        $filters = [
            'search' => is_string($request->input('search')) && trim($request->input('search')) !== '' ? mb_substr(trim($request->input('search')), 0, 100) : null,
            'course' => is_scalar($request->input('course')) && trim((string) $request->input('course')) !== '' ? trim((string) $request->input('course')) : null,
            'year_level' => is_scalar($request->input('year_level')) && trim((string) $request->input('year_level')) !== '' ? trim((string) $request->input('year_level')) : null,
            'semester' => is_scalar($request->input('semester')) && trim((string) $request->input('semester')) !== '' ? trim((string) $request->input('semester')) : null,
        ];

        return view('teacher.students.preview', compact('students', 'filters', 'teacher', 'teacherSubjects'));
    }

    // ─────────────────────────────────────────
    // REPORTS
    // ─────────────────────────────────────────
    public function reports(Request $request, \App\Services\AttendanceReportService $reportService)
    {
        $teacher = Auth::user();
        [$teacherSubjects, $subjectCodes] = $this->authorizeAttendanceFilters($request, $teacher);

        $report = $reportService->generate($request->all(), $subjectCodes);

        return view('teacher.reports', array_merge($report, compact('teacherSubjects')));
    }

    public function exportPdf(Request $request, \App\Services\AttendanceReportService $reportService)
    {
        $teacher = Auth::user();
        [, $subjectCodes] = $this->authorizeAttendanceFilters($request, $teacher);

        $report = $reportService->generate($request->all(), $subjectCodes);

        $pdf = Pdf::setOptions([
            'isRemoteEnabled' => false,
            'dpi' => 150,
            'isHtml5ParserEnabled' => true,
        ])->loadView('admin.reports.pdf', $report);
        $filename = "teacher-report-{$report['type']}-" . now('Asia/Manila')->format('Y-m-d') . ".pdf";
        return $pdf->download($filename);
    }

    public function exportCsv(Request $request, \App\Services\AttendanceReportService $reportService)
    {
        $teacher = Auth::user();
        [, $subjectCodes] = $this->authorizeAttendanceFilters($request, $teacher);

        $report = $reportService->generate($request->all(), $subjectCodes);

        return $reportService->downloadCsv($report);
    }

    public function exportExcel(Request $request, \App\Services\AttendanceReportService $reportService)
    {
        [, $subjectCodes] = $this->authorizeAttendanceFilters($request, $request->user());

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

        SidebarComposer::forgetTeacherCache((int) $teacher->id);

        return response()->json(['success' => true]);
    }

    public function notifications(Request $request)
    {
        $teacher = Auth::user();
        $teacherSubjects = Subject::where('instructor_id', $teacher->id)
            ->get();
        
        $subjectCodes = $teacherSubjects->pluck('code');
        
        // Show roster students for teacher's subjects without scanning all attendance logs
        $rosterIds = SubjectRosterService::studentIds($teacherSubjects);

        // The teacher may review direct notifications addressed to them, notifications
        // sent by them, or student-addressed attendance/warning notifications for their classes
        // (never admin-addressed faculty excuses or another instructor's private notifications).
        $query = Notification::with(['user', 'sender', 'subject'])
            ->where(function ($q) use ($teacher, $subjectCodes) {
                $q->where('user_id', $teacher->id)
                  ->orWhere('sent_by', $teacher->id)
                  ->orWhere(function ($classScoped) use ($subjectCodes) {
                      $classScoped->whereIn('subject_code', $subjectCodes)
                          ->where('type', '!=', 'faculty_excuse')
                          ->whereHas('user', fn ($u) => $u->where('role', 'student'));
                  });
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
        if (is_string($request->input('type')) && trim($request->input('type')) !== '') {
            $query->where('type', trim($request->input('type')));
        }

        // Filter by user (strictly constrained to roster students or the teacher themselves)
        if ($request->filled('user_id')) {
            $requestedUid = $request->integer('user_id');
            if ($requestedUid === (int) $teacher->id || in_array($requestedUid, $rosterIds, true)) {
                $query->where('user_id', $requestedUid);
            } else {
                $query->whereRaw('1 = 0');
            }
        }

        $countsQuery = clone $query;
        $typeBreakdown = $countsQuery->reorder()
            ->selectRaw('type, COUNT(*) as cnt')
            ->groupBy('type')
            ->pluck('cnt', 'type');
        $notifCounts = [
            'warning_2' => (int) ($typeBreakdown['warning_2'] ?? 0),
            'warning_3' => (int) ($typeBreakdown['warning_3'] ?? 0),
            'warning_consecutive_3' => (int) ($typeBreakdown['warning_consecutive_3'] ?? 0),
            'custom' => (int) ($typeBreakdown['custom'] ?? 0),
        ];

        $notifications = $query->paginate(20)->withQueryString();

        $users = $rosterIds === []
            ? collect()
            : User::where('role', 'student')
                ->whereIn('id', $rosterIds)
                ->orderBy('name')
                ->get();

        return view('teacher.notifications.index', compact('notifications', 'users', 'teacherSubjects', 'notifCounts'));
    }

    public function archiveNotification(Notification $notification)
    {
        $this->authorizeTeacherNotificationRecipient($notification);
        $notification->archive();
        SidebarComposer::forgetTeacherCache((int) Auth::id());
        return response()->json(['success' => true]);
    }

    public function unarchiveNotification(Notification $notification)
    {
        $this->authorizeTeacherNotificationRecipient($notification);
        $notification->unarchive();
        SidebarComposer::forgetTeacherCache((int) Auth::id());
        return response()->json(['success' => true]);
    }

    public function deleteNotification(Notification $notification)
    {
        $this->authorizeTeacherNotificationRecipient($notification);
        $notification->delete();
        SidebarComposer::forgetTeacherCache((int) Auth::id());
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
        $subject = $teacherSubjects->firstWhere('code', $request->subject_code);
        if (!$subject || !$subject->hasStudent($student)) {
            return back()->with('error', 'This student is not enrolled in your subject.');
        }

        $subjectName = $subject->name ?: $request->subject_code;

        $messages = [
            'warning_2' => "⚠️ Warning: You have been absent for 2 consecutive sessions in {$subjectName}.",
            'warning_3' => "🚨 Final Notice: You have been absent 3 or more times in {$subjectName}.",
            'warning_consecutive_3' => "🚨 URGENT: You have been absent for 3 CONSECUTIVE sessions in {$subjectName}. YOU HAVE TO GO TO THE OSAS TO GET THE READMISSION TO ENTER MY CLASS.",
            'custom'    => $request->message ?? "You have been flagged for excessive absences in {$subjectName}.",
        ];

        $created = false;
        $notifiedParentIds = [];
        $severityRank = [
            'custom' => 1,
            'warning_2' => 2,
            'warning_3' => 3,
            'warning_consecutive_3' => 4,
        ];
        try {
            DB::transaction(function () use ($student, $request, $messages, $teacher, $severityRank, &$created, &$notifiedParentIds) {
                // Serialize all warning mutations for this student across Postgres/MySQL/SQLite
                User::whereKey($student->id)->lockForUpdate()->first();

                $existingRows = Warning::where('user_id', $student->id)
                    ->where('subject_code', $request->subject_code)
                    ->whereIn('type', array_keys($severityRank))
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get();

                if ($existingRows->isNotEmpty()) {
                    $highestExisting = $existingRows->sortByDesc(fn (Warning $w) => $severityRank[$w->type] ?? 0)->first();
                    $maxOldRank = $severityRank[$highestExisting->type] ?? 0;
                    $newRank = $severityRank[$request->type] ?? 0;
                    // Allow escalating to a strictly higher warning severity; block duplicate same/lower warning.
                    if ($newRank <= $maxOldRank) {
                        return;
                    }
                    $highestExisting->update([
                        'type' => $request->type,
                        'message' => $messages[$request->type],
                        'sent_by' => $teacher->id,
                    ]);
                } else {
                    Warning::create([
                        'user_id' => $student->id,
                        'subject_code' => $request->subject_code,
                        'type' => $request->type,
                        'message' => $messages[$request->type],
                        'sent_by' => $teacher->id,
                    ]);
                }

                Notification::create([
                    'user_id' => $student->id,
                    'sent_by' => $teacher->id,
                    'type' => $request->type,
                    'subject_code' => $request->subject_code,
                    'message' => $messages[$request->type],
                ]);

                $student->loadMissing('parents');
                foreach ($student->parents as $parent) {
                    if (!$parent->isActive() || !\App\Support\ParentNavigation::allowsInAppNotifications($parent)) {
                        continue;
                    }
                    Notification::create([
                        'user_id' => $parent->id,
                        'related_user_id' => $student->id,
                        'sent_by' => $teacher->id,
                        'type' => $request->type,
                        'subject_code' => $request->subject_code,
                        'message' => "Warning for {$student->name}: " . $messages[$request->type],
                    ]);
                    $notifiedParentIds[] = (int) $parent->id;
                }

                $created = true;
            }, 3);
        } catch (QueryException $e) {
            return back()->with('error', 'This student is already warned for this subject.');
        }

        foreach (array_unique($notifiedParentIds) as $pid) {
            SidebarComposer::forgetParentCache($pid);
        }

        if (!$created) {
            return back()->with('error', 'This student is already warned for this subject.');
        }

        SidebarComposer::forgetStudentCache((int) $student->id);

        try {
            broadcast(new NotificationSent(
                userId:  $student->id,
                message: $messages[$request->type],
                type:    $request->type
            ));
            
            // Broadcast to active parents who have not opted out of in-app notifications
            foreach ($student->parents as $parent) {
                if (!$parent->isActive() || !\App\Support\ParentNavigation::allowsInAppNotifications($parent)) {
                    continue;
                }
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

        // Check if all 3 are unexcused absences/escapes and consecutive
        if ($recentAttendance->count() >= 3 &&
            $recentAttendance->every(fn ($record) => in_array($record->status, ['Absent', 'Escaped'], true) && !$record->excused)) {

            // Check if dates are consecutive (allowing for weekends/holidays)
            $dates = $recentAttendance->pluck('date')->map(
                fn ($date) => $date instanceof \Carbon\Carbon ? $date : \Carbon\Carbon::parse($date)
            )->sort()->values();
            $isConsecutive = true;

            for ($i = 1; $i < $dates->count(); $i++) {
                // Carbon 3 diffInDays is signed; always take absolute day delta
                $daysDiff = abs($dates[$i]->diffInDays($dates[$i - 1]));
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

        // Atomically insert OSAS warning without overwriting unrelated warning types or duplicating notifications
        $created = DB::transaction(function () use ($studentId, $subjectCode, $message, $teacher): bool {
            User::whereKey($studentId)->lockForUpdate()->first();

            $exists = Warning::where('user_id', $studentId)
                ->where('subject_code', $subjectCode)
                ->where('type', 'warning_consecutive_3')
                ->lockForUpdate()
                ->exists();

            if ($exists) {
                return false;
            }

            Warning::create([
                'user_id' => $studentId,
                'subject_code' => $subjectCode,
                'type' => 'warning_consecutive_3',
                'message' => $message,
                'sent_by' => $teacher?->id,
            ]);

            return true;
        }, 3);

        if (!$created) {
            return;
        }

        // Create notification
        Notification::create([
            'user_id' => $studentId,
            'sent_by' => $teacher?->id,
            'type' => 'warning_consecutive_3',
            'subject_code' => $subjectCode,
            'message' => $message
        ]);

        if ($student) {
            $student->loadMissing('parents:users.id,users.is_active,users.deleted_at,users.notification_preferences');
            foreach ($student->parents as $parent) {
                if (!$parent->isActive()) {
                    continue;
                }
                $prefs = is_array($parent->notification_preferences) ? $parent->notification_preferences : [];
                if (($prefs['push_notifications'] ?? $prefs['in_app'] ?? $prefs['push'] ?? true) === false) {
                    continue;
                }
                Notification::create([
                    'user_id' => $parent->id,
                    'related_user_id' => $student->id,
                    'sent_by' => $teacher?->id,
                    'type' => 'warning_consecutive_3',
                    'subject_code' => $subjectCode,
                    'message' => "OSAS Warning for {$student->name}: {$message}",
                ]);
                SidebarComposer::forgetParentCache((int) $parent->id);
            }
        }

        SidebarComposer::forgetStudentCache((int) $studentId);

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
        $teacherSubjects = Subject::where('instructor_id', $teacher->id)->get();

        if (!$this->teacherHasStudentAccess($teacherSubjects, $student)) {
            abort(403, 'You do not have access to this student\'s records.');
        }

        $subjectCodes = $teacherSubjects->pluck('code');
        
        // Only show unexcused absence summary for teacher's subjects
        $summary = Attendance::with('subject')
            ->where('user_id', $student->id)
            ->whereIn('status', ['Absent', 'Escaped'])
            ->where(function ($q) {
                $q->where('excused', false)->orWhereNull('excused');
            })
            ->whereIn('subject_code', $subjectCodes)
            ->get()
            ->groupBy('subject_code')
            ->map(fn($r) => [
                'subject_code' => $r->first()->subject_code,
                'subject_name' => $r->first()->subject->name ?? $r->first()->subject_code,
                'count' => $r->count(),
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
            ->whereHas('user', fn ($u) => $u->where('role', 'student'))
            ->whereHas('attendance', function ($q) use ($subjectCodes) {
                $q->whereIn('subject_code', $subjectCodes);
            });

        $excuseQuery = (clone $excuseBaseQuery)->orderBy('created_at', 'desc');

        if ($excuseStatus && in_array($excuseStatus, ['pending', 'approved', 'rejected'], true)) {
            $excuseQuery->where('status', $excuseStatus);
        }

        if ($request->filled('student_id')) {
            $excuseQuery->where('user_id', $request->integer('student_id'));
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
        $rawDateInput = $request->input('date');
        $rawAbsentDate = is_scalar($rawDateInput) && trim((string) $rawDateInput) !== ''
            ? trim((string) $rawDateInput)
            : now('Asia/Manila')->toDateString();
        try {
            $absentDate = Carbon::parse($rawAbsentDate)->toDateString();
        } catch (\Throwable) {
            $absentDate = now('Asia/Manila')->toDateString();
        }

        $absentQuery = Attendance::with(['user', 'subject'])
            ->whereIn('status', ['Absent', 'Escaped'])
            ->where('user_id', '!=', $teacher->id)
            ->whereHas('user', fn ($u) => $u->where('role', 'student'))
            ->where('date', $absentDate)
            ->whereIn('subject_code', $subjectCodes)
            ->orderBy('created_at', 'desc');

        $yearLevelFilter = is_scalar($request->input('year_level')) ? trim((string) $request->input('year_level')) : '';
        $semesterFilter = is_scalar($request->input('semester')) ? trim((string) $request->input('semester')) : '';
        if ($yearLevelFilter !== '' || $semesterFilter !== '') {
            $absentQuery->whereHas('user', function ($u) use ($yearLevelFilter, $semesterFilter) {
                if ($yearLevelFilter !== '') {
                    $u->whereIn('year_level', AttendanceReportService::normalizeYearLevelValues($yearLevelFilter));
                }
                if ($semesterFilter !== '') {
                    $u->whereIn('semester', Subject::semesterUserValues($semesterFilter));
                }
            });
        }

        $absentRecords = $absentQuery->get();

        $absentRecordsCount = $absentRecords->count();
        $absentUnexcusedCount = $absentRecords->filter(fn ($r) => !(bool) $r->excused)->count();
        $absentExcusedCount = $absentRecords->filter(fn ($r) => (bool) $r->excused)->count();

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

        if ((int) $excuseSubmission->user_id === (int) $teacher->id || !$excuseSubmission->user?->isStudent()) {
            abort(403, 'You can only review student excuse submissions for your assigned subjects.');
        }

        if (!$excuseSubmission->attendance || !$teacherSubjects->contains($excuseSubmission->attendance->subject_code)) {
            abort(403, 'Unauthorized access to this excuse submission.');
        }

        $validated = $request->validate([
            'admin_notes' => 'nullable|string|max:500',
            'status_override' => 'nullable|string|in:keep,Excused,Present,Late',
        ]);

        $adminNotes = $validated['admin_notes'] ?? null;
        $statusOverride = $validated['status_override'] ?? 'keep';

        try {
            $result = DB::transaction(function () use ($excuseSubmission, $teacher, $adminNotes, $statusOverride) {
                $lockedSubmission = ExcuseSubmission::with(['user.parents'])
                    ->whereKey($excuseSubmission->id)
                    ->lockForUpdate()
                    ->firstOrFail();

                if (!$lockedSubmission->user?->isStudent()) {
                    abort(403, 'You can only review student excuse submissions.');
                }

                $attendance = $lockedSubmission->attendance_id
                    ? Attendance::with('subject')->whereKey($lockedSubmission->attendance_id)->lockForUpdate()->first()
                    : null;

                $ownsSubject = $attendance && (
                    ($attendance->subject_id && (int) $attendance->subject?->instructor_id === (int) $teacher->id)
                    || (!$attendance->subject_id && Subject::where('code', $attendance->subject_code)->where('instructor_id', $teacher->id)->exists())
                );
                if (!$ownsSubject) {
                    abort(403, 'Unauthorized access to this excuse submission.');
                }

                if ($lockedSubmission->status !== 'pending') {
                    return ['already_reviewed' => true];
                }

                $lockedSubmission->status = 'approved';
                $lockedSubmission->reviewed_at = now();
                $lockedSubmission->reviewed_by = $teacher->id;
                if ($adminNotes !== null) {
                    $lockedSubmission->admin_notes = $adminNotes;
                }
                $lockedSubmission->save();

                if ($attendance) {
                    $overrideToPresentOrLate = in_array($statusOverride, ['Present', 'Late'], true);
                    $attendance->excused = !$overrideToPresentOrLate;
                    $attendance->excuse_note = $overrideToPresentOrLate
                        ? null
                        : ($adminNotes ?: 'Approved by instructor ' . $teacher->name);

                    if ($statusOverride && $statusOverride !== 'keep') {
                        $attendance->status = $statusOverride;
                    } elseif (!$overrideToPresentOrLate && $attendance->status === 'Escaped') {
                        $attendance->status = 'Excused';
                    }
                    if ($overrideToPresentOrLate) {
                        $attendance->time_in = $attendance->time_in ?: now('Asia/Manila')->format('H:i:s');
                        $attendance->method = $attendance->method ?: 'manual';
                        $attendance->monitoring_status = 'manual_verified';
                    } else {
                        $attendance->monitoring_status = 'inactive';
                    }
                    $attendance->escaped_at = null;
                    $attendance->outside_since = null;
                    $attendance->consecutive_outside_count = 0;
                    $attendance->save();
                }

                return [
                    'already_reviewed' => false,
                    'submission' => $lockedSubmission,
                    'attendance' => $attendance,
                ];
            });

            if ($result['already_reviewed']) {
                return response()->json([
                    'success' => false,
                    'message' => 'This excuse submission has already been reviewed.',
                ], 409);
            }

            /** @var ExcuseSubmission $submission */
            $submission = $result['submission'];
            /** @var Attendance|null $attendance */
            $attendance = $result['attendance'];

            // Notifications
            $student = $submission->user;
            $subjectLabel = $attendance?->subject?->name ?? $attendance?->subject_code ?: 'class';
            $dateLabel = $attendance?->date?->format('M j, Y') ?? 'the scheduled date';
            $approvalMessage = "Your excuse request for {$subjectLabel} on {$dateLabel} has been approved" . ($adminNotes ? ": {$adminNotes}" : ".");

            try {
                \App\Models\Notification::create([
                    'user_id' => $submission->user_id,
                    'sent_by' => $teacher->id,
                    'type' => 'excuse_approved',
                    'subject_code' => $attendance?->subject_code,
                    'message' => $approvalMessage,
                    'is_read' => false,
                ]);
            } catch (\Throwable $e) {
                Log::warning('Student notification failed on approve: ' . $e->getMessage());
            }

            $notifiedParentIds = [];
            if ($student && $student->parents->isNotEmpty()) {
                $parentMessage = "Excuse letter for {$student->name} in {$subjectLabel} ({$dateLabel}) was approved by {$teacher->name}" . ($adminNotes ? ": {$adminNotes}" : ".");
                foreach ($student->parents as $parent) {
                    if (!$parent->isActive() || !\App\Support\ParentNavigation::allowsInAppNotifications($parent)) {
                        continue;
                    }
                    try {
                        \App\Models\Notification::create([
                            'user_id' => $parent->id,
                            'related_user_id' => $student->id,
                            'sent_by' => $teacher->id,
                            'type' => 'excuse_approved',
                            'subject_code' => $attendance?->subject_code,
                            'message' => $parentMessage,
                            'is_read' => false,
                        ]);
                        $notifiedParentIds[] = (int) $parent->id;
                    } catch (\Throwable $e) {
                        Log::warning('Parent notification failed on approve: ' . $e->getMessage());
                    }
                }
            }

            SidebarComposer::forgetTeacherCache((int) $teacher->id);
            SidebarComposer::forgetStudentCache((int) $submission->user_id);
            foreach (array_unique($notifiedParentIds) as $pid) {
                SidebarComposer::forgetParentCache($pid);
            }
            AnalyticsService::forgetTeacherDashboardCache((int) $teacher->id, $attendance?->date?->toDateString());

            return response()->json([
                'success' => true,
                'message' => 'Excuse approved successfully!',
                'status' => 'approved',
                'attendance_status' => $attendance?->status,
                'excused' => (bool) ($attendance?->excused ?? false),
            ]);
        } catch (ValidationException|HttpExceptionInterface $e) {
            throw $e;
        } catch (\Throwable $e) {
            Log::error('Excuse approval error', [
                'teacher_id' => $teacher->id,
                'excuse_id' => $excuseSubmission->id,
                'error' => $e->getMessage(),
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Unable to approve excuse submission right now. Please try again.',
            ], 500);
        }
    }

    public function rejectExcuse(Request $request, ExcuseSubmission $excuseSubmission)
    {
        $teacher = Auth::user();
        $teacherSubjects = Subject::where('instructor_id', $teacher->id)
            ->pluck('code');

        if ((int) $excuseSubmission->user_id === (int) $teacher->id || !$excuseSubmission->user?->isStudent()) {
            abort(403, 'You can only review student excuse submissions for your assigned subjects.');
        }

        // Verify teacher has access to this excuse submission
        if (!$excuseSubmission->attendance || !$teacherSubjects->contains($excuseSubmission->attendance->subject_code)) {
            abort(403, 'Unauthorized access to this excuse submission.');
        }

        $validated = $request->validate([
            'admin_notes' => 'required|string|max:500',
        ]);

        $adminNotes = $validated['admin_notes'];

        try {
            $result = DB::transaction(function () use ($excuseSubmission, $teacher, $adminNotes) {
                $lockedSubmission = ExcuseSubmission::with(['user.parents'])
                    ->whereKey($excuseSubmission->id)
                    ->lockForUpdate()
                    ->firstOrFail();

                if (!$lockedSubmission->user?->isStudent()) {
                    abort(403, 'You can only review student excuse submissions.');
                }

                $attendance = $lockedSubmission->attendance_id
                    ? Attendance::with('subject')->whereKey($lockedSubmission->attendance_id)->lockForUpdate()->first()
                    : null;

                $ownsSubject = $attendance && (
                    ($attendance->subject_id && (int) $attendance->subject?->instructor_id === (int) $teacher->id)
                    || (!$attendance->subject_id && Subject::where('code', $attendance->subject_code)->where('instructor_id', $teacher->id)->exists())
                );
                if (!$ownsSubject) {
                    abort(403, 'Unauthorized access to this excuse submission.');
                }

                if ($lockedSubmission->status !== 'pending') {
                    return ['already_reviewed' => true];
                }

                $lockedSubmission->update([
                    'status' => 'rejected',
                    'reviewed_at' => now(),
                    'reviewed_by' => $teacher->id,
                    'admin_notes' => $adminNotes,
                ]);

                if ($attendance) {
                    if ($attendance->status === 'Excused') {
                        $attendance->status = 'Absent';
                    }
                    $attendance->excused = false;
                    $attendance->excuse_note = 'Rejected: ' . $adminNotes;
                    $attendance->save();
                }

                return [
                    'already_reviewed' => false,
                    'submission' => $lockedSubmission,
                    'attendance' => $attendance,
                ];
            });

            if ($result['already_reviewed']) {
                return response()->json([
                    'success' => false,
                    'message' => 'This excuse submission has already been reviewed.',
                ], 409);
            }

            /** @var ExcuseSubmission $submission */
            $submission = $result['submission'];
            /** @var Attendance|null $attendance */
            $attendance = $result['attendance'];

            $student = $submission->user;
            $subjectCode = $attendance?->subject_code ?: 'Class';
            $dateLabel = $attendance?->date?->format('M j, Y') ?? 'the scheduled date';
            $rejectMessage = "Your excuse for {$subjectCode} on {$dateLabel} was declined. Reason: {$adminNotes}";

            try {
                \App\Models\Notification::create([
                    'user_id' => $submission->user_id,
                    'sent_by' => $teacher->id,
                    'subject_code' => $attendance?->subject_code,
                    'type' => 'warning_2',
                    'message' => $rejectMessage,
                    'is_read' => false,
                ]);
            } catch (\Throwable $notifError) {
                Log::warning('Notification creation failed on reject: ' . $notifError->getMessage());
            }

            $notifiedParentIds = [];
            if ($student && $student->parents->isNotEmpty()) {
                $parentRejectMessage = "Excuse letter for {$student->name} in {$subjectCode} ({$dateLabel}) was declined by {$teacher->name}. Reason: {$adminNotes}";
                foreach ($student->parents as $parent) {
                    if (!$parent->isActive() || !\App\Support\ParentNavigation::allowsInAppNotifications($parent)) {
                        continue;
                    }
                    try {
                        \App\Models\Notification::create([
                            'user_id' => $parent->id,
                            'related_user_id' => $student->id,
                            'sent_by' => $teacher->id,
                            'subject_code' => $attendance?->subject_code,
                            'type' => 'warning_2',
                            'message' => $parentRejectMessage,
                            'is_read' => false,
                        ]);
                        $notifiedParentIds[] = (int) $parent->id;
                    } catch (\Throwable $e) {
                        Log::warning('Parent notification failed on reject: ' . $e->getMessage());
                    }
                }
            }

            SidebarComposer::forgetTeacherCache((int) $teacher->id);
            SidebarComposer::forgetStudentCache((int) $submission->user_id);
            foreach (array_unique($notifiedParentIds) as $pid) {
                SidebarComposer::forgetParentCache($pid);
            }
            AnalyticsService::forgetTeacherDashboardCache((int) $teacher->id, $attendance?->date?->toDateString());

            return response()->json([
                'success' => true,
                'message' => 'Excuse rejected with feedback.',
                'status' => 'rejected',
            ]);
        } catch (ValidationException|HttpExceptionInterface $e) {
            throw $e;
        } catch (\Throwable $e) {
            Log::error('Excuse reject error', [
                'teacher_id' => $teacher->id,
                'excuse_id' => $excuseSubmission->id,
                'error' => $e->getMessage(),
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Unable to reject excuse submission right now. Please try again.',
            ], 500);
        }
    }

    public function bulkApproveExcuses(Request $request)
    {
        $teacher = Auth::user();
        $teacherSubjects = Subject::where('instructor_id', $teacher->id)->pluck('code');

        $validated = $request->validate([
            'ids' => 'required|array|min:1|max:100',
            'ids.*' => 'integer|exists:excuse_submissions,id',
            'admin_notes' => 'nullable|string|max:500',
            'status_override' => 'nullable|string|in:keep,Excused,Present,Late',
        ]);

        $adminNotes = $validated['admin_notes'] ?? 'Approved by teacher';
        $statusOverride = $validated['status_override'] ?? 'keep';

        try {
            $approvedCount = 0;
            $affectedStudentIds = [];
            $affectedParentIds = [];
            $affectedDates = [];
            $notificationsToInsert = [];
            $now = now();

            DB::transaction(function () use ($validated, $teacher, $teacherSubjects, $adminNotes, $statusOverride, $now, &$approvedCount, &$affectedStudentIds, &$affectedParentIds, &$affectedDates, &$notificationsToInsert) {
                $submissions = ExcuseSubmission::with(['user.parents'])
                    ->whereIn('id', $validated['ids'])
                    ->where('user_id', '!=', $teacher->id)
                    ->whereHas('user', fn ($u) => $u->where('role', 'student'))
                    ->where('status', 'pending')
                    ->whereHas('attendance', function ($q) use ($teacherSubjects) {
                        $q->whereIn('subject_code', $teacherSubjects);
                    })
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get();

                $attendanceIds = $submissions->pluck('attendance_id')->filter()->unique()->values()->all();
                $lockedAttendances = $attendanceIds !== []
                    ? Attendance::with('subject')->whereIn('id', $attendanceIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id')
                    : collect();

                $overrideToPresentOrLate = in_array($statusOverride, ['Present', 'Late'], true);

                foreach ($submissions as $submission) {
                    $submission->status = 'approved';
                    $submission->reviewed_at = $now;
                    $submission->reviewed_by = $teacher->id;
                    $submission->admin_notes = $adminNotes;
                    $submission->save();

                    /** @var Attendance|null $attendance */
                    $attendance = $submission->attendance_id ? $lockedAttendances->get($submission->attendance_id) : null;
                    if ($attendance) {
                        $attendance->excused = !$overrideToPresentOrLate;
                        $attendance->excuse_note = $overrideToPresentOrLate ? null : $adminNotes;
                        if ($statusOverride && $statusOverride !== 'keep') {
                            $attendance->status = $statusOverride;
                        } elseif (!$overrideToPresentOrLate && $attendance->status === 'Escaped') {
                            $attendance->status = 'Excused';
                        }
                        if ($overrideToPresentOrLate) {
                            $attendance->time_in = $attendance->time_in ?: now('Asia/Manila')->format('H:i:s');
                            $attendance->method = $attendance->method ?: 'manual';
                            $attendance->monitoring_status = 'manual_verified';
                        } else {
                            $attendance->monitoring_status = 'inactive';
                        }
                        $attendance->escaped_at = null;
                        $attendance->outside_since = null;
                        $attendance->consecutive_outside_count = 0;
                        $attendance->save();

                        if ($attendance->date) {
                            $affectedDates[] = $attendance->date->toDateString();
                        }
                    }

                    $affectedStudentIds[] = (int) $submission->user_id;
                    $student = $submission->user;
                    $subjectName = $attendance?->subject?->name ?? $attendance?->subject_code ?? 'class';
                    $notificationsToInsert[] = [
                        'user_id' => $submission->user_id,
                        'related_user_id' => null,
                        'sent_by' => $teacher->id,
                        'type' => 'excuse_approved',
                        'subject_code' => $attendance?->subject_code,
                        'message' => "Your excuse request for {$subjectName} has been approved.",
                        'is_read' => false,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];

                    if ($student && $student->parents->isNotEmpty()) {
                        foreach ($student->parents as $p) {
                            if (!$p->isActive() || !\App\Support\ParentNavigation::allowsInAppNotifications($p)) {
                                continue;
                            }
                            $affectedParentIds[] = (int) $p->id;
                            $notificationsToInsert[] = [
                                'user_id' => $p->id,
                                'related_user_id' => $student->id,
                                'sent_by' => $teacher->id,
                                'type' => 'excuse_approved',
                                'subject_code' => $attendance?->subject_code,
                                'message' => "Excuse for {$student->name} in {$subjectName} was approved.",
                                'is_read' => false,
                                'created_at' => $now,
                                'updated_at' => $now,
                            ];
                        }
                    }

                    $approvedCount++;
                }
            });

            if ($notificationsToInsert !== []) {
                try {
                    Notification::insert($notificationsToInsert);
                } catch (\Throwable $e) {
                    Log::warning('Bulk approve notifications failed: ' . $e->getMessage());
                }
            }

            SidebarComposer::forgetTeacherCache((int) $teacher->id);
            foreach (array_unique($affectedStudentIds) as $sid) {
                SidebarComposer::forgetStudentCache($sid);
            }
            foreach (array_unique($affectedParentIds) as $pid) {
                SidebarComposer::forgetParentCache($pid);
            }
            AnalyticsService::forgetTeacherDashboardCache((int) $teacher->id);
            foreach (array_unique($affectedDates) as $d) {
                AnalyticsService::forgetTeacherDashboardCache((int) $teacher->id, $d);
            }

            return response()->json([
                'success' => true,
                'message' => "Successfully approved {$approvedCount} excuse submission(s).",
                'count' => $approvedCount,
            ]);
        } catch (ValidationException|HttpExceptionInterface $e) {
            throw $e;
        } catch (\Throwable $e) {
            Log::error('Bulk approve error', [
                'teacher_id' => $teacher->id,
                'error' => $e->getMessage(),
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Unable to bulk approve excuses right now. Please try again.',
            ], 500);
        }
    }

    public function bulkRejectExcuses(Request $request)
    {
        $teacher = Auth::user();
        $teacherSubjects = Subject::where('instructor_id', $teacher->id)->pluck('code');

        $validated = $request->validate([
            'ids' => 'required|array|min:1|max:100',
            'ids.*' => 'integer|exists:excuse_submissions,id',
            'admin_notes' => 'required|string|max:500',
        ]);

        $adminNotes = $validated['admin_notes'];

        try {
            $rejectedCount = 0;
            $affectedStudentIds = [];
            $affectedParentIds = [];
            $affectedDates = [];
            $notificationsToInsert = [];
            $now = now();

            DB::transaction(function () use ($validated, $teacher, $teacherSubjects, $adminNotes, $now, &$rejectedCount, &$affectedStudentIds, &$affectedParentIds, &$affectedDates, &$notificationsToInsert) {
                $submissions = ExcuseSubmission::with(['user.parents'])
                    ->whereIn('id', $validated['ids'])
                    ->where('user_id', '!=', $teacher->id)
                    ->whereHas('user', fn ($u) => $u->where('role', 'student'))
                    ->where('status', 'pending')
                    ->whereHas('attendance', function ($q) use ($teacherSubjects) {
                        $q->whereIn('subject_code', $teacherSubjects);
                    })
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get();

                $attendanceIds = $submissions->pluck('attendance_id')->filter()->unique()->values()->all();
                $lockedAttendances = $attendanceIds !== []
                    ? Attendance::with('subject')->whereIn('id', $attendanceIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id')
                    : collect();

                foreach ($submissions as $submission) {
                    $submission->status = 'rejected';
                    $submission->reviewed_at = $now;
                    $submission->reviewed_by = $teacher->id;
                    $submission->admin_notes = $adminNotes;
                    $submission->save();

                    /** @var Attendance|null $attendance */
                    $attendance = $submission->attendance_id ? $lockedAttendances->get($submission->attendance_id) : null;
                    if ($attendance) {
                        if ($attendance->status === 'Excused') {
                            $attendance->status = 'Absent';
                        }
                        $attendance->excused = false;
                        $attendance->excuse_note = 'Rejected: ' . $adminNotes;
                        $attendance->save();

                        if ($attendance->date) {
                            $affectedDates[] = $attendance->date->toDateString();
                        }
                    }

                    $affectedStudentIds[] = (int) $submission->user_id;
                    $student = $submission->user;
                    $subjectName = $attendance?->subject?->name ?? $attendance?->subject_code ?? 'class';
                    $notificationsToInsert[] = [
                        'user_id' => $submission->user_id,
                        'related_user_id' => null,
                        'sent_by' => $teacher->id,
                        'type' => 'warning_2',
                        'subject_code' => $attendance?->subject_code,
                        'message' => "Your excuse request for {$subjectName} was declined: {$adminNotes}",
                        'is_read' => false,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];

                    if ($student && $student->parents->isNotEmpty()) {
                        foreach ($student->parents as $p) {
                            if (!$p->isActive() || !\App\Support\ParentNavigation::allowsInAppNotifications($p)) {
                                continue;
                            }
                            $affectedParentIds[] = (int) $p->id;
                            $notificationsToInsert[] = [
                                'user_id' => $p->id,
                                'related_user_id' => $student->id,
                                'sent_by' => $teacher->id,
                                'type' => 'warning_2',
                                'subject_code' => $attendance?->subject_code,
                                'message' => "Excuse for {$student->name} in {$subjectName} was declined: {$adminNotes}",
                                'is_read' => false,
                                'created_at' => $now,
                                'updated_at' => $now,
                            ];
                        }
                    }

                    $rejectedCount++;
                }
            });

            if ($notificationsToInsert !== []) {
                try {
                    Notification::insert($notificationsToInsert);
                } catch (\Throwable $e) {
                    Log::warning('Bulk reject notifications failed: ' . $e->getMessage());
                }
            }

            SidebarComposer::forgetTeacherCache((int) $teacher->id);
            foreach (array_unique($affectedStudentIds) as $sid) {
                SidebarComposer::forgetStudentCache($sid);
            }
            foreach (array_unique($affectedParentIds) as $pid) {
                SidebarComposer::forgetParentCache($pid);
            }
            AnalyticsService::forgetTeacherDashboardCache((int) $teacher->id);
            foreach (array_unique($affectedDates) as $d) {
                AnalyticsService::forgetTeacherDashboardCache((int) $teacher->id, $d);
            }

            return response()->json([
                'success' => true,
                'message' => "Successfully rejected {$rejectedCount} excuse submission(s).",
                'count' => $rejectedCount,
            ]);
        } catch (ValidationException|HttpExceptionInterface $e) {
            throw $e;
        } catch (\Throwable $e) {
            Log::error('Bulk reject error', [
                'teacher_id' => $teacher->id,
                'error' => $e->getMessage(),
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Unable to bulk reject excuses right now. Please try again.',
            ], 500);
        }
    }

    public function viewExcuseDetail(ExcuseSubmission $excuseSubmission)
    {
        $teacher = Auth::user();
        $teacherSubjects = Subject::where('instructor_id', $teacher->id)
            ->pluck('code');

        // Verify teacher has access to this excuse submission (student excuses on own subjects, or teacher's own excuse)
        $isOwnExcuse = (int) $excuseSubmission->user_id === (int) $teacher->id;
        $isStudentInOwnedSubject = $excuseSubmission->user?->isStudent()
            && $excuseSubmission->attendance
            && $teacherSubjects->contains($excuseSubmission->attendance->subject_code);
        if (!$isOwnExcuse && !$isStudentInOwnedSubject) {
            abort(403, 'Unauthorized access to this excuse submission.');
        }

        $excuseSubmission->load([
            'user:id,name,student_number,course,year_level,section,profile_image',
            'attendance.subject:id,code,name',
            'reviewer:id,name',
            'comments.user:id,name,role',
        ]);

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
            'excuse' => $excuseSubmission,
        ])->header('Cache-Control', 'private, no-store, max-age=0');
    }

    public function storeExcuseComment(Request $request, ExcuseSubmission $excuseSubmission)
    {
        $teacher = Auth::user();
        $teacherSubjects = Subject::where('instructor_id', $teacher->id)
            ->pluck('code');

        $isOwnExcuse = (int) $excuseSubmission->user_id === (int) $teacher->id;
        $isStudentInOwnedSubject = $excuseSubmission->user?->isStudent()
            && $excuseSubmission->attendance
            && $teacherSubjects->contains($excuseSubmission->attendance->subject_code);
        if (!$isOwnExcuse && !$isStudentInOwnedSubject) {
            abort(403, 'Unauthorized access to this excuse submission.');
        }

        $validated = $request->validate([
            'body' => 'required|string|max:1000',
        ]);

        $excuseSubmission->comments()->create([
            'user_id' => $teacher->id,
            'body' => $validated['body'],
        ]);

        if ((int) $excuseSubmission->user_id !== (int) $teacher->id) {
            try {
                Notification::create([
                    'user_id' => $excuseSubmission->user_id,
                    'sent_by' => $teacher->id,
                    'type' => 'excuse_comment',
                    'subject_code' => $excuseSubmission->attendance->subject_code,
                    'message' => "{$teacher->name} commented on your excuse request for {$excuseSubmission->attendance->subject_code}.",
                    'is_read' => false,
                ]);
                SidebarComposer::forgetStudentCache((int) $excuseSubmission->user_id);
            } catch (\Throwable $e) {
                Log::warning('Student notification failed on excuse comment: ' . $e->getMessage());
            }
        }

        return back()->with('success', 'Comment added.');
    }

    // ─────────────────────────────────────────
    // PROFILE
    // ─────────────────────────────────────────
    public function profile()
    {
        $teacher = Auth::user();
        $assignedClassesCount = Subject::where('instructor_id', $teacher->id)->count();
        $unusedRecoveryCodesCount = 0;
        $lastRecoveryGeneratedAt = null;
        try {
            $unusedRecoveryCodesCount = \App\Models\RecoveryCode::where('user_id', $teacher->id)
                ->where('used', false)
                ->count();
            $latestCreatedAt = \App\Models\RecoveryCode::where('user_id', $teacher->id)
                ->where('used', false)
                ->max('created_at');
            $lastRecoveryGeneratedAt = $latestCreatedAt ? \Carbon\Carbon::parse($latestCreatedAt) : null;
        } catch (\Throwable) {
            $unusedRecoveryCodesCount = 0;
            $lastRecoveryGeneratedAt = null;
        }

        return view('teacher.profile', compact(
            'teacher',
            'assignedClassesCount',
            'unusedRecoveryCodesCount',
            'lastRecoveryGeneratedAt'
        ));
    }

    public function updateProfile(Request $request)
    {
        $teacher = Auth::user();

        // Handle Notification Preferences Update
        if ($request->has('notif_email') || $request->has('notif_push') || !$request->has('name')) {
            $rawPrefs = $teacher->notification_preferences;
            $prefs = is_array($rawPrefs) ? $rawPrefs : [];
            
            // Only update if it's the notification form (it won't have name)
            if (!$request->has('name')) {
                $prefs['email'] = $request->boolean('notif_email');
                $prefs['push'] = $request->boolean('notif_push');
                
                $teacher->notification_preferences = $prefs;
                $teacher->save();
                
                return redirect()->route('teacher.profile')->with('success', 'Notification preferences updated!');
            }
        }

        // Email updates must go through the OTP + password verification flow (otp.email.change)
        $request->validate([
            'name' => 'required|string|max:255',
            'phone' => 'nullable|string|max:20',
            'department' => 'nullable|string|max:255',
            'position' => 'nullable|string|max:255',
            'specialization' => 'nullable|string|max:500',
        ]);

        $teacher->update($request->only([
            'name', 'phone', 'department', 'position', 'specialization'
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
        $nowManila = now('Asia/Manila');
        $year = filter_var($request->get('year'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1900, 'max_range' => 2200]]) ?: $nowManila->year;
        $month = filter_var($request->get('month'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 12]]) ?: $nowManila->month;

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
            'date' => 'required|date|after_or_equal:' . now('Asia/Manila')->toDateString(),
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

        if ((int) $holiday->created_by !== (int) $teacher->id && !$teacher->isAdmin()) {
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

        if ((int) $holiday->created_by !== (int) $teacher->id && !$teacher->isAdmin()) {
            abort(403, 'You do not have permission to remove this calendar event.');
        }

        $holiday->delete();
        return back()->with('success', 'Event removed successfully!');
    }

    public function getCalendarData(Request $request)
    {
        $nowManila = now('Asia/Manila');
        $year = filter_var($request->get('year'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1900, 'max_range' => 2200]]) ?: $nowManila->year;
        $month = filter_var($request->get('month'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 12]]) ?: $nowManila->month;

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
        $validated = $request->validate([
            'subject_code' => 'required|exists:subjects,code',
            'date' => 'required|date',
            'reason' => 'required|string|max:255',
            'description' => 'required|string|max:1000',
            'attachments' => 'nullable|array|max:5',
            'attachments.*' => 'nullable|file|mimes:jpg,jpeg,png,pdf,doc,docx|max:5120',
        ]);

        $teacher = Auth::user();

        // Ensure teacher is the instructor for this subject
        $subject = Subject::where('code', $validated['subject_code'])
            ->where('instructor_id', $teacher->id)
            ->first();
        if (!$subject) {
            abort(403, 'You are not the instructor for this subject.');
        }

        $date = Carbon::parse($validated['date'])->toDateString();

        // Pre-check before storing attachments on disk
        $existingAttendance = Attendance::withTrashed()
            ->where('user_id', $teacher->id)
            ->where('subject_code', $subject->code)
            ->where('date', $date)
            ->first();
        if ($existingAttendance && ExcuseSubmission::where('attendance_id', $existingAttendance->id)->exists()) {
            return redirect()->route('teacher.excuses')->with('error', 'Excuse already submitted for this class and date.');
        }

        $attachmentPaths = [];
        $storage = app(\App\Services\ExcuseAttachmentStorage::class);
        if ($request->hasFile('attachments')) {
            foreach ($request->file('attachments') as $file) {
                $attachmentPaths[] = $storage->store($file);
            }
        }

        try {
            $created = DB::transaction(function () use ($teacher, $subject, $date, $validated, $attachmentPaths) {
                $existingAttendance = Attendance::withTrashed()
                    ->where('user_id', $teacher->id)
                    ->where('date', $date)
                    ->where(function ($q) use ($subject) {
                        $q->where('subject_id', $subject->id)
                            ->orWhere('subject_code', $subject->code);
                    })
                    ->lockForUpdate()
                    ->first();

                if ($existingAttendance && ExcuseSubmission::where('attendance_id', $existingAttendance->id)->lockForUpdate()->exists()) {
                    return false;
                }

                $attendance = Attendance::updateOrCreateRecord([
                    'user_id' => $teacher->id,
                    'subject_id' => $subject->id,
                    'subject_code' => $subject->code,
                    'date' => $date,
                ], [
                    'subject_id' => $subject->id,
                    'subject_code' => $subject->code,
                    'subject_name' => $subject->name,
                    'academic_year_id' => AcademicYear::currentId(),
                    'status' => 'Absent',
                    'time_in' => null,
                    'excused' => false,
                ]);

                if (ExcuseSubmission::where('attendance_id', $attendance->id)->lockForUpdate()->exists()) {
                    return false;
                }

                ExcuseSubmission::create([
                    'user_id' => $teacher->id,
                    'attendance_id' => $attendance->id,
                    'reason' => $validated['reason'],
                    'description' => $validated['description'],
                    'attachments' => empty($attachmentPaths) ? null : $attachmentPaths,
                    'status' => 'pending',
                ]);

                return true;
            });
        } catch (\Throwable $e) {
            foreach ($attachmentPaths as $storedPath) {
                try {
                    Storage::disk(config('filesystems.private_uploads_disk', 'local'))->delete($storedPath);
                } catch (\Throwable) {
                }
            }
            if ($e instanceof QueryException) {
                return redirect()->route('teacher.excuses')->with('error', 'Excuse already submitted for this class and date.');
            }
            throw $e;
        }

        if (!$created) {
            foreach ($attachmentPaths as $storedPath) {
                try {
                    Storage::disk(config('filesystems.private_uploads_disk', 'local'))->delete($storedPath);
                } catch (\Throwable) {
                }
            }
            return redirect()->route('teacher.excuses')->with('error', 'Excuse already submitted for this class and date.');
        }

        // Notify active administrators about the pending faculty excuse
        try {
            $adminIds = User::where('role', 'admin')->where('is_active', true)->pluck('id');
            if ($adminIds->isNotEmpty()) {
                $now = now();
                $dateFormatted = Carbon::parse($date)->format('M j, Y');
                $adminNotifications = $adminIds->map(fn ($adminId) => [
                    'user_id' => $adminId,
                    'sent_by' => $teacher->id,
                    'type' => 'faculty_excuse',
                    'subject_code' => $subject->code,
                    'message' => "{$teacher->name} submitted a faculty excuse for {$subject->code} on {$dateFormatted}.",
                    'is_read' => false,
                    'created_at' => $now,
                    'updated_at' => $now,
                ])->all();
                Notification::insert($adminNotifications);
            }
        } catch (\Throwable $e) {
            Log::warning('Admin notification failed on faculty excuse: ' . $e->getMessage());
        }

        SidebarComposer::forgetTeacherCache((int) $teacher->id);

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

        if (is_string($request->input('search')) && trim($request->input('search')) !== '') {
            $escapedSearch = addcslashes(mb_substr(trim($request->input('search')), 0, 100), '%_\\');
            $query->where(function ($q) use ($escapedSearch) {
                $q->whereLike('code', "%{$escapedSearch}%", caseSensitive: false)
                  ->orWhereLike('name', "%{$escapedSearch}%", caseSensitive: false);
            });
        }

        $subjects = $query->orderBy('year_level')->orderBy('semester')->orderBy('code')->get();

        $nowManila = Carbon::now('Asia/Manila');
        $todayName = $nowManila->format('l');
        $todayDateStr = $nowManila->toDateString();

        $subjectCodes = $subjects->pluck('code')->filter()->values();
        $subjectIds = $subjects->pluck('id')->filter()->values();

        // Active live QR sessions across this teacher's classes (single query)
        $activeSessionCodes = $subjectCodes->isNotEmpty()
            ? AttendanceSession::whereIn('subject_code', $subjectCodes)
                ->where('active', true)
                ->where('session_ends_at', '>', now())
                ->pluck('subject_code')
                ->unique()
                ->flip()
            : collect();

        // Grouped attendance stats (overall attendance rate + today's check-ins) in a single query
        $statsByCode = collect();
        if ($subjectCodes->isNotEmpty()) {
            $rows = Attendance::query()
                ->where('user_id', '!=', $teacher->id)
                ->where(function ($q) use ($subjectIds, $subjectCodes) {
                    $q->whereIn('subject_id', $subjectIds)
                      ->orWhere(function ($legacy) use ($subjectCodes) {
                          $legacy->whereNull('subject_id')->whereIn('subject_code', $subjectCodes);
                      });
                })
                ->selectRaw(
                    "subject_code, COUNT(*) as total_logs, "
                    . "SUM(CASE WHEN status IN ('Present', 'Late', 'Excused') OR excused = TRUE THEN 1 ELSE 0 END) as attended_logs, "
                    . "SUM(CASE WHEN date = ? AND (status IN ('Present', 'Late', 'Excused') OR excused = TRUE) THEN 1 ELSE 0 END) as today_attended",
                    [$todayDateStr]
                )
                ->groupBy('subject_code')
                ->get();
            $statsByCode = $rows->keyBy('subject_code');
        }

        $overallTotalLogs = 0;
        $overallAttendedLogs = 0;

        foreach ($subjects as $subject) {
            $stat = $statsByCode->get($subject->code);
            $totalLogs = (int) ($stat->total_logs ?? 0);
            $attendedLogs = (int) ($stat->attended_logs ?? 0);
            $todayAttended = (int) ($stat->today_attended ?? 0);

            $overallTotalLogs += $totalLogs;
            $overallAttendedLogs += $attendedLogs;

            $subject->is_live_session = $activeSessionCodes->has($subject->code);
            $subject->is_scheduled_today = $subject->schedules->contains(fn ($sc) => strcasecmp((string) $sc->day, $todayName) === 0);
            $subject->roster_count = SubjectRosterService::countForSubject($subject);
            $subject->overall_rate = $totalLogs > 0 ? (int) round(($attendedLogs / $totalLogs) * 100) : null;
            $subject->today_checked_in = $todayAttended;
        }

        // Sort smartly: Live sessions first, then classes scheduled today (by start time), then year -> sem -> code
        $subjects = $subjects->sort(function ($a, $b) use ($todayName) {
            if ($a->is_live_session !== $b->is_live_session) {
                return $a->is_live_session ? -1 : 1;
            }
            if ($a->is_scheduled_today !== $b->is_scheduled_today) {
                return $a->is_scheduled_today ? -1 : 1;
            }
            if ($a->is_scheduled_today && $b->is_scheduled_today) {
                $aTime = (string) ($a->schedules->firstWhere('day', $todayName)?->start_time ?? '99:99:99');
                $bTime = (string) ($b->schedules->firstWhere('day', $todayName)?->start_time ?? '99:99:99');
                if ($aTime !== $bTime) {
                    return strcmp($aTime, $bTime);
                }
            }
            $yearCmp = ((int) $a->year_level) <=> ((int) $b->year_level);
            if ($yearCmp !== 0) return $yearCmp;
            $semCmp = ((int) $a->semester) <=> ((int) $b->semester);
            if ($semCmp !== 0) return $semCmp;
            return strcmp((string) $a->code, (string) $b->code);
        })->values();

        $classSummary = [
            'total_classes' => $subjects->count(),
            'today_classes' => $subjects->where('is_scheduled_today', true)->count(),
            'live_sessions' => $subjects->where('is_live_session', true)->count(),
            'unique_students' => $subjects->isNotEmpty() ? count(SubjectRosterService::studentIds($subjects)) : 0,
            'overall_rate' => $overallTotalLogs > 0 ? (int) round(($overallAttendedLogs / $overallTotalLogs) * 100) : null,
            'today_name' => $todayName,
            'years' => $subjects->pluck('year_level')->filter()->unique()->sort()->values()->all(),
            'semesters' => $subjects->pluck('semester')->filter()->unique()->sort()->values()->all(),
        ];

        return view('teacher.classroom.index', compact('subjects', 'classSummary'));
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
                    SUM(CASE WHEN excused = TRUE OR status = 'Excused' THEN 1 ELSE 0 END) as excused_count,
                    SUM(CASE WHEN (excused IS NULL OR excused = FALSE) AND status = 'Present' THEN 1 ELSE 0 END) as present_count,
                    SUM(CASE WHEN (excused IS NULL OR excused = FALSE) AND status = 'Late' THEN 1 ELSE 0 END) as late_count,
                    SUM(CASE WHEN (excused IS NULL OR excused = FALSE) AND status IN ('Absent', 'Escaped') THEN 1 ELSE 0 END) as absent_count,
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

        $rosterStudents = $subject->getAllStudents()
            ->where('role', 'student')
            ->keyBy('id');
        $allowedStudentIds = $rosterStudents->keys()->map(fn ($id) => (int) $id)->all();
        $submittedStudentIds = array_map('intval', array_keys($request->attendance));
        if (array_diff($submittedStudentIds, $allowedStudentIds)) {
            abort(403, 'Attendance can only be recorded for students enrolled in this subject.');
        }

        $date = Carbon::parse($request->date)->toDateString();
        $academicYearId = AcademicYear::currentId();
        $nowTime = now('Asia/Manila')->format('H:i:s');

        $count = 0;
        DB::transaction(function () use ($request, $subject, $rosterStudents, $submittedStudentIds, $date, $academicYearId, $nowTime, &$count) {
            $existingByUser = Attendance::withTrashed()
                ->whereIn('user_id', $submittedStudentIds)
                ->where('date', $date)
                ->where(function ($q) use ($subject) {
                    $q->where('subject_id', $subject->id)
                        ->orWhere('subject_code', $subject->code);
                })
                ->lockForUpdate()
                ->get()
                ->keyBy('user_id');

            foreach ($request->attendance as $userId => $status) {
                $uid = (int) $userId;
                $statusNormalized = ucfirst(strtolower($status));
                $student = $rosterStudents->get($uid);
                $existing = $existingByUser->get($uid);
                $classLabel = $student ? trim(($student->course ?? '') . ' ' . ($student->year_level ?? '')) : null;

                // Preserve authentic QR / biometric method & check-in timestamp when roll call keeps the same Present/Late status
                $preserveVerifiedCheckIn = $existing
                    && !$existing->trashed()
                    && in_array($statusNormalized, ['Present', 'Late'], true)
                    && $existing->status === $statusNormalized
                    && !empty($existing->time_in)
                    && (in_array((string) $existing->method, ['qr', 'code', 'peer_biometric', 'manual_gps', 'webauthn'], true)
                        || str_starts_with((string) $existing->method, 'qr_face'));

                $updateData = [
                    'subject_id' => $subject->id,
                    'subject_code' => $subject->code,
                    'subject_name' => $subject->name,
                    'class' => $classLabel ?: null,
                    'academic_year_id' => $academicYearId,
                    'status' => $statusNormalized,
                    'method' => $preserveVerifiedCheckIn ? $existing->method : 'manual',
                    'escaped_at' => null,
                    'outside_since' => null,
                    'consecutive_outside_count' => 0,
                ];

                if ($statusNormalized === 'Excused') {
                    $updateData['excused'] = true;
                    $updateData['time_in'] = null;
                    if ($existing && is_string($existing->excuse_note) && str_starts_with($existing->excuse_note, 'Rejected:')) {
                        $updateData['excuse_note'] = 'Marked excused by instructor';
                    }
                    $updateData['monitoring_status'] = 'inactive';
                } elseif (in_array($statusNormalized, ['Present', 'Late'], true)) {
                    $updateData['excused'] = false;
                    $updateData['excuse_note'] = null;
                    $updateData['time_in'] = $preserveVerifiedCheckIn ? $existing->time_in : ($existing?->time_in ?: $nowTime);
                    $updateData['monitoring_status'] = $preserveVerifiedCheckIn ? ($existing->monitoring_status ?: 'active') : 'manual_verified';
                } else {
                    $updateData['excused'] = false;
                    $updateData['excuse_note'] = null;
                    $updateData['time_in'] = null;
                    $updateData['monitoring_status'] = 'inactive';
                }

                Attendance::updateOrCreateRecord(
                    [
                        'user_id' => $uid,
                        'subject_id' => $subject->id,
                        'subject_code' => $subject->code,
                        'date' => $date,
                    ],
                    $updateData
                );
                $count++;
            }
        });

        foreach ($submittedStudentIds as $studentId) {
            SidebarComposer::forgetStudentCache($studentId);
        }
        SidebarComposer::forgetTeacherCache((int) $teacher->id);
        AnalyticsService::forgetTeacherDashboardCache((int) $teacher->id, $date);

        return redirect()
            ->route('teacher.classroom.show', ['subjectCode' => $subject->code, 'tab' => 'records', 'date' => $date])
            ->with('success', "Attendance saved for {$count} student(s) on " . Carbon::parse($date)->format('M d, Y') . ".");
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

        $students = $subject->getAllStudents()->where('role', 'student')->values();
        $date = Carbon::parse($request->date)->toDateString();
        $academicYearId = AcademicYear::currentId();
        $nowTime = now('Asia/Manila')->format('H:i:s');

        $count = 0;
        DB::transaction(function () use ($students, $subject, $date, $academicYearId, $nowTime, &$count) {
            $existingByUser = Attendance::withTrashed()
                ->whereIn('user_id', $students->pluck('id'))
                ->where('date', $date)
                ->where(function ($q) use ($subject) {
                    $q->where('subject_id', $subject->id)
                        ->orWhere('subject_code', $subject->code);
                })
                ->lockForUpdate()
                ->get()
                ->keyBy('user_id');

            foreach ($students as $student) {
                $existing = $existingByUser->get($student->id);
                // Preserve finalized Escaped and approved Excused rows so Mark All Present never wipes disciplinary or excuse records
                if ($existing && !$existing->trashed()
                    && ($existing->status === 'Escaped' || (bool) $existing->excused || $existing->status === 'Excused')) {
                    continue;
                }
                // Preserve already-verified Present records (QR/face/code/peer/webauthn) without clobbering time_in or method
                if ($existing && !$existing->trashed() && $existing->status === 'Present' && !empty($existing->time_in)
                    && (in_array((string) $existing->method, ['qr', 'code', 'peer_biometric', 'manual_gps', 'webauthn'], true)
                        || str_starts_with((string) $existing->method, 'qr_face'))) {
                    $count++;
                    continue;
                }

                $classLabel = trim(($student->course ?? '') . ' ' . ($student->year_level ?? ''));
                Attendance::updateOrCreateRecord(
                    [
                        'user_id' => $student->id,
                        'subject_id' => $subject->id,
                        'subject_code' => $subject->code,
                        'date' => $date,
                    ],
                    [
                        'subject_id' => $subject->id,
                        'subject_code' => $subject->code,
                        'subject_name' => $subject->name,
                        'class' => $classLabel ?: null,
                        'academic_year_id' => $academicYearId,
                        'status' => 'Present',
                        'time_in' => $existing?->time_in ?: $nowTime,
                        'method' => 'manual',
                        'excused' => false,
                        'excuse_note' => null,
                        'monitoring_status' => 'manual_verified',
                        'escaped_at' => null,
                        'outside_since' => null,
                        'consecutive_outside_count' => 0,
                    ]
                );
                $count++;
            }
        });

        foreach ($students as $student) {
            SidebarComposer::forgetStudentCache((int) $student->id);
        }
        SidebarComposer::forgetTeacherCache((int) $teacher->id);
        AnalyticsService::forgetTeacherDashboardCache((int) $teacher->id, $date);

        return redirect()
            ->route('teacher.classroom.show', ['subjectCode' => $subject->code, 'tab' => 'records', 'date' => $date])
            ->with('success', "Marked all {$count} student(s) present for " . Carbon::parse($date)->format('M d, Y') . ".");
    }

    public function exportStudentsCsv(Request $request)
    {
        $teacher = Auth::user();
        $teacherSubjects = $teacher->subjects()->get();
        $subjectCodes = $teacherSubjects->pluck('code')->all();
        $rosterIds = SubjectRosterService::studentIds($teacherSubjects);

        if ($rosterIds === []) {
            $response = Excel::download(new StudentsExport(collect()), 'students.csv', \Maatwebsite\Excel\Excel::CSV);
            $response->headers->set('Cache-Control', 'private, no-store, max-age=0');

            return $response;
        }

        $query = User::where('role', 'student')
            ->whereIn('id', $rosterIds);

        if (is_string($request->input('search')) && trim($request->input('search')) !== '') {
            $escapedSearch = addcslashes(mb_substr(trim($request->input('search')), 0, 100), '%_\\');
            $query->where(function ($q) use ($escapedSearch) {
                $q->whereLike('name', "%{$escapedSearch}%", caseSensitive: false)
                  ->orWhereLike('student_number', "%{$escapedSearch}%", caseSensitive: false);
            });
        }
        if (is_scalar($request->input('course')) && trim((string) $request->input('course')) !== '') {
            $query->where('course', trim((string) $request->input('course')));
        }
        if (is_scalar($request->input('year_level')) && trim((string) $request->input('year_level')) !== '') {
            $query->whereIn('year_level', AttendanceReportService::normalizeYearLevelValues(trim((string) $request->input('year_level'))));
        }
        if (is_scalar($request->input('semester')) && trim((string) $request->input('semester')) !== '') {
            $query->whereIn('semester', Subject::semesterUserValues(trim((string) $request->input('semester'))));
        }

        $students = $query->orderBy('year_level')->orderBy('course')->orderBy('name')->get();
        if ($students->isNotEmpty()) {
            $summaries = $this->fetchTeacherStudentSummaries($students->modelKeys(), $subjectCodes);
            $this->attachAttendanceSummaries($students, $summaries);
        }

        $response = Excel::download(new StudentsExport($students), 'students.csv', \Maatwebsite\Excel\Excel::CSV);
        $response->headers->set('Cache-Control', 'private, no-store, max-age=0');

        return $response;
    }

    public function exportAttendanceCsv(Request $request, AttendanceReportService $reportService)
    {
        [, $subjectCodes] = $this->authorizeAttendanceFilters($request, $request->user());

        $logs = $reportService->recordsQuery($request->query(), $subjectCodes)->limit(5000)->get();

        $response = Excel::download(new AttendanceExport($logs), 'attendance.csv', \Maatwebsite\Excel\Excel::CSV);
        $response->headers->set('Cache-Control', 'private, no-store, max-age=0');

        return $response;
    }

    public function exportAttendanceExcel(Request $request, AttendanceReportService $reportService)
    {
        [, $subjectCodes] = $this->authorizeAttendanceFilters($request, $request->user());
        $records = $reportService->recordsQuery($request->query(), $subjectCodes)->lazy(1000)->take(5000);

        $response = $reportService->downloadRecordsExcel($records);
        $response->headers->set('Cache-Control', 'private, no-store, max-age=0');

        return $response;
    }

    public function corrections(Request $request)
    {
        return $this->renderRequestsHub($request, 'corrections');
    }
}
