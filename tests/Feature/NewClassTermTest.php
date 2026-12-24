<?php

namespace Tests\Feature;

use App\Models\AcademicYear;
use App\Models\Subject;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\BuildsClasses;
use Tests\TestCase;

/** A class added by hand gets a term, so it stops when that term ends. */
class NewClassTermTest extends TestCase
{
    use BuildsClasses;
    use RefreshDatabase;

    private AcademicYear $first;
    private AcademicYear $second;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-09-07 15:00:00', 'Asia/Manila'));
        $this->first = $this->makeTerm(1, true, '2026-08-01', '2026-12-20');
        $this->second = $this->makeTerm(2, false, '2027-01-04', '2027-05-28');
    }

    /** @return array<string, mixed> */
    private function form(string $code, int $semester): array
    {
        return ['code' => $code, 'name' => 'Algorithms', 'year_level' => 2, 'semester' => $semester, 'course' => 'BSCS', 'section' => 'A'];
    }

    /** @return array<string, array{string, string}> */
    public static function roles(): array
    {
        return ['admin' => ['admin', 'admin.subjects'], 'teacher' => ['teacher', 'teacher.subjects']];
    }

    private function userFor(string $role): User
    {
        return $role === 'admin' ? $this->makeAdmin() : $this->makeUser('teacher');
    }

    #[DataProvider('roles')]
    public function test_a_class_of_the_current_semester_starts_in_the_current_term(string $role, string $route): void
    {
        $this->actingAs($this->userFor($role))->post(route("{$route}.store"), $this->form('NEW-1', 1))
            ->assertSessionHasNoErrors()->assertSessionHas('success', fn (string $text): bool => !str_contains($text, 'starts with'));

        $this->assertSame($this->first->id, Subject::where('code', 'NEW-1')->firstOrFail()->academic_year_id);
    }

    #[DataProvider('roles')]
    public function test_a_class_of_a_later_semester_waits_for_its_term_and_the_message_says_so(string $role, string $route): void
    {
        $this->actingAs($this->userFor($role))->post(route("{$route}.store"), $this->form('NEXT-1', 2))
            ->assertSessionHasNoErrors()->assertSessionHas('success', fn (string $text): bool => str_contains($text, 'starts with 2nd Semester 2026-2027'));

        $this->assertSame($this->second->id, Subject::where('code', 'NEXT-1')->firstOrFail()->academic_year_id);
    }

    public function test_a_term_that_is_over_is_never_used(): void
    {
        $this->first->update(['is_current' => false]);
        $this->second->update(['is_current' => true]);
        Carbon::setTestNow(Carbon::parse('2027-02-01 09:00:00', 'Asia/Manila'));

        $this->actingAs($this->makeAdmin())->post(route('admin.subjects.store'), $this->form('LATE-1', 1))->assertSessionHasNoErrors();

        $this->assertNull(Subject::where('code', 'LATE-1')->firstOrFail()->academic_year_id);
    }

    public function test_a_class_keeps_no_term_when_no_term_fits(): void
    {
        $this->actingAs($this->makeAdmin())->post(route('admin.subjects.store'), $this->form('SUM-1', 3))->assertSessionHasNoErrors();
        $this->assertNull(Subject::where('code', 'SUM-1')->firstOrFail()->academic_year_id);

        AcademicYear::query()->update(['is_current' => false]);
        $this->post(route('admin.subjects.store'), $this->form('NONE-1', 1))->assertSessionHasNoErrors();
        $this->assertNull(Subject::where('code', 'NONE-1')->firstOrFail()->academic_year_id);
    }

    #[DataProvider('roles')]
    public function test_the_term_follows_when_the_semester_is_corrected(string $role, string $route): void
    {
        $user = $this->userFor($role);
        $class = $this->makeClass('FIX-1', ['semester' => 2, 'section' => 'A', 'academic_year_id' => $this->second->id, 'instructor_id' => $role === 'teacher' ? $user->id : null]);

        $this->actingAs($user)->put(route("{$route}.update", $class), $this->form('FIX-1', 1))->assertSessionHasNoErrors();

        $this->assertSame($this->first->id, $class->fresh()->academic_year_id);
    }

    #[DataProvider('roles')]
    public function test_other_edits_leave_the_term_alone(string $role, string $route): void
    {
        $user = $this->userFor($role);
        $lastYear = AcademicYear::create(['name' => '2025-2026', 'semester' => 1, 'start_date' => '2025-08-01', 'end_date' => '2025-12-20', 'is_current' => false]);
        $owner = ['section' => 'A', 'instructor_id' => $role === 'teacher' ? $user->id : null];
        $past = $this->makeClass('PAST-1', $owner + ['academic_year_id' => $lastYear->id]);
        $old = $this->makeClass('OLD-1', $owner);

        $this->actingAs($user)->put(route("{$route}.update", $past), $this->form('PAST-1', 1))->assertSessionHasNoErrors();
        $this->put(route("{$route}.update", $old), $this->form('OLD-1', 2))->assertSessionHasNoErrors();

        $this->assertSame($lastYear->id, $past->fresh()->academic_year_id);
        $this->assertNull($old->fresh()->academic_year_id);
    }

    public function test_forms_start_on_the_current_semester_and_offer_summer(): void
    {
        $this->first->update(['is_current' => false]);
        $summer = $this->makeTerm(3, true, '2027-06-01', '2027-07-20');
        $selected = '/<option value="3"\s+selected\s*>\s*Summer/';

        $this->assertMatchesRegularExpression($selected, (string) $this->actingAs($this->makeAdmin())->get(route('admin.subjects.create'))->assertOk()->getContent());

        $this->flushSession();
        $teacher = $this->makeUser('teacher');
        $class = $this->makeClass('SUM-1', ['semester' => 3, 'academic_year_id' => $summer->id, 'instructor_id' => $teacher->id]);
        $this->assertMatchesRegularExpression($selected, (string) $this->actingAs($teacher)->get(route('teacher.subjects.create'))->assertOk()->getContent());
        $this->assertMatchesRegularExpression($selected, (string) $this->get(route('teacher.subjects.edit', $class))->assertOk()->getContent());
    }
}
