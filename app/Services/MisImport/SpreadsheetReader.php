<?php

namespace App\Services\MisImport;

use App\Exceptions\MisFileRejected;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Reader\Xls;
use PhpOffice\PhpSpreadsheet\Reader\Xlsx;
use PhpOffice\PhpSpreadsheet\RichText\RichText;
use Throwable;
use ZipArchive;

/** Reads Excel and CSV files as plain text cells. It never runs formulas or follows links. */
class SpreadsheetReader
{
    private const MAX_ROWS = 5000;
    private const MAX_COLUMNS = 100;
    private const MAX_CELLS = 100_000;
    private const MAX_CELL_LENGTH = 500;
    private const MAX_UNZIPPED_BYTES = 20 * 1024 * 1024;

    /** Decides by content, because file names can be wrong. */
    public function format(string $path): string
    {
        $contents = (string) file_get_contents($path);
        if (trim($contents) === '') {
            throw new MisFileRejected('This file is empty.');
        }
        if (str_starts_with($contents, "\xD0\xCF\x11\xE0")) {
            $this->checkOldExcel($contents);

            return 'xls';
        }
        if (str_starts_with($contents, "PK\x03\x04")) {
            $this->checkNewExcel($path);

            return 'xlsx';
        }
        if (str_starts_with($contents, '%PDF') || str_starts_with($contents, "\x89PNG") || str_starts_with($contents, "\xFF\xD8\xFF")) {
            throw new MisFileRejected('PDF files and pictures cannot be read. Upload the list as an Excel or CSV file.');
        }
        $text = $this->toUtf8($contents);
        if (str_contains($text, "\0")) {
            throw new MisFileRejected('This is not an Excel or CSV file.');
        }
        // Some systems and Excel's "Web Page" and "XML" formats write these, often with an .xls name.
        if (preg_match('/^\s*(<(!doctype|html|head|meta|table|style|\?xml|!--)|mime-version:)/i', $text) === 1) {
            throw new MisFileRejected('This file is a web page or XML, not a normal Excel file. Open it in Excel, save it as an Excel Workbook (.xlsx) and upload that file.');
        }

        return 'csv';
    }

    /** @return list<MisSheet> Sheets with at least one filled cell */
    public function read(string $path): array
    {
        $format = $this->format($path);
        $sheets = $format === 'csv' ? $this->readCsv($path) : $this->readExcel($path, $format);
        if ($sheets === []) {
            throw new MisFileRejected('This file is empty.');
        }

        return $sheets;
    }

    private function checkOldExcel(string $contents): void
    {
        $utf16 = static fn (string $text): string => implode("\0", str_split($text));
        if (str_contains($contents, $utf16('EncryptedPackage'))) {
            throw $this->hasPassword();
        }
        if (str_contains($contents, $utf16('_VBA_PROJECT'))) {
            throw new MisFileRejected('This file contains macros. Save it as a normal Excel file and upload it again.');
        }
    }

    private function checkNewExcel(string $path): void
    {
        $zip = new ZipArchive();
        if ($zip->open($path) !== true) {
            throw new MisFileRejected('This file is damaged and cannot be opened.');
        }

        try {
            $size = 0;
            $names = [];
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $entry = $zip->statIndex($i);
                $names[] = strtolower((string) ($entry['name'] ?? ''));
                $size += (int) ($entry['size'] ?? 0);
            }
        } finally {
            $zip->close();
        }

