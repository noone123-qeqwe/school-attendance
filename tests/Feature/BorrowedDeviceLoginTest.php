<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\DeviceBindingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Auth;
use Tests\TestCase;

class BorrowedDeviceLoginTest extends TestCase
{
    use RefreshDatabase;
    use \Tests\SignsLoginDeviceChallenges;

    private function account(int $number, string $role = 'student'): User
    {
        return User::forceCreate([
            'name' => "Account {$number}",
            'email' => "account{$number}@example.test",
            'student_number' => $role === 'student' ? "2026-{$number}" : null,
            'employee_id' => $role === 'teacher' ? "EMP{$number}" : null,
            'role' => $role, 'is_active' => true,
            'student_registration_pending' => false, 'teacher_registration_pending' => false,
            'must_change_password' => false, 'password' => Hash::make("Password!{$number}"),
        ]);
    }

    private function signIn(User $user, int $number)
    {
        return $this->post(route('login.submit'), [
            'identifier' => $user->email, 'password' => "Password!{$number}",
            'remember' => true, 'device_key' => 'borrowed-phone',
        ]);
    }

    public function test_password_login_does_not_bind_or_remember_and_accounts_are_separated(): void
    {
        $student = $this->account(1);
        $teacher = $this->account(2, 'teacher');
        $this->signIn($student, 1)->assertRedirect()->assertSessionHas('device_usage.mode', 'temporary')
            ->assertSessionHas('device_usage.prompt', false)->assertCookieMissing(auth()->getRecallerName())
            ->assertCookieExpired(\App\Services\DeviceUsageService::PERSONAL_COOKIE);
        $this->assertAuthenticatedAs($student);
        $this->assertDatabaseCount('device_bindings', 0);
        $this->getJson(route('device.usage.status'))->assertOk()->assertJsonPath('user_id', $student->id)
            ->assertJsonPath('mode', 'temporary');
        $this->post(route('logout'))->assertRedirect(route('login'));
        $this->assertGuest();
        $this->getJson(route('device.usage.status'))->assertUnauthorized();
        $this->signIn($teacher, 2)->assertRedirect()->assertSessionHas('device_usage.mode', 'temporary');
        $this->assertAuthenticatedAs($teacher);
        $this->getJson(route('device.usage.status'))->assertJsonPath('user_id', $teacher->id);
        $this->assertDatabaseCount('device_bindings', 0);
    }

    public function test_personal_choice_is_explicit_and_registration_requires_password(): void
    {
        $user = $this->account(1);
        $this->signIn($user, 1)->assertRedirect();
        $this->getJson(route('webauthn.register.options'))->assertForbidden();
        $this->postJson(route('device.bind'), ['password' => 'Password!1'])->assertForbidden();
        $this->postJson(route('device.usage.choose'), ['mode' => 'personal', 'remember' => true])
            ->assertUnprocessable()->assertSessionHas('device_usage.mode', 'temporary');
        $this->authorizeBrowser('Password!1');
        $this->assertDatabaseCount('device_bindings', 0);
        $this->assertDatabaseCount('biometric_credentials', 0);
        $authorization = $this->confirmBiometricAction('webauthn.register', 'Password!1');
        $this->withHeaders(['X-Biometric-Authorization' => $authorization])
            ->getJson(route('webauthn.register.options'))->assertOk();
        $this->postJson(route('device.bind'), ['password' => 'wrong'])->assertUnprocessable();
        $this->postJson(route('device.bind'), ['password' => 'Password!1', 'device_key' => 'explicit-key'])->assertOk();
        $this->assertDatabaseCount('device_bindings', 1);
    }

    public function test_old_session_requires_password_to_enable_personal_mode(): void
    {
        $user = $this->account(1);
        $this->signIn($user, 1)->assertRedirect();
        $this->travel(6)->minutes();
        $this->postJson(route('device.usage.choose'), ['mode' => 'personal', 'remember' => true])
            ->assertJsonValidationErrors('password')->assertSessionHas('device_usage.mode', 'temporary');
        $this->postJson(route('device.usage.choose'), ['label' => 'Phone', 'password' => 'wrong'])
            ->assertJsonValidationErrors('password');
        $this->postJson(route('device.usage.choose'), ['label' => 'Phone', 'password' => 'Password!1'])
            ->assertUnprocessable()->assertSessionHas('device_usage.mode', 'temporary');
        $this->authorizeBrowser('Password!1');
    }

