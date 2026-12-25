<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\TestResponse;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\BuildsClasses;
use Tests\Concerns\BuildsMisFiles;
use Tests\TestCase;

/** Importing student and teacher lists from Excel and CSV files. */
class RosterImportTest extends TestCase
{
    use BuildsClasses;
    use BuildsMisFiles;
    use RefreshDatabase;

    private const HEADINGS = ['Name', 'Student Number', 'Email', 'Course', 'Year Level', 'Semester', 'Section', 'Password'];
    private const JOSE = ['Peñaflor, Jose', '2411002', 'jose.sample@gmail.com', 'BSCS', '3', '1', '3A', 'Wz4$nB8!cYu6Hd'];

    private function import(string $path, string $kind = 'students', string $name = 'list.csv'): TestResponse
    {
        $admin = User::where('role', 'admin')->first() ?? $this->makeUser('admin', ['admin_sub_role' => 'admin', 'section' => null]);

        return $this->actingAs($admin)->withSession([
            'admin_2fa_verified' => true, 'admin_2fa_user_id' => $admin->id, 'admin_2fa_verified_at' => now()->timestamp,
        ])->post(route("admin.{$kind}.import"), ['csv_file' => new UploadedFile($path, $name, null, null, true)]);
    }

    /** @param list<list<string>> $rows */
    private function csv(array $rows, string $separator = ','): string
    {
        $lines = array_map(static fn (array $row): string => implode($separator, array_map(
            static fn (string $cell): string => '"' . str_replace('"', '""', $cell) . '"', $row)), $rows);

        return implode("\r\n", $lines) . "\r\n";
    }

    /** @param list<list<string>> $rows */
    private function excel(array $rows, string $type): string
    {
        $book = new Spreadsheet();
        // Numbers are typed as numbers, as a person would do in Excel.
        $book->getActiveSheet()->fromArray($rows);

        return $this->saveMisBook($book, $type);
    }

    /** @return array<int, string> */
    private function skipped(TestResponse $response): array
    {
        return $response->getSession()->get('import_report')['skipped'] ?? [];
    }

    /** @return array<string, array{string}> */
    public static function formats(): array
    {
        return array_combine($names = ['xlsx', 'xls', 'utf8', 'utf8 with mark', 'ansi', 'semicolon', 'tab', 'utf16', 'sep line', 'blank first lines', 'title above'],
            array_map(static fn (string $name): array => [$name], $names));
    }

    #[DataProvider('formats')]
    public function test_a_student_list_is_read_the_same_from_every_format(string $format): void
    {
        $rows = [self::HEADINGS, self::JOSE];
        $text = $this->csv($rows);
        $path = match ($format) {
            'xlsx' => $this->excel($rows, 'Xlsx'),
            'xls' => $this->excel($rows, 'Xls'),
            'utf8' => $this->misFile($text),
            'utf8 with mark' => $this->misFile("\xEF\xBB\xBF" . $text),
            'ansi' => $this->misFile((string) mb_convert_encoding($text, 'Windows-1252', 'UTF-8')),
            'semicolon' => $this->misFile($this->csv($rows, ';')),
            'tab' => $this->misFile($this->csv($rows, "\t")),
            'utf16' => $this->misFile("\xFF\xFE" . mb_convert_encoding($this->csv($rows, "\t"), 'UTF-16LE', 'UTF-8')),
            'sep line' => $this->misFile("sep=;\r\n" . $this->csv($rows, ';')),
            'blank first lines' => $this->misFile("\r\n\r\n" . $text),
            'title above' => $this->excel([['Class list 3A'], [], ...$rows], 'Xlsx'),
        };

        $this->import($path)->assertSessionHas('success');

        $student = User::where('email', 'jose.sample@gmail.com')->sole();
        $this->assertSame(['Peñaflor, Jose', '2411002', 'BSCS', '3', '1', '3A'], [$student->name, $student->student_number,
            $student->course, (string) $student->year_level, (string) $student->semester, $student->section]);
        $this->assertTrue((bool) $student->must_change_password);
    }

    public function test_headings_may_be_written_in_other_ways(): void
    {
        $this->import($this->misFile($this->csv([
            ['Full Name', 'Student No.', 'E-mail Address', 'Program', 'Year', 'Sem.', 'Section', 'Password'], self::JOSE,
        ])))->assertSessionHas('success');

        $this->assertSame('2411002', User::where('email', 'jose.sample@gmail.com')->sole()->student_number);
    }

