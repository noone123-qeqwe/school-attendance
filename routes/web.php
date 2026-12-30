<?php

use App\Http\Controllers\PTController;
use App\Http\Controllers\AttendanceController;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Cache;
use App\Http\Controllers\ClassController;
use App\Http\Controllers\HomeController;
use App\Http\Middleware\RequireAdminPassword;


// WebAuthn login & first-time setup — works for both guests and authenticated users
Route::post('/webauthn/login-options', [App\Http\Controllers\WebAuthnController::class, 'loginOptions'])->middleware('throttle:webauthn.options')->block(10, 10)->name('webauthn.login.options');
Route::post('/webauthn/available-methods', [App\Http\Controllers\WebAuthnController::class, 'availableMethods'])->middleware('throttle:webauthn.options')->name('webauthn.available.methods');
Route::post('/webauthn/login', [App\Http\Controllers\WebAuthnController::class, 'login'])->middleware('throttle:login')->block(10, 10)->name('webauthn.login');
Route::post('/webauthn/face-login-options', [App\Http\Controllers\WebAuthnController::class, 'faceLoginOptions'])->middleware('throttle:webauthn.options')->block(10, 10)->name('webauthn.face.options');
Route::post('/webauthn/face-login-chunk', [App\Http\Controllers\WebAuthnController::class, 'faceLoginChunk'])->middleware('throttle:120,1,face-login-chunk')->name('webauthn.face.chunk');
Route::post('/webauthn/face-login', [App\Http\Controllers\WebAuthnController::class, 'faceLogin'])->middleware('throttle:login')->block(10, 10)->name('webauthn.face.login');
Route::post('/webauthn/setup-options', function () { return response()->json(['success' => false, 'message' => 'Sign in, authorize this browser, then register a credential in Settings.'], 403); })->middleware(['throttle:login', 'bot.protect:honeypot'])->block(10, 10)->name('webauthn.setup.options');
Route::post('/webauthn/setup-register', function () { return response()->json(['success' => false, 'message' => 'Sign in, authorize this browser, then register a credential in Settings.'], 403); })->middleware('throttle:login')->block(10, 10)->name('webauthn.setup.register');
Route::post('/webauthn/native-biometric-login', [App\Http\Controllers\WebAuthnController::class, 'nativeBiometricLogin'])->middleware('throttle:login')->name('webauthn.native.login');

// Centralized Native Biometric Challenge-Response Login (Android / iOS hardware-signed)
Route::post('/biometric/native/login/challenge', [App\Http\Controllers\NativeBiometricAuthController::class, 'loginChallenge'])
    ->middleware('throttle:webauthn.options')
    ->name('biometric.native.login.challenge');
Route::post('/biometric/native/login', [App\Http\Controllers\NativeBiometricAuthController::class, 'login'])
    ->middleware('throttle:login')
    ->name('biometric.native.login');

// Web Session Face Biometric Verification Endpoints (mirrors /api/biometrics/face/* with session + CSRF)
Route::prefix('biometrics/face')->group(function () {
    Route::post('/verify/session', [App\Http\Controllers\Api\BiometricFaceController::class, 'createVerifySession'])
        ->middleware('throttle:webauthn.options')
        ->name('biometrics.face.verify.session');
    Route::post('/verify/complete', [App\Http\Controllers\Api\BiometricFaceController::class, 'completeVerify'])
        ->middleware('throttle:login')
        ->name('biometrics.face.verify.complete');
    Route::post('/session/cancel', [App\Http\Controllers\Api\BiometricFaceController::class, 'cancelSession'])
        ->middleware('throttle:60,1,face-session-cancel')
        ->name('biometrics.face.session.cancel');
});


// Intro page should always show, with private no-cache to evaluate destination correctly
Route::get('/', function () {
    return response()
        ->view('intro')
        ->header('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0, private');
})->name('intro');

// Service Worker with strict no-cache headers for instant mobile updates
Route::get('/sw.js', function () {
    $swPath = public_path('sw.js');
    if (!file_exists($swPath)) {
        abort(404);
    }
    $content = file_get_contents($swPath);
    return response($content, 200, [
        'Content-Type' => 'application/javascript; charset=utf-8',
        'Cache-Control' => 'no-cache, no-store, must-revalidate, max-age=0',
        'Pragma' => 'no-cache',
        'Expires' => '0',
        'Service-Worker-Allowed' => '/',
    ]);
})->name('pwa.sw');

// Web App Manifest with strict Content-Type and no-cache headers
Route::get('/manifest.json', function () {
    $manifestPath = public_path('manifest.json');
    if (!file_exists($manifestPath)) {
        abort(404);
    }
    $content = file_get_contents($manifestPath);
    return response($content, 200, [
        'Content-Type' => 'application/manifest+json; charset=utf-8',
        'Cache-Control' => 'no-cache, no-store, must-revalidate, max-age=0',
        'Pragma' => 'no-cache',
        'Expires' => '0',
    ]);
})->name('pwa.manifest');

// Direct Download for Native Android App (.apk)
Route::get('/download/apk', function (\Illuminate\Http\Request $request, \App\Services\VersionService $versionService) {
    $apkPath = public_path('downloads/SmartAttendance.apk');
    $apkHost = strtolower($request->getHost());
    if (app()->environment('local') && preg_match('/\A[a-z0-9-]+\.(?:ngrok-free\.dev|trycloudflare\.com)\z/', $apkHost)) {
        $tunnelApkPath = storage_path('app/SmartAttendance-' . $apkHost . '.apk');
        if (is_file($tunnelApkPath)) {
            $apkPath = $tunnelApkPath;
        }
    }
    if (!file_exists($apkPath)) {
        abort(404, 'APK file not found. Please ensure SmartAttendance.apk exists in public/downloads.');
    }
    $meta = $versionService->getApkArtifactMeta($apkPath);
    $headers = [
        'Content-Type' => 'application/vnd.android.package-archive',
        'Cache-Control' => 'no-cache, no-store, must-revalidate',
        'Pragma' => 'no-cache',
        'Expires' => '0',
        'Accept-Ranges' => 'bytes',
        'X-Content-Type-Options' => 'nosniff',
    ];
    if (!empty($meta['sha256'])) {
        $headers['X-Content-SHA256'] = $meta['sha256'];
        $headers['ETag'] = '"' . substr($meta['sha256'], 0, 24) . '"';
    }
    return response()->download($apkPath, 'SmartAttendance.apk', $headers);
})->name('pwa.download.apk');

// Digital Asset Links for Android Native App WebAuthn / Passkey Support
Route::get('/.well-known/assetlinks.json', function () {
    $path = public_path('.well-known/assetlinks.json');
    if (file_exists($path)) {
        $content = json_decode(file_get_contents($path), true);
        return response()->json($content, 200, [
            'Cache-Control' => 'no-cache, no-store, must-revalidate',
        ]);
    }
    return response()->json([
        [
            'relation' => [
                'delegate_permission/common.handle_all_urls',
                'delegate_permission/common.get_login_creds',
            ],
            'target' => [
                'namespace' => 'android_app',
                'package_name' => 'com.school.attendance',
                'sha256_cert_fingerprints' => [
                    'A9:76:4C:01:52:CE:31:10:E7:9D:E0:DE:A9:F6:AC:32:F1:97:81:F2:0E:09:E6:82:A9:D2:F0:C5:07:10:99:83',
                ],
            ],
        ],
    ], 200, [
        'Cache-Control' => 'no-cache, no-store, must-revalidate',
    ]);
});

// Public Storage Fallback (Ensures uploaded media/profile images work seamlessly on PaaS/Render even if storage:link symlink is absent)
Route::get('/storage/{path}', function (string $path) {
    if (str_contains($path, "\0") || preg_match('~(^|[/\\\\])\.\.?([/\\\\]|$)~', $path)) {
        abort(404);
    }

    $storageRoot = realpath(storage_path('app/public'));
    $cleanRel = str_replace('\\', '/', ltrim($path, '/\\'));
    $fullPath = $storageRoot !== false ? realpath(storage_path('app/public/' . $cleanRel)) : false;
    if ($storageRoot === false || $fullPath === false ||
        !str_starts_with($fullPath, $storageRoot . DIRECTORY_SEPARATOR) ||
        !is_file($fullPath)) {
        // Self-healing fallback for uploaded profile avatars after ephemeral container redeploys.
        if (preg_match('~^profile_images/[A-Za-z0-9._-]+\.(jpg|jpeg|png|webp|gif)$~i', $cleanRel)) {
            try {
                $backup = \App\Models\UserProfileAvatar::query()->where('path', $cleanRel)->first();
                if ($backup && in_array($backup->mime_type, ['image/jpeg', 'image/png', 'image/webp', 'image/gif'], true)) {
                    $bytes = base64_decode((string) $backup->image_base64, true);
                    if (is_string($bytes) && $bytes !== '') {
                        try {
                            \Illuminate\Support\Facades\Storage::disk('public')->put($cleanRel, $bytes);
                        } catch (\Throwable) {}
                        return response($bytes, 200, [
                            'Content-Type' => $backup->mime_type,
                            'Cache-Control' => 'private, max-age=300, must-revalidate',
                            'X-Content-Type-Options' => 'nosniff',
                        ]);
                    }
                }
                $owner = \App\Models\User::query()->where('profile_image', $cleanRel)->first();
                if ($owner) {
                    return response($owner->initials_avatar_svg, 200, [
                        'Content-Type' => 'image/svg+xml',
                        'Cache-Control' => 'no-store, must-revalidate',
                        'X-Content-Type-Options' => 'nosniff',
                    ]);
                }
            } catch (\Throwable) {}
        }
        abort(404);
    }

    $relativePath = strtolower(str_replace('\\', '/', substr($fullPath, strlen($storageRoot) + 1)));
    foreach (explode('/', $relativePath) as $segment) {
        if ($segment === '' || str_starts_with($segment, '.')) {
            abort(404);
        }
    }

    foreach (['excuse_attachments/', 'excuse_documents/', 'excuses/', 'backups/'] as $privatePrefix) {
        if (str_starts_with($relativePath, $privatePrefix)) {
            abort(404);
        }
    }

    $response = response()->file($fullPath);
    $response->setPrivate();
    $response->headers->set('Cache-Control', 'private, max-age=300, must-revalidate');
    $response->headers->set('X-Content-Type-Options', 'nosniff');

    $mimeType = strtolower((string) (@mime_content_type($fullPath) ?: 'application/octet-stream'));
    $safeInlineMimes = ['image/jpeg', 'image/png', 'image/gif', 'image/webp', 'image/bmp'];
    if (!in_array($mimeType, $safeInlineMimes, true)) {
        $safeFilename = preg_replace('/[^A-Za-z0-9._-]/', '_', basename($fullPath)) ?: 'download';
        $response->headers->set('Content-Disposition', 'attachment; filename="' . $safeFilename . '"');
        $response->headers->set('Content-Security-Policy', 'sandbox');
    }

    return $response;
})->where('path', '.*')->name('storage.fallback');

Route::get('/excuse-submissions/{excuseSubmission}/attachments/{index}', [App\Http\Controllers\ExcuseAttachmentController::class, 'show'])
    ->middleware(['auth', 'admin.ip', 'admin.2fa'])
    ->whereNumber('index')
    ->name('excuse-attachments.show');

Route::get('/SmartAttendance.apk', function () {
    return redirect()->route('pwa.download.apk');
});

