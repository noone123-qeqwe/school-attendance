<?php

namespace App\View\Composers;

use App\Models\ExcuseSubmission;
use App\Models\Notification;
use App\Models\Subject;
use App\Services\FeatureFlagService;
use App\Services\StudentScheduleService;
use App\Support\ParentNavigation;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

/**
 * Provides pre-computed, per-request memoized navigation state for sidebars
 * and the student portal shell without embedding Eloquent queries inside Blade templates.
 */
class SidebarComposer
{
    public static function forgetStudentCache(int $studentId): void
    {
        Cache::forget("sidebar:student_shell:{$studentId}");
    }

    public static function forgetTeacherCache(int $teacherId): void
    {
        Cache::forget("sidebar:teacher_counts:{$teacherId}");
        Cache::forget("sidebar:teacher_shell:{$teacherId}");
    }

    public static function forgetParentCache(int $parentId): void
    {
        Cache::forget("sidebar:parent_shell:{$parentId}");
    }

    public static function forgetAdminCache(int $adminId): void
    {
        $ver = (int) Cache::get('sidebar:admin_shell:ver', 1);
        Cache::forget("sidebar:admin_shell:v{$ver}:{$adminId}");
        Cache::forget("sidebar:admin_shell:{$adminId}");
    }

    public static function forgetAllAdminCaches(): void
    {
        $next = ((int) Cache::get('sidebar:admin_shell:ver', 1)) + 1;
        Cache::forever('sidebar:admin_shell:ver', $next);
    }

    public function compose(View $view): void
    {
        $viewName = $view->name();

        if (
            in_array($viewName, [
                'layouts.admin-shell',
                'layouts.sidebars.admin',
            ], true)
            || (str_starts_with($viewName, 'admin.') && Auth::user()?->isAdmin())
            || ($viewName === 'layouts.sidebars.settings' && Auth::user()?->isAdmin())
        ) {
            $adminShell = $this->resolveAdminShellData();
            $view->with([
                'adminShellData' => $adminShell,
                'adminUnreadCount' => $adminShell['unreadNotificationsCount'],
            ]);
            return;
        }

        if (
            in_array($viewName, [
                'layouts.parent-shell',
                'layouts.sidebars.parent',
                'partials.parent-navigation',
            ], true)
            || str_starts_with($viewName, 'parent.')
            || ($viewName === 'layouts.sidebars.settings' && Auth::user()?->isParent())
        ) {
            $parentShell = $this->resolveParentShellData();
            $view->with([
                'parentShellData' => $parentShell,
                'parentUnreadCount' => $parentShell['unreadAlertsCount'],
            ]);
            return;
        }

        if (
            in_array($viewName, [
                'layouts.teacher-shell',
                'layouts.sidebars.teacher',
                'partials.teacher-navigation',
            ], true)
            || str_starts_with($viewName, 'teacher.')
            || ($viewName === 'layouts.sidebars.settings' && Auth::user()?->isTeacher())
        ) {
            $teacherShell = $this->resolveTeacherShellData();
            $view->with([
                'teacherShellData' => $teacherShell,
                'pendingExcusesCount' => $teacherShell['pendingExcusesCount'],
                'pendingCorrectionsCount' => $teacherShell['pendingCorrectionsCount'],
            ]);
            return;
        }

        if (
            in_array($viewName, [
                'layouts.student-shell',
                'layouts.sidebars.student',
                'layouts.sidebars.settings',
                'home',
                'student.classes',
                'student.schedule',
                'student.calendar',
                'excuses.index',
                'excuses.create',
                'excuses.create_general',
                'notifications',
                'settings',
                'student.profile',
                'mobile.scan',
                'mobile.peer-snap',
            ], true)
            || str_starts_with($viewName, 'student-assistant.')
        ) {
            $shell = $this->resolveStudentShellData();
            $view->with([
                'hasActiveAssistantAssignment' => $shell['hasActiveAssistantAssignment'],
                'studentShellData' => $shell,
            ]);
            return;
        }
    }

