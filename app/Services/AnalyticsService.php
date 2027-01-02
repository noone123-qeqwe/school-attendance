<?php

namespace App\Services;

use App\Models\Attendance;
use App\Models\AcademicYear;
use App\Models\AttendanceCorrection;
use App\Models\AttendanceSession;
use App\Models\ClassSchedule;
use App\Models\Department;
use App\Models\ExcuseSubmission;
use App\Models\Section;
use App\Models\User;
use App\Models\Subject;
use App\Models\Holiday;
use App\Models\Event;
use App\Models\Announcement;
use App\Models\Warning;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Spatie\Activitylog\Models\Activity;

class AnalyticsService
{
    /**
     * Get all data required for the Admin Dashboard.
     */
    public function getAdminDashboardData(): array
    {
        $dailyAttendance = $this->dailyAttendance(7);

        // ── Active attendance sessions (batch-optimized, zero N+1) ──
        $todayStr = today()->toDateString();
        $activeSessions = AttendanceSession::where('active', true)
            ->where(function($q) {
                $q->whereNull('session_ends_at')->orWhere('session_ends_at', '>', now());
            })
            ->with(['creator', 'subject'])
            ->orderBy('created_at', 'desc')
            ->get();

        if ($activeSessions->isNotEmpty()) {
            $checkInCounts = Attendance::query()
                ->whereIn('session_id', $activeSessions->modelKeys())
                ->where('date', $todayStr)
                ->whereIn('status', ['Present', 'Late'])
                ->where(fn ($q) => $q->where('excused', false)->orWhereNull('excused'))
                ->whereHas('user', static fn ($q) => $q->where('role', 'student'))
                ->selectRaw('session_id, count(*) as count')
                ->groupBy('session_id')
                ->pluck('count', 'session_id');

            $activeSessions->each(function ($session) use ($checkInCounts) {
                $session->checked_in_count = $checkInCounts->get($session->id, 0);
                $session->qr_status = $session->isTokenValid() ? 'Active' : 'Expired';
            });
        }

        $activeSessionCount = $activeSessions->count();

        $expiredSessions = AttendanceSession::where('active', true)
            ->where('session_ends_at', '<', now())
            ->count();

        // ── School Operations KPIs, Year-Level Breakdown, Faculty Excuses & Audit Feed ──
        $recorded7d = collect($dailyAttendance)->sum('recorded');
        $attended7d = collect($dailyAttendance)->sum('present') + collect($dailyAttendance)->sum('late') + collect($dailyAttendance)->sum('excused');
        $campusRate = $recorded7d > 0 ? round(($attended7d / $recorded7d) * 100, 1) : null;

        $opsResolver = static function (): array {
            $today = now('Asia/Manila')->toDateString();
            $sevenDaysAgo = now('Asia/Manila')->subDays(6)->toDateString();

            $countsRow = DB::selectOne(
                "SELECT
                    (SELECT COUNT(*) FROM users WHERE role = 'student' AND deleted_at IS NULL) AS students_count,
                    (SELECT COUNT(*) FROM users WHERE role = 'student' AND deleted_at IS NULL AND student_registration_pending = FALSE AND (is_active = TRUE OR is_active IS NULL)) AS active_students_count,
                    (SELECT COUNT(*) FROM users WHERE role = 'student' AND deleted_at IS NULL AND student_registration_pending = TRUE AND (is_active = TRUE OR is_active IS NULL)) AS pending_students_count,
                    (SELECT COUNT(*) FROM users WHERE role = 'teacher' AND deleted_at IS NULL) AS teachers_count,
                    (SELECT COUNT(*) FROM users WHERE role = 'teacher' AND deleted_at IS NULL AND (is_active = TRUE OR is_active IS NULL)) AS active_teachers_count"
            );

            // Year-level student counts, section counts & 7-day attendance rates
            $studentByYear = User::query()
                ->where('role', 'student')
                ->whereNotNull('year_level')
                ->selectRaw("year_level, COUNT(*) as student_count, COUNT(DISTINCT NULLIF(TRIM(section), '')) as section_count")
                ->groupBy('year_level')
                ->toBase()
                ->get()
                ->keyBy(static fn ($r) => (string) $r->year_level);

            $attByYear = DB::table('attendances')
                ->join('users', 'attendances.user_id', '=', 'users.id')
                ->where('users.role', 'student')
                ->whereNull('users.deleted_at')
                ->whereNull('attendances.deleted_at')
                ->whereBetween('attendances.date', [$sevenDaysAgo, $today])
                ->whereIn('attendances.status', ['Present', 'Late', 'Absent', 'Escaped', 'Excused'])
                ->selectRaw("users.year_level, COUNT(*) as total, SUM(CASE WHEN attendances.status IN ('Present', 'Late', 'Excused') OR attendances.excused = TRUE THEN 1 ELSE 0 END) as attended")
                ->groupBy('users.year_level')
                ->get()
                ->keyBy(static fn ($r) => (string) $r->year_level);

            $yearLabels = ['1' => '1st Year', '2' => '2nd Year', '3' => '3rd Year', '4' => '4th Year'];
            $yearLevelAttendance = [];
            foreach ($yearLabels as $yrKey => $label) {
                $stuRow = $studentByYear->get($yrKey);
                $attRow = $attByYear->get($yrKey);
                $tot = (int) ($attRow->total ?? 0);
                $att = (int) ($attRow->attended ?? 0);
                $yearLevelAttendance[] = [
                    'year' => $yrKey,
                    'label' => $label,
                    'students' => (int) ($stuRow->student_count ?? 0),
                    'sections' => (int) ($stuRow->section_count ?? 0),
                    'recorded' => $tot,
                    'attended' => $att,
                    'rate' => $tot > 0 ? (int) round(($att / $tot) * 100) : null,
                ];
            }

            $pendingExcusesCount = ExcuseSubmission::where('status', 'pending')->count();
            $studentsWithRecentAbsenceWarnings = Warning::query()
                ->where('type', 'chronic_absenteeism')
                ->where('created_at', '>=', now('Asia/Manila')->subDays(30))
                ->whereHas('user', static fn ($q) => $q
                    ->where('role', 'student')
                    ->where('student_registration_pending', false)
                    ->where(fn ($active) => $active->where('is_active', true)->orWhereNull('is_active')))
                ->distinct()
                ->count('user_id');

            // Faculty excuse queue (the six most relevant rows).
            $teacherAbsenceFeed = ExcuseSubmission::query()
                ->with(['user:id,name,course', 'attendance.subject:id,code,name'])
                ->whereHas('user', static fn ($q) => $q->where('role', 'teacher'))
                ->orderByRaw("CASE WHEN status = 'pending' THEN 0 ELSE 1 END")
                ->orderByDesc('created_at')
                ->limit(6)
                ->get();

            $recentAuditLogs = Activity::query()
                ->with('causer:id,name')
                ->latest('created_at')
                ->limit(5)
                ->get();

            $backupLabel = 'No backups yet';
            $backupTone = 'amber';
            $backupDir = storage_path('app/backups');
            if (is_dir($backupDir)) {
                $files = glob($backupDir . DIRECTORY_SEPARATOR . '*') ?: [];
                $latestMtime = 0;
                foreach ($files as $f) {
                    if (is_file($f)) {
                        $latestMtime = max($latestMtime, (int) @filemtime($f));
                    }
                }
                if ($latestMtime > 0) {
                    $latestBackupAt = Carbon::createFromTimestamp($latestMtime);
                    $backupLabel = 'Backup: ' . $latestBackupAt->format('M j, g:i A');
                    $backupTone = $latestBackupAt->greaterThanOrEqualTo(now()->subDays(7)) ? 'emerald' : 'amber';
                }
            }

            return [
                'kpi' => [
                    'students' => (int) ($countsRow->students_count ?? 0),
                    'activeStudents' => (int) ($countsRow->active_students_count ?? 0),
                    'pendingStudents' => (int) ($countsRow->pending_students_count ?? 0),
                    'teachers' => (int) ($countsRow->teachers_count ?? 0),
                    'activeTeachers' => (int) ($countsRow->active_teachers_count ?? 0),
                    'pendingExcuses' => $pendingExcusesCount,
                    'studentsWithRecentAbsenceWarnings' => $studentsWithRecentAbsenceWarnings,
                    'backupLabel' => $backupLabel,
                    'backupTone' => $backupTone,
                ],
                'yearLevelAttendance' => $yearLevelAttendance,
                'teacherAbsenceFeed' => $teacherAbsenceFeed,
                'recentAuditLogs' => $recentAuditLogs,
            ];
        };

        $opsData = app()->runningUnitTests()
            ? $opsResolver()
            : Cache::remember('admin_dashboard_ops_v2', now()->addSeconds(60), $opsResolver);

        // Always merge live campusRate so it never contradicts the live dailyAttendance chart
        $opsData['kpi']['campusRate'] = $campusRate;

        return array_merge(
            compact('dailyAttendance', 'activeSessions', 'activeSessionCount', 'expiredSessions'),
            $opsData
        );
    }

