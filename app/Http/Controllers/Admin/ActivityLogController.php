<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Spatie\Activitylog\Models\Activity;
use Illuminate\Http\Request;
use App\Exports\ActivityLogExport;
use Maatwebsite\Excel\Facades\Excel;

class ActivityLogController extends Controller
{
    public function index(Request $request)
    {
        abort_if(auth()->user()->admin_sub_role === 'data_entry', 403, 'Unauthorized. Data entry administrators cannot view activity logs.');

        $query = $this->buildQuery($request);
        $logs = $query->paginate(20)->withQueryString();

        // Collapse all 5 KPI telemetry counts into 1 conditional aggregate query
        $todayStart = today()->startOfDay()->toDateTimeString();
        $tomorrowStart = today()->addDay()->startOfDay()->toDateTimeString();

        $kpi = Activity::query()
            ->toBase()
            ->selectRaw(
                "COUNT(*) as total_logs,
                SUM(CASE WHEN created_at >= ? AND created_at < ? THEN 1 ELSE 0 END) as today_logs,
                SUM(CASE WHEN description LIKE '%login%' OR description LIKE '%auth%' OR description LIKE '%password%' OR log_name = 'auth' THEN 1 ELSE 0 END) as auth_logs,
                SUM(CASE WHEN description IN ('created', 'updated', 'deleted') THEN 1 ELSE 0 END) as mutation_logs,
                COUNT(DISTINCT causer_id) as unique_causers",
                [$todayStart, $tomorrowStart]
            )
            ->first();

        $totalLogsCount = (int) ($kpi->total_logs ?? 0);
        $todayLogsCount = (int) ($kpi->today_logs ?? 0);
        $authLogsCount = (int) ($kpi->auth_logs ?? 0);
        $mutationLogsCount = (int) ($kpi->mutation_logs ?? 0);
        $uniqueCausersCount = (int) ($kpi->unique_causers ?? 0);

        // Distinct causers and actions for dynamic filter dropdowns (cached 60s outside unit tests)
        $causersResolver = static fn () => \App\Models\User::whereIn(
            'id',
            Activity::whereNotNull('causer_id')->select('causer_id')->distinct()
        )
            ->select('id', 'name', 'email', 'role')
            ->orderBy('name')
            ->get();

        $actionsResolver = static fn () => Activity::select('description')
            ->whereNotNull('description')
            ->distinct()
            ->orderBy('description')
            ->pluck('description')
            ->values();

        $causersList = app()->runningUnitTests()
            ? $causersResolver()
            : Cache::remember('admin:activity_logs:causers', 60, $causersResolver);

        $actionsList = app()->runningUnitTests()
            ? $actionsResolver()
            : Cache::remember('admin:activity_logs:actions', 60, $actionsResolver);

        return view('admin.activity_logs', compact(
            'logs',
            'totalLogsCount',
            'todayLogsCount',
            'authLogsCount',
            'mutationLogsCount',
            'uniqueCausersCount',
            'causersList',
            'actionsList'
        ));
    }

    public function export(Request $request)
    {
        abort_if(auth()->user()->admin_sub_role === 'data_entry', 403, 'Unauthorized. Data entry administrators cannot export activity logs.');

        $logs = $this->buildQuery($request)->get();
        $filename = 'activity-logs-' . now()->format('Y-m-d-H-i-s') . '.csv';

        return Excel::download(new ActivityLogExport($logs), $filename);
    }

    private function buildQuery(Request $request)
    {
        $query = Activity::with('causer')->latest();

        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function($q) use ($search) {
                $q->where('description', 'like', "%{$search}%")
                  ->orWhere('subject_type', 'like', "%{$search}%")
                  ->orWhere('properties', 'like', "%{$search}%")
                  ->orWhereHas('causer', function($userQuery) use ($search) {
                      $userQuery->where('name', 'like', "%{$search}%")
                               ->orWhere('email', 'like', "%{$search}%");
                  });
            });
        }

        if ($request->filled('date')) {
            $targetDay = Carbon::parse($request->date);
            $query->whereBetween('created_at', [$targetDay->copy()->startOfDay(), $targetDay->copy()->endOfDay()]);
        } elseif ($request->filled('date_preset')) {
            if ($request->date_preset === 'today') {
                $query->whereBetween('created_at', [today()->startOfDay(), today()->endOfDay()]);
            } elseif ($request->date_preset === 'yesterday') {
                $yesterday = today()->subDay();
                $query->whereBetween('created_at', [$yesterday->copy()->startOfDay(), $yesterday->copy()->endOfDay()]);
            } elseif ($request->date_preset === '7days') {
                $query->where('created_at', '>=', now()->subDays(7));
            } elseif ($request->date_preset === '30days') {
                $query->where('created_at', '>=', now()->subDays(30));
            }
        }

        if ($request->filled('action')) {
            $action = $request->action;
            if ($action === 'login' || $action === 'auth') {
                $query->where(function($q) {
                    $q->where('description', 'like', '%login%')
                      ->orWhere('description', 'like', '%auth%')
                      ->orWhere('log_name', 'auth');
                });
            } else {
                $query->where('description', $action);
            }
        }

        if ($request->filled('log_name')) {
            $query->where('log_name', $request->log_name);
        }

        if ($request->filled('role')) {
            $role = strtolower(trim($request->role));
            if ($role === 'students' || $role === 'student') {
                $query->whereHas('causer', function($q) {
                    $q->where('role', 'student');
                });
            } elseif ($role === 'teachers' || $role === 'teacher') {
                $query->whereHas('causer', function($q) {
                    $q->where('role', 'teacher');
                });
            } elseif ($role === 'admins' || $role === 'admin') {
                $query->whereHas('causer', function($q) {
                    $q->where('role', 'admin');
                });
            } elseif ($role === 'parents' || $role === 'parent') {
                $query->whereHas('causer', function($q) {
                    $q->where('role', 'parent');
                });
            }
        }

        if ($request->filled('causer_id')) {
            $query->where('causer_id', $request->causer_id);
        }

        return $query;
    }
}
