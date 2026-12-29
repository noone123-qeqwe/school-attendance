<?php

namespace App\Services;

use App\Events\NotificationSent;
use App\Models\Attendance;
use App\Models\Holiday;
use App\Models\Notification;
use App\Models\Setting;
use App\Models\Subject;
use App\Models\User;
use App\Models\Warning;
use App\Support\ParentNavigation;
use App\View\Composers\SidebarComposer;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/** Three missed classes in a row in one subject send the student to OSAS, however the absences were recorded. */
class ConsecutiveAbsences
{
    public const LIMIT = 3;
    public const TYPE = 'warning_consecutive_3';

    /** Classes further apart than this, not counting school breaks, are not in a row. */
    private const MAX_GAP_DAYS = 7;

    /** Filling in old attendance must not send warnings now. */
    private const RECENT_DAYS = 30;

    public function afterSave(Attendance $attendance): void
    {
        if (!$this->missed($attendance) || !($attendance->wasRecentlyCreated || $attendance->wasChanged(['status', 'excused']))) {
            return;
        }

        $studentId = (int) $attendance->user_id;
        $subjectCode = (string) $attendance->subject_code;
        DB::afterCommit(function () use ($studentId, $subjectCode): void {
            try {
                $this->check($studentId, $subjectCode);
            } catch (\Throwable $exception) {
                // The absence itself is already saved.
                Log::warning('Consecutive absence check failed', [
                    'student_id' => $studentId, 'subject_code' => $subjectCode, 'error' => $exception->getMessage(),
                ]);
            }
        });
    }

    /** Warn once for each run of missed classes. Returns whether a warning was sent. */
    public function check(int $studentId, string $subjectCode): bool
    {
        $student = User::find($studentId);
        if ($subjectCode === '' || !$student?->isStudent() || !$student->isActive() || $student->student_registration_pending) {
            return false;
        }

        $dates = $this->currentRun($studentId, $subjectCode);
        if (count($dates) < self::LIMIT || $dates[0]->lt(now('Asia/Manila')->subDays(self::RECENT_DAYS)->startOfDay())) {
            return false;
        }

        $subjectName = Subject::where('code', $subjectCode)->value('name') ?: $subjectCode;
        $message = "🚨 URGENT: You have been absent for 3 CONSECUTIVE sessions in {$subjectName}. YOU HAVE TO GO TO THE OSAS TO GET THE READMISSION TO ENTER MY CLASS.";
        $senderId = auth()->user()?->isStudent() ? null : auth()->id();
        $runStart = end($dates)->toDateString();

        $created = DB::transaction(function () use ($studentId, $subjectCode, $message, $senderId, $runStart): bool {
            User::whereKey($studentId)->lockForUpdate()->first();
            $alreadyWarned = Warning::where('user_id', $studentId)
                ->where('subject_code', $subjectCode)
                ->where('type', self::TYPE)
                ->where('created_at', '>=', $runStart . ' 00:00:00')
                ->exists();
            if ($alreadyWarned) {
                return false;
            }
            Warning::create([
                'user_id' => $studentId, 'subject_code' => $subjectCode, 'type' => self::TYPE,
                'message' => $message, 'sent_by' => $senderId,
            ]);

            return true;
        }, 3);

        if ($created) {
            $this->notify($student, $subjectCode, $subjectName, $message, $senderId);
        }

        return $created;
    }

    private function missed(Attendance $record): bool
    {
        return in_array($record->status, ['Absent', 'Escaped'], true) && !$record->excused;
    }

    /** @return list<Carbon> the latest missed classes in a row, newest first */
    private function currentRun(int $studentId, string $subjectCode): array
    {
        $run = [];
        $records = Attendance::where('user_id', $studentId)->where('subject_code', $subjectCode)
            ->orderByDesc('date')->limit(60)->get(['id', 'date', 'status', 'excused']);

        foreach ($records as $record) {
            $date = Carbon::parse($record->date)->startOfDay();
            if (!$this->missed($record) || ($run !== [] && !$this->isNextClass($date, end($run)))) {
                break;
            }
            $run[] = $date;
        }

        return $run;
    }

    private function isNextClass(Carbon $earlier, Carbon $later): bool
    {
        $gap = (int) abs($earlier->diffInDays($later));
        if ($gap <= self::MAX_GAP_DAYS) {
            return true;
        }
        if (!filter_var(Setting::get('auto_holiday', 1), FILTER_VALIDATE_BOOLEAN)) {
            return false;
        }
        $closedDays = Holiday::getUpcoming($earlier->copy()->addDay(), $later->copy()->subDay())
            ->unique(fn ($holiday) => $holiday->date->format('Y-m-d'))->count();

        return $gap - $closedDays <= self::MAX_GAP_DAYS;
    }

    private function notify(User $student, string $subjectCode, string $subjectName, string $message, ?int $senderId): void
    {
        $alert = ['sent_by' => $senderId, 'type' => self::TYPE, 'subject_code' => $subjectCode, 'is_read' => false];
        Notification::create($alert + ['user_id' => $student->id, 'message' => $message]);
        SidebarComposer::forgetStudentCache((int) $student->id);

        foreach ($student->parents()->get() as $parent) {
            if (!$parent->isActive() || !ParentNavigation::allowsInAppNotifications($parent)) {
                continue;
            }
            Notification::create($alert + [
                'user_id' => $parent->id,
                'related_user_id' => $student->id,
                'message' => "OSAS Warning for {$student->name} ({$subjectName}): {$message}",
            ]);
            SidebarComposer::forgetParentCache((int) $parent->id);
        }

        try {
            broadcast(new NotificationSent(userId: $student->id, message: $message, type: self::TYPE));
        } catch (\Throwable $exception) {
            Log::warning('Failed to broadcast OSAS warning notification', ['error' => $exception->getMessage(), 'student_id' => $student->id]);
        }
    }
}
