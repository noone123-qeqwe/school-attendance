<?php

namespace Tests\Unit;

use App\Exceptions\MisFileRejected;
use App\Services\MisImport\MasterListReader;
use App\Services\MisImport\MisSheet;
use App\Services\MisImport\SpreadsheetReader;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use Tests\Concerns\BuildsMisFiles;
use Tests\TestCase;
use ZipArchive;

class MisSpreadsheetTest extends TestCase
{
    use BuildsMisFiles;

    /** @return array<string, mixed> */
    private function read(string $path, ?array $rules = null): array
    {
        $result = $this->tryRead($path, $rules);
        $this->assertNotNull($result, 'The list was not recognised.');

        return $result;
    }

    /** @return array<string, mixed>|null */
    private function tryRead(string $path, ?array $rules = null): ?array
    {
        $sheets = app(SpreadsheetReader::class)->read($path);

        return app(MasterListReader::class)->read($sheets[0], $rules ?? MasterListReader::BUILT_IN);
    }

    /** @return list<string> */
    private function issues(array $row): array
    {
        return array_map(fn (array $issue) => "{$issue['type']}:{$issue['field']}", $row['issues']);
    }

    public function test_it_reads_the_class_the_teacher_and_the_schedule(): void
    {
        $class = $this->read($this->masterListPath())['class'];
        $values = array_map(fn (array $field) => $field['value'], $class['values']);

        $this->assertSame(['semester' => 1, 'school_year' => '2026-2027'], $values['term']);
        $this->assertSame('1404', $values['section']);
        $this->assertSame('WPD', $values['subject_code']);
        $this->assertSame('Web Programming and Design', $values['title']);
        $this->assertSame('Mr. Pedro S. Cruz', $values['teacher']);
        $this->assertSame(['10:00', '11:00'], $values['time1']);
        $this->assertSame(['Monday', 'Wednesday', 'Friday'], $values['day1']);
        $this->assertSame('511', $values['room1']);
        $this->assertSame([], $class['issues']);
    }

    public function test_every_value_keeps_its_original_text_and_cell(): void
    {
        $list = $this->read($this->masterListPath());

        $this->assertSame(['raw' => '10:00 - 11:00 am', 'value' => ['10:00', '11:00'], 'cell' => 'H15'],
            $list['class']['values']['time1']);
        $this->assertSame(['raw' => '2411001', 'value' => '2411001', 'cell' => 'D24'],
            $list['students'][0]['values']['student_number']);
        $this->assertSame(24, $list['students'][0]['row']);
    }

    public function test_it_reads_every_student_although_headings_and_values_are_in_different_columns(): void
    {
        $students = $this->read($this->masterListPath())['students'];

        $this->assertSame($this->misStudents(), array_map(fn (array $student) => array_map(
            fn (string $field) => (string) $student['values'][$field]['value'],
            ['student_number', 'student_name', 'year_level', 'class_number', 'course'],
        ), $students));
    }

    public function test_a_number_with_a_letter_is_flagged_and_never_changed(): void
    {
        $students = $this->read($this->masterListPath())['students'];

        $this->assertSame([], $students[0]['issues']);
        $this->assertSame(['invalid:student_number'], $this->issues($students[1]));
        $this->assertSame('24J1002', $students[1]['values']['student_number']['value']);
    }

    public function test_missing_and_repeated_values_are_flagged(): void
    {
        $list = $this->read($this->masterListPath(['H18' => null, 'L19' => null, 'H15' => '10:00 - 11:00', 'S15' => 'TBA', 'A10' => null], [
            ['2411001', 'Santos, Ana B.', '3', '1', 'BS Com Sci'],
            ['2411001', 'Santos, Ana B.', '3', '1', 'BS Com Sci'],
            ['', 'Reyes, Carla', '3', '3', 'BS Com Sci'],
            ['241100', 'Lim, Dan', 'Irregular', '4', 'BS Com Sci'],
        ]));

        $this->assertEqualsCanonicalizing(
            ['missing:term', 'missing:section', 'missing:teacher', 'uncertain:time1', 'uncertain:day1'],
            $this->issues($list['class']),
        );
        $this->assertNull($list['class']['values']['time1']['value']);
        $this->assertSame(['duplicate:student_number', 'duplicate:class_number'], $this->issues($list['students'][1]));
        $this->assertSame(['missing:student_number'], $this->issues($list['students'][2]));
        $this->assertSame(['invalid:student_number', 'uncertain:year_level'], $this->issues($list['students'][3]));
        $this->assertSame([3, null], [$list['students'][0]['values']['year_level']['value'], $list['students'][3]['values']['year_level']['value']]);
    }

    public function test_it_reads_a_second_meeting_time(): void
    {
        $class = $this->read($this->masterListPath([
            'E16' => 'Time2 : ', 'H16' => '01:00 - 04:00 pm', 'O16' => 'Day2 : ', 'S16' => 'F', 'Y16' => 'Room2 : ', 'AC16' => 'Lab 1',
        ]))['class'];

        $this->assertSame(['13:00', '16:00'], $class['values']['time2']['value']);
        $this->assertSame(['Friday'], $class['values']['day2']['value']);
        $this->assertSame('Lab 1', $class['values']['room2']['value']);
        // MWF and F meet on the same day, and attendance keeps one record per day.
        $this->assertSame(['inconsistent:day2'], $this->issues($class));
    }

