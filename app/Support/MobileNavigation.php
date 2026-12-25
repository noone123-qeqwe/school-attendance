<?php

namespace App\Support;

use App\Models\User;

/** Bottom tab priorities and compact labels for the shared portal navigation. */
final class MobileNavigation
{
    /** Destinations promoted to tabs so the More sheet can omit duplicates. */
    public static function primaryRoutes(User $user): array
    {
        return array_values(array_unique(array_filter(array_column(self::tabs($user), 'route'))));
    }

    public static function tabs(User $user): array
    {
        if ($user->isStudent()) {
            $tabs = [];
            foreach (StudentNavigation::sidebarItems() as $item) {
                if ($item['key'] === 'attendance') {
                    $tabs[] = self::tab('scan', 'Scan Attendance QR', 'mobile.scan', 'qr-code-scan', ['mobile.scan'], 'Scan');
                }
                [$shortLabel, $icon] = match ($item['key']) {
                    'home' => ['Home', 'house-door'],
                    'classes' => ['Classes', 'journal-bookmark'],
                    'attendance' => ['Calendar', 'calendar2-week'],
                    'excuses' => ['Excuses', 'file-earmark-text'],
                    default => [$item['label'], $item['icon']],
                };
                $tabs[] = self::tab($item['key'], $item['label'], $item['route'], $icon, $item['active'], $shortLabel);
            }

            return $tabs;
        }

        if ($user->isTeacher()) {
            $primary = [
                'home' => 'Home',
                'classes' => 'Classes',
                'take-attendance' => 'Live QR',
                'calendar' => 'Calendar',
                'requests' => 'Excuses',
            ];
            $items = array_column(array_merge(...array_column(TeacherNavigation::groups(), 'items')), null, 0);
            $tabs = [];
            foreach ($primary as $key => $shortLabel) {
                [, $label, $route, $icon, $active, , $query] = $items[$key];
                $tabs[] = self::tab($key, $label, $route, $icon, $active, $shortLabel, $query, $key === 'take-attendance');
            }

            return $tabs;
        }

        if ($user->isParent()) {
            return [
                self::tab('parent.dashboard', 'Family Overview', 'parent.dashboard', 'grid', ['parent.dashboard'], 'Home'),
                self::tab('parent.calendar', 'Attendance & Calendar', 'parent.calendar', 'calendar-check', ['parent.calendar*', 'parent.attendance.calendar', 'parent.child', 'parent.child.warnings'], 'Calendar'),
                self::tab('parent.excuses.create_general', 'Submit Excuse', 'parent.excuses.create_general', 'file-earmark-plus', ['parent.excuses.create_general', 'parent.child.excuse'], 'Excuse', [], true),
                self::tab('parent.schedule', 'Class Schedule', 'parent.schedule', 'clock', ['parent.schedule'], 'Schedule'),
                self::tab('parent.excuses', 'Excuse Requests', 'parent.excuses', 'file-earmark-text', ['parent.excuses', 'parent.excuse.show'], 'Requests'),
            ];
        }

        if (!$user->isAdmin()) {
            return [];
        }

        $canMutate = $user->canMutateAsAdmin();
        $adminTabs = [
            self::tab('admin.dashboard', 'School Operations', 'admin.dashboard', 'grid', ['admin.dashboard'], 'Home'),
            self::tab('admin.academic.overview', 'Academic Management', 'admin.academic.overview', 'mortarboard', array_merge(...array_map(
                fn (array $tab) => array_merge(...array_column($tab['items'], 3)),
                AdminNavigation::academicTabs($user)
            )), 'Academic'),
            self::tab('admin.announcements.index', 'Announcements', 'admin.announcements.index', 'megaphone', ['admin.announcements*'], $canMutate ? 'Announce' : 'Announcements', [], $canMutate),
            self::tab('admin.calendar', 'School Calendar', 'admin.calendar', 'calendar-event', ['admin.calendar*'], 'Calendar'),
        ];

        $primaryRoutes = array_column($adminTabs, 'route');
        $menuActive = [];
        foreach (array_merge(...array_column(AdminNavigation::groups($user), 'items')) as $item) {
            if (!in_array($item[1], $primaryRoutes, true)) {
                array_push($menuActive, ...$item[3]);
            }
        }

        return [...$adminTabs, self::tab('more', 'Open all admin pages', null, 'grid', $menuActive, 'More')];
    }

    private static function workspaceTabs(array $items, array $primary, string $menuLabel): array
    {
        $tabs = [];
        $menuActive = [];
        foreach ($items as [$label, $route, $icon, $active]) {
            if (isset($primary[$route])) {
                $tabs[] = self::tab($route, $label, $route, $icon, $active, $primary[$route]);
            } else {
                array_push($menuActive, ...$active);
            }
        }

        return [...$tabs, self::more($menuLabel, $menuActive)];
    }

    private static function tab(string $key, string $label, ?string $route, string $icon, array $active, string $shortLabel, array $query = [], bool $featured = false): array
    {
        return [
            'key' => $key,
            'label' => $label,
            'shortLabel' => $shortLabel,
            'route' => $route,
            'icon' => str_starts_with($icon, 'bi-') ? $icon : 'bi-'.$icon,
            'active' => $active,
            'query' => $query,
            'featured' => $featured,
        ];
    }

    private static function more(string $label, array $active): array
    {
        return self::tab('more', $label, null, 'list', $active, 'Menu');
    }
}
