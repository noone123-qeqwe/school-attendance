<?php

namespace App\Support;

use App\Models\User;
use App\Services\FeatureFlagService;
use Illuminate\Support\Str;

class AdminNavigation
{
    /** Line icons of the side menu and the phone menu. */
    private const ICONS = [
        'admin.dashboard' => '<rect width="7" height="9" x="3" y="3" rx="1"/><rect width="7" height="5" x="14" y="3" rx="1"/><rect width="7" height="9" x="14" y="12" rx="1"/><rect width="7" height="5" x="3" y="16" rx="1"/>',
        'admin.students' => '<path d="M21.42 10.922a1 1 0 0 0-.019-1.838L12.83 5.18a2 2 0 0 0-1.66 0L2.6 9.08a1 1 0 0 0 0 1.832l8.57 3.908a2 2 0 0 0 1.66 0z"/><path d="M22 10v6"/><path d="M6 12.5V16a6 3 0 0 0 12 0v-3.5"/>',
        'admin.teachers' => '<circle cx="12" cy="8" r="5"/><path d="M20 21a8 8 0 0 0-16 0"/>',
        'admin.class-schedules.index' => '<path d="M12 7v14"/><path d="M3 18a1 1 0 0 1-1-1V4a1 1 0 0 1 1-1h5a4 4 0 0 1 4 4 4 4 0 0 1 4-4h5a1 1 0 0 1 1 1v13a1 1 0 0 1-1 1h-6a3 3 0 0 0-3 3 3 3 0 0 0-3-3z"/>',
        'admin.attendance' => '<rect width="8" height="4" x="8" y="2" rx="1" ry="1"/><path d="M16 4h2a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2h2"/><path d="m9 14 2 2 4-4"/>',
    ];

    public static function icon(string $route): string
    {
        return '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">'.self::ICONS[$route].'</svg>';
    }

    /** @return array<int, array{label: string, icon: string, description: string, items: array}> */
    public static function groups(User $user): array
    {
        // Students, Teachers, Classes and Attendance open their first page; the others are tabs on it.
        $school = array_map(fn (array $tab): array => [
            $tab['label'], $tab['items'][0][1], $tab['items'][0][2], array_merge(...array_column($tab['items'], 3)),
        ], self::academicTabs($user));

        $groups = [
            ['label' => 'Workspace', 'icon' => 'bi-grid', 'description' => 'Daily operations and reports', 'items' => [
                ['Dashboard', 'admin.dashboard', 'bi-grid', ['admin.dashboard'], 'Attendance trends, priorities and live sessions'],
                ...$school,
                ['Reports & analytics', 'admin.reports', 'bi-bar-chart', ['admin.reports*'], 'Analytics, summaries and downloads'],
            ]],
            ['label' => 'School & families', 'icon' => 'bi-building', 'description' => 'Calendar, families and messages', 'items' => [
                ['School calendar', 'admin.calendar', 'bi-calendar-event', ['admin.calendar*']],
                ['Announcements', 'admin.announcements.index', 'bi-megaphone', ['admin.announcements*']],
                ['Notifications', 'admin.notifications', 'bi-bell', ['admin.notifications*']],
                ['Parents & guardians', 'admin.parents.index', 'bi-people', ['admin.parents*']],
            ]],
            ['label' => 'Settings & access', 'icon' => 'bi-gear', 'description' => 'Account, users and maintenance', 'items' => [
                ['Account settings', 'admin.profile', 'bi-person-circle', ['admin.profile*']],
            ]],
        ];

        if ($user->canViewAdminAuditLogs()) {
            $groups[2]['items'][] = ['Audit log', 'admin.activity.log', 'bi-list-check', ['admin.activity.log*']];
        }
        if ($user->canMutateAsAdmin()) {
            $groups[2]['items'] = array_merge($groups[2]['items'], [
                ['System settings', 'admin.settings', 'bi-sliders', ['admin.settings*']],
                ['Administrators', 'admin.admins', 'bi-person-gear', ['admin.admins*', 'admin.admin.*']],
                ['Users', 'admin.roles.index', 'bi-people', ['admin.roles*']],
                ['Privacy & terms', 'admin.policies.edit', 'bi-file-earmark-lock', ['admin.policies*']],
                ['System maintenance', 'admin.system-update.index', 'bi-tools', ['admin.system-update*', 'admin.system-health*', 'admin.backups*']],
            ]);
        }

        return $groups;
    }