    /**
     * @return array{
     *     classesCount: int,
     *     pendingExcusesCount: int,
     *     pendingCorrectionsCount: int,
     *     pendingRequestsCount: int,
     *     unreadNotificationsCount: int,
     *     initials: string,
     *     shortName: string,
     *     department: string,
     *     position: string,
     *     employeeId: string,
     *     subjectsQuickList: list<array{code: string, name: string, room: string, section: string}>
     * }
     */
    private function resolveTeacherShellData(): array
    {
        $default = [
            'classesCount' => 0,
            'pendingExcusesCount' => 0,
            'pendingCorrectionsCount' => 0,
            'pendingRequestsCount' => 0,
            'unreadNotificationsCount' => 0,
            'initials' => 'FC',
            'shortName' => 'Faculty',
            'department' => 'Faculty',
            'position' => 'Instructor',
            'employeeId' => '',
            'subjectsQuickList' => [],
        ];

        $teacher = Auth::user();
        if (!$teacher || !$teacher->isTeacher()) {
            return $default;
        }

        $request = request();
        $attrKey = "teacher_shell_data_{$teacher->id}";
        if ($request->attributes->has($attrKey)) {
            return $request->attributes->get($attrKey);
        }

        $cleanName = preg_replace('/^(Prof\.|Dr\.|Mr\.|Ms\.|Mrs\.|Engr\.)\s+/i', '', trim((string) $teacher->name));
        $nameParts = preg_split('/\s+/', trim((string) $cleanName)) ?: [];
        $firstInitial = mb_strtoupper(mb_substr($nameParts[0] ?? 'F', 0, 1));
        $lastInitial = count($nameParts) > 1
            ? mb_strtoupper(mb_substr($nameParts[count($nameParts) - 1], 0, 1))
            : mb_strtoupper(mb_substr($nameParts[0] ?? 'C', 1, 1));
        $initials = trim($firstInitial . $lastInitial) ?: 'FC';

        if (count($nameParts) >= 2) {
            $shortName = $nameParts[0] . ' ' . $nameParts[count($nameParts) - 1];
        } else {
            $shortName = (string) ($teacher->name ?: 'Faculty');
        }

        $department = trim((string) ($teacher->department ?: 'Faculty'));
        $position = trim((string) ($teacher->position ?: 'Faculty Member'));
        $employeeId = trim((string) ($teacher->employee_id ?: ''));

        $resolver = function () use ($teacher, $default, $initials, $shortName, $department, $position, $employeeId): array {
            $pendingExcuses = 0;
            $pendingCorrections = 0;
            $unreadNotifications = 0;
            $subjectsQuickList = [];
            $classesCount = 0;

            try {
                $subjects = Subject::query()
                    ->where('instructor_id', $teacher->id)
                    ->inCurrentTerm()
                    ->with('schedules:id,subject_id,room,day,start_time,end_time')
                    ->orderBy('code')
                    ->get();

                $classesCount = $subjects->count();
                $subjectCodes = $subjects->pluck('code')->filter()->values();

                $subjectsQuickList = $subjects->map(function (Subject $subject): array {
                    $firstSlot = $subject->schedules->first();
                    $room = trim((string) ($firstSlot?->room ?? $subject->room ?? ''));
                    return [
                        'code' => (string) $subject->code,
                        'name' => (string) $subject->name,
                        'room' => ($room !== '' && strtoupper($room) !== 'TBA') ? $room : 'Room TBA',
                        'section' => trim((string) ($subject->section ?: 'All Sections')),
                    ];
                })->values()->all();

                $codes = $subjectCodes->unique()->values()->all();
                if (!empty($codes)) {
                    $placeholders = implode(',', array_fill(0, count($codes), '?'));
                    $bindings = array_merge(
                        ['pending', $teacher->id],
                        $codes,
                        ['pending'],
                        $codes,
                        [$teacher->id]
                    );

                    // Collapse 3 separate count queries (pending excuses, pending corrections,
                    // unread notifications) into a single DB round-trip.
                    $counts = DB::selectOne(
                        "SELECT
                            (SELECT COUNT(*) FROM excuse_submissions
                                WHERE status = ?
                                  AND user_id != ?
                                  AND EXISTS (
                                      SELECT 1 FROM users
                                      WHERE users.id = excuse_submissions.user_id
                                        AND users.role = 'student'
                                        AND users.deleted_at IS NULL
                                  )
                                  AND EXISTS (
                                      SELECT 1 FROM attendances
                                      WHERE attendances.id = excuse_submissions.attendance_id
                                        AND attendances.deleted_at IS NULL
                                        AND attendances.subject_code IN ({$placeholders})
                                  )
                            ) AS pending_excuses,
                            (SELECT COUNT(*) FROM attendance_corrections
                                WHERE status = ?
                                  AND EXISTS (
                                      SELECT 1 FROM attendances
                                      WHERE attendances.id = attendance_corrections.attendance_id
                                        AND attendances.deleted_at IS NULL
                                        AND attendances.subject_code IN ({$placeholders})
                                  )
                            ) AS pending_corrections,
                            (SELECT COUNT(*) FROM notifications
                                WHERE user_id = ?
                                  AND archived_at IS NULL
                                  AND is_read = FALSE
                            ) AS unread_notifications",
                        $bindings
                    );

                    $pendingExcuses = (int) ($counts->pending_excuses ?? 0);
                    $pendingCorrections = (int) ($counts->pending_corrections ?? 0);
                    $unreadNotifications = (int) ($counts->unread_notifications ?? 0);
                } else {
                    $unreadNotifications = Notification::query()
                        ->where('user_id', $teacher->id)
                        ->whereNull('archived_at')
                        ->where('is_read', false)
                        ->count();
                }
            } catch (\Throwable) {
                // Fall back gracefully if any table is unavailable during early bootstrap.
            }

            return [
                'classesCount' => $classesCount,
                'pendingExcusesCount' => $pendingExcuses,
                'pendingCorrectionsCount' => $pendingCorrections,
                'pendingRequestsCount' => $pendingExcuses + $pendingCorrections,
                'unreadNotificationsCount' => $unreadNotifications,
                'initials' => $initials,
                'shortName' => $shortName,
                'department' => $department,
                'position' => $position,
                'employeeId' => $employeeId,
                'subjectsQuickList' => $subjectsQuickList,
            ];
        };

        $data = app()->runningUnitTests()
            ? $resolver()
            : Cache::remember("sidebar:teacher_shell:{$teacher->id}", now()->addSeconds(180), $resolver);

        $request->attributes->set($attrKey, $data);

        return $data;
    }