// Fast PWA & Centralized Client Version Checks with ETag + short cache
Route::get('/pwa/version', function (\Illuminate\Http\Request $request, \App\Services\VersionService $versionService) {
    $swPath = public_path('sw.js');
    $swMtime = file_exists($swPath) ? filemtime($swPath) : time();
    $versionPath = base_path('version.json');
    $versionFingerprint = file_exists($versionPath) ? (@hash_file('sha256', $versionPath) ?: 'unreadable') : 'missing';
    $apkGradlePath = base_path('apps/android_app/app/build.gradle');
    $apkFilePath = public_path('downloads/SmartAttendance.apk');
    $apkHost = strtolower($request->getHost());
    if (app()->environment('local') && preg_match('/\A[a-z0-9-]+\.(?:ngrok-free\.dev|trycloudflare\.com)\z/', $apkHost)) {
        $tunnelApkPath = storage_path('app/SmartAttendance-' . $apkHost . '.apk');
        if (is_file($tunnelApkPath)) {
            $apkFilePath = $tunnelApkPath;
        }
    }
    $apkMtime = (file_exists($apkGradlePath) ? filemtime($apkGradlePath) : 0)
        . ':' . (file_exists($apkFilePath) ? filemtime($apkFilePath) : 0)
        . ':' . (file_exists($apkFilePath) ? filesize($apkFilePath) : 0);
    $cachedSwVersion = (string) Cache::get('pwa_sw_version', '');
    $rawRequestedVer = $request->query('v');
    $requestedVer = null;
    if (is_string($rawRequestedVer)) {
        $candidateVer = ltrim(trim($rawRequestedVer), 'vV ');
        $knownReleases = config('changelog.releases', []);
        if (preg_match('/^\d+(?:\.\d+){0,3}$/', $candidateVer) && is_array($knownReleases) && array_key_exists($candidateVer, $knownReleases)) {
            $requestedVer = $candidateVer;
        }
    }

    $baseUrl = $request->getSchemeAndHttpHost();
    $cacheKey = 'pwa_version_manifest_v2_' . hash('sha256', implode("\0", [
        $baseUrl,
        (string) $swMtime,
        $versionFingerprint,
        $apkFilePath,
        $apkMtime,
        $cachedSwVersion,
        $requestedVer !== null ? 'query:' . $requestedVer : 'default',
    ]));

    $versionData = Cache::remember($cacheKey, 60, static function () use ($baseUrl, $requestedVer, $apkFilePath, $versionService): array {
        return $versionService->getReleaseManifest([
            'base_url' => $baseUrl,
            'requested_changelog_version' => $requestedVer,
            'apk_file_path' => $apkFilePath,
            'include_legacy_apk_keys' => true,
            'include_internals' => false,
            'include_commit' => true,
            'include_installed_state' => true,
            'include_changelog' => true,
            'version_prefix_v' => true,
        ]);
    });

    $platformParam = is_string($request->query('platform')) ? strtolower(trim((string) $request->query('platform'))) : null;
    $clientVersionParam = is_string($request->query('cv'))
        ? (string) $request->query('cv')
        : (is_string($request->query('client_version')) ? (string) $request->query('client_version') : null);
    $rawClientCode = $request->query('v_code') ?? $request->query('client_version_code');
    $clientCodeParam = is_numeric($rawClientCode) ? (int) $rawClientCode : null;

    if ($platformParam !== null || $clientVersionParam !== null || $clientCodeParam !== null) {
        $versionData['compatibility'] = $versionService->checkClientCompatibility(
            $platformParam,
            $clientVersionParam,
            $clientCodeParam,
            $versionData['platforms'] ?? [],
            $versionData['update'] ?? []
        );
    }

    // Older web clients interpret any APK metadata as an instruction to download.
    // Filter after the cache lookup so native checks still see the Android release.
    if ($request->query->has('_t') && !$request->query->has('_apk_check')) {
        unset(
            $versionData['apk_version_code'],
            $versionData['apk_version_name'],
            $versionData['apk_download_url'],
            $versionData['apk_sha256'],
            $versionData['apk_size_bytes'],
            $versionData['apk_signing_cert_sha256']
        );
    }

    $etag = $versionService->computeManifestEtag($versionData);
    $headers = [
        'Cache-Control' => 'no-cache, no-store, must-revalidate, max-age=0',
        'Pragma'        => 'no-cache',
        'Expires'       => '0',
        'ETag'          => $etag,
    ];

    $ifNoneMatch = (string) $request->header('If-None-Match', '');
    if ($ifNoneMatch !== '') {
        $stripWeak = static fn (string $tag): string => preg_replace('/^W\//i', '', trim($tag)) ?? trim($tag);
        $targetTag = $stripWeak($etag);
        foreach (explode(',', $ifNoneMatch) as $candidateTag) {
            if (trim($candidateTag) === '*' || $stripWeak($candidateTag) === $targetTag) {
                return response('', 304, $headers);
            }
        }
    }

    return response()->json($versionData, 200, $headers);
})->middleware('throttle:60,1')->withoutMiddleware([
    \Illuminate\Session\Middleware\StartSession::class,
    \Illuminate\View\Middleware\ShareErrorsFromSession::class,
    \Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class,
    \Illuminate\Session\Middleware\AuthenticateSession::class,
    \App\Http\Middleware\CheckPasswordChange::class,
    \App\Http\Middleware\CheckAccountStatus::class,
    \App\Http\Middleware\EnsureStudentRegistrationApproved::class,
])->name('pwa.version');

// Client Update Endpoint: installs the target/latest version
Route::post('/pwa/update', function (\Illuminate\Http\Request $request, \App\Services\VersionService $versionService) {
    $validated = $request->validate([
        'version' => ['nullable', 'string', 'max:32', 'regex:/^v?\d+(?:\.\d+){0,3}$/i'],
    ]);

    $currentLatest = $versionService->getLatestVersion();
    $targetVer = $validated['version'] ?? null;
    $clean = $targetVer ? ltrim(trim((string) $targetVer), 'vV ') : $currentLatest;

    // Never permit silent version downgrades or arbitrary versions ahead of the current release.
    if (version_compare($clean, $currentLatest, '<')) {
        $clean = $currentLatest;
    } elseif (version_compare($clean, $currentLatest, '>')) {
        return response()->json([
            'success' => false,
            'message' => "Version {$clean} is not available for installation. Current release is {$currentLatest}.",
        ], 422, ['Cache-Control' => 'no-cache, no-store, must-revalidate']);
    }

    $installed = $versionService->installUpdate($clean);
    \App\Models\Setting::set('installed_version', $installed);
    if (version_compare($installed, $currentLatest, '>=')) {
        \App\Models\Setting::set('latest_version', $installed);
        \App\Models\Setting::set('system_version', $installed);
    }
    \App\Models\Setting::flushCache();

    try {
        \Illuminate\Support\Facades\Artisan::call('view:clear');
    } catch (\Throwable $e) {}

    activity('system')
        ->causedBy($request->user())
        ->withProperties(['installed_version' => $installed, 'ip' => $request->ip()])
        ->log("Applied system update to Version {$installed}");

    return response()->json([
        'success'           => true,
        'installed_version' => $installed,
        'current_version'   => $installed,
        'latest_version'    => $versionService->getLatestVersion(),
        'version_tag'       => 'v' . $installed,
        'is_up_to_date'     => $versionService->isUpToDate(),
        'message'           => "Successfully updated to Version {$installed}."
    ], 200, ['Cache-Control' => 'no-cache, no-store, must-revalidate']);
})->middleware(['auth', 'admin', 'admin.ip', 'admin.2fa', 'admin.auditor', 'admin.full', 'throttle:admin.sensitive'])->name('pwa.update');

// Public Legal Policies (accessible to guests and authenticated users)
Route::get('/privacy', [App\Http\Controllers\LegalController::class, 'privacy'])->name('privacy');
Route::get('/terms', [App\Http\Controllers\LegalController::class, 'terms'])->name('terms');

// Guest Routes (Public)
Route::middleware('guest')->group(function () {
    Route::get('/login', function () {
        return response()
            ->view('auth.login')
            ->header('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0, private')
            ->header('Pragma', 'no-cache')
            ->header('Expires', '0');
    })->name('login');
    Route::post('/login', [PTController::class, 'login'])->middleware(['throttle:login', 'bot.protect'])->name('login.submit');
    Route::controller(App\Http\Controllers\DeviceUsageController::class)->prefix('login/device')
        ->middleware('throttle:60,1,login-device')->group(function () {
            Route::post('challenge', 'challenge')->name('login.device.challenge');
            Route::post('recognize', 'recognize')->name('login.device.recognize');
            Route::post('resume', 'resume')->block(10, 10)->name('login.device.resume');
        });
    Route::controller(App\Http\Controllers\BorrowedDeviceAuthorizationController::class)
        ->prefix('device-authorization')
        ->name('device.auth.')
        ->group(function () {
            Route::get('/', 'show')->name('show');
            Route::post('/cancel', 'cancel')->name('cancel');
            Route::post('/face/options', 'faceOptions')->middleware('throttle:20,1,device-auth-face')->name('face.options');
            Route::post('/face/chunk', 'faceChunk')->middleware('throttle:40,1,device-auth-face')->name('face.chunk');
            Route::post('/face/verify', 'verifyFace')->middleware('throttle:15,1,device-auth-face')->name('face.verify');
            Route::post('/otp/send', 'sendOtp')->middleware('throttle:10,1,device-auth-otp')->name('otp.send');
            Route::post('/otp/verify', 'verifyOtp')->middleware('throttle:15,1,device-auth-verify')->name('otp.verify');
            Route::post('/recovery/verify', 'verifyRecoveryCode')->middleware('throttle:15,1,device-auth-verify')->name('recovery.verify');
        });
    Route::get('/csrf-token', function () {
        return response()->json(['token' => csrf_token()], 200, [
            'Cache-Control' => 'private, no-store, max-age=0',
        ]);
    })->name('csrf.token');

    Route::get('/register', fn () => view('auth.register'))->name('register');
    Route::post('/register', [PTController::class, 'register'])->middleware(['throttle:login', 'bot.protect'])->name('register.submit');

    // Forgot Password (OTP flow)
    Route::get('/forgot-password', [App\Http\Controllers\OtpController::class, 'forgotForm'])->middleware('throttle:30,1,forgot-form')->name('otp.forgot.form');
    Route::post('/forgot-password', [App\Http\Controllers\OtpController::class, 'sendForgotOtp'])->middleware(['throttle:password.reset', 'bot.protect'])->name('otp.forgot.send');
    Route::post('/forgot-password/resend', [App\Http\Controllers\OtpController::class, 'resendForgotOtp'])->middleware(['throttle:otp.send', 'bot.protect:honeypot'])->name('otp.forgot.resend');
    Route::get('/verify-otp', [App\Http\Controllers\OtpController::class, 'verifyForm'])->name('otp.verify.form');
    Route::post('/verify-otp', [App\Http\Controllers\OtpController::class, 'verifyOtp'])->middleware('throttle:otp.verify')->name('otp.verify');
    Route::get('/reset-password', [App\Http\Controllers\OtpController::class, 'resetForm'])->name('otp.reset.form');
    Route::post('/reset-password', [App\Http\Controllers\OtpController::class, 'resetPassword'])->middleware('throttle:password.change')->name('otp.reset');

    // Registration email OTP
    Route::post('/otp/send-register', [App\Http\Controllers\OtpController::class, 'sendRegisterOtp'])->middleware(['throttle:otp.send', 'bot.protect:honeypot'])->name('otp.register.send');
    Route::post('/otp/verify-register', [App\Http\Controllers\OtpController::class, 'verifyRegisterOtp'])->middleware('throttle:otp.verify')->name('otp.register.verify');

    // Recovery code login
    Route::post('/recovery/login', [App\Http\Controllers\RecoveryCodeController::class, 'login'])->middleware(['throttle:login', 'bot.protect'])->name('recovery.login');
});

