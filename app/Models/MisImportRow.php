<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One class or one student as read from an MIS file, with what an admin decided about it.
 *
 * @property array<string, array{raw: string, value: mixed, cell: string|null}> $fields
 * @property list<array{type: string, severity: string, field: string, message: string, cell: string|null}> $issues
 * @property array<string, mixed>|null $choice
 */
class MisImportRow extends Model
{
    public const KIND_CLASS = 'class';
    public const KIND_STUDENT = 'student';

    protected $fillable = ['batch_id', 'group_no', 'kind', 'sheet', 'row_no', 'fields', 'issues', 'choice', 'chosen_by'];

    protected $casts = ['group_no' => 'integer', 'row_no' => 'integer', 'fields' => 'array', 'issues' => 'array', 'choice' => 'array'];

    /** @return list<string> The class details in reading order. MySQL does not keep the order of JSON keys. */
    public function classFields(): array
    {
        $names = ['term', 'subject_code', 'title', 'section', 'teacher'];
        for ($n = 1; $n <= 9; $n++) {
            array_push($names, "time{$n}", "day{$n}", "room{$n}");
        }

        return array_values(array_filter($names, fn (string $name): bool => array_key_exists($name, $this->fields)));
    }

    /** What counts for this field: the correction of an admin, or else what the file says. */
    public function value(string $field): mixed
    {
        return $this->choice['fields'][$field]['value'] ?? $this->fields[$field]['value'] ?? null;
    }

    /** The value as text for a page. Empty when the file did not say it clearly. */
    public function display(string $field): string
    {
        $value = $this->fields[$field]['value'] ?? null;
        if (!is_array($value)) {
            return (string) $value;
        }
        if ($field === 'term') {
            $semester = [1 => '1st Semester', 2 => '2nd Semester', 3 => 'Summer Term'][$value['semester']] ?? '';

            return trim("{$semester} {$value['school_year']}");
        }
        if (str_starts_with($field, 'time')) {
            return implode(' - ', array_map(fn (string $time): string => date('g:i A', (int) strtotime($time)), $value));
        }

        return implode(', ', $value);
    }

    /** @return BelongsTo<MisImportBatch, $this> */
    public function batch(): BelongsTo
    {
        return $this->belongsTo(MisImportBatch::class, 'batch_id');
    }
}