    /** @return array<string, array{string}> */
    public static function badNumbers(): array
    {
        return ['letter' => ['24J1002'], 'six digits' => ['241100'], 'shortened by Excel' => ['2.41E+06'], 'no sequence' => ['2400000']];
    }

    #[DataProvider('badNumbers')]
    public function test_a_wrong_student_number_is_never_saved(string $number): void
    {
        $existing = $this->makeUser('student', ['student_number' => '2411003', 'name' => 'Carla Reyes', 'email' => 'carla.sample@gmail.com']);
        $new = self::JOSE;
        $new[1] = $number;

        $response = $this->import($this->misFile($this->csv([self::HEADINGS, $new, ['Carla Changed', $number, 'carla.sample@gmail.com']])));

        $response->assertSessionHas('error');
        $this->assertStringContainsString('7 digits', implode(' ', $this->skipped($response)));
        $this->assertStringContainsString('Row 2', $this->skipped($response)[0]);
        $this->assertFalse(User::where('email', 'jose.sample@gmail.com')->exists());
        $this->assertSame(['2411003', 'Carla Reyes'], [$existing->fresh()->student_number, $existing->fresh()->name]);
    }

    public function test_an_older_account_can_still_be_updated_with_the_number_it_has(): void
    {
        $student = $this->makeUser('student', ['student_number' => '20260001', 'email' => 'older.sample@gmail.com']);

        $this->import($this->misFile($this->csv([['Name', 'Student Number', 'Email'], ['New Name', '20260001', 'older.sample@gmail.com']])))
            ->assertSessionHas('success');

        $this->assertSame('New Name', $student->fresh()->name);
    }

    public function test_a_damaged_name_does_not_replace_a_correct_one(): void
    {
        $student = $this->makeUser('student', ['student_number' => '2411002', 'name' => 'Jose Peñaflor', 'email' => 'jose.sample@gmail.com']);

        foreach (['Jose Pe?aflor', 'Jose Pe¤aflor', "Jose Pe\u{FFFD}aflor"] as $name) {
            $response = $this->import($this->misFile($this->csv([['Name', 'Student Number', 'Email'], [$name, '2411002', 'jose.sample@gmail.com']])));
            $this->assertStringContainsString('damaged', $this->skipped($response)[0]);
        }

        $this->assertSame('Jose Peñaflor', $student->fresh()->name);
    }

    public function test_what_could_not_be_used_is_reported(): void
    {
        $rows = [
            [...self::HEADINGS, 'Favourite colour'],
            ['Santos, Ana', '', 'anasantos@gmail.com', 'BSCS', '5', 'First Semester', '3A', 'Kx7#mQ2!vRt9Lp', 'Blue'],
            ['Reyes, Carla', '2411003', 'carla.sample@gmail.com', 'BSCS', '3rd year', '2nd', '3A', 'weak', ''],
            ['', '2411004', 'noname@gmail.com', '', '', '', '', '', ''],
            ['Cruz, Leo', '2411005', 'not-an-email', '', '', '', '', '', ''],
        ];
        $response = $this->import($this->misFile($this->csv($rows)))->assertSessionHas('success');

        $ana = User::where('email', 'anasantos@gmail.com')->sole();
        $this->assertSame('1', (string) $ana->semester);
        $this->assertNull($ana->year_level);
        $skipped = $this->skipped($response);
        $this->assertCount(3, $skipped);
        $this->assertStringContainsString('Row 3 (Reyes, Carla)', $skipped[0]);
        $this->assertStringContainsString('password', $skipped[0]);
        $this->assertStringContainsString('name is missing', $skipped[1]);
        $this->assertStringContainsString('Gmail', $skipped[2]);
        $notes = implode(' ', $response->getSession()->get('import_report')['notes']);
        $this->assertStringContainsString('Favourite colour', $notes);
        $this->assertStringContainsString('Year level "5"', $notes);
        $this->assertStringContainsString($ana->student_number, $notes);
        $this->assertStringNotContainsString('Kx7#mQ2!vRt9Lp', (string) json_encode($response->getSession()->get('import_report')));

        $this->get(route('admin.students'))->assertOk()->assertSee('Row 3 (Reyes, Carla)')->assertSee('Favourite colour');
        $this->get(route('admin.students'))->assertOk()->assertDontSee('Row 3 (Reyes, Carla)');
    }

