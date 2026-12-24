<?php

namespace Tests\Feature;

use App\Models\AcademicYear;
use App\Models\BackupLog;
use App\Models\Notification;
use App\Models\Setting;
use App\Models\User;
use App\Services\DatabaseBackupService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\BuildsClasses;
use Tests\TestCase;

/**
 * There is one Admin role that can do everything, plus a view-only Auditor.
 * "super_admin" and "data_entry" are old names for Admin that can still
 * appear in restored backups.
 */
class SingleAdminRoleTest extends TestCase
{
    use BuildsClasses;
    use RefreshDatabase;

    private const PASSWORD = 'password';

    /** @return array<string, array{string}> */
    public static function adminRoleNames(): array
    {
        return ['admin' => ['admin'], 'old super_admin' => ['super_admin'], 'old data_entry' => ['data_entry']];
    }

    private function admin(string $subRole = 'admin', array $attributes = []): User
    {
        return $this->makeUser('admin', ['admin_sub_role' => $subRole, 'section' => null] + $attributes);
    }

    private function signIn(User $user): static
    {
        $this->flushSession();

        return $this->actingAs($user)->withSession([
            'admin_2fa_verified' => true,
            'admin_2fa_user_id' => $user->id,
            'admin_2fa_verified_at' => now()->timestamp,
        ]);
    }

    #[DataProvider('adminRoleNames')]
    public function test_every_admin_can_open_the_former_super_admin_pages(string $subRole): void
    {
        $this->signIn($this->admin($subRole));

        foreach (['admin.settings', 'admin.gps', 'admin.admins', 'admin.admin.create', 'admin.roles.index',
            'admin.policies.edit', 'admin.system-update.index', 'admin.activity.log'] as $route) {
            $this->assertSame(200, $this->get(route($route))->getStatusCode(), $route);
        }

        $this->get(route('admin.academic-years.index'))->assertOk()->assertSee('Add Term');
        $this->get(route('admin.dashboard'))->assertOk()->assertSee(route('admin.system-update.index'), false);
    }

    public function test_an_admin_can_switch_the_semester(): void
    {
        $first = $this->makeTerm(1, true, '2026-08-01', '2026-12-20');
        $second = $this->makeTerm(2, false, '2027-01-05', '2027-05-30');

        $this->signIn($this->admin())->post(route('admin.academic-years.set-current', $second))->assertRedirect();

        $this->assertTrue((bool) AcademicYear::find($second->id)->is_current);
        $this->assertFalse((bool) AcademicYear::find($first->id)->is_current);
    }

    public function test_an_auditor_can_view_logs_but_not_the_admin_pages(): void
    {
        $this->signIn($this->admin('auditor'));

        $this->get(route('admin.activity.log'))->assertOk();
        foreach (['admin.settings', 'admin.gps', 'admin.admins', 'admin.roles.index', 'admin.policies.edit',
            'admin.system-update.index'] as $route) {
            $this->assertSame(403, $this->get(route($route))->getStatusCode(), $route);
        }
    }

    public function test_an_admin_without_a_known_role_gets_no_admin_powers(): void
    {
        foreach ([null, 'something_else'] as $subRole) {
            $user = $this->makeUser('admin', ['admin_sub_role' => $subRole]);
            $this->assertFalse($user->canMutateAsAdmin());
            $this->assertFalse($user->canViewAdminAuditLogs());
        }

        $this->assertFalse($this->admin('admin', ['is_active' => false])->canMutateAsAdmin());
    }

    public function test_the_migration_turns_old_roles_into_admin_and_leaves_others_alone(): void
    {
        $super = $this->admin('super_admin');
        $entry = $this->admin('data_entry');
        $auditor = $this->admin('auditor');
        $unknown = $this->makeUser('admin', ['admin_sub_role' => null]);
        $teacher = $this->makeUser('teacher');

        $migration = require database_path('migrations/2026_12_24_000002_merge_admin_sub_roles.php');
        $migration->up();

        $this->assertSame('admin', $super->fresh()->admin_sub_role);
        $this->assertSame('admin', $entry->fresh()->admin_sub_role);
        $this->assertSame('auditor', $auditor->fresh()->admin_sub_role);
        $this->assertNull($unknown->fresh()->admin_sub_role);
        $this->assertNull($teacher->fresh()->admin_sub_role);
    }

