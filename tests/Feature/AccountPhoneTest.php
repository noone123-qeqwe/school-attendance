<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** A phone number is also a sign-in name, so nobody can save another person's ID or number as their own phone. */
class AccountPhoneTest extends TestCase
{
    use RefreshDatabase;

    /** @param array<string, mixed> $attributes */
    private function person(string $role, array $attributes = []): User
    {
        return User::forceCreate($attributes + [
            'name' => ucfirst($role), 'email' => "{$role}.phone@example.test", 'role' => $role, 'password' => 'unused-in-this-test',
            'is_active' => true, 'must_change_password' => false, 'student_registration_pending' => false,
        ]);
    }

    public function test_an_id_or_number_of_someone_else_is_refused(): void
    {
        $teacher = $this->person('teacher', ['employee_id' => 'T-PHONE-1']);
        $parent = $this->person('parent', ['phone' => '09171234567']);
        $this->person('student', ['student_number' => '2026021']);

        foreach (['2026021', '+63 917 123 4567', 'call me'] as $phone) {
            $this->actingAs($teacher)->post(route('teacher.profile.update'), ['name' => 'Teacher', 'phone' => $phone])
                ->assertSessionHasErrors('phone');
        }
        $this->assertNull($teacher->fresh()->phone);

        $this->actingAs($teacher)->post(route('teacher.profile.update'), ['name' => 'Teacher', 'phone' => '0918 765 4321'])
            ->assertSessionHasNoErrors();
        $this->assertSame('0918 765 4321', $teacher->fresh()->phone);
        // Saving the profile again without changing the number still works.
        $this->actingAs($teacher->fresh())->post(route('teacher.profile.update'), ['name' => 'Teacher Two', 'phone' => '0918 765 4321'])
            ->assertSessionHasNoErrors();
        $this->assertSame('09171234567', $parent->fresh()->phone);
    }

    public function test_a_linked_guardian_and_student_may_share_a_phone(): void
    {
        $student = $this->person('student', ['student_number' => '2026023', 'phone' => '09171234560']);
        $parent = $this->person('parent');
        $save = fn () => $this->actingAs($parent)->post(route('parent.profile.update'), ['name' => 'Parent', 'phone' => '09171234560']);

        $save()->assertSessionHasErrors('phone');
        $parent->children()->attach($student->id);
        $save()->assertSessionHasNoErrors();
        $this->assertSame('09171234560', $parent->fresh()->phone);
    }

    public function test_the_owner_of_an_id_is_found_before_a_phone_with_the_same_digits(): void
    {
        $this->person('teacher', ['employee_id' => 'T-PHONE-2', 'phone' => '2026022']);
        $student = $this->person('student', ['student_number' => '2026022']);

        $this->assertSame($student->id, User::findByIdentifier('2026022')?->id);
        $this->assertSame($student->id, User::findByIdentifier('ID: 2026022')?->id);
    }
}
