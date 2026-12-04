<?php

namespace App\Traits;

trait SanitizesExport
{
    /**
     * Sanitize a field to prevent CSV / Formula Injection (DDE).
     * Prefixes potentially dangerous characters with a single quote.
     */
    protected function sanitizeField($value)
    {
        if ($value === null || !is_string($value) || $value === '') {
            return $value;
        }

        // Check leading control characters BEFORE ltrim() (ltrim strips \t, \r, \n, \0, \x0B)
        if (in_array($value[0], ["\t", "\r", "\n"], true)) {
            return "'" . $value;
        }

        $trimmed = ltrim($value);
        if ($trimmed === '') {
            return $value;
        }

        $firstChar = $trimmed[0];
        // Characters that can trigger formula / DDE execution in Excel / Calc
        if (in_array($firstChar, ['=', '+', '-', '@', '|', '%'], true)) {
            return "'" . $value;
        }

        return $value;
    }
}
