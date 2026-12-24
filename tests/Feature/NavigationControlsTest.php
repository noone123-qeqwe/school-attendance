<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\BuildsClasses;
use Tests\TestCase;

/** Every page has a way back or out, and unsaved typing is not lost by accident. */
class NavigationControlsTest extends TestCase
{
    use BuildsClasses;
    use RefreshDatabase;

    private function signIn(User $user): void
    {
        $this->flushSession();
        $this->actingAs($user);
        if ($user->role === 'admin') {
            $this->withSession(['admin_2fa_verified' => true, 'admin_2fa_user_id' => $user->id, 'admin_2fa_verified_at' => now()->timestamp]);
        }
    }

    private function admin(): User
    {
        return $this->makeUser('admin', ['admin_sub_role' => 'admin', 'section' => null]);
    }

    public static function roles(): array
    {
        return [['admin', 'admin.announcements.index'], ['teacher', 'teacher.classroom.index'], ['student', 'excuses'], ['parent', 'parent.excuses']];
    }

    #[DataProvider('roles')]
    public function test_every_role_gets_the_same_unsaved_changes_question(string $role, string $route): void
    {
        $this->signIn($role === 'admin' ? $this->admin() : $this->makeUser($role));
        $html = (string) $this->get(route($route))->assertOk()->getContent();

        $this->assertSame(1, substr_count($html, 'id="unsavedChangesDialog"'));
        $this->assertStringContainsString('js/navigation-controls.js', $html);
        $this->assertStringContainsString('Keep editing', $html);
    }

    #[DataProvider('roles')]
    public function test_a_forced_password_change_can_be_left_by_signing_out(string $role): void
    {
        $user = $role === 'admin' ? $this->admin() : $this->makeUser($role);
        $user->forceFill(['must_change_password' => true])->save();
        $this->signIn($user);

        $this->get(route('password.change.form'))->assertOk()
            ->assertSee('action="'.route('logout').'"', false)->assertSee('Sign out');
    }

    public function test_admin_record_forms_can_be_cancelled_and_are_guarded(): void
    {
        $this->signIn($this->admin());
        $student = $this->makeUser('student');
        $teacher = $this->makeUser('teacher');
        $other = $this->admin();
        $subject = $this->makeClass('NAV-1');

        foreach ([
            [route('admin.student.create'), 'admin.students', 'Back to Students'],
            [route('admin.student.edit', $student), 'admin.students', 'Back to Students'],
            [route('admin.teacher.create'), 'admin.teachers', 'Back to Teachers'],
            [route('admin.teacher.edit', $teacher), 'admin.teachers', 'Back to Teachers'],
            [route('admin.subjects.create'), 'admin.subjects', 'Back to Subjects'],
            [route('admin.subjects.edit', $subject), 'admin.subjects', 'Back to Subjects'],
            [route('admin.admin.create'), 'admin.admins', 'Back to Administrators'],
            [route('admin.admin.edit', $other), 'admin.admins', 'Back to Administrators'],
        ] as [$url, $list, $label]) {
            $html = (string) $this->get($url)->assertOk()->assertSee($label)->getContent();
            $this->assertMatchesRegularExpression('#<a href="'.preg_quote(route($list), '#').'"[^>]*data-cancel[^>]*>Cancel</a>#', $html, $url);
            $this->assertStringContainsString('data-guard-unsaved', $html, $url);
        }
    }

    public function test_teacher_class_pages_go_back_to_their_real_parent(): void
    {
        $teacher = $this->makeUser('teacher');
        $subject = $this->makeClass('NAV-2');
        $subject->forceFill(['instructor_id' => $teacher->id, 'instructor' => $teacher->name])->save();
        $this->signIn($teacher);
        $class = route('teacher.classroom.show', $subject->code);

        $this->get($class)->assertOk()->assertSee('Back to Classes');
        foreach (['teacher.qr', 'teacher.classroom.assistant-attendance.index'] as $route) {
            $html = (string) $this->get(route($route, $subject->code))->assertOk()->getContent();
            $this->assertMatchesRegularExpression('#<a href="'.preg_quote($class, '#').'"\s+class="mobile-back-btn#', $html, $route);
        }
    }

    public function test_student_and_legal_pages_have_a_way_back_on_phones(): void
    {
        $this->signIn($this->makeUser('student'));
        foreach (['notifications', 'profile'] as $route) {
            $this->assertMatchesRegularExpression('#<a class="mobile-back-btn[^>]*href="'.preg_quote(route('home'), '#').'"#', (string) $this->get(route($route))->assertOk()->getContent(), $route);
        }
        $this->get(route('privacy'))->assertOk()->assertSee('data-back-previous', false);
        auth()->logout();
        $this->flushSession();
        $this->get(route('terms'))->assertOk()->assertSee('data-back-previous', false)->assertSee('js/navigation-controls.js', false);
    }

    #[DataProvider('roles')]
    public function test_the_search_box_has_a_close_button(string $role, string $route): void
    {
        $this->signIn($role === 'admin' ? $this->admin() : $this->makeUser($role));
        $this->get(route($route))->assertOk()->assertSee($role === 'admin' ? 'id="cmdPaletteCloseBtn"' : 'data-close-cmd-palette', false);
    }

    public function test_an_import_goes_back_to_the_imports_list(): void
    {
        $shell = file_get_contents(resource_path('views/layouts/admin-shell.blade.php'));
        $this->assertStringContainsString("request()->routeIs('admin.mis-imports.show') => route('admin.mis-imports.index')", $shell);
        $this->assertStringContainsString("request()->routeIs('admin.mis-imports.mapping') => route('admin.mis-imports.show', request()->route('batch'))", $shell);
    }
}
