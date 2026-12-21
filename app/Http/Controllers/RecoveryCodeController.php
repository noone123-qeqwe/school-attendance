<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Models\RecoveryCode;
use App\Services\AccountLockoutService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

class RecoveryCodeController extends Controller
{
    public function login(Request $request, AccountLockoutService $lockoutService)
    {
        $request->validate([
            'identifier' => 'required|string',
            'recovery_code' => 'required|string',
        ]);

        $identifier = trim($request->identifier);
        $ip = $request->ip();

        $user = User::findByIdentifier($identifier, false);

        if ($lockoutService->isAccountLocked($identifier)
            || $lockoutService->isLocked($identifier, $ip)
            || ($user && $lockoutService->isUserLocked($user))) {
            $seconds = max(
                60,
                $lockoutService->getRemainingSeconds($identifier, $ip),
                $user ? $lockoutService->getRemainingSeconds($lockoutService->canonicalIdentifierForUser($user), $ip) : 0
            );
            $minutes = (int) ceil($seconds / 60);

            return back()->withErrors([
                'identifier' => "Too many failed sign-in attempts. Please wait {$minutes} minute(s) before trying again.",
            ])->withInput($request->only('identifier'));
        }

        if (!$user) {
            $lockoutService->recordFailedAttempt($identifier, $ip);
            return back()->withErrors(['identifier' => 'Invalid credentials or recovery code.'])->withInput($request->only('identifier'));
        }

        // Ensure user account is active before verifying recovery secrets
        if (!$user->isActive()) {
            return back()->withErrors(['identifier' => 'Your account has been deactivated. Please contact the school administrator.'])->withInput($request->only('identifier'));
        }

        // Atomically verify and consume one-time recovery code under row lock
        $validCode = DB::transaction(function () use ($user, $request): ?RecoveryCode {
            $recoveryCodes = RecoveryCode::where('user_id', $user->id)
                ->where('used', false)
                ->lockForUpdate()
                ->get();

            foreach ($recoveryCodes as $rc) {
                if (Hash::check($request->recovery_code, $rc->code)) {
                    $rc->forceFill([
                        'used' => true,
                        'used_at' => now(),
                    ])->save();
                    return $rc;
                }
            }

            return null;
        });

        if (!$validCode) {
            $lockoutService->recordFailedAttemptForUser($user, $identifier, $ip);
            return back()->withErrors(['identifier' => 'Invalid credentials or recovery code.'])->withInput($request->only('identifier'));
        }

        $lockoutService->clearForUser($user, $identifier);

        // Log the user in
        Auth::login($user, false);
        $request->session()->regenerate();
        \App\Http\Middleware\AdminTwoFactor::clear($request);
        $request->session()->put('user_role', $user->role);
        $request->session()->put('login_timestamp', now()->toString());

        app(\App\Services\DeviceUsageService::class)->startTemporary($request);

        if ($user->ensurePasswordChangeRequired()) {
            return redirect()->route('password.change.form');
        }

        // Redirect based on role (admin middleware enforces 2FA for admins)
        if ($user->isAdmin()) return redirect()->route('admin.dashboard');
        if ($user->isTeacher()) return redirect()->route('teacher.dashboard');
        if ($user->isParent()) return redirect()->route('parent.dashboard');
        return redirect()->route('home');
    }

    public function generate(Request $request)
    {
        $user = Auth::user();
        $count = max(5, min(12, (int) config('device_usage.recovery_code_count', 8)));
        $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
        $alphabetMax = strlen($alphabet) - 1;

        $recoveryCodes = DB::transaction(function () use ($user, $count, $alphabet, $alphabetMax): array {
            // Delete any existing unused codes atomically with replacement creation.
            RecoveryCode::where('user_id', $user->id)->where('used', false)->delete();

            $codes = [];
            for ($i = 0; $i < $count; $i++) {
                $partA = '';
                $partB = '';
                for ($c = 0; $c < 4; $c++) {
                    $partA .= $alphabet[random_int(0, $alphabetMax)];
                    $partB .= $alphabet[random_int(0, $alphabetMax)];
                }
                $rawCode = $partA . '-' . $partB;
                $codes[] = $rawCode;

                RecoveryCode::create([
                    'user_id' => $user->id,
                    'code' => Hash::make($rawCode),
                ]);
            }

            return $codes;
        });

        app(\App\Services\DeviceSecurityAuditService::class)->record(
            $user,
            'recovery_codes_generated',
            'info',
            "Generated {$count} new single-use recovery codes (previous unused codes invalidated).",
            'recovery_code',
            null,
            $request
        );

        return response()->json([
            'success' => true,
            'codes' => $recoveryCodes,
            'remaining_count' => count($recoveryCodes),
        ])->header('Cache-Control', 'private, no-store, max-age=0');
    }
}
