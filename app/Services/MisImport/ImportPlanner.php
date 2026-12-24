<?php

namespace App\Services\MisImport;

use App\Models\AcademicYear;
use App\Models\ClassSchedule;
use App\Models\MisAlias;
use App\Models\MisImportBatch;
use App\Models\MisImportRow;
use App\Models\Schedule;
use App\Models\Subject;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Works out what an import would change. It only reads.
 *
 * "blocks" must be settled by an admin before the import can be applied. "warnings" only inform.
 * The hash covers everything that would be written and the live values it is based on, so an
 * approval counts only for exactly the plan that was shown.
 *
 * @phpstan-import-type StudentPlan from StudentMatcher
 * @phpstan-type Slot array{day: string, start_time: string, end_time: string, room: string|null}
 * @phpstan-type ClassPlan array{row: MisImportRow, action: string, subject: Subject|null, term: AcademicYear|null, code: string,
 *     before: array<string, mixed>, after: array<string, mixed>, slots_before: list<Slot>, slots: list<Slot>,
 *     teacher: User|null, teacher_name: string, teacher_hints: list<int>, students: array<int, StudentPlan>,
 *     enroll: list<int>, enrolled: int, missing: list<User>, remove: list<int>, duplicates: list<Subject>, overlaps: list<string>,
 *     blocks: list<string>, warnings: list<string>}
 * @phpstan-type Plan array{classes: array<int, ClassPlan>, blocked: bool, hash: string}
 */
class ImportPlanner
{
    /**
     * @param bool $lock Holds the classes until the transaction ends, so nothing changes between checking and writing
     * @return Plan
     */
    public function plan(MisImportBatch $batch, bool $lock = false): array
    {
        $rows = $batch->rows()->orderBy('group_no')->orderBy('row_no')->orderBy('id')->get();
        $students = $rows->where('kind', MisImportRow::KIND_STUDENT)->groupBy('group_no');
        $matcher = new StudentMatcher();
        $teachers = self::activeTeachers();

        $classes = [];
        $seen = [];
        foreach ($rows->where('kind', MisImportRow::KIND_CLASS) as $row) {
            $class = $this->planClass($row, $matcher->match($students->get($row->group_no, [])), $teachers, $lock);
            $key = $class['subject'] !== null ? "id:{$class['subject']->id}" : "{$class['term']?->id}:{$class['after']['mis_section_no']}";
            if (isset($seen[$key])) {
                $class['blocks'][] = "The same class is also in the sheet \"{$seen[$key]}\".";
            }
            $seen[$key] = $row->sheet;
            $classes[$row->group_no] = $class;
        }
        $this->checkOverlaps($classes);

        return [
            'classes' => $classes,
            'blocked' => $classes === [] || array_filter(array_column($classes, 'blocks')) !== [],
            'hash' => $this->hash($classes),
        ];
    }

    /** @return Collection<int, User> */
    public static function activeTeachers(): Collection
    {
        return User::where('role', 'teacher')->where(fn ($query) => $query->whereNull('is_active')->orWhere('is_active', true))
            ->orderBy('name')->get(['id', 'name', 'role', 'is_active', 'deleted_at']);
    }

    /**
     * @param Collection<int, AcademicYear> $terms
     * @param array<array-key, mixed> $value The semester and school year from a file
     */
    public static function findTerm(Collection $terms, array $value): ?AcademicYear
    {
        $digits = (string) preg_replace('/\D/', '', (string) $value['school_year']);

        return $terms->first(fn (AcademicYear $term): bool => (int) $term->semester === (int) $value['semester']
            && preg_replace('/\D/', '', $term->name) === $digits);
    }

    /**
     * Teachers whose name looks like the printed one. A hint for the admin, never an assignment.
     *
     * @param Collection<int, User> $teachers
     * @return list<int>
     */
    public static function teacherHints(string $printed, Collection $teachers): array
    {
        return $teachers->filter(fn (User $teacher): bool => MisNames::looksLikeTeacher($printed, (string) $teacher->name))
            ->map(fn (User $teacher): int => (int) $teacher->id)->values()->all();
    }

