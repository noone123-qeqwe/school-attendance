<?php

namespace Tests\Feature;

use App\Models\ProfileFacePhoto;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class FaceEnrollmentManagementDisplayTest extends TestCase
{
    use RefreshDatabase;

    private const CAMERA_SOURCE = 'camera-face-enrollment';

    public function test_student_face_management_shows_not_enrolled_without_camera_enrollment(): void
    {
        $student = $this->student('face-empty@example.test', '2766101');

        $this->actingAs($student)
            ->get(route('settings.biometrics.face'))
            ->assertOk()
            ->assertSee('Not Enrolled')
            ->assertSee('No face photo')
            ->assertDontSee(route('profile.face.enrollment.photo'), false);

        $this->get(route('profile.face.enrollment.photo'))->assertNotFound();
    }

    public function test_student_sees_its_own_enrolled_photo_and_saved_enrollment_date_after_refresh(): void
    {
        $student = $this->student('face-enrolled@example.test', '2766102');
        $this->saveCameraPhoto($student, 'front-photo-for-student-2766102', '2026-12-17 09:30:00');

        $page = $this->actingAs($student)->get(route('settings.biometrics.face'));
        $page->assertOk()
            ->assertSee('Enrolled')
            ->assertSee('December 17, 2026')
            ->assertSee(route('profile.face.enrollment.photo'), false);

        $this->get(route('profile.face.enrollment.photo'))
            ->assertOk()
            ->assertHeader('Content-Type', 'image/jpeg')
            ->assertHeader('Cache-Control', 'max-age=0, no-store, private')
            ->assertSee('front-photo-for-student-2766102');

        $this->get(route('settings.biometrics.face'))
            ->assertOk()
            ->assertSee('December 17, 2026');
    }

    public function test_repeated_live_mismatches_suggest_an_update_until_the_face_is_registered_again(): void
    {
        $student = $this->student('face-changed@example.test', '2766110');
        $this->saveCameraPhoto($student, 'old-look', '2026-12-10 11:00:00');
        $advisor = app(\App\Services\FaceEnrollmentAdvisor::class);
        $version = app(\App\Services\FaceReferenceEmbeddingCache::class)->metadata($student->id, true)['version'];
        $advisor->recordMismatch($student->id, $version);
        $advisor->recordMismatch($student->id, $version);
        $this->actingAs($student)->get(route('settings.biometrics.face'))->assertDontSee('If your look has changed');

        $advisor->recordMismatch($student->id, $version);
        $this->get(route('settings.biometrics.face'))->assertOk()->assertSee('If your look has changed')
            ->assertSee('change your password');

        DB::table('profile_face_photos')->where('user_id', $student->id)->update(['updated_at' => '2026-12-20 11:00:00']);
        $this->get(route('settings.biometrics.face'))->assertOk()->assertDontSee('If your look has changed');
    }

    public function test_enrollment_photo_is_bound_to_the_signed_in_student(): void
    {
        $first = $this->student('face-first@example.test', '2766103');
        $second = $this->student('face-second@example.test', '2766104');
        $this->saveCameraPhoto($first, 'first-students-face', '2026-12-10 11:00:00');
        $this->saveCameraPhoto($second, 'second-students-face', '2026-12-11 11:00:00');

        $this->actingAs($first)->get(route('profile.face.enrollment.photo'))
            ->assertOk()->assertSee('first-students-face')->assertDontSee('second-students-face');

        $this->assertSame(
            $second->id,
            ProfileFacePhoto::where('user_id', $second->id)->value('user_id'),
            'The second capture remains stored against the second student account.'
        );
    }

    public function test_super_admin_can_review_enrollment_on_student_record_but_other_admins_cannot_read_photo(): void
    {
        $student = $this->student('face-admin-review@example.test', '2766105');
        $this->saveCameraPhoto($student, 'admin-review-face', '2026-12-12 12:00:00');
        $superAdmin = $this->admin('super_admin');

        $this->actingAs($superAdmin)->withSession(['admin_2fa_verified' => true])
            ->get(route('admin.student', $student))
            ->assertOk()
            ->assertSee('Face enrollment')
            ->assertSee('December 12, 2026')
            ->assertSee(route('admin.student.face-photo', $student), false);

        $this->get(route('admin.student.face-photo', $student))
            ->assertOk()->assertSee('admin-review-face');

    }

    public function test_data_entry_admin_cannot_read_student_face_photo(): void
    {
        $student = $this->student('face-data-entry@example.test', '2766107');
        $this->saveCameraPhoto($student, 'protected-face', '2026-12-14 14:00:00');
        $dataEntryAdmin = $this->admin('data_entry');

        $this->actingAs($dataEntryAdmin)
            ->withSession([
                'admin_2fa_verified' => true,
                'admin_2fa_user_id' => $dataEntryAdmin->id,
                'admin_2fa_verified_at' => now()->timestamp,
            ])
            ->get(route('admin.student.face-photo', $student))
            ->assertForbidden();
    }

    public function test_unreadable_saved_photo_returns_not_found_for_the_ui_fallback(): void
    {
        $student = $this->student('face-unreadable@example.test', '2766106');
        $this->saveCameraPhoto($student, 'corrupt-preview', '2026-12-13 13:00:00', corrupt: true);

        $this->actingAs($student)
            ->get(route('settings.biometrics.face'))
            ->assertOk()
            ->assertSee('Photo unavailable')
            ->assertSee('December 13, 2026');

        $this->get(route('profile.face.enrollment.photo'))->assertNotFound();
    }

    private function student(string $email, string $studentNumber): User
    {
        return User::forceCreate([
            'name' => 'Enrollment Display Student',
            'email' => $email,
            'student_number' => $studentNumber,
            'password' => bcrypt('EnrollmentDisplayTest26!'),
            'role' => 'student',
            'is_active' => true,
        ]);
    }

    private function admin(string $adminRole): User
    {
        return User::forceCreate([
            'name' => ucfirst($adminRole).' Enrollment Display Admin',
            'email' => $adminRole.'.enrollment-display@example.test',
            'employee_id' => 'ENR-'.strtoupper($adminRole),
            'password' => bcrypt('EnrollmentDisplayTest26!'),
            'role' => 'admin',
            'admin_sub_role' => $adminRole,
            'is_active' => true,
        ]);
    }

    private function saveCameraPhoto(User $student, string $front, string $updatedAt, bool $corrupt = false): void
    {
        $payload = $corrupt
            ? 'not-a-valid-encrypted-photo'
            : Crypt::encryptString(json_encode([
                'format' => 'camera-views-v1',
                'views' => [
                    'front' => base64_encode($front),
                    'left' => base64_encode('left-photo'),
                    'right' => base64_encode('right-photo'),
                ],
            ], JSON_THROW_ON_ERROR));

        ProfileFacePhoto::forceCreate([
            'user_id' => $student->id,
            'image_ciphertext' => $payload,
            'mime_type' => 'image/jpeg',
            'source_path' => self::CAMERA_SOURCE,
        ]);

        DB::table('profile_face_photos')->where('user_id', $student->id)->update([
            'created_at' => '2024-01-01 08:00:00',
            'updated_at' => $updatedAt,
        ]);
    }
}
