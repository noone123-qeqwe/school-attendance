<?php

namespace App\Services;

use App\Models\Announcement;
use App\Models\Attendance;
use App\Models\AttendanceCorrection;
use App\Models\AttendanceSession;
use App\Models\Event;
use App\Models\ExcuseSubmission;
use App\Models\Holiday;
use App\Models\StudentAssistantAttendanceReport;
use App\Models\Subject;
use App\Models\User;
use App\Models\Warning;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Builds the accurate, teacher-scoped, query-optimized dataset for the Teacher Dashboard.
 *
 * All dates and schedule windows are evaluated in the school timezone (Asia/Manila).
 * Attendance rules mirror the rest of the application:
 *  - Attended: Present, Late, Excused (or excused = true)
 *  - Unexcused Absent: Absent or Escaped with excused = false / null
 *  - Student follow-up thresholds:
 *      1) 3+ consecutive unexcused absences in a subject (OSAS readmission rule)
 *      2) Attendance rate < 80% with at least 2 recorded sessions (or 2+ unexcused absences)
 *      3) 3+ late arrivals in a subject
 */
class TeacherDashboardService
{
    public const SCHOOL_TZ = 'Asia/Manila';

    /**
     * Build the full Teacher Dashboard view dataset.
     *
     * @return array<string, mixed>
     */
    public function buildFor(User $teacher, Request $request, ?Carbon $now = null): array
    {
        $nowManila = ($now ?? now(self::SCHOOL_TZ))->copy()->timezone(self::SCHOOL_TZ);
        $rawDate = $request->input('date');
        try {
            $targetDate = is_string($rawDate) && trim($rawDate) !== ''
                ? Carbon::parse($rawDate, self::SCHOOL_TZ)->timezone(self::SCHOOL_TZ)
                : $nowManila->copy();
        } catch (\Throwable) {
            $targetDate = $nowManila->copy();
        }

        $targetDateStr = $targetDate->toDateString();
        $isViewingToday = $targetDate->isSameDay($nowManila);
        $targetDayName = $targetDate->format('l');
        $todayIsoDow = (int) $targetDate->isoWeekday();

        // 1. Assigned classes & schedules for THIS teacher only
        $teacherSubjects = Subject::query()
            ->where('instructor_id', $teacher->id)
            ->inCurrentTerm()
            ->with('schedules')
            ->orderBy('year_level')
            ->orderBy('semester')
            ->orderBy('code')
            ->get();

        $subjectsByCode = $teacherSubjects->keyBy('code');
        $subjectCodes = $teacherSubjects->pluck('code')->filter()->values();
        $subjectIds = $teacherSubjects->pluck('id')->filter()->values();

        // 2. Batched deduplicated roster counts (at most 2 SQL queries for ALL subjects combined)
        $rosterSummary = SubjectRosterService::rosterSummary($teacherSubjects);
        $totalStudents = $rosterSummary['unique_total'];
        $rosterCountsBySubjectId = $rosterSummary['by_subject_id'];

        // 3. Today's holiday check + upcoming 30-day holidays & teacher-scoped events (meetings, exams, school events)
        $todayHoliday = $this->resolveHolidayForDate($targetDateStr);
        $upcomingEvents = $this->loadUpcomingEventsAndHolidays($teacher, $nowManila->toDateString(), $nowManila->copy()->addDays(30)->toDateString());

        // 4. Active live QR sessions for this teacher's subjects (supports multiple concurrent sessions)
        $activeSessions = $this->loadActiveSessions($subjectCodes, $subjectsByCode, $rosterCountsBySubjectId, $nowManila->toDateString());
        $activeSessionsByCode = $activeSessions->keyBy('subject_code');
        $liveSubjectCode = $activeSessions->first()?->subject_code;

        // 5. Single 14-day sargable Attendance scan -> today breakdown, per-subject today breakdown,
        //    7-day daily chart (Present/Late/Excused/Absent/Rate), and week-over-week trend delta.
        $prev14StartStr = $targetDate->copy()->subDays(13)->toDateString();
        $sevenDaysAgoStr = $targetDate->copy()->subDays(6)->toDateString();
        $prev7EndStr = $targetDate->copy()->subDays(7)->toDateString();

        $windowRows = $subjectCodes->isNotEmpty()
            ? Attendance::query()
                ->where('user_id', '!=', $teacher->id)
                ->whereHas('user', static fn ($u) => $u->where('role', 'student'))
                ->whereIn('subject_code', $subjectCodes->all())
                ->whereBetween('date', [$prev14StartStr, $targetDateStr])
                ->selectRaw('date, subject_code, status, CASE WHEN excused = TRUE THEN 1 ELSE 0 END as is_excused, COUNT(*) as total')
                ->groupBy('date', 'subject_code', 'status', DB::raw('CASE WHEN excused = TRUE THEN 1 ELSE 0 END'))
                ->toBase()
                ->get()
            : collect();

        $todayBySubject = [];
        $todayCounts = ['present' => 0, 'late' => 0, 'excused' => 0, 'absent' => 0, 'recorded' => 0];
        $dailyBuckets = [];
        $curr7d = ['total' => 0, 'attended' => 0];
        $prev7d = ['total' => 0, 'attended' => 0];

        foreach ($windowRows as $row) {
            $dayKey = substr((string) $row->date, 0, 10);
            $status = ucfirst(strtolower(trim((string) $row->status)));
            $isExcused = (int) ($row->is_excused ?? 0) === 1 || $status === 'Excused';
            $cnt = (int) $row->total;
            $code = (string) $row->subject_code;

            $effective = $isExcused
                ? 'excused'
                : match ($status) {
                    'Present' => 'present',
                    'Late' => 'late',
                    default => 'absent', // Absent or Escaped
                };
            $isAttended = $effective !== 'absent';

            if ($dayKey >= $sevenDaysAgoStr && $dayKey <= $targetDateStr) {
                $curr7d['total'] += $cnt;
                if ($isAttended) {
                    $curr7d['attended'] += $cnt;
                }
                if (!isset($dailyBuckets[$dayKey])) {
                    $dailyBuckets[$dayKey] = ['present' => 0, 'late' => 0, 'excused' => 0, 'absent' => 0];
                }
                $dailyBuckets[$dayKey][$effective] += $cnt;
            } elseif ($dayKey >= $prev14StartStr && $dayKey <= $prev7EndStr) {
                $prev7d['total'] += $cnt;
                if ($isAttended) {
                    $prev7d['attended'] += $cnt;
                }
            }

            if ($dayKey === $targetDateStr) {
                $todayCounts[$effective] += $cnt;
                $todayCounts['recorded'] += $cnt;

                if (!isset($todayBySubject[$code])) {
                    $todayBySubject[$code] = ['present' => 0, 'late' => 0, 'excused' => 0, 'absent' => 0, 'total' => 0, 'attended' => 0];
                }
                $todayBySubject[$code][$effective] += $cnt;
                $todayBySubject[$code]['total'] += $cnt;
                if ($isAttended) {
                    $todayBySubject[$code]['attended'] += $cnt;
                }
            }
        }

        $todayAttended = $todayCounts['present'] + $todayCounts['late'] + $todayCounts['excused'];
        $todayAttendanceSummary = [
            'present' => $todayCounts['present'],
            'late' => $todayCounts['late'],
            'excused' => $todayCounts['excused'],
            'absent' => $todayCounts['absent'],
            'recorded' => $todayCounts['recorded'],
            'attended' => $todayAttended,
            'rate' => $todayCounts['recorded'] > 0 ? round(($todayAttended / $todayCounts['recorded']) * 100, 1) : null,
        ];

        $attendanceTrendDelta = null;
        if ($curr7d['total'] > 0 && $prev7d['total'] > 0) {
            $currRate = ($curr7d['attended'] / $curr7d['total']) * 100;
            $prevRate = ($prev7d['attended'] / $prev7d['total']) * 100;
            $attendanceTrendDelta = round($currRate - $prevRate, 1);
        }

        // Build 7-day daily trend array for SVG/CSS bar visualization
        $weeklyTrend = [];
        $weeklyMaxRecorded = 0;
        for ($i = 6; $i >= 0; $i--) {
            $day = $targetDate->copy()->subDays($i);
            $key = $day->toDateString();
            $b = $dailyBuckets[$key] ?? ['present' => 0, 'late' => 0, 'excused' => 0, 'absent' => 0];
            $rec = $b['present'] + $b['late'] + $b['excused'] + $b['absent'];
            $att = $b['present'] + $b['late'] + $b['excused'];
            $weeklyMaxRecorded = max($weeklyMaxRecorded, $rec);
            $weeklyTrend[] = [
                'date' => $key,
                'day_short' => $day->format('D'),
                'date_short' => $day->format('M j'),
                'is_today' => $day->isSameDay($targetDate),
                'present' => $b['present'],
                'late' => $b['late'],
                'excused' => $b['excused'],
                'absent' => $b['absent'],
                'recorded' => $rec,
                'attended' => $att,
                'rate' => $rec > 0 ? (int) round(($att / $rec) * 100) : null,
            ];
        }

        // 6. All-time per-subject attendance stats (1 grouped query)
        $subjectOverallStats = $subjectCodes->isNotEmpty()
            ? Attendance::query()
                ->where('user_id', '!=', $teacher->id)
                ->whereHas('user', static fn ($u) => $u->where('role', 'student'))
                ->whereIn('subject_code', $subjectCodes->all())
                ->selectRaw(
                    'subject_code, '
                    . 'COUNT(*) as total, '
                    . "SUM(CASE WHEN status IN ('Present', 'Late', 'Excused') OR excused = TRUE THEN 1 ELSE 0 END) as attended, "
                    . "SUM(CASE WHEN status IN ('Absent', 'Escaped') AND (excused = FALSE OR excused IS NULL) THEN 1 ELSE 0 END) as unexcused_absent, "
                    . "SUM(CASE WHEN status = 'Late' AND (excused = FALSE OR excused IS NULL) THEN 1 ELSE 0 END) as late_count, "
                    . 'COUNT(DISTINCT date) as session_days, '
                    . 'COUNT(DISTINCT user_id) as unique_students'
                )
                ->groupBy('subject_code')
                ->toBase()
                ->get()
                ->keyBy('subject_code')
            : collect();

        $overallTotalLogs = 0;
        $overallAttendedLogs = 0;
        $teacherSubjects = $teacherSubjects->map(function (Subject $subject) use ($subjectOverallStats, $rosterCountsBySubjectId, &$overallTotalLogs, &$overallAttendedLogs) {
            $st = $subjectOverallStats->get($subject->code);
            $tot = (int) ($st->total ?? 0);
            $att = (int) ($st->attended ?? 0);
            $overallTotalLogs += $tot;
            $overallAttendedLogs += $att;

            $subject->overall_rate = $tot > 0 ? (int) round(($att / $tot) * 100) : null;
            $subject->recorded_logs_count = $tot;
            $subject->unexcused_absent_count = (int) ($st->unexcused_absent ?? 0);
            $subject->late_count = (int) ($st->late_count ?? 0);
            $subject->session_days_count = (int) ($st->session_days ?? 0);
            $subject->recorded_students_count = (int) ($st->unique_students ?? 0);
            $subject->roster_count = (int) ($rosterCountsBySubjectId[(int) $subject->id] ?? 0);

            return $subject;
        });

        $overallAttendanceRate = $overallTotalLogs > 0
            ? round(($overallAttendedLogs / $overallTotalLogs) * 100, 1)
            : null;

        // 7. Build accurate Teaching Schedule rows (with per-day accurate slot times & distinct QR vs scheduled states)
        $scheduleData = $this->buildScheduleRows(
            teacherSubjects: $teacherSubjects,
            todayBySubject: $todayBySubject,
            activeSessionsByCode: $activeSessionsByCode,
            targetDate: $targetDate,
            nowManila: $nowManila,
            isViewingToday: $isViewingToday,
            targetDayName: $targetDayName,
            todayIsoDow: $todayIsoDow,
            todayHoliday: $todayHoliday,
        );

        // 8. Class attendance comparison list (sorted lowest rate first, no-data classes last)
        $classComparison = $teacherSubjects
            ->map(function (Subject $subject) use ($todayBySubject, $activeSessionsByCode) {
                $todayStats = $todayBySubject[$subject->code] ?? null;
                return [
                    'code' => (string) $subject->code,
                    'name' => (string) $subject->name,
                    'section' => trim((string) ($subject->section ?? '')),
                    'roster_count' => (int) ($subject->roster_count ?? 0),
                    'overall_rate' => $subject->overall_rate,
                    'recorded_logs' => (int) ($subject->recorded_logs_count ?? 0),
                    'session_days' => (int) ($subject->session_days_count ?? 0),
                    'unexcused_absent' => (int) ($subject->unexcused_absent_count ?? 0),
                    'late_count' => (int) ($subject->late_count ?? 0),
                    'today_recorded' => (int) ($todayStats['total'] ?? 0),
                    'is_qr_live' => $activeSessionsByCode->has($subject->code),
                ];
            })
            ->sort(function (array $a, array $b): int {
                $aHas = $a['overall_rate'] !== null;
                $bHas = $b['overall_rate'] !== null;
                if ($aHas !== $bHas) {
                    return $aHas ? -1 : 1;
                }
                if ($aHas && $bHas && $a['overall_rate'] !== $b['overall_rate']) {
                    return $a['overall_rate'] <=> $b['overall_rate'];
                }
                return strcmp($a['code'], $b['code']);
            })
            ->values();

        $lowAttendanceClasses = $classComparison
            ->filter(fn (array $c) => $c['overall_rate'] !== null && $c['overall_rate'] < 80)
            ->values();

        // 9. Action Queue: Pending Excuses + Pending Attendance Corrections + Pending Student Assistant Reports
        $pendingQueues = $this->loadPendingQueues($teacher, $subjectCodes, $subjectIds);

        // 10. Student Attendance Concerns (real OSAS consecutive-3, <80% rate, and >=3 lates rules)
        $studentConcernsData = $this->loadStudentConcerns($teacher, $subjectCodes, $subjectsByCode, $rosterSummary['unique_student_ids']);

        // 11. Recent Attendance Activity (latest 6 student entries across this teacher's classes)
        $recentAttendance = $subjectCodes->isNotEmpty()
            ? Attendance::query()
                ->with(['user:id,name,student_number', 'subject:id,code,name'])
                ->where('user_id', '!=', $teacher->id)
                ->whereHas('user', static fn ($u) => $u->where('role', 'student'))
                ->whereIn('subject_code', $subjectCodes->all())
                ->orderByDesc('date')
                ->orderByDesc('created_at')
                ->orderByDesc('id')
                ->take(6)
                ->get()
            : collect();

        // 12. Relevant Announcements (All, Teacher, Department, and Teacher's Subjects)
        $announcements = Announcement::query()
            ->with('author:id,name,role')
            ->published()
            ->visibleTo($teacher)
            ->latest('created_at')
            ->take(3)
            ->get();

        // 13. Hero Greeting & Dynamic Status Summary
        $greetHour = $nowManila->hour;
        $greeting = $greetHour < 12 ? 'Good morning' : ($greetHour < 17 ? 'Good afternoon' : 'Good evening');

        $rawNameParts = preg_split('/\s+/', trim((string) ($teacher->name ?? 'Faculty'))) ?: [];
        $honorifics = ['prof.', 'prof', 'dr.', 'dr', 'mr.', 'mr', 'ms.', 'ms', 'mrs.', 'mrs', 'engr.', 'engr'];
        $firstName = $rawNameParts[0] ?? 'Faculty';
        if (in_array(strtolower($firstName), $honorifics, true) && isset($rawNameParts[1])) {
            $firstName = $rawNameParts[1];
        }

        $todayRows = $scheduleData['todayRows'];
        $upcomingRows = $scheduleData['upcomingRows'];
        $orderedAllRows = $scheduleData['orderedAllRows'];
        $todayCount = $todayRows->count();
        $recordedTodayCount = $todayRows->filter(fn ($r) => $r->hasAttendanceToday || $r->isQrLive)->count();
        $needsAttendanceTodayCount = $todayHoliday
            ? 0
            : $todayRows->filter(fn ($r) => !$r->hasAttendanceToday && !$r->isQrLive && $r->rosterCount > 0 && ($r->isScheduledNow || $r->isEndedToday))->count();
        $remainingTodayCount = $todayHoliday
            ? 0
            : max(0, $todayCount - $recordedTodayCount);

        $statusSegments = [];
        if ($activeSessions->isNotEmpty()) {
            $firstLive = $activeSessions->first();
            $statusSegments[] = $firstLive->subject_code . ' live QR session active (' . $firstLive->checked_in_count . '/' . max($firstLive->checked_in_count, $firstLive->roster_count) . ' checked in)';
        } elseif ($todayHoliday) {
            $statusSegments[] = $todayHoliday->name . ' — no regular classes today';
        } elseif ($todayCount > 0) {
            $statusSegments[] = $todayCount . ' ' . \Illuminate\Support\Str::plural('class', $todayCount) . ' scheduled today';
        } else {
            $statusSegments[] = $teacherSubjects->count() . ' assigned ' . \Illuminate\Support\Str::plural('class', $teacherSubjects->count());
        }

        if ($needsAttendanceTodayCount > 0) {
            $statusSegments[] = $needsAttendanceTodayCount . ' ' . \Illuminate\Support\Str::plural('class', $needsAttendanceTodayCount) . ' awaiting attendance';
        } elseif ($pendingQueues['totalPending'] > 0) {
            $statusSegments[] = $pendingQueues['totalPending'] . ' pending ' . \Illuminate\Support\Str::plural('review', $pendingQueues['totalPending']);
        } elseif ($studentConcernsData['totalCount'] > 0) {
            $statusSegments[] = $studentConcernsData['totalCount'] . ' ' . \Illuminate\Support\Str::plural('student', $studentConcernsData['totalCount']) . ' flagged for follow-up';
        } else {
            $statusSegments[] = 'All classes and reviews are on track';
        }

        return [
            'targetDate' => $targetDate,
            'nowManila' => $nowManila,
            'isViewingToday' => $isViewingToday,
            'greeting' => $greeting,
            'firstName' => $firstName,
            'heroStatusLine' => implode(' · ', $statusSegments),
            'todayHoliday' => $todayHoliday,

            'teacherSubjects' => $teacherSubjects,
            'totalClassesCount' => $teacherSubjects->count(),
            'totalStudents' => $totalStudents,

            'activeSessions' => $activeSessions,
            'liveSubjectCode' => $liveSubjectCode,

            'todayRows' => $todayRows,
            'upcomingRows' => $upcomingRows,
            'orderedAllRows' => $orderedAllRows,
            'todayCount' => $todayCount,
            'upcomingCount' => $upcomingRows->count(),
            'recordedTodayCount' => $recordedTodayCount,
            'needsAttendanceTodayCount' => $needsAttendanceTodayCount,
            'remainingTodayCount' => $remainingTodayCount,
            'todayProgressPct' => $todayCount > 0 ? min(100, (int) round(($recordedTodayCount / $todayCount) * 100)) : 0,

            'todayAttendanceSummary' => $todayAttendanceSummary,
            'overallAttendanceRate' => $overallAttendanceRate,
            'attendanceTrendDelta' => $attendanceTrendDelta,
            'weeklyTrend' => $weeklyTrend,
            'weeklyMaxRecorded' => $weeklyMaxRecorded,
            'classComparison' => $classComparison,
            'lowAttendanceClasses' => $lowAttendanceClasses,

            'pendingExcuses' => $pendingQueues['pendingExcusesCount'],
            'pendingExcuseItems' => $pendingQueues['pendingExcuseItems'],
            'pendingCorrectionsCount' => $pendingQueues['pendingCorrectionsCount'],
            'pendingCorrectionItems' => $pendingQueues['pendingCorrectionItems'],
            'pendingAssistantReportsCount' => $pendingQueues['pendingAssistantReportsCount'],
            'pendingAssistantReportSubjectCode' => $pendingQueues['pendingAssistantReportSubjectCode'],
            'totalPendingReviews' => $pendingQueues['totalPending'],

            'studentConcerns' => $studentConcernsData['items'],
            'studentConcernsCount' => $studentConcernsData['totalCount'],
            'criticalConcernsCount' => $studentConcernsData['criticalCount'],

            'recentAttendance' => $recentAttendance,
            'announcements' => $announcements,
            'upcomingEvents' => $upcomingEvents,
        ];
    }

