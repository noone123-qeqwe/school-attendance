<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\ParentApiController;
use App\Http\Controllers\Api\OtpApiController;

// Lightweight health/connectivity probe — no auth, no session, no CSRF, no DB throttle
Route::get('/ping', function () {
    return response()->json(['status' => 'ok', 'ts' => now()->timestamp], 200, [
        'Cache-Control' => 'no-store, no-cache, must-revalidate',
        'Pragma' => 'no-cache',
    ]);
})->withoutMiddleware([
    'throttle:api',
    \App\Http\Middleware\CheckAccountStatus::class,
    \App\Http\Middleware\EnsureStudentRegistrationApproved::class,
]);

// Authentication & Brute-Force Protected Login (supports /api/login and /api/auth/login)
Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:login');
Route::post('/auth/login', [AuthController::class, 'login'])->middleware('throttle:login');

// Centralized Native Biometric Challenge-Response Login (Android / iOS hardware-signed)
Route::post('/biometric/native/login/challenge', [App\Http\Controllers\NativeBiometricAuthController::class, 'loginChallenge'])
    ->middleware('throttle:webauthn.options')
    ->name('api.biometric.native.login.challenge');
Route::post('/biometric/native/login', [App\Http\Controllers\NativeBiometricAuthController::class, 'login'])
    ->middleware('throttle:login')
    ->name('api.biometric.native.login');

// Centralized Face Biometric Verification & Session Cancellation (Go Backend / FaceTec / AWS Rekognition)
Route::prefix('biometrics/face')
    ->middleware([\Laravel\Sanctum\Http\Middleware\EnsureFrontendRequestsAreStateful::class])
    ->group(function () {
        Route::post('/verify/session', [App\Http\Controllers\Api\BiometricFaceController::class, 'createVerifySession'])
            ->middleware('throttle:webauthn.options')
            ->name('api.biometrics.face.verify.session');
        Route::post('/verify/complete', [App\Http\Controllers\Api\BiometricFaceController::class, 'completeVerify'])
            ->middleware('throttle:login')
            ->name('api.biometrics.face.verify.complete');
        Route::post('/session/cancel', [App\Http\Controllers\Api\BiometricFaceController::class, 'cancelSession'])
            ->middleware('throttle:60,1,face-session-cancel')
            ->name('api.biometrics.face.session.cancel');
    });

// OTP & 2FA Protected Endpoints
Route::post('/otp', [OtpApiController::class, 'sendOtp'])->middleware('throttle:otp.send');
Route::post('/otp/send', [OtpApiController::class, 'sendOtp'])->middleware('throttle:otp.send');
Route::post('/otp/verify', [OtpApiController::class, 'verifyOtp'])->middleware('throttle:otp.verify');

// Password Reset & Flood-Protected Endpoints
Route::post('/reset', [OtpApiController::class, 'requestPasswordReset'])->middleware('throttle:password.reset');
Route::post('/forgot-password', [OtpApiController::class, 'requestPasswordReset'])->middleware('throttle:password.reset');
Route::post('/reset-password', [OtpApiController::class, 'resetPassword'])->middleware('throttle:password.change');

// Email Verification & Anti-Abuse Endpoints
Route::post('/email/verify', [OtpApiController::class, 'sendEmailVerification'])->middleware('throttle:email.verify');
Route::post('/email/resend', [OtpApiController::class, 'sendEmailVerification'])->middleware('throttle:email.verify');

