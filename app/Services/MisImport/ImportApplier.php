<?php

namespace App\Services\MisImport;

use App\Enums\MisImportStatus;
use App\Exceptions\MisFileRejected;
use App\Models\AttendanceSession;
use App\Models\ClassSchedule;
use App\Models\ClassStudentAssistant;
use App\Models\MisAlias;
use App\Models\MisImportBatch;
use App\Models\MisImportChange;
use App\Models\Notification;
use App\Models\Subject;
use App\Models\User;
use App\Services\AnalyticsService;
use App\Services\ClassScheduleLock;
use App\Services\StudentAssistantAssignmentService;
use App\Services\StudentScheduleService;
use App\View\Composers\SidebarComposer;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Writes an approved import to the live classes, and undoes it. Each runs completely or not at all.
 *
 * Every changed record is saved with its values before and after. Undo restores a record only while it
 * still holds the imported values. Attendance, sessions and warnings are never touched.
 *
 * @phpstan-import-type ClassPlan from ImportPlanner
 * @phpstan-import-type Slot from ImportPlanner
 */
class ImportApplier
{
    /** The type of the message to a student who joined a class. */
    public const NOTICE = 'class_added';

    /** @var array<string, array<int, true>> Accounts and classes whose saved pages must be refreshed */
    private array $touched = [];

    public function __construct(
        private readonly ImportPlanner $planner,
        private readonly StudentAssistantAssignmentService $assistants,
    ) {
    }

    /** @param string $approvedHash The plan the admin saw and approved */
    public function apply(MisImportBatch $batch, string $approvedHash, User $by): void
    {
        $this->touched = [];
        DB::transaction(function () use ($batch, $approvedHash, $by): void {
            ClassScheduleLock::acquire();
            $locked = $this->lock($batch, MisImportStatus::Applied);
            $plan = $this->planner->plan($locked, lock: true);
            if (!hash_equals($plan['hash'], $approvedHash)) {
                throw new MisFileRejected('Something changed after you opened this page. Check the plan again before you apply it.');
            }
            if ($plan['blocked']) {
                throw new MisFileRejected('Some decisions are still open. Nothing was changed.');
            }

            foreach ($plan['classes'] as $class) {
                $this->applyClass($locked, $class, $by);
            }
            $locked->update(['status' => MisImportStatus::Applied, 'applied_by' => $by->id, 'applied_at' => now()]);
        }, 3);
        $this->refreshPages();
        $batch->refresh();
    }

    /**
     * Adds students whose account became ready after their list was applied. Part of that import, so its undo takes them out again.
     *
     * @param list<int> $userIds
     * @return int How many joined
     */
    public function addListed(MisImportBatch $batch, Subject $subject, array $userIds): int
    {
        $this->touched = [];
        $added = DB::transaction(function () use ($batch, $subject, $userIds): int {
            $locked = MisImportBatch::whereKey($batch->id)->lockForUpdate()->first();
            $class = Subject::whereKey($subject->id)->lockForUpdate()->first();
            if ($locked?->status !== MisImportStatus::Applied || $class === null) {
                return 0;
            }

            $added = [];
            foreach (User::whereIn('id', $userIds)->orderBy('id')->get() as $student) {
                $now = now()->toDateTimeString();
                if (StudentMatcher::problem($student) !== null || DB::table('enrollments')->insertOrIgnore([
                    'subject_id' => $class->id, 'user_id' => $student->id, 'created_at' => $now, 'updated_at' => $now,
                ]) === 0) {
                    continue;
                }
                $this->journal($locked, $class, MisImportChange::STUDENT, 'added', null, ['created_at' => $now], (int) $student->id);
                activity('academic')->causedByAnonymous()->performedOn($class)
                    ->withProperties(['student_id' => $student->id, 'import' => $locked->id])
                    ->log("Added student {$student->name} to {$class->code} from its MIS class list");
                $added[] = (int) $student->id;
            }
            $this->tellStudents($class, $added);
            $this->touch('subject', $class->id);
            $this->touch('teacher', $class->instructor_id);

            return count($added);
        }, 3);
        $this->refreshPages();

        return $added;
    }

