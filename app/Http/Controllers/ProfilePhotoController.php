<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use App\Exceptions\FaceAlreadyRegisteredException;
use App\Models\FaceBiometricEnrollment;
use App\Models\PeerFaceEnrollment;
use App\Models\User;
use App\Models\UserProfileAvatar;
use App\Services\Biometric\BiometricErrorCode;
use App\Services\FaceAttendanceChallenge;
use App\Services\FaceAttendanceConsent;
use App\Services\FaceEvidenceGuard;
use App\Services\FaceOwnershipGuard;
use App\Services\LiveProfileFaceMatcher;
use App\Services\FaceReferenceEmbeddingCache;
use App\Services\FeatureFlagService;
use App\Services\ProfileFaceEnrollmentService;
use App\Services\ProfileFacePhotoService;

class ProfilePhotoController extends Controller
{
    /** Stream the authenticated student's own encrypted face enrollment preview. */
    public function showFaceEnrollmentPhoto(Request $request)
    {
        $student = $request->user();
        abort_unless($student && ($student->isStudent() || $student->isTeacher()), 403);

        return $this->faceEnrollmentImage($student);
    }

    /** Stream a student's encrypted face enrollment preview to an administrator. */
    public function showStudentFaceEnrollmentPhoto(Request $request, User $student)
    {
        abort_unless($request->user()?->canMutateAsAdmin(), 403);
        abort_unless($student->role === 'student', 404);

        return $this->faceEnrollmentImage($student);
    }