    /**
     * @return array{
     *     hasActiveAssistantAssignment: bool,
     *     classesCount: int,
     *     recordsCount: int,
     *     excusesCount: int,
     *     pendingExcusesCount: int,
     *     unreadNotificationsCount: int,
     *     initials: string,
     *     shortName: string,
     *     subjectsQuickList: list<array{code: string, name: string, room: string, instructor: string}>
     * }
     */
    private function resolveStudentShellData(): array
    {
        $default = [
            'hasActiveAssistantAssignment' => false,
            'classesCount' => 0,
            'recordsCount' => 0,
            'excusesCount' => 0,
            'pendingExcusesCount' => 0,
            'unreadNotificationsCount' => 0,
            'initials' => 'ST',
            'shortName' => 'Student',
            'subjectsQuickList' => [],
        ];

        $student = Auth::user();
        if (!$student?->isStudent() || !$student->isActive()) {
            return $default;
        }

        $request = request();
        $attrKey = "student_shell_data_{$student->id}";
        if ($request->attributes->has($attrKey)) {
            return $request->attributes->get($attrKey);
        }

        $nameParts = preg_split('/\s+/', trim((string) $student->name)) ?: [];
        $firstInitial = mb_strtoupper(mb_substr($nameParts[0] ?? 'S', 0, 1));
        $lastInitial = count($nameParts) > 1
            ? mb_strtoupper(mb_substr($nameParts[count($nameParts) - 1], 0, 1))
            : mb_strtoupper(mb_substr($nameParts[0] ?? 'T', 1, 1));
        $initials = trim($firstInitial . $lastInitial) ?: 'ST';

        if (count($nameParts) >= 3) {
            $shortName = $nameParts[0] . ' ' . $nameParts[1] . ' ' . mb_strtoupper(mb_substr($nameParts[count($nameParts) - 1], 0, 1)) . '.';
        } elseif (count($nameParts) === 2) {
            $shortName = $nameParts[0] . ' ' . mb_strtoupper(mb_substr($nameParts[1], 0, 1)) . '.';
        } else {
            $shortName = (string) ($student->name ?: 'Student');
        }

        // Standalone scanner does not render the sidebar, topbar, or command palette.
        if ($request->routeIs('mobile.scan')) {
            $minimal = array_merge($default, [
                'initials' => $initials,
                'shortName' => $shortName,
            ]);
            $request->attributes->set($attrKey, $minimal);
            return $minimal;
        }

        $resolver = function () use ($student, $default, $initials, $shortName): array {
            $assistantFeatureEnabled = app(FeatureFlagService::class)->enabled('feature.student_assistant_qr');
            $hasAssistant = false;
            $recordsCount = 0;
            $excusesCount = 0;
            $pendingExcusesCount = 0;
            $unreadNotificationsCount = 0;

            try {
                // Collapse 5 separate scalar queries (records, excuses, pending excuses, unread notifications, assistant check)
                // into a single DB round-trip so high-RTT remote databases stay snappy.
                $nowStr = now()->toDateTimeString();
                $row = DB::selectOne(
                    'SELECT
                        (SELECT COUNT(*) FROM attendances WHERE user_id = ? AND deleted_at IS NULL) AS records_count,
                        (SELECT COUNT(*) FROM excuse_submissions WHERE user_id = ?) AS excuses_count,
                        (SELECT COUNT(*) FROM excuse_submissions WHERE user_id = ? AND status = ?) AS pending_excuses_count,
                        (SELECT COUNT(*) FROM notifications WHERE user_id = ? AND archived_at IS NULL AND is_read = FALSE) AS unread_notifications_count,
                        ' . ($assistantFeatureEnabled
                            ? '(SELECT EXISTS(SELECT 1 FROM class_student_assistants WHERE student_id = ? AND active_slot IS NOT NULL AND revoked_at IS NULL AND starts_at <= ? AND expires_at >= ? AND EXISTS (SELECT 1 FROM subjects s WHERE s.id = class_student_assistants.subject_id AND s.deleted_at IS NULL))) AS has_assistant'
                            : '0 AS has_assistant'),
                    $assistantFeatureEnabled
                        ? [$student->id, $student->id, $student->id, 'pending', $student->id, $student->id, $nowStr, $nowStr]
                        : [$student->id, $student->id, $student->id, 'pending', $student->id]
                );

                $recordsCount = (int) ($row->records_count ?? 0);
                $excusesCount = (int) ($row->excuses_count ?? 0);
                $pendingExcusesCount = (int) ($row->pending_excuses_count ?? 0);
                $unreadNotificationsCount = (int) ($row->unread_notifications_count ?? 0);
                $hasAssistant = (bool) ($row->has_assistant ?? false);
            } catch (\Throwable) {
                // Fall back gracefully if any table is unavailable during early bootstrap.
            }

            try {
                $subjects = app(StudentScheduleService::class)->subjectsFor($student);
                $subjectsQuickList = $subjects->map(function (Subject $subject): array {
                    $firstSlot = $subject->schedules->first();
                    $room = trim((string) ($firstSlot?->room ?? ''));
                    return [
                        'code' => (string) $subject->code,
                        'name' => (string) $subject->name,
                        'room' => ($room !== '' && strtoupper($room) !== 'TBA') ? $room : 'Room TBA',
                        'instructor' => (string) ($subject->instructorUser?->name ?? $subject->instructor ?? 'Instructor TBA'),
                    ];
                })->values()->all();

                return [
                    'hasActiveAssistantAssignment' => $hasAssistant,
                    'classesCount' => $subjects->count(),
                    'recordsCount' => $recordsCount,
                    'excusesCount' => $excusesCount,
                    'pendingExcusesCount' => $pendingExcusesCount,
                    'unreadNotificationsCount' => $unreadNotificationsCount,
                    'initials' => $initials,
                    'shortName' => $shortName,
                    'subjectsQuickList' => $subjectsQuickList,
                ];
            } catch (\Throwable) {
                return array_merge($default, [
                    'hasActiveAssistantAssignment' => $hasAssistant,
                    'recordsCount' => $recordsCount,
                    'excusesCount' => $excusesCount,
                    'pendingExcusesCount' => $pendingExcusesCount,
                    'unreadNotificationsCount' => $unreadNotificationsCount,
                    'initials' => $initials,
                    'shortName' => $shortName,
                ]);
            }
        };