    /**
     * Resolve an active holiday on the target date from holidays table or holiday events.
     */
    private function resolveHolidayForDate(string $dateStr): ?object
    {
        $resolver = static function () use ($dateStr): ?object {
            $holiday = Holiday::active()->where('date', $dateStr)->first(['id', 'name', 'type', 'description', 'date']);
            if ($holiday) {
                return (object) [
                    'name' => $holiday->name,
                    'type_label' => $holiday->type_label ?? 'Holiday',
                    'description' => $holiday->description,
                    'date' => $dateStr,
                ];
            }

            $event = Event::query()
                ->where('type', 'holiday')
                ->where('status', '!=', 'cancelled')
                ->where('date', $dateStr)
                ->first(['id', 'name', 'description', 'date']);

            if ($event) {
                return (object) [
                    'name' => $event->name,
                    'type_label' => 'School Holiday',
                    'description' => $event->description,
                    'date' => $dateStr,
                ];
            }

            return null;
        };

        if (app()->runningUnitTests()) {
            return $resolver();
        }

        $calVer = (int) Cache::get('cache_ver:calendar', 1);
        return Cache::remember("teacher:holiday_on:v{$calVer}:{$dateStr}", now()->addSeconds(60), $resolver);
    }

    /**
     * Load upcoming 30-day holidays and teacher-scoped events (meetings, exams, class events, school events).
     * Never leaks another teacher's private meetings or unrelated class exams.
     *
     * @return Collection<int, object>
     */
    private function loadUpcomingEventsAndHolidays(User $teacher, string $startDate, string $endDate): Collection
    {
        $items = collect();

        $events = Event::visibleTo($teacher)
            ->with('subject:id,code,name')
            ->where('status', '!=', 'cancelled')
            ->whereBetween('date', [$startDate, $endDate])
            ->orderBy('date')
            ->orderBy('start_time')
            ->orderBy('id')
            ->limit(10)
            ->get();

        foreach ($events as $evt) {
            $dateObj = $evt->date instanceof \DateTimeInterface
                ? Carbon::instance($evt->date)->timezone(self::SCHOOL_TZ)
                : Carbon::parse($evt->date, self::SCHOOL_TZ);
            $typeLabel = match ((string) $evt->type) {
                'meeting' => 'Meeting',
                'exam' => 'Exam',
                'class' => 'Class Event',
                'holiday' => 'Holiday',
                default => 'School Event',
            };
            $items->push((object) [
                'id' => 'evt_' . $evt->id,
                'name' => (string) $evt->name,
                'type' => (string) $evt->type,
                'type_label' => $typeLabel,
                'date' => $dateObj,
                'date_key' => $dateObj->toDateString(),
                'start_time' => $evt->start_time ? Carbon::parse($evt->start_time)->format('g:i A') : null,
                'location' => trim((string) ($evt->location ?? '')),
                'subject_code' => $evt->subject?->code,
                'description' => trim((string) ($evt->description ?? '')),
            ]);
        }

        $calVer = (int) Cache::get('cache_ver:calendar', 1);
        $holidayResolver = static fn () => Holiday::active()
            ->whereBetween('date', [$startDate, $endDate])
            ->orderBy('date')
            ->limit(10)
            ->get();

        $holidays = app()->runningUnitTests()
            ? $holidayResolver()
            : Cache::remember("teacher:upcoming_holidays:v{$calVer}:{$startDate}:{$endDate}", now()->addSeconds(60), $holidayResolver);

        foreach ($holidays as $hol) {
            $dateObj = $hol->date instanceof \DateTimeInterface
                ? Carbon::instance($hol->date)->timezone(self::SCHOOL_TZ)
                : Carbon::parse($hol->date, self::SCHOOL_TZ);
            $items->push((object) [
                'id' => 'hol_' . $hol->id,
                'name' => (string) $hol->name,
                'type' => 'holiday',
                'type_label' => $hol->type_label ?: 'Holiday',
                'date' => $dateObj,
                'date_key' => $dateObj->toDateString(),
                'start_time' => null,
                'location' => '',
                'subject_code' => null,
                'description' => trim((string) ($hol->description ?? '')),
            ]);
        }

        return $items
            ->unique(fn ($item) => $item->date_key . '_' . mb_strtolower(trim($item->name)))
            ->sortBy(fn ($item) => $item->date_key . '_' . ($item->start_time ? '1' : '0') . '_' . $item->name)
            ->values()
            ->take(4);
    }

