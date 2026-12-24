<?php

namespace App\Services\MisImport;

use App\Rules\ValidStudentId;

/**
 * Reads an Enrollment Master List: one class with its teacher, schedule and students.
 *
 * Labels and headings are found by their text, never by cell address. Anything missing or unclear
 * becomes an issue on the row; nothing is guessed.
 *
 * @phpstan-type Field array{raw: string, value: mixed, cell: string|null}
 * @phpstan-type Issue array{type: string, severity: string, field: string, message: string, cell: string|null}
 * @phpstan-type Row array{row: int|null, values: array<string, Field>, issues: list<Issue>}
 */
class MasterListReader
{
    /** The label of each field, as MisValues::key() writes it. */
    public const BUILT_IN = [
        'title' => 'descriptivetitle',
        'section' => 'section',
        'subject_code' => 'subjectcode',
        'teacher' => 'nameofteacher',
        'time' => 'time',
        'day' => 'day',
        'room' => 'room',
        'student_number' => 'studentno',
        'student_name' => 'studentname',
        'year_level' => 'yearlevel',
        'class_number' => 'classnumber',
        'course' => 'course',
    ];

    public const REQUIRED = ['section', 'subject_code', 'student_number', 'student_name'];

    public const FIELD_NAMES = [
        'title' => 'Subject title',
        'section' => 'Section number',
        'subject_code' => 'Subject code',
        'teacher' => 'Teacher',
        'time' => 'Time',
        'day' => 'Day',
        'room' => 'Room',
        'student_number' => 'Student number',
        'student_name' => 'Student name',
        'year_level' => 'Year level',
        'class_number' => 'Class number',
        'course' => 'Course',
    ];

    private const DETAILS = ['title', 'section', 'subject_code', 'teacher'];
    private const MEETING = ['time', 'day', 'room'];
    private const COLUMNS = ['student_number', 'student_name', 'year_level', 'class_number', 'course'];

    /** How far, in columns, a value may sit from its heading. */
    private const MAX_HEADING_DISTANCE = 3;

    /**
     * @param array<string, string> $rules Label key by field
     * @return array{class: Row, students: list<Row>}|null Null when the required labels are not in the sheet
     */
    public function read(MisSheet $sheet, array $rules): ?array
    {
        $headings = $this->findHeadings($sheet, $rules);
        if ($headings === null) {
            return null;
        }

        $firstRow = min(array_column($headings, 'row'));
        $lastRow = max(array_column($headings, 'row'));
        $labels = $this->findLabels($sheet, $rules, $firstRow);
        if (!isset($labels['section'], $labels['subject_code'])) {
            return null;
        }

        $class = $this->readClass($sheet, $labels, $firstRow);
        $students = $this->readStudents($sheet, $rules, $headings, $lastRow, $class);

        return ['class' => $class, 'students' => $students];
    }

    /**
     * The headings of the student table, which can be spread over neighbouring rows.
     *
     * @param array<string, string> $rules
     * @return array<string, array{row: int, column: int}>|null
     */
    private function findHeadings(MisSheet $sheet, array $rules): ?array
    {
        $found = [];
        foreach ($sheet->rows as $row => $cells) {
            foreach ($cells as $column => $text) {
                $key = MisValues::key($text);
                foreach (self::COLUMNS as $field) {
                    if (($rules[$field] ?? '') !== '' && $rules[$field] === $key) {
                        $found[$field][] = ['row' => $row, 'column' => $column];
                    }
                }
            }
        }

        foreach ($found['student_number'] ?? [] as $number) {
            $near = static fn (array $cell): bool => abs($cell['row'] - $number['row']) <= 2;
            $headings = [];
            foreach ($found as $field => $cells) {
                if ($match = array_values(array_filter($cells, $near))) {
                    $headings[$field] = $match[0];
                }
            }
            if (isset($headings['student_name'])) {
                $headings['student_number'] = $number;

                return $headings;
            }
        }

        return null;
    }

    /**
     * Labels of the class details, such as "Section :" and "Time1 :". The first of each is used.
     *
     * @param array<string, string> $rules
     * @return array<string, array{row: int, column: int}>
     */
    private function findLabels(MisSheet $sheet, array $rules, int $beforeRow): array
    {
        $labels = [];
        foreach ($sheet->rows as $row => $cells) {
            if ($row >= $beforeRow) {
                break;
            }
            foreach ($cells as $column => $text) {
                if ($field = $this->detailField(MisValues::key($text), $rules)) {
                    $labels[$field] ??= ['row' => $row, 'column' => $column];
                }
            }
        }

        return $labels;
    }

