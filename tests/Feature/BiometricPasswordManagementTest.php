<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\WebauthnCredential;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

class BiometricPasswordManagementTest extends TestCase
{
    use RefreshDatabase;

    private function account(string $role = 'student'): User
    {
        return User::forceCreate([
            'name' => 'Test '.$role, 'email' => $role.'@example.test',
            'student_number' => $role === 'student' ? '2026-1234' : null,
            'employee_id' => $role === 'teacher' ? 'EMP1234' : null,
            'role' => $role, 'is_active' => true, 'must_change_password' => false,
            'password' => Hash::make('CorrectPassword!123'),
        ]);
    }

    private function credential(User $user, string $id): WebauthnCredential
    {
        return WebauthnCredential::create([
            'user_id' => $user->id, 'credential_id' => $id, 'public_key' => '-----BEGIN PUBLIC KEY----- test',
            'device_name' => 'Original', 'biometric_type' => 'device_lock', 'sign_count' => 0,
        ]);
    }

    public function test_management_requires_password_and_cannot_change_another_account(): void
    {
        $owner = $this->account();
        $other = $this->account('teacher');
        $own = $this->credential($owner, 'b3du');
        $foreign = $this->credential($other, 'b3RoZXI');
        $this->actingAs($owner);
        $this->postJson(route('webauthn.register'), ['consent_accepted' => true])->assertUnprocessable();
        $this->postJson(route('profile.face.start'), ['current_password' => 'wrong'])->assertUnprocessable();
        $this->patchJson(route('webauthn.rename'), ['credential_id' => 'b3du', 'device_name' => 'Changed', 'current_password' => 'wrong'])->assertUnprocessable();
        $this->deleteJson(route('webauthn.remove'), ['credential_id' => 'b3du'])->assertUnprocessable();
        $this->deleteJson(route('student.face-attendance-consent.withdraw'), ['current_password' => 'wrong'])->assertUnprocessable();
        $this->assertSame('Original', $own->fresh()->device_name);
        $this->assertNull($own->fresh()->revoked_at);
        $this->deleteJson(route('webauthn.remove'), ['credential_id' => 'b3RoZXI', 'current_password' => 'CorrectPassword!123'])->assertNotFound();
        $this->assertNull($foreign->fresh()->revoked_at);
        $this->patchJson(route('webauthn.rename'), ['credential_id' => 'b3du', 'device_name' => 'Changed', 'current_password' => 'CorrectPassword!123'])->assertOk();
        $this->assertSame('Changed', $own->fresh()->device_name);
        $this->deleteJson(route('webauthn.remove'), ['credential_id' => 'b3du', 'current_password' => 'CorrectPassword!123'])->assertOk();
        $this->assertNotNull($own->fresh()->revoked_at);
    }

    public function test_incorrect_passwords_are_limited_per_account(): void
    {
        $user = $this->account('teacher');
        $this->actingAs($user);
        for ($i = 0; $i < 5; $i++) {
            $this->postJson(route('biometrics.verify-password'), ['current_password' => 'wrong'])->assertUnprocessable();
        }
        $this->postJson(route('biometrics.verify-password'), ['current_password' => 'CorrectPassword!123'])->assertStatus(429);
        $other = $this->account();
        $this->assertSame(0, RateLimiter::attempts('biometric-reauth:'.$other->id));
        RateLimiter::clear('biometric-reauth:'.$user->id);
        $this->postJson(route('biometrics.verify-password'), ['current_password' => 'CorrectPassword!123'])->assertOk();
    }

    public function test_administrator_must_reauthenticate_even_after_admin_two_factor(): void
    {
        $admin = $this->account('admin');
        $admin->forceFill(['admin_sub_role' => 'super_admin'])->save();
        $this->withSession([
            'admin_2fa_verified' => true, 'admin_2fa_user_id' => $admin->id,
            'admin_2fa_verified_at' => now()->timestamp,
            'device_usage' => ['mode' => 'personal', 'authenticated_at' => now()->timestamp, 'last_activity' => now()->timestamp],
        ])->actingAs($admin);
        $this->postJson(route('biometrics.verify-password'), ['current_password' => 'wrong'])->assertUnprocessable();
        $this->postJson(route('biometrics.verify-password'), ['current_password' => 'CorrectPassword!123'])->assertOk();
        $this->postJson(route('webauthn.register'), ['current_password' => 'CorrectPassword!123'])
            ->assertUnprocessable()->assertJsonPath('code', 'CONSENT_REQUIRED');
    }
}
