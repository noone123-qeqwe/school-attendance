<?php

namespace App\Support;

use Carbon\CarbonInterface;

/** The greeting on the home pages: the same hours and the same kind of name for every role. */
class Greeting
{
    /** The same hours are in home.blade.php, for a page that stays open past noon or 6 PM. */
    public static function at(CarbonInterface $time): string
    {
        $hour = $time->copy()->timezone('Asia/Manila')->hour;

        return $hour < 12 ? 'Good morning' : ($hour < 18 ? 'Good afternoon' : 'Good evening');
    }

    /** "Juan" from "Juan Dela Cruz", "Dr. Juan Dela Cruz" or "Dela Cruz, Juan". */
    public static function firstName(?string $name): string
    {
        $name = trim((string) $name);
        if (str_contains($name, ',')) {
            [$surname, $given] = array_map('trim', explode(',', $name, 2));
            // "Juan Cruz, Jr." has no given name after the comma.
            $name = $given !== '' && ! preg_match('/^(?:jr|sr|i{1,3}|iv|v|lpt|phd|ph\.d|maed|mit|rn|cpa)\b/i', $given) ? $given : $surname;
        }
        $words = preg_split('/\s+/', $name) ?: [];
        if (isset($words[1]) && preg_match('/^(?:prof|dr|mr|ms|mrs|engr)\.?$/i', $words[0])) {
            array_shift($words);
        }

        return $words[0] ?? '';
    }
}