    public function test_names_in_the_report_are_shown_as_text(): void
    {
        $this->import($this->misFile($this->csv([['Name', 'Email'], ['<script>alert(1)</script>', 'bad']])));

        $this->get(route('admin.students'))->assertOk()->assertDontSee('<script>alert(1)</script>', false)->assertSee('&lt;script&gt;alert(1)', false);
    }

    /** @return array<string, array{string, string}> */
    public static function refused(): array
    {
        return [
            'pdf' => ['%PDF-1.7 text', 'PDF'],
            'empty' => ["  \r\n", 'empty'],
            'no table' => ["Hello, this is a letter.\nNo table here.\n", 'headings'],
            'headings only' => ["Name,Email\r\n", 'no rows'],
            'web page' => ['<html><table><tr><td>Name</td><td>Email</td></tr></table></html>', 'web page'],
        ];
    }

    #[DataProvider('refused')]
    public function test_a_file_without_a_list_says_why(string $contents, string $reason): void
    {
        $this->import($this->misFile($contents))->assertSessionHas('error', fn (string $message) => str_contains($message, $reason));
    }

    public function test_more_than_500_rows_are_refused_and_nothing_is_saved(): void
    {
        $rows = [self::HEADINGS, self::JOSE];
        for ($i = 0; $i < 500; $i++) {
            $rows[] = ["Student {$i}", (string) (2500001 + $i), "student{$i}@gmail.com", '', '', '', '', ''];
        }

        $this->import($this->misFile($this->csv($rows)))->assertSessionHas('error', fn (string $message) => str_contains($message, '500'));
        $this->assertFalse(User::where('role', 'student')->exists());
    }

    public function test_teachers_can_be_imported_from_excel(): void
    {
        $response = $this->import($this->excel([
            ['Full Name', 'Employee No.', 'Email', 'Department', 'Position', 'Password'],
            ['Pedro Peña', 'FAC-9001', 'pedro.sample@gmail.com', 'CCS', 'Instructor', 'Kx7#mQ2!vRt9Lp'],
            ['Maria Pe?a', 'FAC-9002', 'maria.sample@gmail.com', 'CCS', 'Instructor', 'Wz4$nB8!cYu6Hd'],
        ], 'Xlsx'), 'teachers', 'teachers.xlsx')->assertSessionHas('success');

        $teacher = User::where('role', 'teacher')->sole();
        $this->assertSame(['Pedro Peña', 'FAC-9001', 'CCS'], [$teacher->name, $teacher->employee_id, $teacher->department]);
        $this->assertCount(1, $this->skipped($response));
        $this->get(route('admin.teachers'))->assertOk()->assertSee('Row 3 (Maria Pe?a)');
    }

    public function test_an_employee_id_that_excel_shortened_is_not_saved(): void
    {
        $response = $this->import($this->misFile($this->csv([
            ['Name', 'Employee ID', 'Email', 'Password'], ['Leo Cruz', '9.01E+05', 'leocruz@gmail.com', 'Kx7#mQ2!vRt9Lp'],
        ])), 'teachers')->assertSessionHas('error');

        $this->assertStringContainsString('9.01E+05', $this->skipped($response)[0]);
        $this->assertFalse(User::where('role', 'teacher')->exists());
    }

    /** @return array<string, array{string, list<string>, list<string>}> */
    public static function sharedDetails(): array
    {
        $ana = ['Ana Uno', '2411011', 'anauno@gmail.com', 'Kx7#mQ2!vRt9Lp'];

        return [
            'students, same number' => ['students', $ana, ['Bea Dos', '2411011', 'beados@gmail.com', 'Wz4$nB8!cYu6Hd']],
            'students, same email' => ['students', $ana, ['Bea Dos', '2411012', 'anauno@gmail.com', 'Wz4$nB8!cYu6Hd']],
            'teachers, same ID' => ['teachers', $ana, ['Bea Dos', '2411011', 'beados@gmail.com', 'Wz4$nB8!cYu6Hd']],
            'teachers, same email' => ['teachers', $ana, ['Bea Dos', '2411012', 'anauno@gmail.com', 'Wz4$nB8!cYu6Hd']],
        ];
    }