    public function getAcademicOverviewData(): array
    {
        $directoryCounts = $this->academicDirectoryCounts();
        $term = AcademicYear::current();
        $sectionCount = Section::count();
        $scheduledClasses = ClassSchedule::query()
            ->whereHas('subject')
            ->whereHas('section')
            ->select('subject_id', 'section_id')
            ->distinct();
        $activeClassCount = DB::query()->fromSub($scheduledClasses, 'scheduled_classes')->count()
            + Subject::whereNotNull('mis_section_no')->inCurrentTerm()->whereHas('schedules')->count();

        $recentSchedules = ClassSchedule::query()
            ->whereHas('subject')
            ->whereHas('section')
            ->with(['subject:id,code,name', 'section:id,name'])
            ->latest('updated_at')->orderByDesc('id')->limit(5)->get();

        $dailyAttendance = collect($this->dailyAttendance(30));
        $recorded = $dailyAttendance->sum('recorded');
        $checkedIn = $dailyAttendance->sum('present') + $dailyAttendance->sum('late') + $dailyAttendance->sum('excused');
        $attendanceSummary = [
            'rate' => $recorded ? (int) round(100 * $checkedIn / $recorded) : null,
            'recorded' => $recorded,
            'absent' => $dailyAttendance->sum('absent'),
        ];

        // What an admin still has to do. The Overview page links each one to its page.
        $currentTermId = $term?->id;
        $termCondition = $currentTermId !== null
            ? '(academic_year_id IS NULL OR academic_year_id = ?)'
            : 'academic_year_id IS NULL';
        $attentionRow = DB::selectOne(
            "SELECT
                (SELECT COUNT(*) FROM users WHERE role = 'student' AND student_registration_pending = TRUE AND deleted_at IS NULL) AS pending_students,
                (SELECT COUNT(*) FROM users WHERE role = 'teacher' AND teacher_registration_pending = TRUE AND deleted_at IS NULL) AS pending_teachers,
                (SELECT COUNT(*) FROM excuse_submissions WHERE status = 'pending') AS pending_excuses,
                (SELECT COUNT(*) FROM attendance_corrections WHERE status = 'pending') AS pending_corrections,
                (SELECT COUNT(*) FROM subjects WHERE instructor_id IS NULL AND deleted_at IS NULL AND {$termCondition}) AS classes_without_teacher,
                (SELECT COUNT(*) FROM subjects WHERE academic_year_id IS NULL AND deleted_at IS NULL) AS classes_without_term",
            $currentTermId !== null ? [$currentTermId] : []
        );

        $attention = [
            'pendingStudents' => (int) ($attentionRow->pending_students ?? 0),
            'pendingTeachers' => (int) ($attentionRow->pending_teachers ?? 0),
            'pendingExcuses' => (int) ($attentionRow->pending_excuses ?? 0),
            'pendingCorrections' => (int) ($attentionRow->pending_corrections ?? 0),
            'classesWithoutTeacher' => (int) ($attentionRow->classes_without_teacher ?? 0),
            'classesWithoutTerm' => (int) ($attentionRow->classes_without_term ?? 0),
        ];

        return compact('attention', 'directoryCounts', 'term', 'sectionCount', 'activeClassCount', 'recentSchedules', 'attendanceSummary');
    }

