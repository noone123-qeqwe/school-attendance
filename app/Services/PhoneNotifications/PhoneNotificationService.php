<?php

namespace App\Services\PhoneNotifications;

use App\Jobs\SendNewPhoneAlerts;
use App\Models\AuthorizedLoginDevice;
use App\Models\PhoneNotificationDevice;
use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Sends new alerts to phones. It looks for unsent rows instead of hooking into each
 * place that creates an alert, because many of them insert in bulk.
 */
class PhoneNotificationService
{
    private const BODY = 'Open the app to see the details.';
    private const SHOWN = 4;
    private const MAX_TEXT = 300;

    public function __construct(private FirebaseSettings $settings, private FirebaseSender $sender)
    {
    }

    /** The sign-in on the person's own phone, or null on a borrowed one. */
    public function loginDeviceId(Request $request): ?string
    {
        $id = $request->session()->get('device_usage.device_id');

        return $request->session()->get('device_usage.mode') === 'personal' && is_string($id) && $id !== '' ? $id : null;
    }

    public function shouldRegister(Request $request): bool
    {
        return str_contains((string) $request->userAgent(), 'SmartAttendanceApp/')
            && $request->hasSession()
            && $request->user() !== null
            && $this->loginDeviceId($request) !== null
            && (int) $request->session()->get('phone_notifications_ready', 0) < now()->subHours(12)->timestamp
            && $this->settings->ready();
    }

    public function register(User $user, string $loginDeviceId, string $token): void
    {
        $hash = hash('sha256', $token);
        $device = DB::transaction(function () use ($user, $loginDeviceId, $token, $hash) {
            // One phone, one account: whoever signed in last gets the alerts.
            PhoneNotificationDevice::where('token_hash', $hash)
                ->where(fn ($query) => $query->where('user_id', '!=', $user->id)->orWhere('login_device_id', '!=', $loginDeviceId))
                ->delete();
            // Firebase replaced this phone's address.
            PhoneNotificationDevice::where('login_device_id', $loginDeviceId)->where('token_hash', '!=', $hash)->delete();

            return PhoneNotificationDevice::createOrFirst(
                ['token_hash' => $hash],
                ['user_id' => $user->id, 'login_device_id' => $loginDeviceId, 'token' => $token],
            );
        });

        if ($device->wasRecentlyCreated) {
            $this->sendTo(collect([$device]), 'Notifications are on', 'This phone will now receive your attendance alerts.');
        }
    }

    public function forget(?string $loginDeviceId): void
    {
        if ($loginDeviceId) {
            PhoneNotificationDevice::where('login_device_id', $loginDeviceId)->delete();
        }
    }

    /** Never lets a phone problem stop the alert itself from being saved. */
    public function sendSoon(): void
    {
        try {
            if ($this->settings->ready()) {
                SendNewPhoneAlerts::dispatch();
            }
        } catch (\Throwable $e) {
            Log::warning('New alerts wait for the scheduled phone notifications.', ['error_class' => $e::class]);
        }
    }

    /**
     * Two runs can see the same alerts. Each one keeps only those it marked itself.
     *
     * @param Collection<int, \stdClass> $alerts
     * @return Collection<int, \stdClass>
     */
    private function claim(Collection $alerts): Collection
    {
        $ids = DB::transaction(function () use ($alerts) {
            $free = DB::table('notifications')->whereIn('id', $alerts->pluck('id'))->whereNull('pushed_at')->lockForUpdate()->pluck('id');
            DB::table('notifications')->whereIn('id', $free)->update(['pushed_at' => now()]);

            return $free;
        });

        return $alerts->whereIn('id', $ids->all());
    }

    /** So the scheduled run does not start a program of its own when there is nothing to send. */
    public function hasPending(): bool
    {
        return $this->settings->ready() && $this->waiting()->exists();
    }

    private function waiting(): Builder
    {
        return DB::table('notifications')
            ->join('users', 'users.id', '=', 'notifications.user_id')
            ->whereNull('notifications.pushed_at')
            ->where('notifications.created_at', '>=', now()->subMinutes((int) config('phone_notifications.max_age_minutes')))
            ->where('notifications.is_read', false)
            ->whereNull('notifications.archived_at')
            ->where('users.is_active', true)
            ->whereNull('users.deleted_at')
            ->whereExists(fn ($query) => $query->selectRaw('1')->from('phone_notification_devices as phone')
                ->whereColumn('phone.user_id', 'notifications.user_id')
                ->whereColumn('phone.created_at', '<=', 'notifications.created_at'));
    }

