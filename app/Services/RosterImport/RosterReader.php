<?php

namespace App\Services\RosterImport;

use App\Exceptions\MisFileRejected;
use App\Services\MisImport\MisSheet;
use App\Services\MisImport\MisValues;
use App\Services\MisImport\SpreadsheetReader;

/** Reads a list of students or teachers, one person per row, from an Excel or CSV file. */
class RosterReader
{
    public const MAX_ROWS = 500;

    /** The headings of each field, as MisValues::key() writes them. */
    public const STUDENTS = [
        'name' => ['name', 'fullname', 'studentname', 'nameofstudent'],
        'email' => ['email', 'emailaddress', 'gmail', 'gmailaddress'],
        'student_number' => ['studentnumber', 'studentid', 'studentno', 'studentidnumber', 'studentidno', 'idnumber', 'idno', 'id'],
        'course' => ['course', 'program'],
        'year_level' => ['yearlevel', 'year'],
        'semester' => ['semester', 'sem'],
        'section' => ['section'],
        'password' => ['password'],
    ];

    public const TEACHERS = [
        'name' => ['name', 'fullname', 'teachername', 'instructorname', 'nameofteacher'],
        'email' => ['email', 'emailaddress', 'gmail', 'gmailaddress'],
        'employee_id' => ['employeeid', 'employeenumber', 'employeeno', 'employeeidnumber', 'idnumber', 'idno', 'id'],
        'department' => ['department', 'dept'],
        'position' => ['position', 'pos', 'title'],
        'specialization' => ['specialization', 'spec'],
        'password' => ['password'],
    ];

    /** Titles or empty lines may come before the headings. */
    private const HEADING_ROWS = 20;

    public function __construct(private readonly SpreadsheetReader $files)
    {
    }

    /**
     * @param array<string, list<string>> $fields
     * @return array<int, array<string, string>> Values by field, by the row number in the file
     * @throws MisFileRejected
     */
    public function read(string $path, array $fields, RosterReport $report): array
    {
        $found = null;
        $ignored = [];
        foreach ($this->files->read($path) as $sheet) {
            $headings = $this->findHeadings($sheet, $fields);
            if ($found === null && $headings !== null) {
                $found = [$sheet, ...$headings];
            } else {
                $ignored[] = $sheet->name;
            }
        }
        if ($found === null) {
            throw new MisFileRejected('The headings were not found. The file needs a row with at least "Name" and "Email".');
        }

        [$sheet, $headingRow, $columns] = $found;
        $rows = [];
        foreach ($sheet->rows as $number => $cells) {
            if ($number <= $headingRow) {
                continue;
            }
            foreach ($columns as $field => $column) {
                $text = $this->trim($cells[$column] ?? '');
                // A line break or a double space means nothing, except in a password.
                $rows[$number][$field] = $field === 'password' ? $text : (string) preg_replace('/[\s\x{00A0}]+/u', ' ', $text);
            }
        }
        if ($rows === []) {
            throw new MisFileRejected('The file has headings but no rows under them.');
        }
        if (count($rows) > self::MAX_ROWS) {
            throw new MisFileRejected('One file can have up to ' . self::MAX_ROWS . ' rows. Split the list into smaller files.');
        }

        $unused = array_map(fn (string $text): string => (string) preg_replace('/\s+/u', ' ', $this->trim($text)), array_diff_key($sheet->rows[$headingRow], array_flip($columns)));
        if ($unused !== []) {
            $report->note('These columns were not used: ' . implode(', ', $unused) . '.');
        }
        if ($ignored !== []) {
            $report->note("Only the sheet \"{$sheet->name}\" was read. Not read: " . implode(', ', $ignored) . '.');
        }

        return $rows;
    }

    /**
     * @param array<string, list<string>> $fields
     * @return array{int, array<string, int>}|null The heading row and the column of each field
     */
    private function findHeadings(MisSheet $sheet, array $fields): ?array
    {
        foreach (array_slice($sheet->rows, 0, self::HEADING_ROWS, true) as $row => $cells) {
            $keys = array_map(MisValues::key(...), $cells);
            $columns = [];
            foreach ($fields as $field => $names) {
                foreach ($names as $name) {
                    $column = array_search($name, $keys, true);
                    if ($column !== false) {
                        $columns[$field] = $column;
                        break;
                    }
                }
            }
            if (isset($columns['name'], $columns['email'])) {
                return [$row, $columns];
            }
        }

        return null;
    }

    private function trim(string $text): string
    {
        return (string) preg_replace('/^[\s\x{00A0}]+|[\s\x{00A0}]+$/u', '', $text);
    }
}
