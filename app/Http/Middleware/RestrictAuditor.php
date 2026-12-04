<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RestrictAuditor
{
    /**
     * Handle an incoming request.
     *
     * @param  \Closure(\Illuminate\Http\Request): (\Symfony\Component\HttpFoundation\Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user && $user->isAdmin() && !$user->canMutateAsAdmin()) {
            // Block any non-safe HTTP method (POST, PUT, PATCH, DELETE, etc.) for auditors and unknown/null sub-roles
            if (!$request->isMethodSafe()) {
                if ($request->expectsJson() || $request->wantsJson() || $request->ajax() || $request->is('api/*')) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Unauthorized action. Auditors have read-only access.',
                    ], 403);
                }

                return back()->with('error', 'Unauthorized action. Auditors have read-only access.');
            }
        }

        return $next($request);
    }
}
