<?php

namespace App\Services\MisImport;

use App\Enums\MisImportStatus;
use App\Exceptions\MisFileRejected;
use App\Models\MisAlias;
use App\Models\MisImportBatch;
use App\Models\MisImportRow;
use App\Models\User;
use App\Rules\ValidStudentId;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Saves what an admin decided about an import. The text from the file stays as it was read,
 * beside the decision. Only fields that are sent are changed, and an empty one goes back to automatic.
 */
class ImportChoices
{
    /** @var array<string, string> */
    private array $errors = [];

    public function __construct(private readonly ImportPlanner $planner)
    {
    }

    /**
     * @param array<array-key, mixed> $classes By row id
     * @param array<array-key, mixed> $students By row id
     */
    public function save(MisImportBatch $batch, array $classes, array $students, User $by): void
    {
        $this->errors = [];
        DB::transaction(function () use ($batch, $classes, $students, $by): void {
            $locked = MisImportBatch::whereKey($batch->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== MisImportStatus::NeedsReview) {
                throw new MisFileRejected("This is not possible while the import is \"{$locked->status->label()}\".");
            }

            $rows = $locked->rows()->whereIn('id', array_merge(array_keys($classes), array_keys($students)))->get()->keyBy('id');
            $teachers = ImportPlanner::activeTeachers();
            foreach ($classes as $id => $input) {
                $row = $rows->get($id);
                if ($row?->kind === MisImportRow::KIND_CLASS && is_array($input)) {
                    $this->update($row, $this->classChoice($row, $input), $by);
                    $this->linkTeacher($row, $teachers, $by);
                }
            }
            foreach ($students as $id => $input) {
                $row = $rows->get($id);
                if ($row?->kind === MisImportRow::KIND_STUDENT && is_array($input)) {
                    $this->update($row, $this->studentChoice($row, $input), $by);
                }
            }
            // A class to link to and a teacher must still be possible with the corrected term and code.
            foreach ($this->planner->plan($locked)['classes'] as $class) {
                $row = $class['row'];
                if (isset($classes[$row->id]['link']) && is_int($row->choice['link'] ?? null) && $class['action'] !== 'link') {
                    $this->errors["classes.{$row->id}.link"] = 'This class cannot be linked. It has a block schedule, belongs to another term, or already comes from MIS.';
                }
            }
            if ($this->errors !== []) {
                throw ValidationException::withMessages($this->errors);
            }
        });
    }

    /** @param array<string, mixed>|null $choice */
    private function update(MisImportRow $row, ?array $choice, User $by): void
    {
        if ($choice != $row->choice) {
            $row->update(['choice' => $choice ?: null, 'chosen_by' => $by->id]);
        }
    }

    /**
     * @param array<array-key, mixed> $input
     * @return array<string, mixed>
     */
    private function classChoice(MisImportRow $row, array $input): array
    {
        $choice = $row->choice ?? [];
        $key = "classes.{$row->id}";

        if (array_key_exists('teacher', $input)) {
            $teacher = $this->text($input['teacher']);
            $choice['teacher'] = $teacher === '' ? null : ($teacher === 'none' ? 'none' : (int) $teacher);
            if (is_int($choice['teacher']) && !ImportPlanner::activeTeachers()->contains('id', $choice['teacher'])) {
                $this->errors["{$key}.teacher"] = 'Choose an active teacher account.';
            }
        }
        if (array_key_exists('link', $input)) {
            $link = $this->text($input['link']);
            $choice['link'] = $link === '' ? null : ($link === 'new' ? 'new' : (int) $link);
        }
        if (array_key_exists('year_level', $input)) {
            $year = $this->text($input['year_level']);
            $choice['year_level'] = $year === '' ? null : (int) $year;
            if ($year !== '' && !in_array($year, ['1', '2', '3', '4', '5'], true)) {
                $this->errors["{$key}.year_level"] = 'Choose a year level from 1 to 5.';
            }
        }
        if (array_key_exists('allow_overlap', $input)) {
            $choice['allow_overlap'] = $this->text($input['allow_overlap']) === '1' ? true : null;
        }
        if (is_array($input['remove'] ?? null)) {
            $choice['remove'] = array_values(array_unique(array_filter(array_map(fn (mixed $id): int => (int) $this->text($id), $input['remove'])))) ?: null;
        }
        foreach (is_array($input['fields'] ?? null) ? $input['fields'] : [] as $field => $text) {
            $text = $this->text($text);
            unset($choice['fields'][$field]);
            if ($text === '') {
                continue;
            }
            $value = $this->fieldValue((string) $field, $text);
            if ($value === false) {
                $this->errors["{$key}.fields.{$field}"] = "\"{$text}\" is not clear. Write it like the example, or TBA.";
            }
            $choice['fields'][$field] = ['text' => $text, 'value' => $value];
        }
        if (($choice['fields'] ?? null) === []) {
            unset($choice['fields']);
        }

        return array_filter($choice, fn (mixed $value): bool => $value !== null);
    }

