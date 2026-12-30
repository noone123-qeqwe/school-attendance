<?php

namespace Tests\Unit;

use App\Support\Greeting;
use Carbon\Carbon;
use PHPUnit\Framework\TestCase;

class GreetingTest extends TestCase
{
    public function test_the_hours_follow_the_clock_in_manila(): void
    {
        foreach (['00:00' => 'morning', '11:59' => 'morning', '12:00' => 'afternoon', '17:59' => 'afternoon', '18:00' => 'evening'] as $time => $part) {
            $this->assertSame("Good {$part}", Greeting::at(Carbon::parse("2026-12-29 {$time}", 'Asia/Manila')->utc()), $time);
        }
    }

    public function test_people_are_greeted_by_first_name(): void
    {
        foreach ([
            'Juan Dela Cruz' => 'Juan', 'Dela Cruz, Juan P.' => 'Juan', 'Dr. Ana Reyes' => 'Ana', 'Engr Leo Tan' => 'Leo',
            'Juan Cruz, Jr.' => 'Juan', 'Ana Reyes, LPT' => 'Ana', 'Cher' => 'Cher', 'Mr' => 'Mr', '  ' => '',
        ] as $name => $first) {
            $this->assertSame($first, Greeting::firstName($name), $name);
        }
        $this->assertSame('', Greeting::firstName(null));
    }
}
