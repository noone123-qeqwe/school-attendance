<?php

namespace App\Http\Middleware;

use App\Services\BiometricAuthenticationLogService;
use App\Services\BiometricReauthGrantService;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;

class RequireBiometricPassword
{
    public function __construct(private BiometricReauthGrantService $grants)
    {
    }

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        abort_unless($user, 401);

        $routeName = $request->route()?->getName();
        $token = $request->header('X-Biometric-Authorization') ?: $request->input('_biometric_reauth_token');
        $authorization = $this->grants->authorize($request, $user, $routeName,
            is_string($token) ? $token : null);
        if ($authorization['allowed']) {
            $response = $next($request);
            if ($response->isSuccessful() && $this->grants->shouldRevokeAfterSuccess($routeName)) {
                $scope = $this->grants->scopeForRequest($request, $routeName);
                if ($scope !== null) {
                    $this->grants->revoke($request, $user, $scope, is_string($token) ? $token : null);
                }
            }

            return $response;
        }

        // Keep one-request password verification for older clients during the
        // migration. Current application flows send scoped grants instead.
        $password = $request->input('current_password');
        if (is_string($password) && $password !== '' && strlen($password) <= 1024) {
            $key = 'biometric-reauth:'.$user->getAuthIdentifier();
            if (RateLimiter::tooManyAttempts($key, 5)) {
                return $this->failure($request, 'Too many incorrect attempts. Please try again in a few minutes.',
                    429, 'REAUTHENTICATION_RATE_LIMITED');
            }
            if (Hash::check($password, (string) $user->getAuthPassword())) {
                RateLimiter::clear($key);
                return $next($request);
            }

            RateLimiter::hit($key, 300);
            if ($request->routeIs('webauthn.remove')) {
                $id = $request->input('credential_id');
                app(BiometricAuthenticationLogService::class)->record($user, is_string($id) ? $id : null,
                    'revocation', 'failure', 'credential_revocation', 'REAUTHENTICATION_FAILED');
            }
            return $this->failure($request, 'The password you entered is incorrect. Please try again.',
                422, 'REAUTHENTICATION_FAILED');
        }

        $code = $authorization['code'];
        $message = match ($code) {
            'REAUTHORIZATION_EXPIRED' => 'Your verification session has expired. Please verify your identity again.',
            'REAUTHORIZATION_REVOKED' => 'Your verification session has ended. Please verify your identity again.',
            default => 'Confirm your account password to continue.',
        };

        return $this->failure($request, $message, $code === 'REAUTHENTICATION_REQUIRED' ? 422 : 403, $code);
    }

    private function failure(Request $request, string $message, int $status, string $code): Response
    {
        if ($request->expectsJson()) {
            return response()->json(['success' => false, 'code' => $code, 'message' => $message,
                'errors' => ['current_password' => [$message]]], $status)
                ->header('Cache-Control', 'private, no-store');
        }

        return back()->with('error', $message);
    }
}
