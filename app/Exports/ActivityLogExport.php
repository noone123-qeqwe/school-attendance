<?php

namespace App\Exports;

use App\Traits\SanitizesExport;
use Illuminate\Database\Eloquent\Builder;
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
        return [
            'Time',
            'User Name',
            'User Email',
            'Action',
            'Resource',
            'IP Address',
            'Changes',
        ];
    }

    public function map($row): array
    {
        $props = self::redactProperties($row->properties?->toArray() ?? []);
        $changes = '';

        if (isset($props['attributes']) && is_array($props['attributes'])) {
            $attr = $props['attributes'];
            $old = is_array($props['old'] ?? null) ? $props['old'] : [];
            $changeList = [];
            foreach ($attr as $key => $val) {
                if (self::isSensitiveKey((string) $key)) {
                    continue;
                }
                $oldVal = array_key_exists($key, $old)
                    ? (is_array($old[$key]) ? json_encode($old[$key]) : (string) $old[$key])
                    : 'N/A';
                $newVal = is_array($val) ? json_encode($val) : (string) $val;
                $changeList[] = "{$key}: {$oldVal} -> {$newVal}";
            }
            $changes = implode(', ', $changeList);
        } else {
            $extra = array_diff_key($props, array_flip(['attributes', 'old', 'ip']));
            if ($extra !== []) {
                $parts = [];
                foreach ($extra as $key => $val) {
                    $formatted = is_array($val) ? json_encode($val) : (string) $val;
                    $parts[] = "{$key}: {$formatted}";
                }
                $changes = implode(', ', $parts);
            }
        }

        return [
            $row->created_at ? $row->created_at->format('Y-m-d H:i:s') : 'N/A',
            $this->sanitizeField($row->causer->name ?? 'System'),
            $this->sanitizeField($row->causer->email ?? 'System Process'),
            $this->sanitizeField(ucfirst((string) $row->description)),
            $this->sanitizeField($row->subject_type ? (class_basename($row->subject_type) . ($row->subject_id ? " #{$row->subject_id}" : '')) : 'N/A'),
            $this->sanitizeField(is_string($props['ip'] ?? null) && $props['ip'] !== '' ? $props['ip'] : 'N/A'),
            $this->sanitizeField($changes),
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