    /**
     * Load all currently active live QR sessions for this teacher's subjects with live check-in counts.
     *
     * @param Collection<int, string> $subjectCodes
     * @param Collection<string, Subject> $subjectsByCode
     * @param array<int, int> $rosterCountsBySubjectId
     * @return Collection<int, object>
     */
    private function loadActiveSessions(
        Collection $subjectCodes,
        Collection $subjectsByCode,
        array $rosterCountsBySubjectId,
        string $todayStr
    ): Collection {
        if ($subjectCodes->isEmpty()) {
            return collect();
        }

        $sessions = AttendanceSession::query()
            ->whereIn('subject_code', $subjectCodes->all())
            ->where('active', true)
            ->where('session_ends_at', '>', now())
            ->orderByDesc('id')
            ->get();

        if ($sessions->isEmpty()) {
            return collect();
        }

        // Keep the latest active session per subject code
        $sessions = $sessions->unique('subject_code')->values();

        $checkInCounts = Attendance::query()
            ->whereIn('session_id', $sessions->modelKeys())
            ->where('date', $todayStr)
            ->whereIn('status', ['Present', 'Late'])
            ->where(static fn ($q) => $q->where('excused', false)->orWhereNull('excused'))
            ->whereHas('user', static fn ($u) => $u->where('role', 'student'))
            ->selectRaw('session_id, COUNT(*) as total')
            ->groupBy('session_id')
            ->pluck('total', 'session_id');

        return $sessions->map(function (AttendanceSession $session) use ($subjectsByCode, $rosterCountsBySubjectId, $checkInCounts) {
            $subject = $subjectsByCode->get($session->subject_code);
            $endsAt = $session->session_ends_at?->copy()->timezone(self::SCHOOL_TZ);
            $roster = $subject ? (int) ($rosterCountsBySubjectId[(int) $subject->id] ?? 0) : 0;
            $checkedIn = (int) $checkInCounts->get($session->id, 0);

            return (object) [
                'id' => (int) $session->id,
                'subject_code' => (string) $session->subject_code,
                'subject_name' => (string) ($subject?->name ?? $session->subject_code),
                'section' => trim((string) ($subject?->section ?? '')),
                'checked_in_count' => $checkedIn,
                'roster_count' => $roster,
                'ends_at' => $endsAt,
                'ends_at_ms' => $endsAt ? $endsAt->getTimestampMs() : null,
                'ends_at_formatted' => $endsAt ? $endsAt->format('g:i A') : null,
            ];
        });
    }