    public function undo(MisImportBatch $batch, User $by): void
    {
        $this->touched = [];
        DB::transaction(function () use ($batch, $by): void {
            ClassScheduleLock::acquire();
            $locked = $this->lock($batch, MisImportStatus::RolledBack);
            $changes = $locked->changes()->orderBy('id')->get()->groupBy('subject_id');
            $subjects = Subject::withTrashed()->whereIn('id', $changes->keys())->orderBy('id')->lockForUpdate()->get()->keyBy('id');

            // Per class: students can still join one class of this import after another class got a newer list.
            foreach ($changes as $subjectId => $list) {
                $newer = MisImportChange::where('subject_id', $subjectId)->where('id', '>', (int) $list->max('id'))
                    ->whereHas('batch', fn ($query) => $query->where('status', MisImportStatus::Applied))->min('batch_id');
                if ($newer !== null) {
                    throw new MisFileRejected("Import #{$newer} changed the same class later. Undo that one first.");
                }
            }
            $open = AttendanceSession::whereIn('subject_code', $subjects->pluck('code'))->where('active', true)->value('subject_code');
            if ($open !== null) {
                throw new MisFileRejected("Attendance is open in {$open}. Close it first.");
            }

            $notes = [];
            foreach ($changes as $subjectId => $list) {
                $subject = $subjects->get($subjectId);
                if ($subject !== null) {
                    array_push($notes, ...$this->undoClass($locked, $subject, $list->all(), $by));
                }
            }
            $locked->update(['status' => MisImportStatus::RolledBack, 'undone_by' => $by->id, 'undone_at' => now(), 'undo_notes' => $notes]);
        }, 3);
        $this->refreshPages();
        $batch->refresh();
    }

    private function lock(MisImportBatch $batch, MisImportStatus $next): MisImportBatch
    {
        $locked = MisImportBatch::whereKey($batch->id)->lockForUpdate()->firstOrFail();
        if (!$locked->status->canBecome($next)) {
            throw new MisFileRejected("This is not possible while the import is \"{$locked->status->label()}\".");
        }

        return $locked;
    }

    /** @param ClassPlan $class */
    private function applyClass(MisImportBatch $batch, array $class, User $by): void
    {
        $subject = $class['subject'];
        $this->touch('teacher', $subject?->instructor_id);
        $after = $class['after'];
        $before = [];
        if ($subject === null) {
            $subject = Subject::create($after);
            $action = 'created';
        } else {
            $after = array_filter($after, fn (mixed $value, string $field): bool => !$this->same($value, $class['before'][$field]), ARRAY_FILTER_USE_BOTH);
            $before = array_intersect_key($class['before'], $after);
            $action = 'updated';
            if ($subject->trashed()) {
                $before['deleted_at'] = $subject->getRawOriginal('deleted_at');
                $subject->restore();
                $action = 'restored';
            }
            $subject->update($after);
        }
        $this->touch('teacher', $subject->instructor_id);
        $this->touch('subject', $subject->id);
        if ($action !== 'updated' || $after !== []) {
            $this->journal($batch, $subject, MisImportChange::CLASS_RECORD, $action, $before, $after);
        }

        if ($class['slots'] !== $class['slots_before']) {
            $this->replaceSlots($subject, $class['slots']);
            $this->journal($batch, $subject, MisImportChange::SCHEDULE, 'updated', $class['slots_before'], $class['slots']);
        }

        foreach ($class['enroll'] as $userId) {
            $now = now()->toDateTimeString();
            DB::table('enrollments')->insert(['subject_id' => $subject->id, 'user_id' => $userId, 'created_at' => $now, 'updated_at' => $now]);
            $this->journal($batch, $subject, MisImportChange::STUDENT, 'added', null, ['created_at' => $now], $userId);
        }
        $this->tellStudents($subject, $class['enroll']);
        foreach ($class['remove'] as $userId) {
            $old = DB::table('enrollments')->where('subject_id', $subject->id)->where('user_id', $userId)->first();
            DB::table('enrollments')->where('subject_id', $subject->id)->where('user_id', $userId)->delete();
            $wasAssistant = $this->revokeAssistant($subject, $userId, $by);
            $this->journal($batch, $subject, MisImportChange::STUDENT, 'removed',
                ['created_at' => $old?->created_at, 'updated_at' => $old?->updated_at], ['assistant' => $wasAssistant], $userId);
        }

        foreach ($class['students'] as $student) {
            $number = (string) ($student['row']->fields['student_number']['value'] ?? '');
            if ($student['user'] !== null && $number !== '' && $student['state'] !== StudentMatcher::MATCHED) {
                $name = (string) ($student['row']->fields['student_name']['value'] ?? '');
                MisAlias::updateOrCreate(['type' => MisAlias::STUDENT, 'alias_key' => MisNames::studentKey($number, $name)],
                    ['printed' => mb_substr("{$number} {$name}", 0, 255), 'user_id' => $student['user']->id, 'created_by' => $by->id]);
            }
        }
    }