    private function academicDirectoryCounts(): array
    {
        $resolver = static function (): array {
            $row = User::query()
                ->whereIn('role', ['student', 'teacher'])
                ->toBase()
                ->selectRaw("SUM(CASE WHEN role = 'student' THEN 1 ELSE 0 END) as students, SUM(CASE WHEN role = 'teacher' THEN 1 ELSE 0 END) as teachers")
                ->first();

            return [
                'students' => (int) ($row->students ?? 0),
                'teachers' => (int) ($row->teachers ?? 0),
            ];
        };

        return app()->runningUnitTests()
            ? $resolver()
            : Cache::remember('admin_core_counts', 300, $resolver);
    }

    private function dailyAttendance(int $days): array
    {
        $today = now('Asia/Manila')->startOfDay()->toImmutable();
        $start = $today->subDays($days - 1);
        $rows = Attendance::query()
            ->ofStudents()
            ->whereBetween('attendances.date', [$start->toDateString(), $today->toDateString()])
            ->whereIn('attendances.status', ['Present', 'Late', 'Absent', 'Escaped', 'Excused'])
            ->selectRaw("attendances.date, CASE WHEN attendances.status = 'Excused' OR attendances.excused = TRUE THEN 'Excused' WHEN attendances.status = 'Escaped' THEN 'Absent' ELSE attendances.status END as effective_status, COUNT(*) as total")
            ->groupBy('attendances.date', 'effective_status')
            ->toBase()->get()->groupBy(static fn ($r) => substr((string) $r->date, 0, 10));

        return array_map(static function (int $offset) use ($start, $rows) {
            $date = $start->addDays($offset);
            $counts = $rows->get($date->toDateString(), collect())->pluck('total', 'effective_status');
            $present = (int) $counts->get('Present', 0);
            $late = (int) $counts->get('Late', 0);
            $excused = (int) $counts->get('Excused', 0);
            $absent = (int) $counts->get('Absent', 0);
            $recorded = $present + $late + $excused + $absent;
            $rate = $recorded ? (int) round(100 * ($present + $late + $excused) / $recorded) : null;

            return compact('date', 'present', 'late', 'excused', 'absent', 'recorded', 'rate');
        }, range(0, $days - 1));
    }