// Authenticated Routes (Protected) - Shared
Route::middleware('auth')->group(function () {
    Route::post('/logout', [PTController::class, 'logout'])->name('logout');
    Route::get('/device-authorization/complete', [App\Http\Controllers\BorrowedDeviceAuthorizationController::class, 'complete'])->name('device.auth.complete');
    Route::get('/settings/biometrics/face', [App\Http\Controllers\HomeController::class, 'faceRegistration'])->middleware(['admin.ip', 'admin.2fa'])->name('settings.biometrics.face');
    Route::delete('/settings/biometrics/face/consent', [App\Http\Controllers\FaceAttendanceConsentController::class, 'withdraw'])->middleware(['admin.ip', 'admin.2fa', App\Http\Middleware\RequireBiometricPassword::class])->name('profile.face.withdraw');
    Route::get('/device-usage', [App\Http\Controllers\DeviceUsageController::class, 'show'])->name('device.usage.show');
    Route::controller(App\Http\Controllers\DeviceUsageController::class)->prefix('device-usage')
        ->middleware(['admin.ip', 'admin.2fa'])->group(function () {
            Route::get('devices', 'devices')->middleware('throttle:30,1,devices')->name('device.usage.devices');
            Route::get('security-activity', 'securityActivity')->middleware('throttle:30,1,devices')->name('device.usage.activity-log');
            Route::post('challenge', 'challenge')->middleware('throttle:15,1,device-proof')->name('device.usage.challenge');
            Route::post('/', 'authorizeBrowser')->middleware('throttle:5,1,device-manage')->block(10, 10)->name('device.usage.choose');
            Route::delete('devices/{device}', 'revoke')->whereUuid('device')
                ->middleware('throttle:5,1,device-manage')->block(10, 10)->name('device.usage.revoke');
        });
    Route::post('/device-usage/activity', [App\Http\Controllers\DeviceUsageController::class, 'activity'])->middleware('throttle:60,1')->name('device.usage.activity');
    Route::get('/device-usage/status', [App\Http\Controllers\DeviceUsageController::class, 'status'])->middleware('throttle:60,1')->name('device.usage.status');
    Route::get('/student/pending-approval', function () {
        abort_unless(auth()->user()?->isStudent(), 403);
        if (!auth()->user()->student_registration_pending) {
            return redirect()->route('home');
        }
        return view('auth.student-pending-approval');
    })->name('student.pending-approval');
    Route::get('/password/change', [App\Http\Controllers\HomeController::class, 'showPasswordChangeForm'])->middleware('admin.ip')->name('password.change.form');
    Route::post('/password/change', [App\Http\Controllers\HomeController::class, 'submitPasswordChange'])->middleware(['admin.ip', 'throttle:password.change'])->name('password.change.submit');

    // Sensitive shared routes require Admin IP whitelist & Admin 2FA when invoked by an admin session
    Route::middleware(['admin.ip', 'admin.2fa'])->group(function () {
        // Change Password via OTP (all authenticated roles)
        Route::post('/otp/send-change', [App\Http\Controllers\OtpController::class, 'sendChangeOtp'])->middleware('throttle:otp.send')->name('otp.change.send');
        Route::post('/otp/change-password', [App\Http\Controllers\OtpController::class, 'changePassword'])->middleware('throttle:password.change')->name('otp.change');

        // Change Email via Email OTP (all authenticated roles)
        Route::post('/otp/send-email-change', [App\Http\Controllers\OtpController::class, 'sendEmailChangeOtp'])->middleware('throttle:otp.send')->name('otp.email.send');
        Route::post('/otp/change-email', [App\Http\Controllers\OtpController::class, 'changeEmail'])->middleware('throttle:otp.verify')->name('otp.email.change');

        // Generate Recovery Codes
        Route::post('/recovery/generate', [App\Http\Controllers\RecoveryCodeController::class, 'generate'])->middleware(['throttle:10,1', App\Http\Middleware\RequireBiometricPassword::class])->name('recovery.generate');

        // Profile Image Management (all authenticated roles)
        Route::post('/profile/face-enrollment/challenge', [App\Http\Controllers\ProfilePhotoController::class, 'startFaceEnrollment'])->middleware(['throttle:10,1,face-enrollment-start', App\Http\Middleware\RequireBiometricPassword::class])->name('profile.face.start');
        Route::post('/profile/face-enrollment', [App\Http\Controllers\ProfilePhotoController::class, 'enrollFace'])->middleware(['throttle:profile-photo', App\Http\Middleware\RequireBiometricPassword::class])->name('profile.face.enroll');

        // Centralized Face Biometric Enrollment Endpoints (web session + scoped reauth grant)
        Route::prefix('biometrics/face')->group(function () {
            Route::get('/enroll/status', [App\Http\Controllers\Api\BiometricFaceController::class, 'enrollStatus'])
                ->middleware('throttle:60,1,face-enroll-status')
                ->name('biometrics.face.enroll.status');
            Route::post('/enroll/session', [App\Http\Controllers\Api\BiometricFaceController::class, 'createEnrollSession'])
                ->middleware(['throttle:15,1,face-enrollment-start', App\Http\Middleware\RequireBiometricPassword::class])
                ->name('biometrics.face.enroll.session');
            Route::post('/enroll/complete', [App\Http\Controllers\Api\BiometricFaceController::class, 'completeEnroll'])
                ->middleware(['throttle:profile-photo', App\Http\Middleware\RequireBiometricPassword::class])
                ->name('biometrics.face.enroll.complete');
            Route::delete('/enrollment', [App\Http\Controllers\Api\BiometricFaceController::class, 'deleteEnrollment'])
                ->middleware(['throttle:10,1,face-enrollment-delete', App\Http\Middleware\RequireBiometricPassword::class])
                ->name('biometrics.face.enrollment.delete');
        });
        // Every role edits their own phone number here.
        Route::post('/settings/update', [App\Http\Controllers\HomeController::class, 'update'])->name('settings.update');
        Route::post('/profile/image', [App\Http\Controllers\ProfilePhotoController::class, 'update'])->middleware('throttle:profile-photo')->name('profile.image.update');
        Route::delete('/profile/image', [App\Http\Controllers\ProfilePhotoController::class, 'destroy'])->middleware(App\Http\Middleware\RequireBiometricPassword::class)->name('profile.image.delete');
        Route::post('/profile/image/remove', [App\Http\Controllers\ProfilePhotoController::class, 'destroy'])->middleware(App\Http\Middleware\RequireBiometricPassword::class)->name('profile.image.remove');

        // Authorized Check-In Selfie Stream (Teacher, Admin, Assigned Student Assistant, or Record Owner)
        Route::get('/attendance/sessions/{session}/attendances/{attendance}/selfie', [App\Http\Controllers\QrAttendanceController::class, 'showAttendanceSelfie'])
            ->middleware('throttle:180,1,attendance-selfie')
            ->name('attendance.selfie');

        // Device Binding Management (Authenticated Users)
        Route::get('/device/status', [App\Http\Controllers\DeviceBindingController::class, 'status'])->name('device.status');
        Route::post('/device/bind', [App\Http\Controllers\DeviceBindingController::class, 'bind'])->middleware('throttle:device.manage')->name('device.bind');
        Route::post('/device/unbind', [App\Http\Controllers\DeviceBindingController::class, 'unbind'])->middleware('throttle:device.manage')->name('device.unbind');
        Route::post('/device/lock', [App\Http\Controllers\DeviceBindingController::class, 'lock'])->middleware('throttle:device.manage')->name('device.lock');
        Route::post('/device/unlock', [App\Http\Controllers\DeviceBindingController::class, 'unlock'])->middleware('throttle:device.manage')->name('device.unlock');
    });
});

// Mobile App Routes (All authenticated users)
Route::middleware('auth')->prefix('mobile')->name('mobile.')->group(function () {
    // Shared mobile routes
    Route::get('/home', [App\Http\Controllers\MobileController::class, 'home'])->name('home');
    Route::get('/profile', [App\Http\Controllers\MobileController::class, 'profile'])->name('profile');
    
    // Student mobile routes
    Route::middleware('student')->group(function () {
        Route::get('/attendance', [App\Http\Controllers\MobileController::class, 'attendance'])->name('attendance');
        Route::get('/scan', [App\Http\Controllers\MobileController::class, 'scan'])->name('scan');
        Route::get('/history', [AttendanceController::class, 'index'])->name('history');
    });
    
    // Teacher mobile routes
    Route::middleware('teacher')->group(function () {
        Route::get('/classes', [App\Http\Controllers\MobileController::class, 'classes'])->name('classes');
        Route::get('/students', [App\Http\Controllers\MobileController::class, 'students'])->name('students');
    });
    
    // Parent mobile routes
    Route::middleware('parent')->group(function () {
        Route::get('/children', [App\Http\Controllers\MobileController::class, 'children'])->name('children');
        Route::get('/reports', [App\Http\Controllers\MobileController::class, 'reports'])->name('reports');
    });
    
    // Admin mobile routes
    Route::middleware(['admin', 'admin.ip', 'admin.2fa', 'admin.auditor'])->group(function () {
        Route::get('/dashboard', [App\Http\Controllers\MobileController::class, 'dashboard'])->name('dashboard');
        Route::get('/settings', [App\Http\Controllers\MobileController::class, 'settings'])->name('settings');
    });
});