    public function test_idle_expiration_cannot_be_extended_by_status_polling(): void
    {
        $this->signIn($this->account(1), 1)->assertRedirect();
        $this->travel(14)->minutes();
        $this->getJson(route('device.usage.status'))->assertOk();
        $this->travel(2)->minutes();
        $this->postJson(route('device.usage.activity'))->assertUnauthorized()->assertJsonPath('code', 'SESSION_EXPIRED');
        $this->assertGuest();
        $this->getJson(route('device.usage.status'))->assertUnauthorized();
    }

    public function test_activity_extends_idle_but_not_the_absolute_temporary_limit(): void
    {
        config(['device_usage.temporary_idle_minutes' => 15, 'device_usage.temporary_max_hours' => 1]);
        $this->signIn($this->account(1), 1)->assertRedirect();
        for ($i = 0; $i < 4; $i++) {
            $this->travel(14)->minutes();
            $this->postJson(route('device.usage.activity'))->assertNoContent();
        }
        $this->travel(5)->minutes();
        $this->getJson(route('device.usage.status'))->assertUnauthorized();
    }

    public function test_attendance_checks_never_implicitly_bind_a_borrowed_device(): void
    {
        $user = $this->account(1);
        $request = Request::create('/qr/confirm', 'POST', ['device_key' => 'borrowed']);
        $this->assertFalse(app(DeviceBindingService::class)->isCurrentDevice($user, $request));
        $this->assertDatabaseCount('device_bindings', 0);
    }

    public function test_api_tokens_start_temporary_and_expire_and_personal_requires_password(): void
    {
        $user = $this->account(1);
        $key = $this->deviceKey();
        $this->actingAs($user)->authorizeBrowser('Password!1', $key);
        $this->post(route('logout'));
        Auth::forgetGuards();
        $login = $this->postJson('/api/login', ['identifier' => $user->email, 'password' => 'Password!1'])
            ->assertOk()->assertJsonPath('device_usage', 'temporary');
        $token = $login->json('token');
        $this->assertDatabaseCount('device_bindings', 0);
        Auth::forgetGuards();
        $this->withToken($token)->postJson('/api/device-usage', ['mode' => 'personal', 'password' => 'wrong'])->assertForbidden();
        Auth::forgetGuards();
        $this->withToken($token)->postJson('/api/device-usage', ['mode' => 'personal', 'password' => 'Password!1'])->assertForbidden();
        Auth::forgetGuards();
        $proof = $this->deviceProof($key, 'api');
        Auth::forgetGuards();
        $personal = $this->withToken($token)->postJson('/api/device-usage', $proof + ['mode' => 'personal', 'password' => 'Password!1'])
            ->assertOk()->assertJsonPath('device_usage', 'personal')->json('token');
        $this->assertNotSame($token, $personal);
        Auth::forgetGuards();
        $this->withToken($token)->getJson('/api/user')->assertUnauthorized();
        Auth::forgetGuards();
        $this->withToken($personal)->getJson('/api/user')->assertOk()->assertJsonPath('id', $user->id);
        $this->travel(121)->minutes();
        Auth::forgetGuards();
        $this->withToken($personal)->getJson('/api/user')->assertUnauthorized();
    }

    public function test_face_login_rejects_an_unissued_challenge_without_changing_the_account(): void
    {
        // Exercise the account guard even on test runners without ONNX models.
        $matcher = $this->mock(\App\Services\LiveProfileFaceMatcher::class);
        $matcher->shouldReceive('attendanceReady')->once()->andReturn(true);
        $matcher->shouldNotReceive('verifyAttendance');
        $user = $this->account(1);
        $this->postJson(route('webauthn.face.login'), [
            'identifier' => $user->email, 'face_challenge' => str_repeat('a', 64),
            'live_frames' => array_fill(0, 5, 'invalid-frame'),
        ])->assertUnauthorized();
        $this->assertGuest();
        $this->assertDatabaseCount('device_bindings', 0);
    }

    public function test_api_background_reads_do_not_extend_idle_but_foreground_activity_does(): void
    {
        $user = $this->account(1);
        $token = $this->postJson('/api/login', ['identifier' => $user->email, 'password' => 'Password!1'])
            ->assertOk()->json('token');
        $this->travel(10)->minutes();
        Auth::forgetGuards();
        $this->withToken($token)->getJson('/api/user')->assertOk();
        Auth::forgetGuards();
        $this->withToken($token)->postJson('/api/device-usage/activity')->assertNoContent();
        $this->travel(14)->minutes();
        Auth::forgetGuards();
        $this->withToken($token)->getJson('/api/user')->assertOk();
        $this->travel(2)->minutes();
        Auth::forgetGuards();
        $this->withToken($token)->getJson('/api/user')->assertUnauthorized();
    }
}