    public function test_an_unused_second_meeting_is_not_a_problem(): void
    {
        $class = $this->read($this->masterListPath(['E16' => 'Time2 : ', 'O16' => 'Day2 : ', 'Y16' => 'Room2 : ']))['class'];

        $this->assertSame([], $class['issues']);
        $this->assertArrayNotHasKey('time2', $class['values']);
    }

    public function test_it_reads_a_list_with_repeated_headings_on_a_second_page(): void
    {
        $people = [];
        foreach (range(1, 9) as $i) {
            $people[] = ["241100{$i}", "Student, Number {$i}", '3', (string) $i, 'BS Com Sci'];
        }
        // Page 2 starts after the fifth student and prints the class details and headings again.
        $list = $this->read($this->masterListPath(
            $this->secondPage(['2411006', 'Student, Number 6', '3', '6', 'BS Com Sci']),
            array_slice($people, 0, 5),
        ));

        $this->assertCount(6, $list['students']);
        $this->assertSame([], $list['class']['issues']);
    }

    /** @return array<string, string> */
    private function secondPage(array $student): array
    {
        return [
            'A40' => 'Enrollment Master List', 'A42' => 'First  Semester 2026 - 2027',
            'E45' => 'Section : ', 'H45' => '1404', 'L45' => 'Subject Code : ', 'Q45' => 'WPD',
            'E47' => 'Student No.', 'T47' => "Year \nLevel", 'Y47' => "Class\nNumber", 'I48' => 'Student Name', 'AC48' => 'Course',
            'A50' => '6', 'D50' => $student[0], 'H50' => $student[1], 'V50' => $student[2], 'Y50' => $student[3], 'AB50' => $student[4],
        ];
    }

    public function test_a_second_class_in_the_same_sheet_is_never_merged_quietly(): void
    {
        $list = $this->read($this->masterListPath(['E45' => 'Section : ', 'H45' => '1405']));

        $this->assertContains('conflict:section', $this->issues($list['class']));
    }

    public function test_lines_it_cannot_read_and_missing_row_numbers_are_reported(): void
    {
        $list = $this->read($this->masterListPath(['A25' => '4', 'H40' => 'Prepared by the registrar']));

        $this->assertCount(3, $list['students']);
        $this->assertSame(['uncertain:students', 'uncertain:students'], $this->issues($list['class']));
        $text = implode(' ', array_column($list['class']['issues'], 'message'));
        $this->assertStringContainsString('row 40', $text);
        $this->assertStringContainsString('row numbers', $text);
    }

    public function test_a_list_without_students_is_reported(): void
    {
        $list = $this->read($this->masterListPath([], []));

        $this->assertSame([], $list['students']);
        $this->assertSame(['missing:students'], $this->issues($list['class']));
    }

    public function test_moved_headings_are_still_found_and_renamed_ones_are_not_guessed(): void
    {
        $moved = $this->read($this->masterListPath([
            'E18' => null, 'H18' => null, 'C17' => 'Section : ', 'F17' => '1404',
        ]));
        $this->assertSame('1404', $moved['class']['values']['section']['value']);

        $this->assertNull($this->tryRead($this->masterListPath(['E21' => 'ID Number'])));
    }

    public function test_renamed_headings_are_read_with_other_rules(): void
    {
        $rules = array_merge(MasterListReader::BUILT_IN, ['student_number' => 'idnumber', 'section' => 'classcode']);
        $list = $this->read($this->masterListPath(['E21' => 'ID Number', 'E18' => 'Class Code : ']), $rules);

        $this->assertSame('1404', $list['class']['values']['section']['value']);
        $this->assertCount(3, $list['students']);
    }

    public function test_xlsx_and_csv_give_the_same_result_as_xls(): void
    {
        $xls = $this->read($this->masterListPath());

        $this->assertEquals($xls, $this->read($this->masterListPath([], null, 'Xlsx')));
        $csv = $this->masterListPath([], null, 'Csv');
        $this->assertEquals($xls, $this->read($csv));

        // Excel on Windows saves CSV files in Windows-1252, sometimes with semicolons.
        $text = str_replace('","', '";"', (string) file_get_contents($csv));
        $windows = $this->misFile((string) mb_convert_encoding($text, 'Windows-1252', 'UTF-8'));
        $this->assertEquals($xls, $this->read($windows));
    }

    public function test_formulas_are_not_calculated(): void
    {
        $book = new Spreadsheet();
        $this->fillMasterList($book->getActiveSheet());
        $book->getActiveSheet()->setCellValue('H18', '=1400+4');
        $path = $this->misPath();
        $writer = \PhpOffice\PhpSpreadsheet\IOFactory::createWriter($book, 'Xlsx');
        $writer->setPreCalculateFormulas(false);
        $writer->save($path);

        $class = $this->read($path)['class'];

        $this->assertNotSame('1404', $class['values']['section']['value'] ?? null);
        $this->assertStringNotContainsString('=', (string) ($class['values']['section']['raw'] ?? ''));
    }

