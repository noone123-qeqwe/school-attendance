<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Models\Attendance;
use App\Models\Notification;
use App\Models\RecoveryCode;
use App\Models\Warning;
use App\Models\ExcuseSubmission;
use App\Services\AnalyticsService;
use App\View\Composers\SidebarComposer;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Carbon\Carbon;
use App\Services\ParentService;
use Exception;
use App\Models\Subject;
use App\Support\ParentNavigation;

class ParentController extends Controller
{
    protected ParentService $parentService;

    public function __construct(ParentService $parentService)
    {
        $this->parentService = $parentService;
    }

    /**
     * Verify the parent has access to a specific child.
     */
    private function authorizeChild(User $child): void
    {
        $parent = Auth::user();
        if (!$parent->children()->where('student_id', $child->id)->exists()) {
            abort(403, 'You do not have access to this student\'s records.');
        }
        request()->session()->put(ParentNavigation::selectionKey($parent), $child->id);
    }

    /**
     * Let the shared child selector work as a normal GET form as well as with JavaScript.
     * The target is always looked up through the authenticated parent's own relationship.
     */
    private function childContextRedirect(Request $request, User $currentChild, string $destination)
    {
        $requestedChildId = $request->integer('child_id');
        if (!$requestedChildId || $requestedChildId === (int) $currentChild->id) {
            return null;
        }

        $requestedChild = Auth::user()->children()->whereKey($requestedChildId)->first();
        if (!$requestedChild) {
            return null;
        }

        $request->session()->put(ParentNavigation::selectionKey(Auth::user()), $requestedChild->id);

        return redirect()->route($destination, array_merge(
            ['child' => $requestedChild],
            $request->except(['child_id', 'page'])
        ));
    }

