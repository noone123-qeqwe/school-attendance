<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Illuminate\Support\Facades\Auth;

class ParentMiddleware
{
    /**
     * Handle an incoming request.
     *
     * @param  \Closure(\Illuminate\Http\Request): (\Symfony\Component\HttpFoundation\Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user() ?? Auth::user();
        $wantsJson = $request->expectsJson() || $request->ajax() || $request->is('api/*');

        if (!$user) {
            if ($wantsJson) {
                return response()->json(['success' => false, 'message' => 'Unauthenticated.'], 401);
            }

            return redirect()->route('login')->with('error', 'Please log in to access the parent portal.');
        }

        if ($user->role !== 'parent') {
            if ($wantsJson) {
                return response()->json(['success' => false, 'message' => 'Access denied. Parent portal access required.'], 403);
            }
            if ($user->isAdmin()) {
                return redirect()->route('admin.dashboard')->with('error', 'Access denied. Parent portal access required.');
            } elseif ($user->isTeacher()) {
                return redirect()->route('teacher.dashboard')->with('error', 'Access denied. Parent portal access required.');
            } elseif ($user->isStudent()) {
                return redirect()->route('home')->with('error', 'Access denied. Parent portal access required.');
            }
            return redirect()->route('login')->with('error', 'Access denied. Parent portal access required.');
        }

        if (!$request->is('api/*') && $request->hasSession() && $request->session()->get('user_role') !== $user->role) {
            $request->session()->put('user_role', $user->role);
        }

        return $next($request);
    }
}