    /**
     * Build schedule rows with exact slot times for both today's slots and the nearest upcoming day's slot.
     *
     * @param Collection<int, Subject> $teacherSubjects
     * @param array<string, array{present: int, late: int, excused: int, absent: int, total: int, attended: int}> $todayBySubject
     * @param Collection<string, object> $activeSessionsByCode
     * @return array{todayRows: Collection<int, object>, upcomingRows: Collection<int, object>, orderedAllRows: Collection<int, object>}
     */
    private function buildScheduleRows(
        Collection $teacherSubjects,
        array $todayBySubject,
        Collection $activeSessionsByCode,
        Carbon $targetDate,
        Carbon $nowManila,
        bool $isViewingToday,
        string $targetDayName,
        int $todayIsoDow,
        ?object $todayHoliday
    ): array {
        $dayShortMap = [
            'Monday' => 'Mon',
            'Tuesday' => 'Tue',
            'Wednesday' => 'Wed',
            'Thursday' => 'Thu',
            'Friday' => 'Fri',
            'Saturday' => 'Sat',
            'Sunday' => 'Sun',
        ];
        $dayOrderMap = [
            'Monday' => 1,
            'Tuesday' => 2,
            'Wednesday' => 3,
            'Thursday' => 4,
            'Friday' => 5,
            'Saturday' => 6,
            'Sunday' => 7,
        ];

        $allRows = $teacherSubjects->map(function (Subject $cls) use (
            $todayBySubject,
            $activeSessionsByCode,
            $targetDate,
            $nowManila,
            $isViewingToday,
            $targetDayName,
            $todayIsoDow,
            $todayHoliday,
            $dayShortMap,
            $dayOrderMap
        ) {
            // A test class opened by hand has class today, also on a holiday.
            $openedSlot = TestDataService::openingSlot($cls, $targetDate);
            $todaySlots = $openedSlot ? collect([$openedSlot]) : $cls->schedules
                ->filter(fn ($sc) => strcasecmp((string) $sc->day, $targetDayName) === 0)
                ->sortBy('start_time')
                ->values();

            $isTodayClass = $todaySlots->isNotEmpty();
            $liveSession = $isViewingToday ? $activeSessionsByCode->get($cls->code) : null;
            $isQrLive = $liveSession !== null;

            // Choose the most relevant slot for today (ongoing -> next upcoming -> latest ended)
            $activeTodaySlot = null;
            $isScheduledNow = false;
            $isUpcomingToday = false;
            $isEndedToday = false;
            $startAt = null;
            $endAt = null;

            if ($isTodayClass) {
                $parsedTodaySlots = $todaySlots->map(function ($sc) use ($targetDate) {
                    $hasT = !empty($sc->start_time) && !empty($sc->end_time);
                    return (object) [
                        'schedule' => $sc,
                        'hasTimes' => $hasT,
                        'start' => $hasT ? Carbon::parse($targetDate->toDateString() . ' ' . $sc->start_time, self::SCHOOL_TZ) : null,
                        'end' => $hasT ? Carbon::parse($targetDate->toDateString() . ' ' . $sc->end_time, self::SCHOOL_TZ) : null,
                    ];
                });

                if ($isViewingToday) {
                    $ongoing = $parsedTodaySlots->first(fn ($s) => $s->hasTimes && $nowManila->gte($s->start) && $nowManila->lt($s->end));
                    $upcoming = $parsedTodaySlots->first(fn ($s) => $s->hasTimes && $nowManila->lt($s->start));
                    $chosen = $ongoing ?? $upcoming ?? $parsedTodaySlots->last();
                    $activeTodaySlot = $chosen->schedule;
                    $startAt = $chosen->start;
                    $endAt = $chosen->end;
                    if ($chosen->hasTimes) {
                        $isScheduledNow = $ongoing !== null;
                        $isUpcomingToday = !$isScheduledNow && $upcoming !== null;
                        $isEndedToday = !$isScheduledNow && !$isUpcomingToday && $nowManila->gte($chosen->end);
                    }
                } else {
                    $chosen = $parsedTodaySlots->first();
                    $activeTodaySlot = $chosen->schedule;
                    $startAt = $chosen->start;
                    $endAt = $chosen->end;
                }
            }

            // Compute exact nearest upcoming slot across ALL weekly schedules (using THAT slot's exact start time & room)
            $minDaysAhead = 8;
            $nearestSlot = null;
            $nearestDayLabel = null;
            foreach ($cls->schedules as $sc) {
                $dIdx = $dayOrderMap[$sc->day] ?? null;
                if ($dIdx === null) {
                    continue;
                }
                $diff = ($dIdx - $todayIsoDow + 7) % 7;
                if ($diff === 0) {
                    if (!$isViewingToday || (!$isUpcomingToday && !$isScheduledNow && !$isQrLive)) {
                        $diff = 7;
                    }
                }
                $slotMinutes = !empty($sc->start_time)
                    ? (int) Carbon::parse($sc->start_time)->format('H') * 60 + (int) Carbon::parse($sc->start_time)->format('i')
                    : 1440;
                $bestMinutes = $nearestSlot && !empty($nearestSlot->start_time)
                    ? (int) Carbon::parse($nearestSlot->start_time)->format('H') * 60 + (int) Carbon::parse($nearestSlot->start_time)->format('i')
                    : 1441;

                if ($diff < $minDaysAhead || ($diff === $minDaysAhead && $slotMinutes < $bestMinutes)) {
                    $minDaysAhead = $diff;
                    $nearestSlot = $sc;
                    $nearestDayLabel = $diff === 0 ? 'Today' : ($dayShortMap[$sc->day] ?? $sc->day);
                }
            }

            $displaySlot = $activeTodaySlot ?? $nearestSlot ?? $cls->schedules->first();
            $roomRaw = trim((string) ($displaySlot?->room ?? $cls->room ?? ''));
            $roomDisplay = ($roomRaw !== '' && strtoupper($roomRaw) !== 'TBA') ? $roomRaw : 'Room TBA';

            $daysOrdered = $cls->schedules
                ->pluck('day')
                ->unique()
                ->sortBy(fn ($d) => $dayOrderMap[$d] ?? 99)
                ->map(fn ($d) => $dayShortMap[$d] ?? $d)
                ->values()
                ->all();
            $daysLabel = !empty($daysOrdered) ? implode('/', $daysOrdered) : 'Schedule TBA';

            if ($isTodayClass && $startAt && $endAt) {
                $timeWindow = $startAt->format('g:i A') . ' – ' . $endAt->format('g:i A');
            } elseif ($displaySlot && !empty($displaySlot->start_time) && !empty($displaySlot->end_time)) {
                $timeWindow = Carbon::parse($displaySlot->start_time)->format('g:i A')
                    . ' – '
                    . Carbon::parse($displaySlot->end_time)->format('g:i A');
            } else {
                $timeWindow = 'Flexible';
            }

            $nextTimeLabel = $nearestDayLabel ?? ($daysOrdered[0] ?? 'Unscheduled');
            if ($nearestSlot && !empty($nearestSlot->start_time)) {
                $nextTimeLabel .= ' ' . Carbon::parse($nearestSlot->start_time)->format('g:i A');
            }

            $todayStats = $todayBySubject[$cls->code] ?? null;
            $todayTotal = (int) ($todayStats['total'] ?? 0);
            $todayAttended = (int) ($todayStats['attended'] ?? 0);
            $hasAttendanceToday = $todayTotal > 0;
            $rosterCount = (int) ($cls->roster_count ?? 0);

            // Explicit, unambiguous schedule status for teachers
            if ($isQrLive) {
                $stateKey = 'qr_live';
            } elseif ($todayHoliday && $isTodayClass && !$openedSlot) {
                $stateKey = 'holiday';
            } elseif ($isTodayClass && $hasAttendanceToday) {
                $stateKey = 'completed';
            } elseif ($rosterCount === 0 && $isTodayClass && ($isScheduledNow || $isEndedToday)) {
                $stateKey = 'no_students'; // Nobody to take attendance for.
            } elseif ($isTodayClass && $isScheduledNow) {
                $stateKey = 'needs_attendance_now';
            } elseif ($isTodayClass && $isEndedToday) {
                $stateKey = 'missed_roll';
            } elseif ($isTodayClass && $isUpcomingToday) {
                $stateKey = 'upcoming_today';
            } elseif ($isTodayClass) {
                $stateKey = 'scheduled_today';
            } else {
                $stateKey = 'upcoming_week';
            }

            $sortMinutes = $startAt
                ? ((int) $startAt->format('H') * 60 + (int) $startAt->format('i'))
                : ($displaySlot && !empty($displaySlot->start_time)
                    ? ((int) Carbon::parse($displaySlot->start_time)->format('H') * 60 + (int) Carbon::parse($displaySlot->start_time)->format('i'))
                    : 1440);

            return (object) [
                'subject' => $cls,
                'isToday' => $isTodayClass,
                'extraTodaySlots' => max(0, $todaySlots->count() - 1),
                'isQrLive' => $isQrLive,
                'liveSession' => $liveSession,
                'isScheduledNow' => $isScheduledNow,
                'isUpcomingToday' => $isUpcomingToday,
                'isEndedToday' => $isEndedToday,
                'stateKey' => $stateKey,
                'hasAttendanceToday' => $hasAttendanceToday,
                'todayPresent' => (int) ($todayStats['present'] ?? 0),
                'todayLate' => (int) ($todayStats['late'] ?? 0),
                'todayExcused' => (int) ($todayStats['excused'] ?? 0),
                'todayAbsent' => (int) ($todayStats['absent'] ?? 0),
                'todayTotal' => $todayTotal,
                'todayAttended' => $todayAttended,
                'rosterCount' => $rosterCount,
                'room' => $roomDisplay,
                'daysLabel' => $daysLabel,
                'timeWindow' => $timeWindow,
                'startFormatted' => $startAt ? $startAt->format('g:i A') : null,
                'nextTimeLabel' => $nextTimeLabel,
                'minDaysAhead' => $minDaysAhead,
                'startSortMinutes' => $sortMinutes,
                'avgRate' => $cls->overall_rate,
            ];
        });

        // Sort Today rows: Live QR first -> Needs Attendance Now -> Chronological
        $todayRows = $allRows
            ->filter(fn ($r) => $r->isToday)
            ->sort(function ($a, $b): int {
                $prio = fn ($r) => match ($r->stateKey) {
                    'qr_live' => 0,
                    'needs_attendance_now' => 1,
                    default => 2,
                };
                return ($prio($a) <=> $prio($b)) ?: ($a->startSortMinutes <=> $b->startSortMinutes);
            })
            ->values();

        $upcomingRows = $allRows
            ->filter(fn ($r) => !$r->isToday)
            ->sort(function ($a, $b): int {
                if ($a->isQrLive !== $b->isQrLive) {
                    return $a->isQrLive ? -1 : 1;
                }
                return (($a->minDaysAhead * 2000) + $a->startSortMinutes) <=> (($b->minDaysAhead * 2000) + $b->startSortMinutes);
            })
            ->values();

        return [
            'todayRows' => $todayRows,
            'upcomingRows' => $upcomingRows,
            'orderedAllRows' => $todayRows->concat($upcomingRows)->values(),
        ];
    }

