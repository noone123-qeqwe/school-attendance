<?php

namespace App\Services\RosterImport;

/** What an import of students or teachers could not use, for the administrator. Never holds passwords. */
class RosterReport
{
    /** The report is kept in the session until the next page, so it stays small. */
    private const MAX_LINES = 100;

    /** @var list<string> */
    private array $skipped = [];

    /** @var list<string> */
    private array $notes = [];

    public function skip(int $row, string $name, string $reason): void
    {
        $this->skipped[] = $this->place($row, $name) . ": {$reason}";
    }

    public function noteRow(int $row, string $name, string $text): void
    {
        $this->note($this->place($row, $name) . ": {$text}");
    }

    public function note(string $text): void
    {
        $this->notes[] = mb_substr($text, 0, 500);
    }

    public function skippedCount(): int
    {
        return count($this->skipped);
    }

    /** @return array{skipped: list<string>, notes: list<string>}|null Null when everything was used */
    public function forPage(): ?array
    {
        return $this->skipped === [] && $this->notes === []
            ? null
            : ['skipped' => $this->shorten($this->skipped), 'notes' => $this->shorten($this->notes)];
    }

    private function place(int $row, string $name): string
    {
        return $name === '' ? "Row {$row}" : "Row {$row} (" . mb_substr($name, 0, 80) . ')';
    }

    /**
     * @param list<string> $lines
     * @return list<string>
     */
    private function shorten(array $lines): array
    {
        $more = count($lines) - self::MAX_LINES;

        return $more > 0 ? [...array_slice($lines, 0, self::MAX_LINES), "And {$more} more."] : $lines;
    }
}
