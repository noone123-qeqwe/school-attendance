<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Vite;
use Tests\TestCase;

class CameraAutoLightingTest extends TestCase
{
    use RefreshDatabase;

    private const FORBIDDEN_MANUAL_MARKUP = [
        'Face light',
        'Screen light',
        'Camera exposure',
        'Turn on the light in dim conditions.',
        'data-light-toggle',
        'data-light-level',
        'data-light-level-output',
        'data-light-exposure',
        'data-light-exposure-output',
        'data-light-exposure-group',
        'data-light-help',
        'camera-light-controls',
        'type="range"',
    ];

    public function test_camera_light_partial_removes_all_manual_controls_and_keeps_silent_anchor(): void
    {
        $source = file_get_contents(resource_path('views/partials/camera-light-controls.blade.php'));
        $this->assertIsString($source);

        foreach (self::FORBIDDEN_MANUAL_MARKUP as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $source);
        }

        $this->assertStringContainsString('camera-light-anchor', $source);
        $this->assertStringContainsString('data-camera-lighting', $source);
        $this->assertStringContainsString('hidden aria-hidden="true"', $source);
        $this->assertStringContainsString('camera-lighting.js', $source);
        $this->assertStringContainsString('camera-lighting.css', $source);
        $this->assertStringContainsString('@cspNonce', $source);
    }

    public function test_login_face_enrollment_and_peer_snap_pages_render_silent_anchor_without_manual_controls(): void
    {
        $student = User::forceCreate([
            'name' => 'Auto Light Student',
            'student_number' => '2026-AL01',
            'course' => 'BSIT',
            'year_level' => '2',
            'section' => 'A',
            'email' => 'autolight.student@example.test',
            'email_verified_at' => now(),
            'password' => Hash::make('StrongPass#12345'),
            'role' => 'student',
            'is_active' => true,
        ]);

        $login = $this->get(route('login'));
        $login->assertOk()
            ->assertSee('id="bioFaceLight"', false)
            ->assertSee('face-camera-capture.js', false)
            ->assertSee('camera-lighting.js', false);
        $this->assertNoManualLightingControls($login->getContent(), 'login');

        Vite::shouldReceive('asset')
            ->andReturnUsing(fn (string $asset) => '/build/' . basename($asset));

        $face = $this->actingAs($student)->get(route('settings.biometrics.face'));
        $face->assertOk()
            ->assertSee('id="cameraFaceLight"', false)
            ->assertSee('face-camera-capture.js', false)
            ->assertSee('camera-lighting.js', false);
        $this->assertNoManualLightingControls($face->getContent(), 'settings.biometrics.face');

        config(['peer_snap.enabled' => true]);
        $peer = $this->actingAs($student)->get(route('peer-snap.index'));
        $peer->assertOk()
            ->assertSee('id="peerFaceLight"', false)
            ->assertSee('face-camera-capture.js', false)
            ->assertSee('camera-lighting.js', false);
        $this->assertNoManualLightingControls($peer->getContent(), 'peer-snap.index');

        $qrView = file_get_contents(resource_path('views/qr/verify.blade.php'));
        $this->assertIsString($qrView);
        $this->assertStringContainsString("partials.camera-light-controls', ['cameraLightId' => 'faceMatchLight']", $qrView);
        $this->assertStringContainsString("include('partials.face-camera-capture-script')", $qrView);
        $this->assertNoManualLightingControls($qrView, 'qr/verify.blade.php');
    }

    public function test_camera_lighting_css_and_biometric_flow_css_drop_manual_panel_and_stack_fill_above_modals(): void
    {
        $css = file_get_contents(public_path('css/camera-lighting.css'));
        $this->assertIsString($css);
        $this->assertSame(substr_count($css, '{'), substr_count($css, '}'), 'Unbalanced braces in camera-lighting.css');
        $this->assertDoesNotMatchRegularExpression('/transition\s*:\s*all\b/i', $css);
        $this->assertStringNotContainsString('.camera-light-controls', $css);
        $this->assertStringContainsString('.camera-light-fill', $css);
        $this->assertStringContainsString('pointer-events: none', $css);
        $this->assertMatchesRegularExpression('/z-index\s*:\s*(\d+)/', $css);
        preg_match('/z-index\s*:\s*(\d+)/', $css, $match);
        $this->assertGreaterThan(100010, (int) ($match[1] ?? 0), 'Screen fill must sit above .bio-modal-overlay (100010)');

        $bioCss = file_get_contents(public_path('css/biometric-flow.css'));
        $this->assertIsString($bioCss);
        $this->assertStringNotContainsString('.camera-light-controls', $bioCss);
    }

    public function test_android_main_activity_exposes_and_resets_window_screen_brightness_bridge(): void
    {
        $java = file_get_contents(base_path('apps/android_app/app/src/main/java/com/school/attendance/MainActivity.java'));
        $this->assertIsString($java);
        $this->assertStringContainsString('public boolean setScreenBrightness(float level)', $java);
        $this->assertStringContainsString('public void clearScreenBrightness()', $java);
        $this->assertStringContainsString('BRIGHTNESS_OVERRIDE_NONE', $java);
        $this->assertStringContainsString('protected void onPause()', $java);
    }

    private function assertNoManualLightingControls(string $html, string $label): void
    {
        foreach (self::FORBIDDEN_MANUAL_MARKUP as $forbidden) {
            if ($forbidden === 'camera-light-controls' && str_contains($html, "partials.camera-light-controls")) {
                $this->assertSame(
                    0,
                    preg_match('/(?<!partials\.)camera-light-controls/', $html),
                    "Unexpected manual lighting class in {$label}"
                );
                continue;
            }
            $this->assertStringNotContainsString($forbidden, $html, "Unexpected '{$forbidden}' in {$label}");
        }
    }
}