    public function test_the_format_comes_from_the_content(): void
    {
        $reader = app(SpreadsheetReader::class);

        $this->assertSame('xls', $reader->format($this->masterListPath()));
        $this->assertSame('xlsx', $reader->format($this->masterListPath([], null, 'Xlsx')));
        $this->assertSame('csv', $reader->format($this->masterListPath([], null, 'Csv')));
    }

    public function test_unsafe_and_unsupported_files_are_refused(): void
    {
        $zip = function (array $entries): string {
            $path = $this->misPath();
            $archive = new ZipArchive();
            $archive->open($path, ZipArchive::OVERWRITE);
            foreach ($entries as $name => $contents) {
                $archive->addFromString($name, $contents);
            }
            $archive->close();

            return $path;
        };
        $workbook = ['[Content_Types].xml' => '<Types/>', 'xl/workbook.xml' => '<workbook/>'];
        $utf16 = fn (string $text): string => (string) mb_convert_encoding($text, 'UTF-16LE', 'UTF-8');
        $ole = "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1";

        foreach ([
            'empty' => $this->misFile(''),
            'pdf' => $this->misFile("%PDF-1.7\n"),
            'png' => $this->misFile("\x89PNG\r\n\x1A\n"),
            'program' => $this->misFile("MZ\x90\0\x03"),
            'other zip' => $zip(['readme.txt' => 'hello']),
            'macros' => $zip($workbook + ['xl/vbaProject.bin' => 'x']),
            'external links' => $zip($workbook + ['xl/externalLinks/externalLink1.xml' => '<x/>']),
            'zip bomb' => $zip($workbook + ['xl/worksheets/sheet1.xml' => str_repeat('0', 21 * 1024 * 1024)]),
            'damaged workbook' => $zip($workbook),
            'xls macros' => $this->misFile($ole . str_repeat("\0", 600) . $utf16('_VBA_PROJECT')),
            'password' => $this->misFile($ole . str_repeat("\0", 600) . $utf16('EncryptedPackage')),
            'damaged xls' => $this->misFile($ole . str_repeat("\0", 600)),
        ] as $name => $path) {
            try {
                app(SpreadsheetReader::class)->read($path);
                $this->fail("The {$name} file was accepted.");
            } catch (MisFileRejected $e) {
                $this->assertNotSame('', $e->getMessage(), $name);
            }
        }
    }

    public function test_a_web_page_with_an_excel_name_says_how_to_fix_it(): void
    {
        foreach (["<html><table><tr><td>Section :</td></tr></table></html>", "\xEF\xBB\xBF\r\n<!DOCTYPE html>", '<?xml version="1.0"?><Workbook/>', "MIME-Version: 1.0\r\n"] as $contents) {
            try {
                app(SpreadsheetReader::class)->format($this->misFile($contents));
                $this->fail('The web page was accepted.');
            } catch (MisFileRejected $e) {
                $this->assertStringContainsString('.xlsx', $e->getMessage());
            }
        }
    }

    public function test_an_old_excel_file_with_a_password_says_so(): void
    {
        // A tiny workbook stream with the record that marks an encrypted file, inside a normal container.
        $workbook = pack('v2', 0x0809, 16) . pack('v8', 0x0600, 0x0005, 0, 0, 0, 0, 0, 0) . pack('v2', 0x002F, 6) . pack('v3', 1, 1, 1) . pack('v2', 0x000A, 0);
        $stream = new \PhpOffice\PhpSpreadsheet\Shared\OLE\PPS\File(\PhpOffice\PhpSpreadsheet\Shared\OLE::ascToUcs('Workbook'));
        $stream->append(str_pad($workbook, 5000, "\0"));
        $path = $this->misFile('');
        $handle = fopen($path, 'wb');
        (new \PhpOffice\PhpSpreadsheet\Shared\OLE\PPS\Root(0, 0, [$stream]))->save($handle);
        fclose($handle);

        $this->expectException(MisFileRejected::class);
        $this->expectExceptionMessage('password');
        app(SpreadsheetReader::class)->read($path);
    }

    public function test_a_sheet_with_too_many_rows_is_refused(): void
    {
        $this->expectException(MisFileRejected::class);

        app(SpreadsheetReader::class)->read($this->misFile(str_repeat("a,b\n", 5001)));
    }

    public function test_labels_for_the_mapping_page_leave_out_people_and_numbers(): void
    {
        $sheet = app(SpreadsheetReader::class)->read($this->masterListPath())[0];
        $this->assertInstanceOf(MisSheet::class, $sheet);
        $labels = $sheet->labels();

        $this->assertContains('Student No.', $labels);
        $this->assertContains('Section :', $labels);
        $this->assertNotContains('Santos, Ana B.', $labels);
        $this->assertNotContains('1404', $labels);
    }
}
