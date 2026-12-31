<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Attendance;
use App\Models\ExcuseSubmission;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Spatie\Activitylog\Models\Activity;
use Illuminate\Http\Request;
use App\Exports\ActivityLogExport;
use Maatwebsite\Excel\Facades\Excel;

class ActivityLogController extends Controller
{
    public function index(Request $request)
    {
        abort_if(!Auth::user()?->canViewAdminAuditLogs(), 403, 'Unauthorized. Only administrators and auditors can view the audit log.');

        $query = $this->buildQuery($request);
        $logs = $query->paginate(20)->withQueryString();

        // Redact sensitive fields server-side before passing properties to Blade / diff inspector
        $logs->getCollection()->each(function (Activity $log): void {
            $log->setAttribute('properties', collect(ActivityLogExport::redactProperties($log->properties?->toArray() ?? [])));
        });

        // Collapse all 5 KPI telemetry counts into 1 conditional aggregate query
        $todayManila = now('Asia/Manila');
        $todayStart = $todayManila->copy()->startOfDay()->toDateTimeString();
        $tomorrowStart = $todayManila->copy()->addDay()->startOfDay()->toDateTimeString();

        // These five totals read the whole log, so they may be up to a minute old. The list itself is always live.
        $countLogs = static fn () => Activity::query()
            ->toBase()
            ->selectRaw(
                "COUNT(*) as total_logs,
                SUM(CASE WHEN created_at >= ? AND created_at < ? THEN 1 ELSE 0 END) as today_logs,
                SUM(CASE WHEN LOWER(description) LIKE '%login%' OR LOWER(description) LIKE '%auth%' OR LOWER(description) LIKE '%password%' OR log_name = 'auth' THEN 1 ELSE 0 END) as auth_logs,
                SUM(CASE WHEN description IN ('created', 'updated', 'deleted') OR event IN ('created', 'updated', 'deleted') THEN 1 ELSE 0 END) as mutation_logs,
                COUNT(DISTINCT causer_id) as unique_causers",
                [$todayStart, $tomorrowStart]
            )
            ->first();
        $kpi = (object) (app()->runningUnitTests()
            ? (array) $countLogs()
            : Cache::remember('activity_log_totals:' . $todayManila->toDateString(), 60, static fn () => (array) $countLogs()));

        $totalLogsCount = (int) ($kpi->total_logs ?? 0);
        $todayLogsCount = (int) ($kpi->today_logs ?? 0);
        $authLogsCount = (int) ($kpi->auth_logs ?? 0);
        $mutationLogsCount = (int) ($kpi->mutation_logs ?? 0);
        $uniqueCausersCount = (int) ($kpi->unique_causers ?? 0);

        return response()
            ->view('admin.activity_logs', compact(
                'logs',
                'totalLogsCount',
                'todayLogsCount',
                'authLogsCount',
                'mutationLogsCount',
                'uniqueCausersCount'
            ))
            ->header('Cache-Control', 'private, no-store');
    }