    public function test_only_administrator_and_auditor_can_be_chosen(): void
    {
        $this->signIn($this->admin());
        $teacher = $this->makeUser('teacher');

        $this->get(route('admin.roles.index'))->assertOk()
            ->assertDontSee('Super Admin')->assertDontSee('Data Entry')
            ->assertSee('Auditor (view only)');

        foreach (['super_admin', 'data_entry'] as $old) {
            $this->put(route('admin.roles.update', $teacher), [
                'role' => 'admin', 'admin_sub_role' => $old, 'current_password' => self::PASSWORD,
            ])->assertSessionHasErrors('admin_sub_role');
        }
        $this->assertSame('teacher', $teacher->fresh()->role);

        $this->put(route('admin.roles.update', $teacher), [
            'role' => 'admin', 'admin_sub_role' => 'admin', 'current_password' => self::PASSWORD,
        ])->assertRedirect(route('admin.roles.index'));
        $this->assertSame('admin', $teacher->fresh()->admin_sub_role);
    }

    #[DataProvider('adminRoleNames')]
    public function test_old_role_names_are_shown_as_administrator(string $subRole): void
    {
        $this->signIn($this->admin($subRole));

        foreach (['admin.dashboard', 'admin.profile', 'admin.roles.index', 'admin.system-update.index'] as $route) {
            $this->get(route($route))->assertOk()->assertDontSee('Super Admin')->assertDontSee('Data Entry');
        }
    }

    public function test_a_new_admin_account_gets_the_admin_role_and_other_admins_are_alerted(): void
    {
        $actor = $this->admin();
        $colleague = $this->admin('data_entry');
        $auditor = $this->admin('auditor');
        $inactive = $this->admin('admin', ['is_active' => false]);
        $payload = ['name' => 'New Person', 'email' => 'newperson@gmail.com', 'password' => 'NewStrong#1234',
            'password_confirmation' => 'NewStrong#1234'];

        $this->signIn($actor)->post(route('admin.admin.store'), $payload)->assertSessionHas('error');
        $this->assertDatabaseMissing('users', ['email' => 'newperson@gmail.com']);

        $this->post(route('admin.admin.store'), $payload + ['current_password' => self::PASSWORD])
            ->assertRedirect(route('admin.admins'));
        $this->assertSame('admin', User::where('email', 'newperson@gmail.com')->value('admin_sub_role'));

        $this->assertAlerted($colleague, 'New Person');
        $this->assertSame(0, Notification::whereIn('user_id', [$auditor->id, $inactive->id])->count());
    }

    /** @return array<string, array{string, string, array<string, string>, string}> */
    public static function adminAccountActions(): array
    {
        return [
            'change email' => ['put', 'admin.admin.update', ['name' => 'Target', 'email' => 'movedadmin@gmail.com'], 'active'],
            'deactivate' => ['patch', 'admin.admin.deactivate', [], 'active'],
            'reactivate' => ['patch', 'admin.admin.reactivate', [], 'inactive'],
            'delete' => ['delete', 'admin.admin.destroy', [], 'active'],
            'change role' => ['put', 'admin.roles.update', ['role' => 'admin', 'admin_sub_role' => 'auditor'], 'active'],
            'reset password' => ['post', 'admin.user.reset_password',
                ['password' => 'ResetStrong#9876', 'password_confirmation' => 'ResetStrong#9876'], 'active'],
        ];
    }