    /**
     * Load pending student excuse submissions, attendance corrections, and student assistant attendance reports.
     * Excludes teacher's own faculty excuses.
     *
     * @param Collection<int, string> $subjectCodes
     * @param Collection<int, int> $subjectIds
     * @return array<string, mixed>
     */
    private function loadPendingQueues(User $teacher, Collection $subjectCodes, Collection $subjectIds): array
    {
        if ($subjectCodes->isEmpty()) {
            return [
                'pendingExcusesCount' => 0,
                'pendingExcuseItems' => collect(),
                'pendingCorrectionsCount' => 0,
                'pendingCorrectionItems' => collect(),
                'pendingAssistantReportsCount' => 0,
                'pendingAssistantReportSubjectCode' => null,
                'totalPending' => 0,
            ];
        }

        // 1. Pending student excuses (excluding teacher's own excuses)
        $excuseQuery = ExcuseSubmission::query()
            ->where('status', 'pending')
            ->where('user_id', '!=', $teacher->id)
            ->whereHas('user', static fn ($u) => $u->where('role', 'student'))
            ->whereHas('attendance', static fn ($a) => $a->whereIn('subject_code', $subjectCodes->all()));

        $excusePreview = (clone $excuseQuery)
            ->with([
                'user:id,name,student_number',
                'attendance:id,subject_code,subject_name,date',
            ])
            ->latest()
            ->take(5)
            ->get();

        if ($excusePreview->count() > 4) {
            $pendingExcusesCount = (clone $excuseQuery)->count();
            $pendingExcuseItems = $excusePreview->take(4)->values();
        } else {
            $pendingExcusesCount = $excusePreview->count();
            $pendingExcuseItems = $excusePreview;
        }

        // 2. Pending student attendance corrections
        $correctionQuery = AttendanceCorrection::query()
            ->where('status', 'pending')
            ->whereHas('attendance', static fn ($a) => $a->whereIn('subject_code', $subjectCodes->all()));

        $correctionPreview = (clone $correctionQuery)
            ->with([
                'student:id,name,student_number',
                'attendance:id,subject_code,subject_name,date,status',
            ])
            ->latest()
            ->take(4)
            ->get();

        if ($correctionPreview->count() > 3) {
            $pendingCorrectionsCount = (clone $correctionQuery)->count();
            $pendingCorrectionItems = $correctionPreview->take(3)->values();
        } else {
            $pendingCorrectionsCount = $correctionPreview->count();
            $pendingCorrectionItems = $correctionPreview;
        }

        // 3. Pending student assistant attendance reports (if feature used)
        $pendingAssistantReportsCount = 0;
        $pendingAssistantReportSubjectCode = null;
        try {
            $assistantQuery = StudentAssistantAttendanceReport::query()
                ->where('review_status', 'pending')
                ->whereHas('session', static fn ($s) => $s->whereIn('subject_code', $subjectCodes->all()));

            $pendingAssistantReportsCount = (clone $assistantQuery)->count();
            if ($pendingAssistantReportsCount > 0) {
                $pendingAssistantReportSubjectCode = $assistantQuery
                    ->with('session:id,subject_code')
                    ->latest('id')
                    ->first()
                    ?->session?->subject_code;
            }
        } catch (\Throwable) {
            // Gracefully ignore if table not present in partial schema states
        }

        return [
            'pendingExcusesCount' => $pendingExcusesCount,
            'pendingExcuseItems' => $pendingExcuseItems,
            'pendingCorrectionsCount' => $pendingCorrectionsCount,
            'pendingCorrectionItems' => $pendingCorrectionItems,
            'pendingAssistantReportsCount' => $pendingAssistantReportsCount,
            'pendingAssistantReportSubjectCode' => $pendingAssistantReportSubjectCode,
            'totalPending' => $pendingExcusesCount + $pendingCorrectionsCount + $pendingAssistantReportsCount,
        ];
    }