    /**
     * @param array<int, MisImportChange> $changes All changes of one import to one class
     * @return list<string> What was left as it is
     */
    private function undoClass(MisImportBatch $batch, Subject $subject, array $changes, User $by): array
    {
        $notes = [];
        $class = null;
        $schedule = null;
        $removed = [];
        $this->touch('teacher', $subject->instructor_id);
        $this->touch('subject', $subject->id);

        foreach ($changes as $change) {
            if ($change->kind === MisImportChange::CLASS_RECORD) {
                $class = $change;
            } elseif ($change->kind === MisImportChange::SCHEDULE) {
                $schedule = $change;
            } elseif ($change->action === 'added') {
                $query = DB::table('enrollments')->where('subject_id', $subject->id)->where('user_id', $change->user_id);
                if ($query->value('created_at') === null) {
                    continue; // Someone already took the student out.
                }
                if ((clone $query)->where('created_at', $change->after['created_at'] ?? null)->delete() === 0) {
                    $notes[] = "{$change->user->name} was taken out and added again to {$subject->code}, so the student stays.";
                    continue;
                }
                $removed[] = (int) $change->user_id;
                $this->touch('student', $change->user_id);
            } else {
                $restored = DB::table('enrollments')->insertOrIgnore([
                    'subject_id' => $subject->id, 'user_id' => $change->user_id,
                    'created_at' => $change->before['created_at'] ?? null, 'updated_at' => $change->before['updated_at'] ?? null,
                ]);
                $this->touch('student', $change->user_id);
                if ($restored === 0) {
                    $notes[] = "{$change->user->name} was already added back to {$subject->code}.";
                }
                if (($change->after['assistant'] ?? false) === true) {
                    $notes[] = "{$change->user->name} was a student assistant in {$subject->code}. The teacher has to choose the assistant again.";
                }
            }
        }

        // A student who has not read it yet should not look for a class that is gone.
        Notification::whereIn('user_id', $removed)->where('type', self::NOTICE)->where('subject_code', $subject->code)->where('is_read', false)->delete();

        $scheduleSame = $schedule === null || $this->slotList($schedule->after ?? []) === $this->slotList(ImportPlanner::slots($subject));
        if ($class !== null && $class->action !== 'updated') {
            $attributesSame = array_filter($class->after ?? [], fn (mixed $value, string $field): bool => !$this->same($value, $subject->getAttribute($field)), ARRAY_FILTER_USE_BOTH) === [];
            $newStudents = DB::table('enrollments')->where('subject_id', $subject->id)
                ->when($class->action === 'restored', fn ($query) => $query->where('created_at', '>=', $batch->applied_at))->exists();
            $hasBlock = ClassSchedule::where('subject_id', $subject->id)->exists();
            foreach ($removed as $userId) {
                $this->revokeAssistant($subject, $userId, $by);
            }
            if ($subject->trashed()) {
                return $notes;
            }
            if (!$scheduleSame || !$attributesSame || $newStudents || $hasBlock) {
                $notes[] = "{$subject->code} was changed after the import, so the class stays.";

                return $notes;
            }
            if ($schedule !== null) {
                $this->replaceSlots($subject, $schedule->before ?? []);
            }
            $deletedAt = $class->before['deleted_at'] ?? null;
            $subject->fill(array_diff_key($class->before ?? [], ['deleted_at' => true]));
            $subject->save();
            $subject->delete();
            if ($deletedAt !== null) {
                Subject::withTrashed()->whereKey($subject->id)->update(['deleted_at' => $deletedAt]);
            }

            return $notes;
        }

        if ($class !== null) {
            $restore = [];
            foreach ($class->after ?? [] as $field => $value) {
                if ($this->same($value, $subject->getAttribute($field))) {
                    $restore[$field] = $class->before[$field] ?? null;
                } else {
                    $notes[] = "The {$this->fieldName($field)} of {$subject->code} was changed after the import, so it stays.";
                }
            }
            $subject->update($restore);
            $this->touch('teacher', $subject->instructor_id);
        }
        if ($schedule !== null && $scheduleSame) {
            $this->replaceSlots($subject, $schedule->before ?? []);
        } elseif ($schedule !== null) {
            $notes[] = "The schedule of {$subject->code} was changed after the import, so it stays.";
        }
        foreach ($removed as $userId) {
            $this->revokeAssistant($subject, $userId, $by);
        }

        return $notes;
    }

