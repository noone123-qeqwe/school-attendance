<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        channels: __DIR__.'/../routes/channels.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Trusted proxies are configured in AppServiceProvider::boot() via config('app.trusted_proxies')
        // so both .env and php artisan config:cache are honored cleanly.

        $middleware->encryptCookies(except: [
            'student_device_key',
        ]);

        $middleware->prepend(\App\Http\Middleware\ResolveClientIpFromTrustedHeader::class);

        $middleware->alias([
            'admin'         => \App\Http\Middleware\AdminMiddleware::class,
            'admin.2fa'     => \App\Http\Middleware\AdminTwoFactor::class,
            'admin.api.2fa' => \App\Http\Middleware\AdminApiTwoFactor::class,
            'teacher'       => \App\Http\Middleware\TeacherMiddleware::class,
            'student'       => \App\Http\Middleware\StudentMiddleware::class,
            'parent'        => \App\Http\Middleware\ParentMiddleware::class,
            'device.bound'  => \App\Http\Middleware\EnsureStudentDeviceIsBound::class,
            'audit.attendance.qr' => \App\Http\Middleware\AuditAttendanceQrScan::class,
            'admin.ip'      => \App\Http\Middleware\EnsureAdminIpWhitelisted::class,
            'admin.full'    => \App\Http\Middleware\RequireAdminRole::class,
            'admin.auditor' => \App\Http\Middleware\RestrictAuditor::class,
            'admin.audit'   => \App\Http\Middleware\RequireAuditLogAccess::class,
            'password.rotate.api' => \App\Http\Middleware\RequirePasswordRotation::class,
            'feature' => \App\Http\Middleware\EnsureFeatureEnabled::class,
            'bot.protect' => \App\Http\Middleware\VerifyBotProtection::class,
        ]);

        $middleware->append([
            \App\Http\Middleware\SecurityHeaders::class,
        ]);

        $middleware->web(prepend: [
            \App\Http\Middleware\DropListQueryValues::class,
        ], append: [
            \App\Http\Middleware\EnforceDeviceUsage::class,
            \Illuminate\Session\Middleware\AuthenticateSession::class,
            \App\Http\Middleware\CheckAccountStatus::class,
            \App\Http\Middleware\EnsureStudentRegistrationApproved::class,
            \App\Http\Middleware\CheckPasswordChange::class,
        ]);

        $middleware->api(
            prepend: [\App\Http\Middleware\EnforceMobileDeviceToken::class, 'throttle:api'],
            append: [
                \App\Http\Middleware\CheckAccountStatus::class,
                \App\Http\Middleware\EnsureStudentRegistrationApproved::class,
            ],
        );
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->dontFlash(['current_password', 'otp', 'recovery_code', 'live_frame', 'live_frames', 'frames_by_index', 'face_images', 'face_image', 'frames', 'face_challenge', 'face_descriptor', 'face_scan', 'audit_trail_image', 'low_quality_audit_trail_image', 'sample_images', 'credential', 'website_hp', 'company_website', 'cf-turnstile-response']);

        $exceptions->render(function (\App\Exceptions\AppException $e, Request $request) {
            \Illuminate\Support\Facades\Log::error('Application domain exception.', [
                'error_code' => $e->errorCode(),
                'exception_type' => $e::class,
                'route' => $request->route()?->getName(),
                'method' => $request->method(),
                'context' => $e->safeContext(),
            ]);

            if ($request->expectsJson() || $request->ajax() || $request->is('api/*')) {
                return response()->json([
                    'message' => $e->getMessage(),
                    'error_code' => $e->errorCode(),
                ], $e->httpStatus());
            }

            return response()->view('errors.domain', [
                'message' => $e->getMessage(),
                'errorCode' => $e->errorCode(),
            ], $e->httpStatus());
        });

        // Two people saved the same thing in the same moment. Both passed the check, and the database kept the first.
        $exceptions->render(function (\Illuminate\Database\UniqueConstraintViolationException $e, Request $request) {
            $message = 'This was already saved a moment ago. Refresh the page to see it.';
            if ($request->expectsJson() || $request->ajax() || $request->is('api/*')) {
                return response()->json(['success' => false, 'message' => $message], 409);
            }
            if ($request->isMethodSafe() || !$request->hasSession()) {
                return null;
            }

            return back()
                ->withInput($request->except('_token', 'password', 'password_confirmation', 'current_password', 'live_frame', 'live_frames', 'frames_by_index', 'face_images', 'face_image', 'frames', 'face_challenge', 'face_descriptor', 'credential'))
                ->with('error', $message);
        });

        $exceptions->render(function (\Illuminate\Session\TokenMismatchException $e, Request $request) {
            if ($request->expectsJson() || $request->ajax()) {
                return response()->json([
                    'message' => 'Your session expired. Please refresh the page and try again.',
                ], 419);
            }

            return redirect()->route('login')
                ->withInput($request->except('_token', 'password', 'password_confirmation', 'current_password', 'live_frame', 'live_frames', 'frames_by_index', 'face_images', 'face_image', 'frames', 'face_challenge', 'face_descriptor', 'credential'))
                ->with('error', 'Your session expired. Please sign in again.');
        });

        $exceptions->render(function (\Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException $e, Request $request) {
            $headers = $e->getHeaders();
            $rawReferer = $request->headers->get('referer');
            $safeReferer = null;
            if (is_string($rawReferer) && $rawReferer !== '') {
                $parts = parse_url($rawReferer);
                if (is_array($parts)) {
                    $host = isset($parts['host']) ? strtolower((string) $parts['host']) : '';
                    $path = (string) ($parts['path'] ?? '/');
                    $safeReferer = $host !== '' ? $host . $path : $path;
                }
            }

            \Illuminate\Support\Facades\Log::warning('Method not allowed.', [
                'method' => $request->method(),
                'path' => '/' . ltrim($request->path(), '/'),
                'allowed' => $headers['Allow'] ?? null,
                'referer' => $safeReferer,
            ]);

            if ($request->expectsJson() || $request->ajax() || $request->is('api/*')) {
                return response()->json([
                    'message' => 'The requested method is not allowed for this endpoint.',
                ], 405, $headers);
            }

            if (in_array($request->method(), ['GET', 'HEAD'], true) && trim($request->path(), '/') === 'logout') {
                return redirect()->to(\Illuminate\Support\Facades\Route::has('home') ? route('home') : url('/'));
            }

            return response()->view('errors.405', ['exception' => $e], 405, $headers);
        });

        $exceptions->render(function (\Symfony\Component\HttpKernel\Exception\HttpException $e, Request $request) {
            if ($e->getStatusCode() === 419) {
                if ($request->expectsJson() || $request->ajax()) {
                    return response()->json([
                        'message' => 'Your session expired. Please refresh the page and try again.',
                    ], 419);
                }

                return redirect()->route('login')
                    ->withInput($request->except('_token', 'password', 'password_confirmation', 'current_password', 'live_frame', 'live_frames', 'frames_by_index', 'face_images', 'face_image', 'frames', 'face_challenge', 'face_descriptor', 'credential'))
                    ->with('error', 'Your session expired. Please sign in again.');
            }
        });
    })->create();