    /** @param array<string, string> $rules */
    private function detailField(string $key, array $rules): ?string
    {
        foreach (self::DETAILS as $field) {
            if (($rules[$field] ?? '') !== '' && $rules[$field] === $key) {
                return $field;
            }
        }
        // "Time1", "Time2": the number tells the meetings of one class apart.
        if (preg_match('/^(.*?)(\d?)$/', $key, $m)) {
            foreach (self::MEETING as $field) {
                $rule = rtrim($rules[$field] ?? '', '0123456789');
                if ($rule !== '' && $rule === $m[1]) {
                    return $field . ($m[2] === '' ? '1' : $m[2]);
                }
            }
        }

        return null;
    }

    /**
     * @param array<string, array{row: int, column: int}> $labels
     * @return Row
     */
    private function readClass(MisSheet $sheet, array $labels, int $beforeRow): array
    {
        $isLabel = [];
        foreach ($labels as $label) {
            $isLabel[$label['row']][$label['column']] = true;
        }

        $values = [];
        foreach ($labels as $field => $label) {
            $values[$field] = ['raw' => '', 'value' => null, 'cell' => null];
            foreach ($sheet->rows[$label['row']] as $column => $text) {
                if ($column <= $label['column']) {
                    continue;
                }
                if (!isset($isLabel[$label['row']][$column])) {
                    $values[$field] = $this->field($text, $label['row'], $column);
                }
                break;
            }
        }

        $issues = [];
        $values = ['term' => $this->readTerm($sheet, $beforeRow)] + $values;
        if ($values['term']['value'] === null) {
            $issues[] = $this->issue('missing', 'error', 'term', 'The semester and school year were not found.');
        }
        foreach (self::DETAILS as $field) {
            $values[$field] ??= ['raw' => '', 'value' => null, 'cell' => null];
            if ($values[$field]['value'] === null) {
                $issues[] = $this->issue('missing', in_array($field, self::REQUIRED, true) ? 'error' : 'warning', $field,
                    self::FIELD_NAMES[$field] . ' is missing.');
            }
        }

        return ['row' => $labels['section']['row'], 'values' => $this->readMeetings($values, $issues), 'issues' => $issues];
    }

    /** @return Field */
    private function readTerm(MisSheet $sheet, int $beforeRow): array
    {
        foreach ($sheet->rows as $row => $cells) {
            if ($row >= $beforeRow) {
                break;
            }
            foreach ($cells as $column => $text) {
                if ($term = MisValues::term($text)) {
                    return ['raw' => $text, 'value' => $term, 'cell' => MisSheet::address($row, $column)];
                }
            }
        }

        return ['raw' => '', 'value' => null, 'cell' => null];
    }

    /**
     * @param array<string, Field> $values
     * @param list<Issue> $issues
     * @return array<string, Field>
     */
    private function readMeetings(array $values, array &$issues): array
    {
        $daysTaken = [];
        for ($n = 1; $n <= 9; $n++) {
            $fields = array_map(static fn (string $field): string => $field . $n, self::MEETING);
            $filled = array_filter($fields, static fn (string $field): bool => ($values[$field]['value'] ?? null) !== null);
            if ($filled === [] && $n > 1) {
                foreach ($fields as $field) {
                    unset($values[$field]);
                }
                continue;
            }

            foreach (self::MEETING as $name) {
                $field = $name . $n;
                $values[$field] ??= ['raw' => '', 'value' => null, 'cell' => null];
                $raw = $values[$field]['raw'];
                $label = self::FIELD_NAMES[$name] . ($n > 1 ? " {$n}" : '');
                if ($values[$field]['value'] === null) {
                    $issues[] = $this->issue('missing', 'warning', $field, "{$label} is missing.");
                    continue;
                }
                $value = match ($name) {
                    'time' => MisValues::time($raw),
                    'day' => MisValues::days($raw),
                    default => in_array(MisValues::key($raw), ['tba', 'na', ''], true) ? null : $values[$field]['value'],
                };
                $values[$field]['value'] = $value;
                if ($value === null) {
                    $issues[] = $this->issue('uncertain', 'warning', $field, "{$label} \"{$this->clean($raw)}\" is not clear.", $values[$field]['cell']);
                }
            }

            $days = $values["day{$n}"]['value'] ?? [];
            if ($repeated = array_intersect($days, $daysTaken)) {
                $issues[] = $this->issue('inconsistent', 'warning', "day{$n}",
                    'The class meets twice on ' . implode(' and ', $repeated) . '. Attendance keeps one record per day.', $values["day{$n}"]['cell']);
            }
            $daysTaken = array_merge($daysTaken, $days);
        }

        return $values;
    }

