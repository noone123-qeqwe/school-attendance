<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class CheckAccountStatus
{
    /**
     * Handle an incoming request to verify that the active user account is not disabled.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user() ?? Auth::user();
        if (!$user && $request->is('api/*') && $request->bearerToken()) {
            $user = Auth::guard('sanctum')->user();
        }

        if ($user && isset($user->is_active) && !$user->is_active) {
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

        return $next($request);
    }
}
