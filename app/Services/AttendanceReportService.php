<?php

namespace App\Services;

use App\Exports\AttendanceReportWorkbook;
use App\Models\Attendance;
use App\Models\Subject;
use App\Models\User;
use App\Traits\SanitizesExport;
use Carbon\Carbon;
use Generator;
use Illuminate\Database\Eloquent\Builder;
use Maatwebsite\Excel\Excel;
use Maatwebsite\Excel\Facades\Excel as Spreadsheet;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AttendanceReportService
{
    use SanitizesExport;

    private function safeDateString(mixed $value, ?string $fallback = null): ?string
    {
        if (!is_string($value) || trim($value) === '') {
            return $fallback;
        }
        try {
            return Carbon::parse(trim($value))->toDateString();
        } catch (\Throwable) {
            return $fallback;
        }
    }

    /**
     * @param list<string>|null $subjectCodes
     * @return Builder<Attendance>
     */
    public function recordsQuery(array $filters, ?array $subjectCodes = null): Builder
    {
        $query = Attendance::with(['user', 'subject', 'academicYear', 'session'])
            ->whereNotExists(function ($sub) {
                $sub->selectRaw('1')
                    ->from('users')
                    ->whereColumn('users.id', 'attendances.user_id')
                    ->where('users.role', '!=', 'student');
            })
            ->orderByDesc('date')->orderByDesc('time_in')->orderByDesc('id');

        if ($subjectCodes !== null) {
            $query->whereIn('subject_code', $subjectCodes);
        }

        $fallbackCode = $filters['subject'] ?? $filters['subject_code'] ?? null;
        if (filled($filters['subject_id'] ?? null)) {
            $subjectId = (int) $filters['subject_id'];
            $query->where(function (Builder $q) use ($subjectId, $fallbackCode) {
                $q->where('subject_id', $subjectId);
                if (filled($fallbackCode)) {
                    $q->orWhere(fn (Builder $legacy) => $legacy->whereNull('subject_id')->where('subject_code', $fallbackCode));
                }
            });
        } elseif (filled($fallbackCode)) {
            $query->where('subject_code', $fallbackCode);
        }

        if (filled($filters['student_id'] ?? null)) {
            $query->where('user_id', (int) $filters['student_id']);
        }

        $sessionFilter = $filters['session_id'] ?? null;
        if ($sessionFilter === 'manual') {
            $query->whereNull('session_id');
        } elseif (filled($sessionFilter) && is_numeric($sessionFilter)) {
            $query->where('session_id', (int) $sessionFilter);
        }

        foreach (['date' => '=', 'date_from' => '>=', 'date_to' => '<='] as $filter => $operator) {
            if (filled($filters[$filter] ?? null)) {
                $parsed = $this->safeDateString($filters[$filter]);
                if ($parsed !== null) {
                    $query->where('date', $operator, $parsed);
                }
            }
        }

        $status = strtolower(trim((string) ($filters['status'] ?? '')));
        if ($status === 'excused') {
            $query->where(function (Builder $attendance) {
                $attendance->where('excused', true)
                    ->orWhere('status', 'Excused');
            });
        } elseif ($status !== '') {
            $query->where('status', ucfirst($status))
                ->where(fn (Builder $attendance) => $attendance->where('excused', false)->orWhereNull('excused'));
        }

        foreach (['course', 'year_level', 'semester'] as $filter) {
            if (filled($filters[$filter] ?? null)) {
                $query->whereHas('user', fn (Builder $student) => $student->where($filter, $filters[$filter]));
            }
        }
        $search = $filters['search'] ?? $filters['student_name'] ?? null;
        if (filled($search)) {
            $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], trim((string) $search));
            $query->whereHas('user', function (Builder $student) use ($escaped) {
                $student->where('name', 'like', "%{$escaped}%")
                    ->orWhere('student_number', 'like', "%{$escaped}%");
            });
        }

        return $query;
    }

    /**
     * Compute complete mutually-exclusive attendance counts and turnout rate for a scoped query.
     *
     * @param Builder<Attendance> $query
     * @return array{total: int, present: int, late: int, absent: int, excused: int, rate: int}
     */
    public function summarizeQuery(Builder $query): array
    {
        $baseQuery = (clone $query)->toBase();
        $baseQuery->orders = null;
        $baseQuery->limit = null;
        $baseQuery->offset = null;

        $summary = $baseQuery->selectRaw("
            COUNT(*) as total,
            SUM(CASE WHEN excused = TRUE OR LOWER(COALESCE(status, '')) = 'excused' THEN 1 ELSE 0 END) as excused_count,
            SUM(CASE WHEN (excused IS NULL OR excused = FALSE) AND LOWER(COALESCE(status, '')) = 'present' THEN 1 ELSE 0 END) as present_count,
            SUM(CASE WHEN (excused IS NULL OR excused = FALSE) AND LOWER(COALESCE(status, '')) = 'late' THEN 1 ELSE 0 END) as late_count,
            SUM(CASE WHEN (excused IS NULL OR excused = FALSE) AND LOWER(COALESCE(status, '')) NOT IN ('present', 'late', 'excused') THEN 1 ELSE 0 END) as absent_count
        ")->first();

        $total = (int) ($summary->total ?? 0);
        $present = (int) ($summary->present_count ?? 0);
        $late = (int) ($summary->late_count ?? 0);
        $absent = (int) ($summary->absent_count ?? 0);
        $excused = (int) ($summary->excused_count ?? 0);
        $rate = $total > 0 ? (int) round((($present + $late) / $total) * 100) : 0;

        return [
            'total' => $total,
            'present' => $present,
            'late' => $late,
            'absent' => $absent,
            'excused' => $excused,
            'rate' => $rate,
        ];
    }

    /**
     * Generate structured attendance report based on request filters.
     */
    public function generate(array $params, ?array $scopedSubjectCodes = null): array
    {
        $type = $params['type'] ?? 'daily';
        $nowManila = now('Asia/Manila');
        $today = $nowManila->toDateString();
        $date = $params['date'] ?? $today;
        $month = $params['month'] ?? $nowManila->format('Y-m');
        $startDate = $params['start_date'] ?? $nowManila->copy()->subDays(7)->toDateString();
        $endDate = $params['end_date'] ?? $today;

        // Base attendance query (exclude faculty-excuse rows from student attendance reports)
        $baseQuery = Attendance::with(['user', 'subject', 'academicYear'])
            ->whereNotExists(function ($sub) {
                $sub->selectRaw('1')
                    ->from('users')
                    ->whereColumn('users.id', 'attendances.user_id')
                    ->where('users.role', '!=', 'student');
            });

        if ($scopedSubjectCodes !== null) {
            $baseQuery->whereIn('attendances.subject_code', $scopedSubjectCodes);
        }

        if (!empty($params['subject'])) {
            $baseQuery->where('attendances.subject_code', $params['subject']);
        }

        if (!empty($params['course'])) {
            $baseQuery->whereHas('user', fn($q) => $q->where('course', $params['course']));
        }

        if (!empty($params['year_level'])) {
            $baseQuery->whereHas('user', fn($q) => $q->where('year_level', $params['year_level']));
        }

        if (!empty($params['section'])) {
            $baseQuery->whereHas('user', fn($q) => $q->where('section', $params['section']));
        }

        $records = collect();
        $percentageData = collect();
        $summaryData = collect();
        $title = 'Attendance Report';

        $dateStr = $this->safeDateString($date, $today);
        $startDateStr = $this->safeDateString($startDate, $nowManila->copy()->subDays(7)->toDateString());
        $endDateStr = $this->safeDateString($endDate, $today);
        $monthParts = explode('-', (string) $month);
        $monthYear = (int) ($monthParts[0] ?? $nowManila->year);
        $monthNum = (int) ($monthParts[1] ?? $nowManila->month);
        if ($monthYear < 1900 || $monthYear > 2200) {
            $monthYear = $nowManila->year;
        }
        if ($monthNum < 1 || $monthNum > 12) {
            $monthNum = $nowManila->month;
        }
        $monthStr = sprintf('%04d-%02d', $monthYear, $monthNum);

        switch ($type) {
            case 'daily':
                $title = 'Daily Attendance Report - ' . Carbon::parse($dateStr)->format('F d, Y');
                $records = (clone $baseQuery)
                    ->where('date', $dateStr)
                    ->orderBy('time_in', 'asc')
                    ->get();
                break;

            case 'weekly':
                $carbonDate = Carbon::parse($dateStr);
                $weekStart = $carbonDate->copy()->startOfWeek();
                $weekEnd = $carbonDate->copy()->endOfWeek();
                $title = 'Weekly Attendance Report - ' . $weekStart->format('M d') . ' to ' . $weekEnd->format('M d, Y');
                $records = (clone $baseQuery)
                    ->whereBetween('date', [$weekStart->toDateString(), $weekEnd->toDateString()])
                    ->orderBy('date', 'asc')
                    ->orderBy('time_in', 'asc')
                    ->get();
                break;

            case 'monthly':
                $monthAnchor = Carbon::create($monthYear, $monthNum, 1);
                $title = 'Monthly Attendance Report - ' . $monthAnchor->format('F Y');
                $records = (clone $baseQuery)
                    ->whereBetween('date', [$monthAnchor->copy()->startOfMonth()->toDateString(), $monthAnchor->copy()->endOfMonth()->toDateString()])
                    ->orderBy('date', 'asc')
                    ->get();
                break;

            case 'range':
                $title = 'Date Range Report - ' . Carbon::parse($startDateStr)->format('M d, Y') . ' to ' . Carbon::parse($endDateStr)->format('M d, Y');
                $records = (clone $baseQuery)
                    ->whereBetween('date', [$startDateStr, $endDateStr])
                    ->orderBy('date', 'asc')
                    ->get();
                break;

            case 'late':
                $title = 'Late Students Report - ' . Carbon::parse($startDateStr)->format('M d, Y') . ' to ' . Carbon::parse($endDateStr)->format('M d, Y');
                $records = (clone $baseQuery)
                    ->where('status', 'Late')
                    ->whereBetween('date', [$startDateStr, $endDateStr])
                    ->orderBy('date', 'desc')
                    ->get();
                break;

            case 'absent':
                $title = 'Absent Students Report - ' . Carbon::parse($startDateStr)->format('M d, Y') . ' to ' . Carbon::parse($endDateStr)->format('M d, Y');
                $records = (clone $baseQuery)
                    ->where('status', 'Absent')
                    ->whereBetween('date', [$startDateStr, $endDateStr])
                    ->orderBy('date', 'desc')
                    ->get();
                break;

            case 'class_summary':
                $title = 'Class & Section Attendance Summary';
                $summaryData = (clone $baseQuery)->toBase()
                    ->whereBetween('attendances.date', [$startDateStr, $endDateStr])
                    ->join('users', 'attendances.user_id', '=', 'users.id')
                    ->selectRaw("
                        COALESCE(users.course, 'Unassigned') as course,
                        COALESCE(users.year_level, '0') as year_level,
                        COALESCE(users.section, 'General') as section,
                        COUNT(attendances.id) as total_records,
                        SUM(CASE WHEN (attendances.excused IS NULL OR attendances.excused = FALSE) AND attendances.status = 'Present' THEN 1 ELSE 0 END) as present_count,
                        SUM(CASE WHEN (attendances.excused IS NULL OR attendances.excused = FALSE) AND attendances.status = 'Late' THEN 1 ELSE 0 END) as late_count,
                        SUM(CASE WHEN (attendances.excused IS NULL OR attendances.excused = FALSE) AND attendances.status = 'Absent' THEN 1 ELSE 0 END) as absent_count,
                        SUM(CASE WHEN attendances.excused = TRUE OR attendances.status = 'Excused' THEN 1 ELSE 0 END) as excused_count
                    ")
                    ->groupBy('course', 'year_level', 'section')
                    ->orderBy('course')
                    ->orderBy('year_level')
                    ->orderBy('section')
                    ->get()
                    ->map(function ($row) {
                        $p = (int) $row->present_count;
                        $l = (int) $row->late_count;
                        $t = (int) $row->total_records;
                        $row->rate = $t > 0 ? round((($p + $l) / $t) * 100, 1) : 0;
                        return $row;
                    });
                break;

            case 'subject_summary':
                $title = 'Subject Attendance Summary';
                $rawSubjectSummary = (clone $baseQuery)->toBase()
                    ->whereBetween('attendances.date', [$startDateStr, $endDateStr])
                    ->selectRaw("
                        subject_code,
                        COUNT(id) as total_records,
                        SUM(CASE WHEN (excused IS NULL OR excused = FALSE) AND status = 'Present' THEN 1 ELSE 0 END) as present_count,
                        SUM(CASE WHEN (excused IS NULL OR excused = FALSE) AND status = 'Late' THEN 1 ELSE 0 END) as late_count,
                        SUM(CASE WHEN (excused IS NULL OR excused = FALSE) AND status = 'Absent' THEN 1 ELSE 0 END) as absent_count,
                        SUM(CASE WHEN excused = TRUE OR status = 'Excused' THEN 1 ELSE 0 END) as excused_count
                    ")
                    ->groupBy('subject_code')
                    ->orderBy('subject_code')
                    ->get();

                // Preload subject names in 1 query (fixes N+1)
                $summaryCodes = $rawSubjectSummary->pluck('subject_code')->filter()->unique()->values()->all();
                $subjectNamesByCode = $summaryCodes !== []
                    ? Subject::whereIn('code', $summaryCodes)->pluck('name', 'code')
                    : collect();

                $summaryData = $rawSubjectSummary->map(function ($row) use ($subjectNamesByCode) {
                    $p = (int) $row->present_count;
                    $l = (int) $row->late_count;
                    $t = (int) $row->total_records;
                    $row->rate = $t > 0 ? round((($p + $l) / $t) * 100, 1) : 0;
                    $row->subject_name = $subjectNamesByCode->get($row->subject_code) ?? $row->subject_code;
                    return $row;
                });
                break;

            case 'percentage':
            default:
                $type = 'percentage';
                $title = 'Student Attendance Ranking & Percentages';
                $studentQuery = User::where('role', 'student')
                    ->where('student_registration_pending', false);

                if (!empty($params['course'])) {
                    $studentQuery->where('course', $params['course']);
                }
                if (!empty($params['year_level'])) {
                    $studentQuery->where('year_level', $params['year_level']);
                }
                if (!empty($params['section'])) {
                    $studentQuery->where('section', $params['section']);
                }

                $hasEmptyScope = false;
                if ($scopedSubjectCodes !== null) {
                    $scopedSubjects = Subject::whereIn('code', $scopedSubjectCodes);
                    if (!empty($params['subject'])) {
                        $scopedSubjects->where('code', $params['subject']);
                    }

                    $rosterIds = SubjectRosterService::studentIds($scopedSubjects->get());
                    if ($rosterIds === []) {
                        $hasEmptyScope = true;
                    } else {
                        $studentQuery->whereIn('id', $rosterIds);
                    }
                }

                $students = $hasEmptyScope ? collect() : $studentQuery->get();
                $studentIds = $students->modelKeys();

                // Aggregate student attendance stats in SQL instead of hydrating all Attendance models
                $statsByStudentId = !empty($studentIds)
                    ? Attendance::query()
                        ->whereIn('user_id', $studentIds)
                        ->when($scopedSubjectCodes !== null, fn ($q) => $q->whereIn('subject_code', $scopedSubjectCodes))
                        ->when(!empty($params['subject']), fn ($q) => $q->where('subject_code', $params['subject']))
                        ->when(!empty($params['start_date']) && !empty($params['end_date']), fn ($q) => $q->whereBetween('date', [$startDateStr, $endDateStr]))
                        ->selectRaw("
                            user_id,
                            COUNT(*) as total_cnt,
                            SUM(CASE WHEN (excused IS NULL OR excused = FALSE) AND status = 'Present' THEN 1 ELSE 0 END) as present_cnt,
                            SUM(CASE WHEN (excused IS NULL OR excused = FALSE) AND status = 'Late' THEN 1 ELSE 0 END) as late_cnt,
                            SUM(CASE WHEN (excused IS NULL OR excused = FALSE) AND status = 'Absent' THEN 1 ELSE 0 END) as absent_cnt,
                            SUM(CASE WHEN excused = TRUE OR status = 'Excused' THEN 1 ELSE 0 END) as excused_cnt
                        ")
                        ->groupBy('user_id')
                        ->toBase()
                        ->get()
                        ->keyBy('user_id')
                    : collect();

                $percentageData = $students->map(function ($student) use ($statsByStudentId) {
                    $row = $statsByStudentId->get($student->id);
                    $total = (int) ($row->total_cnt ?? 0);
                    $present = (int) ($row->present_cnt ?? 0);
                    $late = (int) ($row->late_cnt ?? 0);
                    $absent = (int) ($row->absent_cnt ?? 0);
                    $excused = (int) ($row->excused_cnt ?? 0);
                    $attended = $present + $late;
                    $rate = $total > 0 ? round(($attended / $total) * 100, 1) : 0;

                    return [
                        'student' => $student,
                        'total' => $total,
                        'present' => $present,
                        'late' => $late,
                        'absent' => $absent,
                        'excused' => $excused,
                        'rate' => $rate,
                    ];
                })->sortByDesc('rate')->values();
                break;
        }

        // Aggregate statistics for overview cards across every report type
        if ($type === 'percentage') {
            $totalRecords = (int) $percentageData->sum('total');
            $presentCount = (int) $percentageData->sum('present');
            $lateCount = (int) $percentageData->sum('late');
            $absentCount = (int) $percentageData->sum('absent');
            $excusedCount = (int) $percentageData->sum('excused');
        } elseif (in_array($type, ['class_summary', 'subject_summary'], true)) {
            $totalRecords = (int) $summaryData->sum('total_records');
            $presentCount = (int) $summaryData->sum('present_count');
            $lateCount = (int) $summaryData->sum('late_count');
            $absentCount = (int) $summaryData->sum('absent_count');
            $excusedCount = (int) $summaryData->sum('excused_count');
        } else {
            $totalRecords = $records->count();
            $excusedCount = $records->filter(fn ($r) => (bool) $r->excused || $r->status === 'Excused')->count();
            $presentCount = $records->filter(fn ($r) => !(bool) $r->excused && $r->status === 'Present')->count();
            $lateCount = $records->filter(fn ($r) => !(bool) $r->excused && $r->status === 'Late')->count();
            $absentCount = $records->filter(fn ($r) => !(bool) $r->excused && $r->status === 'Absent')->count();
        }
        $overallRate = $totalRecords > 0 ? round((($presentCount + $lateCount) / $totalRecords) * 100, 1) : 0;

        $data = match ($type) {
            'percentage' => $percentageData,
            'class_summary', 'subject_summary' => $summaryData,
            default => $records,
        };

        return [
            'type' => $type,
            'title' => $title,
            'date' => $dateStr,
            'month' => $monthStr,
            'start_date' => $startDateStr,
            'end_date' => $endDateStr,
            'data' => $data,
            'records' => $records,
            'percentageData' => $percentageData,
            'summaryData' => $summaryData,
            'stats' => [
                'total' => $totalRecords,
                'present' => $presentCount,
                'late' => $lateCount,
                'absent' => $absentCount,
                'excused' => $excusedCount,
                'rate' => $overallRate,
            ],
            'params' => $params,
        ];
    }

    public function downloadCsv(array $report): StreamedResponse
    {
        $filename = $this->exportFilename($report, 'csv');

        return response()->stream(function () use ($report) {
            $handle = fopen('php://output', 'w');
            fputs($handle, "\xEF\xBB\xBF"); // UTF-8 BOM for Excel

            $headings = $this->exportHeadings($report['type']);
            $rateColumn = array_search(AttendanceReportWorkbook::RATE_HEADING, $headings, true);
            fputcsv($handle, $headings, escape: '');
            foreach ($this->exportRows($report) as $row) {
                if ($rateColumn !== false) {
                    $row[$rateColumn] .= '%';
                }

                fputcsv($handle, array_map($this->sanitizeField(...), $row), escape: '');
            }

            fclose($handle);
        }, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => "attachment; filename=\"{$filename}\"",
            'Cache-Control' => 'private, no-store',
        ]);
    }

    public function downloadExcel(array $report): BinaryFileResponse
    {
        $previousBinder = Cell::getValueBinder();

        try {
            $response = Spreadsheet::download(
                new AttendanceReportWorkbook($this->exportHeadings($report['type']), $this->exportRows($report)),
                $this->exportFilename($report, 'xlsx'),
                Excel::XLSX,
                [
                    'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                    'Cache-Control' => 'no-store',
                ]
            );
            $response->setPrivate();

            return $response;
        } finally {
            // Laravel Excel sets a static binder while it builds the file.
            Cell::setValueBinder($previousBinder);
        }
    }

    public function downloadRecordsExcel(iterable $records): BinaryFileResponse
    {
        return $this->downloadExcel(['type' => 'records', 'data' => $records]);
    }

    private function exportFilename(array $report, string $extension): string
    {
        $type = preg_replace('/[^a-z0-9_-]+/i', '-', (string) $report['type']) ?: 'daily';

        return 'attendance-report-' . $type . '-' . now()->format('Y-m-d-His') . '.' . $extension;
    }

    private function exportHeadings(string $type): array
    {
        $totals = ['Present', 'Late', 'Absent', 'Excused', AttendanceReportWorkbook::RATE_HEADING];

        return match ($type) {
            'percentage' => ['Student Name', 'Student Number', 'Course', 'Year Level', 'Section', 'Total Classes', ...$totals],
            'class_summary' => ['Course', 'Year Level', 'Section', 'Total Records', ...$totals],
            'subject_summary' => ['Subject Code', 'Subject Name', 'Total Records', ...$totals],
            default => ['Date', 'Time In', 'Student Name', 'Student Number', 'Subject Code', 'Subject Name', 'Status', 'Excused', 'Method'],
        };
    }

    /** @return Generator<int, array> */
    private function exportRows(array $report): Generator
    {
        foreach ($report['data'] as $row) {
            yield match ($report['type']) {
                'percentage' => [
                    $row['student']->name, $row['student']->student_number ?? 'N/A', $row['student']->course ?? 'N/A',
                    $row['student']->year_level ?? 'N/A', $row['student']->section ?? 'N/A',
                    $row['total'], $row['present'], $row['late'], $row['absent'], $row['excused'], $row['rate'],
                ],
                'class_summary' => [
                    $row->course, $row->year_level, $row->section, (int) $row->total_records,
                    (int) $row->present_count, (int) $row->late_count, (int) $row->absent_count, (int) $row->excused_count, $row->rate,
                ],
                'subject_summary' => [
                    $row->subject_code, $row->subject_name, (int) $row->total_records,
                    (int) $row->present_count, (int) $row->late_count, (int) $row->absent_count, (int) $row->excused_count, $row->rate,
                ],
                default => [
                    $row->date?->format('Y-m-d') ?? 'N/A', $row->time_in ?? 'N/A',
                    $row->user->name ?? 'Unknown', $row->user->student_number ?? 'N/A',
                    $row->subject_code, $row->subject->name ?? $row->subject_code, $row->status,
                    $row->excused ? 'Yes' : 'No', strtoupper($row->method ?? 'QR'),
                ],
            };
        }
    }
}
