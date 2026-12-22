<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\UserProfileAvatar;
use App\Services\ProfileFaceEnrollmentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ProfileAvatarPersistenceAndUiTest extends TestCase
{
    use RefreshDatabase;

    private function createStudent(array $overrides = []): User
    {
        return User::forceCreate(array_merge([
            'name' => 'Ibn Kervi J. Amatos',
            'student_number' => '0703250',
            'course' => 'BSCS',
            'year_level' => '4',
            'semester' => '1',
            'section' => 'A',
            'email' => 'ibnkervijamatos44@gmail.com',
            'password' => Hash::make('StrongPass#12345'),
            'role' => 'student',
            'is_active' => true,
        ], $overrides));
    }

    private function makeValidJpegUpload(string $filename = 'avatar.jpg', int $size = 240): UploadedFile
    {
        $img = imagecreatetruecolor($size, $size);
        $bg = imagecolorallocate($img, 78, 28, 40);
        $fg = imagecolorallocate($img, 243, 240, 236);
        imagefilledrectangle($img, 0, 0, $size, $size, $bg);
        imagefilledellipse($img, (int) ($size / 2), (int) ($size / 2), (int) ($size * 0.6), (int) ($size * 0.6), $fg);

        ob_start();
        imagejpeg($img, null, 90);
        $bytes = ob_get_clean();
        imagedestroy($img);

        return UploadedFile::fake()->createWithContent($filename, (string) $bytes);
    }

    public function test_uploaded_profile_photo_persists_in_database_and_self_heals_after_ephemeral_storage_wipe(): void
    {
        Storage::fake('public');

        $this->mock(ProfileFaceEnrollmentService::class, function ($mock): void {
            $mock->shouldReceive('validate')->andReturn(['valid' => true]);
        });

        $student = $this->createStudent();

        $upload = $this->actingAs($student)
            ->postJson(route('profile.image.update'), [
                'profile_image' => $this->makeValidJpegUpload(),
            ]);

        $upload->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('has_custom', true);

        $student->refresh();
        $storedPath = (string) $student->profile_image;

        $this->assertStringStartsWith('profile_images/', $storedPath);
        $this->assertStringStartsWith('/storage/profile_images/', (string) $upload->json('image_url'));
        $this->assertStringStartsWith('/storage/profile_images/', $student->profile_photo_url);
        $this->assertTrue($student->has_custom_profile_image);
        $this->assertDatabaseHas('user_profile_avatars', [
            'user_id' => $student->id,
            'path' => $storedPath,
            'mime_type' => 'image/jpeg',
        ]);
        Storage::disk('public')->assertExists($storedPath);

        // Simulate an ephemeral container redeploy wiping local disk storage.
        Storage::disk('public')->delete($storedPath);
        Storage::disk('public')->assertMissing($storedPath);

        // Fresh User instance must still recognize the custom avatar via DB backup.
        $freshStudent = $student->fresh();
        $this->assertTrue($freshStudent->has_custom_profile_image);
        $this->assertSame('/storage/' . $storedPath, $freshStudent->profile_photo_url);

        // Requesting /storage/{path} must serve the backed-up raster image and re-hydrate disk.
        $served = $this->get('/storage/' . $storedPath);
        $served->assertOk();
        $this->assertStringContainsString('image/jpeg', (string) $served->headers->get('Content-Type'));
        $this->assertNotEmpty($served->getContent());
        Storage::disk('public')->assertExists($storedPath);
    }

    public function test_orphaned_profile_image_falls_back_cleanly_to_nocturne_medallion_initials_and_polished_profile_ui(): void
    {
        Storage::fake('public');

        $student = $this->createStudent([
            'profile_image' => 'profile_images/wiped-legacy-avatar.jpg',
            'phone' => null,
        ]);

        // No file on disk and no DB backup => must not claim custom avatar or emit broken URLs.
        $this->assertFalse($student->has_custom_profile_image);
        $this->assertSame('IA', $student->initials);
        $this->assertStringStartsWith('data:image/svg+xml;base64,', $student->profile_photo_url);
        $this->assertSame($student->profile_photo_url, $student->profile_photo_url_with_version);
        $this->assertStringNotContainsString('ui-avatars.com', $student->profile_photo_url);
        $this->assertStringNotContainsString('?v=', $student->profile_photo_url_with_version);

        // Student profile page renders initials inside mobile topbar avatar (no broken <img>), hides Remove Photo,
        // displays non-wrapping academic chips, copyable ID pill, and Settings shortcut for missing phone.
        $response = $this->actingAs($student)->get(route('profile'));
        $response->assertOk();
        $html = $response->getContent();

        $this->assertStringNotContainsString('ui-avatars.com', $html);
        $this->assertStringContainsString('sf-profile-hero--card', $html);
        $this->assertStringContainsString('sf-profile-chips', $html);
        $this->assertStringContainsString('<span class="sf-profile-chip">Sec A</span>', $html);
        $this->assertStringContainsString('Add in Settings', $html);
        $this->assertStringContainsString('id="ppmActionButtons"', $html);
        $this->assertMatchesRegularExpression('/id="ppmActionButtons"[^>]*display:\s*none\s*!important/i', $html);

        $dom = new \DOMDocument();
        $dom->loadHTML($html, LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new \DOMXPath($dom);

        $mobileAvatarImgs = $xpath->query('//button[@id="sfMobileAvatarBtn"]//img');
        $this->assertSame(0, $mobileAvatarImgs->length, 'Orphaned avatar must render initials instead of a broken <img> in mobile topbar.');
        $mobileAvatarSlot = $xpath->query('//button[@id="sfMobileAvatarBtn"]//*[@data-avatar-slot]')->item(0);
        $this->assertNotNull($mobileAvatarSlot);
        $this->assertSame('IA', trim($mobileAvatarSlot->textContent ?? ''));

        // Legacy cached URL for an orphaned profile image self-heals to an SVG initials avatar (200),
        // while private paths remain strictly blocked (404).
        $legacyFallback = $this->get('/storage/profile_images/wiped-legacy-avatar.jpg');
        $legacyFallback->assertOk();
        $this->assertStringContainsString('image/svg+xml', (string) $legacyFallback->headers->get('Content-Type'));
        $this->assertStringContainsString('>IA<', (string) $legacyFallback->getContent());

        $this->get('/storage/excuses/private-note.txt')->assertNotFound();
    }

    public function test_deleting_profile_photo_clears_both_disk_and_database_backup(): void
    {
        Storage::fake('public');

        $this->mock(ProfileFaceEnrollmentService::class, function ($mock): void {
            $mock->shouldReceive('validate')->andReturn(['valid' => true]);
        });

        $student = $this->createStudent([
            'email' => 'avatar.delete.test@gmail.com',
            'student_number' => '0703251',
        ]);

        $this->withCredentials()->withSession([
            'device_usage' => [
                'mode' => 'personal',
                'authenticated_at' => now()->timestamp,
                'last_activity' => now()->timestamp,
                'prompt' => false,
                'remember' => false,
            ],
        ])->actingAs($student);

        $this->postJson(route('profile.image.update'), [
            'profile_image' => $this->makeValidJpegUpload('remove-me.jpg'),
        ])->assertOk()->assertJsonPath('has_custom', true);

        $student->refresh();
        $storedPath = (string) $student->profile_image;
        $this->assertTrue(UserProfileAvatar::whereKey($student->id)->exists());
        Storage::disk('public')->assertExists($storedPath);

        $token = $this->confirmBiometricAction('profile.image.delete', 'StrongPass#12345');

        $delete = $this->withHeaders(['X-Biometric-Authorization' => $token])
            ->deleteJson(route('profile.image.delete'));

        $delete->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('has_custom', false);

        $this->assertStringStartsWith('data:image/svg+xml;base64,', (string) $delete->json('image_url'));
        $this->assertNull($student->fresh()->profile_image);
        $this->assertFalse($student->fresh()->has_custom_profile_image);
        $this->assertDatabaseMissing('user_profile_avatars', ['user_id' => $student->id]);
        Storage::disk('public')->assertMissing($storedPath);
    }

    public function test_profile_photo_preview_modal_uses_nocturne_medallion_tokens_without_unreadable_bootstrap_light_utilities(): void
    {
        $student = $this->createStudent([
            'email' => 'modal.ui.test@gmail.com',
            'student_number' => '0703259',
        ]);

        $response = $this->actingAs($student)->get(route('profile'));
        $response->assertOk();
        $html = $response->getContent();

        $dom = new \DOMDocument();
        $dom->loadHTML($html, LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new \DOMXPath($dom);

        $previewModal = $xpath->query('//*[@id="ppmPreviewModal"]')->item(0);
        $removeModal = $xpath->query('//*[@id="ppmRemoveConfirmModal"]')->item(0);
        $this->assertNotNull($previewModal);
        $this->assertNotNull($removeModal);

        $previewHtml = $dom->saveHTML($previewModal) ?: '';
        $removeHtml = $dom->saveHTML($removeModal) ?: '';

        $this->assertStringContainsString('ppm-crop-stage', $previewHtml);
        $this->assertStringContainsString('id="ppmZoomValue"', $previewHtml);
        $this->assertStringContainsString('1.0', $previewHtml);
        $this->assertStringContainsString('id="ppmResetCropBtn"', $previewHtml);
        $this->assertStringContainsString('id="ppmPreviewDetails"', $previewHtml);
        $this->assertStringContainsString('id="ppmConfirmSaveBtn"', $previewHtml);

        $this->assertStringNotContainsString('alert-info', $previewHtml);
        $this->assertStringNotContainsString('text-muted', $previewHtml);
        $this->assertStringNotContainsString('text-warning', $previewHtml);
        $this->assertStringNotContainsString('text-muted', $removeHtml);

        $css = file_get_contents(public_path('css/profile-photo-manager.css'));
        $this->assertNotFalse($css);
        $this->assertStringContainsString('var(--oc-surface', $css);
        $this->assertStringContainsString('var(--oc-cta-bg', $css);
        $this->assertStringNotContainsString('#1a1010', strtolower($css));
        $this->assertStringNotContainsString('#cfa46f', strtolower($css));
        $this->assertDoesNotMatchRegularExpression('/transition\s*:\s*all\b/i', $css);
        $this->assertSame(substr_count($css, '{'), substr_count($css, '}'));
    }
}
