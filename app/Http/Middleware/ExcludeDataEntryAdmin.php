<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class ExcludeDataEntryAdmin
{
    /**
     * Restrict routes that are hidden from data_entry sub-role administrators.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user() ?? Auth::user();

        if (!$user || !$user->isAdmin() || !$user->canViewAdminAuditLogs()) {
            if ($request->expectsJson() || $request->ajax() || $request->is('api/*')) {
                return response()->json([
                    'success' => false,
                    'message' => 'Unauthorized. Only super administrators and auditors can access this resource.',
                ], 403);
            }

            abort(403, 'Unauthorized. Data entry administrators cannot access this resource.');
        }

        return $next($request);
    }
}
