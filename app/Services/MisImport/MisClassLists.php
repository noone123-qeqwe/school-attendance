<?php

namespace App\Services\MisImport;

use App\Enums\MisImportStatus;
use App\Models\AcademicYear;
use App\Models\MisImportBatch;
use App\Models\MisImportChange;
use App\Models\MisImportRow;
use App\Models\Subject;
use App\Models\User;
use App\Services\FeatureFlagService;
use Illuminate\Support\Facades\DB;

/**
 * Keeps classes in step with their approved MIS list: a listed student joins the class as soon as
 * the account can be used, by the same matching rules as an import.
 *
 * The newest applied import of a class is its list. It only adds. A student that an admin left out
 * or took out of the class stays out.
 *
 * @phpstan-import-type StudentPlan from StudentMatcher
 * @phpstan-type ClassList array{batch: MisImportBatch, row: MisImportRow, subject: Subject}
 */
class MisClassLists
{
    private const LATER = 'mis-class-lists';

    public function __construct(
        private readonly ImportApplier $applier,
        private readonly FeatureFlagService $features,
    ) {
    }

    /** Runs once after the current request or command, however many accounts it changed. */
    public static function addLater(): void
    {
        defer(fn () => rescue(fn () => app(self::class)->addRegistered()), self::LATER, always: true);
    }

    /** @return int How many students joined a class */
    public function addRegistered(): int
    {
        $lists = $this->features->enabled('feature.mis_import') ? $this->current() : [];
        if ($lists === []) {
            return 0;
        }

        $matcher = new StudentMatcher();
        $added = 0;
        foreach ($lists as $list) {
            $ready = [];
            foreach ($this->notInClass($list, $matcher) as $student) {
                if ($student['user'] !== null) {
                    $ready[] = (int) $student['user']->id;
                }
            }
            // One class that fails must not keep the students of the others waiting.
            $added += $ready === [] ? 0 : (int) rescue(fn (): int => $this->applier->addListed($list['batch'], $list['subject'], $ready), 0);
        }

        return $added;
    }

    /**
     * Who is on the MIS list of a class but not in it.
     *
     * @return array{batch: MisImportBatch, students: list<StudentPlan>}|null Null when the class has no MIS list
     */
    public function waiting(Subject $subject): ?array
    {
        $list = $subject->isFromMis() ? ($this->current($subject)[$subject->id] ?? null) : null;

        return $list === null ? null : ['batch' => $list['batch'], 'students' => $this->notInClass($list, new StudentMatcher())];
    }

    /** Remembers that an admin took a student out of the class, or put the student back. */
    public function setLeftOut(Subject $subject, User $student, bool $leftOut, User $by): void
    {
        $list = $subject->isFromMis() ? ($this->current($subject)[$subject->id] ?? null) : null;
        if ($list === null) {
            return;
        }
        $rows = $this->studentRows($list)->each(function (MisImportRow $row): void {
            // Matched without an earlier "left out", which would hide whose row it is.
            $row->choice = array_diff_key($row->choice ?? [], ['skip' => true]) ?: null;
        });
        foreach ((new StudentMatcher())->match($rows) as $match) {
            $sameNumber = $student->student_number !== null && $match['row']->display('student_number') === $student->student_number;
            if ($match['user']?->id === $student->id || ($match['user'] === null && $sameNumber)) {
                $choice = $leftOut ? ['skip' => true] + ($match['row']->choice ?? []) : $match['row']->choice;
                $match['row']->update(['choice' => $choice, 'chosen_by' => $by->id]);
            }
        }
    }

    /**
     * The list in force of each MIS class whose term is not over.
     *
     * @return array<int, ClassList> By class id
     */
    private function current(?Subject $only = null): array
    {
        $terms = AcademicYear::whereDate('end_date', '>=', now('Asia/Manila')->toDateString())->get();
        $subjects = Subject::whereNotNull('mis_section_no')->whereIn('academic_year_id', $terms->modelKeys())
            ->when($only !== null, fn ($query) => $query->whereKey($only?->id))->get()
            ->keyBy(fn (Subject $subject): string => "{$subject->academic_year_id}:{$subject->mis_section_no}");
        if ($subjects->isEmpty()) {
            return [];
        }

        $lists = [];
        $batches = MisImportBatch::where('status', MisImportStatus::Applied)->with('classRows')
            ->orderByDesc('applied_at')->orderByDesc('id')->get();
        foreach ($batches as $batch) {
            foreach ($batch->classRows as $row) {
                $term = $row->value('term');
                $term = is_array($term) ? ImportPlanner::findTerm($terms, $term) : null;
                $subject = $term === null ? null : $subjects->get("{$term->id}:" . trim((string) $row->value('section')));
                if ($subject !== null) {
                    $lists[$subject->id] ??= ['batch' => $batch, 'row' => $row, 'subject' => $subject];
                }
            }
        }

        return $lists;
    }

    /**
     * @param ClassList $list
     * @return \Illuminate\Database\Eloquent\Collection<int, MisImportRow>
     */
    private function studentRows(array $list): \Illuminate\Database\Eloquent\Collection
    {
        return $list['batch']->rows()->where('kind', MisImportRow::KIND_STUDENT)->where('group_no', $list['row']->group_no)
            ->orderBy('row_no')->orderBy('id')->get();
    }

    /**
     * @param ClassList $list
     * @return list<StudentPlan>
     */
    private function notInClass(array $list, StudentMatcher $matcher): array
    {
        $inClass = DB::table('enrollments')->where('subject_id', $list['subject']->id)->pluck('user_id')->flip();
        // Added by this import and no longer in the class: someone took the student out.
        $takenOut = $list['batch']->changes()->where('subject_id', $list['subject']->id)->where('kind', MisImportChange::STUDENT)
            ->where('action', 'added')->pluck('user_id')->flip();

        $waiting = [];
        foreach ($matcher->match($this->studentRows($list)) as $student) {
            $id = $student['user']?->id;
            if ($id !== null && $inClass->has($id)) {
                continue;
            }
            if ($id !== null && $takenOut->has($id)) {
                $student = ['state' => StudentMatcher::SKIPPED, 'user' => null, 'message' => 'Taken out of the class by an admin.'] + $student;
            }
            $waiting[] = $student;
        }

        return $waiting;
    }
}
