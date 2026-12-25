<?php

namespace Tests\Feature;

use App\Models\RecoveryCode;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** An unlocked, signed-in device alone must not be enough to create a new way into the account. */
class RecoveryCodePasswordTest extends TestCase
{
    use RefreshDatabase;

    private function person(string $role): User
    {
        return User::forceCreate([
            'name' => 'Test ' . $role, 'email' => $role . '@gmail.com', 'password' => bcrypt('Secret-pass-1'),
            'role' => $role, 'admin_sub_role' => $role === 'admin' ? User::ADMIN_SUB_ROLE_FULL : null,
            'is_active' => true, 'must_change_password' => false, 'email_verified_at' => now(),
        ]);
    }

    #[\PHPUnit\Framework\Attributes\TestWith(['student'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['teacher'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['parent'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['admin'])]
    public function test_every_role_must_confirm_the_password_and_old_codes_survive_a_refusal(string $role): void
    {
        $user = $this->person($role);
        $this->actingAs($user)->withSession(['admin_2fa_verified' => true])
            ->withCredentials()->withCookie(config('session.cookie'), app('session')->getId());
        $old = RecoveryCode::create(['user_id' => $user->id, 'code' => 'existing'])->id;
        $url = route('recovery.generate');

        $this->postJson($url)->assertStatus(422)->assertJsonPath('code', 'REAUTHENTICATION_REQUIRED');
        $this->postJson($url, ['current_password' => 'wrong'])->assertStatus(422);
        $this->assertSame([$old], RecoveryCode::where('user_id', $user->id)->pluck('id')->all(), $role);

        $this->postJson(route('biometrics.verify-password'), ['scope' => 'recovery.generate', 'current_password' => 'wrong'])
            ->assertStatus(422);
        $token = $this->postJson(route('biometrics.verify-password'), ['scope' => 'recovery.generate', 'current_password' => 'Secret-pass-1'])
            ->assertOk()->json('token');

        $this->postJson($url, [], ['X-Biometric-Authorization' => $token])->assertOk()->assertJsonPath('remaining_count', 8);
        $this->assertSame(8, RecoveryCode::where('user_id', $user->id)->count(), $role);

        // One confirmation creates one set of codes.
        $this->postJson($url, [], ['X-Biometric-Authorization' => $token])->assertStatus(403);
    }

    public function test_a_confirmation_for_another_action_does_not_count(): void
    {
        $this->actingAs($this->person('student'))
            ->withCredentials()->withCookie(config('session.cookie'), app('session')->getId());
        $token = $this->postJson(route('biometrics.verify-password'), ['scope' => 'webauthn.remove', 'current_password' => 'Secret-pass-1'])
            ->assertOk()->json('token');

        $this->postJson(route('recovery.generate'), [], ['X-Biometric-Authorization' => $token])->assertStatus(422);
        $this->assertSame(0, RecoveryCode::count());
    }

    public function test_every_screen_with_the_button_loads_the_password_prompt(): void
    {
        foreach (['student' => '/settings', 'teacher' => '/teacher/profile', 'parent' => '/parent/profile', 'admin' => '/admin/profile'] as $role => $page) {
            $this->flushSession();
            $this->actingAs($this->person($role))->withSession(['admin_2fa_verified' => true])->get($page)->assertOk()
                ->assertSee('generateCodesBtn', false)->assertSee('js/biometric-reauth.js', false);
        }
    }
}
