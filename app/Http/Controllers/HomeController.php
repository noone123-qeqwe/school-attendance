<?php

namespace App\Http\Controllers;

use Illuminate\Support\Facades\Auth;
use App\Models\Subject;
use App\Models\Attendance;
use App\Models\Notification;
use App\Models\ExcuseSubmission;
use App\Models\Holiday;
use App\Models\Announcement;
use Carbon\Carbon;
use Illuminate\Http\Request;
use App\Models\Event;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;


class HomeController extends Controller
{
    public function showPasswordChangeForm()
    {
        return view('auth.force-change-password');
    }

    public function submitPasswordChange(Request $request)
    {
        $user = Auth::user();

        if (!$user->must_change_password) {
            if ($user->isAdmin() && !\App\Http\Middleware\AdminTwoFactor::isVerifiedFor($request, $user)) {
                if ($request->expectsJson() || $request->ajax()) {
                    return response()->json(['success' => false, 'message' => 'Admin verification is required.'], 403);
                }
                return redirect()->route('admin.2fa.form')->with('error', 'Admin verification is required.');
            }
            $request->validate([
                'current_password' => ['bail', 'required', 'string', 'current_password'],
                'password' => ['required', strong_password_rule(), 'confirmed'],
            ]);
        } else {
            $request->validate([
                'password' => ['required', strong_password_rule(), 'confirmed'],
            ]);
        }

        $user->forceFill([
            'password' => Hash::make($request->password),
            'must_change_password' => false,
            'remember_token' => \Illuminate\Support\Str::random(60),
        ])->save();
        $user->tokens()->delete();
        $revokedAt = microtime(true);
        try {
            \Illuminate\Support\Facades\Cache::put("user_session_invalidated_at:{$user->id}", $revokedAt, now()->addDays(7));
            if (config('session.driver') === 'database') {
                \Illuminate\Support\Facades\DB::table(config('session.table', 'sessions'))
                    ->where('user_id', $user->id)
                    ->where('id', '!=', $request->session()->getId())
                    ->delete();
            }
        } catch (\Throwable) {
        }
        if ($user->isAdmin()) {
            \App\Http\Middleware\AdminTwoFactor::clear($request);
        }
        $request->session()->regenerate();
        $request->session()->put('auth_session_established_at', $revokedAt + 0.001);
        $user->rememberStarterPasswordStatus(\App\Models\User::isSharedStarterPlaintext((string) $request->password), $request);

        // Redirect to the appropriate dashboard based on role
        if ($user->isAdmin()) {
            return redirect()->route('admin.dashboard')->with('success', 'Password updated successfully. Welcome!');
        } elseif ($user->isTeacher()) {
            return redirect()->route('teacher.dashboard')->with('success', 'Password updated successfully. Welcome!');
        } elseif ($user->isParent()) {
            return redirect()->route('parent.dashboard')->with('success', 'Password updated successfully. Welcome!');
        }
        return redirect()->route('home')->with('success', 'Password updated successfully. Welcome!');
    }
    public function index(\App\Services\StudentHomeService $studentHome)
    {
        $user = Auth::user();

        // Admins don't have a student dashboard — send them to admin panel
        if ($user->isAdmin()) {
            return redirect()->route('admin.dashboard');
        }

        // Teachers don't have a student dashboard — send them to teacher panel
        if ($user->isTeacher()) {
            return redirect()->route('teacher.dashboard');
        }

        // Parents don't have a student dashboard — send them to parent portal
        if ($user->isParent()) {
            return redirect()->route('parent.dashboard');
        }

        // Ensure we're dealing with a student
        if (!$user->isStudent()) {
            Auth::logout();
            request()->session()->flush();
            return redirect()->route('login')->with('error', 'Invalid user role.');
        }

        return view('home', $studentHome->buildFor($user));
    }

    /**
     * Return the detailed month data used by the dashboard's calendar dialog.
     *
     * Keeping this separate from index() lets the visible dashboard render
     * before optional calendar relationships and events have finished loading.
     */
    public function dashboardCalendarData(Request $request)
    {
        $user = Auth::user();
        abort_unless($user && $user->isStudent(), 403);

        $now = now();
        $validated = $request->validate([
            'year' => ['sometimes', 'integer', 'between:2000,2100'],
            'month' => ['sometimes', 'integer', 'between:1,12'],
        ]);
        $year = (int) ($validated['year'] ?? $now->year);
        $month = (int) ($validated['month'] ?? $now->month);

        $calendarMonth = Carbon::create($year, $month, 1);
        $subjectsByCode = app(\App\Services\StudentScheduleService::class)->subjectsFor($user)->keyBy('code');
        $records = Attendance::with(['excuseSubmission'])
            ->where('user_id', $user->id)
            ->whereBetween('date', [
                $calendarMonth->copy()->startOfMonth()->toDateString(),
                $calendarMonth->copy()->endOfMonth()->toDateString(),
            ])
            ->orderBy('date', 'desc')
            ->orderBy('time_in', 'desc')
            ->get();

        $missingCodes = $records->pluck('subject_code')
            ->filter(fn ($code) => filled($code) && !$subjectsByCode->has($code))
            ->unique()
            ->values();
        if ($missingCodes->isNotEmpty()) {
            $subjectsByCode = $subjectsByCode->merge(
                Subject::with(['schedules', 'instructorUser'])->whereIn('code', $missingCodes->all())->get()->keyBy('code')
            );
        }
        foreach ($records as $record) {
            $record->setRelation('subject', $subjectsByCode->get($record->subject_code));
        }

        [, $eventsMap] = $this->getStudentCalendarEventsMap($user, $year, $month, true);

        return response()->json([
            'attendance' => $this->formatDashboardCalendarRecords($records),
            'events' => $eventsMap,
        ], 200, ['Cache-Control' => 'private, no-store']);
    }

