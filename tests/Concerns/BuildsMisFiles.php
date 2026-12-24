<?php

namespace Tests\Concerns;

use Illuminate\Http\UploadedFile;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/** Builds files with the layout of the real Enrollment Master List and made-up people. */
trait BuildsMisFiles
{
    /** @var list<string> */
    private array $misFiles = [];

    protected function tearDown(): void
    {
        foreach ($this->misFiles as $file) {
            @unlink($file);
        }
        parent::tearDown();
    }

    /** @return list<array{string, string, string, string, string}> number, name, year, class number, course */
    protected function misStudents(): array
    {
        return [
            ['2411001', 'Santos, Ana B.', '3', '2', 'BS Com Sci'],
            ['24J1002', 'Peñaflor, Jose Jr. C.', '3', '1', 'BS Com Sci'],
            ['2411003', 'Reyes, Carla', '3', '3', 'BS Com Sci'],
        ];
    }

    /**
     * Headings sit a column or two away from their values, as in the MIS export.
     *
     * @param array<string, string|null> $cells Changes to single cells. Null empties a cell.
     * @param list<array<int, string>>|null $students
     */
    protected function fillMasterList(Worksheet $sheet, array $cells = [], ?array $students = null): void
    {
        $values = [
            'A2' => 'Sample Colleges', 'B5' => 'Sample City', 'A8' => 'Enrollment Master List',
            'A10' => 'First  Semester 2026 - 2027',
            'E13' => 'Descriptive Title : ', 'K13' => 'Web Programming and Design',
            'E15' => 'Time1 : ', 'H15' => '10:00 - 11:00 am', 'O15' => 'Day1 : ', 'S15' => 'MWF',
            'Y15' => 'Room1 : ', 'AC15' => '511',
            'E18' => 'Section : ', 'H18' => '1404', 'L18' => 'Subject Code : ', 'Q18' => 'WPD',
            'E19' => 'Name of Teacher : ', 'L19' => 'Mr. Pedro S. Cruz',
            'E21' => 'Student No.', 'T21' => "Year \nLevel", 'Y21' => "Class\nNumber",
            'I22' => 'Student Name', 'AC22' => 'Course',
        ];
        $row = 24;
        foreach ($students ?? $this->misStudents() as $i => $student) {
            $values["A{$row}"] = (string) ($i + 1);
            foreach (['D', 'H', 'V', 'Y', 'AB'] as $j => $column) {
                $values["{$column}{$row}"] = $student[$j];
            }
            $row++;
        }
        $row += 2;
        $values["C{$row}"] = 'Date Printed : ';
        $values["H{$row}"] = '46256';
        $values["AA{$row}"] = 'Page 1 of 1';
        $row++;
        $values["C{$row}"] = 'PARSE - Student';
        $values["J{$row}"] = '0.45917824074074';
        $values["AA{$row}"] = 'OC Computer Generated Form Number 7';

        foreach (array_merge($values, $cells) as $cell => $value) {
            if ($value !== null && $value !== '') {
                $sheet->setCellValueExplicit($cell, $value, DataType::TYPE_STRING);
            }
        }
    }

    /**
     * @param array<string, string|null> $cells
     * @param list<array<int, string>>|null $students
     */
    protected function masterListPath(array $cells = [], ?array $students = null, string $type = 'Xls'): string
    {
        $book = new Spreadsheet();
        $this->fillMasterList($book->getActiveSheet(), $cells, $students);

        return $this->saveMisBook($book, $type);
    }

    protected function saveMisBook(Spreadsheet $book, string $type = 'Xls'): string
    {
        $path = $this->misPath();
        IOFactory::createWriter($book, $type)->save($path);
        $book->disconnectWorksheets();

        return $path;
    }

    protected function misFile(string $contents): string
    {
        file_put_contents($path = $this->misPath(), $contents);

        return $path;
    }

    protected function misUpload(string $path, string $name = 'Section - 1404.xls'): UploadedFile
    {
        return new UploadedFile($path, $name, null, null, true);
    }

    private function misPath(): string
    {
        return $this->misFiles[] = (string) tempnam(sys_get_temp_dir(), 'mis');
    }
}