    /**
     * Invalidate cached admin dashboard & academic overview counters.
     */
    public static function forgetAdminDashboardCache(): void
    {
        Cache::forget('admin_core_counts');
        Cache::forget('admin_dashboard_ops_v1');
        Cache::forget('admin_dashboard_ops_v2');
    }

    /**
     * Bump the calendar cache version so holiday/event/announcement caches refresh immediately.
     */
    public static function forgetCalendarCache(): void
    {
        $next = ((int) Cache::get('cache_ver:calendar', 1)) + 1;
        Cache::forever('cache_ver:calendar', $next);
    }

    /**
     * Alias for getHolidayCalendarData or dashboard data retrieval.
     */
    public function getDashboardData(?int $calYear = null, ?int $calMonth = null): array
    {
        $year = $calYear ?? now()->year;
        $month = $calMonth ?? now()->month;
        return $this->getHolidayCalendarData($year, $month);
    }

    public static function forgetTeacherDashboardCache(int $teacherId, ?string $date = null): void
    {
        $todayManila = now('Asia/Manila')->toDateString();
        $todayApp = now()->toDateString();
        $dates = array_unique(array_filter([$date, $todayManila, $todayApp]));
        foreach ($dates as $d) {
            Cache::forget("teacher_dash_{$teacherId}_{$d}");
        }
    }