    /**
     * Format the small calendar-dialog payload without requiring the dashboard
     * Blade view to eagerly serialize every attendance relationship.
     *
     * @return array<string, array<int, array<string, mixed>>>
     */
    private function formatDashboardCalendarRecords(\Illuminate\Support\Collection $records): array
    {
        $calendar = [];

        foreach ($records as $record) {
            $date = Carbon::parse($record->date);
            $dayName = $date->format('l');
            $schedule = $record->subject?->schedules?->firstWhere('day', $dayName)
                ?? $record->subject?->schedules?->first();

            $scheduleStart = $schedule ? Carbon::parse($schedule->start_time)->format('g:i A') : null;
            $scheduleEnd = $schedule ? Carbon::parse($schedule->end_time)->format('g:i A') : null;
            $clockIn = $record->time_in
                ? Carbon::parse($record->time_in)->format('g:i A')
                : ($record->checked_in_at ? $record->checked_in_at->format('g:i A') : null);
            $clockOut = $record->time_out ? Carbon::parse($record->time_out)->format('g:i A') : null;
            $status = $record->status ? ucfirst(strtolower($record->status)) : 'Absent';
            $dateKey = $date->toDateString();

            $calendar[$dateKey][] = [
                'id' => $record->id,
                'subject' => $record->subject->name ?? $record->subject_name ?? $record->subject_code ?? 'Class',
                'code' => $record->subject_code ?? $record->subject->code ?? '',
                'instructor' => $record->subject->instructorUser->name
                    ?? $record->subject->instructor
                    ?? 'Instructor TBA',
                'schedule' => ($scheduleStart && $scheduleEnd) ? "{$scheduleStart} – {$scheduleEnd}" : 'Schedule TBA',
                'schedule_start' => $scheduleStart,
                'schedule_end' => $scheduleEnd,
                'status' => $status,
                'status_lower' => strtolower($status),
                'time_in' => $clockIn,
                'clock_in' => $clockIn ?? 'No clock-in',
                'time_out' => $clockOut,
                'remarks' => $record->excuse_note
                    ?? $record->excuseSubmission->reason
                    ?? ($record->excused ? 'Excused Absence' : null),
            ];
        }

        return $calendar;
    }

    /**
     * Dedicated Attendance Calendar page.
     */
    public function attendanceCalendar()
    {
        $user = Auth::user();

        if (!$user->isStudent()) {
            return redirect()->route('home');
        }

        // The school calendar already includes the student's attendance feed.
        // Keep this legacy URL working for bookmarks while using one calendar page.
        return redirect()->route('student.calendar');
    }

    /**
     * Build unified calendar events, exams, and holidays for a student.
     */
    private function getStudentCalendarEventsMap(User $user, $calYear = null, $calMonth = null, bool $monthOnly = false): array
    {
        $now = now();
        $year = (int) ($calYear ?? request('cal_year', $now->year));
        $month = (int) ($calMonth ?? request('cal_month', $now->month));

        $viewMonthStart = Carbon::create($year, $month, 1)->startOfMonth()->toDateString();
        $viewMonthEnd   = Carbon::create($year, $month, 1)->endOfMonth()->toDateString();

        $rangeStart = $monthOnly ? $viewMonthStart : min($viewMonthStart, $now->copy()->subDays(60)->toDateString());
        $rangeEnd   = $monthOnly ? $viewMonthEnd : max($viewMonthEnd, $now->copy()->addDays(90)->toDateString());

        // 1. Fetch active holidays in range
        $holidays = Holiday::active()
            ->whereBetween('date', [$rangeStart, $rangeEnd])
            ->orderBy('date')
            ->get();

        // 2. Fetch student-visible events (exams, school events, etc.) with subject relation
        $studentEvents = Event::visibleTo($user)
            ->with('subject')
            ->where('status', '!=', 'cancelled')
            ->whereBetween('date', [$rangeStart, $rangeEnd])
            ->orderBy('date')
            ->orderBy('start_time')
            ->get();

        $calendarEvents = collect();

        foreach ($holidays as $hol) {
            $dateStr = $hol->date->format('Y-m-d');

            $calendarEvents->push((object)[
                'id'          => 'hol_' . $hol->id,
                'type'        => 'holiday',
                'title'       => $hol->name,
                'description' => $hol->description ?? 'No classes',
                'date'        => $dateStr,
                'time'        => null,
                'location'    => null,
                'subject'     => null,
            ]);
        }

        foreach ($studentEvents as $evt) {
            $dateStr = $evt->date->format('Y-m-d');

            $type = match($evt->type) {
                'exam' => 'exam',
                'holiday' => 'holiday',
                default => 'event',
            };

            $startFormatted = $evt->start_time->format('g:i A');
            $endFormatted   = $evt->end_time->format('g:i A');
            $timeStr = "{$startFormatted} – {$endFormatted}";

            $subjectName = $evt->subject ? ($evt->subject->name ?? $evt->subject->code) : null;

            $calendarEvents->push((object)[
                'id'          => 'evt_' . $evt->id,
                'type'        => $type,
                'title'       => $evt->name,
                'description' => $evt->description ?? '',
                'date'        => $dateStr,
                'time'        => $timeStr,
                'location'    => $evt->location ?? null,
                'subject'     => $subjectName,
            ]);
        }

        // Deduplicate identical items on same date
        $calendarEvents = $calendarEvents
            ->unique(fn($evt) => $evt->date . '_' . $evt->type . '_' . strtolower(trim($evt->title)))
            ->sortBy('date')
            ->values();

        $eventsMap = [];
        foreach ($calendarEvents as $evt) {
            $eventsMap[$evt->date][] = [
                'id'          => $evt->id,
                'type'        => $evt->type,
                'title'       => $evt->title,
                'description' => $evt->description,
                'date'        => $evt->date,
                'time'        => $evt->time,
                'location'    => $evt->location,
                'subject'     => $evt->subject,
            ];
        }

        return [$calendarEvents, $eventsMap];
    }

    public function settings()
    {
        $user = Auth::user();
        $linkedParents = ($user && $user->isStudent()) ? $user->parents()->get() : collect();
        $faceEnrollmentRecord = $user && $user->isStudent()
            ? \App\Models\ProfileFacePhoto::where('user_id', $user->id)->first()
            : null;
        $hasCameraFaceEnrollment = $user && $user->isStudent()
            ? app(\App\Services\ProfileFacePhotoService::class)->hasCameraEnrollment($user)
            : false;
        $activePasskeys = $user && $user->isStudent()
            ? $user->webauthnCredentials()->active()->latest()->get()
            : collect();
        $unusedRecoveryCodesCount = $user && $user->isStudent()
            ? \App\Models\RecoveryCode::where('user_id', $user->id)->where('used', false)->count()
            : 0;
        $authorizedDevices = $user
            ? \App\Models\AuthorizedLoginDevice::forAccount($user)->latest('last_used_at')->get(['id', 'label', 'last_used_at', 'created_at'])
            : collect();
        $securityEvents = $user
            ? app(\App\Services\DeviceSecurityAuditService::class)->recentForUser($user, 15)
            : collect();

        return view('settings', compact(
            'linkedParents',
            'hasCameraFaceEnrollment',
            'faceEnrollmentRecord',
            'activePasskeys',
            'unusedRecoveryCodesCount',
            'authorizedDevices',
            'securityEvents'
        ));
    }

