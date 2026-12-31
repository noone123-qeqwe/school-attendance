<?php

namespace App\Exports;

use App\Support\ActivityLabel;
use App\Traits\SanitizesExport;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Maatwebsite\Excel\Concerns\FromQuery;
use Maatwebsite\Excel\Concerns\WithChunkReading;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;
use Maatwebsite\Excel\Concerns\WithStyles;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

class ActivityLogExport implements FromQuery, WithChunkReading, WithHeadings, WithMapping, WithStyles, ShouldAutoSize
{
    use SanitizesExport;

    /**
     * Keys containing credentials, tokens, biometric/device secrets, or student PII coordinates.
     *
     * @var array<int, string>
     */
    public const SENSITIVE_KEYS = [
        'password',
        'remember_token',
        'kiosk_pin',
        'rfid_tag',
        'session_code',
        'attachments',
        'latitude',
        'longitude',
        'last_latitude',
        'last_longitude',
        'device_id',
        'token',
        'secret',
        'otp',
        'recovery_codes',
        'public_key',
    ];

    protected Builder $query;

    /** Names for the rows being written, read once per batch. */
    private ?ActivityLabel $label = null;

    public function __construct(Builder $query)
    {
        $this->query = $query;
    }

    public function query(): Builder
    {
        return $this->query;
    }

    public function chunkSize(): int
    {
        return 500;
    }

    /** Called with each batch, so the names take a few queries and not one per row. */
    public function prepareRows($rows): Collection
    {
        $rows = collect($rows);
        $this->label = new ActivityLabel($rows);

        return $rows;
    }

    public static function isSensitiveKey(string $key): bool
    {
        $lowerKey = strtolower($key);
        if (in_array($lowerKey, self::SENSITIVE_KEYS, true)) {
            return true;
        }

        foreach (['password', 'secret', 'token', 'credential', 'private_key', 'recovery_code'] as $needle) {
            if (str_contains($lowerKey, $needle)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Recursively redact sensitive keys from activity log property payloads.
     *
     * @param  array<string|int, mixed>  $properties
     * @return array<string|int, mixed>
     */
    public static function redactProperties(array $properties): array
    {
        $cleaned = [];
        foreach ($properties as $key => $value) {
            if (self::isSensitiveKey((string) $key)) {
                $cleaned[$key] = '[REDACTED]';
                continue;
            }
            if (is_array($value)) {
                $cleaned[$key] = self::redactProperties($value);
                continue;
            }
            $cleaned[$key] = $value;
        }

        return $cleaned;
    }

    public function headings(): array
    {
        return ['Time', 'User Name', 'User Email', 'Action', 'About', 'IP Address', 'Changes'];
    }

    public function map($row): array
    {
        $label = $this->label ?? new ActivityLabel(collect([$row]));
        $props = self::redactProperties($row->properties?->toArray() ?? []);
        $shown = $label->readable($props);
        $old = is_array($shown['old'] ?? null) ? $shown['old'] : [];
        $new = is_array($shown['attributes'] ?? null) ? $shown['attributes'] : [];
        $text = static fn ($value): string => match (true) {
            $value === null || $value === '' => 'none',
            is_array($value) => (string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            // Stored codes such as "warning_consecutive_3" read as words.
            is_string($value) && preg_match('/^[a-z0-9]+(_[a-z0-9]+)+$/', $value) === 1 => Str::ucfirst(str_replace('_', ' ', $value)),
            default => (string) $value,
        };

        $changes = [];
        foreach ($new + $old as $key => $_) {
            $name = Str::ucfirst(str_replace('_', ' ', (string) $key));
            $changes[] = match (true) {
                ! array_key_exists($key, $new) => "{$name}: {$text($old[$key])}",
                array_key_exists($key, $old) => "{$name}: {$text($old[$key])} to {$text($new[$key])}",
                default => "{$name}: {$text($new[$key])}",
            };
        }
        if ($changes === []) {
            foreach (array_diff_key($shown, array_flip(['attributes', 'old', 'ip'])) as $key => $value) {
                $changes[] = Str::ucfirst(str_replace('_', ' ', (string) $key)).': '.$text($value);
            }
        }

        return [
            $row->created_at ? $row->created_at->timezone('Asia/Manila')->format('Y-m-d H:i:s') : '',
            $this->sanitizeField($row->causer->name ?? 'System'),
            $this->sanitizeField($row->causer->email ?? ''),
            $this->sanitizeField($label->for($row)),
            $this->sanitizeField((string) $label->about($row)),
            $this->sanitizeField(is_string($props['ip'] ?? null) ? $props['ip'] : ''),
            $this->sanitizeField(implode('; ', $changes)),
        ];
    }

    public function styles(Worksheet $sheet)
    {
        return [
            1 => [
                'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
                'fill' => ['fillType' => 'solid', 'startColor' => ['rgb' => '4F46E5']],
            ],
        ];
    }
}