    /**
     * @param array<int, StudentPlan> $students
     * @param Collection<int, User> $teachers
     * @return ClassPlan
     */
    private function planClass(MisImportRow $row, array $students, Collection $teachers, bool $lock): array
    {
        $blocks = [];
        $warnings = [];
        $value = $row->value(...);
        $section = trim((string) $value('section'));
        $misCode = strtoupper(trim((string) $value('subject_code')));
        $title = trim((string) $value('title'));

        $term = $this->term($value('term'), $blocks, $warnings);
        foreach (['Section number' => [$section, 20], 'Subject code' => [$misCode, 25], 'Subject title' => [$title, 255]] as $label => [$text, $limit]) {
            if (mb_strlen($text) > $limit) {
                $blocks[] = "{$label} is longer than {$limit} characters.";
            } elseif ($text === '' && $label !== 'Subject title') {
                $blocks[] = "{$label} is missing.";
            }
        }

        [$subject, $action, $duplicates] = $this->findClass($row, $term, $section, $misCode, $title, $lock, $blocks);
        $live = $subject !== null && !$subject->trashed() ? $subject : null;
        if ($title === '' && $subject === null) {
            $blocks[] = 'Subject title is missing.';
        }

        [$teacher, $teacherName, $hints] = $this->teacher($row, $value('teacher'), $teachers, $blocks);
        $slotsBefore = $subject !== null ? self::slots($subject) : [];
        $slots = $this->meetings($row, $value, $blocks, $warnings);
        if ($slots === [] && $slotsBefore !== []) {
            $slots = $slotsBefore;
            $warnings[] = 'The file has no meeting times, so the current schedule stays.';
        }

        $after = [
            'code' => $subject->code ?? $this->newCode($misCode, $section, $term, $blocks),
            'name' => $title !== '' ? $title : (string) $subject?->name,
            'section' => $section,
            'semester' => $term?->semester,
            'academic_year_id' => $term?->id,
            'year_level' => $this->yearLevel($row, $students, $subject, $blocks),
            'mis_section_no' => $section,
            'mis_subject_code' => $misCode,
        ];
        if ($teacher !== null) {
            $after += ['instructor_id' => $teacher->id, 'instructor' => $teacher->name];
        }
        $before = $subject === null ? [] : array_map(
            fn (string $field): mixed => $subject->getAttribute($field),
            array_combine(array_keys($after), array_keys($after)),
        );

        $class = [
            'row' => $row, 'action' => $action, 'subject' => $subject, 'term' => $term, 'code' => $after['code'],
            'before' => $before, 'after' => $after, 'slots_before' => $slotsBefore, 'slots' => $slots,
            'teacher' => $teacher, 'teacher_name' => $teacherName, 'teacher_hints' => $hints, 'students' => $students,
            'duplicates' => $duplicates, 'overlaps' => [], 'blocks' => $blocks, 'warnings' => $warnings,
        ] + $this->roster($row, $subject, $students);

        if ($action === 'restore') {
            $class['warnings'][] = "{$subject?->code} was deleted before. Applying this import brings it back.";
        }
        if ($live !== null && $action === 'link') {
            $this->warnAboutProfileStudents($live, $class);
        }
        $this->warnAboutToday($class);

        return $class;
    }

    /**
     * @param list<string> $blocks
     * @param list<string> $warnings
     */
    private function term(mixed $value, array &$blocks, array &$warnings): ?AcademicYear
    {
        if (!is_array($value)) {
            $blocks[] = 'The semester and school year are missing.';

            return null;
        }

        $term = self::findTerm(AcademicYear::where('semester', $value['semester'])->get(), $value);
        if ($term === null) {
            $name = [1 => '1st Semester', 2 => '2nd Semester', 3 => 'Summer Term'][$value['semester']] ?? '';
            $blocks[] = "{$name} {$value['school_year']} is not in the system. Add it under Academic terms first.";
        } elseif (!$term->is_current) {
            $warnings[] = 'This list is not for the current term. The class runs only while its term is the current one.';
        }

        return $term;
    }

