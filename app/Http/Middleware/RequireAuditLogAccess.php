<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class RequireAuditLogAccess
{
    /**
     * Limit audit logs to administrators and auditors.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user() ?? Auth::user();

        if (!$user || !$user->isAdmin() || !$user->canViewAdminAuditLogs()) {
            if ($request->expectsJson() || $request->ajax() || $request->is('api/*')) {
                return response()->json([
                    'success' => false,
                    'message' => 'Unauthorized. Only administrators and auditors can access this resource.',
                ], 403);
            }

            abort(403, 'Unauthorized. Only administrators and auditors can access this resource.');
        }

        return $next($request);
    }
}
