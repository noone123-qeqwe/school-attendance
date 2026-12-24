<?php

namespace Tests\Unit;

use App\Services\MisImport\MisValues;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class MisValuesTest extends TestCase
{
    /** @return array<string, array{string, array{string, string}|null}> */
    public static function times(): array
    {
        return [
            'both in the morning' => ['10:00 - 11:00 am', ['10:00', '11:00']],
            'morning to afternoon' => ['10:00 - 01:00 pm', ['10:00', '13:00']],
            'both in the afternoon' => ['01:00 - 02:30 pm', ['13:00', '14:30']],
            'ends at noon' => ['11:00 - 12:00 pm', ['11:00', '12:00']],
            'starts at noon' => ['12:00 - 01:00 pm', ['12:00', '13:00']],
            'suffix on both' => ['9:00 AM - 1:30 PM', ['09:00', '13:30']],
            'no spaces' => ['07:30-09:00AM', ['07:30', '09:00']],
            'no suffix' => ['10:00 - 11:00', null],
            'starts and ends together' => ['10:00 - 10:00 am', null],
            'too long' => ['07:00 am - 08:00 pm', null],
            'ends at midnight' => ['11:00 - 12:00 am', null],
            'impossible hour' => ['13:00 - 14:00 pm', null],
            'impossible minute' => ['10:75 - 11:00 am', null],
            'not a time' => ['TBA', null],
        ];
    }

    /** @param array{string, string}|null $expected */
    #[DataProvider('times')]
    public function test_it_reads_class_times(string $text, ?array $expected): void
    {
        $this->assertSame($expected, MisValues::time($text));
    }

    /** @return array<string, array{string, list<string>|null}> */
    public static function days(): array
    {
        return [
            'MWF' => ['MWF', ['Monday', 'Wednesday', 'Friday']],
            'TTH' => ['TTH', ['Tuesday', 'Thursday']],
            'M/TH' => ['M/TH', ['Monday', 'Thursday']],
            'SAT' => ['SAT', ['Saturday']],
            'words' => ['Monday and Tuesday', ['Monday', 'Tuesday']],
            'to be announced' => ['TBA', null],
            'nothing' => [' ', null],
        ];
    }

    /** @param list<string>|null $expected */
    #[DataProvider('days')]
    public function test_it_reads_days_only_when_all_the_text_is_understood(string $text, ?array $expected): void
    {
        $this->assertSame($expected, MisValues::days($text));
    }

    /** @return array<string, array{string, array{semester: int, school_year: string}|null}> */
    public static function terms(): array
    {
        return [
            'first' => ['First  Semester 2026 - 2027', ['semester' => 1, 'school_year' => '2026-2027']],
            'second' => ['2nd Sem. 2026-2027', ['semester' => 2, 'school_year' => '2026-2027']],
            'summer' => ['Summer 2027 - 2028', ['semester' => 3, 'school_year' => '2027-2028']],
            'short, as in the file name' => ['1st  Sem 2026 - 27', ['semester' => 1, 'school_year' => '2026-2027']],
            'year first' => ['S.Y. 2026-2027, Second Semester', ['semester' => 2, 'school_year' => '2026-2027']],
            'short years that do not follow' => ['1st Sem 2026-28', null],
            'a student number is not a year' => ['First 2412209', null],
            'midyear' => ['Midyear 2026-2027', ['semester' => 3, 'school_year' => '2026-2027']],
            'mid-year' => ['Mid-Year Term, 2026 - 2027', ['semester' => 3, 'school_year' => '2026-2027']],
            'years that do not follow' => ['First Semester 2026 - 2029', null],
            'no year' => ['First Semester', null],
        ];
    }

    /** @param array{semester: int, school_year: string}|null $expected */
    #[DataProvider('terms')]
    public function test_it_reads_the_term(string $text, ?array $expected): void
    {
        $this->assertSame($expected, MisValues::term($text));
    }

    public function test_it_reads_year_levels(): void
    {
        $this->assertSame(3, MisValues::yearLevel('3'));
        $this->assertSame(4, MisValues::yearLevel('Fourth Year'));
        $this->assertSame(1, MisValues::yearLevel('1st Year'));
        $this->assertNull(MisValues::yearLevel('Irregular'));
        $this->assertNull(MisValues::yearLevel('9'));
    }

    public function test_label_keys_ignore_case_spacing_and_punctuation(): void
    {
        $this->assertSame('yearlevel', MisValues::key("Year \nLevel"));
        $this->assertSame('studentno', MisValues::key('STUDENT NO.'));
        $this->assertSame('penaflor', MisValues::key('Peñaflor'));
    }

    public function test_it_reads_noon_and_24_hour_times_but_never_guesses_morning_or_afternoon(): void
    {
        $this->assertSame(['11:00', '12:00'], MisValues::time('11:00 - 12:00 nn'));
        $this->assertSame(['10:30', '12:00'], MisValues::time('10:30 am - 12:00 noon'));
        $this->assertSame(['13:00', '14:30'], MisValues::time('13:00 - 14:30'));
        $this->assertSame(['10:00', '13:00'], MisValues::time('10:00-13:00'));
        $this->assertSame(['10:00', '11:00'], MisValues::time('10 - 11 am'));
        $this->assertNull(MisValues::time('10:00 - 11:00'));
        $this->assertNull(MisValues::time('1:00 - 14:00'));
        $this->assertNull(MisValues::time('14:30 - 13:00'));
        $this->assertNull(MisValues::time('13:00 - 24:30'));
        $this->assertNull(MisValues::time('10:00 - 11:00 nn'));
        $this->assertNull(MisValues::time('1 - 2'));
    }
}