    /**
     * @param list<string> $blocks
     * @return array{Subject|null, string, list<Subject>} The class, the action and classes that may be the same
     */
    private function findClass(MisImportRow $row, ?AcademicYear $term, string $section, string $misCode, string $title, bool $lock, array &$blocks): array
    {
        if ($term === null || $section === '') {
            return [null, 'new', []];
        }

        // A deleted class keeps its section number, so it is brought back instead of made again.
        $subject = Subject::withTrashed()->where('academic_year_id', $term->id)->where('mis_section_no', $section)
            ->when($lock, fn ($query) => $query->lockForUpdate())->first();
        if ($subject !== null) {
            if ($misCode !== '' && MisValues::key((string) $subject->mis_subject_code) !== MisValues::key($misCode)) {
                $blocks[] = "Section {$section} already belongs to {$subject->mis_subject_code} this term, but the file says {$misCode}. Check the section number.";
            }

            return [$subject, $subject->trashed() ? 'restore' : 'update', []];
        }

        $codes = [MisValues::key($misCode), MisValues::key($misCode . $section)];
        $duplicates = self::manualClasses($term)
            ->when($lock, fn ($query) => $query->lockForUpdate())->get()
            ->filter(fn (Subject $other): bool => in_array(MisValues::key($other->code), $codes, true)
                || ($title !== '' && MisValues::key($other->name) === MisValues::key($title)))
            ->values()->all();
        $link = $row->choice['link'] ?? null;
        if (is_int($link)) {
            $linked = self::linkable($term)->when($lock, fn ($query) => $query->lockForUpdate())->find($link);
            if ($linked !== null) {
                return [$linked, 'link', $duplicates];
            }
            $blocks[] = 'The class chosen for this list can no longer be used. Choose again.';
        } elseif ($duplicates !== [] && $link !== 'new') {
            $blocks[] = 'A class entered by hand may be the same class. Link it or keep both.';
        }

        return [null, 'new', $duplicates];
    }

    /** @return Builder<Subject> Classes of this term that were entered by hand */
    private static function manualClasses(AcademicYear $term): Builder
    {
        return Subject::query()->whereNull('mis_section_no')->where('semester', $term->semester)
            ->where(fn ($query) => $query->whereNull('academic_year_id')->orWhere('academic_year_id', $term->id))
            ->orderBy('id');
    }

    /**
     * Those that an MIS class may take over. A class scheduled for a student block takes its students
     * from that block, so it cannot also follow an MIS list.
     *
     * @return Builder<Subject>
     */
    public static function linkable(AcademicYear $term): Builder
    {
        return self::manualClasses($term)->whereNotIn('id', ClassSchedule::query()->select('subject_id'));
    }

    /**
     * @param Collection<int, User> $teachers
     * @param list<string> $blocks
     * @return array{User|null, string, list<int>}
     */
    private function teacher(MisImportRow $row, mixed $printed, Collection $teachers, array &$blocks): array
    {
        $name = MisNames::teacher($printed);
        $choice = $row->choice['teacher'] ?? null;
        $hints = $name === '' ? [] : self::teacherHints($name, $teachers);
        if ($choice === 'none') {
            return [null, $name, $hints];
        }

        $problem = $name === '' ? 'The file names no teacher. Choose one, or choose "No teacher from this file".' : "\"{$name}\" is not linked to a teacher account yet.";
        $id = is_int($choice) ? $choice : null;
        if ($id === null && $name !== '') {
            $link = MisAlias::where('type', MisAlias::TEACHER)->where('alias_key', MisNames::teacherKey($name))->first();
            if ($link !== null && array_diff($hints, $link->known_user_ids ?? [], [$link->user_id]) !== []) {
                $problem = "\"{$name}\" now fits more than one teacher account. Choose the right one.";
            } elseif ($link !== null) {
                $id = $link->user_id;
            }
        }
        $teacher = $id !== null ? $teachers->firstWhere('id', $id) : null;
        if ($id !== null && $teacher === null) {
            $problem = 'The linked teacher account is no longer active. Choose another one.';
        }
        if ($teacher === null) {
            $blocks[] = $problem;
        }

        return [$teacher, $name, $hints];
    }

