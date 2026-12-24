<?php

namespace App\Services;

use App\Exports\ActivityLogExport;
use App\Models\Notification;
use App\Models\User;
use App\View\Composers\SidebarComposer;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class SecurityAlertService
{
    private const DEDUP_TTL_SECONDS = 900; // 15 minutes per unique event+scope

    /**
     * Record a high-priority security or operational anomaly alert, forward to
     * an optional Slack/webhook endpoint, and notify active administrators in-app.
     *
     * @param  array<string, mixed>  $context
     */
    public function alert(
        string $event,
        string $title,
        string $message,
        array $context = [],
        bool $notifyAdmins = true,
        ?string $dedupScope = null
    ): void {
        $safeContext = ActivityLogExport::redactProperties($context);
        $safeContext['security_event'] = $event;

        Log::critical("SECURITY_ALERT [{$event}] {$title}: {$message}", $safeContext);

        $scope = $dedupScope ?? ($event . ':' . ($safeContext['ip'] ?? $safeContext['connection'] ?? 'global'));
        $dedupKey = 'sec_alert_dedup:' . sha1($event . '|' . $scope);
        $isFresh = Cache::add($dedupKey, true, self::DEDUP_TTL_SECONDS);

        if (!$isFresh) {
            return;
        }

        $this->dispatchWebhook($event, $title, $message, $safeContext);

        if ($notifyAdmins) {
            $this->notifyAdmins($title, $message);
        }
    }

    /**
     * Tell every administrator that one of them used a powerful action. Each
     * use is reported, so a second one is never hidden as a repeat.
     */
    public function adminAction(string $event, string $title, string $message): void
    {
        $actor = Auth::user();

        $this->alert($event, $title, $message . ' by ' . ($actor->name ?? 'an administrator') . '.', [
            'actor_id' => $actor?->id,
            'ip' => request()->ip(),
        ], dedupScope: (string) Str::uuid());
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function dispatchWebhook(string $event, string $title, string $message, array $context): void
    {
        $webhookUrl = (string) config('security.alert_slack_webhook', '');
        if ($webhookUrl === '' || !filter_var($webhookUrl, FILTER_VALIDATE_URL)) {
            return;
        }

        $scheme = strtolower((string) parse_url($webhookUrl, PHP_URL_SCHEME));
        if ($scheme !== 'https') {
            return;
        }

        try {
            $env = (string) config('app.env', 'production');
            $appName = (string) config('app.name', 'Attendance System');
            $summary = "[{$appName} | {$env}] *{$title}* (`{$event}`)\n{$message}";

            Http::withoutRedirecting()
                ->connectTimeout(2)
                ->timeout(4)
                ->post($webhookUrl, [
                    'text' => $summary,
                ]);
        } catch (\Throwable $e) {
            Log::warning('Security alert webhook delivery failed', [
                'event' => $event,
                'exception' => get_class($e),
            ]);
        }
    }

    private function notifyAdmins(string $title, string $message): void
    {
        try {
            if (!Schema::hasTable('users') || !Schema::hasTable('notifications')) {
                return;
            }

            $admins = User::query()->activeFullAdmins()->get(['id']);

            if ($admins->isEmpty()) {
                return;
            }

            $now = now();
            $rows = [];
            foreach ($admins as $admin) {
                $rows[] = [
                    'user_id' => $admin->id,
                    'sent_by' => null,
                    'type' => 'security_alert',
                    'message' => mb_substr("{$title}: {$message}", 0, 500),
                    'is_read' => false,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }

            Notification::query()->insert($rows);
            SidebarComposer::forgetAllAdminCaches();
        } catch (\Throwable $e) {
            Log::warning('Failed to persist in-app security alert notification', [
                'exception' => get_class($e),
            ]);
        }
    }
}
