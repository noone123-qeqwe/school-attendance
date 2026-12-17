<?php

namespace App\Services;

use App\Events\LiveNotification;
use App\Models\Announcement;
use App\Models\Course;
use App\Models\Department;
use App\Models\Notification;
use App\Models\Section;
use App\Models\Subject;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

class AnnouncementNotificationService
{
    private const ALL_ROLES = ['student', 'parent', 'teacher', 'admin'];

    /** Publish any due announcements that have not yet reached notification inboxes. */
    public function dispatchDueAnnouncements(): int
    {
        $announcementIds = Announcement::query()
            ->published()
            ->whereNull('notification_sent_at')
            ->orderBy('id')
            ->limit(100)
            ->pluck('id');

        $dispatched = 0;
        foreach ($announcementIds as $announcementId) {
            try {
                if ($this->dispatch((int) $announcementId)) {
                    $dispatched++;
                }
            } catch (Throwable $exception) {
                Log::warning('Could not publish an announcement to notification inboxes.', [
                    'announcement_id' => (int) $announcementId,
                    'exception' => $exception->getMessage(),
                ]);
            }
        }

        return $dispatched;
    }

    /** Immediately publish a due announcement; future scheduled posts wait for the scheduler. */
    public function dispatch(int $announcementId): bool
    {
        return $this->sync($announcementId, false);
    }

    /** Keep recipients and message content aligned when an administrator edits a post. */
    public function syncAfterEdit(int $announcementId): bool
    {
        return $this->sync($announcementId, true);
    }

    /** Remove deleted announcements from active inboxes while preserving read history. */
    public function archive(int $announcementId): void
    {
        Notification::query()
            ->where('announcement_id', $announcementId)
            ->whereNull('archived_at')
            ->update(['archived_at' => now(), 'updated_at' => now()]);
    }

    private function sync(int $announcementId, bool $allowExisting): bool
    {
        $delivery = DB::transaction(function () use ($announcementId, $allowExisting): ?array {
            $announcement = Announcement::query()
                ->whereKey($announcementId)
                ->lockForUpdate()
                ->first();

            if (!$announcement || ($announcement->scheduled_for && $announcement->scheduled_for->isFuture())) {
                return null;
            }

            $wasSent = $announcement->notification_sent_at !== null;
            if ($wasSent && !$allowExisting) {
                return null;
            }

            $recipientIds = $this->recipientIds($announcement);
            $message = $this->fullMessage($announcement);
            $subjectCode = $this->subjectCode($announcement);
            $now = now();
            $existingIds = Notification::query()
                ->where('announcement_id', $announcement->id)
                ->pluck('user_id')
                ->map(static fn ($id): int => (int) $id)
                ->all();
            $newRecipientIds = array_values(array_diff($recipientIds, $existingIds));

            if ($allowExisting && $wasSent) {
                $removedRecipientIds = array_values(array_diff($existingIds, $recipientIds));
                if ($removedRecipientIds !== []) {
                    Notification::query()
                        ->where('announcement_id', $announcement->id)
                        ->whereIn('user_id', $removedRecipientIds)
                        ->delete();
                }

                if ($recipientIds !== []) {
                    Notification::query()
                        ->where('announcement_id', $announcement->id)
                        ->whereIn('user_id', $recipientIds)
                        ->update([
                            'sent_by' => $announcement->author_id,
                            'subject_code' => $subjectCode,
                            'message' => $message,
                            'updated_at' => $now,
                        ]);
                }
            }

            foreach (array_chunk($newRecipientIds, 500) as $userIds) {
                $rows = array_map(fn (int $userId): array => [
                    'user_id' => $userId,
                    'related_user_id' => null,
                    'announcement_id' => $announcement->id,
                    'sent_by' => $announcement->author_id,
                    'type' => 'announcement',
                    'subject_code' => $subjectCode,
                    'message' => $message,
                    'is_read' => false,
                    'archived_at' => null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ], $userIds);

                Notification::query()->insert($rows);
            }

            $announcement->forceFill(['notification_sent_at' => $now])->saveQuietly();

            return [
                'recipient_ids' => $allowExisting ? $recipientIds : $newRecipientIds,
                'message' => $this->previewMessage($announcement),
                'updated' => $allowExisting && $wasSent,
            ];
        });

        if ($delivery === null) {
            return false;
        }

        foreach ($delivery['recipient_ids'] as $userId) {
            try {
                LiveNotification::dispatch(
                    $userId,
                    $delivery['updated'] ? 'Announcement updated' : 'New announcement',
                    $delivery['message'],
                    'announcement',
                );
            } catch (Throwable $exception) {
                Log::warning('Announcement realtime notification delivery failed.', [
                    'announcement_id' => $announcementId,
                    'user_id' => $userId,
                    'exception' => $exception->getMessage(),
                ]);
            }
        }

        return true;
    }

