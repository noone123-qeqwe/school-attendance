<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Lists sent where text is expected must be ignored or refused, never crash the page. */
class MalformedInputTest extends TestCase
{
    use RefreshDatabase;

    private function person(string $role): User
    {
        return User::forceCreate([
            'name' => 'Test '.$role,
            'email' => $role.'@gmail.com',
            'password' => bcrypt('Secret-pass-1'),
            'role' => $role,
            'admin_sub_role' => $role === 'admin' ? User::ADMIN_SUB_ROLE_FULL : null,
            'is_active' => true,
            'must_change_password' => false,
            'email_verified_at' => now(),
        ]);
    }

    public function test_list_pages_ignore_list_values_in_the_address(): void
    {
        $junk = http_build_query(array_fill_keys(
            ['search', 'status', 'type', 'child_id', 'date', 'task', 'tab', 'department', 'course', 'q'],
            ['x']
        ));
        $pages = [
            'admin' => ['admin/admins', 'admin/attendance', 'admin/students', 'admin/subjects', 'admin/teachers', 'notifications'],
            'teacher' => ['teacher/classroom', 'notifications'],
            'parent' => ['parent/excuses', 'parent/excuses/new', 'parent/notifications'],
        ];
        foreach ($pages as $role => $urls) {
            $user = $this->person($role);
            foreach ($urls as $url) {
                $status = $this->actingAs($user)->withSession(['admin_2fa_verified' => true])->get("/$url?$junk")->status();
                $this->assertLessThan(500, $status, "$role /$url");
            }
        }
    }

    public function test_forms_refuse_list_values(): void
    {
        $admin = $this->person('admin');
        $teacher = $this->person('teacher');
        $parent = $this->person('parent');
        $student = $this->person('student');
        $fields = array_fill_keys(['name', 'first_name', 'middle_name', 'surname', 'email', 'employee_id', 'department', 'semester', 'code', 'password', 'label', 'reason'], ['x']);

        foreach ([
            [$admin, 'post', '/admin/student'], [$admin, 'put', "/admin/student/{$student->id}"],
            [$admin, 'post', '/admin/teacher'], [$admin, 'put', "/admin/teacher/{$teacher->id}"],
            [$admin, 'post', '/admin/parents'], [$admin, 'put', "/admin/parents/{$parent->id}"],
            [$admin, 'post', '/admin/admin'], [$admin, 'put', "/admin/admin/{$admin->id}"],
            [$teacher, 'post', '/teacher/subjects'], [$parent, 'post', '/device-usage'],
        ] as [$user, $method, $url]) {
            $this->flushSession();
            $this->actingAs($user)->withSession(['admin_2fa_verified' => true]);
            $response = $this->{$method . 'Json'}($url, $fields);
            $this->assertSame(422, $response->status(), "$method $url");
        }

        $this->actingAs($student, 'sanctum')
            ->deleteJson('/api/biometric/native/devices/none', ['reason' => ['x']])
            ->assertStatus(404);
    }

    public function test_the_version_check_works_for_a_signed_in_user(): void
    {
        $this->actingAs($this->person('student'))->get('/pwa/version')->assertOk();
    }
}