    /**
     * Get Holiday and Event calendar map and upcoming events for any year/month (cached).
     */
    public function getHolidayCalendarData(int $calYear, int $calMonth): array
    {
        $calYear = max(1900, min(2200, $calYear));
        $calMonth = max(1, min(12, $calMonth));
        $calVer = (int) Cache::get('cache_ver:calendar', 1);
        $todayStr = now('Asia/Manila')->toDateString();
        $cacheKey = "hcal_events_v{$calVer}_{$calYear}_{$calMonth}_{$todayStr}";

        return \Illuminate\Support\Facades\Cache::remember($cacheKey, 300, function () use ($calYear, $calMonth, $todayStr) {
            $calStart = Carbon::create($calYear, $calMonth, 1);
            $rangeStart = $calStart->copy()->subMonth()->startOfMonth()->toDateString();
            $rangeEnd = $calStart->copy()->addMonth()->endOfMonth()->toDateString();

            $calendarHolidays = Holiday::active()
                ->whereBetween('date', [$rangeStart, $rangeEnd])
                ->orderBy('date')
                ->get()
                ->unique(fn($h) => $h->date->format('Y-m-d') . '_' . strtolower(trim($h->name)));

            // Only school-wide public events/holidays belong in the shared cache (never private meetings).
            $calendarEvents = Event::where('status', '!=', 'cancelled')
                ->whereIn('type', ['school_event', 'holiday'])
                ->whereBetween('date', [$rangeStart, $rangeEnd])
                ->orderBy('date')
                ->get();

            $calendarAnnouncements = Announcement::with('author')
                ->published()
                ->where('target_audience', 'All')
                ->orderBy('created_at', 'desc')
                ->take(20)
                ->get();

            $hcalEventsMap = [];
            // Days saved together are one break, which may start or end outside these months.
            $breakKey = fn (Holiday $h) => implode('|', [$h->name, $h->type, $h->created_by, $h->created_at]);
            $breakDays = Holiday::whereBetween('date', [
                Carbon::parse($rangeStart)->subDays(Holiday::MAX_BREAK_DAYS)->toDateString(),
                Carbon::parse($rangeEnd)->addDays(Holiday::MAX_BREAK_DAYS)->toDateString(),
            ])->get()->countBy($breakKey);

            foreach ($calendarHolidays as $hol) {
                $dateKey = $hol->date->format('Y-m-d');
                $hcalEventsMap[$dateKey][] = [
                    'id'    => $hol->id,
                    'type'  => $hol->type,
                    'name'  => $hol->name,
                    'description' => $hol->description,
                    'date'  => $dateKey,
                    'date_formatted' => $hol->date->format('M j, Y'),
                    'type_label' => $hol->type_label,
                    'source' => 'holiday',
                    'break_days' => $breakDays->get($breakKey($hol), 1),
                ];
            }

            foreach ($calendarEvents as $evt) {
                $dateKey = $evt->date->format('Y-m-d');
                $hcalEventsMap[$dateKey][] = [
                    'id'    => $evt->id,
                    'type'  => $evt->type,
                    'name'  => $evt->name,
                    'description' => $evt->description,
                    'date'  => $dateKey,
                    'date_formatted' => $evt->date->format('M j, Y'),
                    'type_label' => ucfirst(str_replace('_', ' ', $evt->type)),
                    'source' => 'event',
                    'location' => $evt->location,
                ];
            }

            foreach ($calendarAnnouncements as $ann) {
                $dateKey = $ann->scheduled_for ? $ann->scheduled_for->format('Y-m-d') : $ann->created_at->format('Y-m-d');
                $hcalEventsMap[$dateKey][] = [
                    'id'    => $ann->id,
                    'type'  => 'announcement',
                    'name'  => $ann->title,
                    'description' => \Illuminate\Support\Str::limit($ann->content, 150),
                    'date'  => $dateKey,
                    'date_formatted' => Carbon::parse($dateKey)->format('M j, Y'),
                    'type_label' => 'Announcement',
                    'source' => 'announcement',
                    'author' => $ann->author->name ?? 'Admin',
                    'author_role' => $ann->author->role ?? 'admin',
                ];
            }

            // Build Upcoming Events list (>= today, deduplicated, sorted ascending)
            $hcalUpcoming = collect();

            // Upcoming Holidays
            $upcomingHolidays = Holiday::active()
                ->where('date', '>=', $todayStr)
                ->orderBy('date')
                ->take(15)
                ->get();

            foreach ($upcomingHolidays as $hol) {
                $hcalUpcoming->push((object)[
                    'id' => $hol->id,
                    'type' => $hol->type,
                    'name' => $hol->name,
                    'description' => $hol->description,
                    'date' => $hol->date,
                    'date_formatted' => $hol->date->format('M j, Y'),
                    'type_label' => $hol->type_label,
                    'source' => 'holiday',
                ]);
            }

            // Upcoming School-Wide Events (exclude private meetings)
            $upcomingSchoolEvents = Event::where('status', '!=', 'cancelled')
                ->whereIn('type', ['school_event', 'holiday'])
                ->where('date', '>=', $todayStr)
                ->orderBy('date')
                ->take(15)
                ->get();

            foreach ($upcomingSchoolEvents as $evt) {
                $hcalUpcoming->push((object)[
                    'id' => $evt->id,
                    'type' => $evt->type,
                    'name' => $evt->name,
                    'description' => $evt->description,
                    'date' => $evt->date,
                    'date_formatted' => $evt->date->format('M j, Y'),
                    'type_label' => ucfirst(str_replace('_', ' ', $evt->type)),
                    'source' => 'event',
                    'location' => $evt->location,
                ]);
            }

            // Recent Announcements (reuse already-fetched $calendarAnnouncements)
            $upcomingAnnouncements = $calendarAnnouncements->take(5);

            foreach ($upcomingAnnouncements as $ann) {
                $annDate = $ann->scheduled_for ?? $ann->created_at;
                $hcalUpcoming->push((object)[
                    'id' => $ann->id,
                    'type' => 'announcement',
                    'name' => $ann->title,
                    'description' => \Illuminate\Support\Str::limit($ann->content, 150),
                    'date' => $annDate,
                    'date_formatted' => $annDate->format('M j, Y'),
                    'type_label' => 'Announcement',
                    'source' => 'announcement',
                ]);
            }

            // Deduplicate and sort by date ascending
            $hcalUpcoming = $hcalUpcoming
                ->unique(fn($item) => ($item->date instanceof \DateTimeInterface ? $item->date->format('Y-m-d') : Carbon::parse($item->date)->format('Y-m-d')) . '_' . strtolower(trim($item->name)))
                ->sortBy('date')
                ->values()
                ->take(10);

            return [
                'calYear' => $calYear,
                'calMonth' => $calMonth,
                'hcalEventsMap' => $hcalEventsMap,
                'hcalUpcoming' => $hcalUpcoming,
            ];
        });
    }

