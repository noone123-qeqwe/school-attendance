<?php

namespace App\Support;

use App\Models\Notification;
use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * A message sent to many people is saved once per person. Lists show it as one row that says who got it.
 * Attendance warnings stay one row per student, because each one is about that student.
 */
final class NotificationGroups
{
    private const PER_PERSON = ['warning_2', 'warning_3', 'warning_consecutive_3', 'absence_alert', 'absent_alert', 'absence'];

    /** Each notification gets `recipients` (how many people) and `sent_to` (the words to show). */
    public static function paginate(Builder $query, int $viewerId, int $perPage = 20): LengthAwarePaginator
    {
        $perPerson = "'" . implode("', '", self::PER_PERSON) . "'";
        $groups = (clone $query)->reorder()->toBase()
            ->select([])
            ->selectRaw('MAX(id) as latest_id, MAX(CASE WHEN user_id = ? THEN id END) as own_id', [$viewerId])
            ->selectRaw('COUNT(DISTINCT user_id) as recipients, MIN(user_id) as first_user, MAX(user_id) as last_user, MAX(created_at) as sent_at')
            ->groupBy('type', 'message', 'subject_code', 'sent_by', DB::raw('DATE(created_at)'))
            ->groupByRaw("CASE WHEN type IN ({$perPerson}) THEN user_id ELSE 0 END")
            ->orderByDesc('sent_at')->orderByDesc('latest_id')
            ->paginate($perPage)->withQueryString();

        $rows = collect($groups->items());
        // The viewer's own copy is the one they can mark as read, archive or delete.
        $models = Notification::with(['user', 'subject'])
            ->findMany($rows->map(fn ($row) => $row->own_id ?? $row->latest_id))->keyBy('id');
        $names = User::whereIn('id', $rows->where('recipients', 2)->flatMap(fn ($row) => [$row->first_user, $row->last_user])->unique())
            ->pluck('name', 'id');

        $groups->setCollection($rows->map(function ($row) use ($models, $names, $viewerId) {
            $notification = $models->get($row->own_id ?? $row->latest_id);
            if (!$notification) {
                return null;
            }
            $name = fn ($id, $known) => (int) $id === $viewerId ? 'You' : ($known ?: 'A removed account');
            $notification->recipients = (int) $row->recipients;
            $notification->sent_to = match (true) {
                $notification->recipients > 2 => number_format($notification->recipients) . ' people',
                $notification->recipients === 2 => $name($row->first_user, $names->get($row->first_user))
                    . ' and ' . $name($row->last_user, $names->get($row->last_user)),
                default => $name($notification->user_id, $notification->user?->name),
            };

            return $notification;
        })->filter()->values());

        return $groups;
    }
}