// Authenticated Routes (Protected) - Student Routes
Route::middleware(['auth', 'student'])->group(function () {
    Route::get('/peer-snap', [App\Http\Controllers\PeerBiometricAttendanceController::class, 'index'])->middleware('feature:peer_biometric')->name('peer-snap.index');
    Route::get('/peer-snap/sessions', [App\Http\Controllers\PeerBiometricAttendanceController::class, 'sessions'])->middleware(['feature:peer_biometric', 'device.bound', 'throttle:30,1,peer-snap-sessions'])->name('peer-snap.sessions');
    Route::post('/peer-snap/session', [App\Http\Controllers\PeerBiometricAttendanceController::class, 'start'])->middleware(['feature:peer_biometric', 'device.bound', 'throttle:10,1,peer-snap-start'])->name('peer-snap.start');
    // Enforce feature flag, bound device, and attempt throttle on confirmation.
    Route::post('/peer-snap/confirm', [App\Http\Controllers\PeerBiometricAttendanceController::class, 'confirm'])->middleware(['feature:peer_biometric', 'device.bound', 'throttle:5,1,peer-snap-confirm'])->name('peer-snap.confirm');
    Route::get('/student-assistant/classes', [App\Http\Controllers\StudentAssistantSessionController::class, 'index'])->middleware('feature:student_assistant_qr')->name('student-assistant.classes');
    Route::get('/student-assistant/sessions/{session}', [App\Http\Controllers\StudentAssistantSessionController::class, 'show'])->middleware('feature:student_assistant_qr')->name('student-assistant.sessions.show');
    Route::post('/student-assistant/classes/{subject}/start', [App\Http\Controllers\StudentAssistantSessionController::class, 'start'])->middleware(['feature:student_assistant_qr', 'throttle:10,1,assistant-session-start'])->name('student-assistant.sessions.start');
    Route::post('/student-assistant/sessions/{session}/check-in', [App\Http\Controllers\StudentAssistantSessionController::class, 'checkIn'])->middleware(['feature:student_assistant_qr', 'throttle:10,1,assistant-check-in'])->name('student-assistant.sessions.check-in');
    Route::post('/student-assistant/sessions/{session}/end', [App\Http\Controllers\StudentAssistantSessionController::class, 'end'])->middleware(['feature:student_assistant_qr', 'throttle:10,1,assistant-session-end'])->name('student-assistant.sessions.end');
    Route::post('/student-assistant/sessions/{session}/leave', [App\Http\Controllers\StudentAssistantSessionController::class, 'leave'])->middleware(['feature:student_assistant_qr', 'throttle:10,1,assistant-session-leave'])->name('student-assistant.sessions.leave');
    Route::get('/student-assistant/sessions/{session}/clockins', [App\Http\Controllers\StudentAssistantSessionController::class, 'clockIns'])->middleware(['feature:student_assistant_qr', 'throttle:120,1,assistant-clockins'])->name('student-assistant.sessions.clockins');
    Route::post('/student-assistant/sessions/{session}/attendance-reports', [App\Http\Controllers\StudentAssistantSessionController::class, 'submitAttendance'])->middleware(['feature:student_assistant_qr', 'throttle:30,1,assistant-report-store'])->name('student-assistant.attendance-reports.store');
    Route::get('/student-assistant/sessions/{session}/qr', [App\Http\Controllers\AttendanceQrTokenController::class, 'status'])->middleware('feature:student_assistant_qr')->name('student-assistant.qr.status');
    Route::post('/student-assistant/sessions/{session}/qr', [App\Http\Controllers\AttendanceQrTokenController::class, 'generate'])->middleware(['feature:student_assistant_qr', 'throttle:12,1,assistant-qr-generate'])->name('student-assistant.qr.generate');
    Route::post('/student-assistant/sessions/{session}/qr/rotate', [App\Http\Controllers\AttendanceQrTokenController::class, 'rotate'])->middleware(['feature:student_assistant_qr', 'throttle:12,1,assistant-qr-rotate'])->name('student-assistant.qr.rotate');
    Route::post('/student-assistant/sessions/{session}/qr/replace', [App\Http\Controllers\AttendanceQrTokenController::class, 'replace'])->middleware(['feature:student_assistant_qr', 'throttle:6,1,assistant-qr-replace'])->name('student-assistant.qr.replace');
    Route::get('/profile', [PTController::class, 'profile'])->name('profile');
    Route::get('/attendance/records', [AttendanceController::class, 'index'])->name('attendance.records');
    Route::get('/attendance/history-data', [AttendanceController::class, 'historyData'])->name('attendance.history.data');
    Route::get('/attendance/history', [AttendanceController::class, 'index'])->name('attendance.history');
    Route::get('/student/attendance-history', [AttendanceController::class, 'index']);
    
    // Attendance Corrections
    Route::post('/corrections', [App\Http\Controllers\AttendanceCorrectionController::class, 'store'])->middleware('throttle:20,1')->name('corrections.store');

    Route::get('/my-classes', [PTController::class, 'myClasses'])->name('student.classes');
    Route::get('/my-classes/pdf', [PTController::class, 'myClassesPdf'])->name('student.classes.pdf');
    Route::get('/schedule', [App\Http\Controllers\Student\ScheduleController::class, 'index'])->name('student.schedule');
    Route::get('/student/attendance-calendar', [App\Http\Controllers\HomeController::class, 'attendanceCalendar'])->name('student.attendance.calendar');
    Route::get('/student/dashboard-calendar-data', [App\Http\Controllers\HomeController::class, 'dashboardCalendarData'])->name('student.dashboard.calendar.data');
    Route::get('/student/calendar', [App\Http\Controllers\HomeController::class, 'calendar'])->name('student.calendar');
    Route::get('/student/calendar/export-csv', [App\Http\Controllers\HomeController::class, 'exportCalendarCsv'])->name('student.calendar.export-csv');
    Route::delete('/student/camera-attendance-consent', [App\Http\Controllers\FaceAttendanceConsentController::class, 'withdraw'])->middleware(App\Http\Middleware\RequireBiometricPassword::class)->name('student.face-attendance-consent.withdraw');
    Route::get('/student/calendar/data', [App\Http\Controllers\HomeController::class, 'calendarData'])->name('student.calendar.data');
    Route::get('/student/calendar/search-invitees', [App\Http\Controllers\HomeController::class, 'searchInvitees'])->middleware('throttle:30,1')->name('student.calendar.search-invitees');
    Route::post('/student/calendar/meetings', [App\Http\Controllers\HomeController::class, 'storeMeeting'])->middleware('throttle:15,1')->name('student.calendar.meetings.store');

    Route::get('/classes', [ClassController::class, 'index'])->name('classes.index');
    Route::get('/home', [HomeController::class, 'index'])->name('home');
    Route::get('/settings', [App\Http\Controllers\HomeController::class, 'settings'])->name('settings');
    Route::get('/profile/face-enrollment/photo', [App\Http\Controllers\ProfilePhotoController::class, 'showFaceEnrollmentPhoto'])->middleware('throttle:180,1,face-enrollment-photo')->name('profile.face.enrollment.photo');
    Route::view('/settings/biometrics/fingerprint', 'student.biometrics.fingerprint')->name('settings.biometrics.fingerprint');
    Route::post('/settings/preferences/update', [App\Http\Controllers\HomeController::class, 'updatePreferences'])->name('settings.preferences.update');
    Route::get('/notifications', [App\Http\Controllers\HomeController::class, 'notifications'])->name('notifications');
    Route::post('/notifications/read', [App\Http\Controllers\HomeController::class, 'markNotificationsRead'])->name('notifications.read');
    Route::post('/notifications/{notification}/read', [App\Http\Controllers\HomeController::class, 'markSingleNotificationRead'])->name('notifications.markRead');
    Route::delete('/notifications/{notification}', [App\Http\Controllers\HomeController::class, 'deleteNotification'])->name('notifications.delete');
    Route::post('/notifications/{notification}/archive', [App\Http\Controllers\HomeController::class, 'archiveNotification'])->name('notifications.archive');
    Route::post('/notifications/{notification}/unarchive', [App\Http\Controllers\HomeController::class, 'unarchiveNotification'])->name('notifications.unarchive');

    // Excuse Submissions
    Route::get('/excuses', [App\Http\Controllers\HomeController::class, 'excuses'])->name('excuses');
    Route::get('/excuses/general/new', [App\Http\Controllers\HomeController::class, 'createGeneralExcuse'])->name('excuses.create_general');
    Route::post('/excuses/general/store', [App\Http\Controllers\HomeController::class, 'storeGeneralExcuse'])->middleware('throttle:20,1')->name('excuses.store_general');
    Route::get('/excuses/create/{attendance}', [App\Http\Controllers\HomeController::class, 'createExcuse'])->name('excuses.create');
    Route::post('/excuses', [App\Http\Controllers\HomeController::class, 'storeExcuse'])->middleware('throttle:20,1')->name('excuses.store');
});

Route::middleware('auth')->controller(App\Http\Controllers\PhoneNotificationController::class)->group(function () {
    Route::post('/phone-notifications', 'store')->middleware('throttle:20,1')->name('phone-notifications.store');
    Route::get('/phone-notifications/open', 'open')->name('phone-notifications.open');
});

// Which classes are open for attendance right now, for the buttons on every page
Route::middleware(['auth', 'throttle:60,1,attendance-availability'])->get('/attendance/availability', [App\Http\Controllers\QrAttendanceController::class, 'availability'])->name('attendance.availability');

// Long PDF reports made in the background, for the person who asked for them
Route::middleware(['auth', 'admin.ip', 'admin.2fa', 'throttle:60,1,report-files'])->controller(App\Http\Controllers\ReportFileController::class)->group(function () {
    Route::get('/report-files/{reportFile}', 'show')->whereNumber('reportFile')->name('report-files.show');
    Route::get('/report-files/{reportFile}/download', 'download')->whereNumber('reportFile')->name('report-files.download');
});

Route::middleware(['auth', 'admin.ip', 'admin.2fa'])->get('/notifications/poll', [App\Http\Controllers\HomeController::class, 'pollNotifications'])->name('notifications.poll');

// QR Scan (student) - allow public access so guests can scan and login through the QR flow
Route::get('/qr/scan/{token}', [App\Http\Controllers\QrAttendanceController::class, 'scan'])->middleware(['throttle:120,1,qr-scan-view', 'audit.attendance.qr'])->name('qr.scan');

Route::middleware(['auth', 'student'])->group(function () {
    Route::post('/qr/confirm', [App\Http\Controllers\QrAttendanceController::class, 'confirm'])->middleware(['throttle:30,1,qr-confirm', 'audit.attendance.qr', 'device.bound'])->name('qr.confirm');



    // WebAuthn QR verification
    Route::post('/qr/verify-options', [App\Http\Controllers\QrAttendanceController::class, 'verificationOptions'])->middleware('throttle:30,1,qr-verify-options')->name('qr.verify.options');
    Route::post('/qr/verify-face-chunk', [App\Http\Controllers\QrAttendanceController::class, 'uploadFaceChunk'])->middleware(['throttle:120,1,qr-verify-chunk', 'device.bound'])->name('qr.verify.chunk');
    Route::post('/qr/verify-complete', [App\Http\Controllers\QrAttendanceController::class, 'completeVerification'])->middleware(['throttle:30,1,qr-verify-complete', 'audit.attendance.qr', 'device.bound'])->name('qr.verify.complete');
    
    // Direct QR Scanner Processing
    Route::post('/qr/scan-process', [App\Http\Controllers\QrAttendanceController::class, 'processScan'])->name('qr.scan.process')->middleware(['throttle:30,1,qr-scan-process', 'audit.attendance.qr', 'device.bound']);
    Route::post('/qr/scan-direct', [App\Http\Controllers\QrAttendanceController::class, 'processScan'])->name('qr.scan.direct')->middleware(['throttle:30,1,qr-scan-direct', 'audit.attendance.qr', 'device.bound']);

    // Continuous Presence Verification
    Route::post('/student/presence-verify', [App\Http\Controllers\QrAttendanceController::class, 'verifyPresence'])->name('student.presence.verify')->middleware(['throttle:60,1,presence-verify', 'device.bound']);
    Route::get('/student/active-presence-session', [App\Http\Controllers\QrAttendanceController::class, 'getActivePresenceSession'])->middleware('throttle:60,1,presence-active')->name('student.presence.active');

    // Student Parent Linking & Guardian Controls
    Route::post('/student/parent-link/generate-code', [App\Http\Controllers\HomeController::class, 'generateParentLinkCode'])->middleware('throttle:parent-link-code')->name('student.parent_link.generate_code');
    Route::post('/student/parent-link/unlink', [App\Http\Controllers\HomeController::class, 'unlinkParent'])->middleware('throttle:10,1')->name('student.parent_link.unlink');
});

// WebAuthn (Device Biometric / Passkey Management for all authenticated users)
Route::middleware(['auth', 'admin.ip', 'admin.2fa', 'throttle:webauthn.manage'])->group(function () {
    Route::get('/webauthn/register-options', [App\Http\Controllers\WebAuthnController::class, 'registerOptions'])->block(10, 10)->name('webauthn.register.options');
    Route::post('/webauthn/register', [App\Http\Controllers\WebAuthnController::class, 'register'])->middleware(App\Http\Middleware\RequireBiometricPassword::class)->block(10, 10)->name('webauthn.register');
    Route::get('/webauthn/devices', [App\Http\Controllers\WebAuthnController::class, 'devices'])->name('webauthn.devices');
    Route::patch('/webauthn/device', [App\Http\Controllers\WebAuthnController::class, 'renameDevice'])->middleware(App\Http\Middleware\RequireBiometricPassword::class)->block(10, 10)->name('webauthn.rename');
    Route::match(['delete', 'post'], '/webauthn/device', [App\Http\Controllers\WebAuthnController::class, 'removeDevice'])->middleware(App\Http\Middleware\RequireBiometricPassword::class)->block(10, 10)->name('webauthn.remove');
    Route::post('/biometrics/verify-password', [App\Http\Controllers\BiometricReauthController::class, 'verify'])
        ->name('biometrics.verify-password');
    Route::post('/biometrics/revoke-authorization', [App\Http\Controllers\BiometricReauthController::class, 'revoke'])
        ->name('biometrics.revoke-authorization');

    // Centralized Native Biometric Credential Management & Attendance Challenge-Response
    Route::get('/biometric/native/devices', [App\Http\Controllers\NativeBiometricAuthController::class, 'devices'])
        ->name('biometric.native.devices');
    Route::post('/biometric/native/register/challenge', [App\Http\Controllers\NativeBiometricAuthController::class, 'registerChallenge'])
        ->middleware(App\Http\Middleware\RequireBiometricPassword::class)
        ->name('biometric.native.register.challenge');
    Route::post('/biometric/native/register', [App\Http\Controllers\NativeBiometricAuthController::class, 'register'])
        ->middleware(App\Http\Middleware\RequireBiometricPassword::class)
        ->name('biometric.native.register');
    Route::post('/biometric/native/replace/challenge', [App\Http\Controllers\NativeBiometricAuthController::class, 'registerChallenge'])
        ->middleware(App\Http\Middleware\RequireBiometricPassword::class)
        ->name('biometric.native.replace.challenge');
    Route::post('/biometric/native/replace', [App\Http\Controllers\NativeBiometricAuthController::class, 'replace'])
        ->middleware(App\Http\Middleware\RequireBiometricPassword::class)
        ->name('biometric.native.replace');
    Route::delete('/biometric/native/devices/{credential}', [App\Http\Controllers\NativeBiometricAuthController::class, 'revoke'])
        ->middleware(App\Http\Middleware\RequireBiometricPassword::class)
        ->name('biometric.native.revoke');
    Route::post('/biometric/native/attendance/challenge', [App\Http\Controllers\NativeBiometricAuthController::class, 'attendanceChallenge'])
        ->name('biometric.native.attendance.challenge');
    Route::post('/biometric/native/attendance/verify', [App\Http\Controllers\NativeBiometricAuthController::class, 'attendanceVerify'])
        ->name('biometric.native.attendance.verify');
});