    /** @return array<int, int> */
    private function recipientIds(Announcement $announcement): array
    {
        $audience = strtolower(trim((string) $announcement->target_audience));

        if ($audience === 'all') {
            return $this->activeUsers(self::ALL_ROLES)->pluck('id')->map(static fn ($id): int => (int) $id)->all();
        }

        if (in_array($audience, ['student', 'teacher', 'parent'], true)) {
            return $this->activeUsers([$audience])->pluck('id')->map(static fn ($id): int => (int) $id)->all();
        }

        if (!$announcement->target_id) {
            return [];
        }

        $studentIds = match ($audience) {
            'subject' => $this->subjectStudentIds((int) $announcement->target_id),
            'course' => $this->courseStudentIds((int) $announcement->target_id),
            'section' => $this->sectionStudentIds((int) $announcement->target_id),
            'department' => $this->departmentStudentIds((int) $announcement->target_id),
            default => [],
        };

        $recipientIds = $studentIds;
        if ($audience === 'subject') {
            $subject = Subject::query()->find((int) $announcement->target_id);
            if ($subject && $subject->instructor_id && (int) $subject->instructor_id !== (int) $announcement->author_id) {
                $teacher = $this->activeUsers(['teacher'])->whereKey($subject->instructor_id)->value('id');
                if ($teacher) $recipientIds[] = (int) $teacher;
            }
        } elseif ($audience === 'department') {
            $department = Department::query()->find((int) $announcement->target_id);
            if ($department) {
                $teacherIds = $this->activeUsers(['teacher'])
                    ->whereIn('department', array_filter([$department->code, $department->name]))
                    ->pluck('id')->map(static fn ($id): int => (int) $id)->all();
                $recipientIds = array_merge($recipientIds, $teacherIds);
            }
        }

        if ($studentIds !== []) {
            $parentIds = DB::table('parent_student')
                ->join('users as parents', 'parents.id', '=', 'parent_student.parent_id')
                ->whereIn('parent_student.student_id', $studentIds)
                ->where('parents.role', 'parent')
                ->where(fn ($query) => $query->whereNull('parents.is_active')->orWhere('parents.is_active', true))
                ->whereNull('parents.deleted_at')
                ->pluck('parent_student.parent_id')
                ->map(static fn ($id): int => (int) $id)
                ->all();
            $recipientIds = array_merge($recipientIds, $parentIds);
        }

        $recipientIds = array_values(array_unique(array_filter($recipientIds)));
        sort($recipientIds);

        return $recipientIds;
    }

    private function activeUsers(array $roles)
    {
        return User::query()
            ->whereIn('role', $roles)
            ->where(fn ($query) => $query->whereNull('is_active')->orWhere('is_active', true));
    }

    /** @return array<int, int> */
    private function subjectStudentIds(int $subjectId): array
    {
        $subject = Subject::query()->find($subjectId);
        if (!$subject) return [];

        return $subject->getAllStudents()->pluck('id')->map(static fn ($id): int => (int) $id)->all();
    }

    /** @return array<int, int> */
    private function courseStudentIds(int $courseId): array
    {
        $course = Course::query()->find($courseId);
        if (!$course) return [];

        return $this->activeUsers(['student'])
            ->whereIn('course', array_filter([$course->code, $course->name]))
            ->pluck('id')->map(static fn ($id): int => (int) $id)->all();
    }

    /** @return array<int, int> */
    private function sectionStudentIds(int $sectionId): array
    {
        $section = Section::query()->with('course')->find($sectionId);
        if (!$section) return [];

        $query = $this->activeUsers(['student'])
            ->whereRaw('LOWER(TRIM(section)) = ?', [mb_strtolower(trim((string) $section->name))])
            ->where('year_level', (string) $section->year_level);

        if ($section->course) {
            $courseNames = array_filter([$section->course->code, $section->course->name]);
            $query->where(function ($courseQuery) use ($courseNames) {
                foreach ($courseNames as $courseName) {
                    $courseQuery->orWhereRaw('LOWER(TRIM(course)) = ?', [mb_strtolower(trim((string) $courseName))]);
                }
            });
        }

        return $query->pluck('id')->map(static fn ($id): int => (int) $id)->all();
    }

    /** @return array<int, int> */
    private function departmentStudentIds(int $departmentId): array
    {
        $department = Department::query()->find($departmentId);
        if (!$department) return [];

        return $this->activeUsers(['student'])
            ->whereIn('department', array_filter([$department->code, $department->name]))
            ->pluck('id')->map(static fn ($id): int => (int) $id)->all();
    }

    private function subjectCode(Announcement $announcement): ?string
    {
        return strtolower(trim((string) $announcement->target_audience)) === 'subject'
            ? Subject::query()->whereKey($announcement->target_id)->value('code')
            : null;
    }

    private function fullMessage(Announcement $announcement): string
    {
        $title = trim((string) $announcement->title);
        $content = trim((string) $announcement->content);

        return $content === '' ? $title : $title . "\n" . $content;
    }

    private function previewMessage(Announcement $announcement): string
    {
        $summary = Str::squish((string) $announcement->content);
        $message = trim((string) $announcement->title);

        return $summary === '' ? $message : $message . ': ' . Str::limit($summary, 180);
    }
}
