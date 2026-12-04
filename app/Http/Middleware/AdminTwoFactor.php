<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class AdminTwoFactor
{
    public const DEFAULT_TTL_SECONDS = 28800; // 8 hours

    public static function markVerified(Request $request, User $user): void
    {
        if ($request->hasSession()) {
            $request->session()->put([
                'admin_2fa_verified' => true,
                'admin_2fa_user_id' => (int) $user->id,
                'admin_2fa_verified_at' => now()->timestamp,
            ]);
        }
    }

    public static function clear(Request $request): void
    {
        if ($request->hasSession()) {
            $request->session()->forget([
                'admin_2fa_verified',
                'admin_2fa_user_id',
                'admin_2fa_verified_at',
            ]);
        }
    }

    public static function isVerifiedFor(?Request $request, ?User $user = null): bool
    {
        if (!$request || !$request->hasSession()) {
            return false;
        }

        if (!$request->session()->get('admin_2fa_verified', false)) {
            return false;
        }

        $user ??= $request->user() ?? Auth::user();
        $boundUserId = $request->session()->get('admin_2fa_user_id');
        if ($boundUserId !== null && $user && (int) $boundUserId !== (int) $user->id) {
            return false;
        }

        $verifiedAt = $request->session()->get('admin_2fa_verified_at');
        $ttlSeconds = (int) config('security.admin_2fa_ttl_seconds', self::DEFAULT_TTL_SECONDS);
        if ($verifiedAt !== null && $ttlSeconds > 0 && (now()->timestamp - (int) $verifiedAt) > $ttlSeconds) {
            return false;
        }

        return true;
    }

    /**
     * Handle an incoming request.
     *
     * @param  \Closure(\Illuminate\Http\Request): (\Symfony\Component\HttpFoundation\Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user() ?? Auth::user();

        if ($user && $user->isAdmin() && !self::isVerifiedFor($request, $user)) {
            if ($request->expectsJson() || $request->ajax() || $request->is('api/*')) {
                return response()->json([
                    'success' => false,
                    'message' => 'Admin verification is required.',
                ], 403);
            }

            return redirect()->route('admin.2fa.form');
        }

        return $next($request);
    }
}