// Teacher Routes (Teachers only)
Route::middleware(['auth', 'teacher'])->prefix('teacher')->name('teacher.')->group(function () {
    Route::get('/dashboard', [App\Http\Controllers\TeacherController::class, 'index'])->name('dashboard');
    
    // Classroom (Unified Interface)
    Route::get('/classroom', [App\Http\Controllers\TeacherController::class, 'classroomIndex'])->name('classroom.index');
    Route::get('/classroom/{subjectCode}', [App\Http\Controllers\TeacherController::class, 'classroomShow'])->name('classroom.show');
    Route::get('/classroom/{subjectCode}/assistant-attendance', [App\Http\Controllers\TeacherAssistantAttendanceController::class, 'index'])->name('classroom.assistant-attendance.index');
    Route::patch('/classroom/{subjectCode}/assistant-attendance/{report}', [App\Http\Controllers\TeacherAssistantAttendanceController::class, 'update'])->middleware('throttle:60,1')->name('classroom.assistant-attendance.update');
    Route::post('/classroom/{subjectCode}/student-assistants', [App\Http\Controllers\StudentAssistantAssignmentController::class, 'store'])->middleware('throttle:30,1')->name('classroom.assistants.store');
    Route::put('/classroom/{subjectCode}/student-assistants/{assignment}', [App\Http\Controllers\StudentAssistantAssignmentController::class, 'replace'])->middleware('throttle:30,1')->name('classroom.assistants.replace');
    Route::patch('/classroom/{subjectCode}/student-assistants/{assignment}', [App\Http\Controllers\StudentAssistantAssignmentController::class, 'updatePermissions'])->middleware('throttle:30,1')->name('classroom.assistants.permissions');
    Route::patch('/classroom/{subjectCode}/student-assistants/{assignment}/leave-early', [App\Http\Controllers\StudentAssistantAssignmentController::class, 'leaveEarly'])->middleware('throttle:30,1')->name('classroom.assistants.leave-early');
    Route::delete('/classroom/{subjectCode}/student-assistants/{assignment}', [App\Http\Controllers\StudentAssistantAssignmentController::class, 'destroy'])->middleware('throttle:30,1')->name('classroom.assistants.destroy');
    Route::post('/classroom/{subjectCode}/attendance', [App\Http\Controllers\TeacherController::class, 'classroomStoreAttendance'])->middleware('throttle:30,1')->name('classroom.attendance.store');
    Route::post('/classroom/{subjectCode}/mark-all-present', [App\Http\Controllers\TeacherController::class, 'markAllPresent'])->middleware('throttle:20,1')->name('classroom.markAllPresent');



    // My Subjects - Full CRUD
    Route::get('/subjects', [App\Http\Controllers\TeacherController::class, 'mySubjects'])->name('subjects');
    Route::get('/subjects/create', [App\Http\Controllers\TeacherController::class, 'createSubject'])->name('subjects.create');
    Route::post('/subjects', [App\Http\Controllers\TeacherController::class, 'storeSubject'])->name('subjects.store');
    Route::get('/subjects/{subject}/edit', [App\Http\Controllers\TeacherController::class, 'editSubject'])->name('subjects.edit');
    Route::put('/subjects/{subject}', [App\Http\Controllers\TeacherController::class, 'updateSubject'])->name('subjects.update');
    Route::delete('/subjects/{subject}', [App\Http\Controllers\TeacherController::class, 'destroySubject'])->name('subjects.destroy');
    Route::get('/subjects/{subjectCode}/students', [App\Http\Controllers\TeacherController::class, 'subjectStudents'])->name('subjects.students');
    Route::post('/subjects/{subjectCode}/materials', [App\Http\Controllers\TeacherController::class, 'storeMaterial'])->middleware('throttle:20,1')->name('materials.store');
    Route::delete('/subjects/{subjectCode}/materials/{material}', [App\Http\Controllers\TeacherController::class, 'destroyMaterial'])->middleware('throttle:30,1')->name('materials.destroy');
    
    // QR Attendance for Teachers
    // Specific routes must come BEFORE the parameterized route
    Route::get('/qr/schedule-info', [App\Http\Controllers\QrAttendanceController::class, 'getScheduleInfo'])->name('qr.schedule');
    Route::post('/qr/start', [App\Http\Controllers\QrAttendanceController::class, 'startTeacherSession'])->middleware('throttle:20,1,teacher-qr-start')->name('qr.start');
    Route::post('/qr/refresh', [App\Http\Controllers\QrAttendanceController::class, 'refreshTeacherToken'])->middleware('throttle:30,1,teacher-qr-refresh')->name('qr.refresh');
    Route::post('/qr/sessions/{session}/emergency', [App\Http\Controllers\AttendanceQrTokenController::class, 'emergency'])->middleware('throttle:6,1,teacher-qr-emergency')->name('qr.emergency');
    Route::post('/qr/sessions/{session}/extend', [App\Http\Controllers\AttendanceSessionControlController::class, 'extend'])->middleware('throttle:6,1,teacher-qr-extend')->name('qr.extend');
    Route::post('/qr/sessions/{session}/release', [App\Http\Controllers\AttendanceSessionControlController::class, 'release'])->middleware('throttle:60,1,teacher-qr-release')->name('qr.release');
    Route::get('/qr/sessions/{session}/timeline', [App\Http\Controllers\AttendanceSessionControlController::class, 'timeline'])->name('qr.timeline');
    Route::post('/qr/stop', [App\Http\Controllers\QrAttendanceController::class, 'stopTeacherSession'])->middleware('throttle:20,1,teacher-qr-stop')->name('qr.stop');
    Route::post('/qr/override', [App\Http\Controllers\QrAttendanceController::class, 'overrideStudentStatus'])->middleware('throttle:60,1,teacher-qr-override')->name('qr.override');
    Route::get('/qr/clockins', [App\Http\Controllers\QrAttendanceController::class, 'getTeacherClockIns'])->middleware('throttle:120,1,teacher-qr-clockins')->name('qr.clockins');
    Route::get('/qr/{subjectCode}/room-location', [App\Http\Controllers\ClassLocationController::class, 'index'])->middleware('throttle:60,1,teacher-room-location-view')->name('qr.room-location');
    Route::post('/qr/{subjectCode}/room-location', [App\Http\Controllers\ClassLocationController::class, 'store'])->middleware('throttle:20,1,teacher-room-location')->name('qr.room-location.store');
    Route::post('/qr/update-location', [App\Http\Controllers\QrAttendanceController::class, 'updateSessionLocation'])->middleware('throttle:30,1,teacher-qr-location')->name('qr.update-location');
    // Parameterized route comes last
    Route::get('/qr/{subjectCode}', [App\Http\Controllers\QrAttendanceController::class, 'showTeacherQrPage'])->name('qr');
    
    // Attendance Management
    Route::get('/attendance', [App\Http\Controllers\TeacherController::class, 'attendance'])->name('attendance');
    Route::get('/attendance/preview-pdf', [App\Http\Controllers\TeacherController::class, 'previewAttendancePdf'])->middleware('throttle:teacher.export')->name('attendance.preview');
    Route::get('/attendance/export-pdf', [App\Http\Controllers\TeacherController::class, 'exportAttendancePdf'])->middleware('throttle:teacher.export')->name('attendance.pdf');
    Route::get('/attendance/export-csv', [App\Http\Controllers\TeacherController::class, 'exportAttendanceCsv'])->middleware('throttle:teacher.export')->name('attendance.csv');
    Route::get('/attendance/export-xlsx', [App\Http\Controllers\TeacherController::class, 'exportAttendanceExcel'])->middleware('throttle:teacher.export')->name('attendance.xlsx');
    Route::post('/attendance/{attendance}/excuse', [App\Http\Controllers\TeacherController::class, 'excuseAttendance'])->middleware('throttle:60,1')->name('attendance.excuse');
    Route::post('/attendance/{attendance}/override', [App\Http\Controllers\TeacherController::class, 'overrideAttendance'])->middleware('throttle:60,1')->name('attendance.override');
    Route::get('/corrections', [App\Http\Controllers\TeacherController::class, 'corrections'])->name('corrections');
    Route::post('/corrections/{correction}', [App\Http\Controllers\AttendanceCorrectionController::class, 'update'])->middleware('throttle:60,1')->name('corrections.update');
    
    // Student Management - Full CRUD
    Route::get('/students', [App\Http\Controllers\TeacherController::class, 'students'])->name('students');
    Route::get('/students/preview-pdf', [App\Http\Controllers\TeacherController::class, 'previewStudentsPdf'])->middleware('throttle:teacher.export')->name('students.preview');
    Route::post('/student-notes', [App\Http\Controllers\TeacherController::class, 'storeStudentNote'])->middleware('throttle:30,1')->name('notes.store');
    Route::delete('/student-notes/{note}', [App\Http\Controllers\TeacherController::class, 'destroyStudentNote'])->middleware('throttle:30,1')->name('notes.destroy');
    Route::get('/students/export-pdf', [App\Http\Controllers\TeacherController::class, 'exportStudentsPdf'])->middleware('throttle:teacher.export')->name('students.pdf');
    Route::get('/students/export-csv', [App\Http\Controllers\TeacherController::class, 'exportStudentsCsv'])->middleware('throttle:teacher.export')->name('students.csv');
    Route::get('/student/{student}', [App\Http\Controllers\TeacherController::class, 'studentDetail'])->name('student');
    
    // Absent Report
    Route::get('/absent', [App\Http\Controllers\TeacherController::class, 'absentReport'])->name('absent');
    
    // Notifications Management
    Route::get('/notifications', [App\Http\Controllers\TeacherController::class, 'notifications'])->name('notifications');
    Route::post('/notifications/read', [App\Http\Controllers\TeacherController::class, 'markNotificationsRead'])->name('notifications.read');
    Route::post('/notifications/{notification}/archive', [App\Http\Controllers\TeacherController::class, 'archiveNotification'])->name('notifications.archive');
    Route::post('/notifications/{notification}/unarchive', [App\Http\Controllers\TeacherController::class, 'unarchiveNotification'])->name('notifications.unarchive');
    Route::delete('/notifications/{notification}', [App\Http\Controllers\TeacherController::class, 'deleteNotification'])->name('notifications.delete');
    
    // Warning System
    Route::post('/student/{student}/warn', [App\Http\Controllers\TeacherController::class, 'sendWarning'])->middleware('throttle:30,1')->name('student.warn');
    Route::get('/student/{student}/absences', [App\Http\Controllers\TeacherController::class, 'absenceSummary'])->name('student.absences');
    
    // Holiday & Events Calendar Management
    Route::get('/calendar', [App\Http\Controllers\Teacher\CalendarController::class, 'index'])->name('calendar');
    Route::get('/calendar/data', [App\Http\Controllers\Teacher\CalendarController::class, 'data'])->name('calendar.data');
    Route::post('/calendar/meetings', [App\Http\Controllers\Teacher\CalendarController::class, 'storeMeeting'])->middleware('throttle:20,1')->name('calendar.meetings.store');
    Route::put('/calendar/reschedule/{event}', [App\Http\Controllers\Teacher\CalendarController::class, 'reschedule'])->middleware('throttle:20,1')->name('calendar.reschedule');
    Route::get('/calendar/search-invitees', [App\Http\Controllers\Teacher\CalendarController::class, 'searchInvitees'])->middleware('throttle:60,1')->name('calendar.search-invitees');
    
    // Reports
    Route::get('/reports', [App\Http\Controllers\TeacherController::class, 'reports'])->name('reports');
    Route::get('/reports/export-pdf', [App\Http\Controllers\TeacherController::class, 'exportPdf'])->middleware('throttle:teacher.export')->name('reports.pdf');
    Route::get('/reports/export-csv', [App\Http\Controllers\TeacherController::class, 'exportCsv'])->middleware('throttle:teacher.export')->name('reports.csv');
    Route::get('/reports/export-xlsx', [App\Http\Controllers\TeacherController::class, 'exportExcel'])->middleware('throttle:teacher.export')->name('reports.xlsx');
    
    // Profile
    Route::get('/profile', [App\Http\Controllers\TeacherController::class, 'profile'])->name('profile');
    Route::post('/profile', [App\Http\Controllers\TeacherController::class, 'updateProfile'])->name('profile.update');
    Route::post('/profile/image', [App\Http\Controllers\TeacherController::class, 'updateImage'])->middleware('throttle:profile-photo')->name('profile.image');
    

    
    // Excuse Reviews
    Route::get('/excuse-reviews', [App\Http\Controllers\TeacherController::class, 'excuseReviews'])->name('excuse.reviews');
    Route::post('/excuse-reviews/bulk-approve', [App\Http\Controllers\TeacherController::class, 'bulkApproveExcuses'])->middleware('throttle:20,1')->name('excuse.bulk.approve');
    Route::post('/excuse-reviews/bulk-reject', [App\Http\Controllers\TeacherController::class, 'bulkRejectExcuses'])->middleware('throttle:20,1')->name('excuse.bulk.reject');
    Route::post('/excuse/{excuseSubmission}/approve', [App\Http\Controllers\TeacherController::class, 'approveExcuse'])->middleware('throttle:60,1')->name('excuse.approve');
    Route::post('/excuse/{excuseSubmission}/reject', [App\Http\Controllers\TeacherController::class, 'rejectExcuse'])->middleware('throttle:60,1')->name('excuse.reject');
    Route::get('/excuse/{excuseSubmission}/detail', [App\Http\Controllers\TeacherController::class, 'viewExcuseDetail'])->name('excuse.detail');
    Route::post('/excuse/{excuseSubmission}/comment', [App\Http\Controllers\TeacherController::class, 'storeExcuseComment'])->middleware('throttle:30,1')->name('excuse.comment');

    // My Excuses (Teacher Submitting)
    Route::get('/my-excuses', [App\Http\Controllers\TeacherController::class, 'myExcuses'])->name('excuses');
    Route::get('/my-excuses/create', [App\Http\Controllers\TeacherController::class, 'createExcuse'])->name('excuses.create');
    Route::post('/my-excuses', [App\Http\Controllers\TeacherController::class, 'storeExcuse'])->middleware('throttle:15,1')->name('excuses.store');

    // Announcements
    Route::post('/announcements', [App\Http\Controllers\TeacherController::class, 'storeAnnouncement'])->middleware('throttle:20,1')->name('announcements.store');

    // Offline Attendance Sync
    Route::post('/offline-attendance/sync', [App\Http\Controllers\OfflineAttendanceController::class, 'sync'])->middleware(['feature:offline_attendance', 'throttle:20,1'])->name('offline.sync');
    Route::get('/offline-attendance/roster', [App\Http\Controllers\OfflineAttendanceController::class, 'roster'])->middleware('feature:offline_attendance')->name('offline.roster');
});