    #[DataProvider('adminAccountActions')]
    public function test_changing_an_admin_account_needs_the_password_and_alerts_admins(
        string $method, string $route, array $payload, string $state
    ): void {
        $actor = $this->admin();
        $colleague = $this->admin();
        $target = $this->admin('admin', ['name' => 'Target', 'is_active' => $state === 'active']);
        $before = $this->row($target);

        $this->signIn($actor);
        $this->{$method}(route($route, $target), $payload)->assertSessionHas('error');
        $this->{$method}(route($route, $target), $payload + ['current_password' => 'wrong'])->assertSessionHas('error');
        $this->assertSame($before, $this->row($target));
        $this->assertSame(0, Notification::where('user_id', $colleague->id)->count());

        $this->{$method}(route($route, $target), $payload + ['current_password' => self::PASSWORD])
            ->assertRedirect()->assertSessionMissing('error')->assertSessionHasNoErrors();
        $this->assertNotSame($before, $this->row($target));
        $this->assertAlerted($colleague, 'Target');
    }

    public function test_two_alerts_in_a_row_are_both_delivered(): void
    {
        $colleague = $this->admin();
        $this->signIn($this->admin());

        foreach (['First Target', 'Second Target'] as $name) {
            $this->patch(route('admin.admin.deactivate', $this->admin('admin', ['name' => $name])),
                ['current_password' => self::PASSWORD])->assertSessionHas('success');
            $this->assertAlerted($colleague, $name);
        }
    }

    public function test_each_admin_sees_an_alert_once_and_still_sees_other_notifications(): void
    {
        $colleague = $this->admin();
        $this->admin();
        $student = $this->makeUser('student');
        Notification::create(['user_id' => $student->id, 'type' => 'system', 'message' => 'Student notice', 'is_read' => false]);
        $target = $this->admin('admin', ['name' => 'Target']);
        $this->signIn($this->admin())->patch(route('admin.admin.deactivate', $target),
            ['current_password' => self::PASSWORD])->assertSessionHas('success');

        $html = $this->signIn($colleague)->get(route('admin.notifications'))->assertOk()
            ->assertSee('Student notice')->getContent();

        $this->assertSame(1, substr_count($html, 'Target can no longer sign in'));
    }
    public function test_resetting_a_student_password_does_not_ask_for_the_admin_password(): void
    {
        $student = $this->makeUser('student');

        $this->signIn($this->admin())->post(route('admin.user.reset_password', $student), [
            'password' => 'ResetStrong#9876', 'password_confirmation' => 'ResetStrong#9876',
        ])->assertSessionHas('success');

        $this->assertTrue(Hash::check('ResetStrong#9876', $student->fresh()->password));
    }

    public function test_only_changing_the_ip_list_makes_settings_ask_for_the_password(): void
    {
        $colleague = $this->admin();
        Setting::set('admin_ip_whitelist', '127.0.0.1');
        $this->signIn($this->admin());

        $this->post(route('admin.settings.update'), ['school_name' => 'New Name', 'admin_ip_whitelist' => ' 127.0.0.1 '])
            ->assertSessionHas('success');
        $this->assertSame(0, Notification::where('user_id', $colleague->id)->count());

        $this->post(route('admin.settings.update'), ['school_name' => 'Other', 'admin_ip_whitelist' => '127.0.0.1, 10.0.0.5'])
            ->assertSessionHas('error');
        Setting::flushCache();
        $this->assertSame('New Name', Setting::get('school_name'));
        $this->assertSame('127.0.0.1', Setting::get('admin_ip_whitelist'));

        $this->post(route('admin.settings.update'), ['admin_ip_whitelist' => '', 'current_password' => self::PASSWORD])
            ->assertSessionHas('success');
        Setting::flushCache();
        $this->assertSame('', (string) Setting::get('admin_ip_whitelist'));
        $this->assertAlerted($colleague, 'IP');
    }