    /**
     * Identify students requiring attendance follow-up using actual school attendance rules:
     *  - 3+ consecutive unexcused absences in a subject (OSAS readmission rule)
     *  - Attendance rate < 80% in a subject (with >= 2 recorded sessions, or >= 2 unexcused absences)
     *  - 3+ late arrivals in a subject
     *
     * Strictly scoped to active students in this teacher's subjects.
     *
     * @param Collection<int, string> $subjectCodes
     * @param Collection<string, Subject> $subjectsByCode
     * @param array<int, int> $rosterStudentIds
     * @return array{items: Collection<int, object>, totalCount: int, criticalCount: int}
     */
    private function loadStudentConcerns(User $teacher, Collection $subjectCodes, Collection $subjectsByCode, array $rosterStudentIds = []): array
    {
        if ($subjectCodes->isEmpty()) {
            return ['items' => collect(), 'totalCount' => 0, 'criticalCount' => 0];
        }

        $rosterIdSet = array_flip($rosterStudentIds);

        // Aggregate per (student, subject) for active non-pending students with at least 1 unexcused absence or 3+ lates
        $candidateStats = Attendance::query()
            ->join('users', 'users.id', '=', 'attendances.user_id')
            ->where('attendances.user_id', '!=', $teacher->id)
            ->where('users.role', 'student')
            ->where('users.student_registration_pending', false)
            ->where(static fn ($q) => $q->where('users.is_active', true)->orWhereNull('users.is_active'))
            ->whereNull('users.deleted_at')
            ->whereIn('attendances.subject_code', $subjectCodes->all())
            ->selectRaw(
                'attendances.user_id, '
                . 'attendances.subject_code, '
                . 'users.name as student_name, '
                . 'users.student_number, '
                . 'COUNT(*) as total_sessions, '
                . "SUM(CASE WHEN attendances.status IN ('Present', 'Late', 'Excused') OR attendances.excused = TRUE THEN 1 ELSE 0 END) as attended_sessions, "
                . "SUM(CASE WHEN attendances.status IN ('Absent', 'Escaped') AND (attendances.excused = FALSE OR attendances.excused IS NULL) THEN 1 ELSE 0 END) as unexcused_absences, "
                . "SUM(CASE WHEN attendances.status = 'Late' AND (attendances.excused = FALSE OR attendances.excused IS NULL) THEN 1 ELSE 0 END) as late_count"
            )
            ->groupBy('attendances.user_id', 'attendances.subject_code', 'users.name', 'users.student_number')
            ->havingRaw(
                "SUM(CASE WHEN attendances.status IN ('Absent', 'Escaped') AND (attendances.excused = FALSE OR attendances.excused IS NULL) THEN 1 ELSE 0 END) >= 2 "
                . "OR SUM(CASE WHEN attendances.status = 'Late' AND (attendances.excused = FALSE OR attendances.excused IS NULL) THEN 1 ELSE 0 END) >= 3 "
                . "OR (COUNT(*) >= 2 AND (SUM(CASE WHEN attendances.status IN ('Present', 'Late', 'Excused') OR attendances.excused = TRUE THEN 1 ELSE 0 END) * 100) < (COUNT(*) * 80))"
            )
            ->toBase()
            ->get();

        if ($candidateStats->isEmpty()) {
            return ['items' => collect(), 'totalCount' => 0, 'criticalCount' => 0];
        }

        // Batch-check consecutive unexcused absences for candidates with >= 3 unexcused absences
        $consecutiveCandidateIds = $candidateStats
            ->filter(fn ($r) => (int) $r->unexcused_absences >= 3)
            ->pluck('user_id')
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values();

        $consecutiveKeys = [];
        if ($consecutiveCandidateIds->isNotEmpty()) {
            $recentRows = Attendance::query()
                ->whereIn('user_id', $consecutiveCandidateIds->all())
                ->whereIn('subject_code', $subjectCodes->all())
                ->orderByDesc('date')
                ->orderByDesc('id')
                ->get(['user_id', 'subject_code', 'date', 'status', 'excused']);

            foreach ($recentRows->groupBy(fn ($r) => $r->user_id . '|' . $r->subject_code) as $pairKey => $rows) {
                $lastThree = $rows->take(3)->values();
                if ($lastThree->count() < 3) {
                    continue;
                }
                $allUnexcusedAbsent = $lastThree->every(
                    fn ($r) => in_array((string) $r->status, ['Absent', 'Escaped'], true) && !(bool) $r->excused
                );
                if (!$allUnexcusedAbsent) {
                    continue;
                }
                $dates = $lastThree
                    ->map(fn ($r) => $r->date instanceof Carbon ? $r->date->copy() : Carbon::parse((string) $r->date))
                    ->sort()
                    ->values();
                $isConsecutive = true;
                for ($i = 1; $i < $dates->count(); $i++) {
                    if (abs($dates[$i]->diffInDays($dates[$i - 1])) > 7) {
                        $isConsecutive = false;
                        break;
                    }
                }
                if ($isConsecutive) {
                    $consecutiveKeys[$pairKey] = true;
                }
            }
        }

        // Batch-load existing warnings for flagged students in this teacher's subjects
        $allCandidateUserIds = $candidateStats->pluck('user_id')->map(fn ($id) => (int) $id)->unique()->values();
        $warningsByPair = Warning::query()
            ->whereIn('user_id', $allCandidateUserIds->all())
            ->whereIn('subject_code', $subjectCodes->all())
            ->orderByDesc('id')
            ->get(['user_id', 'subject_code', 'type'])
            ->groupBy(fn (Warning $w) => $w->user_id . '|' . $w->subject_code);

        $concerns = $candidateStats->map(function ($row) use ($subjectsByCode, $consecutiveKeys, $warningsByPair, $rosterIdSet) {
            $uid = (int) $row->user_id;
            $code = (string) $row->subject_code;
            $pairKey = $uid . '|' . $code;
            $total = (int) $row->total_sessions;
            $attended = (int) $row->attended_sessions;
            $absences = (int) $row->unexcused_absences;
            $lates = (int) $row->late_count;
            $rate = $total > 0 ? (int) round(($attended / $total) * 100) : 100;
            $isConsecutive3 = isset($consecutiveKeys[$pairKey]);
            $latestWarning = $warningsByPair->get($pairKey)?->first();
            $canViewProfile = isset($rosterIdSet[$uid]);

            if ($isConsecutive3) {
                $severity = 'critical';
                $severityRank = 0;
                $reasonLabel = '3+ consecutive absences (OSAS)';
            } elseif ($rate < 65 || $absences >= 3) {
                $severity = 'critical';
                $severityRank = 1;
                $reasonLabel = $rate . '% attendance · ' . $absences . ' ' . \Illuminate\Support\Str::plural('absence', $absences);
            } elseif ($rate < 80 || $absences >= 2) {
                $severity = 'warning';
                $severityRank = 2;
                $reasonLabel = $rate . '% attendance · ' . $absences . ' ' . \Illuminate\Support\Str::plural('absence', $absences);
            } else {
                $severity = 'caution';
                $severityRank = 3;
                $reasonLabel = $lates . ' late ' . \Illuminate\Support\Str::plural('arrival', $lates);
            }

            return (object) [
                'student_id' => $uid,
                'student_name' => (string) $row->student_name,
                'student_number' => (string) ($row->student_number ?? ''),
                'subject_code' => $code,
                'subject_name' => (string) ($subjectsByCode->get($code)?->name ?? $code),
                'total_sessions' => $total,
                'attended_sessions' => $attended,
                'unexcused_absences' => $absences,
                'late_count' => $lates,
                'rate' => $rate,
                'is_consecutive_3' => $isConsecutive3,
                'severity' => $severity,
                'severity_rank' => $severityRank,
                'reason_label' => $reasonLabel,
                'has_warning' => $latestWarning !== null,
                'warning_type' => $latestWarning?->type,
                'can_view_profile' => $canViewProfile,
                'detail_url' => $canViewProfile
                    ? route('teacher.student', $uid)
                    : route('teacher.classroom.show', ['subjectCode' => $code, 'tab' => 'records']),
            ];
        })->sort(function ($a, $b): int {
            return ($a->severity_rank <=> $b->severity_rank)
                ?: ($a->rate <=> $b->rate)
                ?: ($b->unexcused_absences <=> $a->unexcused_absences)
                ?: ($b->late_count <=> $a->late_count)
                ?: strcmp($a->student_name, $b->student_name);
        })->values();

        // Keep unique student count for executive clarity while showing top 5 actionable student-subject flags
        $uniqueStudentCount = $concerns->pluck('student_id')->unique()->count();
        $criticalCount = $concerns->where('severity', 'critical')->pluck('student_id')->unique()->count();

        return [
            'items' => $concerns->take(5)->values(),
            'totalCount' => $uniqueStudentCount,
            'criticalCount' => $criticalCount,
        ];
    }
}