// Guest Excuse Submission (Signed URLs)
Route::get('/excuse/{attendance}/submit', [App\Http\Controllers\GuestExcuseController::class, 'showForm'])
    ->middleware(['signed', 'throttle:30,1'])
    ->name('guest.excuse');
Route::post('/excuse/{attendance}/submit', [App\Http\Controllers\GuestExcuseController::class, 'storeExcuse'])
    ->middleware(['signed', 'throttle:10,1'])
    ->name('guest.excuse.store');

// Parent Routes (Parents/Guardians only)
Route::middleware(['auth', 'parent'])->prefix('parent')->name('parent.')->group(function () {
    Route::get('/dashboard', [App\Http\Controllers\ParentController::class, 'dashboard'])->name('dashboard');
    
    // Parent-Child Linking
    Route::get('/link-child', [App\Http\Controllers\ParentController::class, 'linkChildForm'])->name('link.form');
    Route::post('/link-child/send-otp', [App\Http\Controllers\ParentController::class, 'sendLinkOtp'])->middleware('throttle:otp.send')->name('link.send-otp');
    Route::post('/link-child/verify-otp', [App\Http\Controllers\ParentController::class, 'verifyLinkOtp'])->middleware('throttle:parent-link-code')->name('link.verify-otp');
    Route::post('/link-child/code', [App\Http\Controllers\ParentController::class, 'linkWithCode'])
        ->middleware('throttle:parent-link-code')->name('link.code');
    Route::post('/link-child/unlink', [App\Http\Controllers\ParentController::class, 'unlinkChild'])->middleware('throttle:20,1')->name('link.unlink');
    
    Route::get('/child/{child}', [App\Http\Controllers\ParentController::class, 'childDetail'])->name('child');
    Route::get('/child/{child}/report', [App\Http\Controllers\ParentController::class, 'downloadReport'])->middleware('throttle:20,1')->name('child.report');
    Route::get('/child/{child}/warnings', [App\Http\Controllers\ParentController::class, 'childWarnings'])->name('child.warnings');
    Route::get('/child/{child}/excuse/{attendance}', [App\Http\Controllers\ParentController::class, 'submitExcuse'])->name('child.excuse');
    Route::post('/excuse', [App\Http\Controllers\ParentController::class, 'storeExcuse'])->middleware('throttle:15,1')->name('excuse.store');
    Route::get('/excuses', [App\Http\Controllers\ParentController::class, 'excuses'])->name('excuses');
    Route::get('/excuses/new', [App\Http\Controllers\ParentController::class, 'createGeneralExcuse'])->name('excuses.create_general');
    Route::post('/excuses/new', [App\Http\Controllers\ParentController::class, 'storeGeneralExcuse'])->middleware('throttle:15,1')->name('excuses.store_general');
    Route::get('/excuse/{excuseSubmission}/detail', [App\Http\Controllers\ParentController::class, 'showExcuse'])->name('excuse.show');
    Route::post('/excuse/{excuseSubmission}/comment', [App\Http\Controllers\ParentController::class, 'storeExcuseComment'])->middleware('throttle:30,1')->name('excuse.comment');
    Route::get('/notifications', [App\Http\Controllers\ParentController::class, 'notifications'])->name('notifications');
    Route::post('/notifications/read', [App\Http\Controllers\ParentController::class, 'markNotificationsRead'])->middleware('throttle:30,1')->name('notifications.read');
    Route::get('/calendar', [App\Http\Controllers\ParentController::class, 'calendar'])->name('calendar');
    Route::get('/calendar/data', [App\Http\Controllers\ParentController::class, 'data'])->name('calendar.data');
    Route::get('/attendance-calendar', [App\Http\Controllers\ParentController::class, 'attendanceCalendar'])->name('attendance.calendar');
    Route::get('/schedule', [App\Http\Controllers\ParentController::class, 'schedule'])->name('schedule');
    Route::get('/profile', [App\Http\Controllers\ParentController::class, 'profile'])->name('profile');
    Route::post('/profile', [App\Http\Controllers\ParentController::class, 'updateProfile'])->middleware('throttle:20,1')->name('profile.update');
});

