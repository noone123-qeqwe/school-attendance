<?php

namespace Tests\Unit;

use App\Services\MisImport\MisNames;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class MisNamesTest extends TestCase
{
    /** @return array<string, array{string, string, string}> */
    public static function students(): array
    {
        return [
            'same' => ['Santos, Ana B.', 'Ana B. Santos', 'same'],
            'full middle name' => ['Santos, Ana B.', 'Ana Bautista Santos', 'same'],
            'no middle name in the account' => ['Santos, Ana B.', 'Ana Santos', 'same'],
            'no middle name in the file' => ['Reyes, Carla', 'Carla M. Reyes', 'same'],
            'ñ typed as n, Jr. moved' => ['Peñaflor, Jose Jr. C.', 'Jose C. Penaflor Jr.', 'same'],
            'surname of several words' => ['Dela Cruz, Juan P.', 'JUAN PEREZ DELA CRUZ', 'same'],
            'account typed surname first' => ['Santos, Ana B.', 'Santos, Ana', 'same'],
            'two first names' => ['Vargas, Michael Angelo V.', 'Michael Angelo Vargas', 'same'],
            'middle initial differs' => ['Santos, Ana B.', 'Ana C. Santos', 'unclear'],
            'one first name missing' => ['Vargas, Michael Angelo V.', 'Michael Vargas', 'unclear'],
            'Jr. on one side only' => ['Santos, Jose Jr. C.', 'Jose C. Santos', 'unclear'],
            'Ma. is short for Maria' => ['Cruz, Ma. Theresa L.', 'Maria Theresa Cruz', 'same'],
            'only the second first name' => ['Cruz, Maria Theresa L.', 'Theresa Cruz', 'unclear'],
            'no comma, surname first' => ['SANTOS ANA B.', 'Ana B. Santos', 'unclear'],
            'no comma, no middle initial' => ['Santos Ana B.', 'Ana Santos', 'unclear'],
            'no comma, someone else' => ['SANTOS ANA B.', 'Ana B. Reyes', 'different'],
            'only the initial is shared' => ['Santos, Ana B.', 'Belen B. Santos', 'different'],
            'other first name' => ['Santos, Ana B.', 'Maria B. Santos', 'different'],
            'other surname' => ['Santos, Ana B.', 'Ana B. Reyes', 'different'],
            'surname used as a middle name' => ['Santos, Ana B.', 'Ana Santos Reyes', 'different'],
        ];
    }

    #[DataProvider('students')]
    public function test_it_compares_student_names(string $file, string $account, string $expected): void
    {
        $this->assertSame($expected, MisNames::compare($file, $account));
    }

    public function test_it_compares_teacher_names_without_titles(): void
    {
        $this->assertSame(MisNames::teacherKey('Mr. Pedro S. Cruz'), MisNames::teacherKey('PEDRO S. CRUZ'));
        $this->assertTrue(MisNames::looksLikeTeacher('Dr. Pedro S. Cruz', 'Pedro Cruz'));
        $this->assertTrue(MisNames::looksLikeTeacher('Engr. Cruz, Pedro S.', 'Pedro Santos Cruz'));
        $this->assertFalse(MisNames::looksLikeTeacher('Mr. Pedro S. Cruz', 'Paula S. Cruz'));
    }
}