        if (!in_array('xl/workbook.xml', $names, true)) {
            throw new MisFileRejected('This is not an Excel or CSV file.');
        }
        if ($size > self::MAX_UNZIPPED_BYTES) {
            throw $this->tooLarge();
        }
        foreach ($names as $name) {
            if (str_ends_with($name, 'vbaproject.bin')) {
                throw new MisFileRejected('This file contains macros. Save it as a normal Excel file and upload it again.');
            }
            if (str_starts_with($name, 'xl/externallinks/')) {
                throw new MisFileRejected('This file has links to other files. Remove the links and upload it again.');
            }
        }
    }

    /** @return list<MisSheet> */
    private function readExcel(string $path, string $format): array
    {
        $book = null;
        try {
            $reader = $format === 'xls' ? new Xls() : new Xlsx();
            $cells = 0;
            foreach ($reader->listWorksheetInfo($path) as $info) {
                $cells += $info['totalRows'] * $info['totalColumns'];
                if ($info['totalRows'] > self::MAX_ROWS || $cells > self::MAX_CELLS) {
                    throw $this->tooLarge();
                }
            }

            $reader->setReadDataOnly(true);
            $book = $reader->load($path);

            $sheets = [];
            foreach ($book->getAllSheets() as $sheet) {
                $rows = [];
                foreach ($sheet->getCoordinates() as $coordinate) {
                    $cell = $sheet->getCell($coordinate);
                    $this->add($rows, $cell->getRow(),
                        Coordinate::columnIndexFromString($cell->getColumn()), $this->text($cell));
                }
                $this->finish($sheets, $sheet->getTitle(), $rows);
            }

            return $sheets;
        } catch (MisFileRejected $e) {
            throw $e;
        } catch (Throwable $e) {
            if (preg_match('/file ?pass|decryption|encrypt/i', $e->getMessage()) === 1) {
                throw $this->hasPassword($e);
            }
            // The original message can quote cell contents, so only its type is kept.
            throw new MisFileRejected('This file is damaged or is not a normal Excel file.', 0, $e);
        } finally {
            $book?->disconnectWorksheets();
        }
    }

    private function text(Cell $cell): string
    {
        $value = $cell->isFormula() ? $cell->getOldCalculatedValue() : $cell->getValue();

        return match (true) {
            $value instanceof RichText => $value->getPlainText(),
            is_bool($value) => $value ? 'TRUE' : 'FALSE',
            is_scalar($value) => (string) $value,
            default => '',
        };
    }

    /** @return list<MisSheet> */
    private function readCsv(string $path): array
    {
        $text = $this->toUtf8((string) file_get_contents($path));
        $stream = fopen('php://temp', 'r+');
        if ($stream === false) {
            throw new MisFileRejected('This file cannot be read.');
        }
        fwrite($stream, $text);

        $delimiter = ',';
        $widest = 0;
        foreach ([',', ';', "\t", '|'] as $candidate) {
            rewind($stream);
            $columns = 0;
            for ($i = 0; $i < 60 && ($row = fgetcsv($stream, null, $candidate, '"', '')) !== false; $i++) {
                $columns += count($row);
            }
            if ($columns > $widest) {
                [$delimiter, $widest] = [$candidate, $columns];
            }
        }

        rewind($stream);
        $rows = [];
        for ($number = 1; ($row = fgetcsv($stream, null, $delimiter, '"', '')) !== false; $number++) {
            if ($number > self::MAX_ROWS) {
                fclose($stream);
                throw $this->tooLarge();
            }
            foreach (array_slice($row, 0, self::MAX_COLUMNS) as $i => $value) {
                $this->add($rows, $number, $i + 1, (string) $value);
            }
        }
        fclose($stream);

        $sheets = [];
        $this->finish($sheets, 'CSV', $rows);

        return $sheets;
    }

    private function toUtf8(string $contents): string
    {
        return match (true) {
            str_starts_with($contents, "\xEF\xBB\xBF") => mb_scrub(substr($contents, 3), 'UTF-8'),
            str_starts_with($contents, "\xFF\xFE") => (string) mb_convert_encoding(substr($contents, 2), 'UTF-8', 'UTF-16LE'),
            str_starts_with($contents, "\xFE\xFF") => (string) mb_convert_encoding(substr($contents, 2), 'UTF-8', 'UTF-16BE'),
            mb_check_encoding($contents, 'UTF-8') => $contents,
            default => (string) mb_convert_encoding($contents, 'UTF-8', 'Windows-1252'),
        };
    }

    /** @param array<int, array<int, string>> $rows */
    private function add(array &$rows, int $row, int $column, string $text): void
    {
        $text = mb_substr(mb_scrub($text, 'UTF-8'), 0, self::MAX_CELL_LENGTH);
        if (preg_replace('/[\s\x{00A0}]+/u', '', $text) !== '') {
            $rows[$row][$column] = $text;
        }
    }

    /**
     * @param list<MisSheet> $sheets
     * @param array<int, array<int, string>> $rows
     */
    private function finish(array &$sheets, string $name, array $rows): void
    {
        if ($rows === []) {
            return;
        }
        ksort($rows);
        foreach ($rows as &$cells) {
            ksort($cells);
        }
        unset($cells);
        $sheets[] = new MisSheet($name, $rows);
    }

    private function hasPassword(?Throwable $cause = null): MisFileRejected
    {
        return new MisFileRejected('This file has a password. Save it without a password and upload it again.', 0, $cause);
    }

    private function tooLarge(): MisFileRejected
    {
        return new MisFileRejected('This file is too large to read. Split it into smaller files.');
    }
}
