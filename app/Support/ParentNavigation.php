<?php

namespace App\Support;

use App\Models\Notification;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class ParentNavigation
{
    /** Child notification types hidden from parents so badges, lists, and read markers stay consistent. */
    public const PRIVATE_CHILD_NOTIFICATION_TYPES = [
        'parent_linked',
        'parent_unlinked',
        'security_alert',
        'device_change',
        'device_alert',
        'device_binding',
        'system_update',
        'announcement',
    ];

    /** @return array<int, array{string, string, string, array<int, string>, string, string}> */
    public static function items(): array
    {
        return [
            ['Home', 'parent.dashboard', 'bi-house-door', ['parent.dashboard'], 'gold', 'Choose a child and see the most important updates'],
            ['Attendance & school calendar', 'parent.calendar', 'bi-calendar-check', ['parent.calendar*', 'parent.attendance.calendar', 'parent.child', 'parent.child.warnings'], 'green', 'View attendance, school events, holidays, and important dates'],
            ['Class schedule', 'parent.schedule', 'bi-clock', ['parent.schedule'], 'purple', 'See class times, rooms, and teachers'],
            ['Excuse requests', 'parent.excuses', 'bi-file-earmark-text', ['parent.excuses*', 'parent.excuse*', 'parent.child.excuse'], 'red', 'Submit an excuse or check its status'],
            ['Alerts', 'parent.notifications', 'bi-bell', ['parent.notifications*'], 'amber', 'Read attendance alerts and school messages'],
            ['My children', 'parent.link.form', 'bi-people', ['parent.link*'], 'green', 'Link a student or manage connections'],
            ['Account Settings', 'parent.profile', 'bi-gear', ['parent.profile'], 'blue', 'Profile, sign-in and preferences'],
        ];
    }

    public static function groups(): array
    {
        $items = self::items();
        return [
            ['label' => 'Your child', 'items' => array_slice($items, 0, 3)],
            ['label' => 'School support', 'items' => array_slice($items, 3, 2)],
            ['label' => 'Family & account', 'items' => array_slice($items, 5)],
        ];
    }

    public static function context(?string $routeName): array
    {
        foreach (self::groups() as $group) {
            foreach ($group['items'] as $item) {
                foreach ($item[3] as $pattern) {
                    if (Str::is($pattern, $routeName ?? '')) return ['title' => $item[0], 'group' => $group['label']];
                }
            }
        }
        return ['title' => 'Parent portal', 'group' => 'Family'];
    }

    public static function selectionKey(User $parent): string
    {
        return 'parent_selected_child.'.$parent->id;
    }

    /** Choose only from the authenticated parent's already-authorized children. */
    public static function selectChild(Collection $children, Request $request): ?User
    {
        $key = self::selectionKey($request->user());
        $id = $request->query('child_id', $request->session()->get($key));
        $selected = is_scalar($id) ? $children->firstWhere('id', (string) $id) : null;
        $selected ??= $children->first();
        if ($selected) $request->session()->put($key, $selected->id);
        else $request->session()->forget($key);
        return $selected;
    }

    public static function url(string $destination, ?int $childId = null): string
    {
        $withChild = in_array($destination, ['parent.dashboard', 'parent.attendance.calendar', 'parent.schedule', 'parent.calendar'], true);
        return route($destination, $withChild && $childId ? ['child_id' => $childId] : []);
    }

    public static function searchItems(?int $childId = null): array
    {
        return array_map(function ($item) use ($childId) {
            $route = $item[1];
            $category = match (true) {
                in_array($route, ['parent.excuses', 'parent.link.form'], true) => 'action',
                in_array($route, ['parent.calendar', 'parent.schedule'], true) => 'academic',
                $route === 'parent.profile' => 'system',
                default => 'navigation',
            };

            return [
                'id' => $route, 'label' => $item[0], 'hint' => $item[5], 'icon' => $item[2],
                'category' => $category, 'badge' => 'Parent', 'color' => '#cfa46f',
                'bg' => 'rgba(207,164,111,0.12)', 'url' => self::url($route, $childId),
            ];
        }, self::items());
    }

    public static function allowsInAppNotifications(User $parent): bool
    {
        $prefs = is_array($parent->notification_preferences) ? $parent->notification_preferences : [];

        return ($prefs['push_notifications'] ?? $prefs['in_app'] ?? $prefs['push'] ?? true) !== false;
    }

    /**
     * Format notification copy for guardian display: strip unrenderable leading emoji glyphs
     * and reframe mirrored student-addressed messages into guardian perspective.
     */
    public static function formatNotificationMessage(?string $message, bool $isMirroredChild = false, ?string $studentName = null): string
    {
        $text = trim((string) ($message ?? ''));
        if ($text === '') {
            return 'Attendance update.';
        }

        // Remove leading pictographs/emoji/variation selectors that render as tofu boxes in web fonts.
        $text = trim((string) preg_replace('/^[\x{1F000}-\x{1FAFF}\x{2600}-\x{27BF}\x{FE00}-\x{FE0F}\x{200D}\x{FFFD}\s]+/u', '', $text));
        if ($text === '') {
            return 'Attendance update.';
        }

        if ($isMirroredChild) {
            $subjectName = trim((string) $studentName) !== '' ? trim((string) $studentName) : 'Your child';
            $text = (string) preg_replace('/^You were\b/i', $subjectName . ' was', $text);
            $text = (string) preg_replace('/^You have\b/i', $subjectName . ' has', $text);
            $text = (string) preg_replace('/^Your\b/i', $subjectName . '\'s', $text);
            $text = (string) preg_replace('/\bIf you attended\b/i', 'If ' . $subjectName . ' attended', $text);
            $text = (string) preg_replace('/\bcontact your (?:instructor|teacher)\b/i', 'contact the teacher', $text);
        }

        return $text;
    }

    /**
     * Restrict mirrored child notifications to non-private alerts that do not already
     * have a dedicated parent-addressed copy for the same child/event window.
     *
     * @param  Builder<Notification>  $childQuery
     * @param  array<int, int>  $childIds
     */
    public static function applyMirroredChildNotificationFilter(Builder $childQuery, User $parent, array $childIds): void
    {
        $driver = DB::connection()->getDriverName();

        $childQuery->whereIn('notifications.user_id', $childIds)
            ->whereNotIn('notifications.type', self::PRIVATE_CHILD_NOTIFICATION_TYPES)
            ->whereNotExists(function ($dup) use ($parent, $driver) {
                $dup->selectRaw('1')
                    ->from('notifications as parent_copy')
                    ->where('parent_copy.user_id', $parent->id)
                    ->whereColumn('parent_copy.related_user_id', 'notifications.user_id')
                    ->whereNotNull('parent_copy.subject_code')
                    ->where('parent_copy.subject_code', '!=', '')
                    ->whereColumn('parent_copy.subject_code', 'notifications.subject_code')
                    ->where(function ($typeMatch) {
                        $typeMatch->whereColumn('parent_copy.type', 'notifications.type')
                            ->orWhere(function ($absenceFamily) {
                                $absenceFamily->whereIn('parent_copy.type', ['absence', 'absence_alert', 'absent_alert'])
                                    ->whereIn('notifications.type', ['absence', 'absence_alert', 'absent_alert']);
                            });
                    })
                    ->whereNotNull('parent_copy.created_at')
                    ->whereNotNull('notifications.created_at');

                if ($driver === 'pgsql') {
                    $dup->whereRaw('ABS(EXTRACT(EPOCH FROM (parent_copy.created_at - notifications.created_at))) <= 300');
                } elseif (in_array($driver, ['mysql', 'mariadb'], true)) {
                    $dup->whereRaw('ABS(TIMESTAMPDIFF(SECOND, parent_copy.created_at, notifications.created_at)) <= 300');
                } else {
                    $dup->whereRaw("ABS(strftime('%s', parent_copy.created_at) - strftime('%s', notifications.created_at)) <= 300");
                }
            });
    }

    public static function unreadCount(User $parent, ?Collection $childIds = null): int
    {
        $resolvedChildIds = ($childIds ?? $parent->cachedChildren()->pluck('id'))
            ->map(static fn ($id): int => (int) $id)
            ->filter(static fn (int $id): bool => $id > 0 && $id !== (int) $parent->id)
            ->unique()
            ->values();

        if ($resolvedChildIds->isEmpty() || !self::allowsInAppNotifications($parent)) {
            return Notification::query()
                ->where('user_id', $parent->id)
                ->active()
                ->where('is_read', false)
                ->count();
        }

        $childIdArray = $resolvedChildIds->all();
        $allUserIds = $childIdArray;
        $allUserIds[] = (int) $parent->id;

        return Notification::query()
            ->whereIn('user_id', $allUserIds)
            ->active()
            ->where('is_read', false)
            ->where(function ($query) use ($parent, $childIdArray) {
                $query->where('user_id', $parent->id)
                    ->orWhere(function ($childQuery) use ($parent, $childIdArray) {
                        self::applyMirroredChildNotificationFilter($childQuery, $parent, $childIdArray);
                        $childQuery->whereNotExists(function ($sub) use ($parent) {
                            $sub->selectRaw('1')
                                ->from('parent_notification_reads')
                                ->whereColumn('parent_notification_reads.notification_id', 'notifications.id')
                                ->where('parent_notification_reads.parent_id', $parent->id);
                        });
                    });
            })
            ->count();
    }
}
