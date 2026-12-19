<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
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