    public function faceRegistration(Request $request, \App\Services\FeatureFlagService $features)
    {
        abort_unless($request->user()->isStudent() || $request->user()->isTeacher(), 403);
        $facePhotos = app(\App\Services\ProfileFacePhotoService::class);
        $faceEnrollmentRecord = $facePhotos->cameraEnrollmentRecord($request->user());
        $orchestrator = app(\App\Services\Biometric\FaceBiometricOrchestrator::class);
        $biometricStatus = $orchestrator->enrollmentStatus($request->user(), $request);

        return view('student.biometrics.face', [
            'hasCameraFaceEnrollment' => ($faceEnrollmentRecord !== null) || ($biometricStatus['enrolled'] === true),
            'faceEnrollmentRecord' => $faceEnrollmentRecord,
            'hasFaceConsent' => app(\App\Services\FaceAttendanceConsent::class)->approved($request->user()),
            'faceEnrollmentAvailable' => $features->enabled('feature.face_verification'),
            'biometricFaceStatus' => $biometricStatus,
        ]);
    }

    /**
     * Generate an instant 6-digit link code for the authenticated student
     */
    public function generateParentLinkCode(\App\Services\ParentService $parentService)
    {
        $user = Auth::user();
        if (!$user || !$user->isStudent()) {
            return response()->json(['success' => false, 'message' => 'Unauthorized.'], 403);
        }

        try {
            $data = $parentService->generateStudentLinkCode($user);
            return response()->json(array_merge(['success' => true], $data))
                ->header('Cache-Control', 'private, no-store, max-age=0');
        } catch (\Exception $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422)
                ->header('Cache-Control', 'private, no-store, max-age=0');
        }
    }

    /**
     * Students are not permitted to unlink guardians.
     */
    public function unlinkParent(Request $request, \App\Services\ParentService $parentService)
    {
        if ($request->wantsJson() || $request->ajax()) {
            return response()->json([
                'success' => false,
                'message' => 'Students are not authorized to revoke guardian connections. Please contact your school administrator or guardian.',
            ], 403);
        }
        return back()->with('error', 'Students are not authorized to revoke guardian connections. Please contact your school administrator or guardian.');
    }

    public function notifications()
    {
        $user = Auth::user();
        
        $query = Notification::with(['sender', 'subject'])->where('user_id', $user->id);
        
        $status = request('status');
        if ($status === 'archived') {
            $query->archived();
        } elseif ($status === 'unread') {
            $query->active()->where('is_read', false);
        } else {
            $query->active();
        }

        $rawType = request('type');
        if (is_string($rawType) && trim($rawType) !== '') {
            $type = trim($rawType);
            if ($type === 'warning') {
                $query->where('type', 'like', '%warning%');
            } elseif ($type === 'absence') {
                $query->whereIn('type', ['absence', 'absence_alert']);
            } elseif ($type === 'system') {
                $query->where('type', 'system_update');
            } else {
                $query->where('type', $type);
            }
        }

        $rawSearch = request('search');
        if (is_string($rawSearch) && trim($rawSearch) !== '') {
            $escapedSearch = addcslashes(mb_substr(trim($rawSearch), 0, 100), '%_\\');
            $query->where(function($q) use ($escapedSearch) {
                $q->whereLike('message', "%{$escapedSearch}%", caseSensitive: false)
                  ->orWhereLike('subject_code', "%{$escapedSearch}%", caseSensitive: false)
                  ->orWhereHas('subject', function($sq) use ($escapedSearch) {
                      $sq->whereLike('name', "%{$escapedSearch}%", caseSensitive: false);
                  });
            });
        }

        $agg = Notification::where('user_id', $user->id)
            ->selectRaw("
                SUM(CASE WHEN archived_at IS NULL THEN 1 ELSE 0 END) AS active_count,
                SUM(CASE WHEN archived_at IS NULL AND is_read = FALSE THEN 1 ELSE 0 END) AS unread_count,
                SUM(CASE WHEN archived_at IS NOT NULL THEN 1 ELSE 0 END) AS archived_count,
                SUM(CASE WHEN archived_at IS NULL AND type LIKE '%warning%' THEN 1 ELSE 0 END) AS warnings_count,
                SUM(CASE WHEN archived_at IS NULL AND type IN ('absence', 'absence_alert') THEN 1 ELSE 0 END) AS absences_count
            ")
            ->first();

        $counts = [
            'active' => (int) ($agg->active_count ?? 0),
            'unread' => (int) ($agg->unread_count ?? 0),
            'archived' => (int) ($agg->archived_count ?? 0),
            'warnings' => (int) ($agg->warnings_count ?? 0),
            'absences' => (int) ($agg->absences_count ?? 0),
        ];

        $notifications = $query->orderBy('created_at', 'desc')->paginate(15)->withQueryString();

        return view('notifications', compact('notifications', 'counts'));
    }

    public function markNotificationsRead()
    {
        \App\Models\Notification::where('user_id', Auth::id())
            ->where('is_read', false)
            ->update(['is_read' => true]);
        \App\View\Composers\SidebarComposer::forgetStudentCache((int) Auth::id());

        if (request()->wantsJson() || request()->ajax()) {
            return response()->json([
                'success' => true,
                'unread_count' => 0
            ]);
        }

        return back();
    }

    public function markSingleNotificationRead(\App\Models\Notification $notification)
    {
        if ((int) $notification->user_id !== (int) Auth::id()) {
            abort(403);
        }

        $notification->update(['is_read' => true]);
        \App\View\Composers\SidebarComposer::forgetStudentCache((int) Auth::id());

        if (request()->wantsJson() || request()->ajax()) {
            $unreadCount = \App\Models\Notification::where('user_id', Auth::id())
                ->active()
                ->where('is_read', false)
                ->count();

            return response()->json([
                'success' => true,
                'unread_count' => $unreadCount
            ]);
        }

        return back()->with('success', 'Notification marked as read.');
    }

    public function deleteNotification(\App\Models\Notification $notification)
    {
        if ((int) $notification->user_id !== (int) Auth::id()) {
            abort(403);
        }

        $notification->delete();
        \App\View\Composers\SidebarComposer::forgetStudentCache((int) Auth::id());

        if (request()->wantsJson() || request()->ajax()) {
            $unreadCount = \App\Models\Notification::where('user_id', Auth::id())
                ->active()
                ->where('is_read', false)
                ->count();

            return response()->json([
                'success' => true,
                'unread_count' => $unreadCount
            ]);
        }

        return back()->with('success', 'Notification deleted.');
    }

    public function archiveNotification(\App\Models\Notification $notification)
    {
        if ((int) $notification->user_id !== (int) Auth::id()) {
            abort(403);
        }

        $notification->archive();
        \App\View\Composers\SidebarComposer::forgetStudentCache((int) Auth::id());

        if (request()->wantsJson() || request()->ajax()) {
            $unreadCount = \App\Models\Notification::where('user_id', Auth::id())
                ->active()
                ->where('is_read', false)
                ->count();

            return response()->json([
                'success' => true,
                'unread_count' => $unreadCount
            ]);
        }

        return back()->with('success', 'Notification archived.');
    }

    public function unarchiveNotification(\App\Models\Notification $notification)
    {
        if ((int) $notification->user_id !== (int) Auth::id()) {
            abort(403);
        }

        $notification->unarchive();
        \App\View\Composers\SidebarComposer::forgetStudentCache((int) Auth::id());

        if (request()->wantsJson() || request()->ajax()) {
            $unreadCount = \App\Models\Notification::where('user_id', Auth::id())
                ->active()
                ->where('is_read', false)
                ->count();

            return response()->json([
                'success' => true,
                'unread_count' => $unreadCount
            ]);
        }

        return back()->with('success', 'Notification unarchived.');
    }

    public function pollNotifications(Request $request)
    {
        $user = Auth::user();
        if (!$user) {
            return response()->json(['unread_count' => 0, 'notifications' => []]);
        }

        if ($user->isAdmin() && !\App\Http\Middleware\AdminTwoFactor::isVerifiedFor($request, $user)) {
            return response()->json(['message' => 'Admin verification is required.'], 403, ['Cache-Control' => 'private, no-store']);
        }

        if ($user->isParent()) {
            $childIds = $user->children()->pluck('users.id')->map(static fn ($id): int => (int) $id)->values();
            $childIdArray = $childIds->all();
            $mirrorChildAlerts = \App\Support\ParentNavigation::allowsInAppNotifications($user) && $childIdArray !== [];

            $unreadCount = \App\Support\ParentNavigation::unreadCount($user, $childIds);

            $notifications = \App\Models\Notification::with(['user', 'relatedStudent', 'sender', 'subject', 'parentReads' => fn ($q) => $q->where('parent_id', $user->id)])
                ->where(function ($q) use ($user, $childIdArray, $mirrorChildAlerts) {
                    $q->where('user_id', $user->id);
                    if ($mirrorChildAlerts) {
                        $q->orWhere(function ($childQuery) use ($user, $childIdArray) {
                            \App\Support\ParentNavigation::applyMirroredChildNotificationFilter($childQuery, $user, $childIdArray);
                        });
                    }
                })
                ->active()
                ->orderBy('created_at', 'desc')
                ->orderByDesc('id')
                ->take(8)
                ->get();
        } else {
            $unreadCount = \App\Models\Notification::where('user_id', $user->id)->active()->where('is_read', false)->count();
            $notifications = \App\Models\Notification::with(['sender', 'subject'])
                ->where('user_id', $user->id)
                ->active()
                ->orderBy('created_at', 'desc')
                ->orderByDesc('id')
                ->take(8)
                ->get();
        }

        $formatted = $notifications->toBase()->map(function ($notif) use ($user) {
            $isMirroredChild = $user->isParent() && (int) $notif->user_id !== (int) $user->id;
            $studentName = $notif->relatedStudent?->name ?? ($isMirroredChild ? $notif->user?->name : null);
            $displayMessage = $user->isParent()
                ? \App\Support\ParentNavigation::formatNotificationMessage($notif->message, $isMirroredChild, $studentName)
                : $notif->message;

            return [
                'id' => $notif->id,
                'type' => $notif->type,
                'level' => ($level = \App\Support\NotificationLevel::for($notif->type))->value,
                'level_label' => $level->label(),
                'message' => $displayMessage,
                'is_read' => $isMirroredChild
                    ? ((bool) $notif->is_read || $notif->parentReads->isNotEmpty())
                    : (bool) $notif->is_read,
                'created_at_human' => $notif->created_at->diffForHumans(),
                'is_today' => $notif->created_at->isToday(),
                'sender_name' => $notif->sender?->name,
                'subject_name' => $notif->subject->name ?? $notif->subject_code,
            ];
        });

        return response()->json([
            'unread_count' => $unreadCount,
            'notifications' => $formatted,
        ], 200, ['Cache-Control' => 'private, no-store']);
    }

    public function update(Request $request)
    {
        $user = Auth::user();

        $request->validate([
            'phone' => ['nullable', 'string', 'max:20', new \App\Rules\AccountPhone($user)],
        ]);

        $user->phone = $request->phone;
        $user->save();

        $page = route(\App\Support\SettingsNavigation::accountRoute($user));
        $section = match (true) {
            $user->isAdmin() => '#admPhoneSection',
            $user->isParent() => '#tab-security',
            default => '#tab-credentials',
        };

        return redirect()->to($page . $section)->with('success', 'Phone number updated successfully!');
    }

    public function updatePreferences(Request $request)
    {
        $user = Auth::user();

        $validated = $request->validate([
            'prefs' => ['nullable', 'array'],
        ]);

        $prefs = is_array($validated['prefs'] ?? null) ? $validated['prefs'] : [];

        // Ensure values are boolean
        $formattedPrefs = [
            'in_app' => !empty($prefs['in_app']),
            'email'  => !empty($prefs['email']),
        ];

        $user->notification_preferences = $formattedPrefs;
        $user->save();

        return redirect()->route('settings')->with('success', 'Notification preferences saved successfully!');
    }

    // ─────────────────────────────────────────
    // EXCUSE SUBMISSIONS
    // ─────────────────────────────────────────
    public function excuses()
    {
        $user = Auth::user();
        $subjects = app(\App\Services\StudentScheduleService::class)->subjectsFor($user);
        $subjectsByCode = $subjects->keyBy('code');

        // Get unexcused, non-future absent attendance records that can be excused
        $todayManila = now('Asia/Manila')->toDateString();
        $absentRecords = Attendance::where('user_id', $user->id)
            ->where('status', 'Absent')
            ->where('excused', false)
            ->where('date', '<=', $todayManila)
            ->doesntHave('excuseSubmission')
            ->orderBy('date', 'desc')
            ->get();

        // Get all excuse submissions
        $excuseSubmissions = ExcuseSubmission::with(['attendance'])
            ->where('user_id', $user->id)
            ->orderBy('created_at', 'desc')
            ->get();

        // Hydrate subject relations from cached enrolled subjects (1 fallback query only if historical codes exist).
        $missingCodes = $absentRecords->pluck('subject_code')
            ->concat($excuseSubmissions->map(fn ($sub) => $sub->attendance?->subject_code))
            ->filter(fn ($code) => filled($code) && !$subjectsByCode->has($code))
            ->unique()
            ->values();

        if ($missingCodes->isNotEmpty()) {
            $subjectsByCode = $subjectsByCode->merge(
                Subject::whereIn('code', $missingCodes->all())->get()->keyBy('code')
            );
        }

        foreach ($absentRecords as $record) {
            $record->setRelation('subject', $subjectsByCode->get($record->subject_code));
        }
        foreach ($excuseSubmissions as $submission) {
            if ($submission->attendance) {
                $submission->attendance->setRelation('subject', $subjectsByCode->get($submission->attendance->subject_code));
            }
        }

        return view('excuses.index', compact('absentRecords', 'excuseSubmissions', 'subjects'));
    }

    public function createExcuse(Attendance $attendance)
    {
        $todayManila = now('Asia/Manila')->toDateString();
        $attendanceDate = $attendance->date ? Carbon::parse($attendance->date)->toDateString() : null;

        // Verify this attendance belongs to the current user and is an unexcused past/today absence
        if ((int) $attendance->user_id !== (int) Auth::id()
            || $attendance->status !== 'Absent'
            || $attendance->excused
            || ($attendanceDate !== null && $attendanceDate > $todayManila)) {
            abort(403);
        }

        // Check if excuse already submitted
        if ($attendance->excuseSubmission) {
            return redirect()->route('excuses')->with('error', 'Excuse already submitted for this absence.');
        }

        $user = Auth::user();
        $subjects = app(\App\Services\StudentScheduleService::class)->subjectsFor($user);

        // Find any other unexcused absent records on the same date that don't have excuse submissions yet
        $sameDayAttendances = Attendance::where('user_id', $user->id)
            ->where('date', Carbon::parse($attendance->date)->toDateString())
            ->where('status', 'Absent')
            ->where('excused', false)
            ->whereDoesntHave('excuseSubmission')
            ->get()
            ->keyBy('subject_code');

        return view('excuses.create', compact('attendance', 'subjects', 'sameDayAttendances'));
    }

    public function createGeneralExcuse()
    {
        $user = Auth::user();
        $subjects = app(\App\Services\StudentScheduleService::class)->subjectsFor($user);
        return view('excuses.create_general', compact('subjects'));
    }

    public function storeGeneralExcuse(Request $request)
    {
        $request->validate([
            'subject_code' => 'nullable|string',
            'subject_codes' => 'nullable|array',
            'subject_codes.*' => 'string|max:50',
            'date' => 'required|date|before_or_equal:' . now('Asia/Manila')->toDateString(),
            'reason' => 'required|string|max:255',
            'description' => 'required|string|max:1000',
            'attachments' => 'nullable|array|max:5',
            'attachments.*' => 'nullable|file|mimes:jpg,jpeg,png,pdf,doc,docx|max:5120',
        ]);

        $user = Auth::user();
        $enrolledSubjects = app(\App\Services\StudentScheduleService::class)->subjectsFor($user);
        $subjectsByCode = $enrolledSubjects->keyBy('code');
        $allEnrolledCodes = $subjectsByCode->keys()->all();

        if (empty($allEnrolledCodes)) {
            return redirect()->back()->with('error', 'You are not enrolled in any subjects.')->withInput();
        }

        $selectedCodes = [];

        // Check if multiple subject_codes array was sent
        if ($request->has('subject_codes') && is_array($request->subject_codes) && !empty($request->subject_codes)) {
            if (in_array('all_subjects', $request->subject_codes)) {
                $selectedCodes = $allEnrolledCodes;
            } else {
                $selectedCodes = array_values(array_intersect($request->subject_codes, $allEnrolledCodes));
            }
        } elseif ($request->filled('subject_code')) {
            if ($request->subject_code === 'all_subjects') {
                $selectedCodes = $allEnrolledCodes;
            } elseif (in_array($request->subject_code, $allEnrolledCodes)) {
                $selectedCodes = [$request->subject_code];
            }
        }

        if (empty($selectedCodes)) {
            return redirect()->back()->with('error', 'Please select at least one subject to submit your excuse letter for.')->withInput();
        }

        // Batch-fetch all eligible unexcused absences BEFORE storing uploaded files to prevent orphans
        $excuseDateStr = Carbon::parse($request->date)->toDateString();
        $excuseDateFormatted = Carbon::parse($excuseDateStr)->format('M d, Y');
        $eligibleAttendancesByCode = Attendance::where('user_id', $user->id)
            ->whereIn('subject_code', $selectedCodes)
            ->where('date', $excuseDateStr)
            ->where('status', 'Absent')
            ->where('excused', false)
            ->whereDoesntHave('excuseSubmission')
            ->get()
            ->keyBy('subject_code');

        if ($eligibleAttendancesByCode->isEmpty()) {
            return redirect()->route('excuses')->with('error', 'No unexcused absence record was found for the selected subjects and date.');
        }

        $attachmentPaths = [];
        $attachmentStorage = app(\App\Services\ExcuseAttachmentStorage::class);
        $cleanupAttachments = static function (array $paths) use ($attachmentStorage): void {
            if ($paths === []) {
                return;
            }
            $disk = \Illuminate\Support\Facades\Storage::disk($attachmentStorage->diskName());
            foreach ($paths as $storedPath) {
                try {
                    if (is_string($storedPath) && $storedPath !== '') {
                        $disk->delete($storedPath);
                    }
                } catch (\Throwable) {
                }
            }
        };

        try {
            if ($request->hasFile('attachments')) {
                foreach ((array) $request->file('attachments') as $file) {
                    if (!$file instanceof \Illuminate\Http\UploadedFile || !$file->isValid()) {
                        continue;
                    }
                    $path = $attachmentStorage->store($file);
                    $attachmentPaths[] = $path;
                }
            }

            $submittedCount = 0;
            $notifiedInstructorIds = [];
            foreach ($selectedCodes as $code) {
                $subModel = $subjectsByCode->get($code);
                // Excuse submissions must refer to an existing official absence.
                // Students cannot create attendance rows through this form.
                $attendance = $eligibleAttendancesByCode->get($code);

                if (!$attendance) {
                    continue;
                }

                try {
                    $excuseSubmission = DB::transaction(function () use ($user, $attendance, $request, $attachmentPaths) {
                        $lockedAttendance = Attendance::whereKey($attendance->id)->lockForUpdate()->first();
                        if (!$lockedAttendance || $lockedAttendance->status !== 'Absent'
                            || $lockedAttendance->excused
                            || ExcuseSubmission::where('attendance_id', $lockedAttendance->id)->exists()) {
                            return null;
                        }

                        return ExcuseSubmission::create([
                            'user_id' => $user->id,
                            'attendance_id' => $lockedAttendance->id,
                            'reason' => $request->reason,
                            'description' => $request->description,
                            'attachments' => $attachmentPaths,
                            'status' => 'pending',
                        ]);
                    }, 3);
                } catch (\Illuminate\Database\UniqueConstraintViolationException) {
                    continue;
                }

                if (!$excuseSubmission) {
                    continue;
                }

                $submittedCount++;

                // Notify Teacher
                if ($subModel && $subModel->instructor_id) {
                    \App\Models\Notification::create([
                        'user_id' => $subModel->instructor_id,
                        'related_user_id' => $user->id,
                        'sent_by' => $user->id,
                        'subject_code' => $code,
                        'message' => "{$user->name} submitted an excuse letter for {$subModel->name} ({$code}) on {$excuseDateFormatted}.",
                        'type' => 'excuse_submitted',
                        'is_read' => false,
                    ]);
                    $notifiedInstructorIds[(int) $subModel->instructor_id] = true;

                    event(new \App\Events\ExcuseSubmitted(
                        $excuseSubmission,
                        $user->name,
                        $code,
                        $subModel->instructor_id
                    ));
                }
            }

            if ($submittedCount === 0) {
                $cleanupAttachments($attachmentPaths);
                return redirect()->route('excuses')->with('error', 'No unexcused absence record was found for the selected subjects and date.');
            }
        } catch (\Throwable $e) {
            if (($submittedCount ?? 0) === 0) {
                $cleanupAttachments($attachmentPaths);
            }
            throw $e;
        }

        \App\View\Composers\SidebarComposer::forgetStudentCache((int) $user->id);
        foreach (array_keys($notifiedInstructorIds) as $teacherId) {
            \App\View\Composers\SidebarComposer::forgetTeacherCache($teacherId);
        }

        $msg = $submittedCount > 1 
            ? "Excuse letters submitted successfully for {$submittedCount} subjects! They will be reviewed by your instructors."
            : "Excuse letter submitted successfully! It will be reviewed by your instructor.";

        return redirect()->route('excuses')->with('success', $msg);
    }

    public function storeExcuse(Request $request)
    {
        $request->validate([
            'attendance_id' => 'nullable|exists:attendances,id',
            'attendance_ids' => 'nullable|array',
            'attendance_ids.*' => 'exists:attendances,id',
            'subject_codes' => 'nullable|array',
            'subject_codes.*' => 'string|max:50',
            'date' => 'nullable|date|before_or_equal:' . now('Asia/Manila')->toDateString(),
            'reason' => 'required|string|max:255',
            'description' => 'required|string|max:1000',
            'attachments' => 'nullable|array|max:5',
            'attachments.*' => 'nullable|file|mimes:jpg,jpeg,png,pdf,doc,docx|max:5120',
        ]);

        $user = Auth::user();
        $todayStr = now('Asia/Manila')->toDateString();
        $targetAttendances = collect();

        // 1. If explicit attendance_ids provided
        if ($request->has('attendance_ids') && is_array($request->attendance_ids)) {
            $records = Attendance::whereIn('id', $request->attendance_ids)
                ->where('user_id', $user->id)
                ->where('status', 'Absent')
                ->where('excused', false)
                ->where('date', '<=', $todayStr)
                ->whereDoesntHave('excuseSubmission')
                ->get();
            $targetAttendances = $targetAttendances->merge($records);
        }

        // 2. If single attendance_id provided
        if ($request->filled('attendance_id')) {
            $single = Attendance::where('id', $request->attendance_id)
                ->where('user_id', $user->id)
                ->where('status', 'Absent')
                ->where('excused', false)
                ->where('date', '<=', $todayStr)
                ->whereDoesntHave('excuseSubmission')
                ->first();
            if ($single) {
                $targetAttendances->push($single);
            }
        }

        // 3. If additional subject_codes provided for a date, only use existing
        // official absence records (batched in 1 query). A student cannot manufacture attendance here.
        $enrolledSubjects = null;
        if ($request->has('subject_codes') && is_array($request->subject_codes)) {
            $refDate = Carbon::parse($request->input('date') ?? ($targetAttendances->first() ? $targetAttendances->first()->date : $todayStr))->toDateString();
            $enrolledSubjects = app(\App\Services\StudentScheduleService::class)->subjectsFor($user);
            $enrolledCodes = $enrolledSubjects->pluck('code')->all();
            $validCodes = array_values(array_intersect($request->subject_codes, $enrolledCodes));

            if ($validCodes !== [] && $refDate <= $todayStr) {
                $extraAttendances = Attendance::where('user_id', $user->id)
                    ->whereIn('subject_code', $validCodes)
                    ->where('date', $refDate)
                    ->where('status', 'Absent')
                    ->where('excused', false)
                    ->whereDoesntHave('excuseSubmission')
                    ->get();
                $targetAttendances = $targetAttendances->merge($extraAttendances);
            }
        }

        $targetAttendances = $targetAttendances->unique('id');

        if ($targetAttendances->isEmpty()) {
            return redirect()->route('excuses')->with('error', 'No eligible absence records found or excuse already submitted.');
        }

        $attachmentPaths = [];
        $attachmentStorage = app(\App\Services\ExcuseAttachmentStorage::class);
        $cleanupAttachments = static function (array $paths) use ($attachmentStorage): void {
            if ($paths === []) {
                return;
            }
            $disk = \Illuminate\Support\Facades\Storage::disk($attachmentStorage->diskName());
            foreach ($paths as $storedPath) {
                try {
                    if (is_string($storedPath) && $storedPath !== '') {
                        $disk->delete($storedPath);
                    }
                } catch (\Throwable) {
                }
            }
        };

        $count = 0;
        $notifiedInstructorIds = [];
        try {
            if ($request->hasFile('attachments')) {
                foreach ((array) $request->file('attachments') as $file) {
                    if (!$file instanceof \Illuminate\Http\UploadedFile || !$file->isValid()) {
                        continue;
                    }
                    $path = $attachmentStorage->store($file);
                    $attachmentPaths[] = $path;
                }
            }

            // Batch-preload all referenced subjects outside the loop
            $subjectsByCode = $enrolledSubjects ? $enrolledSubjects->keyBy('code') : collect();
            $missingSubjectCodes = $targetAttendances
                ->pluck('subject_code')
                ->filter(fn ($code) => filled($code) && !$subjectsByCode->has($code))
                ->unique()
                ->values();
            if ($missingSubjectCodes->isNotEmpty()) {
                $subjectsByCode = $subjectsByCode->merge(
                    Subject::whereIn('code', $missingSubjectCodes->all())->get()->keyBy('code')
                );
            }

            foreach ($targetAttendances as $attendance) {
                try {
                    $excuseSubmission = DB::transaction(function () use ($user, $attendance, $request, $attachmentPaths) {
                        $lockedAttendance = Attendance::whereKey($attendance->id)->lockForUpdate()->first();
                        if (!$lockedAttendance || $lockedAttendance->status !== 'Absent'
                            || $lockedAttendance->excused
                            || ExcuseSubmission::where('attendance_id', $lockedAttendance->id)->exists()) {
                            return null;
                        }

                        return ExcuseSubmission::create([
                            'user_id' => $user->id,
                            'attendance_id' => $lockedAttendance->id,
                            'reason' => $request->reason,
                            'description' => $request->description,
                            'attachments' => $attachmentPaths,
                            'status' => 'pending',
                        ]);
                    }, 3);
                } catch (\Illuminate\Database\UniqueConstraintViolationException) {
                    continue;
                }

                if (!$excuseSubmission) {
                    continue;
                }

                $count++;

                // Find teacher and notify
                $subject = $subjectsByCode->get($attendance->subject_code);
                if ($subject && $subject->instructor_id) {
                    \App\Models\Notification::create([
                        'user_id' => $subject->instructor_id,
                        'related_user_id' => $user->id,
                        'sent_by' => $user->id,
                        'subject_code' => $attendance->subject_code,
                        'message' => "New excuse letter submitted by {$user->name} for {$attendance->subject_code} (" . \Carbon\Carbon::parse($attendance->date)->format('M j, Y') . ").",
                        'type' => 'excuse_submitted',
                        'is_read' => false,
                    ]);
                    $notifiedInstructorIds[(int) $subject->instructor_id] = true;

                    event(new \App\Events\ExcuseSubmitted(
                        $excuseSubmission,
                        $user->name,
                        $attendance->subject_code,
                        $subject->instructor_id
                    ));
                }
            }

            if ($count === 0) {
                $cleanupAttachments($attachmentPaths);
                return redirect()->route('excuses')->with('error', 'No eligible absence records found or excuse already submitted.');
            }
        } catch (\Throwable $e) {
            if ($count === 0) {
                $cleanupAttachments($attachmentPaths);
            }
            throw $e;
        }

        \App\View\Composers\SidebarComposer::forgetStudentCache((int) $user->id);
        foreach (array_keys($notifiedInstructorIds) as $teacherId) {
            \App\View\Composers\SidebarComposer::forgetTeacherCache($teacherId);
        }

        $msg = $count > 1 
            ? "Excuse letters submitted successfully for {$count} subjects! They will be reviewed by your instructors."
            : "Excuse letter submitted successfully! It will be reviewed by your instructor.";

        return redirect()->route('excuses')->with('success', $msg);
    }

    /**
     * Student calendar view.
     */
    public function calendar(Request $request)
    {
        $year = filter_var($request->query('year'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1900, 'max_range' => 2200]]) ?: now()->year;
        $month = filter_var($request->query('month'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 12]]) ?: now()->month;
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:120'],
            'status' => ['nullable', 'in:Present,Late,Absent,Escaped,Excused'],
            'record_date' => ['nullable', 'date_format:Y-m-d'],
        ]);

        $history = Attendance::where('user_id', Auth::id());
        $counts = (clone $history)->selectRaw('status, excused, COUNT(*) AS record_count')
            ->groupBy('status', 'excused')->get();
        $totals = ['all' => $counts->sum('record_count')];
        foreach ($counts as $count) {
            $status = $count->excused ? 'Excused' : $count->status;
            $totals[$status] = ($totals[$status] ?? 0) + $count->record_count;
        }

        if ($status = $filters['status'] ?? null) {
            if ($status === 'Excused') {
                $history->where(fn ($query) => $query->where('excused', true)
                    ->orWhere('status', 'Excused'));
            } else {
                $history->where('status', $status)->where('excused', false);
            }
        }
        if ($date = $filters['record_date'] ?? null) {
            $history->where('date', $date);
        }
        if (($filters['q'] ?? '') !== '') {
            $escaped = addcslashes(mb_substr((string) $filters['q'], 0, 100), '%_\\');
            $search = '%'.$escaped.'%';
            $history->where(fn ($query) => $query->whereLike('subject_code', $search)
                ->orWhereLike('subject_name', $search)
                ->orWhereHas('subject', fn ($subject) => $subject->whereLike('name', $search)
                    ->orWhereLike('instructor', $search)
                    ->orWhereHas('instructorUser', fn ($teacher) => $teacher->whereLike('name', $search))));
        }

        $subjectsByCode = app(\App\Services\StudentScheduleService::class)->subjectsFor(Auth::user())->keyBy('code');

        $records = $history->with(['excuseSubmission', 'correction'])
            ->orderByDesc('date')->orderByDesc('time_in')->orderByDesc('id')
            ->paginate(10)->withQueryString()->fragment('attendance-records');

        $missingCodes = $records->getCollection()
            ->pluck('subject_code')
            ->filter(fn ($code) => filled($code) && !$subjectsByCode->has($code))
            ->unique()
            ->values();
        if ($missingCodes->isNotEmpty()) {
            $subjectsByCode = $subjectsByCode->merge(
                Subject::with(['schedules', 'instructorUser'])->whereIn('code', $missingCodes->all())->get()->keyBy('code')
            );
        }
        foreach ($records->getCollection() as $record) {
            $record->setRelation('subject', $subjectsByCode->get($record->subject_code));
        }

        $monthStart = \Carbon\Carbon::create($year, $month, 1)->startOfMonth()->toDateString();
        $monthEnd = \Carbon\Carbon::create($year, $month, 1)->endOfMonth()->toDateString();
        $initialCalendarEvents = app(\App\Services\CalendarService::class)->getEventsForUser(
            Auth::user(),
            $monthStart,
            $monthEnd
        );

        return view('student.calendar', compact('year', 'month', 'records', 'totals', 'filters', 'initialCalendarEvents'));
    }

    public function calendarData(Request $request, \App\Services\CalendarService $calendarService)
    {
        $validated = $request->validate([
            'start' => ['nullable', 'date'],
            'end' => ['nullable', 'date'],
        ]);

        return response()->json(
            $calendarService->getEventsForUser(
                Auth::user(),
                $validated['start'] ?? null,
                $validated['end'] ?? null
            )
        )->header('Cache-Control', 'private, no-store');
    }

    /**
     * Stream a CSV export of the authenticated student's attendance records.
     */
    public function exportCalendarCsv(Request $request)
    {
        $user = Auth::user();
        abort_unless($user && $user->isStudent(), 403);

        $records = Attendance::with(['subject.instructorUser', 'excuseSubmission'])
            ->where('user_id', $user->id)
            ->orderByDesc('date')
            ->orderByDesc('time_in')
            ->get();

        $safeCsvCell = static function (?string $value): string {
            $str = (string) ($value ?? '');
            if ($str === '') {
                return '';
            }
            $trimmed = ltrim($str, " \t\r\n");
            if (in_array($str[0], ["\t", "\r", "\n"], true)
                || ($trimmed !== '' && in_array($trimmed[0], ['=', '+', '-', '@', '|', '%'], true))) {
                return "'" . $str;
            }
            return $str;
        };

        $safeStudentId = preg_replace('/[^A-Za-z0-9._-]/', '_', (string) ($user->student_number ?: $user->id)) ?: (string) $user->id;
        $filename = 'attendance-log-' . $safeStudentId . '-' . now()->format('Y-m-d') . '.csv';

        return response()->streamDownload(function () use ($records, $safeCsvCell): void {
            $out = fopen('php://output', 'w');
            if (!$out) {
                return;
            }
            fputcsv($out, ['Date', 'Subject Code', 'Subject Name', 'Instructor', 'Clock In', 'Clock Out', 'Method', 'Status', 'Remarks']);
            foreach ($records as $record) {
                $status = ($record->excused || strcasecmp((string) $record->status, 'Excused') === 0)
                    ? 'Excused'
                    : (string) $record->status;
                $timeIn = $record->time_in ? Carbon::parse($record->time_in)->format('g:i A') : ($record->checked_in_at?->format('g:i A') ?? '');
                $timeOut = $record->time_out ? Carbon::parse($record->time_out)->format('g:i A') : '';
                $instructor = $record->subject?->instructorUser?->name ?? $record->subject?->instructor ?? '';
                $remarks = $record->excuse_note ?? $record->excuseSubmission?->reason ?? '';

                fputcsv($out, [
                    $safeCsvCell(Carbon::parse($record->date)->toDateString()),
                    $safeCsvCell($record->subject_code),
                    $safeCsvCell($record->subject?->name ?? $record->subject_name ?? $record->subject_code),
                    $safeCsvCell($instructor),
                    $safeCsvCell($timeIn),
                    $safeCsvCell($timeOut),
                    $safeCsvCell($record->method),
                    $safeCsvCell($status),
                    $safeCsvCell($remarks),
                ]);
            }
            fclose($out);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=utf-8',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    /**
     * Search invitees for the attendee picker (Student).
     */
    public function searchInvitees(Request $request)
    {
        $validated = $request->validate([
            'q' => ['required', 'string', 'min:2', 'max:80'],
        ]);

        $q = trim($validated['q']);
        $alphaNumOnly = preg_replace('/[^A-Za-z0-9]/', '', $q) ?? '';
        if (mb_strlen($alphaNumOnly) < 2) {
            return response()->json([
                'data' => [],
                'current_page' => 1,
                'last_page' => 1,
                'total' => 0,
            ])->header('Cache-Control', 'private, no-store');
        }
        $escapedQ = addcslashes($q, '%_\\');

        $results = User::query()
            ->where('is_active', true)
            ->where('student_registration_pending', false)
            ->where('id', '!=', Auth::id())
            ->whereIn('role', ['teacher', 'student'])
            ->whereLike('name', "%{$escapedQ}%", caseSensitive: false)
            ->select('id', 'name', 'role', 'profile_image')
            ->orderBy('name')
            ->paginate(10);

        return response()->json($results)->header('Cache-Control', 'private, no-store');
    }

    /**
     * Create a meeting event (Student).
     */
    public function storeMeeting(Request $request)
    {
        $this->authorize('create', [Event::class, 'meeting']);

        $request->validate([
            'name' => 'required|string|max:255',
            'date' => 'required|date',
            'start_time' => 'required|date_format:H:i',
            'end_time' => 'required|date_format:H:i|after:start_time',
            'location' => 'nullable|string|max:255',
            'attendee_ids' => 'nullable|array|max:50',
            'attendee_ids.*' => 'integer|exists:users,id',
        ]);

        DB::beginTransaction();
        try {
            $event = Event::create([
                'name' => $request->name,
                'date' => $request->date,
                'start_time' => $request->start_time,
                'end_time' => $request->end_time,
                'type' => 'meeting',
                'status' => 'scheduled',
                'location' => $request->location,
                'organizer_id' => Auth::id(),
                'created_by' => Auth::id(),
            ]);

            $requestedIds = collect($request->input('attendee_ids', []))
                ->map(fn ($id) => (int) $id)
                ->filter(fn ($id) => $id > 0 && $id !== (int) Auth::id())
                ->unique()
                ->values()
                ->all();

            if ($requestedIds !== []) {
                $allowedIds = User::whereIn('id', $requestedIds)
                    ->whereIn('role', ['teacher', 'student'])
                    ->where('is_active', true)
                    ->where('student_registration_pending', false)
                    ->pluck('id')
                    ->all();

                $attendeeData = [];
                foreach ($allowedIds as $uid) {
                    $attendeeData[$uid] = ['response' => 'pending'];
                }

                if ($attendeeData !== []) {
                    $event->attendees()->syncWithoutDetaching($attendeeData);
                }
            }

            DB::commit();

            return response()->json(['success' => true, 'event' => $event])
                ->header('Cache-Control', 'private, no-store');
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error('Failed to create student meeting', [
                'user_id' => Auth::id(),
                'exception' => get_class($e),
                'message' => $e->getMessage(),
            ]);
            return response()->json(['success' => false, 'message' => 'Unable to create meeting right now. Please try again.'], 500);
        }
    }
}