        $data = app()->runningUnitTests()
            ? $resolver()
            : Cache::remember("sidebar:student_shell:{$student->id}", now()->addSeconds(180), $resolver);

        $request->attributes->set($attrKey, $data);

        return $data;
    }

    /**
     * @return array{
     *     childrenCount: int,
     *     pendingExcusesCount: int,
     *     unreadAlertsCount: int,
     *     selectedChildId: int|null,
     *     initials: string,
     *     shortName: string,
     *     childrenList: list<array{id: int, name: string, initials: string, student_number: string, section_label: string}>
     * }
     */
    private function resolveParentShellData(): array
    {
        $default = [
            'childrenCount' => 0,
            'pendingExcusesCount' => 0,
            'unreadAlertsCount' => 0,
            'selectedChildId' => null,
            'initials' => 'GD',
            'shortName' => 'Guardian',
            'childrenList' => [],
        ];

        $parent = Auth::user();
        if (!$parent || !$parent->isParent()) {
            return $default;
        }

        $request = request();
        $attrKey = "parent_shell_data_{$parent->id}";
        if ($request->attributes->has($attrKey)) {
            return $request->attributes->get($attrKey);
        }

        $nameParts = preg_split('/\s+/', trim((string) $parent->name)) ?: [];
        $firstInitial = mb_strtoupper(mb_substr($nameParts[0] ?? 'G', 0, 1));
        $lastInitial = count($nameParts) > 1
            ? mb_strtoupper(mb_substr($nameParts[count($nameParts) - 1], 0, 1))
            : mb_strtoupper(mb_substr($nameParts[0] ?? 'D', 1, 1));
        $initials = trim($firstInitial . $lastInitial) ?: 'GD';
        $shortName = count($nameParts) >= 2
            ? $nameParts[0] . ' ' . $nameParts[count($nameParts) - 1]
            : (string) ($parent->name ?: 'Guardian');

        $resolver = function () use ($parent, $initials, $shortName): array {
            $childrenList = [];
            $pendingExcuses = 0;
            $unreadAlerts = 0;

            try {
                $children = $parent->cachedChildren([
                    'users.id', 'users.name', 'users.student_number', 'users.course', 'users.section', 'users.year_level', 'users.semester',
                ]);

                $childIds = $children->pluck('id');

                $childrenList = $children->map(function ($child): array {
                    $parts = preg_split('/\s+/', trim((string) $child->name)) ?: [];
                    $cFirst = mb_strtoupper(mb_substr($parts[0] ?? 'S', 0, 1));
                    $cLast = count($parts) > 1
                        ? mb_strtoupper(mb_substr($parts[count($parts) - 1], 0, 1))
                        : mb_strtoupper(mb_substr($parts[0] ?? 'T', 1, 1));
                    $course = trim((string) ($child->course ?: 'Student'));
                    $section = trim((string) ($child->section ?: ''));
                    $sectionLabel = $section !== '' ? trim($course . ' ' . $section) : $course;

                    return [
                        'id' => (int) $child->id,
                        'name' => (string) $child->name,
                        'initials' => trim($cFirst . $cLast) ?: 'ST',
                        'student_number' => (string) ($child->student_number ?: ''),
                        'section_label' => $sectionLabel,
                    ];
                })->values()->all();

                if ($childIds->isNotEmpty()) {
                    $pendingExcuses = ExcuseSubmission::query()
                        ->whereIn('user_id', $childIds)
                        ->where('status', 'pending')
                        ->count();
                }

                $unreadAlerts = ParentNavigation::unreadCount($parent, $childIds);
            } catch (\Throwable) {
                // Fall back gracefully if any table is unavailable during early bootstrap.
            }

            return [
                'childrenCount' => count($childrenList),
                'pendingExcusesCount' => $pendingExcuses,
                'unreadAlertsCount' => $unreadAlerts,
                'selectedChildId' => $childrenList[0]['id'] ?? null,
                'initials' => $initials,
                'shortName' => $shortName,
                'childrenList' => $childrenList,
            ];
        };

        $data = app()->runningUnitTests()
            ? $resolver()
            : Cache::remember("sidebar:parent_shell:{$parent->id}", now()->addSeconds(180), $resolver);

        // Reflect current query/session selected child without breaking shared cache.
        if (!empty($data['childrenList'])) {
            $requestedId = $request->query('child_id', $request->session()->get(ParentNavigation::selectionKey($parent)));
            $validIds = array_column($data['childrenList'], 'id');
            if (is_scalar($requestedId) && in_array((int) $requestedId, $validIds, true)) {
                $data['selectedChildId'] = (int) $requestedId;
            }
        }

        $request->attributes->set($attrKey, $data);

        return $data;
    }

    /**
     * Resolve cached navigation badge counts and identity metadata for the Admin Command Center shell.
     *
     * @return array<string, mixed>
     */
    private function resolveAdminShellData(): array
    {
        $admin = Auth::user();
        if (!$admin || !$admin->isAdmin()) {
            return [
                'announcementsCount' => 0,
                'unlinkedParentsCount' => 0,
                'pendingExcusesCount' => 0,
                'unreadNotificationsCount' => 0,
                'initials' => 'AD',
                'shortName' => 'Administrator',
                'subRoleLabel' => 'Admin',
            ];
        }

        $request = request();
        $attrKey = "sidebar_admin_shell_{$admin->id}";
        if ($request->attributes->has($attrKey)) {
            return $request->attributes->get($attrKey);
        }

        $parts = preg_split('/\s+/u', trim((string) $admin->name)) ?: [];
        $initials = count($parts) >= 2
            ? mb_strtoupper(mb_substr($parts[0], 0, 1) . mb_substr(end($parts), 0, 1))
            : mb_strtoupper(mb_substr((string) $admin->name, 0, 2));
        $shortName = count($parts) >= 2
            ? $parts[0] . ' ' . end($parts)
            : (string) $admin->name;

        $subRoleLabel = match ((string) ($admin->admin_sub_role ?? '')) {
            'super_admin' => 'Super Admin',
            'auditor' => 'Auditor',
            'data_entry' => 'Data Entry',
            default => 'Administrator',
        };

        if ($request->routeIs('admin.2fa.*', 'password.change.form')) {
            $minimal = [
                'announcementsCount' => 0,
                'unlinkedParentsCount' => 0,
                'pendingExcusesCount' => 0,
                'unreadNotificationsCount' => 0,
                'initials' => $initials !== '' ? $initials : 'AD',
                'shortName' => $shortName !== '' ? $shortName : 'Administrator',
                'subRoleLabel' => $subRoleLabel,
            ];
            $request->attributes->set($attrKey, $minimal);

            return $minimal;
        }

        $resolver = static function () use ($admin, $initials, $shortName, $subRoleLabel): array {
            $announcementsCount = 0;
            $unlinkedParentsCount = 0;
            $pendingExcusesCount = 0;
            $unreadNotificationsCount = 0;

            try {
                $row = DB::selectOne(
                    "SELECT
                        (SELECT COUNT(*) FROM announcements WHERE deleted_at IS NULL) AS announcements_count,
                        (SELECT COUNT(*) FROM users u WHERE u.role = 'parent' AND u.deleted_at IS NULL AND NOT EXISTS (SELECT 1 FROM parent_student ps INNER JOIN users s ON s.id = ps.student_id AND s.deleted_at IS NULL WHERE ps.parent_id = u.id)) AS unlinked_parents_count,
                        (SELECT COUNT(*) FROM excuse_submissions WHERE status = 'pending') AS pending_excuses_count,
                        (SELECT COUNT(*) FROM notifications WHERE user_id = ? AND archived_at IS NULL AND is_read = FALSE) AS unread_notifications_count",
                    [$admin->id]
                );
                if ($row) {
                    $announcementsCount = (int) ($row->announcements_count ?? 0);
                    $unlinkedParentsCount = (int) ($row->unlinked_parents_count ?? 0);
                    $pendingExcusesCount = (int) ($row->pending_excuses_count ?? 0);
                    $unreadNotificationsCount = (int) ($row->unread_notifications_count ?? 0);
                }
            } catch (\Throwable) {
                // Fall back gracefully during bootstrap or partial schema states.
            }

            return [
                'announcementsCount' => $announcementsCount,
                'unlinkedParentsCount' => $unlinkedParentsCount,
                'pendingExcusesCount' => $pendingExcusesCount,
                'unreadNotificationsCount' => $unreadNotificationsCount,
                'initials' => $initials !== '' ? $initials : 'AD',
                'shortName' => $shortName !== '' ? $shortName : 'Administrator',
                'subRoleLabel' => $subRoleLabel,
            ];
        };

        $ver = (int) Cache::get('sidebar:admin_shell:ver', 1);
        $data = app()->runningUnitTests()
            ? $resolver()
            : Cache::remember("sidebar:admin_shell:v{$ver}:{$admin->id}", now()->addSeconds(180), $resolver);

        $request->attributes->set($attrKey, $data);

        return $data;
    }
}
