<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    // Existing cryptographic fixtures start at the registration ceremony.
    protected function authorizedBiometricOptions(): \Illuminate\Testing\TestResponse
    {
        $this->withSession(['biometric_registration_authorized' => [
            'user_id' => auth()->id(), 'expires_at' => now()->addMinutes(3)->timestamp,
        ]]);
        return $this->getJson(route('webauthn.register.options'));
    }

    /** Attendance needs a class that is running: began five minutes ago and has five hours left. */
    protected function scheduleClassNow(\App\Models\Subject $subject): void
    {
        $start = now('Asia/Manila')->subMinutes(5);
        $subject->schedules()->create([
            'day' => $start->format('l'),
            'start_time' => $start->format('H:i:s'),
            'end_time' => $start->copy()->addHours(5)->format('H:i:s'),
        ]);
    }

    /** Confirm one sensitive action and keep the test client's session cookie like a browser does. */
    protected function confirmBiometricAction(string $scope, string $password): string
    {
        $this->withCredentials();
        $response = $this->postJson(route('biometrics.verify-password'), [
            'scope' => $scope,
            'current_password' => $password,
        ])->assertOk()->assertJsonPath('success', true)->assertJsonPath('scope', $scope);
        $this->rememberSessionCookie($response);

        return (string) $response->json('token');
    }

    protected function rememberSessionCookie(\Illuminate\Testing\TestResponse $response): void
    {
        $cookie = $response->getCookie(config('session.cookie'));
        if ($cookie) {
            $this->withCookie(config('session.cookie'), $cookie->getValue());
        }
    }
    // Attendance simulations that require a trusted device explicitly seed one.
    protected function bindStudentDeviceFixture(\App\Models\User $student, string $key): void
    {
        $request = \Illuminate\Http\Request::create('/device/bind', 'POST', ['device_key' => $key]);
        $binding = app(\App\Services\DeviceBindingService::class)->bind($student, $request, true);
        $this->assertNotNull($binding);
        $this->withHeaders(['X-Device-Key' => $key]);
    }

    public function actingAs(\Illuminate\Contracts\Auth\Authenticatable $user, $guard = null)
    {
        parent::actingAs($user, $guard);

        if ($user instanceof \App\Models\User && $user->isAdmin()) {
            $this->withSession(['admin_2fa_verified' => true]);
        }

        return $this;
    }

    public function createApplication()
    {
        $app = require __DIR__.'/../bootstrap/app.php';

        $app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();

        $testConnection = env('TEST_DB_CONNECTION', 'sqlite');
        config(['database.default' => $testConnection]);

        if ($testConnection === 'sqlite') {
            config(['database.connections.sqlite.database' => ':memory:']);
        }

        return $app;
    }
}