    /** The value of a corrected field. False when the text cannot be read, null for TBA. */
    private function fieldValue(string $field, string $text): mixed
    {
        if (!preg_match('/^(?:(term|title|section|subject_code|teacher)|(time|day|room)[1-9])$/', $field, $m) || mb_strlen($text) > 255) {
            return false;
        }
        if (($m[2] ?? '') !== '' && MisValues::key($text) === 'tba') {
            return null;
        }

        return match ($m[2] ?? $m[1]) {
            'term' => MisValues::term($text) ?? false,
            'time' => MisValues::time($text) ?? false,
            'day' => MisValues::days($text) ?? false,
            default => $text,
        };
    }

    /**
     * @param array<array-key, mixed> $input
     * @return array<string, mixed>
     */
    private function studentChoice(MisImportRow $row, array $input): array
    {
        $number = $this->text($input['number'] ?? '');
        if ($number !== '') {
            $account = ValidStudentId::isValid($number) ? User::where('student_number', $number)->first() : null;
            $problem = $account === null ? "No account has the number {$number}." : StudentMatcher::problem($account);
            if ($problem !== null) {
                $this->errors["students.{$row->id}.number"] = "Row {$row->row_no}: {$problem}";
            }

            return $account === null ? [] : ['user_id' => (int) $account->id];
        }
        if (!array_key_exists('pick', $input)) {
            return $row->choice ?? [];
        }

        $pick = $this->text($input['pick']);
        if ($pick === '' || $pick === 'skip') {
            return $pick === '' ? [] : ['skip' => true];
        }
        $account = User::find((int) $pick);
        $problem = $account === null ? 'The chosen account no longer exists.' : StudentMatcher::problem($account);
        if ($problem !== null) {
            $this->errors["students.{$row->id}.pick"] = "Row {$row->row_no}: {$problem}";
        }

        return ['user_id' => (int) $pick];
    }

    /**
     * Remembers the teacher chosen for a printed name, for later imports.
     *
     * @param \Illuminate\Database\Eloquent\Collection<int, User> $teachers
     */
    private function linkTeacher(MisImportRow $row, \Illuminate\Database\Eloquent\Collection $teachers, User $by): void
    {
        $name = MisNames::teacher($row->choice['fields']['teacher']['value'] ?? $row->fields['teacher']['value'] ?? '');
        $teacher = $row->choice['teacher'] ?? null;
        if (!is_int($teacher) || $name === '' || $this->errors !== []) {
            return;
        }
        MisAlias::updateOrCreate(['type' => MisAlias::TEACHER, 'alias_key' => mb_substr(MisNames::teacherKey($name), 0, 191)], [
            'printed' => $name,
            'user_id' => $teacher,
            'known_user_ids' => ImportPlanner::teacherHints($name, $teachers),
            'created_by' => $by->id,
        ]);
    }

    private function text(mixed $value): string
    {
        return is_scalar($value) ? trim((string) $value) : '';
    }
}