    public function test_backup_download_restore_and_delete_need_the_password(): void
    {
        $colleague = $this->admin();
        [$backup, $path] = $this->backupFile();
        $this->signIn($this->admin());

        try {
            $this->get('/admin/backups/'.$backup->id.'/download')->assertStatus(405);
            foreach ([['post', 'download'], ['post', 'restore'], ['delete', 'destroy']] as [$method, $action]) {
                $this->{$method}(route('admin.backups.'.$action, $backup))->assertSessionHas('error');
            }
            $this->post(route('admin.backups.upload-restore'))->assertSessionHas('error');
            $this->assertFileExists($path);
            $this->assertDatabaseHas('backup_logs', ['id' => $backup->id]);
            $this->assertNull(DB::table('settings')->where('key', 'restored_marker')->value('value'));
            $this->assertSame(0, Notification::where('user_id', $colleague->id)->count());

            $password = ['current_password' => self::PASSWORD];
            $this->post(route('admin.backups.download', $backup), $password)->assertOk()->assertDownload($backup->filename);
            $this->assertAlerted($colleague, $backup->filename);

            Notification::query()->delete();
            $this->delete(route('admin.backups.destroy', $backup), $password)->assertSessionHas('success');
            $this->assertFileDoesNotExist($path);
            $this->assertAlerted($colleague, $backup->filename);
        } finally {
            @unlink($path);
        }
    }

    public function test_one_password_confirmation_covers_a_few_minutes_of_admin_work(): void
    {
        $this->signIn($this->admin());
        $token = $this->confirmBiometricAction('admin.sensitive', self::PASSWORD);

        [$backup, $path] = $this->backupFile();
        try {
            $this->post(route('admin.backups.download', $backup), ['_biometric_reauth_token' => $token])->assertOk();
            $this->post(route('admin.backups.download', $backup), ['_biometric_reauth_token' => $token])->assertOk();
        } finally {
            @unlink($path);
        }

        $target = $this->admin();
        $this->travel(16)->minutes();
        $this->patch(route('admin.admin.deactivate', $target), ['_biometric_reauth_token' => $token])
            ->assertSessionHas('error');
        $this->assertTrue((bool) $target->fresh()->is_active);
    }

    public function test_risky_forms_open_the_password_prompt(): void
    {
        $this->signIn($this->admin());
        $target = $this->admin();
        [, $path] = $this->backupFile();

        try {
            foreach ([
                [route('admin.admins'), 1], [route('admin.admin.create'), 1], [route('admin.admin.edit', $target), 1],
                [route('admin.roles.index'), 1],
                [route('admin.system-update.index', ['tab' => 'backups']), 4],
            ] as [$url, $minimum]) {
                $html = $this->get($url)->assertOk()->getContent();
                $this->assertGreaterThanOrEqual($minimum, substr_count($html, 'data-biometric-reauth-scope="admin.sensitive"'), $url);
                $this->assertStringContainsString('js/biometric-reauth.js', $html, $url);
            }
        } finally {
            @unlink($path);
        }

        $this->get(route('admin.settings'))->assertOk()
            ->assertSee('js/biometric-reauth.js', false)->assertSee('admin.sensitive', false);
    }

    private function assertAlerted(User $user, string $text): void
    {
        $messages = Notification::where('user_id', $user->id)->where('type', 'security_alert')->pluck('message');
        $this->assertTrue($messages->contains(fn (string $m) => str_contains($m, $text)),
            "No alert mentioning \"{$text}\": ".$messages->implode(' | '));
    }

    /** @return array<string, mixed> */
    private function row(User $user): array
    {
        return (array) DB::table('users')->where('id', $user->id)
            ->first(['email', 'password', 'is_active', 'deleted_at', 'admin_sub_role']);
    }

    /** @return array{BackupLog, string} */
    private function backupFile(): array
    {
        $name = 'backup_role_test_'.bin2hex(random_bytes(6)).'.sql';
        $path = app(DatabaseBackupService::class)->ensureBackupDirectory().DIRECTORY_SEPARATOR.$name;
        file_put_contents($path, "INSERT INTO settings (\"key\", \"value\") VALUES ('restored_marker', '1');\n");

        return [BackupLog::create(['filename' => $name, 'path' => 'backups/'.$name, 'size' => filesize($path)]), $path];
    }
}
