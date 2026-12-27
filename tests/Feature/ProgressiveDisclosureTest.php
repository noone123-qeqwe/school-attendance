<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/** Pages show the main things first. Details stay one tap away and never hide an error or something that needs action. */
class ProgressiveDisclosureTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        $admin = User::forceCreate(['name' => 'Main Admin', 'email' => 'main.admin@gmail.com', 'password' => 'secret', 'role' => 'admin', 'admin_sub_role' => 'admin', 'email_verified_at' => now()]);
        $this->withSession(['admin_2fa_verified' => true, 'admin_2fa_user_id' => $admin->id, 'admin_2fa_verified_at' => now()->timestamp]);

        return $admin;
    }

    public function test_the_shared_control_is_closed_unless_told_otherwise(): void
    {
        $closed = Blade::render('<x-more label="Extra" hint="2 set">Inside</x-more>');
        $this->assertStringContainsString('Inside', $closed);
        $this->assertStringContainsString('2 set', $closed);
        $this->assertDoesNotMatchRegularExpression('/<details[^>]*\sopen/', $closed);
        $this->assertMatchesRegularExpression('/<details[^>]*\sopen/', Blade::render('<x-more label="Extra" :open="true">Inside</x-more>'));
    }

    public function test_optional_subject_fields_start_closed_and_open_after_an_error(): void
    {
        $admin = $this->admin();
        $section = '/<details class="more"\s*(open)?\s*>\s*<summary><span class="more-label">Class time, teacher and section \(optional\)/';

        $page = $this->actingAs($admin)->get(route('admin.subjects.create'))->assertOk()->getContent();
        $this->assertSame(1, preg_match($section, $page, $found));
        $this->assertArrayNotHasKey(1, $found);

        $page = $this->actingAs($admin)->from(route('admin.subjects.create'))->followingRedirects()
            ->post(route('admin.subjects.store'), ['units' => 99])->getContent();
        $this->assertSame(1, preg_match($section, $page, $found));
        $this->assertSame('open', $found[1] ?? null);
    }

    public function test_required_fields_are_never_hidden(): void
    {
        foreach (File::allFiles(resource_path('views')) as $file) {
            preg_match_all('/<x-more\b.*?<\/x-more>/s', $file->getContents(), $blocks);
            foreach ($blocks[0] as $block) {
                if (str_contains($file->getFilename(), 'student.blade.php') || str_contains($block, 'Student Assistants')) {
                    continue; // Whole forms with their own button, not part of a longer form.
                }
                $this->assertDoesNotMatchRegularExpression('/<(input|select|textarea)\b[^>]*\srequired[\s>]/', $block, $file->getRelativePathname());
            }
        }
    }

    public function test_short_lists_keep_rows_that_need_action(): void
    {
        $dashboard = File::get(resource_path('views/parent/dashboard.blade.php'));
        $this->assertStringContainsString('data-show-first="3" data-show-always=".can-submit"', $dashboard);
        $this->assertStringContainsString('data-show-always=":has(.is-amber, .is-rose)"', $dashboard);
        $script = File::get(public_path('js/compact-ui.js'));
        $this->assertStringContainsString("addEventListener('invalid'", $script);
        $this->assertStringContainsString('row.matches(always)', $script);
    }
}