    /**
     * @param callable(string): mixed $value
     * @param list<string> $blocks
     * @param list<string> $warnings
     * @return list<Slot>
     */
    private function meetings(MisImportRow $row, callable $value, array &$blocks, array &$warnings): array
    {
        $slots = [];
        for ($n = 1; $n <= 9; $n++) {
            if (!isset($row->fields["time{$n}"]) && !isset($row->fields["day{$n}"])) {
                continue;
            }
            $label = $n > 1 ? " {$n}" : '';
            if ($this->isTba($row, "time{$n}") || $this->isTba($row, "day{$n}")) {
                $warnings[] = "Meeting{$label} has no time yet, so it is not added to the schedule.";
                continue;
            }
            $time = $value("time{$n}");
            $days = $value("day{$n}");
            foreach (['Time' => $time, 'Day' => $days] as $name => $part) {
                if (!is_array($part)) {
                    $blocks[] = "{$name}{$label} is missing or unclear. Type what is right, or TBA.";
                }
            }
            if (!is_array($time) || !is_array($days)) {
                continue;
            }
            $room = $this->isTba($row, "room{$n}") ? null : $value("room{$n}");
            if ($room === null) {
                $warnings[] = "Room{$label} is not known.";
            }
            foreach ($days as $day) {
                $slots[] = ['day' => $day, 'start_time' => $time[0], 'end_time' => $time[1], 'room' => $room];
            }
        }

        return $slots;
    }

    private function isTba(MisImportRow $row, string $field): bool
    {
        $text = $row->choice['fields'][$field]['text'] ?? $row->fields[$field]['raw'] ?? '';

        return in_array(MisValues::key((string) $text), ['tba', 'na'], true);
    }

    /** @param list<string> $blocks */
    private function newCode(string $misCode, string $section, ?AcademicYear $term, array &$blocks): string
    {
        // Attendance and sessions are stored by class code, so a code is never used twice, not even a deleted one.
        // It is also part of page addresses, where a slash would break the link.
        $code = preg_replace('/[^A-Z0-9 ._-]+/', '-', "{$misCode}-{$section}");
        if ($term !== null && Subject::withTrashed()->where('code', $code)->exists()) {
            preg_match_all('/\d{2}(\d{2})/', $term->name, $years);
            $code .= '-' . implode('', $years[1]) . "-{$term->semester}";
            if (Subject::withTrashed()->where('code', $code)->exists()) {
                $blocks[] = "The class code {$code} is already used by another class.";
            }
        }

        return $code;
    }

    /**
     * @param array<int, StudentPlan> $students
     * @param list<string> $blocks
     */
    private function yearLevel(MisImportRow $row, array $students, ?Subject $subject, array &$blocks): ?int
    {
        if (isset($row->choice['year_level'])) {
            return (int) $row->choice['year_level'];
        }
        $levels = array_unique(array_map(fn (array $student): mixed => $student['row']->fields['year_level']['value'] ?? null, $students));
        if (count($levels) === 1 && is_int(reset($levels))) {
            return reset($levels);
        }
        if ($subject !== null) {
            return (int) $subject->year_level;
        }
        $counts = array_count_values(array_map(fn (array $student): string => (string) ($student['row']->fields['year_level']['value'] ?? ''), $students));
        ksort($counts);
        $parts = [];
        foreach ($counts as $level => $count) {
            $parts[] = $count . ($level === '' ? ' without a year' : " in year {$level}");
        }
        $blocks[] = 'The students are not all in one year level' . ($parts === [] ? '' : ' (' . implode(', ', $parts) . ')') . '. Choose the year level of the class.';

        return null;
    }

