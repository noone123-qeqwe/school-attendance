<?php

namespace Tests\Feature;

use App\Models\AuthorizedLoginDevice;
use App\Models\User;
use App\Services\DeviceUsageService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Tests\SignsLoginDeviceChallenges;
use Tests\TestCase;

class AuthorizedLoginDevicesTest extends TestCase
{
    use RefreshDatabase, SignsLoginDeviceChallenges;

    private const COOKIE = DeviceUsageService::PERSONAL_COOKIE;

    private function account(int $n, string $role = 'student'): User
    {
        return User::forceCreate([
            'name' => "Fixture $n", 'email' => "student$n@example.test", 'student_number' => "2026-123$n",
            'role' => $role, 'password' => bcrypt("Testing!123$n"), 'is_active' => true,
            'student_registration_pending' => false, 'must_change_password' => false,
        ]);
    }

    private function freshBrowserSession(): void
    {
        Auth::forgetGuards();
        app('session')->invalidate();
        app('session')->regenerateToken();
        $this->withCredentials()->withCookie(config('session.cookie'), app('session')->getId());
    }

    private function enrolled(): array
    {
        $user = $this->account(1);
        $key = $this->deviceKey();
        $this->actingAs($user)->authorizeBrowser('Testing!1231', $key);
        $this->post(route('logout'))->assertRedirect(route('login'));
        $this->freshBrowserSession();
        return [$user, $key];
    }

    private function recognize($key, string $identifier): ?string
    {
        $proof = $this->deviceProof($key, 'recognize');
        $response = $this->postJson(route('login.device.recognize'), $proof + compact('identifier'))->assertOk();
        $this->assertSame(['ticket', 'expires_in'], array_keys($response->json()));
        return $response->json('ticket');
    }

    private function signIn(int $n, ?string $ticket, bool $remember = true)
    {
        $response = $this->post(route('login.submit'), [
            'identifier' => "student$n@example.test", 'password' => "Testing!123$n",
            'device_ticket' => $ticket, 'remember' => $remember,
        ])->assertRedirect(route('home'));
        $this->withCookie(config('session.cookie'), $response->getCookie(config('session.cookie'))->getValue());
        return $response;
    }

    public function test_borrower_cannot_use_owner_ticket_or_manage_owner_devices(): void
    {
        [$owner, $key] = $this->enrolled();
        $borrower = $this->account(2);
        $this->assertNull($this->recognize($key, $borrower->email));
        $this->assertNull($this->recognize($key, 'unknown@example.test'));
        $ticket = $this->recognize($key, $owner->student_number);
        $this->assertNotNull($ticket);
        $response = $this->signIn(2, $ticket)->assertSessionHas('device_usage.mode', 'temporary')
            ->assertSessionHas('device_usage.remember', false)->assertCookieExpired(self::COOKIE)
            ->assertCookieMissing(auth()->getRecallerName());
        $this->assertSame(0, $response->getCookie(config('session.cookie'))->getExpiresTime());
        $this->getJson(route('device.usage.devices'))->assertOk()->assertJsonCount(0, 'devices');
        $this->deleteJson(route('device.usage.revoke', AuthorizedLoginDevice::first()->id), ['password' => 'Testing!1232'])
            ->assertNotFound();
        $this->assertDatabaseCount('authorized_login_devices', 1);
        $this->assertDatabaseCount('device_bindings', 0);
        $this->assertAuthenticatedAs($borrower);
        $oldId = app('session')->getId();
        $handler = app('session')->getHandler();
        $pendingWrite = $handler->read($oldId);
        $this->post(route('logout'))->assertCookieExpired(self::COOKIE);
        $handler->write($oldId, $pendingWrite);
        Auth::forgetGuards();
        $this->withCookie(config('session.cookie'), $oldId)->getJson(route('device.usage.status'))->assertUnauthorized();
    }

