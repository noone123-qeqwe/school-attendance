<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;

class CheckAccountStatus
{
    /**
     * Handle an incoming request to verify that the active user account is not disabled
     * and that its web session has not been revoked after an email/role/password change.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user() ?? Auth::user();
        if (!$user && $request->is('api/*') && $request->bearerToken()) {
            $user = Auth::guard('sanctum')->user();
        }

        if ($user && !$user->isActive()) {
            // Revoke Sanctum tokens first (RequestGuard has no logout() method)
            /** @var \Laravel\Sanctum\PersonalAccessToken|\Laravel\Sanctum\TransientToken|null $token */
            $token = method_exists($user, 'currentAccessToken') ? $user->currentAccessToken() : null;
            if ($token instanceof \Laravel\Sanctum\PersonalAccessToken) {
                $token->delete();
            }

            if ($request->hasSession()) {
                Auth::guard('web')->logout();
                $request->session()->invalidate();
                $request->session()->regenerateToken();
            }

            if ($request->expectsJson() || $request->ajax() || $request->is('api/*')) {
                return response()->json([
                    'success' => false,
                    'message' => 'Your account has been deactivated. Please contact the school administrator.',
                    'account_disabled' => true,
                ], 403);
            }

            return redirect()->route('login')->with('error', 'Your account has been deactivated. Please contact the school administrator.');
        }

        // Cross-driver session revocation enforcement (works for file, cookie, redis, array, and database drivers)
        if ($user && $request->hasSession()) {
            $userId = $user->getAuthIdentifier();
            $establishedAt = $request->session()->get('auth_session_established_at');
            $userInvalidatedAt = null;
            $globalInvalidatedAt = null;
            try {
                $userInvalidatedAt = Cache::get("user_session_invalidated_at:{$userId}");
                $globalInvalidatedAt = Cache::get('global_session_invalidated_at');
            } catch (\Throwable) {
            }

            $effectiveInvalidatedAt = null;
            if (is_numeric($userInvalidatedAt)) {
                $effectiveInvalidatedAt = (float) $userInvalidatedAt;
            }
            if (is_numeric($globalInvalidatedAt)) {
                $effectiveInvalidatedAt = $effectiveInvalidatedAt === null
                    ? (float) $globalInvalidatedAt
                    : max($effectiveInvalidatedAt, (float) $globalInvalidatedAt);
            }

            // A real browser session logged in before deployment carries the guard's login_web_* session key
            // and MUST fail closed when a revocation stamp exists; fresh actingAs() sessions have neither.
            $guardSessionKey = Auth::guard('web')->getName();
            $hasPersistedLoginSession = $request->session()->has($guardSessionKey);
            $isRevoked = $effectiveInvalidatedAt !== null && (
                (is_numeric($establishedAt) && (float) $establishedAt <= $effectiveInvalidatedAt)
                || (!is_numeric($establishedAt) && $hasPersistedLoginSession)
            );

            if ($isRevoked) {
                Auth::guard('web')->logout();
                $request->session()->invalidate();
                $request->session()->regenerateToken();

                if ($request->expectsJson() || $request->ajax() || $request->is('api/*')) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Your session has expired due to an account security update. Please sign in again.',
                    ], 401);
                }

                return redirect()->route('login')->with('error', 'Your session has expired due to an account security update. Please sign in again.');
            }

            if (!is_numeric($establishedAt)) {
                $request->session()->put('auth_session_established_at', microtime(true));
            }
        }

        return $next($request);
    }
}