    /**
     * @param array<int, StudentPlan> $students
     * @return array{enroll: list<int>, enrolled: int, missing: list<User>, remove: list<int>}
     */
    private function roster(MisImportRow $row, ?Subject $subject, array $students): array
    {
        $listed = [];
        $unsure = [];
        foreach ($students as $student) {
            if ($student['user'] !== null) {
                $listed[] = (int) $student['user']->id;
            }
            foreach ($student['candidates'] as $candidate) {
                $unsure[] = (int) $candidate->id;
            }
        }
        $current = $subject === null ? [] : DB::table('enrollments')->where('subject_id', $subject->id)->orderBy('user_id')
            ->pluck('user_id')->map(fn (mixed $id): int => (int) $id)->all();
        // Someone who may be in the list under a problem row is not reported as missing.
        $missing = User::withTrashed()->whereIn('id', array_diff($current, $listed, $unsure))->orderBy('name')->get();
        $remove = $missing->filter(fn (User $user): bool => in_array((int) $user->id, $row->choice['remove'] ?? [], true));

        return [
            'enroll' => array_values(array_diff($listed, $current)),
            'enrolled' => count($current),
            'missing' => $missing->values()->all(),
            'remove' => $remove->map(fn (User $user): int => (int) $user->id)->values()->all(),
        ];
    }

    /** @param ClassPlan $class */
    private function warnAboutProfileStudents(Subject $subject, array &$class): void
    {
        $kept = array_merge($class['enroll'], DB::table('enrollments')->where('subject_id', $subject->id)->pluck('user_id')->all());
        $leaving = $subject->getAllStudents()->whereNotIn('id', $kept)->pluck('name');
        if ($leaving->isNotEmpty()) {
            $class['warnings'][] = "After linking, only students in the MIS list belong to {$subject->code}. Not in the list: "
                . $leaving->take(20)->implode(', ') . ($leaving->count() > 20 ? ' and ' . ($leaving->count() - 20) . ' more' : '') . '.';
        }
    }

    /** @param ClassPlan $class */
    private function warnAboutToday(array &$class): void
    {
        $today = Carbon::now('Asia/Manila');
        $days = array_column(array_merge($class['slots'], $class['slots_before']), 'day');
        if ($class['term'] !== null && $class['term']->is_current && in_array($today->format('l'), $days, true)
            && $today->toDateString() >= $class['term']->start_date->toDateString()
            && $today->toDateString() <= $class['term']->end_date->toDateString()) {
            $class['warnings'][] = 'This class meets today. The change counts from the moment you apply it.';
        }
    }