    /**
     * Get all data required for the Teacher Dashboard.
     */
    public function getTeacherDashboardData(Request $request, User $teacher)
    {
        $rawDate = $request->input('date');
        try {
            $targetDate = is_string($rawDate) && trim($rawDate) !== ''
                ? Carbon::parse($rawDate, 'Asia/Manila')
                : now('Asia/Manila');
        } catch (\Throwable) {
            $targetDate = now('Asia/Manila');
        }
        $targetDateStr = $targetDate->toDateString();

        $cacheKey = "teacher_dash_{$teacher->id}_{$targetDateStr}";

        $resolver = function () use ($teacher, $targetDate) {
            // Get subjects taught by this teacher
            $teacherSubjects = Subject::where('instructor_id', $teacher->id)
                ->inCurrentTerm()
                ->with('schedules')
                ->get();

            // Get today's classes for this teacher
            $targetDayName = $targetDate->format('l'); // Day name (Monday, Tuesday, etc.)
            $todayClasses = $teacherSubjects->filter(function ($subject) use ($targetDayName) {
                return $subject->schedules->where('day', $targetDayName)->isNotEmpty();
            });

            // Get attendance statistics for teacher's subjects only (excluding teacher's own faculty-excuse rows)
            $subjectCodes = $teacherSubjects->pluck('code');
            $targetDateStr = $targetDate->toDateString();
            $sevenDaysAgoStr = $targetDate->copy()->subDays(6)->toDateString();

            // Single sargable 7-day scan grouped by (date, subject_code, status, excused)
            // derives today's per-subject stats, today's status totals, and the 7-day weekly breakdown.
            $windowRows = $subjectCodes->isNotEmpty()
                ? Attendance::query()
                    ->where('user_id', '!=', $teacher->id)
                    ->whereHas('user', fn ($u) => $u->where('role', 'student'))
                    ->whereIn('subject_code', $subjectCodes)
                    ->whereBetween('date', [$sevenDaysAgoStr, $targetDateStr])
                    ->selectRaw('date, subject_code, status, CASE WHEN excused = TRUE THEN 1 ELSE 0 END as is_excused, COUNT(*) as total')
                    ->groupBy('date', 'subject_code', 'status', DB::raw('CASE WHEN excused = TRUE THEN 1 ELSE 0 END'))
                    ->toBase()
                    ->get()
                : collect();

            $todayBySubject = [];
            $todayStatusCounts = [];
            $weeklyBuckets = [];

            foreach ($windowRows as $row) {
                $dayKey = substr((string) $row->date, 0, 10);
                $status = (string) $row->status;
                $isExcused = (int) ($row->is_excused ?? 0) === 1;
                $cnt = (int) $row->total;

                $bucketStatus = ($status === 'Absent' && $isExcused) ? 'Excused' : $status;
                $weeklyBuckets[$dayKey][$bucketStatus] = ($weeklyBuckets[$dayKey][$bucketStatus] ?? 0) + $cnt;

                if ($dayKey === $targetDateStr) {
                    $todayStatusCounts[$bucketStatus] = ($todayStatusCounts[$bucketStatus] ?? 0) + $cnt;

                    $code = (string) $row->subject_code;
                    if (!isset($todayBySubject[$code])) {
                        $todayBySubject[$code] = ['total' => 0, 'present_count' => 0];
                    }
                    $todayBySubject[$code]['total'] += $cnt;
                    if ($isExcused || in_array($status, ['Present', 'Late', 'Excused'], true)) {
                        $todayBySubject[$code]['present_count'] += $cnt;
                    }
                }
            }

            // Check completion status and class health
            $todayClasses = $todayClasses->map(function ($subject) use ($todayBySubject) {
                $stats = $todayBySubject[$subject->code] ?? null;
                $total = $stats ? $stats['total'] : 0;
                $present = $stats ? $stats['present_count'] : 0;

                $subject->has_attendance_today = $total > 0;
                $subject->attendance_count_today = $present;
                $subject->class_health = $total > 0 ? round(($present / $total) * 100) : 0;

                return $subject;
            });

            $rosterStudentIds = SubjectRosterService::studentIds($teacherSubjects);
            $totalStudents = count($rosterStudentIds);

            $totalPresent = ($todayStatusCounts['Present'] ?? 0) + ($todayStatusCounts['Late'] ?? 0);
            $totalAbsent  = ($todayStatusCounts['Absent'] ?? 0) + ($todayStatusCounts['Escaped'] ?? 0);
            $totalLate    = $todayStatusCounts['Late'] ?? 0;

            $weeklyLabels = [];
            $weeklyPresent = [];
            $weeklyLate = [];
            $weeklyAbsent = [];

            for ($i = 6; $i >= 0; $i--) {
                $day = $targetDate->copy()->subDays($i);
                $dayKey = $day->toDateString();
                $weeklyLabels[] = $day->format('D');
                $dayCounts = $weeklyBuckets[$dayKey] ?? [];
                $weeklyPresent[] = $dayCounts['Present'] ?? 0;
                $weeklyLate[] = $dayCounts['Late'] ?? 0;
                $weeklyAbsent[] = ($dayCounts['Absent'] ?? 0) + ($dayCounts['Escaped'] ?? 0);
            }

            // Recent attendance records (for teacher's subjects only - constrained columns, excluding teacher's own rows)
            $recentAttendance = $subjectCodes->isNotEmpty()
                ? Attendance::with([
                        'user:id,name,student_number',
                        'subject:id,code,name'
                    ])
                    ->where('user_id', '!=', $teacher->id)
                    ->whereHas('user', fn ($u) => $u->where('role', 'student'))
                    ->whereIn('subject_code', $subjectCodes)
                    ->orderBy('created_at', 'desc')
                    ->take(10)
                    ->get()
                : collect();

            // Pending excuse submissions count & top preview items (excluding teacher's own excuses)
            // Fetch take(5) first: if <= 4 items exist, we already have the exact count in 1 query.
            if ($subjectCodes->isNotEmpty()) {
                $pendingExcuseQuery = \App\Models\ExcuseSubmission::query()
                    ->where('status', 'pending')
                    ->where('user_id', '!=', $teacher->id)
                    ->whereHas('user', fn ($u) => $u->where('role', 'student'))
                    ->whereHas('attendance', function ($q) use ($subjectCodes) {
                        $q->whereIn('subject_code', $subjectCodes);
                    });

                $pendingPreview = (clone $pendingExcuseQuery)
                    ->with([
                        'user:id,name,student_number',
                        'attendance:id,subject_code,subject_name,date',
                    ])
                    ->latest()
                    ->take(5)
                    ->get();

                if ($pendingPreview->count() > 4) {
                    $pendingExcuses = (clone $pendingExcuseQuery)->count();
                    $pendingExcuseItems = $pendingPreview->take(4)->values();
                } else {
                    $pendingExcuses = $pendingPreview->count();
                    $pendingExcuseItems = $pendingPreview;
                }
            } else {
                $pendingExcuses = 0;
                $pendingExcuseItems = collect();
            }

            // Per-subject overall attendance rates & overall faculty average (students only)
            $subjectOverallStats = $subjectCodes->isNotEmpty()
                ? Attendance::select(
                    'subject_code',
                    DB::raw('COUNT(*) as total'),
                    DB::raw("SUM(CASE WHEN status IN ('Present', 'Late', 'Excused') OR excused = TRUE THEN 1 ELSE 0 END) as attended"),
                    DB::raw('COUNT(DISTINCT user_id) as unique_students')
                )
                    ->where('user_id', '!=', $teacher->id)
                    ->whereHas('user', fn ($u) => $u->where('role', 'student'))
                    ->whereIn('subject_code', $subjectCodes)
                    ->groupBy('subject_code')
                    ->get()
                    ->keyBy('subject_code')
                : collect();

            $overallTotalLogs = 0;
            $overallAttendedLogs = 0;
            $teacherSubjects = $teacherSubjects->map(function ($subject) use ($subjectOverallStats, &$overallTotalLogs, &$overallAttendedLogs) {
                $st = $subjectOverallStats->get($subject->code);
                $tot = (int) ($st->total ?? 0);
                $att = (int) ($st->attended ?? 0);
                $overallTotalLogs += $tot;
                $overallAttendedLogs += $att;
                $subject->overall_rate = $tot > 0 ? (int) round(($att / $tot) * 100) : null;
                $subject->recorded_students_count = (int) ($st->unique_students ?? 0);
                $subject->roster_count = count(SubjectRosterService::studentIds(collect([$subject])));
                return $subject;
            });
            $overallAttendanceRate = $overallTotalLogs > 0 ? round(($overallAttendedLogs / $overallTotalLogs) * 100, 1) : null;

            // Real week-over-week attendance delta (current 7d window vs previous 7d window)
            $attendanceTrendDelta = null;
            if ($subjectCodes->isNotEmpty()) {
                $prevStartStr = $targetDate->copy()->subDays(13)->toDateString();
                $prevEndStr = $targetDate->copy()->subDays(7)->toDateString();
                $currRow = Attendance::query()
                    ->where('user_id', '!=', $teacher->id)
                    ->whereHas('user', fn ($u) => $u->where('role', 'student'))
                    ->whereIn('subject_code', $subjectCodes)
                    ->whereBetween('date', [$sevenDaysAgoStr, $targetDateStr])
                    ->selectRaw("COUNT(*) as total, SUM(CASE WHEN status IN ('Present', 'Late', 'Excused') OR excused = TRUE THEN 1 ELSE 0 END) as attended")
                    ->first();
                $prevRow = Attendance::query()
                    ->where('user_id', '!=', $teacher->id)
                    ->whereHas('user', fn ($u) => $u->where('role', 'student'))
                    ->whereIn('subject_code', $subjectCodes)
                    ->whereBetween('date', [$prevStartStr, $prevEndStr])
                    ->selectRaw("COUNT(*) as total, SUM(CASE WHEN status IN ('Present', 'Late', 'Excused') OR excused = TRUE THEN 1 ELSE 0 END) as attended")
                    ->first();
                $currTot = (int) ($currRow->total ?? 0);
                $prevTot = (int) ($prevRow->total ?? 0);
                if ($currTot > 0 && $prevTot > 0) {
                    $currRate = ((int) ($currRow->attended ?? 0) / $currTot) * 100;
                    $prevRate = ((int) ($prevRow->attended ?? 0) / $prevTot) * 100;
                    $attendanceTrendDelta = round($currRate - $prevRate, 1);
                }
            }

            // "At-Risk" Students logic pushed into SQL (HAVING rate < 80% ORDER BY rate ASC LIMIT 5; excused counts as attended)
            $atRiskStudents = collect();
            if ($subjectCodes->isNotEmpty()) {
                $atRiskStudents = Attendance::select(
                    'user_id',
                    DB::raw('COUNT(*) as total_sessions'),
                    DB::raw("SUM(CASE WHEN status IN ('Present', 'Late', 'Excused') OR excused = TRUE THEN 1 ELSE 0 END) as present_sessions")
                )
                    ->where('user_id', '!=', $teacher->id)
                    ->whereHas('user', fn ($u) => $u->where('role', 'student'))
                    ->whereIn('subject_code', $subjectCodes)
                    ->groupBy('user_id')
                    ->havingRaw("COUNT(*) > 0 AND (SUM(CASE WHEN status IN ('Present', 'Late', 'Excused') OR excused = TRUE THEN 1 ELSE 0 END) * 200) < (COUNT(*) * 159)")
                    ->orderByRaw("(SUM(CASE WHEN status IN ('Present', 'Late', 'Excused') OR excused = TRUE THEN 1 ELSE 0 END) * 100.0) / COUNT(*) ASC")
                    ->limit(5)
                    ->get();

                $atRiskStudents->each(function ($stat) {
                    $stat->rate = $stat->total_sessions > 0
                        ? round(($stat->present_sessions / $stat->total_sessions) * 100)
                        : 100;
                });

                if ($atRiskStudents->isNotEmpty()) {
                    $atRiskStudents->load('user:id,name,student_number,role,course,year_level,section');
                }
            }

            return compact(
                'targetDate', 'teacherSubjects', 'todayClasses',
                'totalStudents', 'totalPresent', 'totalAbsent', 'totalLate',
                'weeklyLabels', 'weeklyPresent', 'weeklyLate', 'weeklyAbsent',
                'recentAttendance', 'pendingExcuses', 'pendingExcuseItems',
                'overallAttendanceRate', 'attendanceTrendDelta', 'atRiskStudents'
            );
        };

        return app()->runningUnitTests()
            ? $resolver()
            : Cache::remember($cacheKey, 60, $resolver);
    }
}
