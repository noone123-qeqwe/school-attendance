<?php

namespace App\Services;

use App\Events\LiveNotification;
use App\Models\Notification;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Throwable;

class ReleaseNotificationService
{
    private const RECIPIENT_ROLES = ['student', 'parent', 'teacher', 'admin'];

    /**
     * Store one unread system update for every active account when a new release
     * identifier appears. The release ID makes retries safe and prevents duplicates.
     *
     * @param array<int, string> $notes
     */
    public function announce(string $releaseId, string $version, array $notes = []): bool
    {
        $releaseId = trim($releaseId);
        $version = ltrim(trim($version), 'vV ');
        if ($releaseId === '' || !preg_match('/^\d+(?:\.\d+){0,3}$/', $version)) {
            return false;
        }

        if (!Schema::hasTable('app_release_announcements') || !Schema::hasTable('notifications')) {
            return false;
        }

        $message = "The Smart Classroom Attendance System has been updated to version {$version}.";
        foreach ($notes as $note) {
            if (!is_string($note) || trim($note) === '') {
                continue;
            }

            $message .= ' What’s new: ' . mb_substr(trim($note), 0, 220);
            break;
        }

        $recipientIds = DB::transaction(function () use ($releaseId, $version, $message): ?array {
            $existing = DB::table('app_release_announcements')
                ->where('release_id', $releaseId)
                ->lockForUpdate()
                ->first();
            if ($existing) {
                return null;
            }

            // If the table was deployed without a baseline (for example, by a
            // manually managed migration), establish one rather than notifying
            // everyone about the release already running on the server.
            if (!DB::table('app_release_announcements')->exists()) {
                DB::table('app_release_announcements')->insert([
                    'release_id' => $releaseId,
                    'version' => $version,
                    'recipient_count' => 0,
                    'announced_at' => null,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                return null;
            }

            $recipientIds = User::query()
                ->whereIn('role', self::RECIPIENT_ROLES)
                ->where(static fn ($query) => $query->whereNull('is_active')->orWhere('is_active', true))
                ->orderBy('id')
                ->pluck('id')
                ->map(static fn ($id): int => (int) $id)
                ->all();

            $now = now();
            foreach (array_chunk($recipientIds, 500) as $userIds) {
                $rows = array_map(static fn (int $userId): array => [
                    'user_id' => $userId,
                    'related_user_id' => null,
                    'sent_by' => null,
                    'type' => 'system_update',
                    'subject_code' => null,
                    'message' => $message,
                    'is_read' => false,
                    'archived_at' => null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ], $userIds);

                Notification::query()->insert($rows);
            }

            DB::table('app_release_announcements')->insert([
                'release_id' => $releaseId,
                'version' => $version,
                'recipient_count' => count($recipientIds),
                'announced_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            return $recipientIds;
        });

        if ($recipientIds === null) {
            return false;
        }

        foreach ($recipientIds as $userId) {
            try {
                LiveNotification::dispatch($userId, 'System update', $message, 'system_update');
            } catch (Throwable $exception) {
                // The unread database notification remains available in the bell
                // and inbox even when realtime delivery is temporarily unavailable.
                Log::warning('Release notification realtime delivery failed.', [
                    'release_id' => $releaseId,
                    'user_id' => $userId,
                    'exception' => $exception->getMessage(),
                ]);
            }
        }

        return true;
    }

    public function announceCurrentRelease(): bool
    {
        $versions = app(VersionService::class);

        return $this->announce(
            $versions->getReleaseId(),
            $versions->getLatestVersion(),
            $versions->getUpdatePolicy()['notes'] ?? [],
        );
    }
}