    public function export(Request $request)
    {
        abort_if(!Auth::user()?->canViewAdminAuditLogs(), 403, 'Unauthorized. Only administrators and auditors can export the audit log.');

        $baseQuery = $this->buildQuery($request)->orderByDesc('id');
        $filename = 'audit-log-' . now('Asia/Manila')->format('Y-m-d-H-i-s') . '.csv';
        $maxRows = 10000;
        $chunkSize = 500;

        activity('security')
            ->causedBy(Auth::user())
            ->withProperties(['ip' => $request->ip(), 'filename' => $filename])
            ->log('Exported audit log CSV');

        $exporter = new ActivityLogExport(clone $baseQuery);

        return response()->streamDownload(static function () use ($baseQuery, $exporter, $maxRows, $chunkSize): void {
            $handle = fopen('php://output', 'wb');
            if ($handle === false) {
                return;
            }

            fputcsv($handle, $exporter->headings());

            $exported = 0;
            $page = 1;
            while ($exported < $maxRows) {
                $remaining = $maxRows - $exported;
                $batchSize = min($chunkSize, $remaining);
                $rows = (clone $baseQuery)->forPage($page, $chunkSize)->limit($batchSize)->get();
                if ($rows->isEmpty()) {
                    break;
                }

                foreach ($exporter->prepareRows($rows) as $row) {
                    fputcsv($handle, $exporter->map($row));
                    $exported++;
                    if ($exported >= $maxRows) {
                        break;
                    }
                }

                if ($rows->count() < $chunkSize) {
                    break;
                }

                $page++;
            }

            fclose($handle);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    private function buildQuery(Request $request)
    {
        $query = Activity::with('causer')->latest();

        $rawSearch = $request->input('search');
        if (is_string($rawSearch) && trim($rawSearch) !== '') {
            $escaped = addcslashes(mb_substr(trim($rawSearch), 0, 100), '%_\\');
            $like = "%{$escaped}%";
            // The list names the person an entry is about, so their name must find it too.
            $people = User::withTrashed()->whereLike('name', $like, caseSensitive: false)->limit(50)->pluck('id');
            $query->where(function ($q) use ($like, $people) {
                if ($people->isNotEmpty()) {
                    $q->orWhere(fn ($about) => $about->where('subject_type', User::class)->whereIn('subject_id', $people))
                      ->orWhere(fn ($about) => $about->where('subject_type', Attendance::class)
                          ->whereIn('subject_id', Attendance::withTrashed()->select('id')->whereIn('user_id', $people)))
                      ->orWhere(fn ($about) => $about->where('subject_type', ExcuseSubmission::class)
                          ->whereIn('subject_id', ExcuseSubmission::query()->select('id')->whereIn('user_id', $people)));
                }
                $q->orWhereLike('description', $like, caseSensitive: false)
                  ->orWhereLike('subject_type', $like, caseSensitive: false)
                  ->orWhereLike('log_name', $like, caseSensitive: false)
                  ->orWhereHas('causer', function ($userQuery) use ($like) {
                      $userQuery->whereLike('name', $like, caseSensitive: false)
                               ->orWhereLike('email', $like, caseSensitive: false);
                  });
            });
        }

        $rawDate = $request->input('date');
        if (is_string($rawDate) && trim($rawDate) !== '') {
            try {
                $targetDay = Carbon::parse($rawDate, 'Asia/Manila');
                $query->whereBetween('created_at', [$targetDay->copy()->startOfDay(), $targetDay->copy()->endOfDay()]);
            } catch (\Throwable) {
                // Ignore malformed date filter cleanly instead of crashing with HTTP 500
            }
        } elseif (is_string($request->input('date_preset')) && $request->input('date_preset') !== '') {
            $preset = $request->input('date_preset');
            $today = now('Asia/Manila');
            if ($preset === 'today') {
                $query->whereBetween('created_at', [$today->copy()->startOfDay(), $today->copy()->endOfDay()]);
            } elseif ($preset === 'yesterday') {
                $yesterday = $today->copy()->subDay();
                $query->whereBetween('created_at', [$yesterday->copy()->startOfDay(), $yesterday->copy()->endOfDay()]);
            } elseif ($preset === '7days') {
                $query->where('created_at', '>=', $today->copy()->subDays(7));
            } elseif ($preset === '30days') {
                $query->where('created_at', '>=', $today->copy()->subDays(30));
            }
        }

        $rawAction = $request->input('action');
        if (is_string($rawAction) && trim($rawAction) !== '') {
            $action = mb_substr(trim($rawAction), 0, 100);
            if ($action === 'login' || $action === 'auth') {
                $query->where(function ($q) {
                    $q->whereLike('description', '%login%', caseSensitive: false)
                      ->orWhereLike('description', '%auth%', caseSensitive: false)
                      ->orWhere('log_name', 'auth');
                });
            } else {
                // Changes described in plain words keep the kind of change in their event.
                $query->where(fn ($q) => $q->where('description', $action)->orWhere('event', $action));
            }
        }

        $rawLogName = $request->input('log_name');
        if (is_string($rawLogName) && trim($rawLogName) !== '') {
            $query->where('log_name', mb_substr(trim($rawLogName), 0, 50));
        }

        $rawRole = $request->input('role');
        if (is_string($rawRole) && trim($rawRole) !== '') {
            $role = strtolower(trim($rawRole));
            $mappedRole = match ($role) {
                'students', 'student' => 'student',
                'teachers', 'teacher' => 'teacher',
                'admins', 'admin' => 'admin',
                'parents', 'parent' => 'parent',
                default => null,
            };
            if ($mappedRole !== null) {
                $query->whereHas('causer', static fn ($q) => $q->where('role', $mappedRole));
            }
        }

        $rawCauserId = $request->input('causer_id');
        if (is_scalar($rawCauserId) && ctype_digit((string) $rawCauserId)) {
            $query->where('causer_id', (int) $rawCauserId);
        }

        return $query;
    }
}
