<?php

namespace Tests\Feature;

use App\Models\Attendance;
use App\Models\ExcuseSubmission;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OneExcuseFormTest extends TestCase
{
    use RefreshDatabase;

    private User $student;

    protected function setUp(): void
    {
        parent::setUp();
        $this->student = $this->student('one.excuse@example.test', '4100001');
    }

    private function student(string $email, string $number): User
    {
        return User::forceCreate([
            'name' => 'Lea Santos', 'email' => $email, 'student_number' => $number, 'password' => bcrypt('Str0ng#Pass123'),
            'role' => 'student', 'is_active' => true, 'email_verified_at' => now(), 'course' => 'BSIT', 'year_level' => 1, 'section' => 'A', 'semester' => 1,
        ]);
    }

    private function absence(User $user, string $code, int $daysAgo, array $more = []): Attendance
    {
        return Attendance::create($more + [
            'user_id' => $user->id, 'subject_code' => $code, 'subject_name' => $code . ' class',
            'date' => now('Asia/Manila')->subDays($daysAgo)->toDateString(), 'status' => 'Absent', 'excused' => false,
        ]);
    }

    public function test_every_way_in_opens_the_same_form_and_ticks_the_absence_the_student_came_from(): void
    {
        $first = $this->absence($this->student, 'ONE101', 1);
        $second = $this->absence($this->student, 'TWO102', 4);

        $this->actingAs($this->student)->get(route('excuses.create_general'))->assertOk()->assertViewIs('excuses.form')
            ->assertSee('ONE101 class')->assertSee('TWO102 class')->assertDontSee('checked>', false);

        $html = $this->get(route('excuses.create', $second))->assertOk()->assertViewIs('excuses.form')->getContent();
        $this->assertMatchesRegularExpression('/value="' . $second->id . '"\s+checked/', $html);
        $this->assertDoesNotMatchRegularExpression('/value="' . $first->id . '"\s+checked/', $html);
    }

    public function test_only_absences_that_can_still_be_excused_are_listed(): void
    {
        $this->absence($this->student, 'OPEN101', 1);
        $this->absence($this->student, 'DONE101', 2, ['excused' => true]);
        $this->absence($this->student, 'LATER101', -2);
        $this->absence($this->student, 'HERE101', 3, ['status' => 'Present']);
        $sent = $this->absence($this->student, 'SENT101', 4);
        ExcuseSubmission::create(['user_id' => $this->student->id, 'attendance_id' => $sent->id, 'reason' => 'Other', 'description' => 'Sent.', 'status' => 'pending']);
        $this->absence($this->student('other.excuse@example.test', '4100002'), 'OTHER101', 1);

        $response = $this->actingAs($this->student)->get(route('excuses.create_general'))->assertOk();
        $this->assertSame(['OPEN101'], $response->viewData('absences')->pluck('subject_code')->all());
    }

    public function test_one_excuse_covers_classes_from_different_days_but_never_another_students(): void
    {
        $first = $this->absence($this->student, 'ONE101', 1);
        $second = $this->absence($this->student, 'TWO102', 4);
        $other = $this->absence($this->student('other.excuse@example.test', '4100002'), 'ONE101', 1);

        $this->actingAs($this->student)->post(route('excuses.store'), [
            'attendance_ids' => [$first->id, $second->id, $other->id], 'reason' => 'Family Emergency', 'description' => 'We had to travel.',
        ])->assertRedirect(route('excuses'))->assertSessionHas('success');

        $this->assertEqualsCanonicalizing([$first->id, $second->id], ExcuseSubmission::pluck('attendance_id')->all());
        $this->get(route('excuses.create_general'))->assertOk()->assertSee('No absences to excuse')->assertDontSee('id="excuseForm"', false);
    }
}
