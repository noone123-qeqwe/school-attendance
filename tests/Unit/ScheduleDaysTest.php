<?php

namespace Tests\Unit;

use App\Support\ScheduleDays;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ScheduleDaysTest extends TestCase
{
    /** @return array<string, array{string, list<string>}> */
    public static function dayTexts(): array
    {
        return [
            'letters' => ['MWF', ['Monday', 'Wednesday', 'Friday']],
            'tuesday and thursday' => ['TTH', ['Tuesday', 'Thursday']],
            'tuesday and thursday, two letters' => ['TUTH', ['Tuesday', 'Thursday']],
            'monday and thursday' => ['MTH', ['Monday', 'Thursday']],
            'saturday' => ['SAT', ['Saturday']],
            'saturday letter' => ['S', ['Saturday']],
            'sunday is not saturday' => ['SUN', ['Sunday']],
            'sunday letter used by the admin form' => ['U', ['Sunday']],
            'full names' => ['Monday, Wednesday', ['Monday', 'Wednesday']],
            'joined short names' => ['MONWED', ['Monday', 'Wednesday']],
            'slash and lower case' => ['tue/thu', ['Tuesday', 'Thursday']],
            'four letter names add no saturday' => ['Tues & Thurs', ['Tuesday', 'Thursday']],
            'repeated days' => ['M M W', ['Monday', 'Wednesday']],
            'blank' => ['   ', []],
        ];
    }

    /** @param list<string> $expected */
    #[DataProvider('dayTexts')]
    public function test_it_reads_the_day_text(string $text, array $expected): void
    {
        $this->assertSame($expected, ScheduleDays::parse($text));
    }
}