    /**
     * @param array<string, string> $rules
     * @param array<string, array{row: int, column: int}> $headings
     * @param Row $class
     * @return list<Row>
     */
    private function readStudents(MisSheet $sheet, array $rules, array $headings, int $lastHeadingRow, array &$class): array
    {
        $rows = $this->studentArea($sheet, $rules, $lastHeadingRow, $class);
        $columns = $this->matchColumns($headings, $rows);
        $students = [];
        $rowNumbers = [];
        $seen = [];

        foreach ($rows as $row => $cells) {
            $values = [];
            foreach (array_keys($headings) as $field) {
                $column = $columns[$field] ?? null;
                $values[$field] = $column !== null && isset($cells[$column])
                    ? $this->field($cells[$column], $row, $column)
                    : ['raw' => '', 'value' => null, 'cell' => null];
            }

            $rowNumber = $this->rowNumber($cells, $columns);
            $filled = count(array_filter($values, static fn (array $field): bool => $field['value'] !== null));
            $hasName = preg_match('/\pL/u', $values['student_name']['raw']) === 1;
            if ($values['student_number']['value'] === null && !($hasName && ($filled > 1 || $rowNumber !== null))) {
                $class['issues'][] = $this->issue('uncertain', 'warning', 'students',
                    "The text in row {$row} was not read: \"" . mb_substr($this->clean(implode(' ', $cells)), 0, 80) . '"', "A{$row}");
                continue;
            }

            $rowNumbers[] = $rowNumber;
            // This also turns the year level into a number, so it runs before the values are kept.
            $studentIssues = $this->checkStudent($values, $seen);
            $students[] = ['row' => $row, 'values' => $values, 'issues' => $studentIssues];
        }

        if ($students === []) {
            $class['issues'][] = $this->issue('missing', 'error', 'students', 'No students were found in this list.');
        }
        $numbered = array_filter($rowNumbers, static fn (?int $number): bool => $number !== null);
        if ($numbered !== [] && $rowNumbers !== range(1, count($students))) {
            $class['issues'][] = $this->issue('uncertain', 'warning', 'students',
                'The row numbers do not run from 1 to ' . count($students) . '. A student may be missing from the file.');
        }

        return $students;
    }

    /**
     * Rows under the headings, without footers and without titles repeated on later pages.
     *
     * @param array<string, string> $rules
     * @param Row $class
     * @return array<int, array<int, string>>
     */
    private function studentArea(MisSheet $sheet, array $rules, int $lastHeadingRow, array &$class): array
    {
        $fingerprint = static fn (array $cells): string => implode('|', array_map(MisValues::key(...), $cells));
        $titles = [];
        $rows = [];
        foreach ($sheet->rows as $row => $cells) {
            if ($row <= $lastHeadingRow) {
                $titles[$fingerprint($cells)] = true;
                continue;
            }
            if (isset($titles[$fingerprint($cells)]) || $this->isFooter($cells)) {
                continue;
            }
            foreach ($cells as $text) {
                if ($this->detailField(MisValues::key($text), $rules) === 'section') {
                    $class['issues'][] = $this->issue('conflict', 'error', 'section',
                        "A second class starts in row {$row}. Upload one class per sheet.", "A{$row}");
                    break 2;
                }
            }
            $rows[$row] = $cells;
        }

        return $rows;
    }