    /**
     * Enhanced parent dashboard with stats, charts, and warnings per child.
     */
    public function dashboard(Request $request)
    {
        $user = Auth::user();
        $children = $user->children()->with([
            'attendances' => function ($q) {
                $q->orderBy('date', 'desc')->orderByDesc('id')->take(10);
            },
            'attendances.subject',
            'attendances.excuseSubmission',
        ])->get();

        // Reuse loaded children on $user so Announcement::visibleTo and SidebarComposer skip re-querying parent_student
        $user->setRelation('children', $children);

        // Fetch related data in bulk for all children to prevent N+1 queries
        $childIds = $children->pluck('id');

        $now = now('Asia/Manila');
        $todayDate = $now->toDateString();
        $currentDayName = $now->format('l');

        $allStreakRecords = $childIds->isNotEmpty()
            ? Attendance::whereIn('user_id', $childIds)
                ->where('date', '>=', $now->copy()->subDays(60)->toDateString())
                ->select('user_id', 'date', 'status', 'excused')
                ->orderBy('date', 'desc')
                ->get()
                ->groupBy('user_id')
            : collect();

        $allWarnings = $childIds->isNotEmpty()
            ? Warning::whereIn('user_id', $childIds)
                ->with('subject')
                ->orderBy('created_at', 'desc')
                ->get()
                ->groupBy('user_id')
            : collect();

        // Combine pending and approved excuse counts into ONE GROUP BY query
        $excuseCountsByChild = $childIds->isNotEmpty()
            ? ExcuseSubmission::whereIn('user_id', $childIds)
                ->whereIn('status', ['pending', 'approved'])
                ->selectRaw('user_id, status, COUNT(*) as count')
                ->groupBy('user_id', 'status')
                ->toBase()
                ->get()
                ->groupBy('user_id')
            : collect();

        $allSubjectAttendanceRows = $childIds->isNotEmpty()
            ? Attendance::whereIn('user_id', $childIds)
                ->selectRaw("user_id, subject_code,
                    SUM(CASE WHEN (excused IS NULL OR excused = FALSE) AND status = 'Present' THEN 1 ELSE 0 END) as present_cnt,
                    SUM(CASE WHEN (excused IS NULL OR excused = FALSE) AND status = 'Late' THEN 1 ELSE 0 END) as late_cnt,
                    SUM(CASE WHEN (excused IS NULL OR excused = FALSE) AND status IN ('Absent', 'Escaped') THEN 1 ELSE 0 END) as absent_cnt,
                    SUM(CASE WHEN excused = TRUE OR status = 'Excused' THEN 1 ELSE 0 END) as excused_cnt")
                ->groupBy('user_id', 'subject_code')
                ->toBase()
                ->get()
                ->groupBy('user_id')
            : collect();

        $scheduleService = app(\App\Services\StudentScheduleService::class);
        $dayOrder = ['Monday' => 1, 'Tuesday' => 2, 'Wednesday' => 3, 'Thursday' => 4, 'Friday' => 5, 'Saturday' => 6, 'Sunday' => 7];

        // Resolve each child's enrolled subjects once and share with batched missed-attendance calculation
        $subjectsByChildId = [];
        foreach ($children as $child) {
            $subjectsByChildId[(int) $child->id] = $scheduleService->subjectsFor($child);
        }

        $missedByChildId = $childIds->isNotEmpty()
            ? app(\App\Actions\Attendance\CalculateMissedAttendanceAction::class)->executeBatchForStudents($children, $subjectsByChildId)
            : [];

        // Preload fallback subject names once for any child without enrolled subjects but with historical attendance rows
        $fallbackCodesNeeded = [];
        foreach ($children as $child) {
            if (($subjectsByChildId[(int) $child->id] ?? collect())->isEmpty()) {
                foreach ($allSubjectAttendanceRows->get($child->id, []) as $row) {
                    if (!empty($row->subject_code)) {
                        $fallbackCodesNeeded[$row->subject_code] = true;
                    }
                }
            }
        }
        $fallbackSubjectLookup = $fallbackCodesNeeded !== []
            ? Subject::whereIn('code', array_keys($fallbackCodesNeeded))->pluck('name', 'code')
            : collect();

        // Calculate stats per child
        $childrenData = $children->map(function ($child) use (
            $allStreakRecords,
            $allWarnings,
            $excuseCountsByChild,
            $allSubjectAttendanceRows,
            $subjectsByChildId,
            $missedByChildId,
            $fallbackSubjectLookup,
            $dayOrder,
            $todayDate,
            $currentDayName
        ) {
            $childAttRows = collect($allSubjectAttendanceRows->get($child->id, []));
            $present = (int) $childAttRows->sum('present_cnt');
            $late = (int) $childAttRows->sum('late_cnt');
            $recordedAbsent = (int) $childAttRows->sum('absent_cnt');
            $excusedAtt = (int) $childAttRows->sum('excused_cnt');

            // Historical missed classes calculation (precomputed in batch)
            $missedSessions = (int) ($missedByChildId[(int) $child->id] ?? 0);
            $absent = $recordedAbsent + $missedSessions;
            $total = $present + $late + $absent + $excusedAtt;
            $rate = $total > 0 ? round((($present + $late + $excusedAtt) / $total) * 100) : 0;

            // Attendance streak (excused absences do not break a valid streak)
            $streakCount = 0;
            $streakRecords = collect($allStreakRecords->get($child->id, []))
                ->take(60)
                ->groupBy(fn($r) => \Carbon\Carbon::parse($r->date)->toDateString());

            foreach ($streakRecords as $dayRecords) {
                $allOnTime = $dayRecords->every(fn($r) => (bool) ($r->excused ?? false) || in_array(strtolower((string) $r->status), ['present', 'late', 'excused'], true));
                if ($allOnTime) {
                    $streakCount++;
                } else {
                    break;
                }
            }

            // Active warnings (preserve full count alongside top-5 dashboard preview)
            $allChildWarnings = collect($allWarnings->get($child->id, []));
            $warningsTotal = $allChildWarnings->count();
            $warnings = $allChildWarnings->take(5);

            // Pending & approved excuses from combined query
            $childExcuseCounts = collect($excuseCountsByChild->get($child->id, []))->pluck('count', 'status');
            $pendingExcuses = (int) $childExcuseCounts->get('pending', 0);
            $approvedExcuses = (int) $childExcuseCounts->get('approved', 0);
            $excused = $excusedAtt;

            // Subject attendance breakdown & upcoming class schedule
            $enrolledSubjects = $subjectsByChildId[(int) $child->id] ?? collect();
            $childAttByCode = $childAttRows->keyBy('subject_code');
            $subjectStats = $enrolledSubjects->map(function ($subj) use ($childAttByCode) {
                $row = $childAttByCode->get($subj->code);
                $sp = (int) ($row->present_cnt ?? 0);
                $sl = (int) ($row->late_cnt ?? 0);
                $sa = (int) ($row->absent_cnt ?? 0);
                $se = (int) ($row->excused_cnt ?? 0);
                $st = $sp + $sl + $sa + $se;
                $sRate = $st > 0 ? (int) round((($sp + $sl + $se) / $st) * 100) : null;

                return (object) [
                    'code' => (string) $subj->code,
                    'name' => (string) $subj->name,
                    'present' => $sp,
                    'late' => $sl,
                    'absent' => $sa,
                    'excused' => $se,
                    'total' => $st,
                    'rate' => $sRate,
                ];
            })->values();

            if ($subjectStats->isEmpty() && $childAttByCode->isNotEmpty()) {
                $subjectStats = $childAttByCode->map(function ($row, $code) use ($fallbackSubjectLookup) {
                    $sp = (int) ($row->present_cnt ?? 0);
                    $sl = (int) ($row->late_cnt ?? 0);
                    $sa = (int) ($row->absent_cnt ?? 0);
                    $se = (int) ($row->excused_cnt ?? 0);
                    $st = $sp + $sl + $sa + $se;
                    return (object) [
                        'code' => (string) $code,
                        'name' => (string) ($fallbackSubjectLookup->get($code) ?? $code),
                        'present' => $sp,
                        'late' => $sl,
                        'absent' => $sa,
                        'excused' => $se,
                        'total' => $st,
                        'rate' => $st > 0 ? (int) round((($sp + $sl + $se) / $st) * 100) : null,
                    ];
                })->values();
            }

            $upcomingSchedule = collect();
            foreach ($enrolledSubjects as $subj) {
                foreach ($subj->schedules ?? [] as $slot) {
                    $dayName = (string) ($slot->day ?? '');
                    if (!isset($dayOrder[$dayName])) {
                        continue;
                    }
                    $startFmt = !empty($slot->start_time) ? Carbon::parse($slot->start_time)->format('g:i A') : 'TBA';
                    $endFmt = !empty($slot->end_time) ? Carbon::parse($slot->end_time)->format('g:i A') : '';
                    $upcomingSchedule->push((object) [
                        'day' => $dayName,
                        'day_order' => $dayOrder[$dayName],
                        'start_sort' => (string) ($slot->start_time ?? '23:59:59'),
                        'code' => (string) $subj->code,
                        'name' => (string) $subj->name,
                        'time' => $endFmt ? "{$startFmt} – {$endFmt}" : $startFmt,
                        'room' => trim((string) ($slot->room ?? $subj->room ?? '')) ?: 'Room TBA',
                        'instructor' => (string) ($subj->instructorUser?->name ?? $subj->instructor ?? 'Faculty TBA'),
                    ]);
                }
            }
            $todayOrder = $dayOrder[$currentDayName] ?? 1;
            $upcomingSchedule = $upcomingSchedule
                ->sortBy(fn ($item) => sprintf('%d_%s', ($item->day_order - $todayOrder + 7) % 7, $item->start_sort))
                ->values();

            // Live presence summary
            $todayCheckin = $child->attendances->first(fn ($att) => Carbon::parse($att->date)->toDateString() === $todayDate && in_array(strtolower((string) $att->status), ['present', 'late'], true));
            $presenceActive = $todayCheckin !== null;
            if ($todayCheckin) {
                $subjCode = $todayCheckin->subject->code ?? $todayCheckin->subject_code;
                $timeStr = $todayCheckin->time_in ? Carbon::parse($todayCheckin->time_in)->format('g:i A') : 'Today';
                $presenceLabel = "Checked in · {$subjCode} ({$timeStr})";
            } elseif ($upcomingSchedule->isNotEmpty()) {
                // The weekly schedule can include classes that finished earlier today.
                $slot = $upcomingSchedule->first();
                $shortDay = substr($slot->day, 0, 3);
                $presenceLabel = "Scheduled · {$slot->code} ({$shortDay} · {$slot->time})";
            } else {
                $presenceLabel = $child->attendances->isNotEmpty()
                    ? 'Last attendance record · ' . Carbon::parse($child->attendances->first()->date)->format('M d, Y')
                    : 'No attendance records yet';
            }

            return (object) [
                'child'            => $child,
                'total'            => $total,
                'present'          => $present,
                'late'             => $late,
                'absent'           => $absent,
                'recordedAbsent'   => $recordedAbsent,
                'missedSessions'   => $missedSessions,
                'excused'          => $excused,
                'approvedExcuses'  => $approvedExcuses,
                'rate'             => $rate,
                'streak'           => $streakCount,
                'warnings'         => $warnings,
                'warningsTotal'    => $warningsTotal,
                'pendingExcuses'   => $pendingExcuses,
                'subjectStats'     => $subjectStats,
                'upcomingSchedule' => $upcomingSchedule,
                'presenceLabel'    => $presenceLabel,
                'presenceActive'   => $presenceActive,
            ];
        });

        $selectedChild = ParentNavigation::selectChild($children, $request);
        $announcementsResolver = static fn () => \App\Models\Announcement::with('author')
            ->published()
            ->visibleTo($user)
            ->latest()
            ->take(5)
            ->get();
        $announcementsCacheKey = 'parent:announcements:' . $user->id . ':' . md5($childIds->sort()->implode(','));
        $announcements = app()->runningUnitTests()
            ? $announcementsResolver()
            : \Illuminate\Support\Facades\Cache::remember($announcementsCacheKey, 60, $announcementsResolver);

        return view('parent.dashboard', compact('user', 'childrenData', 'children', 'selectedChild', 'announcements'));
    }

    /**
     * Show the link child form
     */
    public function linkChildForm()
    {
        $user = Auth::user();
        $linkedChildren = $user->children()->orderBy('name')->get();
        $user->setRelation('children', $linkedChildren);

        return view('parent.link-child', compact('linkedChildren'));
    }

    /**
     * Send OTP to the student for linking
     */
    public function sendLinkOtp(Request $request)
    {
        $request->validate([
            'student_number' => 'required|string|max:50',
        ]);

        try {
            $this->parentService->initiateLink(Auth::user(), $request->student_number);
            return response()->json([
                'success' => true,
                'message' => 'If a matching active student account exists, a confirmation code has been sent to their registered school email.',
            ])->header('Cache-Control', 'private, no-store, max-age=0');
        } catch (DomainException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422)
                ->header('Cache-Control', 'private, no-store, max-age=0');
        } catch (\Throwable $e) {
            Log::error('Parent link OTP failed', [
                'parent_id' => Auth::id(),
                'error' => $e->getMessage(),
            ]);
            return response()->json([
                'success' => false,
                'message' => 'Unable to send confirmation code right now. Please try again.',
            ], 500)->header('Cache-Control', 'private, no-store, max-age=0');
        }
    }

