<?php

namespace App\Services\MisImport;

use Illuminate\Support\Str;

/**
 * Compares names printed by MIS ("Surname, First M.") with account names ("First Middle Surname").
 * Capitals, accents, periods and extra spaces do not matter.
 */
final class MisNames
{
    public const SAME = 'same';
    public const UNCLEAR = 'unclear';
    public const DIFFERENT = 'different';

    private const SUFFIXES = ['jr', 'sr', 'ii', 'iii', 'iv'];
    private const NOBODY = ['', 'tba', 'tbd', 'na', 'none', 'staff', 'unknown', 'vacant', 'tobeannounced', 'tobeassigned', 'noteacher'];
    private const TITLES = ['mr', 'mrs', 'ms', 'miss', 'dr', 'dra', 'engr', 'prof', 'atty', 'arch', 'sir', 'maam'];

    /** @return self::SAME|self::UNCLEAR|self::DIFFERENT */
    public static function compare(string $printed, string $account): string
    {
        $printed = self::longForm($printed);
        $account = self::longForm($account);
        if (!str_contains($printed, ',')) {
            return self::compareWords(self::words($printed), self::words($account));
        }

        [$surname, $given, $suffix] = self::parts($printed);
        $first = $given;
        $middle = count($first) > 1 && strlen((string) end($first)) === 1 ? array_pop($first) : null;

        if (str_contains($account, ',')) {
            [$accountSurname, $rest, $accountSuffix] = self::parts($account);
            $sameSurname = implode('', $accountSurname) === implode('', $surname);
        } else {
            [$words, $accountSuffix] = self::withoutSuffix(self::words($account));
            [$sameSurname, $rest] = self::cutSurname($words, implode('', $surname));
        }

        // "Maria Theresa" may use only "Theresa" in the account. Initials say too little.
        $shared = array_filter(array_intersect($first, $rest), fn (string $word): bool => strlen($word) > 1);
        if (!$sameSurname || $surname === [] || $first === [] || ($rest !== [] && $rest[0] !== $first[0] && $shared === [])) {
            return self::DIFFERENT;
        }
        if (array_slice($rest, 0, count($first)) !== $first || $suffix !== $accountSuffix) {
            return self::UNCLEAR;
        }

        $accountMiddle = $rest[count($first)] ?? null;

        return $middle === null || $accountMiddle === null || $accountMiddle[0] === $middle ? self::SAME : self::UNCLEAR;
    }

    /**
     * Without a comma it is not clear which word is the surname, so other than the exact name is never the same.
     *
     * @param list<string> $printed
     * @param list<string> $account
     */
    private static function compareWords(array $printed, array $account): string
    {
        if ($printed === $account) {
            return $printed !== [] ? self::SAME : self::DIFFERENT;
        }
        $full = function (array $words): array {
            $words = array_filter($words, fn (string $word): bool => strlen($word) > 1);
            sort($words);

            return $words;
        };

        return count($full($printed)) > 1 && $full($printed) === $full($account) ? self::UNCLEAR : self::DIFFERENT;
    }

    /** "Ma." is the usual short form of Maria. */
    private static function longForm(string $name): string
    {
        return (string) preg_replace('/\bma\./iu', 'Maria ', $name);
    }

    /** The printed teacher. Empty when the file says that there is none yet, so "TBA" never becomes a person. */
    public static function teacher(mixed $printed): string
    {
        $name = trim(is_scalar($printed) ? (string) $printed : '');

        return in_array(MisValues::key($name), self::NOBODY, true) ? '' : $name;
    }

    /** The same text for the same printed teacher, with or without a title. */
    public static function teacherKey(string $printed): string
    {
        return implode(' ', self::untitled($printed));
    }

    /** Only a hint for the admin who links the name. It never assigns anyone. */
    public static function looksLikeTeacher(string $printed, string $account): bool
    {
        $a = self::withoutSuffix(self::untitled($printed))[0];
        $b = self::withoutSuffix(self::untitled($account))[0];

        return $a !== [] && $b !== [] && $a[0] === $b[0] && end($a) === end($b);
    }

    /** Whether two names can belong to one person, in any order and with or without a middle name or title. */
    public static function maySamePerson(string $a, string $b): bool
    {
        return self::compare($a, $b) !== self::DIFFERENT
            || self::compare($b, $a) !== self::DIFFERENT
            || self::looksLikeTeacher($a, $b);
    }

    /** The last word of the surname, to look up accounts that may have the same name. */
    public static function lastWord(string $name): string
    {
        $words = self::withoutSuffix(self::words(str_contains($name, ',') ? explode(',', $name, 2)[0] : $name))[0];

        return (string) end($words);
    }

    /** A wrong number is remembered only together with the name printed beside it. */
    public static function studentKey(string $number, string $name): string
    {
        return mb_substr(MisValues::key($number) . '|' . implode(' ', self::words($name)), 0, 191);
    }

    /** @return array{list<string>, list<string>, string} Surname, given names, suffix */
    private static function parts(string $name): array
    {
        [$surname, $given] = explode(',', $name, 2);
        [$surname, $suffix] = self::withoutSuffix(self::words($surname));
        [$given, $givenSuffix] = self::withoutSuffix(self::words($given));

        return [$surname, $given, $suffix ?: $givenSuffix];
    }

    /**
     * "Dela Cruz" and "De la Cruz" are the same surname.
     *
     * @param list<string> $words
     * @return array{bool, list<string>} Whether the name ends with the surname, and the words before it
     */
    private static function cutSurname(array $words, string $surname): array
    {
        for ($i = count($words) - 1; $i >= 0; $i--) {
            if (implode('', array_slice($words, $i)) === $surname) {
                return [true, array_slice($words, 0, $i)];
            }
        }

        return [false, []];
    }

    /**
     * @param list<string> $words
     * @return array{list<string>, string}
     */
    private static function withoutSuffix(array $words): array
    {
        $suffixes = array_values(array_intersect($words, self::SUFFIXES));

        return [array_values(array_diff($words, self::SUFFIXES)), $suffixes[0] ?? ''];
    }

    /** @return list<string> First name first, without titles */
    private static function untitled(string $name): array
    {
        if (str_contains($name, ',')) {
            [$surname, $given] = explode(',', $name, 2);
            $name = "{$given} {$surname}";
        }

        return array_values(array_diff(self::words($name), self::TITLES));
    }

    /** @return list<string> */
    private static function words(string $name): array
    {
        $text = str_replace(['.', "'"], [' ', ''], strtolower(Str::ascii($name)));

        return preg_split('/[^a-z0-9]+/', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];
    }
}
