<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\Attendance;
use App\Models\Warning;
use App\Models\ExcuseSubmission;
use App\Http\Requests\Api\ParentAttendanceIndexRequest;
use App\Http\Resources\Api\ParentAttendanceResource;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class ParentApiController extends Controller
{
    private function authorizeChild(User $child): void
    {
        $parent = Auth::user();
        if (!$parent->children()->where('student_id', $child->id)->exists()) {
            abort(403, 'You do not have access to this student\'s records.');
        }
    }

    public function dashboard(Request $request)
    {
        $user = Auth::user();
        $children = $user->children()->with([
            'attendances' => function ($q) {
                $q->orderBy('date', 'desc')->take(10);
            },
            'attendances.subject',
        ])->get();

        $childIds = $children->pluck('id');
        $today = now();
        $thirtyDaysAgoStr = $today->copy()->subDays(29)->toDateString();

        // Bulk-fetch attendance rows (lightweight stdClass), warnings, pending excuse counts, and missed sessions
        $allAttendanceByChild = $childIds->isNotEmpty()
            ? Attendance::whereIn('user_id', $childIds)
                ->select('user_id', 'date', 'status')
                ->orderByDesc('date')
                ->toBase()
                ->get()
                ->groupBy('user_id')
            : collect();

        $allWarningsByChild = $childIds->isNotEmpty()
            ? Warning::whereIn('user_id', $childIds)
                ->with('subject')
                ->orderByDesc('created_at')
                ->get()
                ->groupBy('user_id')
            : collect();

        $pendingExcusesByChild = $childIds->isNotEmpty()
            ? ExcuseSubmission::whereIn('user_id', $childIds)
                ->where('status', 'pending')
                ->selectRaw('user_id, COUNT(*) as count')
                ->groupBy('user_id')
                ->pluck('count', 'user_id')
            : collect();

        $missedByChild = $childIds->isNotEmpty()
            ? app(\App\Actions\Attendance\CalculateMissedAttendanceAction::class)->executeBatchForStudents($children)
            : [];

        $trendDays = [];
        for ($i = 29; $i >= 0; $i--) {
            $day = $today->copy()->subDays($i);
            $trendDays[] = [
                'key' => $day->toDateString(),
                'label' => $day->format('M d'),
            ];
        }

        $childrenData = $children->map(function ($child) use (
            $allAttendanceByChild,
            $allWarningsByChild,
            $pendingExcusesByChild,
            $missedByChild,
            $trendDays,
            $thirtyDaysAgoStr
        ) {
            $rows = $allAttendanceByChild->get($child->id, collect());

            $present = 0;
            $late = 0;
            $absent = 0;
            $byDate = [];
            $trendBuckets = [];

            foreach ($rows as $row) {
                $status = ucfirst(strtolower(trim((string) $row->status)));
                $dateStr = substr((string) $row->date, 0, 10);

                if ($status === 'Present') {
                    $present++;
                } elseif ($status === 'Late') {
                    $late++;
                } elseif ($status === 'Absent') {
                    $absent++;
                }

                $byDate[$dateStr][] = $status;

                if ($dateStr >= $thirtyDaysAgoStr) {
                    $trendBuckets[$dateStr][$status] = ($trendBuckets[$dateStr][$status] ?? 0) + 1;
                }
            }

            // Historical missed classes calculation (batched)
            $absent += (int) ($missedByChild[$child->id] ?? 0);

            $total = $present + $late + $absent;
            $rate = $total > 0 ? round((($present + $late) / $total) * 100) : 0;

            // Attendance streak (rows are already ordered by date desc)
            $streakCount = 0;
            foreach ($byDate as $statuses) {
                $allOnTime = true;
                foreach ($statuses as $st) {
                    if ($st !== 'Present' && $st !== 'Late') {
                        $allOnTime = false;
                        break;
                    }
                }
                if ($allOnTime) {
                    $streakCount++;
                } else {
                    break;
                }
            }

            // 30-day trend data derived from the same bulk query
            $trendLabels = [];
            $trendPresent = [];
            $trendAbsent = [];
            foreach ($trendDays as $dayMeta) {
                $dayKey = $dayMeta['key'];
                $trendLabels[] = $dayMeta['label'];
                $bucket = $trendBuckets[$dayKey] ?? [];
                $trendPresent[] = ($bucket['Present'] ?? 0) + ($bucket['Late'] ?? 0);
                $trendAbsent[] = $bucket['Absent'] ?? 0;
            }

            $warnings = $allWarningsByChild->get($child->id, collect())->take(5)->values();
            $pendingExcuses = (int) $pendingExcusesByChild->get($child->id, 0);

            return [
                'child' => $child,
                'stats' => [
                    'total' => $total,
                    'present' => $present,
                    'late' => $late,
                    'absent' => $absent,
                    'rate' => $rate,
                    'streak' => $streakCount,
                ],
                'trends' => [
                    'labels' => $trendLabels,
                    'present' => $trendPresent,
                    'absent' => $trendAbsent,
                ],
                'warnings' => $warnings,
                'pending_excuses' => $pendingExcuses,
            ];
        });

        return response()->json([
            'status' => 'success',
            'data' => $childrenData,
        ]);
    }

    public function childDetail(ParentAttendanceIndexRequest $request, User $child)
    {
        $this->authorizeChild($child);
        $filters = $request->validated();

        $query = Attendance::query()
            ->select([
                'id',
                'subject_id',
                'subject_code',
                'subject_name',
                'status',
                'excused',
                'time_in',
                'time_out',
                'date',
                'method',
            ])
            ->with('subject:id,code,name')
            ->where('user_id', $child->id)
            ->orderByDesc('date')
            ->orderByDesc('id');

        if (isset($filters['subject'])) {
            $query->where('subject_code', $filters['subject']);
        }
        if (isset($filters['status'])) {
            if ($filters['status'] === 'Excused') {
                $query->where('excused', true);
            } else {
                $query->where('status', $filters['status'])->where('excused', false);
            }
        }
        if (isset($filters['date_from'])) {
            $query->where('date', '>=', $filters['date_from']);
        }
        if (isset($filters['date_to'])) {
            $query->where('date', '<=', $filters['date_to']);
        }

        $records = $query->paginate($filters['per_page'] ?? 20);
        $records->through(fn (Attendance $attendance) => (new ParentAttendanceResource($attendance))->toArray($request));

        return response()->json([
            'status' => 'success',
            'data' => $records
        ], 200, [
            'Cache-Control' => 'private, no-store',
        ]);
    }
}