    public function test_registered_unchecked_login_has_no_persistent_token_and_expires_on_normal_idle_policy(): void
    {
        [$account, $key] = $this->enrolled();
        $this->signIn(1, $this->recognize($key, $account->email), false)->assertSessionHas('device_usage.mode', 'personal')
            ->assertSessionHas('device_usage.remember', false)->assertCookieExpired(self::COOKIE);
        $this->assertNull(AuthorizedLoginDevice::first()->remember_hash);
        $this->travel(16)->minutes();
        $this->getJson(route('device.usage.status'))->assertOk();
        $this->travel(105)->minutes();
        $this->getJson(route('device.usage.status'))->assertUnauthorized();
    }

    public function test_resume_requires_cookie_and_private_key_rotates_the_cookie_and_honors_logout(): void
    {
        [$account, $key] = $this->enrolled();
        $response = $this->signIn(1, $this->recognize($key, $account->email))->assertSessionHas('device_usage.remember', true);
        $cookie = $response->getCookie(self::COOKIE);
        $this->assertTrue($cookie->isHttpOnly());
        $this->assertGreaterThan(now()->timestamp, $cookie->getExpiresTime());
        $this->assertStringNotContainsString($account->email, $cookie->getValue());
        $this->assertNull($account->fresh()->remember_token);
        $this->freshBrowserSession();
        $this->withCookie(self::COOKIE, $cookie->getValue());
        $this->postJson(route('login.device.resume'), $this->deviceProof($this->deviceKey(), 'resume'))
            ->assertJsonPath('resumed', false);
        $this->assertGuest();
        $this->travel(1)->day();
        $resume = $this->postJson(route('login.device.resume'), $this->deviceProof($key, 'resume'))
            ->assertOk()->assertJsonPath('resumed', true)->assertSessionHas('device_usage.authenticated_at', 0);
        $this->assertAuthenticatedAs($account);
        $rotated = $resume->getCookie(self::COOKIE)->getValue();
        $this->assertNotSame($cookie->getValue(), $rotated);
        $this->assertEqualsWithDelta($cookie->getExpiresTime(), $resume->getCookie(self::COOKIE)->getExpiresTime(), 60);
        $this->withCookie(config('session.cookie'), app('session')->getId())->withCookie(self::COOKIE, $rotated)
            ->post(route('logout'))->assertCookieExpired(self::COOKIE);
        $this->assertNull(AuthorizedLoginDevice::first()->remember_hash);
        $this->freshBrowserSession();
        $this->postJson(route('login.device.resume'), $this->deviceProof($key, 'resume'))->assertJsonPath('resumed', false);
        $this->assertGuest();
    }

    public function test_challenges_tickets_and_revoked_devices_fail_closed(): void
    {
        [$account, $key] = $this->enrolled();
        $body = $this->deviceProof($key, 'recognize') + ['identifier' => $account->email];
        $ticket = $this->postJson(route('login.device.recognize'), $body)->assertOk()->json('ticket');
        $this->assertNotNull($ticket);
        $this->postJson(route('login.device.recognize'), $body)->assertJsonPath('ticket', null);
        $this->travel(6)->minutes();
        $this->signIn(1, $ticket)->assertSessionHas('device_usage.mode', 'temporary');
        $this->post(route('logout'));
        $this->freshBrowserSession();
        $ticket = $this->recognize($key, $account->email);
        $this->freshBrowserSession();
        $this->signIn(1, $ticket)->assertSessionHas('device_usage.mode', 'temporary');
        $this->post(route('logout'));
        $this->freshBrowserSession();
        $ticket = $this->recognize($key, $account->email);
        AuthorizedLoginDevice::first()->delete();
        $this->signIn(1, $ticket)->assertSessionHas('device_usage.mode', 'temporary')->assertCookieExpired(self::COOKIE);
    }

