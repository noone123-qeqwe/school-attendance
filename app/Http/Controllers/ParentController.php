<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Models\Attendance;
use App\Models\Notification;
use App\Models\Warning;
use App\Models\ExcuseSubmission;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Carbon\Carbon;
use App\Services\ParentService;
use Exception;
use Illuminate\Support\Facades\Hash;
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
                $q->orderBy('date', 'desc')->take(10);
            },
            'attendances.subject',
        ])->get();

        // Reuse loaded children on $user so Announcement::visibleTo and SidebarComposer skip re-querying parent_student
        $user->setRelation('children', $children);

        // Fetch related data in bulk for all children to prevent N+1 queries
        $childIds = $children->pluck('id');

        $allStreakRecords = $childIds->isNotEmpty()
            ? Attendance::whereIn('user_id', $childIds)
                ->where('date', '>=', now()->subDays(60)->toDateString())
                ->select('user_id', 'date', 'status')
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
                    SUM(CASE WHEN status = 'Present' THEN 1 ELSE 0 END) as present_cnt,
                    SUM(CASE WHEN status = 'Late' THEN 1 ELSE 0 END) as late_cnt,
                    SUM(CASE WHEN status = 'Absent' THEN 1 ELSE 0 END) as absent_cnt")
                ->groupBy('user_id', 'subject_code')
                ->toBase()
                ->get()
                ->groupBy('user_id')
            : collect();

        $now = now('Asia/Manila');
        $todayDate = $now->toDateString();
        $currentDayName = $now->format('l');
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
            $absent = (int) $childAttRows->sum('absent_cnt');

            // Historical missed classes calculation (precomputed in batch)
            $absent += (int) ($missedByChildId[(int) $child->id] ?? 0);
            $total = $present + $late + $absent;
            $rate = $total > 0 ? round((($present + $late) / $total) * 100) : 0;

            // Attendance streak
            $streakCount = 0;
            $streakRecords = collect($allStreakRecords->get($child->id, []))
                ->take(60)
                ->groupBy(fn($r) => \Carbon\Carbon::parse($r->date)->toDateString());

            foreach ($streakRecords as $dayRecords) {
                $allOnTime = $dayRecords->every(fn($r) => in_array(strtolower($r->status), ['present', 'late']));
                if ($allOnTime) {
                    $streakCount++;
                } else {
                    break;
                }
            }

            // Active warnings
            $warnings = collect($allWarnings->get($child->id, []))->take(5);

            // Pending & approved excuses from combined query
            $childExcuseCounts = collect($excuseCountsByChild->get($child->id, []))->pluck('count', 'status');
            $pendingExcuses = (int) $childExcuseCounts->get('pending', 0);
            $excused = (int) $childExcuseCounts->get('approved', 0);

            // Subject attendance breakdown & upcoming class schedule
            $enrolledSubjects = $subjectsByChildId[(int) $child->id] ?? collect();
            $childAttByCode = $childAttRows->keyBy('subject_code');
            $subjectStats = $enrolledSubjects->map(function ($subj) use ($childAttByCode) {
                $row = $childAttByCode->get($subj->code);
                $sp = (int) ($row->present_cnt ?? 0);
                $sl = (int) ($row->late_cnt ?? 0);
                $sa = (int) ($row->absent_cnt ?? 0);
                $st = $sp + $sl + $sa;
                $sRate = $st > 0 ? (int) round((($sp + $sl) / $st) * 100) : 100;

                return (object) [
                    'code' => (string) $subj->code,
                    'name' => (string) $subj->name,
                    'present' => $sp,
                    'late' => $sl,
                    'absent' => $sa,
                    'total' => $st,
                    'rate' => $sRate,
                ];
            })->values();

            if ($subjectStats->isEmpty() && $childAttByCode->isNotEmpty()) {
                $subjectStats = $childAttByCode->map(function ($row, $code) use ($fallbackSubjectLookup) {
                    $sp = (int) ($row->present_cnt ?? 0);
                    $sl = (int) ($row->late_cnt ?? 0);
                    $sa = (int) ($row->absent_cnt ?? 0);
                    $st = $sp + $sl + $sa;
                    return (object) [
                        'code' => (string) $code,
                        'name' => (string) ($fallbackSubjectLookup->get($code) ?? $code),
                        'present' => $sp,
                        'late' => $sl,
                        'absent' => $sa,
                        'total' => $st,
                        'rate' => $st > 0 ? (int) round((($sp + $sl) / $st) * 100) : 100,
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
                $nextClass = $upcomingSchedule->first();
                $shortDay = substr($nextClass->day, 0, 3);
                $presenceLabel = "Next class · {$nextClass->code} ({$shortDay} · {$nextClass->time})";
            } else {
                $presenceLabel = $child->attendances->isNotEmpty()
                    ? 'Last check-in · ' . Carbon::parse($child->attendances->first()->date)->format('M d, Y')
                    : 'Linked · Active enrollment';
            }

            return (object) [
                'child'            => $child,
                'total'            => $total,
                'present'          => $present,
                'late'             => $late,
                'absent'           => $absent,
                'excused'          => $excused,
                'rate'             => $rate,
                'streak'           => $streakCount,
                'warnings'         => $warnings,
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
        $linkedChildren = $user->children()->with(['attendances' => function ($q) {
            $q->orderBy('date', 'desc')->take(1);
        }])->get();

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
            return response()->json(['success' => true, 'message' => 'An OTP has been sent to the student\'s school email.']);
        } catch (Exception $e) {
            \Illuminate\Support\Facades\Log::error("Parent link failed: " . $e->getMessage());
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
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
            ]);
        } catch (Exception $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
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
            ]);
        } catch (Exception $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }
    }

    /**
     * Unlink a student from this parent account
     */
    public function unlinkChild(Request $request)
    {
        $request->validate([
            'student_id' => 'required|exists:users,id',
        ]);

        $child = User::findOrFail((int) $request->student_id);

        try {
            $this->parentService->unlink(Auth::user(), Auth::user(), $child);
            if ($request->wantsJson() || $request->ajax()) {
                return response()->json([
                    'success' => true,
                    'message' => "Successfully disconnected {$child->name}.",
                ]);
            }
            return back()->with('success', "Successfully disconnected {$child->name}.");
        } catch (Exception $e) {
            if ($request->wantsJson() || $request->ajax()) {
                return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
            }
            return back()->with('error', $e->getMessage());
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
            $child = Auth::user()->children()->whereKey($requestedChild)->first() ?? $child;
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

        $query = Attendance::where('user_id', $child->id)
            ->orderByDesc('date')->orderByDesc('time_in')->orderByDesc('id');

        if (isset($filters['subject'])) {
            $query->where('subject_code', $filters['subject']);
        }
        if ($status = $filters['status'] ?? null) {
            if ($status === 'Excused') {
                $query->where(fn ($query) => $query->where('excused', true)
                    ->orWhere('status', 'Excused'));
            } else {
                $query->where('status', $status)->where('excused', false);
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

        // Stats
        $stats = Attendance::where('user_id', $child->id)
            ->selectRaw('COUNT(*) as total')
            ->selectRaw("SUM(CASE WHEN status = 'Present' THEN 1 ELSE 0 END) as present")
            ->selectRaw("SUM(CASE WHEN status = 'Late' THEN 1 ELSE 0 END) as late")
            ->selectRaw("SUM(CASE WHEN status = 'Absent' THEN 1 ELSE 0 END) as absent")
            ->first();

        $present = (int) ($stats->present ?? 0);
        $late = (int) ($stats->late ?? 0);
        $absent = (int) ($stats->absent ?? 0);

        // Historical missed classes calculation (reusing already-resolved enrolled subjects)
        $absent += app(\App\Actions\Attendance\CalculateMissedAttendanceAction::class)->execute($child, $enrolledSubjects);

        $total = $present + $late + $absent;
        $rate = $total > 0 ? round((($present + $late) / $total) * 100) : 0;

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

        return compact('records', 'total', 'present', 'late', 'absent', 'rate', 'subjects', 'filters');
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
        if ($attendance->user_id !== $child->id) {
            abort(403, 'This attendance record does not belong to your child.');
        }

        $attendance->load('subject');

        return view('parent.excuse-form', compact('child', 'attendance'));
    }

    /**
     * Store an excuse submission from a parent.
     */
    public function storeExcuse(Request $request)
    {
        $request->validate([
            'attendance_id' => 'required|exists:attendances,id',
            'reason' => 'required|string|max:1000',
            'document' => 'nullable|file|mimes:pdf,jpg,jpeg,png|max:5120',
        ]);

        $attendance = Attendance::findOrFail($request->attendance_id);
        $parent = Auth::user();

        // Verify parent has access to this student
        if (!$parent->children()->where('student_id', $attendance->user_id)->exists()) {
            abort(403, 'Unauthorized.');
        }

        if (!in_array($attendance->status, ['Absent', 'Late'], true)
            || $attendance->date->copy()->startOfDay()->isAfter(today())) {
            return back()->with('error', 'Excuses can only be submitted for recorded absences or late arrivals.');
        }

        // Check if excuse already exists
        $existingExcuse = ExcuseSubmission::where('attendance_id', $attendance->id)->first();
        if ($existingExcuse) {
            return back()->with('error', 'An excuse has already been submitted for this attendance record.');
        }

        $data = [
            'user_id' => $attendance->user_id,
            'attendance_id' => $attendance->id,
            'reason' => $request->reason,
            'status' => 'pending',
        ];

        if ($request->hasFile('document')) {
            $path = app(\App\Services\ExcuseAttachmentStorage::class)->store($request->file('document'));
            $data['attachments'] = [$path];
        }

        ExcuseSubmission::create($data);

        return redirect()->route('parent.excuses')->with('success', 'Excuse submitted successfully. It will be reviewed by the teacher.');
    }

    /**
     * Show general excuse form where parent can select child and attendance record.
     */
    public function createGeneralExcuse()
    {
        $parent = Auth::user();
        // Load children and their un-excused absent/late attendances
        $children = $parent->children()->with(['attendances' => function ($q) {
            $q->whereIn('status', ['Absent', 'Late'])
              ->doesntHave('excuseSubmission')
              ->with('subject')
              ->orderBy('date', 'desc');
        }])->get();

        return view('parent.excuse-form-general', compact('children'));
    }

    /**
     * Store a general excuse submission.
     */
    public function storeGeneralExcuse(Request $request)
    {
        $request->validate([
            'attendance_id' => 'required|exists:attendances,id',
            'reason' => 'required|string|max:1000',
            'document' => 'nullable|file|mimes:pdf,jpg,jpeg,png|max:5120',
        ]);

        $attendance = Attendance::findOrFail($request->attendance_id);
        $parent = Auth::user();

        // Verify parent has access to this student
        if (!$parent->children()->where('student_id', $attendance->user_id)->exists()) {
            abort(403, 'Unauthorized.');
        }

        if (!in_array($attendance->status, ['Absent', 'Late'], true)
            || $attendance->date->copy()->startOfDay()->isAfter(today())) {
            return back()->with('error', 'Excuses can only be submitted for recorded absences or late arrivals.')->withInput();
        }

        // Check if excuse already exists
        $existingExcuse = ExcuseSubmission::where('attendance_id', $attendance->id)->first();
        if ($existingExcuse) {
            return back()->with('error', 'An excuse has already been submitted for this attendance record.')->withInput();
        }

        $data = [
            'user_id' => $attendance->user_id,
            'attendance_id' => $attendance->id,
            'reason' => $request->reason,
            'status' => 'pending',
        ];

        if ($request->hasFile('document')) {
            $path = app(\App\Services\ExcuseAttachmentStorage::class)->store($request->file('document'));
            $data['attachments'] = [$path];
        }

        ExcuseSubmission::create($data);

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

        $query = ExcuseSubmission::with(['user', 'attendance.subject', 'reviewer'])
            ->whereIn('user_id', $childIds)
            ->orderBy('created_at', 'desc');

        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }
        if ($request->filled('child_id')) {
            $query->where('user_id', $request->child_id);
        }

        $excuses = $query->paginate(20)->withQueryString();

        return view('parent.excuses', compact('excuses', 'children'));
    }

    public function showExcuse(ExcuseSubmission $excuseSubmission)
    {
        $parent = Auth::user();
        $childIds = $parent->children()->pluck('users.id');

        if (!$childIds->contains($excuseSubmission->user_id)) {
            abort(403, 'Unauthorized access to this excuse submission.');
        }

        $excuseSubmission->load(['user', 'attendance.subject', 'reviewer', 'comments.user']);

        return view('parent.excuse-show', compact('excuseSubmission'));
    }

    public function storeExcuseComment(Request $request, ExcuseSubmission $excuseSubmission)
    {
        $parent = Auth::user();
        $childIds = $parent->children()->pluck('users.id');

        if (!$childIds->contains($excuseSubmission->user_id)) {
            abort(403, 'Unauthorized access to this excuse submission.');
        }

        $request->validate([
            'body' => 'required|string|max:1000',
        ]);

        $excuseSubmission->comments()->create([
            'user_id' => $parent->id,
            'body' => $request->body,
        ]);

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
        $childIds = $children->pluck('id');
        $recipientIds = $childIds->all();
        $recipientIds[] = $parent->id;

        $query = Notification::with(['user', 'relatedStudent', 'sender', 'subject', 'parentReads' => fn ($q) => $q->where('parent_id', $parent->id)])
            ->whereIn('user_id', $recipientIds)
            ->orderBy('created_at', 'desc');

        if ($request->filled('child_id')) {
            $childId = (int) $request->input('child_id');
            if (!$childIds->contains($childId)) {
                $query->whereRaw('1 = 0');
            } else {
                $query->where(function ($q) use ($childId, $parent) {
                    $q->where('user_id', $childId)
                        ->orWhere(function ($parentAlert) use ($childId, $parent) {
                            $parentAlert->where('user_id', $parent->id)
                                ->where('related_user_id', $childId);
                        });
                });
            }
        }
        if ($request->query('type') === 'absence') {
            $query->whereIn('type', ['absence', 'absence_alert']);
        } elseif ($request->query('type') === 'warning') {
            $query->where('type', 'like', 'warning%');
        } elseif ($request->filled('type')) {
            $query->where('type', $request->type);
        }

        $notifications = $query->paginate(20)->withQueryString();
        $notifications->getCollection()->each(function (Notification $notification) use ($parent) {
            if ((int) $notification->user_id !== (int) $parent->id) {
                $notification->setAttribute('is_read', $notification->parentReads->isNotEmpty());
            }
        });

        return view('parent.notifications', compact('notifications', 'children'));
    }

    /**
     * Mark notifications for the parent and their linked children as read.
     */
    public function markNotificationsRead()
    {
        $parent = Auth::user();
        Notification::where('user_id', $parent->id)
            ->where('is_read', false)
            ->update(['is_read' => true]);

        $childNotificationIds = Notification::whereIn('user_id', $parent->children()->pluck('users.id'))
            ->where('is_read', false)
            ->pluck('id');
        if ($childNotificationIds->isNotEmpty()) {
            $now = now();
            \App\Models\ParentNotificationRead::upsert(
                $childNotificationIds->map(fn ($id) => ['parent_id' => $parent->id, 'notification_id' => $id, 'read_at' => $now])->all(),
                ['parent_id', 'notification_id'],
                ['read_at'],
            );
        }

        return response()->json(['success' => true]);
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

        $present = $attendances->where('status', 'Present')->count();
        $late = $attendances->where('status', 'Late')->count();
        $absent = $attendances->where('status', 'Absent')->count();

        // Historical missed classes calculation
        $absent += app(\App\Actions\Attendance\CalculateMissedAttendanceAction::class)->execute($child);

        $total = $present + $late + $absent;
        $rate = $total > 0 ? round((($present + $late) / $total) * 100) : 0;

        $pdf = \Barryvdh\DomPDF\Facade\Pdf::loadView('parent.report-pdf', compact(
            'child', 'attendances', 'warnings', 'total', 'present', 'late', 'absent', 'rate'
        ));

        return $pdf->download('Attendance_Report_' . $child->student_number . '.pdf');
    }

    public function calendar(Request $request)
    {
        $parent = Auth::user();
        $children = $parent->children()->get();
        $parent->setRelation('children', $children);
        $selectedChild = ParentNavigation::selectChild($children, $request);
        $year = filter_var($request->query('year'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1900, 'max_range' => 2200]]) ?: now()->year;
        $month = filter_var($request->query('month'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 12]]) ?: now()->month;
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

        $monthStart = \Carbon\Carbon::create($year, $month, 1)->startOfMonth()->toDateString();
        $monthEnd = \Carbon\Carbon::create($year, $month, 1)->endOfMonth()->toDateString();
        $initialCalendarEvents = $selectedChild
            ? app(\App\Services\CalendarService::class)->getEventsForUser($parent, $monthStart, $monthEnd, (int) $selectedChild->id)
            : collect();

        return view('parent.calendar', compact('children', 'selectedChild', 'year', 'month', 'warnings', 'initialCalendarEvents') + $attendance);
    }

    public function data(Request $request, \App\Services\CalendarService $calendarService)
    {
        $childId = $request->validate(['child_id' => ['nullable', 'integer', 'min:1']])['child_id'] ?? null;
        return response()->json(
            $calendarService->getEventsForUser(
                Auth::user(),
                $request->query('start'),
                $request->query('end'),
                $childId !== null ? (int) $childId : null
            )
        )->header('Cache-Control', 'private, no-store');
    }

    public function schedule(Request $request)
    {
        $parent = Auth::user();
        $children = $parent->children()->get();
        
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
                'attendances as present_count' => fn ($q) => $q->where('status', 'Present'),
                'attendances as late_count' => fn ($q) => $q->where('status', 'Late'),
                'attendances as absent_count' => fn ($q) => $q->where('status', 'Absent'),
            ])
            ->get();
        $user->setRelation('children', $linkedChildren);

        return view('parent.profile', compact('user', 'linkedChildren'));
    }

    public function updateProfile(Request $request)
    {
        $user = Auth::user();

        $rules = [
            'name' => 'required|string|max:255',
            'phone' => 'nullable|string|max:20',
            'profile_image' => 'nullable|image|mimes:jpeg,png,jpg,webp,gif,heic,heif|max:10240',
        ];

        if ($request->filled('current_password') || $request->filled('password')) {
            $rules['current_password'] = 'required|current_password';
            $rules['password'] = ['required', strong_password_rule(), 'confirmed'];
        }

        $request->validate($rules, [
            'profile_image.image' => 'The selected file must be a valid image.',
            'profile_image.mimes' => 'Allowed formats: JPG, JPEG, PNG, WEBP, GIF, HEIC.',
            'profile_image.max' => 'The profile image size must not exceed 10 MB.',
        ]);

        $user->name = $request->name;
        $user->phone = $request->phone;

        if ($request->hasFile('profile_image')) {
            if ($user->profile_image && !str_starts_with($user->profile_image, 'http')) {
                \Illuminate\Support\Facades\Storage::disk('public')->delete($user->profile_image);
            }
            $path = $request->file('profile_image')->store('profile_images', 'public');
            $user->profile_image = $path;
        }

        if ($request->filled('password')) {
            $user->password = Hash::make($request->password);
            $user->must_change_password = false;
            $user->tokens()->delete();
        }

        // Update notification preferences
        $preferences = $user->notification_preferences ?? [];
        $preferences['email_notifications'] = $request->has('email_notifications');
        $preferences['push_notifications'] = $request->has('push_notifications');
        $preferences['email'] = $request->has('email_notifications');
        $preferences['in_app'] = $request->has('push_notifications');
        $user->notification_preferences = $preferences;

        $user->save();

        return back()->with('success', 'Profile updated successfully.');
    }
}