    /** @param array<int, string> $cells */
    private function isFooter(array $cells): bool
    {
        foreach ($cells as $text) {
            if (preg_match('/^\s*(date printed\b|page\s+\d+\s+of\s+\d+)|computer generated form/i', $text)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Pairs each heading with the nearest column of values, keeping the left to right order.
     *
     * @param array<string, array{row: int, column: int}> $headings
     * @param array<int, array<int, string>> $rows
     * @return array<string, int>
     */
    private function matchColumns(array $headings, array $rows): array
    {
        $used = [];
        foreach ($rows as $cells) {
            foreach (array_keys($cells) as $column) {
                $used[$column] = ($used[$column] ?? 0) + 1;
            }
        }
        // A stray note in one row is not a column of the table.
        $used = array_keys(array_filter($used, static fn (int $count): bool => $count * 4 >= count($rows)));
        sort($used);
        uasort($headings, static fn (array $a, array $b): int => $a['column'] <=> $b['column']);

        return $this->pair(array_map(static fn (array $heading): int => $heading['column'], $headings), $used)['columns'];
    }

    /**
     * @param array<string, int> $headings
     * @param list<int> $columns
     * @return array{columns: array<string, int>, distance: int}
     */
    private function pair(array $headings, array $columns): array
    {
        if ($headings === []) {
            return ['columns' => [], 'distance' => 0];
        }

        $field = array_key_first($headings);
        $position = array_shift($headings);
        // Without this heading, for a column that is empty in every row.
        $best = $this->pair($headings, $columns);
        foreach ($columns as $i => $column) {
            $distance = abs($column - $position);
            if ($distance > self::MAX_HEADING_DISTANCE) {
                continue;
            }
            $rest = $this->pair($headings, array_slice($columns, $i + 1));
            $rest['columns'] = [$field => $column] + $rest['columns'];
            $rest['distance'] += $distance;
            if ([-count($rest['columns']), $rest['distance']] < [-count($best['columns']), $best['distance']]) {
                $best = $rest;
            }
        }

        return $best;
    }

    /**
     * The number printed before each student. It has no heading.
     *
     * @param array<int, string> $cells
     * @param array<string, int> $columns
     */
    private function rowNumber(array $cells, array $columns): ?int
    {
        $first = array_key_first($cells);
        $text = trim((string) ($cells[$first] ?? ''));

        return $columns !== [] && $first < min($columns) && preg_match('/^\d{1,4}\.?$/', $text) ? (int) $text : null;
    }

    /**
     * @param array<string, Field> $values
     * @param array<string, array<string, int>> $seen
     * @return list<Issue>
     */
    private function checkStudent(array &$values, array &$seen): array
    {
        $issues = [];
        $number = $values['student_number']['value'];
        $cell = $values['student_number']['cell'];
        if ($number === null) {
            $issues[] = $this->issue('missing', 'error', 'student_number', 'Student number is missing.');
        } elseif (!ValidStudentId::isValid($number)) {
            $issues[] = preg_match('/[a-z]/i', $number)
                ? $this->issue('invalid', 'warning', 'student_number', 'The number has a letter. It will be checked by its last 3 digits and the name.', $cell)
                : $this->issue('invalid', 'error', 'student_number', 'The number is not a valid 7-digit student number.', $cell);
        }
        if ($values['student_name']['value'] === null) {
            $issues[] = $this->issue('missing', 'error', 'student_name', 'Student name is missing.');
        }

        foreach (['student_number' => 'error', 'class_number' => 'warning'] as $field => $severity) {
            $value = $values[$field]['value'] ?? null;
            if ($value === null) {
                continue;
            }
            $key = MisValues::key($value);
            if (isset($seen[$field][$key])) {
                $issues[] = $this->issue('duplicate', $severity, $field,
                    self::FIELD_NAMES[$field] . " is also in row {$seen[$field][$key]}.", $values[$field]['cell']);
            }
            $seen[$field][$key] ??= (int) preg_replace('/\D/', '', (string) $values[$field]['cell']);
        }

        if (($values['year_level']['value'] ?? null) !== null) {
            $values['year_level']['value'] = MisValues::yearLevel($values['year_level']['raw']);
            if ($values['year_level']['value'] === null) {
                $issues[] = $this->issue('uncertain', 'warning', 'year_level',
                    "Year level \"{$this->clean($values['year_level']['raw'])}\" is not clear.", $values['year_level']['cell']);
            }
        }

        return $issues;
    }

    /** @return Field */
    private function field(string $raw, int $row, int $column): array
    {
        $value = $this->clean($raw);

        return ['raw' => $raw, 'value' => $value === '' ? null : $value, 'cell' => MisSheet::address($row, $column)];
    }

    private function clean(string $text): string
    {
        return trim((string) preg_replace('/[\s\x{00A0}]+/u', ' ', $text));
    }

    /** @return Issue */
    private function issue(string $type, string $severity, string $field, string $message, ?string $cell = null): array
    {
        return compact('type', 'severity', 'field', 'message', 'cell');
    }
}