// Admin Routes (Admins only)
Route::middleware(['auth', 'admin', 'admin.ip', 'admin.2fa', 'admin.auditor'])->prefix('admin')->name('admin.')->group(function () {
    // 2FA Routes
    Route::get('/2fa', [App\Http\Controllers\AdminController::class, 'twoFactorForm'])->name('2fa.form')->withoutMiddleware('admin.2fa')->middleware('throttle:20,1');
    Route::post('/2fa', [App\Http\Controllers\AdminController::class, 'verifyTwoFactor'])->name('2fa.verify')->withoutMiddleware(['admin.2fa', 'admin.auditor'])->middleware('throttle:otp.verify');
    Route::post('/2fa/resend', [App\Http\Controllers\AdminController::class, 'resendTwoFactor'])->name('2fa.resend')->withoutMiddleware(['admin.2fa', 'admin.auditor'])->middleware('throttle:otp.send');

    // Reset Password
    Route::post('/user/{user}/reset-password', [App\Http\Controllers\AdminController::class, 'resetPassword'])->middleware(['throttle:password.change', RequireAdminPassword::class])->name('user.reset_password');
    Route::get('/dashboard', [App\Http\Controllers\AdminController::class, 'index'])->name('dashboard');
    Route::get('/dashboard/stats', [App\Http\Controllers\AdminController::class, 'dashboardStats'])->middleware('throttle:admin.search')->name('dashboard.stats');
    Route::get('/academic', [App\Http\Controllers\AdminController::class, 'academicOverview'])->name('academic.overview');

    // Early Warnings
    Route::get('/early-warnings', [App\Http\Controllers\AdminController::class, 'earlyWarnings'])->name('early-warnings');
    Route::get('/early-warnings/export', [App\Http\Controllers\AdminController::class, 'exportEarlyWarnings'])->middleware('throttle:admin.export')->name('early-warnings.export');

    // Attendance Management
    Route::get('/attendance', [App\Http\Controllers\AdminController::class, 'attendanceLogs'])->name('attendance');
    Route::post('/attendance/{attendance}/override', [App\Http\Controllers\AdminController::class, 'overrideAttendanceRecord'])->middleware('throttle:60,1')->name('attendance.override');
    Route::get('/attendance/export-pdf', [App\Http\Controllers\AdminController::class, 'exportAttendancePdf'])->middleware('throttle:admin.export')->name('attendance.pdf');
    Route::get('/attendance/preview-pdf', [App\Http\Controllers\AdminController::class, 'previewAttendancePdf'])->middleware('throttle:admin.export')->name('attendance.preview');
    Route::get('/attendance/export-csv', [App\Http\Controllers\AdminController::class, 'exportAttendanceCsv'])->middleware('throttle:admin.export')->name('attendance.export');
    Route::get('/attendance/export-xlsx', [App\Http\Controllers\AdminController::class, 'exportAttendanceExcel'])->middleware('throttle:admin.export')->name('attendance.xlsx');
    
    // QR Management
    Route::get('/qr', [App\Http\Controllers\Admin\QrManagementController::class, 'index'])->name('qr');
    Route::post('/qr/bulk-print', [App\Http\Controllers\Admin\QrManagementController::class, 'bulkPrint'])->middleware('throttle:6,1')->name('qr.bulk-print');

    // Student management
    Route::get('/students', [App\Http\Controllers\AdminController::class, 'students'])->name('students');
    Route::get('/student/create', [App\Http\Controllers\AdminController::class, 'createStudent'])->name('student.create');
    Route::post('/student', [App\Http\Controllers\AdminController::class, 'storeStudent'])->name('student.store');
    Route::post('/student/otp/send', [App\Http\Controllers\OtpController::class, 'sendRegisterOtp'])->middleware('throttle:otp.send')->name('otp.register.send');
    Route::post('/student/otp/verify', [App\Http\Controllers\OtpController::class, 'verifyRegisterOtp'])->middleware('throttle:otp.verify')->name('otp.register.verify');
    Route::get('/students/search', [App\Http\Controllers\AdminController::class, 'searchStudents'])->middleware('throttle:admin.search')->name('students.search');
    Route::get('/students/preview-pdf', [App\Http\Controllers\AdminController::class, 'previewStudentsPdf'])->middleware('throttle:admin.export')->name('students.preview');
    Route::get('/students/export-pdf', [App\Http\Controllers\AdminController::class, 'exportStudentsPdf'])->middleware('throttle:admin.export')->name('students.pdf');
    Route::get('/students/export-csv', [App\Http\Controllers\AdminController::class, 'exportStudentsCsv'])->middleware('throttle:admin.export')->name('students.csv');
    Route::post('/students/import-csv', [App\Http\Controllers\AdminController::class, 'importStudentsCsv'])->middleware('throttle:admin.import')->name('students.import');
    Route::get('/students/template', [App\Http\Controllers\AdminController::class, 'downloadStudentTemplate'])->name('students.template');
    Route::get('/student/{student}', [App\Http\Controllers\AdminController::class, 'studentDetail'])->name('student');
    Route::get('/student/{student}/face-photo', [App\Http\Controllers\ProfilePhotoController::class, 'showStudentFaceEnrollmentPhoto'])->middleware(['admin.full', 'throttle:180,1,face-enrollment-photo'])->name('student.face-photo');
    Route::post('/student/{student}/camera-attendance-consent', [App\Http\Controllers\FaceAttendanceConsentController::class, 'store'])->middleware(['admin.full', 'throttle:admin.sensitive', App\Http\Middleware\RequireBiometricPassword::class])->name('student.face-attendance-consent.store');
    Route::delete('/student/{student}/camera-attendance-consent', [App\Http\Controllers\FaceAttendanceConsentController::class, 'destroy'])->middleware(['admin.full', 'throttle:admin.sensitive', App\Http\Middleware\RequireBiometricPassword::class])->name('student.face-attendance-consent.destroy');
    Route::post('/student/{student}/face-twins', [App\Http\Controllers\FaceTwinController::class, 'store'])->middleware(['admin.full', 'throttle:admin.sensitive', App\Http\Middleware\RequireBiometricPassword::class])->name('student.face-twins.store');
    Route::delete('/student/{student}/face-twins/{twin}', [App\Http\Controllers\FaceTwinController::class, 'destroy'])->withTrashed()->middleware(['admin.full', 'throttle:admin.sensitive', App\Http\Middleware\RequireBiometricPassword::class])->name('student.face-twins.destroy');
    Route::post('/student/{student}/warn', [App\Http\Controllers\AdminController::class, 'sendWarning'])->middleware('throttle:30,1')->name('student.warn');
    Route::get('/student/{student}/edit', [App\Http\Controllers\AdminController::class, 'editStudent'])->name('student.edit');
    Route::put('/student/{student}', [App\Http\Controllers\AdminController::class, 'updateStudent'])->name('student.update');
    Route::delete('/student/{student}', [App\Http\Controllers\AdminController::class, 'destroyStudent'])->name('student.destroy');
    Route::patch('/student/{student}/deactivate', [App\Http\Controllers\AdminController::class, 'deactivateStudent'])->name('student.deactivate');
    Route::patch('/student/{student}/approve-registration', [App\Http\Controllers\AdminController::class, 'approveStudentRegistration'])->name('student.approve-registration');
    Route::patch('/student/{id}/reactivate', [App\Http\Controllers\AdminController::class, 'reactivateStudent'])->name('student.reactivate');
    Route::post('/student/{student}/reset-device', [App\Http\Controllers\AdminController::class, 'resetDevice'])->middleware('throttle:30,1')->name('student.reset_device');
    Route::post('/student/{student}/lock-device', [App\Http\Controllers\AdminController::class, 'lockDevice'])->middleware('throttle:30,1')->name('student.lock_device');
    Route::post('/student/{student}/unlock-device', [App\Http\Controllers\AdminController::class, 'unlockDevice'])->middleware('throttle:30,1')->name('student.unlock_device');
    Route::post('/student/{student}/link-parent', [App\Http\Controllers\AdminController::class, 'linkParent'])->name('student.link_parent');
    Route::delete('/student/{student}/unlink-parent/{parent}', [App\Http\Controllers\AdminController::class, 'unlinkParent'])->name('student.unlink_parent');

    // Subject management
    Route::get('/subjects', [App\Http\Controllers\AdminController::class, 'subjects'])->name('subjects');
    Route::get('/subjects/create', [App\Http\Controllers\AdminController::class, 'createSubject'])->name('subjects.create');
    Route::post('/subjects', [App\Http\Controllers\AdminController::class, 'storeSubject'])->name('subjects.store');
    Route::get('/subjects/export-pdf', [App\Http\Controllers\AdminController::class, 'exportSubjectsPdf'])->middleware('throttle:admin.export')->name('subjects.pdf');
    Route::prefix('/subjects/{subject}/student-assistants')->name('subjects.assistants.')
        ->middleware('can:administer,App\Models\ClassStudentAssistant')
        ->controller(App\Http\Controllers\Admin\StudentAssistantController::class)->group(function () {
            Route::get('/', 'index')->name('index');
            Route::post('/', 'store')->middleware('throttle:30,1')->name('store');
            Route::put('/{assignment}', 'replace')->middleware('throttle:30,1')->name('replace');
            Route::patch('/{assignment}', 'updatePermissions')->middleware('throttle:30,1')->name('permissions');
            Route::delete('/{assignment}', 'destroy')->middleware('throttle:30,1')->name('destroy');
        });

    // Enrollments
    Route::get('/subjects/{subject}/enrollments', [App\Http\Controllers\Admin\EnrollmentController::class, 'index'])->name('enrollments.index');
    Route::post('/subjects/{subject}/enrollments', [App\Http\Controllers\Admin\EnrollmentController::class, 'store'])->name('enrollments.store');
    Route::delete('/subjects/{subject}/enrollments/{student}', [App\Http\Controllers\Admin\EnrollmentController::class, 'destroy'])->name('enrollments.destroy');


    Route::get('/subjects/{subject}/edit', [App\Http\Controllers\AdminController::class, 'editSubject'])->name('subjects.edit');
    Route::put('/subjects/{subject}', [App\Http\Controllers\AdminController::class, 'updateSubject'])->name('subjects.update');
    Route::delete('/subjects/{subject}', [App\Http\Controllers\AdminController::class, 'destroySubject'])->name('subjects.destroy');

    // Holiday & Events Calendar Management (system-wide)
    Route::get('/calendar', [App\Http\Controllers\Admin\CalendarController::class, 'index'])->name('calendar');
    Route::get('/calendar/data', [App\Http\Controllers\Admin\CalendarController::class, 'data'])->name('calendar.data');
    Route::post('/calendar', [App\Http\Controllers\Admin\CalendarController::class, 'store'])->name('calendar.store');
    Route::post('/calendar/sync-holidays', [App\Http\Controllers\Admin\CalendarController::class, 'syncHolidays'])->middleware('throttle:5,1')->name('calendar.syncHolidays');
    Route::put('/calendar/{event}', [App\Http\Controllers\Admin\CalendarController::class, 'update'])->name('calendar.update');
    Route::delete('/calendar/{event}', [App\Http\Controllers\Admin\CalendarController::class, 'destroy'])->name('calendar.destroy');

    // Notifications (system alerts)
    Route::get('/notifications', [App\Http\Controllers\AdminController::class, 'notifications'])->name('notifications');
    Route::post('/notifications/mark-all-read', [App\Http\Controllers\AdminController::class, 'markAllNotificationsRead'])->name('notifications.markAllRead');
    Route::post('/notifications/{notification}/read', [App\Http\Controllers\AdminController::class, 'markNotificationRead'])->name('notifications.markRead');
    Route::post('/notifications/{notification}/archive', [App\Http\Controllers\AdminController::class, 'archiveNotification'])->name('notifications.archive');
    Route::post('/notifications/{notification}/unarchive', [App\Http\Controllers\AdminController::class, 'unarchiveNotification'])->name('notifications.unarchive');
    Route::delete('/notifications/{notification}', [App\Http\Controllers\AdminController::class, 'deleteNotification'])->name('notifications.delete');

    // GPS configuration (not for auditors — modifies campus-wide geofence security settings)
    Route::middleware('admin.full')->group(function () {
        Route::get('/gps', [App\Http\Controllers\GpsController::class, 'showConfig'])->name('gps');
        Route::post('/gps', [App\Http\Controllers\GpsController::class, 'updateConfig'])->middleware('throttle:admin.sensitive')->name('gps.update');
        Route::post('/gps/quick', [App\Http\Controllers\GpsController::class, 'quickUpdate'])->middleware('throttle:admin.sensitive')->name('gps.quick');
    });

    // Profile
    Route::get('/profile', [App\Http\Controllers\AdminController::class, 'profile'])->name('profile');
    Route::post('/profile/image', [App\Http\Controllers\AdminController::class, 'updateImage'])->middleware('throttle:profile-photo')->name('profile.image');
    
    // Settings (not for auditors)
    Route::middleware('admin.full')->group(function () {
        Route::get('/settings', [App\Http\Controllers\AdminController::class, 'settings'])->name('settings');
        Route::post('/settings/update', [App\Http\Controllers\AdminController::class, 'updateSettings'])->middleware(['throttle:admin.sensitive', RequireAdminPassword::class])->name('settings.update');
    });
    
    Route::post('/password', [App\Http\Controllers\AdminController::class, 'updatePassword'])->middleware('throttle:password.change')->name('password.update');

    // Activity Log (administrators and auditors)
    Route::middleware('admin.audit')->group(function () {
        Route::get('/activity-log', [App\Http\Controllers\Admin\ActivityLogController::class, 'index'])->name('activity.log');
        Route::get('/activity-log/export', [App\Http\Controllers\Admin\ActivityLogController::class, 'export'])->middleware('throttle:admin.export')->name('activity.log.export');
    });

    // Teacher Management
    Route::get('/teachers', [App\Http\Controllers\AdminController::class, 'teachers'])->name('teachers');
    Route::get('/teachers/search', [App\Http\Controllers\AdminController::class, 'searchTeachers'])->middleware('throttle:admin.search')->name('teachers.search');
    Route::get('/teachers/export-pdf', [App\Http\Controllers\AdminController::class, 'exportTeachersPdf'])->middleware('throttle:admin.export')->name('teachers.pdf');
    Route::get('/teachers/export-csv', [App\Http\Controllers\AdminController::class, 'exportTeachersCsv'])->middleware('throttle:admin.export')->name('teachers.csv');
    Route::post('/teachers/import-csv', [App\Http\Controllers\AdminController::class, 'importTeachersCsv'])->middleware('throttle:admin.import')->name('teachers.import');
    Route::get('/teachers/template', [App\Http\Controllers\AdminController::class, 'downloadTeacherTemplate'])->name('teachers.template');
    Route::patch('/teacher/{teacher}/approve-registration', [App\Http\Controllers\AdminController::class, 'approveTeacherRegistration'])->name('teacher.approve-registration');
    Route::get('/teacher/create', [App\Http\Controllers\AdminController::class, 'createTeacher'])->name('teacher.create');
    Route::post('/teacher', [App\Http\Controllers\AdminController::class, 'storeTeacher'])->name('teacher.store');
    Route::get('/teacher/{teacher}/edit', [App\Http\Controllers\AdminController::class, 'editTeacher'])->name('teacher.edit');
    Route::put('/teacher/{teacher}', [App\Http\Controllers\AdminController::class, 'updateTeacher'])->name('teacher.update');
    Route::delete('/teacher/{teacher}', [App\Http\Controllers\AdminController::class, 'destroyTeacher'])->name('teacher.destroy');
    Route::patch('/teacher/{teacher}/deactivate', [App\Http\Controllers\AdminController::class, 'deactivateTeacher'])->name('teacher.deactivate');
    Route::patch('/teacher/{id}/reactivate', [App\Http\Controllers\AdminController::class, 'reactivateTeacher'])->name('teacher.reactivate');

    // MIS files: auditors can look; only administrators can upload, decide, apply, undo or download
    Route::middleware('feature:mis_import')->prefix('mis-imports')->name('mis-imports.')->controller(App\Http\Controllers\Admin\MisImportController::class)->group(function () {
        Route::get('/', 'index')->name('index');
        Route::get('/{batch}', 'show')->whereNumber('batch')->name('show');
        Route::middleware('admin.full')->group(function () {
            Route::post('/', 'store')->middleware('throttle:admin.import')->name('store');
            Route::get('/{batch}/original', 'original')->whereNumber('batch')->middleware('throttle:admin.export')->name('original');
            Route::get('/{batch}/mapping', 'mapping')->whereNumber('batch')->name('mapping');
            Route::post('/{batch}/mapping', 'map')->whereNumber('batch')->middleware('throttle:admin.sensitive')->name('map');
            Route::post('/{batch}/retry', 'retry')->whereNumber('batch')->middleware('throttle:admin.sensitive')->name('retry');
            Route::post('/{batch}/discard', 'discard')->whereNumber('batch')->name('discard');
            Route::post('/{batch}/delete', 'delete')->whereNumber('batch')->name('delete');
            Route::post('/{batch}/choices', 'choices')->whereNumber('batch')->name('choices');
            Route::post('/{batch}/apply', 'apply')->whereNumber('batch')->middleware('throttle:admin.sensitive')->name('apply');
            Route::post('/{batch}/undo', 'undo')->whereNumber('batch')->middleware('throttle:admin.sensitive')->name('undo');
            Route::post('/{batch}/again', 'again')->whereNumber('batch')->middleware('throttle:admin.sensitive')->name('again');
            Route::post('/links/{link}/remove', 'removeLink')->whereNumber('link')->name('links.remove');
            Route::post('/profiles/{profile}/disable', 'disableProfile')->whereNumber('profile')->name('profiles.disable');
        });
    });

    // Admin Management (not for auditors — aligned with AdminNavigation)
    Route::middleware('admin.full')->group(function () {
        Route::get('/admins', [App\Http\Controllers\AdminController::class, 'admins'])->name('admins');
        Route::get('/admin/create', [App\Http\Controllers\AdminController::class, 'createAdmin'])->name('admin.create');
        Route::post('/admin', [App\Http\Controllers\AdminController::class, 'storeAdmin'])->middleware(['throttle:admin.sensitive', RequireAdminPassword::class])->name('admin.store');
        Route::get('/admin/{admin}/edit', [App\Http\Controllers\AdminController::class, 'editAdmin'])->name('admin.edit');
        Route::put('/admin/{admin}', [App\Http\Controllers\AdminController::class, 'updateAdmin'])->middleware(['throttle:admin.sensitive', RequireAdminPassword::class])->name('admin.update');
        Route::delete('/admin/{admin}', [App\Http\Controllers\AdminController::class, 'destroyAdmin'])->middleware(['throttle:admin.sensitive', RequireAdminPassword::class])->name('admin.destroy');
        Route::patch('/admin/{admin}/deactivate', [App\Http\Controllers\AdminController::class, 'deactivateAdmin'])->middleware(['throttle:admin.sensitive', RequireAdminPassword::class])->name('admin.deactivate');
        Route::patch('/admin/{id}/reactivate', [App\Http\Controllers\AdminController::class, 'reactivateAdmin'])->middleware(['throttle:admin.sensitive', RequireAdminPassword::class])->name('admin.reactivate');
    });

    // Parent Management
    Route::get('/parents', [App\Http\Controllers\Admin\ParentManagementController::class, 'index'])->name('parents.index');
    Route::post('/parents', [App\Http\Controllers\Admin\ParentManagementController::class, 'store'])->name('parents.store');
    Route::put('/parents/{parent}', [App\Http\Controllers\Admin\ParentManagementController::class, 'update'])->middleware('throttle:30,1')->name('parents.update');
    Route::delete('/parents/{parent}', [App\Http\Controllers\Admin\ParentManagementController::class, 'destroy'])->name('parents.destroy');
    Route::patch('/parents/{parent}/deactivate', [App\Http\Controllers\Admin\ParentManagementController::class, 'deactivate'])->name('parents.deactivate');
    Route::patch('/parents/{id}/reactivate', [App\Http\Controllers\Admin\ParentManagementController::class, 'reactivate'])->name('parents.reactivate');
    Route::post('/parents/{parent}/link-student', [App\Http\Controllers\Admin\ParentManagementController::class, 'linkStudent'])->name('parents.link_student');
    Route::delete('/parents/{parent}/unlink-student/{student}', [App\Http\Controllers\Admin\ParentManagementController::class, 'unlinkStudent'])->name('parents.unlink_student');

    // Bulk Excuse Approval
    Route::post('/excuses/bulk-approve', [App\Http\Controllers\AdminController::class, 'bulkApproveExcuses'])->middleware('throttle:30,1')->name('excuses.bulk.approve');
    Route::post('/excuses/bulk-reject', [App\Http\Controllers\AdminController::class, 'bulkRejectExcuses'])->middleware('throttle:30,1')->name('excuses.bulk.reject');
    Route::get('/excuses', [App\Http\Controllers\AdminController::class, 'excuses'])->name('excuses');
    Route::post('/excuse/{excuseSubmission}/approve', [App\Http\Controllers\AdminController::class, 'approveExcuse'])->middleware('throttle:60,1')->name('excuse.approve');
    Route::post('/excuse/{excuseSubmission}/reject', [App\Http\Controllers\AdminController::class, 'rejectExcuse'])->middleware('throttle:60,1')->name('excuse.reject');

    // Attendance Corrections
    Route::get('/corrections', [App\Http\Controllers\AdminController::class, 'corrections'])->name('corrections');
    Route::post('/corrections/{correction}/approve', [App\Http\Controllers\AdminController::class, 'approveCorrection'])->middleware('throttle:60,1')->name('corrections.approve');
    Route::post('/corrections/{correction}/reject', [App\Http\Controllers\AdminController::class, 'rejectCorrection'])->middleware('throttle:60,1')->name('corrections.reject');
    Route::post('/corrections/bulk-approve', [App\Http\Controllers\AdminController::class, 'bulkApproveCorrections'])->middleware('throttle:30,1')->name('corrections.bulk.approve');
    Route::post('/corrections/bulk-reject', [App\Http\Controllers\AdminController::class, 'bulkRejectCorrections'])->middleware('throttle:30,1')->name('corrections.bulk.reject');

    
    // New Academic Modules (SaaS Design Expansion)
    Route::get('academic-years', [App\Http\Controllers\Admin\AcademicYearController::class, 'index'])->name('academic-years.index');
    Route::get('class-terms', [App\Http\Controllers\Admin\ClassTermController::class, 'index'])->name('class-terms.index');
    Route::middleware(['admin.full', 'throttle:admin.sensitive'])->group(function () {
        Route::post('class-terms', [App\Http\Controllers\Admin\ClassTermController::class, 'update'])->name('class-terms.update');
        Route::post('academic-years', [App\Http\Controllers\Admin\AcademicYearController::class, 'store'])->name('academic-years.store');
        Route::match(['put', 'patch'], 'academic-years/{academic_year}', [App\Http\Controllers\Admin\AcademicYearController::class, 'update'])->name('academic-years.update');
        Route::delete('academic-years/{academic_year}', [App\Http\Controllers\Admin\AcademicYearController::class, 'destroy'])->name('academic-years.destroy');
        Route::post('academic-years/{academic_year}/set-current', [App\Http\Controllers\Admin\AcademicYearController::class, 'setCurrent'])->name('academic-years.set-current');
    });
    Route::resource('departments', App\Http\Controllers\Admin\DepartmentController::class)->except(['create', 'show', 'edit']);
    Route::resource('courses', App\Http\Controllers\Admin\CourseController::class)->except(['create', 'show', 'edit']);
    Route::resource('sections', App\Http\Controllers\Admin\SectionController::class)->except(['create', 'show', 'edit']);
    Route::post('class-schedules/publish', [App\Http\Controllers\Admin\ClassScheduleController::class, 'publish'])->middleware('throttle:admin.sensitive')->name('class-schedules.publish');
    Route::resource('class-schedules', App\Http\Controllers\Admin\ClassScheduleController::class)->except(['create', 'show', 'edit']);
    
    // System & Communication Modules
    Route::resource('announcements', App\Http\Controllers\Admin\AnnouncementController::class)->except(['create', 'show', 'edit']);
    // Health, backups, updates and roles (not for auditors)
    Route::middleware('admin.full')->group(function () {
        Route::get('/system-health', [App\Http\Controllers\Admin\SystemHealthController::class, 'index'])->name('system-health.index');
        Route::get('/backups', [App\Http\Controllers\Admin\BackupController::class, 'index'])->name('backups.index');
        Route::post('/backups/create', [App\Http\Controllers\Admin\BackupController::class, 'create'])->middleware('throttle:admin.sensitive')->name('backups.create');
        Route::post('/backups/{backup}/restore', [App\Http\Controllers\Admin\BackupController::class, 'restore'])->middleware(['throttle:admin.sensitive', RequireAdminPassword::class])->name('backups.restore');
        Route::post('/backups/upload-restore', [App\Http\Controllers\Admin\BackupController::class, 'uploadRestore'])->middleware(['throttle:admin.sensitive', RequireAdminPassword::class])->name('backups.upload-restore');
        Route::post('/backups/{backup}/download', [App\Http\Controllers\Admin\BackupController::class, 'download'])->middleware(['throttle:admin.export', RequireAdminPassword::class])->name('backups.download');
        Route::delete('/backups/{backup}', [App\Http\Controllers\Admin\BackupController::class, 'destroy'])->middleware(['throttle:admin.sensitive', RequireAdminPassword::class])->name('backups.destroy');
        
        // 1-Click System Update & Maintenance
        Route::get('/system-update', [App\Http\Controllers\Admin\SystemUpdateController::class, 'index'])->name('system-update.index');
        Route::post('/system-update/run', [App\Http\Controllers\Admin\SystemUpdateController::class, 'runFullUpdate'])->middleware('throttle:admin.sensitive')->name('system-update.run');
        Route::post('/system-update/migrate', [App\Http\Controllers\Admin\SystemUpdateController::class, 'runMigrations'])->middleware('throttle:admin.sensitive')->name('system-update.migrate');
        Route::post('/system-update/migrate-status', [App\Http\Controllers\Admin\SystemUpdateController::class, 'checkMigrations'])->middleware('throttle:admin.sensitive')->name('system-update.migrate-status');
        Route::post('/system-update/cache-clear', [App\Http\Controllers\Admin\SystemUpdateController::class, 'clearCaches'])->middleware('throttle:admin.sensitive')->name('system-update.cache-clear');
        Route::post('/system-update/pwa-bump', [App\Http\Controllers\Admin\SystemUpdateController::class, 'bumpPwaVersion'])->middleware('throttle:admin.sensitive')->name('system-update.pwa-bump');
        Route::post('/system-update/app-bump', [App\Http\Controllers\Admin\SystemUpdateController::class, 'bumpAppVersion'])->middleware('throttle:admin.sensitive')->name('system-update.app-bump');
        Route::post('/system-update/maintenance-toggle', [App\Http\Controllers\Admin\SystemUpdateController::class, 'toggleMaintenance'])->middleware('throttle:admin.sensitive')->name('system-update.maintenance-toggle');
        Route::post('/system-update/health-check', [App\Http\Controllers\Admin\SystemUpdateController::class, 'runHealthCheck'])->middleware('throttle:admin.sensitive')->name('system-update.health-check');
        Route::post('/system-update/test-email', [App\Http\Controllers\Admin\SystemUpdateController::class, 'sendTestEmail'])->middleware('throttle:5,1')->name('system-update.test-email');

        Route::get('/roles', [App\Http\Controllers\Admin\RoleController::class, 'index'])->name('roles.index');
        Route::match(['put', 'patch'], '/roles/{role}', [App\Http\Controllers\Admin\RoleController::class, 'update'])->middleware(['throttle:admin.sensitive', RequireAdminPassword::class])->name('roles.update');
    });
    
    // Omni-Search
    Route::get('/search', [App\Http\Controllers\Admin\SearchController::class, 'index'])->middleware('throttle:admin.search')->name('search');

    // Reports & Analytics
    Route::get('/reports', [App\Http\Controllers\AdminController::class, 'reports'])->name('reports');
    Route::get('/reports/pdf', [App\Http\Controllers\AdminController::class, 'exportReportsPdf'])->middleware('throttle:admin.export')->name('reports.pdf');
    Route::get('/reports/csv', [App\Http\Controllers\AdminController::class, 'exportReportsCsv'])->middleware('throttle:admin.export')->name('reports.csv');
    Route::get('/reports/xlsx', [App\Http\Controllers\AdminController::class, 'exportReportsExcel'])->middleware('throttle:admin.export')->name('reports.xlsx');

    // Policy & Legal Management — public legal content may contain HTML, so
    // only administrators may publish or reset it.
    Route::middleware('admin.full')->group(function () {
        Route::get('/policies', [App\Http\Controllers\Admin\PolicyController::class, 'edit'])->name('policies.edit');
        Route::post('/policies', [App\Http\Controllers\Admin\PolicyController::class, 'update'])->middleware('throttle:admin.sensitive')->name('policies.update');
        Route::post('/policies/reset', [App\Http\Controllers\Admin\PolicyController::class, 'reset'])->middleware('throttle:admin.sensitive')->name('policies.reset');
    });

});