    /** @return int People notified. */
    public function sendPending(int $limit = 200): int
    {
        if (!$this->settings->ready()) {
            return 0;
        }

        $rows = $this->waiting()
            ->orderBy('notifications.created_at')
            ->limit($limit * 5)
            ->get(['notifications.id', 'notifications.user_id', 'notifications.type', 'notifications.message', 'users.notification_preferences']);

        $people = 0;
        $failures = 0;
        $stopAt = microtime(true) + 45;
        foreach ($rows->groupBy('user_id')->take($limit) as $userId => $alerts) {
            if (microtime(true) > $stopAt) {
                break;
            }
            $alerts = $this->claim($alerts);
            if ($alerts->isEmpty()) {
                continue;
            }
            $loud = $this->wantsAlerts($alerts->first()->notification_preferences)
                ? $alerts->reject(fn ($alert) => Str::is(config('phone_notifications.quiet_types'), $alert->type))
                : collect();
            if ($loud->isEmpty()) {
                continue;
            }

            $phones = PhoneNotificationDevice::where('user_id', $userId)->get();
            // The same announcement posted twice is worth reading once.
            $loud = $loud->unique(fn ($alert) => $alert->type.'|'.$alert->message)->values();
            $title = $loud->count() > 1 ? $loud->count().' new alerts' : $this->title($loud->first()->type);
            // A tag of its own, so the next alert does not replace one that was not read yet.
            if ($this->sendTo($phones, $title, $this->body($loud), 'attendance_alert_'.$loud->last()->id)) {
                $people++;
                $failures = 0;
            } elseif (PhoneNotificationDevice::where('user_id', $userId)->exists()) {
                // Nothing got through: leave the alerts for the next minute.
                DB::table('notifications')->whereIn('id', $alerts->pluck('id'))->update(['pushed_at' => null]);
                if (++$failures === 3) {
                    break; // Firebase is unreachable or refuses the key. No point asking for everyone.
                }
            }
        }

        return $people;
    }

    /** @param Collection<int, PhoneNotificationDevice> $phones */
    private function sendTo(Collection $phones, string $title, string $body, string $tag = 'attendance_alerts'): bool
    {
        $sent = false;
        foreach ($phones as $phone) {
            // Removed from the account's device list, or signed out there.
            if (!AuthorizedLoginDevice::whereKey($phone->login_device_id)->where('user_id', $phone->user_id)->exists()) {
                $phone->delete();
                continue;
            }
            $result = $this->sender->send($phone->token, $title, $body, $tag);
            if ($result === FirebaseSender::GONE) {
                $phone->delete();
            }
            $sent = $sent || $result === FirebaseSender::SENT;
        }

        return $sent;
    }

    private function wantsAlerts(?string $preferences): bool
    {
        $preferences = (array) json_decode((string) $preferences, true);

        return ($preferences['push_notifications'] ?? $preferences['push'] ?? $preferences['in_app'] ?? true) !== false;
    }

    /**
     * What the alerts say, by the school's decision. Phones that hide sensitive content on the
     * lock screen still hide it. Security alerts name internet addresses, so they stay in the app.
     *
     * @param Collection<int, \stdClass> $alerts
     */
    private function body(Collection $alerts): string
    {
        $texts = $alerts->map(fn ($alert) => Str::is(config('phone_notifications.private_types'), $alert->type)
            ? '' : Str::squish(strip_tags((string) $alert->message)));
        if ($alerts->count() === 1) {
            return Str::limit($texts->first(), self::MAX_TEXT, '…') ?: self::BODY;
        }

        $lines = $alerts->take(self::SHOWN)->map(fn ($alert, $i) => '• '.(Str::limit($texts[$i], 120, '…') ?: $this->title($alert->type)));
        if ($alerts->count() > self::SHOWN) {
            $lines->push('and '.($alerts->count() - self::SHOWN).' more');
        }

        return $lines->implode("\n");
    }

    private function title(string $type): string
    {
        return match (true) {
            Str::is(['security_alert', 'device_binding'], $type) => 'Security alert',
            Str::is(['excuse_*', 'faculty_excuse'], $type) => 'Excuse letter update',
            Str::is('correction_*', $type) => 'Attendance correction update',
            $type === \App\Services\LeftClassroomAlert::LEFT => 'You left the classroom area',
            $type === \App\Services\LeftClassroomAlert::UNCONFIRMED => 'Your location is not confirmed',
            $type === \App\Services\LeftClassroomAlert::ESCAPED => 'Marked as Escaped',
            $type === \App\Services\AttendanceOpenAlert::TYPE => 'Attendance is open',
            Str::is(['announcement', 'school'], $type) => 'New announcement',
            Str::is(['meeting', 'holiday', 'calendar_*'], $type) => 'Calendar update',
            Str::is(['warning*', 'absence_alert', 'early_warning_flag', 'chronic_absenteeism', 'system_absence_threshold',
                'status_override', 'attendance*', 'presence_restored', 'uncertain'], $type) => 'Attendance alert',
            $type === 'system_update' => 'App update',
            default => 'New alert',
        };
    }
}
