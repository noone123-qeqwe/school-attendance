<?php

namespace Tests\Feature;

use App\Models\Attendance;
use App\Models\User;
use App\Support\SlowWorkLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\BuildsClasses;
use Tests\TestCase;

class PerformanceTuningTest extends TestCase
{
    use BuildsClasses;
    use RefreshDatabase;

    private function user(string $role): User
    {
        static $n = 0;
        $n++;

        return User::forceCreate([
            "name" => "Test Person {$n}", "email" => "person{$n}@school.test", "password" => "Secret-Pass-123", "role" => $role,
            "is_active" => true, "email_verified_at" => now(),
        ]);
    }

    private function record(User $user, string $code): void
    {
        Attendance::forceCreate(['user_id' => $user->id, 'subject_code' => $code, 'date' => '2026-12-01', 'status' => 'Present', 'excused' => false]);
    }

    public function test_school_wide_counts_still_leave_out_staff_and_deleted_students(): void
    {
        $student = $this->user('student');
        $deleted = $this->user('student');
        $teacher = $this->user('teacher');
        foreach ([$student, $deleted, $teacher] as $i => $user) {
            $this->record($user, 'T' . $i);
        }
        DB::table('users')->where('id', $deleted->id)->update(['deleted_at' => now()]);

        $joined = Attendance::query()->join('users', 'users.id', '=', 'attendances.user_id')
            ->where('users.role', 'student')->whereNull('users.deleted_at')->count();

        $this->assertSame(1, $joined);
        $this->assertSame($joined, Attendance::query()->ofStudents()->count());
    }

    public function test_excel_rows_keep_the_order_and_limit_of_the_list(): void
    {
        $student = $this->user('student');
        foreach ([3, 1, 5, 2, 4] as $day) {
            Attendance::forceCreate(['user_id' => $student->id, 'subject_code' => 'T1', 'date' => "2026-12-0{$day}", 'status' => 'Present', 'excused' => false]);
        }
        $reports = app(\App\Services\AttendanceReportService::class);

        $rows = $reports->recordsInOrder($reports->recordsQuery([]), 4);

        $this->assertSame($reports->recordsQuery([])->limit(4)->pluck('id')->all(), $rows->pluck('id')->all());
        $this->assertTrue($rows->first()->relationLoaded('user'));
    }

    public function test_the_school_wide_list_has_its_index(): void
    {
        $this->assertContains('perf_att_date_subj_cover_idx', array_column(Schema::getIndexes('attendances'), 'name'));
    }

    public function test_the_newest_records_are_read_from_an_index_instead_of_sorting_them_all(): void
    {
        $plan = collect(DB::select('explain query plan ' . Attendance::orderByDesc('date')->orderByDesc('time_in')->orderByDesc('id')->limit(30)->toRawSql()))->pluck('detail')->join(' ');

        $this->assertStringContainsString('perf_att_newest_idx', $plan);
        $this->assertStringNotContainsString('TEMP B-TREE', $plan);
    }

    public function test_downloads_hold_only_the_letters_they_use(): void
    {
        $student = $this->makeUser('student');
        $parent = $this->makeUser('parent');
        $parent->children()->attach($student->id);

        $schedule = $this->actingAs($student)->get(route('student.classes.pdf'))->assertOk()->getContent();
        $this->flushSession();
        $report = $this->actingAs($parent)->get(route('parent.child.report', $student))->assertOk()->getContent();

        foreach ([$schedule, $report, app(\App\Services\PdfReport::class)->build('<p style="font-family: DejaVu Sans">Ñ Attendance</p>')] as $pdf) {
            $this->assertStringStartsWith('%PDF', $pdf);
            $this->assertLessThan(200_000, strlen($pdf));
        }
    }

    public function test_slow_query_notes_never_hold_values(): void
    {
        $this->assertSame(
            'select * from users where email = ? and id = ? limit 10',
            SlowWorkLog::withoutValues("select * from users where email = 'ana@school.test' and id = 1234567 limit 10")
        );
    }
}