    /**
     * Verify OTP and link
     */
    public function verifyLinkOtp(Request $request)
    {
        $request->validate([
            'student_number' => 'required|string|max:50',
            'otp' => 'required|string|size:6',
        ]);

        try {
            $student = $this->parentService->verifyAndLink(Auth::user(), $request->student_number, $request->otp);
            return response()->json([
                'success' => true,
                'message' => "Successfully linked to {$student->name}!",
                'student' => [
                    'id'             => $student->id,
                    'name'           => $student->name,
                    'student_number' => $student->student_number,
                ],
            ])->header('Cache-Control', 'private, no-store, max-age=0');
        } catch (DomainException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422)
                ->header('Cache-Control', 'private, no-store, max-age=0');
        } catch (\Throwable $e) {
            Log::error('Parent verify OTP link failed', [
                'parent_id' => Auth::id(),
                'error' => $e->getMessage(),
            ]);
            return response()->json([
                'success' => false,
                'message' => 'Unable to verify linking code right now. Please try again.',
            ], 500)->header('Cache-Control', 'private, no-store, max-age=0');
        }
    }

    /**
     * Verify instant 6-digit student link code and link child
     */
    public function linkWithCode(Request $request)
    {
        $request->validate([
            'student_number' => 'required|string|max:50',
            'code' => 'required|string|size:6',
        ]);

        try {
            $student = $this->parentService->verifyAndLinkWithStudentCode(
                Auth::user(), $request->student_number, $request->code
            );
            return response()->json([
                'success' => true,
                'message' => "Successfully linked to {$student->name}!",
                'student' => [
                    'id'             => $student->id,
                    'name'           => $student->name,
                    'student_number' => $student->student_number,
                ],
            ])->header('Cache-Control', 'private, no-store, max-age=0');
        } catch (DomainException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422)
                ->header('Cache-Control', 'private, no-store, max-age=0');
        } catch (\Throwable $e) {
            Log::error('Parent instant code link failed', [
                'parent_id' => Auth::id(),
                'error' => $e->getMessage(),
            ]);
            return response()->json([
                'success' => false,
                'message' => 'Unable to verify linking code right now. Please try again.',
            ], 500)->header('Cache-Control', 'private, no-store, max-age=0');
        }
    }

    /**
     * Unlink a student from this parent account
     */
    public function unlinkChild(Request $request)
    {
        $request->validate([
            'student_id' => 'required|integer|exists:users,id',
        ]);

        $parent = Auth::user();
        $child = $parent->children()->where('users.id', $request->integer('student_id'))->first();
        if (!$child) {
            $msg = 'No active connection found between your account and this student.';
            if ($request->wantsJson() || $request->ajax()) {
                return response()->json(['success' => false, 'message' => $msg], 403);
            }
            return back()->with('error', $msg);
        }

        try {
            $this->parentService->unlink($parent, $parent, $child);
            if ((int) $request->session()->get(ParentNavigation::selectionKey($parent)) === (int) $child->id) {
                $request->session()->forget(ParentNavigation::selectionKey($parent));
            }
            if ($request->wantsJson() || $request->ajax()) {
                return response()->json([
                    'success' => true,
                    'message' => "Successfully disconnected {$child->name}.",
                ]);
            }
            return back()->with('success', "Successfully disconnected {$child->name}.");
        } catch (DomainException $e) {
            if ($request->wantsJson() || $request->ajax()) {
                return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
            }
            return back()->with('error', $e->getMessage());
        } catch (\Throwable $e) {
            Log::error('Parent unlink child failed', [
                'parent_id' => $parent->id,
                'student_id' => $child->id,
                'error' => $e->getMessage(),
            ]);
            $msg = 'Unable to disconnect student right now. Please try again.';
            if ($request->wantsJson() || $request->ajax()) {
                return response()->json(['success' => false, 'message' => $msg], 500);
            }
            return back()->with('error', $msg);
        }
    }

    /**
     * Full attendance detail for a specific child.
     */
    public function childDetail(Request $request, User $child)
    {
        $this->authorizeChild($child);
        $requestedChild = $request->integer('child_id');
        if ($requestedChild && $requestedChild !== (int) $child->id) {
            $resolved = Auth::user()->children()->whereKey($requestedChild)->first();
            if ($resolved) {
                $child = $resolved;
                $request->session()->put(ParentNavigation::selectionKey(Auth::user()), $child->id);
            }
        }

        return redirect()->to(route('parent.calendar', [
            'child_id' => $child->id,
            ...$request->only(['year', 'month', 'subject', 'status', 'date_from', 'date_to', 'page']),
        ]).'#attendance-records');
    }

    private function calendarRecords(Request $request, User $child, ?\Illuminate\Support\Collection $enrolledSubjects = null): array
    {
        $filters = $request->validate([
            'subject' => ['nullable', 'string', 'max:255'],
            'status' => ['nullable', 'in:Present,Late,Absent,Escaped,Excused'],
            'date_from' => ['nullable', 'date_format:Y-m-d'],
            'date_to' => ['nullable', 'date_format:Y-m-d'],
        ]);
        $enrolledSubjects = $enrolledSubjects ?? app(\App\Services\StudentScheduleService::class)->subjectsFor($child);
        $subjectsByCode = $enrolledSubjects->keyBy('code');

        $query = Attendance::with('excuseSubmission')
            ->where('user_id', $child->id)
            ->orderByDesc('date')->orderByDesc('time_in')->orderByDesc('id');

        if (isset($filters['subject'])) {
            $query->where('subject_code', $filters['subject']);
        }
        if ($status = $filters['status'] ?? null) {
            if ($status === 'Excused') {
                $query->where(fn ($query) => $query->where('excused', true)
                    ->orWhere('status', 'Excused'));
            } else {
                $query->where('status', $status)
                    ->where(fn ($query) => $query->where('excused', false)->orWhereNull('excused'));
            }
        }
        if (isset($filters['date_from'])) {
            $query->where('date', '>=', $filters['date_from']);
        }
        if (isset($filters['date_to'])) {
            $query->where('date', '<=', $filters['date_to']);
        }

        $records = $query->paginate(20)->withQueryString()->appends(['child_id' => $child->id])
            ->fragment('attendance-records');

        // Stats (excused absences count as excused; unexcused Absent and Escaped both count as unexcused absences)
        $stats = Attendance::where('user_id', $child->id)
            ->selectRaw('COUNT(*) as total')
            ->selectRaw("SUM(CASE WHEN (excused IS NULL OR excused = FALSE) AND status = 'Present' THEN 1 ELSE 0 END) as present")
            ->selectRaw("SUM(CASE WHEN (excused IS NULL OR excused = FALSE) AND status = 'Late' THEN 1 ELSE 0 END) as late")
            ->selectRaw("SUM(CASE WHEN (excused IS NULL OR excused = FALSE) AND status IN ('Absent', 'Escaped') THEN 1 ELSE 0 END) as absent")
            ->selectRaw("SUM(CASE WHEN excused = TRUE OR status = 'Excused' THEN 1 ELSE 0 END) as excused")
            ->first();

        $present = (int) ($stats->present ?? 0);
        $late = (int) ($stats->late ?? 0);
        $absent = (int) ($stats->absent ?? 0);
        $excused = (int) ($stats->excused ?? 0);

        // Historical missed classes calculation (reusing already-resolved enrolled subjects)
        $absent += app(\App\Actions\Attendance\CalculateMissedAttendanceAction::class)->execute($child, $enrolledSubjects);

        $total = $present + $late + $absent + $excused;
        $rate = $total > 0 ? round((($present + $late + $excused) / $total) * 100) : 0;

        // Subjects for filter & hydrating record subject relations without duplicate subject queries
        $codes = Attendance::where('user_id', $child->id)->whereNotNull('subject_code')
            ->distinct()->orderBy('subject_code')->pluck('subject_code');
        $missingCodes = $codes->merge($records->getCollection()->pluck('subject_code'))
            ->filter(fn ($code) => filled($code) && !$subjectsByCode->has($code))
            ->unique()
            ->values();

        if ($missingCodes->isNotEmpty()) {
            $subjectsByCode = $subjectsByCode->merge(
                Subject::withTrashed()->whereIn('code', $missingCodes->all())->get()->keyBy('code')
            );
        }

        foreach ($records->getCollection() as $record) {
            $record->setRelation('subject', $subjectsByCode->get($record->subject_code));
        }

        $subjects = $codes->map(fn ($code) => (object) ['code' => $code, 'name' => $subjectsByCode->get($code)?->name ?? $code]);

        return compact('records', 'total', 'present', 'late', 'absent', 'excused', 'rate', 'subjects', 'filters');
    }

    /**
     * View warnings for a specific child.
     */
    public function childWarnings(Request $request, User $child)
    {
        $this->authorizeChild($child);
        if ($redirect = $this->childContextRedirect($request, $child, 'parent.child.warnings')) {
            return $redirect;
        }

        $warnings = Warning::where('user_id', $child->id)
            ->with(['subject', 'sender'])
            ->orderBy('created_at', 'desc')
            ->get();

        $parent = Auth::user();
        $children = $parent->children()->orderBy('name')->get();
        $parent->setRelation('children', $children);

        return view('parent.child-warnings', compact('child', 'children', 'warnings'));
    }

    /**
     * Show excuse submission form for a child's attendance record.
     */
    public function submitExcuse(User $child, Attendance $attendance)
    {
        $this->authorizeChild($child);

        // Ensure attendance belongs to the child
        if ((int) $attendance->user_id !== (int) $child->id) {
            abort(403, 'This attendance record does not belong to your child.');
        }

        if (!in_array($attendance->status, ['Absent', 'Late'], true)
            || $attendance->excused
            || $attendance->date->copy()->startOfDay()->isAfter(now('Asia/Manila')->endOfDay())) {
            return redirect()->route('parent.excuses')->with('error', 'This attendance record is not eligible for an excuse submission.');
        }

        if (ExcuseSubmission::where('attendance_id', $attendance->id)->exists()) {
            return redirect()->route('parent.excuses')->with('error', 'An excuse has already been submitted for this attendance record.');
        }

        $attendance->load('subject');

        return view('parent.excuse-form', compact('child', 'attendance'));
    }

    /**
     * Store an excuse submission from a parent.
     */
    public function storeExcuse(Request $request)
    {
        return $this->persistParentExcuse($request, false);
    }

    /**
     * Show general excuse form where parent can select child and attendance record.
     */
    public function createGeneralExcuse()
    {
        $parent = Auth::user();
        $todayManila = now('Asia/Manila')->toDateString();
        // Load children and their eligible un-excused absent/late attendances
        $children = $parent->children()->with(['attendances' => function ($q) use ($todayManila) {
            $q->whereIn('status', ['Absent', 'Late'])
              ->where(fn ($sub) => $sub->where('excused', false)->orWhereNull('excused'))
              ->where('date', '<=', $todayManila)
              ->doesntHave('excuseSubmission')
              ->with('subject')
              ->orderBy('date', 'desc');
        }])->get();
        $parent->setRelation('children', $children);

        return view('parent.excuse-form-general', compact('children'));
    }

    /**
     * Store a general excuse submission.
     */
    public function storeGeneralExcuse(Request $request)
    {
        return $this->persistParentExcuse($request, true);
    }

    private function persistParentExcuse(Request $request, bool $withInput)
    {
        $validated = $request->validate([
            'attendance_id' => 'required|integer|exists:attendances,id',
            'reason' => 'required|string|max:1000',
            'document' => 'nullable|file|mimes:pdf,jpg,jpeg,png|max:5120',
        ]);

        $attendance = Attendance::with(['subject', 'user'])->findOrFail((int) $validated['attendance_id']);
        $parent = Auth::user();

        // Verify parent has access to this student
        if (!$parent->children()->where('student_id', $attendance->user_id)->exists()) {
            abort(403, 'Unauthorized.');
        }

        $errorRedirect = fn (string $message) => $withInput
            ? back()->with('error', $message)->withInput()
            : back()->with('error', $message);

        if (!in_array($attendance->status, ['Absent', 'Late'], true)
            || $attendance->excused
            || $attendance->date->copy()->startOfDay()->isAfter(now('Asia/Manila')->endOfDay())) {
            return $errorRedirect('Excuses can only be submitted for unexcused recorded absences or late arrivals.');
        }

        if (ExcuseSubmission::where('attendance_id', $attendance->id)->exists()) {
            return $errorRedirect('An excuse has already been submitted for this attendance record.');
        }

        $storedPath = null;
        if ($request->hasFile('document')) {
            $storedPath = app(\App\Services\ExcuseAttachmentStorage::class)->store($request->file('document'));
        }

        $cleanupFile = static function (?string $path): void {
            if ($path) {
                try {
                    Storage::disk(app(\App\Services\ExcuseAttachmentStorage::class)->diskName())->delete($path);
                } catch (\Throwable) {
                }
            }
        };

        $reason = trim($validated['reason']);
        $description = "Submitted by Parent/Guardian: {$parent->name}\n\nExplanation:\n{$reason}";

        try {
            $created = DB::transaction(function () use ($parent, $attendance, $reason, $description, $storedPath) {
                $lockedAttendance = Attendance::whereKey($attendance->id)->lockForUpdate()->first();
                if (!$lockedAttendance
                    || !$parent->children()->where('student_id', $lockedAttendance->user_id)->exists()
                    || !in_array($lockedAttendance->status, ['Absent', 'Late'], true)
                    || (bool) $lockedAttendance->excused) {
                    return 'ineligible';
                }

                $existsLocked = ExcuseSubmission::where('attendance_id', $lockedAttendance->id)
                    ->lockForUpdate()
                    ->exists();
                if ($existsLocked) {
                    return 'duplicate';
                }

                ExcuseSubmission::create([
                    'user_id' => $lockedAttendance->user_id,
                    'attendance_id' => $lockedAttendance->id,
                    'reason' => Str::limit($reason, 250),
                    'description' => $description,
                    'attachments' => $storedPath ? [$storedPath] : null,
                    'status' => 'pending',
                ]);

                return 'created';
            });
        } catch (QueryException) {
            $cleanupFile($storedPath);
            return $errorRedirect('An excuse has already been submitted for this attendance record.');
        } catch (\Throwable $e) {
            $cleanupFile($storedPath);
            throw $e;
        }

        if ($created === 'ineligible') {
            $cleanupFile($storedPath);
            return $errorRedirect('This attendance record is no longer eligible for an excuse submission.');
        }

        if ($created !== 'created') {
            $cleanupFile($storedPath);
            return $errorRedirect('An excuse has already been submitted for this attendance record.');
        }

        // Notify subject instructor and invalidate sidebar/dashboard caches
        $subject = $attendance->subject ?? Subject::where('code', $attendance->subject_code)->first();
        $instructorId = $subject?->instructor_id;
        if ($instructorId) {
            try {
                $studentName = $attendance->user?->name ?? 'Student';
                $dateLabel = $attendance->date?->format('M d, Y') ?? 'a class session';
                Notification::create([
                    'user_id' => $instructorId,
                    'related_user_id' => $attendance->user_id,
                    'sent_by' => $parent->id,
                    'type' => 'excuse_submitted',
                    'subject_code' => $attendance->subject_code,
                    'message' => "Parent/Guardian {$parent->name} submitted an excuse letter for {$studentName} in {$attendance->subject_code} ({$dateLabel}).",
                    'is_read' => false,
                ]);
            } catch (\Throwable $e) {
                Log::warning('Failed notifying teacher of parent excuse submission: ' . $e->getMessage());
            }
            SidebarComposer::forgetTeacherCache((int) $instructorId);
            AnalyticsService::forgetTeacherDashboardCache((int) $instructorId, $attendance->date?->toDateString());
        }

        SidebarComposer::forgetParentCache((int) $parent->id);
        SidebarComposer::forgetStudentCache((int) $attendance->user_id);

        return redirect()->route('parent.excuses')->with('success', 'Excuse submitted successfully. It will be reviewed by the teacher.');
    }

    /**
     * View all excuse submissions for parent's children.
     */
    public function excuses(Request $request)
    {
        $parent = Auth::user();
        $children = $parent->children()->get();
        $parent->setRelation('children', $children);
        $childIds = $children->pluck('id');

        $baseQuery = ExcuseSubmission::query()->whereIn('user_id', $childIds);

        if ($request->filled('child_id')) {
            $childId = $request->integer('child_id');
            if ($childIds->contains($childId)) {
                $baseQuery->where('user_id', $childId);
            } else {
                $baseQuery->whereRaw('1 = 0');
            }
        }

        $rawCounts = $childIds->isNotEmpty()
            ? (clone $baseQuery)
                ->selectRaw('status, COUNT(*) as count')
                ->groupBy('status')
                ->pluck('count', 'status')
            : collect();

        $statusCounts = [
            'all' => (int) $rawCounts->sum(),
            'pending' => (int) ($rawCounts->get('pending', 0)),
            'approved' => (int) ($rawCounts->get('approved', 0)),
            'rejected' => (int) ($rawCounts->get('rejected', 0)),
        ];

        $query = (clone $baseQuery)
            ->with(['user', 'attendance.subject', 'reviewer'])
            ->orderBy('created_at', 'desc')
            ->orderByDesc('id');

        if ($request->filled('status') && in_array($request->input('status'), ['pending', 'approved', 'rejected'], true)) {
            $query->where('status', $request->input('status'));
        }

        $excuses = $query->paginate(20)->withQueryString();

        return view('parent.excuses', compact('excuses', 'children', 'statusCounts'));
    }

    public function showExcuse(ExcuseSubmission $excuseSubmission)
    {
        $parent = Auth::user();
        if (!$parent->children()->where('student_id', $excuseSubmission->user_id)->exists()) {
            abort(403, 'Unauthorized access to this excuse submission.');
        }

        $excuseSubmission->load(['user', 'attendance.subject', 'reviewer', 'comments.user']);

        return view('parent.excuse-show', compact('excuseSubmission'));
    }

    public function storeExcuseComment(Request $request, ExcuseSubmission $excuseSubmission)
    {
        $parent = Auth::user();
        if (!$parent->children()->where('student_id', $excuseSubmission->user_id)->exists()) {
            abort(403, 'Unauthorized access to this excuse submission.');
        }

        if ($excuseSubmission->status !== 'pending') {
            return back()->with('error', 'Comments can only be added while an excuse request is still pending review.');
        }

        $validated = $request->validate([
            'body' => 'required|string|max:1000',
        ]);

        $excuseSubmission->comments()->create([
            'user_id' => $parent->id,
            'body' => $validated['body'],
        ]);

        $attendance = $excuseSubmission->attendance()->with('subject')->first();
        $subject = $attendance?->subject ?? ($attendance?->subject_code ? Subject::where('code', $attendance->subject_code)->first() : null);
        if ($subject?->instructor_id) {
            try {
                $subjectLabel = $attendance?->subject_code ?: 'a class session';
                Notification::create([
                    'user_id' => $subject->instructor_id,
                    'related_user_id' => $excuseSubmission->user_id,
                    'sent_by' => $parent->id,
                    'type' => 'excuse_comment',
                    'subject_code' => $attendance?->subject_code,
                    'message' => "{$parent->name} commented on an excuse request for {$subjectLabel}.",
                    'is_read' => false,
                ]);
                SidebarComposer::forgetTeacherCache((int) $subject->instructor_id);
            } catch (\Throwable $e) {
                Log::warning('Failed notifying teacher of parent excuse comment: ' . $e->getMessage());
            }
        }

        return back()->with('success', 'Comment added.');
    }

    /**
     * View notifications addressed to the parent or their linked children.
     */
    public function notifications(Request $request)
    {
        $parent = Auth::user();
        $children = $parent->children()->get();
        $parent->setRelation('children', $children);
        $childIds = $children->pluck('id')->map(static fn ($id): int => (int) $id)->values();
        $childIdArray = $childIds->all();
        $mirrorChildAlerts = ParentNavigation::allowsInAppNotifications($parent) && $childIdArray !== [];

        $query = Notification::with(['user', 'relatedStudent', 'sender', 'subject', 'parentReads' => fn ($q) => $q->where('parent_id', $parent->id)])
            ->active()
            ->where(function ($q) use ($parent, $childIdArray, $mirrorChildAlerts) {
                $q->where('user_id', $parent->id);
                if ($mirrorChildAlerts) {
                    $q->orWhere(function ($childQuery) use ($parent, $childIdArray) {
                        ParentNavigation::applyMirroredChildNotificationFilter($childQuery, $parent, $childIdArray);
                    });
                }
            })
            ->orderBy('created_at', 'desc')
            ->orderByDesc('id');

        if ($request->filled('child_id')) {
            $childId = (int) $request->input('child_id');
            if (!$childIds->contains($childId)) {
                $query->whereRaw('1 = 0');
            } else {
                $query->where(function ($q) use ($childId, $parent, $mirrorChildAlerts) {
                    $q->where(function ($parentAlert) use ($childId, $parent) {
                        $parentAlert->where('user_id', $parent->id)
                            ->where('related_user_id', $childId);
                    });
                    if ($mirrorChildAlerts) {
                        $q->orWhere(function ($childNotif) use ($childId, $parent) {
                            ParentNavigation::applyMirroredChildNotificationFilter($childNotif, $parent, [$childId]);
                        });
                    }
                });
            }
        }
        $rawType = $request->query('type');
        if (is_string($rawType) && trim($rawType) !== '') {
            $cleanType = trim($rawType);
            if ($cleanType === 'absence') {
                $query->whereIn('type', ['absence', 'absence_alert', 'absent_alert']);
            } elseif ($cleanType === 'warning') {
                $query->whereLike('type', 'warning%', caseSensitive: false);
            } elseif ($cleanType === 'late') {
                $query->whereIn('type', ['late', 'late_alert']);
            } elseif ($cleanType === 'excuse') {
                $query->whereLike('type', 'excuse%', caseSensitive: false);
            } else {
                $query->where('type', $cleanType);
            }
        }

        if ($request->boolean('unread')) {
            $query->where('is_read', false)
                ->where(function ($unreadScope) use ($parent) {
                    $unreadScope->where('user_id', $parent->id)
                        ->orWhereNotExists(function ($sub) use ($parent) {
                            $sub->selectRaw('1')
                                ->from('parent_notification_reads')
                                ->whereColumn('parent_notification_reads.notification_id', 'notifications.id')
                                ->where('parent_notification_reads.parent_id', $parent->id);
                        });
                });
        }

        $unreadAlertsCount = ParentNavigation::unreadCount($parent, $childIds);

        $notifications = $query->paginate(20)->withQueryString();
        $notifications->getCollection()->each(function (Notification $notification) use ($parent) {
            if ((int) $notification->user_id !== (int) $parent->id) {
                $notification->setAttribute('is_read', (bool) $notification->is_read || $notification->parentReads->isNotEmpty());
            }
        });

        return view('parent.notifications', compact('notifications', 'children', 'unreadAlertsCount'));
    }

    /**
     * Mark one or all notifications for the parent and their linked children as read.
     */
    public function markNotificationsRead(Request $request)
    {
        $parent = Auth::user();
        $childIds = $parent->children()->pluck('users.id')->map(static fn ($id): int => (int) $id)->values();
        $childIdArray = $childIds->all();

        $singleId = $request->filled('notification_id') ? $request->integer('notification_id') : null;
        if ($singleId !== null && $singleId > 0) {
            $notif = Notification::active()->find($singleId);
            if ($notif) {
                if ((int) $notif->user_id === (int) $parent->id) {
                    if (!$notif->is_read) {
                        $notif->update(['is_read' => true]);
                    }
                } elseif (in_array((int) $notif->user_id, $childIdArray, true)
                    && !in_array((string) $notif->type, ParentNavigation::PRIVATE_CHILD_NOTIFICATION_TYPES, true)) {
                    \App\Models\ParentNotificationRead::upsert(
                        [['parent_id' => $parent->id, 'notification_id' => $notif->id, 'read_at' => now()]],
                        ['parent_id', 'notification_id'],
                        ['read_at'],
                    );
                } else {
                    if ($request->expectsJson() || $request->ajax()) {
                        return response()->json(['success' => false, 'message' => 'Unauthorized notification.'], 403);
                    }
                    abort(403, 'Unauthorized notification.');
                }
            }

            SidebarComposer::forgetParentCache((int) $parent->id);
            $remainingUnread = ParentNavigation::unreadCount($parent, $childIds);

            if ($request->expectsJson() || $request->ajax()) {
                return response()->json(['success' => true, 'unread_count' => $remainingUnread]);
            }

            return back()->with('success', 'Alert marked as read.');
        }

        Notification::where('user_id', $parent->id)
            ->active()
            ->where('is_read', false)
            ->update(['is_read' => true]);

        if ($childIdArray !== [] && ParentNavigation::allowsInAppNotifications($parent)) {
            $childNotificationQuery = Notification::query()
                ->active()
                ->where('is_read', false)
                ->whereNotExists(function ($sub) use ($parent) {
                    $sub->selectRaw('1')
                        ->from('parent_notification_reads')
                        ->whereColumn('parent_notification_reads.notification_id', 'notifications.id')
                        ->where('parent_notification_reads.parent_id', $parent->id);
                });
            ParentNavigation::applyMirroredChildNotificationFilter($childNotificationQuery, $parent, $childIdArray);
            $childNotificationIds = $childNotificationQuery->pluck('id');
            if ($childNotificationIds->isNotEmpty()) {
                $now = now();
                \App\Models\ParentNotificationRead::upsert(
                    $childNotificationIds->map(fn ($id) => ['parent_id' => $parent->id, 'notification_id' => $id, 'read_at' => $now])->all(),
                    ['parent_id', 'notification_id'],
                    ['read_at'],
                );
            }
        }

        SidebarComposer::forgetParentCache((int) $parent->id);

        if ($request->expectsJson() || $request->ajax()) {
            return response()->json(['success' => true, 'unread_count' => 0]);
        }

        return back()->with('success', 'All alerts marked as read.');
    }

    /**
     * Download attendance report PDF for a child
     */
    public function downloadReport(User $child)
    {
        $this->authorizeChild($child);

        $attendances = Attendance::with('subject')
            ->where('user_id', $child->id)
            ->orderBy('date', 'desc')
            ->get();
            
        $warnings = Warning::with('subject')
            ->where('user_id', $child->id)
            ->orderBy('created_at', 'desc')
            ->get();

        $excused = $attendances->filter(fn ($a) => (bool) $a->excused || $a->status === 'Excused')->count();
        $present = $attendances->filter(fn ($a) => !$a->excused && $a->status === 'Present')->count();
        $late = $attendances->filter(fn ($a) => !$a->excused && $a->status === 'Late')->count();
        $absent = $attendances->filter(fn ($a) => !$a->excused && in_array($a->status, ['Absent', 'Escaped'], true))->count();

        // Historical missed classes calculation
        $absent += app(\App\Actions\Attendance\CalculateMissedAttendanceAction::class)->execute($child);

        $total = $present + $late + $absent + $excused;
        $rate = $total > 0 ? round((($present + $late + $excused) / $total) * 100) : 0;

        $pdf = \Barryvdh\DomPDF\Facade\Pdf::setOptions([
            'isRemoteEnabled' => false,
            'dpi' => 150,
            'isHtml5ParserEnabled' => true,
        ])->loadView('parent.report-pdf', compact(
            'child', 'attendances', 'warnings', 'total', 'present', 'late', 'absent', 'excused', 'rate'
        ));

        $safeId = preg_replace('/[^A-Za-z0-9_-]+/', '_', (string) ($child->student_number ?: $child->id)) ?: (string) $child->id;
        return $pdf->download('Attendance_Report_' . $safeId . '.pdf')
            ->setPrivate()
            ->header('Cache-Control', 'private, no-store, max-age=0');
    }

    public function calendar(Request $request)
    {
        $parent = Auth::user();
        $children = $parent->children()->get();
        $parent->setRelation('children', $children);
        $selectedChild = ParentNavigation::selectChild($children, $request);
        $nowManila = now('Asia/Manila');
        $year = filter_var($request->query('year'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1900, 'max_range' => 2200]]) ?: $nowManila->year;
        $month = filter_var($request->query('month'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 12]]) ?: $nowManila->month;
        $selectedChildSubjects = $selectedChild
            ? app(\App\Services\StudentScheduleService::class)->subjectsFor($selectedChild)
            : null;
        $attendance = $selectedChild ? $this->calendarRecords($request, $selectedChild, $selectedChildSubjects) : [];
        $warnings = $selectedChild
            ? Warning::with(['subject', 'sender'])
                ->where('user_id', $selectedChild->id)
                ->orderBy('created_at', 'desc')
                ->get()
            : collect();

        $monthStart = \Carbon\Carbon::create($year, $month, 1, 0, 0, 0, 'Asia/Manila')->startOfMonth()->toDateString();
        $monthEnd = \Carbon\Carbon::create($year, $month, 1, 0, 0, 0, 'Asia/Manila')->endOfMonth()->toDateString();
        $initialCalendarEvents = app(\App\Services\CalendarService::class)->getEventsForUser(
            $parent,
            $monthStart,
            $monthEnd,
            $selectedChild ? (int) $selectedChild->id : null
        );

        return view('parent.calendar', compact('children', 'selectedChild', 'year', 'month', 'warnings', 'initialCalendarEvents') + $attendance);
    }

    public function data(Request $request, \App\Services\CalendarService $calendarService)
    {
        $validated = $request->validate([
            'child_id' => ['nullable', 'integer', 'min:1'],
            'start' => ['nullable', 'date'],
            'end' => ['nullable', 'date'],
        ]);
        $childId = $validated['child_id'] ?? null;

        return response()->json(
            $calendarService->getEventsForUser(
                Auth::user(),
                $validated['start'] ?? null,
                $validated['end'] ?? null,
                $childId !== null ? (int) $childId : null
            )
        )->header('Cache-Control', 'private, no-store');
    }

    public function schedule(Request $request)
    {
        $parent = Auth::user();
        $children = $parent->children()->get();
        $parent->setRelation('children', $children);
        
        if ($children->isEmpty()) {
            return view('parent.schedule', ['children' => $children, 'selectedChild' => null, 'weeklySchedule' => [], 'days' => []]);
        }

        $selectedChild = ParentNavigation::selectChild($children, $request);

        $subjects = app(\App\Services\StudentScheduleService::class)->subjectsFor($selectedChild);

        $days = ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'];
        
        $weeklySchedule = [];
        foreach ($days as $day) {
            $weeklySchedule[$day] = collect();
        }

        foreach ($subjects as $subject) {
            /** @var \App\Models\Schedule|object $schedule */
            foreach ($subject->schedules as $schedule) {
                if (in_array($schedule->day, $days)) {
                    if ($schedule instanceof \Illuminate\Database\Eloquent\Model) {
                        $schedule->setRelation('subject', $subject);
                    } else {
                        $schedule->subject = $subject;
                    }
                    $weeklySchedule[$schedule->day]->push($schedule);
                }
            }
        }

        // Sort schedules by start_time for each day
        foreach ($days as $day) {
            $weeklySchedule[$day] = $weeklySchedule[$day]->sortBy('start_time')->values();
        }

        return view('parent.schedule', compact('children', 'selectedChild', 'weeklySchedule', 'days'));
    }

    public function attendanceCalendar(Request $request)
    {
        $parent = Auth::user();
        $children = $parent->children()->get();
        $selectedChild = ParentNavigation::selectChild($children, $request);
        // The guardian calendar already merges school dates with the selected
        // child's attendance. Preserve the old URL while directing to that view.
        return redirect()->route('parent.calendar', $selectedChild ? ['child_id' => $selectedChild->id] : []);
    }

    public function profile()
    {
        $user = Auth::user();
        $linkedChildren = $user->children()
            ->withCount([
                'attendances as present_count' => fn ($q) => $q->where('status', 'Present')->where(fn ($s) => $s->where('excused', false)->orWhereNull('excused')),
                'attendances as late_count' => fn ($q) => $q->where('status', 'Late')->where(fn ($s) => $s->where('excused', false)->orWhereNull('excused')),
                'attendances as absent_count' => fn ($q) => $q->whereIn('status', ['Absent', 'Escaped'])->where(fn ($s) => $s->where('excused', false)->orWhereNull('excused')),
                'attendances as excused_count' => fn ($q) => $q->where(fn ($s) => $s->where('excused', true)->orWhere('status', 'Excused')),
            ])
            ->get();
        if ($linkedChildren->isNotEmpty()) {
            $missedByChildId = app(\App\Actions\Attendance\CalculateMissedAttendanceAction::class)
                ->executeBatchForStudents($linkedChildren);
            foreach ($linkedChildren as $lc) {
                $lc->absent_count = (int) ($lc->absent_count ?? 0) + (int) ($missedByChildId[(int) $lc->id] ?? 0);
            }
        }
        $user->setRelation('children', $linkedChildren);

        $unusedRecoveryCodesCount = RecoveryCode::where('user_id', $user->id)
            ->where('used', false)
            ->count();
        $lastRecoveryGeneratedAt = RecoveryCode::where('user_id', $user->id)
            ->latest('created_at')
            ->value('created_at');

        return view('parent.profile', compact(
            'user',
            'linkedChildren',
            'unusedRecoveryCodesCount',
            'lastRecoveryGeneratedAt'
        ));
    }

    public function updateProfile(Request $request)
    {
        $user = Auth::user();
        $scope = (string) $request->input('update_scope', '');

        if ($scope === 'preferences') {
            $preferences = is_array($user->notification_preferences) ? $user->notification_preferences : [];
            $emailEnabled = $request->boolean('email_notifications');
            $pushEnabled = $request->boolean('push_notifications');
            $preferences['email_notifications'] = $emailEnabled;
            $preferences['push_notifications'] = $pushEnabled;
            $preferences['email'] = $emailEnabled;
            $preferences['push'] = $pushEnabled;
            $preferences['in_app'] = $pushEnabled;
            $user->notification_preferences = $preferences;
            $user->save();

            SidebarComposer::forgetParentCache((int) $user->id);

            return redirect()->to(route('parent.profile') . '#tab-preferences')
                ->with('success', 'Notification preferences updated.');
        }

        // Password and email updates must go through the OTP-verified endpoints (otp.change / otp.email.change)
        $request->validate([
            'name' => 'required|string|max:255',
            'phone' => ['nullable', 'string', 'max:20', new \App\Rules\AccountPhone($user)],
            'profile_image' => 'nullable|image|mimes:jpeg,png,jpg,webp,gif|max:5120|dimensions:min_width=50,min_height=50,max_width=5000,max_height=5000',
        ], [
            'profile_image.image' => 'The selected file must be a valid image.',
            'profile_image.mimes' => 'Allowed formats: JPG, JPEG, PNG, WEBP, GIF.',
            'profile_image.max' => 'The profile image size must not exceed 5 MB.',
        ]);

        $previousImage = $user->profile_image;
        $newImagePath = null;

        if ($request->hasFile('profile_image')) {
            $file = $request->file('profile_image');
            $ext = strtolower($file->guessExtension() ?: $file->getClientOriginalExtension() ?: 'jpg');
            if (!in_array($ext, ['jpg', 'jpeg', 'png', 'webp', 'gif'], true)) {
                $ext = 'jpg';
            }
            $newImagePath = $file->storeAs('profile_images', Str::uuid()->toString() . '.' . $ext, 'public');
            $user->profile_image = $newImagePath;
        }

        $user->name = trim((string) $request->name);
        if ($request->has('phone')) {
            $user->phone = $request->filled('phone') ? trim((string) $request->phone) : null;
        }

        // Only mutate notification preferences when not scoped strictly to profile details
        if ($scope !== 'profile') {
            $preferences = is_array($user->notification_preferences) ? $user->notification_preferences : [];
            $emailEnabled = $request->boolean('email_notifications');
            $pushEnabled = $request->boolean('push_notifications');
            $preferences['email_notifications'] = $emailEnabled;
            $preferences['push_notifications'] = $pushEnabled;
            $preferences['email'] = $emailEnabled;
            $preferences['push'] = $pushEnabled;
            $preferences['in_app'] = $pushEnabled;
            $user->notification_preferences = $preferences;
        }

        try {
            $user->save();
        } catch (\Throwable $e) {
            if ($newImagePath) {
                Storage::disk('public')->delete($newImagePath);
            }
            throw $e;
        }

        if ($newImagePath && $previousImage && !str_starts_with($previousImage, 'http')) {
            Storage::disk('public')->delete($previousImage);
        }

        SidebarComposer::forgetParentCache((int) $user->id);

        if ($scope === 'profile') {
            return redirect()->to(route('parent.profile') . '#tab-profile')
                ->with('success', 'Profile updated successfully.');
        }

        return back()->with('success', 'Profile updated successfully.');
    }
}
