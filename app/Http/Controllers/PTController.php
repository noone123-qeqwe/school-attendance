<?php

namespace App\Http\Controllers;


use App\Models\User;
use App\Models\Subject;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Barryvdh\DomPDF\Facade\Pdf;
use App\Services\DeviceBindingService;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\DB;

use App\Actions\Auth\ResolveAuthenticatedUserAction;
use App\Http\Requests\RegisterUserRequest;
use App\Http\Requests\LoginRequest;

class PTController extends Controller
{
    
    public function register(RegisterUserRequest $request)
    {
        // Validation is handled by RegisterUserRequest

        $cleanEmail = strtolower(trim((string) $request->email));

        // 1. Double check Gmail format
        if (!\App\Services\OtpService::isValidGmailFormat($cleanEmail)) {
            if ($request->expectsJson() || $request->is('api/*') || $request->ajax()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Please enter a valid Gmail address (e.g., username@gmail.com).',
                    'errors'  => [
                        'email' => ['Please enter a valid Gmail address (e.g., username@gmail.com).']
                    ]
                ], 422);
            }
            return back()->withInput($request->except('password', 'password_confirmation'))->withErrors([
                'email' => 'Please enter a valid Gmail address (e.g., username@gmail.com).'
            ]);
        }

        // 2. Double check verified OTP email session
        $verifiedEmail = strtolower(trim((string) session('reg_email_verified', '')));
        if (!$verifiedEmail || $verifiedEmail !== $cleanEmail) {
            if ($request->expectsJson() || $request->is('api/*') || $request->ajax()) {
                return response()->json([
                    'success' => false,
                    'message' => 'This email address is unverified. Please verify your email with the verification code before completing registration.',
                    'errors'  => [
                        'email' => ['This email address is unverified. Please verify your email with the verification code before completing registration.']
                    ]
                ], 422);
            }
            return back()->withInput($request->except('password', 'password_confirmation'))->withErrors([
                'email' => 'This email address is unverified. Please verify your email with the verification code before completing registration.'
            ]);
        }
        
        // 3. Create user based on role
        $userData = [
            'name'              => $request->name,
            'email'             => $request->email,
            'email_verified_at' => now(),
            'password'          => Hash::make($request->password),
            'role'              => $request->role,
        ];
        if ($request->filled('phone') && is_scalar($request->input('phone'))) {
            $userData['phone'] = trim((string) $request->input('phone'));
        }

        if ($request->role === 'student') {
            $userData['student_number'] = trim((string) $request->student_number);
            $userData['course'] = 'BSCS';
            $userData['year_level'] = $request->year_level;
            $userData['semester'] = $request->semester;
            // Email verification proves mailbox control, not school enrollment.
            // A registrar must review the student details before access.
            $userData['student_registration_pending'] = true;
        } elseif ($request->role === 'teacher') {
            $userData['employee_id'] = trim((string) $request->employee_id);
            $userData['department'] = $request->filled('department') ? trim((string) $request->department) : null;
            $userData['position'] = $request->filled('position') ? trim((string) $request->position) : null;
            $userData['specialization'] = $request->filled('specialization') ? trim((string) $request->specialization) : null;
            $userData['teacher_registration_pending'] = true;
            $userData['is_active'] = false;
        }

        /** @var \App\Models\User $user */
        $user = DB::transaction(function () use ($userData) {
            return User::forceCreate($userData);
        });

        // Clear the verified-email session only after user creation succeeds
        session()->forget('reg_email_verified');

        if ($user->isTeacher()) {
            return redirect()->route('login')->with(
                'success',
                'Your teacher account request was submitted. The school administrator must verify your employee details before you can sign in.'
            );
        }

        // 4. Log them in and redirect based on role
        Auth::login($user, true);
        $request->session()->regenerate();
        $user->rememberStarterPasswordStatus(User::isSharedStarterPlaintext((string) $request->password), $request);
        
        if ($user->isStudent()) {
            // Binding a device does not grant access while the registration is
            // pending, and keeps attendance ready after an administrator approves.
            app(DeviceBindingService::class)->bind($user, $request);
            $request->session()->save();
            return redirect()->route('student.pending-approval');
        } elseif ($request->role === 'parent') {
            return redirect()->route('parent.dashboard')->with(
                'success',
                'Account created. Use Link Child to connect to a student after they approve the request.'
            );
        } else {
            return redirect()->route('teacher.dashboard');
        }
    }

    public function login(LoginRequest $request)
    {
        // Resolve identifier and password (supports all aliases and direct request creation)
        $identifier = trim((string)(
            $request->identifier
            ?: $request->input('identifier')
            ?: $request->input('phone')
            ?: $request->input('phone_number')
            ?: $request->input('mobile')
            ?: $request->input('student_id')
            ?: $request->input('student_number')
            ?: $request->input('studentId')
            ?: $request->input('email')
            ?: $request->input('username')
            ?: $request->input('employee_id')
            ?: $request->input('employeeId')
            ?: $request->input('id')
            ?: $request->input('login')
            ?: $request->input('user')
            ?: ''
        ));
        $password = (string) (
            $request->password
            ?: $request->input('pass')
            ?: $request->input('pwd')
            ?: $request->input('user_password')
            ?: ''
        );
        $remember = $request->has('remember') ? $request->boolean('remember') : true;
        $lockoutService = app(\App\Services\AccountLockoutService::class);

        // 1. Check account lockout (both raw identifier and canonical resolved user ID)
        $candidateUser = $identifier !== '' ? User::findByIdentifierForRequest($request, $identifier, false) : null;
        if ($lockoutService->isAccountLocked($identifier)
            || ($candidateUser && $lockoutService->isUserLocked($candidateUser))) {
            $remaining = max(
                $lockoutService->getRemainingSeconds($identifier, $request->ip()),
                $candidateUser ? $lockoutService->getRemainingSeconds($lockoutService->canonicalIdentifierForUser($candidateUser), $request->ip()) : 0
            );
            $minutes = max(1, ceil($remaining / 60));
            $errorMessage = "This account is temporarily locked due to repeated failed login attempts. Please try again in {$minutes} minutes.";

            if ($request->expectsJson() || $request->is('api/*') || $request->ajax()) {
                return response()->json([
                    'status' => 'error',
                    'success' => false,
                    'message' => $errorMessage,
                    'locked' => true,
                    'retry_after' => $remaining,
                ], 429, ['Retry-After' => max(1, $remaining), 'Cache-Control' => 'private, no-store']);
            }

            return back()->withInput($request->only('identifier'))
                ->withErrors(['identifier' => $errorMessage]);
        }

        // If IP is locked from previous failed attempts on a shared campus network,
        // we defer blocking so that legitimate users with correct passwords can still log in.
        $isIpLocked = $lockoutService->isLocked($identifier, $request->ip());

        $resolution = app(ResolveAuthenticatedUserAction::class)->execute($identifier, $password, $candidateUser);
        $user = $resolution['user'];

        if ($resolution['status'] === 'inactive' && $user?->isTeacher() && $user->teacher_registration_pending) {
            $errorMessage = 'Your teacher registration is waiting for school administrator approval.';
            if ($request->expectsJson() || $request->is('api/*') || $request->ajax()) {
                return response()->json([
                    'success' => false,
                    'code' => 'teacher_registration_pending',
                    'message' => $errorMessage,
                ], 403, ['Cache-Control' => 'private, no-store']);
            }
            return back()->withInput($request->only('identifier'))
                ->withErrors(['identifier' => $errorMessage]);
        }

        if ($resolution['status'] === 'inactive') {
            $errorMessage = 'Your account has been deactivated. Please contact the school administrator.';
            if ($request->expectsJson() || $request->is('api/*') || $request->ajax()) {
                return response()->json([
                    'status' => 'error',
                    'success' => false,
                    'message' => $errorMessage,
                    'account_disabled' => true,
                ], 403);
            }
            return back()->withInput($request->only('identifier'))
                ->withErrors(['identifier' => $errorMessage]);
        }

        $authenticated = $resolution['status'] === 'ok' && $user !== null;
        if ($authenticated) {
            Auth::login($user, $remember);
        }

        if ($authenticated) {

            $lockoutService->clearForUser($user, $identifier);

            Log::info('Login successful', [
                'user_id' => $user->id,
                'role' => $user->role,
            ]);

            $request->session()->regenerate();
            $user->rememberStarterPasswordStatus(User::isSharedStarterPlaintext($password), $request);
            $request->session()->put('user_role', $user->role);
            $request->session()->put('login_timestamp', now()->toString());

            // Determine target dashboard URL based on role
            $targetUrl = route('home');

            if ($user->isStudent()) {
                $request->session()->put('user_role', 'student');
                $request->session()->put('login_timestamp', now());

                $bindingService = app(DeviceBindingService::class);
                $bindingService->bind($user, $request);
                $needsDeviceRebind = !$bindingService->isCurrentDevice($user, $request);
                $request->session()->save();

                if ($needsDeviceRebind) {
                    $targetUrl = route('settings');
                    $request->session()->flash('error', 'This device is not registered for attendance. Confirm your password in Device Binding to switch devices.');
                } elseif ($request->filled('qr_token')) {
                    $targetUrl = route('qr.scan', ['token' => $request->qr_token]);
                } else {
                    $intended = $request->session()->pull('url.intended');
                    $intendedPath = '/' . ltrim((string) (is_string($intended) ? (parse_url($intended, PHP_URL_PATH) ?: '/') : '/'), '/');
                    $isSafeIntended = is_string($intended)
                        && $intended !== ''
                        && !str_starts_with($intended, '//')
                        && (
                            str_starts_with($intended, '/')
                            || strtolower((string) parse_url($intended, PHP_URL_HOST)) === strtolower((string) $request->getHost())
                        );
                    $isGetIntended = false;
                    if ($isSafeIntended && $intendedPath !== '/logout') {
                        try {
                            $matchedRoute = \Illuminate\Support\Facades\Route::getRoutes()->match(\Illuminate\Http\Request::create($intended, 'GET'));
                            $isGetIntended = in_array('GET', $matchedRoute->methods(), true);
                        } catch (\Throwable) {
                            $isGetIntended = false;
                        }
                    }
                    if ($isGetIntended && !str_contains($intendedPath, '/admin') && !str_contains($intendedPath, '/teacher') && !str_contains($intendedPath, '/parent') && !str_contains($intendedPath, '/login')) {
                        $targetUrl = $intended;
                    } else {
                        $targetUrl = route('home');
                    }
                }
            } elseif ($user->isAdmin()) {
                Log::info('Admin login successful', ['user_id' => $user->id, 'session_id' => $request->session()->getId()]);
                \App\Http\Middleware\AdminTwoFactor::clear($request);
                $request->session()->save();
                $targetUrl = route('admin.2fa.form');
            } elseif ($user->isTeacher()) {
                $targetUrl = route('teacher.dashboard');
            } elseif ($user->isParent()) {
                $targetUrl = route('parent.dashboard');
            } else {
                $targetUrl = route('home');
            }

            if ($request->expectsJson() || $request->is('api/*') || $request->ajax()) {
                return response()->json([
                    'status' => 'success',
                    'success' => true,
                    'message' => 'Login successful',
                    'user' => [
                        'id' => $user->id,
                        'name' => $user->name,
                        'role' => $user->role,
                        'student_number' => $user->student_number,
                        'email' => $user->email,
                        'profile_photo_url' => $user->profile_photo_url,
                    ],
                    'role' => $user->role,
                    'redirect_url' => $targetUrl,
                    'dashboard_url' => $targetUrl,
                ], 200, ['Cache-Control' => 'private, no-store, max-age=0']);
            }

            return redirect()->to($targetUrl);
        }

        // Record failed attempt against both raw identifier and canonical user
        $lockoutResult = $lockoutService->recordFailedAttemptForUser($candidateUser, $identifier, $request->ip());

        if ($isIpLocked || $lockoutResult['locked']) {
            $remaining = $lockoutResult['lockout_seconds'] ?? ($isIpLocked ? $lockoutService->getRemainingSeconds($identifier, $request->ip()) : 900);
            $minutes = max(1, ceil($remaining / 60));
            $errorMessage = "Account is temporarily locked due to repeated failed login attempts. Please try again in {$minutes} minutes.";

            if ($request->expectsJson() || $request->is('api/*') || $request->ajax()) {
                return response()->json([
                    'status' => 'error',
                    'success' => false,
                    'message' => $errorMessage,
                    'locked' => true,
                    'retry_after' => $remaining,
                ], 429, ['Retry-After' => $remaining]);
            }

            return back()->withInput($request->only('identifier'))
                ->withErrors(['identifier' => $errorMessage]);
        }

        $errorMessage = 'Incorrect ID/email or password.';

        if ($request->expectsJson() || $request->is('api/*') || $request->ajax()) {
            return response()->json([
                'status' => 'error',
                'success' => false,
                'message' => $errorMessage,
                'errors' => [
                    'identifier' => [$errorMessage],
                ],
            ], 401);
        }

        $response = back()->withInput($request->only('identifier'))
            ->withErrors(['identifier' => $errorMessage]);

        if ($request->filled('qr_token')) {
            $response->with('qr_token', $request->qr_token);
        }

        return $response;
    }

    public function logout(Request $request)
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
        return redirect()->route('login');
    }

    public function profile()
    {
        /** @var \App\Models\User $user */
        $user = auth()->user();
        $user->load('deviceBinding');
        return view('student.profile', compact('user'));
    }
    public function updateImage(Request $request)
    {
        return app(\App\Http\Controllers\ProfilePhotoController::class)->update($request);
    }
    
    public function myClasses()
    {
        /** @var \App\Models\User $user */
        $user = auth()->user();

        $scheduleService = app(\App\Services\StudentScheduleService::class);
        $subjects = $scheduleService->subjectsFor($user);
        $subjectAttendanceMap = $scheduleService->attendanceMapFor($user);

        return view('student.classes', compact('subjects', 'user', 'subjectAttendanceMap'));
    }

    public function myClassesPdf()
    {
        /** @var \App\Models\User $user */
        $user = auth()->user();

        $subjects = app(\App\Services\StudentScheduleService::class)->subjectsFor($user);
        $subjects = $subjects->sortBy('code')->values();

        $pdf = Pdf::loadView('student.classes-pdf', compact('user', 'subjects'))
            ->setPaper('a4', 'landscape');

        $safeId = preg_replace('/[^A-Za-z0-9._-]/', '_', (string) ($user->student_number ?: $user->id)) ?: (string) $user->id;
        $filename = 'Certificate_of_Registration_' . $safeId . '.pdf';
        return $pdf->download($filename)->setPrivate()->header('Cache-Control', 'private, no-store, max-age=0');
    }
}
