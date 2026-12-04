<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class AdminMiddleware
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user() ?? Auth::user();
        $wantsJson = $request->expectsJson() || $request->ajax() || $request->is('api/*');

        if (!$user) {
            if ($wantsJson) {
                return response()->json([
                    'success' => false,
                    'message' => 'Authentication required.',
                ], 401);
            }

            return redirect()->route('login')->with('error', 'Please log in to access this area.');
        }

        // Check if user has admin role
        if (!$user->isAdmin()) {
            if ($wantsJson) {
                return response()->json([
                    'success' => false,
                    'message' => 'Access denied. Administrator access required.',
                ], 403);
            }

            if ($user->isTeacher()) {
                return redirect()->route('teacher.dashboard')->with('error', 'Access denied. Administrator access required.');
            } elseif ($user->isParent()) {
                return redirect()->route('parent.dashboard')->with('error', 'Access denied. Administrator access required.');
            } elseif ($user->isStudent()) {
                return redirect()->route('home')->with('error', 'Access denied. Administrator access required.');
            }
            return redirect()->route('login')->with('error', 'Access denied. Admin access required.');
        }

        if ($request->hasSession()) {
            $request->session()->put('user_role', 'admin');
        }

        return $next($request);
    }
}