    public function test_management_lists_only_safe_fields_and_revocation_cancels_active_and_future_access(): void
    {
        [$account, $key] = $this->enrolled();
        $id = AuthorizedLoginDevice::first()->id;
        $this->signIn(1, $this->recognize($key, $account->email));
        $active = app('session')->getId();
        $this->freshBrowserSession();
        $this->signIn(1, null);
        $this->authorizeBrowser('Testing!1231', $this->deviceKey(), 'Laptop');
        $list = $this->getJson(route('device.usage.devices'))->assertOk()->assertJsonCount(2, 'devices')
            ->assertDontSee('remember_hash')->assertDontSee('public_key')->assertDontSee('key_id');
        $this->deleteJson(route('device.usage.revoke', $id), ['password' => 'wrong'])->assertUnprocessable();
        $this->deleteJson(route('device.usage.revoke', $id), ['password' => 'Testing!1231'])->assertJsonPath('signed_out', false);
        $this->getJson(route('device.usage.status'))->assertOk();
        $this->deleteJson(route('device.usage.revoke', $list->json('current')), ['password' => 'Testing!1231'])
            ->assertJsonPath('signed_out', true)->assertCookieExpired(self::COOKIE);
        $this->assertGuest();
        Auth::forgetGuards();
        $this->withCookie(config('session.cookie'), $active)->getJson(route('device.usage.status'))->assertUnauthorized();
        $this->freshBrowserSession();
        $this->assertNull($this->recognize($key, $account->email));
    }

    public function test_expired_and_changed_credentials_cannot_resume(): void
    {
        [$account, $key] = $this->enrolled();
        $response = $this->signIn(1, $this->recognize($key, $account->email));
        $this->withCookie(self::COOKIE, $response->getCookie(self::COOKIE)->getValue());
        $this->freshBrowserSession();
        $account->forceFill(['password' => bcrypt('Changed!2345')])->save();
        $this->postJson(route('login.device.resume'), $this->deviceProof($key, 'resume'))
            ->assertJsonPath('resumed', false);
        $this->assertGuest();
    }

    public function test_expiration_is_enforced_on_server_even_with_the_original_cookie_and_key(): void
    {
        config(['device_usage.remember_days' => 1]);
        [$account, $key] = $this->enrolled();
        $response = $this->signIn(1, $this->recognize($key, $account->email));
        $this->withCookie(self::COOKIE, $response->getCookie(self::COOKIE)->getValue());
        $this->freshBrowserSession();
        $this->travel(25)->hours();
        $this->postJson(route('login.device.resume'), $this->deviceProof($key, 'resume'))
            ->assertJsonPath('resumed', false);
        $this->assertGuest();
    }

    public function test_authorization_requires_valid_fresh_proof_and_password_even_on_recent_login(): void
    {
        $user = $this->account(1);
        $this->signIn(1, null);
        $key = $this->deviceKey();
        $input = ['password' => 'Testing!1231', 'label' => 'Phone'];
        $body = $this->deviceProof($key, 'authorize');
        $this->postJson(route('device.usage.choose'), $body + ['label' => 'Phone'])
            ->assertJsonValidationErrors('password');
        $this->postJson(route('device.usage.choose'), ['signature' => base64_encode(random_bytes(256))] + $body + $input)
            ->assertUnprocessable();
        $this->postJson(route('device.usage.choose'), $body + $input)->assertUnprocessable();
        $body = $this->deviceProof($key, 'authorize');
        $this->travel(91)->seconds();
        $this->postJson(route('device.usage.choose'), $body + $input)->assertUnprocessable();
        $this->assertAuthenticatedAs($user);
        $this->assertDatabaseCount('authorized_login_devices', 0);
    }

    public function test_guest_and_unverified_admin_cannot_manage_devices(): void
    {
        $this->getJson(route('device.usage.devices'))->assertUnauthorized();
        $this->postJson(route('device.usage.challenge'))->assertUnauthorized();
        $this->actingAs($this->account(3, 'admin'))->withSession(['admin_2fa_verified' => false]);
        $this->getJson(route('device.usage.devices'))->assertForbidden();
        $this->postJson(route('device.usage.choose'))->assertForbidden();
        $this->assertDatabaseCount('authorized_login_devices', 0);
    }
}
