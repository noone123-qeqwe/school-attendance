<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\Response;

class EnforceMobileDeviceToken
{
    public function handle(Request $request, Closure $next): Response
    {
        $token = null;
        if ($request->bearerToken() && !$request->is('api/login', 'api/auth/login')) {
            $token = PersonalAccessToken::findToken($request->bearerToken());
            if ($token && in_array($token->name, ['mobile-app', 'mobile-app-temporary', 'mobile-app-personal'], true)) {
                $personal = $token->name === 'mobile-app-personal';
                $unregistered = $personal && !\App\Models\AuthorizedLoginDevice::where('user_id', $token->tokenable_id)
                    ->where('api_token_id', $token->id)->exists();
                $minutes = max(1, (int) config('device_usage.'.($personal ? 'personal' : 'temporary').'_idle_minutes'));
                $last = $token->last_used_at ?? $token->created_at;
                if ($unregistered || $token->name === 'mobile-app' || !$last || $last->lte(now()->subMinutes($minutes))
                    || ($token->expires_at && $token->expires_at->isPast())) {
                    $token->delete();
                    return response()->json(['message' => 'Please sign in again.', 'code' => 'SESSION_EXPIRED'], 401)
                        ->header('Cache-Control', 'private, no-store');
                }
            } else {
                $token = null;
            }
        }
        try {
            return $next($request);
        } finally {
            // Sanctum updates last_used_at on authentication, including background GETs.
            // Only an explicit activity POST or another write should extend an idle session.
            if ($token && $request->isMethodSafe()) {
                $used = $request->user()?->currentAccessToken();
                if ($used instanceof PersonalAccessToken && $used->id === $token->id && $used->last_used_at) {
                    PersonalAccessToken::whereKey($token->id)->where('last_used_at', $used->last_used_at)
                        ->update(['last_used_at' => $token->last_used_at]);
                }
            }
        }
    }
}
