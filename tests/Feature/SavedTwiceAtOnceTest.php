<?php

namespace Tests\Feature;

use App\Models\Department;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsClasses;
use Tests\TestCase;

/** Two people save the same thing in the same moment: both checks pass, the database accepts one. */
class SavedTwiceAtOnceTest extends TestCase
{
    use BuildsClasses;
    use RefreshDatabase;

    private function someoneElseIsFaster(): void
    {
        Department::creating(function (Department $department): void {
            Department::withoutEvents(fn () => Department::create(['name' => $department->name, 'code' => $department->code]));
        });
    }

    public function test_the_second_one_is_told_and_keeps_what_they_typed(): void
    {
        $this->someoneElseIsFaster();

        $this->actingAs($this->makeAdmin())->from(route('admin.departments.index'))
            ->post(route('admin.departments.store'), ['name' => 'Computer Studies', 'code' => 'ccs'])
            ->assertRedirect(route('admin.departments.index'))
            ->assertSessionHas('error')
            ->assertSessionHasInput('name', 'Computer Studies');

        $this->assertSame(1, Department::where('code', 'CCS')->count());
    }

    public function test_a_page_script_gets_an_answer_it_can_show(): void
    {
        $this->someoneElseIsFaster();

        $this->actingAs($this->makeAdmin())
            ->postJson(route('admin.departments.store'), ['name' => 'Computer Studies', 'code' => 'ccs'])
            ->assertConflict()
            ->assertJsonPath('success', false)
            ->assertJsonMissing(['exception' => \Illuminate\Database\UniqueConstraintViolationException::class]);
    }
}