    /**
     * MySQL does not keep the order of JSON keys, so slots are compared as plain lists.
     *
     * @param array<array-key, mixed> $slots
     * @return list<list<string>>
     */
    private function slotList(array $slots): array
    {
        return array_values(array_map(fn (array $slot): array => [
            (string) $slot['day'], (string) $slot['start_time'], (string) $slot['end_time'], (string) $slot['room'],
        ], $slots));
    }

    /** @param array<array-key, mixed> $slots */
    private function replaceSlots(Subject $subject, array $slots): void
    {
        $subject->schedules()->delete();
        foreach ($slots as $slot) {
            $subject->schedules()->create($slot);
        }
    }

    /**
     * Tells students that they joined a class and where to see it. Those who turned notifications off get none.
     *
     * @param list<int> $userIds
     */
    private function tellStudents(Subject $subject, array $userIds): void
    {
        $term = $subject->academicYear()->first();
        $where = match (true) {
            $term !== null && !$term->is_current => "You will see it under Classes & Schedule when {$term->semester_label} {$term->name} starts.",
            $subject->schedules()->doesntExist() => 'The day and time are not set yet.',
            default => 'See the day, time, room and teacher under Classes & Schedule.',
        };
        foreach (User::whereIn('id', $userIds)->get(['id', 'notification_preferences']) as $student) {
            $prefs = is_array($student->notification_preferences) ? $student->notification_preferences : [];
            if (($prefs['push_notifications'] ?? $prefs['in_app'] ?? $prefs['push'] ?? true) === false) {
                continue;
            }
            Notification::create([
                'user_id' => $student->id, 'type' => self::NOTICE, 'subject_code' => $subject->code, 'is_read' => false,
                'message' => "You were added to {$subject->code}, {$subject->name}. {$where}",
            ]);
        }
    }

    /** Ends the assistant role of a student who is no longer in the class. */
    private function revokeAssistant(Subject $subject, int $userId, User $by): bool
    {
        $this->touch('student', $userId);
        $student = User::withTrashed()->find($userId);
        if ($student === null || $subject->trashed() || $subject->hasStudent($student)) {
            return false;
        }

        $active = ClassStudentAssistant::where('subject_id', $subject->id)->where('student_id', $userId)
            ->whereNotNull('active_slot')->whereNull('revoked_at')->get();
        foreach ($active as $assignment) {
            $this->assistants->revokeForStudentLifecycle($subject, $by, $assignment, 'unenrolled');
        }

        return $active->isNotEmpty();
    }

    /**
     * @param array<array-key, mixed>|null $before
     * @param array<array-key, mixed>|null $after
     */
    private function journal(MisImportBatch $batch, Subject $subject, string $kind, string $action, ?array $before, ?array $after, ?int $userId = null): void
    {
        $this->touch('student', $userId);
        MisImportChange::create([
            'batch_id' => $batch->id, 'subject_id' => $subject->id, 'user_id' => $userId,
            'kind' => $kind, 'action' => $action, 'before' => $before, 'after' => $after,
        ]);
    }

    private function same(mixed $a, mixed $b): bool
    {
        return (string) $a === (string) $b;
    }

    private function fieldName(string $field): string
    {
        return [
            'name' => 'title', 'instructor' => 'teacher name', 'instructor_id' => 'teacher', 'year_level' => 'year level',
            'academic_year_id' => 'term', 'mis_section_no' => 'MIS section number', 'mis_subject_code' => 'MIS subject code',
        ][$field] ?? $field;
    }

    private function touch(string $type, mixed $id): void
    {
        if ($id !== null) {
            $this->touched[$type][(int) $id] = true;
        }
    }

    private function refreshPages(): void
    {
        foreach (array_keys($this->touched['subject'] ?? []) as $id) {
            Cache::forget("subject_roster_count:{$id}");
        }
        foreach (array_keys($this->touched['student'] ?? []) as $id) {
            Cache::forget("student:assistant_codes:{$id}");
            SidebarComposer::forgetStudentCache($id);
        }
        User::withTrashed()->whereIn('id', array_keys($this->touched['student'] ?? []))
            ->get(['id', 'year_level', 'semester', 'course', 'section'])->each(fn (User $student) => StudentScheduleService::forget($student));
        foreach (array_keys($this->touched['teacher'] ?? []) as $id) {
            SidebarComposer::forgetTeacherCache($id);
            AnalyticsService::forgetTeacherDashboardCache($id);
        }
        AnalyticsService::forgetAdminDashboardCache();
    }
}
