<?php

namespace App\Services\MisImport;

use PhpOffice\PhpSpreadsheet\Cell\Coordinate;

/** The filled cells of one sheet, as text. */
final readonly class MisSheet
{
    /** @param array<int, array<int, string>> $rows Text by row number and column number, both from 1 */
    public function __construct(public string $name, public array $rows)
    {
    }

    public static function address(int $row, int $column): string
    {
        return Coordinate::stringFromColumnIndex($column) . $row;
    }

    /**
     * Texts near the top that can be labels, for the mapping page. Student names ("Surname, First")
     * and numbers are left out.
     *
     * @return list<string>
     */
    public function labels(): array
    {
        $labels = [];
        foreach ($this->rows as $number => $cells) {
            if ($number > 60 || count($labels) >= 80) {
                break;
            }
            foreach ($cells as $text) {
                $label = trim((string) preg_replace('/\s+/u', ' ', $text));
                $key = MisValues::key($label);
                if (strlen($key) > 1 && !ctype_digit($key) && !str_contains($label, ',') && mb_strlen($label) <= 60) {
                    $labels[$key] ??= $label;
                }
            }
        }

        return array_values($labels);
    }
}