    /**
     * Compares the schedule as it would be after this import with every other class of the term.
     *
     * @param array<int, ClassPlan> $classes
     */
    private function checkOverlaps(array &$classes): void
    {
        $planned = array_filter(array_map(fn (array $class): ?int => $class['subject']?->id, $classes));
        foreach ($classes as $group => $class) {
            $teacherId = $class['after']['instructor_id'] ?? $class['subject']?->instructor_id;
            $unchanged = $class['action'] === 'update' && $class['slots'] === $class['slots_before']
                && (int) $teacherId === (int) $class['subject']?->instructor_id;
            if ($class['term'] === null || $class['slots'] === [] || $unchanged) {
                continue;
            }

            $others = $this->liveSlots($class['term'], array_merge($planned, [(int) $class['subject']?->id]));
            foreach ($classes as $otherGroup => $other) {
                if ($otherGroup !== $group && $other['term']?->id === $class['term']->id) {
                    foreach ($other['slots'] as $slot) {
                        $others[] = $slot + ['code' => $other['code'], 'teacher_id' => $other['after']['instructor_id'] ?? $other['subject']?->instructor_id];
                    }
                }
            }

            $found = [];
            foreach ($class['slots'] as $slot) {
                foreach ($others as $other) {
                    if ($slot['day'] !== $other['day'] || $slot['start_time'] >= $other['end_time'] || $slot['end_time'] <= $other['start_time']) {
                        continue;
                    }
                    $when = "{$other['code']} on {$slot['day']}, " . date('g:i', (int) strtotime($other['start_time'])) . date(' - g:i A', (int) strtotime($other['end_time']));
                    if ($teacherId !== null && (int) $other['teacher_id'] === (int) $teacherId) {
                        $found[] = "The teacher already has {$when}.";
                    }
                    $room = MisValues::key((string) $slot['room']);
                    if ($room !== '' && $room === MisValues::key((string) $other['room'])) {
                        $found[] = "Room {$slot['room']} is already used by {$when}.";
                    }
                }
            }
            $list = ($class['row']->choice['allow_overlap'] ?? false) === true ? 'warnings' : 'blocks';
            $classes[$group][$list] = array_values(array_unique(array_merge($classes[$group][$list], $found)));
            $classes[$group]['overlaps'] = array_values(array_unique($found));
        }
    }

    /**
     * @param list<int> $except
     * @return list<array{day: string, start_time: string, end_time: string, room: string|null, code: string, teacher_id: int|null}>
     */
    private function liveSlots(AcademicYear $term, array $except): array
    {
        $sameTerm = fn ($query) => $query->whereNotIn('subjects.id', $except)->where(fn ($any) => $any
            ->where('academic_year_id', $term->id)
            ->when($term->is_current, fn ($current) => $current->orWhereNull('academic_year_id')));

        $slots = [];
        foreach (ClassSchedule::with('subject')->whereHas('subject', $sameTerm)->whereHas('section')->get() as $slot) {
            $slots[] = ['day' => $slot->day_of_week, 'start_time' => substr((string) $slot->start_time, 0, 5), 'end_time' => substr((string) $slot->end_time, 0, 5),
                'room' => $slot->room, 'code' => (string) $slot->subject?->code, 'teacher_id' => $slot->teacher_id];
        }
        $noBlock = Schedule::with('subject')->whereHas('subject', $sameTerm)
            ->whereNotIn('subject_id', ClassSchedule::query()->select('subject_id'))->get();
        foreach ($noBlock as $slot) {
            $slots[] = ['day' => $slot->day, 'start_time' => substr((string) $slot->start_time, 0, 5), 'end_time' => substr((string) $slot->end_time, 0, 5),
                'room' => $slot->room, 'code' => (string) $slot->subject?->code, 'teacher_id' => $slot->subject?->instructor_id];
        }

        return $slots;
    }

    /** @return list<Slot> The live meeting times of a class, written the same way on every database */
    public static function slots(Subject $subject): array
    {
        return $subject->schedules()->orderBy('id')->get()->map(fn (Schedule $slot): array => [
            'day' => $slot->day,
            'start_time' => substr((string) $slot->start_time, 0, 5),
            'end_time' => substr((string) $slot->end_time, 0, 5),
            'room' => $slot->room,
        ])->values()->all();
    }

    /** @param array<int, ClassPlan> $classes */
    private function hash(array $classes): string
    {
        $data = [];
        foreach ($classes as $group => $class) {
            $data[$group] = [
                $class['action'], $class['subject']?->id, $class['before'], $class['after'], $class['slots_before'], $class['slots'],
                $class['enroll'], $class['enrolled'], $class['remove'], array_map(fn (User $user): int => (int) $user->id, $class['missing']),
                array_map(fn (array $student): array => [$student['state'], $student['user']?->id], $class['students']), $class['blocks'],
                // Also when they were accepted, so a new double booking is always seen first.
                $class['overlaps'],
            ];
        }

        return hash('sha256', json_encode($data, JSON_THROW_ON_ERROR));
    }
}