    /** @return list<array{label: string, items: array}> */
    public static function academicTabs(?User $user = null): array
    {
        $attendanceItems = [
            ['Attendance records', 'admin.attendance', 'bi-clipboard-data', ['admin.attendance*']],
            ['Excuse reviews', 'admin.excuses', 'bi-file-earmark-text', ['admin.excuses*']],
            ['Correction requests', 'admin.corrections', 'bi-pencil-square', ['admin.corrections*']],
            ['Early warnings', 'admin.early-warnings', 'bi-exclamation-triangle', ['admin.early-warnings*']],
            ['Student QR codes', 'admin.qr', 'bi-qr-code', ['admin.qr*'], 'Printable student codes'],
        ];

        if ($user === null || $user->canMutateAsAdmin()) {
            $attendanceItems[] = ['Classroom location', 'admin.gps', 'bi-geo-alt', ['admin.gps*']];
        }

        $misItems = app(FeatureFlagService::class)->enabled('feature.mis_import')
            ? [['MIS imports', 'admin.mis-imports.index', 'bi-file-earmark-spreadsheet', ['admin.mis-imports*'], 'Upload and check class lists from MIS']]
            : [];

        return [
            ['label' => 'Students', 'items' => [
                ['Students', 'admin.students', 'bi-person', ['admin.students*', 'admin.student', 'admin.student.*']],
            ]],
            ['label' => 'Teachers', 'items' => [
                ['Teachers', 'admin.teachers', 'bi-person-badge', ['admin.teachers*', 'admin.teacher.*'], 'Teachers and their accounts'],
            ]],
            ['label' => 'Classes', 'items' => [
                ['Class schedules', 'admin.class-schedules.index', 'bi-clock', ['admin.class-schedules*'], 'Timetable, rooms and publishing'],
                ['Classes & enrollment', 'admin.subjects', 'bi-journal-bookmark', ['admin.subjects*', 'admin.enrollments*'], 'Classes, teachers and class rosters'],
                ['Class sections', 'admin.sections.index', 'bi-diagram-3', ['admin.sections*']],
                ['Academic terms', 'admin.academic-years.index', 'bi-calendar3', ['admin.academic-years*', 'admin.class-terms*']],
                ['Departments', 'admin.departments.index', 'bi-building', ['admin.departments*']],
                ['Courses & programs', 'admin.courses.index', 'bi-book', ['admin.courses*']],
                ...$misItems,
                ['Overview', 'admin.academic.overview', 'bi-grid', ['admin.academic.overview'], 'Totals, what needs attention and recent schedule changes'],
            ]],
            ['label' => 'Attendance', 'items' => $attendanceItems],
        ];
    }

    /** @return array{label: string, items: array, current: array}|null */
    public static function academicContext(?string $routeName, ?User $user = null): ?array
    {
        foreach (self::academicTabs($user) as $tab) {
            foreach ($tab['items'] as $item) {
                if (self::matches($item[3], $routeName)) {
                    return $tab + ['current' => $item];
                }
            }
        }

        return null;
    }

    public static function matches(array $patterns, ?string $routeName): bool
    {
        foreach ($patterns as $pattern) {
            if (Str::is($pattern, $routeName ?? '')) return true;
        }
        return false;
    }

    /** @return array{title: string, group: string} */
    public static function context(User $user, ?string $routeName): array
    {
        if ($academic = self::academicContext($routeName, $user)) {
            return ['title' => $academic['current'][0], 'group' => $academic['label']];
        }

        foreach (self::groups($user) as $group) {
            foreach ($group['items'] as [$label, $route, $icon, $patterns]) {
                if (self::matches($patterns, $routeName)) return ['title' => $label, 'group' => $group['label']];
            }
        }
        return ['title' => 'Administration', 'group' => 'Workspace'];
    }

    public static function currentGroup(User $user, ?string $routeName): ?array
    {
        foreach (self::groups($user) as $group) {
            foreach ($group['items'] as $item) {
                if (self::matches($item[3], $routeName)) return $group;
            }
        }
        return null;
    }

    /** Reuse the same destinations and permissions in the global page search. */
    public static function searchItems(User $user): array
    {
        $items = [];
        $groups = self::groups($user);
        $tabs = self::academicTabs($user);
        $tabRoutes = array_column(array_merge(...array_column($tabs, 'items')), 1);
        // The menu opens the first page of each tab, so list those once, with their own tab.
        $groups[0]['items'] = array_values(array_filter($groups[0]['items'], fn (array $item): bool => !in_array($item[1], $tabRoutes, true)));
        foreach ($tabs as $tab) {
            $groups[] = ['label' => $tab['label'], 'description' => $tab['label'], 'items' => $tab['items']];
        }

        foreach ($groups as $group) {
            foreach ($group['items'] as $item) {
                $route = $item[1];
                $category = match (true) {
                    in_array($route, ['admin.qr', 'admin.excuses', 'admin.corrections'], true) => 'action',
                    in_array($route, [
                        'admin.academic.overview', 'admin.students', 'admin.teachers', 'admin.parents.index',
                        'admin.class-schedules.index', 'admin.subjects', 'admin.sections.index',
                        'admin.academic-years.index', 'admin.departments.index', 'admin.courses.index',
                        'admin.attendance', 'admin.reports', 'admin.early-warnings',
                    ], true) => 'academic',
                    in_array($route, [
                        'admin.profile', 'admin.activity.log', 'admin.admins',
                        'admin.settings', 'admin.roles.index', 'admin.policies.edit',
                        'admin.system-update.index', 'admin.gps',
                    ], true) => 'system',
                    default => 'navigation',
                };

                $items[] = [
                    'id' => $route, 'label' => $item[0],
                    'hint' => $item[4] ?? $group['description'], 'icon' => $item[2],
                    'keywords' => $route === 'admin.subjects' ? 'subjects' : '',
                    'category' => $category, 'badge' => $group['label'],
                    'color' => '#D8BEC4', 'bg' => 'rgba(78, 28, 40, 0.34)', 'url' => route($route),
                ];
            }
        }

        // The search window opens with the first few, so the side menu's main pages lead.
        $main = array_flip(['admin.dashboard', 'admin.students', 'admin.teachers', 'admin.class-schedules.index', 'admin.attendance', 'admin.reports']);
        usort($items, fn (array $a, array $b): int => ($main[$a['id']] ?? 99) <=> ($main[$b['id']] ?? 99));

        return $items;
    }
}
