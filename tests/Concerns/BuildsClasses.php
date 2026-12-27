<?php

namespace Tests\Concerns;

use App\Models\AcademicYear;
use App\Models\Subject;
use App\Models\User;
use Illuminate\Support\Facades\DB;

trait BuildsClasses
{
    private int $userSequence = 0;

    /** @param array<string, mixed> $attributes */
    protected function makeUser(string $role, array $attributes = []): User
    {
        $n = ++$this->userSequence;

        return User::forceCreate(array_merge([
            'name' => ucfirst($role) . " {$n}",
            'email' => "{$role}{$n}@gmail.com",
            'password' => bcrypt('password'),
            'role' => $role,
            'student_number' => $role === 'student' ? sprintf('24110%02d', $n) : null,
            'course' => 'BSCS',
            'year_level' => '3',
            'semester' => '1',
            'section' => 'A',
            'is_active' => true,
            'email_verified_at' => '2026-08-01 08:00:00',
            'created_at' => '2026-08-01 08:00:00',
        ], $attributes));
    }

    protected function makeAdmin(): User
    {
        return $this->makeUser('admin', ['admin_sub_role' => 'super_admin', 'section' => null]);
    }

    protected function makeTerm(int $semester, bool $current, string $start, string $end): AcademicYear
    {
        return AcademicYear::create([
            'name' => '2026-2027',
            'semester' => $semester,
            'start_date' => $start,
            'end_date' => $end,
            'is_current' => $current,
        ]);
    }

    /**
     * A class that meets on Mondays from 10:00 to 11:00.
     *
     * @param array<string, mixed> $attributes
     */
    protected function makeClass(string $code, array $attributes = []): Subject
    {
        $subject = Subject::create(array_merge([
            'code' => $code,
            'name' => "Class {$code}",
            'year_level' => 3,
            'semester' => 1,
        ], $attributes));
        $subject->schedules()->create([
            'day' => 'Monday',
            'start_time' => '10:00',
            'end_time' => '11:00',
            'room' => '511',
        ]);
        // The class was on the timetable well before the day a test looks at.
        DB::table('subjects')->where('id', $subject->id)->update(['created_at' => '2026-08-01 08:00:00']);
        DB::table('schedules')->where('subject_id', $subject->id)->update(['created_at' => '2026-08-01 08:00:00']);

        return $subject;
    }

    /** @param array<string, mixed> $attributes */
    protected function makeMisClass(string $section, AcademicYear $term, array $attributes = []): Subject
    {
        return $this->makeClass("WPD-{$section}", array_merge([
            'section' => $section,
            'semester' => $term->semester,
            'academic_year_id' => $term->id,
            'mis_section_no' => $section,
            'mis_subject_code' => 'WPD',
        ], $attributes));
    }

    protected function enroll(User $student, Subject $subject): void
    {
        DB::table('enrollments')->insert([
            'user_id' => $student->id,
            'subject_id' => $subject->id,
            'created_at' => '2026-08-10 08:00:00',
            'updated_at' => '2026-08-10 08:00:00',
        ]);
    }
}
