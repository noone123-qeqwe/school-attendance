<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\DeviceBindingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class LoginDashboardRedirectTest extends TestCase
{
    use RefreshDatabase;

    public function test_student_login_ignores_a_saved_settings_destination(): void
    {
        [$student] = $this->studentWithBoundDevice();

        $this->withSession(['url.intended' => route('settings')])
            ->post(route('login.submit'), [
                'identifier' => $student->student_number,
                'password' => 'Str0ng!Pass2026',
                'website_hp' => '',
                'device_key' => 'registered-device-key',
            ])
            ->assertRedirect(route('home'))
            ->assertSessionMissing('url.intended');

        $this->assertAuthenticatedAs($student);
    }

    public function test_unrecognized_device_opens_dashboard_without_replacing_binding(): void
    {
        [$student, $binding] = $this->studentWithBoundDevice();
        $originalHash = $binding->device_hash;

        $this->post(route('login.submit'), [
            'identifier' => $student->student_number,
            'password' => 'Str0ng!Pass2026',
            'website_hp' => '',
            'device_key' => 'different-device-key',
        ])->assertRedirect(route('home'))->assertSessionHas('device_usage.mode', 'temporary')->assertSessionMissing('error');

        $this->assertAuthenticatedAs($student);
        $this->assertSame($originalHash, $binding->refresh()->device_hash);
    }

    private function studentWithBoundDevice(): array
    {
        $student = User::forceCreate([
            'name' => 'Test Student',
            'role' => 'student',
            'student_number' => '0703251',
            'email' => 'student0703251@example.com',
            'password' => Hash::make('Str0ng!Pass2026'),
            'course' => 'BSCS',
            'year_level' => 4,
            'semester' => 1,
            'section' => 'A',
            'is_active' => true,
            'student_registration_pending' => false,
            'must_change_password' => false,
        ]);

        $request = Request::create('/login', 'POST', ['device_key' => 'registered-device-key']);
        $binding = app(DeviceBindingService::class)->bind($student, $request);

        return [$student, $binding];
    }
}
