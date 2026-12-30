<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Facades\View;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Event;
use App\Models\AttendanceSession;
use App\Policies\AttendanceSessionPolicy;
use App\Http\Middleware\SecurityHeaders;
use App\Services\VersionService;
use App\View\Composers\SidebarComposer;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(VersionService::class, function () {
            return new VersionService();
        });

        // Put only the letters a PDF uses in the file: a class schedule becomes 77 kB instead of 932 kB, and is made faster.
        config(['dompdf.options.enable_font_subsetting' => true]);
    }

    public function boot(): void
    {
        Paginator::useBootstrapFive();
        \App\Support\SlowWorkLog::watch($this->app);
        Gate::policy(AttendanceSession::class, AttendanceSessionPolicy::class);

        // Configure trusted proxies after configuration/env is loaded (works with both .env and config:cache)
        $rawTrustedProxies = trim((string) config('app.trusted_proxies', ''));
        if ($rawTrustedProxies !== '') {
            \Illuminate\Http\Middleware\TrustProxies::at(
                $rawTrustedProxies === '*'
                    ? '*'
                    : array_values(array_filter(array_map('trim', explode(',', $rawTrustedProxies))))
            );
            \Illuminate\Http\Middleware\TrustProxies::withHeaders(Request::HEADER_X_FORWARDED_PROTO);
        }

        // Many places save alerts in bulk, without model events, so new rows are noticed here.
        \Illuminate\Support\Facades\DB::listen(static function (\Illuminate\Database\Events\QueryExecuted $query): void {
            if (preg_match('/\A\s*insert\s+(?:ignore\s+|or ignore\s+)?into\s+[`"]?notifications[`"]?\s/i', $query->sql)) {
                app(\App\Services\PhoneNotifications\PhoneNotificationService::class)->sendSoon();
            }
        });

        // Event listeners in app/Listeners are auto-discovered by Laravel; do not double-register them.
        Event::listen(\Illuminate\Auth\Events\Login::class, static function (\Illuminate\Auth\Events\Login $event): void {
            if ($event->guard === 'web' && app()->bound('request') && request()->hasSession()) {
                // Session ID rotation alone retains pending challenges and previous device proofs.
                request()->session()->forget(['webauthn', 'bound_device_hash', 'auth.password_confirmed_at']);
                \App\Http\Middleware\AdminTwoFactor::clear(request());
                request()->session()->put('auth_session_established_at', microtime(true));
            }
        });
        // ── Centralized Application Version Directives & Global View Sharing ───
        Blade::directive('appVersion', function () {
            return '<?php echo e(app(\App\Services\VersionService::class)->getVersion()); ?>';
        });
        Blade::directive('appVersionTag', function () {
            return '<?php echo e(app(\App\Services\VersionService::class)->getVersionTag()); ?>';
        });
        Blade::directive('appInstalledVersion', function () {
            return '<?php echo e(app(\App\Services\VersionService::class)->getInstalledVersion()); ?>';
        });
        Blade::directive('appInstalledVersionTag', function () {
            return '<?php echo e(app(\App\Services\VersionService::class)->getInstalledVersionTag()); ?>';
        });
        Blade::directive('appBuild', function () {
            return '<?php echo e(app(\App\Services\VersionService::class)->getBuild()); ?>';
        });
        Blade::directive('appReleaseDate', function () {
            return '<?php echo e(app(\App\Services\VersionService::class)->getFormattedReleaseDate()); ?>';
        });
        Blade::if('feature', fn (string $name): bool => app(\App\Services\FeatureFlagService::class)->enabled($name));

        View::composer('*', function ($view) {
            // A page renders many nested Blade views. Build this shared data once
            // per HTTP request instead of repeating file and database reads for
            // every component. Console jobs and tests can render views after
            // changing settings, so they continue to read fresh values.
            $request = app()->bound('request') ? request() : null;
            $cacheKey = 'shared_version_view_data';
            $cacheForRequest = !app()->runningUnitTests() && !app()->runningInConsole() && $request !== null;
            if ($cacheForRequest && $request->attributes->has($cacheKey)) {
                $view->with($request->attributes->get($cacheKey));
                return;
            }

            $versionService = app(VersionService::class);
            $latestVer = $versionService->getLatestVersion();
            $installedVer = $versionService->getInstalledVersion();
            $swCacheVer = $versionService->getSwVersion();
            $swFileMtime = @filemtime(public_path('sw.js')) ?: time();
            $swQueryVer = 'v' . preg_replace('/[^0-9]/', '', (string) $swCacheVer) . '_' . $swFileMtime;

            $data = [
                'appVersion'             => $latestVer,
                'appVersionTag'          => 'v' . ltrim($latestVer, 'vV '),
                'appCurrentVersion'      => $installedVer,
                'appLatestVersion'       => $latestVer,
                'appBuild'               => $versionService->getBuild(),
                'appCommit'              => $versionService->getCommit(),
                'releaseDate'            => $versionService->getReleaseDate(),
                'appReleaseDate'         => $versionService->getFormattedReleaseDate(),
                'appInstalledVersion'    => $installedVer,
                'appInstalledVersionTag' => 'v' . ltrim($installedVer, 'vV '),
                'appIsUpToDate'          => version_compare($installedVer, $latestVer, '>='),
                'swCacheVer'             => $swCacheVer,
                'swFileMtime'            => $swFileMtime,
                'swQueryVer'             => $swQueryVer,
            ];
            if ($cacheForRequest) {
                $request->attributes->set($cacheKey, $data);
            }
            $view->with($data);
        });

        View::composer([
            'layouts.admin-shell',
            'layouts.sidebars.admin',
            'admin.*',
            'layouts.parent-shell',
            'layouts.sidebars.parent',
            'parent.*',
            'layouts.teacher-shell',
            'layouts.sidebars.teacher',
            'partials.teacher-navigation',
            'teacher.*',
            'layouts.student-shell',
            'layouts.sidebars.student',
            'layouts.sidebars.settings',
            'home',
            'student.classes',
            'student.schedule',
            'student.calendar',
            'excuses.index',
            'excuses.create',
            'excuses.create_general',
            'notifications',
            'settings',
            'student.profile',
            'mobile.scan',
            'mobile.peer-snap',
            'student-assistant.*',
        ], SidebarComposer::class);

        // ── CSP nonce Blade directive ─────────────────────────────────────────
        // @cspNonce  → renders: nonce="<per-request-value>"
        Blade::directive('cspNonce', function () {
            return '<?php echo \'nonce="\' . e(request()->attributes->get(\App\Http\Middleware\SecurityHeaders::NONCE_KEY, \'\')) . \'"\'; ?>';
        });

        // ── Proxy / URL auto-detection for ngrok & local dev ──────────────────
        // Proxy trust configuration is handled in bootstrap/app.php via
        // Middleware::trustProxies() so X-Forwarded-* headers are applied early.
        // The ngrok URL forcing below is an additional dev convenience.
        if ($this->app->environment('production') || (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && $_SERVER['HTTP_X_FORWARDED_PROTO'] === 'https')) {
            URL::forceScheme('https');
        }

        if ($this->app->environment('local') && isset($_SERVER['HTTP_HOST']) && preg_match('/^[a-z0-9-]+(?:\.[a-z0-9-]+)*\.ngrok(?:-free)?\.(?:app|io|dev)(?::\d{1,5})?$/i', (string) $_SERVER['HTTP_HOST'])) {
            $proto = strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? 'https'));
            $scheme = in_array($proto, ['http', 'https'], true) ? $proto : 'https';
            URL::forceRootUrl($scheme . '://' . $_SERVER['HTTP_HOST']);
        }

        // SQLite WAL, synchronous=NORMAL, and busy_timeout=10000 are configured
        // once per connection in config/database.php; avoid re-running PRAGMA
        // journal_mode=WAL on every HTTP request (which forces an extra DB open
        // and write-lock check under concurrency).

        // ── Write-Time Activity Log Secret & PII Redaction ───────────────────
        \Spatie\Activitylog\Models\Activity::saving(static function (\Spatie\Activitylog\Models\Activity $activity): void {
            if ($activity->properties !== null && $activity->properties->isNotEmpty()) {
                $activity->properties = collect(
                    \App\Exports\ActivityLogExport::redactProperties($activity->properties->toArray())
                );
            }
        });

        \App\Support\OneAuditEntry::register();

        // ── Production Database TLS Configuration Guard ──────────────────────
        if ($this->app->isProduction() && in_array(config('database.default'), ['mysql', 'mariadb'], true)) {
            $dbOptions = (array) config('database.connections.' . config('database.default') . '.options', []);
            $sslCaKey = PHP_VERSION_ID >= 80500 ? \Pdo\Mysql::ATTR_SSL_CA : \PDO::MYSQL_ATTR_SSL_CA;
            if (empty($dbOptions[$sslCaKey])) {
                \Illuminate\Support\Facades\Log::error('Database TLS CA bundle is not configured for production MySQL/MariaDB connection.');
            }
        }

        // ── Anti-Spam & Security Rate Limiters ──────────────────────────────────

        // Face-photo enrollment invokes the OpenCV models; limit expensive per-user uploads.
        RateLimiter::for('profile-photo', function (Request $request) {
            $identity = (string) ($request->user()?->getAuthIdentifier() ?? $request->ip() ?? 'unknown');

            return Limit::perMinute(5)->by($this->rateLimitKey('profile_photo', $identity));
        });
        
        // 1. Login: Multi-tier protection (5 attempts/min per canonical account+IP;
        // shared-NAT-safe IP ceiling so an entire classroom on school Wi-Fi can sign in,
        // while AccountLockoutService enforces strict per-account and failed-attempt IP lockouts).
        RateLimiter::for('login', function (Request $request) {
            $fields = $request->is('api/*')
                ? ['identifier', 'student_id', 'student_number', 'studentId', 'email', 'username', 'employee_id', 'employeeId', 'id', 'login', 'user', 'user_id', 'userId']
                : ['identifier', 'phone', 'phone_number', 'mobile', 'student_id', 'student_number', 'studentId', 'email', 'username', 'employee_id', 'employeeId', 'id', 'login', 'user', 'user_id', 'userId'];
            $identifier = $this->requestIdentifier($request, $fields);
            $canonicalIdentity = $this->canonicalAccountRateLimitIdentity($identifier, $request);
            if ($canonicalIdentity === '' && $request->hasSession()) {
                $sessionUid = $request->session()->get('webauthn.setup_user_id')
                    ?? $request->session()->get('webauthn.login.user_id');
                if (is_numeric($sessionUid) && (int) $sessionUid > 0) {
                    $canonicalIdentity = 'uid:' . (int) $sessionUid;
                }
            }
            $ip = $request->ip() ?: 'unknown';
            $ipKey = $this->rateLimitKey('login_ip', $ip);
            $ipPerMinute = max(10, min(300, (int) config('security.login_ip_rate_limit', 60)));

            $limits = [];
            // For identifier-less discoverable passkey logins (no identifier and no session uid),
            // avoid collapsing all shared campus Wi-Fi users into one 5/min 'missing|<ip>' bucket.
            $isDiscoverableWebAuthn = $canonicalIdentity === '' && $request->routeIs('webauthn.login', 'webauthn.setup.register');
            // Face sign-in only, for accounts listed in face_match.limit_test_user_ids until the end time.
            $isFaceLimitTest = $request->routeIs('webauthn.face.login')
                && str_starts_with($canonicalIdentity, 'uid:')
                && app(\App\Services\FaceVerificationAttemptLimiter::class)->testingSignInId(substr($canonicalIdentity, 4));
            if (!$isDiscoverableWebAuthn && !$isFaceLimitTest) {
                $accountIpKey = $this->rateLimitKey('login_id', ($canonicalIdentity ?: 'missing') . '|' . $ip);
                $limits[] = Limit::perMinute(5)->by($accountIpKey)->response(function (Request $request, array $headers) use ($identifier, $ip) {
                    $lockout = app(\App\Services\AccountLockoutService::class);
                    $isLocked = $lockout->isLocked($identifier, $ip);
                    return response()->json([
                        'status' => 'error',
                        'success' => false,
                        'message' => 'Too many login attempts. Please try again in ' . ($headers['Retry-After'] ?? 60) . ' seconds.',
                        'locked' => $isLocked ?: true,
                        'retry_after' => (int) ($headers['Retry-After'] ?? 60),
                    ], 429, $headers);
                });
            }

            $limits[] = Limit::perMinute($ipPerMinute)->by($ipKey)->response(function (Request $request, array $headers) use ($identifier, $ip) {
                $lockout = app(\App\Services\AccountLockoutService::class);
                $isLocked = $lockout->isLocked($identifier, $ip);
                return response()->json([
                    'status' => 'error',
                    'success' => false,
                    'message' => 'Too many login attempts from this IP address. Please try again in ' . ($headers['Retry-After'] ?? 60) . ' seconds.',
                    'locked' => $isLocked ?: true,
                    'retry_after' => (int) ($headers['Retry-After'] ?? 60),
                ], 429, $headers);
            });

            return $limits;
        });

        // 1b. WebAuthn Options: Shared-NAT-safe pre-flight limiter (120/min per IP)
        RateLimiter::for('webauthn.options', function (Request $request) {
            $ip = $request->ip() ?: 'unknown';
            return [
                Limit::perMinute(120)->by($this->rateLimitKey('webauthn_opt', $ip))->response(function (Request $request, array $headers) {
                    return response()->json([
                        'status' => 'error',
                        'success' => false,
                        'code' => 'RATE_LIMITED',
                        'message' => 'Too many requests. Please wait a moment and try again.',
                        'retry_after' => (int) ($headers['Retry-After'] ?? 10),
                    ], 429, $headers);
                }),
            ];
        });

        RateLimiter::for('webauthn.manage', function (Request $request) {
            $identity = (string) ($request->user()?->getAuthIdentifier() ?? $request->ip() ?? 'unknown');
            return [
                Limit::perMinute(30)->by($this->rateLimitKey('webauthn_manage', $identity))->response(function (Request $request, array $headers) {
                    return response()->json([
                        'status' => 'error',
                        'success' => false,
                        'code' => 'RATE_LIMITED',
                        'message' => 'Too many passkey management requests. Please wait a moment and try again.',
                        'retry_after' => (int) ($headers['Retry-After'] ?? 10),
                    ], 429, $headers);
                }),
            ];
        });
        // 2. OTP send: Enforce a 30s per-account pace, with a 10/min ceiling for shared IPs.
        RateLimiter::for('otp.send', function (Request $request) {
            $authUserId = $request->user()?->getAuthIdentifier()
                ?? ($request->is('api/*') && $request->bearerToken() ? Auth::guard('sanctum')->id() : null);
            if ($authUserId !== null) {
                $identity = 'uid:' . $authUserId;
            } elseif ($request->routeIs('otp.forgot.resend') && $request->hasSession() && $request->session()->get('otp_user_id')) {
                $identity = 'uid:' . (int) $request->session()->get('otp_user_id');
            } else {
                $rawIdentity = $this->requestIdentifier($request, ['email', 'identifier', 'username', 'phone', 'phone_number', 'mobile', 'account_id', 'gmail', 'student_id', 'student_number', 'employee_id']);
                $identity = $this->canonicalAccountRateLimitIdentity($rawIdentity, $request);
            }
            $ip = $request->ip() ?: 'unknown';
            $accountKey = $this->rateLimitKey('otp_send_id', $identity !== '' ? $identity : 'missing|' . $ip);
            $ipKey = $this->rateLimitKey('otp_send_ip', $ip);
            $hourlyIpKey = $this->rateLimitKey('otp_send_ip_hr', $ip);

            return [
                // Per-account limit: Max 2/min (permits initial send + 30s cooldown resend)
                Limit::perMinute(2)->by($accountKey)->response(function (Request $request, array $headers) {
                    $retryAfter = (int) ($headers['Retry-After'] ?? 30);
                    return $this->format429Response($request, 'Please wait ' . $retryAfter . ' seconds before requesting another code.', $headers);
                }),
                // Per-IP limit: Max 10/min to safely support legitimate users on shared networks while blocking flood attacks
                Limit::perMinute(10)->by($ipKey)->response(function (Request $request, array $headers) {
                    $retryAfter = (int) ($headers['Retry-After'] ?? 60);
                    return $this->format429Response($request, 'Too many OTP requests from this network. Please wait ' . $retryAfter . ' seconds.', $headers);
                }),
                // Hourly burst ceiling per IP: Max 100/hr
                Limit::perHour(100)->by($hourlyIpKey)->response(function (Request $request, array $headers) {
                    return $this->format429Response($request, 'Hourly OTP request limit exceeded for this network. Please try again later.', $headers);
                }),
            ];
        });

        // 3. OTP verify: Max 5 attempts/min to prevent code brute-forcing
        RateLimiter::for('otp.verify', function (Request $request) {
            $authUserId = $request->user()?->getAuthIdentifier()
                ?? ($request->is('api/*') && $request->bearerToken() ? Auth::guard('sanctum')->id() : null);
            if ($authUserId !== null) {
                $identity = 'uid:' . $authUserId;
            } elseif ($request->hasSession() && $request->session()->get('otp_user_id')) {
                $identity = 'uid:' . (int) $request->session()->get('otp_user_id');
            } else {
                $rawIdentity = $this->requestIdentifier($request, ['email', 'identifier', 'username', 'phone', 'phone_number', 'mobile', 'account_id', 'gmail', 'student_id', 'student_number', 'employee_id']);
                $identity = $this->canonicalAccountRateLimitIdentity($rawIdentity, $request);
            }
            $ip = $request->ip() ?: 'unknown';
            $accountKey = $this->rateLimitKey('otp_verify_id', $identity !== '' ? $identity : 'missing|' . $ip);
            $ipKey = $this->rateLimitKey('otp_verify_ip', $ip);

            return [
                Limit::perMinute(5)->by($accountKey)->response(function (Request $request, array $headers) {
                    return $this->format429Response($request, 'Too many OTP verification attempts. Please wait ' . ($headers['Retry-After'] ?? 60) . ' seconds.', $headers);
                }),
                Limit::perMinute(20)->by($ipKey)->response(function (Request $request, array $headers) {
                    return $this->format429Response($request, 'Too many verification attempts from this network. Please wait ' . ($headers['Retry-After'] ?? 60) . ' seconds.', $headers);
                }),
            ];
        });

        // Link codes unlock a guardian's access to a student's records. Apply
        // both account and network limits so changing IPs or parent accounts
        // cannot make the short, user-shared code practical to brute-force.
        RateLimiter::for('parent-link-code', function (Request $request) {
            $parentId = (string) ($request->user()?->getAuthIdentifier() ?? 'guest');
            $ip = $request->ip() ?: 'unknown';
            $studentNumber = strtolower(trim((string) $request->input('student_number', '')));
            $canonicalStudent = $studentNumber !== '' ? $this->canonicalAccountRateLimitIdentity($studentNumber) : '';
            $studentIdentity = $canonicalStudent !== '' ? $canonicalStudent : 'missing|' . $ip;

            return [
                Limit::perMinute(5)->by($this->rateLimitKey('parent_link_user_min', $parentId))
                    ->response(fn (Request $request, array $headers) => $this->format429Response($request, 'Too many link code attempts. Please wait before trying again.', $headers)),
                Limit::perHour(20)->by($this->rateLimitKey('parent_link_user_hour', $parentId))
                    ->response(fn (Request $request, array $headers) => $this->format429Response($request, 'Hourly link code attempt limit reached. Please try again later.', $headers)),
                // Apply limits to the target student as well, so creating many
                // parent accounts or changing networks cannot multiply guesses
                // against one student's short-lived six-digit code.
                Limit::perMinute(10)->by($this->rateLimitKey('parent_link_student_min', $studentIdentity))
                    ->response(fn (Request $request, array $headers) => $this->format429Response($request, 'Too many attempts for this student. Please wait before trying again.', $headers)),
                Limit::perHour(50)->by($this->rateLimitKey('parent_link_student_hour', $studentIdentity))
                    ->response(fn (Request $request, array $headers) => $this->format429Response($request, 'Hourly link code attempt limit reached for this student. Please try again later.', $headers)),
                Limit::perMinute(30)->by($this->rateLimitKey('parent_link_ip_min', $ip))
                    ->response(fn (Request $request, array $headers) => $this->format429Response($request, 'Too many link code attempts from this network. Please try again later.', $headers)),
            ];
        });

        // 4. Password change & reset: 2 attempts/min per canonical account and 10 per IP.
        RateLimiter::for('password.reset', function (Request $request) {
            // Sync field precedence with OtpController::sendForgotOtp & OtpApiController::requestPasswordReset
            $fields = $request->is('api/*')
                ? ['account_id', 'student_id', 'email', 'gmail', 'identifier', 'student_number', 'employee_id', 'username']
                : ['identifier', 'account_id', 'student_id', 'email', 'gmail', 'student_number', 'employee_id', 'username'];
            $identifier = $this->requestIdentifier($request, $fields);
            $canonicalIdentity = $this->canonicalAccountRateLimitIdentity($identifier, $request);
            $ip = $request->ip() ?: 'unknown';
            $accountKey = $this->rateLimitKey('pw_reset_id', ($canonicalIdentity ?: 'missing') . '|' . $ip);
            $ipKey = $this->rateLimitKey('pw_reset_ip', $ip);

            return [
                Limit::perMinute(2)->by($accountKey)->response(function (Request $request, array $headers) {
                    return $this->format429Response($request, 'Too many password reset requests. Please wait ' . ($headers['Retry-After'] ?? 60) . ' seconds.', $headers);
                }),
                Limit::perMinute(10)->by($ipKey)->response(function (Request $request, array $headers) {
                    return $this->format429Response($request, 'Too many requests from this network.', $headers);
                }),
            ];
        });

        RateLimiter::for('password.change', function (Request $request) {
            $key = $request->user()?->id
                ? $this->rateLimitKey('pw_change_user', (string) $request->user()->id)
                : $this->rateLimitKey('pw_change_ip', $request->ip() ?: 'unknown');
            return Limit::perMinute(3)->by($key)->response(function (Request $request, array $headers) {
                return $this->format429Response($request, 'Too many password change attempts. Please wait ' . ($headers['Retry-After'] ?? 60) . ' seconds.', $headers, 'RATE_LIMITED');
            });
        });

        // 4b. Admin operational rate limiters
        RateLimiter::for('admin.sensitive', function (Request $request) {
            $identity = (string) ($request->user()?->getAuthIdentifier() ?? $request->ip() ?? 'unknown');
            return Limit::perMinute(10)->by($this->rateLimitKey('admin_sensitive', $identity))->response(function (Request $request, array $headers) {
                return $this->format429Response($request, 'Too many administrative system requests. Please wait a moment and try again.', $headers, 'RATE_LIMITED');
            });
        });

        RateLimiter::for('admin.export', function (Request $request) {
            $identity = (string) ($request->user()?->getAuthIdentifier() ?? $request->ip() ?? 'unknown');
            return Limit::perMinute(15)->by($this->rateLimitKey('admin_export', $identity))->response(function (Request $request, array $headers) {
                return $this->format429Response($request, 'Too many export requests. Please wait a moment before exporting again.', $headers, 'RATE_LIMITED');
            });
        });

        RateLimiter::for('teacher.export', function (Request $request) {
            $identity = (string) ($request->user()?->getAuthIdentifier() ?? $request->ip() ?? 'unknown');
            return Limit::perMinute(20)->by($this->rateLimitKey('teacher_export', $identity))->response(function (Request $request, array $headers) {
                return $this->format429Response($request, 'Too many export requests. Please wait a moment before exporting again.', $headers, 'RATE_LIMITED');
            });
        });

        RateLimiter::for('admin.import', function (Request $request) {
            $identity = (string) ($request->user()?->getAuthIdentifier() ?? $request->ip() ?? 'unknown');
            return Limit::perMinute(5)->by($this->rateLimitKey('admin_import', $identity))->response(function (Request $request, array $headers) {
                return $this->format429Response($request, 'Too many CSV import requests. Please wait before uploading again.', $headers, 'RATE_LIMITED');
            });
        });

        RateLimiter::for('admin.search', function (Request $request) {
            $identity = (string) ($request->user()?->getAuthIdentifier() ?? $request->ip() ?? 'unknown');
            return Limit::perMinute(60)->by($this->rateLimitKey('admin_search', $identity))->response(function (Request $request, array $headers) {
                return $this->format429Response($request, 'Too many search requests. Please slow down briefly.', $headers, 'RATE_LIMITED');
            });
        });

        RateLimiter::for('device.manage', function (Request $request) {
            $userKey = $request->user()?->id
                ? $this->rateLimitKey('device_manage_user', (string) $request->user()->id)
                : $this->rateLimitKey('device_manage_ip', $request->ip() ?: 'unknown');
            $ipKey = $this->rateLimitKey('device_manage_net', $request->ip() ?: 'unknown');

            return [
                Limit::perMinute(10)->by($userKey)->response(function (Request $request, array $headers) {
                    return $this->format429Response($request, 'Too many device binding requests. Please wait ' . ($headers['Retry-After'] ?? 60) . ' seconds.', $headers);
                }),
                Limit::perMinute(120)->by($ipKey)->response(function (Request $request, array $headers) {
                    return $this->format429Response($request, 'Too many device management requests from this network.', $headers);
                }),
            ];
        });

        // 5. Email verification & resend protection
        RateLimiter::for('email.verify', function (Request $request) {
            $authUser = $request->user('sanctum') ?? $request->user();
            $email = $this->requestIdentifier($request, ['email', 'identifier', 'gmail']);
            $email = $email ?: strtolower(trim((string) ($authUser?->email ?? '')));
            $ip = $request->ip() ?: 'unknown';
            $accountKey = $this->rateLimitKey('email_verify_id', $email ?: 'missing|' . $ip);
            $ipKey = $this->rateLimitKey('email_verify_ip', $ip);
            $hourlyIpKey = $this->rateLimitKey('email_verify_ip_hr', $ip);

            return [
                Limit::perMinute(2)->by($accountKey)->response(function (Request $request, array $headers) {
                    return $this->format429Response($request, 'Please wait ' . ($headers['Retry-After'] ?? 30) . ' seconds before requesting another verification email.', $headers);
                }),
                Limit::perMinute(20)->by($ipKey)->response(function (Request $request, array $headers) {
                    return $this->format429Response($request, 'Too many email requests from this network. Please wait ' . ($headers['Retry-After'] ?? 60) . ' seconds.', $headers);
                }),
                Limit::perHour(100)->by($hourlyIpKey)->response(function (Request $request, array $headers) {
                    return $this->format429Response($request, 'Hourly email verification request limit exceeded.', $headers);
                }),
            ];
        });

        // 6. Global API Rate Limiter: 60/min per authenticated user (with a shared-NAT-safe
        // IP ceiling of 600/min so campus Wi-Fi users don't starve each other), and 60/min per IP for guests.
        RateLimiter::for('api', function (Request $request) {
            $ip = $request->ip() ?: 'unknown';
            // Verify Sanctum bearer tokens instead of trusting arbitrary spoofed Authorization headers.
            $verifiedUser = $request->user()
                ?? ($request->bearerToken() ? \Illuminate\Support\Facades\Auth::guard('sanctum')->user() : null);
            $userKey = $verifiedUser?->id ? 'user:' . $verifiedUser->id : null;

            $ipLimitPerMin = $userKey ? 600 : 60;
            $limits = [
                Limit::perMinute($ipLimitPerMin)->by($this->rateLimitKey('api_ip', $ip))->response(function (Request $request, array $headers) {
                    return response()->json([
                        'status' => 'error',
                        'error' => 'API_RATE_LIMITED',
                        'message' => 'API rate limit exceeded. Too many requests. Please retry in ' . ($headers['Retry-After'] ?? 60) . ' seconds.',
                        'retryAfter' => (int) ($headers['Retry-After'] ?? 60),
                        'retry_after' => (int) ($headers['Retry-After'] ?? 60),
                        'cooldown' => (int) ($headers['Retry-After'] ?? 60),
                    ], 429, $headers);
                }),
            ];

            if ($userKey) {
                $limits[] = Limit::perMinute(60)->by($this->rateLimitKey('api_identity', $userKey))->response(function (Request $request, array $headers) {
                    return response()->json([
                        'status' => 'error',
                        'error' => 'API_RATE_LIMITED',
                        'message' => 'API rate limit exceeded for this account. Please retry in ' . ($headers['Retry-After'] ?? 60) . ' seconds.',
                        'retryAfter' => (int) ($headers['Retry-After'] ?? 60),
                        'retry_after' => (int) ($headers['Retry-After'] ?? 60),
                        'cooldown' => (int) ($headers['Retry-After'] ?? 60),
                    ], 429, $headers);
                });
            }

            return $limits;
        });
    }

    /** Resolve an account identifier to its canonical uid when it matches a user, preventing alias rate-limit bypass. */
    private function canonicalAccountRateLimitIdentity(string $identifier, ?Request $request = null): string
    {
        $clean = strtolower(trim($identifier));
        if ($clean === '') {
            return '';
        }

        try {
            $user = $request !== null
                ? \App\Models\User::findByIdentifierForRequest($request, $clean, false)
                : \App\Models\User::findByIdentifier($clean, false);
            if ($user) {
                return 'uid:' . $user->id;
            }
        } catch (\Throwable) {
            // Fall back to raw identifier if DB is unavailable.
        }

        return $clean;
    }

    /** Return the first non-empty scalar using the configured field order. */
    private function requestIdentifier(Request $request, array $fields): string
    {
        foreach ($fields as $field) {
            $value = $request->input($field);
            if (is_scalar($value) && trim((string) $value) !== '') {
                return strtolower(trim((string) $value));
            }
        }

        return '';
    }

    /** Hash rate-limit identities so cache keys do not expose account or IP data. */
    private function rateLimitKey(string $scope, string $identity): string
    {
        $key = (string) config('app.key');
        if ($key === '') {
            $key = 'attendance-rate-limit';
        }

        return $scope . ':' . hash_hmac('sha256', strtolower(trim($identity)), $key);
    }

    /**
     * Helper to return a structured JSON 429 response or redirect with error for Web requests.
     */
    private function format429Response(Request $request, string $message, array $headers, string $errorCode = 'OTP_RATE_LIMITED')
    {
        $retryAfter = (int) ($headers['Retry-After'] ?? 60);

        if ($request->expectsJson() || $request->is('api/*') || $request->ajax()) {
            return response()->json([
                'status' => 'error',
                'success' => false,
                'error' => $errorCode,
                'message' => $message,
                'retryAfter' => $retryAfter,
                'retry_after' => $retryAfter,
                'cooldown' => $retryAfter,
            ], 429, $headers);
        }

        return back()->withErrors(['error' => $message])->withHeaders($headers);
    }
}
