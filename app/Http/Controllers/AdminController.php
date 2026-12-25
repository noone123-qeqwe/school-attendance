<?php

namespace App\Http\Controllers;

use App\Models\AcademicYear;
use App\Models\User;
use App\Models\Attendance;
use App\Models\Subject;
use App\Models\ClassSchedule;
use App\Models\Section;
use App\Models\Notification;
use App\Models\Holiday;
use App\Events\NotificationSent;
use App\Models\Warning;
use App\Http\Requests\RegisterUserRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;
use Barryvdh\DomPDF\Facade\Pdf;
use App\Http\Controllers\Controller;
use App\Exports\AttendanceExport;
use Maatwebsite\Excel\Facades\Excel;
use App\Http\Middleware\AdminTwoFactor;
use App\Http\Middleware\EnsureAdminIpWhitelisted;
use App\Services\AnalyticsService;
use App\Services\SubjectScheduleService;
use App\Services\ClassScheduleLock;
use App\Services\LocationIntegrityService;
use App\Services\MisImport\MisNames;
use App\Services\MisImport\MisValues;
use App\Services\RosterImport\RosterReader;
use App\Services\RosterImport\RosterReport;
use App\Exceptions\MisFileRejected;
use App\Rules\ValidCoordinate;
use App\Rules\ValidStudentId;
use App\View\Composers\SidebarComposer;
use App\Http\Requests\UpdateStudentRequest;
use App\Http\Requests\SendWarningRequest;
use App\Traits\SanitizesExport;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class AdminController extends Controller
{
    use SanitizesExport;

    // ─────────────────────────────────────────
    // DASHBOARD
    // ─────────────────────────────────────────
    public function index(AnalyticsService $analyticsService)
    {
        $data = $analyticsService->getAdminDashboardData();
        $user = Auth::user();

        // Enforce sub-role visibility on cached ops telemetry (auditors do not see backups)
        if (!$user?->canViewAdminAuditLogs()) {
            $data['recentAuditLogs'] = collect();
        }
        if (!$user?->canMutateAsAdmin() && isset($data['kpi']['backupLabel'])) {
            $data['kpi']['backupLabel'] = null;
        }

        return view('admin.dashboard', $data);
    }

    public function academicOverview(AnalyticsService $analyticsService)
    {
        return view('admin.academic.overview', $analyticsService->getAcademicOverviewData());
    }

    /**
     * AJAX endpoint for date-range filtered dashboard statistics.
     */
    public function dashboardStats(Request $request)
    {
        $validated = $request->validate([
            'range' => 'nullable|in:today,yesterday,this_week,this_month,last_7_days,custom',
            'start_date' => 'nullable|date',
            'end_date' => 'nullable|date|after_or_equal:start_date',
        ]);

        $range = $validated['range'] ?? 'today';
        $today = now('Asia/Manila')->startOfDay();
        $startDate = $today->copy();
        $endDate = $today->copy();

        switch ($range) {
            case 'yesterday':
                $startDate = $today->copy()->subDay();
                $endDate = $today->copy()->subDay();
                break;
            case 'this_week':
                $startDate = $today->copy()->startOfWeek();
                $endDate = $today->copy();
                break;
            case 'this_month':
                $startDate = $today->copy()->startOfMonth();
                $endDate = $today->copy();
                break;
            case 'last_7_days':
                $startDate = $today->copy()->subDays(6);
                $endDate = $today->copy();
                break;
            case 'custom':
                $startDate = !empty($validated['start_date'])
                    ? Carbon::parse($validated['start_date'], 'Asia/Manila')->startOfDay()
                    : $today->copy();
                $endDate = !empty($validated['end_date'])
                    ? Carbon::parse($validated['end_date'], 'Asia/Manila')->startOfDay()
                    : $today->copy();
                if ($startDate->diffInDays($endDate) > 366) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Custom date range cannot exceed 366 days.',
                    ], 422);
                }
                break;
        }

        // Single sargable query for student attendance summary stats and daily chart breakdown
        $startStr = $startDate->toDateString();
        $endStr = $endDate->toDateString();

        $rows = Attendance::query()
            ->join('users', 'attendances.user_id', '=', 'users.id')
            ->where('users.role', 'student')
            ->whereNull('users.deleted_at')
            ->whereNull('attendances.deleted_at')
            ->whereBetween('attendances.date', [$startStr, $endStr])
            ->selectRaw("attendances.date, CASE WHEN attendances.status = 'Excused' OR attendances.excused = TRUE THEN 'Excused' WHEN attendances.status = 'Escaped' THEN 'Absent' ELSE attendances.status END as effective_status, COUNT(*) as total")
            ->groupBy('attendances.date', 'effective_status')
            ->toBase()
            ->get();

        $statusTotals = [];
        $chartByDay = [];
        foreach ($rows as $row) {
            $dayKey = substr((string) $row->date, 0, 10);
            $status = (string) $row->effective_status;
            $cnt = (int) $row->total;
            $statusTotals[$status] = ($statusTotals[$status] ?? 0) + $cnt;
            $chartByDay[$dayKey][$status] = ($chartByDay[$dayKey][$status] ?? 0) + $cnt;
        }

        $present = $statusTotals['Present'] ?? 0;
        $late = $statusTotals['Late'] ?? 0;
        $excused = $statusTotals['Excused'] ?? 0;
        $absent = $statusTotals['Absent'] ?? 0;
        $total = $present + $late + $excused + $absent;
        $rate = $total > 0 ? round((($present + $late + $excused) / $total) * 100) : 0;

        $chartLabels = [];
        $chartDates = [];
        $chartPresent = [];
        $chartLate = [];
        $chartExcused = [];
        $chartAbsent = [];
        $chartRecorded = [];

        $period = \Carbon\CarbonPeriod::create($startDate, $endDate);
        foreach ($period as $day) {
            $dayKey = $day->toDateString();
            $chartLabels[] = $day->format('M d');
            $chartDates[] = $dayKey;
            $dayData = $chartByDay[$dayKey] ?? [];
            $chartPresent[] = $dayData['Present'] ?? 0;
            $chartLate[] = $dayData['Late'] ?? 0;
            $chartExcused[] = $dayData['Excused'] ?? 0;
            $chartAbsent[] = $dayData['Absent'] ?? 0;
            $chartRecorded[] = array_sum($dayData);
        }

        return response()->json([
            'present' => $present,
            'late' => $late,
            'excused' => $excused,
            'absent' => $absent,
            'total' => $total,
            'rate' => $rate,
            'period' => [
                'start_date' => $startStr,
                'end_date' => $endStr,
            ],
            'chart' => [
                'labels' => $chartLabels,
                'dates' => $chartDates,
                'present' => $chartPresent,
                'late' => $chartLate,
                'excused' => $chartExcused,
                'absent' => $chartAbsent,
                'recorded' => $chartRecorded,
            ],
        ], 200, ['Cache-Control' => 'private, no-store']);
    }

    // ─────────────────────────────────────────
    // EARLY WARNINGS
    // ─────────────────────────────────────────
    public function earlyWarnings()
    {
        $warnings = \App\Models\Warning::where('type', 'chronic_absenteeism')
            ->with('user')
            ->orderBy('created_at', 'desc')
            ->paginate(20);
            
        return view('admin.early-warnings', compact('warnings'));
    }

    public function exportEarlyWarnings()
    {
        $headers = [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="early-warnings-' . now('Asia/Manila')->format('Y-m-d') . '.csv"',
            'Cache-Control' => 'private, no-store, no-cache, must-revalidate',
        ];

        $callback = function () {
            $handle = fopen('php://output', 'w');
            fputcsv($handle, ['Student Name', 'Student ID', 'Subject Code', 'Warning Message', 'Date Flagged'], ',', '"', '');

            \App\Models\Warning::where('type', 'chronic_absenteeism')
                ->with('user:id,name,student_number')
                ->orderBy('created_at', 'desc')
                ->chunk(500, function ($warnings) use ($handle) {
                    foreach ($warnings as $w) {
                        fputcsv($handle, [
                            $this->sanitizeField($w->user->name ?? 'Unknown'),
                            $this->sanitizeField($w->user->student_number ?? 'N/A'),
                            $this->sanitizeField($w->subject_code ?? 'N/A'),
                            $this->sanitizeField($w->message ?? ''),
                            $this->sanitizeField($w->created_at ? $w->created_at->format('Y-m-d H:i:s') : 'N/A'),
                        ], ',', '"', '');
                    }
                });
            fclose($handle);
        };

        return response()->stream($callback, 200, $headers);
    }



    // ─────────────────────────────────────────
    // STUDENT MANAGEMENT
    // ─────────────────────────────────────────
    public function students(Request $request)
    {
        $status = $request->get('status', 'active');
        $pendingCount = User::where('role', 'student')
            ->where('student_registration_pending', true)
            ->where(function ($q) { $q->whereNull('is_active')->orWhere('is_active', true); })
            ->count();
        $query = User::query()
            ->where('role', 'student')
            ->with('deviceBinding')
            ->withCount(['attendances as absent_count' => fn ($q) => $q->whereIn('status', ['Absent', 'Escaped'])->where(fn ($s) => $s->where('excused', false)->orWhereNull('excused'))]);

        if ($status === 'active') {
            $query->whereNull('deleted_at')->where(function($q) {
                $q->whereNull('is_active')->orWhere('is_active', true);
            })->where('student_registration_pending', false);
        } elseif ($status === 'pending') {
            $query->whereNull('deleted_at')->where(function($q) {
                $q->whereNull('is_active')->orWhere('is_active', true);
            })->where('student_registration_pending', true);
        } elseif ($status === 'deactivated') {
            $query->withTrashed()->where(function($q) {
                $q->whereNotNull('deleted_at')->orWhere('is_active', false);
            });
        } else {
            $query->withTrashed();
        }

        if (is_scalar($request->input('year_level')) && trim((string) $request->input('year_level')) !== '') $query->where('year_level', trim((string) $request->input('year_level')));
        if (is_scalar($request->input('semester')) && trim((string) $request->input('semester')) !== '')     $query->where('semester', trim((string) $request->input('semester')));
        if (is_scalar($request->input('course')) && trim((string) $request->input('course')) !== '')         $query->where('course', trim((string) $request->input('course')));
        if ($request->filled('search') && is_string($request->search)) {
            $q = addcslashes(mb_substr(trim($request->search), 0, 100), '%_\\');
            $query->where(fn($q2) => $q2
                ->whereLike('name', "%{$q}%", caseSensitive: false)
                ->orWhereLike('student_number', "%{$q}%", caseSensitive: false)
                ->orWhereLike('email', "%{$q}%", caseSensitive: false)
            );
        }

        $students = $query->orderBy('year_level')->orderBy('name')->paginate(100)->withQueryString();
        return view('admin.students.index', compact('students', 'status', 'pendingCount'));
     }

     public function createStudent()
     {
         abort_unless(Auth::user()?->canMutateAsAdmin(), 403, 'Unauthorized action. Auditors have read-only access.');
         $nextStudentId = User::previewNextStudentNumber();
         $sections = Section::query()
             ->with('course')
             ->whereHas('course', fn ($query) => $query->whereRaw('LOWER(TRIM(code)) = ?', ['bscs']))
             ->orderBy('year_level')
             ->orderBy('name')
             ->get();

         return view('admin.students.create', compact('nextStudentId', 'sections'));
     }

     public function storeStudent(RegisterUserRequest $request)
     {
         // Verify OTP email (scoped for admin_student registration)
         $verifiedEmail = session('admin_reg_email_verified');
         if (!$verifiedEmail || strtolower($verifiedEmail) !== strtolower($request->email)) {
             return back()->withInput($request->except('password', 'password_confirmation'))->withErrors(['email' => 'This email address is unverified. Please verify the student\'s email with the verification code before adding the student.']);
         }

         $section = Section::findOrFail($request->integer('section_id'));

         $maxAttempts = 5;
         $student = null;
         for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
             try {
                 $student = DB::transaction(function () use ($request, $attempt, $section) {
                     $studentNumber = (app()->environment('testing') && $request->filled('student_number') && $attempt === 1)
                         ? trim($request->student_number)
                         : User::generateStudentNumber();

                     return User::forceCreate([
                         'name'                 => trim($request->name),
                         'student_number'       => $studentNumber,
                         'email'                => strtolower(trim($request->email)),
                         'course'               => $request->course ?: 'BSCS',
                         'year_level'           => $request->year_level,
                         'semester'             => $request->semester,
                         'section'              => $section->name,
                         'password'             => Hash::make($request->password),
                         'role'                 => 'student',
                         'must_change_password' => true,
                         'email_verified_at'    => now(),
                     ]);
                 });
                 break;
             } catch (\Illuminate\Database\QueryException $e) {
                 if ($attempt < $maxAttempts && str_contains($e->getMessage(), 'student_number')) {
                     continue;
                 }
                 throw $e;
             }
         }

         // Clear the OTP session ONLY after creation succeeds
         session()->forget('admin_reg_email_verified');

         activity()
             ->performedOn($student)
             ->causedBy(Auth::user())
             ->log("Created student account: {$student->name} ({$student->student_number})");
         AnalyticsService::forgetAdminDashboardCache();

         return redirect()->route('admin.students')
             ->with('success', "Student '{$student->name}' added successfully.")
             ->with('created_student_id', $student->student_number)
             ->with('created_student_name', $student->name);
     }

     public function searchStudents(Request $request)
    {
        $query = User::where('role', 'student')
            ->with('deviceBinding')
            ->withCount(['attendances as absent_count' => fn ($q) => $q->whereIn('status', ['Absent', 'Escaped'])->where(fn ($s) => $s->where('excused', false)->orWhereNull('excused'))]);

        $status = $request->input('status', 'active');
        if ($status === 'pending') {
            $query->whereNull('deleted_at')->where(function ($q) {
                $q->whereNull('is_active')->orWhere('is_active', true);
            })->where('student_registration_pending', true);
        } elseif ($status === 'deactivated') {
            $query->withTrashed()->where(function ($q) {
                $q->whereNotNull('deleted_at')->orWhere('is_active', false);
            });
        } elseif ($status === 'all') {
            $query->withTrashed();
        } else {
            $query->whereNull('deleted_at')->where(function ($q) {
                $q->whereNull('is_active')->orWhere('is_active', true);
            })->where('student_registration_pending', false);
        }

        if (is_scalar($request->input('year_level')) && trim((string) $request->input('year_level')) !== '') $query->where('year_level', trim((string) $request->input('year_level')));
        if (is_scalar($request->input('semester')) && trim((string) $request->input('semester')) !== '')     $query->where('semester', trim((string) $request->input('semester')));
        if (is_scalar($request->input('course')) && trim((string) $request->input('course')) !== '')         $query->where('course', trim((string) $request->input('course')));
        if ($request->filled('search') && is_string($request->search)) {
            $q = addcslashes(mb_substr(trim($request->search), 0, 100), '%_\\');
            $query->where(fn($q2) => $q2
                ->whereLike('name', "%{$q}%", caseSensitive: false)
                ->orWhereLike('student_number', "%{$q}%", caseSensitive: false)
                ->orWhereLike('email', "%{$q}%", caseSensitive: false)
            );
        }

        $students = $query->orderBy('year_level')->orderBy('name')->paginate(100)->withQueryString()
            ->withPath(route('admin.students'));

        return response()->json([
            'html'       => view('admin.students._rows', compact('students'))->render(),
            'total'      => $students->total(),
            'pagination' => $students->hasPages()
                ? $students->links('pagination::bootstrap-5')->toHtml()
                : null,
        ], 200, ['Cache-Control' => 'private, no-store']);
    }

    public function approveStudentRegistration(User $student)
    {
        abort_unless($student->role === 'student', 404);
        abort_unless($student->isActive(), 422, 'Cannot approve a deactivated student account.');

        $approved = DB::transaction(function () use ($student): bool {
            $locked = User::whereKey($student->id)->lockForUpdate()->firstOrFail();
            if (!$locked->student_registration_pending) {
                return false;
            }
            $locked->forceFill(['student_registration_pending' => false])->save();
            return true;
        });

        abort_unless($approved, 409, 'This student registration is no longer pending.');

        Notification::create([
            'user_id' => $student->id,
            'sent_by' => Auth::id(),
            'type' => 'system',
            'message' => 'Your student registration has been approved by the school administration. You may now access your classes and attendance.',
            'is_read' => false,
        ]);
        SidebarComposer::forgetStudentCache((int) $student->id);
        AnalyticsService::forgetAdminDashboardCache();

        activity()
            ->performedOn($student)
            ->causedBy(Auth::user())
            ->log("Approved student registration: {$student->name} ({$student->student_number})");

        return redirect()->route('admin.students', ['status' => 'pending'])
            ->with('success', "{$student->name}'s student registration was approved.");
    }

    public function previewStudentsPdf(Request $request)
    {
        $query = User::where('role', 'student')
            ->where(fn ($q) => $q->whereNull('is_active')->orWhere('is_active', true))
            ->where('student_registration_pending', false)
            ->withCount(['attendances as absent_count' => fn ($q) => $q->whereIn('status', ['Absent', 'Escaped'])->where(fn ($s) => $s->where('excused', false)->orWhereNull('excused'))]);

        $yearFilter = is_scalar($request->input('year_level')) ? trim((string) $request->input('year_level')) : '';
        $semFilter = is_scalar($request->input('semester')) ? trim((string) $request->input('semester')) : '';
        $courseFilter = is_scalar($request->input('course')) ? trim((string) $request->input('course')) : '';
        $searchFilter = is_string($request->input('search')) ? mb_substr(trim($request->input('search')), 0, 100) : '';

        if ($yearFilter !== '')   $query->where('year_level', $yearFilter);
        if ($semFilter !== '')    $query->where('semester', $semFilter);
        if ($courseFilter !== '') $query->where('course', $courseFilter);
        if ($searchFilter !== '') {
            $escaped = addcslashes($searchFilter, '%_\\');
            $query->where(fn($q) => $q
                ->whereLike('name', "%{$escaped}%", caseSensitive: false)
                ->orWhereLike('student_number', "%{$escaped}%", caseSensitive: false)
            );
        }

        $students = $query->orderBy('year_level')->orderBy('name')->limit(500)->get();
        $filters = [
            'year_level' => $yearFilter !== '' ? $yearFilter : null,
            'semester'   => $semFilter !== '' ? $semFilter : null,
            'course'     => $courseFilter !== '' ? $courseFilter : null,
            'search'     => $searchFilter !== '' ? $searchFilter : null,
        ];

        return response()
            ->view('admin.students.preview', compact('students', 'filters'))
            ->header('Cache-Control', 'private, no-store');
    }

    public function exportStudentsPdf(Request $request)
    {
        $query = User::where('role', 'student')
            ->where(fn ($q) => $q->whereNull('is_active')->orWhere('is_active', true))
            ->where('student_registration_pending', false)
            ->withCount(['attendances as absent_count' => fn ($q) => $q->whereIn('status', ['Absent', 'Escaped'])->where(fn ($s) => $s->where('excused', false)->orWhereNull('excused'))]);

        $yearFilter = is_scalar($request->input('year_level')) ? trim((string) $request->input('year_level')) : '';
        $semFilter = is_scalar($request->input('semester')) ? trim((string) $request->input('semester')) : '';
        $courseFilter = is_scalar($request->input('course')) ? trim((string) $request->input('course')) : '';
        $searchFilter = is_string($request->input('search')) ? mb_substr(trim($request->input('search')), 0, 100) : '';

        if ($yearFilter !== '')   $query->where('year_level', $yearFilter);
        if ($semFilter !== '')    $query->where('semester', $semFilter);
        if ($courseFilter !== '') $query->where('course', $courseFilter);
        if ($searchFilter !== '') {
            $escaped = addcslashes($searchFilter, '%_\\');
            $query->where(fn($q) => $q
                ->whereLike('name', "%{$escaped}%", caseSensitive: false)
                ->orWhereLike('student_number', "%{$escaped}%", caseSensitive: false)
            );
        }

        $students = $query->orderBy('year_level')->orderBy('name')->limit(2000)->get();
        $filters = [
            'year_level' => $yearFilter !== '' ? $yearFilter : null,
            'semester'   => $semFilter !== '' ? $semFilter : null,
            'course'     => $courseFilter !== '' ? $courseFilter : null,
            'search'     => $searchFilter !== '' ? $searchFilter : null,
        ];

        $pdf = Pdf::loadView('admin.students.pdf', compact('students', 'filters'))
            ->setOption(['isRemoteEnabled' => false, 'isPhpEnabled' => false, 'isJavascriptEnabled' => false]);

        $filename = 'students-' . now('Asia/Manila')->format('Y-m-d-H-i-s') . '.pdf';
        return $pdf->download($filename)->header('Cache-Control', 'private, no-store');
    }

    public function exportStudentsCsv(Request $request)
    {
        $query = User::where('role', 'student')
            ->where(fn ($q) => $q->whereNull('is_active')->orWhere('is_active', true))
            ->where('student_registration_pending', false);

        if (is_scalar($request->input('year_level')) && trim((string) $request->input('year_level')) !== '') $query->where('year_level', trim((string) $request->input('year_level')));
        if (is_scalar($request->input('semester')) && trim((string) $request->input('semester')) !== '')     $query->where('semester', trim((string) $request->input('semester')));
        if (is_scalar($request->input('course')) && trim((string) $request->input('course')) !== '')         $query->where('course', trim((string) $request->input('course')));
        if ($request->filled('search') && is_string($request->search)) {
            $escaped = addcslashes(mb_substr(trim($request->search), 0, 100), '%_\\');
            $query->where(fn($q) => $q
                ->whereLike('name', "%{$escaped}%", caseSensitive: false)
                ->orWhereLike('student_number', "%{$escaped}%", caseSensitive: false)
            );
        }

        $students = $query->orderBy('year_level')->orderBy('name')->limit(5000)->get();

        if ($students->isNotEmpty()) {
            $ratesByUserId = collect();
            foreach (array_chunk($students->modelKeys(), 500) as $idChunk) {
                $chunkRates = Attendance::whereIn('user_id', $idChunk)
                    ->selectRaw("user_id, COUNT(*) as total_cnt, SUM(CASE WHEN status IN ('Present', 'Late', 'Excused') OR excused = TRUE THEN 1 ELSE 0 END) as attended_cnt")
                    ->groupBy('user_id')
                    ->toBase()
                    ->get()
                    ->keyBy('user_id');
                $ratesByUserId = $ratesByUserId->union($chunkRates);
            }

            foreach ($students as $student) {
                $row = $ratesByUserId->get($student->id);
                $tot = (int) ($row->total_cnt ?? 0);
                $att = (int) ($row->attended_cnt ?? 0);
                $student->attendance_rate = $tot > 0 ? round(($att / $tot) * 100) : 0;
            }
        }

        $filename = 'students-' . now('Asia/Manila')->format('Y-m-d-H-i-s') . '.csv';
        $response = Excel::download(new \App\Exports\StudentsExport($students), $filename);
        $response->headers->set('Cache-Control', 'private, no-store');
        return $response;
    }

    /**
     * Download a blank CSV template for student import.
     */
    public function downloadStudentTemplate()
    {
        $headers = [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="students_import_template.csv"',
        ];

        $callback = function () {
            $handle = fopen('php://output', 'w');
            fputcsv($handle, ['Name', 'Student Number', 'Email', 'Course', 'Year Level', 'Semester', 'Section', 'Password']);
            fclose($handle);
        };

        return response()->stream($callback, 200, $headers);
    }

    /**
     * Read an uploaded list of people. Nothing is saved when the file cannot be read.
     *
     * @param array<string, list<string>> $fields
     * @return array<int, array<string, string>>
     */
    private function readRoster(Request $request, array $fields, RosterReport $report): array
    {
        $request->validate(['csv_file' => 'required|file|max:5120'], [
            'csv_file.required' => 'Choose an Excel or CSV file.',
            'csv_file.max' => 'The file can be up to 5 MB.',
        ]);

        return app(RosterReader::class)->read((string) $request->file('csv_file')->getRealPath(), $fields, $report);
    }

    /** @param array<string, string> $row */
    private function noteUnreadStudentValues(RosterReport $report, int $number, array $row, ?int $yearLevel, ?string $semester): void
    {
        if (($row['year_level'] ?? '') !== '' && $yearLevel === null) {
            $report->noteRow($number, $row['name'], 'Year level "' . mb_substr($row['year_level'], 0, 30) . '" was not used. Use 1 to 4.');
        }
        if (($row['semester'] ?? '') !== '' && $semester === null) {
            $report->noteRow($number, $row['name'], 'Semester "' . mb_substr($row['semester'], 0, 30) . '" was not used. Use 1, 2 or Summer.');
        }
    }

    private function rosterSemester(string $text): ?string
    {
        return match (preg_replace('/(semester|sem|term)$/', '', MisValues::key($text))) {
            '1', '1st', 'first' => '1',
            '2', '2nd', 'second' => '2',
            '3', '3rd', 'third', 'summer', 'midyear' => 'Summer',
            default => null,
        };
    }

    /** Why the name and email of an imported row cannot be used. Null when they can. */
    private function rosterRowProblem(string $name, string $email): ?string
    {
        return match (true) {
            $name === '' => 'The name is missing.',
            mb_strlen($name) > 255 => 'The name is too long.',
            // Excel's plain CSV turns "ñ" into "?" or another sign when the file is read the wrong way.
            preg_match('/[?¤\x{FFFD}]/u', $name) === 1 => 'A letter in the name is damaged, often an "ñ". Correct it and save the file as Excel or as "CSV UTF-8".',
            $email === '' => 'The email is missing.',
            mb_strlen($email) > 255 || !\App\Services\OtpService::isValidGmailFormat($email) => 'The email is not a valid Gmail address.',
            default => null,
        };
    }

    private function rosterDone(string $route, string $people, int $created, int $updated, RosterReport $report, string $extra = ''): \Illuminate\Http\RedirectResponse
    {
        $skipped = $report->skippedCount();
        $message = "Import completed: {$created} new {$people} added, {$updated} updated.";
        if ($skipped > 0) {
            $message .= " {$skipped} " . ($skipped === 1 ? 'row was' : 'rows were') . ' not imported. The reasons are on this page.';
        }

        return redirect()->route($route)
            ->with($created + $updated > 0 ? 'success' : 'error', $created + $updated > 0 ? $message . $extra : "Nothing was imported. {$skipped} " . ($skipped === 1 ? 'row has' : 'rows have') . ' a problem. The reasons are on this page.')
            ->with('import_report', $report->forPage());
    }

    /**
     * Bulk import students from an Excel or CSV file.
     */
    public function importStudentsCsv(Request $request)
    {
        $report = new RosterReport();
        try {
            $rows = $this->readRoster($request, RosterReader::STUDENTS, $report);
        } catch (MisFileRejected $e) {
            return back()->with('error', $e->getMessage());
        }

        $created = 0;
        $updated = 0;
        $unassignedSections = 0;
        $usedPasswordFingerprints = [];
        $seen = [];

        $chunks = array_chunk($rows, 100, true);
        foreach ($chunks as $chunk) {
            DB::transaction(function () use ($chunk, $report, &$created, &$updated, &$unassignedSections, &$usedPasswordFingerprints, &$seen) {
                foreach ($chunk as $number => $row) {
                    $name = $row['name'];
                    $email = strtolower($row['email']);
                    if ($problem = $this->rosterRowProblem($name, $email)) {
                        $report->skip($number, $name, $problem);
                        continue;
                    }

                    $studentNumber = ($row['student_number'] ?? '') !== '' ? $row['student_number'] : null;
                    // An older account may keep the number it already has.
                    if ($studentNumber !== null && !ValidStudentId::isValid($studentNumber)
                        && !User::withTrashed()->where('student_number', $studentNumber)->exists()) {
                        $report->skip($number, $name, 'The student number "' . mb_substr($studentNumber, 0, 30) . '" is not valid. It must have 7 digits.');
                        continue;
                    }
                    $course = ($row['course'] ?? '') !== '' ? mb_substr($row['course'], 0, 50) : null;
                    $yearLevel = MisValues::yearLevel($row['year_level'] ?? '');
                    if ($yearLevel !== null && $yearLevel > 4) {
                        $yearLevel = null;
                    }
                    $semester = $this->rosterSemester($row['semester'] ?? '');
                    $sectionInput = mb_substr($row['section'] ?? '', 0, 50);
                    $plainPassword = ($row['password'] ?? '') !== '' ? $row['password'] : null;

                    $byEmail = User::withTrashed()->where('email', $email)->first();
                    $byNumber = $studentNumber !== null ? User::withTrashed()->where('student_number', $studentNumber)->first() : null;

                    // Cross-record unique conflict (email belongs to one user and student_number to another)
                    if ($byEmail && $byNumber && (int) $byEmail->id !== (int) $byNumber->id) {
                        $report->skip($number, $name, 'The email and the student number belong to two different accounts.');
                        continue;
                    }

                    $existing = $byEmail ?: $byNumber;

                    // Two people in one file must not end up in one account.
                    $first = $existing ? ($seen[$existing->id] ?? null) : null;
                    if ($first !== null && ($first['email'] !== $email || ($studentNumber !== null && $first['number'] !== null && $first['number'] !== $studentNumber))) {
                        $report->skip($number, $name, "The email or student number is also in row {$first['row']}, for another person.");
                        continue;
                    }
                    $details = ['row' => $number, 'email' => $email, 'number' => $studentNumber];

                    if ($existing) {
                        // Security check: Refuse to downgrade or overwrite existing non-student accounts (e.g. admins, teachers)
                        if ($existing->role !== 'student') {
                            $report->skip($number, $name, 'This email or number belongs to an account that is not a student.');
                            \Illuminate\Support\Facades\Log::warning("CSV Student Import skipped row for '{$email}': Account exists with elevated role '{$existing->role}'.");
                            continue;
                        }

                        // Do not silently reactivate deactivated or soft-deleted accounts via bulk CSV import
                        if ($existing->trashed() || !$existing->isActive()) {
                            $report->skip($number, $name, 'This account is deactivated or deleted. Restore it first.');
                            continue;
                        }

                        // Found by its number only: another name and email mean that the number is probably mistyped.
                        if (!$byEmail && !MisNames::maySamePerson($name, (string) $existing->name)) {
                            $report->skip($number, $name, "The student number belongs to {$existing->name}, and the name and email are both different. Check the number.");
                            continue;
                        }

                        $emailChanged = strcasecmp((string) $existing->email, $email) !== 0;

                        try {
                            DB::transaction(function () use ($existing, $name, $email, $studentNumber, $course, $yearLevel, $semester, $sectionInput, $emailChanged): void {
                                $fill = [
                                    'name'              => $name,
                                    'email'             => $email,
                                    'student_number'    => $studentNumber ?: $existing->student_number,
                                    'course'            => $course ?? $existing->course,
                                    'year_level'        => $yearLevel ?? $existing->year_level,
                                    'semester'          => $semester ?? $existing->semester,
                                    'section'           => $sectionInput !== '' ? $sectionInput : $existing->section,
                                    'email_verified_at' => $existing->email_verified_at ?? now(),
                                ];
                                if ($emailChanged) {
                                    $fill['remember_token'] = \Illuminate\Support\Str::random(60);
                                }
                                $existing->forceFill($fill)->save();
                            });
                            if ($emailChanged) {
                                $this->revokeUserSessionsAndTokens($existing);
                            }
                            $updated++;
                            $seen[$existing->id] ??= $details;
                            $this->noteUnreadStudentValues($report, $number, $row, $yearLevel, $semester);
                            if (blank($existing->section)) {
                                $unassignedSections++;
                            }
                        } catch (\Illuminate\Database\QueryException) {
                            $report->skip($number, $name, 'The row could not be saved.');
                        }
                    } else {
                        $passValidator = \Illuminate\Support\Facades\Validator::make(
                            ['password' => $plainPassword],
                            ['password' => ['required', strong_password_rule()]]
                        );
                        if ($passValidator->fails()) {
                            $report->skip($number, $name, 'A new account needs a strong password in the file.');
                            continue;
                        }

                        $passwordFingerprint = hash('sha256', (string) $plainPassword);
                        if (isset($usedPasswordFingerprints[$passwordFingerprint])) {
                            $report->skip($number, $name, 'Another row has the same password. Each new account needs its own.');
                            continue;
                        }
                        $usedPasswordFingerprints[$passwordFingerprint] = true;

                        try {
                            $createdStudent = DB::transaction(function () use ($name, $email, $studentNumber, $course, $yearLevel, $semester, $sectionInput, $plainPassword): User {
                                return User::forceCreate([
                                    'name'                 => $name,
                                    'email'                => $email,
                                    'student_number'       => $studentNumber,
                                    'course'               => $course ?? 'BSCS',
                                    'year_level'           => $yearLevel,
                                    'semester'             => $semester,
                                    'section'              => $sectionInput !== '' ? $sectionInput : null,
                                    'role'                 => 'student',
                                    'is_active'            => true,
                                    'password'             => Hash::make((string) $plainPassword),
                                    'must_change_password' => true,
                                    'email_verified_at'    => now(),
                                ]);
                            });
                            $created++;
                            $seen[$createdStudent->id] = $details;
                            if ($studentNumber === null) {
                                $report->noteRow($number, $name, "There was no student number in the file, so {$createdStudent->student_number} was given.");
                            }
                            $this->noteUnreadStudentValues($report, $number, $row, $yearLevel, $semester);
                            if (blank($createdStudent->section)) {
                                $unassignedSections++;
                            }
                        } catch (\Illuminate\Database\QueryException) {
                            $report->skip($number, $name, 'The row could not be saved.');
                        }
                    }
                }
            });
        }

        activity('system')
            ->causedBy(Auth::user())
            ->withProperties(['created' => $created, 'updated' => $updated, 'skipped' => $report->skippedCount(), 'ip' => $request->ip()])
            ->log('Imported students from a file');
        AnalyticsService::forgetAdminDashboardCache();

        $extra = $unassignedSections > 0
            ? " {$unassignedSections} imported account(s) still need a section assigned before section-based schedules can appear."
            : '';

        return $this->rosterDone('admin.students', 'students', $created, $updated, $report, $extra);
    }



    public function studentDetail(User $student)
    {
        abort_unless($student->role === 'student', 404);
        $student->load(['deviceBinding', 'parents']);
        $faceEnrollmentRecord = Auth::user()?->canMutateAsAdmin()
            ? app(\App\Services\ProfileFacePhotoService::class)->cameraEnrollmentRecord($student)
            : null;
        $records = Attendance::with('subject')
            ->where('user_id', $student->id)
            ->orderBy('date', 'desc')->get();

        $totalExcused = $records->filter(fn ($a) => (bool) $a->excused || $a->status === 'Excused')->count();
        $totalPresent = $records->filter(fn ($a) => !$a->excused && $a->status === 'Present')->count();
        $totalLate    = $records->filter(fn ($a) => !$a->excused && $a->status === 'Late')->count();
        $totalAbsent  = $records->filter(fn ($a) => !$a->excused && in_array($a->status, ['Absent', 'Escaped'], true))->count();
        $total        = $records->count();
        $rate         = $total > 0 ? round((($totalPresent + $totalLate + $totalExcused) / $total) * 100) : 0;

        $availableParents = User::where('role', 'parent')
            ->where(fn ($q) => $q->where('is_active', true)->orWhereNull('is_active'))
            ->whereNotIn('id', $student->parents->pluck('id'))
            ->orderBy('name')
            ->get(['id', 'name', 'email']);

        return view('admin.student', compact('student', 'records', 'totalPresent', 'totalLate', 'totalAbsent', 'totalExcused', 'total', 'rate', 'availableParents', 'faceEnrollmentRecord'));
    }

    public function linkParent(Request $request, User $student, \App\Services\ParentService $parentService)
    {
        abort_unless($student->role === 'student', 404);

        $request->validate([
            'parent_id' => ['required', 'integer', Rule::exists('users', 'id')->where('role', 'parent')->whereNull('deleted_at')],
        ]);

        $parent = User::where('role', 'parent')->findOrFail($request->integer('parent_id'));

        try {
            $parentService->linkDirectlyByAdmin(Auth::user(), $parent, $student);
            SidebarComposer::forgetAllAdminCaches();
            AnalyticsService::forgetAdminDashboardCache();
            activity()
                ->performedOn($student)
                ->causedBy(Auth::user())
                ->withProperties(['parent_id' => $parent->id, 'student_id' => $student->id])
                ->log("Linked parent {$parent->name} to student {$student->name}");
            return back()->with('success', "Parent account {$parent->name} has been linked to {$student->name} successfully.");
        } catch (\DomainException $e) {
            return back()->with('error', $e->getMessage());
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::error('Admin linkParent failed', ['student_id' => $student->id, 'parent_id' => $parent->id, 'exception' => get_class($e)]);
            return back()->with('error', 'Failed to link parent account. Please try again.');
        }
    }

    public function unlinkParent(User $student, User $parent, \App\Services\ParentService $parentService)
    {
        abort_unless($student->role === 'student', 404);
        abort_unless($parent->role === 'parent', 404);

        try {
            $parentService->unlink(Auth::user(), $parent, $student);
            SidebarComposer::forgetAllAdminCaches();
            AnalyticsService::forgetAdminDashboardCache();
            activity()
                ->performedOn($student)
                ->causedBy(Auth::user())
                ->withProperties(['parent_id' => $parent->id, 'student_id' => $student->id])
                ->log("Unlinked parent {$parent->name} from student {$student->name}");
            return back()->with('success', "Parent account {$parent->name} unlinked from {$student->name} successfully.");
        } catch (\DomainException $e) {
            return back()->with('error', $e->getMessage());
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::error('Admin unlinkParent failed', ['student_id' => $student->id, 'parent_id' => $parent->id, 'exception' => get_class($e)]);
            return back()->with('error', 'Failed to unlink parent account. Please try again.');
        }
    }

    public function resetDevice(User $student)
    {
        abort_unless($student->role === 'student', 404);
        $reset = app(\App\Services\DeviceBindingService::class)->resetBinding($student);
        if (!$reset) {
            return back()->with('info', "No active device binding was found for {$student->name}.");
        }

        activity('security')
            ->performedOn($student)
            ->causedBy(Auth::user())
            ->withProperties(['ip' => request()->ip()])
            ->log("Reset device binding for {$student->name}");

        return back()->with('success', "Device binding for {$student->name} has been reset successfully.");
    }

    public function lockDevice(Request $request, User $student)
    {
        abort_unless($student->role === 'student', 404);
        $validated = $request->validate([
            'reason' => 'nullable|string|max:255',
        ]);
        $reason = trim((string) ($validated['reason'] ?? '')) ?: 'Administrative freeze';
        $locked = app(\App\Services\DeviceBindingService::class)->lockBinding($student, $reason, 'admin');
        if (!$locked) {
            return back()->with('error', "No active device binding found to lock for {$student->name}.");
        }

        activity('security')
            ->performedOn($student)
            ->causedBy(Auth::user())
            ->withProperties(['reason' => $reason, 'ip' => $request->ip()])
            ->log("Admin-locked attendance device for {$student->name}");

        return back()->with('success', "Attendance device for {$student->name} has been locked.");
    }

    public function unlockDevice(User $student)
    {
        abort_unless($student->role === 'student', 404);
        $unlocked = app(\App\Services\DeviceBindingService::class)->unlockBinding($student);
        if (!$unlocked) {
            return back()->with('error', "No active device binding found to unlock for {$student->name}.");
        }

        activity('security')
            ->performedOn($student)
            ->causedBy(Auth::user())
            ->withProperties(['ip' => request()->ip()])
            ->log("Admin-unlocked attendance device for {$student->name}");

        return back()->with('success', "Attendance device for {$student->name} has been unlocked.");
    }
    // ─────────────────────────────────────────
    // WARNING SYSTEM (Admin-scoped)
    // ─────────────────────────────────────────
    public function sendWarning(SendWarningRequest $request, User $student)
    {
        abort_unless($student->role === 'student', 404);
        if (!$student->isActive()) {
            return back()->with('error', 'Cannot send an absence warning to a deactivated student account.');
        }

        $admin = Auth::user();

        // Verify student is enrolled in this subject
        $isEnrolled = $student->getAllSubjects()->contains('code', $request->subject_code);
        if (!$isEnrolled) {
            return back()->with('error', 'This student is not enrolled in the selected subject.');
        }

        $subject = Subject::where('code', $request->subject_code)->first();
        $subjectName = $subject ? $subject->name : $request->subject_code;
        $customMessage = trim((string) $request->input('message', ''));

        $messages = [
            'warning_2' => "⚠️ Warning: You have been absent for 2 consecutive sessions in {$subjectName}.",
            'warning_3' => "🚨 Final Notice: You have been absent 3 or more times in {$subjectName}.",
            'warning_consecutive_3' => "🚨 URGENT: You have been absent for 3 CONSECUTIVE sessions in {$subjectName}. YOU HAVE TO GO TO THE OSAS TO GET THE READMISSION TO ENTER MY CLASS.",
            'custom' => $customMessage !== '' ? $customMessage : "You have been flagged for excessive absences in {$subjectName}.",
        ];

        $messageText = $messages[$request->type];

        $severityRank = [
            'custom' => 1,
            'warning_2' => 2,
            'warning_3' => 3,
            'warning_consecutive_3' => 4,
        ];

        try {
            $created = DB::transaction(function () use ($student, $request, $messageText, $admin, $severityRank): bool {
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
                    if ($newRank <= $maxOldRank) {
                        return false;
                    }
                    $highestExisting->update([
                        'type' => $request->type,
                        'message' => $messageText,
                        'sent_by' => $admin->id,
                    ]);
                } else {
                    Warning::create([
                        'user_id' => $student->id,
                        'subject_code' => $request->subject_code,
                        'type' => $request->type,
                        'message' => $messageText,
                        'sent_by' => $admin->id,
                    ]);
                }

                Notification::create([
                    'user_id' => $student->id,
                    'sent_by' => $admin->id,
                    'type' => $request->type,
                    'subject_code' => $request->subject_code,
                    'message' => $messageText,
                ]);

                return true;
            }, 3);
        } catch (\Illuminate\Database\QueryException $e) {
            return back()->with('error', 'This student is already warned for this subject.');
        }

        if (!$created) {
            return back()->with('error', 'This student is already warned for this subject.');
        }

        SidebarComposer::forgetStudentCache((int) $student->id);

        // Also notify active linked parents (respecting in-app preferences)
        foreach ($student->parents()->get() as $parent) {
            if (!$parent->isActive() || !\App\Support\ParentNavigation::allowsInAppNotifications($parent)) {
                continue;
            }
            Notification::create([
                'user_id' => $parent->id,
                'related_user_id' => $student->id,
                'sent_by' => $admin->id,
                'type' => $request->type,
                'subject_code' => $request->subject_code,
                'message' => "Attendance Warning for {$student->name} ({$subjectName}): {$messageText}",
                'is_read' => false,
            ]);
            SidebarComposer::forgetParentCache((int) $parent->id);
        }

        try {
            broadcast(new NotificationSent(
                userId: $student->id,
                message: $messageText,
                type: $request->type
            ));
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('Admin sendWarning broadcast failed', ['student_id' => $student->id, 'exception' => get_class($e)]);
        }

        return back()->with('success', "Warning sent to {$student->name}.");
    }



    public function editStudent(User $student)
    {
        abort_unless(Auth::user()?->canMutateAsAdmin(), 403, 'Unauthorized action. Auditors have read-only access.');
        abort_unless($student->role === 'student', 404);
        $studentCourse = mb_strtolower(trim((string) ($student->course ?: 'BSCS')));
        $sections = Section::query()
            ->with('course')
            ->whereHas('course', fn ($query) => $query->whereRaw('LOWER(TRIM(code)) = ?', [$studentCourse]))
            ->orderBy('year_level')
            ->orderBy('name')
            ->get();

        return view('admin.students.edit', compact('student', 'sections'));
    }

    public function updateStudent(UpdateStudentRequest $request, User $student)
    {
        abort_unless($student->role === 'student', 404);
        $section = Section::findOrFail($request->integer('section_id'));
        $newEmail = strtolower(trim((string) $request->email));
        $emailChanged = strcasecmp((string) $student->email, $newEmail) !== 0;

        $payload = [
            'name' => trim((string) $request->name),
            'course' => $request->course,
            'year_level' => $request->year_level,
            'semester' => $request->semester,
            'email' => $newEmail,
            'section' => $section->name,
        ];
        if ($emailChanged) {
            $payload['remember_token'] = \Illuminate\Support\Str::random(60);
        }

        $student->forceFill($payload)->save();
        if ($emailChanged) {
            $this->revokeUserSessionsAndTokens($student);
        }

        SidebarComposer::forgetStudentCache((int) $student->id);
        AnalyticsService::forgetAdminDashboardCache();
        return redirect()->route('admin.students')->with('success', 'Student updated successfully.');
    }

    public function destroyStudent(User $student)
    {
        abort_unless($student->role === 'student', 404);
        $this->revokeStudentAssistantsForLifecycle($student, 'deleted');
        $student->forceFill([
            'is_active' => false,
            'remember_token' => \Illuminate\Support\Str::random(60),
        ])->save();
        $this->revokeUserSessionsAndTokens($student);
        $student->delete();
        SidebarComposer::forgetStudentCache((int) $student->id);
        AnalyticsService::forgetAdminDashboardCache();
        activity()->performedOn($student)->causedBy(Auth::user())->log("Deleted student account: {$student->name} ({$student->student_number})");
        return redirect()->route('admin.students')->with('success', 'Student deleted.');
    }

    public function deactivateStudent(User $student)
    {
        abort_unless($student->role === 'student', 404);
        $this->revokeStudentAssistantsForLifecycle($student, 'deactivated');
        $student->forceFill([
            'is_active' => false,
            'remember_token' => \Illuminate\Support\Str::random(60),
        ])->save();
        $this->revokeUserSessionsAndTokens($student);
        SidebarComposer::forgetStudentCache((int) $student->id);
        AnalyticsService::forgetAdminDashboardCache();
        activity()->performedOn($student)->causedBy(Auth::user())->log("Deactivated student account: {$student->name} ({$student->student_number})");
        return back()->with('success', "Student {$student->name} has been deactivated.");
    }

    public function reactivateStudent($id)
    {
        $student = User::withTrashed()->findOrFail((int) $id);
        abort_unless($student->role === 'student', 404);
        if ($student->trashed()) {
            $student->restore();
        }
        $student->is_active = true;
        $student->save();
        SidebarComposer::forgetStudentCache((int) $student->id);
        AnalyticsService::forgetAdminDashboardCache();
        activity()->performedOn($student)->causedBy(Auth::user())->log("Reactivated student account: {$student->name} ({$student->student_number})");
        return back()->with('success', "Student {$student->name} has been reactivated.");
    }



    // ─────────────────────────────────────────
    // SUBJECT MANAGEMENT
    // ─────────────────────────────────────────
    public function subjects(Request $request)
    {
        $query = Subject::query()->with(['instructorUser:id,name', 'academicYear']);
        if ($request->input('teacher') === 'none') {
            $query->whereNull('instructor_id')->inCurrentTerm();
        }
        if ($request->filled('year_level') && is_scalar($request->input('year_level'))) {
            $query->where('year_level', (int) $request->input('year_level'));
        }
        if ($request->filled('semester') && is_scalar($request->input('semester'))) {
            $rawSem = strtolower(trim((string) $request->input('semester')));
            $semVal = $rawSem === 'summer' ? 3 : (ctype_digit($rawSem) ? (int) $rawSem : null);
            if ($semVal !== null) {
                $query->where('semester', $semVal);
            }
        }
        if ($request->filled('course') && is_string($request->input('course'))) {
            $query->where('course', trim($request->input('course')));
        }
        if ($request->filled('search') && is_string($request->input('search'))) {
            $searchEscaped = addcslashes(mb_substr(trim($request->input('search')), 0, 100), '%_\\');
            $query->where(fn ($q) => $q
                ->whereLike('name', '%' . $searchEscaped . '%', caseSensitive: false)
                ->orWhereLike('code', '%' . $searchEscaped . '%', caseSensitive: false)
                ->orWhereHas('instructorUser', function ($sub) use ($searchEscaped) {
                    $sub->whereLike('name', '%' . $searchEscaped . '%', caseSensitive: false);
                })
            );
        }

        $subjects = $query->orderBy('year_level')->orderBy('code')->paginate(20)->withQueryString();
        $courses = Subject::whereNotNull('course')->where('course', '!=', '')->distinct()->orderBy('course')->pluck('course');

        return view('admin.subjects.index', compact('subjects', 'courses'));
    }

    public function exportSubjectsPdf(Request $request)
    {
        $query = Subject::query()->with(['schedules', 'instructorUser']);
        if ($request->filled('year_level') && is_scalar($request->input('year_level'))) {
            $query->where('year_level', (int) $request->input('year_level'));
        }
        if ($request->filled('semester') && is_scalar($request->input('semester'))) {
            $rawSem = strtolower(trim((string) $request->input('semester')));
            $semVal = $rawSem === 'summer' ? 3 : (ctype_digit($rawSem) ? (int) $rawSem : null);
            if ($semVal !== null) {
                $query->where('semester', $semVal);
            }
        }
        if ($request->filled('course') && is_string($request->input('course'))) {
            $query->where('course', trim($request->input('course')));
        }
        if ($request->filled('search') && is_string($request->input('search'))) {
            $searchEscaped = addcslashes(mb_substr(trim($request->input('search')), 0, 100), '%_\\');
            $query->where(fn ($q) => $q
                ->whereLike('name', '%' . $searchEscaped . '%', caseSensitive: false)
                ->orWhereLike('code', '%' . $searchEscaped . '%', caseSensitive: false)
                ->orWhereHas('instructorUser', function ($sub) use ($searchEscaped) {
                    $sub->whereLike('name', '%' . $searchEscaped . '%', caseSensitive: false);
                })
            );
        }

        $subjects = $query->orderBy('year_level')->orderBy('code')->limit(2000)->get();
        $filters = [
            'year_level' => is_scalar($request->input('year_level')) ? (string) $request->input('year_level') : null,
            'semester'   => is_scalar($request->input('semester')) ? (string) $request->input('semester') : null,
            'course'     => is_string($request->input('course')) ? $request->input('course') : null,
            'search'     => is_string($request->input('search')) ? $request->input('search') : null,
        ];
        $pdf = Pdf::loadView('admin.subjects._report', ['subjects' => $subjects, 'filters' => $filters, 'forPdf' => true])
            ->setOption(['isRemoteEnabled' => false, 'isPhpEnabled' => false, 'isJavascriptEnabled' => false]);
        return $pdf->download('subjects-directory-' . now('Asia/Manila')->format('Y-m-d') . '.pdf')
            ->header('Cache-Control', 'private, no-store');
    }



    public function createSubject()
    {
        abort_unless(Auth::user()?->canMutateAsAdmin(), 403, 'Unauthorized action. Auditors have read-only access.');
        $teachers = User::where('role', 'teacher')
            ->where(fn ($q) => $q->whereNull('is_active')->orWhere('is_active', true))
            ->orderBy('name')->get();
        $courses = \App\Models\Course::orderBy('code')->pluck('code')
            ->merge(['BSCS', 'BSIT', 'BSIS'])
            ->filter()
            ->unique()
            ->sort()
            ->values();
        return view('admin.subjects.create', compact('teachers', 'courses'));
    }

    public function storeSubject(\App\Http\Requests\StoreSubjectRequest $request)
    {
        $data = $request->only([
            'code',
            'name',
            'year_level',
            'semester',
            'course',
            'units',
            'instructor_id',
            'section'
        ]);

        if (!empty($data['instructor_id'])) {
            $teacher = User::where('role', 'teacher')->find((int) $data['instructor_id']);
            if ($teacher) {
                $data['instructor'] = $teacher->name;
            }
        } else {
            $data['instructor'] = null;
        }

        $data['academic_year_id'] = AcademicYear::forNewClass((int) $data['semester'])?->id;

        $subject = DB::transaction(function () use ($data, $request) {
            $subject = Subject::create($data);
            $this->saveSubjectSchedules($subject, $request);
            return $subject;
        });

        if ($subject->instructor_id) {
            SidebarComposer::forgetTeacherCache((int) $subject->instructor_id);
            AnalyticsService::forgetTeacherDashboardCache((int) $subject->instructor_id);
        }
        AnalyticsService::forgetAdminDashboardCache();

        return redirect()->route('admin.subjects')->with('success', 'Subject added.' . $subject->startsLaterNote());
    }

    public function editSubject(Subject $subject)
    {
        abort_unless(Auth::user()?->canMutateAsAdmin(), 403, 'Unauthorized action. Auditors have read-only access.');
        $subject->load('schedules');
        $hasClassSchedules = ClassSchedule::where('subject_id', $subject->id)->exists();
        $teachers = User::where('role', 'teacher')
            ->where(fn ($q) => $q->whereNull('is_active')->orWhere('is_active', true))
            ->orderBy('name')->get();
        $courses = \App\Models\Course::orderBy('code')->pluck('code')
            ->merge(['BSCS', 'BSIT', 'BSIS'])
            ->when(filled($subject->course), fn ($c) => $c->push($subject->course))
            ->filter()
            ->unique()
            ->sort()
            ->values();
        return view('admin.subjects.edit', compact('subject', 'teachers', 'hasClassSchedules', 'courses'));
    }





    public function updateSubject(\App\Http\Requests\UpdateSubjectRequest $request, Subject $subject)
    {
        $previousInstructorId = $subject->instructor_id;
        $updatedInstructorId = null;

        DB::transaction(function () use ($request, $subject, &$updatedInstructorId) {
            ClassScheduleLock::acquire();
            $subject = Subject::findOrFail($subject->id);
            $data = $request->only([
                'code', 'name', 'year_level', 'semester', 'course', 'units', 'instructor_id', 'section',
            ]);

            if ($subject->isFromMis()) {
                foreach (['code', 'semester', 'section'] as $field) {
                    if (array_key_exists($field, $data) && (string) ($data[$field] ?? '') !== (string) $subject->{$field}) {
                        throw ValidationException::withMessages([
                            $field => 'This class comes from MIS, so its code, semester, and section cannot be changed here.',
                        ]);
                    }
                }
            }

            $hasClassSchedules = ClassSchedule::where('subject_id', $subject->id)->exists();
            if ($hasClassSchedules) {
                foreach (['code', 'year_level', 'semester', 'course', 'section', 'instructor_id'] as $field) {
                    if (array_key_exists($field, $data) && (string) ($data[$field] ?? '') !== (string) ($subject->{$field} ?? '')) {
                        throw ValidationException::withMessages([
                            $field => 'Remove or update this subject\'s class schedules before changing its code, cohort, or instructor.',
                        ]);
                    }
                }
            }

            if (($data['code'] ?? $subject->code) !== $subject->code) {
                $hasLinkedHistory = Attendance::withTrashed()->where(function ($query) use ($subject) {
                    $query->where('subject_id', $subject->id)->orWhere('subject_code', $subject->code);
                })->exists()
                    || \App\Models\AttendanceSession::where('subject_code', $subject->code)->exists()
                    || Warning::where('subject_code', $subject->code)->exists()
                    || Notification::where('subject_code', $subject->code)->exists();

                if ($hasLinkedHistory) {
                    throw ValidationException::withMessages(['code' => 'A subject with existing attendance, session, warning, or notification history cannot change its code.']);
                }
            }

            if (!$hasClassSchedules && array_key_exists('instructor_id', $data)) {
                if (!empty($data['instructor_id'])) {
                    $data['instructor'] = User::where('role', 'teacher')->findOrFail((int) $data['instructor_id'])->name;
                } else {
                    $data['instructor'] = null;
                }
            }

            if ($subject->academic_year_id !== null && (int) $data['semester'] !== (int) $subject->semester) {
                $data['academic_year_id'] = AcademicYear::forNewClass((int) $data['semester'])?->id;
            }

            $subject->update($data);
            $updatedInstructorId = $subject->instructor_id;
            if (!$hasClassSchedules && !$subject->isFromMis()) {
                $this->saveSubjectSchedules($subject, $request);
            }
        }, 3);

        foreach (array_unique(array_filter([(int) $previousInstructorId, (int) $updatedInstructorId])) as $tid) {
            SidebarComposer::forgetTeacherCache($tid);
            AnalyticsService::forgetTeacherDashboardCache($tid);
        }
        AnalyticsService::forgetAdminDashboardCache();

        return redirect()->route('admin.subjects')->with('success', 'Subject updated successfully.');
    }

    public function destroySubject(Subject $subject)
    {
        $revokedAssistantUserIds = [];
        $blockedReason = DB::transaction(function () use ($subject, &$revokedAssistantUserIds): ?string {
            ClassScheduleLock::acquire();
            $locked = Subject::whereKey($subject->id)->lockForUpdate()->firstOrFail();

            if (ClassSchedule::where('subject_id', $locked->id)->exists()) {
                return 'Remove all class schedules assigned to this subject before deleting it.';
            }
            if (\App\Models\AttendanceSession::where('subject_code', $locked->code)->where('active', true)->exists()) {
                return 'Close active attendance sessions for this subject before deleting it.';
            }

            $activeAssistants = $locked->studentAssistantAssignments()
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

            $locked->delete();
            return null;
        }, 3);

        if ($blockedReason !== null) {
            return redirect()->route('admin.subjects')->with('error', $blockedReason);
        }

        foreach (array_unique($revokedAssistantUserIds) as $sid) {
            Cache::forget("student:assistant_codes:{$sid}");
            SidebarComposer::forgetStudentCache($sid);
        }

        if ($subject->instructor_id) {
            SidebarComposer::forgetTeacherCache((int) $subject->instructor_id);
            AnalyticsService::forgetTeacherDashboardCache((int) $subject->instructor_id);
        }
        AnalyticsService::forgetAdminDashboardCache();

        activity()
            ->performedOn($subject)
            ->causedBy(Auth::user())
            ->log("Deleted subject: {$subject->code} ({$subject->name})");

        return redirect()->route('admin.subjects')->with('success', 'Subject deleted.');
    }

    private function saveSubjectSchedules(Subject $subject, Request $request): void
    {
        SubjectScheduleService::replace($subject, $request->input('days'), $request->input('start_time'), $request->input('end_time'));
    }

    // ─────────────────────────────────────────
    // ATTENDANCE MONITORING
    // ─────────────────────────────────────────
    public function attendanceLogs(Request $request, \App\Services\AttendanceReportService $reportService)
    {
        $tab = $request->get('tab', 'summary'); // 'summary' or 'records'
        $subjects = Subject::orderBy('name')->get();

        if ($tab === 'records') {
            $recordQuery = $reportService->recordsQuery($request->query());
            $records = $recordQuery->paginate(30)->withQueryString();
            $logs = collect();

            return view('admin.attendance.index', compact('logs', 'records', 'subjects', 'tab'));
        }

        // Summary View by Date & Subject (students only)
        $query = Attendance::query()
            ->join('users', 'attendances.user_id', '=', 'users.id')
            ->where('users.role', 'student')
            ->whereNull('users.deleted_at')
            ->selectRaw("
                attendances.date,
                attendances.subject_code,
                COUNT(attendances.id) as total,
                SUM(CASE WHEN attendances.status = 'Present' AND (attendances.excused IS FALSE OR attendances.excused IS NULL) THEN 1 ELSE 0 END) as present_count,
                SUM(CASE WHEN attendances.status = 'Late' AND (attendances.excused IS FALSE OR attendances.excused IS NULL) THEN 1 ELSE 0 END) as late_count,
                SUM(CASE WHEN attendances.status IN ('Absent', 'Escaped') AND (attendances.excused IS FALSE OR attendances.excused IS NULL) THEN 1 ELSE 0 END) as absent_count,
                SUM(CASE WHEN attendances.excused IS TRUE OR attendances.status = 'Excused' THEN 1 ELSE 0 END) as excused_count
            ")
            ->groupBy('attendances.date', 'attendances.subject_code')
            ->orderBy('attendances.date', 'desc');

        if ($request->filled('date') && is_string($request->date)) {
            try {
                $query->where('attendances.date', Carbon::parse($request->date, 'Asia/Manila')->toDateString());
            } catch (\Throwable) {
            }
        }
        if ($request->filled('subject') && is_string($request->subject)) {
            $query->where('attendances.subject_code', trim($request->subject));
        }

        $logs = $query->paginate(30)->withQueryString();

        // Hydrate subject relation in one batch by subject_code so summary rows never show "Unknown Subject"
        $codes = $logs->getCollection()->pluck('subject_code')->filter()->unique()->values();
        if ($codes->isNotEmpty()) {
            $subjectsByCode = Subject::withTrashed()->whereIn('code', $codes)->get()->keyBy('code');
            $logs->getCollection()->each(static function ($row) use ($subjectsByCode): void {
                $row->setRelation('subject', $subjectsByCode->get($row->subject_code));
            });
        }

        $records = collect();

        return view('admin.attendance.index', compact('logs', 'records', 'subjects', 'tab'));
    }

    public function overrideAttendanceRecord(Request $request, Attendance $attendance)
    {
        $attendance->loadMissing('user');
        abort_unless($attendance->user?->isStudent(), 404);

        $validated = $request->validate([
            'status' => 'required|in:Present,Late,Absent,Excused',
            'reason' => 'required|string|max:255',
        ]);

        $newStatus = $validated['status'];
        $reason = trim($validated['reason']);
        $isExcused = $newStatus === 'Excused';
        $actualStatus = $isExcused ? 'Absent' : $newStatus;
        $oldStatus = '';

        DB::transaction(function () use ($attendance, $actualStatus, $isExcused, $reason, &$oldStatus): void {
            $locked = Attendance::whereKey($attendance->id)->lockForUpdate()->firstOrFail();
            $oldStatus = $locked->status . ($locked->excused ? ' (Excused)' : '');

            $updatePayload = [
                'status' => $actualStatus,
                'excused' => $isExcused,
                'excuse_note' => $isExcused ? $reason : null,
                'escaped_at' => null,
                'outside_since' => null,
                'consecutive_outside_count' => 0,
                'monitoring_status' => in_array($actualStatus, ['Present', 'Late'], true)
                    ? ($locked->monitoring_status === 'completed' ? 'completed' : 'manual_verified')
                    : 'cleared',
            ];

            if (in_array($actualStatus, ['Present', 'Late'], true) && empty($locked->time_in)) {
                $updatePayload['time_in'] = Attendance::manualTimeIn(null, $locked->date);
            }

            $locked->update($updatePayload);
        });

        $attendance->refresh();
        SidebarComposer::forgetStudentCache((int) $attendance->user_id);
        $subject = $attendance->subject ?? Subject::where('code', $attendance->subject_code)->first();
        if ($subject?->instructor_id) {
            AnalyticsService::forgetTeacherDashboardCache((int) $subject->instructor_id, $attendance->date?->toDateString());
        }
        AnalyticsService::forgetAdminDashboardCache();

        $studentName = $attendance->user->name ?? 'Student';
        activity()
            ->performedOn($attendance)
            ->causedBy(Auth::user())
            ->withProperties(['old_status' => $oldStatus, 'new_status' => $newStatus, 'reason' => $reason])
            ->log("Admin override: Attendance ID #{$attendance->id} for {$studentName} changed from {$oldStatus} to {$newStatus}. Reason: {$reason}");

        return back()->with('success', "Attendance record updated to {$newStatus}.");
    }

    /**
     * Sanitize admin attendance export/preview filter query params into safe scalar strings.
     *
     * @return array<string, string|null>
     */
    private function sanitizeAttendanceExportFilters(Request $request): array
    {
        $keys = ['date', 'date_from', 'date_to', 'status', 'year_level', 'semester', 'course', 'subject'];
        $filters = [];

        foreach ($keys as $key) {
            $raw = $request->query($key);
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

        $rawStudentName = $request->query('search', $request->query('student_name'));
        $filters['student_name'] = is_scalar($rawStudentName) && trim((string) $rawStudentName) !== ''
            ? mb_substr(trim((string) $rawStudentName), 0, 120)
            : null;

        return $filters;
    }

    public function exportAttendancePdf(Request $request, \App\Services\AttendanceReportService $reportService)
    {
        $filters = $this->sanitizeAttendanceExportFilters($request);
        $query = $reportService->recordsQuery($filters);
        $logs = $query->limit(2000)->get();

        $pdf = Pdf::loadView('admin.attendance.pdf', compact('logs', 'filters'))
            ->setOption(['isRemoteEnabled' => false, 'isPhpEnabled' => false, 'isJavascriptEnabled' => false]);

        $filename = 'attendance-logs-' . now('Asia/Manila')->format('Y-m-d-H-i-s') . '.pdf';
        return $pdf->download($filename)->header('Cache-Control', 'private, no-store');
    }

    public function previewAttendancePdf(Request $request, \App\Services\AttendanceReportService $reportService)
    {
        $filters = $this->sanitizeAttendanceExportFilters($request);
        $query = $reportService->recordsQuery($filters);
        $logs = $query->limit(500)->get();

        return response()
            ->view('admin.attendance.preview', compact('logs', 'filters'))
            ->header('Cache-Control', 'private, no-store');
    }

    public function exportAttendanceCsv(Request $request, \App\Services\AttendanceReportService $reportService)
    {
        $query = $reportService->recordsQuery($request->query());
        $logs = $query->limit(5000)->get();
        $filename = 'attendance-logs-' . now('Asia/Manila')->format('Y-m-d-H-i-s') . '.csv';

        $response = Excel::download(new AttendanceExport($logs), $filename);
        $response->headers->set('Cache-Control', 'private, no-store');
        return $response;
    }

    public function exportAttendanceExcel(Request $request, \App\Services\AttendanceReportService $reportService)
    {
        $response = $reportService->downloadRecordsExcel(
            $reportService->recordsQuery($request->query())->lazy(1000)->take(5000)
        );
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }



    // ─────────────────────────────────────────
    // NOTIFICATIONS (admin inbox and system-wide monitoring)
    // ─────────────────────────────────────────

    public function markAllNotificationsRead()
    {
        Notification::where('user_id', auth()->id())
            ->active()
            ->where('is_read', false)
            ->update(['is_read' => true]);
        SidebarComposer::forgetAdminCache((int) auth()->id());
        return back();
    }

    private function forgetNotificationActorAndTargetCaches(int $actorId, int $targetUserId): void
    {
        SidebarComposer::forgetAdminCache($actorId);
        if ($targetUserId !== $actorId && $targetUserId > 0) {
            SidebarComposer::forgetAdminCache($targetUserId);
            SidebarComposer::forgetTeacherCache($targetUserId);
            SidebarComposer::forgetStudentCache($targetUserId);
            SidebarComposer::forgetParentCache($targetUserId);
        }
    }

    public function markNotificationRead(Notification $notification)
    {
        $actor = auth()->user();
        abort_unless($actor && $actor->isAdmin(), 403);
        abort_if((int) $notification->user_id !== (int) $actor->id && !$actor->canMutateAsAdmin(), 403, 'You may only update your own notifications.');

        $notification->update(['is_read' => true]);
        $this->forgetNotificationActorAndTargetCaches((int) $actor->id, (int) $notification->user_id);
        return back()->with('success', 'Notification marked as read.');
    }

    public function notifications(Request $request)
    {
        $actor = Auth::user();
        $query = Notification::query()->latest()->orderByDesc('id');

        // Administrators and auditors may monitor system-wide; anyone else sees only their own.
        if (!$actor?->canViewAdminAuditLogs()) {
            $query->where('user_id', $actor->id);
        } elseif ($request->filled('user_id') && is_scalar($request->user_id) && ctype_digit((string) $request->user_id)) {
            $query->where('user_id', (int) $request->user_id);
        } elseif ($actor->canMutateAsAdmin()) {
            // Every administrator gets their own copy of a security alert, so leave out the others' copies.
            $query->where(fn ($q) => $q->where('user_id', $actor->id)->orWhere('type', '!=', 'security_alert'));
        }

        // Filter by status (active/archived)
        if ($request->filled('status') && is_string($request->status)) {
            if ($request->status === 'archived') {
                $query->archived();
            } else {
                $query->active();
            }
        } else {
            $query->active(); // Default to active notifications
        }

        // Filter by type
        if ($request->filled('type') && is_string($request->type)) {
            $query->where('type', mb_substr(trim($request->type), 0, 60));
        }

        $search = $request->query('q');
        if (is_string($search) && trim($search) !== '') {
            $escaped = addcslashes(mb_substr(trim($search), 0, 100), '%_\\');
            $query->whereLike('message', "%{$escaped}%");
        }

        $notifications = $query->paginate(20)->withQueryString();

        return view('admin.notifications.index', compact('notifications'));
    }

    public function archiveNotification(Notification $notification)
    {
        $actor = auth()->user();
        abort_unless($actor && $actor->isAdmin(), 403);
        abort_if((int) $notification->user_id !== (int) $actor->id && !$actor->canMutateAsAdmin(), 403);

        $notification->archive();
        $this->forgetNotificationActorAndTargetCaches((int) $actor->id, (int) $notification->user_id);
        return response()->json(['success' => true]);
    }

    public function unarchiveNotification(Notification $notification)
    {
        $actor = auth()->user();
        abort_unless($actor && $actor->isAdmin(), 403);
        abort_if((int) $notification->user_id !== (int) $actor->id && !$actor->canMutateAsAdmin(), 403);

        $notification->unarchive();
        $this->forgetNotificationActorAndTargetCaches((int) $actor->id, (int) $notification->user_id);
        return response()->json(['success' => true]);
    }

    public function deleteNotification(Notification $notification)
    {
        $actor = auth()->user();
        abort_unless($actor && $actor->isAdmin(), 403);
        abort_if((int) $notification->user_id !== (int) $actor->id && !$actor->canMutateAsAdmin(), 403);

        $targetUserId = (int) $notification->user_id;
        $notification->delete();
        $this->forgetNotificationActorAndTargetCaches((int) $actor->id, $targetUserId);

        activity('system')
            ->causedBy($actor)
            ->withProperties(['notification_id' => $notification->id, 'target_user_id' => $targetUserId])
            ->log('Deleted notification');

        return response()->json(['success' => true]);
    }

    // ─────────────────────────────────────────
    // PROFILE
    // ─────────────────────────────────────────
    public function profile()
    {
        $user = Auth::user();
        return view('admin.profile', compact('user'));
    }

    public function updateImage(Request $request)
    {
        return app(\App\Http\Controllers\ProfilePhotoController::class)->update($request);
    }

    public function settings(\App\Services\FeatureFlagService $featureFlagService)
    {
        return view('admin.settings', ['featureFlags' => $featureFlagService->all()]);
    }

    public function updateSettings(Request $request, \App\Services\FeatureFlagService $featureFlagService)
    {
        abort_unless(Auth::user()?->canMutateAsAdmin(), 403, 'Unauthorized. Administrator access required.');

        $request->validate([
            'school_name'               => 'nullable|string|max:255',
            'school_short_name'         => 'nullable|string|max:50',
            'school_subtitle'           => 'nullable|string|max:255',
            'academic_year'             => 'nullable|string|max:20',
            'current_semester'          => 'nullable|string|max:20',
            'late_threshold'            => 'nullable|integer|min:1|max:240',
            'absent_threshold'          => 'nullable|integer|min:1|max:480',
            'warning_threshold'         => 'nullable|integer|min:1|max:10',
            'attendance_rate_threshold' => 'nullable|integer|min:1|max:100',
            'gps_lat'                   => ['nullable', ValidCoordinate::latitude()],
            'gps_lng'                   => ['nullable', ValidCoordinate::longitude()],
            'gps_radius'                => 'nullable|integer|min:10|max:1000',
            'qr_expiry'                 => 'nullable|integer|min:5|max:300',
            'require_biometric'         => 'nullable|in:0,1',
            'auto_holiday'              => 'nullable|in:0,1',
            'enforce_device_binding'    => 'nullable|in:0,1',
            'anti_proxy_device_check'   => 'nullable|in:0,1',
            'security_toggles_present'  => 'sometimes|in:1',
            'face_lockout_minutes'      => 'sometimes|required|integer|min:1|max:60',
            'face_verification_additional_factor' => 'sometimes|required|in:none,fingerprint,device,fingerprint_and_device',
            'admin_ip_whitelist'        => 'nullable|string|max:2000',
            'feature_flags_present'     => 'sometimes|in:1',
            'features'                  => 'sometimes|array',
            'features.*'                => 'sometimes|boolean',
        ]);

        // Ensure absent_threshold stays greater than late_threshold when both are configured
        $lateVal = $request->filled('late_threshold') ? (int) $request->input('late_threshold') : (int) \App\Models\Setting::get('late_threshold', 15);
        $absentVal = $request->filled('absent_threshold') ? (int) $request->input('absent_threshold') : (int) \App\Models\Setting::get('absent_threshold', 30);
        if ($request->filled('late_threshold') || $request->filled('absent_threshold')) {
            if ($absentVal <= $lateVal) {
                throw ValidationException::withMessages([
                    'absent_threshold' => 'Absent threshold must be greater than late threshold.',
                ]);
            }
        }

        // Validate Campus GPS coordinates pair (reject half-pairs and Null Island 0,0)
        if ($request->has('gps_lat') || $request->has('gps_lng')) {
            $effectiveLat = $request->has('gps_lat') ? $request->input('gps_lat') : \App\Models\Setting::get('gps_lat');
            $effectiveLng = $request->has('gps_lng') ? $request->input('gps_lng') : \App\Models\Setting::get('gps_lng');
            $hasLat = $effectiveLat !== null && trim((string) $effectiveLat) !== '';
            $hasLng = $effectiveLng !== null && trim((string) $effectiveLng) !== '';

            if ($hasLat !== $hasLng) {
                throw ValidationException::withMessages([
                    'gps_lat' => 'Both campus latitude and longitude are required when configuring a campus GPS anchor.',
                ]);
            }

            if ($hasLat && $hasLng) {
                if (!is_numeric($effectiveLat) || !is_numeric($effectiveLng)
                    || LocationIntegrityService::isNullIsland((float) $effectiveLat, (float) $effectiveLng)) {
                    throw ValidationException::withMessages([
                        'gps_lat' => 'Invalid coordinates (0, 0 is not a valid campus location).',
                    ]);
                }
            }
        }

        // Validate every IP/CIDR entry and prevent administrators from locking themselves out
        if ($request->has('admin_ip_whitelist')) {
            $entries = EnsureAdminIpWhitelisted::parseEntries($request->input('admin_ip_whitelist'));
            foreach ($entries as $entry) {
                if (!EnsureAdminIpWhitelisted::isValidEntry($entry)) {
                    throw ValidationException::withMessages([
                        'admin_ip_whitelist' => "Invalid IP address or CIDR entry: {$entry}",
                    ]);
                }
            }

            if ($entries !== [] && config('app.env') !== 'local') {
                $currentIp = EnsureAdminIpWhitelisted::resolveClientIp($request);
                if ($currentIp === null || !EnsureAdminIpWhitelisted::isIpAllowed($currentIp, $entries)) {
                    $displayIp = $currentIp ?? 'unresolvable';
                    throw ValidationException::withMessages([
                        'admin_ip_whitelist' => "Your current IP address ({$displayIp}) must be included in the whitelist to prevent admin lockout.",
                    ]);
                }
            }
        }

        $settingsToUpdate = [
            'school_name', 'school_short_name', 'school_subtitle', 'academic_year',
            'current_semester', 'late_threshold', 'absent_threshold', 'warning_threshold',
            'attendance_rate_threshold', 'gps_lat', 'gps_lng', 'gps_radius', 'qr_expiry', 'admin_ip_whitelist',
            'face_lockout_minutes', 'face_verification_additional_factor',
        ];

        $now = now();
        $rows = [];
        $changedKeys = [];
        foreach ($settingsToUpdate as $key) {
            if ($request->has($key)) {
                if ($key === 'gps_radius' && !$request->filled('gps_radius')) {
                    continue;
                }
                $val = $key === 'admin_ip_whitelist'
                    ? implode(', ', EnsureAdminIpWhitelisted::parseEntries($request->input($key)))
                    : (in_array($key, ['gps_lat', 'gps_lng'], true) && $request->filled($key)
                        ? number_format((float) $request->input($key), 6, '.', '')
                        : $request->input($key));
                $rows[] = ['key' => $key, 'value' => $val, 'created_at' => $now, 'updated_at' => $now];
                $changedKeys[] = $key;
            }
        }

        $togglesSubmitted = $request->boolean('security_toggles_present');
        foreach (['require_biometric', 'auto_holiday', 'enforce_device_binding', 'anti_proxy_device_check'] as $toggleKey) {
            if ($togglesSubmitted || $request->has($toggleKey)) {
                $rows[] = ['key' => $toggleKey, 'value' => $request->boolean($toggleKey) ? 1 : 0, 'created_at' => $now, 'updated_at' => $now];
                $changedKeys[] = $toggleKey;
            }
        }

        $previousIpList = (string) \App\Models\Setting::get('admin_ip_whitelist', '');

        DB::transaction(function () use ($rows, $request, $featureFlagService, &$changedKeys): void {
            if ($rows !== []) {
                \App\Models\Setting::upsert($rows, ['key'], ['value', 'updated_at']);
            }
            if ($request->boolean('feature_flags_present')) {
                foreach ($featureFlagService->defaults() as $key => $default) {
                    $shortName = substr($key, strlen('feature.'));
                    $enabled = $request->boolean('features.' . $shortName);
                    $featureFlagService->set($key, $enabled, Auth::user());
                    $changedKeys[] = $key;
                }
            }
        });
        \App\Models\Setting::flushCache();

        activity('security')
            ->causedBy(Auth::user())
            ->withProperties(['keys' => array_values(array_unique($changedKeys)), 'ip' => $request->ip()])
            ->log('Updated system settings');
        if ((string) \App\Models\Setting::get('admin_ip_whitelist', '') !== $previousIpList) {
            $this->alertAdmins('admin_ip_list_changed', 'Admin IP list changed', 'The list of IP addresses allowed to open admin pages was changed');
        }

        return back()->with('success', 'System settings updated successfully!');
    }

    public function updatePassword(Request $request)
    {
        $request->validate([
            'current_password' => 'required|string',
            'password' => ['required', strong_password_rule(), 'confirmed'],
        ]);

        $user = Auth::user();
        if (!Hash::check($request->current_password, $user->password)) {
            return back()->withErrors(['current_password' => 'Current password is incorrect']);
        }

        $user->forceFill([
            'password' => Hash::make($request->password),
            'must_change_password' => false,
            'remember_token' => \Illuminate\Support\Str::random(60),
        ])->save();
        $user->tokens()->delete();
        AdminTwoFactor::clear($request);
        $request->session()->regenerate();
        $revokedAt = microtime(true);
        try {
            Cache::put("user_session_invalidated_at:{$user->id}", $revokedAt, now()->addDays(7));
            if (config('session.driver') === 'database') {
                DB::table(config('session.table', 'sessions'))
                    ->where('user_id', $user->id)
                    ->where('id', '!=', $request->session()->getId())
                    ->delete();
            }
        } catch (\Throwable) {
        }
        $request->session()->put('auth_session_established_at', $revokedAt + 0.001);
        $user->rememberStarterPasswordStatus(User::isSharedStarterPlaintext((string) $request->password), $request);

        activity('security')
            ->performedOn($user)
            ->causedBy($user)
            ->withProperties(['ip' => $request->ip()])
            ->log('Admin updated own password');

        return back()->with('success', 'Password updated successfully!');
    }

    public function resetPassword(Request $request, User $user)
    {
        $actor = Auth::user();
        abort_if((int) $user->id === (int) $actor->id, 403, 'You cannot reset your own password from this endpoint.');
        abort_if($user->isAdmin() && !$actor->canMutateAsAdmin(), 403, 'Only administrators can reset an administrator account\'s password.');

        $request->validate([
            'password' => ['required', strong_password_rule(), 'confirmed'],
        ]);

        $user->forceFill([
            'password' => Hash::make($request->password),
            'must_change_password' => true,
            'remember_token' => \Illuminate\Support\Str::random(60),
        ])->save();
        $user->tokens()->delete();
        try {
            Cache::put("user_session_invalidated_at:{$user->id}", microtime(true), now()->addDays(7));
            if (config('session.driver') === 'database') {
                DB::table(config('session.table', 'sessions'))->where('user_id', $user->id)->delete();
            }
        } catch (\Throwable) {
        }

        activity('security')
            ->performedOn($user)
            ->causedBy($actor)
            ->withProperties(['target_role' => $user->role, 'ip' => $request->ip()])
            ->log("Reset password for {$user->name}");
        if ($user->isAdmin()) {
            $this->alertAdmins('admin_password_reset', 'Administrator password reset', "The password for {$user->name} was reset");
        }

        return back()->with('success', "Password for {$user->name} has been reset successfully.");
    }

    // ─────────────────────────────────────────
    // 2FA Admin Authentication
    // ─────────────────────────────────────────
    public function twoFactorForm(Request $request)
    {
        $user = Auth::user();
        if (!$user || !$user->isAdmin()) {
            return redirect()->route('login');
        }

        if ($request->session()->has('admin_2fa_user_id') && AdminTwoFactor::isVerifiedFor($request, $user)) {
            return redirect()->route('admin.dashboard');
        }

        // Only send a new OTP if no valid unexpired one exists (prevents spam on page refresh)
        $validOtp = \App\Models\Otp::where('user_id', $user->id)
            ->where('purpose', 'admin_login')
            ->where('used', false)
            ->where('expires_at', '>', now())
            ->latest()
            ->first();

        $emailError = null;

        if (!$validOtp) {
            // Do NOT auto-generate (which resets failed attempts) when locked out or cooling down
            if (\App\Models\Otp::hasExceededVerifyAttempts($user->id, 'admin_login')) {
                $emailError = 'Too many failed verification attempts. Please wait for the lockout window or use Resend Code after cooldown.';
            } elseif (\App\Models\Otp::getCooldownRemaining($user->id, 'admin_login') > 0) {
                $cooldown = \App\Models\Otp::getCooldownRemaining($user->id, 'admin_login');
                $emailError = "Please wait {$cooldown} seconds before requesting a new verification code.";
            } else {
                $validOtp = \App\Models\Otp::generate($user->id, 'admin_login');
                \App\Models\Otp::setCooldown($user->id, 'admin_login');
                \Illuminate\Support\Facades\Log::info('Admin 2FA OTP generated', ['user_id' => $user->id]);

                try {
                    $deliveryResult = app(\App\Services\Email\EmailDeliveryService::class)->sendOtp($user->email, $validOtp->code, 'admin_login', $user->name);
                    if (!$deliveryResult->success) {
                        $validOtp->forceFill(['used' => true])->save();
                        $validOtp = null;
                        $emailError = 'Unable to send the verification code to your email. Please use the Resend Code button below.';
                        \Illuminate\Support\Facades\Log::error('Failed to deliver 2FA OTP: ' . $deliveryResult->error);
                    }
                } catch (\Throwable $e) {
                    $validOtp->forceFill(['used' => true])->save();
                    $validOtp = null;
                    \Illuminate\Support\Facades\Log::error('Failed to send 2FA OTP: ' . $e->getMessage());
                    $emailError = 'Unable to send the verification code to your email. Please use the Resend Code button below.';
                }
            }
        }

        if ($validOtp && app()->environment('local', 'testing')) {
            session()->flash('dev_otp', $validOtp->code);
        }

        return response()
            ->view('auth.admin_2fa', compact('emailError'))
            ->header('Cache-Control', 'private, no-store');
    }


    public function verifyTwoFactor(Request $request)
    {
        if (empty($request->otp) && $request->has('otp_digits')) {
            $digitsInput = $request->input('otp_digits');
            if (is_array($digitsInput)) {
                $request->merge(['otp' => implode('', $digitsInput)]);
            } elseif (is_string($digitsInput)) {
                $request->merge(['otp' => $digitsInput]);
            }
        }

        $request->validate(['otp' => 'required|digits:6'], [
            'otp.required' => 'The verification code is required.',
            'otp.digits'   => 'The verification code must be exactly 6 digits.',
        ]);

        $user = Auth::user();
        if (!$user || !$user->isAdmin()) {
            return redirect()->route('login');
        }

        $otpClean = trim((string) $request->otp);

        if (\App\Models\Otp::hasExceededVerifyAttempts($user->id, 'admin_login')) {
            \App\Models\Otp::invalidatePrevious($user->id, 'admin_login');
            return back()->withErrors(['otp' => 'Too many attempts. Try again later or request a new code.']);
        }

        // Atomic locked lookup + constant-time code match to prevent concurrent OTP replay
        $consumed = DB::transaction(function () use ($user, $otpClean): bool {
            $candidates = \App\Models\Otp::where('user_id', $user->id)
                ->where('purpose', 'admin_login')
                ->where('used', false)
                ->where('expires_at', '>', now())
                ->orderByDesc('id')
                ->lockForUpdate()
                ->get();

            foreach ($candidates as $candidate) {
                if ($candidate->matchesCode($otpClean)) {
                    $candidate->forceFill(['used' => true])->save();
                    return true;
                }
            }

            return false;
        });

        if (!$consumed) {
            if (\App\Models\Otp::recordFailedVerify($user->id, 'admin_login') >= \App\Models\Otp::MAX_VERIFY_ATTEMPTS) {
                \App\Models\Otp::invalidatePrevious($user->id, 'admin_login');
                return back()->withErrors(['otp' => 'Too many attempts. Try again later or request a new code.']);
            }
            return back()->withErrors(['otp' => 'Invalid or expired OTP. Please try again.']);
        }

        \App\Models\Otp::clearFailedVerify($user->id, 'admin_login');
        $request->session()->regenerate();
        AdminTwoFactor::markVerified($request, $user);

        return redirect()->route('admin.dashboard')->with('success', 'Authentication successful.');
    }

    public function resendTwoFactor(Request $request)
    {
        $user = Auth::user();
        if (!$user || !$user->isAdmin()) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 403, ['Cache-Control' => 'private, no-store']);
        }

        $cooldown = \App\Models\Otp::getCooldownRemaining($user->id, 'admin_login');
        if ($cooldown > 0) {
            return response()->json([
                'success'     => false,
                'status'      => 'error',
                'error'       => 'OTP_RATE_LIMITED',
                'message'     => "Please wait {$cooldown} seconds before requesting a new verification code.",
                'cooldown'    => $cooldown,
                'retryAfter'  => $cooldown,
                'retry_after' => $cooldown,
            ], 429, ['Cache-Control' => 'private, no-store']);
        }

        $otp = \App\Models\Otp::generate($user->id, 'admin_login');
        \App\Models\Otp::setCooldown($user->id, 'admin_login');
        \Illuminate\Support\Facades\Log::info("Admin 2FA OTP resent for user #{$user->id}");

        try {
            $delivery = app(\App\Services\Email\EmailDeliveryService::class)->sendOtp($user->email, $otp->code, 'admin_login', $user->name);
            if (!$delivery->success) {
                $otp->forceFill(['used' => true])->save();
                return response()->json(['success' => false, 'message' => 'Failed to send OTP.'], 503, ['Cache-Control' => 'private, no-store']);
            }
            $resp = ['success' => true, 'message' => 'OTP has been resent to your email.'];
            if (app()->environment('local', 'testing')) {
                $resp['dev_otp'] = $otp->code;
            }
            return response()->json($resp, 200, ['Cache-Control' => 'private, no-store']);
        } catch (\Throwable $e) {
            $otp->forceFill(['used' => true])->save();
            \Illuminate\Support\Facades\Log::error('Failed resending Admin 2FA OTP', ['user_id' => $user->id, 'exception' => get_class($e)]);
            return response()->json(['success' => false, 'message' => 'Failed to send OTP.'], 500, ['Cache-Control' => 'private, no-store']);
        }
    }



    // ─────────────────────────────────────────
    // ADMIN MANAGEMENT
    // ─────────────────────────────────────────
    private function alertAdmins(string $event, string $title, string $message): void
    {
        app(\App\Services\SecurityAlertService::class)->adminAction($event, $title, $message);
    }

    public function admins(Request $request)
    {
        abort_if(!Auth::user()?->canMutateAsAdmin(), 403);
        $query = User::where('role', 'admin');

        if ($request->filled('search') && is_string($request->search)) {
            $search = addcslashes(mb_substr(trim($request->search), 0, 100), '%_\\');
            $query->where(fn($q) => $q
                ->whereLike('name', "%{$search}%", caseSensitive: false)
                ->orWhereLike('email', "%{$search}%", caseSensitive: false)
                ->orWhereLike('employee_id', "%{$search}%", caseSensitive: false)
            );
        }

        if ($request->filled('department') && is_string($request->department)) {
            $dept = addcslashes(mb_substr(trim($request->department), 0, 100), '%_\\');
            $query->whereLike('department', "%{$dept}%", caseSensitive: false);
        }

        $admins = $query->orderBy('name')->paginate(50)->withQueryString();
        return view('admin.admins.index', compact('admins'));
    }

    public function createAdmin()
    {
        abort_if(!Auth::user()?->canMutateAsAdmin(), 403);
        return view('admin.admins.create');
    }

    public function storeAdmin(Request $request)
    {
        abort_if(!Auth::user()?->canMutateAsAdmin(), 403);

        $request->merge([
            'email' => is_string($request->input('email')) ? strtolower(trim($request->input('email'))) : '',
        ]);

        $request->validate([
            'name'        => 'required|string|max:255',
            'email'       => [
                'required',
                'email',
                'unique:users,email',
                function ($attribute, $value, $fail) {
                    if (!\App\Services\OtpService::isValidGmailFormat(is_string($value) ? $value : '')) {
                        $fail('The email must be a valid Gmail address (e.g., username@gmail.com).');
                    }
                },
            ],
            'password'    => ['required', strong_password_rule(), 'confirmed'],
            'phone'       => 'nullable|string|max:20',
            'department'  => 'nullable|string|max:255',
        ]);

        $admin = User::forceCreate([
            'name'                 => trim((string) $request->name),
            'email'                => strtolower(trim((string) $request->email)),
            'password'             => Hash::make($request->password),
            'role'                 => 'admin',
            'admin_sub_role'       => User::ADMIN_SUB_ROLE_FULL,
            'phone'                => $request->filled('phone') ? trim((string) $request->phone) : null,
            'department'           => $request->filled('department') ? trim((string) $request->department) : null,
            'must_change_password' => true,
            'email_verified_at'    => now(),
        ]);

        activity('security')
            ->performedOn($admin)
            ->causedBy(Auth::user())
            ->withProperties(['admin_sub_role' => User::ADMIN_SUB_ROLE_FULL, 'ip' => $request->ip()])
            ->log("Created admin account: {$admin->name} ({$admin->email})");
        $this->alertAdmins('admin_created', 'Administrator added', "{$admin->name} now has administrator access");

        SidebarComposer::forgetAllAdminCaches();

        return redirect()->route('admin.admins')->with('success', 'Admin created successfully.');
    }

    public function editAdmin(User $admin)
    {
        abort_if(!Auth::user()?->canMutateAsAdmin(), 403);
        abort_unless($admin->role === 'admin', 404);
        return view('admin.admins.edit', compact('admin'));
    }

    public function updateAdmin(Request $request, User $admin)
    {
        abort_if(!Auth::user()?->canMutateAsAdmin(), 403);
        abort_unless($admin->role === 'admin', 404);

        $normalizedEmail = is_string($request->input('email')) ? strtolower(trim($request->input('email'))) : '';
        $request->merge(['email' => $normalizedEmail]);

        $request->validate([
            'name'       => 'required|string|max:255',
            'email'      => [
                'required',
                'email',
                'unique:users,email,' . $admin->id,
                function ($attribute, $value, $fail) {
                    if (!\App\Services\OtpService::isValidGmailFormat(is_string($value) ? $value : '')) {
                        $fail('The email must be a valid Gmail address (e.g., username@gmail.com).');
                    }
                },
            ],
            'phone'      => 'nullable|string|max:20',
            'department' => 'nullable|string|max:255',
        ]);

        $emailChanged = strtolower((string) $admin->email) !== $normalizedEmail;
        if ($emailChanged && (int) $admin->id === (int) Auth::id()) {
            return back()->withErrors(['email' => 'Use your Profile Email OTP flow to change your own administrator email address.']);
        }

        $adminPayload = [
            'name' => trim((string) $request->name),
            'email' => $normalizedEmail,
            'phone' => $request->filled('phone') ? trim((string) $request->phone) : null,
            'department' => $request->filled('department') ? trim((string) $request->department) : null,
        ];
        if ($emailChanged) {
            $adminPayload['remember_token'] = \Illuminate\Support\Str::random(60);
        }
        $admin->forceFill($adminPayload)->save();

        if ($emailChanged) {
            $this->revokeUserSessionsAndTokens($admin);
        }

        activity('security')
            ->performedOn($admin)
            ->causedBy(Auth::user())
            ->withProperties(['email_changed' => $emailChanged, 'ip' => $request->ip()])
            ->log("Updated admin account: {$admin->name} ({$admin->email})");
        if ($emailChanged) {
            $this->alertAdmins('admin_email_changed', 'Administrator email changed', "The sign-in email for {$admin->name} was changed");
        }

        SidebarComposer::forgetAdminCache((int) $admin->id);

        return redirect()->route('admin.admins')->with('success', 'Admin updated successfully.');
    }

    public function destroyAdmin(User $admin)
    {
        abort_if(!Auth::user()?->canMutateAsAdmin(), 403);
        abort_unless($admin->role === 'admin', 404);

        // Prevent deleting oneself
        if ((int) $admin->id === (int) Auth::id()) {
            return redirect()->route('admin.admins')->with('error', 'You cannot delete your own account.');
        }

        $blockedLastAdmin = DB::transaction(function () use ($admin): bool {
            $lockedUsers = User::where(function ($q) use ($admin) {
                    $q->whereKey($admin->id)
                        ->orWhere(fn ($admins) => $admins->activeFullAdmins());
                })
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            /** @var User|null $locked */
            $locked = $lockedUsers->firstWhere('id', $admin->id);
            abort_if(!$locked, 404);

            if ($locked->canMutateAsAdmin()) {
                $activeAdmins = $lockedUsers->filter(fn (User $candidate) => $candidate->canMutateAsAdmin())->count();
                if ($activeAdmins <= 1) {
                    return true;
                }
            }

            $locked->forceFill([
                'is_active' => false,
                'remember_token' => \Illuminate\Support\Str::random(60),
            ])->save();
            $locked->tokens()->delete();
            $locked->delete();
            return false;
        }, 3);

        if ($blockedLastAdmin) {
            return redirect()->route('admin.admins')->with('error', 'Cannot delete the last active administrator.');
        }

        $this->revokeUserSessionsAndTokens($admin);

        SidebarComposer::forgetAllAdminCaches();
        activity('security')->performedOn($admin)->causedBy(Auth::user())->log("Deleted admin account: {$admin->name} ({$admin->email})");
        $this->alertAdmins('admin_deleted', 'Administrator removed', "{$admin->name}'s account was deleted");
        return redirect()->route('admin.admins')->with('success', 'Admin deleted.');
    }

    public function deactivateAdmin(User $admin)
    {
        abort_if(!Auth::user()?->canMutateAsAdmin(), 403);
        abort_unless($admin->role === 'admin', 404);
        abort_if((int) $admin->id === (int) Auth::id(), 400, 'You cannot deactivate your own account.');

        $blockedLastAdmin = DB::transaction(function () use ($admin): bool {
            $lockedUsers = User::where(function ($q) use ($admin) {
                    $q->whereKey($admin->id)
                        ->orWhere(fn ($admins) => $admins->activeFullAdmins());
                })
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            /** @var User|null $locked */
            $locked = $lockedUsers->firstWhere('id', $admin->id);
            abort_if(!$locked, 404);

            if ($locked->canMutateAsAdmin()) {
                $activeAdmins = $lockedUsers->filter(fn (User $candidate) => $candidate->canMutateAsAdmin())->count();
                if ($activeAdmins <= 1) {
                    return true;
                }
            }

            $locked->forceFill([
                'is_active' => false,
                'remember_token' => \Illuminate\Support\Str::random(60),
            ])->save();
            $locked->tokens()->delete();
            return false;
        }, 3);

        if ($blockedLastAdmin) {
            return back()->with('error', 'Cannot deactivate the last active administrator.');
        }

        $this->revokeUserSessionsAndTokens($admin);

        SidebarComposer::forgetAllAdminCaches();
        activity('security')->performedOn($admin)->causedBy(Auth::user())->log("Deactivated admin account: {$admin->name} ({$admin->email})");
        $this->alertAdmins('admin_deactivated', 'Administrator deactivated', "{$admin->name} can no longer sign in");
        return back()->with('success', "Admin {$admin->name} has been deactivated.");
    }

    public function reactivateAdmin($id)
    {
        abort_if(!Auth::user()?->canMutateAsAdmin(), 403);
        $admin = User::withTrashed()->findOrFail((int) $id);
        abort_unless($admin->role === 'admin', 404);
        if ($admin->trashed()) {
            $admin->restore();
        }
        $admin->is_active = true;
        $admin->save();
        SidebarComposer::forgetAllAdminCaches();
        activity('security')->performedOn($admin)->causedBy(Auth::user())->log("Reactivated admin account: {$admin->name} ({$admin->email})");
        $this->alertAdmins('admin_reactivated', 'Administrator reactivated', "{$admin->name} can sign in again");
        return back()->with('success', "Admin {$admin->name} has been reactivated.");
    }

    // ─────────────────────────────────────────
    // TEACHER MANAGEMENT
    // ─────────────────────────────────────────
    public function teachers(Request $request)
    {
        $status = $request->get('status', 'active');
        $query = User::query()->where('role', 'teacher');
        $pendingTeachersCount = User::query()
            ->where('role', 'teacher')
            ->whereNull('deleted_at')
            ->where('teacher_registration_pending', true)
            ->count();

        if ($status === 'pending') {
            $query->whereNull('deleted_at')->where('teacher_registration_pending', true);
        } elseif ($status === 'active') {
            $query->whereNull('deleted_at')->where(function($q) {
                $q->whereNull('is_active')->orWhere('is_active', true);
            })->where('teacher_registration_pending', false);
        } elseif ($status === 'deactivated') {
            $query->withTrashed()->where(function($q) {
                $q->whereNotNull('deleted_at')->orWhere(function ($inactive) {
                    $inactive->where('is_active', false)->where('teacher_registration_pending', false);
                });
            });
        } else {
            $query->withTrashed();
        }

        if ($request->filled('search') && is_string($request->search)) {
            $search = addcslashes(mb_substr(trim($request->search), 0, 100), '%_\\');
            $query->where(fn($q) => $q
                ->whereLike('name', "%{$search}%", caseSensitive: false)
                ->orWhereLike('email', "%{$search}%", caseSensitive: false)
                ->orWhereLike('employee_id', "%{$search}%", caseSensitive: false)
            );
        }

        if ($request->filled('department') && is_string($request->department)) {
            $dept = addcslashes(mb_substr(trim($request->department), 0, 100), '%_\\');
            $query->whereLike('department', "%{$dept}%", caseSensitive: false);
        }

        $teachers = $query->orderBy('name')->paginate(50)->withQueryString();
        $departments = User::where('role', 'teacher')->whereNotNull('department')->where('department', '!=', '')->distinct()->orderBy('department')->pluck('department');

        return view('admin.teachers.index', compact('teachers', 'status', 'pendingTeachersCount', 'departments'));
    }

    public function searchTeachers(Request $request)
    {
        $status = $request->input('status', 'active');
        $query = User::where('role', 'teacher');

        if ($status === 'pending') {
            $query->whereNull('deleted_at')->where('teacher_registration_pending', true);
        } elseif ($status === 'deactivated') {
            $query->withTrashed()->where(function ($q) {
                $q->whereNotNull('deleted_at')->orWhere(function ($inactive) {
                    $inactive->where('is_active', false)->where('teacher_registration_pending', false);
                });
            });
        } elseif ($status === 'all') {
            $query->withTrashed();
        } else {
            $query->whereNull('deleted_at')
                ->where(fn ($q) => $q->whereNull('is_active')->orWhere('is_active', true))
                ->where('teacher_registration_pending', false);
        }

        if ($request->filled('search') && is_string($request->search)) {
            $search = addcslashes(mb_substr(trim($request->search), 0, 100), '%_\\');
            $query->where(fn($q) => $q
                ->whereLike('name', "%{$search}%", caseSensitive: false)
                ->orWhereLike('email', "%{$search}%", caseSensitive: false)
                ->orWhereLike('employee_id', "%{$search}%", caseSensitive: false)
            );
        }

        if ($request->filled('department') && is_string($request->department)) {
            $dept = addcslashes(mb_substr(trim($request->department), 0, 100), '%_\\');
            $query->whereLike('department', "%{$dept}%", caseSensitive: false);
        }

        $teachers = $query->orderBy('name')->paginate(50)->withQueryString();

        return response()->json([
            'html'  => view('admin.teachers._rows', compact('teachers'))->render(),
            'total' => $teachers->total(),
        ], 200, ['Cache-Control' => 'private, no-store']);
    }

    /**
     * Download a blank CSV template for instructor import.
     */
    public function downloadTeacherTemplate()
    {
        $headers = [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="teachers_import_template.csv"',
        ];

        $callback = function () {
            $handle = fopen('php://output', 'w');
            fputcsv($handle, ['Name', 'Employee ID', 'Email', 'Department', 'Position', 'Specialization', 'Password'], ',', '"', '');
            fclose($handle);
        };

        return response()->stream($callback, 200, $headers);
    }

    /**
     * Bulk import teachers from CSV file.
     */
    public function importTeachersCsv(Request $request)
    {
        $report = new RosterReport();
        try {
            $rows = $this->readRoster($request, RosterReader::TEACHERS, $report);
        } catch (MisFileRejected $e) {
            return back()->with('error', $e->getMessage());
        }

        $created = 0;
        $updated = 0;
        $usedPasswordFingerprints = [];
        $seen = [];

        foreach (array_chunk($rows, 100, true) as $chunk) {
            DB::transaction(function () use ($chunk, $report, &$created, &$updated, &$usedPasswordFingerprints, &$seen) {
                foreach ($chunk as $number => $row) {
                    $name = $row['name'];
                    $email = strtolower($row['email']);
                    if ($problem = $this->rosterRowProblem($name, $email)) {
                        $report->skip($number, $name, $problem);
                        continue;
                    }

                    $employeeId = ($row['employee_id'] ?? '') !== '' ? $row['employee_id'] : null;
                    if ($employeeId !== null && (mb_strlen($employeeId) > 50 || preg_match('/^\d+(\.\d+)?E\+?\d+$/i', $employeeId))) {
                        $report->skip($number, $name, 'The employee ID "' . mb_substr($employeeId, 0, 30) . '" is not valid. Excel may have shortened it.');
                        continue;
                    }
                    $department = ($row['department'] ?? '') !== '' ? mb_substr($row['department'], 0, 100) : null;
                    $position = ($row['position'] ?? '') !== '' ? mb_substr($row['position'], 0, 100) : null;
                    $specialization = ($row['specialization'] ?? '') !== '' ? mb_substr($row['specialization'], 0, 150) : null;
                    $plainPassword = ($row['password'] ?? '') !== '' ? $row['password'] : null;

                    $byEmail = User::withTrashed()->where('email', $email)->first();
                    $byEmpId = $employeeId !== null ? User::withTrashed()->where('employee_id', $employeeId)->first() : null;

                    if ($byEmail && $byEmpId && (int) $byEmail->id !== (int) $byEmpId->id) {
                        $report->skip($number, $name, 'The email and the employee ID belong to two different accounts.');
                        continue;
                    }

                    $existing = $byEmail ?: $byEmpId;

                    // Two people in one file must not end up in one account.
                    $first = $existing ? ($seen[$existing->id] ?? null) : null;
                    if ($first !== null && ($first['email'] !== $email || ($employeeId !== null && $first['number'] !== null && $first['number'] !== $employeeId))) {
                        $report->skip($number, $name, "The email or employee ID is also in row {$first['row']}, for another person.");
                        continue;
                    }
                    $details = ['row' => $number, 'email' => $email, 'number' => $employeeId];

                    if ($existing) {
                        // CRITICAL SECURITY CHECK: Never overwrite, promote, or demote non-teacher accounts (e.g. admin, student, parent)
                        if ($existing->role !== 'teacher') {
                            $report->skip($number, $name, 'This email or ID belongs to an account that is not a teacher.');
                            \Illuminate\Support\Facades\Log::warning("CSV Teacher Import skipped row for '{$email}': Account exists with role '{$existing->role}'.");
                            continue;
                        }

                        // Do not silently reactivate deactivated or soft-deleted accounts via bulk CSV import
                        if ($existing->trashed() || !$existing->isActive()) {
                            $report->skip($number, $name, 'This account is deactivated or deleted. Restore it first.');
                            continue;
                        }

                        // Found by its number only: another name and email mean that the number is probably mistyped.
                        if (!$byEmail && !MisNames::maySamePerson($name, (string) $existing->name)) {
                            $report->skip($number, $name, "The employee ID belongs to {$existing->name}, and the name and email are both different. Check the number.");
                            continue;
                        }

                        $emailChanged = strcasecmp((string) $existing->email, $email) !== 0;

                        try {
                            DB::transaction(function () use ($existing, $name, $email, $employeeId, $department, $position, $specialization, $emailChanged): void {
                                $fill = [
                                    'name'              => $name,
                                    'email'             => $email,
                                    'employee_id'       => $employeeId ?: $existing->employee_id,
                                    'department'        => $department ?? $existing->department,
                                    'position'          => $position ?? ($existing->position ?? 'Instructor'),
                                    'specialization'    => $specialization ?? $existing->specialization,
                                    'email_verified_at' => $existing->email_verified_at ?? now(),
                                ];
                                if ($emailChanged) {
                                    $fill['remember_token'] = \Illuminate\Support\Str::random(60);
                                }
                                $existing->forceFill($fill)->save();
                            });
                            if ($emailChanged) {
                                $this->revokeUserSessionsAndTokens($existing);
                            }
                            $updated++;
                            $seen[$existing->id] ??= $details;
                        } catch (\Illuminate\Database\QueryException) {
                            $report->skip($number, $name, 'The row could not be saved.');
                        }
                    } else {
                        $passValidator = \Illuminate\Support\Facades\Validator::make(
                            ['password' => $plainPassword],
                            ['password' => ['required', strong_password_rule()]]
                        );
                        if ($passValidator->fails()) {
                            $report->skip($number, $name, 'A new account needs a strong password in the file.');
                            continue;
                        }

                        $passwordFingerprint = hash('sha256', (string) $plainPassword);
                        if (isset($usedPasswordFingerprints[$passwordFingerprint])) {
                            $report->skip($number, $name, 'Another row has the same password. Each new account needs its own.');
                            continue;
                        }
                        $usedPasswordFingerprints[$passwordFingerprint] = true;

                        try {
                            $createdTeacher = DB::transaction(function () use ($name, $email, $employeeId, $department, $position, $specialization, $plainPassword): User {
                                return User::forceCreate([
                                    'name'                 => $name,
                                    'email'                => $email,
                                    'employee_id'          => $employeeId,
                                    'department'           => $department,
                                    'position'             => $position ?? 'Instructor',
                                    'specialization'       => $specialization,
                                    'role'                 => 'teacher',
                                    'is_active'            => true,
                                    'password'             => Hash::make((string) $plainPassword),
                                    'must_change_password' => true,
                                    'email_verified_at'    => now(),
                                ]);
                            });
                            $created++;
                            $seen[$createdTeacher->id] = $details;
                        } catch (\Illuminate\Database\QueryException) {
                            $report->skip($number, $name, 'The row could not be saved.');
                        }
                    }
                }
            });
        }

        activity('system')
            ->causedBy(Auth::user())
            ->withProperties(['created' => $created, 'updated' => $updated, 'skipped' => $report->skippedCount(), 'ip' => $request->ip()])
            ->log('Imported teachers from a file');
        AnalyticsService::forgetAdminDashboardCache();

        return $this->rosterDone('admin.teachers', 'instructors', $created, $updated, $report);
    }

    public function exportTeachersCsv(Request $request)
    {
        $query = User::where('role', 'teacher')
            ->where(fn ($q) => $q->whereNull('is_active')->orWhere('is_active', true));

        if ($request->filled('search') && is_string($request->search)) {
            $search = addcslashes(mb_substr(trim($request->search), 0, 100), '%_\\');
            $query->where(fn($q) => $q
                ->whereLike('name', "%{$search}%", caseSensitive: false)
                ->orWhereLike('email', "%{$search}%", caseSensitive: false)
                ->orWhereLike('employee_id', "%{$search}%", caseSensitive: false)
            );
        }

        if ($request->filled('department') && is_string($request->department)) {
            $dept = addcslashes(mb_substr(trim($request->department), 0, 100), '%_\\');
            $query->whereLike('department', "%{$dept}%", caseSensitive: false);
        }

        $headers = [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="teachers-' . now('Asia/Manila')->format('Y-m-d-H-i-s') . '.csv"',
            'Cache-Control' => 'private, no-store, no-cache, must-revalidate',
        ];

        $callback = function () use ($query) {
            $handle = fopen('php://output', 'w');
            fputcsv($handle, ['Name', 'Employee ID', 'Email', 'Department', 'Position', 'Specialization'], ',', '"', '');
            $query->orderBy('name')->chunk(500, function ($teachers) use ($handle) {
                foreach ($teachers as $teacher) {
                    fputcsv($handle, [
                        $this->sanitizeField($teacher->name),
                        $this->sanitizeField($teacher->employee_id ?? 'N/A'),
                        $this->sanitizeField($teacher->email),
                        $this->sanitizeField($teacher->department ?? 'General'),
                        $this->sanitizeField($teacher->position ?? 'Instructor'),
                        $this->sanitizeField($teacher->specialization ?? 'N/A'),
                    ], ',', '"', '');
                }
            });
            fclose($handle);
        };

        return response()->stream($callback, 200, $headers);
    }

    public function exportTeachersPdf(Request $request)
    {
        $query = User::where('role', 'teacher')
            ->where(fn ($q) => $q->whereNull('is_active')->orWhere('is_active', true));

        if ($request->filled('search') && is_string($request->search)) {
            $search = addcslashes(mb_substr(trim($request->search), 0, 100), '%_\\');
            $query->where(fn($q) => $q
                ->whereLike('name', "%{$search}%", caseSensitive: false)
                ->orWhereLike('email', "%{$search}%", caseSensitive: false)
                ->orWhereLike('employee_id', "%{$search}%", caseSensitive: false)
            );
        }

        if ($request->filled('department') && is_string($request->department)) {
            $dept = addcslashes(mb_substr(trim($request->department), 0, 100), '%_\\');
            $query->whereLike('department', "%{$dept}%", caseSensitive: false);
        }

        $teachers = $query->orderBy('name')->limit(2000)->get();
        $pdf = Pdf::loadView('admin.teachers.pdf', compact('teachers'))
            ->setOption(['isRemoteEnabled' => false, 'isPhpEnabled' => false, 'isJavascriptEnabled' => false]);

        $filename = 'teachers-' . now('Asia/Manila')->format('Y-m-d-H-i-s') . '.pdf';
        return $pdf->download($filename)->header('Cache-Control', 'private, no-store');
    }

    public function createTeacher()
    {
        abort_unless(Auth::user()?->canMutateAsAdmin(), 403, 'Unauthorized action. Auditors have read-only access.');
        return view('admin.teachers.create');
    }

    public function approveTeacherRegistration(User $teacher)
    {
        abort_unless(Auth::user()?->canMutateAsAdmin(), 403, 'Unauthorized action. Auditors have read-only access.');
        abort_unless($teacher->role === 'teacher', 404);

        $approved = DB::transaction(function () use ($teacher): bool {
            $locked = User::whereKey($teacher->id)->lockForUpdate()->firstOrFail();
            if ($locked->role !== 'teacher' || !$locked->teacher_registration_pending) {
                return false;
            }

            $locked->forceFill([
                'teacher_registration_pending' => false,
                'is_active' => true,
            ])->save();
            return true;
        });

        abort_unless($approved, 409, 'This teacher registration is no longer pending.');

        Notification::create([
            'user_id' => $teacher->id,
            'sent_by' => Auth::id(),
            'type' => 'system',
            'message' => 'Your teacher account has been approved by the school administration. You may now sign in.',
            'is_read' => false,
        ]);
        SidebarComposer::forgetTeacherCache((int) $teacher->id);
        AnalyticsService::forgetAdminDashboardCache();

        activity()
            ->performedOn($teacher)
            ->causedBy(Auth::user())
            ->log("Approved teacher registration: {$teacher->name} ({$teacher->employee_id})");

        return redirect()->route('admin.teachers', ['status' => 'pending'])
            ->with('success', "{$teacher->name}'s teacher account was approved. They can now sign in.");
    }

    public function storeTeacher(RegisterUserRequest $request)
    {
        $department = $request->department === 'Other' && $request->filled('custom_department')
            ? trim((string) $request->custom_department)
            : ($request->filled('department') ? trim((string) $request->department) : null);

        $teacher = User::forceCreate([
            'name'                 => trim((string) $request->name),
            'employee_id'          => $request->filled('employee_id') ? trim((string) $request->employee_id) : null,
            'email'                => strtolower(trim((string) $request->email)),
            'department'           => $department,
            'position'             => $request->filled('position') ? trim((string) $request->position) : null,
            'specialization'       => $request->filled('specialization') ? trim((string) $request->specialization) : null,
            'password'             => Hash::make($request->password),
            'role'                 => 'teacher',
            'must_change_password' => true,
            'email_verified_at'    => now(),
        ]);

        activity()
            ->performedOn($teacher)
            ->causedBy(Auth::user())
            ->log("Created teacher account: {$teacher->name} ({$teacher->employee_id})");
        AnalyticsService::forgetAdminDashboardCache();

        return redirect()->route('admin.teachers')
            ->with('success', "Teacher '{$teacher->name}' added successfully.");
    }

    public function editTeacher(User $teacher)
    {
        abort_unless(Auth::user()?->canMutateAsAdmin(), 403, 'Unauthorized action. Auditors have read-only access.');
        abort_unless($teacher->role === 'teacher', 404);
        return view('admin.teachers.edit', compact('teacher'));
    }

    public function updateTeacher(Request $request, User $teacher)
    {
        abort_unless($teacher->role === 'teacher', 404);

        $request->merge(['email' => is_string($request->input('email')) ? strtolower(trim($request->input('email'))) : '']);

        $request->validate([
            'name'        => 'required|string|max:255',
            'employee_id' => 'required|string|max:50|unique:users,employee_id,' . $teacher->id,
            'email'       => [
                'required',
                'email',
                'unique:users,email,' . $teacher->id,
                function ($attribute, $value, $fail) {
                    if (!\App\Services\OtpService::isValidGmailFormat(is_string($value) ? $value : '')) {
                        $fail('The email must be a valid Gmail address (e.g., username@gmail.com).');
                    }
                },
            ],
            'department'  => 'nullable|string|max:100',
            'position'    => 'nullable|string|max:100',
        ]);

        $oldName = (string) $teacher->name;
        $newName = trim((string) $request->name);
        $newEmail = strtolower(trim((string) $request->email));
        $emailChanged = strcasecmp((string) $teacher->email, $newEmail) !== 0;

        $teacherPayload = [
            'name'        => $newName,
            'employee_id' => trim((string) $request->employee_id),
            'email'       => $newEmail,
            'department'  => $request->filled('department') ? trim((string) $request->department) : null,
            'position'    => $request->filled('position') ? trim((string) $request->position) : null,
        ];
        if ($emailChanged) {
            $teacherPayload['remember_token'] = \Illuminate\Support\Str::random(60);
        }

        $teacher->forceFill($teacherPayload)->save();

        if ($emailChanged) {
            $this->revokeUserSessionsAndTokens($teacher);
        }

        if ($oldName !== (string) $teacher->name) {
            Subject::where('instructor_id', $teacher->id)->update(['instructor' => $teacher->name]);
        }

        SidebarComposer::forgetTeacherCache((int) $teacher->id);
        AnalyticsService::forgetAdminDashboardCache();

        return redirect()->route('admin.teachers')
            ->with('success', 'Teacher updated successfully.');
    }

    public function destroyTeacher(User $teacher)
    {
        abort_unless($teacher->role === 'teacher', 404);
        $this->closeActiveSessionsForTeacher($teacher);
        $teacher->forceFill([
            'is_active' => false,
            'remember_token' => \Illuminate\Support\Str::random(60),
        ])->save();
        $this->revokeUserSessionsAndTokens($teacher);
        $teacher->delete();
        SidebarComposer::forgetTeacherCache((int) $teacher->id);
        AnalyticsService::forgetAdminDashboardCache();
        activity()->performedOn($teacher)->causedBy(Auth::user())->log("Deleted teacher account: {$teacher->name} ({$teacher->employee_id})");
        return redirect()->route('admin.teachers')->with('success', 'Teacher deleted.');
    }

    public function deactivateTeacher(User $teacher)
    {
        abort_unless($teacher->role === 'teacher', 404);
        $this->closeActiveSessionsForTeacher($teacher);
        $teacher->forceFill([
            'is_active' => false,
            'remember_token' => \Illuminate\Support\Str::random(60),
        ])->save();
        $this->revokeUserSessionsAndTokens($teacher);
        SidebarComposer::forgetTeacherCache((int) $teacher->id);
        AnalyticsService::forgetAdminDashboardCache();
        activity()->performedOn($teacher)->causedBy(Auth::user())->log("Deactivated teacher account: {$teacher->name} ({$teacher->employee_id})");
        return back()->with('success', "Teacher {$teacher->name} has been deactivated.");
    }

    public function reactivateTeacher($id)
    {
        $teacher = User::withTrashed()->findOrFail((int) $id);
        abort_unless($teacher->role === 'teacher', 404);
        abort_unless(!$teacher->teacher_registration_pending, 422, 'Pending teacher registrations must be approved before they can be reactivated.');
        if ($teacher->trashed()) {
            $teacher->restore();
        }
        $teacher->is_active = true;
        $teacher->save();
        SidebarComposer::forgetTeacherCache((int) $teacher->id);
        AnalyticsService::forgetAdminDashboardCache();
        activity()->performedOn($teacher)->causedBy(Auth::user())->log("Reactivated teacher account: {$teacher->name} ({$teacher->employee_id})");
        return back()->with('success', "Teacher {$teacher->name} has been reactivated.");
    }



    // ─────────────────────────────────────────
    // CORRECTION MANAGEMENT (Admin-level)
    // ─────────────────────────────────────────
    public function corrections(Request $request)
    {
        $query = \App\Models\AttendanceCorrection::with(['user', 'attendance.subject'])
            ->orderBy('created_at', 'desc');

        if ($request->filled('status') && is_string($request->status)) {
            $query->where('status', $request->status);
        }

        $corrections = $query->paginate(20)->withQueryString();
        return view('admin.corrections.index', compact('corrections'));
    }

    public function approveCorrection(\App\Models\AttendanceCorrection $correction)
    {
        $actor = Auth::user();

        try {
            $result = DB::transaction(function () use ($correction, $actor): array {
                $locked = \App\Models\AttendanceCorrection::whereKey($correction->id)
                    ->lockForUpdate()
                    ->firstOrFail();

                if ($locked->status !== 'pending') {
                    return ['processed' => false, 'status' => $locked->status, 'attendance' => null];
                }

                $locked->update([
                    'status' => 'approved',
                    'teacher_notes' => 'Approved by Administrator ' . $actor->name,
                ]);

                $attendance = $locked->attendance_id
                    ? Attendance::whereKey($locked->attendance_id)->lockForUpdate()->first()
                    : null;

                if ($attendance) {
                    $attendance->update([
                        'status' => 'Present',
                        'excused' => false,
                        'excuse_note' => null,
                        'escaped_at' => null,
                        'outside_since' => null,
                        'consecutive_outside_count' => 0,
                        'monitoring_status' => $attendance->monitoring_status === 'completed' ? 'completed' : 'manual_verified',
                        'time_in' => Attendance::manualTimeIn($attendance->time_in, $attendance->date),
                    ]);
                }

                return ['processed' => true, 'status' => 'approved', 'attendance' => $attendance, 'correction' => $locked];
            });
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::error('Correction approval error', ['correction_id' => $correction->id, 'exception' => get_class($e)]);
            return back()->with('error', 'Error approving correction.');
        }

        if (!$result['processed']) {
            return back()->with('error', 'This correction request has already been ' . $result['status'] . '.');
        }

        $this->notifyAndClearAfterCorrectionReview($result['correction'], 'approved', $actor);

        return back()->with('success', 'Correction request approved.');
    }

    public function rejectCorrection(Request $request, \App\Models\AttendanceCorrection $correction)
    {
        $request->validate([
            'admin_notes' => 'nullable|string|max:500',
        ]);

        $actor = Auth::user();
        $notes = trim((string) $request->input('admin_notes', '')) ?: ('Declined by Administrator ' . $actor->name);

        $result = DB::transaction(function () use ($correction, $notes): array {
            $locked = \App\Models\AttendanceCorrection::whereKey($correction->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->status !== 'pending') {
                return ['processed' => false, 'status' => $locked->status, 'correction' => $locked];
            }

            $locked->update([
                'status' => 'rejected',
                'teacher_notes' => $notes,
            ]);

            return ['processed' => true, 'status' => 'rejected', 'correction' => $locked];
        });

        if (!$result['processed']) {
            return back()->with('error', 'This correction request has already been ' . $result['status'] . '.');
        }

        $this->notifyAndClearAfterCorrectionReview($result['correction'], 'rejected', $actor);

        return back()->with('success', 'Correction request declined.');
    }

    public function bulkApproveCorrections(Request $request)
    {
        // Support both `ids` (UI checkbox name) and legacy `selected_ids`
        $rawIds = $request->input('ids', $request->input('selected_ids', []));
        $request->merge(['ids' => $rawIds]);
        $validated = $request->validate([
            'ids' => 'required|array|min:1|max:100',
            'ids.*' => 'integer|exists:attendance_corrections,id',
        ]);

        $actor = Auth::user();
        $processed = DB::transaction(function () use ($validated, $actor) {
            $corrections = \App\Models\AttendanceCorrection::whereIn('id', $validated['ids'])
                ->where('status', 'pending')
                ->lockForUpdate()
                ->get();

            if ($corrections->isEmpty()) {
                return collect();
            }

            foreach ($corrections as $item) {
                $item->update([
                    'status' => 'approved',
                    'teacher_notes' => 'Bulk approved by Administrator ' . $actor->name,
                ]);
                if ($item->attendance_id) {
                    $att = Attendance::whereKey($item->attendance_id)->lockForUpdate()->first();
                    if ($att) {
                        $att->update([
                            'status' => 'Present',
                            'excused' => false,
                            'excuse_note' => null,
                            'escaped_at' => null,
                            'outside_since' => null,
                            'consecutive_outside_count' => 0,
                            'monitoring_status' => $att->monitoring_status === 'completed' ? 'completed' : 'manual_verified',
                            'time_in' => Attendance::manualTimeIn($att->time_in, $att->date),
                        ]);
                    }
                }
            }

            return $corrections;
        });

        foreach ($processed as $item) {
            $this->notifyAndClearAfterCorrectionReview($item, 'approved', $actor);
        }

        if ($processed->isNotEmpty()) {
            activity('system')
                ->causedBy($actor)
                ->withProperties(['count' => $processed->count(), 'ids' => $processed->pluck('id')->all()])
                ->log('Bulk approved attendance corrections');
        }

        return back()->with('success', $processed->count() . ' correction requests approved.');
    }

    public function bulkRejectCorrections(Request $request)
    {
        $rawIds = $request->input('ids', $request->input('selected_ids', []));
        $request->merge(['ids' => $rawIds]);
        $validated = $request->validate([
            'ids' => 'required|array|min:1|max:100',
            'ids.*' => 'integer|exists:attendance_corrections,id',
        ]);

        $actor = Auth::user();
        $processed = DB::transaction(function () use ($validated, $actor) {
            $corrections = \App\Models\AttendanceCorrection::whereIn('id', $validated['ids'])
                ->where('status', 'pending')
                ->lockForUpdate()
                ->get();

            foreach ($corrections as $item) {
                $item->update([
                    'status' => 'rejected',
                    'teacher_notes' => 'Declined by Administrator ' . $actor->name,
                ]);
            }

            return $corrections;
        });

        foreach ($processed as $item) {
            $this->notifyAndClearAfterCorrectionReview($item, 'rejected', $actor);
        }

        if ($processed->isNotEmpty()) {
            activity('system')
                ->causedBy($actor)
                ->withProperties(['count' => $processed->count(), 'ids' => $processed->modelKeys()])
                ->log('Bulk rejected attendance corrections');
        }

        return back()->with('success', $processed->count() . ' correction requests declined.');
    }

    private function notifyAndClearAfterCorrectionReview(\App\Models\AttendanceCorrection $correction, string $decision, User $actor): void
    {
        $correction->loadMissing('attendance.subject');
        $att = $correction->attendance;
        $subjectCode = $att?->subject_code;
        $dateLabel = $att?->date?->format('M d, Y') ?? 'your session';
        $message = $decision === 'approved'
            ? "Your attendance correction request for {$subjectCode} ({$dateLabel}) was approved by the administrator."
            : "Your attendance correction request for {$subjectCode} ({$dateLabel}) was declined by the administrator.";

        Notification::create([
            'user_id' => $correction->student_id,
            'sent_by' => $actor->id,
            'type' => 'correction_' . $decision,
            'subject_code' => $subjectCode,
            'message' => $message,
            'is_read' => false,
        ]);

        SidebarComposer::forgetStudentCache((int) $correction->student_id);
        SidebarComposer::forgetAllAdminCaches();
        if ($att?->subject?->instructor_id) {
            SidebarComposer::forgetTeacherCache((int) $att->subject->instructor_id);
            AnalyticsService::forgetTeacherDashboardCache((int) $att->subject->instructor_id, $att->date?->toDateString());
        }
        AnalyticsService::forgetAdminDashboardCache();
    }

    // ─────────────────────────────────────────
    // EXCUSE MANAGEMENT (Admin-level)
    // ─────────────────────────────────────────
    public function excuses(Request $request)
    {
        $query = \App\Models\ExcuseSubmission::with(['user', 'attendance.subject'])
            ->orderBy('created_at', 'desc');

        if ($request->filled('status') && is_string($request->status)) {
            $query->where('status', $request->status);
        }

        $excuses = $query->paginate(20)->withQueryString();
        return view('admin.excuses.index', compact('excuses'));
    }

    public function approveExcuse(\App\Models\ExcuseSubmission $excuseSubmission)
    {
        $actor = Auth::user();

        $result = DB::transaction(function () use ($excuseSubmission, $actor): array {
            $locked = \App\Models\ExcuseSubmission::whereKey($excuseSubmission->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->status !== 'pending') {
                return ['processed' => false, 'status' => $locked->status, 'excuse' => $locked];
            }

            $locked->update([
                'status'      => 'approved',
                'reviewed_at' => now(),
                'reviewed_by' => $actor->id,
            ]);

            if ($locked->attendance_id) {
                $att = Attendance::whereKey($locked->attendance_id)->lockForUpdate()->first();
                if ($att && in_array($att->status, ['Absent', 'Late', 'Excused', 'Escaped'], true)) {
                    $att->update([
                        'status' => $att->status === 'Escaped' ? 'Excused' : $att->status,
                        'excused' => true,
                        'excuse_note' => $locked->reason,
                        'escaped_at' => null,
                        'outside_since' => null,
                        'consecutive_outside_count' => 0,
                        'monitoring_status' => 'cleared',
                    ]);
                }
            }

            return ['processed' => true, 'status' => 'approved', 'excuse' => $locked];
        });

        if (!$result['processed']) {
            return back()->with('error', 'This excuse has already been ' . $result['status'] . '.');
        }

        $this->notifyAndClearAfterExcuseReview($result['excuse'], 'approved', $actor);

        return back()->with('success', 'Excuse approved.');
    }

    public function rejectExcuse(\App\Models\ExcuseSubmission $excuseSubmission)
    {
        $actor = Auth::user();

        $result = DB::transaction(function () use ($excuseSubmission, $actor): array {
            $locked = \App\Models\ExcuseSubmission::whereKey($excuseSubmission->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->status !== 'pending') {
                return ['processed' => false, 'status' => $locked->status, 'excuse' => $locked];
            }

            $locked->update([
                'status'      => 'rejected',
                'reviewed_at' => now(),
                'reviewed_by' => $actor->id,
            ]);

            return ['processed' => true, 'status' => 'rejected', 'excuse' => $locked];
        });

        if (!$result['processed']) {
            return back()->with('error', 'This excuse has already been ' . $result['status'] . '.');
        }

        $this->notifyAndClearAfterExcuseReview($result['excuse'], 'rejected', $actor);

        return back()->with('success', 'Excuse declined.');
    }

    public function bulkApproveExcuses(Request $request)
    {
        $validated = $request->validate([
            'ids' => 'required|array|min:1|max:100',
            'ids.*' => 'integer|exists:excuse_submissions,id',
        ]);

        $actor = Auth::user();
        $processed = DB::transaction(function () use ($validated, $actor) {
            $submissions = \App\Models\ExcuseSubmission::whereIn('id', $validated['ids'])
                ->where('status', 'pending')
                ->lockForUpdate()
                ->get();

            foreach ($submissions as $submission) {
                $submission->update([
                    'status'      => 'approved',
                    'reviewed_at' => now(),
                    'reviewed_by' => $actor->id,
                ]);

                if ($submission->attendance_id) {
                    $att = Attendance::whereKey($submission->attendance_id)->lockForUpdate()->first();
                    if ($att && in_array($att->status, ['Absent', 'Late', 'Excused', 'Escaped'], true)) {
                        $att->update([
                            'status' => $att->status === 'Escaped' ? 'Excused' : $att->status,
                            'excused' => true,
                            'excuse_note' => $submission->reason,
                            'escaped_at' => null,
                            'outside_since' => null,
                            'consecutive_outside_count' => 0,
                            'monitoring_status' => 'cleared',
                        ]);
                    }
                }
            }

            return $submissions;
        });

        foreach ($processed as $submission) {
            $this->notifyAndClearAfterExcuseReview($submission, 'approved', $actor);
        }

        if ($processed->isNotEmpty()) {
            activity('system')
                ->causedBy($actor)
                ->withProperties(['count' => $processed->count(), 'ids' => $processed->modelKeys()])
                ->log('Bulk approved excuse submissions');
        }

        return back()->with('success', $processed->count() . ' excuse(s) approved.');
    }

    public function bulkRejectExcuses(Request $request)
    {
        $validated = $request->validate([
            'ids' => 'required|array|min:1|max:100',
            'ids.*' => 'integer|exists:excuse_submissions,id',
        ]);

        $actor = Auth::user();
        $processed = DB::transaction(function () use ($validated, $actor) {
            $submissions = \App\Models\ExcuseSubmission::whereIn('id', $validated['ids'])
                ->where('status', 'pending')
                ->lockForUpdate()
                ->get();

            foreach ($submissions as $submission) {
                $submission->update([
                    'status'      => 'rejected',
                    'reviewed_at' => now(),
                    'reviewed_by' => $actor->id,
                ]);
            }

            return $submissions;
        });

        foreach ($processed as $submission) {
            $this->notifyAndClearAfterExcuseReview($submission, 'rejected', $actor);
        }

        if ($processed->isNotEmpty()) {
            activity('system')
                ->causedBy($actor)
                ->withProperties(['count' => $processed->count(), 'ids' => $processed->modelKeys()])
                ->log('Bulk rejected excuse submissions');
        }

        return back()->with('success', $processed->count() . ' excuse(s) declined.');
    }

    private function notifyAndClearAfterExcuseReview(\App\Models\ExcuseSubmission $excuse, string $decision, User $actor): void
    {
        $excuse->loadMissing(['user.parents', 'attendance.subject']);
        $student = $excuse->user;
        $att = $excuse->attendance;
        $subjectCode = $att?->subject_code;
        $dateLabel = $att?->date?->format('M d, Y') ?? 'your absence';
        $type = 'excuse_' . $decision;

        if ($student && $student->isActive()) {
            Notification::create([
                'user_id' => $student->id,
                'sent_by' => $actor->id,
                'type' => $type,
                'subject_code' => $subjectCode,
                'message' => "Your excuse letter for {$subjectCode} ({$dateLabel}) was {$decision} by the administrator.",
                'is_read' => false,
            ]);
            SidebarComposer::forgetStudentCache((int) $student->id);
            if ($student->isTeacher()) {
                SidebarComposer::forgetTeacherCache((int) $student->id);
            }

            if ($student->isStudent()) {
                foreach ($student->parents as $parent) {
                    if (!$parent->isActive()) {
                        continue;
                    }
                    $prefs = is_array($parent->notification_preferences) ? $parent->notification_preferences : [];
                    if (($prefs['push_notifications'] ?? $prefs['in_app'] ?? true) === false) {
                        continue;
                    }
                    Notification::create([
                        'user_id' => $parent->id,
                        'related_user_id' => $student->id,
                        'sent_by' => $actor->id,
                        'type' => $type,
                        'subject_code' => $subjectCode,
                        'message' => "The excuse letter for {$student->name} in {$subjectCode} ({$dateLabel}) was {$decision}.",
                        'is_read' => false,
                    ]);
                    SidebarComposer::forgetParentCache((int) $parent->id);
                }
            }
        }

        if ($att?->subject?->instructor_id) {
            SidebarComposer::forgetTeacherCache((int) $att->subject->instructor_id);
            AnalyticsService::forgetTeacherDashboardCache((int) $att->subject->instructor_id, $att->date?->toDateString());
        }
        SidebarComposer::forgetAllAdminCaches();
        AnalyticsService::forgetAdminDashboardCache();
    }

    public function reports(Request $request, \App\Services\AttendanceReportService $reportService)
    {
        $report = $reportService->generate($request->all());
        $subjects = Subject::orderBy('name')->get();
        $courses = \App\Models\Course::orderBy('code')->get();

        return view('admin.reports.index', array_merge($report, compact('subjects', 'courses')));
    }

    public function exportReportsPdf(Request $request, \App\Services\AttendanceReportService $reportService)
    {
        $report = $reportService->generate($request->all());
        $safeType = preg_replace('/[^a-z0-9_-]+/i', '-', (string) ($report['type'] ?? 'report')) ?: 'report';
        $pdf = \Barryvdh\DomPDF\Facade\Pdf::loadView('admin.reports.pdf', $report)
            ->setOption(['isRemoteEnabled' => false, 'isPhpEnabled' => false, 'isJavascriptEnabled' => false]);
        return $pdf->download('attendance-report-' . $safeType . '-' . now('Asia/Manila')->format('Y-m-d') . '.pdf')
            ->header('Cache-Control', 'private, no-store');
    }

    public function exportReportsCsv(Request $request, \App\Services\AttendanceReportService $reportService)
    {
        $report = $reportService->generate($request->all());
        return $reportService->downloadCsv($report);
    }

    public function exportReportsExcel(Request $request, \App\Services\AttendanceReportService $reportService)
    {
        $response = $reportService->downloadExcel($reportService->generate($request->query()));
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }

    private function revokeUserSessionsAndTokens(User $user): void
    {
        $user->tokens()->delete();

        try {
            Cache::put("user_session_invalidated_at:{$user->id}", microtime(true), now()->addDays(7));
            if (config('session.driver') === 'database') {
                DB::table(config('session.table', 'sessions'))->where('user_id', $user->id)->delete();
            }
        } catch (\Throwable) {
        }
    }

    private function revokeStudentAssistantsForLifecycle(User $student, string $reason): void
    {
        $actor = Auth::user();
        if (!$actor instanceof User || !$actor->canMutateAsAdmin()) {
            return;
        }

        $assignments = \App\Models\ClassStudentAssistant::with('subject')
            ->where('student_id', $student->id)
            ->whereNotNull('active_slot')
            ->whereNull('revoked_at')
            ->get();

        if ($assignments->isEmpty()) {
            return;
        }

        $service = app(\App\Services\StudentAssistantAssignmentService::class);
        foreach ($assignments as $assignment) {
            if ($assignment->subject instanceof Subject) {
                $service->revokeForStudentLifecycle($assignment->subject, $actor, $assignment, $reason);
            }
        }
    }

    private function closeActiveSessionsForTeacher(User $teacher): void
    {
        $subjectCodes = Subject::where('instructor_id', $teacher->id)->pluck('code')->all();

        DB::transaction(function () use ($teacher, $subjectCodes): void {
            $sessions = \App\Models\AttendanceSession::where('active', true)
                ->where(function ($q) use ($teacher, $subjectCodes) {
                    $q->where('created_by', $teacher->id);
                    if ($subjectCodes !== []) {
                        $q->orWhereIn('subject_code', $subjectCodes);
                    }
                })
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            foreach ($sessions as $session) {
                $session->forceFill([
                    'active' => false,
                    'webauthn_challenge' => null,
                ])->save();

                \App\Models\AttendanceQrToken::where('attendance_session_id', $session->id)
                    ->whereNull('invalidated_at')
                    ->update([
                        'active_session_id' => null,
                        'invalidated_at' => now(),
                    ]);
            }
        });
    }
}