    /**
     * @param list<string> $first
     * @param list<string> $second
     */
    #[DataProvider('sharedDetails')]
    public function test_a_second_person_in_the_file_never_takes_over_the_account_of_the_first(string $kind, array $first, array $second): void
    {
        $heading = $kind === 'students' ? 'Student Number' : 'Employee ID';
        $path = $this->misFile($this->csv([['Name', $heading, 'Email', 'Password'], $first, $second]));

        // The second time the first person already has an account.
        foreach ([1, 2] as $time) {
            $response = $this->import($path, $kind)->assertSessionHas('success');

            $person = User::where('role', rtrim($kind, 's'))->sole();
            $this->assertSame(array_slice($first, 0, 3), [$person->name, $person->student_number ?? $person->employee_id, $person->email]);
            $this->assertStringContainsString('row 2', $this->skipped($response)[0]);
        }
    }

    public function test_the_same_person_twice_in_the_file_is_fine(): void
    {
        $rows = [['Name', 'Student Number', 'Email', 'Password'], ['Ana Uno', '2411011', 'anauno@gmail.com', 'Kx7#mQ2!vRt9Lp']];

        $response = $this->import($this->misFile($this->csv([...$rows, $rows[1]])));

        $this->assertSame([], $this->skipped($response));
        $this->assertSame(1, User::where('role', 'student')->count());
    }

    public function test_line_breaks_and_double_spaces_in_a_cell_become_one_space_but_a_password_is_kept(): void
    {
        $this->import($this->misFile($this->csv([['Name', 'Student Number', 'Email', 'Password'], ["Ramos,\n Eli", '2411016', 'eliramos@gmail.com', 'aB3,"x  Y9!kLm#4']])));

        $student = User::where('email', 'eliramos@gmail.com')->sole();
        $this->assertSame('Ramos, Eli', $student->name);
        $this->assertTrue(Hash::check('aB3,"x  Y9!kLm#4', $student->password));
    }

    /** @return array<string, array{string, string, string, bool}> Kind, name in the file, email in the file, whether the account changes */
    public static function rowsWithAKnownNumber(): array
    {
        return [
            'student, other name and email' => ['students', 'Cruz, Leo', 'leocruz@gmail.com', false],
            'student, corrected email' => ['students', 'Ana B. Santos', 'ana.correct@gmail.com', true],
            'student, corrected email and surname first' => ['students', 'SANTOS, ANA', 'ana.correct@gmail.com', true],
            'student, corrected email and full middle name' => ['students', 'Ana Bautista Santos', 'ana.correct@gmail.com', true],
            'student, corrected name' => ['students', 'Ana Santos Reyes', 'ana.old@gmail.com', true],
            'teacher, other name and email' => ['teachers', 'Leo Cruz', 'leocruz@gmail.com', false],
            'teacher, corrected email and a title' => ['teachers', 'Dr. Ana Santos', 'ana.correct@gmail.com', true],
            'teacher, corrected name' => ['teachers', 'Ana Santos Reyes', 'ana.old@gmail.com', true],
        ];
    }

    #[DataProvider('rowsWithAKnownNumber')]
    public function test_a_mistyped_number_does_not_change_the_account_of_someone_else(string $kind, string $name, string $email, bool $changes): void
    {
        $role = rtrim($kind, 's');
        $column = $kind === 'students' ? 'student_number' : 'employee_id';
        $account = $this->makeUser($role, [$column => '2411001', 'name' => 'Ana B. Santos', 'email' => 'ana.old@gmail.com']);
        $heading = $kind === 'students' ? 'Student Number' : 'Employee ID';

        $response = $this->import($this->misFile($this->csv([['Name', $heading, 'Email', 'Password'], [$name, '2411001', $email, 'Kx7#mQ2!vRt9Lp']])), $kind);

        $account->refresh();
        $this->assertSame(1, User::where('role', $role)->count());
        if ($changes) {
            $this->assertSame([], $this->skipped($response));
            $this->assertSame($email, $account->email);
            $this->assertSame(User::make(['name' => $name])->name, $account->name);
        } else {
            $this->assertSame(['Ana B. Santos', 'ana.old@gmail.com'], [$account->name, $account->email]);
            $this->assertStringContainsString('belongs to Ana B. Santos', $this->skipped($response)[0]);
        }
    }
}