// Authenticated API Routes
Route::middleware('auth:sanctum')->group(function () {
    Route::post('/logout', [AuthController::class, 'logout'])->name('api.logout');
    Route::post('/device-usage/challenge', [App\Http\Controllers\DeviceUsageController::class, 'challenge'])
        ->middleware('throttle:15,1,api-device-proof')->name('api.device.challenge');
    Route::post('/device-usage', [AuthController::class, 'deviceUsage'])->middleware('throttle:10,1')->name('api.device.usage');
    // Native clients call this for foreground user interaction, never for background polling.
    Route::post('/device-usage/activity', fn () => response()->noContent())->middleware('throttle:60,1');

    // Centralized Native Biometric Credential Management & Attendance Challenge-Response
    Route::prefix('biometric/native')->middleware('throttle:webauthn.manage')->group(function () {
        Route::get('/devices', [App\Http\Controllers\NativeBiometricAuthController::class, 'devices'])
            ->name('api.biometric.native.devices');
        Route::post('/register/challenge', [App\Http\Controllers\NativeBiometricAuthController::class, 'registerChallenge'])
            ->name('api.biometric.native.register.challenge');
        Route::post('/register', [App\Http\Controllers\NativeBiometricAuthController::class, 'register'])
            ->name('api.biometric.native.register');
        Route::post('/replace/challenge', [App\Http\Controllers\NativeBiometricAuthController::class, 'registerChallenge'])
            ->name('api.biometric.native.replace.challenge');
        Route::post('/replace', [App\Http\Controllers\NativeBiometricAuthController::class, 'replace'])
            ->name('api.biometric.native.replace');
        Route::delete('/devices/{credential}', [App\Http\Controllers\NativeBiometricAuthController::class, 'revoke'])
            ->name('api.biometric.native.revoke');
        Route::post('/attendance/challenge', [App\Http\Controllers\NativeBiometricAuthController::class, 'attendanceChallenge'])
            ->name('api.biometric.native.attendance.challenge');
        Route::post('/attendance/verify', [App\Http\Controllers\NativeBiometricAuthController::class, 'attendanceVerify'])
            ->name('api.biometric.native.attendance.verify');
    });

    // Centralized Face Biometric Enrollment & Lifecycle Management (Sanctum API & Stateful SPA)
    Route::prefix('biometrics/face')
        ->middleware([\Laravel\Sanctum\Http\Middleware\EnsureFrontendRequestsAreStateful::class])
        ->group(function () {
            Route::get('/enroll/status', [App\Http\Controllers\Api\BiometricFaceController::class, 'enrollStatus'])
                ->middleware('throttle:60,1,face-enroll-status')
                ->name('api.biometrics.face.enroll.status');
            Route::post('/enroll/session', [App\Http\Controllers\Api\BiometricFaceController::class, 'createEnrollSession'])
                ->middleware('throttle:15,1,face-enrollment-start')
                ->name('api.biometrics.face.enroll.session');
            Route::post('/enroll/complete', [App\Http\Controllers\Api\BiometricFaceController::class, 'completeEnroll'])
                ->middleware('throttle:profile-photo')
                ->name('api.biometrics.face.enroll.complete');
            Route::delete('/enrollment', [App\Http\Controllers\Api\BiometricFaceController::class, 'deleteEnrollment'])
                ->middleware('throttle:10,1,face-enrollment-delete')
                ->name('api.biometrics.face.enrollment.delete');
        });

    Route::middleware('password.rotate.api')->group(function () {
        Route::get('/user', function (Request $request) {
            $user = $request->user();
            if ($user && $user->isAdmin()) {
                $token = $user->currentAccessToken();
                $abilities = $token instanceof \Laravel\Sanctum\PersonalAccessToken ? ($token->abilities ?? []) : [];
                if (!in_array('admin-2fa-verified', $abilities, true)) {
                    return response()->json(['message' => 'Admin verification is required.'], 403);
                }
            }

            return response()->json($user, 200, ['Cache-Control' => 'private, no-store']);
        })->middleware('admin.ip');

        // Version mutation changes server-side release metadata and is restricted
        // to authenticated super administrators. Version reads remain public.
        Route::middleware(['admin.super', 'admin.ip', 'admin.api.2fa', 'throttle:admin.sensitive'])->group(function () {
            Route::post('/version/update', [App\Http\Controllers\Api\VersionController::class, 'update']);
            Route::post('/version/release', [App\Http\Controllers\Api\VersionController::class, 'release']);
        });

        // Parent specific mobile API endpoints
        Route::prefix('parent')->middleware('parent')->group(function () {
            Route::get('/dashboard', [ParentApiController::class, 'dashboard']);
            Route::get('/child/{child}', [ParentApiController::class, 'childDetail']);
        });
    });
});

// Centralized System Version & Build Telemetry
Route::get('/version', [App\Http\Controllers\Api\VersionController::class, 'index']);

// API Fallback: Catches any unmatched /api/* requests across all HTTP verbs so global rate limiting applies
Route::any('/{any}', function () {
    return response()->json([
        'status' => 'error',
        'message' => 'API endpoint not found.'
    ], 404);
})->where('any', '.*');