    private function faceEnrollmentImage(User $student)
    {
        $image = app(ProfileFacePhotoService::class)->cameraPreview($student);
        abort_if(!is_string($image) || $image === '', 404);

        return response($image, 200, [
            'Content-Type' => 'image/jpeg',
            'Content-Disposition' => 'inline; filename="face-enrollment.jpg"',
            'Cache-Control' => 'private, no-store, max-age=0',
            'Pragma' => 'no-cache',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /** Bind a fresh camera scan to this student, session and current enrollment. */
    public function startFaceEnrollment(Request $request, FaceAttendanceChallenge $challenges)
    {
        return $this->handleFaceEnrollment($request, $challenges, true);
    }

    public function enrollFace(Request $request, FaceAttendanceChallenge $challenges)
    {
        return $this->handleFaceEnrollment($request, $challenges, false);
    }

    private function handleFaceEnrollment(Request $request, FaceAttendanceChallenge $challenges, bool $start)
    {
        $user = $request->user();
        abort_unless($user && ($user->isStudent() || $user->isTeacher()) && $user->isActive(), 403);

        $request->validate(['user_id' => ['prohibited'], 'student_id' => ['prohibited']]);

        if (!app(FeatureFlagService::class)->enabled('feature.face_verification')) {
            return response()->json(['success' => false, 'code' => 'FACE_VERIFICATION_DISABLED',
                'message' => 'Face registration is currently unavailable.'], 503);
        }

        $consent = app(FaceAttendanceConsent::class);
        $approved = $user->isStudent() && $consent->approved($user);
        if (!$approved && (!$request->boolean('consent_accepted')
            || ($user->isStudent() && !$request->boolean('adult_confirmed')))) {
            return response()->json(['success' => false, 'code' => 'CONSENT_REQUIRED',
                'message' => $user->isTeacher() ? 'Please confirm consent before registering your face.'
                    : 'Adult students can give consent here. Minors need guardian consent recorded by the school.'], 422);
        }

        $cache = app(FaceReferenceEmbeddingCache::class);
        if ($start) {
            $version = $cache->metadata((int) $user->id, true)['version'] ?? null;
            if ($version !== null && !$request->boolean('replace_existing')) {
                return response()->json(['success' => false, 'message' => 'Confirm that you want to replace your saved face.'], 409);
            }
            if (!app(LiveProfileFaceMatcher::class)->attendanceReady()) {
                return response()->json(['success' => false, 'message' => 'Camera checks are temporarily unavailable.'], 503);
            }

            return response()->json($challenges->issueForEnrollment($request, $approved, $version))
                ->header('Cache-Control', 'no-store');
        }

        $request->validate([
            'face_challenge' => ['required', 'string', 'size:64'],
            'face_images' => ['required', 'array:0,1,2', 'size:3'],
            'face_images.*' => 'required|image|mimes:jpeg,jpg|max:2048|dimensions:min_width=100,min_height=100,max_width=1280,max_height=1280',
        ]);
        $ticket = $challenges->consumeForEnrollment($request);
        if (!$ticket || $ticket['approved'] !== $approved) {
            return response()->json(['success' => false, 'code' => 'FACE_CHALLENGE_INVALID',
                'message' => 'The scan expired or your consent changed. Start a new scan.'], 422);
        }

        $photos = app(ProfileFacePhotoService::class);
        $views = $hashes = [];
        for ($i = 0; $i < FaceAttendanceChallenge::ENROLL_COUNT; $i++) {
            $bytes = $request->file('face_images.'.$i)->get();
            $hashes[] = hash('sha256', $bytes);
            $normalized = $photos->normalizeForMatching($bytes);
            if ($normalized === null) {
                return response()->json(['success' => false, 'code' => 'PROFILE_IMAGE_UNREADABLE',
                    'message' => 'A camera sample could not be read. Start a new scan.'], 422);
            }
            $views[] = $normalized;
        }

        if (!app(FaceEvidenceGuard::class)->claim((int) $user->id, $hashes)) {
            return response()->json([
                'success' => false,
                'code' => 'LIVENESS_FAILED',
                'error_code' => BiometricErrorCode::LIVENESS_VERIFICATION_FAILED,
                'retryable' => true,
                'message' => 'Repeated camera frames detected. Start a new live scan.',
            ], 422);
        }
        $quality = app(ProfileFaceEnrollmentService::class)->validateViews($views, $user);
        if (!$quality['valid']) {
            $canonical = BiometricErrorCode::fromLegacyCode((string) ($quality['code'] ?? 'BACKEND_VERIFICATION_ERROR'));
            return response()->json([
                'success' => false,
                'code' => $quality['code'],
                'error_code' => $canonical,
                'retryable' => BiometricErrorCode::retryable($canonical),
                'message' => $quality['message'],
            ], $quality['code'] === 'MATCHER_UNAVAILABLE' ? 503 : 422);
        }

        $jpeg = $views[$quality['reference_index']];
        unset($views);
        try {
            $metadata = app(FaceOwnershipGuard::class)->saveIfUnused($user, $quality['embeddings'] ?? null, fn () => DB::transaction(function () use ($photos, $consent, $user, $jpeg, $ticket, $cache, $quality) {
                $student = User::query()->lockForUpdate()->find($user->id);
                if (!$student || !($student->isStudent() || $student->isTeacher()) || !$student->isActive()
                    || $ticket['approved'] !== $consent->approved($student)
                    || $ticket['version'] !== ($cache->metadata((int) $student->id, true)['version'] ?? null)) {
                    return null;
                }
                if ($student->isStudent() && !$ticket['approved']) {
                    $consent->update($student, $student, 'adult_student');
                }
                $matchesPrevious = $cache->matchesCurrentEnrollment((int) $student->id, $quality['embeddings'] ?? null);
                $photos->saveCameraEnrollment($student, $jpeg);
                $meta = $cache->metadata((int) $student->id, true);
                $templateCiphertext = (is_array($meta) && is_array($quality['embeddings'] ?? null))
                    ? $cache->encryptTemplate($meta['version'], (int) $student->id, $quality['embeddings'])
                    : null;
                $retentionDays = max(30, (int) config('biometric.retention_days', 365));
                FaceBiometricEnrollment::query()->updateOrCreate(
                    ['user_id' => $student->id],
                    [
                        'status' => 'enrolled',
                        'provider' => 'local_live',
                        'external_ref_id' => 'local_live_' . $student->id,
                        'reference_format' => 'sface-f32le-v1',
                        'template_ciphertext' => $templateCiphertext,
                        'reference_sha256' => hash('sha256', $jpeg),
                        'sample_count' => FaceAttendanceChallenge::ENROLL_COUNT,
                        'consent_version' => FaceAttendanceConsent::NOTICE_VERSION,
                        'consented_at' => now(),
                        'liveness_verified_at' => now(),
                        'retention_expires_at' => now()->addDays($retentionDays),
                        'revoked_at' => null,
                        'revoked_reason' => null,
                    ]
                );
                PeerFaceEnrollment::where('user_id', $student->id)
                    ->where('verifier_subject_ref', 'local_profile_face_' . $student->id)
                    ->whereNotNull('revoked_at')
                    ->update(['revoked_at' => null, 'consented_at' => now()]);
                activity('biometric')->causedBy($student)->withProperties([
                    'consent' => true, 'notice_version' => FaceAttendanceConsent::NOTICE_VERSION,
                    'matches_previous_face' => $matchesPrevious,
                ])->log('Updated frontal camera face enrollment');

                return $meta;
            }));
        } catch (FaceAlreadyRegisteredException) {
            return response()->json(BiometricErrorCode::payload(BiometricErrorCode::FACE_ALREADY_REGISTERED), 409);
        } catch (\Throwable $e) {
            Log::error('Camera face enrollment storage failed', ['exception' => $e::class]);

            return response()->json(['success' => false, 'message' => 'Your face could not be saved securely. Try again.'], 500);
        }

        if ($metadata === null) {
            return response()->json(['success' => false, 'message' => 'Your account or profile changed. Refresh before trying again.'], 409);
        }
        $cache->put((int) $user->id, $metadata['version'], $quality['embeddings']);

        return response()->json(['success' => true, 'view_count' => 1, 'message' => 'Face registered securely.']);
    }

    /**
     * Upload and update the authenticated user's profile picture.
     */
    public function update(Request $request)
    {
        $request->validate([
            'profile_image' => 'required|image|mimes:jpeg,png,jpg,webp,gif|max:5120|dimensions:min_width=100,min_height=100,max_width=5000,max_height=5000',
        ], [
            'profile_image.required' => 'Please select an image file to upload.',
            'profile_image.image' => 'The selected file must be a valid image.',
            'profile_image.mimes' => 'Unsupported image format. Use JPG, PNG, WEBP, or GIF for face matching.',
            'profile_image.max' => 'Image is too large. Maximum size is 5 MB.',
            'profile_image.dimensions' => 'Image dimensions must be between 100×100 and 5000×5000 pixels.',
        ]);

        /** @var \App\Models\User|null $user */
        $user = Auth::user();
        if (!$user) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized. Please sign in again.',
            ], 401);
        }

        $file = $request->file('profile_image');
        if (!$file || !$file->isValid()) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid file upload. Please choose a valid image.',
            ], 422);
        }

        $rawUploadBytes = $file->get();
        $profileFacePhotos = app(ProfileFacePhotoService::class);
        $normalizedFacePhoto = $profileFacePhotos->normalizeForMatching($rawUploadBytes);
        if ($normalizedFacePhoto === null) {
            return $this->faceEnrollmentFailure($request, [
                'code' => 'PROFILE_IMAGE_UNREADABLE',
                'message' => 'Choose a readable JPG, PNG, WEBP, or GIF photo with dimensions between 100 and 5000 pixels.',
            ], 422);
        }

        $faceMatchingEnabled = $user->role === 'student'
            && app(FeatureFlagService::class)->enabled('feature.face_verification');
        if ($faceMatchingEnabled) {
            $quality = app(ProfileFaceEnrollmentService::class)->validate($normalizedFacePhoto);
            if (!$quality['valid']) {
                $status = $quality['code'] === 'MATCHER_UNAVAILABLE' ? 503 : 422;
                return $this->faceEnrollmentFailure($request, $quality, $status);
            }
        }

        $successMessage = $faceMatchingEnabled
            ? 'Profile photo saved and checked for attendance face matching.'
            : 'Profile picture updated successfully!';

        $storedPath = null;
        try {
            // Secure internal filename generation (prefer server-detected MIME extension over client filename)
            $extension = strtolower($file->guessExtension() ?: $file->getClientOriginalExtension() ?: 'jpg');
            if (!in_array($extension, ['jpg', 'jpeg', 'png', 'webp', 'gif'], true)) {
                $extension = 'jpg';
            }
            $safeFilename = Str::uuid()->toString() . '.' . $extension;

            // Handle cloud storage if Cloudinary is explicitly configured, otherwise store EXIF-stripped image to public disk
            if (config('filesystems.default') === 'cloudinary' && config('filesystems.disks.cloudinary.url')) {
                $uploaded = app(\Cloudinary\Cloudinary::class)->uploadApi()->upload($file->getRealPath(), [
                    'folder' => 'profile_images',
                    'resource_type' => 'image',
                ]);
                $storedPath = isset($uploaded['secure_url']) ? (string) $uploaded['secure_url'] : null;
            } else {
                $reencoded = $this->stripExifForPublicImage($rawUploadBytes, $extension);
                if ($reencoded !== null) {
                    $targetPath = 'profile_images/' . Str::uuid()->toString() . '.' . $reencoded['ext'];
                    if (Storage::disk('public')->put($targetPath, $reencoded['bytes'])) {
                        $storedPath = $targetPath;
                    }
                } else {
                    $storedPath = $file->storeAs('profile_images', $safeFilename, 'public');
                }
            }
            if (!is_string($storedPath) || $storedPath === '') {
                throw new \RuntimeException('Profile photo storage failed.');
            }

            $avatarBackup = !str_starts_with($storedPath, 'http')
                ? $this->buildCompactAvatarBackup($rawUploadBytes, $extension)
                : null;

            $previousPath = $user->profile_image;
            DB::transaction(function () use ($user, $storedPath, $avatarBackup) {
                // Avatar changes must never create or replace biometric enrollment.
                $user->profile_image = $storedPath;
                $user->save();

                if ($avatarBackup !== null) {
                    try {
                        UserProfileAvatar::query()->updateOrCreate(
                            ['user_id' => $user->id],
                            [
                                'path' => ltrim(str_replace('\\', '/', $storedPath), '/'),
                                'mime_type' => $avatarBackup['mime'],
                                'image_base64' => base64_encode($avatarBackup['bytes']),
                            ]
                        );
                    } catch (\Throwable) {
                        // Never block upload if optional avatar persistence table is unavailable.
                    }
                } elseif (str_starts_with($storedPath, 'http')) {
                    try {
                        UserProfileAvatar::query()->whereKey($user->id)->delete();
                    } catch (\Throwable) {}
                }
            });

            if ($this->isSafeLocalProfileImagePath($previousPath)) {
                Storage::disk('public')->delete($previousPath);
            }

            // Safe debug log without sensitive information
            Log::info('Profile photo updated', [
                'user_id' => $user->id,
                'role' => $user->role,
                'disk' => config('filesystems.default') === 'cloudinary' ? 'cloudinary' : 'public',
            ]);

            if ($request->expectsJson() || $request->wantsJson() || $request->ajax()) {
                return response()->json([
                    'success' => true,
                    'message' => $successMessage,
                    'image_url' => $user->profile_photo_url,
                    'versioned_url' => $user->profile_photo_url_with_version,
                    'has_custom' => true,
                    'face_match_ready' => $faceMatchingEnabled,
                ]);
            }

            return back()->with('success', $successMessage);
        } catch (\Throwable $e) {
            if ($storedPath && !str_starts_with($storedPath, 'http') && $user->profile_image !== $storedPath) {
                Storage::disk('public')->delete($storedPath);
            }
            Log::error('Profile photo upload error: ' . $e->getMessage(), [
                'user_id' => $user->id ?? null,
            ]);

            if ($request->expectsJson() || $request->wantsJson() || $request->ajax()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Unable to update your profile picture. Please try again.',
                ], 500);
            }

            return back()->with('error', 'Unable to update your profile picture. Please try again.');
        }
    }

    private function faceEnrollmentFailure(Request $request, array $result, int $status): mixed
    {
        $message = (string) ($result['message'] ?? 'This photo could not be used for face matching.');
        $code = (string) ($result['code'] ?? 'PROFILE_IMAGE_QUALITY');

        if ($request->expectsJson() || $request->wantsJson() || $request->ajax()) {
            return response()->json([
                'success' => false,
                'code' => $code,
                'message' => $message,
                'errors' => ['profile_image' => [$message]],
            ], $status);
        }

        if ($status === 422) {
            return back()->withErrors(['profile_image' => $message]);
        }

        return back()->with('error', $message);
    }

    /**
     * Delete and remove the authenticated user's profile picture, restoring the default avatar.
     */
    public function destroy(Request $request)
    {
        /** @var \App\Models\User|null $user */
        $user = Auth::user();
        if (!$user) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized.',
            ], 401);
        }

        try {
            $hadFaceEnrollment = \App\Models\ProfileFacePhoto::where('user_id', $user->id)->exists();
            $previousPath = $user->profile_image;

            DB::transaction(function () use ($user, $previousPath) {
                app(\App\Services\ProfileFacePhotoService::class)->delete($user);
                FaceBiometricEnrollment::where('user_id', $user->id)
                    ->whereNull('revoked_at')
                    ->update([
                        'status' => 'revoked',
                        'template_ciphertext' => null,
                        'reference_sha256' => null,
                        'revoked_at' => now(),
                        'revoked_reason' => 'profile_photo_deleted',
                    ]);
                PeerFaceEnrollment::where('user_id', $user->id)
                    ->whereNull('revoked_at')
                    ->update(['revoked_at' => now()]);
                try {
                    UserProfileAvatar::query()->whereKey($user->id)->delete();
                } catch (\Throwable) {}
                if ($previousPath) {
                    $user->profile_image = null;
                    $user->save();
                }
            });

            if ($this->isSafeLocalProfileImagePath($previousPath)) {
                Storage::disk('public')->delete($previousPath);
            }

            if ($previousPath || $hadFaceEnrollment) {
                Log::info('Profile photo and/or face enrollment removed', [
                    'user_id' => $user->id,
                    'role' => $user->role,
                    'removed_profile_image' => (bool) $previousPath,
                    'removed_face_enrollment' => $hadFaceEnrollment,
                ]);
            }

            if ($request->expectsJson() || $request->wantsJson() || $request->ajax()) {
                return response()->json([
                    'success' => true,
                    'message' => 'Profile picture removed successfully.',
                    'image_url' => $user->profile_photo_url,
                    'versioned_url' => $user->profile_photo_url,
                    'has_custom' => false,
                ]);
            }

            return back()->with('success', 'Profile picture removed successfully.');
        } catch (\Throwable $e) {
            Log::error('Profile photo delete error: ' . $e->getMessage(), [
                'user_id' => $user->id ?? null,
            ]);

            if ($request->expectsJson() || $request->wantsJson() || $request->ajax()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Unable to remove profile picture. Please try again.',
                ], 500);
            }

            return back()->with('error', 'Unable to remove profile picture. Please try again.');
        }
    }

    private function isSafeLocalProfileImagePath(?string $path): bool
    {
        if (!is_string($path) || $path === '' || str_starts_with($path, 'http')) {
            return false;
        }

        $normalized = str_replace('\\', '/', ltrim($path, '/'));

        return str_starts_with($normalized, 'profile_images/')
            && !str_contains($normalized, '..')
            && !str_contains($normalized, "\0");
    }

    /**
     * Re-encode non-animated raster images via GD so EXIF/GPS metadata is stripped before public storage.
     *
     * @return array{bytes: string, ext: string}|null
     */
    private function stripExifForPublicImage(string $rawBytes, string $extension): ?array
    {
        if ($extension === 'gif' || !function_exists('imagecreatefromstring')) {
            return null;
        }

        $img = @imagecreatefromstring($rawBytes);
        if ($img === false) {
            return null;
        }

        try {
            ob_start();
            if ($extension === 'png' && function_exists('imagepng')) {
                imagesavealpha($img, true);
                imagepng($img, null, 6);
                $outExt = 'png';
            } elseif ($extension === 'webp' && function_exists('imagewebp')) {
                imagesavealpha($img, true);
                imagewebp($img, null, 88);
                $outExt = 'webp';
            } elseif (function_exists('imagejpeg')) {
                imagejpeg($img, null, 88);
                $outExt = 'jpg';
            } else {
                ob_end_clean();
                return null;
            }
            $bytes = ob_get_clean();
            if (!is_string($bytes) || $bytes === '') {
                return null;
            }

            return ['bytes' => $bytes, 'ext' => $outExt];
        } finally {
            imagedestroy($img);
        }
    }

    /**
     * Produce a compact max-512px EXIF-stripped raster copy for durable DB persistence across container redeploys.
     *
     * @return array{bytes: string, mime: string}|null
     */
    private function buildCompactAvatarBackup(string $rawBytes, string $extension): ?array
    {
        if (!function_exists('imagecreatefromstring')) {
            return null;
        }
        $src = @imagecreatefromstring($rawBytes);
        if ($src === false) {
            return null;
        }
        $dst = null;
        try {
            $w = imagesx($src);
            $h = imagesy($src);
            if ($w <= 0 || $h <= 0) {
                return null;
            }
            $maxSide = 512;
            $scale = min(1.0, $maxSide / max($w, $h));
            $nw = max(1, (int) round($w * $scale));
            $nh = max(1, (int) round($h * $scale));
            $target = $src;
            if ($scale < 1.0) {
                $dst = imagecreatetruecolor($nw, $nh);
                if ($dst === false) {
                    return null;
                }
                if ($extension === 'png' || $extension === 'webp') {
                    imagealphablending($dst, false);
                    imagesavealpha($dst, true);
                }
                imagecopyresampled($dst, $src, 0, 0, 0, 0, $nw, $nh, $w, $h);
                $target = $dst;
            }
            ob_start();
            if ($extension === 'png' && function_exists('imagepng')) {
                imagesavealpha($target, true);
                imagepng($target, null, 6);
                $mime = 'image/png';
            } elseif ($extension === 'webp' && function_exists('imagewebp')) {
                imagewebp($target, null, 85);
                $mime = 'image/webp';
            } elseif (function_exists('imagejpeg')) {
                imagejpeg($target, null, 86);
                $mime = 'image/jpeg';
            } else {
                ob_end_clean();
                return null;
            }
            $bytes = ob_get_clean();
            if (!is_string($bytes) || $bytes === '') {
                return null;
            }
            return ['bytes' => $bytes, 'mime' => $mime];
        } finally {
            if ($dst) {
                imagedestroy($dst);
            }
            imagedestroy($src);
        }
    }
}
