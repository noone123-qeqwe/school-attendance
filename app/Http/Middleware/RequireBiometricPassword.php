<?php

namespace App\Http\Middleware;

use Closure;
use App\Services\BiometricAuthenticationLogService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;

class RequireBiometricPassword
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        abort_unless($user, 401);
        $key = 'biometric-reauth:'.$user->getAuthIdentifier();
        if (RateLimiter::tooManyAttempts($key, 5)) {
            return $this->failure($request, 'Too many incorrect attempts. Please try again in a few minutes.', 429);
        }
        $password = $request->input('current_password');
        if (!is_string($password) || $password === '' || strlen($password) > 1024) {
            return $this->failure($request, 'Enter your current account password to continue.', 422, 'REAUTHENTICATION_REQUIRED');
        }
        if (!Hash::check($password, (string) $user->getAuthPassword())) {
            RateLimiter::hit($key, 300);
            if ($request->routeIs('webauthn.remove')) {
                $id = $request->input('credential_id');
                app(BiometricAuthenticationLogService::class)->record($user, is_string($id) ? $id : null,
                    'revocation', 'failure', 'credential_revocation', 'REAUTHENTICATION_FAILED');
            }
            return $this->failure($request, 'Your password could not be verified. No biometric changes were made.', 422);
        }
        RateLimiter::clear($key);
        return $next($request);
    }

    private function failure(Request $request, string $message, int $status, string $code = 'REAUTHENTICATION_FAILED'): Response
    {
        if ($request->expectsJson()) {
            return response()->json(['success' => false, 'code' => $status === 429 ? 'REAUTHENTICATION_RATE_LIMITED' : $code, 'message' => $message,
                'errors' => ['current_password' => [$message]]], $status)
                ->header('Cache-Control', 'private, no-store');
        }
        return back()->with('error', $message);
    }
}
